"""Compare PHP's public codec with two built sibling adapters on one native server."""

import fcntl
import json
import os
import pty
import shutil
import struct
import subprocess
import sys
import tempfile
import termios
import time
from contextlib import contextmanager
from pathlib import Path

SOURCES = Path(__file__).resolve().parent
LISTINGS = {
    "pane": (["list-panes", "-a"], "pane_id"),
    "session": (["list-sessions"], "session_id"),
    "window": (["list-windows", "-a"], "window_id"),
    "client": (["list-clients"], "client_name"),
}
BYTE_TEXT = {
    "pane": ["pane_title", "pane_current_command"],
    "session": ["session_name"],
    "window": ["window_name"],
    "client": ["client_name", "client_tty"],
}


def require(condition, message):
    if not condition:
        raise AssertionError(message)


def run(command, env, payload=None):
    data = None if payload is None else json.dumps(payload, ensure_ascii=False).encode()
    result = subprocess.run(command, check=False, input=data, env=env, capture_output=True, timeout=20)
    if result.returncode:
        error = result.stderr.decode(errors="replace")[-1200:]
        raise RuntimeError(f"{command[0]} exited {result.returncode}\n{error}")
    return result.stdout


def run_json(command, env, payload=None):
    return json.loads(run(command, env, payload))


def wait_for(check, description):
    deadline = time.monotonic() + 5
    while not check():
        if time.monotonic() >= deadline:
            raise TimeoutError(f"Timed out waiting for {description}.")
        time.sleep(0.015)


def stop(process):
    if process.poll() is not None:
        return
    process.terminate()
    try:
        process.wait(timeout=2)
    except subprocess.TimeoutExpired:
        process.kill()
        process.wait(timeout=2)


@contextmanager
def owned_server(binary, env, directory):
    require(
        run([binary, "-V"], env).strip() == b"tmux 3.8", "The verifier requires the tmux 3.8 executable."
    )
    socket = directory / "s"
    client = [binary, "-u", "-N", "-S", socket]

    def tmux(*arguments):
        return run([*client, *arguments], env)

    daemon = subprocess.Popen(
        [binary, "-u", "-S", socket, "-D", "-f", os.devnull],
        env=env,
        stdin=subprocess.DEVNULL,
        stdout=subprocess.DEVNULL,
        stderr=subprocess.DEVNULL,
    )
    terminals = []
    try:
        wait_for(lambda: socket.exists() and daemon.poll() is None, "the owned socket")
        sleep = shutil.which("sleep", path=env["PATH"])
        require(sleep, "The native fixture requires the sleep executable.")
        tmux("new-session", "-d", "-x", "240", "-y", "24", "-s", "alpha", "-n", "wide-é", sleep, "120")
        tmux("split-window", "-h", "-l", "40", "-t", "%0", sleep, "120")
        # tmux renders the basename of the command line. A one-space argv[0] produces an empty command.
        tmux(
            "new-session",
            "-d",
            "-x",
            "240",
            "-y",
            "24",
            "-s",
            "bêta",
            "-n",
            "solo",
            sys.executable,
            "-c",
            "import os, sys; os.execv(sys.argv[1], [' ', '120'])",
            sleep,
        )
        wait_for(
            lambda: tmux("list-panes", "-t", "%2", "-F", "#{pane_current_command}") == b"\n",
            "a real pane with an empty current command",
        )
        for pane, title in [("%0", "café brown"), ("%1", "narrow blue"), ("%2", "green")]:
            tmux("select-pane", "-t", pane, "-T", title)
        require(tmux("list-sessions", "-F", "#{version}") == b"3.8\n3.8\n", "Unexpected daemon release.")
        for session in ("$0", "$1"):
            master, slave = pty.openpty()
            try:
                fcntl.ioctl(slave, termios.TIOCSWINSZ, struct.pack("HHHH", 24, 240, 0, 0))
                process = subprocess.Popen(
                    [*client, "attach-session", "-t", session],
                    env=env,
                    stdin=slave,
                    stdout=slave,
                    stderr=slave,
                    start_new_session=True,
                )
            except BaseException:
                os.close(master)
                raise
            finally:
                os.close(slave)
            terminals.append((master, process))
        wait_for(
            lambda: len(tmux("list-clients", "-F", "#{client_name}").splitlines()) == 2,
            "both ordinary clients",
        )
        yield socket, tmux
    finally:
        for master, process in terminals:
            stop(process)
            os.close(master)
        stop(daemon)


def read_rows(tmux, templates, directory):
    ids = {}
    for model, (command, identity) in LISTINGS.items():
        (directory / model).write_bytes(tmux(*command, "-F", templates[model]))
        ids[model] = tmux(*command, "-F", "#{" + identity + "}").decode().splitlines()
    fields = ("pane_id", "pane_active", "pane_width")
    projection = "\t".join("#{" + field + "}" for field in fields)
    lines = tmux(*LISTINGS["pane"][0], "-F", projection).decode().splitlines()
    panes = [dict(zip(fields, line.split("\t"), strict=True)) for line in lines]
    require(
        [row["pane_id"] for row in panes] == ids["pane"],
        "The scalar projection lost pane identity or order.",
    )
    return ids, panes


def rust_document(target, expression):
    return {
        "model": target,
        "profile": "rust-v1",
        "document": {"version": 1, "target": target, "expr": expression},
    }


def check_refusals(php, rust, typescript, env, cases, panes):
    active = cases["active.true"]
    rust_inputs = {"reject.ts": cases["ts.active.true"]}
    for operator in ("and", "or"):
        for arity, children in [("empty", []), ("singleton", [active["document"]["expr"]])]:
            rust_inputs[f"reject.{operator}.{arity}"] = rust_document(
                "pane", {"op": operator, "args": children}
            )
    ts_inputs = {
        "reject.rust": active,
        "reject.width": {
            "document": {"model": "pane", "version": 1, "where": {"pane_width": {"gte": 100}}}
        },
    }
    php_inputs = {
        "ts-as-rust": {**cases["ts.active.true"], "profile": "rust-v1"},
        "rust-as-ts": {**active, "profile": "ts-v1"},
    }
    unsupported = {}
    for target, fields in BYTE_TEXT.items():
        for field in fields:
            for operator in ("contains", "starts_with", "ends_with"):
                expression = {"op": operator, "field": field, "value": "caf"}
                unsupported[f"{target}.{field}.{operator}"] = rust_document(target, expression)
    for operator, value in [("eq", ""), ("in", ["sleep", ""])]:
        expression = {"op": operator, "field": "pane_current_command", "value": value}
        unsupported[f"command.empty.{operator}"] = rust_document("pane", expression)
    calls = [
        (rust, rust_inputs),
        (typescript, {"cases": ts_inputs, "rows": panes}),
        ([*php, "reverse"], php_inputs),
        ([*php, "reverse"], unsupported),
    ]
    results = [run_json(command, env, inputs) for command, inputs in calls]
    expected = [rust_inputs, ts_inputs, php_inputs, unsupported]
    for inputs, replies in zip(expected, results, strict=True):
        require(set(replies) == set(inputs), "A peer omitted a requested profile or shape check.")
        accepted = [label for label, reply in replies.items() if "refusal" not in reply]
        require(not accepted, f"A peer accepted unsupported documents {accepted}.")
    return {
        "rust_refusals": results[0],
        "ts_refusals": results[1],
        "php_foreign_refusals": results[2],
        "unrepresentable_imports": len(unsupported),
    }


def compare_documents(php, peer, cases, env, panes=None):
    inputs = cases if panes is None else {"cases": cases, "rows": panes}
    replies = run_json(peer, env, inputs)
    require(set(replies) == set(cases), "A sibling omitted a requested positive document.")
    reverse = {}
    for label, case in cases.items():
        reply = replies[label]
        require("document" in reply, f"{label} was refused by the sibling: {reply}")
        require(reply["matches"] == case["matches"], f"{label} evaluated to different booleans.")
        require(reply["document"] == case["document"], f"{label} changed when serialized by the sibling.")
        reverse[label] = {**case, "document": reply["document"]}
    decoded = run_json([*php, "reverse"], env, reverse)
    for label, case in cases.items():
        require(
            decoded.get(label) == case["matches"],
            f"{label} changed after reimporting the sibling's document.",
        )
    return len(cases)


def check_invalid_title(php, rust, env, directory):
    checks = run_json([*php, "malformed"], env)
    declined = {"contains-ascii", "prefix-ascii", "suffix-ascii", "contains-empty", "not-contains"}
    require(
        {name for name, case in checks.items() if "refusal" in case} == declined,
        "Unexpected byte-text export behavior.",
    )
    comparable = {label: case for label, case in checks.items() if label not in declined}
    require(
        set(comparable) == {"eq-ascii", "member-ascii"},
        "Missing malformed byte equality or membership check.",
    )
    listing = directory / "pane"
    original = listing.read_bytes()
    require(
        original.count("café".encode()) == 1, "Missing the native title used for the byte substitution."
    )
    listing.write_bytes(original.replace("café".encode(), b"caf\xff"))
    try:
        replies = run_json(rust, env, comparable)
    finally:
        listing.write_bytes(original)
    for label, case in comparable.items():
        require(
            replies[label].get("matches") == case["matches"], f"{label} changed on the malformed title."
        )
    return {"refused": sorted(declined), "agreed": sorted(comparable)}


def run_corpus(php, rust, typescript, env, directory, ids, panes):
    original = run_json([*php, "forward"], env)
    require(
        original["release"] == "3.8" and original["keys"] == ids,
        "PHP read a different release or row order.",
    )
    cases = original["cases"]
    rust_cases = {name: case for name, case in cases.items() if case["profile"] == "rust-v1"}
    ts_cases = {name: case for name, case in cases.items() if case["profile"] == "ts-v1"}
    require(
        len(rust_cases) >= 100 and set(ts_cases) == {"ts.active.true", "ts.active.false"},
        "Incomplete peer corpus.",
    )
    required = {
        "active.true",
        "active.false",
        "width.100",
        "bool.and.or.not",
        "text.utf8",
        "budget.sets.32",
        "budget.empty.depth.23",
        "budget.empty.leaves.127",
    }
    require(required <= set(rust_cases), "An advertised Rust case stopped exporting.")
    positive = [row["pane_active"] == "1" for row in panes]
    wide = [int(row["pane_width"]) >= 100 for row in panes]
    require(
        all(len(set(values)) == 2 for values in (positive, wide)),
        "The native activity or width fixture lost a polarity.",
    )
    require(cases["active.true"]["matches"] == positive, "Positive activity disagreed with native tmux.")
    require(
        cases["active.false"]["matches"] == [not value for value in positive],
        "Negative activity disagreed with native tmux.",
    )
    require(cases["width.100"]["matches"] == wide, "The Rust-only width range disagreed with native tmux.")
    refusals = original["negatives"]
    must_refuse = {
        "budget.sets.33",
        "budget.empty.depth.24",
        "budget.empty.leaves.128",
        "pane.pane_current_command.eq.blank",
        "pane.pane_current_command.in.blank",
        "pane.pane_current_command.not.eq.blank",
    }
    for target, fields in BYTE_TEXT.items():
        for field in fields:
            must_refuse.update(f"{target}.{field}.{op}" for op in ("contains", "starts", "ends"))
    require(must_refuse <= set(refusals), "A nonportable expression was exported.")
    report = {
        "source_ids": ids,
        "panes": panes,
        "exported": {
            "rust": compare_documents(php, rust, rust_cases, env),
            "ts": compare_documents(php, typescript, ts_cases, env, panes),
        },
        "php_refusals": refusals,
        "synthetic_invalid_source": check_invalid_title(php, rust, env, directory),
        "blank_command_native_pane": "%2",
    }
    report.update(check_refusals(php, rust, typescript, env, cases, panes))
    return original, report


def main():
    _, php_root, binary, bun, ts_sources, rust_adapter, output = sys.argv
    output = Path(output)
    env = {**os.environ, "TERM": "xterm-256color", "LC_ALL": "C.UTF-8"}
    for key in (
        "TMUX",
        "TMUX_PANE",
        "LIBTMUX_SOCKET",
        "LIBTMUX_SOCKET_PATH",
        "LIBTMUX_SOCKET_NAME",
        "TMUX_TMPDIR",
        "LIBTMUX_TEST_SANDBOX",
    ):
        env.pop(key, None)
    templates = run_json([rust_adapter, "templates"], env)
    with tempfile.TemporaryDirectory(dir=output, prefix="corpus-") as temp:
        directory = Path(temp)
        with owned_server(binary, env, directory) as (socket, tmux):
            ids, panes = read_rows(tmux, templates, directory)
            php = [env.get("PHP_BINARY", "php"), SOURCES / "peer.php", php_root, binary, socket]
            rust = [rust_adapter, socket, directory]
            typescript = [bun, SOURCES / "peer.ts", ts_sources]
            original, report = run_corpus(php, rust, typescript, env, directory, ids, panes)
    for name, data in [("cases", original), ("result", report)]:
        (output / (name + ".json")).write_text(json.dumps(data, ensure_ascii=False, indent=2) + "\n")
    print(
        f"Passed {report['exported']['rust']} Rust V1 and {report['exported']['ts']} TypeScript V1 roundtrips on tmux 3.8."
    )


if __name__ == "__main__":
    main()

#!/usr/bin/env python3
"""Sample a Linux qualification runner without growing an unbounded log."""

import json
import os
from pathlib import Path
import signal
import sys
import time


def sample(paths):
    cpu = [int(v) for v in Path("/proc/stat").read_text().splitlines()[0].split()[1:9]]
    memory = dict(line.split(":", 1) for line in Path("/proc/meminfo").read_text().splitlines())
    swap = dict(line.split() for line in Path("/proc/vmstat").read_text().splitlines())
    disks = {}
    for path in paths:
        fs = os.statvfs(path)
        disks[path] = [fs.f_bavail * fs.f_frsize, fs.f_favail]
    cgroups = {}
    root = Path("/sys/fs/cgroup")
    member = next((line[3:] for line in Path("/proc/self/cgroup").read_text().splitlines() if line.startswith("0::")), "/")
    directory = (root / member.lstrip("/")).resolve()
    while directory == root or root in directory.parents:
        cgroups[str(directory)] = {
            key: (directory / key).read_text().strip()
            for key in ("memory.current", "memory.max", "memory.high", "memory.events", "cpu.max", "cpuset.cpus.effective")
            if (directory / key).is_file()
        }
        directory = directory.parent
    return {
        "cpu": [sum(cpu), sum(cpu[3:5])],
        "available": int(memory["MemAvailable"].split()[0]) * 1024,
        "swap": [int(swap["pswpin"]), int(swap["pswpout"])],
        "disks": disks,
        "cgroups": cgroups,
    }


def monitor(destination, paths):
    running = True

    def finish(_signal, _frame):
        nonlocal running
        running = False

    signal.signal(signal.SIGTERM, finish)
    start = time.monotonic()
    baseline = previous = sample(paths)
    minimum = baseline["available"]
    disks = {path: list(value) for path, value in baseline["disks"].items()}
    peak = 0.0
    samples = 0
    while True:
        current = sample(paths)
        samples += 1
        total = current["cpu"][0] - previous["cpu"][0]
        if total:
            peak = max(peak, 100 * (1 - (current["cpu"][1] - previous["cpu"][1]) / total))
        minimum = min(minimum, current["available"])
        for path, values in current["disks"].items():
            disks[path] = [min(a, b) for a, b in zip(disks[path], values)]
        result = dict(samples=samples, elapsed=round(time.monotonic() - start, 2),
                      baseline=baseline, latest=current, minimum_available=minimum,
                      minimum_disks=disks, peak_cpu_percent=round(peak, 2))
        temp = destination.with_suffix(".part")
        temp.write_text(json.dumps(result))
        temp.replace(destination)
        if not running:
            return
        previous = current
        time.sleep(2)


if __name__ == "__main__":
    monitor(Path(sys.argv[1]), sys.argv[2:])

#!/usr/bin/env python3
"""Follow the links emitted by the versioned PHP build and its source-owned guides."""

import hashlib
import json
import os
import re
import subprocess
import sys
from collections import Counter, defaultdict
from concurrent.futures import ThreadPoolExecutor
from html.parser import HTMLParser
from pathlib import Path
from urllib.parse import parse_qs, unquote, urljoin, urlsplit
from urllib.request import Request, urlopen

ORIGIN = "http://localhost:8000"
PRIVATE = re.compile(r"(?:github\.com|githubusercontent\.com)/libtmux/libtmux-php\b|packagist\.org/packages/libtmux/libtmux-php\b|github\.com/libtmux/docs/[^\s?#]*/(?:ports|_staged)/php/", re.I)
SELECTED = "/en/php/latest/"


class Page(HTMLParser):
    def __init__(self, text):
        super().__init__(convert_charrefs=True)
        self.ids = set()
        self.hrefs = []
        self.panels = set()
        self.code = []
        self.block = None
        self.rows = []
        self.in_code = False
        self.parameter_links = []
        self.in_head_json = False
        self.private_metadata = False
        self.doc_scope = []
        self.doc_links = []
        self.named_doc_links = []
        self.feed(text)
        self.close()

    def handle_starttag(self, tag, attributes):
        attrs = dict(attributes)
        doc_sections = {"api-reference-summary", "gp-sphinx-api-summary", "gp-sphinx-api-description",
                        "gp-sphinx-api-parameters", "gp-sphinx-api-examples"}
        if (self.doc_scope and self.doc_scope[-1] == tag) or doc_sections.intersection((attrs.get("class") or "").split()):
            self.doc_scope.append(tag)
        if self.doc_scope and tag == "a" and attrs.get("href"):
            self.doc_links.append(attrs["href"])
            if attrs.get("title"):
                self.named_doc_links.append((attrs["title"], attrs["href"]))
        if attrs.get("id"):
            self.ids.add(attrs["id"])
        for attr in ("href", "src", "poster"):
            if attrs.get(attr):
                self.hrefs.append((attr, attrs[attr]))
        if attrs.get("srcset"):
            self.hrefs.extend(("srcset", item.strip().split()[0]) for item in attrs["srcset"].split(",") if item.strip())
        if tag == "meta" and attrs.get("property", attrs.get("name", "")) in {"og:image", "og:image:url", "twitter:image", "og:url"}:
            self.hrefs.append(("metadata", attrs["content"]))
        if attrs.get("data-landing-panel"):
            self.panels.add(attrs["data-landing-panel"])
        if tag == "script" and attrs.get("type") == "application/ld+json":
            self.in_head_json = True
        if tag == "pre":
            self.block = []
            self.rows = []
        if tag == "code" and self.block is not None:
            self.in_code = True
        if tag == "a" and "api-parameter-name" in (attrs.get("class") or "").split():
            self.parameter_links.append(attrs["href"])
        if self.in_code and "ec-line" in (attrs.get("class") or "").split():
            self.rows.append([])

    def handle_endtag(self, tag):
        if self.doc_scope and self.doc_scope[-1] == tag:
            self.doc_scope.pop()
        if tag == "script":
            self.in_head_json = False
        if tag == "code":
            self.in_code = False
        if tag == "pre" and self.block is not None:
            self.code.append("\n".join("".join(row).removesuffix("\n") for row in self.rows) if self.rows else "".join(self.block))
            self.block = None

    def handle_data(self, data):
        if self.in_code and self.block is not None:
            self.block.append(data)
            if self.rows:
                self.rows[-1].append(data)
        if self.in_head_json and PRIVATE.search(data):
            self.private_metadata = True


def private_destination(dest, shared_sha):
    shared_private = (dest.hostname == "github.com" and dest.path.startswith("/libtmux/docs/")
                      and shared_sha in dest.path)
    hosted_php = dest.hostname == "libtmux.org" and re.search(r"/(?:en/|ja/)?php(?:/|$)", dest.path)
    return PRIVATE.search(dest.netloc + dest.path) or shared_private or hosted_php


def private_markdown_pages(sources, docs, shared_sha):
    renderer = Path(__file__).with_name("render-markdown.mjs")
    result = subprocess.run(["node", renderer, docs], input=json.dumps(sources),
                            text=True, stdout=subprocess.PIPE, check=True)
    private = set()
    for name, markup in json.loads(result.stdout).items():
        page = Page(markup)
        address = ORIGIN + SELECTED + name
        destinations = (urlsplit(urljoin(address, link)) for _, link in page.hrefs)
        if page.private_metadata or any(private_destination(dest, shared_sha) for dest in destinations):
            private.add(name)
    return private


def main(output, source, docs):
    site = output / "assembled"
    model = json.loads((output / "php-model.json").read_text())
    native = json.loads((output / "native-api.json").read_text())
    shared_sha = json.loads((output / "build-inputs.json").read_text())["docs"]["sha"]
    version = json.loads((site / "en/versions.json").read_text())
    assert version["defaultVersion"]["php"] == "latest"
    assert version["ports"]["php"] == [{"slug": "latest", "label": "latest", "kind": "trunk", "supported": True, "source": native["revision"]}]
    ports = set(version["ports"]) - {"php"}
    documents = site / SELECTED.strip("/")
    symbols = {s["id"]: s for s in model["symbols"]}
    assert set(symbols) == {s["id"] for s in native["symbols"]}
    counts = Counter()
    failures = defaultdict(set)
    third_party = set()
    remote = defaultdict(set)
    published = {}
    local_used = set()
    routes = {s["slug"] for s in model["symbols"]}
    local_ids = {}
    pages_by_file = {}

    def parsed_page(target):
        page = pages_by_file.get(target)
        if page is None:
            page = Page(target.read_text())
            pages_by_file[target] = page
            local_ids[target] = page.ids
        return page

    def targets(page, path):
        return {urljoin(ORIGIN + path, link) for kind, link in page.hrefs if kind == "href"}

    def as_file(path):
        target = site / unquote(path).lstrip("/")
        return target / "index.html" if path.endswith("/") or target.is_dir() else target

    def anchors(target):
        if target not in local_ids:
            local_ids[target] = Page(target.read_text()).ids
        return local_ids[target]

    def fragment_ok(ids, fragment):
        fragment = unquote(fragment)
        if not fragment or fragment in ids or fragment.startswith(":~:text="):
            return True
        extent = re.fullmatch(r"L(\d+)-L(\d+)", fragment)
        return bool(extent and "L" + extent[1] in ids and "L" + extent[2] in ids and int(extent[2]) >= int(extent[1]))

    def check_link(page_path, kind, link):
        if link.startswith(("data:", "mailto:", "tel:", "blob:", "javascript:")):
            return
        dest = urlsplit(urljoin(ORIGIN + page_path, link))
        if private_destination(dest, shared_sha):
            failures["private or unpublished destination"].add(link)
            return
        if dest.netloc not in ("localhost:8000", "libtmux.org", "www.libtmux.org"):
            if dest.scheme in {"http", "https"}:
                third_party.add(dest.scheme + "://" + dest.netloc + dest.path)
            return
        target = as_file(dest.path)
        key = (dest.path, dest.query, dest.fragment)
        counts[kind] += 1
        if key in local_used:
            return
        if target.is_file():
            if dest.fragment and target.suffix in {".html", ".htm"} and not fragment_ok(anchors(target), dest.fragment):
                failures["missing local fragment"].add(dest.path + "#" + dest.fragment)
            if "from" in parse_qs(dest.query) and "/php/latest/reference/sources/" in dest.path:
                for slug in parse_qs(dest.query)["from"]:
                    if slug not in routes:
                        failures["unknown source return target"].add(slug)
            local_used.add(key)
            return
        parts = dest.path.strip("/").split("/")
        if len(parts) >= 2 and parts[0] in {"en", "ja"} and parts[1] in ports | {"tmux"}:
            remote[dest.path].add(dest.fragment)
            return
        failures["missing local file"].add(f"{dest.path} (from {page_path})")

    for f in documents.rglob("*.html"):
        path = "/" + str(f.relative_to(site)).removesuffix("index.html")
        page = parsed_page(f)
        counts["htmlPages"] += 1
        if page.private_metadata:
            failures["private SEO destination"].add(path)
        for kind, link in page.hrefs:
            check_link(path, kind, link)
    for manifest in (site / "en/brand/php/library").glob("*.webmanifest"):
        for icon in json.loads(manifest.read_text())["icons"]:
            check_link("/" + str(manifest.relative_to(site)), "manifestIcon", icon["src"])
    root = parsed_page(site / "en/index.html")
    for kind, link in root.hrefs:
        if "/php/" in link or "versions.json" in link or kind == "src":
            check_link("/en/", kind, link)
    assert any("/php/latest/" in dest for dest in targets(root, "/en/")), "PHP missing from the locale root"
    landing = parsed_page(documents / "index.html")
    assert landing.panels == {"core"}, landing.panels
    assert not (documents / "workspace").exists() and not (documents / "mcp").exists()
    core = parsed_page(documents / "core/index.html")
    assert ORIGIN + SELECTED + "core/" in targets(landing, SELECTED)
    field_url = SELECTED + "topics/observation-fields/"
    assert ORIGIN + field_url in targets(core, SELECTED + "core/")
    fields = parsed_page(as_file(field_url))
    field_links = targets(fields, field_url)
    for field in native["fields"]:
        symbol = symbols[field["id"]]
        dest = SELECTED + "reference/" + symbol["slug"] + "/"
        assert field["anchor"] in fields.ids, field["anchor"]
        if ORIGIN + dest not in field_links:
            failures["field guide omits declaration link"].add(field["id"])
        assert ORIGIN + field_url + "#" + field["anchor"] in targets(parsed_page(as_file(dest)), dest), field["id"]
    twins = {str(twin.relative_to(documents)): twin.read_text()
             for twin in documents.rglob("*.md") if twin.is_file()}
    for name in private_markdown_pages(twins, docs, shared_sha):
        failures["private Markdown destination"].add(name)
    counts["markdownPages"] = len(twins)

    private_url = "https://github.com/libtmux/libtmux-php"
    source_block = f"```php\n// {private_url}\n```\n\n"
    controls = {
        "source": source_block + f"`{private_url}`",
        "link": source_block + f"[`source`]({private_url})",
        "reference": f"[source][repo]\n\n[repo]: <{private_url}>",
        "autolink": f"<{private_url}>",
        "bare": private_url,
        "image": f"![source]({private_url})",
        "html": f'<a href="{private_url}">source</a>',
    }
    if private_markdown_pages(controls, docs, shared_sha) != controls.keys() - {"source"}:
        raise AssertionError("Markdown audit must reject private destinations and accept literal source")
    normalize = lambda code: code.rstrip("\n").replace("\xa0", " ")

    def phpdoc_destinations(symbol):
        signature = symbol["signatures"][0]
        declarations = {entry["target"] for entry in symbol["references"] if entry["kind"] == "see"}
        declarations.update(entry["type"] for entry in signature.get("raises", []) if entry["type"] in symbols)
        destinations = {SELECTED + "reference/" + symbols[name]["slug"] + "/" for name in declarations}
        for example in symbol.get("doc", {}).get("examples", []):
            destinations.add(example["sourceUrl"])
        for comment in symbol.get("nativeDocumentation", []):
            for command in re.findall(r"@see https://libtmux\.org/en/tmux/latest/manual/([\w-]+)/", comment):
                destinations.add("/en/tmux/latest/manual/" + command + "/")
        return destinations

    def missing_doc_links(symbol, page, path):
        rendered = {urlsplit(urljoin(ORIGIN + path, href)).path for href in page.doc_links}
        return phpdoc_destinations(symbol) - rendered

    def wrong_named_links(page, path):
        for name, href in page.named_doc_links:
            if name in symbols:
                expected = SELECTED + "reference/" + symbols[name]["slug"] + "/"
                if urlsplit(urljoin(ORIGIN + path, href)).path != expected:
                    yield name

    for symbol in symbols.values():
        path = SELECTED + "reference/" + symbol["slug"] + "/"
        file = as_file(path)
        if not file.is_file():
            failures["missing public declaration"].add(symbol["id"])
        source_path = SELECTED + "reference/sources/" + symbol["source"]["file"] + "/"
        twin = documents / "reference" / (symbol["slug"] + ".md")
        markdown = twin.read_text() if twin.is_file() else ""
        if (ORIGIN + source_path + "#L" + str(symbol["source"]["line"])) not in markdown:
            failures["missing Markdown declaration source"].add(symbol["id"])
        if "```php\n" + symbol["signatures"][0]["raw"] + "\n```" not in markdown:
            failures["missing native Markdown signature"].add(symbol["id"])
        if not as_file(source_path).is_file() or "L" + str(symbol["source"]["line"]) not in anchors(as_file(source_path)):
            failures["missing declaration source line"].add(symbol["id"])
        if file.is_file() and phpdoc_destinations(symbol):
            page = parsed_page(file)
            for missing in missing_doc_links(symbol, page, path):
                failures["missing rendered PHPDoc destination"].add(symbol["id"] + " -> " + missing)
            for name in wrong_named_links(page, path):
                failures["rendered PHPDoc points to a different declaration"].add(symbol["id"] + " -> " + name)
            for example in symbol.get("doc", {}).get("examples", []):
                if normalize(example["code"]) not in {normalize(code) for code in page.code}:
                    failures["rendered PHPDoc example differs"].add(symbol["id"])
    method = symbols[r"LibTmux\Server::snapshot"]
    method_url = SELECTED + "reference/" + method["slug"] + "/"
    method_page = parsed_page(as_file(method_url))
    assert method["id"] + ".parameter.deadline" in method_page.ids, "snapshot deadline parameter"
    assert "#" + method["id"] + ".parameter.deadline" in set(map(unquote, method_page.parameter_links)), "signature deadline link"
    assert ORIGIN + SELECTED + "reference/" + symbols[r"LibTmux\Snapshot"]["slug"] + "/" in targets(method_page, method_url)
    assert any("reference/sources/" + method["source"]["file"] + "/" in dest and "#L" in dest for dest in targets(method_page, method_url)), "snapshot source link"
    # Substituting another real page can leave every href valid while changing the contract.
    assert method["source"]["file"] == "src/ReadsSnapshots.php"
    send = symbols[r"LibTmux\PaneTarget::sendText"]
    send_url = SELECTED + "reference/" + send["slug"] + "/"
    send_links = targets(parsed_page(as_file(send_url)), send_url)
    for type_name in ("string", "callable", "void"):
        assert f"https://www.php.net/manual/en/language.types.{type_name}.php" in send_links, type_name
    one = symbols[r"LibTmux\Query\Selection::one"]
    active = SELECTED + "reference/" + one["slug"] + "/"
    target = SELECTED + "reference/" + symbols[r"LibTmux\Exception\NoMatchException"]["slug"] + "/"
    alias = SELECTED + "reference/" + symbols[r"LibTmux\Exception\MultipleMatchesException"]["slug"] + "/"
    recipe = SELECTED + "reference/sources/examples/select-pane.php/"
    trait_target = SELECTED + "reference/" + symbols[r"LibTmux\Snapshot::paneRows"]["slug"] + "/"
    for owner, route, old, wrong in [
        (one, active, target, target + "missing/"),
        (one, active, target, alias),
        (one, active, recipe, SELECTED + "reference/sources/examples/batch.php/"),
        (method, method_url, trait_target, SELECTED + "reference/" + symbols[r"LibTmux\Snapshot::panes"]["slug"] + "/"),
    ]:
        fixture = Page(as_file(route).read_text())
        assert old in phpdoc_destinations(owner) and old not in missing_doc_links(owner, fixture, route), old
        fixture.doc_links = [wrong if urlsplit(urljoin(ORIGIN + route, url)).path == old else url for url in fixture.doc_links]
        assert old in missing_doc_links(owner, fixture, route), "PHPDoc link substitution escaped the audit"
    fixture = Page(as_file(active).read_text())
    swap = {target: alias, alias: target}
    labels = {name for name, href in fixture.named_doc_links if urlsplit(urljoin(ORIGIN + active, href)).path in swap}
    expected_labels = {r"LibTmux\Exception\NoMatchException", r"LibTmux\Exception\MultipleMatchesException"}
    assert expected_labels <= labels, "both cardinality errors must have an authored declaration link"
    fixture.named_doc_links = [(name, swap.get(urlsplit(urljoin(ORIGIN + active, href)).path, href))
                               for name, href in fixture.named_doc_links]
    assert expected_labels <= set(wrong_named_links(fixture, active)), "swapped cardinality links escaped the audit"
    mutant = method_url + "#deliberately-missing-destination"
    check_link(method_url, "negativeControl", mutant)
    assert mutant in failures["missing local fragment"], "broken destination escaped the audit"
    failures["missing local fragment"].remove(mutant)
    if not failures["missing local fragment"]:
        del failures["missing local fragment"]
    examples = parsed_page(documents / "examples/programs/index.html")
    rendered = {normalize(code) for code in examples.code}
    assert "$ composer require revolt/event-loop:^1" in rendered, "live example dependency"
    recipes = json.loads((source / "examples/recipes.json").read_text())
    cached = json.loads((output / "example-sources.json").read_text())
    for example, stdout in recipes.items():
        name = "examples/" + example
        raw = (source / name).read_text()
        item = cached["php:" + name]
        assert item["revision"] == native["revision"] and item["content"] == raw, name
        if normalize(raw) not in rendered:
            failures["rendered example differs"].add(name)
        if normalize("$ php " + name + "\n" + stdout) not in rendered:
            failures["rendered example output differs"].add(name)

    def check_published(item):
        path, fragments = item
        url = "https://libtmux.org" + path
        req = Request(url, headers={"User-Agent": "libtmux-docs-link-check/1"})
        for attempt in range(2):
            try:
                with urlopen(req, timeout=12) as response:
                    final = urlsplit(response.geturl())
                    assert response.status == 200 and final.hostname in {"libtmux.org", "www.libtmux.org"}
                    body = response.read(16 * 1024 * 1024)
                    if any(fragments):
                        ids = Page(body.decode("utf8")).ids
                        assert all(fragment_ok(ids, fragment) for fragment in fragments)
                    return path, {"status": response.status, "final": final.path, "sha256": hashlib.sha256(body).hexdigest(), "fragments": sorted(fragments)}
            except Exception as exc:
                if attempt == 1:
                    return path, str(exc)

    if os.environ.get("LIBTMUX_DOCS_SKIP_LIVE_PROBES") == "1":
        print(f"Skipped {len(remote)} live cross-port probes (LIBTMUX_DOCS_SKIP_LIVE_PROBES=1).", flush=True)
    else:
        print(f"Checking {len(remote)} distinct published cross-port paths.", flush=True)
        with ThreadPoolExecutor(max_workers=16) as requests:
            for path, result in requests.map(check_published, sorted(remote.items())):
                if isinstance(result, str):
                    failures["unverified public destination"].add(result + " " + path)
                else:
                    published[path] = result
    summary = {"counts": dict(counts), "distinctLocalDestinations": len(local_used), "publishedCrossPort": published,
               "publishedCrossPortSkipped": sorted(remote) if os.environ.get("LIBTMUX_DOCS_SKIP_LIVE_PROBES") == "1" else [],
               "thirdPartyNotProbed": sorted(third_party), "declarations": len(symbols), "fields": len(native["fields"]),
               "recipes": len(recipes), "errors": {k: sorted(v) for k, v in failures.items()}}
    (output / "links.json").write_text(json.dumps(summary, indent=2) + "\n")
    if failures:
        for kind, items in failures.items():
            print(kind, len(items), sorted(items)[:8], file=sys.stderr)
        raise SystemExit(1)
    print(f"Checked {counts['htmlPages']} HTML pages, {len(local_used)} local destinations and {len(published)} published cross-port destinations.")


if __name__ == "__main__":
    if len(sys.argv) != 4:
        raise SystemExit("Usage: audit.py QUALIFICATION_OUTPUT PHP_CHECKOUT SHARED_DOCS_CHECKOUT")
    main(Path(sys.argv[1]).resolve(), Path(sys.argv[2]).resolve(), Path(sys.argv[3]).resolve())

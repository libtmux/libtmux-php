"""Verify a Git ZIP, Composer tar or installed tree against a commit's export rules."""

import argparse
import hashlib
import io
import os
from pathlib import Path, PurePosixPath
import stat
import subprocess
import sys
import tarfile
import zipfile


def manifest(repo, revision):
    def git(*arguments, data=None):
        return subprocess.run(
            ["git", "-c", "core.attributesFile=/dev/null", *arguments], cwd=repo,
            env={**os.environ, "GIT_ATTR_NOSYSTEM": "1"}, input=data,
            stdout=subprocess.PIPE, check=True,
        ).stdout

    files = {}
    for row in git("ls-tree", "-r", "-z", "--full-tree", revision).split(b"\0")[:-1]:
        entry, path = row.split(b"\t", 1)
        mode, kind, oid = entry.decode("ascii").split()
        files[PurePosixPath(os.fsdecode(path))] = mode, kind, oid

    paths = set(files)
    for path in files:
        paths.update(path.parents)
    paths.discard(PurePosixPath("."))
    attributes = git("check-attr", "--source", revision, "-z", "--stdin", "export-ignore",
                     data=b"".join(os.fsencode(path) + b"\0" for path in sorted(paths)))
    fields = iter(attributes.split(b"\0")[:-1])
    ignored = {PurePosixPath(os.fsdecode(path)) for path, _, value in zip(fields, fields, fields, strict=True)
               if value == b"set"}
    exported = {path: (mode, oid) for path, (mode, kind, oid) in files.items()
                if path not in ignored and ignored.isdisjoint(path.parents)}
    return exported, git("rev-parse", "--show-object-format").decode().strip()


def members(source):
    if source.is_dir():
        for directory, dirs, files in os.walk(source, followlinks=False):
            for name in dirs + files:
                path = Path(directory) / name
                st = path.lstat()
                mode = st.st_mode
                relative = path.relative_to(source).as_posix()
                if stat.S_ISLNK(mode):
                    target = os.fsencode(os.readlink(path))
                    yield relative, mode, len(target), io.BytesIO(target)
                elif stat.S_ISREG(mode):
                    with path.open("rb") as stream:
                        yield relative, mode, st.st_size, stream
                else:
                    yield relative, mode, 0, None
    elif zipfile.is_zipfile(source):
        with zipfile.ZipFile(source) as archive:
            for member in archive.infolist():
                mode = member.external_attr >> 16
                if not stat.S_IFMT(mode):
                    mode |= stat.S_IFDIR if member.is_dir() else stat.S_IFREG
                with archive.open(member) as stream:
                    yield member.filename, mode, member.file_size, stream
    else:
        with tarfile.open(source) as archive:
            for member in archive:
                if member.isdir():
                    yield member.name, stat.S_IFDIR, 0, None
                elif member.issym():
                    target = os.fsencode(member.linkname)
                    yield member.name, stat.S_IFLNK, len(target), io.BytesIO(target)
                elif member.isfile():
                    with archive.extractfile(member) as stream:
                        yield member.name, stat.S_IFREG | member.mode, member.size, stream
                else:
                    raise ValueError(f"Unsupported tar member {member.name!r}")


def verify(repo, revision, source, prefix):
    expected, algorithm = manifest(repo, revision)
    if not expected:
        raise ValueError("The commit exports no package files")
    directories = {parent for path in expected for parent in path.parents}
    seen = set()
    for raw_name, mode, size, stream in members(source):
        name = raw_name.removeprefix("./").removesuffix("/")
        if prefix:
            if name == prefix and stat.S_ISDIR(mode):
                continue
            if not name.startswith(prefix + "/"):
                raise ValueError(f"Member outside archive root {prefix!r}: {name!r}")
            name = name[len(prefix) + 1:]
        if name in ("", ".") and stat.S_ISDIR(mode):
            continue
        if any(part in ("", ".", "..") for part in name.split("/")):
            raise ValueError(f"Invalid path {raw_name!r}")
        path = PurePosixPath(name)
        if path in seen:
            raise ValueError(f"Duplicate member {name!r}")
        seen.add(path)
        if path in directories and stat.S_ISDIR(mode):
            continue
        if path not in expected:
            raise ValueError(f"Unexpected package member {name!r}")
        if stat.S_ISLNK(mode):
            actual_mode = "120000"
        elif stat.S_ISREG(mode):
            actual_mode = "100755" if mode & 0o111 else "100644"
        else:
            raise ValueError(f"Unsupported file kind for {name!r}")
        blob = hashlib.new(algorithm, f"blob {size}\0".encode())
        while chunk := stream.read(65536):
            blob.update(chunk)
        if (actual_mode, blob.hexdigest()) != expected[path]:
            raise ValueError(f"Contents or mode differ from Git for {name!r}")
    missing = expected.keys() - seen
    if missing:
        raise ValueError(f"Missing package member {str(min(missing))!r}")
    print(f"Verified {len(expected)} package files in {source.name} against {revision}.")


if __name__ == "__main__":
    cli = argparse.ArgumentParser(description=__doc__)
    cli.add_argument("repo", type=Path)
    cli.add_argument("revision")
    cli.add_argument("source", type=Path)
    cli.add_argument("--prefix", default="", help="directory wrapping the package in a hosted archive")
    args = cli.parse_args()
    try:
        verify(args.repo, args.revision, args.source, args.prefix)
    except ValueError as error:
        sys.exit(str(error))

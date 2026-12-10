#!/usr/bin/env python3
"""Publish the artifacts of one completed repo-local OpenSpec change."""

import argparse
import json
import os
from pathlib import Path
import re
import shutil
import subprocess
from tempfile import TemporaryDirectory
from urllib.parse import urlsplit


GIT_REPOSITORY_ENV = {
    "GIT_ALTERNATE_OBJECT_DIRECTORIES",
    "GIT_COMMON_DIR",
    "GIT_DIR",
    "GIT_GRAFT_FILE",
    "GIT_IMPLICIT_WORK_TREE",
    "GIT_INDEX_FILE",
    "GIT_OBJECT_DIRECTORY",
    "GIT_PREFIX",
    "GIT_REPLACE_REF_BASE",
    "GIT_SHALLOW_FILE",
    "GIT_WORK_TREE",
}


class PublishError(Exception):
    pass


def run(repo, *args, check=True):
    env = {name: value for name, value in os.environ.items() if name not in GIT_REPOSITORY_ENV}
    result = subprocess.run(args, cwd=repo, env=env, capture_output=True, text=True)
    if check and result.returncode:
        detail = re.sub(r"(https?://)[^\s/@]+@", r"\1", result.stderr.strip())
        raise PublishError(detail or f"{args[0]} {args[1]} exited with {result.returncode}.")
    return result


def git(repo, *args, check=True):
    return run(repo, "git", "--literal-pathspecs", *args, check=check)


def github_origin(repo):
    result = git(repo, "remote", "get-url", "--push", "--all", "origin", check=False)
    urls = result.stdout.splitlines()
    if result.returncode or len(urls) != 1:
        raise PublishError("Configure one GitHub push URL for origin.")

    push = github_repository(urls[0])
    fetch = github_repository(git(repo, "remote", "get-url", "origin").stdout.strip())
    if fetch.casefold() != push.casefold():
        raise PublishError("The origin fetch and push URLs must name the same GitHub repository.")
    return f"https://github.com/{push}"


def github_repository(url):
    if url.startswith("git@github.com:"):
        path = url.removeprefix("git@github.com:")
    else:
        parsed = urlsplit(url)
        if parsed.scheme not in {"https", "ssh"} or parsed.hostname != "github.com":
            raise PublishError("The origin URL must point to GitHub.")
        path = parsed.path.strip("/")

    path = path.removesuffix(".git")
    if not re.fullmatch(r"[\w.-]+/[\w.-]+", path):
        raise PublishError("The origin URL must name one GitHub repository.")
    return path


def proposal_paths(repo, change):
    status = json.loads(run(repo, "openspec", "status", "--change", change, "--json").stdout)
    planning_home = status["planningHome"]
    change_root = Path(status["changeRoot"])
    if (planning_home["kind"] != "repo" or planning_home["root"] != str(repo)
            or change_root != repo / "openspec" / "changes" / change):
        raise PublishError("Publication requires a proposal in this repository's openspec/changes directory.")
    if not status["isPlanningComplete"]:
        raise PublishError(f"OpenSpec planning is incomplete for {change}.")
    run(repo, "openspec", "validate", change, "--strict")

    artifacts = status["artifactPaths"]
    files = {Path(path) for artifact in artifacts.values() for path in artifact["existingOutputPaths"]}
    if not files:
        raise PublishError("OpenSpec reported no planning artifacts.")
    files.add(change_root / ".openspec.yaml")
    for path in files:
        if not path.is_relative_to(change_root) or path.resolve() != path or not path.is_file():
            raise PublishError(f"Invalid proposal artifact path: {path}")
    return sorted(str(path.relative_to(repo)) for path in files)


def check_branch(repo, ref):
    default_ref = git(repo, "symbolic-ref", "--quiet", "refs/remotes/origin/HEAD", check=False).stdout.strip()
    if ref == default_ref.replace("refs/remotes/origin/", "refs/heads/", 1):
        raise PublishError("The proposal branch name matches origin's default branch.")
    worktrees = git(repo, "worktree", "list", "--porcelain").stdout.splitlines()
    if f"branch {ref}" in worktrees:
        raise PublishError(f"The proposal branch {ref.removeprefix('refs/heads/')} is checked out in a worktree.")


def changed_paths(output):
    return set(output.rstrip("\0").split("\0")) if output else set()


def check_unpublished_commits(repo, base, paths):
    if not git(repo, "for-each-ref", "--count=1", "refs/remotes/origin").stdout.strip():
        raise PublishError("Fetch origin before publishing a proposal from this repository.")
    allowed = set(paths)
    commits = git(repo, "rev-list", "--parents", base, "--not", "--remotes=origin").stdout.splitlines()
    for line in commits:
        commit, *parents = line.split()
        if len(parents) != 1:
            raise PublishError(f"The proposal branch includes unpublished history at {commit}.")
        delta = git(repo, "diff", "--name-only", "--no-renames", "-z", parents[0], commit)
        if not changed_paths(delta.stdout) <= allowed:
            raise PublishError(f"The proposal branch includes unrelated unpublished files at {commit}.")


def commit_artifacts(repo, change, base, paths):
    with TemporaryDirectory(prefix="openspec-publish-") as temp:
        checkout = Path(temp).resolve() / "checkout"
        git(repo, "worktree", "add", "--quiet", "--detach", str(checkout), base)
        try:
            for path in paths:
                target = checkout / path
                if target.resolve() != target:
                    raise PublishError(f"The proposal branch has a symbolic link at {path}.")
                target.parent.mkdir(parents=True, exist_ok=True)
                shutil.copyfile(repo / path, target)

            git(checkout, "add", "--", *paths)
            staged = changed_paths(git(checkout, "diff", "--cached", "--name-only", "--no-renames", "-z").stdout)
            if not staged:
                return base
            if not staged <= set(paths):
                raise PublishError("The temporary staging area contains files outside the proposal.")

            tree = git(checkout, "write-tree").stdout.strip()
            git(checkout, "commit", "--quiet", "-m", f"docs(openspec): propose {change}")
            commit = git(checkout, "rev-parse", "HEAD").stdout.strip()
            if git(checkout, "rev-parse", "HEAD^{tree}").stdout.strip() != tree:
                raise PublishError("The commit differs from the staged proposal files.")
            return commit
        finally:
            git(repo, "worktree", "remove", "--force", str(checkout))


def publish(repo, change):
    if not re.fullmatch(r"[a-z0-9]+(?:-[a-z0-9]+)*", change) or change in {"main", "master", "trunk"}:
        raise PublishError("Specify an OpenSpec change name in kebab-case, distinct from the default branch.")
    ref = f"refs/heads/{change}"
    url = github_origin(repo)
    paths = proposal_paths(repo, change)
    check_branch(repo, ref)

    head = git(repo, "rev-parse", "HEAD").stdout.strip()
    branch = git(repo, "rev-parse", "--verify", "--quiet", ref, check=False)
    base = branch.stdout.strip() if branch.returncode == 0 else head
    if base != head and not git(repo, "ls-tree", base, "--", paths[0]).stdout:
        raise PublishError(f"The existing branch {change} has a different base and no proposal artifacts.")
    check_unpublished_commits(repo, base, paths)

    commit = commit_artifacts(repo, change, base, paths)
    check_branch(repo, ref)
    if branch.returncode or commit != base:
        old = "0" * len(head) if branch.returncode else base
        git(repo, "update-ref", "-m", f"OpenSpec proposal {change}", ref, commit, old)
    elif git(repo, "rev-parse", ref).stdout.strip() != base:
        raise PublishError(f"The branch {change} changed during publication. Retry with its current state.")

    try:
        git(repo, "push", "--porcelain", "--no-follow-tags", "--recurse-submodules=no", "origin", f"{commit}:{ref}")
    except PublishError as error:
        raise PublishError(f"Local commit {commit} is on {change}. GitHub push failed.\n{error}") from error
    print(f"Published {commit} to {url}/tree/{change}")


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("change", help="completed OpenSpec change name")
    args = parser.parse_args()
    try:
        repo = Path(git(Path.cwd(), "rev-parse", "--show-toplevel").stdout.strip()).resolve()
        publish(repo, args.change)
    except (PublishError, OSError, ValueError, KeyError) as error:
        parser.exit(1, f"{error}\n")


if __name__ == "__main__":
    main()

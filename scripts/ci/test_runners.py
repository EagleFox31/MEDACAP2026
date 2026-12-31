#!/usr/bin/env python3
"""Tests de runners.py : python3 scripts/ci/test_runners.py"""
import tempfile
import unittest
from pathlib import Path

from runners import check

HOSTED = "jobs: {a: {runs-on: ubuntu-latest}}"
OWN = "jobs: {a: {runs-on: [self-hosted, windows]}}"


def run(**files):
    with tempfile.TemporaryDirectory() as root:
        directory = Path(root, ".github", "workflows")
        directory.mkdir(parents=True)
        for name, body in files.items():
            directory.joinpath(f"{name}.yml").write_text(body, encoding="utf-8")
        return check(root)


def call(target):
    return f"jobs: {{a: {{uses: ./.github/workflows/{target}.yml}}}}"


class Runners(unittest.TestCase):
    def test_hosted_on_pull_request(self):
        self.assertEqual(run(pr=f"on: pull_request\n{HOSTED}"), [])

    def test_own_runner_allowed_on_push_and_dispatch(self):
        self.assertEqual(run(deploy=f"on: [push, workflow_dispatch]\n{OWN}"), [])

    def test_own_runner_refused_on_every_untrusted_event(self):
        for on in ("pull_request", "pull_request_target", "issue_comment", "workflow_run"):
            with self.subTest(on=on):
                self.assertEqual(len(run(pr=f"on: {{{on}: null}}\n{OWN}")), 1)

    def test_own_runner_refused_through_nested_workflow_call(self):
        errors = run(
            pr=f"on: pull_request\n{call('mid')}",
            mid=f"on: workflow_call\n{call('leaf')}",
            leaf=f"on: workflow_call\n{OWN}",
        )
        self.assertEqual(len(errors), 1)
        self.assertIn("pr.yml -> mid.yml -> leaf.yml", errors[0])

    def test_anything_not_provably_hosted_is_refused(self):
        for runs_on in ("my-runner", "'${{ vars.RUNNER }}'", "{group: any}", "[ubuntu-latest, gpu]"):
            with self.subTest(runs_on=runs_on):
                self.assertEqual(len(run(pr=f"on: pull_request\njobs: {{a: {{runs-on: {runs_on}}}}}")), 1)

    def test_external_reusable_workflow_is_refused(self):
        body = "on: pull_request\njobs: {a: {uses: o/r/.github/workflows/x.yml@main}}"
        self.assertEqual(len(run(pr=body)), 1)

    def test_this_repository(self):
        self.assertEqual(check(Path(__file__).resolve().parents[2]), [])


if __name__ == "__main__":
    unittest.main()

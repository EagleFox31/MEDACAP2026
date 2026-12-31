#!/usr/bin/env python3
"""CI : un workflow atteignable par une pull request ne doit tourner que sur des runners hébergés par GitHub.

Refus par défaut : est contrôlé tout workflow déclenché par un autre événement que ceux de TRUSTED,
ainsi que tout workflow réutilisable qu'il appelle (workflow_call), directement ou non.
Sont refusés : tout « runs-on » autre qu'un label hébergé (une simple étiquette suffit à désigner un
runner auto-hébergé, même sans « self-hosted »), une expression, un groupe, et tout workflow
réutilisable externe (non vérifiable ici).

Ce contrôle évite une régression. Il ne protège pas d'une PR qui modifierait le contrôle lui-même.
"""
import re
import sys
from pathlib import Path

import yaml

TRUSTED = {"push", "workflow_dispatch", "schedule", "workflow_call"}
HOSTED = re.compile(r"(ubuntu|windows|macos)-(latest|\d+(\.\d+)?)(-arm)?")
LOCAL = "./.github/workflows/"


def events(workflow):
    # YAML 1.1 lit la clé « on » comme le booléen vrai.
    on = workflow.get("on", workflow.get(True))
    return {on} if isinstance(on, str) else set(on or [])


def check(root):
    workflows = {
        path.name: yaml.safe_load(path.read_text(encoding="utf-8")) or {}
        for path in sorted(Path(root, ".github", "workflows").glob("*.y*ml"))
    }
    todo = [(name, name) for name, wf in workflows.items() if events(wf) - TRUSTED]
    seen, errors = set(), []
    while todo:
        name, chain = todo.pop()
        if name in seen:
            continue
        seen.add(name)
        for job_id, job in (workflows[name].get("jobs") or {}).items():
            where = f"{chain}, job {job_id}"
            uses = job.get("uses")
            if uses:
                target = uses[len(LOCAL):] if uses.startswith(LOCAL) else None
                if target in workflows:
                    todo.append((target, f"{chain} -> {target}"))
                else:
                    errors.append(f"{where} : workflow réutilisable non vérifiable ({uses})")
                continue
            runs_on = job.get("runs-on")
            labels = runs_on if isinstance(runs_on, list) else [runs_on]
            if not all(isinstance(label, str) and HOSTED.fullmatch(label) for label in labels):
                errors.append(f"{where} : runs-on {runs_on!r} n'est pas un runner hébergé par GitHub")
    return errors


if __name__ == "__main__":
    # Console Windows : pas d'UTF-8 par défaut.
    sys.stdout.reconfigure(encoding="utf-8")
    problems = check(sys.argv[1] if len(sys.argv) > 1 else ".")
    for problem in problems:
        print(f"::error::{problem}")
    if not problems:
        print("Aucun workflow atteignable par une PR n'utilise un runner non hébergé.")
    sys.exit(1 if problems else 0)

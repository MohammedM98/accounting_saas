#!/usr/bin/env bash
# Prints the next free decision number of docs/decisions.md, counting the main branch's copy too,
# so a step does not take a number another step has already merged.
# check-docs.py refuses a repeated or skipped number, which catches two steps in flight that took the same one.
set -uo pipefail
cd "$(dirname "$0")/.."
main=claude/epic-goodall-vxb26a
git fetch -q origin "$main" 2>/dev/null || echo "next-decision: could not fetch origin/$main, using the local copy" >&2
{ cat docs/decisions.md; git show "origin/$main:docs/decisions.md" 2>/dev/null; } \
  | sed -nE 's/^\| ([0-9]+) \|.*/\1/p' | sort -n | tail -1 | awk '{print $1 + 1}'

# Progress log

The project's memory between sessions (rule in `CLAUDE.md`, "Progress log"). Read the last entries before starting a step. Append one entry when a step finishes, or when a session stops before finishing. Never rewrite an entry.

Entry format:

```
### <step code> — <short name>
- Date: dd/mm/yyyy · Branch: <branch> · PR: #<n>
- Built: <what exists now that did not before>
- Test: <check.sh result, test counts, CI jobs>
- Review: <what /code-review and /ponytail-review found and what was fixed>
- Open: <points for the owner, decisions taken under delegation, items left>
- Next: <the next step code>
```

## State on 3 December 2026 (seed entry)

- **Plan (ST-00 to ST-09):** done. The owner's answers are in `docs/decisions.md`; decisions taken under the owner's delegation are marked there (45 so far).
- **PK-00 Foundation:** 33 of 34 steps merged (PRs #4 to #37). All seven gates passed on commit `e3bcdaf6757eefb2409c78d8609c67baefc4e647`; `/security-review` had no finding; `ponytail-audit` found 5 issues, all fixed. The record is in section 5 of `docs/packages/PK-00.md`. Design approved under the owner's delegation on 30/11/2026: accent ink teal `#1a7569`, typeface IBM Plex Sans Arabic.
- **Open on PK-00:** `PK-00-P8-01` is not ticked because the tag `pk-00` is not on GitHub. Cloud sessions cannot create it (the proxy refuses tag pushes and the refs API). The owner places it by hand on `e3bcdaf…`; the next session that sees the tag ticks `PK-00-P8-01` in a separate commit.
- **PK-01 Companies and sign-in:** `PK-01-P1-01` (contract checked against PK-00's code, SB-05 limits) merged as #38; `PK-01-P2-01` (tables `tenants`, `currencies`) merged as #39; `PK-01-P2-02` in progress.
- **Pace (decision 1):** PK-00 took 4 working days against 1 planned week, about 8.5 steps per working day. The calendar is re-planned after PK-01.
- **Environment notes for every session:** GitHub MCP tools are retired, use `gh api` REST; Composer zips are built from git at the `composer.lock` refs; the app Docker image cannot be built in a session, the CI `stack` job runs the stack; gitleaks 8.21.2 is installed with its checksum checked; CI runs can start several minutes late.
- **Owner to-do:** place the `pk-00` tag; make `checks` and `stack` required checks of the main branch; rent the staging server before PK-02's gates.

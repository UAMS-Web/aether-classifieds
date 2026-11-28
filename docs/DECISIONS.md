# Decision log

The canonical record of **why** this repository is the way it is: the reasoning and the **rejected alternatives** behind decisions that have closed. It is the guard against silently relitigating a settled decision.

**Consult it before acting.** Before proposing a change, reopening a question, or picking an approach, check here first: the path under consideration may already be a decided-and-recorded one, or an explicitly rejected one. If it is, follow the record (or make the case to revisit it); do not quietly re-decide.

**When a seam closes, record the verdict in both places.** Capture the *what*, *why* and rejected alternatives **here** (the cross-ticket index) **and** in the GitHub issue's `## Decision` section (the per-ticket record), keeping the two in sync. This file does not replace the issue tracker, which stays the system of record for a single ticket's status.

See the [`design-decision-forks`](../.claude/rules/design-decision-forks.md) rule for how a fork is surfaced and driven to resolution before its verdict lands here.

## How to add an entry

Oldest first, one entry per closed decision, so **a new entry is appended to the end of the file**. Keep it terse; the issue carries the depth. Each entry is preceded by exactly one blank line, which `scripts/check-decision-log-order.mjs` enforces along with the date order. The file is marked `merge=union` in `.gitattributes`, so two branches that each append an entry merge without a conflict.

```markdown
## YYYY-MM-DD: <short decision title> (<#issue or area>)

**Decision.** <what was decided, in a sentence or two>

**Why.** <the reasoning that settled it>

**Rejected.** <the alternatives considered, and why each lost>

**Companion.** <link to the GitHub issue holding the full reasoning>
```

---

## 2026-11-28: Classifieds is its own add-on (repository setup)

**Decision.** Classified listings live in `uams-web/aether-classifieds`, a separate add-on under the `UAMSWeb\Aether\Classifieds` namespace, started from `UAMS-Web/statamic-addon-template@2b72202`. It carries no synced files (`.agents/`, `.claude/`, `.cursor/`) beyond what the template shipped, and it is MIT licensed, with a `LICENSE` file and `"license": "MIT"` in `composer.json`.

**Why.** The classifieds code is leaving the UAMS site's host application so that it versions, tests and releases on its own, as the other Aether add-ons do. The shared rules and skills reach a repository by onboarding it to the sync in `UAMS-Web/uams-claude-skills`, not by copying a snapshot that goes stale. The MIT license is the one the other Aether add-ons carry, applied ahead of the general decision from UAMS legal in `UAMS-Web/uams-statamic#261`, on Josh's ruling of 2026-11-28.

**Rejected.** Keeping classifieds in the host application: it would keep the code on the site's release cycle and out of reuse. Folding it into another Aether add-on: the content model has no dependency on one, and a shared package would couple their releases. Leaving the license unset until legal decides: the other add-ons already ship MIT, and an unlicensed public repository is not reusable.

**Companion.** `UAMS-Web/uams-statamic#1606`, `UAMS-Web/uams-statamic#1608`, `UAMS-Web/aether-classifieds#1`.

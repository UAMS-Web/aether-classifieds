# Decision log

The canonical record of **why** this repository is the way it is: the reasoning and the **rejected alternatives** behind decisions that have closed. It is the guard against silently reopening a settled decision.

**Consult it before acting.** Before proposing a change, reopening a question, or picking an approach, check here first: the path under consideration may already be a decided-and-recorded one, or an explicitly rejected one. If it is, follow the record (or make the case to revisit it); do not quietly re-decide.

**When a seam closes, record the verdict in both places.** Capture the *what*, *why* and rejected alternatives **here** (the cross-ticket index) **and** in the GitHub issue's `## Decision` section (the per-ticket record), keeping the two in sync. This file does not replace the issue tracker, which stays the system of record for a single ticket's status.

See the [`design-decision-forks`](../.claude/rules/design-decision-forks.md) rule for how a fork is surfaced and driven to resolution before its verdict lands here.

## How to add an entry

Oldest first, one entry per closed decision, so **a new entry is appended to the end of the file**. Keep it terse; the issue carries the depth. Each entry is preceded by exactly one blank line, which `.claude/skills/decision-log/scripts/check-decision-log-order.mjs` enforces along with the date order. The file is marked `merge=union` in `.gitattributes`, so two branches that each append an entry merge without a conflict.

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

## 2026-11-28: What the classifieds move takes, and what it leaves with the host (aether-classifieds#5)

**Decision.** The add-on takes the `classified` collection blueprint, the six board views and the expiry notice view, the nine classes the measurement listed (controller, request, writer, mail, expiry job, computed registrar, `LiveClassifieds` and the two `Support` classes) and the guest-redirect middleware, which only the poster's routes used. Every handle, route name, URL, config key (`classifieds.*`), rate limiter name and scope handle is unchanged. The add-on registers the routes, limiters, scope, computed field and schedule itself. Two config keys are new, `site` (default `inside_classifieds`) and `middleware`, so the add-on carries no host class names or site handles in code. The host keeps the `classifieds` collection and `classified_categories` taxonomy definitions (and the taxonomy blueprint), the site, the images container, and the fieldsets and layout partials the blueprint and views reach by handle.

**Why.** The measurement on `UAMS-Web/uams-statamic#1608` listed nine classes, one blueprint and six views. Of the files that name classifieds, the middleware has no other reader, so leaving it behind would make the add-on's routes depend on a host class. The blueprint reaches host fieldsets by handle, which the page-builder decision keeps for now (`UAMS-Web/aether-page-builder#6`).

**Rejected.** Leaving the middleware in the host and naming it in the add-on's routes: the add-on would not boot without that host class. Moving the `classified_categories` taxonomy blueprint: taxonomies are out of scope for the group moves (`UAMS-Web/uams-statamic#1608`). Requiring the page builder for the two fieldsets: nothing here uses a block or set, and the fieldsets stay with the host.

**Companion.** `UAMS-Web/aether-classifieds#5`, `UAMS-Web/uams-statamic#1618`, `UAMS-Web/uams-statamic#1608`.

## 2026-12-14: The `statamic/cms` floor is `^6.43.2` (aether-classifieds#100)

**Decision.** `composer.json` requires `statamic/cms` `^6.43.2`, in this repository and every other UAMS-Web repository.

**Why.** Decided by the repository owner. `uams-web/patches-statamic-cms` pins an exact 6.43 release and the version in use is on the 6.43 line or later, so the older releases the constraint `^6.35` allowed were not tested.

**Rejected.** Keeping `^6.35`: it promises releases nothing tests.

**Companion.** `UAMS-Web/aether-classifieds#100`.

# Agent guidance

This is the independent `rocketsarenostalgic/wp-branch-updater` Composer library. Keep committed files suitable for public distribution and preserve the `RAN\WPBranchUpdater\V1` production namespace and PSR-4 path alignment.

## Critical: nothing from a local machine goes public

Treat everything on GitHub as public: PR and issue titles and bodies, comments, reviews, commit
messages, branch names, release notes, source, and docs. Editing a post doesn't remove the old text.

- **Never include** a real path from your machine (`/Users/...`, `/home/<name>/...`, `C:\...`,
  `file://...`, a worktree, or a temporary folder), a computer or login name (GitHub usernames are
  fine), a local site's name or URL (plain `localhost` is fine), or a link that only opens on one
  machine (`t3-thread://...`). This includes pasted commands, test output, and screenshots.
- **Write instead** a path inside the repository, or `/path/to/ran-wp-branch-updater` if it has to be absolute.
  To link to a file, use its full `https://github.com/...` address at a commit.
- **Check before you commit or post.** Search the exact text for your home folder, login name, and
  local site names, then run this on it:

  ```sh
  grep -nE '/Users/|/home/|file://|t3-thread:|Local( |%20)Sites|/private/tmp|/var/folders|[A-Za-z]:\\|\.local([^[:alnum:]_-]|$)'
  ```

  Don't go ahead until every match is gone or is a made-up example. Reviewers check the PR's title,
  body, comments, and commit messages as well as the diff.
- **If something is already public,** edit the post, or fix the file in a new commit. Never rewrite
  pushed history. Then tell the owner. Pass this rule on to every agent you brief.

## RAN quality profile

This repository uses the RAN `php-library` quality profile. PHP coding and compatibility ancestry comes from `rocketsarenostalgic/coding-standards` through `RANWordPressLibrary`; the tracked Composer lock binds the published v2.0.0 release
under the `^2.0` development constraint. The additional `RANOwnedMethods`
check covers every shipped declaration, including inherited classes, with no
remaining owned-method migration deferrals. Variable naming covers all shipped
source. A precise `ZipArchive::$numFiles` exception preserves
that external API. `composer test:naming` proves method, property, parameter,
variable and standards enforcement.
Yoda conditions, unused parameters, useless overrides, and reserved parameter names
are enforced; shared `RANWordPress` excludes `WordPress.Security.EscapeOutput.ExceptionNotEscaped`
so throwable payloads are escaped at rendering boundaries. Keep justified callback, promoted-property
and diagnostic exceptions restricted to their annotated lines.

Keep the package's actual contract local: PHP `^8.3`, the `RAN\WPBranchUpdater\V1` namespace, source paths, updater-specific tests, and justified runtime/security exceptions. Do not add a WordPress-version floor unless this package explicitly claims one, and do not copy shared rules back into local configuration.

`composer check` retains strict Composer validation, shared PHPCS/PHPCompatibility,
both level-8 PHPStan profiles, architecture/archive/runner/error-code and release
workflow/classification tests, and the PHP syntax sweep. The root PHPCS ruleset
discovers all first-party PHP. CLI tests and scripts also run through `.phpcs-cli-compat.xml`
with full PHPCompatibility. The analysis file finder must match independent
discovery for production and maintained PHP, including new root and nested files.
`test:analysis-bootstrap` runs the real Composer analysis command against clean
and deliberately invalid copies of shipped production code. Preserve truthful
array-shape contracts and explicit checks at native WordPress boundaries. The
installed no-dev consumer proof is a separate required CI lane.

`composer lint:syntax` is the focused parser sweep; `composer standards` / `composer standards:fix` run PHPCS/PHPCBF; `composer analyze` retains blocking level 8; `composer test` aggregates the existing ordinary tests. Analysis runs both production and maintained profiles; both standards commands apply the common and standalone-compatibility rulesets.

Read [Architecture](docs/architecture.md) and [How a deployment runs](docs/how-a-deployment-runs.md) before changing production structure. Do not create cosmetic symmetry with the release updater where runtime responsibilities differ.

- `BranchDeploymentRunner::run(BranchTarget, BranchHost)` is the stateless-per-call synchronous runner; `BranchTarget` holds immutable target and operation data; `BranchHost` is the single host adapter contract.
- `BranchDeploymentRunner` owns the security-sensitive synchronous sequence and invokes `WordPressCorePackageExecutor` directly. Do not reorder pre-lock preflight, head verification, lock acquisition, locked rechecks, the mutation fence, WordPress Core execution, postcondition verification, cleanup, or terminal reporting.
- Hosts own providers, credentials, admission/deduplication, scheduling/webhooks, attempt persistence, and recovery policy; WordPress Core owns installation.
- Keep shipped source compact under four namespaces: archive custody/validation under `Archive`, the two public interfaces (`BranchHost` and `PreparedPackageArtifact`) under `Contract`, lifecycle orchestration/types under `Runtime`, and WordPress-specific adapters under `WordPress`.
- Move a rule into `rocketsarenostalgic/updater-support` only when it is semantically identical across updater packages, non-trivial, stable, drift-sensitive, and domain-neutral.
- Run `composer check` and the installed no-dev consumer proof before committing runtime or Composer changes. Preserve mutation-fence, custody, durability, terminal outcome, and diagnostic behavior.
- Keep fake transports and executors in development-only test support.
- Before changing release automation or preparing a release, read `RELEASING.md`.
- Every PR needs independent review against its exact base and head SHAs.
- Merging requires explicit owner authorization of the exact PR and merge method.
- Keep credentials, local logs, vendor files, temporary transformation artifacts, and internal planning out of commits.

## Splits and shared code

- A new helper takes values in and returns a result. It never changes its caller's state (by
  reference, callback, or shared mutable object), never takes a flag that selects one caller's
  behavior, and never only forwards a call. Otherwise keep the code together.
- Shared primitives need two shipped packages using them now. Wrap one at most once, and only to add
  behavior it lacks.
- Call a change a reduction only if the total shipped in Booster falls, counting every copy. Work
  that aligns failure behavior may add lines; name the defect or difference it fixes.
- Counting method: `PU-021` in Booster's
  [decision register](https://github.com/RocketsAreNostalgic/ran-booster/blob/main/docs/package-update-orchestration-decision-register.md).

## Pre-implementation LoC budget gate

Before coding any PR projected to exceed **`+100` net production NCLOC** (or **`+400` net test
NCLOC**), **any `perf` change exceeding `+50` net production NCLOC**, or **any work that would
exceed an already-approved feature budget**, stop and obtain explicit maintainer sign-off with
receipts: exact projected prod/test NCLOC delta, why simplifying existing code cannot solve it,
and — for `perf` — a measured before/after benchmark on a representative production setup (e.g.
warm OPcache, not cold-only micro-cases) proving the gain justifies the complexity. Lightweight
spikes and prototypes used to size the change or gather these receipts are allowed before
sign-off; do not open the implementation PR from them until it is given. Once a feature's
projected budget is approved, proceed without re-gating unless implementation exceeds it. Adding
`0` new concrete types never exempts net growth poured into existing files.

## Failure reasons

`Outcome` is a stable closed contract for runner-owned outcomes; reasons and details only refine outcomes. Every detail must go through `BranchFailure::screen_detail()`; never read an exception, `WP_Error`, or provider message into a reason or detail. A new reason is an additive `FailureReason` case and a new row in [docs/failure-reasons.md](docs/failure-reasons.md), with a test through the public runner path. Do not add a reason that carries a path, URL, credential, or digest.

## Development PHP profile

Keep CLI fixtures under the common WordPress-derived formatting and owned naming
rules. Source-local global-prefix exceptions apply only to standalone runners;
precise operation/diagnostic exceptions preserve native fixture behavior. Fixture
wire keys, embedded archive PHP, foreign reflection APIs and deliberate invalid
source strings are contracts, not automatic rename targets. `test:naming` checks
actual PHPCS discovery against independently discovered maintained PHP, a new root-file control and its
excluded negative, comment-only blanket/legacy suppression controls, and both
standalone compatibility roots. Do not recreate syntax-only developer coverage.
Native operation exemptions are exact-code and occurrence-local. Suppression selectors must name the full diagnostic with a reason. Persistent disables are limited to the process-variable prefix code at line 2 in root tests/scripts; owned declarations remain checked. Configuration changes and new reasons require review, not merely green checks.

## Blacksmith AI prohibition

Blacksmith is approved only as GitHub Actions runner infrastructure where a
repository workflow explicitly selects a Blacksmith runner.

- Never invoke, delegate work to, tag, enable, or otherwise use Blacksmith
  [code]smith, `@codesmith-bot`, Blacksmith Autofix, Blacksmith CI Tuning,
  Blacksmith Testbox agents, or any other Blacksmith AI/agent feature.
- Do not trigger "Enable autofix", ask [code]smith to investigate or repair CI,
  or call Blacksmith agent/MCP/CLI/API features that perform AI inference.
- If CI fails, inspect GitHub Actions logs directly and diagnose or fix the
  failure without delegating it to Blacksmith AI.
- This is a cost-control requirement. Do not override it for convenience, CI
  failures, review comments, or suggestions presented by GitHub or Blacksmith
  UI.
- AI tools are tools, not authors: never add Co-Authored-By, Generated with, or any AI/model/agent attribution to commits, PRs, issues, reviews, release notes, or docs.

## Maintained analysis exceptions

`phpstan-maintained.neon` discovers all maintained PHP, including new test and
maintenance-script roots. `test:analysis-bootstrap` proves actual diagnostics in
new root, test and script files, rejects level/scope reductions and new blanket or
case-variant ignores, and checks an unexcepted neighbouring PHPStan API call.
The coverage guard inventories exact source-local analysis ignores. Three lines
use locked PHPStan configuration/file-discovery internals to mirror CLI selection;
these are tooling-version warnings, not semantic error suppressions. No production
analysis ignores remain. Changes to this inventory require review; green checks
alone do not authorize exemptions.

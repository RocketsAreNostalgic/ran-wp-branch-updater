# Agent guidance

This is the independent `rocketsarenostalgic/wp-branch-updater` Composer library. Keep committed
files suitable for public distribution and preserve the `RAN\WPBranchUpdater\V1` production
namespace and PSR-4 path alignment.

## Critical: nothing from a local machine goes public

Treat everything on GitHub as public: PR and issue titles and bodies, comments, reviews, commit
messages, branch names, release notes, source, and docs. Editing a post doesn't remove the old text.

- **Never include** a real path from your machine (`/Users/...`, `/home/<name>/...`, `C:\...`,
  `file://...`, a worktree, or a temporary folder), a computer or login name (GitHub usernames are
  fine), a local site's name or URL (plain `localhost` is fine), or a link that only opens on one
  machine (`t3-thread://...`). This includes pasted commands, test output, and screenshots.
- **Write instead** a path inside the repository, or `/path/to/ran-wp-branch-updater` if it has to
  be absolute. To link to a file, use its full `https://github.com/...` address at a commit.
- **Check before you commit or post.** Search the exact text for your home folder, login name, and
  local site names, then run this on it:

  ```sh
  grep -nE '/Users/|/home/|file://|t3-thread:|Local( |%20)Sites|/private/tmp|/var/folders|[A-Za-z]:\\|\.local([^[:alnum:]_-]|$)'
  ```

  Don't go ahead until every match is gone or is a made-up example. Reviewers check the PR's title,
  body, comments, and commit messages as well as the diff.
- **If something is already public,** edit the post, or fix the file in a new commit. Never rewrite
  pushed history. Then tell the owner. Pass this rule on to every agent you brief.

## RAN quality profile and workflow

This repository uses the RAN `php-library` quality profile via
`rocketsarenostalgic/coding-standards` (`RANWordPressLibrary`, `^2.0` locked to `v2.0.0`). Keep the
package's actual contract local: PHP `^8.3`, `RAN\WPBranchUpdater\V1`, source paths,
updater-specific tests, and justified runtime/security exceptions. Do not add a WordPress-version
floor unless this package explicitly claims one, and do not copy shared rules back into local
configuration.

- **Worktree & checkout hygiene:** Do not create unrequested clones, extra worktrees, or
  stacked/accumulator branches; report unexpected local worktrees or branches without reusing,
  switching to, or deleting them. A PR reviewer may use one temporary `git worktree add --detach`
  outside this repository and any WordPress site tree (no commits or branches) and must remove it
  when done.
- **Local gates:** Run `composer check` (`composer lint:syntax`, `composer standards` /
  `composer standards:fix`, both level-8 `composer analyze` profiles, and `composer test` covering
  architecture, archive, runner, error-code, and release workflow/classification tests) and the
  installed no-dev consumer proof (separate required CI lane) before committing runtime or Composer
  changes.
- **PHPCS and PHPStan policy:** `RANOwnedMethods`, variable naming, Yoda conditions, unused
  parameters, useless overrides, and reserved parameter names apply across all maintained PHP
  (shared `RANWordPress` excludes `WordPress.Security.EscapeOutput.ExceptionNotEscaped` so
  throwables are escaped at rendering boundaries). CLI tests and scripts also run through
  `.phpcs-cli-compat.xml` with full PHPCompatibility. Retain exact occurrence-local suppressions with
  reasons (such as `ZipArchive::$numFiles` and native fixture operations); persistent disables are
  limited to the line-2 process-variable prefix rule in root tests/scripts. `phpstan.neon` (no
  production ignores) and `phpstan-maintained.neon` both block at level 8 and must match
  independent discovery (`test:analysis-bootstrap` and `test:naming`); only the three locked-PHPStan
  internal-API lines in the coverage helper carry local ignores. Configuration or exception changes
  require independent review — green checks alone do not authorize exemptions.
- **Runtime architecture:** Read [Architecture](docs/architecture.md) and
  [How a deployment runs](docs/how-a-deployment-runs.md) before changing production structure. Do
  not create cosmetic symmetry with the release updater where runtime responsibilities differ.
  - `BranchDeploymentRunner::run(BranchTarget, BranchHost)` is the stateless-per-call synchronous
    runner; `BranchTarget` holds immutable target/operation data; `BranchHost` is the single host
    adapter contract.
  - `BranchDeploymentRunner` owns the security-sensitive synchronous sequence and invokes
    `WordPressCorePackageExecutor` directly. Do not reorder pre-lock preflight, head verification,
    lock acquisition, locked rechecks, the mutation fence, WordPress Core execution, postcondition
    verification, cleanup, or terminal reporting.
  - Hosts own providers, credentials, admission/deduplication, scheduling/webhooks, attempt
    persistence, and recovery policy; WordPress Core owns installation. Keep fake transports and
    executors in dev-only test support.
  - Keep shipped source compact under four namespaces (`Archive`, `Contract` for
    `BranchHost`/`PreparedPackageArtifact`, `Runtime`, and `WordPress`). Move a rule into
    `rocketsarenostalgic/updater-support` only when it is semantically identical across updater
    packages, non-trivial, stable, drift-sensitive, and domain-neutral.
- **Merging and releases (Profile A):** Keep credentials, local logs, vendor files, temporary
  artifacts, and internal planning out of commits. Every PR needs independent review against its
  exact base and head SHAs, and **agents never merge without explicit owner authorization** of the
  exact PR and merge method. Prefer **Squash and merge** for ordinary PRs; never rebase-merge.
  `release-please.yml` is a thin caller of the pinned shared organisation Profile A workflow —
  Release Please owns version/changelog/release-PR/tag/release lifecycle, and Release Please PRs
  follow the repository's approved merge policy in `RELEASING.md`.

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

`Outcome` is a stable closed contract for runner-owned outcomes; reasons and details only refine
outcomes. Every detail must go through `BranchFailure::screen_detail()`; never read an exception,
`WP_Error`, or provider message into a reason or detail. A new reason is an additive `FailureReason`
case and a new row in [docs/failure-reasons.md](docs/failure-reasons.md), with a test through the
public runner path. Do not add a reason that carries a path, URL, credential, or digest.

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
- AI tools are tools, not authors: never add Co-Authored-By, Generated with, or any AI/model/agent
  attribution to commits, PRs, issues, reviews, release notes, or docs.

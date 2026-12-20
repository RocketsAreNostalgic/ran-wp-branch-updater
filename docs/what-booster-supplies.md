# What Booster supplies

**Branch updater technical documentation** · Rockets Are Nostalgic

---

This page explains what Booster passes into the branch updater for a deployment, what `BranchHost` must do, and which classes Booster also uses on their own.

Booster implements `BranchHost` for ordinary manual/webhook deployments and for Return to Branch (switching a release-tracked package back to a branch).

## The call Booster makes

Booster builds a `BranchTarget`, passes it with a `BranchHost` into `BranchDeploymentRunner::run()`, and receives an `Outcome` (or a validated host pre-fence string):

```php
<?php

use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentRunner;
use RAN\WPBranchUpdater\V1\Runtime\BranchTarget;

$target = new BranchTarget(
	package_type: 'plugin',
	slug: 'example-plugin',
	operation: 'update',
	subdirectory: null,
	installed_identifier: 'example-plugin/example-plugin.php',
);

$runner  = new BranchDeploymentRunner();
$outcome = $runner->run( $target, $host );
```

`BranchDeploymentRunner` is stateless per call and invokes `WordPressCorePackageExecutor` directly. Optional constructor parameters allow overriding the executor, `.maintenance` path, or target-directory resolver for tests (`WP_PLUGIN_DIR` and `get_theme_root()` are used by default).

## The `BranchHost` contract

`RAN\WPBranchUpdater\V1\Contract\BranchHost` is the single host interface (9 methods). Step numbers match [How a deployment runs](how-a-deployment-runs.md).

| Method | Step | What it must do |
| --- | --- | --- |
| `assert_mutation_allowed(): void` | 1, 14 | Throw `BranchFailure::host_outcome()` (or a `BranchFailure`) if the site can't modify files. |
| `read_target( string $phase ): ?array` | 2, 10, 19, 20 | Read fresh package facts (`identifier`, `version`, `active`), or `null` when absent. `$phase` is `'pre_lock'`, `'locked'`, `'installed'`, or `'restored'`. Throw `BranchFailure::host_outcome()` in `'pre_lock'`/`'locked'` (or return `null` / throw in `'installed'`) if target ownership or presence violates host policy. |
| `acquire_archive(): PreparedArchive` | 3 | Download and validate the ZIP via `PreparedArchive::download_and_validate()` and return that exact `PreparedArchive` (never clone it). |
| `record_resolved_ref( string $ref ): void` | 7 | Persist the resolved commit SHA before verifying current head; throw `BranchFailure::ambiguous( FailureReason::DURABILITY_UNCERTAIN )` if recording fails. |
| `verify_current_head(): void` | 8 | Confirm on the Git host that the branch head or commit is still valid. |
| `with_lock( callable $operation ): mixed` | 9–21 | Hold `auto_updater.lock` around `$operation` (typically via `WordPressUpdaterLock::run()`) and release it in `finally`. |
| `mark_mutation_started(): void` | 16 | Record the mutation fence before WordPress writes files. Throw `BranchFailure::ambiguous( FailureReason::DURABILITY_UNCERTAIN )` on persistence failure. |
| `adopt_managed( string $identifier ): bool` | 19 | Save Booster's management record for a newly installed package; return `false` to fail with `Outcome::PERSISTENCE_UNCERTAIN` (`FailureReason::ADOPT_FAILED`). |
| `finish( Outcome\|string $outcome, ?FailureReason $reason, ?string $detail, bool $cleanup_failed ): void` | 21 | Record the terminal outcome, structured failure reason, screened detail, and cleanup status. |

Pre-fence host checks (`assert_mutation_allowed()`, `read_target('pre_lock'|'locked')`, `acquire_archive()`, `verify_current_head()`) may throw `BranchFailure::host_outcome( $code, $reason, $detail, $previous )` to report a Booster-specific pre-fence outcome code (matching `/\A[a-z][a-z0-9_]{0,63}\z/`). Runner-owned codes are normalized back to the closed `Outcome` enum.

## `BranchTarget` fields

`BranchTarget` validates every field on construction and throws `InvalidArgumentException` if any invariant fails:

| Field | Default | Rule |
| --- | --- | --- |
| `package_type` | Required | `'plugin'` or `'theme'`. |
| `slug` | Required | Folder name up to 191 bytes: starts with an ASCII letter or digit, uses ASCII letters, digits, dots, underscores, or hyphens, no trailing dot or Windows reserved name; case kept. |
| `operation` | `'update'` | `'update'` or `'install'`. New installs stay inactive. |
| `subdirectory` | `null` | Optional safe relative subfolder inside the repository. |
| `installed_identifier` | `null` | Existing plugin `folder/file.php` (single `/`, lowercase `.php`, `<= 191` bytes, folder matching `slug`) or theme folder matching `slug`; required on updates; optional and unused by archive identity on installs. |
| `expected_identifier` | `null` | Exact plugin `folder/file.php` or theme folder (same identifier guards); installs only. |
| `selected_commit` | `null` | Lowercase 40- or 64-character hex commit SHA for pinning or rollback. |
| `allow_downgrade` | `false` | Allows an older version only when `selected_commit` is also set (`allow_downgrade: true` with `selected_commit: null` throws `InvalidArgumentException`). |

## Going back to one exact commit

Ordinary runs refuse older versions with `Outcome::DOWNGRADE_BLOCKED`, even when `selected_commit` is set. For an intentional rollback, set both `selected_commit` (lowercase 40- or 64-character hex) and `allow_downgrade: true`.

The runner skips the version-downgrade check and requires the downloaded ZIP's `resolved_ref` to match `selected_commit`. Booster handles administrator confirmation, leaves `allow_downgrade` false on automatic runs, and keeps tracking the configured branch afterward. Database rollbacks are separate.

## Protecting version-controlled checkouts

The runner unconditionally stops with `Outcome::POLICY_BLOCKED` (`FailureReason::TARGET_IS_WORKING_COPY`) if the target folder directly contains `.git`, `.svn`, `.hg`, or `.bzr` (file, folder, symlink, or broken link). Parent folders and Composer files don't trigger it. There is no override flag.

## Classes Booster uses by themselves

- `WordPressCorePackageExecutor` (with `PreparedPackageArtifact`): installs Booster extensions, and installs or connects packages from published releases.
- `WordPressUpdaterLock`: extended by Booster to record which operation holds `auto_updater.lock` during deployments, removals, release switches, and extension installs (using `token_timestamp()`, `is_live_token()`, and `protected read_lock_value()`).
- `PreparedArchive`: downloads and checks a branch ZIP to preview Return to Branch without changing installed files.
- `Outcome`, `BranchFailure`, and `FailureReason`: classifies and stores why a deployment or preview failed in Booster's activity log, error logs, and support reports.

## Where next

- [How a deployment runs](how-a-deployment-runs.md): steps 1 through 21 and how the lock works.
- [ZIP checks](zip-checks.md): what a branch ZIP must contain to pass step 3.
- [Failure reasons](failure-reasons.md): outcomes, thrown errors, and how to read failure reasons.

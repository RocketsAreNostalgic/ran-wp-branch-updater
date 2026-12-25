# What Booster supplies

**Branch updater technical documentation** · Rockets Are Nostalgic

---

This page explains what Booster passes into the branch updater for a deployment, what `BranchHost` must do, and which classes Booster also uses on their own.

Booster implements `BranchHost` for ordinary manual and webhook deployments, and for Return to Branch (switching a release-tracked package back to a branch).

If you're updating a plugin or theme on one site you manage yourself and don't need a custom `BranchHost`, see [Deploying on your own site](deploying-on-your-own-site.md) for `BranchDeploymentRunner::deploy_plugin()` and `BranchDeploymentRunner::deploy_theme()`.

## The call Booster makes

Booster builds a `BranchTarget`, passes it with a `BranchHost` into `BranchDeploymentRunner::run()`, and gets back an `Outcome` (or a Booster-specific code if a check stops the run before files can change):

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

You can reuse the same `BranchDeploymentRunner` across deployments; each call to `run()` keeps its own state.

## The `BranchHost` contract

`RAN\WPBranchUpdater\V1\Contract\BranchHost` is the single interface Booster implements. Step numbers match [How a deployment runs](how-a-deployment-runs.md).

| Method | Step | What it must do |
| --- | --- | --- |
| `assert_mutation_allowed()` | 1, 14 | Throw if the site can't modify files. |
| `read_target( string $phase )` | 2, 10, 19, 20 | Read fresh package facts (`identifier`, `version`, `active` for the current site, and optional `network_active` for the current network on Multisite — other subsites aren't inspected), or `null` when absent. Return `network_active` in every phase or in none; reporting it only sometimes counts as a change. |
| `acquire_archive()` | 3 | Download and check the ZIP with `PreparedArchive::download_and_validate()` and return that exact object. |
| `record_resolved_ref( string $ref )` | 7 | Save the resolved commit SHA before checking the branch head. |
| `verify_current_head()` | 8 | Confirm on the Git host that the branch head or commit is still valid. |
| `with_lock( callable $operation )` | 9–21 | Hold `auto_updater.lock` around `$operation` (usually via `WordPressUpdaterLock::run()`, which automatically keeps the lock on failed temporary-backup restoration) and release it in `finally` otherwise. A custom host managing the lock itself can call `WordPressUpdaterLock::clear_retained_lock()` right after acquiring, register its shutdown fallback after priority `9` (such as `PHP_INT_MAX`, after `WordPressCorePackageExecutor`'s priority-9 crash recovery), and check `WordPressUpdaterLock::take_retained_lock()` to honor failed restores on both normal return and fatal shutdown. Reading `take_retained_lock()` clears the signal, so only one path may read it: disarm and remove the shutdown fallback before `finally` checks. |
| `mark_mutation_started()` | 16 | Record that file changes are about to begin. |
| `adopt_managed( string $identifier )` | 19 | Save Booster's management record for a new install; return `false` if saving fails cleanly. |
| `finish( $outcome, $reason, $detail, $cleanup_failed )` | 21 | Record the final outcome, failure reason, screened detail, and whether ZIP cleanup failed. |

**How methods refuse a run.** Any method called in steps 1 to 16 can throw `BranchFailure::host_outcome()` with its own code, such as `site_read_only`. The code must match `/\A[a-z][a-z0-9_]{0,63}\z/`. `run()` returns that code, or the matching `Outcome` case if there is one. Other exceptions return the step's default outcome, except `archive_custody_changed`, which always returns `archive_integrity_failed`.

**When the result is uncertain.** If `record_resolved_ref()` or `mark_mutation_started()` can't tell whether its record was saved, throw `BranchFailure::ambiguous( FailureReason::DURABILITY_UNCERTAIN )`. `with_lock()` does the same for lock errors, with `LOCK_STORAGE` or `LOCK_RELEASE`. `run()` throws these errors instead of returning an outcome, whichever step they come from.

**`read_target()` phases.** `$phase` is `'pre_lock'`, `'locked'`, `'installed'`, or `'restored'`. Throw in `'pre_lock'` or `'locked'` to block a run (such as a new install Booster already manages). In `'installed'`, also check that Booster still manages an updated package. Returning `null` ends as `persistence_uncertain` (`baseline_unreadable`), and an ordinary error ends as `interrupted`. In `'restored'` (after WordPress fails to replace an installed package), `null` or an ordinary error ends as `restoration_uncertain` (`baseline_unreadable`).

**Preparing a ZIP.** Never clone the `PreparedArchive` from `acquire_archive()`: cleaning one copy breaks checks on the other. The `$acquire` callback passed to `PreparedArchive::download_and_validate()` must write into the empty file it's given. If it replaces that file, for example by renaming another file over it, the ZIP is refused with `archive_custody_changed` (detail `identity`). The replacement stays on disk, because the package deletes only files it created, so `$cleanup_failed` is `true` as well.

## `BranchTarget` fields

`BranchTarget` validates every field when constructed and throws `InvalidArgumentException` if any rule fails:

| Field | Default | Rule |
| --- | --- | --- |
| `package_type` | Required | `'plugin'` or `'theme'`. |
| `slug` | Required | Folder name up to 191 bytes: starts with an ASCII letter or digit, uses ASCII letters, digits, dots, underscores, or hyphens, no trailing dot or Windows reserved name; case kept. |
| `operation` | `'update'` | `'update'` or `'install'`. New installs stay inactive. |
| `subdirectory` | `null` | Optional safe relative subfolder inside the repository. |
| `installed_identifier` | `null` | Existing plugin `folder/file.php` (single `/`, lowercase `.php`) or theme folder, up to 191 bytes, with folder matching `slug`; required on updates. |
| `expected_identifier` | `null` | Exact plugin `folder/file.php` or theme folder (same rules as above); installs only. |
| `selected_commit` | `null` | Lowercase 40- or 64-character hex commit SHA for pinning or rollback. |
| `allow_downgrade` | `false` | Allows an older version only when `selected_commit` is also set. |
| `allow_parent_vcs_checkout` | `false` | Allows a deployment when a folder above the target, or WordPress's own folder, holds `.git`, `.svn`, `.hg`, or `.bzr`. A marker inside the target folder always stops it. |

## Going back to one exact commit

Ordinary runs refuse older versions with `downgrade_blocked`, even when `selected_commit` is set. Version comparison ignores an optional leading `v` and `+build` metadata, zero-pads numeric cores (`1.2` equals `1.2.0`), ranks any prerelease or suffix (such as `-pre.1`, `-1`, or `p1`) below its release, ranks `dev` and `nightly` below other labels, and compares numeric segments numerically (so `beta10` is newer than `beta9`). For an intentional rollback, set both `selected_commit` (a 40- or 64-character lowercase hex commit) and `allow_downgrade: true`.

The runner skips the downgrade check and requires the ZIP's `resolved_ref` to match `selected_commit`. Booster handles administrator confirmation, leaves `allow_downgrade` false on automatic runs, and keeps tracking the configured branch afterward. Database rollbacks are separate.

## Protecting version-controlled checkouts

The runner always stops with `policy_blocked` (`target_is_working_copy`) if the target folder directly contains `.git`, `.svn`, `.hg`, or `.bzr` (file, folder, symlink, or broken link). There is no override.

If an ancestor folder above the target (or WordPress's root folder) contains one of those markers, the runner also stops by default with `policy_blocked` (`parent_vcs_checkout`). Sites intentionally managed under a parent repository can opt in by setting `allow_parent_vcs_checkout: true` on `BranchTarget` (or `BranchDeploymentOptions`). The deployment then changes files inside that checkout, so Git may show them as uncommitted changes, and a later checkout or reset there can undo the deployment. Composer files don't trigger either check.

## Classes Booster uses by themselves

- `WordPressCorePackageExecutor` (with `PreparedPackageArtifact`): installs Booster extensions, and installs or connects packages from published releases.
- `WordPressUpdaterLock`: extended by Booster to record which operation holds `auto_updater.lock` during deployments, removals, release switches, and extension installs (using `token_timestamp()`, `is_live_token()`, and `protected read_lock_value()`, with `clear_retained_lock()` and `take_retained_lock()` also available to custom `with_lock()` adapters).
- `PreparedArchive`: downloads and checks a branch ZIP to preview Return to Branch without changing installed files.
- `Outcome`, `BranchFailure`, and `FailureReason`: classifies and stores why a deployment or preview failed in Booster's activity log, error logs, and support reports.

## Where next

- [How a deployment runs](how-a-deployment-runs.md): steps 1 through 21 and how the lock works.
- [ZIP checks](zip-checks.md): what a branch ZIP must contain to pass step 3.
- [Failure reasons](failure-reasons.md): outcomes, thrown errors, and how to read failure reasons.
- [Deploying on your own site](deploying-on-your-own-site.md): using `deploy_plugin()` and `deploy_theme()` on one site you manage yourself without implementing `BranchHost`.

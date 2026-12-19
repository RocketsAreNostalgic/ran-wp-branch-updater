# What Booster supplies

**Branch updater technical documentation** · Rockets Are Nostalgic

---

This page explains what Booster passes into the branch updater for a deployment, what each part must do, and which classes Booster also uses on their own.

Booster has two adapters: `AdmittedBranchHostAdapter` for ordinary manual and webhook deployments, and `ReturnToBranchHostAdapter` for Return to Branch (switching a release-tracked package back to a branch).

## The call Booster makes

Booster builds a declaration, passes its adapter into `BranchUpdater::for_admitted_attempt()`, and calls `deploy()`:

```php
<?php

use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentDeclaration;
use RAN\WPBranchUpdater\V1\Runtime\BranchUpdater;

$declaration = new BranchDeploymentDeclaration(
	attempt_id: '42',
	package_type: 'plugin',
	slug: 'example-plugin',
	repository: 'acme/example-plugin',
	repository_id: '123456789',
	branch: 'main',
	expected_head: null,
	operation: 'update',
	subdirectory: null,
	installed_identifier: 'example-plugin/example-plugin.php',
);

// $host is one of the two adapters above. It supplies all five parts.
$deployment = BranchUpdater::for_admitted_attempt( $declaration, $host, $host, $host, $host, $host );
$outcome    = $deployment->deploy();
```

The declaration says everything about the run, so `deploy()` takes no arguments.

Booster also checks `BranchUpdater::ADMITTED_API_VERSION`, now `5`, and refuses some deployments if it doesn't recognize the number. Raise it when a change here means Booster has to change too, not when you only add something, such as a new failure reason.

## The five parts Booster implements

Both adapters implement all five interfaces from `RAN\WPBranchUpdater\V1\Contract`. Step numbers match [How a deployment runs](how-a-deployment-runs.md).

### Record the attempt

`AdmittedAttemptJournal` saves attempt progress; Booster's main adapter writes to the database, while Return to Branch tracks it in memory.

| Method | Step | What it must do |
| --- | --- | --- |
| `record_resolved_ref()` | 7 | Save the resolved commit SHA. |
| `mark_mutation_started()` | 16 | Record that file changes are starting. |
| `finish()` | 21 | Save the final outcome code. |
| `finish_with_reason()` | 21 | Optional subtype (`AdmittedAttemptReasonJournal`) called when a failure reason exists. |

### Get the ZIP

`AdmittedArchiveSource` downloads and checks the ZIP; both adapters delegate this to `BranchArchiveTransfer`.

| Method | Step | What it must do |
| --- | --- | --- |
| `prepare()` | 3 | Download the ZIP within `maximum_artifact_bytes`, validate it, and return that `PreparedArchive`. |
| `verify_current_head()` | 8 | Confirm on the Git host that the branch head or commit is still valid. |

Reuse the exact `PreparedArchive` from `prepare()` in steps 6, 14, and 17. Don't clone it, or cleaning one copy breaks checks on the other.

### Describe the site

`AdmittedTargetFacts` gives the runner fresh site and package state from both adapters.

| Method | Step | What it must do |
| --- | --- | --- |
| `assert_mutation_allowed()` | 1, 14 | Throw if the site can't change files. |
| `frozen_target()` | 2, 10 | Return installed identifier, version, and active state, or `null` on installs. |
| `maintenance_active()` | 13, 18 | Report whether `.maintenance` exists. |
| `target_directory()` | 15, 20 | Return the exact target folder, even when absent. |
| `recheck_managed()` | 19 | Confirm an updated package still matches Booster's record. |
| `installed()` | 19 | Read identifier, version, and active state after WordPress succeeds. |
| `adopt()` | 19 | Save Booster's management record for a new install. |
| `baseline_now()` | 20 | Re-read the package after a failed update to check if it's intact. |

### Install the files

`AdmittedPackageExecutor` runs WordPress; both adapters delegate to `WordPressCorePackageExecutor`.

| Method | Step | What it must do |
| --- | --- | --- |
| `preflight()` | 6, 14 | Confirm the local ZIP hasn't changed, and a child theme's parent is installed. |
| `execute()` | 17 | Run WordPress and return `CorePackageExecutionResult`. |

### Hold the lock

`MutationLock` holds the update lock; Booster's main adapter wraps `WordPressUpdaterLock` (delaying unlock until shutdown on a pending backup restore), while Return to Branch verifies an existing lock.

| Method | Step | What it must do |
| --- | --- | --- |
| `run()` | 9–21 | Hold `auto_updater.lock` around the callback and release it in `finally`. |

## Declaration fields

`BranchDeploymentDeclaration` throws `RuntimeException` if any field breaks these rules:

| Field | Default | Rule |
| --- | --- | --- |
| `attempt_id` | Required | Non-empty attempt key for Booster's log. |
| `package_type` | Required | `'plugin'` or `'theme'`. |
| `slug` | Required | Folder name up to 191 bytes: starts with an ASCII letter or digit, uses letters, digits, dots, underscores, or hyphens, no trailing dot or Windows reserved name; case kept. |
| `repository` | Required | Non-empty repository locator, such as `owner/repo`. |
| `repository_id` | Required | Non-empty stable provider repository ID. |
| `branch` | Required | Non-empty tracking branch name. |
| `expected_head` | Required | Expected webhook commit, or `null`; must be `null` with `selected_commit`. |
| `operation` | `'update'` | `'update'` or `'install'`. New installs stay inactive. |
| `subdirectory` | `null` | Optional safe relative subfolder inside the repository. |
| `installed_identifier` | `null` | Existing plugin `folder/file.php` or theme folder; required on updates. The folder must match `slug`. |
| `selected_commit` | `null` | Lowercase 40- or 64-character hex commit for a confirmed rollback. |
| `expected_identifier` | `null` | Exact plugin `folder/file.php` or theme folder up to 191 bytes; installs only. |
| `allow_working_copy` | `false` | Set `true` to allow overwriting a version-controlled folder. |

## Going back to one exact commit

Ordinary runs refuse older versions with `downgrade_blocked`, even with `expected_head` set. For an intentional rollback, set `selected_commit` to a 40- or 64-character lowercase hex commit and pass `expected_head: null`.

The runner skips the downgrade check and requires the ZIP to match that commit. Booster handles administrator confirmation, leaves it unset on automatic runs, and keeps tracking `branch` afterward. Database rollbacks are separate.

## Allowing a working copy

The runner stops with `policy_blocked` if the target folder directly contains `.git`, `.svn`, `.hg`, or `.bzr` (file, folder, symlink, or broken link). Parent folders and Composer files don't trigger it. Set `allow_working_copy` to `true` to override it for one run.

## Classes Booster uses by themselves

- `WordPressCorePackageExecutor` (with `PreparedPackageArtifact`): installs Booster extensions, and installs or connects packages from published releases.
- `WordPressUpdaterLock`: extended by Booster to record which operation holds `auto_updater.lock` during deployments, removals, release switches, and extension installs.
- `PreparedArchive` (with `ArchiveOffer`): downloads and checks a branch ZIP to preview Return to Branch without changing installed files.
- `FailureReason` and `AdmittedFailureReason`: classifies and stores why a deployment or preview failed in Booster's activity log, error logs, and support reports.

## Where next

- [How a deployment runs](how-a-deployment-runs.md): steps 1 through 21 and how the lock works.
- [ZIP checks](zip-checks.md): what a branch ZIP must contain to pass step 3.
- [Failure reasons](failure-reasons.md): outcomes, thrown errors, and how to read failure reasons.

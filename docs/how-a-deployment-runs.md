# How a deployment runs

**Branch updater technical documentation** · Rockets Are Nostalgic

---

This page walks through what happens during a branch deployment, when files on disk can change, and how the update lock keeps deployments from colliding.

## When files may have changed

The plugin or theme isn't touched during steps 1 to 15. From step 16 (`mark_mutation_started()`) on, assume its files may have changed, even if an error stops the run. **Never retry automatically after an uncertain result.** Look at the site first, so you don't hide a half-finished install.

## Step-by-step order

Several checks run before the lock and again after taking it, because the site or the branch can change in between. `BranchDeploymentRunner` is stateless per call and invokes `WordPressCorePackageExecutor` directly. See [Failure reasons](failure-reasons.md) for what each outcome and reason means.

### Before the lock

| Step | What happens | If it fails |
| --- | --- | --- |
| 1 | `assert_mutation_allowed()` confirms this site can modify files. | `policy_blocked` or a host pre-fence code |
| 2 | `read_target('pre_lock')` reads what's installed now. | `policy_blocked` or a host pre-fence code |
| 3 | `acquire_archive()` downloads the ZIP and validates it in one pass (hashing the file once and extracting headers, `Requires PHP`, and `Template`). | `archive_download_failed`, `archive_integrity_failed`, or a host pre-fence code |
| 4 | If `selected_commit` was requested, confirm `PreparedArchive::$resolved_ref` matches it. | `provider_failed` (`ref_mismatch`) |
| 5 | Block older versions unless `allow_downgrade` is true (with `selected_commit`). | `downgrade_blocked` |
| 6 | Direct pre-lock preflight via `WordPressCorePackageExecutor::preflight()`: O(1) stat identity check on the local ZIP, and child-theme parent availability (`Template`). Missing parent themes fail here before the lock or mutation fence. | `preflight_failed` or `archive_integrity_failed` |
| 7 | `record_resolved_ref()` saves the resolved commit in Booster's attempt record. | Throws ambiguous `BranchFailure` (`durability_uncertain`) |
| 8 | `verify_current_head()` asks the Git host to confirm the branch head or commit is still valid. | `provider_failed` or a host pre-fence code |

### Under the lock

| Step | What happens | If it fails |
| --- | --- | --- |
| 9 | `with_lock()` takes WordPress's update lock so no other update runs alongside this one. | `lock_unavailable` or throws ambiguous `BranchFailure` (`lock_storage`) |
| 10 | `read_target('locked')` reads fresh target facts and lets the host enforce locked target/managed policy. | `policy_blocked` or a host pre-fence code |
| 11 | Repeat the downgrade check against the fresh installed version. | `downgrade_blocked` |
| 12 | `assert_stat_unchanged()` confirms the local ZIP's O(1) file identity hasn't changed on disk since step 3. | `archive_integrity_failed` (`archive_custody_changed`) |
| 13 | Stop if WordPress's `.maintenance` file already exists. | `deployment_maintenance_active` (`preflight_maintenance_active`) |
| 14 | Repeat `assert_mutation_allowed()` and `WordPressCorePackageExecutor::preflight()`. | `policy_blocked`, `preflight_failed`, or `archive_integrity_failed` |
| 15 | Stop unconditionally if the target folder directly holds `.git`, `.svn`, `.hg`, or `.bzr`. | `policy_blocked` (`target_is_working_copy`) |
| 16 | `mark_mutation_started()` records that file changes are about to begin. | `lock_unavailable` if the lock was lost, or throws ambiguous `BranchFailure` |
| 17 | Hand the ZIP to `WordPressCorePackageExecutor`: the `upgrader_pre_download` handoff runs the full SHA-256 `assert_unchanged()` check (the second and final hash on POSIX), catching any in-place tamper before WordPress unpacks. | Continues to step 18, or `interrupted` on an error |

### After WordPress runs

An unexpected error in steps 18 to 20 ends as `Outcome::INTERRUPTED`.

| Step | What happens | If it fails |
| --- | --- | --- |
| 18 | Check that WordPress didn't leave `.maintenance` behind. | `maintenance_remaining` |
| 19 | On success, `read_target('installed')` verifies identifier, version, and active state (and lets the host recheck managed state on updates, calling `adopt_managed()` on installs). | `installed_version_mismatch`, `activation_state_changed`, or `persistence_uncertain` |
| 20 | On failure, `read_target('restored')` confirms the previous package is intact or the install folder is still missing. Non-ambiguous read throws map to `restoration_uncertain` (`baseline_unreadable`). | `upgrader_failed` if WordPress clearly failed and prior state is confirmed intact; otherwise `restoration_uncertain` |
| 21 | Delete the temporary ZIP, release the lock, and call `finish()` with outcome, reason, screened detail, and cleanup status. | Throws ambiguous `BranchFailure` (preserving `cleanup_failed` if ZIP deletion also failed) |

If deleting the temporary ZIP fails in step 21, `finish()` receives `cleanup_failed: true` without replacing `Outcome::DEPLOYED` or a primary failure reason (using `FailureReason::CLEANUP_ALSO_FAILED` only when no primary reason existed).

## How the lock works

The update lock (`WordPressUpdaterLock`) makes sure only one package change runs at a time, using the same `auto_updater.lock` option WordPress uses for automatic updates. Multisite is not supported at this time.

A lock expires after one hour (`3600` seconds). When `acquire()` finds an expired lock with a valid timestamp, it reclaims it; an unexpired or malformed lock is never reclaimed. Lock storage and lock release failures throw `BranchFailure::ambiguous()` (`LOCK_STORAGE` / `LOCK_RELEASE`).

Subclasses (such as Booster's metadata-bearing lock) can inspect lock rows using `WordPressUpdaterLock::token_timestamp()`, `WordPressUpdaterLock::is_live_token()`, and `protected read_lock_value()`.

WordPress Core's own `WP_Upgrader::create_lock()` deletes expired rows by option name, not value. A racing Core update that saw the expired row first can still delete a lock the branch updater just took. Always call `release()` in `finally` (or use `run()`).

## Where next

- [What Booster supplies](what-booster-supplies.md): `BranchHost` methods and `BranchTarget` rules.
- [ZIP checks](zip-checks.md): what gets a branch ZIP accepted or refused in step 3.
- [Failure reasons](failure-reasons.md): every outcome, thrown error, and failure reason.

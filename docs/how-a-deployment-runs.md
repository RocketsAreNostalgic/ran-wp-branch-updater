# How a deployment runs

**Branch updater technical documentation** · Rockets Are Nostalgic

---

This page walks through what happens during a branch deployment, when files on disk can change, and how the update lock keeps deployments from colliding.

## When files may have changed

The plugin or theme isn't touched during steps 1 to 15. From step 16 on, assume its files may have changed, even if an error stops the run. **Never retry automatically after an uncertain result.** Look at the site first, so you don't hide a half-finished install.

## Step-by-step order

Several checks run before the lock and again after taking it, because the site or the branch can change in between. A deployment runner works only once; calling `deploy()` again throws `RuntimeException`. See [Failure reasons](failure-reasons.md) for what each result code means.

### Before the lock

| Step | What happens | If it fails |
| --- | --- | --- |
| 1 | Confirm this site can modify files. | `policy_blocked` or a Booster code |
| 2 | Read what's installed now. If Booster already manages the package a new install asks for, step 10 refuses it. | `policy_blocked` or a Booster code |
| 3 | Download the ZIP and check that it's safe and valid. | `archive_download_failed`, `archive_integrity_failed`, or a Booster code |
| 4 | If a specific commit was requested, confirm the ZIP came from it. | `provider_failed` |
| 5 | Block older versions, unless a specific commit was requested. | `downgrade_blocked` |
| 6 | Check that the local ZIP is ready for WordPress, and that a child theme's parent is installed. | `preflight_failed` or `archive_integrity_failed` |
| 7 | Save the resolved commit in Booster's attempt record. | Throws a journal error |
| 8 | Ask the Git host to confirm the branch head or commit is still valid. | `provider_failed` or a Booster code |

### Under the lock

| Step | What happens | If it fails |
| --- | --- | --- |
| 9 | Take WordPress's update lock so no other update runs alongside this one. | `lock_unavailable` or throws a lock error |
| 10 | Read what's installed again. Refuse a new install if Booster already manages the package. | `policy_blocked` or a Booster code |
| 11 | Repeat the downgrade check against the fresh installed version. | `downgrade_blocked` |
| 12 | Confirm the local ZIP hasn't changed on disk since step 3. | `archive_integrity_failed` |
| 13 | Stop if WordPress is already in maintenance mode. | `deployment_maintenance_active` |
| 14 | Check again that the site can modify files, and repeat step 6. | `policy_blocked`, `preflight_failed`, or `archive_integrity_failed` |
| 15 | Stop if the target folder is a version-control checkout, unless working copies are allowed. | `policy_blocked` |
| 16 | Record that file changes are about to begin. | `lock_unavailable` if the lock was lost, or throws a journal error |
| 17 | Hand the ZIP to WordPress to install or update the files. | Continues to step 18, or `interrupted` on an error |

### After WordPress runs

An unexpected error in steps 18 to 20 ends as `interrupted`.

| Step | What happens | If it fails |
| --- | --- | --- |
| 18 | Check that WordPress didn't leave maintenance mode turned on. | `maintenance_remaining` |
| 19 | On success, verify the package, version, and active state, and adopt installs. | `installed_version_mismatch`, `activation_state_changed`, or `persistence_uncertain` |
| 20 | On failure, confirm the previous package is intact or the install folder is still missing. | `upgrader_failed` if WordPress clearly failed and that's confirmed; otherwise `restoration_uncertain` |
| 21 | Delete the temporary ZIP, release the lock, and save the outcome. | Throws a lock or journal error |

If deleting the temporary ZIP fails in step 21, the runner records that on `last_reason()` instead of replacing `deployed` or a primary failure.

## How the lock works

The update lock (`WordPressUpdaterLock`) makes sure only one package change runs at a time, using the same `auto_updater.lock` option WordPress uses for automatic updates. Multisite is not supported at this time.

A lock expires after one hour. When `acquire()` finds an expired lock with a valid timestamp, it takes it over; an unexpired or malformed lock is never taken over.

WordPress Core's own `WP_Upgrader::create_lock()` deletes expired rows by option name, not value. A racing Core update that saw the expired row first can still delete a lock the branch updater just took.

Use `try_acquire_without_reclaim()` when you must not steal an interrupted operation's lock. It succeeds only when no row exists and returns `null` if any row is there, even an expired or malformed one. Always call `release()` in `finally`.

## Where next

- [What Booster supplies](what-booster-supplies.md): the five parts Booster passes in and which steps call each method.
- [ZIP checks](zip-checks.md): what gets a branch ZIP accepted or refused in step 3.
- [Failure reasons](failure-reasons.md): every outcome code, thrown error, and failure reason.

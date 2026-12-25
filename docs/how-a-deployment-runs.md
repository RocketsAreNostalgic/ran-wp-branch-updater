# How a deployment runs

**Branch updater technical documentation** · Rockets Are Nostalgic

---

This page walks through what happens during a branch deployment, when files on disk can change, and how the update lock keeps deployments from colliding.

## When files may have changed

The plugin or theme isn't touched during steps 1 to 15. From step 16 on, assume its files may have changed, even if an error stops the run. **Never retry automatically after an uncertain result.** Look at the site first, so you don't hide a half-finished install.

## Step-by-step order

Several checks run before the lock and again after taking it, because the site or the branch can change in between. You can call `run()`, `deploy_plugin()`, or `deploy_theme()` more than once on the same runner; each call keeps its own state. See [Failure reasons](failure-reasons.md) for what each result code means.

The steps below are the ones Booster uses, through `run()`. [`deploy_plugin()` and `deploy_theme()`](deploying-on-your-own-site.md) follow the same order, with four differences:

- **Steps 1 and 14** refuse any switched Multisite blog context (`ms_is_switched()`), any site where WordPress doesn't allow file changes, and any site not using the `direct` filesystem method. A site without the `direct` method stops at step 1 with `preflight_failed` (`filesystem_unsupported`), not `policy_blocked`. They don't check the user's capabilities.
- **Steps 2 and 10** read the installed package from WordPress. Updates stop with `policy_blocked` (`baseline_unreadable`) if the package isn't installed; plugin installs stop with `policy_blocked` (`multiple_plugins`) if the target folder already holds more than one plugin file.
- **Steps 7, 8, and 16** do nothing, and neither does adopting an install in step 19. No attempt is recorded, and the Git host isn't asked.
- **Step 21** returns the outcome, reason, detail, and cleanup result in an array, instead of passing them to Booster.

### Before the lock

| Step | What happens | If it fails |
| --- | --- | --- |
| 1 | Confirm this site can modify files. | `policy_blocked` or a Booster code |
| 2 | Read what's installed now. A new install stops if the package or a folder with its name is already there. Booster can refuse here if site policy blocks the run. | `policy_blocked` or a Booster code |
| 3 | Download the ZIP and check that it's safe and valid. | `archive_download_failed`, `archive_integrity_failed`, or a Booster code |
| 4 | If a specific commit was requested, confirm the ZIP came from it. | `provider_failed` |
| 5 | Block older versions, unless a downgrade to a specific commit was allowed. | `downgrade_blocked` |
| 6 | Check that the local ZIP is ready for WordPress, that WordPress uses the `direct` filesystem method, and that a child theme's parent is installed. | `preflight_failed` or `archive_integrity_failed` |
| 7 | Save the resolved commit in Booster's attempt record. | `preflight_failed`, a Booster code, or throws `BranchFailure` if saving is uncertain |
| 8 | Ask the Git host to confirm the branch head or commit is still valid. | `provider_failed` or a Booster code |

### Under the lock

| Step | What happens | If it fails |
| --- | --- | --- |
| 9 | Take WordPress's update lock, unless WordPress itself is being updated, so no other update runs alongside this one. | `lock_unavailable`, a Booster code, or throws `BranchFailure` on a lock storage error |
| 10 | Read what's installed again, and repeat the check for a new install. Booster can refuse here if site policy blocks the run, such as a new install it already manages. | `policy_blocked` or a Booster code |
| 11 | Repeat the downgrade check against the fresh installed version. | `downgrade_blocked` |
| 12 | Confirm the local ZIP hasn't changed on disk since step 3. | `archive_integrity_failed` |
| 13 | Stop if WordPress is already in active maintenance mode (`.maintenance` less than 10 minutes old, symlinked, or unreadable/malformed; expired `.maintenance` files are ignored). | `deployment_maintenance_active` |
| 14 | Check again that the site can modify files, that `switch_to_blog()` is not active (`ms_is_switched()`), and repeat step 6. | `policy_blocked`, `preflight_failed`, `archive_integrity_failed`, or a Booster code |
| 15 | Work out the target folder's path. Stop if that isn't possible, if the folder itself is a symlink or directly contains `.git`, `.svn`, `.hg`, or `.bzr` (no override), or if a logical or resolved ancestor folder contains one and `allow_parent_vcs_checkout` isn't enabled. | `policy_blocked` |
| 16 | Record that file changes are about to begin. | `lock_unavailable` if the lock was lost, `policy_blocked` or another Booster code, or throws `BranchFailure` if saving is uncertain |
| 17 | Check the ZIP's hash and that `ZipArchive` can be used, then hand it to WordPress's plugin or theme upgrader. WordPress's immediate translation updates are held back during this step. On Multisite, both plugin and theme updates enter network-wide maintenance mode (`.maintenance`) during file replacement so subsite-active packages are protected. If WordPress fails, restore the old files before releasing the lock. | Continues to step 18, or `interrupted` on an error |

**Failed restore during step 17:** If synchronous temporary-backup restoration fails (either on an upgrader error or after another plugin throws), this package deliberately puts the whole site in maintenance mode (which WordPress ignores after 10 minutes), even if the package was inactive, keeps `auto_updater.lock` on purpose for up to an hour when the run uses `WordPressUpdaterLock::run()`, and reports `restoration_uncertain` (`core_wordpress_uncertain` / `temp_backup_restore_failed`) rather than `maintenance_remaining`.

**PHP crash mid-update:** While WordPress runs step 17, disarmed-on-success `shutdown` guards handle abrupt PHP termination or fatal errors by restoring moved temporary backups, clearing `.maintenance`, unlinking the staged ZIP, and releasing `auto_updater.lock` only when restoration succeeds or no live target went missing. If restoration fails on shutdown, this package keeps or turns `.maintenance` back on (ignored by WordPress after 10 minutes, even if the package was inactive) and keeps `auto_updater.lock` on purpose for up to an hour.

**Active plugin updates that crash later:** Because step 17 invokes `Plugin_Upgrader::bulk_upgrade()` / `Theme_Upgrader::upgrade()` directly rather than `WP_Automatic_Updater`, WordPress's 6.6+ post-update loopback scrape and automatic fatal-error rollback do not run: a new active plugin version that installs cleanly and then fatals on a later request stays installed and can be reported as deployed.

### After WordPress runs

An unexpected error in step 18 or 19 ends as `interrupted`. If step 20 can't read the installed package, the run ends as `restoration_uncertain`. At any step, a `BranchFailure` with `$ambiguous` set to `true` is thrown from `run()` instead of returning an outcome.

| Step | What happens | If it fails |
| --- | --- | --- |
| 18 | Check that WordPress didn't leave maintenance mode turned on. | `maintenance_remaining` |
| 19 | On success, verify the package, version, and active state, and adopt installs. | `installed_version_mismatch`, `activation_state_changed`, or `persistence_uncertain` |
| 20 | On failure, check that the previous package still has the same identifier, version, and active state, or that a new install's folder is still missing. | `upgrader_failed` if WordPress reported a clear failure and this check passes; otherwise `restoration_uncertain` |
| 21 | Delete the temporary ZIP, release the lock, and report the outcome through `finish()`. | Throws `BranchFailure` on a lock or durability error, or any error from `finish()` |

If deleting the temporary ZIP fails in step 21, the runner passes `cleanup_failed: true` to `finish()` without replacing `deployed` or a primary failure reason. It reports `cleanup_also_failed` only when there's no other failure reason to report.

## How the lock works

The update lock (`WordPressUpdaterLock`) makes sure only one package change runs at a time, using the same `auto_updater.lock` option WordPress uses for automatic updates. Multisite is not supported at this time, and neither are FTP or SSH filesystem methods (deployments require WordPress's `direct` filesystem method and refuse runs inside an active `switch_to_blog()` stack).

A lock expires after one hour. When `acquire()` finds an expired lock with a valid timestamp, it takes it over; an unexpired or malformed lock is never taken over. Database, cache, and release errors throw `BranchFailure` with `$ambiguous` set to `true` (`lock_storage` or `lock_release`).

`acquire()` also stops while WordPress itself is being updated. It checks WordPress's `core_updater.lock` before and after taking its own lock. A valid Core lock counts as active for 15 minutes (`core_lock_held`); after that it's ignored, but never deleted. A malformed Core lock also stops the run (`core_lock_invalid`).

The lock row lives in the site's own options table. On Multisite, the lock uses one shared row for the whole installation: the one on the main network's main site, where WordPress takes the same lock. On installations with more than one network, it also refuses if the current network's main site holds an active or malformed `core_updater.lock` or `auto_updater.lock`.

Subclasses, such as Booster's own lock wrapper, can inspect stored locks with `token_timestamp()`, `is_live_token()`, and `protected read_lock_value()`.

WordPress Core's own `WP_Upgrader::create_lock()` deletes expired rows by option name, not value. A racing Core update that saw the expired row first can still delete a lock the branch updater just took. Always call `release()` in `finally`, or use `run()`, `deploy_plugin()`, or `deploy_theme()`.

## Where next

- [What Booster supplies](what-booster-supplies.md): `BranchHost` methods and `BranchTarget` fields.
- [ZIP checks](zip-checks.md): what gets a branch ZIP accepted or refused in step 3.
- [Failure reasons](failure-reasons.md): every outcome, thrown error, and failure reason.
- [Deploying on your own site](deploying-on-your-own-site.md): using `deploy_plugin()` and `deploy_theme()` on one site you manage yourself.

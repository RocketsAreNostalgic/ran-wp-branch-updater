# Failure reasons

**Branch updater technical documentation** · Rockets Are Nostalgic

---

This page lists every outcome a deployment can return, the errors it can throw, every failure reason code, and how to display details safely.

## Outcome codes a deployment can return

When a deployment succeeds and passes every check afterward, `BranchDeploymentRunner::run()` returns `Outcome::DEPLOYED` (`deployed`), and `deploy_plugin()` and `deploy_theme()` return it in `$result['outcome']`.

Checks that run before files can change may also return a custom outcome string by throwing `BranchFailure::host_outcome()` with a lowercase code matching `/\A[a-z][a-z0-9_]{0,63}\z/`. If that code matches one of the `Outcome` values below, the runner returns that `Outcome` case instead of a string.

### Nothing changed

| Code (`Outcome` value) | What happened |
| --- | --- |
| `downgrade_blocked` | The ZIP's version is older than installed, and `allow_downgrade` wasn't enabled with a `selected_commit`. |
| `policy_blocked` | A new install's package or folder is already there, the target is a symlink, the target or a parent folder is a version-control checkout (unless `allow_parent_vcs_checkout` is enabled for parent folders), the path to its folder couldn't be worked out, `switch_to_blog()` is active on Multisite (`ms_is_switched()`), or a host policy check failed without a specific code. On `deploy_plugin()` and `deploy_theme()`, this also covers disallowed file modifications, a missing update target, unloaded WordPress plugin or theme APIs (when the direct-filesystem check passes), or a plugin install folder that already holds multiple plugin files. |
| `archive_download_failed` | The ZIP couldn't be downloaded, or didn't pass the [ZIP checks](zip-checks.md). |
| `preflight_failed` | The ZIP or site wasn't ready for WordPress, such as when the site doesn't use the `direct` filesystem method or a child theme's parent isn't installed. |
| `provider_failed` | The ZIP's commit didn't match `selected_commit`, or `verify_current_head()` threw. |
| `lock_unavailable` | The runner couldn't take WordPress's update lock. |
| `archive_integrity_failed` | The local ZIP changed on disk before WordPress could use it. |
| `deployment_maintenance_active` | WordPress's `.maintenance` file was already active before the run (less than 10 minutes old, symlinked, or unreadable/malformed). |
| `upgrader_failed` | WordPress refused, failed, or restored the old version, and prior state is confirmed intact. |

### Files may have changed

Never retry these outcomes automatically; inspect the site first.

| Code (`Outcome` value) | What happened |
| --- | --- |
| `interrupted` | An unexpected error happened after file writes began. |
| `restoration_uncertain` | WordPress returned an uncertain result, temporary-backup restoration failed (which deliberately puts the whole site in maintenance mode for up to 10 minutes, even if the package was inactive, and keeps `auto_updater.lock` for up to an hour when the run uses `WordPressUpdaterLock::run()`), or WordPress failed and prior state couldn't be confirmed. |
| `maintenance_remaining` | WordPress left its `.maintenance` file in place after the run without a reported temporary-backup restoration failure. |
| `installed_version_mismatch` | WordPress succeeded, but the installed `Version` header disagrees with the ZIP. |
| `activation_state_changed` | An update changed active (current site) or network-active/network-allowed (current network) state, or a fresh install ended up active on the current site or newly network-active/network-allowed. Other subsites aren't inspected, so a change on another subsite isn't detected. A theme that was already allowed on the network before a fresh install stays allowed, and doesn't cause this outcome. |
| `persistence_uncertain` | The installed package couldn't be read, its identifier didn't match `expected_identifier`, or `adopt_managed()` returned `false`. |

## Errors a deployment can throw

| Exception | When it's thrown | Files may have changed? |
| --- | --- | --- |
| `BranchFailure` (`$ambiguous` is `true`) | A lock database, cache, or release error (`lock_storage`, `lock_release`) or failed state save (`durability_uncertain`) left the run uncertain. Sets `$cleanup_failed` to `true` if ZIP cleanup also failed. | Maybe |
| Any other `Throwable` | `BranchHost::finish()` threw while saving the final outcome (`run()` only). | Maybe |

`BranchTarget`, `BranchDeploymentOptions`, `PreparedArchive::download_and_validate()`, `BranchDeploymentRunner::deploy_plugin()`, and `BranchDeploymentRunner::deploy_theme()` throw `InvalidArgumentException` for invalid arguments — such as a bad slug or path, an empty commit, an unknown operation, `expected_identifier` on an update, `allow_downgrade: true` without `selected_commit`, an invalid staging directory, or an out-of-range size limit.

## Every `FailureReason` value

A failure reason refines an outcome; it never replaces it.

### The ZIP file

| Reason | What it means | Detail |
| --- | --- | --- |
| `archive_prepare_failed` | The private folder or temporary file for the ZIP couldn't be created, or isn't safe to use. | None |
| `zip_unavailable` | PHP's `ZipArchive` extension isn't loaded. | None |
| `zip_invalid` | The file is missing, unreadable, empty, inconsistent (`ZipArchive::CHECKCONS`), or not a valid ZIP. | None |
| `entry_limit` | The ZIP has over 10,000 entries. | None |
| `entry_invalid` | An entry has invalid metadata, size, or type info. | Entry-type or size rule name, or none |
| `path_unsafe` | A path breaks the path rules or can't be normalized. | Path rule name |
| `path_collision` | Two entries share a path, a file shares a parent folder's path, or a folder matches `subdirectory` only after case or Unicode folding. | None |
| `layout_invalid` | The ZIP is empty, has a loose top-level file, or has more than one top-level folder. | None |
| `entry_unsupported` | An entry is a symlink, special file, volume label, or unsupported origin. | Entry-type rule name |
| `entry_encrypted` | An entry in the ZIP is encrypted. | None |
| `compressed_too_large` | The ZIP exceeds the compressed size limit. | None |
| `expanded_too_large` | The ZIP exceeds the 4× expanded limit or 100:1 ratio limit. | `archive_expanded_limit` or `entry_compression_ratio` |
| `archive_corrupt` | A stream failed length or CRC checks, or a directory held data. | `entry_directory_payload` or none |
| `subdirectory_missing` | No files exist inside `subdirectory`. | None |
| `package_dir_missing` | No files exist inside the ZIP's top-level folder. | None |
| `archive_custody_changed` | The downloaded ZIP changed on disk before use. | `cleaned`, `identity`, or `digest` |

Rule names come from updater support's `ArchiveSafety`:

- Path rules: `ArchiveSafety::PATH_FAILURES` and `ArchiveSafety::COLLISION_KEY_FAILURES`
- Entry-type rules: `ArchiveSafety::ENTRY_TYPE_REASONS`
- Size rules: `ArchiveSafety::ENTRY_SIZE_FAILURES`

### Package headers and identity

| Reason | What it means | Detail |
| --- | --- | --- |
| `identity_mismatch` | Installed folder or main plugin filename disagrees with the target. | None |
| `header_missing` | `style.css` is missing `Theme Name`. | `Theme Name` |
| `header_unreadable` | Name or `Template` header is unreadable, repeated, over 500 bytes, or contains control characters. | `Plugin Name`, `Theme Name`, or `Template` |
| `version_missing` | `Version` is missing or empty. | `Version` |
| `version_invalid` | `Version` is repeated, malformed, or over 500 bytes. | `Version` |
| `compat_invalid` | Compatibility header is invalid, or site version can't be read. | `Requires PHP` or `Requires at least` |
| `requires_newer_php` | Package needs a newer PHP version. | The version it needs, such as `8.4`, or none |
| `requires_newer_wp` | Package needs a newer WordPress version. | The version it needs, such as `6.8`, or none |
| `plugin_missing` | No `.php` file in the package folder has `Plugin Name`. | None |
| `theme_missing` | The package folder has no `style.css`. | None |
| `multiple_plugins` | More than one `.php` file in the ZIP has `Plugin Name`. On `deploy_plugin()` with `operation: 'install'`, also means the target folder on disk already holds more than one plugin file. | None |
| `package_type_mismatch` | Plugin ZIP holds a theme, or theme ZIP holds a plugin. | None |

### Before WordPress runs

| Reason | What it means | Detail |
| --- | --- | --- |
| `ref_mismatch` | ZIP commit didn't match `selected_commit`. | None |
| `preflight_maintenance_active` | WordPress's `.maintenance` file was already active (less than 10 minutes old, symlinked, or unreadable/malformed). | None |
| `filesystem_unsupported` | WordPress isn't loaded or isn't using the `direct` filesystem method (`FS_METHOD`, `get_filesystem_method()`, or `$wp_filesystem`). | None |
| `target_is_symlink` | Target folder itself is a symbolic link (live or dangling). Never overridden by `allow_parent_vcs_checkout`. | None |
| `target_is_working_copy` | Target folder directly holds a version-control marker. | None |
| `parent_vcs_checkout` | An ancestor folder above the target (including resolved symlinked ancestors or WordPress root) holds a version-control marker and `allow_parent_vcs_checkout` wasn't enabled. | None |

### The update lock

| Reason | What it means | Detail |
| --- | --- | --- |
| `lock_held` | Another process holds an unexpired `auto_updater.lock`. | None |
| `lock_token_invalid` | The stored `auto_updater.lock` value is malformed. | None |
| `core_lock_held` | WordPress itself is being updated (`core_updater.lock` is less than 15 minutes old). | None |
| `core_lock_invalid` | The stored `core_updater.lock` value is malformed. This package never deletes `core_updater.lock`. | None |
| `lock_stale_release_failed` | An expired lock couldn't be removed. | None |
| `lock_stale_reinsert_failed` | An expired lock was removed, but the new one couldn't be saved. | None |
| `lock_storage` | The lock row couldn't be found, read, or changed, or its cached copy couldn't be cleared. | None |
| `lock_release` | The lock couldn't be released afterward. | None |

### WordPress

| Reason | What it means | Detail |
| --- | --- | --- |
| `core_invalid_request` | Bad inputs, changed ZIP, `ZipArchive` unavailable or disabled via `unzip_file_use_ziparchive`, another plugin took over the download or unpacking step, or invalid/missing parent theme. | Request or theme cause |
| `core_wordpress_refused` | WordPress's upgrader returned `false`, or reported success without installing the files this package checked. | None |
| `core_wordpress_failed` | WordPress's upgrader returned a `WP_Error`, or skipped a plugin update as already up to date (`up_to_date`). | Upgrader or source cause, or none |
| `core_wordpress_uncertain` | Unexpected return, thrown error, or temporary-backup restore failure. | `exception`, `php_error`, `temp_backup_restore_failed`, or none |
| `core_operation_mismatch` | Completion hook didn't match this single run. | None |

Request and theme causes for `core_invalid_request`: `input_invalid`, `identifier_mismatch`, `archive_changed`, `archive_changed_cleaned`, `archive_changed_identity`, `archive_changed_digest`, `archive_inconsistent`, `zip_unavailable`, `unverified_pre_download_result`, `unverified_pre_unzip_result`, `theme_archive_invalid`, `theme_parent_invalid`, and `theme_parent_missing`.

Causes for `core_wordpress_failed`: the allow-listed codes in `WordPressCorePackageExecutor::UPGRADER_ERROR_CODES`, plus `source_invalid`, `subdirectory_missing`, `destination_exists`, and `move_failed`. `source_invalid` can also mean that another plugin changed the unpacked folder after this package checked it.

### After the install, attempt record, and cleanup

| Reason | What it means | Detail |
| --- | --- | --- |
| `baseline_unreadable` | Installed package couldn't be read after WordPress succeeded or failed. On `deploy_plugin()` and `deploy_theme()`, also means WordPress plugin or theme APIs weren't loaded (after the direct-filesystem check passed) or an update target wasn't installed. | Keeps the WordPress detail on failure, or none |
| `baseline_changed` | Package no longer matched prior state after WordPress failed. | Keeps the WordPress detail |
| `identifier_mismatch` | Installed identifier didn't match `expected_identifier`. | None |
| `adopt_failed` | Booster's `adopt_managed()` returned `false` on an install. | None |
| `durability_uncertain` | Saving Booster's attempt record or file-change marker failed. | None |
| `cleanup_also_failed` | Deleting the temporary ZIP failed, and there's no other reason to report. | None |

## Reading and showing reasons safely

`BranchHost::finish()` receives the outcome, failure reason, screened detail, and `$cleanup_failed` flag directly; `deploy_plugin()` and `deploy_theme()` return those same four fields in their result array. If deleting the temporary ZIP fails, `$cleanup_failed` is `true` without replacing `deployed` or a primary failure.

When catching errors from `PreparedArchive::download_and_validate()`, `BranchDeploymentRunner::run()`, `deploy_plugin()`, or `deploy_theme()`, call `BranchFailure::find()` to get the most useful `BranchFailure` from the first eight exceptions in the chain:

- If any of them has `$ambiguous` set to `true`, it returns the outermost one.
- Otherwise, it returns the outermost one with a reason or outcome, preferring either to `cleanup_also_failed`.
- If there's none, it returns `null`.

When `BranchFailure::find()` matches a `BranchFailure::host_outcome()` failure with `$reason` set to `null`, an earlier exception in `$failure->getPrevious()` may still carry the underlying `FailureReason`; inspect earlier exceptions if you need the reason. If deleting a rejected ZIP failed too, the failure you get back may still have `$cleanup_failed` set to `false`. To find out, check the other exceptions in the chain.

Every detail string passes through `BranchFailure::screen_detail()`, which keeps only ASCII letters, digits, spaces, dots, underscores, and hyphens. It then runs updater support's `FailureText::strict()` with a 64-byte limit, dropping anything unsafe to `null`; see [updater support's failure-text rules](https://github.com/RocketsAreNostalgic/ran-updater-support/blob/main/docs/failure-text.md). Escape `detail` on output, and never copy raw exception or `WP_Error` messages into UI text.

## Where next

- [How a deployment runs](how-a-deployment-runs.md): which step produces each outcome and when files can change.
- [ZIP checks](zip-checks.md): the exact limits behind the ZIP validation reasons.
- [What Booster supplies](what-booster-supplies.md): how Booster connects `BranchHost` to `BranchDeploymentRunner::run()`.
- [Deploying on your own site](deploying-on-your-own-site.md): using `deploy_plugin()` and `deploy_theme()` on one site you manage yourself.

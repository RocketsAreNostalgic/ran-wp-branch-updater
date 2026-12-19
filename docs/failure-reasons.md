# Failure reasons

**Branch updater technical documentation** · Rockets Are Nostalgic

---

This page lists every outcome a deployment can return, the errors it can throw, every failure reason code, and how to display details safely.

## Outcome codes `deploy()` can return

When a deployment succeeds and passes every check afterward, `deploy()` returns `deployed`.

Booster's own adapters can return extra pre-install codes through `AdmittedBranchStageFailure`. Those codes live in Booster's `DeploymentOutcome` class, with a few extra switch codes in `ReturnToBranchHostAdapter`.

### Nothing changed

| Code | What happened |
| --- | --- |
| `downgrade_blocked` | The ZIP's version is older than installed, and no `selected_commit` was set. |
| `policy_blocked` | Target is a version-control checkout, or a policy check failed without a specific code. |
| `archive_download_failed` | The ZIP couldn't be downloaded, or didn't pass the [ZIP checks](zip-checks.md). |
| `preflight_failed` | The ZIP wasn't ready for WordPress, such as when a child theme's parent isn't installed. |
| `provider_failed` | The ZIP's commit didn't match `selected_commit`, or the pre-lock commit check threw. |
| `lock_unavailable` | The runner couldn't take WordPress's update lock. |
| `archive_integrity_failed` | The local ZIP changed on disk before WordPress could use it. |
| `deployment_maintenance_active` | WordPress's `.maintenance` file already existed before the run. |
| `upgrader_failed` | WordPress refused, failed, or restored the old version, and prior state is confirmed intact. |

### Files may have changed

Never retry these outcomes automatically; inspect the site first.

| Code | What happened |
| --- | --- |
| `interrupted` | An unexpected error happened after file writes began. |
| `restoration_uncertain` | WordPress returned an uncertain result, or it failed and prior state couldn't be confirmed. |
| `maintenance_remaining` | WordPress left its `.maintenance` file in place after the run. |
| `installed_version_mismatch` | WordPress succeeded, but the installed `Version` header disagrees with the ZIP. |
| `activation_state_changed` | An update changed active state, or a fresh install ended up active. |
| `persistence_uncertain` | The installed identifier didn't match what was expected, or Booster couldn't save its management record. |

## Errors `deploy()` can throw

| Exception | When it's thrown | Files may have changed? |
| --- | --- | --- |
| `RuntimeException` | `deploy()` was called a second time on the same runner. | No |
| `AdmittedBranchDurabilityFailure` | Booster's attempt record couldn't be saved (`durability_uncertain`). | Maybe |
| `BranchDeploymentJournalFailure` | The attempt record's saved state is unknown (`journal_uncertain`). | Maybe |
| `BranchDeploymentLockReleaseFailure` | The update lock couldn't be released (`lock_release`). | Maybe |
| `BranchDeploymentLockStorageFailure` | A lock database query failed (`lock_storage`). | Maybe |
| Any other `Throwable` | Booster's journal threw while writing the final outcome. | Maybe |

Those four journal and lock exceptions expose `reason()` and `as_reason()` without reading exception text. The runner also sets `last_reason()` before they escape.

## Every `FailureReason` value

A failure reason refines an outcome code; it never replaces it.

### The ZIP file

| Reason | What it means | Detail |
| --- | --- | --- |
| `archive_prepare_failed` | The private folder or temporary file for the ZIP couldn't be created, or isn't safe to use. | None |
| `zip_unavailable` | PHP's `ZipArchive` extension isn't loaded. | None |
| `zip_invalid` | The file is missing, unreadable, empty, or not a valid ZIP. | None |
| `entry_limit` | The ZIP has over 10,000 entries. | None |
| `entry_invalid` | An entry has invalid metadata, size, or type info. | Entry-type or size rule name, or none |
| `path_unsafe` | A path breaks the path rules or can't be normalized. | Path rule name |
| `path_collision` | Two entries share a path, or a file shares a parent folder's path. | None |
| `layout_invalid` | The ZIP is empty or has more than one top-level folder. | None |
| `entry_unsupported` | An entry is a symlink, special file, volume label, or unsupported origin. | Entry-type rule name |
| `entry_encrypted` | An entry in the ZIP is encrypted. | None |
| `compressed_too_large` | The ZIP exceeds the compressed size limit. | None |
| `expanded_too_large` | The ZIP exceeds the 4× expanded limit or 100:1 ratio limit. | `archive_expanded_limit` or `entry_compression_ratio` |
| `archive_corrupt` | A stream failed length or CRC checks, or a directory held data. | `entry_directory_payload` or none |
| `subdirectory_missing` | No files exist inside `subdirectory`. | None |
| `package_dir_missing` | No files exist inside the ZIP's top-level folder. | None |
| `archive_custody_changed` | The downloaded ZIP changed on disk before use. | `cleaned`, `identity`, or `digest` |

Rule names come from updater support's `ArchiveSafety`:

- Path rules: `ArchiveSafety::PATH_FAILURES`
- Entry-type rules: `ArchiveSafety::ENTRY_TYPE_REASONS`
- Size rules: `ArchiveSafety::ENTRY_SIZE_FAILURES`

### Package headers and identity

| Reason | What it means | Detail |
| --- | --- | --- |
| `identity_mismatch` | Installed folder or main plugin filename disagrees with the declaration. | None |
| `header_missing` | `style.css` is missing `Theme Name`. | `Theme Name` |
| `header_unreadable` | Name header is unreadable, repeated, or invalid. | `Plugin Name` or `Theme Name` |
| `version_missing` | `Version` is missing or empty. | `Version` |
| `version_invalid` | `Version` is repeated, malformed, or over 500 bytes. | `Version` |
| `compat_invalid` | Compatibility header is invalid, or site version can't be read. | `Requires PHP` or `Requires at least` |
| `requires_newer_php` | Package needs a newer PHP version. | Validated `Requires PHP` header value, or `null` if dropped by the detail screener |
| `requires_newer_wp` | Package needs a newer WordPress version. | Validated `Requires at least` header value, or `null` if dropped by the detail screener |
| `plugin_missing` | No `.php` file in the package folder has `Plugin Name`. | None |
| `theme_missing` | The package folder has no `style.css`. | None |
| `multiple_plugins` | More than one `.php` file has `Plugin Name`. | None |
| `package_type_mismatch` | Plugin ZIP holds a theme, or theme ZIP holds a plugin. | None |

### Before WordPress runs

| Reason | What it means | Detail |
| --- | --- | --- |
| `ref_mismatch` | ZIP commit didn't match `selected_commit`. | None |
| `preflight_maintenance_active` | WordPress's `.maintenance` file was already present. | None |
| `target_is_working_copy` | Target folder directly holds a version-control marker. | None |

### The update lock

| Reason | What it means | Detail |
| --- | --- | --- |
| `lock_held` | Another process holds an unexpired lock. | None |
| `lock_token_invalid` | Stored lock value is missing or malformed. | None |
| `lock_stale_release_failed` | An expired lock couldn't be removed. | None |
| `lock_stale_reinsert_failed` | An expired lock was removed, but the new one couldn't be saved. | None |
| `lock_storage` | Reading or writing the lock row failed. | None |
| `lock_release` | The lock couldn't be released afterward. | None |

### WordPress

| Reason | What it means | Detail |
| --- | --- | --- |
| `core_invalid_request` | Bad inputs, changed ZIP, or invalid/missing parent theme. | Request or theme cause |
| `core_wordpress_refused` | WordPress's upgrader returned `false`. | None |
| `core_wordpress_failed` | WordPress's upgrader returned a `WP_Error`. | Upgrader or source cause, or none |
| `core_wordpress_restored` | WordPress rolled back a plugin update after a fatal error. | None |
| `core_wordpress_uncertain` | Unexpected return, thrown error, or hook-removal failure. | `exception`, `php_error`, `hook_removal_failed`, or none |
| `core_operation_mismatch` | Completion hook didn't match this single run. | None |

Request and theme causes for `core_invalid_request`: `input_invalid`, `identifier_mismatch`, `archive_changed`, `archive_changed_cleaned`, `archive_changed_identity`, `archive_changed_digest`, `theme_archive_invalid`, `theme_parent_invalid`, and `theme_parent_missing`.

Causes for `core_wordpress_failed`: the allow-listed codes in `WordPressCorePackageExecutor::UPGRADER_ERROR_CODES`, plus `source_invalid`, `subdirectory_missing`, `destination_exists`, and `move_failed`.

### After the install, attempt record, and cleanup

| Reason | What it means | Detail |
| --- | --- | --- |
| `baseline_unreadable` | Previous package couldn't be read after WordPress failed. | Keeps the WordPress detail |
| `baseline_changed` | Package no longer matched prior state after WordPress failed. | Keeps the WordPress detail |
| `identifier_mismatch` | Installed identifier didn't match `expected_identifier`. | None |
| `adopt_failed` | Booster's `adopt()` returned `false` on an install. | None |
| `durability_uncertain` | Saving Booster's attempt record failed. | None |
| `journal_uncertain` | The attempt record's saved state is unknown. | None |
| `cleanup_also_failed` | Deleting the temporary ZIP failed, and there's no other reason to report. | None |

## Reading and showing reasons safely

Call `last_reason()` after `deploy()` to read the failure reason. A journal can also implement `finish_with_reason()` to receive it when saving the outcome. When catching errors from `PreparedArchive::download_and_validate()`, call `ReasonedFailure::find()` to pull the reason out of the exception chain. If deleting the rejected ZIP failed too, it still returns the original reason.

Each `AdmittedFailureReason` holds the reason, an optional detail string, and a `cleanup_failed` flag. If deleting the temporary ZIP fails, that flag turns on without replacing `deployed` or the primary failure.

Every detail string passes through `screen_detail()`, which keeps only ASCII letters, digits, spaces, dots, underscores, and hyphens. It then runs updater support's `FailureText::strict()` with a 64-byte limit, dropping anything unsafe to `null`; see [updater support's failure-text rules](https://github.com/RocketsAreNostalgic/ran-updater-support/blob/main/docs/failure-text.md). Escape `detail` on output, and never copy raw exception or `WP_Error` messages into UI text.

## Where next

- [How a deployment runs](how-a-deployment-runs.md): which step produces each outcome and when files can change.
- [ZIP checks](zip-checks.md): the exact limits behind the ZIP validation reasons.
- [What Booster supplies](what-booster-supplies.md): how Booster connects its adapters to `deploy()`.

# Deploying on your own site

**Branch updater technical documentation** · Rockets Are Nostalgic

---

This page shows how to install or update one plugin or theme from a Git branch, on a WordPress site you manage yourself. You call `deploy_plugin()` or `deploy_theme()` on `BranchDeploymentRunner`, for example from a command-line script.

## Is this the right tool?

Branches are for development. A branch can change at any time, and it isn't a tested, packaged version.

| If you want to | Use |
| --- | --- |
| Give your own plugin or theme updates | The [release updater](https://github.com/RocketsAreNostalgic/ran-wp-release-updater) |
| Deploy branches from the WordPress admin or with webhooks | [RAN Booster](https://github.com/RocketsAreNostalgic/ran-booster) |
| Deploy a branch from your own script, on one site you control | This page |

**Don't bundle this package in a plugin or theme you distribute.** It has no protection against a second copy. If two plugins include different versions, PHP can mix their classes and updates can fail. Keep it in code that belongs to the site, and don't run that code on a site that has Booster, which includes its own copy.

## What you need

- PHP 8.3 or newer, with the `hash`, `json`, and `zip` extensions.
- WordPress 6.5 or newer loaded, along with Composer's autoloader.
- WordPress 6.5 or newer (single-site or Multisite) that allows file changes and uses the `direct` filesystem method, running outside an active `switch_to_blog()` stack (`! ms_is_switched()`). FTP and SSH filesystem methods are not supported. On Multisite, updates briefly place the whole network in maintenance mode (`.maintenance`) while files are replaced.

This package isn't on Packagist, so add both GitHub repositories to your site's `composer.json`:

```json
{
	"minimum-stability": "beta",
	"prefer-stable": true,
	"repositories": [
		{
			"type": "vcs",
			"url": "https://github.com/RocketsAreNostalgic/ran-wp-branch-updater.git"
		},
		{
			"type": "vcs",
			"url": "https://github.com/RocketsAreNostalgic/ran-updater-support.git"
		}
	],
	"require": {
		"rocketsarenostalgic/wp-branch-updater": "1.0.0-beta.23"
	}
}
```

Replace the version with the newest release in [Releases](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/releases).

**Check permissions yourself.** `deploy_plugin()` and `deploy_theme()` don't check who is calling them. If a web request can reach your code, check the user's capability and a nonce first. Otherwise, anyone could replace code on the site.

## Updating a plugin

Pass the plugin's file, the commit, and a function that downloads the ZIP:

```php
<?php

use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentRunner;
use RAN\WPBranchUpdater\V1\Runtime\BranchFailure;
use RAN\WPBranchUpdater\V1\Runtime\Outcome;

$commit = '0123456789abcdef0123456789abcdef01234567';
$url    = 'https://codeload.github.com/acme/example-plugin/zip/' . $commit;

$download = static function ( string $destination, int $maximum_bytes ) use ( $url ): void {
	$response = wp_remote_get(
		$url,
		array(
			'timeout'             => 30,
			'redirection'         => 0,
			'stream'              => true,
			'filename'            => $destination,
			'limit_response_size' => $maximum_bytes + 1,
		)
	);

	if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
		throw new RuntimeException( 'Download failed.' );
	}
};

$runner = new BranchDeploymentRunner();

try {
	$result = $runner->deploy_plugin( 'example-plugin/example-plugin.php', $commit, $download );
} catch ( BranchFailure $error ) {
	$reason = $error->reason?->value ?? 'unknown';
	echo "Deployment uncertain ({$reason}). Inspect the site before retrying.\n";
	exit( 1 );
}

if ( $result['cleanup_failed'] ) {
	echo "The temporary files couldn't be deleted.\n";
}

if ( Outcome::DEPLOYED !== $result['outcome'] ) {
	$outcome = $result['outcome'] instanceof Outcome ? $result['outcome']->value : $result['outcome'];
	$reason  = $result['reason']?->value;
	echo 'Not confirmed as deployed: ' . $outcome . ( null !== $reason ? " ({$reason})" : '' ) . "\n";
	exit( 1 );
}

echo "Deployed.\n";
```

Use a full commit hash rather than a branch name, so you know which code was installed. Looking up the branch's latest commit is up to your script.

### Rules for the download function

- **Write into the file you're given.** It already exists and is empty. Don't replace it, for example by renaming another file over it, or the deployment stops with `archive_integrity_failed`.
- **Throw an error when the download fails.** The deployment then stops with `archive_download_failed`, and nothing on the site changes.
- **Respect the size limit.** The example asks for one byte more than the limit. That way, a ZIP that's too large is refused for its size (`compressed_too_large`), instead of being cut off at the limit and refused as a broken ZIP.
- **Use HTTPS.** Keep WordPress's certificate check on too, so nobody can change the ZIP on its way to you.
- **Protect your token.** For a private repository, send the token in an `Authorization` header, not in the URL. Keep it out of your code, and never print or log it. Keep `'redirection' => 0`, so a redirect can't pass the token to another host.

## Updating a theme

Pass the theme's folder name:

```php
$result = $runner->deploy_theme( 'example-theme', $commit, $download );
```

## Installing a new plugin or theme

Pass a `BranchDeploymentOptions` instance with `operation: 'install'`. New installs stay inactive, so you can look at the code first.

```php
use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentOptions;

$options = new BranchDeploymentOptions( operation: 'install' );
$result  = $runner->deploy_plugin( 'example-plugin', $commit, $download, $options );
$result  = $runner->deploy_theme( 'example-theme', $commit, $download, $options );
```

For a plugin, you can pass the folder name, as here, or `example-plugin/example-plugin.php` to insist on that main file. If the package, or any folder with its name, is already there, the install stops with `policy_blocked` before downloading anything. Update it instead.

## Arguments

The first three arguments are required. Optional settings live in `BranchDeploymentOptions`.

| Argument | Default | What it does |
| --- | --- | --- |
| `$plugin_file` or `$stylesheet` | Required | The [plugin or theme](#naming-the-plugin-or-theme) to deploy. |
| `$resolved_ref` | Required | The commit you're deploying. It can't be empty. It's only compared with `selected_commit`, if you set one. It isn't checked against the ZIP or the Git host. |
| `$download` | Required | Your download function. It receives the file to write to and the size limit in bytes. |
| `$options` | `null` (defaults) | Optional `BranchDeploymentOptions` configuring the deployment. |

### `BranchDeploymentOptions` fields

Create it with named arguments. An invalid value throws `InvalidArgumentException`, either here or when you call `deploy_plugin()` or `deploy_theme()`.

| Field | Default | What it does |
| --- | --- | --- |
| `operation` | `'update'` | `'update'` or `'install'`. |
| `staging_directory` | A temporary folder | Where the ZIP is kept [while it's checked](#the-staging-folder). |
| `subdirectory` | `null` | The folder inside the repository that holds the plugin or theme, if it isn't at the top. |
| `expected_identifier` | `null` | Installs only. The `folder/file.php` a new plugin must have. You don't need it if you passed that as the first argument, or for a theme. |
| `selected_commit` | `null` | A full commit hash, in lowercase, that `$resolved_ref` must match. |
| `allow_downgrade` | `false` | Allows an older version. Also needs `selected_commit`. It replaces files only, and doesn't undo database changes. |
| `maximum_artifact_bytes` | 50 MiB | The largest ZIP to accept. Its unpacked files can total up to four times this. |
| `lock` | WordPress's update lock | Your own `WordPressUpdaterLock`, if you've extended it. |
| `allow_parent_vcs_checkout` | `false` | Allows a deployment when a folder above the target, or WordPress's own folder, holds `.git`, `.svn`, `.hg`, or `.bzr`. A marker inside the target folder always stops it. |

### Naming the plugin or theme

- **A plugin:** `folder/file.php`, or the full path to that file inside WordPress's plugins folder. For a new install, the folder name is enough. A plugin that's a single file with no folder isn't supported.
- **A theme:** its folder name, or the full path to its `style.css`. For an update, the path must be where WordPress keeps that theme. For a new install, it must be in WordPress's main themes folder.

If the plugin's or theme's folder is a symlink to somewhere else, don't use the full path.

### The staging folder

By default, each run creates a new folder with a random name inside WordPress's temporary folder, and deletes it afterward. To choose where that is, set `WP_TEMP_DIR` in `wp-config.php`. Without it, WordPress uses the system's temporary folder, or `wp-content` if it can't write there. The web server might serve a ZIP from `wp-content`, so if your code is private, set `WP_TEMP_DIR` to a folder outside the web root, or set `staging_directory` in `BranchDeploymentOptions`.

A folder you pass has to belong to the system user that runs the script. If the web server's user created it and you then run a script as yourself, the deployment stops with `archive_download_failed` (`archive_prepare_failed`). It's best to run the script as the user that owns WordPress's files. Otherwise, the new files can end up with an owner that stops WordPress updating them later.

## What comes back

`deploy_plugin()` and `deploy_theme()` return an array:

| Key | What it holds |
| --- | --- |
| `outcome` | An `Outcome`. `Outcome::DEPLOYED` means it worked. It's a string only if your own code throws `BranchFailure::host_outcome()` with a custom code. |
| `reason` | A `FailureReason` with more detail, or `null`. |
| `detail` | A short piece of text, such as a version number, or `null`. Escape it before you show it. |
| `cleanup_failed` | `true` if the temporary ZIP, or the folder made for it, couldn't be deleted. |

[Failure reasons](failure-reasons.md) explains every outcome and reason. Three you may meet first are `policy_blocked` with `baseline_unreadable` (the package you're updating isn't installed), `policy_blocked` with no reason (the site doesn't allow file changes, or `switch_to_blog()` is active on Multisite), and `preflight_failed` with `filesystem_unsupported` (the site doesn't use the `direct` filesystem method).

Two kinds of error are thrown instead:

- **`InvalidArgumentException`:** an argument is wrong. Nothing was downloaded or changed.
- **`BranchFailure`:** something went wrong with the update lock, so the result is uncertain. Show its `reason`, not its message.

## When the result is uncertain

If `BranchFailure` is thrown, or the outcome is one where [files may have changed](failure-reasons.md#files-may-have-changed), **don't try again automatically**.

During an update, WordPress moves the old files to `wp-content/upgrade-temp-backup/`. On failure, this package runs WordPress's temporary-backup restore or cleanup synchronously before releasing the update lock instead of waiting for PHP shutdown. If another plugin throws an error just after an update succeeds, the old version is put back, and the result is still uncertain. If synchronous restoration fails, this package deliberately puts the whole site in maintenance mode (which WordPress ignores after 10 minutes), even if the package was inactive, keeps `auto_updater.lock` on purpose for up to an hour, and reports `restoration_uncertain` (`core_wordpress_uncertain` / `temp_backup_restore_failed`).

If PHP crashes or hits a fatal error mid-update, shutdown recovery tries to restore the old files, clear `.maintenance`, and unlink the staged ZIP. If restoration fails or the live target cannot be confirmed, this package keeps or turns `.maintenance` back on (ignored by WordPress after 10 minutes, even if the package was inactive) and keeps `auto_updater.lock` on purpose for up to an hour.

Because updates run directly through WordPress's plugin and theme upgraders instead of `WP_Automatic_Updater`, WordPress 6.6+'s post-update loopback check does not run: a new active plugin version that installs cleanly and then crashes on a later request stays installed and can be reported as deployed. Even so, inspect the site before retrying or repairing anything:

1. **The site loads.** If it's stuck in maintenance mode, look for a `.maintenance` file in WordPress's root folder.
2. **The plugin or theme is complete.** Check its files, its version, and whether it's active. If files are missing or restoration failed, look in `wp-content/upgrade-temp-backup/` for the old ones.
3. **The update lock is free,** if the reason was `lock_storage` or `lock_release`, if the outcome was `restoration_uncertain` with `temp_backup_restore_failed`, or if PHP crashed mid-update and shutdown restoration failed (in the last two cases, the lock is kept on purpose). A lock that's left behind expires after an hour.
4. **No temporary files are left behind,** if `cleanup_failed` is `true`. Look in the staging folder.

## What Booster adds

The checks on the ZIP, the version, the update lock, and the installed result are the same ones Booster uses. These calls don't:

- look up the branch, or confirm the commit with the Git host
- store credentials, or sign in to the Git host
- receive webhooks, or schedule deployments
- keep a record of each attempt

## Where next

- [Overview](../README.md): what the package does and the rules to keep when changing it.
- [How a deployment runs](how-a-deployment-runs.md): the step-by-step order and which steps `deploy_plugin()` and `deploy_theme()` skip.
- [ZIP checks](zip-checks.md): what a branch ZIP must contain and the size limits.
- [Failure reasons](failure-reasons.md): every outcome code, thrown error, and failure reason.
- [What Booster supplies](what-booster-supplies.md): the full `BranchHost` interface and `BranchTarget` contract.
- [Release updater](https://github.com/RocketsAreNostalgic/ran-wp-release-updater): use this instead to deliver updates to users.

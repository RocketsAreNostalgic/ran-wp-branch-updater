# Deploying on your own site

**Branch updater technical documentation** · Rockets Are Nostalgic

---

This page shows how to install or update one plugin or theme from a Git branch, on a WordPress site you manage yourself. You call `plugin()` or `theme()` on `BranchDeploymentRunner`, for example from a command-line script.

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
- WordPress loaded, along with Composer's autoloader.
- A single-site WordPress that allows file changes. Multisite is not supported at this time.

**Check permissions yourself.** `plugin()` and `theme()` don't check who is calling them. If a web request can reach your code, check the user's capability and a nonce first. Otherwise, anyone could replace code on the site.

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
	$result = $runner->plugin( 'example-plugin/example-plugin.php', $commit, $download );
} catch ( BranchFailure $error ) {
	$reason = $error->reason?->value ?? 'unknown';
	echo "Deployment uncertain ({$reason}). Inspect the site before retrying.\n";
	exit( 1 );
}

if ( Outcome::DEPLOYED !== $result['outcome'] ) {
	$outcome = $result['outcome'] instanceof Outcome ? $result['outcome']->value : $result['outcome'];
	$reason  = $result['reason']?->value;
	echo 'Deployment failed: ' . $outcome . ( null !== $reason ? " ({$reason})" : '' ) . "\n";
	exit( 1 );
}

echo "Deployed.\n";
```

Use a full commit hash rather than a branch name, so you know which code was installed. Looking up the branch's latest commit is up to your script.

### Rules for the download function

- **Write into the file you're given.** It already exists and is empty. Don't replace it, for example by renaming another file over it, or the deployment stops with `archive_integrity_failed`.
- **Throw an error when the download fails.** The deployment then stops with `archive_download_failed`, and nothing on the site changes.
- **Respect the size limit.** The example asks for one byte more than the limit. A ZIP that's too large is then refused as too large, instead of being cut short.
- **Protect your token.** For a private repository, keep the token out of your code, and never print or log it. Keep `'redirection' => 0`, so a redirect can't pass the token to another host.

## Updating a theme

Pass the theme's folder name:

```php
$result = $runner->theme( 'example-theme', $commit, $download );
```

## Installing a new plugin or theme

Add `operation: 'install'`. New installs stay inactive, so you can look at the code first.

```php
$result = $runner->plugin( 'example-plugin', $commit, $download, operation: 'install' );
$result = $runner->theme( 'example-theme', $commit, $download, operation: 'install' );
```

For a plugin, you can pass the folder name, as here, or `example-plugin/example-plugin.php` to insist on that main file. If the package is already installed, update it instead.

## Arguments

The first three are required. Pass the others by name.

| Argument | Default | What it does |
| --- | --- | --- |
| `$plugin_file` or `$stylesheet` | Required | The [plugin or theme](#naming-the-plugin-or-theme) to deploy. |
| `$resolved_ref` | Required | The commit you're deploying. It's recorded, but not checked against the ZIP or the Git host. |
| `$download` | Required | Your download function. It receives the file to write to and the size limit in bytes. |
| `$operation` | `'update'` | `'update'` or `'install'`. |
| `$staging_directory` | A temporary folder | Where the ZIP is kept [while it's checked](#the-staging-folder). |
| `$subdirectory` | `null` | The folder inside the repository that holds the plugin or theme, if it isn't at the top. |
| `$expected_identifier` | Depends on the first argument | Installs only. The `folder/file.php` a new plugin must have. For a theme, it can only be the folder name. |
| `$selected_commit` | `null` | A full commit hash that `$resolved_ref` must match. |
| `$allow_downgrade` | `false` | Allows an older version. Also needs `$selected_commit`. |
| `$maximum_artifact_bytes` | 50 MiB | The largest ZIP to accept. Its unpacked files can total up to four times this. |
| `$lock` | WordPress's update lock | Your own `WordPressUpdaterLock`, if you've extended it. |

### Naming the plugin or theme

- **A plugin:** `folder/file.php`, or the full path to that file inside WordPress's plugins folder. If the plugin's folder is a symlink to somewhere else, use `folder/file.php`.
- **A theme:** its folder name, or the full path to its `style.css` inside WordPress's main themes folder. For a theme in any other themes folder, use the folder name.

### The staging folder

By default, the ZIP goes in a `ran-branch-updater` folder inside WordPress's temporary folder. WordPress can fall back to `wp-content` for that, where the web server might serve the file. If your code is private, pass a folder outside the web root.

The folder has to belong to the system user that runs the script. If the web server's user created it and you then run a script as yourself, the deployment stops with `archive_download_failed` (`archive_prepare_failed`). Pass a different folder for each user.

## What comes back

`plugin()` and `theme()` return an array:

| Key | What it holds |
| --- | --- |
| `outcome` | An `Outcome`. `Outcome::DEPLOYED` means it worked. If your download function throws `BranchFailure::host_outcome()` with a code of its own, this is that code, as a string. |
| `reason` | A `FailureReason` with more detail, or `null`. |
| `detail` | A short piece of text, such as a version number, or `null`. Escape it before you show it. |
| `cleanup_failed` | `true` if the temporary ZIP couldn't be deleted. |

[Failure reasons](failure-reasons.md) explains every outcome and reason. Two you may meet first are both `policy_blocked`: with `baseline_unreadable`, the package you're updating isn't installed. With no reason, the site doesn't allow file changes.

Two kinds of error are thrown instead:

- **`InvalidArgumentException`:** an argument is wrong. Nothing was downloaded or changed.
- **`BranchFailure`:** something went wrong with the update lock, so the result is uncertain. Show its `reason`, not its message.

## When the result is uncertain

If `BranchFailure` is thrown, or the outcome is one where [files may have changed](failure-reasons.md#files-may-have-changed), **don't try again automatically**. Look at the site first.

Let the script end, too. During an update, WordPress keeps a backup of the old files. It restores or deletes that backup when PHP shuts down, after the update lock has been released. If a long-running script tries again before then, the two can interfere with each other.

## What Booster adds

The checks on the ZIP, the version, the update lock, and the installed result are the same ones Booster uses. These calls don't:

- look up the branch, or confirm the commit with the Git host
- store credentials, or sign in to the Git host
- receive webhooks, or schedule deployments
- keep a record of each attempt

## Where next

- [Overview](../README.md): what the package does and the rules to keep when changing it.
- [How a deployment runs](how-a-deployment-runs.md): the step-by-step order and which steps `plugin()` and `theme()` skip.
- [ZIP checks](zip-checks.md): what a branch ZIP must contain and the size limits.
- [Failure reasons](failure-reasons.md): every outcome code, thrown error, and failure reason.
- [What Booster supplies](what-booster-supplies.md): the full `BranchHost` interface and `BranchTarget` contract.
- [Release updater](https://github.com/RocketsAreNostalgic/ran-wp-release-updater): use this instead to deliver updates to users.

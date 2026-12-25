# RAN WP Branch Updater

**Overview** · Rockets Are Nostalgic

---

`rocketsarenostalgic/wp-branch-updater` is the part of Booster that installs plugins and themes from a Git branch. It checks the ZIP, takes WordPress's update lock, lets WordPress install the files, and checks the result.

**It's built for Booster, not for shipping updates to your users.** Branches are great for quick development: push a change and see it on your site. They're a poor way to deliver a finished plugin, because a branch can change at any time and isn't a tested, packaged version.

**To give your own plugin or theme updates, use the [release updater](https://github.com/RocketsAreNostalgic/ran-wp-release-updater).** It's made to be bundled: several plugins on one site can each include it, even in different versions.

**Don't bundle this package in a plugin you distribute.** It has no protection against a second copy. If two plugins include different versions, PHP can mix their classes and updates can fail. Booster includes a copy too, so yours could break Booster's updates.

## What it does

- Checks the ZIP before WordPress touches any files: its paths, size, headers, version, and the PHP and WordPress versions it needs.
- Checks the ZIP again right before WordPress unpacks it. When Booster runs a deployment, the branch or commit is also confirmed with the Git host before the update lock is taken.
- Refuses to install an older version from a branch. Going back on purpose has to be allowed for one exact commit. In Booster, an administrator confirms it.
- Reports a fixed outcome code and any failure reason. It throws an error when it can't be sure what was recorded, or when a lock error leaves the run uncertain.

## How Booster uses it

Booster includes this package through Composer, at an exact version. It needs PHP 8.3 or newer, with the `hash`, `json`, and `zip` extensions, and WordPress 6.5 or newer (single-site or Multisite) that uses the `direct` filesystem method. FTP and SSH filesystem methods are not supported. On Multisite, deployments must run in an unswitched blog context (`! ms_is_switched()`), and updates briefly place the whole network in maintenance mode (`.maintenance`) while files are replaced. (Booster itself still enforces its own Multisite guard until Network Admin screens and routes are wired.)

For each deployment, Booster passes a `BranchTarget` and a `BranchHost` to `BranchDeploymentRunner::run()`. Booster provides the parts that know about the site: where to get the ZIP, what's installed now, and where to record the attempt. This package provides the installer, `WordPressCorePackageExecutor`, and the lock, `WordPressUpdaterLock`, which Booster extends to record who holds it.

**Return to Branch** works the same way. Booster also uses `WordPressCorePackageExecutor` by itself, to install its extensions and to install or switch to a release.

## Using it on a site you run yourself

You can also deploy a branch from your own script, for example from the command line, on a single-site or Multisite WordPress install you control (outside any active `switch_to_blog()` stack):

```php
$runner = new BranchDeploymentRunner();
$result = $runner->deploy_plugin( 'example-plugin/example-plugin.php', $commit, $download );
```

`$download` is your function that fetches the ZIP, and `deploy_theme()` does the same for a theme. These calls don't check who is running them, and they don't confirm the commit with the Git host. [Deploying on your own site](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/blob/main/docs/deploying-on-your-own-site.md) has a complete example, and what to do when a deployment fails.

## Rules to keep when you change it

- **New installs stay inactive.** The package never activates a plugin or theme, so an administrator can look at new code before it runs.
- **Don't retry automatically when the result is uncertain.** If a deployment throws an error, or ends with a code such as `interrupted` or `restoration_uncertain`, files may already have changed. Trying again could hide the damage.
- **Protect Git checkouts and symlinks.** If the target folder is a symlink or directly contains `.git`, `.svn`, `.hg`, or `.bzr`, the deployment always stops so it can't wipe out local work. A checkout in a parent folder (including resolved symlink ancestors) stops it too, unless you allow it. See [Protecting version-controlled checkouts](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/blob/main/docs/what-booster-supplies.md#protecting-version-controlled-checkouts).
- **Keep ZIPs and attempt records private.** Store them where the web server can't serve them, so nobody can read private code or records.

## Where next

| If you want to | Start here |
| --- | --- |
| Give your own plugin or theme updates | [Release updater](https://github.com/RocketsAreNostalgic/ran-wp-release-updater) |
| Update a plugin or theme on one site you run yourself | [Deploying on your own site](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/blob/main/docs/deploying-on-your-own-site.md) |
| Follow a deployment step by step | [How a deployment runs](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/blob/main/docs/how-a-deployment-runs.md) |
| Change how Booster calls it, or go back to an older commit | [What Booster supplies](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/blob/main/docs/what-booster-supplies.md) |
| See what a ZIP must contain, and the limits | [ZIP checks](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/blob/main/docs/zip-checks.md) |
| Look up a result code or a failure reason | [Failure reasons](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/blob/main/docs/failure-reasons.md) |
| Decide where code belongs | [Architecture](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/blob/main/docs/architecture.md) |
| Run the tests on a WordPress site | [Testing on a WordPress site](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/blob/main/docs/testing-on-wordpress.md) |
| Deploy branches with Booster | [RAN Booster](https://github.com/RocketsAreNostalgic/ran-booster) |
| Ask a question or report a bug | [Support](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/blob/main/SUPPORT.md) |
| Suggest a change or work on the code | [Contributing](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/blob/main/CONTRIBUTING.md) and [Releases](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/blob/main/RELEASING.md) |
| Report a security problem | [Security](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/blob/main/SECURITY.md), in private |

Licensed under [GPL-2.0-or-later](LICENSE). That doesn't cover the Rockets Are Nostalgic™ name and logos, which are our trademarks. This project is independent, and isn't affiliated with or endorsed by WordPress.

Everyone taking part follows the [RAN Code of Conduct](https://github.com/RocketsAreNostalgic/.github/blob/main/CODE_OF_CONDUCT.md).

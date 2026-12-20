# RAN WP Branch Updater

**Overview** · Rockets Are Nostalgic

---

`rocketsarenostalgic/wp-branch-updater` is the part of Booster that installs plugins and themes from a Git branch. It checks the ZIP, runs preflight checks before locking, takes WordPress's update lock, lets WordPress install the files, and checks the result.

**It's built for Booster, not for shipping updates to your users.** Branches are great for quick development: push a change and see it on your site. They're a poor way to deliver a finished plugin, because a branch can change at any time and isn't a tested, packaged version.

**To give your own plugin or theme updates, use the [release updater](https://github.com/RocketsAreNostalgic/ran-wp-release-updater).** It's made to be bundled: several plugins on one site can each include it, even in different versions.

**Don't bundle this package in a plugin you distribute.** It has no protection against a second copy. If two plugins include different versions, PHP can mix their classes and updates can fail. Booster includes a copy too, so yours could break Booster's updates.

## What it does

- Checks the ZIP in one pass before WordPress touches any files: paths, size, headers, version, `Template`, and required PHP and WordPress versions.
- Runs pre-lock preflight (including child-theme parent availability), checks the branch or commit again before taking the update lock, and re-verifies the local ZIP identity and SHA-256 digest before WordPress installs it.
- Refuses to install an older version from a branch unless Booster explicitly requests a confirmed rollback (`allow_downgrade: true` with an exact `selected_commit`).
- Returns a closed `Outcome` enum (or a validated pre-fence host outcome string) and reports structured `FailureReason` + screened detail through `BranchHost::finish()`. Throws an ambiguous `BranchFailure` when lock or durability state is uncertain.

## How Booster uses it

Booster includes this package through Composer, at an exact version. It needs PHP 8.3 or newer, with the `hash`, `json`, and `zip` extensions, and a single-site WordPress. Multisite is not supported at this time.

For each deployment, Booster passes a `BranchTarget` and a `BranchHost` implementation to `BranchDeploymentRunner::run()`. Booster supplies the site-specific behavior (archive acquisition, current target facts, policy checks, lock wrapper, and attempt persistence). This package supplies `PreparedArchive`, `BranchDeploymentRunner`, `WordPressCorePackageExecutor`, and `WordPressUpdaterLock`.

**Return to Branch** works the same way. Booster also uses `WordPressCorePackageExecutor` directly to install its extensions and to install or switch to a release.

## Rules to keep when you change it

- **New installs stay inactive.** The package never activates a plugin or theme, so an administrator can look at new code before it runs.
- **Don't retry automatically when the result is uncertain.** If `run()` throws an ambiguous `BranchFailure`, or returns an outcome such as `Outcome::INTERRUPTED` or `Outcome::RESTORATION_UNCERTAIN`, files may already have changed. Trying again could hide the damage.
- **Protect Git checkouts.** If the target folder directly contains `.git`, `.svn`, `.hg`, or `.bzr`, the deployment unconditionally stops with `Outcome::POLICY_BLOCKED` (`FailureReason::TARGET_IS_WORKING_COPY`) so it can't wipe out local work.
- **Keep ZIPs and attempt records private.** Store them where the web server can't serve them, so nobody can read private code or records.

## Where next

| If you want to | Start here |
| --- | --- |
| Give your own plugin or theme updates | [Release updater](https://github.com/RocketsAreNostalgic/ran-wp-release-updater) |
| Follow a deployment step by step | [How a deployment runs](docs/how-a-deployment-runs.md) |
| Change how Booster calls it, or go back to an older commit | [What Booster supplies](docs/what-booster-supplies.md) |
| See what a ZIP must contain, and the limits | [ZIP checks](docs/zip-checks.md) |
| Look up a result code or a failure reason | [Failure reasons](docs/failure-reasons.md) |
| Decide where code belongs | [Architecture](docs/architecture.md) |
| Run the tests on a WordPress site | [Testing on a WordPress site](docs/testing-on-wordpress.md) |
| Deploy branches with Booster | [RAN Booster](https://github.com/RocketsAreNostalgic/ran-booster) |
| Ask a question or report a bug | [Support](SUPPORT.md) |
| Suggest a change or work on the code | [Contributing](CONTRIBUTING.md) and [Releases](RELEASING.md) |
| Report a security problem | [Security](SECURITY.md), in private |

Licensed under [GPL-2.0-or-later](LICENSE). That doesn't cover the Rockets Are Nostalgic™ name and logos, which are our trademarks. This project is independent, and isn't affiliated with or endorsed by WordPress.

Everyone taking part follows the [RAN Code of Conduct](https://github.com/RocketsAreNostalgic/.github/blob/main/CODE_OF_CONDUCT.md).

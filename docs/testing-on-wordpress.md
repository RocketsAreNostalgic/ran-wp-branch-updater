# Testing on a WordPress site

**Branch updater technical documentation** · Rockets Are Nostalgic

---

This page is for maintainers changing how packages are installed, updated, or locked. The
ordinary tests don't load WordPress. This one uses a real site to install, update, and
roll back a plugin and a theme.

**Use a site you can throw away, and never one you care about.** The single-site test
(`tests/installed-wordpress.php`) installs its own plugins and themes and leaves them there
so you can look at them; the Multisite proof (`tests/installed-wordpress-multisite.php`)
removes its test plugins and themes during cleanup.

## Set up the site

You need:

- an ordinary WordPress 6.5 or newer site (single-site for `tests/installed-wordpress.php`, or Multisite with a subsite for `tests/installed-wordpress-multisite.php`), on PHP 8.3 or newer
- a fresh site and database for every run
- a folder outside this repository, or our other checks will pick up WordPress's files
- exactly `http://localhost` as the site's address, with no port
- `FS_METHOD` set to `direct` in `wp-config.php`

The test refuses to run without a marker file, so that it can't change the wrong site. It
also refuses if the site's folder or `wp-content` is a symbolic link. Create the marker:

```sh
printf '%s\n' 'RAN Branch disposable site' > /path/to/site/.ran-branch-disposable
```

## Run it

From this repository, after `composer install`:

```sh
RAN_BRANCH_DISPOSABLE=1 RAN_BRANCH_WORDPRESS_PATH=/path/to/site php tests/installed-wordpress.php
```

For the Multisite proof (`WP_MULTISITE=1`), against a disposable Multisite install with at least one subsite:

```sh
WP_MULTISITE=1 RAN_BRANCH_DISPOSABLE=1 RAN_BRANCH_WORDPRESS_PATH=/path/to/site php tests/installed-wordpress-multisite.php
```

Each ends with a line that starts with `PASS`. The "Install disposable WordPress and prove
Branch adapters" steps in
[CI](../.github/workflows/ci.yml) have the exact commands for building the sites, and the
WordPress versions we test.

## What does it prove?

With plugins and themes, it checks that:

- installing, updating, and rolling back to a chosen commit put the right files in place
- an older branch version isn't installed by accident
- a child theme with a missing parent is refused before the lock is taken or any files change
- a package in a subfolder is found
- an install stops, and isn't reported as a success, if another plugin blocks the download
- we don't report success if WordPress says a different update finished at the same time
- the WordPress hooks we add are removed afterwards, and unrelated update transients are preserved
- active plugin updates make no loopback HTTP calls, pre-move failures disarm WordPress's
  temporary backup restore, post-move failures restore synchronously before the lock is
  released, and a mid-update PHP crash restores moved backups, clears `.maintenance`, unlinks
  the staged ZIP, and releases `auto_updater.lock` on shutdown
- the update lock handles two processes, an abandoned lock, and a database error
- on Multisite (`tests/installed-wordpress-multisite.php`), plugin installs and updates across
  network-active, subsite-only-active, and inactive states; parent and child theme installs
  (including a fresh install with a pre-existing `allowedthemes` entry) and network-enabled /
  subsite-active theme updates with `.maintenance` protection, mid-update `allowedthemes`
  change detection, and `allowed_themes` filter handling; cross-blog locking; `ms_is_switched()`
  refusal; and mid-update crash recovery

## What doesn't it prove?

- That this works with an external persistent object cache or every kind of database.
- Installations with more than one network (the Multisite proof uses one network with one subsite).
- That the whole deployment works in Booster, from start to finish. Booster tests that.

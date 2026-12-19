# Contributing

**Tell us what you need, and we'll take it from there.** We don't take pull requests from
outside the project, so GitHub won't let you open one.

That's no judgment on your work. I'm the only reviewer, and this code runs on other
people's websites, so I need to understand every line before I publish it. Large pull
requests are hard for one person to check properly. AI tools can help, but a pull request
can also hide instructions meant to mislead them. It's safer for me to build the change
myself, from your description.

[Open an issue](https://github.com/RocketsAreNostalgic/ran-wp-branch-updater/issues/new/choose) instead:

- **For a bug,** give us steps we can follow, what you expected, and what
  happened instead.
- **For a feature,** treat it like a short spec: the problem and who has it, an
  example step by step, what should happen when it goes wrong, and how we'd know
  it works.
- **For a question,** [Support](SUPPORT.md) says what to include.
- **For a security problem,** don't put any details in an issue.
  [Tell us privately](SECURITY.md).

Issues are public. Leave out passwords, keys, customer data, and the names of
private sites and repositories.

If you've tried the change in your own fork, you're welcome to link to it. Depending on the
change, that can be a useful example. I won't merge it, so describe what it does in the
issue too. If an AI agent helped, say so, and check what it wrote.

I read every suggestion. Thank you for your interest, and for taking the time to help
make this project better. As a solo developer, I can't build every feature or promise a
timeline.

The [shared contributing page](https://github.com/RocketsAreNostalgic/.github/blob/main/CONTRIBUTING.md)
explains what happens next, and how we sometimes invite someone to work with us.

The rest of this page is for maintainers, their agents, and people we've invited.
Read the shared page first. This one adds what's particular to this project.

## Set up and check

Set up the project on your computer, then run its checks to make sure your change hasn't
broken anything.

You need PHP 8.2 or newer, Composer, Node.js 24.21.0, and Python 3. The tests use Python
to clean up after themselves.

```sh
composer install
composer check
```

On a Mac, run `brew install bash gnu-sed` first, and put both ahead of the built-in ones in
your `PATH`. With the Mac's own Bash, `composer check` can pass without running every test.

`composer check` runs everything that doesn't need WordPress, except the install test below. These run one part:

| To check | Run |
| --- | --- |
| PHP syntax | `composer lint:syntax` |
| Coding standards | `composer standards` |
| Coding standards, fixing what it can | `composer standards:fix` |
| Types, with PHPStan | `composer analyze` |
| The tests | `composer test` |

If you change `src/` or `composer.json`, also prove the package works once it's installed
in another project:

```sh
consumer="$(mktemp -d)"
php scripts/prepare-consumer-fixture.php "$consumer" "$PWD"
composer --working-dir="$consumer" update --no-dev
BRANCH_UPDATER_CONSUMER_ROOT="$consumer" php tests/consumer-install.php
```

If you change how packages are installed or locked, [test it on a WordPress
site](docs/testing-on-wordpress.md) too. CI runs all of these.

## Rules for changes

Before you change how the code is organized, read
[How a deployment runs](docs/how-a-deployment-runs.md) for the order of the steps, and
[Architecture](docs/architecture.md) for where code belongs.

- **Don't change the order of steps by accident.** The updater checks the branch, the
  archive, and the installed package again just before WordPress replaces any files. That
  stops an old or altered archive being installed. Tidying up should never move those
  checks.
- **Keep the result codes.** Booster saves them and acts on them. See
  [Failure reasons](docs/failure-reasons.md).
- **WordPress does the installing.** This package checks and prepares. It doesn't copy
  files into place itself.
- **Leave out Git hosts and site policy.** Code that talks to GitHub or Bitbucket, or
  decides who may deploy, belongs in the plugin using this package.
- **Test the risky parts.** Add a test when you change archive handling, locking,
  recovery, saved results, or the final checks.
- **Share code only when both updaters need it.** The test for that is in
  [Architecture](docs/architecture.md#when-code-should-move-into-updater-support).
- **Renaming.** Change Booster to match, and don't keep the old name.

These rules are the same in every RAN Booster package:

- **Names.** Use `snake_case` for our own methods, properties, parameters, and
  variables, including in tests. Keep the original spelling for names that belong to
  WordPress, PHP, or another package.
- **Exceptions.** When a check is wrong, make an exception for that one line, name the
  exact rule, and give a reason. Don't turn a rule off for a whole file.
- **Types.** PHPStan checks types at level 8. Don't add a baseline (a list of errors to
  ignore), and don't loosen a type or remove a safety check just to make it pass.
- **Secrets.** Never commit passwords, tokens, private site or repository names, logs,
  `vendor/`, or release ZIPs. Treat anything pushed to GitHub as public for good.

One difference here: scripts and tests that run outside WordPress may turn off the variable
prefix rule for the whole file.

## Commits and releases

Only the owner decides when something is merged. A passing check or a good review
isn't permission.

Use **Squash and merge** by default. Use a merge commit only when the separate
commits are worth keeping. Rebase merging is turned off.

Release pull requests work either way here, so squash those too.

Write the title as a [Conventional Commit](https://www.conventionalcommits.org/),
such as `fix(archive): reject duplicate paths`. When you squash, the title becomes the commit message, and
Release Please (our release tool) uses it to pick the next version and write the
release notes. If you keep the separate commits, each one needs a title like that.

Only `feat`, `fix`, `deps`, `perf`, `revert`, or a breaking change marked with `!` creates
a release. Use `deps` when you update a package this one needs to run. CI fails if you
change what `composer.json` requires without one of those types. Read [Releasing](RELEASING.md) before you change
how releases work.

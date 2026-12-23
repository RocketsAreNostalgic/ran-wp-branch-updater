# Architecture

**Branch updater technical documentation** · Rockets Are Nostalgic

---

This page shows what each part of the update stack owns, how the package is laid out, how the branch updater differs from the release updater, and when to move shared rules into updater support.

## Who owns what

| Layer | Owns |
| --- | --- |
| **Branch updater** | Checking branch ZIPs, keeping the downloaded file unchanged until install, running the deployment steps in `BranchDeploymentRunner`, holding the update lock, scoping the WordPress upgrader call, and checking the installed result. |
| **WordPress Core** | Extracting ZIPs, writing plugin and theme files, temporary backups and rollback, and maintenance mode. |
| **Booster** | Git providers, credentials, webhooks, scheduling, user confirmation, attempt history, site policy, and recovery after uncertain runs. |
| **Updater support** | Shared low-level rules for ZIP safety, ZIP opening, scanning, and reading, folder names, plugin identifiers, headers, working-copy checks, runtime versions, the update lock, direct-filesystem checks, and failure-text screening. |

## Package layout

Shipped code lives under `src/` in four namespaces beneath `RAN\WPBranchUpdater\V1`:

| Namespace | Classes and interfaces | Responsibility |
| --- | --- | --- |
| `Archive` | `ArchiveValidator`, `PreparedArchive` | Validates branch ZIPs, reads package headers, stages the downloaded file privately, and checks that it hasn't changed before use. |
| `Contract` | `BranchHost`, `PreparedPackageArtifact` | Public interfaces for what Booster supplies to the runner and what the WordPress executor reads from a prepared ZIP. |
| `Runtime` | `BranchDeploymentRunner`, `BranchDeploymentOptions`, `BranchTarget`, `BranchFailure`, `FailureReason`, `Outcome` | Runs deployments step by step, validates target and deployment options, and defines outcomes, failure reasons, and thrown errors. |
| `WordPress` | `WordPressCorePackageExecutor`, `CorePackageExecutionResult`, `WordPressUpdaterLock` | Runs preflight checks, scopes WordPress Core's upgrader calls, and extends updater support's update lock to translate its errors into `BranchFailure`. |

## How it differs from the release updater

| Branch updater | Release updater |
| --- | --- |
| Runs one explicit deployment right now with `BranchDeploymentRunner::run()` (or the single-site `deploy_plugin()` and `deploy_theme()` calls). | Joins WordPress's native update schedule with `register()`. |
| Runs synchronously in one pass through `BranchDeploymentRunner`. | Spreads its state across separate WordPress callbacks. |
| Booster supplies Git providers and site state through `BranchHost`; single-site scripts can use `deploy_plugin()` and `deploy_theme()` with their own download callback. | Ships built-in providers, plus per-target functions for other hosts. |
| Built for Booster and single-site tooling you manage yourself, loading updater support as an ordinary Composer dependency. | Built to be bundled by third-party plugins, picking the newest compatible copy at runtime with an internal copy of updater support. |

## When code should move into updater support

Move a rule into updater support only when all five hold:

1. Both updaters (or Booster) need the exact same rule.
2. The logic is non-trivial.
3. Drift between copies would cause a real bug or security risk.
4. The contract is stable enough to version deliberately.
5. Extracting it doesn't pull branch-only or release-only policy into shared code.

## Where next

- [Overview](../README.md): what the branch updater does and the rules to keep when changing it.
- [How a deployment runs](how-a-deployment-runs.md): the step-by-step order of a deployment.
- [What Booster supplies](what-booster-supplies.md): the `BranchHost` interface and `BranchTarget` fields.
- [Deploying on your own site](deploying-on-your-own-site.md): using `deploy_plugin()` and `deploy_theme()` on one site you manage yourself.

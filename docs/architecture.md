# Architecture

**Branch updater technical documentation** · Rockets Are Nostalgic

---

This page shows what each part of the update stack owns, how the 1.0 package is structured, how the branch updater differs from the release updater, and when to move shared rules into updater support.

## Who owns what

| Layer | Owns |
| --- | --- |
| **Branch updater** | Checking branch ZIPs in one pass (`ArchiveValidator`), keeping the downloaded file unchanged under custody (`PreparedArchive`), running the deployment steps in `BranchDeploymentRunner`, holding the update lock (`WordPressUpdaterLock`), scoping the WordPress upgrader call (`WordPressCorePackageExecutor`), and checking the installed result. |
| **WordPress Core** | Extracting ZIPs, writing plugin and theme files, temporary backups and rollback, and maintenance mode. |
| **Booster** | Git providers, credentials, webhooks, scheduling, user confirmation, attempt persistence, site policy, and recovery after uncertain runs (supplied through `BranchHost`). |
| **Updater support** | Shared low-level rules for ZIP safety, folder names, plugin identifiers, headers, working-copy checks, runtime versions, and failure-text screening. |

## Package layout

Shipped source under `src/` consists of 12 files across four namespaces under `RAN\WPBranchUpdater\V1`:

| Namespace | Files | Responsibility |
| --- | --- | --- |
| `Archive` | `ArchiveValidator`, `PreparedArchive` | Single-pass ZIP validation, header/compatibility extraction, private-file custody, O(1) stat identity checks, and SHA-256 verification. |
| `Contract` | `BranchHost`, `PreparedPackageArtifact` | The only two public interfaces: what Booster supplies to `BranchDeploymentRunner`, and the artifact contract consumed by `WordPressCorePackageExecutor`. |
| `Runtime` | `BranchDeploymentRunner`, `BranchTarget`, `BranchFailure`, `FailureReason`, `Outcome` | Stateless-per-call deployment orchestration, target validation, closed outcome enum, structured failure reasons, and single typed exception. |
| `WordPress` | `WordPressCorePackageExecutor`, `CorePackageExecutionResult`, `WordPressUpdaterLock` | Native WordPress Core upgrader scoping, preflight checks, and `auto_updater.lock` coordination. |

`BranchDeploymentRunner` invokes `WordPressCorePackageExecutor` directly (no extra executor adapter layer) and leaves attempt persistence entirely to `BranchHost`.

## How it differs from the release updater

| Branch updater | Release updater |
| --- | --- |
| Runs one explicit deployment right now with `BranchDeploymentRunner::run()`. | Joins WordPress's native update schedule with `register()`. |
| Runs synchronously in one pass through `BranchDeploymentRunner`. | Spreads its state across separate WordPress callbacks. |
| Booster supplies the Git providers and host state via `BranchHost`. | Ships built-in providers, plus per-target functions for other hosts. |
| Built only for Booster, loading updater support as an ordinary Composer dependency. | Built to be bundled by third-party plugins, picking the newest compatible copy at runtime with an internal copy of updater support. |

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
- [What Booster supplies](what-booster-supplies.md): the `BranchHost` contract and `BranchTarget` fields.

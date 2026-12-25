# ZIP checks

**Branch updater technical documentation** · Rockets Are Nostalgic

---

This page explains what a branch ZIP must contain to pass inspection, the limits it must stay under, how the package notices changes to the downloaded file, and how subfolder packages work.

## What a ZIP must contain

These checks run in `ArchiveValidator` when `PreparedArchive::download_and_validate()` inspects a downloaded ZIP.

**The archive itself must:**

- Be a readable, non-empty, unencrypted ZIP that PHP's `ZipArchive` can open with `ZipArchive::CHECKCONS | ZipArchive::RDONLY` (inconsistent local and central-directory headers are refused).
- Put every file and folder inside one top-level folder.
- Hold only regular files and folders from Unix, macOS, DOS, or NTFS systems. Symlinks, special files, volume labels, and folders with data are refused.
- Match each entry's declared decompressed size and CRC-32 checksum when read.

**Every file name must:**

- Use a relative path with forward slashes, and no leading slash, backslash, control character, or character Windows forbids (`: < > " | ? *`).
- Avoid empty segments, dot segments (`.` or `..`), trailing dots or spaces, and Windows reserved names (like `CON`, `NUL`, `CONIN$`, `CONOUT$`, or `COM0`–`LPT9`, including superscript digits), even with an extension or with spaces before it.
- Not place a version-control marker (`.git`, `.svn`, `.hg`, or `.bzr`) directly inside the package folder (`path_unsafe` / `path_root_vcs_marker`).
- Stay unique after case and Unicode folding, and never share a path with a parent folder. Non-ASCII names need PHP's `mbstring` extension, plus `ext-intl` for combining or decomposable characters.

**The package inside must:**

- For a plugin, have exactly one `.php` file with a `Plugin Name` header directly in the package folder. For an update, or an install with `expected_identifier`, that file must have the expected name. The ZIP's own top-level folder can have any name.
- For a theme, have `style.css` directly in the package folder with a `Theme Name` header. Swapping a plugin and a theme is refused.

A valid plugin ZIP looks like this:

```text
example-plugin-main/
  example-plugin.php   ← Plugin Name and Version headers live here
  readme.txt
  includes/
    loader.php
```

## Limits

| Limit | Value |
| --- | --- |
| Default compressed ZIP | `52,428,800` bytes (50 MiB); configurable down to `1` byte |
| Expanded size | `4×` the compressed limit (`209,715,200` bytes at default) |
| Entry count | `1` to `10,000` entries |
| Compression ratio | `100:1` for entries `131,072` bytes (128 KiB) or larger |
| Path / segment length | `4,096` bytes total / `255` bytes per segment |
| Header window / value | First `8,192` bytes (8 KiB) / `500` bytes per header |
| `slug`, `installed_identifier`, and `expected_identifier` | `191` bytes |

Every entry's name, type, declared size, and ratio is checked before any entry's contents are read, so an oversized entry fails as too large even if it's also corrupt.

## Header rules

Headers are read from the first 8 KiB like WordPress's `get_file_data()`. A ZIP is refused when:

- The required name header (`Plugin Name` or `Theme Name`) or `Version` is missing.
- Any checked header (`Plugin Name`, `Theme Name`, `Version`, `Template`, `Requires PHP`, or `Requires at least`) repeats, exceeds 500 bytes, or contains control or format characters.
- `Version` doesn't start with an ASCII letter or digit, or uses anything other than ASCII letters, digits, dots, underscores, and hyphens (with optional `+build` metadata using those same characters).
- `Requires PHP` or `Requires at least` isn't a valid numeric version (up to four dot-separated numbers with an optional suffix) or exceeds this site's PHP or WordPress version.
- A child theme's `Template` header is invalid, matches its folder name, or names a missing parent theme (checked by `WordPressCorePackageExecutor` before the update lock is taken).

## Watching for changes to the ZIP

`PreparedArchive` saves each downloaded ZIP in a private folder owned by the current process, refuses symbolic links, creates the file exclusively, and sets `0700`/`0600` permissions where supported.

- **During download:** keeps the file open, and checks afterward that the path still leads to the same file and that it isn't empty. It then records its file identity (device, inode, size, permissions, and link count, plus owner and timestamps when inodes aren't available) and SHA-256 hash.
- **Before WordPress unpacks:** rechecks the file identity before and under the lock, then rechecks both identity and SHA-256 hash when handing the ZIP to WordPress and again right before WordPress unpacks it, where it also re-verifies `ZipArchive::CHECKCONS | ZipArchive::RDONLY` so inconsistent archives fail closed before WordPress can fall back to PclZip.
- **During `cleanup()`:** verifies the file identity (and SHA-256 hash when inodes aren't available) before deleting the file, so it won't delete a file something else put there.

What these checks can't catch:

- **Changes after the handoff to WordPress.** Once the path is returned to WordPress to unpack, another process with write access to the folder could still alter the file before WordPress finishes reading it.
- **Same-size edits before step 17.** Earlier checks look at the file's details, not its contents, so an in-place rewrite of exactly the same size can go unnoticed until the SHA-256 check right before WordPress unpacks.
- **Weak folder permissions or transport tampering.** `0700`/`0600` is best-effort (Windows, ACLs, and setgid folders can ignore Unix modes, and owner checks need POSIX), and hashing starts only after download. The caller (Booster, or your script when using `deploy_plugin()` or `deploy_theme()`) must keep the staging folder private and verify downloads over HTTPS.

## Subfolder packages

With `subdirectory` set, `ArchiveValidator` inspects that subfolder inside the ZIP's top-level folder and refuses the ZIP if no files are there. During install or update, `WordPressCorePackageExecutor` moves the extracted subfolder into a folder named after `slug` before WordPress copies it into place.

- `subdirectory` itself cannot include a version-control marker segment (`.git`, `.svn`, `.hg`, or `.bzr`).
- Entries whose folded path matches `subdirectory` under different casing or Unicode normalization are refused as `path_collision`.
- Version-control markers directly inside `subdirectory` are refused with `path_unsafe` (`path_root_vcs_marker`).

## Where next

- [Failure reasons](failure-reasons.md): the exact reason codes these checks produce.
- [What Booster supplies](what-booster-supplies.md): `BranchTarget` fields and how Booster prepares a ZIP.
- [How a deployment runs](how-a-deployment-runs.md): when the ZIP is checked and rechecked under the lock.

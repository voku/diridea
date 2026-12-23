# Changelog

### 1.0.0 (2026-12-23)

This is the first tagged release. The entries compare it with the untagged code before (`dev-main`).

**The names now mean what they say.** Please run `vendor/bin/diridea run ... --dry-run` before the first real run,
because rules which were silently ignored before are now applied.

#### Fixed

- **Security:** `backend` directories (and their sub-directories) were symlinked into the public web path. They are not
  linked anymore, and links which were created by older versions are removed on the next run, also if the name is not
  valid anymore (`secrets--backend_private_v2`). If a link can't be removed, the other ones are still removed, and the
  run stops with an error. The same applies if something in the root directory can't be read (e.g. a directory without
  permission, or a symlink to an existing directory): the run still stops with an error, but the links which make a
  `backend` directory reachable are removed before. Only links with the name of the directory which lead to exactly this
  directory are removed, so please check your web root yourself for links with other names or into a copy of the root
  directory.
- **Security, behavior change:** a `web` directory with a `backend` directory in it is not linked into the public web path
  anymore, and an existing link to it is removed, because everything in it was reachable. **Such a directory goes offline
  with the update**, until you move the `backend` directory out of it. `diridea list --path=...` shows the affected
  directories (`BLOCKED`) without changing anything, see also `Diridea->blockedDirectories()`.
- `web` directories are linked last, when the permissions of the files are already set.
- `_encrypt` was never detected, and neither was a `_backup` / `_cache` after it. If you already have a custom encrypt
  process: it will now be called, so make sure that it does not encrypt files twice (see the example in the README).
- Nested rules (`articles--backend_private/supplier--web_public_archive30d`) used the rule of the parent directory.
- Archived files were archived again on every run (`archiv/archiv/archiv/...`), and could overwrite each other.
  Files which are already nested too deep are not moved back.
- Empty `web` directories were not linked, and every sub-directory of a rule got its own link.
- Links to a directory that does not exist anymore (e.g. after a move) are repaired.
- The root path works without a trailing slash and as a relative path.
- The link of a directory was only created by the first `Diridea` instance per PHP process.
- `public` directories were set to `0740`, so the group could not enter them. It is `0750` now.
- `expire` now also deletes sub-directories which are empty and old enough, this was planned but never reached. It is not
  recursive, so a file that is added at the same moment is safe.
- The PSR-3 logger now gets every action, not only the path.

#### Changed

- Requires PHP `^8.0.2` and Flysystem `^3.0`. All Flysystem versions for PHP 7.4 are affected by CVE-2026-102601, so current
  Composer versions refuse to install them.
- Names are strict: `expire30days` or `web_public-old` are reported as invalid, instead of being half-understood.
- The options after the visibility can be used in any order.
- `DirValueObject->prefix()` contains only the prefix of the directory itself, not the parent path.

#### Added

- Command line tool `vendor/bin/diridea` with `explain`, `list` and `run [--dry-run]`.
- `Diridea->plan()`, `->listDirectories()`, `->invalidDirectories()`, `->blockedDirectories()`, `->warnings()` and a callback for `->run()`.
- `DirNameParser`, `DirValueObject->explain()`, `Action` and the optional `DescribableInterface` for processes.
- `LinkedPathsInterface`, optional for location processes: the clean-up also finds links to directories which can't be read.
- Timing unit `w` (weeks).

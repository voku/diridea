# TODO

Open tasks for the next development iteration.

## Core — missing default process implementations

- [ ] Implement `EncryptDefault` — encrypt files in-place using a configurable key/algorithm (e.g. `sodium_crypto_secretbox`)
- [ ] Implement `EncryptDebug` — dry-run counterpart: print which files would be encrypted without modifying them
- [ ] Implement `BackupDefault` — copy files to a configurable backup destination (local path or Flysystem adapter)
- [ ] Implement `BackupDebug` — dry-run counterpart: print which files would be backed up
- [ ] Implement `CacheDefault` — trigger cache warming/invalidation for files in marked directories (e.g. Redis, Varnish, CDN flush)
- [ ] Implement `CacheDebug` — dry-run counterpart: print which files would be cached/invalidated

## Features

- [ ] Decide about minutes as timing unit: `expire6m` could be read as 6 *months*, so `m` is rejected for now
- [ ] Allow a configurable archive target path (currently hardcoded to `archiv/` subdirectory)
- [ ] Support a `_notify` flag to send a notification (e.g. email, webhook) when files expire or are archived
- [ ] Add an event/hook system so consumers can react to process outcomes without subclassing

## Code quality

- [ ] Replace raw `echo` statements in debug processes with PSR-3 logger calls (inject logger into debug process constructors), or remove them in favour of `Diridea->plan()`

## Documentation

- [ ] Add inline code examples for using a non-local Flysystem adapter (e.g. AWS S3, Google Cloud Storage)
- [ ] Document how to integrate Diridea into a Laravel/Symfony console command

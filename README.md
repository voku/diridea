
# :file_folder: Diridea

[![Build Status](https://github.com/voku/diridea/actions/workflows/ci.yml/badge.svg)](https://github.com/voku/diridea/actions/workflows/ci.yml)
[![Coverage Status](https://coveralls.io/repos/github/voku/diridea/badge.svg?branch=main)](https://coveralls.io/github/voku/diridea?branch=main)
[![codecov.io](https://codecov.io/github/voku/diridea/coverage.svg?branch=main)](https://codecov.io/github/voku/diridea?branch=main)
[![Codacy Badge](https://www.codacy.com/project/badge/Grade/unknown)](https://www.codacy.com/app/voku/diridea)
[![Latest Stable Version](https://poser.pugx.org/voku/diridea/v/stable)](https://packagist.org/packages/voku/diridea)
[![License](https://poser.pugx.org/voku/diridea/license)](https://packagist.org/packages/voku/diridea)

**Diridea** is a PHP directory management system that lets you encode rules directly into your directory names. By following a simple naming convention, Diridea automatically manages file visibility, web accessibility, expiration, archiving, encryption, backup, and caching — all driven by the directory structure itself.

## How It Works

Diridea scans a root directory for folders whose names match a specific pattern. When a match is found, the library reads the encoded rules from the folder name and applies the corresponding operations (visibility changes, symlink creation, file deletion, archiving, etc.) to the files inside.

This means your directory structure **is** your configuration — no separate config files needed. `ls` is your audit:

```console
$ vendor/bin/diridea explain uploads--web_public_expire30d
uploads--web_public_expire30d
  - linked into the web root
  - files are readable by the owner and the group
  - files are deleted 30 days after their last change
```

## Naming Convention

```
{prefix}--{location}_{visibility}[_{timing_option}{timing_value}{timing_unit}][_encrypt][_backup][_cache]
```

| Segment | Values | Description |
|---|---|---|
| `prefix` | any string | Human-readable identifier for the directory |
| `location` | `web` \| `backend` | Whether the directory is web-accessible (symlinked) or backend-only |
| `visibility` | `public` \| `private` | `public`: readable by owner + group (`0640` / `0750`), `private`: readable by the owner only (`0600` / `0700`) |
| `timing_option` | `expire` \| `archive` | Delete files, or move them into `archiv/`, when the timing threshold is reached |
| `timing_value` | integer | The number of time units since the last change of the file |
| `timing_unit` | `h` (hours), `d` (days) or `w` (weeks) | Unit for the timing value |
| `_encrypt` | optional flag | Mark files for encryption (needs [your own process](#custom-processes)) |
| `_backup` | optional flag | Mark files for backup (needs [your own process](#custom-processes)) |
| `_cache` | optional flag | Mark files for caching (needs [your own process](#custom-processes)) |

- The options after the visibility can be used in any order.
- Sub-directories follow the rule of their parent, until a sub-directory has its own rule: **the nearest name wins**.
- Don't put a `backend` directory into a `web` directory: it would be reachable through the link of its parent. So Diridea doesn't link such a `web` directory, removes an existing link to it, and tells you which directory to move out. The other rules are still applied.
- Don't put symlinks into the root directory: Diridea stops with an error if it can't read everything. Before that, it only removes the links which make a `backend` directory reachable, so a `web` directory with a `backend` directory in it goes offline as well.
- A symlink in the root directory whose target is missing (e.g. because the disk isn't mounted) is skipped without an error by current Flysystem versions. An old link to a `backend` directory is still removed, but Diridea can't see a missing `backend` directory inside of a `web` directory: if the link of the `web` directory exists, those files are public once the target is back, until the next run.
- Names are strict. A typo doesn't become a guess, it is reported and the rule is not applied:

```console
$ vendor/bin/diridea explain cache--web_publik_expire1d backups--backend_private_expire6m
cache--web_publik_expire1d
  - INVALID: unknown visibility "publik", did you mean "public"?
backups--backend_private_expire6m
  - INVALID: invalid timing "expire6m", use a number (max. 6 digits) and a unit: h (hours), d (days) or w (weeks)
```

## Examples

| Directory name | Meaning |
|---|---|
| `download--web_public_expire1d` | Web-accessible, public, files deleted after 1 day |
| `article_images--backend_private` | Backend-only, private permissions |
| `article_images--backend_private_archive7h_encrypt` | Backend-only, private, archived after 7 hours, encrypted |
| `uploads--web_public_expire30d` | Web-accessible, public, files deleted after 30 days |

## Installation

Requires PHP 8.0.2 or newer and Flysystem 3.

```bash
composer require voku/diridea
```

If you used Diridea before 1.0.0, please read the [changelog](CHANGELOG.md) first: the next run can take directories offline.

## Usage

### Command line

```bash
# What does a name mean? (exit code 1 for invalid names)
vendor/bin/diridea explain uploads--web_public_expire30d

# Show all rules + mistakes (exit code 1 for invalid names and blocked "web" directories, e.g. for your CI)
vendor/bin/diridea list --path=storage

# Look before you leap: show what would happen, without changing anything
vendor/bin/diridea run --path=storage --web-path=public/web --dry-run

# Do it (exit code 1 for failures, invalid names and blocked "web" directories, the valid rules are applied anyway)
vendor/bin/diridea run --path=storage --web-path=public/web
```

The dry-run prints exactly what the real run will do:

```console
$ vendor/bin/diridea run --path=/app/storage --web-path=/app/web --dry-run
visibility: contracts--backend_private_encrypt/c.pdf to private
move: logs--backend_private_archive1w/app.log into logs--backend_private_archive1w/archiv/app.log
delete: uploads--web_public_expire1d/old.png
symlink: /app/storage/uploads--web_public_expire1d to /app/web/uploads--web_public_expire1d
Warning: contracts--backend_private_encrypt: files are NOT encrypted, there is no encrypt process
3 rule(s), 4 action(s) planned, nothing was changed
```

### Production mode

```php
use voku\diridea\DirideaFactory;

$diridea = DirideaFactory::create(
    __DIR__ . '/storage/',   // root directory to scan
    __DIR__ . '/public/web/' // public web path for symlinks
);
$result = $diridea->run();
```

### Dry-run

```php
foreach ($diridea->plan() as $action) { // changes nothing
    echo $action->type() . ' => ' . $action->path() . ' => ' . $action->description() . "\n";
}

$diridea->listDirectories();    // all directories with a rule
$diridea->invalidDirectories(); // all directories with a mistake in the name
$diridea->blockedDirectories(); // all "web" directories which are not linked, because there is a "backend" directory in it
$diridea->warnings();           // everything the names promise, but Diridea can't deliver
```

`DirideaFactory::createDebug()` still works as well, it prints the planned actions on `run()`.

### PSR-3 logger integration

Pass any PSR-3 compatible logger to capture what Diridea does (every action as `debug`, broken promises as `warning`):

```php
use voku\diridea\DirideaFactory;
use Monolog\Logger;
use Monolog\Handler\StreamHandler;

$logger = new Logger('diridea');
$logger->pushHandler(new StreamHandler('php://stdout'));

$diridea = DirideaFactory::create(
    __DIR__ . '/storage/',
    __DIR__ . '/public/web/',
    null,   // use default LocalFilesystemAdapter
    $logger
);
$diridea->run();
```

### Cron / scheduled jobs

Diridea is designed to be called from a cron job or task scheduler. The library itself does not schedule anything — it simply processes your directory tree when called. A typical setup runs every hour:

```
# /etc/cron.d/diridea (warnings and errors are written to stderr, so cron will mail them)
0 * * * * www-data /var/www/html/vendor/bin/diridea run --path=/var/www/html/storage --web-path=/var/www/html/public/web > /dev/null
```

### Custom processes

You can inject your own process implementations for any of the supported operations:

```php
use voku\diridea\Diridea;
use League\Flysystem\Local\LocalFilesystemAdapter;

$diridea = new Diridea(
    LocalFilesystemAdapter::class,
    __DIR__ . '/storage/',
    $logger,
    \Psr\Log\LogLevel::DEBUG,
    $locationProcesses,
    $visibilityProcesses,
    $expireProcesses,
    $archiveProcesses,
    $encryptProcesses,
    $backupProcesses,
    $cacheProcesses
);
```

Each process type implements a corresponding interface (`LocationInterface`, `VisibilityInterface`, `ExpireInterface`, `ArchiveInterface`, `EncryptInterface`, `BackupInterface`, `CacheInterface`) with two methods:

- `isApplicable(Filesystem, DirValueObject, StorageAttributes): bool` — decides whether the process should run for a given file/directory
- `process(Filesystem, DirValueObject, StorageAttributes): void` — performs the actual operation

Implement `DescribableInterface` as well, if you want a nice description of your process in the dry-run and in the log.

Implement `LinkedPathsInterface` as well, if your own location process publishes directories: Diridea can then unpublish `backend` directories even if the root directory can't be read completely.

> **Important:** Diridea runs again and again on the same files, so `isApplicable()` must return `false` if the work is already done. It is also called by `plan()`, so it must not change anything.

#### Example: custom encrypt process

```php
use League\Flysystem\Filesystem;
use League\Flysystem\StorageAttributes;
use voku\diridea\DirValueObject;
use voku\diridea\processes\EncryptInterface;

class MyEncryptProcess implements EncryptInterface
{
    private const MARKER = "diridea:v1\n";

    private string $key;

    public function __construct(string $key) // sodium_crypto_secretbox_keygen()
    {
        $this->key = $key;
    }

    public function isApplicable(Filesystem $filesystem, DirValueObject $options, StorageAttributes $listContent): bool
    {
        // Without the marker, the files would be encrypted again on every run.
        return $listContent->isFile()
               && strncmp($filesystem->read($listContent->path()), self::MARKER, strlen(self::MARKER)) !== 0;
    }

    public function process(Filesystem $filesystem, DirValueObject $options, StorageAttributes $listContent): void
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES); // is needed for the decryption, so we store it in the file
        $encrypted = sodium_crypto_secretbox($filesystem->read($listContent->path()), $nonce, $this->key);
        $filesystem->write($listContent->path(), self::MARKER . $nonce . $encrypted);
    }
}
```

Encrypting a file changes it, so an `expire` / `archive` timing starts again at that moment.

#### Example: custom backup process (e.g. to S3)

This example needs Flysystem 3.7 or newer, because of `checksum()`.

```php
use League\Flysystem\Filesystem;
use League\Flysystem\StorageAttributes;
use League\Flysystem\AwsS3V3\AwsS3V3Adapter;
use Aws\S3\S3Client;
use voku\diridea\DirValueObject;
use voku\diridea\processes\BackupInterface;

class S3BackupProcess implements BackupInterface
{
    private Filesystem $s3;

    public function __construct(string $bucket, S3Client $client)
    {
        $this->s3 = new Filesystem(new AwsS3V3Adapter($client, $bucket));
    }

    public function isApplicable(Filesystem $filesystem, DirValueObject $options, StorageAttributes $listContent): bool
    {
        return $listContent->isFile() && !$this->s3->fileExists($this->target($filesystem, $listContent));
    }

    public function process(Filesystem $filesystem, DirValueObject $options, StorageAttributes $listContent): void
    {
        $stream = $filesystem->readStream($listContent->path());
        $this->s3->writeStream($this->target($filesystem, $listContent), $stream);
    }

    private function target(Filesystem $filesystem, StorageAttributes $listContent): string
    {
        // Every version of a file gets its own backup, so a new version never overwrites the old one.
        return 'backup/' . $listContent->path() . '.' . $filesystem->checksum($listContent->path());
    }
}
```

## Workflow Examples

### 1. User upload area with automatic expiry

Store temporary user uploads that are publicly accessible via the web and automatically deleted after 24 hours.

**Directory:**

```
storage/
└── user_uploads--web_public_expire1d/
    ├── avatar_123.png
    └── document_456.pdf
```

**What Diridea does each run:**
- Creates (or keeps) a symlink `public/web/user_uploads--web_public_expire1d → storage/user_uploads--web_public_expire1d`
- Sets file permissions to `public` (0640)
- Deletes any file whose last-modified time is older than 24 hours, and sub-directories which are empty for that long

---

### 2. Article images archived after one week

Backend-only directory for article images. Files older than 7 days are moved to an `archiv/` subdirectory instead of being deleted.

**Directory:**

```
storage/
└── article_images--backend_private_archive7d/
    ├── hero_2024-01-01.jpg
    └── thumbnail_2024-01-05.jpg
```

**What Diridea does each run:**
- Sets file permissions to `private` (0600) — no web symlink is created
- Moves files older than 7 days into `article_images--backend_private_archive7d/archiv/` (an already archived file is never overwritten: `hero.jpg`, `hero.1.jpg`, ...)

---

### 3. Sensitive documents — backend, private, encrypted, backed up

Documents that must be encrypted at rest and backed up to remote storage.

**Directory:**

```
storage/
└── contracts--backend_private_encrypt_backup/
    ├── contract_001.pdf
    └── nda_company_xyz.pdf
```

**What Diridea does each run (requires your own encrypt and backup processes):**
- Sets file permissions to `private`
- Encrypts each file in-place using your custom `EncryptInterface` process
- Copies each file to remote storage using your custom `BackupInterface` process

> **Note:** The library ships with interfaces for `encrypt` and `backup` but does **not** include default implementations for those operations — you must provide your own (see the custom process examples above). Until then, every run warns you that the files are **not** encrypted.

---

### 4. CDN / cache-warmed public assets

Publicly served assets that should be cached and made web-accessible.

**Directory:**

```
storage/
└── static_assets--web_public_cache/
    ├── logo.svg
    └── styles.min.css
```

**What Diridea does each run (requires your own cache process):**
- Creates/maintains a symlink under `public/web/`
- Sets file permissions to `public`
- Invokes your custom `CacheInterface` process (e.g. warming a Redis or Varnish cache)

---

### 5. Hourly report drops with short retention

Automated reports written every hour that should expire after 6 hours.

**Directory:**

```
storage/
└── reports--backend_private_expire6h/
    ├── report_2024-01-01_10-00.csv
    └── report_2024-01-01_11-00.csv
```

**What Diridea does each run:**
- Sets file permissions to `private`
- Deletes report files that are more than 6 hours old

## Supported Process Types

| Interface | Purpose |
|---|---|
| `VisibilityInterface` | Set file/directory permissions |
| `LocationInterface` | Create symlinks for web-accessible directories, remove them for backend directories |
| `ExpireInterface` | Delete files that have exceeded their TTL |
| `ArchiveInterface` | Move files to an archive subdirectory after their TTL |
| `EncryptInterface` | Encrypt files in marked directories |
| `BackupInterface` | Back up files in marked directories |
| `CacheInterface` | Cache files in marked directories |

## Running Tests

1. Install dependencies:

```bash
composer install
```

2. Run the test suite:

```bash
./vendor/bin/phpunit
```

3. Run static analysis:

```bash
./vendor/bin/phpstan analyse
```

## Support

For support and donations please visit [GitHub](https://github.com/voku/diridea/) | [Issues](https://github.com/voku/diridea/issues) | [PayPal](https://paypal.me/moelleken) | [Patreon](https://www.patreon.com/voku).

For status updates and release announcements please visit [Releases](https://github.com/voku/diridea/releases) | [Twitter](https://twitter.com/suckup_de) | [Patreon](https://www.patreon.com/voku/posts).

For professional support please contact [me](https://about.me/voku).

## Thanks

- Thanks to [GitHub](https://github.com) (Microsoft) for hosting the code and providing CI/CD infrastructure via GitHub Actions!
- Thanks to [IntelliJ](https://www.jetbrains.com) as they make the best IDEs for PHP and they gave me an open source license for PhpStorm!
- Thanks to [PHPStan](https://github.com/phpstan/phpstan) for the excellent static analysis tool!
- Thanks to [League Flysystem](https://flysystem.thephpleague.com/) for the powerful filesystem abstraction layer!

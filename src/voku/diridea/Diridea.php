<?php

declare(strict_types=1);

namespace voku\diridea;

use League\Flysystem\DirectoryAttributes;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Flysystem\StorageAttributes;
use League\Flysystem\UnixVisibility\PortableVisibilityConverter;
use Psr\Log\LoggerInterface;
use voku\diridea\processes\ArchiveInterface;
use voku\diridea\processes\BackupInterface;
use voku\diridea\processes\CacheInterface;
use voku\diridea\processes\DescribableInterface;
use voku\diridea\processes\DirideaInterface;
use voku\diridea\processes\EncryptInterface;
use voku\diridea\processes\ExpireInterface;
use voku\diridea\processes\LinkedPathsInterface;
use voku\diridea\processes\LocationInterface;
use voku\diridea\processes\VisibilityInterface;

final class Diridea
{
    /**
     * @var array<string, DirValueObject>
     */
    private array $dirideaDirectories = [];

    /**
     * @var array<string, string>
     */
    private array $invalidDirectories = [];

    /**
     * @var array<string, DirValueObject>
     */
    private array $invalidBackendDirectories = [];

    private bool $scanned = false;

    private Filesystem $filesystem;

    /**
     * Flysystem refuses to list a directory with a symlink in it, but the clean-up of the web root must not depend on that.
     */
    private Filesystem $cleanUpFilesystem;

    private string $basePath;

    private ?LoggerInterface $logger;

    /**
     * @var null|\Psr\Log\LogLevel::*
     */
    private ?string $loggerVerbosity;

    /**
     * @var null|array<int, VisibilityInterface>
     */
    private ?array $visibilityProcesses = null;

    /**
     * @var null|array<int, LocationInterface>
     */
    private ?array $locationProcesses = null;

    /**
     * @var null|array<int, EncryptInterface>
     */
    private ?array $encryptProcesses = null;

    /**
     * @var null|array<int, BackupInterface>
     */
    private ?array $backupProcesses = null;

    /**
     * @var null|array<int, CacheInterface>
     */
    private ?array $cacheProcesses = null;

    /**
     * @var null|array<int, ExpireInterface>
     */
    private ?array $expireProcesses = null;

    /**
     * @var null|array<int, ArchiveInterface>
     */
    private ?array $archiveProcesses = null;

    /**
     * @param class-string<FilesystemAdapter>          $filesystemAdapterClass
     * @param null|\Psr\Log\LogLevel::*                $loggerVerbosity
     * @param null|array<int, LocationInterface>       $locationProcesses
     * @param null|array<int, VisibilityInterface>     $visibilityProcesses
     * @param null|array<int, ExpireInterface>         $expireProcesses
     * @param null|array<int, ArchiveInterface>        $archiveProcesses
     * @param null|array<int, EncryptInterface>        $encryptProcesses
     * @param null|array<int, BackupInterface>         $backupProcesses
     * @param null|array<int, CacheInterface>          $cacheProcesses
     */
    public function __construct(
        string           $filesystemAdapterClass,
        string           $path,
        ?LoggerInterface $logger = null,
        ?string          $loggerVerbosity = null,
        ?array           $locationProcesses = null,
        ?array           $visibilityProcesses = null,
        ?array           $expireProcesses = null,
        ?array           $archiveProcesses = null,
        ?array           $encryptProcesses = null,
        ?array           $backupProcesses = null,
        ?array           $cacheProcesses = null
    )
    {
        $this->logger = $logger;
        $this->loggerVerbosity = $loggerVerbosity;

        $this->basePath = $path;

        $this->log('Path: ' . $this->basePath);

        if ($visibilityProcesses !== null) {
            $this->visibilityProcesses = $visibilityProcesses;
        }

        if ($locationProcesses !== null) {
            $this->locationProcesses = $locationProcesses;
        }

        if ($expireProcesses !== null) {
            $this->expireProcesses = $expireProcesses;
        }

        if ($archiveProcesses !== null) {
            $this->archiveProcesses = $archiveProcesses;
        }

        if ($encryptProcesses !== null) {
            $this->encryptProcesses = $encryptProcesses;
        }

        if ($backupProcesses !== null) {
            $this->backupProcesses = $backupProcesses;
        }

        if ($cacheProcesses !== null) {
            $this->cacheProcesses = $cacheProcesses;
        }

        $visibilityConverter = PortableVisibilityConverter::fromArray(
            [
                'file' => [
                    'public'  => 0640,
                    'private' => 0600,
                ],
                'dir'  => [
                    'public'  => 0750,
                    'private' => 0700,
                ],
            ]
        );

        $this->filesystem = new Filesystem(new $filesystemAdapterClass($path, $visibilityConverter));

        $this->cleanUpFilesystem = is_a($filesystemAdapterClass, LocalFilesystemAdapter::class, true)
            ? new Filesystem(new LocalFilesystemAdapter($path, $visibilityConverter, LOCK_EX, LocalFilesystemAdapter::SKIP_LINKS))
            : $this->filesystem;
    }

    private function log(string $message): void
    {
        if ($this->logger !== null) {
            $this->logger->log($this->loggerVerbosity ?? \Psr\Log\LogLevel::DEBUG, $message);
        }
    }

    /**
     * Apply the rules.
     *
     * @param null|callable(Action): void $onAction <p>Is called after every applied action.</p>
     *
     * @throws \RuntimeException if "backend" directories are still linked into the web root, or if something in the
     *                           root directory can't be read, e.g. a symlink: only the links to "backend" directories are removed then
     */
    public function run(?callable $onAction = null): bool
    {
        $scanError = $this->scanForCleanUpAtLeast();

        if ($scanError === null && $this->logger !== null) {
            foreach ($this->warnings() as $warning) {
                $this->logger->warning($warning);
            }
        }

        $failures = [];
        foreach ($scanError === null ? $this->steps() : $this->cleanUpSteps() as [$process, $listContent, $action]) {
            $isCleanUp = $action->type() === Action::TYPE_LOCATION
                         &&
                         $action->directory()->location() === DirValueObject::LOCATION_BACKEND;

            if (!$isCleanUp) {
                $this->throwFailures($failures);
            }

            try {
                $process->process($this->filesystem, $action->directory(), $listContent);
            } catch (\Exception $e) {
                if (!$isCleanUp) {
                    throw $e;
                }

                // One link that can't be removed must not keep the other links in the web root.
                $failures[] = $e;

                continue;
            }

            $this->log($action->description());

            if ($onAction !== null) {
                $onAction($action);
            }
        }

        if ($scanError !== null) {
            $failures[] = $scanError;
        }

        $this->throwFailures($failures);

        return true;
    }

    /**
     * @param array<int, \Exception> $failures
     */
    private function throwFailures(array $failures): void
    {
        if ($failures === []) {
            return;
        }

        if (count($failures) === 1) {
            throw $failures[0];
        }

        $messages = array_map(
            static function (\Exception $e): string {
                return $e->getMessage();
            },
            $failures
        );

        throw new \RuntimeException(implode("\n", $messages), 0, $failures[0]);
    }

    /**
     * What would "run()" do right now? This changes nothing.
     *
     * @throws \RuntimeException if "run()" would stop because the root directory can't be read completely, the message
     *                           contains the links which are removed before
     *
     * @return array<int, Action>
     */
    public function plan(): array
    {
        $scanError = $this->scanForCleanUpAtLeast();

        $actions = [];
        foreach ($scanError === null ? $this->steps() : $this->cleanUpSteps() as [, , $action]) {
            $actions[] = $action;
        }

        if ($scanError === null) {
            return $actions;
        }

        if ($actions === []) {
            throw $scanError;
        }

        $descriptions = array_map(
            static function (Action $action): string {
                return $action->description();
            },
            $actions
        );

        throw new \RuntimeException(
            $scanError->getMessage() . "\nOnly this is done before the run stops with this error:\n" . implode("\n", $descriptions),
            0,
            $scanError
        );
    }

    /**
     * All directories with a rule in the name.
     *
     * @return array<string, DirValueObject> <p>The key is the path, relative to the root directory.</p>
     */
    public function listDirectories(): array
    {
        $this->scanOnce();

        return $this->dirideaDirectories;
    }

    /**
     * All directories which look like a rule, but are ignored because of a mistake in the name.
     *
     * @return array<string, string> <p>The key is the path, the value is the reason.</p>
     */
    public function invalidDirectories(): array
    {
        $this->scanOnce();

        return $this->invalidDirectories;
    }

    /**
     * All "web" directories which are not linked, because the "backend" directories in them would be reachable.
     *
     * @return array<string, array<int, string>> <p>The key is the path, the value are the paths of the "backend" directories.</p>
     */
    public function blockedDirectories(): array
    {
        $this->scanOnce();

        $blocked = [];
        foreach (array_keys($this->backendDirectories()) as $backendPath) {
            foreach ($this->parentsInTheWeb($backendPath) as $parent) {
                if (isset($this->dirideaDirectories[$parent])) {
                    $blocked[$parent][] = $backendPath;
                }
            }
        }

        ksort($blocked, SORT_STRING);

        return $blocked;
    }

    /**
     * Everything the directory names promise, but Diridea can't deliver.
     *
     * @return array<int, string>
     */
    public function warnings(): array
    {
        $this->scanOnce();

        $warnings = [];

        foreach ($this->invalidDirectories as $path => $reason) {
            $warnings[] = $path . ': ignored, ' . $reason;
        }

        $linkCollisions = $this->linkCollisions();
        $blockedDirectories = $this->blockedDirectories();
        foreach ($this->dirideaDirectories as $path => $dir) {
            if ($dir->isEncryptDir() && ($this->encryptProcesses ?? []) === []) {
                $warnings[] = $path . ': files are NOT encrypted, there is no encrypt process';
            }

            if ($dir->isBackupDir() && ($this->backupProcesses ?? []) === []) {
                $warnings[] = $path . ': files are NOT backed up, there is no backup process';
            }

            if ($dir->isCacheDir() && ($this->cacheProcesses ?? []) === []) {
                $warnings[] = $path . ': files are NOT cached, there is no cache process';
            }

            if (isset($linkCollisions[$path])) {
                $warnings[] = $path . ': can\'t be linked into the web root, "' . $linkCollisions[$path] . '" has the same name';
            }

            if (isset($blockedDirectories[$path])) {
                $warnings[] = $path . ': NOT linked into the web root, because of "backend" directories in it, move them out first: '
                              . implode(', ', $blockedDirectories[$path]);
            }
        }

        return $warnings;
    }

    /**
     * The link name in the web root is only the name of the directory, so the first directory wins.
     *
     * @return array<string, string> <p>path => path of the directory that is linked instead</p>
     */
    private function linkCollisions(): array
    {
        $names = [];
        $collisions = [];

        foreach ($this->dirideaDirectories as $path => $dir) {
            if ($dir->location() !== DirValueObject::LOCATION_WEB) {
                continue;
            }

            $name = basename($path);
            if (isset($names[$name])) {
                $collisions[$path] = $names[$name];
            } else {
                $names[$name] = $path;
            }
        }

        return $collisions;
    }

    /**
     * A link makes everything below of it reachable, so there must be no link to a directory above a "backend"
     * directory. Older versions also linked the sub-directories of a rule, and names which are invalid now.
     *
     * @return array<string, DirValueObject> <p>path of the possible link => the "backend" directory in it</p>
     */
    private function exposingDirectories(): array
    {
        $exposing = [];

        foreach ($this->backendDirectories() as $backendPath => $backendDir) {
            foreach ($this->parentsInTheWeb($backendPath) as $parent) {
                $exposing[$parent] = $exposing[$parent] ?? $backendDir;
            }
        }

        return $exposing;
    }

    /**
     * @return array<int, string>
     */
    private function parentsInTheWeb(string $backendPath): array
    {
        $parents = [];

        $path = $backendPath;
        while (($path = dirname($path)) !== '.') {
            $rule = $this->nearestRule($path);

            // The links of everything that belongs to a "backend" directory are removed anyway.
            if ($rule !== null && $rule->location() === DirValueObject::LOCATION_BACKEND) {
                if ($rule->path() === $path) {
                    break;
                }

                continue;
            }

            // Without a rule in the path, it is not a link from Diridea.
            if (preg_match('/--(?:web|backend)_(?:public|private)/', $path) === 1) {
                $parents[] = $path;
            }
        }

        return $parents;
    }

    private function nearestRule(string $path): ?DirValueObject
    {
        do {
            $dir = $this->dirideaDirectories[$path] ?? $this->invalidBackendDirectories[$path] ?? null;
            if ($dir !== null) {
                return $dir;
            }
        } while (($path = dirname($path)) !== '.');

        return null;
    }

    /**
     * Also for directories which were not found by the scan.
     */
    private function nearestRuleByName(string $path): ?DirValueObject
    {
        foreach ($this->withParents($path) as $current) {
            try {
                $dir = DirNameParser::parse($current, $this->basePath);
            } catch (InvalidDirNameException $e) {
                $dir = DirNameParser::parseInvalidBackend($current, $this->basePath);
            }

            if ($dir !== null) {
                return $dir;
            }
        }

        return null;
    }

    /**
     * @return array<int, string> <p>The path itself first.</p>
     */
    private function withParents(string $path): array
    {
        $paths = [];
        while ($path !== '.' && $path !== dirname($path)) {
            $paths[] = $path;
            $path = dirname($path);
        }

        return $paths;
    }

    /**
     * @return array<string, DirValueObject>
     */
    private function backendDirectories(): array
    {
        return $this->invalidBackendDirectories + array_filter(
            $this->dirideaDirectories,
            static function (DirValueObject $dir): bool {
                return $dir->location() === DirValueObject::LOCATION_BACKEND;
            }
        );
    }

    /**
     * The steps are generated lazily: every "isApplicable()" sees the result of the steps before.
     *
     * The order matters: "backend" directories leave the web root before anything else can fail,
     * and "web" directories are linked last, when their files already have the right permissions.
     *
     * @return \Generator<int, array{0: DirideaInterface, 1: StorageAttributes, 2: Action}>
     */
    private function steps(): \Generator
    {
        yield from $this->cleanUpSteps();

        foreach ($this->dirideaDirectories as $path => $dir) {
            yield from $this->stepsForContent($dir, $path);
        }

        $notLinked = $this->linkCollisions() + $this->blockedDirectories();
        foreach ($this->dirideaDirectories as $path => $dir) {
            if ($dir->location() === DirValueObject::LOCATION_WEB && !isset($notLinked[$path])) {
                yield from $this->stepsForLocation($dir, new DirectoryAttributes($path));
            }
        }
    }

    /**
     * Removes all links which make a "backend" directory reachable.
     *
     * @return \Generator<int, array{0: DirideaInterface, 1: StorageAttributes, 2: Action}>
     */
    private function cleanUpSteps(): \Generator
    {
        $done = [];
        foreach ($this->backendDirectories() as $path => $dir) {
            foreach ($this->stepsForLocation($dir, new DirectoryAttributes($path)) as $step) {
                $done[$step[2]->path()] = true;

                yield $step;
            }
        }

        // Whatever the scan can't find, because it (or a parent) can't be read, or is a symlink with a missing target.
        foreach ($this->linkedPaths() as $path) {
            $rule = $this->nearestRuleByName($path);
            if ($rule !== null && $rule->location() === DirValueObject::LOCATION_BACKEND && !isset($done[$path])) {
                yield from $this->stepsForProcesses(
                    Action::TYPE_LOCATION,
                    $this->locationProcesses,
                    $rule,
                    new DirectoryAttributes($path)
                );
            }
        }

        foreach ($this->exposingDirectories() as $path => $backendDir) {
            yield from $this->stepsForProcesses(
                Action::TYPE_LOCATION,
                $this->locationProcesses,
                $backendDir,
                new DirectoryAttributes($path)
            );
        }
    }

    /**
     * The location is about the directory itself + the content.
     *
     * @return \Generator<int, array{0: DirideaInterface, 1: StorageAttributes, 2: Action}>
     */
    private function stepsForLocation(DirValueObject $dir, StorageAttributes $listContent): \Generator
    {
        if (($this->locationProcesses ?? []) === []) {
            return;
        }

        yield from $this->stepsForProcesses(Action::TYPE_LOCATION, $this->locationProcesses, $dir, $listContent);

        if (!$listContent->isDir()) {
            return;
        }

        foreach ($this->listReadable($listContent->path()) as $subContent) {
            if (
                !isset($this->dirideaDirectories[$subContent->path()])
                &&
                !isset($this->invalidBackendDirectories[$subContent->path()])
            ) {
                yield from $this->stepsForLocation($dir, $subContent);
            }
        }
    }

    /**
     * @return \Generator<int, array{0: DirideaInterface, 1: StorageAttributes, 2: Action}>
     */
    private function stepsForContent(DirValueObject $dir, string $path): \Generator
    {
        $subDirectories = [];

        foreach ($this->listSorted($this->filesystem, $path) as $listContent) {
            // Nested rule: the nearest directory name wins.
            if (isset($this->dirideaDirectories[$listContent->path()])) {
                continue;
            }

            yield from $this->stepsForProcesses(Action::TYPE_VISIBILITY, $this->visibilityProcesses, $dir, $listContent);

            if ($dir->isEncryptDir()) {
                yield from $this->stepsForProcesses(Action::TYPE_ENCRYPT, $this->encryptProcesses, $dir, $listContent);
            }

            if ($dir->isBackupDir()) {
                yield from $this->stepsForProcesses(Action::TYPE_BACKUP, $this->backupProcesses, $dir, $listContent);
            }

            if ($dir->isCacheDir()) {
                yield from $this->stepsForProcesses(Action::TYPE_CACHE, $this->cacheProcesses, $dir, $listContent);
            }

            if ($dir->timingOption() === DirValueObject::TIMING_OPTION_EXPIRE) {
                yield from $this->stepsForProcesses(Action::TYPE_EXPIRE, $this->expireProcesses, $dir, $listContent);
            }

            if ($dir->timingOption() === DirValueObject::TIMING_OPTION_ARCHIVE) {
                yield from $this->stepsForProcesses(Action::TYPE_ARCHIVE, $this->archiveProcesses, $dir, $listContent);
            }

            if ($listContent->isDir()) {
                $subDirectories[] = $listContent->path();
            }
        }

        foreach ($subDirectories as $subDirectory) {
            yield from $this->stepsForContent($dir, $subDirectory);
        }
    }

    /**
     * @param Action::TYPE_*                    $type
     * @param null|array<int, DirideaInterface> $processes
     *
     * @return \Generator<int, array{0: DirideaInterface, 1: StorageAttributes, 2: Action}>
     */
    private function stepsForProcesses(
        string            $type,
        ?array            $processes,
        DirValueObject    $dir,
        StorageAttributes $listContent
    ): \Generator
    {
        foreach ($processes ?? [] as $process) {
            if (!$process->isApplicable($this->filesystem, $dir, $listContent)) {
                continue;
            }

            $description = $process instanceof DescribableInterface
                ? $process->describe($this->filesystem, $dir, $listContent)
                : $type . ': ' . $listContent->path();

            yield [$process, $listContent, new Action($type, $dir, $listContent->path(), $description)];
        }
    }

    /**
     * @return array<int, StorageAttributes>
     */
    private function listSorted(Filesystem $filesystem, string $path): array
    {
        $listContents = $filesystem->listContents($path)->toArray();
        usort(
            $listContents,
            static function (StorageAttributes $a, StorageAttributes $b): int {
                return strcmp($a->path(), $b->path());
            }
        );

        return $listContents;
    }

    private function scanOnce(): void
    {
        if (!$this->scanned) {
            $this->scan($this->filesystem->listContents('.', true));
        }
    }

    /**
     * Returns the reason, if the scan is not complete and only the clean-up is possible.
     *
     * @return null|\Exception
     */
    private function scanForCleanUpAtLeast(): ?\Exception
    {
        try {
            $this->scan($this->filesystem->listContents('.', true));

            return null;
        } catch (\Exception $e) {
            $this->scan($this->listForCleanUp());
            $this->scanned = false;

            return $e;
        }
    }

    /**
     * Everything that can be found without a complete scan: whatever is readable, and whatever is already published.
     *
     * @return \Generator<int, StorageAttributes>
     */
    private function listForCleanUp(): \Generator
    {
        yield from $this->listReadableRecursive('.');

        foreach ($this->linkedPaths() as $path) {
            yield from $this->listReadableRecursive($path);

            foreach ($this->withParents($path) as $directory) {
                yield new DirectoryAttributes($directory);
            }
        }
    }

    /**
     * @return array<int, string>
     */
    private function linkedPaths(): array
    {
        $paths = [];
        foreach ($this->locationProcesses ?? [] as $process) {
            if ($process instanceof LinkedPathsInterface) {
                $paths = array_merge($paths, $process->linkedPaths($this->basePath));
            }
        }

        return array_values(array_unique($paths));
    }

    /**
     * @return \Generator<int, StorageAttributes>
     */
    private function listReadableRecursive(string $path): \Generator
    {
        foreach ($this->listReadable($path) as $listContent) {
            yield $listContent;

            if ($listContent->isDir()) {
                yield from $this->listReadableRecursive($listContent->path());
            }
        }

        // Symlinks are not followed, but the name can be a rule, e.g. if a "backend" directory was moved to another disk.
        $directory = rtrim($this->basePath, '/') . '/' . $path;
        foreach (@scandir($directory) ?: [] as $name) {
            if (is_link($directory . '/' . $name)) {
                yield new DirectoryAttributes($path === '.' ? $name : $path . '/' . $name);
            }
        }
    }

    /**
     * Only for the clean-up: whatever can't be read must not keep the links to other directories in the web root.
     * It is not hidden, the scan or the next step fails because of it.
     *
     * @return array<int, StorageAttributes>
     */
    private function listReadable(string $path): array
    {
        try {
            return $this->listSorted($this->cleanUpFilesystem, $path);
        } catch (\Exception $e) {
            return [];
        }
    }

    /**
     * @param iterable<StorageAttributes> $listContents
     */
    private function scan(iterable $listContents): void
    {
        $this->scanned = false;
        $this->dirideaDirectories = [];
        $this->invalidDirectories = [];
        $this->invalidBackendDirectories = [];

        foreach ($listContents as $listContent) {
            if (!$listContent->isDir()) {
                continue;
            }

            $path = $listContent->path();

            try {
                $dir = DirNameParser::parse($path, $this->basePath);
                if ($dir !== null) {
                    $this->dirideaDirectories[$path] = $dir;
                }
            } catch (InvalidDirNameException $e) {
                $this->invalidDirectories[$path] = $e->getMessage();

                $dir = DirNameParser::parseInvalidBackend($path, $this->basePath);
                if ($dir !== null) {
                    $this->invalidBackendDirectories[$path] = $dir;
                }
            }
        }

        ksort($this->dirideaDirectories, SORT_STRING);
        ksort($this->invalidDirectories, SORT_STRING);
        ksort($this->invalidBackendDirectories, SORT_STRING);

        $this->scanned = true;
    }
}

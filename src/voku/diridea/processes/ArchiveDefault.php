<?php

declare(strict_types=1);

namespace voku\diridea\processes;

use League\Flysystem\Config;
use League\Flysystem\Filesystem;
use League\Flysystem\StorageAttributes;
use voku\diridea\DirValueObject;

/**
 * Moves old files into the "archiv/" directory next to them.
 */
class ArchiveDefault implements ArchiveInterface, DescribableInterface
{
    private const ARCHIVE_DIRECTORY = 'archiv';

    public function isApplicable(Filesystem $filesystem, DirValueObject $options, StorageAttributes $listContent): bool
    {
        return $listContent->isFile()
               &&
               !$this->isArchived($options, $listContent)
               &&
               $filesystem->fileExists($listContent->path())
               &&
               $options->isDue($filesystem->lastModified($listContent->path()));
    }

    public function process(Filesystem $filesystem, DirValueObject $options, StorageAttributes $listContent): void
    {
        $filesystem->move(
            $listContent->path(),
            $this->target($filesystem, $listContent->path()),
            [Config::OPTION_DIRECTORY_VISIBILITY => $options->visibility()]
        );
    }

    public function describe(Filesystem $filesystem, DirValueObject $options, StorageAttributes $listContent): string
    {
        return 'move: ' . $listContent->path() . ' into ' . $this->target($filesystem, $listContent->path());
    }

    private function isArchived(DirValueObject $options, StorageAttributes $listContent): bool
    {
        $pathInDirectory = substr($listContent->path(), strlen($options->path()) + 1);

        return in_array(self::ARCHIVE_DIRECTORY, explode('/', dirname($pathInDirectory)), true);
    }

    /**
     * An already archived file is never overwritten: "log.txt" becomes "log.1.txt", "log.2.txt", ...
     */
    private function target(Filesystem $filesystem, string $path): string
    {
        $directory = dirname($path) . '/' . self::ARCHIVE_DIRECTORY . '/';
        $target = $directory . basename($path);

        $extension = pathinfo($path, PATHINFO_EXTENSION);
        $extension = $extension === '' ? '' : '.' . $extension;

        for ($i = 1; $filesystem->fileExists($target); ++$i) {
            $target = $directory . basename($path, $extension) . '.' . $i . $extension;
        }

        return $target;
    }
}

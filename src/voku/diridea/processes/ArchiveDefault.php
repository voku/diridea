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
        $directory = dirname($path) . '/';
        $archive = $directory . self::ARCHIVE_DIRECTORY . '/';
        $name = basename($path);

        if (!$filesystem->has($archive . $name)) {
            return $archive . $name;
        }

        $extension = pathinfo($path, PATHINFO_EXTENSION);
        $extension = $extension === '' ? '' : '.' . $extension;

        $i = 0;
        do {
            ++$i;
            $name = basename($path, $extension) . '.' . $i . $extension;
            // A file next to it with this name will need the same place in the archive, maybe already in this run.
        } while ($filesystem->has($archive . $name) || $filesystem->has($directory . $name));

        return $archive . $name;
    }
}

<?php

declare(strict_types=1);

namespace voku\diridea\processes;

use League\Flysystem\Filesystem;
use League\Flysystem\StorageAttributes;
use voku\diridea\DirValueObject;

/**
 * Deletes old files and old + empty sub-directories, but never the directory with the rule itself.
 */
class ExpireDefault implements ExpireInterface, DescribableInterface
{
    public function isApplicable(Filesystem $filesystem, DirValueObject $options, StorageAttributes $listContent): bool
    {
        if ($listContent->isDir()) {
            return $options->isDue($listContent->lastModified() ?? time())
                   &&
                   $filesystem->listContents($listContent->path())->toArray() === [];
        }

        return $filesystem->fileExists($listContent->path())
               &&
               $options->isDue($filesystem->lastModified($listContent->path()));
    }

    /**
     * @throws \RuntimeException if an empty directory can't be deleted
     */
    public function process(Filesystem $filesystem, DirValueObject $options, StorageAttributes $listContent): void
    {
        if (!$listContent->isDir()) {
            $filesystem->delete($listContent->path());

            return;
        }

        // Flysystem deletes directories recursively, "rmdir()" only if they are (still) empty:
        // a file that was added in the meantime must survive.
        $directory = rtrim($options->basePath(), '/') . '/' . $listContent->path();
        if (
            !@rmdir($directory)
            &&
            is_dir($directory)
            &&
            $filesystem->listContents($listContent->path())->toArray() === []
        ) {
            throw new \RuntimeException('Could not delete empty directory: ' . $directory);
        }
    }

    public function describe(Filesystem $filesystem, DirValueObject $options, StorageAttributes $listContent): string
    {
        return 'delete: ' . $listContent->path();
    }
}

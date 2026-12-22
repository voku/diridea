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

    public function process(Filesystem $filesystem, DirValueObject $options, StorageAttributes $listContent): void
    {
        if ($listContent->isDir()) {
            $filesystem->deleteDirectory($listContent->path());
        } else {
            $filesystem->delete($listContent->path());
        }
    }

    public function describe(Filesystem $filesystem, DirValueObject $options, StorageAttributes $listContent): string
    {
        return 'delete: ' . $listContent->path();
    }
}

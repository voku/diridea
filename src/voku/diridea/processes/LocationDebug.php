<?php

declare(strict_types=1);

namespace voku\diridea\processes;

use League\Flysystem\Filesystem;
use League\Flysystem\StorageAttributes;
use voku\diridea\DirValueObject;

/**
 * Dry-run: prints what "LocationDefault" would do.
 */
class LocationDebug extends LocationDefault
{
    public function process(Filesystem $filesystem, DirValueObject $options, StorageAttributes $listContent): void
    {
        echo $this->describe($filesystem, $options, $listContent) . "\n";
    }
}

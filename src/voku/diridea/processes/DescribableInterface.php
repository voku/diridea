<?php

declare(strict_types=1);

namespace voku\diridea\processes;

use League\Flysystem\Filesystem;
use League\Flysystem\StorageAttributes;
use voku\diridea\DirValueObject;

/**
 * Optional for every process: tell what "process()" will do, e.g. for "Diridea->plan()".
 */
interface DescribableInterface
{
    public function describe(Filesystem $filesystem, DirValueObject $options, StorageAttributes $listContent): string;
}

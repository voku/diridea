<?php

declare(strict_types=1);

namespace voku\diridea\processes;

/**
 * Optional for location processes: which directories are already published?
 *
 * So the links to "backend" directories can be removed, even if the root directory can't be read completely.
 */
interface LinkedPathsInterface
{
    /**
     * @return array<int, string> <p>The targets of the existing links, relative to the root directory.</p>
     */
    public function linkedPaths(string $basePath): array;
}

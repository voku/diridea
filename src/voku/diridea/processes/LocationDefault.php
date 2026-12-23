<?php

declare(strict_types=1);

namespace voku\diridea\processes;

use League\Flysystem\Filesystem;
use League\Flysystem\StorageAttributes;
use voku\diridea\DirValueObject;

/**
 * Links "web" directories into the public web path and takes care that "backend" directories are not linked there.
 */
class LocationDefault implements LocationInterface, DescribableInterface
{
    private string $publicWebPath;

    public function __construct(string $publicWebPath)
    {
        $this->publicWebPath = $publicWebPath;
    }

    public function isApplicable(Filesystem $filesystem, DirValueObject $options, StorageAttributes $listContent): bool
    {
        if (!$listContent->isDir()) {
            return false;
        }

        $link = $this->link($listContent);

        if ($options->location() === DirValueObject::LOCATION_BACKEND) {
            return is_link($link)
                   &&
                   realpath($link) === realpath($this->target($options, $listContent));
        }

        // The link of a "web" directory is missing or broken, e.g. because the root directory was moved.
        return $listContent->path() === $options->path()
               &&
               (!is_link($link) || !file_exists($link));
    }

    /**
     * @throws \RuntimeException if the symlink can't be created or removed
     */
    public function process(Filesystem $filesystem, DirValueObject $options, StorageAttributes $listContent): void
    {
        $link = $this->link($listContent);

        if (is_link($link) && !@unlink($link)) {
            throw new \RuntimeException('Could not remove symlink: ' . $link);
        }

        if ($options->location() === DirValueObject::LOCATION_BACKEND) {
            return;
        }

        $target = $this->target($options, $listContent);
        if (!@symlink($target, $link)) {
            throw new \RuntimeException('Could not create symlink: ' . $target . ' to ' . $link);
        }
    }

    public function describe(Filesystem $filesystem, DirValueObject $options, StorageAttributes $listContent): string
    {
        if ($options->location() === DirValueObject::LOCATION_BACKEND) {
            return 'remove symlink: ' . $this->link($listContent);
        }

        $link = $this->link($listContent);
        $isBlocked = !is_link($link) && file_exists($link);

        return 'symlink: ' . $this->target($options, $listContent) . ' to ' . $link
               . ($isBlocked ? ' (NOT possible, there already exists something else)' : '');
    }

    private function link(StorageAttributes $listContent): string
    {
        return rtrim($this->publicWebPath, '/') . '/' . basename($listContent->path());
    }

    /**
     * Symlinks are relative to their own location, so the target must be an absolute path.
     */
    private function target(DirValueObject $options, StorageAttributes $listContent): string
    {
        $basePath = $options->basePath();
        if (preg_match('#^(?:[/\\\\]|[a-zA-Z]:)#', $basePath) !== 1) {
            $basePath = getcwd() . '/' . $basePath;
        }

        return rtrim($basePath, '/') . '/' . $listContent->path();
    }
}

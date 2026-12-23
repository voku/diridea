<?php

declare(strict_types=1);

namespace voku\diridea\processes;

use League\Flysystem\Filesystem;
use League\Flysystem\StorageAttributes;
use voku\diridea\DirValueObject;

/**
 * Links "web" directories into the public web path and takes care that "backend" directories are not linked there.
 */
class LocationDefault implements LocationInterface, DescribableInterface, LinkedPathsInterface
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

    public function linkedPaths(string $basePath): array
    {
        $root = realpath($this->absolutePath($basePath));
        $paths = [];

        foreach (@scandir($this->publicWebPath) ?: [] as $name) {
            $link = rtrim($this->publicWebPath, '/') . '/' . $name;
            $target = is_link($link) ? readlink($link) : false;
            if ($root === false || $target === false) {
                continue;
            }

            // Only the parents are resolved: the target itself can be a symlink to somewhere else, or not readable.
            $parent = $this->absolutePath($target, dirname($link));
            $path = '';
            while (dirname($parent) !== $parent) {
                $path = basename($parent) . ($path === '' ? '' : '/' . $path);
                $parent = dirname($parent);

                if (realpath($parent) === $root) {
                    $paths[] = $path;

                    break;
                }
            }
        }

        return $paths;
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
        return rtrim($this->absolutePath($options->basePath()), '/') . '/' . $listContent->path();
    }

    private function absolutePath(string $path, ?string $directory = null): string
    {
        if (preg_match('#^(?:[/\\\\]|[a-zA-Z]:)#', $path) === 1) {
            return $path;
        }

        return ($directory ?? getcwd()) . '/' . $path;
    }
}

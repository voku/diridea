<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Real files + real symlinks, because that is what this library is about.
 *
 * @internal
 */
abstract class TempDirTestCase extends TestCase
{
    protected const DAY = 86400;

    protected string $storage;

    protected string $web;

    private string $root;

    private int $umask;

    protected function setUp(): void
    {
        $this->umask = umask(0022); // the tests check permissions

        $this->root = (string) realpath(sys_get_temp_dir()) . '/diridea_' . bin2hex(random_bytes(6));
        $this->storage = $this->root . '/storage';
        $this->web = $this->root . '/web';

        mkdir($this->storage, 0755, true);
        mkdir($this->web, 0755, true);
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);

        umask($this->umask);
    }

    protected function file(string $path, int $age = 0, string $content = 'content'): void
    {
        $file = $this->storage . '/' . $path;
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0755, true);
        }

        file_put_contents($file, $content);
        touch($file, time() - $age);
    }

    protected function dir(string $path, int $age = 0): void
    {
        mkdir($this->storage . '/' . $path, 0755, true);
        touch($this->storage . '/' . $path, time() - $age);
    }

    protected function mode(string $path): string
    {
        clearstatcache();

        return decoct((int) fileperms($this->storage . '/' . $path) & 0777);
    }

    /**
     * @return array<int, string>
     */
    protected function webLinks(): array
    {
        return array_values(array_diff((array) scandir($this->web), ['.', '..']));
    }

    private function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);

            return;
        }

        foreach (array_diff((array) scandir($path), ['.', '..']) as $child) {
            $this->remove($path . '/' . $child);
        }

        rmdir($path);
    }
}

<?php

declare(strict_types=1);

use League\Flysystem\DirectoryAttributes;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemException;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Flysystem\StorageAttributes;
use Psr\Log\AbstractLogger;
use voku\diridea\Action;
use voku\diridea\Diridea;
use voku\diridea\DirideaFactory;
use voku\diridea\DirNameParser;
use voku\diridea\DirValueObject;
use voku\diridea\processes\EncryptInterface;
use voku\diridea\processes\ExpireDefault;
use voku\diridea\processes\LinkedPathsInterface;
use voku\diridea\processes\LocationDefault;
use voku\diridea\processes\LocationInterface;

/**
 * @internal
 */
final class DirideaTest extends TempDirTestCase
{
    public function testFixture(): void
    {
        $this->expectOutputRegex('#^symlink: .*/supplier_1--web_public_archive30d to #m');

        $diridea = DirideaFactory::createDebug(
            __DIR__ . '/fixture/overview/',
            __DIR__ . '/fixture/web/'
        );

        $this->assertTrue($diridea->run());

        $directories = $diridea->listDirectories();
        $this->assertCount(6, $directories);
        $this->assertTrue($directories['article_images--backend_private_archive7h_encrypt']->isEncryptDir());
        $this->assertSame(7 * 3600, $directories['article_images--backend_private_archive7h_encrypt']->timingValueInSeconds());
        $this->assertSame('web', $directories['article_images--backend_private/supplier_1--web_public_archive30d']->location());
    }

    public function testDebugFactoryOnlyPrints(): void
    {
        $this->file('download--web_public_expire1d/old.zip', 2 * self::DAY);
        $this->file('img--backend_private_archive1d/old.png', 2 * self::DAY);

        $this->expectOutputString(
            "delete: download--web_public_expire1d/old.zip\n"
            . "visibility: img--backend_private_archive1d/old.png to private\n"
            . "move: img--backend_private_archive1d/old.png into img--backend_private_archive1d/archiv/old.png\n"
            . 'symlink: ' . $this->storage . '/download--web_public_expire1d to ' . $this->web . "/download--web_public_expire1d\n"
        );

        $this->assertTrue(DirideaFactory::createDebug($this->storage . '/', $this->web . '/')->run());

        $this->assertFileExists($this->storage . '/download--web_public_expire1d/old.zip');
        $this->assertFileExists($this->storage . '/img--backend_private_archive1d/old.png');
        $this->assertSame([], $this->webLinks());
    }

    /**
     * What was planned is what happens and afterwards there is nothing left to do.
     */
    public function testRunDoesWhatWasPlannedAndIsIdempotent(): void
    {
        $this->file('articles--backend_private/a.txt');
        $this->file('articles--backend_private/sub/b.txt');
        $this->file('articles--backend_private/supplier--web_public_archive30d/new.png');
        $this->file('articles--backend_private/supplier--web_public_archive30d/old.png', 31 * self::DAY);
        $this->file('downloads--web_public_expire1d/old.zip', 2 * self::DAY);
        $this->file('ordinary/old.txt', 999 * self::DAY);

        $planned = $this->descriptions($this->diridea()->plan());
        $this->assertCount(7, $planned);
        $this->assertSame([], $this->webLinks(), 'plan() must not change anything');
        $this->assertSame($planned, $this->descriptions($this->diridea()->plan()));

        $done = [];
        $this->diridea()->run(static function (Action $action) use (&$done): void {
            $done[] = $action;
        });

        $this->assertSame($planned, $this->descriptions($done));
        $this->assertSame([], $this->descriptions($this->diridea()->plan()));
        $this->assertFileExists($this->storage . '/ordinary/old.txt');
        $this->assertSame('644', $this->mode('ordinary/old.txt'));
    }

    public function testOnlyWebDirectoriesAreLinked(): void
    {
        $this->file('secrets--backend_private/sub/password.txt');
        $this->file('uploads--web_public/2024/cat.png', 0, 'meow');
        $this->dir('empty--web_public');

        $this->diridea()->run();

        $this->assertSame(['empty--web_public', 'uploads--web_public'], $this->webLinks());
        $this->assertStringEqualsFile($this->web . '/uploads--web_public/2024/cat.png', 'meow');
    }

    public function testLeakedBackendLinksAreRemoved(): void
    {
        $this->file('secrets--backend_private/sub/password.txt');
        $this->dir('other');
        symlink($this->storage . '/secrets--backend_private', $this->web . '/secrets--backend_private');
        symlink($this->storage . '/secrets--backend_private/sub', $this->web . '/sub');
        symlink($this->storage . '/other', $this->web . '/other');

        $this->diridea()->run();

        $this->assertSame(['other'], $this->webLinks());
        $this->assertFileExists($this->storage . '/secrets--backend_private/sub/password.txt');
    }

    /**
     * The old version accepted (and linked) names which are invalid now.
     */
    public function testLeakedBackendLinksOfInvalidNamesAreRemoved(): void
    {
        $this->file('secrets--backend_private_v2/sub/password.txt');
        $this->file('secrets--backend_private_v2/img--web_public/cat.png');
        $this->file('uploads--web_public_expire30days/a.txt', 99 * self::DAY);
        foreach (['secrets--backend_private_v2', 'secrets--backend_private_v2/sub', 'uploads--web_public_expire30days'] as $path) {
            symlink($this->storage . '/' . $path, $this->web . '/' . basename($path));
        }

        $planned = $this->descriptions($this->diridea()->plan());
        $this->assertCount(3, $planned);
        $this->diridea()->run();

        $this->assertSame(['img--web_public', 'uploads--web_public_expire30days'], $this->webLinks());
        $this->assertFileExists($this->storage . '/uploads--web_public_expire30days/a.txt', 'an invalid rule is not applied');
        $this->assertSame('644', $this->mode('secrets--backend_private_v2/sub/password.txt'), 'an invalid rule is not applied');
        $this->assertSame([], $this->descriptions($this->diridea()->plan()));
    }

    public function testPermissionsAreSetBeforeADirectoryIsLinked(): void
    {
        $this->file('a--web_private/a.txt');
        $this->file('b--backend_private/b.txt');
        symlink($this->storage . '/b--backend_private', $this->web . '/b--backend_private');

        $this->assertSame(
            ['location', 'visibility', 'visibility', 'location'],
            array_map(
                static function (Action $action): string {
                    return $action->type();
                },
                $this->diridea()->plan()
            )
        );
    }

    public function testBlockedLinkDoesNotKeepLeakedLinks(): void
    {
        $this->dir('a--web_public');
        mkdir($this->web . '/a--web_public');
        $this->file('z--backend_private/password.txt');
        symlink($this->storage . '/z--backend_private', $this->web . '/z--backend_private');

        $this->assertStringContainsString('already exists', $this->descriptions($this->diridea()->plan())[2]);

        try {
            $this->diridea()->run();
            $this->fail('the link should be blocked');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Could not create symlink', $e->getMessage());
        }

        $this->assertSame(['a--web_public'], $this->webLinks());
        $this->assertSame('600', $this->mode('z--backend_private/password.txt'));
    }

    public function testLinkThatCanNotBeRemovedDoesNotKeepOtherLeakedLinks(): void
    {
        foreach (['a', 'b', 'c'] as $name) {
            $this->file($name . '--backend_private/password.txt');
            symlink($this->storage . '/' . $name . '--backend_private', $this->web . '/' . $name . '--backend_private');
        }
        $this->dir('uploads--web_public');

        $diridea = new Diridea(LocalFilesystemAdapter::class, $this->storage, null, null, [$this->locationThatFailsFor('a', 'b')]);

        $done = [];
        try {
            $diridea->run(static function (Action $action) use (&$done): void {
                $done[] = $action->path();
            });
            $this->fail('the links should not be removable');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('symlink: a--backend_private', $e->getMessage());
            $this->assertStringContainsString('symlink: b--backend_private', $e->getMessage());
        }

        $this->assertSame(['c--backend_private'], $done, 'nothing new is linked as long as the clean-up is not complete');
        $this->assertSame(['a--backend_private', 'b--backend_private'], $this->webLinks());
    }

    public function testWebDirectoryWithABackendDirectoryIsNotLinked(): void
    {
        $this->file('up--web_private/sub/secret--backend_private/deep--backend_public/password.txt');
        $this->file('up--web_private/img--web_public/cat.png');
        $this->file('up--web_private/readme.txt');
        $this->file('typo--web_public/secret--backend_private_v2/password.txt');
        $this->file('ok--web_public/a.txt');

        $diridea = $this->diridea();
        $planned = $this->descriptions($diridea->plan());
        $diridea->run();

        $this->assertSame(['img--web_public', 'ok--web_public'], $this->webLinks());
        $this->assertCount(2, preg_grep('/^symlink/', $planned) ?: []);
        $this->assertSame('600', $this->mode('up--web_private/readme.txt'), 'the other rules are still applied');
        $this->assertSame([], $this->descriptions($diridea->plan()));
        $this->assertSame(
            [
                'typo--web_public' => ['typo--web_public/secret--backend_private_v2'],
                'up--web_private'  => ['up--web_private/sub/secret--backend_private'],
            ],
            $diridea->blockedDirectories()
        );
    }

    public function testWebDirectoryIsLinkedAfterTheBackendDirectoryWasMoved(): void
    {
        $this->file('up--web_public/secret--backend_private/password.txt');
        $this->diridea()->run();
        $this->assertSame([], $this->webLinks());

        rename($this->storage . '/up--web_public/secret--backend_private', $this->storage . '/secret--backend_private');
        $this->diridea()->run();

        $this->assertSame(['up--web_public'], $this->webLinks());
        $this->assertSame([], $this->diridea()->blockedDirectories());
    }

    /**
     * Older versions linked every sub-directory of a rule, and names which are invalid now.
     */
    public function testExistingLinksToParentsOfABackendDirectoryAreRemoved(): void
    {
        $this->file('up--web_public/sub/x--backend_private/password.txt');
        $this->file('up--web_public/pics/cat.png');
        $this->file('old--web_public_v2/deep/y--backend_private/password.txt');
        $this->file('z--backend_private/inner/img--web_public/w--backend_private/password.txt');
        $this->file('other/v--backend_private/password.txt');
        $paths = [
            'up--web_public',
            'up--web_public/sub',
            'up--web_public/pics',
            'old--web_public_v2',
            'old--web_public_v2/deep',
            'z--backend_private/inner',
            'z--backend_private/inner/img--web_public',
            'other',
        ];
        foreach ($paths as $path) {
            symlink($this->storage . '/' . $path, $this->web . '/' . basename($path));
        }

        $planned = $this->descriptions($this->diridea()->plan());
        $done = [];
        $this->diridea()->run(static function (Action $action) use (&$done): void {
            $done[] = $action->description();
        });

        $this->assertSame($planned, $done);
        $this->assertCount(6, preg_grep('/^remove symlink/', $done) ?: []);
        $this->assertSame(['other', 'pics'], $this->webLinks(), 'a link to a directory without a rule is not from Diridea');
        $this->assertSame([], $this->descriptions($this->diridea()->plan()));
    }

    public function testSymlinkInTheStorageDoesNotKeepLeakedLinks(): void
    {
        $this->storageWithSymlinkAndLeakedLinks();
        $diridea = $this->diridea();

        $planError = '';
        try {
            $diridea->plan();
        } catch (\RuntimeException $e) {
            $planError = $e->getMessage();
        }
        $this->assertCount(5, $this->webLinks(), 'the plan changes nothing');

        $done = [];
        try {
            $diridea->run(static function (Action $action) use (&$done): void {
                $done[] = $action->description();
            });
            $this->fail('the symlink in the storage should be reported');
        } catch (FilesystemException $e) {
            $this->assertStringContainsString($this->storage . '/ok--web_public/in', $e->getMessage());
            $this->assertStringContainsString($e->getMessage(), $planError);
        }

        $this->assertSame(['ok--web_public'], $this->webLinks());
        $this->assertCount(4, $done);
        foreach ($done as $description) {
            $this->assertStringContainsString($description, $planError, 'the plan contains the clean-up');
        }
        $this->assertSame('644', $this->mode('a--backend_private/sub/password.txt'), 'nothing else is applied');
        $this->assertFileExists($this->storage . '/old--backend_private_expire1d/a.txt');

        // A second run has nothing to clean up, but it still reports the symlink.
        foreach (['plan', 'run', 'listDirectories', 'warnings'] as $method) {
            try {
                $diridea->{$method}();
                $this->fail($method . '() should report the symlink');
            } catch (FilesystemException $e) {
                $this->assertStringContainsString('ok--web_public/in', $e->getMessage());
            }
        }

        unlink($this->storage . '/ok--web_public/in');
        $diridea->run();
        $this->assertSame('600', $this->mode('a--backend_private/sub/password.txt'));
        $this->assertSame(['new--web_public', 'ok--web_public'], $this->webLinks());
    }

    public function testSymlinkInTheStorageAndLinkThatCanNotBeRemovedAreBothReported(): void
    {
        $this->storageWithSymlinkAndLeakedLinks();
        $diridea = new Diridea(LocalFilesystemAdapter::class, $this->storage, null, null, [$this->locationThatFailsFor('a')]);

        try {
            $diridea->run();
            $this->fail('both problems should be reported');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Could not remove symlink: a--backend_private', $e->getMessage());
            $this->assertStringContainsString($this->storage . '/ok--web_public/in', $e->getMessage());
        }

        $this->assertSame(['a--backend_private', 'ok--web_public', 'sub'], $this->webLinks());
    }

    public function testUnreadableDirectoryDoesNotKeepLeakedLinks(): void
    {
        foreach (['a', 'z'] as $name) {
            $this->file($name . '--backend_private/sub_' . $name . '/password.txt');
            symlink($this->storage . '/' . $name . '--backend_private', $this->web . '/' . $name . '--backend_private');
            symlink($this->storage . '/' . $name . '--backend_private/sub_' . $name, $this->web . '/sub_' . $name);
        }
        $this->dir('b--backend_private/deep');
        symlink($this->storage . '/b--backend_private/deep', $this->web . '/deep');
        $this->dir('new--web_public');
        chmod($this->storage . '/b--backend_private', 0000);

        $isRoot = is_readable($this->storage . '/b--backend_private');
        if ($isRoot) { // "root" can read everything
            chmod($this->web, 0777);
            posix_seteuid(65534);
        }

        try {
            $this->diridea()->run();
            $error = '';
        } catch (\Exception $e) {
            $error = $e->getMessage();
        } finally {
            if ($isRoot) {
                posix_seteuid(0);
            }
            chmod($this->storage . '/b--backend_private', 0755);
        }

        $this->assertStringContainsString('b--backend_private', $error);
        $this->assertSame([], $this->webLinks());
    }

    /**
     * @dataProvider provideMovedDirectories
     *
     * @param array<int, string>    $directories
     * @param array<string, string> $moved
     * @param array<int, string>    $links
     */
    public function testMovedDirectoryWithASymlinkDoesNotKeepLeakedLinks(array $directories, array $moved, array $links): void
    {
        foreach ($directories as $directory) {
            $this->file($directory . '/password.txt');
        }
        foreach ($moved as $target => $path) {
            symlink($this->storage . '/' . $target, $this->storage . '/root/' . $path);
        }
        $this->dir('root/new--web_public');
        foreach ($links as $path) {
            symlink($this->storage . '/root/' . $path, $this->web . '/' . basename($path));
        }

        $diridea = DirideaFactory::create($this->storage . '/root', $this->web);

        $planError = '';
        try {
            $diridea->plan();
        } catch (\RuntimeException $e) {
            $planError = $e->getMessage();
        }

        try {
            $diridea->run();
            $this->fail('the symlink should be reported');
        } catch (FilesystemException $e) {
            $this->assertStringContainsString($this->storage . '/root/', $e->getMessage());
        }

        $this->assertSame([], $this->webLinks());
        $this->assertSame(count($links), substr_count($planError, 'remove symlink: '), 'every link is planned once');
    }

    /**
     * @return array<string, array{0: array<int, string>, 1: array<string, string>, 2: array<int, string>}>
     */
    public function provideMovedDirectories(): array
    {
        return [
            'the "backend" directory' => [
                ['disk/x/sub', 'root/other'],
                ['disk/x' => 'secret--backend_private'],
                ['secret--backend_private', 'secret--backend_private/sub'],
            ],
            'a parent' => [
                ['disk/project/secret--backend_private/sub', 'root/other'],
                ['disk/project' => 'project'],
                ['project/secret--backend_private', 'project/secret--backend_private/sub'],
            ],
            'only the link to a sub-directory is left' => [
                ['disk/x/sub/deep', 'root/other'],
                ['disk/x' => 'secret--backend_private'],
                ['secret--backend_private/sub/deep'],
            ],
            'a "backend" directory in a "web" directory' => [
                ['disk/x', 'root/up--web_public/sub'],
                ['disk/x' => 'up--web_public/sub/secret--backend_private'],
                ['up--web_public', 'up--web_public/sub'],
            ],
            'a "web" directory with a "backend" directory' => [
                ['disk/up/secret--backend_private', 'root/other'],
                ['disk/up' => 'up--web_public'],
                ['up--web_public'],
            ],
        ];
    }

    /**
     * @dataProvider provideLinksWithAMissingTarget
     */
    public function testLinkWithAMissingTargetIsOnlyRemovedIfItLeadsToTheBackendDirectory(
        string $path,
        string $linkTarget,
        bool $scanFails,
        bool $isRemoved
    ): void {
        $this->dir('root/other');
        symlink($this->storage . '/disk/not-mounted', $this->storage . '/root/' . explode('/', $path)[0]);
        symlink($this->storage . '/' . $linkTarget, $this->web . '/' . basename($path));
        if ($scanFails) {
            $this->dir('disk/other');
            symlink($this->storage . '/disk/other', $this->storage . '/root/z');
        }

        $diridea = DirideaFactory::create($this->storage . '/root', $this->web);

        try {
            $isPlanned = $diridea->plan() !== [];
            $this->assertFalse($scanFails);
        } catch (\RuntimeException $e) {
            // Old Flysystem versions also stop at a symlink with a missing target.
            $isPlanned = strpos($e->getMessage(), 'remove symlink: ') !== false;
        }

        try {
            $diridea->run();
            $this->assertFalse($scanFails);
        } catch (FilesystemException $e) {
            $this->assertStringContainsString($this->storage . '/root/', $e->getMessage());
        }

        $this->assertSame($isRemoved, $isPlanned);
        $this->assertSame($isRemoved ? [] : [basename($path)], $this->webLinks());
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: bool, 3: bool}>
     */
    public function provideLinksWithAMissingTarget(): array
    {
        $links = [
            'to the directory' => ['secret--backend_private', 'root/secret--backend_private', true],
            'to a sub-directory' => ['secret--backend_private/sub', 'root/secret--backend_private/sub', true],
            'to a directory in a moved parent' => ['project/secret--backend_private', 'root/project/secret--backend_private', true],
            'to an invalid name' => ['secret--backend_private_v2', 'root/secret--backend_private_v2', true],
            'to somewhere else' => ['secret--backend_private', 'disk/something-else', false],
            'to a "web" directory' => ['up--web_public', 'root/up--web_public', false],
        ];

        $data = [];
        foreach ($links as $name => [$path, $linkTarget, $isRemoved]) {
            $data[$name] = [$path, $linkTarget, false, $isRemoved];
            $data[$name . ', the scan fails'] = [$path, $linkTarget, true, $isRemoved];
        }

        return $data;
    }

    public function testLinkedPathsOfACustomProcessCanNotStopTheCleanUp(): void
    {
        $this->dir('root/other');
        $this->dir('disk');
        symlink($this->storage . '/disk', $this->storage . '/root/z');

        $process = new class () implements LocationInterface, LinkedPathsInterface {
            public function isApplicable(Filesystem $filesystem, DirValueObject $options, StorageAttributes $listContent): bool
            {
                return false;
            }

            public function process(Filesystem $filesystem, DirValueObject $options, StorageAttributes $listContent): void
            {
            }

            public function linkedPaths(string $basePath): array
            {
                return ['/x/y', '/', ''];
            }
        };

        $this->expectException(FilesystemException::class);
        (new Diridea(LocalFilesystemAdapter::class, $this->storage . '/root', null, null, [$process]))->run();
    }

    /**
     * Flysystem refuses to read a directory with such a name.
     */
    public function testNameWithAControlCharacterDoesNotKeepLeakedLinks(): void
    {
        $this->file("a\tb--backend_private/password.txt");
        $this->file('z--backend_private/password.txt');
        symlink($this->storage . '/z--backend_private', $this->web . '/z--backend_private');

        try {
            $this->diridea()->run();
            $this->fail('the name should be reported');
        } catch (FilesystemException $e) {
            $this->assertStringContainsString("a\tb--backend_private", $e->getMessage());
        }

        $this->assertSame([], $this->webLinks());
    }

    private function storageWithSymlinkAndLeakedLinks(): void
    {
        $this->file('a--backend_private/sub/password.txt');
        $this->file('old--backend_private_expire1d/a.txt', 99 * self::DAY);
        $this->file('up--web_public/z--backend_private/password.txt');
        $this->file('ok--web_public/a.txt');
        $this->dir('new--web_public');
        symlink(__FILE__, $this->storage . '/ok--web_public/in');

        foreach (['a--backend_private', 'a--backend_private/sub', 'old--backend_private_expire1d', 'up--web_public', 'ok--web_public'] as $path) {
            symlink($this->storage . '/' . $path, $this->web . '/' . basename($path));
        }
    }

    private function locationThatFailsFor(string ...$prefixes): LocationDefault
    {
        return new class($this->web, $prefixes) extends LocationDefault {
            /**
             * @var array<int, string>
             */
            private array $prefixes;

            /**
             * @param array<int, string> $prefixes
             */
            public function __construct(string $publicWebPath, array $prefixes)
            {
                parent::__construct($publicWebPath);

                $this->prefixes = $prefixes;
            }

            public function process(Filesystem $filesystem, DirValueObject $options, StorageAttributes $listContent): void
            {
                if (in_array($options->prefix(), $this->prefixes, true)) {
                    throw new \RuntimeException('Could not remove symlink: ' . $listContent->path());
                }

                parent::process($filesystem, $options, $listContent);
            }
        };
    }

    public function testForeignLinkWithTheNameOfABackendDirectoryIsKept(): void
    {
        $this->file('secrets--backend_private/sub/password.txt');
        $this->dir('elsewhere/sub');
        symlink($this->storage . '/elsewhere/sub', $this->web . '/sub');

        $this->diridea()->run();

        $this->assertSame(['sub'], $this->webLinks());
    }

    public function testBrokenLinkIsRepaired(): void
    {
        $this->file('uploads--web_public/cat.png');
        symlink('/this/was/moved/uploads--web_public', $this->web . '/uploads--web_public');

        $this->diridea()->run();

        $this->assertFileExists($this->web . '/uploads--web_public/cat.png');
    }

    public function testRelativePathWithoutTrailingSlash(): void
    {
        $this->file('uploads--web_public/cat.png');

        $cwd = (string) getcwd();
        chdir(dirname($this->storage));

        try {
            DirideaFactory::create('storage', 'web')->run();
        } finally {
            chdir($cwd);
        }

        $this->assertFileExists($this->web . '/uploads--web_public/cat.png');
    }

    public function testVisibility(): void
    {
        $this->file('secrets--backend_private/sub/a.txt');
        $this->file('shared--backend_public/sub/b.txt');
        chmod($this->storage . '/shared--backend_public/sub', 0700);
        chmod($this->storage . '/shared--backend_public/sub/b.txt', 0600);

        $this->diridea()->run();

        $this->assertSame('700', $this->mode('secrets--backend_private/sub'));
        $this->assertSame('600', $this->mode('secrets--backend_private/sub/a.txt'));
        $this->assertSame('750', $this->mode('shared--backend_public/sub'));
        $this->assertSame('640', $this->mode('shared--backend_public/sub/b.txt'));
    }

    public function testExpire(): void
    {
        $this->file('tmp--backend_private_expire1d/new.txt', self::DAY - 60);
        $this->file('tmp--backend_private_expire1d/old.txt', self::DAY + 60);
        $this->file('tmp--backend_private_expire1d/sub/old.txt', self::DAY + 60);
        $this->dir('tmp--backend_private_expire1d/empty_new');
        $this->dir('tmp--backend_private_expire1d/empty_old', self::DAY + 60);
        $this->file('tmp--backend_private_expire1d/keep--backend_private/old.txt', self::DAY + 60);

        $this->diridea()->run();

        $dir = $this->storage . '/tmp--backend_private_expire1d';
        $this->assertFileExists($dir . '/new.txt');
        $this->assertFileDoesNotExist($dir . '/old.txt');
        $this->assertFileDoesNotExist($dir . '/sub/old.txt');
        $this->assertDirectoryExists($dir . '/empty_new');
        $this->assertDirectoryDoesNotExist($dir . '/empty_old');
        $this->assertFileExists($dir . '/keep--backend_private/old.txt', 'the nested rule has no expiration');
    }

    public function testExpireNeverDeletesAFileThatWasJustAdded(): void
    {
        $this->dir('tmp--backend_private_expire1d/sub', 2 * self::DAY);
        $rule = DirNameParser::parse('tmp--backend_private_expire1d', $this->storage);
        $this->assertNotNull($rule);
        $filesystem = new Filesystem(new LocalFilesystemAdapter($this->storage));
        $sub = new DirectoryAttributes('tmp--backend_private_expire1d/sub', null, time() - 2 * self::DAY);

        $process = new ExpireDefault();
        $this->assertTrue($process->isApplicable($filesystem, $rule, $sub));
        $this->file('tmp--backend_private_expire1d/sub/fresh.txt');
        $process->process($filesystem, $rule, $sub);

        $this->assertFileExists($this->storage . '/tmp--backend_private_expire1d/sub/fresh.txt');
    }

    public function testExpireKeepsTheRuleDirectoryItself(): void
    {
        $this->dir('tmp--backend_private_expire1d', 9 * self::DAY);

        $this->diridea()->run();

        $this->assertDirectoryExists($this->storage . '/tmp--backend_private_expire1d');
    }

    public function testArchiveMovesFilesOnlyOnce(): void
    {
        $this->file('logs--backend_private_archive1d/new.log');
        $this->file('logs--backend_private_archive1d/old.log', 2 * self::DAY);
        $this->file('logs--backend_private_archive1d/sub/old.log', 2 * self::DAY);

        $this->diridea()->run();
        $this->diridea()->run();
        $this->diridea()->run();

        $dir = $this->storage . '/logs--backend_private_archive1d';
        $this->assertFileExists($dir . '/new.log');
        $this->assertFileExists($dir . '/archiv/old.log');
        $this->assertFileExists($dir . '/sub/archiv/old.log');
        $this->assertDirectoryDoesNotExist($dir . '/archiv/archiv');
        $this->assertDirectoryDoesNotExist($dir . '/sub/archiv/archiv');
    }

    public function testArchiveNeverOverwritesFiles(): void
    {
        $dir = $this->storage . '/logs--backend_private_archive1d';

        foreach (['january', 'february', 'march'] as $month) {
            $this->file('logs--backend_private_archive1d/app.log', 2 * self::DAY, $month);
            $this->file('logs--backend_private_archive1d/README', 2 * self::DAY, $month);
            $this->diridea()->run();
        }

        $this->assertStringEqualsFile($dir . '/archiv/app.log', 'january');
        $this->assertStringEqualsFile($dir . '/archiv/app.1.log', 'february');
        $this->assertStringEqualsFile($dir . '/archiv/app.2.log', 'march');
        $this->assertStringEqualsFile($dir . '/archiv/README.2', 'march');
    }

    public function testArchiveTargetsAreFreeAndPlanned(): void
    {
        $dir = 'logs--backend_private_archive1d';
        $this->file($dir . '/archiv/app.log', 0, 'january');
        $this->file($dir . '/app.log', 2 * self::DAY, 'march');
        $this->file($dir . '/app.1.log', 2 * self::DAY, 'february');
        $this->file($dir . '/archiv/error.log');
        $this->dir($dir . '/archiv/error.1.log');
        $this->file($dir . '/error.log', 2 * self::DAY, 'error');

        $planned = $this->descriptions($this->diridea()->plan());
        $done = [];
        $this->diridea()->run(static function (Action $action) use (&$done): void {
            $done[] = $action;
        });

        $this->assertSame($planned, $this->descriptions($done));
        $this->assertStringEqualsFile($this->storage . '/' . $dir . '/archiv/app.log', 'january');
        $this->assertStringEqualsFile($this->storage . '/' . $dir . '/archiv/app.1.log', 'february');
        $this->assertStringEqualsFile($this->storage . '/' . $dir . '/archiv/app.2.log', 'march');
        $this->assertStringEqualsFile($this->storage . '/' . $dir . '/archiv/error.2.log', 'error');
    }

    public function testCustomProcessAndLogger(): void
    {
        $this->file('contracts--backend_private_encrypt/a.txt');
        $this->file('other--backend_private/a.txt');

        $process = new class() implements EncryptInterface {
            /**
             * @var array<int, string>
             */
            public array $paths = [];

            public function isApplicable(Filesystem $filesystem, DirValueObject $options, StorageAttributes $listContent): bool
            {
                return $listContent->isFile();
            }

            public function process(Filesystem $filesystem, DirValueObject $options, StorageAttributes $listContent): void
            {
                $this->paths[] = $listContent->path();
            }
        };

        $logger = $this->logger();
        $diridea = new Diridea(LocalFilesystemAdapter::class, $this->storage, $logger, null, null, null, null, null, [$process]);

        $actions = $diridea->plan();
        $this->assertSame([], $process->paths);
        $this->assertCount(1, $actions);
        $this->assertSame(Action::TYPE_ENCRYPT, $actions[0]->type());
        $this->assertSame('contracts--backend_private_encrypt/a.txt', $actions[0]->path());
        $this->assertSame('contracts--backend_private_encrypt', $actions[0]->directory()->path());

        $diridea->run();
        $this->assertSame(['contracts--backend_private_encrypt/a.txt'], $process->paths);
        $this->assertSame([], $diridea->warnings());
        $this->assertContains('debug: encrypt: contracts--backend_private_encrypt/a.txt', $logger->messages);
    }

    public function testBrokenPromisesAreReported(): void
    {
        $this->dir('a--web_publik');
        $this->dir('b--backend_private_encrypt_backup_cache');
        $this->dir('c--backend_private/img--web_public');
        $this->dir('d--backend_private/img--web_public');
        $this->dir('e--web_public/sub/secret--backend_private');

        $logger = $this->logger();
        $diridea = DirideaFactory::create($this->storage, $this->web, null, $logger);
        $this->assertCount(1, $diridea->plan(), 'only one link per name, and none for "e--web_public"');
        $diridea->run();
        $this->assertSame([], $diridea->plan());

        $expected = [
            'a--web_publik: ignored, unknown visibility "publik", did you mean "public"?',
            'b--backend_private_encrypt_backup_cache: files are NOT encrypted, there is no encrypt process',
            'b--backend_private_encrypt_backup_cache: files are NOT backed up, there is no backup process',
            'b--backend_private_encrypt_backup_cache: files are NOT cached, there is no cache process',
            'd--backend_private/img--web_public: can\'t be linked into the web root, "c--backend_private/img--web_public" has the same name',
            'e--web_public: NOT linked into the web root, because of "backend" directories in it, move them out first: e--web_public/sub/secret--backend_private',
        ];
        $this->assertSame($expected, $diridea->warnings());
        foreach ($expected as $message) {
            $this->assertContains('warning: ' . $message, $logger->messages);
        }

        $this->assertSame(['a--web_publik'], array_keys($diridea->invalidDirectories()));
        $this->assertSame(
            [
                'b--backend_private_encrypt_backup_cache',
                'c--backend_private',
                'c--backend_private/img--web_public',
                'd--backend_private',
                'd--backend_private/img--web_public',
                'e--web_public',
                'e--web_public/sub/secret--backend_private',
            ],
            array_keys($diridea->listDirectories())
        );
    }

    private function diridea(): Diridea
    {
        return DirideaFactory::create($this->storage, $this->web);
    }

    /**
     * @param array<int, Action> $actions
     *
     * @return array<int, string>
     */
    private function descriptions(array $actions): array
    {
        return array_map(
            static function (Action $action): string {
                return $action->description();
            },
            $actions
        );
    }

    private function logger(): AbstractLogger
    {
        return new class() extends AbstractLogger {
            /**
             * @var array<int, string>
             */
            public array $messages = [];

            public function log($level, $message, array $context = []): void
            {
                $this->messages[] = $level . ': ' . $message;
            }
        };
    }
}

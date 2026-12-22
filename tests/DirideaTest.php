<?php

declare(strict_types=1);

use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Flysystem\StorageAttributes;
use Psr\Log\AbstractLogger;
use voku\diridea\Action;
use voku\diridea\Diridea;
use voku\diridea\DirideaFactory;
use voku\diridea\DirValueObject;
use voku\diridea\processes\EncryptInterface;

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
            'symlink: ' . $this->storage . '/download--web_public_expire1d to ' . $this->web . "/download--web_public_expire1d\n"
            . "delete: download--web_public_expire1d/old.zip\n"
            . "visibility: img--backend_private_archive1d/old.png to private\n"
            . "move: img--backend_private_archive1d/old.png into img--backend_private_archive1d/archiv/old.png\n"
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

        $logger = $this->logger();
        $diridea = DirideaFactory::create($this->storage, $this->web, null, $logger);
        $diridea->run();

        $expected = [
            'a--web_publik: ignored, unknown visibility "publik", did you mean "public"?',
            'b--backend_private_encrypt_backup_cache: files are NOT encrypted, there is no encrypt process',
            'b--backend_private_encrypt_backup_cache: files are NOT backed up, there is no backup process',
            'b--backend_private_encrypt_backup_cache: files are NOT cached, there is no cache process',
            'd--backend_private/img--web_public: can\'t be linked into the web root, "c--backend_private/img--web_public" has the same name',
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

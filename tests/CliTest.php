<?php

declare(strict_types=1);

use voku\diridea\Cli;

/**
 * @internal
 */
final class CliTest extends TempDirTestCase
{
    public function testExplain(): void
    {
        [$exitCode, $stdout] = $this->cli('explain', 'some/path/uploads--web_public_expire1d/', 'plain', '--web_public');

        $this->assertSame(Cli::EXIT_OK, $exitCode);
        $this->assertStringContainsString("uploads--web_public_expire1d\n  - linked into the web root\n", $stdout);
        $this->assertStringContainsString("plain\n  - an ordinary directory, without a rule\n", $stdout);
        $this->assertStringContainsString("--web_public\n  - linked into the web root\n", $stdout);

        [$exitCode, $stdout] = $this->cli('explain', 'a--web_publik_expire1d');
        $this->assertSame(Cli::EXIT_ERROR, $exitCode);
        $this->assertStringContainsString('did you mean "public"?', $stdout);
    }

    public function testList(): void
    {
        $this->dir('uploads--web_public');
        $this->assertSame(
            [
                Cli::EXIT_OK,
                "uploads--web_public\n  - linked into the web root\n  - files are readable by the owner and the group\n",
                '',
            ],
            $this->cli('list', '--path', $this->storage)
        );

        $this->dir('uploads--web_publik');
        [$exitCode, $stdout] = $this->cli('list', '--path=' . $this->storage);
        $this->assertSame(Cli::EXIT_ERROR, $exitCode);
        $this->assertStringContainsString("uploads--web_publik\n  - INVALID: ", $stdout);
    }

    public function testRun(): void
    {
        $this->file('tmp--backend_private_expire1d_encrypt/old.txt', 2 * self::DAY);
        $file = $this->storage . '/tmp--backend_private_expire1d_encrypt/old.txt';
        $arguments = ['run', '--path=' . $this->storage, '--web-path=' . $this->web];

        [$exitCode, $dryRun, $stderr] = $this->cli(...array_merge($arguments, ['--dry-run']));
        $this->assertSame(Cli::EXIT_OK, $exitCode);
        $this->assertStringContainsString("1 rule(s), 2 action(s) planned, nothing was changed\n", $dryRun);
        $this->assertStringContainsString('files are NOT encrypted', $stderr);
        $this->assertFileExists($file);

        [$exitCode, $stdout] = $this->cli(...$arguments);
        $this->assertSame(Cli::EXIT_OK, $exitCode);
        $this->assertSame(str_replace(' planned, nothing was changed', ' done', $dryRun), $stdout);
        $this->assertFileDoesNotExist($file);
    }

    public function testRunReportsInvalidNames(): void
    {
        $this->dir('tmp--backend_privat');
        $this->file('ok--backend_private_expire1d/old.txt', 2 * self::DAY);
        $arguments = ['run', '--path=' . $this->storage, '--web-path=' . $this->web];

        [$exitCode, , $stderr] = $this->cli(...array_merge($arguments, ['--dry-run']));
        $this->assertSame(Cli::EXIT_ERROR, $exitCode);
        $this->assertStringContainsString('tmp--backend_privat: ignored', $stderr);

        [$exitCode] = $this->cli(...$arguments);
        $this->assertSame(Cli::EXIT_ERROR, $exitCode);
        $this->assertFileDoesNotExist($this->storage . '/ok--backend_private_expire1d/old.txt', 'the valid rules are applied');
    }

    public function testBlockedDirectoriesAreReported(): void
    {
        $this->file('up--web_public/secret--backend_private/password.txt');
        $this->file('ok--web_public/a.txt');

        [$exitCode, $stdout] = $this->cli('list', '--path=' . $this->storage);
        $this->assertSame(Cli::EXIT_ERROR, $exitCode);
        $this->assertStringContainsString("up--web_public\n  - BLOCKED: not linked, move out first: up--web_public/secret--backend_private\n", $stdout);

        foreach ([['--dry-run'], []] as $options) {
            [$exitCode, $stdout, $stderr] = $this->cli('run', '--path=' . $this->storage, '--web-path=' . $this->web, ...$options);
            $this->assertSame(Cli::EXIT_ERROR, $exitCode);
            $this->assertStringContainsString('Warning: up--web_public: NOT linked into the web root', $stderr);
            $this->assertStringContainsString('up--web_public/secret--backend_private', $stderr);
            $this->assertStringContainsString('/ok--web_public', $stdout);
        }

        $this->assertSame(['ok--web_public'], $this->webLinks());
    }

    public function testHelp(): void
    {
        foreach ([['help'], ['-h'], ['--help'], ['list', '--help'], ['run', '--path=x', '-h'], ['explain', '--help']] as $arguments) {
            [$exitCode, $stdout] = $this->cli(...$arguments);
            $this->assertSame(Cli::EXIT_OK, $exitCode);
            $this->assertStringContainsString('Usage:', $stdout);
        }

        // ... but not as a value
        $this->assertStringContainsString("help\n  - an ordinary directory", $this->cli('explain', 'help')[1]);
        $this->dir('help/a--web_public');
        $cwd = (string) getcwd();
        chdir($this->storage);

        try {
            $this->assertStringContainsString('a--web_public', $this->cli('list', '--path', 'help')[1]);
        } finally {
            chdir($cwd);
        }
    }

    public function testRunReportsFailures(): void
    {
        $this->dir('uploads--web_public');
        mkdir($this->web . '/uploads--web_public'); // the place for the link is already taken

        [$exitCode, , $stderr] = $this->cli('run', '--path=' . $this->storage, '--web-path=' . $this->web);

        $this->assertSame(Cli::EXIT_ERROR, $exitCode);
        $this->assertStringContainsString('Could not create symlink', $stderr);
    }

    /**
     * @dataProvider wrongUsages
     */
    public function testWrongUsage(string $message, string ...$arguments): void
    {
        [$exitCode, $stdout, $stderr] = $this->cli(...$arguments);

        $this->assertSame(Cli::EXIT_USAGE, $exitCode);
        $this->assertSame('', $stdout);
        $this->assertStringContainsString($message, $stderr);
    }

    /**
     * @return array<int, array<int, string>>
     */
    public function wrongUsages(): array
    {
        return [
            ['missing command'],
            ['unknown command "destroy"', 'destroy'],
            ['missing <directory-name>', 'explain'],
            ['missing option "--path=<dir>"', 'list'],
            ['missing option "--path=<dir>"', 'list', '--path'],
            ['unknown option "--web-path"', 'list', '--web-path=x'],
            ['unexpected argument "x"', 'list', 'x'],
            ['missing option "--web-path=<dir>"', 'run', '--path=' . __DIR__],
            ['"--dry-run" has no value', 'run', '--dry-run=false'],
        ];
    }

    public function testMissingDirectoryIsNotCreated(): void
    {
        [$exitCode, , $stderr] = $this->cli('list', '--path=' . $this->storage . '/typo');

        $this->assertSame(Cli::EXIT_USAGE, $exitCode);
        $this->assertStringContainsString('typo" is not a directory', $stderr);
        $this->assertDirectoryDoesNotExist($this->storage . '/typo');
    }

    public function testBinary(): void
    {
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/bin/diridea') . ' --help', $output, $exitCode);

        $this->assertSame(Cli::EXIT_OK, $exitCode);
        $this->assertStringContainsString('the directory name is the configuration', implode("\n", $output));
    }

    /**
     * @return array{0: int, 1: string, 2: string} <p>exit code, stdout, stderr</p>
     */
    private function cli(string ...$arguments): array
    {
        $stdout = fopen('php://memory', 'w+b');
        $stderr = fopen('php://memory', 'w+b');
        assert($stdout !== false && $stderr !== false);

        $exitCode = (new Cli($stdout, $stderr))->run($arguments);

        return [$exitCode, (string) stream_get_contents($stdout, -1, 0), (string) stream_get_contents($stderr, -1, 0)];
    }
}

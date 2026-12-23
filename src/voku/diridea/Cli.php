<?php

declare(strict_types=1);

namespace voku\diridea;

use League\Flysystem\Local\LocalFilesystemAdapter;

/**
 * @internal used by "bin/diridea"
 */
final class Cli
{
    public const EXIT_OK = 0;
    public const EXIT_ERROR = 1;
    public const EXIT_USAGE = 2;

    private const USAGE = <<<'TXT'
Diridea: the directory name is the configuration.

Usage:
  diridea explain <directory-name>...                       what does this name mean?
  diridea list --path=<dir>                                 show all rules + mistakes in the names
  diridea run  --path=<dir> --web-path=<dir> [--dry-run]    apply the rules (or only show what would happen)

A rule:
  {prefix}--{web|backend}_{public|private}[_{expire|archive}{number}{h|d|w}][_encrypt][_backup][_cache]

Exit codes:
  0 = ok, 1 = invalid name or failure, 2 = wrong usage

TXT;

    /**
     * @var array<string, array<int, string>>
     */
    private const COMMAND_OPTIONS = [
        'explain' => [],
        'list'    => ['path'],
        'run'     => ['path', 'web-path', 'dry-run'],
    ];

    /**
     * @var resource
     */
    private $stdout;

    /**
     * @var resource
     */
    private $stderr;

    /**
     * @param resource $stdout
     * @param resource $stderr
     */
    public function __construct($stdout, $stderr)
    {
        $this->stdout = $stdout;
        $this->stderr = $stderr;
    }

    /**
     * @param array<int, string> $arguments <p>Without the script name.</p>
     */
    public function run(array $arguments): int
    {
        $command = array_shift($arguments) ?? '';

        if (in_array($command, ['help', '--help', '-h'], true)) {
            return $this->help();
        }

        try {
            if (!isset(self::COMMAND_OPTIONS[$command])) {
                throw new \InvalidArgumentException($command === '' ? 'missing command' : 'unknown command "' . $command . '"');
            }

            [$options, $names] = $this->parseArguments($arguments, self::COMMAND_OPTIONS[$command]);

            if (isset($options['help'])) {
                return $this->help();
            }

            if ($command === 'explain') {
                if ($names === []) {
                    throw new \InvalidArgumentException('missing <directory-name>');
                }

                return $this->explain($names);
            }

            if ($names !== []) {
                throw new \InvalidArgumentException('unexpected argument "' . $names[0] . '"');
            }

            $path = $this->directoryOption($options, 'path');
            $webPath = $command === 'run' ? $this->directoryOption($options, 'web-path') : '';
        } catch (\InvalidArgumentException $e) {
            $this->err('Error: ' . $e->getMessage() . "\n\n" . self::USAGE);

            return self::EXIT_USAGE;
        }

        try {
            return $command === 'run'
                ? $this->apply($path, $webPath, isset($options['dry-run']))
                : $this->listDirectories($path);
        } catch (\Throwable $e) {
            $this->err('Error: ' . $e->getMessage() . "\n");

            return self::EXIT_ERROR;
        }
    }

    private function help(): int
    {
        $this->out(self::USAGE);

        return self::EXIT_OK;
    }

    /**
     * @param array<int, string> $names
     */
    private function explain(array $names): int
    {
        $exitCode = self::EXIT_OK;

        foreach ($names as $name) {
            $name = basename($name);

            try {
                $dir = DirNameParser::parse($name);
            } catch (InvalidDirNameException $e) {
                $this->outDirectory($name, ['INVALID: ' . $e->getMessage()]);
                $exitCode = self::EXIT_ERROR;

                continue;
            }

            $this->outDirectory($name, $dir !== null ? $dir->explain() : ['an ordinary directory, without a rule']);
        }

        return $exitCode;
    }

    private function listDirectories(string $path): int
    {
        $diridea = new Diridea(LocalFilesystemAdapter::class, $path);

        $blockedDirectories = $diridea->blockedDirectories();
        foreach ($diridea->listDirectories() as $dirPath => $dir) {
            $blocked = isset($blockedDirectories[$dirPath])
                ? ['BLOCKED: not linked, move out first: ' . implode(', ', $blockedDirectories[$dirPath])]
                : [];

            $this->outDirectory($dirPath, array_merge($blocked, $dir->explain()));
        }

        $invalidDirectories = $diridea->invalidDirectories();
        foreach ($invalidDirectories as $dirPath => $reason) {
            $this->outDirectory($dirPath, ['INVALID: ' . $reason]);
        }

        return $invalidDirectories === [] && $blockedDirectories === [] ? self::EXIT_OK : self::EXIT_ERROR;
    }

    private function apply(string $path, string $webPath, bool $dryRun): int
    {
        $diridea = DirideaFactory::create($path, $webPath);
        $count = 0;

        $onAction = function (Action $action) use (&$count): void {
            ++$count;
            $this->out($action->description() . "\n");
        };

        if ($dryRun) {
            array_map($onAction, $diridea->plan());
        } else {
            $diridea->run($onAction);
        }

        foreach ($diridea->warnings() as $warning) {
            $this->err('Warning: ' . $warning . "\n");
        }

        $this->out(
            count($diridea->listDirectories()) . ' rule(s), ' . $count . ' action(s)'
            . ($dryRun ? ' planned, nothing was changed' : ' done') . "\n"
        );

        return $diridea->invalidDirectories() === [] && $diridea->blockedDirectories() === []
            ? self::EXIT_OK
            : self::EXIT_ERROR;
    }

    /**
     * @param array<int, string> $arguments
     * @param array<int, string> $allowedOptions
     *
     * @return array{0: array<string, string>, 1: array<int, string>} <p>options + everything else</p>
     */
    private function parseArguments(array $arguments, array $allowedOptions): array
    {
        $options = [];
        $others = [];

        while ($arguments !== []) {
            $argument = array_shift($arguments);

            if ($argument === '--help' || $argument === '-h') {
                return [['help' => '1'], []];
            }

            // "--web_public" is a valid directory name (with an empty prefix), so only known commands have options.
            if ($allowedOptions === [] || strpos($argument, '--') !== 0) {
                $others[] = $argument;

                continue;
            }

            $parts = explode('=', substr($argument, 2), 2);
            $name = $parts[0];
            $value = $parts[1] ?? null;

            if (!in_array($name, $allowedOptions, true)) {
                throw new \InvalidArgumentException('unknown option "--' . $name . '"');
            }

            if ($name === 'dry-run') {
                if ($value !== null) {
                    throw new \InvalidArgumentException('"--dry-run" has no value');
                }

                $value = '1';
            }

            $options[$name] = $value ?? array_shift($arguments) ?? '';
        }

        return [$options, $others];
    }

    /**
     * @param array<string, string> $options
     */
    private function directoryOption(array $options, string $name): string
    {
        $directory = $options[$name] ?? '';
        if ($directory === '') {
            throw new \InvalidArgumentException('missing option "--' . $name . '=<dir>"');
        }

        // Flysystem would create a missing directory, but here it is most likely a typo.
        if (!is_dir($directory)) {
            throw new \InvalidArgumentException('"' . $directory . '" is not a directory');
        }

        return $directory;
    }

    /**
     * @param array<int, string> $lines
     */
    private function outDirectory(string $name, array $lines): void
    {
        $this->out($name . "\n  - " . implode("\n  - ", $lines) . "\n");
    }

    private function out(string $text): void
    {
        fwrite($this->stdout, $text);
    }

    private function err(string $text): void
    {
        fwrite($this->stderr, $text);
    }
}

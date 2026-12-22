<?php

declare(strict_types=1);

namespace voku\diridea;

class DirValueObject
{
    public const LOCATION_WEB = 'web';
    public const LOCATION_BACKEND = 'backend';

    /**
     * @var DirValueObject::LOCATION_*
     */
    private string $location;

    private string $path;

    private string $basePath;

    private string $prefix;

    public const TIMING_OPTION_EXPIRE = 'expire';
    public const TIMING_OPTION_ARCHIVE = 'archive';

    /**
     * @var null|DirValueObject::TIMING_OPTION_*
     */
    private ?string $timing_option;

    public const TIMING_UNIT_DAY = 'd';

    public const TIMING_UNIT_HOUR = 'h';

    public const TIMING_UNIT_WEEK = 'w';

    /**
     * @var null|DirValueObject::TIMING_UNIT_*
     */
    private ?string $timing_unit;

    private ?int $timing_value;

    public const VISIBILITY_PUBLIC = 'public';

    public const VISIBILITY_PRIVATE = 'private';

    /**
     * @var DirValueObject::VISIBILITY_*
     */
    private string $visibility;

    private bool $encrypt;

    private bool $backup;

    private bool $cache;

    public function __construct(
        string $path,
        string $basePath,
        string $prefix,
        string $location,
        string $visibility,
        ?string $timing_option,
        ?int $timing_value,
        ?string $timing_unit,
        bool $encrypt,
        bool $backup,
        bool $cache
    )
    {
        $this->path = $path;
        $this->basePath = $basePath;
        $this->prefix = $prefix;

        if (!in_array($location, ['web', 'backend'])) {
            throw new \InvalidArgumentException('Invalid location:' . $location);
        }
        /** @var 'web'|'backend' $location */
        $this->location = $location;

        if (!in_array($visibility, ['public', 'private'])) {
            throw new \InvalidArgumentException('Invalid visibility: ' . $visibility);
        }
        /** @var 'public'|'private' $visibility */
        $this->visibility = $visibility;

        if ($timing_option !== null && !in_array($timing_option, ['expire', 'archive'])) {
            throw new \InvalidArgumentException('Invalid timing option: ' . $timing_option);
        }
        /** @var 'expire'|'archive'|null $timing_option */
        $this->timing_option = $timing_option;

        if ($timing_option !== null && $timing_value === null) {
            throw new \InvalidArgumentException('Invalid timing value');
        }
        $this->timing_value = $timing_value;

        if ($timing_option !== null && $timing_unit === null) {
            throw new \InvalidArgumentException('Invalid timing unit');
        }
        if ($timing_unit !== null && !in_array($timing_unit, ['d', 'h', 'w'])) {
            throw new \InvalidArgumentException('Invalid timing unit: ' . $timing_unit);
        }
        /** @var 'd'|'h'|'w'|null $timing_unit */
        $this->timing_unit = $timing_unit;

        $this->encrypt = $encrypt;

        $this->backup = $backup;

        $this->cache = $cache;
    }

    public function isEncryptDir(): bool
    {
        return $this->encrypt;
    }

    public function isBackupDir(): bool
    {
        return $this->backup;
    }

    public function isCacheDir(): bool
    {
        return $this->cache;
    }

    /**
     * @return DirValueObject::LOCATION_*
     */
    public function location(): string
    {
        return $this->location;
    }

    public function path(): string
    {
        return $this->path;
    }

    public function prefix(): string
    {
        return $this->prefix;
    }

    public function basePath(): string
    {
        return $this->basePath;
    }

    /**
     * @return null|DirValueObject::TIMING_OPTION_*
     */
    public function timingOption(): ?string
    {
        return $this->timing_option;
    }

    public function timingValueInSeconds(): ?int
    {
        if ($this->timing_value === null) {
            return null;
        }

        if ($this->timing_unit === self::TIMING_UNIT_DAY) {
            return $this->timing_value * 86400;
        }

        if ($this->timing_unit === self::TIMING_UNIT_HOUR) {
            return $this->timing_value * 3600;
        }

        if ($this->timing_unit === self::TIMING_UNIT_WEEK) {
            return $this->timing_value * 604800;
        }

        throw new \RuntimeException('Invalid timing unit: ' . $this->timing_unit);
    }

    /**
     * Is a file with this modification time old enough to be expired / archived?
     */
    public function isDue(int $lastModified): bool
    {
        $timingValue = $this->timingValueInSeconds();

        return $timingValue !== null
               &&
               ($lastModified + $timingValue) <= time();
    }

    /**
     * @return 'public'|'private'
     */
    public function visibility(): string
    {
        return $this->visibility;
    }

    /**
     * The rule in plain English, one sentence per line.
     *
     * @return array<int, string>
     */
    public function explain(): array
    {
        $lines = [
            $this->location === self::LOCATION_WEB
                ? 'linked into the web root'
                : 'not reachable from the web root',
            $this->visibility === self::VISIBILITY_PUBLIC
                ? 'files are readable by the owner and the group'
                : 'files are readable by the owner only',
        ];

        if ($this->timing_option !== null) {
            $units = [
                self::TIMING_UNIT_HOUR => 'hour',
                self::TIMING_UNIT_DAY  => 'day',
                self::TIMING_UNIT_WEEK => 'week',
            ];

            $lines[] = 'files are '
                       . ($this->timing_option === self::TIMING_OPTION_EXPIRE ? 'deleted ' : 'moved into "archiv/" ')
                       . $this->timing_value . ' ' . $units[$this->timing_unit ?? self::TIMING_UNIT_DAY]
                       . ($this->timing_value === 1 ? '' : 's')
                       . ' after their last change';
        }

        foreach (['encrypt' => $this->encrypt, 'backup' => $this->backup, 'cache' => $this->cache] as $flag => $enabled) {
            if ($enabled) {
                $lines[] = 'marked with "' . $flag . '", this needs your own ' . $flag . ' process';
            }
        }

        return $lines;
    }
}

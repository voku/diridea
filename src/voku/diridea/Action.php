<?php

declare(strict_types=1);

namespace voku\diridea;

/**
 * One thing that Diridea does (or would do) because of a directory name.
 */
final class Action
{
    public const TYPE_VISIBILITY = 'visibility';
    public const TYPE_LOCATION = 'location';
    public const TYPE_ENCRYPT = 'encrypt';
    public const TYPE_BACKUP = 'backup';
    public const TYPE_CACHE = 'cache';
    public const TYPE_EXPIRE = 'expire';
    public const TYPE_ARCHIVE = 'archive';

    /**
     * @var Action::TYPE_*
     */
    private string $type;

    private DirValueObject $directory;

    private string $path;

    private string $description;

    /**
     * @param Action::TYPE_* $type
     */
    public function __construct(string $type, DirValueObject $directory, string $path, string $description)
    {
        $this->type = $type;
        $this->directory = $directory;
        $this->path = $path;
        $this->description = $description;
    }

    /**
     * @return Action::TYPE_*
     */
    public function type(): string
    {
        return $this->type;
    }

    /**
     * The directory whose name is the reason for this action.
     */
    public function directory(): DirValueObject
    {
        return $this->directory;
    }

    /**
     * The affected file or directory, relative to the root directory.
     */
    public function path(): string
    {
        return $this->path;
    }

    public function description(): string
    {
        return $this->description;
    }
}

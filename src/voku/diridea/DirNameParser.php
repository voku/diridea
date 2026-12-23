<?php

declare(strict_types=1);

namespace voku\diridea;

/**
 * Turns a directory name into a rule:
 *
 * {prefix}--{location}_{visibility}[_{timing}][_encrypt][_backup][_cache]
 *
 * The options after the visibility can be used in any order.
 */
final class DirNameParser
{
    private const SEPARATOR = '--';

    private const LOCATIONS = [
        DirValueObject::LOCATION_WEB,
        DirValueObject::LOCATION_BACKEND,
    ];

    private const VISIBILITIES = [
        DirValueObject::VISIBILITY_PUBLIC,
        DirValueObject::VISIBILITY_PRIVATE,
    ];

    private const FLAGS = ['encrypt', 'backup', 'cache'];

    /**
     * Only the last segment of the path is the rule, so that nested directories can have their own rules.
     *
     * Returns NULL for ordinary directories, without a rule in the name.
     *
     * @throws InvalidDirNameException if the name looks like a rule, but contains a mistake
     *
     * @return null|DirValueObject
     */
    public static function parse(string $path, string $basePath = ''): ?DirValueObject
    {
        $name = basename($path);

        $separatorPosition = strrpos($name, self::SEPARATOR);
        if ($separatorPosition === false) {
            return null;
        }

        $tokens = explode('_', substr($name, $separatorPosition + strlen(self::SEPARATOR)));
        if (!self::looksLikeRule($name, $tokens)) {
            return null;
        }

        $location = array_shift($tokens);
        if (!in_array($location, self::LOCATIONS, true)) {
            throw self::unknown('location', $location, self::LOCATIONS);
        }

        $visibility = array_shift($tokens) ?? '';
        if (!in_array($visibility, self::VISIBILITIES, true)) {
            throw self::unknown('visibility', $visibility, self::VISIBILITIES);
        }

        $timing = null;
        $flags = [];
        foreach ($tokens as $token) {
            if (preg_match('/^(?:expire|archive)\d/', $token) === 1) {
                if ($timing !== null) {
                    throw new InvalidDirNameException('only one timing is supported, "' . $token . '" is one too many');
                }

                $timing = self::parseTiming($token);

                continue;
            }

            if (!in_array($token, self::FLAGS, true)) {
                throw self::unknown('option', $token, array_merge(self::FLAGS, ['expire30d', 'archive30d']));
            }

            if (isset($flags[$token])) {
                throw new InvalidDirNameException('"' . $token . '" is used twice');
            }

            $flags[$token] = true;
        }

        return new DirValueObject(
            $path,
            $basePath,
            substr($name, 0, $separatorPosition),
            $location,
            $visibility,
            $timing['option'] ?? null,
            $timing['value'] ?? null,
            $timing['unit'] ?? null,
            isset($flags['encrypt']),
            isset($flags['backup']),
            isset($flags['cache'])
        );
    }

    /**
     * An invalid rule is not applied, with one exception: "backend" directories don't belong into the web root.
     * Older versions accepted (and linked) e.g. "secrets--backend_private_v2".
     */
    public static function parseInvalidBackend(string $path, string $basePath = ''): ?DirValueObject
    {
        if (preg_match('/^(.*?)--backend_(public|private)/', basename($path), $matches) !== 1) {
            return null;
        }

        return new DirValueObject(
            $path,
            $basePath,
            $matches[1],
            DirValueObject::LOCATION_BACKEND,
            $matches[2],
            null,
            null,
            null,
            false,
            false,
            false
        );
    }

    /**
     * A typo in a rule means that e.g. files are never deleted, so we need to tell apart
     * "this is not a rule" (foo--bar) and "this is a broken rule" (foo--web_publik_expire1d).
     *
     * @param array<int, string> $tokens
     */
    private static function looksLikeRule(string $name, array $tokens): bool
    {
        if (preg_match('/--(?:web|backend)_(?:public|private)/', $name) === 1) {
            return true;
        }

        if (preg_grep('/^(?:expire|archive)\d/i', $tokens) !== []) {
            return true;
        }

        return count($tokens) > 1
               &&
               preg_grep('/^(?:web|backend|public|private)$/i', $tokens) !== [];
    }

    /**
     * @return array{option: string, value: int, unit: string}
     */
    private static function parseTiming(string $token): array
    {
        if (preg_match('/^(expire|archive)(\d{1,6})([hdw])$/D', $token, $matches) !== 1) {
            throw new InvalidDirNameException(
                'invalid timing "' . $token . '", use a number (max. 6 digits) and a unit: h (hours), d (days) or w (weeks)'
            );
        }

        return [
            'option' => $matches[1],
            'value'  => (int) $matches[2],
            'unit'   => $matches[3],
        ];
    }

    /**
     * @param array<int, string> $candidates
     */
    private static function unknown(string $what, string $token, array $candidates): InvalidDirNameException
    {
        if ($token === '') {
            return new InvalidDirNameException('missing ' . $what . ', use one of: ' . implode(', ', $candidates));
        }

        $message = 'unknown ' . $what . ' "' . $token . '"';

        foreach ($candidates as $candidate) {
            if (levenshtein(strtolower($token), $candidate) <= 2) {
                return new InvalidDirNameException($message . ', did you mean "' . $candidate . '"?');
            }
        }

        return new InvalidDirNameException($message . ', use one of: ' . implode(', ', $candidates));
    }
}

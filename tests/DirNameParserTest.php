<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use voku\diridea\DirNameParser;
use voku\diridea\DirValueObject;
use voku\diridea\InvalidDirNameException;

/**
 * @internal
 */
final class DirNameParserTest extends TestCase
{
    /**
     * @dataProvider validNames
     *
     * @param array<int, string> $flags
     */
    public function testValidNames(
        string $path,
        string $prefix,
        string $location,
        string $visibility,
        ?string $timingOption,
        ?int $seconds,
        array $flags
    ): void {
        $dir = DirNameParser::parse($path, '/base');

        $this->assertInstanceOf(DirValueObject::class, $dir);
        $this->assertSame($path, $dir->path());
        $this->assertSame('/base', $dir->basePath());
        $this->assertSame($prefix, $dir->prefix());
        $this->assertSame($location, $dir->location());
        $this->assertSame($visibility, $dir->visibility());
        $this->assertSame($timingOption, $dir->timingOption());
        $this->assertSame($seconds, $dir->timingValueInSeconds());
        $this->assertSame(
            $flags,
            array_keys(array_filter([
                'encrypt' => $dir->isEncryptDir(),
                'backup'  => $dir->isBackupDir(),
                'cache'   => $dir->isCacheDir(),
            ]))
        );
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function validNames(): array
    {
        return [
            'minimal'                 => ['img--backend_private', 'img', 'backend', 'private', null, null, []],
            'empty prefix'            => ['--web_public', '', 'web', 'public', null, null, []],
            'prefix with separator'   => ['a--b_c--web_public', 'a--b_c', 'web', 'public', null, null, []],
            'hours'                   => ['a--web_public_expire7h', 'a', 'web', 'public', 'expire', 7 * 3600, []],
            'days'                    => ['a--web_public_archive30d', 'a', 'web', 'public', 'archive', 30 * 86400, []],
            'weeks'                   => ['a--web_public_expire2w', 'a', 'web', 'public', 'expire', 14 * 86400, []],
            'encrypt'                 => ['a--backend_private_encrypt', 'a', 'backend', 'private', null, null, ['encrypt']],
            'encrypt + backup'        => ['a--backend_private_encrypt_backup', 'a', 'backend', 'private', null, null, ['encrypt', 'backup']],
            'everything'              => ['a--web_private_expire1d_encrypt_backup_cache', 'a', 'web', 'private', 'expire', 86400, ['encrypt', 'backup', 'cache']],
            'any order'               => ['a--web_private_cache_encrypt_expire1d', 'a', 'web', 'private', 'expire', 86400, ['encrypt', 'cache']],
            'nested: last name wins'  => ['p--backend_private/s--web_public_archive1d', 's', 'web', 'public', 'archive', 86400, []],
        ];
    }

    /**
     * @dataProvider ordinaryNames
     */
    public function testOrdinaryNames(string $path): void
    {
        $this->assertNull(DirNameParser::parse($path));
    }

    /**
     * @return array<int, array<int, string>>
     */
    public function ordinaryNames(): array
    {
        return [
            ['images'],
            ['web_public'],
            ['foo--bar'],
            ['foo--bar_baz'],
            ['acme--web'],
            // a sub-directory is not a rule, only because the parent is one
            ['uploads--web_public/2024'],
        ];
    }

    /**
     * @dataProvider invalidNames
     */
    public function testInvalidNames(string $path, string $message): void
    {
        $this->expectException(InvalidDirNameException::class);
        $this->expectExceptionMessage($message);

        DirNameParser::parse($path);
    }

    /**
     * @return array<int, array<int, string>>
     */
    public function invalidNames(): array
    {
        return [
            ['a--wbe_public', 'unknown location "wbe", did you mean "web"?'],
            ['a--Web_Public', 'unknown location "Web", did you mean "web"?'],
            ['a--web_publik_expire1d', 'unknown visibility "publik", did you mean "public"?'],
            ['a--web_expire1d', 'unknown visibility "expire1d", use one of: public, private'],
            ['a--backend_private_encrpt', 'unknown option "encrpt", did you mean "encrypt"?'],
            ['a--backend_private_v2', 'unknown option "v2", use one of: encrypt'],
            ['a--backend_private_', 'missing option'],
            ['a--backend_private-old', 'unknown visibility "private-old"'],
            ['a--web_public--old', 'unknown location "old"'],
            ['a--web_public_encrypt_encrypt', '"encrypt" is used twice'],
            ['a--web_public_archive1d_expire30d', 'only one timing is supported'],
            // "m" could be minutes or months, better don't guess before deleting files
            ['a--web_public_expire6m', 'invalid timing "expire6m"'],
            ['a--web_public_expire30days', 'invalid timing "expire30days"'],
            ['a--web_public_expire30', 'invalid timing "expire30"'],
            ['a--web_public_expire1|', 'invalid timing "expire1|"'],
            ['a--web_public_expire99999999999999999999d', 'invalid timing'],
        ];
    }
}

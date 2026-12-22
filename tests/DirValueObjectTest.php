<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use voku\diridea\DirNameParser;
use voku\diridea\DirValueObject;

/**
 * @internal
 */
final class DirValueObjectTest extends TestCase
{
    public function testIsDue(): void
    {
        $dir = $this->parse('a--web_public_expire1h');

        $this->assertFalse($dir->isDue(time() - 3500));
        $this->assertTrue($dir->isDue(time() - 3600));

        $this->assertFalse($this->parse('a--web_public')->isDue(0));
    }

    public function testExplain(): void
    {
        $this->assertSame(
            [
                'linked into the web root',
                'files are readable by the owner and the group',
                'files are deleted 30 days after their last change',
            ],
            $this->parse('a--web_public_expire30d')->explain()
        );

        $this->assertSame(
            [
                'not reachable from the web root',
                'files are readable by the owner only',
                'files are moved into "archiv/" 1 week after their last change',
                'marked with "encrypt", this needs your own encrypt process',
            ],
            $this->parse('a--backend_private_archive1w_encrypt')->explain()
        );
    }

    /**
     * @dataProvider invalidArguments
     */
    public function testInvalidArguments(
        string $location,
        string $visibility,
        ?string $timingOption,
        ?int $timingValue,
        ?string $timingUnit
    ): void {
        $this->expectException(\InvalidArgumentException::class);

        new DirValueObject('a', '/', 'a', $location, $visibility, $timingOption, $timingValue, $timingUnit, false, false, false);
    }

    /**
     * @return array<string, array<int, null|int|string>>
     */
    public function invalidArguments(): array
    {
        return [
            'location'       => ['ftp', 'public', null, null, null],
            'visibility'     => ['web', 'secret', null, null, null],
            'timing option'  => ['web', 'public', 'explode', 1, 'd'],
            'missing value'  => ['web', 'public', 'expire', null, 'd'],
            'missing unit'   => ['web', 'public', 'expire', 1, null],
            'timing unit'    => ['web', 'public', 'expire', 1, 'y'],
        ];
    }

    private function parse(string $name): DirValueObject
    {
        $dir = DirNameParser::parse($name);
        $this->assertNotNull($dir);

        return $dir;
    }
}

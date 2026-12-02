<?php

namespace Tests\Unit;

use App\Service\ParserService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ParserTitleTest extends TestCase
{
    /** @return array<string, array{string, string}> */
    public static function titles(): array
    {
        return [
            'spaced dash kept' => ["Bestiary - Hunter's Guide", "Bestiary - Hunter's Guide"],
            'GM guide' => ['GM - Doomsayers Guide', 'GM - Doomsayers Guide'],
            'Players guide' => ["Players - Cryptdigger's Guide", "Players - Cryptdigger's Guide"],
            'hyphenated word' => ['Spider-Man', 'Spider Man'],
            'underscore and hyphen' => ['Some_File-Name', 'Some File Name'],
            'double dash is not a spaced dash' => ['A -- B', 'A B'],
            'spaced dash with extra spaces' => ['A  -  B', 'A - B'],
            'leading and trailing spaces' => ['  A - B  ', 'A - B'],
            'leading and trailing separators' => ['-A_', 'A'],
            'dangling dash after a space' => ['A - ', 'A'],
            'only dashes' => ['---', ''],
            'only a spaced dash' => [' - ', ''],
            'whitespace runs collapse' => ["A \t  B", 'A B'],
            'underscore beside spaced dash' => ['A _ - B', 'A - B'],
        ];
    }

    #[DataProvider('titles')]
    public function test_title_from_name(string $name, string $expected): void
    {
        $this->assertSame($expected, ParserService::titleFromName($name));
    }

    /** @return array<string, array{string, string}> */
    public static function systems(): array
    {
        return [
            'dash and underscore become spaces' => ['Some_System-Name', 'Some System Name'],
            'spaced dash is not kept for a system' => ['Foo - Bar', 'Foo Bar'],
            'trimmed' => [' Foo ', 'Foo'],
        ];
    }

    #[DataProvider('systems')]
    public function test_system_from_name(string $name, string $expected): void
    {
        $this->assertSame($expected, ParserService::systemFromName($name));
    }
}

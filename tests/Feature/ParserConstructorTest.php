<?php

namespace Tests\Feature;

use App\Service\Media\MediaClassifier;
use App\Service\ParserService;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ParserConstructorTest extends TestCase
{
    private function parserFor(string $path): ParserService
    {
        Storage::fake('libris');
        Storage::disk('libris')->put($path, 'x');

        return new class($path) extends ParserService
        {
            public function parsePages()
            {
                return false;
            }
        };

    }// end parserFor()

    public function test_the_constructor_derives_system_tags_and_title_from_the_path(): void
    {
        $parser = $this->parserFor("Foo - Bar/Bestiary - Hunter's Guide.pdf");

        $this->assertSame('Foo Bar', $parser->system);
        $this->assertSame("Bestiary - Hunter's Guide", $parser->title);
        $this->assertSame([], $parser->tags);
    }// end test_the_constructor_derives_system_tags_and_title_from_the_path()

    /** @return array<string, array{string}> */
    public static function directories(): array
    {
        return [
            'spaced dash' => ['Foo - Bar'],
            'spaced underscore' => ['A _ B'],
            'double space' => ['Foo  Bar'],
            'hyphenated' => ['Spider-Man'],
            'with extension-like suffix' => ['Foo.bar'],
        ];
    }// end directories()

    #[DataProvider('directories')]
    public function test_media_classifier_and_parser_agree_on_the_system_name(string $directory): void
    {
        $normalise = new \ReflectionMethod(MediaClassifier::class, 'normalise');

        $parser = $this->parserFor($directory.'/doc.pdf');

        $this->assertSame($parser->system, $normalise->invoke(null, $directory));
    }// end test_media_classifier_and_parser_agree_on_the_system_name()
}

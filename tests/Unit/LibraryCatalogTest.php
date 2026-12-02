<?php

namespace Tests\Unit;

use App\Libris\LibrisInterface;
use App\Models\MediaItem;
use App\Service\LibraryCatalog;
use App\Service\Media\MediaKind;
use App\Service\Media\SystemSections;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LibraryCatalogTest extends TestCase
{
    use RefreshDatabase;

    private function catalog(MockInterface $libris): LibraryCatalog
    {
        return new LibraryCatalog($libris, new SystemSections($libris));
    }// end catalog()

    public function test_media_only_systems_are_appended_with_zero_count_and_sorted(): void
    {
        MediaItem::create([
            'path' => 'Zed/a.png', 'kind' => MediaKind::Art, 'system' => 'Zed', 'tags' => [],
            'title' => 'A', 'mtime' => 1, 'size' => 1,
        ]);
        MediaItem::create([
            'path' => 'Yak/a.png', 'kind' => MediaKind::Art, 'system' => 'Yak', 'tags' => [],
            'title' => 'B', 'mtime' => 1, 'size' => 1,
        ]);

        $libris = $this->mock(LibrisInterface::class);
        $libris->shouldReceive('systems')->andReturn([
            ['system' => 'beta', 'count' => 5, 'thumbnail' => 'b.png'],
            ['system' => 'Yak', 'count' => 2, 'thumbnail' => 'y.png'],
        ]);
        $libris->shouldReceive('getSystemThumbnail')->with('Zed')->andReturn('z.png');

        $this->assertSame([
            ['system' => 'beta', 'count' => 5, 'thumbnail' => 'b.png'],
            ['system' => 'Yak', 'count' => 2, 'thumbnail' => 'y.png'],
            ['system' => 'Zed', 'count' => 0, 'thumbnail' => 'z.png'],
        ], $this->catalog($libris)->systems());
    }// end test_media_only_systems_are_appended_with_zero_count_and_sorted()

    public function test_null_system_means_empty_string(): void
    {
        $catalog = $this->catalog($this->mock(LibrisInterface::class));

        $this->assertSame('', $catalog->normaliseSystem('null'));
        $this->assertSame('Nulls', $catalog->normaliseSystem('Nulls'));
    }// end test_null_system_means_empty_string()

    public function test_document_name_is_kept_as_stored_and_last_tag_dropped(): void
    {
        Storage::fake('libris');

        $libris = $this->mock(LibrisInterface::class);
        $libris->shouldReceive('docsBySystem')->with('S', 1, 1, false)
            ->andReturn(['hits' => ['total' => ['value' => 5], 'hits' => []]]);
        $libris->shouldReceive('docsBySystem')->with('S', 1, 60, 0)->andReturn(['hits' => [
            'total' => ['value' => 1],
            'hits' => [[
                '_id' => 'S/Maps/My Book.pdf',
                '_source' => ['title' => 'My+Book 100%', 'path' => 'S/Maps/My Book.pdf', 'tags' => ['Maps', 'Extra']],
            ]],
        ]]);
        $libris->shouldReceive('getDocThumbnail')->andReturn('http://t/x.png');
        $libris->shouldReceive('tagsForSystem')->andReturn([['key' => 'Maps', 'doc_count' => 1]]);

        $result = $this->catalog($libris)->documentsForSystem('S', 1, 60, 0);

        $this->assertSame(1, $result['total']);
        $this->assertSame('My+Book 100%', $result['docs'][0]['name']);
        $this->assertSame(['Maps'], $result['docs'][0]['tags']);
        $this->assertSame('S/Maps/My Book.pdf', $result['docs'][0]['id']);
        $this->assertSame([['key' => 'Maps', 'doc_count' => 1]], $result['tags']);
        $this->assertSame(['documents' => 5, 'art' => 0, 'music' => 0, 'maps' => 0], $result['counts']);
    }// end test_document_name_is_kept_as_stored_and_last_tag_dropped()

    public function test_file_url_encodes_each_segment(): void
    {
        config(['filesystems.disks.libris.url' => 'https://t.example/_libris/']);

        $this->assertSame(
            'https://t.example/_libris/A%20%26%20B/100%25/%23x%C3%A9.pdf',
            $this->catalog($this->mock(LibrisInterface::class))->fileUrl('A & B/100%/#xé.pdf'),
        );
    }// end test_file_url_encodes_each_segment()

    /**
     * @return array<string, array{0: int|string, 1: string|null}>
     */
    public static function countTagProvider(): array
    {
        return [
            'string zero is a tag' => ['0', '0'],
            'named tag' => ['Maps', 'Maps'],
            'int zero is untagged' => [0, null],
        ];
    }// end countTagProvider()

    #[DataProvider('countTagProvider')]
    public function test_counts_receive_the_tag_string_or_null(int|string $tag, ?string $expected): void
    {
        $libris = $this->mock(LibrisInterface::class);
        $libris->shouldReceive('docsBySystem')->with('S', 1, 60, \Mockery::on(fn ($v) => $v === $tag))
            ->andReturn(['hits' => ['total' => ['value' => 0], 'hits' => []]]);
        $libris->shouldReceive('tagsForSystem')->andReturn([]);
        $libris->shouldReceive('docsBySystem')->once()
            ->with('S', 1, 1, \Mockery::on(fn ($v) => $v === ($expected ?? false)))
            ->andReturn(['hits' => ['total' => ['value' => 0], 'hits' => []]]);

        $this->catalog($libris)->documentsForSystem('S', 1, 60, $tag);
    }// end test_counts_receive_the_tag_string_or_null()

}// end class

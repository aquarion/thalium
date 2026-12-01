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

    public function test_document_name_is_url_decoded_and_last_tag_dropped(): void
    {
        Storage::fake('libris');

        $libris = $this->mock(LibrisInterface::class);
        $libris->shouldReceive('docsBySystem')->with('S', 1, 1, false)
            ->andReturn(['hits' => ['total' => ['value' => 5], 'hits' => []]]);
        $libris->shouldReceive('docsBySystem')->with('S', 1, 60, 0)->andReturn(['hits' => [
            'total' => ['value' => 1],
            'hits' => [[
                '_id' => 'S/Maps/My Book.pdf',
                '_source' => ['title' => 'My%20Book', 'path' => 'S/Maps/My Book.pdf', 'tags' => ['Maps', 'Extra']],
            ]],
        ]]);
        $libris->shouldReceive('getDocThumbnail')->andReturn('http://t/x.png');
        $libris->shouldReceive('tagsForSystem')->andReturn([['key' => 'Maps', 'doc_count' => 1]]);

        $result = $this->catalog($libris)->documentsForSystem('S', 1, 60, 0);

        $this->assertSame(1, $result['total']);
        $this->assertSame('My Book', $result['docs'][0]['name']);
        $this->assertSame(['Maps'], $result['docs'][0]['tags']);
        $this->assertSame('S/Maps/My Book.pdf', $result['docs'][0]['id']);
        $this->assertSame([['key' => 'Maps', 'doc_count' => 1]], $result['tags']);
        $this->assertSame(['documents' => 5, 'art' => 0, 'music' => 0, 'maps' => 0], $result['counts']);
    }// end test_document_name_is_url_decoded_and_last_tag_dropped()

    public function test_file_url_encodes_each_segment(): void
    {
        config(['filesystems.disks.libris.url' => 'https://t.example/_libris/']);

        $this->assertSame(
            'https://t.example/_libris/A%20%26%20B/100%25/%23x%C3%A9.pdf',
            $this->catalog($this->mock(LibrisInterface::class))->fileUrl('A & B/100%/#xé.pdf'),
        );
    }// end test_file_url_encodes_each_segment()

    public function test_thumbnail_url_rewrites_a_stored_foreign_host_to_the_thumbnails_disk(): void
    {
        config(['filesystems.disks.thumbnails.url' => 'https://staging.example.test/_thumbnails']);

        $this->assertSame(
            'https://staging.example.test/_thumbnails/0123abcd.png',
            $this->catalog($this->mock(LibrisInterface::class))->thumbnailUrl('https://thalium.aquarionics.com/_thumbnails/0123abcd.png'),
        );
    }// end test_thumbnail_url_rewrites_a_stored_foreign_host_to_the_thumbnails_disk()

    public function test_thumbnail_url_is_idempotent_and_handles_a_trailing_slash_in_config(): void
    {
        $catalog = $this->catalog($this->mock(LibrisInterface::class));
        $current = 'https://staging.example.test/_thumbnails/0123abcd.png';

        config(['filesystems.disks.thumbnails.url' => 'https://staging.example.test/_thumbnails']);
        $this->assertSame($current, $catalog->thumbnailUrl($current));

        config(['filesystems.disks.thumbnails.url' => 'https://staging.example.test/_thumbnails/']);
        $this->assertSame($current, $catalog->thumbnailUrl('https://thalium.aquarionics.com/_thumbnails/0123abcd.png'));
        $this->assertSame($current, $catalog->thumbnailUrl($current));
    }// end test_thumbnail_url_is_idempotent_and_handles_a_trailing_slash_in_config()

    public function test_thumbnail_url_leaves_data_uris_alone(): void
    {
        config(['filesystems.disks.thumbnails.url' => 'https://staging.example.test/_thumbnails']);
        $data = 'data:image/png;base64,iVBORw0KGgo=';

        $this->assertSame($data, $this->catalog($this->mock(LibrisInterface::class))->thumbnailUrl($data));
    }// end test_thumbnail_url_leaves_data_uris_alone()

    public function test_thumbnail_url_returns_null_for_missing_values(): void
    {
        $catalog = $this->catalog($this->mock(LibrisInterface::class));

        $this->assertNull($catalog->thumbnailUrl(false));
        $this->assertNull($catalog->thumbnailUrl(null));
        $this->assertNull($catalog->thumbnailUrl(''));
    }// end test_thumbnail_url_returns_null_for_missing_values()

    public function test_thumbnail_url_leaves_unrecognised_forms_unchanged(): void
    {
        config(['filesystems.disks.thumbnails.url' => 'https://staging.example.test/_thumbnails']);
        $catalog = $this->catalog($this->mock(LibrisInterface::class));

        foreach ([
            'https://thalium.aquarionics.com/other/0123abcd.png',
            'https://thalium.aquarionics.com/x?u=/_thumbnails/a.png',
            'https://thalium.aquarionics.com/_thumbnails/',
            'a.png',
        ] as $stored) {
            $this->assertSame($stored, $catalog->thumbnailUrl($stored));
        }
    }// end test_thumbnail_url_leaves_unrecognised_forms_unchanged()

    public function test_thumbnail_url_keeps_a_query_string_and_fragment_of_the_stored_url(): void
    {
        config(['filesystems.disks.thumbnails.url' => 'https://staging.example.test/_thumbnails']);
        $catalog = $this->catalog($this->mock(LibrisInterface::class));

        $this->assertSame(
            'https://staging.example.test/_thumbnails/0123abcd.png?v=2#top',
            $catalog->thumbnailUrl('https://thalium.aquarionics.com/_thumbnails/0123abcd.png?v=2#top'),
        );
        $this->assertSame(
            'https://staging.example.test/_thumbnails/0123abcd.png?v=2',
            $catalog->thumbnailUrl('https://staging.example.test/_thumbnails/0123abcd.png?v=2'),
        );
    }// end test_thumbnail_url_keeps_a_query_string_and_fragment_of_the_stored_url()

}// end class

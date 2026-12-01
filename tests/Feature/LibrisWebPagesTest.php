<?php

namespace Tests\Feature;

use App\Libris\LibrisInterface;
use App\Models\MediaItem;
use App\Service\Media\MediaKind;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * Pins the web library pages so the shared LibraryCatalog refactor cannot change them.
 */
class LibrisWebPagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('libris');
        Storage::fake('thumbnails');
        Storage::fake('maps');
        $this->actingAs(UserFactory::new()->create());
    }// end setUp()

    public function test_home_lists_systems_including_media_only_systems(): void
    {
        MediaItem::create([
            'path' => 'Zed/a.png', 'kind' => MediaKind::Art, 'system' => 'Zed', 'tags' => [],
            'title' => 'Art', 'mtime' => 1, 'size' => 1,
        ]);

        $this->mock(LibrisInterface::class, function (MockInterface $mock) {
            $mock->shouldReceive('systems')->andReturn([
                ['system' => 'Yak', 'count' => 3, 'thumbnail' => 'yak.png'],
                ['system' => 'alpha', 'count' => 2, 'thumbnail' => 'alpha.png'],
            ]);
            $mock->shouldReceive('getSystemThumbnail')->with('Zed')->andReturn('zed.png');
        });

        $response = $this->get('/')->assertOk()->assertViewIs('sysindex');

        $this->assertSame([
            ['system' => 'alpha', 'count' => 2, 'thumbnail' => 'alpha.png'],
            ['system' => 'Yak', 'count' => 3, 'thumbnail' => 'yak.png'],
            ['system' => 'Zed', 'count' => 0, 'thumbnail' => 'zed.png'],
        ], $response->viewData('systems'));
    }// end test_home_lists_systems_including_media_only_systems()

    public function test_system_page_lists_documents_and_tags(): void
    {
        $this->mock(LibrisInterface::class, function (MockInterface $mock) {
            $mock->shouldReceive('docsBySystem')->with('S', 1, 60, 0)->andReturn(['hits' => [
                'total' => ['value' => 1],
                'hits' => [[
                    '_id' => 'S/Maps/My%20Book.pdf',
                    '_source' => [
                        'title' => 'My%20Book',
                        'path' => 'S/Maps/My Book.pdf',
                        'tags' => ['Maps', 'Extra'],
                    ],
                ]],
            ]]);
            $mock->shouldReceive('getDocThumbnail')->andReturn('http://thumbs/x.png');
            $mock->shouldReceive('tagsForSystem')->with('S', 1, 60, 0)->andReturn([
                ['key' => 'Maps', 'doc_count' => 4],
            ]);
        });

        $response = $this->get('/system/S')->assertOk()->assertViewIs('systemGrid');

        $this->assertSame('S', $response->viewData('system'));
        $this->assertSame([['key' => 'Maps', 'doc_count' => 4]], $response->viewData('tagList'));
        $this->assertSame([[
            'id' => 'S/Maps/My%20Book.pdf',
            'name' => 'My Book',
            'path' => 'S/Maps/My Book.pdf',
            'thumbnail' => 'http://thumbs/x.png',
            'tags' => ['Maps'],
            'download' => Storage::disk('libris')->url('S/Maps/My Book.pdf'),
        ]], $response->viewData('docs'));
    }// end test_system_page_lists_documents_and_tags()

}// end class

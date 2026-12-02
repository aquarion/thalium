<?php

namespace Tests\Feature;

use App\Libris\LibrisInterface;
use App\Models\MediaItem;
use App\Service\Media\MediaKind;
use App\Service\SearchService;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * Characterisation tests for the web library pages.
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
            $mock->shouldReceive('docsBySystem')->with('S', 1, 60, \Mockery::on(fn ($t) => $t === 0))->andReturn(['hits' => [
                'total' => ['value' => 1],
                'hits' => [[
                    '_id' => 'S/Maps/My%20Book.pdf',
                    '_source' => [
                        'title' => 'My+Book 100%',
                        'path' => 'S/Maps/My Book.pdf',
                        'tags' => ['Maps', 'Extra'],
                    ],
                ]],
            ]]);
            // SystemSections counts the whole system: the unfiltered query (false), not the untagged one (0).
            $mock->shouldReceive('docsBySystem')->once()->with('S', 1, 1, \Mockery::on(fn ($t) => $t === false))
                ->andReturn(['hits' => ['total' => ['value' => 7], 'hits' => []]]);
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
            'name' => 'My+Book 100%',
            'path' => 'S/Maps/My Book.pdf',
            'thumbnail' => 'http://thumbs/x.png',
            'tags' => ['Maps'],
            'download' => Storage::disk('libris')->url('S/Maps/My Book.pdf'),
        ]], $response->viewData('docs'));
        $this->assertSame(
            ['documents' => 7, 'art' => 0, 'music' => 0, 'maps' => 0],
            $response->viewData('counts'),
        );
    }// end test_system_page_lists_documents_and_tags()

    /**
     * @param  string|false  $countTag  the tag the section-count call must receive, compared strictly
     *                                  ('0' is not false: Mockery's with() would treat them as equal)
     */
    private function mockEmptySystem(callable $argsMatch, string|false $countTag = false): void
    {
        $this->mock(LibrisInterface::class, function (MockInterface $mock) use ($argsMatch, $countTag) {
            $mock->shouldReceive('docsBySystem')->once()->withArgs($argsMatch)
                ->andReturn(['hits' => ['total' => ['value' => 0], 'hits' => []]]);
            $mock->shouldReceive('docsBySystem')->once()
                ->with('S', 1, 1, \Mockery::on(fn ($tag) => $tag === $countTag))
                ->andReturn(['hits' => ['total' => ['value' => 0], 'hits' => []]]);
            $mock->shouldReceive('tagsForSystem')->andReturn([]);
        });
    }// end mockEmptySystem()

    public function test_empty_tag_query_is_the_untagged_listing_not_a_500(): void
    {
        $this->mockEmptySystem(fn ($s, $p, $pp, $t) => $s === 'S' && $p === 1 && $pp === 60 && $t === 0);

        $this->get('/system/S?tag=')->assertOk()->assertViewIs('systemGrid');
    }// end test_empty_tag_query_is_the_untagged_listing_not_a_500()

    public function test_empty_page_query_is_page_one(): void
    {
        $this->mockEmptySystem(fn ($s, $p, $pp, $t) => $p === 1 && $t === 0);

        $response = $this->get('/system/S?page=')->assertOk();

        $this->assertSame(1, $response->viewData('page'));
    }// end test_empty_page_query_is_page_one()

    public function test_tag_zero_filters_by_the_string_zero(): void
    {
        $this->mockEmptySystem(fn ($s, $p, $pp, $t) => $t === '0', '0');

        $this->get('/system/S?tag=0')->assertOk();
    }// end test_tag_zero_filters_by_the_string_zero()

    public function test_page_beyond_the_result_window_is_clamped_not_a_500(): void
    {
        $last = intdiv(SearchService::MAX_RESULT_WINDOW, 60);
        $this->assertSame(166, $last);
        $this->mockEmptySystem(fn ($s, $p, $pp, $t) => $p === $last && $t === 0);

        $response = $this->get('/system/S?page=99999')->assertOk();

        $this->assertSame($last, $response->viewData('page'));
    }// end test_page_beyond_the_result_window_is_clamped_not_a_500()

    public function test_array_tag_query_is_the_untagged_listing_not_a_500(): void
    {
        $this->mockEmptySystem(fn ($s, $p, $pp, $t) => $t === 0);

        $this->get('/system/S?tag[]=x')->assertOk()->assertViewIs('systemGrid');
    }// end test_array_tag_query_is_the_untagged_listing_not_a_500()

}// end class

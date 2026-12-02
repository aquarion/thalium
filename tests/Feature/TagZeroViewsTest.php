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
 * A tag can be a folder literally named "0": the views must treat the string '0' as a tag,
 * not as "no tag" (PHP truthiness and loose comparison both get this wrong).
 */
class TagZeroViewsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('libris');
        Storage::fake('thumbnails');
        Storage::fake('maps');

        $this->mock(LibrisInterface::class, function (MockInterface $mock) {
            // Strict: the tag is 0 (untagged page), false (untagged count) or the string '0' - never loosely equal.
            $mock->shouldReceive('docsBySystem')
                ->with('S', \Mockery::any(), \Mockery::any(), \Mockery::on(fn ($t) => in_array($t, [0, false, '0'], true)))
                ->andReturn(['hits' => ['total' => ['value' => 0], 'hits' => []]]);
            $mock->shouldReceive('tagsForSystem')->andReturn([]);
            $mock->shouldReceive('systems')->andReturn([]);
            $mock->shouldReceive('getSystemThumbnail')->andReturn('data:image/png;base64,AA==');
        });

        $this->actingAs(UserFactory::new()->create());
    }// end setUp()

    private function item(MediaKind $kind, array $tags, string $title): MediaItem
    {
        return MediaItem::create([
            'path' => 'S/'.$title.'.x', 'kind' => $kind, 'system' => 'S', 'tags' => $tags,
            'title' => $title, 'mtime' => 1, 'size' => 1,
        ]);
    }// end item()

    private function assertTabsKeepTagZero(string $html): void
    {
        foreach (['/system/S?tag=0', '/system/S/art?tag=0', '/system/S/music?tag=0', '/system/S/maps?tag=0'] as $link) {
            $this->assertStringContainsString($link, $html, "tab link $link lost tag=0");
        }
    }// end assertTabsKeepTagZero()

    /** @return array{0:string,1:string} the class attribute of the All chip and of the 0 chip */
    private function chipClasses(string $html): array
    {
        preg_match('!<a class="([^"]*)"[^>]*>\s*All</a>!', $html, $all);
        preg_match('!<a class="([^"]*)"[^>]*>\s*0\s*<span!', $html, $zero);

        return [$all[1] ?? 'MISSING', $zero[1] ?? 'MISSING'];
    }// end chipClasses()

    public function test_document_grid_and_list_show_tag_zero(): void
    {
        foreach (['/system/S?tag=0', '/systemList/S?tag=0'] as $url) {
            $response = $this->get($url)->assertOk()->assertSee('Tag: 0', false);
            $this->assertTabsKeepTagZero($response->getContent());
        }
    }// end test_document_grid_and_list_show_tag_zero()

    public function test_document_untagged_listing_has_no_tag_breadcrumb_or_tab_param(): void
    {
        $response = $this->get('/system/S')->assertOk()->assertDontSee('Tag:', false);
        $this->assertStringNotContainsString('?tag=', $response->getContent());
    }// end test_document_untagged_listing_has_no_tag_breadcrumb_or_tab_param()

    public function test_art_page_with_tag_zero(): void
    {
        $this->item(MediaKind::Art, ['0'], 'Zero');
        $this->item(MediaKind::Art, ['Maps'], 'Other');

        $response = $this->get('/system/S/art?tag=0')->assertOk()
            ->assertSee('Art: 0', false)->assertSee('Zero')->assertDontSee('Other');
        $html = $response->getContent();
        $this->assertTabsKeepTagZero($html);

        [$all, $zero] = $this->chipClasses($html);
        $this->assertStringNotContainsString('active', $all);
        $this->assertStringContainsString('active', $zero);
    }// end test_art_page_with_tag_zero()

    public function test_art_page_empty_result_for_tag_zero_names_the_tag(): void
    {
        $this->item(MediaKind::Art, ['Maps'], 'Other');

        $this->get('/system/S/art?tag=0')->assertOk()->assertSee('No art tagged', false);
    }// end test_art_page_empty_result_for_tag_zero_names_the_tag()

    public function test_music_page_with_tag_zero(): void
    {
        $this->item(MediaKind::Music, ['0'], 'Zero');
        $this->item(MediaKind::Music, ['Ambience'], 'Other');

        $html = $this->get('/system/S/music?tag=0')->assertOk()
            ->assertSee('Music: 0', false)->getContent();
        $this->assertTabsKeepTagZero($html);

        [$all, $zero] = $this->chipClasses($html);
        $this->assertStringNotContainsString('active', $all);
        $this->assertStringContainsString('active', $zero);
    }// end test_music_page_with_tag_zero()

    public function test_maps_page_with_tag_zero(): void
    {
        $this->item(MediaKind::Map, ['0'], 'Zero');
        $this->item(MediaKind::Map, ['Dungeons'], 'Other');

        $html = $this->get('/system/S/maps?tag=0')->assertOk()
            ->assertSee('Maps: 0', false)->getContent();
        $this->assertTabsKeepTagZero($html);
    }// end test_maps_page_with_tag_zero()

    public function test_maps_index_with_tag_zero_opens_groups_and_marks_chip(): void
    {
        $this->item(MediaKind::Map, ['0'], 'Zero');
        $this->item(MediaKind::Map, ['Dungeons'], 'Other');
        MediaItem::create([
            'path' => 'T/z.x', 'kind' => MediaKind::Map, 'system' => 'T', 'tags' => ['0'],
            'title' => 'ZeroT', 'mtime' => 1, 'size' => 1,
        ]);

        $html = $this->get('/maps?tag=0')->assertOk()->getContent();

        [$all, $zero] = $this->chipClasses($html);
        $this->assertStringNotContainsString('active', $all);
        $this->assertStringContainsString('active', $zero);
        $this->assertSame(2, substr_count($html, '<details class="mb-3" open>'), 'every group should be open');
    }// end test_maps_index_with_tag_zero_opens_groups_and_marks_chip()

    public function test_maps_index_without_tag_marks_all_active(): void
    {
        $this->item(MediaKind::Map, ['0'], 'Zero');

        [$all, $zero] = $this->chipClasses($this->get('/maps')->assertOk()->getContent());
        $this->assertStringContainsString('active', $all);
        $this->assertStringNotContainsString('active', $zero);
    }// end test_maps_index_without_tag_marks_all_active()

    public function test_search_tag_chip_is_strictly_compared(): void
    {
        $result = [
            'hits' => ['total' => ['value' => 1], 'hits' => []],
            'aggregations' => [
                'systems' => ['buckets' => [
                    ['key' => 'S', 'doc_count' => 5, 'tags' => ['buckets' => [
                        ['key' => '0', 'doc_count' => 2],
                        ['key' => 'Other', 'doc_count' => 3],
                    ]]],
                ]],
                'parents' => ['buckets' => []],
            ],
        ];
        $this->mock(LibrisInterface::class, function (MockInterface $mock) use ($result) {
            $mock->shouldReceive('searchPages')->andReturn($result);
        });

        // No tag filter: the "0" chip must not be marked active (false == '0' is true loosely).
        $html = $this->get('/search?q=x&s=S')->assertOk()->getContent();
        $this->assertSame(0, preg_match('!btn-light\s+active!', $html));

        $html = $this->get('/search?q=x&s=S&t=0')->assertOk()->getContent();
        $this->assertSame(1, preg_match_all('!btn-light\s+active!', $html));
    }// end test_search_tag_chip_is_strictly_compared()

}// end class

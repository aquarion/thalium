<?php

namespace Tests\Feature;

use App\Libris\LibrisInterface;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Tag badges and thumbnails on the system document pages (grid and list).
 */
class SystemDocumentBadgesTest extends TestCase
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

    /**
     * @param  array<int, string>  $tags
     */
    private function mockDoc(array $tags, string|false $thumbnail): void
    {
        $this->mock(LibrisInterface::class, function (MockInterface $mock) use ($tags, $thumbnail) {
            $mock->shouldReceive('docsBySystem')->andReturn(['hits' => [
                'total' => ['value' => 1],
                'hits' => [[
                    '_id' => 'S/x.pdf',
                    '_source' => [
                        'title' => 'Doc',
                        'path' => 'S/x.pdf',
                        'tags' => array_merge($tags, ['Parent']),
                    ],
                ]],
            ]]);
            $mock->shouldReceive('getDocThumbnail')->andReturn($thumbnail);
            $mock->shouldReceive('tagsForSystem')->andReturn([]);
        });
    }// end mockDoc()

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function views(): array
    {
        $out = [];
        foreach (['grid' => '/system/S', 'list' => '/systemList/S'] as $name => $url) {
            foreach (['C++', 'A&B', '100%', 'Dungeons & Dragons 5e', 'a/b?c=d#e'] as $tag) {
                $out["$name $tag"] = [$url, $tag];
            }
        }

        return $out;
    }// end views()

    #[DataProvider('views')]
    public function test_tag_badge_shows_the_tag_and_links_round_trip(string $url, string $tag): void
    {
        $this->mockDoc([$tag], 'http://thumbs/x.png');

        $html = $this->get($url)->assertOk()->getContent();

        preg_match_all('!<a class="badge[^>]*href="([^"]*)"[^>]*>([^<]*)</a>!', $html, $m, PREG_SET_ORDER);
        $this->assertCount(1, $m);

        $this->assertSame($tag, html_entity_decode($m[0][2], ENT_QUOTES));

        $href = html_entity_decode($m[0][1], ENT_QUOTES);
        parse_str((string) parse_url($href, PHP_URL_QUERY), $query);
        $this->assertSame($tag, $query['tag']);
    }// end test_tag_badge_shows_the_tag_and_links_round_trip()

    public function test_cplusplus_link_is_percent_encoded(): void
    {
        $this->mockDoc(['C++'], 'http://thumbs/x.png');

        $this->get('/system/S')->assertOk()->assertSee('?tag=C%2B%2B', false);
    }// end test_cplusplus_link_is_percent_encoded()

    public function test_grid_renders_img_when_thumbnail_exists(): void
    {
        $this->mockDoc([], 'http://thumbs/x.png');

        $this->get('/system/S')->assertOk()
            ->assertSee('<img src="http://thumbs/x.png" class="book-cover"', false)
            ->assertDontSee('media-no-thumb');
    }// end test_grid_renders_img_when_thumbnail_exists()

    public function test_grid_renders_placeholder_when_thumbnail_missing(): void
    {
        $this->mockDoc([], false);

        $html = $this->get('/system/S')->assertOk()->assertSee('media-no-thumb')->getContent();

        $this->assertDoesNotMatchRegularExpression('!<img[^>]*src=""!', $html);
        $this->assertStringNotContainsString('class="book-cover"', $html);
    }// end test_grid_renders_placeholder_when_thumbnail_missing()

    public function test_list_view_renders_no_thumbnail_images(): void
    {
        $this->mockDoc([], false);

        $html = $this->get('/systemList/S')->assertOk()->getContent();

        $this->assertDoesNotMatchRegularExpression('!<img[^>]*src=""!', $html);
    }// end test_list_view_renders_no_thumbnail_images()
}// end class

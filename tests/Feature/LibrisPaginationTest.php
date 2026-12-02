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
 * Page links on the system document pages must keep the active tag filter.
 */
class LibrisPaginationTest extends TestCase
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

    private function mockTotal(int $total): void
    {
        $this->mock(LibrisInterface::class, function (MockInterface $mock) use ($total) {
            $mock->shouldReceive('docsBySystem')
                ->andReturn(['hits' => ['total' => ['value' => $total], 'hits' => []]]);
            $mock->shouldReceive('tagsForSystem')->andReturn([]);
        });
    }// end mockTotal()

    /** @return array<string, array{0:string}> */
    public static function pages(): array
    {
        return ['grid' => ['/system/S'], 'list' => ['/systemList/S']];
    }// end pages()

    #[DataProvider('pages')]
    public function test_next_page_link_keeps_a_named_tag(string $path): void
    {
        $this->mockTotal(120);

        $html = $this->get($path.'?tag=Foo')->assertOk()->getContent();

        $this->assertStringContainsString('tag=Foo&amp;page=2', $html);
    }// end test_next_page_link_keeps_a_named_tag()

    #[DataProvider('pages')]
    public function test_next_page_link_keeps_tag_zero(string $path): void
    {
        $this->mockTotal(120);

        $html = $this->get($path.'?tag=0')->assertOk()->getContent();

        $this->assertStringContainsString('tag=0&amp;page=2', $html);
    }// end test_next_page_link_keeps_tag_zero()

    #[DataProvider('pages')]
    public function test_untagged_next_page_link_has_no_tag(string $path): void
    {
        $this->mockTotal(120);

        $html = $this->get($path)->assertOk()->getContent();

        $this->assertStringContainsString('?page=2', $html);
        $this->assertStringNotContainsString('tag=', $html);
    }// end test_untagged_next_page_link_has_no_tag()

    public function test_page_count_never_exceeds_the_reachable_last_page(): void
    {
        // Elasticsearch caps hits.total at 10,000 but only 166 pages of 60 are servable.
        $this->mockTotal(10000);

        $response = $this->get('/system/S')->assertOk();

        $this->assertSame(166, (int) $response->viewData('pages'));
        $this->assertSame(166, $response->viewData('pagination')->lastPage());
        $response->assertSee('Page 1 of 166', false);
    }// end test_page_count_never_exceeds_the_reachable_last_page()

}// end class

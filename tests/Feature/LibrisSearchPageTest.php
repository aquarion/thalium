<?php

namespace Tests\Feature;

use App\Libris\LibrisInterface;
use App\Service\SearchService;
use Database\Factories\UserFactory;
use Elastic\Elasticsearch\Response\Elasticsearch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * Characterisation tests for the web search page.
 */
class LibrisSearchPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('libris');
        $this->actingAs(UserFactory::new()->create());
    }// end setUp()

    private function esResult(): array
    {
        return [
            'hits' => [
                'total' => ['value' => 45],
                'hits' => [[
                    '_source' => [
                        'path' => 'Sys/doc.pdf',
                        'title' => 'A Doc',
                        'system' => 'Sys',
                        'tags' => ['rulebook'],
                        'pageNo' => 7,
                    ],
                    'highlight' => ['attachment.content' => ['a <em>fireball</em> here']],
                ]],
            ],
            'aggregations' => [
                'systems' => ['buckets' => [
                    ['key' => 'Sys', 'doc_count' => 45, 'tags' => ['buckets' => [
                        ['key' => 'rulebook', 'doc_count' => 30],
                    ]]],
                ]],
                'parents' => ['buckets' => [['key' => 'Sys/doc.pdf', 'doc_count' => 12]]],
            ],
        ];
    }// end esResult()

    /**
     * Every call the controller makes is mocked: only searchPages touches the library.
     */
    private function mockSearch(mixed $return, mixed $page, mixed $system, mixed $document, mixed $tag, mixed $terms = 'x'): void
    {
        $this->mock(LibrisInterface::class, function (MockInterface $mock) use ($return, $page, $system, $document, $tag, $terms) {
            $mock->shouldReceive('searchPages')
                ->once()
                ->with(
                    Mockery::on(fn ($v) => $v === $terms),
                    Mockery::on(fn ($v) => $v === $system),
                    Mockery::on(fn ($v) => $v === $document),
                    Mockery::on(fn ($v) => $v === $tag),
                    Mockery::on(fn ($v) => $v === $page),
                    Mockery::on(fn ($v) => $v === 20),
                )
                ->andReturn($return);
        });
    }// end mockSearch()

    private function assertRenderedSearch($response, array $expected, string $path = '/search'): void
    {
        $response->assertOk()->assertViewIs('search');

        $this->assertSame($expected['systems'], $response->viewData('systems'));
        $this->assertSame($expected['top_docs'], $response->viewData('top_docs'));
        $this->assertSame($expected['tagList'], $response->viewData('tagList'));
        $this->assertSame('x', $response->viewData('query'));
        $this->assertSame($expected['system'], $response->viewData('system'));
        $this->assertSame($expected['active_tag'], $response->viewData('active_tag'));
        $this->assertSame($expected['document'], $response->viewData('document'));

        $hits = $response->viewData('hits');
        $this->assertCount(1, $hits);
        $this->assertSame(
            Storage::disk('libris')->url('Sys/doc.pdf'),
            $hits[0]['_source']['download']
        );
        $this->assertSame('Sys/doc.pdf', $hits[0]['_source']['path']);
        $this->assertSame(['a <em>fireball</em> here'], $hits[0]['highlight']['attachment.content']);

        $pagination = $response->viewData('pagination');
        $this->assertInstanceOf(LengthAwarePaginator::class, $pagination);
        $this->assertSame(45, $pagination->total());
        $this->assertSame(20, $pagination->perPage());
        $this->assertSame($expected['pageUrl'], $pagination->url(2));
    }// end assertRenderedSearch()

    private function expectedDefaults(): array
    {
        $result = $this->esResult();

        return [
            'systems' => $result['aggregations']['systems']['buckets'],
            'top_docs' => $result['aggregations']['parents']['buckets'],
            'tagList' => $result['aggregations']['systems']['buckets'][0]['tags']['buckets'],
            'system' => false,
            'active_tag' => false,
            'document' => false,
            'pageUrl' => url('/search').'?q=x&page=2',
        ];
    }// end expectedDefaults()

    public function test_search_renders_view_with_array_response(): void
    {
        $this->mockSearch($this->esResult(), 1, false, false, false);

        $this->assertRenderedSearch($this->get('/search?q=x'), $this->expectedDefaults());
    }// end test_search_renders_view_with_array_response()

    public function test_search_renders_view_with_response_object(): void
    {
        $object = Mockery::mock(Elasticsearch::class);
        $object->shouldReceive('asArray')->once()->andReturn($this->esResult());

        $this->mockSearch($object, 1, false, false, false);

        $this->assertRenderedSearch($this->get('/search?q=x'), $this->expectedDefaults());
    }// end test_search_renders_view_with_response_object()

    public function test_search_passes_filters_and_raw_page_and_keeps_them_in_pagination(): void
    {
        $this->mockSearch($this->esResult(), 2, 'Sys', 'Sys/doc.pdf', 'rulebook');

        $expected = $this->expectedDefaults();
        $expected['system'] = 'Sys';
        $expected['active_tag'] = 'rulebook';
        $expected['document'] = 'Sys/doc.pdf';
        $expected['pageUrl'] = url('/search').'?'.http_build_query([
            'q' => 'x', 's' => 'Sys', 'd' => 'Sys/doc.pdf', 't' => 'rulebook', 'page' => 2,
        ]);

        $this->assertRenderedSearch(
            $this->get('/search?'.http_build_query([
                'q' => 'x', 's' => 'Sys', 'd' => 'Sys/doc.pdf', 't' => 'rulebook', 'page' => 2,
            ])),
            $expected
        );
    }// end test_search_passes_filters_and_raw_page_and_keeps_them_in_pagination()

    public function test_search_without_q_reaches_search_pages_with_null_terms(): void
    {
        $this->mockSearch($this->esResult(), 1, false, false, false, null);

        $response = $this->get('/search')->assertOk()->assertViewIs('search');

        $this->assertNull($response->viewData('query'));
        $this->assertFalse($response->viewData('system'));
    }// end test_search_without_q_reaches_search_pages_with_null_terms()

    public function test_search_with_array_filter_passes_the_array_through_unchanged(): void
    {
        // The strict mock (once, array === ['a']) proves the array reached searchPages
        // unchanged. The view then fails to build a route URL from an array system,
        // as it always has; that pre-existing 500 is pinned, not endorsed.
        $this->mockSearch($this->esResult(), 1, ['a'], false, false);

        $this->get('/search?q=x&s[]=a')->assertServerError();
    }// end test_search_with_array_filter_passes_the_array_through_unchanged()

    public function test_search_tag_zero_is_a_tag_and_kept_in_pagination(): void
    {
        $this->mockSearch($this->esResult(), 1, false, false, '0');

        $response = $this->get('/search?q=x&t=0')->assertOk();

        $this->assertSame('0', $response->viewData('active_tag'));
        $this->assertSame(url('/search').'?q=x&t=0&page=2', $response->viewData('pagination')->url(2));
    }// end test_search_tag_zero_is_a_tag_and_kept_in_pagination()

    public function test_search_empty_page_is_page_one_not_a_negative_offset(): void
    {
        $this->mockSearch($this->esResult(), 1, false, false, false);

        $this->get('/search?q=x&page=')->assertOk();
    }// end test_search_empty_page_is_page_one_not_a_negative_offset()

    public function test_search_page_is_clamped_to_the_result_window(): void
    {
        $last = intdiv(SearchService::MAX_RESULT_WINDOW, SearchService::PER_PAGE);
        $this->assertSame(500, $last);
        $this->mockSearch($this->esResult(), $last, false, false, false);

        $this->get('/search?q=x&page=99999')->assertOk();
    }// end test_search_page_is_clamped_to_the_result_window()

    public function test_search_page_below_one_or_junk_is_page_one(): void
    {
        $this->mockSearch($this->esResult(), 1, false, false, false);
        $this->get('/search?q=x&page=-5')->assertOk();

        $this->mockSearch($this->esResult(), 1, false, false, false);
        $this->get('/search?q=x&page=abc')->assertOk();
    }// end test_search_page_below_one_or_junk_is_page_one()

}// end class

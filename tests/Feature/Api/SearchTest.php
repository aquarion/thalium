<?php

namespace Tests\Feature\Api;

use App\Libris\LibrisInterface;
use App\Models\User;
use App\Service\SearchService;
use Database\Factories\UserFactory;
use Elastic\Elasticsearch\Response\Elasticsearch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Mockery;
use Mockery\MockInterface;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

class SearchTest extends TestCase
{
    use RefreshDatabase;

    private function actingToken(): string
    {
        /** @var User $user */
        $user = UserFactory::new()->create();

        return $user->createToken('t')->plainTextToken;

    }// end actingToken()

    private function esResult(): array
    {
        return [
            'hits' => [
                'total' => ['value' => 57],
                'hits' => [
                    [
                        '_source' => [
                            'path' => 'Sys/doc.pdf',
                            'title' => 'A Doc',
                            'system' => 'Sys',
                            'tags' => ['rulebook', '5e'],
                            'pageNo' => 241,
                        ],
                        'highlight' => ['attachment.content' => ['a <em>fireball</em> here', 'second']],
                    ],
                    [
                        '_source' => [
                            'path' => 'Sys/other.pdf',
                            'title' => 'Other',
                            'system' => 'Sys',
                            'tags' => [],
                            'pageNo' => 3,
                        ],
                    ],
                ],
            ],
            'aggregations' => [
                'systems' => ['buckets' => [
                    ['key' => 'Sys', 'doc_count' => 41, 'tags' => ['buckets' => [['key' => 'rulebook', 'doc_count' => 2]]]],
                ]],
                'parents' => ['buckets' => [
                    ['key' => 'Sys/doc.pdf', 'doc_count' => 12],
                    ['key' => 'Sys/other.pdf', 'doc_count' => 1],
                ]],
            ],
        ];

    }// end esResult()

    private function emptyResult(): array
    {
        return [
            'hits' => ['total' => ['value' => 0], 'hits' => []],
            'aggregations' => ['systems' => ['buckets' => []], 'parents' => ['buckets' => []]],
        ];

    }// end emptyResult()

    private function mockSearch(mixed $return, mixed $system = false, mixed $document = false, mixed $tag = false, mixed $page = 1): void
    {
        $this->mock(LibrisInterface::class, function (MockInterface $mock) use ($return, $system, $document, $tag, $page) {
            $mock->shouldReceive('searchPages')
                ->once()
                ->with(
                    'fireball',
                    Mockery::on(fn ($v) => $v === $system),
                    Mockery::on(fn ($v) => $v === $document),
                    Mockery::on(fn ($v) => $v === $tag),
                    Mockery::on(fn ($v) => $v === $page),
                    Mockery::on(fn ($v) => $v === 20),
                )
                ->andReturn($return);
        });

    }// end mockSearch()

    public function test_requires_auth(): void
    {
        $this->mock(LibrisInterface::class)->shouldNotReceive('searchPages');

        $this->getJson('/api/v1/search?q=fireball')->assertStatus(401);

    }// end test_requires_auth()

    public function test_returns_hits_with_page_and_snippet(): void
    {
        $this->mockSearch($this->esResult());

        $this->withToken($this->actingToken())
            ->getJson('/api/v1/search?q=fireball')
            ->assertOk()
            ->assertExactJson([
                'data' => [
                    [
                        'document_id' => 'Sys/doc.pdf',
                        'title' => 'A Doc',
                        'system' => 'Sys',
                        'tags' => ['rulebook', '5e'],
                        'page' => 241,
                        'snippet' => 'a <em>fireball</em> here',
                    ],
                    [
                        'document_id' => 'Sys/other.pdf',
                        'title' => 'Other',
                        'system' => 'Sys',
                        'tags' => [],
                        'page' => 3,
                        'snippet' => '',
                    ],
                ],
                'meta' => ['page' => 1, 'per_page' => 20, 'total' => 57],
                'facets' => [
                    'systems' => [['key' => 'Sys', 'doc_count' => 41]],
                    'documents' => [
                        ['key' => 'Sys/doc.pdf', 'doc_count' => 12],
                        ['key' => 'Sys/other.pdf', 'doc_count' => 1],
                    ],
                ],
            ]);

    }// end test_returns_hits_with_page_and_snippet()

    public function test_hit_matches_the_openapi_schema(): void
    {
        $this->mockSearch($this->esResult());
        $hit = Yaml::parseFile(base_path('docs/api/openapi.yaml'))['components']['schemas']['SearchHit'];

        $actual = $this->withToken($this->actingToken())
            ->getJson('/api/v1/search?q=fireball')
            ->assertOk()
            ->json('data.0');

        foreach ($hit['required'] as $key) {
            $this->assertArrayHasKey($key, $actual);
        }
        $this->assertEqualsCanonicalizing(array_keys($hit['properties']), array_keys($actual));

    }// end test_hit_matches_the_openapi_schema()

    public function test_filters_are_passed_through(): void
    {
        $this->mockSearch($this->emptyResult(), 'Sys', 'Sys/doc.pdf', 'rulebook', 3);

        $this->withToken($this->actingToken())
            ->getJson('/api/v1/search?'.http_build_query([
                'q' => 'fireball', 's' => 'Sys', 'd' => 'Sys/doc.pdf', 't' => 'rulebook', 'page' => 3,
            ]))
            ->assertOk()
            ->assertJsonPath('meta', ['page' => 3, 'per_page' => 20, 'total' => 0]);

    }// end test_filters_are_passed_through()

    public function test_tag_zero_is_passed_as_the_string_zero(): void
    {
        // A folder can be named `0`: the filter must reach the index as the string '0', not as "no filter".
        $this->mockSearch($this->emptyResult(), false, false, '0', 1);

        $this->withToken($this->actingToken())
            ->getJson('/api/v1/search?q=fireball&t=0')
            ->assertOk();

    }// end test_tag_zero_is_passed_as_the_string_zero()

    public function test_missing_q_is_422_and_not_queried(): void
    {
        $this->mock(LibrisInterface::class)->shouldNotReceive('searchPages');

        $token = $this->actingToken();

        $this->withToken($token)->getJson('/api/v1/search')
            ->assertStatus(422)->assertJsonValidationErrors(['q']);
        $this->withToken($token)->getJson('/api/v1/search?q=')
            ->assertStatus(422)->assertJsonValidationErrors(['q']);

    }// end test_missing_q_is_422_and_not_queried()

    public function test_invalid_page_is_422_and_not_queried(): void
    {
        $this->mock(LibrisInterface::class)->shouldNotReceive('searchPages');

        $this->withToken($this->actingToken())->getJson('/api/v1/search?q=fireball&page=0')
            ->assertStatus(422)->assertJsonValidationErrors(['page']);

    }// end test_invalid_page_is_422_and_not_queried()

    public function test_empty_results_are_an_empty_array_not_an_error(): void
    {
        $this->mockSearch($this->emptyResult());

        $this->withToken($this->actingToken())
            ->getJson('/api/v1/search?q=fireball')
            ->assertOk()
            ->assertExactJson([
                'data' => [],
                'meta' => ['page' => 1, 'per_page' => 20, 'total' => 0],
                'facets' => ['systems' => [], 'documents' => []],
            ]);

    }// end test_empty_results_are_an_empty_array_not_an_error()

    public function test_facets_expose_systems_and_documents(): void
    {
        $this->mockSearch($this->esResult());

        $this->withToken($this->actingToken())
            ->getJson('/api/v1/search?q=fireball')
            ->assertOk()
            ->assertJsonPath('facets.systems.0', ['key' => 'Sys', 'doc_count' => 41])
            ->assertJsonPath('facets.documents.1', ['key' => 'Sys/other.pdf', 'doc_count' => 1])
            ->assertJsonMissingPath('facets.systems.0.tags');

    }// end test_facets_expose_systems_and_documents()

    public function test_service_gives_same_output_for_array_and_response_object(): void
    {
        $object = Mockery::mock(Elasticsearch::class);
        $object->shouldReceive('asArray')->once()->andReturn($this->esResult());

        $fromArray = $this->searchWith($this->esResult());
        $fromObject = $this->searchWith($object);

        $this->assertSame($fromArray, $fromObject);
        $this->assertSame(57, $fromObject['total']);
        $this->assertSame('Sys/doc.pdf', $fromObject['hits'][0]['document_id']);

    }// end test_service_gives_same_output_for_array_and_response_object()

    private function searchWith(mixed $return): array
    {
        $libris = Mockery::mock(LibrisInterface::class);
        $libris->shouldReceive('searchPages')->once()->andReturn($return);

        return (new SearchService($libris))->search('fireball', false, false, false, 1);

    }// end searchWith()

    public function test_hit_without_path_is_dropped_and_logged_but_total_is_kept(): void
    {
        Log::spy();
        $result = $this->emptyResult();
        $result['hits']['total']['value'] = 2;
        $result['hits']['hits'] = [
            ['_id' => 'Sys/a.pdf/1', '_source' => ['path' => 'Sys/a.pdf', 'title' => 'A', 'pageNo' => 1]],
            ['_id' => 'orphan-hit', '_source' => ['title' => 'No path']],
        ];

        $out = $this->searchWith($result);

        $this->assertCount(1, $out['hits']);
        $this->assertSame('Sys/a.pdf', $out['hits'][0]['document_id']);
        $this->assertSame(2, $out['total']);
        Log::shouldHaveReceived('warning')->once()->withArgs(fn ($message) => str_contains($message, 'orphan-hit'));

    }// end test_hit_without_path_is_dropped_and_logged_but_total_is_kept()

    public function test_timed_out_or_partial_shard_failure_is_logged(): void
    {
        Log::spy();
        $timedOut = $this->emptyResult();
        $timedOut['timed_out'] = true;
        $this->searchWith($timedOut);

        $failed = $this->emptyResult();
        $failed['_shards'] = ['total' => 5, 'successful' => 4, 'failed' => 1];
        $this->searchWith($failed);

        Log::shouldHaveReceived('warning')->twice();

    }// end test_timed_out_or_partial_shard_failure_is_logged()

    public function test_healthy_response_logs_nothing(): void
    {
        Log::spy();
        $ok = $this->emptyResult();
        $ok['timed_out'] = false;
        $ok['_shards'] = ['total' => 5, 'successful' => 5, 'failed' => 0];
        $this->searchWith($ok);

        Log::shouldNotHaveReceived('warning');

    }// end test_healthy_response_logs_nothing()

    public function test_missing_aggregations_give_empty_facets(): void
    {
        $out = $this->searchWith(['hits' => ['total' => ['value' => 0], 'hits' => []]]);

        $this->assertSame([], $out['systems']);
        $this->assertSame([], $out['documents']);

    }// end test_missing_aggregations_give_empty_facets()

    public function test_hit_without_a_page_number_is_dropped_and_logged(): void
    {
        Log::spy();
        $result = $this->emptyResult();
        $result['hits']['total']['value'] = 2;
        $result['hits']['hits'] = [
            ['_id' => 'Sys/a.pdf/0', '_source' => ['path' => 'Sys/a.pdf', 'pageNo' => 0]],
            ['_id' => 'Sys/a.pdf', '_source' => ['path' => 'Sys/a.pdf', 'title' => 'No page']],
        ];

        $out = $this->searchWith($result);

        $this->assertCount(1, $out['hits']);
        $this->assertSame(0, $out['hits'][0]['page']);
        Log::shouldHaveReceived('warning')->once()->withArgs(fn ($message) => str_contains($message, 'Sys/a.pdf'));

    }// end test_hit_without_a_page_number_is_dropped_and_logged()

    public function test_empty_highlight_array_gives_empty_snippet(): void
    {
        $result = $this->emptyResult();
        $result['hits']['hits'] = [
            ['_id' => 'a', '_source' => ['path' => 'Sys/a.pdf', 'pageNo' => 1], 'highlight' => []],
        ];

        $this->assertSame('', $this->searchWith($result)['hits'][0]['snippet']);

    }// end test_empty_highlight_array_gives_empty_snippet()

    public function test_search_title_is_not_url_decoded(): void
    {
        $result = $this->emptyResult();
        $result['hits']['hits'] = [
            ['_id' => 'a', '_source' => ['path' => 'Sys/a.pdf', 'title' => 'A%20Doc', 'pageNo' => 1]],
        ];

        $this->assertSame('A%20Doc', $this->searchWith($result)['hits'][0]['title']);

    }// end test_search_title_is_not_url_decoded()

    public function test_empty_query_string_filters_and_page_mean_omitted(): void
    {
        $this->mockSearch($this->emptyResult(), false, false, false, 1);

        $this->withToken($this->actingToken())
            ->getJson('/api/v1/search?q=fireball&s=&d=&t=&page=')
            ->assertOk()
            ->assertJsonPath('meta.page', 1);

    }// end test_empty_query_string_filters_and_page_mean_omitted()

    public function test_hits_with_missing_source_fields_get_safe_defaults(): void
    {
        $result = $this->emptyResult();
        $result['hits']['total']['value'] = 2;
        $result['hits']['hits'] = [
            ['_source' => ['path' => 'Sys/a.pdf', 'title' => 'A', 'system' => 'Sys', 'tags' => ['x'], 'pageNo' => 2]],
            ['_source' => ['path' => 'Sys/b.pdf', 'title' => 'B', 'system' => 'Sys', 'pageNo' => 4]],
            ['_source' => []],
        ];
        $this->mockSearch($result);

        $this->withToken($this->actingToken())
            ->getJson('/api/v1/search?q=fireball')
            ->assertOk()
            ->assertJsonPath('data.0.page', 2)
            ->assertJsonPath('data.1.tags', [])
            ->assertJsonPath('data.1.page', 4)
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.total', 2);

    }// end test_hits_with_missing_source_fields_get_safe_defaults()

    public function test_last_page_inside_the_result_window_is_allowed(): void
    {
        $this->mockSearch($this->emptyResult(), false, false, false, 500);

        $this->withToken($this->actingToken())->getJson('/api/v1/search?q=fireball&page=500')
            ->assertOk()
            ->assertJsonPath('meta.page', 500);

    }// end test_last_page_inside_the_result_window_is_allowed()

    public function test_page_beyond_the_result_window_is_422_and_not_queried(): void
    {
        $this->mock(LibrisInterface::class)->shouldNotReceive('searchPages');

        $this->withToken($this->actingToken())->getJson('/api/v1/search?q=fireball&page=501')
            ->assertStatus(422)->assertJsonValidationErrors(['page']);

    }// end test_page_beyond_the_result_window_is_422_and_not_queried()

    public function test_openapi_search_page_maximum_matches_the_result_window(): void
    {
        $params = Yaml::parseFile(base_path('docs/api/openapi.yaml'))['paths']['/search']['get']['parameters'];
        $page = collect($params)->firstWhere('name', 'page');

        $this->assertSame(intdiv(SearchService::MAX_RESULT_WINDOW, SearchService::PER_PAGE), $page['schema']['maximum']);

    }// end test_openapi_search_page_maximum_matches_the_result_window()

}// end class

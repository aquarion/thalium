<?php

namespace Tests\Unit;

use App\Facades\Elasticsearch as ElasticSearchClient;
use App\Service\Indexer\ElasticSearch;
use App\Service\ParserService;
use Mockery;
use Tests\TestCase;

class ElasticSearchPageFilterTest extends TestCase
{
    private function expectedFilter(): array
    {
        return [
            ['match' => ['doc_type' => 'page']],
            ['match' => ['path' => 'Sys/doc.pdf']],
        ];
    }

    // Elastic\Elasticsearch\Client is final, so swap in a plain double rather than mocking the facade
    public function test_fetch_all_pages_for_a_document_excludes_the_document_record(): void
    {
        $client = Mockery::mock();
        $client->shouldReceive('search')
            ->once()
            ->withArgs(fn ($params) => $params['body']['query']['bool']['filter'] === $this->expectedFilter())
            ->andReturn(['hits' => ['hits' => []]]);
        ElasticSearchClient::swap($client);

        (new ElasticSearch)->fetchAllPages('Sys/doc.pdf');
    }

    public function test_count_all_pages_for_a_document_excludes_the_document_record(): void
    {
        $client = Mockery::mock();
        $client->shouldReceive('count')
            ->once()
            ->withArgs(fn ($params) => $params['body']['query']['bool']['filter'] === $this->expectedFilter())
            ->andReturn(['count' => 0]);
        ElasticSearchClient::swap($client);

        (new ElasticSearch)->countAllPages('Sys/doc.pdf');
    }

    /**
     * @return array<string, mixed>
     */
    private function listDocumentsQuery(int|string|false $tag): array
    {
        $captured = [];
        $client = Mockery::mock();
        $client->shouldReceive('search')->once()->andReturnUsing(function ($params) use (&$captured) {
            $captured = $params['body']['query']['bool'];

            return ['hits' => ['hits' => []]];
        });
        ElasticSearchClient::swap($client);

        (new ElasticSearch)->listDocuments('S', 1, 60, $tag);

        return $captured;
    }

    public function test_list_documents_filters_by_the_tag_string_zero(): void
    {
        $bool = $this->listDocumentsQuery('0');

        $this->assertSame(['match' => ['tags' => ['query' => '0', 'operator' => 'and']]], $bool['must'][1]);
        $this->assertCount(1, $bool['filter']);
    }

    public function test_list_documents_int_zero_is_untagged_only(): void
    {
        $bool = $this->listDocumentsQuery(0);

        $this->assertCount(1, $bool['must']);
        $this->assertCount(2, $bool['filter']);
        $this->assertArrayHasKey('script', $bool['filter'][1]);
    }

    public function test_list_documents_false_applies_no_tag_filter(): void
    {
        $bool = $this->listDocumentsQuery(false);

        $this->assertCount(1, $bool['must']);
        $this->assertCount(1, $bool['filter']);
    }

    public function test_list_documents_rejects_a_tag_that_is_not_false_zero_or_a_string(): void
    {
        foreach ([null, '', 1, ['x'], true, 0.0] as $tag) {
            try {
                (new ElasticSearch)->listDocuments('S', 1, 60, $tag);
                $this->fail('Expected InvalidArgumentException for '.var_export($tag, true));
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('$tag', $e->getMessage());
            }
        }
    }

    /**
     * @return array<int, mixed> the filter clauses searchPages built
     */
    private function searchPagesFilter(mixed $tag): array
    {
        $captured = [];
        $client = Mockery::mock();
        $client->shouldReceive('search')->once()->andReturnUsing(function ($params) use (&$captured) {
            $captured = $params['body']['query']['bool']['filter'] ?? [];

            return ['hits' => ['hits' => []]];
        });
        ElasticSearchClient::swap($client);

        (new ElasticSearch)->searchPages('x', false, false, $tag);

        return $captured;
    }

    public function test_search_pages_filters_by_the_tag_string_zero(): void
    {
        $this->assertSame([['match' => ['tags' => '0']]], $this->searchPagesFilter('0'));
    }

    public function test_search_pages_filters_by_an_ordinary_tag(): void
    {
        $this->assertSame([['match' => ['tags' => 'Maps']]], $this->searchPagesFilter('Maps'));
    }

    public function test_search_pages_false_null_and_empty_tags_apply_no_filter(): void
    {
        foreach ([false, null, ''] as $tag) {
            $this->assertSame([], $this->searchPagesFilter($tag));
        }
    }

    /**
     * @param  list<string>  $pages
     * @return list<array> the params of each index() call
     */
    private function indexedPages(array $pages): array
    {
        $parser = Mockery::mock(ParserService::class)->makePartial();
        $parser->filename = 'Sys/doc.pdf';
        $parser->system = 'Sys';
        $parser->tags = ['t'];
        $parser->title = 'Doc';
        $parser->shouldReceive('getPageCount')->andReturn(count($pages));
        $parser->shouldReceive('getPages')->andReturn($pages);

        $indexed = [];
        $client = Mockery::mock();
        $client->shouldReceive('index')->andReturnUsing(function ($params) use (&$indexed) {
            $indexed[] = $params;

            return [];
        });
        ElasticSearchClient::swap($client);

        (new ElasticSearch)->indexPages($parser);

        return $indexed;
    }

    public function test_index_pages_skips_blank_pages_but_keeps_the_numbering(): void
    {
        $indexed = $this->indexedPages(['a', '', 'c']);

        $this->assertSame(['Sys/doc.pdf/1', 'Sys/doc.pdf/3'], array_column($indexed, 'id'));
        $this->assertSame([1, 3], array_column(array_column($indexed, 'body'), 'pageNo'));
    }

    public function test_index_pages_skips_whitespace_only_pages(): void
    {
        $indexed = $this->indexedPages(["  \n\t ", 'b']);

        $this->assertSame(['Sys/doc.pdf/2'], array_column($indexed, 'id'));
    }
}

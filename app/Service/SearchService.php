<?php

namespace App\Service;

use App\Libris\LibrisInterface;
use Elastic\Elasticsearch\Response\Elasticsearch;
use Illuminate\Support\Facades\Log;

/**
 * Page-level full-text search, shared by the web search page and the API.
 */
class SearchService
{
    public const PER_PAGE = 20;

    /** ElasticSearch's default index.max_result_window: from + size may not exceed this. */
    public const MAX_RESULT_WINDOW = 10000;

    public function __construct(private readonly LibrisInterface $libris) {}// end __construct()

    /**
     * Run the search and return the Elasticsearch response as a plain array.
     *
     * The v8 Elasticsearch client returns a Response object, which can't be
     * referenced into; work on a plain array instead.
     *
     * Deliberately untyped: the web page hands over whatever the request gave
     * (null terms, array filters, the raw page value) and it must reach
     * searchPages unchanged.
     */
    public function raw(mixed $q, mixed $system, mixed $document, mixed $tag, mixed $page, int $perPage = self::PER_PAGE): array
    {
        $result = $this->libris->searchPages($q, $system, $document, $tag, $page, $perPage);

        if ($result instanceof Elasticsearch) {
            $result = $result->asArray();
        }

        return $result;

    }// end raw()

    /**
     * @return array{hits: array, total: int, systems: array, documents: array}
     */
    public function search(string $q, string|false $system, string|false $document, string|false $tag, int $page, int $perPage = self::PER_PAGE): array
    {
        $result = $this->raw($q, $system, $document, $tag, $page, $perPage);

        if (($result['timed_out'] ?? false) === true || ($result['_shards']['failed'] ?? 0) > 0) {
            Log::warning('[Search] Elasticsearch returned partial results', [
                'timed_out' => $result['timed_out'] ?? null,
                'shards' => $result['_shards'] ?? null,
            ]);
        }

        // A page record with no path cannot be linked to a document; drop it (the total stays Elasticsearch's).
        $hits = [];
        foreach ($result['hits']['hits'] as $hit) {
            if (empty($hit['_source']['path'])) {
                Log::warning('[Search] Dropping hit without a path: '.($hit['_id'] ?? '(no id)'));

                continue;
            }

            // `page` is required by the contract; a page record without a number cannot be opened at a page.
            if (! isset($hit['_source']['pageNo'])) {
                Log::warning('[Search] Dropping hit without a page number: '.($hit['_id'] ?? '(no id)'));

                continue;
            }

            $hits[] = [
                'document_id' => (string) $hit['_source']['path'],
                'title' => (string) ($hit['_source']['title'] ?? ''),
                'system' => (string) ($hit['_source']['system'] ?? ''),
                'tags' => $hit['_source']['tags'] ?? [],
                'page' => (int) $hit['_source']['pageNo'],
                // Matches are wrapped in <em> tags by Elasticsearch; kept as given.
                'snippet' => $hit['highlight']['attachment.content'][0] ?? '',
            ];
        }

        $facet = fn (array $bucket) => [
            'key' => (string) $bucket['key'],
            'doc_count' => (int) $bucket['doc_count'],
        ];

        return [
            'hits' => $hits,
            'total' => (int) $result['hits']['total']['value'],
            'systems' => array_map($facet, $result['aggregations']['systems']['buckets'] ?? []),
            'documents' => array_map($facet, $result['aggregations']['parents']['buckets'] ?? []),
        ];

    }// end search()

}// end class

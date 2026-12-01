<?php

namespace App\Service;

use App\Libris\LibrisInterface;
use Elastic\Elasticsearch\Response\Elasticsearch;

/**
 * Page-level full-text search, shared by the web search page and the API.
 */
class SearchService
{
    public const PER_PAGE = 20;

    public function __construct(private readonly LibrisInterface $libris) {}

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

        $hits = array_map(fn (array $hit) => [
            'document_id' => (string) ($hit['_source']['path'] ?? ''),
            'title' => (string) ($hit['_source']['title'] ?? ''),
            'system' => (string) ($hit['_source']['system'] ?? ''),
            'tags' => $hit['_source']['tags'] ?? [],
            'page' => (int) ($hit['_source']['pageNo'] ?? 0),
            // Matches are wrapped in <em> tags by Elasticsearch; kept as given.
            'snippet' => $hit['highlight']['attachment.content'][0] ?? '',
        ], $result['hits']['hits']);

        $facet = fn (array $bucket) => [
            'key' => (string) $bucket['key'],
            'doc_count' => (int) $bucket['doc_count'],
        ];

        return [
            'hits' => array_values($hits),
            'total' => (int) $result['hits']['total']['value'],
            'systems' => array_map($facet, $result['aggregations']['systems']['buckets'] ?? []),
            'documents' => array_map($facet, $result['aggregations']['parents']['buckets'] ?? []),
        ];

    }// end search()

}// end class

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
     * @param  mixed  $page  Passed through untouched (the web hands over the raw query value).
     */
    public function raw(string $q, string|false $system, string|false $document, string|false $tag, mixed $page, int $perPage = self::PER_PAGE): array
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
            'document_id' => $hit['_source']['path'],
            'title' => $hit['_source']['title'],
            'system' => $hit['_source']['system'],
            'tags' => $hit['_source']['tags'],
            'page' => (int) $hit['_source']['pageNo'],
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

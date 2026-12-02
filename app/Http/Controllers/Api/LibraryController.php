<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Service\LibraryCatalog;
use App\Service\SearchService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LibraryController extends Controller
{
    private const PER_PAGE = 60;

    public function systems(LibraryCatalog $catalog): JsonResponse
    {
        $systems = array_map(fn (array $system) => [
            'system' => $system['system'],
            'count' => (int) $system['count'],
            'thumbnail' => $system['thumbnail'] ?: null,
        ], $catalog->systems());

        return response()->json(['data' => array_values($systems)]);

    }// end systems()

    /**
     * An omitted tag means the top-level (untagged) documents, as on the web.
     */
    public function documents(LibraryCatalog $catalog, Request $request, string $system): JsonResponse
    {
        $validated = $request->validate([
            // ConvertEmptyStringsToNull makes `?tag=` / `?page=` null: empty means omitted.
            // from + size may not exceed ElasticSearch's max_result_window.
            'page' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:'.intdiv(SearchService::MAX_RESULT_WINDOW, self::PER_PAGE)],
            'tag' => ['sometimes', 'nullable', 'string'],
        ]);

        $page = (int) ($validated['page'] ?? 1);
        $tag = $validated['tag'] ?? 0;
        $system = $catalog->normaliseSystem($system);

        $result = $catalog->documentsForSystem($system, $page, self::PER_PAGE, $tag, null);

        $data = array_map(fn (array $doc) => [
            'id' => $doc['path'],
            'title' => $doc['name'],
            'system' => $system,
            'tags' => $doc['tags'],
            'path' => $doc['path'],
            'thumbnail' => $doc['thumbnail'] ?: null,
            // The index stores no page count, so this is always null for now.
            'page_count' => null,
            'file_url' => $catalog->fileUrl($doc['path']),
        ], $result['docs']);

        return response()->json([
            'data' => $data,
            'meta' => ['page' => $page, 'per_page' => self::PER_PAGE, 'total' => $result['total']],
            'tags' => array_map(fn (array $tag) => [
                'key' => (string) $tag['key'],
                'doc_count' => (int) $tag['doc_count'],
            ], $result['tags']),
            'counts' => $result['counts'],
        ]);

    }// end documents()

}// end class

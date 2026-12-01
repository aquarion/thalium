<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Libris\LibrisInterface;
use App\Service\LibraryCatalog;
use Elastic\Elasticsearch\Response\Elasticsearch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class DocumentController extends Controller
{
    public function show(Request $request, LibrisInterface $libris, LibraryCatalog $catalog): JsonResponse
    {
        $validated = $request->validate([
            'id' => ['required', 'string'],
        ]);

        $doc = $libris->fetchDocument($validated['id']);

        // The v8 client returns a Response object; work on a plain array.
        if ($doc instanceof Elasticsearch) {
            $doc = $doc->asArray();
        }

        // Page records (doc_type "page", ids like "Sys/doc.pdf/3") share the index; only documents are served.
        $source = $doc['_source'] ?? [];
        if (! $doc || ($source['doc_type'] ?? null) !== 'document') {
            abort(404, 'Document not found.');
        }

        if (empty($source['path'])) {
            Log::warning('[API] Document record has no path: '.$validated['id']);
            abort(404, 'Document not found.');
        }

        $tags = $source['tags'] ?? [];
        array_pop($tags);

        return response()->json([
            'id' => $source['path'],
            'title' => urldecode($source['title'] ?? ''),
            'system' => $source['system'] ?? '',
            'tags' => $tags,
            'path' => $source['path'],
            'thumbnail' => $catalog->thumbnailUrl($libris->getDocThumbnail($doc)),
            // The index stores no page count, so this is always null for now.
            'page_count' => null,
            'file_url' => $catalog->fileUrl($source['path']),
        ]);

    }// end show()

}// end class

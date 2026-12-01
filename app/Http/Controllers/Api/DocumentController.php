<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Libris\LibrisInterface;
use App\Service\LibraryCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DocumentController extends Controller
{
    public function show(Request $request, LibrisInterface $libris, LibraryCatalog $catalog): JsonResponse
    {
        $validated = $request->validate([
            'id' => ['required', 'string'],
        ]);

        $doc = $libris->fetchDocument($validated['id']);
        if (! $doc) {
            abort(404, 'Document not found.');
        }

        $source = $doc['_source'];
        $tags = $source['tags'] ?? [];
        array_pop($tags);

        return response()->json([
            'id' => $source['path'],
            'title' => urldecode($source['title']),
            'system' => $source['system'],
            'tags' => $tags,
            'path' => $source['path'],
            'thumbnail' => $libris->getDocThumbnail($doc) ?: null,
            'page_count' => null,
            'file_url' => $catalog->fileUrl($source['path']),
        ]);

    }// end show()

}// end class

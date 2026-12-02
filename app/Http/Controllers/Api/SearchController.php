<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Service\SearchService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SearchController extends Controller
{
    public function index(SearchService $search, Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['required', 'string', 'min:1'],
            'page' => ['nullable', 'integer', 'min:1', 'max:'.intdiv(SearchService::MAX_RESULT_WINDOW, SearchService::PER_PAGE)],
            's' => ['nullable', 'string'],
            'd' => ['nullable', 'string'],
            't' => ['nullable', 'string'],
        ]);

        $page = (int) ($validated['page'] ?? 1);

        $result = $search->search(
            $validated['q'],
            $validated['s'] ?? false,
            $validated['d'] ?? false,
            $validated['t'] ?? false,
            $page,
        );

        return response()->json([
            'data' => $result['hits'],
            'meta' => ['page' => $page, 'per_page' => SearchService::PER_PAGE, 'total' => $result['total']],
            'facets' => [
                'systems' => $result['systems'],
                'documents' => $result['documents'],
            ],
        ]);

    }// end index()

}// end class

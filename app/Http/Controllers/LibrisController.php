<?php

namespace App\Http\Controllers;

use App\Libris\LibrisInterface;
use App\Service\LibraryCatalog;
use App\Service\SearchService;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;

class LibrisController extends Controller
{
    public function home(LibraryCatalog $catalog): View
    {
        return view('sysindex', ['systems' => $catalog->systems()]);

    }// end home()

    public function docsBySystemList(LibraryCatalog $catalog, Request $request, $system, $view = 'systemGrid')
    {
        return $this->docsBySystem($catalog, $request, $system, 'systemList');

    }// end docsBySystemList()

    public function docsBySystem(LibraryCatalog $catalog, Request $request, $system, $view = 'systemGrid'): View
    {
        // ConvertEmptyStringsToNull turns `?page=` / `?tag=` into null.
        // Clamped to the last page Elasticsearch will serve (index.max_result_window).
        $perpage = 60;
        $lastPage = intdiv(SearchService::MAX_RESULT_WINDOW, $perpage);
        $page = min($lastPage, max(1, (int) ($request->query('page') ?? 1)));
        $system = $catalog->normaliseSystem($system);
        // int 0 = untagged (top-level) only; any non-empty string, '0' included, filters by that tag.
        $tag = $request->query('tag');
        $tag = is_string($tag) && $tag !== '' ? $tag : 0;

        $result = $catalog->documentsForSystem($system, $page, $perpage, $tag);
        $total = $result['total'];

        // ES caps hits.total (10,000) so pages beyond $lastPage cannot be served: don't advertise them.
        $paginate = new LengthAwarePaginator(
            [],
            min($total, $lastPage * $perpage),
            $perpage,
            $page,
        );

        $paginate->setPath(url()->current());
        // Keep an active tag filter on the page links (the string '0' is a tag; int 0 is "untagged").
        if (is_string($tag) && $tag !== '') {
            $paginate->appends(['tag' => $tag]);
        }

        return view(
            $view,
            [
                'system' => $system,
                'tag' => $tag,
                'tagList' => $result['tags'],
                'counts' => $result['counts'],
                'docs' => $result['docs'],
                'page' => $page,
                'pages' => min($lastPage, (int) ceil($total / $perpage)),
                'pagination' => $paginate,
            ]
        );

    }// end docsBySystem()

    public function search(SearchService $search, Request $request): View
    {
        $perpage = SearchService::PER_PAGE;

        $query = $request->query('q');
        $system = $request->query('s', false);
        $document = $request->query('d', false);
        $tag = $request->query('t', false);
        // `?page=` arrives as null; clamp to the window ES will serve rather than 500.
        $page = min(
            intdiv(SearchService::MAX_RESULT_WINDOW, $perpage),
            max(1, (int) ($request->query('page') ?? 1))
        );

        $result = $search->raw($query, $system, $document, $tag, $page, $perpage);

        $total = $result['hits']['total']['value'];

        $appends = ['q' => $query];

        if ($system) {
            $appends['s'] = $system;
        }

        if ($document) {
            $appends['d'] = $document;
        }

        if (is_string($tag) && $tag !== '') {
            $appends['t'] = $tag;
        }

        $paginate = new LengthAwarePaginator(
            [],
            $total,
            $perpage,
            $page,
            [
                'path' => url()->current(),
                'appends' => $appends,
            ]
        );

        $paginate->appends($appends);

        $values = [
            'systems' => $result['aggregations']['systems']['buckets'],
            'top_docs' => $result['aggregations']['parents']['buckets'],
            'tagList' => &$result['aggregations']['systems']['buckets'][0]['tags']['buckets'],
            'hits' => $result['hits']['hits'],
            'query' => $query,
            'system' => $system,
            'active_tag' => $tag,
            'document' => $document,
            'pagination' => $paginate,
        ];

        foreach ($values['hits'] as &$doc) {
            $doc['_source']['download'] = Storage::disk('libris')->url($doc['_source']['path']);
        }

        return view('search', $values);

    }// end search()

    public function showDocument(LibrisInterface $libris, Request $request): View
    {
        $file = $request->query('file', false);
        $page = $request->query('page', false);
        if (! $file) {
            abort(400);
        }

        $file = urldecode($file);

        $document = $libris->fetchDocument($file);
        if (! $document) {
            abort(404);
        }

        $fragment = '';
        if ($page) {
            $fragment = '#page='.$page;
        }

        $values = [
            'system' => $document['_source']['system'],
            'display_document' => $document,
            'document_download' => Storage::disk('libris')->url($document['_source']['path']).$fragment,
            'title' => $document['_source']['title'],
            'document_page' => $page,
        ];

        Log::debug($document);

        return view('document', $values);

    }// end showDocument()

}// end class

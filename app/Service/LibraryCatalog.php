<?php

namespace App\Service;

use App\Libris\LibrisInterface;
use App\Models\MediaItem;
use App\Service\Media\SystemSections;
use Illuminate\Support\Facades\Storage;

/**
 * The library listings shared by the web pages and the JSON API.
 */
class LibraryCatalog
{
    public function __construct(
        private LibrisInterface $libris,
        private SystemSections $sections,
    ) {}// end __construct()

    /**
     * Every system with documents, plus those that only have art or music (count 0).
     *
     * @return array<int, array{system:string,count:int,thumbnail:string|false}>
     */
    public function systems(): array
    {
        $systems = $this->libris->systems();
        $known = array_column($systems, 'system');
        $appended = false;

        // Systems that only have art or music still need a way in.
        foreach (MediaItem::systemsWithMedia()->keys() as $system) {
            if (! in_array($system, $known, true)) {
                $systems[] = [
                    'system' => $system,
                    'count' => 0,
                    'thumbnail' => $this->libris->getSystemThumbnail($system),
                ];
                $appended = true;
            }
        }

        if ($appended) {
            usort($systems, fn ($a, $b) => strcasecmp($a['system'], $b['system']));
        }

        return $systems;

    }// end systems()

    /**
     * The literal system name `null` stands for the empty system.
     */
    public function normaliseSystem(string $system): string
    {
        return $system === 'null' ? '' : $system;

    }// end normaliseSystem()

    /**
     * One page of a system's documents. With $tag 0 only untagged (top-level)
     * documents are listed; with a tag, those carrying it.
     *
     * @param  int|null  $documentCountOnFailure  `counts.documents` when that count query fails:
     *                                            0 for the web tabs (default), null ("unknown") for the API.
     * @return array{docs: array, total: int, tags: array, counts: array}
     */
    public function documentsForSystem(string $system, int $page, int $perPage, string|int $tag, ?int $documentCountOnFailure = 0): array
    {
        $documents = $this->libris->docsBySystem($system, $page, $perPage, $tag);
        $total = $documents['hits']['total']['value'];

        $docs = [];
        foreach ($documents['hits']['hits'] as $doc) {
            // The last stored tag (the immediate parent folder) is dropped, to match the web list.
            $tags = $doc['_source']['tags'];
            array_pop($tags);

            $docs[] = [
                'id' => $doc['_id'],
                'name' => urldecode($doc['_source']['title']),
                'path' => $doc['_source']['path'],
                'thumbnail' => $this->libris->getDocThumbnail($doc),
                'tags' => $tags,
                'download' => Storage::disk('libris')->url($doc['_source']['path']),
            ];
        }

        return [
            'docs' => $docs,
            'total' => $total,
            // LibrisInterface::tagsForSystem takes only $system; the extra arguments are ignored.
            'tags' => $this->libris->tagsForSystem($system, $page, $perPage, $tag),
            'counts' => $this->sections->counts($system, $tag ? (string) $tag : null, $documentCountOnFailure),
        ];

    }// end documentsForSystem()

    /**
     * Absolute URL of a library file; each path segment is encoded, as MediaItem::url() does.
     */
    public function fileUrl(string $path): string
    {
        $segments = array_map('rawurlencode', explode('/', $path));

        return rtrim((string) config('filesystems.disks.libris.url'), '/').'/'.implode('/', $segments);

    }// end fileUrl()

    /**
     * A document thumbnail URL on this server's host, for the API.
     *
     * The index stores whatever URL the indexing host produced, so an index copied from another
     * environment carries that environment's host. A URL whose path contains `/_thumbnails/` is
     * rebuilt on the thumbnails disk URL: the stored scheme and host are ignored, the rest of the
     * path is kept as stored (not re-encoded), and a query string or fragment is carried over.
     * Missing values become null; `data:` URIs and unrecognised forms are returned unchanged.
     */
    public function thumbnailUrl(string|false|null $stored): ?string
    {
        if ($stored === false || $stored === null || $stored === '') {
            return null;
        }

        if (str_starts_with($stored, 'data:')) {
            return $stored;
        }

        $parts = parse_url($stored);
        $path = $parts['path'] ?? null;
        if (! is_string($path)) {
            return $stored;
        }

        $marker = '/_thumbnails/';
        $at = strpos($path, $marker);
        if ($at === false) {
            return $stored;
        }

        $remainder = substr($path, $at + strlen($marker));
        if ($remainder === '') {
            return $stored;
        }

        $url = rtrim((string) config('filesystems.disks.thumbnails.url'), '/').'/'.$remainder;
        if (isset($parts['query'])) {
            $url .= '?'.$parts['query'];
        }
        if (isset($parts['fragment'])) {
            $url .= '#'.$parts['fragment'];
        }

        return $url;

    }// end thumbnailUrl()

}// end class

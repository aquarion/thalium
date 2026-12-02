<?php

namespace App\Service;

use App\Libris\LibrisInterface;
use App\Models\MediaItem;
use App\Service\Media\SystemSections;
use Illuminate\Support\Facades\Log;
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
            $source = $doc['_source'] ?? [];
            if (empty($source['path'])) {
                Log::warning('[LibraryCatalog] Document record has no path: '.($doc['_id'] ?? '?'));

                continue;
            }

            // The last stored tag (the immediate parent folder) is dropped, to match the web list.
            $tags = $source['tags'] ?? [];
            array_pop($tags);

            $docs[] = [
                'id' => $doc['_id'],
                'name' => urldecode($source['title'] ?? ''),
                'path' => $source['path'],
                'thumbnail' => $this->thumbnailFor($doc),
                'tags' => $tags,
                'download' => Storage::disk('libris')->url($source['path']),
            ];
        }

        return [
            'docs' => $docs,
            'total' => $total,
            // LibrisInterface::tagsForSystem takes only $system; the extra arguments are ignored.
            'tags' => $this->libris->tagsForSystem($system, $page, $perPage, $tag),
            'counts' => $this->sections->counts($system, is_string($tag) && $tag !== '' ? $tag : null, $documentCountOnFailure),
        ];

    }// end documentsForSystem()

    /**
     * A document's thumbnail URL, or false when it has none or could not be produced.
     *
     * Resolving may generate the thumbnail on the fly; one bad document (corrupt PDF, unwritable
     * disk, missing file) must not fail a page that lists dozens of them.
     */
    public function thumbnailFor(array $doc): string|false
    {
        try {
            return $this->libris->getDocThumbnail($doc) ?: false;
        } catch (\Throwable $e) {
            Log::warning('[LibraryCatalog] Thumbnail failed for '.($doc['_id'] ?? '?').' ('.($doc['_source']['path'] ?? '?').'): '.$e->getMessage(), ['exception' => $e]);

            return false;
        }

    }// end thumbnailFor()

    /**
     * Absolute URL of a library file; each path segment is encoded, as MediaItem::url() does.
     */
    public function fileUrl(string $path): string
    {
        $segments = array_map('rawurlencode', explode('/', $path));

        return rtrim((string) config('filesystems.disks.libris.url'), '/').'/'.implode('/', $segments);

    }// end fileUrl()

}// end class

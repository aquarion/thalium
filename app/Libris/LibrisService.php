<?php

namespace App\Libris;

use App\Exceptions;
use App\Jobs\ScanDirectory;
use App\Jobs\ScanFile;
use App\Service\Indexer\ElasticSearch;
use App\Service\Media\MediaClassifier;
use App\Service\Media\MediaIngestService;
use App\Service\Media\MediaKind;
use App\Service\Media\MediaSource;
use App\Service\ParserService;
use App\Service\ParseTextService;
use App\Service\PDFBoxService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class LibrisService implements LibrisInterface
{
    protected $title;

    private $indexer;

    private $presentCache = [];

    private $missingCache = [];

    public function __construct()
    {
        $this->indexer = new ElasticSearch;

    }// end __construct()

    public function addDocument($file, $log = false)
    {
        // A map PDF is media, not a Document: never index it, however it got here.
        if (MediaClassifier::isMapPath($file)) {
            return $this->scanFile($file);
        }

        $boom = explode('/', $file);
        $title = array_pop($boom);
        $this->title = $title;

        if (strpos($title, '.') === 0) {
            Log::error("[AddDoc] Ignoring Name: [{$file}], hidden file");

            return true;
        }

        $lastModified = Storage::disk('libris')->lastModified($file);

        if ($doc = $this->fetchDocument($file)) {
            if (isset($doc['_source']['last_modified'])) {
                if ($doc['_source']['last_modified'] == $lastModified) {
                    Log::info("[AddDoc] $file is already in the index with the same date");

                    return true;
                }
            }

            Log::info("[AddDoc] $file is already in the index, but this is different?");
        }

        $parser = $this->getParser($file);

        if ($parser) {
            $this->indexDocument($parser);
        } else {
            Log::warning("[AddDoc] No parser for $file");
            throw new Exceptions\LibrisFileNotSupported("No parser for $file");
        }

    }// end addDocument()

    public function indexDocument(ParserService $parser)
    {
        // try {

        $parseResult = $parser->parsePages();

        if (! $parseResult) {
            Log::warning("No searchable content found in document {$parser->filename}");
            // Todo: Add a way to index documents without searchable content
        }

        // } catch (Exceptions\LibrisParseFailed $e) {
        //     Log::error("[AddDoc] FAILED TO PARSE Name: [{$parser->filename}], System: [{$parser->system}]");
        //     return 5;
        // }

        Log::debug("[AddDoc] Name: {$parser->title}, System: {$parser->system}, Tags: ".implode(',', $parser->tags));

        // The parser already holds a copy of the file: a second one would copy the whole PDF again.
        $image = $parser->generateDocThumbnail();
        $thumbnailName = $this->saveDocThumbnail($image, $parser->filename);

        $this->indexer->indexDocument($parser, $thumbnailName);

        if ($parseResult) {
            // If we have pages
            $this->indexer->indexPages($parser);
        }

        return 0;

    }// end indexDocument()

    public function getParser($file)
    {
        $mimeType = Storage::disk('libris')->mimeType($file);
        $mimeTypeArray = explode('/', $mimeType);

        $parser = false;

        if ($mimeType == 'application/pdf') {
            Log::debug("[Parser] Parsing PDF $file ...");
            $parser = new PDFBoxService($file);
        } elseif ($mimeTypeArray && $mimeTypeArray[0] == 'text') {
            Log::debug("[Parser] Parsing $mimeType $file as text ...");
            $parser = new ParseTextService($file);
        } else {
            Log::debug("[Parser] Ignoring $mimeType $file, cannot parse ...");

            return false;
        }

        return $parser;

    }// end getParser()

    public function deleteDocument($docId)
    {
        return $this->indexer->deleteDocument($docId);

    }// end deleteDocument()

    public function updateDocument($docId, $body)
    {
        return $this->indexer->updateDocument($docId, $body);

    }// end updateDocument()

    public function deletePage($docId)
    {
        $this->indexer->deletePage($docId);

    }// end deletePage()

    public function fetchDocument($id)
    {
        return $this->indexer->fetchDocument($id);

    }// end fetchDocument()

    public function deleteIndex()
    {
        $this->indexer->deleteIndex();

    }// end deleteIndex()

    public function scanFile($filename, string $source = 'library')
    {
        Log::debug('[Scanfile] Got lock for '.$filename.' = '.md5($filename));

        $source = MediaSource::from($source);

        // The maps tree is only ever media.
        if ($source === MediaSource::Maps) {
            app(MediaIngestService::class)->ingest($filename, false, $source);
            Log::info('[Scanfile] Finished map '.$filename);

            return 0;
        }

        // Images and music, and PDFs in Maps folders, are cached in media_items, never indexed in Elasticsearch.
        if (MediaKind::fromPath($filename) !== null || MediaClassifier::isMapPath($filename)) {
            app(MediaIngestService::class)->ingest($filename);

            if (MediaKind::isPdf($filename)) {
                $this->removeFromIndex($filename);
            }

            Log::info('[Scanfile] Finished media '.$filename);

            return 0;
        }

        try {
            $returnValue = $this->addDocument($filename);
            Log::info('[Scanfile] Finished '.$filename);
        } catch (Exceptions\LibrisFileNotSupported $e) {
            Log::warning('[Scanfile] Unsupported File Type '.$filename);

            return 0;
        } catch (Exceptions\LibrisTooLarge $e) {
            Log::warning('[Scanfile] File too big '.$filename);

            return 0;
        }

        // if ($returnValue !== true) {
        //     Log::error("[Scanfile] Bad return value ($returnValue) from PDFBox");
        //     throw new Exceptions\LibrisParserError("Bad return value ($returnValue) from PDFBox");
        // }

        return $returnValue;

    }// end scanFile()

    /**
     * A PDF that has become a map must stop being a Document: drop any copy of it from the index.
     */
    private function removeFromIndex($filename): void
    {
        $doc = $this->fetchDocument($filename);

        if ($doc) {
            $this->deleteDocument($doc['_id']);
            Log::info('[Scanfile] Removed map '.$filename.' from the index');
        }

    }// end removeFromIndex()

    public function dispatchIndexFile($filename)
    {
        if (Storage::disk('libris')->missing($filename)) {
            Log::error("[dispatchIndexFile] No Such File $filename");

            return false;
        }

        $mimeType = Storage::disk('libris')->mimeType($filename);

        Log::info("[dispatchIndexFile] New File Scan Job: File: $filename");
        ScanFile::dispatch($filename);

        return true;

    }// end dispatchIndexFile()

    public function dispatchIndexDir($filename)
    {
        if (! Storage::disk('libris')->directoryExists($filename)) {
            Log::error("$filename is not a directory");

            return false;
        }

        $tags = explode('/', $filename);
        $system = substr(array_unshift($tags), 0, -4);

        Log::info("[indexDir] New Dir Scan Job: Sys: $system, Tags: ".implode(',', $tags).", File: $filename");
        ScanDirectory::dispatch($filename);

        return true;

    }// end dispatchIndexDir()

    public function countAllDocuments()
    {
        return $this->indexer->countAllDocuments();

    }// end countAllDocuments()

    public function fetchAllDocuments($tag = false, $size = 100, $searchAfter = false)
    {
        return $this->indexer->fetchAllDocuments($tag, $size, $searchAfter);

    }// end fetchAllDocuments()

    public function countAllPages($docId = false)
    {
        return $this->indexer->countAllPages($docId);

    }// end countAllPages()

    public function fetchAllPages($docId = false, $size = 100, $searchAfter = false)
    {
        return $this->indexer->fetchAllPages($docId, $size, $searchAfter)['hits']['hits'];

    }// end fetchAllPages()

    public function systems()
    {
        $systems = $this->indexer->listSystems();
        foreach ($systems as &$system) {
            $system['thumbnail'] = $this->getSystemThumbnail($system['system']);
        }

        return $systems;

    }// end systems()

    public function docsBySystem($system, $page, $perpage, $tag)
    {
        return $this->indexer->listDocuments($system, $page, $perpage, $tag);

    }// end docsBySystem()

    public static function tagSort($a, $b)
    {
        if ($a['key'] == $b['key']) {
            return 0;
        }

        if ($a['key'] > $b['key']) {
            return 1;
        } else {
            return -1;
        }

    }// end tagSort()

    public function tagsForSystem($system)
    {
        $tagList = $this->indexer->tagsForSystem($system);

        usort($tagList, [LibrisService::class, 'tagSort']);

        return $tagList;

    }// end tagsForSystem()

    public function searchPages($terms, $system, $document, $tag, $page = 1, $size = 60)
    {
        return $this->indexer->searchPages($terms, $system, $document, $tag, $page, $size);

    }// end searchPages()

    public function getDocThumbnail($doc, $regen = false)
    {
        $thumbnailUrl = $this->indexer->getDocThumbnail($doc);

        if ($regen == 'generic' && $thumbnailUrl) {
            $mimeType = Storage::disk('libris')->mimeType($doc['_source']['path']);
            if ($mimeType !== 'application/pdf') {
                return $this->updateDocThumbnail($doc);
            }
        }

        if ($regen == 'all') {
            return $this->updateDocThumbnail($doc);
        } elseif ($thumbnailUrl) {
            return $this->thumbnailUrl($thumbnailUrl);
        } else {
            return $this->updateDocThumbnail($doc);
        }

    }// end getDocThumbnail()

    /**
     * The absolute thumbnail URL on this server, for a value stored in the index.
     *
     * A bare file name, or an absolute URL whose path contains `/_thumbnails/` (stored by an
     * older version, possibly by another host), is resolved onto the current thumbnails disk URL.
     * The stored scheme and host are ignored; the rest of the path is kept as stored and a query
     * string or fragment is carried over. `data:` URIs and unrecognised forms are returned
     * unchanged; a missing value gives false.
     *
     * @return string|false
     */
    public function thumbnailUrl($stored)
    {
        if ($stored === false || $stored === null || $stored === '') {
            return false;
        }

        $stored = (string) $stored;
        if (str_starts_with($stored, 'data:')) {
            return $stored;
        }

        $base = rtrim((string) config('filesystems.disks.thumbnails.url'), '/');

        if (! str_contains($stored, '/') && ! str_contains($stored, ':')) {
            return $base.'/'.$stored;
        }

        $parts = parse_url($stored);
        $remainder = $this->thumbnailRemainder($parts['path'] ?? null);
        if ($remainder === null) {
            return $stored;
        }

        $url = $base.'/'.$remainder;
        if (isset($parts['query'])) {
            $url .= '?'.$parts['query'];
        }
        if (isset($parts['fragment'])) {
            $url .= '#'.$parts['fragment'];
        }

        return $url;

    }// end thumbnailUrl()

    /**
     * What follows `/_thumbnails/` in a URL path, or null when the path has no such part.
     */
    private function thumbnailRemainder($path): ?string
    {
        if (! is_string($path)) {
            return null;
        }

        $marker = '/_thumbnails/';
        $at = strpos($path, $marker);
        if ($at === false) {
            return null;
        }

        $remainder = substr($path, $at + strlen($marker));

        return $remainder === '' ? null : $remainder;

    }// end thumbnailRemainder()

    public function updateDocThumbnail($doc)
    {

        $file = $this->indexer->getLocalFilename($doc);

        Log::info('[updateDocThumbnail] Update Thumbnail - '.$file);

        if (Storage::disk('thumbnails')->exists($file)) {
            Log::info("[updateDocThumbnail] Already exists $file");
        }

        $image = $this->generateDocThumbnail($file);

        // No parser for this file type: there is nothing to save.
        if (! $image instanceof \Imagick) {
            Log::warning('[updateDocThumbnail] No thumbnail could be generated for '.$file);

            return false;
        }

        $thumbnailName = $this->saveDocThumbnail($image, $file);

        // Only a stored bare name equal to the new one is current: a legacy absolute URL is rewritten to it.

        if ($thumbnailName === ($doc['_source']['thumbnail'] ?? null)) {
            Log::info('[updateDocThumbnail] Filename already set');

            return $this->thumbnailUrl($thumbnailName);
        }

        // The thumbnail is already on disk; failing to record it must not fail the read.
        try {
            $this->indexer->updateSingleField($doc, 'thumbnail', $thumbnailName);
            Log::info('[updateDocThumbnail] Saved');
        } catch (\Throwable $e) {
            Log::warning('[updateDocThumbnail] Could not store the thumbnail name for '.($doc['_id'] ?? $file).': '.$e->getMessage());
        }

        return $this->thumbnailUrl($thumbnailName);

    }// end updateDocThumbnail()

    /**
     * Writes the image to the thumbnails disk and returns its bare file name (the value kept in the index).
     */
    protected function saveDocThumbnail(\Imagick $image, $file)
    {
        if (Storage::disk('libris')->missing($file)) {
            Log::error("[saveDocThumbnail] No Such File $file");
            throw new \Exception("[saveDocThumbnail] $file not found");
        }

        $thumbnailFileName = md5($file).'.png';
        Storage::disk('thumbnails')->put($thumbnailFileName, $image);
        Log::debug('[saveDocThumbnail] saved '.$thumbnailFileName);

        return $thumbnailFileName;

    }// end saveDocThumbnail()

    public function generateDocThumbnail($file)
    {
        Log::debug('[generateDocThumbnail] '.$file);
        $called_by = debug_backtrace(! (DEBUG_BACKTRACE_PROVIDE_OBJECT | DEBUG_BACKTRACE_IGNORE_ARGS), 2)[1]['function'];
        Log::debug('[generateDocThumbnail] Called by '.$called_by);

        $parser = $this->getParser($file);

        if ($parser) {
            return $parser->generateDocThumbnail($file);
        }

        Log::debug('[generateDocThumbnail] No thumbnail generated');

        return false;

    }// end generateDocThumbnail()

    public function thumbnailDataURI($file)
    {
        return $this->dataURI($this->generateDocThumbnail($file));

    }// end thumbnailDataURI()

    public function dataURI($image)
    {
        return 'data:image/png;base64,'.base64_encode($image);

    }// end dataURI()

    public function getSystemThumbnail($system)
    {
        $file = '.thalium/'.strtolower($system).'.png';
        if (Storage::disk('libris')->missing($file)) {
            Log::error('[updateDocThumbnail] No Such thumbnail at '.Storage::disk('libris')->path($file));

            return $this->dataURI(genericThumbnail($system));
        } else {
            return Storage::disk('libris')->url($file);
        }

    }// end getSystemThumbnail()

    public function sweepPages($docId, $bar = false)
    {

        $deleted = 0;
        $filename = false;

        $size = 100;
        $searchAfter = false;
        $this->indexer->openPointInTime();

        while (true) {
            $pages = $this->fetchAllPages($docId, $size, $searchAfter);
            if (count($pages) == 0) {
                break;
            }

            foreach ($pages as $index => $page) {
                // var_dump($page);
                $pageId = $page['_id'];
                // if($filename != $page['_source']['path']) {
                //     $bar->setMessage("[" . $deleted . "] " . $filename);
                // }
                $filename = $page['_source']['path'];
                if ($this->fileIsMissing($filename)) {
                    $this->deletePage($pageId);
                    $bar ? $bar->setMessage(' Deleted '.$pageId) : null;
                    $deleted++;
                }

                $bar ? $bar->advance() : null;

                $searchAfter = $page['sort'];
            }
        }// end while

    }// end sweepPages()

    protected function fileIsMissing($docId)
    {
        if (array_key_exists($docId, $this->presentCache)) {
            return false;
        } elseif (array_key_exists($docId, $this->missingCache)) {
            return true;
        }

        if (Storage::disk('libris')->missing($docId)) {
            $this->missingCache[$docId] = true;

            return true;
        } else {
            $this->presentCache[$docId] = true;

            return false;
        }

    }// end fileIsMissing()

    public function getIndexer()
    {
        return $this->indexer;

    }// end getIndexer()

}// end class

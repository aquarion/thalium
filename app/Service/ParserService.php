<?php

namespace App\Service;

use App\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

abstract class ParserService
{
    protected $file;

    protected $pages;

    public $lastModified;

    public $system;

    public $tags;

    public $title;

    public $filename;

    /** The filesystem disk the file lives on. */
    protected string $disk = 'libris';

    abstract public function parsePages();

    public function generateTags()
    {
        $tags = explode('/', $this->filename);
        array_pop($tags);

        // remove the filename from the tags list
        return $tags;
    } // end generateTags()

    public function __construct($file, string $disk = 'libris')
    {
        $this->disk = $disk;

        if (Storage::disk($this->disk)->missing($file)) {
            Log::error('[AddDoc] '.$this->filename." in 'total existance failure' error");
            throw new Exceptions\LibrisNotFound;
        }

        $this->filename = $file;
        $this->lastModified = Storage::disk($this->disk)->lastModified($file);

        $this->tags = $this->generateTags();

        $system = array_shift($this->tags);
        $system = preg_replace('!\.[^.]+$!', '', $system);
        $system = self::systemFromName($system);

        $this->system = $system;

        $boom = explode('/', $this->filename);

        $title = array_pop($boom);
        $title = preg_replace('!\.[^.]+$$!', '', $title);
        $title = self::titleFromName($title);
        $this->title = $title;

        $size = Storage::disk($this->disk)->size($this->filename);
        $sizeMB = number_format($size / 1024);

        if ($size > (1024 * 1024 * 1024)) {
            Log::error("[Parser] TOO LARGE: {$this->title} is ".$sizeMB.'Mb, too large to index');
            throw new Exceptions\LibrisTooLarge;
        } else {
            Log::info("[Parser] {$this->title} is a ".$sizeMB.'Mb file');
        }
    } // end __construct()

    public function generateDocThumbnail()
    {
        Log::info("[AddDoc] {$this->filename} Generating Thumbnail");

        return genericThumbnail($this->title);
    } // end generateDocThumbnail()

    public function getPageCount()
    {
        if (isset($this->pages)) {
            return count($this->pages);
        } else {
            Log::error("[Parser] No pages parsed for {$this->filename}");

            return 0;
        }
    } // end getPageCount()

    public function getPages()
    {
        if (isset($this->pages)) {
            return $this->pages;
        } else {
            Log::error("[Parser] No pages parsed for {$this->filename}");

            return [];
        }
    } // end getPages()

    /**
     * Display title from a file name (extension already stripped): `-` and `_` become
     * spaces, except a dash with whitespace on both sides (" - "), which is punctuation
     * in "Bestiary - Hunter's Guide" and is kept. Whitespace runs collapse; ends are trimmed.
     */
    public static function titleFromName(string $name): string
    {
        // Trim first so a dash left dangling at either end is not "surrounded" and goes too.
        $name = preg_replace('~(?<!\s)-|-(?!\s)|_~', ' ', trim($name));

        return trim(preg_replace('!\s+!', ' ', $name));

    }// end titleFromName()

    /**
     * System name from a top-level folder or file name: `-` and `_` always become spaces
     * (a spaced dash is not kept, so "Foo - Bar" is "Foo Bar"); whitespace collapses and is trimmed.
     */
    public static function systemFromName(string $name): string
    {
        return trim(preg_replace('!\s+!', ' ', preg_replace('!-|_!', ' ', $name)));

    }// end systemFromName()

}// end class

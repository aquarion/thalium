<?php

namespace App\Service;

use App\Exceptions;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;

class PDFBoxService extends ParserService
{
    private $pdfboxBin = '/usr/share/java/pdfbox';

    private $tempFile = '';

    private $pdkTemp = '';

    protected $pages;

    public function __construct($file, string $disk = 'libris')
    {
        parent::__construct($file, $disk);

        set_time_limit(120);
        ini_set('memory_limit', '2G');

        // Stream the copy: a large PDF read into a string costs its whole size in PHP memory.
        $this->tempFile = tempnam(sys_get_temp_dir(), 'pdfbox-');
        $source = Storage::disk($this->disk)->readStream($this->filename);
        $target = fopen($this->tempFile, 'wb');
        $copied = is_resource($source) && is_resource($target)
            && stream_copy_to_stream($source, $target) !== false;
        is_resource($source) && fclose($source);
        is_resource($target) && fclose($target);

        // __destruct() doesn't run when the constructor throws: remove the temp file here.
        if (! $copied) {
            unlink($this->tempFile);
            $this->tempFile = '';

            throw new Exceptions\LibrisParseFailed("Could not copy {$this->filename} to a temp file");
        }

    }// end __construct()

    /**
     * Run a command without a shell, so a kill reaches the program itself. stdout and stderr are
     * read together (PDFBox can write far more to stderr than a pipe holds), and the process is
     * killed if it outruns the timeout.
     *
     * @param  list<string>  $command
     * @return array{STDOUT: string, STDERR: string, return_value: int}
     */
    private function exec(array $command): array
    {
        $timeout = (int) config('services.pdfbox.timeout');

        try {
            $result = Process::timeout($timeout)->run($command);
        } catch (ProcessTimedOutException $e) {
            Log::error("[PDFBox] {$this->filename}: {$command[0]} timed out after {$timeout}s and was killed");

            throw new Exceptions\LibrisParseFailed("{$command[0]} timed out after {$timeout}s", 0, $e);
        }

        return [
            'STDOUT' => $result->output(),
            'STDERR' => $result->errorOutput(),
            'return_value' => $result->exitCode() ?? 127,
        ];

    }// end exec()

    /**
     * @return list<string>
     */
    private function pdfboxCommand(string $command, string $file): array
    {
        return [
            config('services.pdfbox.java'),
            '-Xmx'.config('services.pdfbox.max_heap'),
            // One GC thread and the smallest footprint: this is a short batch job, not a server.
            '-XX:+UseSerialGC',
            '-cp',
            $this->pdfboxBin.'/*',
            'org.apache.pdfbox.tools.PDFBox',
            ...preg_split('/\s+/', trim($command)),
            // PDFBox 3's CLI requires -i for the input file; a bare path prints usage and exits 0 with no output
            '-i='.$file,
        ];

    }// end pdfboxCommand()

    public function run_pdfbox($command)
    {
        $cmd = $this->pdfboxCommand($command, $this->tempFile);
        Log::Info(implode(' ', $cmd));
        $PDFBoxExecute = $this->exec($cmd);

        if ($PDFBoxExecute['return_value'] > 0) {
            $error = $PDFBoxExecute['STDERR'];
            Log::Error($this->filename);
            Log::Error($error);
            if (\Str::contains($error, 'You do not have permission')) {
                Log::Info('Trying pdftk...');
                $this->pdkTemp = tempnam(sys_get_temp_dir(), 'pdftk-');

                $pdftkResult = $this->exec(['pdftk', $this->tempFile, 'input_pw', 'output', $this->pdkTemp]);
                if ($pdftkResult['return_value'] > 0) {
                    Log::error('PDFTK Error Parsing PDF '.$this->filename);
                    Log::Error($pdftkResult['STDOUT']);
                    Log::Error($pdftkResult['STDERR']);
                    throw new Exceptions\LibrisParseFailed($error);
                }

                $retryPDFBoxExec = $this->exec($this->pdfboxCommand($command, $this->pdkTemp));

                if ($retryPDFBoxExec['return_value'] > 0) {
                    Log::error('PDFBox + PDFTK Error Parsing PDF '.$this->filename);
                    Log::Error($retryPDFBoxExec['STDOUT']);
                    Log::Error($retryPDFBoxExec['STDERR']);
                    throw new Exceptions\LibrisParseFailed($error);
                }

                return $retryPDFBoxExec['STDOUT'];
            }// end if

            Log::error('PDFBox Error Parsing PDF '.$this->filename);
            Log::Error($PDFBoxExecute['STDOUT']);
            Log::Error($PDFBoxExecute['STDERR']);
            throw new Exceptions\LibrisParseFailed($error);
        }// end if

        return $PDFBoxExecute['STDOUT'];

    }// end run_pdfbox()

    public function parsePages()
    {
        $output = $this->run_pdfbox('export:text -html -console');

        $page = '';
        $pages = [];
        $started = false;

        $separator = "\r\n";
        $line = strtok($output, $separator);

        // Each <div> is one PDF page. Blank pages (covers, full-page images)
        // must still occupy a slot, otherwise every later page number is too low.
        while ($line !== false) {
            if (substr($line, 0, 4) == '<div') {
                if ($started) {
                    $pages[] = trim(strip_tags($page));
                }

                $started = true;
                $page = '';
            }

            $page .= $line.' ';
            $line = strtok($separator);
        }

        // Flush the final page
        if ($started) {
            $pages[] = trim(strip_tags($page));
        }

        $this->pages = $pages;

        // LibrisService::indexDocument() treats a falsy result as "no searchable content"
        return count(array_filter($this->pages, fn ($p) => $p !== '')) > 0;

    }// end parsePages()

    public function generateDocThumbnail()
    {
        Log::info("[generateDocThumbnail] {$this->filename} Generating PDF Thumbnail from PDFBox");

        $image = new \Imagick($this->tempFile.'[0]');
        Log::Info('[Imagick] Hello '.$this->tempFile);
        $image->setFormat('png');
        Log::Info('[Imagick] Format: '.$image->getFormat());

        $w = $image->getImageWidth();
        $h = $image->getImageHeight();
        $image->trimImage(1);

        if (($w / $h) > 1.1) {
            $image->cropImage(($w / 2), $h, ($w / 2), 0);
        }

        // If 0 is provided as a width or height parameter,
        // aspect ratio is maintained
        $image->thumbnailImage(200, 300, true);

        Log::info('[generateDocThumbnail] Success');

        return $image;

    }// end generateDocThumbnail()

    public function delTree($dir)
    {
        $files = array_diff(scandir($dir), ['.', '..']);
        foreach ($files as $file) {
            if (is_dir("$dir/$file")) {
                $this->delTree("$dir/$file");
            } else {
                unlink("$dir/$file");
            }
        }

        return rmdir($dir);

    }// end delTree()

    public function __destruct()
    {
        if ($this->tempFile) {
            unlink($this->tempFile);
        }

        // The decrypted copy pdftk writes for a permission-locked PDF.
        if ($this->pdkTemp && file_exists($this->pdkTemp)) {
            unlink($this->pdkTemp);
        }

        if (file_exists($this->tempFile.'.dir')) {
            $this->delTree($this->tempFile.'.dir');
        }

    }// end __destruct()

}// end class

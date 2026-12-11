<?php

namespace Tests\Feature;

use App\Exceptions\LibrisParseFailed;
use App\Interfaces\IndexerInterface;
use App\Libris\LibrisService;
use App\Service\PDFBoxService;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

/**
 * How PDFBox is run as an external Java process: bounded in time and memory, and read without
 * deadlocking on a chatty stderr.
 */
class PDFBoxProcessTest extends TestCase
{
    /** @var list<string> */
    private array $scripts = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('libris');
        Storage::fake('thumbnails');
        Storage::disk('libris')->put('Sys/book.pdf', '%PDF-1.4 the whole book');
    }

    protected function tearDown(): void
    {
        array_map('unlink', $this->scripts);
        parent::tearDown();
    }

    /**
     * Stand in for java: a shell script that ignores its arguments and runs $body.
     */
    private function fakeJava(string $body): void
    {
        $script = tempnam(sys_get_temp_dir(), 'fake-java-');
        file_put_contents($script, "#!/bin/sh\n$body\n");
        chmod($script, 0755);
        $this->scripts[] = $script;
        config(['services.pdfbox.java' => $script]);
    }

    public function test_java_runs_with_a_heap_cap_and_a_timeout_and_no_shell(): void
    {
        config(['services.pdfbox.max_heap' => '768m', 'services.pdfbox.timeout' => 321]);
        Process::fake(['*' => Process::result('<div>text')]);

        (new PDFBoxService('Sys/book.pdf'))->run_pdfbox('export:text -html -console');

        Process::assertRan(function (PendingProcess $process) {
            $this->assertIsArray($process->command, 'an array command runs java directly, so a kill reaches it');
            $this->assertContains('-Xmx768m', $process->command);
            $this->assertContains('-XX:+UseSerialGC', $process->command);
            $this->assertSame(['export:text', '-html', '-console'], array_slice($process->command, -4, 3));
            $this->assertStringStartsWith('-i=', end($process->command));
            $this->assertSame(321, $process->timeout);

            return true;
        });
    }

    /**
     * PDFBox logs a warning for every broken font or stream. Reading stdout to the end before
     * stderr deadlocked once stderr filled its pipe (64 KiB): java blocked writing, PHP waited.
     */
    public function test_a_lot_of_stderr_does_not_deadlock(): void
    {
        config(['services.pdfbox.timeout' => 20]);
        $this->fakeJava('head -c 1048576 /dev/zero | tr "\\0" "w" >&2; echo "<div>page one"');

        $output = (new PDFBoxService('Sys/book.pdf'))->run_pdfbox('export:text -html -console');

        $this->assertSame("<div>page one\n", $output);
    }

    public function test_a_hung_java_is_killed_and_the_parse_fails(): void
    {
        config(['services.pdfbox.timeout' => 1]);
        $marker = tempnam(sys_get_temp_dir(), 'still-running-');
        unlink($marker);
        $this->fakeJava("sleep 3; touch $marker");
        $start = microtime(true);

        try {
            (new PDFBoxService('Sys/book.pdf'))->run_pdfbox('export:text -html -console');
            $this->fail('a timed-out parse should throw');
        } catch (LibrisParseFailed $e) {
            $this->assertStringContainsString('timed out', $e->getMessage());
        }

        $this->assertLessThan(3, microtime(true) - $start);
        sleep(3);
        $this->assertFileDoesNotExist($marker, 'the process should have been killed, not left running');
    }

    public function test_a_failing_java_fails_the_parse_with_its_stderr(): void
    {
        $this->fakeJava('echo "broken xref" >&2; exit 4');

        $this->expectException(LibrisParseFailed::class);
        $this->expectExceptionMessage('broken xref');

        (new PDFBoxService('Sys/book.pdf'))->run_pdfbox('export:text -html -console');
    }

    public function test_the_pdf_is_copied_to_a_temp_file_for_java(): void
    {
        $parser = new PDFBoxService('Sys/book.pdf');

        $tempFile = (new \ReflectionProperty($parser, 'tempFile'))->getValue($parser);

        $this->assertSame('%PDF-1.4 the whole book', file_get_contents($tempFile));
    }

    /**
     * A disk that can't open the file fails the parse plainly, and leaves no temp file behind.
     */
    public function test_an_unreadable_pdf_fails_the_parse_and_leaves_no_temp_file(): void
    {
        $disk = Mockery::mock(Storage::disk('libris'))->makePartial();
        $disk->shouldReceive('readStream')->with('Sys/book.pdf')->andReturn(null);
        Storage::set('libris', $disk);
        $before = glob(sys_get_temp_dir().'/pdfbox-*');

        try {
            new PDFBoxService('Sys/book.pdf');
            $this->fail('an unreadable PDF should fail the parse');
        } catch (LibrisParseFailed $e) {
            $this->assertStringContainsString('Sys/book.pdf', $e->getMessage());
        }

        $this->assertSame($before, glob(sys_get_temp_dir().'/pdfbox-*'));
    }

    /**
     * The thumbnail comes from the parser already built for the scan, not a second one that
     * copies the whole PDF again.
     */
    public function test_indexing_takes_the_thumbnail_from_the_scans_parser(): void
    {
        $parser = Mockery::mock(PDFBoxService::class)->makePartial();
        $parser->filename = 'Sys/book.pdf';
        $parser->tags = [];
        $parser->shouldReceive('parsePages')->once()->andReturn(false);
        $parser->shouldReceive('generateDocThumbnail')->once()->andReturn(genericThumbnail('Book'));
        $indexer = Mockery::mock(IndexerInterface::class);
        $indexer->shouldReceive('indexDocument')->once();
        $service = Mockery::mock(LibrisService::class)->makePartial();
        $service->shouldNotReceive('getParser');
        (new \ReflectionProperty(LibrisService::class, 'indexer'))->setValue($service, $indexer);

        $this->assertSame(0, $service->indexDocument($parser));
    }
}

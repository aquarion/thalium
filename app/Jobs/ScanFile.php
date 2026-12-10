<?php

namespace App\Jobs;

use App\Libris\LibrisInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;

class ScanFile implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    protected $system;

    protected $tags;

    protected $filename;

    /** `library` or `maps`: which disk the filename is relative to. */
    protected string $source = 'library';

    protected $libris;

    /**
     * Seconds before the unique lock lapses if the job never finishes. The lock stops the daily
     * libris:update and hourly libris:update_media queueing a file that is still waiting, so it
     * has to outlast a backlog. A release from the funnel keeps it; success or failure frees it.
     *
     * @var int
     */
    public $uniqueFor = 86400;

    /**
     * Attempts, each funnel bounce counting as one. Counted in attempts rather than a retryUntil()
     * deadline, which is fixed at dispatch: jobs waiting in a backlog expired before they ran.
     *
     * @var int
     */
    public $tries = 10;

    /**
     * An exception that escapes handle() fails the job at once: only funnel bounces retry.
     *
     * @var int
     */
    public $maxExceptions = 1;

    /**
     * A scan that hit Horizon's timeout would hit it again: fail rather than rerun it.
     *
     * @var bool
     */
    public $failOnTimeout = true;

    /**
     * Create a new job instance.
     *
     * @return void
     */
    public function __construct($filename, string $source = 'library')
    {
        $this->filename = $filename;
        $this->source = $source;

    }// end __construct()

    /**
     * Job as string
     */
    public function __toString(): string
    {
        return sprintf('ScanFile <%s>', $this->filename);

    }// end __toString()

    /**
     * Execute the job.
     */
    public function handle(LibrisInterface $libris): void
    {
        $this->libris = $libris;

        Log::info('[Scanfile] Hello '.$this->filename);

        // A queue worker outlives its jobs, and PHP's time limit outlives the code that set it:
        // PDFBoxService (so ParsePdfMapService too) arms 120s of execution time and
        // ElasticSearch::indexPages() 30s. Left armed, the limit fires in whatever the worker
        // runs next, such as its idle sleep. So clear it after every scan, and before the first
        // in case other code in this worker left one. Horizon's job timeout supervises the job.
        // (PDFBoxService's 2G memory_limit leaks the same way and is not reset here.)
        set_time_limit(0);

        try {
            Redis::funnel('ScanFile')->limit(5)->then(
                function () {
                    try {
                        $this->libris->scanFile($this->filename, $this->source);
                    } catch (\Throwable $e) {
                        Log::info('[Scanfile] Caught '.$e::class);
                        $this->fail($e);

                        return;
                    }
                },
                function () {
                    $release = (60 + rand(0, 20));
                    // Could not obtain lock...
                    Log::debug('[Scanfile] '.$this->filename.' bounced '.$release);

                    return $this->release($release);
                }
            );
        } finally {
            set_time_limit(0);
        }

        // Log::debug("[ScanFile] Bye ".$this->filename);

    }// end handle()

    public function uniqueId()
    {
        return md5($this->source === 'library' ? $this->filename : $this->source.':'.$this->filename);

    }// end uniqueId()

}// end class

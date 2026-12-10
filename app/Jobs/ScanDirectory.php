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
use Illuminate\Support\Facades\Storage;

class ScanDirectory implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    protected $filename;

    /**
     * Seconds before the unique lock lapses if the job never finishes: the daily libris:update
     * queues every directory, so a copy still waiting from the day before isn't queued again.
     *
     * @var int
     */
    public $uniqueFor = 86400;

    /**
     * Create a new job instance.
     *
     * @return void
     */
    public function __construct($filename)
    {
        $this->filename = $filename;

    }// end __construct()

    /**
     * Job as string
     */
    public function __toString(): string
    {
        return sprintf('ScanDir <%s>', $this->filename);

    }// end __toString()

    /**
     * Execute the job.
     */
    public function handle(LibrisInterface $libris): void
    {
        $filename = $this->filename;
        Log::debug("[ScanDir] $filename");

        $files = Storage::disk('libris')->files($filename);
        $subdirs = Storage::disk('libris')->directories($filename);

        foreach ($files as $file) {
            Log::debug("[ScanDir] New File Scan Job: $file");
            $libris->dispatchIndexFile($file);
        }

        foreach ($subdirs as $directory) {
            Log::debug("[ScanDir] New Dir Scan Job: $directory");
            $libris->dispatchIndexDir($directory);
        }

    }// end handle()

    public function uniqueId(): string
    {
        return md5($this->filename);

    }// end uniqueId()

}// end class

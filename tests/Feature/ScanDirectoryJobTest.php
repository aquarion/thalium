<?php

namespace Tests\Feature;

use App\Jobs\ScanDirectory;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ScanDirectoryJobTest extends TestCase
{
    /**
     * The daily libris:update queues every directory; copies still waiting from the day before
     * shouldn't be queued again.
     */
    public function test_a_directory_already_queued_is_not_queued_again(): void
    {
        Queue::fake();

        ScanDirectory::dispatch('Sys/Core');
        ScanDirectory::dispatch('Sys/Core');
        ScanDirectory::dispatch('Sys/Extras');

        Queue::assertPushed(ScanDirectory::class, 2);
    }
}

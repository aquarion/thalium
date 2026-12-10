<?php

namespace Tests\Feature;

use App\Jobs\ScanFile;
use App\Libris\LibrisInterface;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

class ScanFileJobTest extends TestCase
{
    protected function tearDown(): void
    {
        // The limit is process-wide: don't leak a test's value into the next test.
        set_time_limit(0);
        parent::tearDown();
    }

    /**
     * Stand in for the Redis funnel: either run the job (a slot was free) or its bounce callback.
     */
    private function funnel(bool $acquired): void
    {
        $funnel = Mockery::mock();
        $funnel->shouldReceive('limit')->andReturnSelf();
        $funnel->shouldReceive('then')->andReturnUsing(
            fn (callable $acquiredCallback, callable $bounced) => $acquired ? $acquiredCallback() : $bounced()
        );
        Redis::shouldReceive('funnel')->with('ScanFile')->andReturn($funnel);
    }

    /**
     * A library whose scan arms a time limit (what constructing a PDFBoxService does) and then
     * either succeeds or throws $thenThrows.
     */
    private function libraryThatArmsALimit(?\Throwable $thenThrows = null): MockInterface
    {
        $libris = Mockery::mock(LibrisInterface::class);
        $libris->shouldReceive('scanFile')->once()->andReturnUsing(function () use ($thenThrows) {
            set_time_limit(120);

            if ($thenThrows) {
                throw $thenThrows;
            }

            return 0;
        });

        return $libris;
    }

    /**
     * A queue worker outlives its jobs, so a limit armed by a scan would otherwise fire later,
     * in the worker's own loop.
     */
    public function test_a_time_limit_set_during_a_job_does_not_outlive_it(): void
    {
        $this->funnel(true);

        (new ScanFile('S/a.png'))->handle($this->libraryThatArmsALimit());

        $this->assertSame('0', ini_get('max_execution_time'));
    }

    public function test_a_time_limit_left_by_earlier_work_is_cleared_before_scanning(): void
    {
        $this->funnel(true);
        $seen = null;
        $libris = Mockery::mock(LibrisInterface::class);
        $libris->shouldReceive('scanFile')->once()->andReturnUsing(function () use (&$seen) {
            $seen = ini_get('max_execution_time');

            return 0;
        });
        set_time_limit(120); // left by an earlier job in the same worker

        (new ScanFile('S/a.png'))->handle($libris);

        $this->assertSame('0', $seen);
    }

    public function test_the_time_limit_is_cleared_when_the_scan_fails_and_the_job_is_failed(): void
    {
        $this->funnel(true);
        $exception = new \RuntimeException('parse failed');
        $queueJob = Mockery::mock(Job::class);
        $queueJob->shouldReceive('fail')->once()->with($exception);
        $job = new ScanFile('S/a.pdf');
        $job->setJob($queueJob);

        $job->handle($this->libraryThatArmsALimit($exception));

        $this->assertSame('0', ini_get('max_execution_time'));
    }

    /**
     * Errors (a TypeError from a parser, say) fail the job through its own handling too, and the
     * `finally` still clears the limit.
     */
    public function test_an_error_fails_the_job_and_clears_the_time_limit(): void
    {
        $this->funnel(true);
        $error = new \TypeError('boom');
        $queueJob = Mockery::mock(Job::class);
        $queueJob->shouldReceive('fail')->once()->with($error);
        $job = new ScanFile('S/a.png');
        $job->setJob($queueJob);

        $job->handle($this->libraryThatArmsALimit($error));

        $this->assertSame('0', ini_get('max_execution_time'));
    }

    public function test_a_bounced_job_is_released_and_clears_the_time_limit(): void
    {
        $this->funnel(false);
        $libris = Mockery::mock(LibrisInterface::class);
        $libris->shouldNotReceive('scanFile');
        $queueJob = Mockery::mock(Job::class);
        $queueJob->shouldReceive('release')->once()->with(Mockery::on(fn ($delay) => $delay >= 60 && $delay <= 80));
        $job = new ScanFile('S/a.png');
        $job->setJob($queueJob);
        set_time_limit(120);

        $job->handle($libris);

        $this->assertSame('0', ini_get('max_execution_time'));
    }

    public function test_a_file_already_queued_is_not_queued_again(): void
    {
        Queue::fake();

        ScanFile::dispatch('S/a.pdf');
        ScanFile::dispatch('S/a.pdf');
        ScanFile::dispatch('S/a.pdf', 'maps');

        Queue::assertPushed(ScanFile::class, 2);
    }

    /**
     * The lock has to outlast a backlog, or the hourly update_media queues the file again.
     */
    public function test_the_unique_lock_outlasts_a_day_of_backlog(): void
    {
        $this->assertInstanceOf(ShouldBeUnique::class, new ScanFile('S/a.pdf'));
        $this->assertGreaterThanOrEqual(86400, (new ScanFile('S/a.pdf'))->uniqueFor);
    }

    /**
     * retryUntil() is fixed at dispatch, so a job waiting in a backlog expired before it ever ran.
     * Retries are counted in attempts instead: enough for funnel bounces, while an exception or a
     * worker timeout fails the job at once instead of rerunning a scan that can take 30 minutes.
     */
    public function test_retries_are_counted_in_attempts_not_from_dispatch_time(): void
    {
        $job = new ScanFile('S/a.pdf');

        $this->assertFalse(method_exists($job, 'retryUntil'));
        $this->assertGreaterThanOrEqual(5, $job->tries);
        $this->assertSame(1, $job->maxExceptions);
        $this->assertTrue($job->failOnTimeout);
    }
}

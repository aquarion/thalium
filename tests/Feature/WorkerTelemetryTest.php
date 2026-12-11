<?php

namespace Tests\Feature;

use App\Support\WorkerTelemetry;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobTimedOut;
use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Queue\WorkerStopReason;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Mockery;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\Context\ScopeInterface;
use OpenTelemetry\SDK\Trace\ImmutableSpan;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use Tests\TestCase;

class WorkerTelemetryTest extends TestCase
{
    private InMemoryExporter $exporter;

    private ?SpanInterface $span = null;

    private ?ScopeInterface $scope = null;

    /** @var list<MessageLogged> */
    private array $logged = [];

    private string|false $memoryLimit;

    protected function setUp(): void
    {
        parent::setUp();

        $this->memoryLimit = ini_get('memory_limit');
        $this->exporter = new InMemoryExporter;
        Event::listen(MessageLogged::class, fn (MessageLogged $log) => $this->logged[] = $log);
    }

    protected function tearDown(): void
    {
        $this->scope?->detach();
        ini_set('memory_limit', (string) $this->memoryLimit);
        parent::tearDown();
    }

    /**
     * Start a span standing in for the queue instrumentation's "process" span, and make it current.
     */
    private function startJobSpan(): void
    {
        $tracer = (new TracerProvider(new SimpleSpanProcessor($this->exporter)))->getTracer('test');
        $this->span = $tracer->spanBuilder('process queues:default')->startSpan();
        $this->scope = $this->span->activate();
    }

    private function job(): Job
    {
        $job = Mockery::mock(Job::class);
        $job->shouldReceive('resolveName')->andReturn('App\Jobs\ScanFile');
        $job->shouldReceive('getJobId')->andReturn('job-1');

        return $job;
    }

    /** @return list<ImmutableSpan> */
    private function exportedSpans(): array
    {
        return array_values($this->exporter->getSpans());
    }

    /** @return list<MessageLogged> */
    private function logsAt(string $level): array
    {
        return array_values(array_filter($this->logged, fn (MessageLogged $log) => $log->level === $level));
    }

    public function test_job_logs_carry_the_job_name_until_it_finishes(): void
    {
        $telemetry = app(WorkerTelemetry::class);
        $job = $this->job();

        $telemetry->jobStarting(new JobProcessing('redis', $job));
        Log::info('inside');
        $telemetry->jobFinished(new JobProcessed('redis', $job));
        Log::info('outside');

        $this->assertSame(['job.name' => 'App\Jobs\ScanFile', 'job.id' => 'job-1'], $this->logged[0]->context);
        $this->assertSame([], $this->logged[1]->context);
    }

    public function test_finished_job_span_records_peak_memory(): void
    {
        $this->startJobSpan();
        $telemetry = app(WorkerTelemetry::class);

        $telemetry->jobStarting(new JobProcessing('redis', $this->job()));
        $telemetry->jobFinished(new JobProcessed('redis', $this->job()));
        $this->span->end();

        $peak = $this->exportedSpans()[0]->getAttributes()->get('process.memory.peak');
        $this->assertIsInt($peak);
        $this->assertGreaterThan(0, $peak);
    }

    public function test_warns_when_a_job_comes_close_to_the_memory_limit(): void
    {
        $telemetry = app(WorkerTelemetry::class);
        $telemetry->jobStarting(new JobProcessing('redis', $this->job()));

        // Just above what's in use, so the job's peak is well past 80% of it.
        ini_set('memory_limit', (string) (int) (memory_get_usage(true) * 1.1 + 4 * 1024 * 1024));

        $telemetry->jobFinished(new JobProcessed('redis', $this->job()));

        $warnings = $this->logsAt('warning');
        $this->assertCount(1, $warnings);
        $this->assertStringContainsString('App\Jobs\ScanFile peaked at', $warnings[0]->message);
    }

    public function test_does_not_warn_for_a_job_well_under_the_limit(): void
    {
        ini_set('memory_limit', '-1');
        $telemetry = app(WorkerTelemetry::class);

        $telemetry->jobStarting(new JobProcessing('redis', $this->job()));
        $telemetry->jobFinished(new JobProcessed('redis', $this->job()));

        $this->assertSame([], $this->logsAt('warning'));
    }

    public function test_timed_out_job_ends_its_span_as_an_error(): void
    {
        $this->startJobSpan();
        $telemetry = app(WorkerTelemetry::class);
        $job = $this->job();

        $telemetry->jobStarting(new JobProcessing('redis', $job));
        // The worker marks the job failed before it reports the timeout.
        $telemetry->jobFinished(new JobFailed('redis', $job, new TimeoutExceededException('timed out')));
        $telemetry->jobTimedOut(new JobTimedOut('redis', $job, 1800));

        $spans = $this->exportedSpans();
        $this->assertCount(1, $spans);
        $this->assertSame(StatusCode::STATUS_ERROR, $spans[0]->getStatus()->getCode());
        $this->assertSame('[Worker] App\Jobs\ScanFile timed out after 1800s', $spans[0]->getStatus()->getDescription());
        $this->assertCount(1, $this->logsAt('error'));
    }

    public function test_failed_job_does_not_end_the_span_itself(): void
    {
        $this->startJobSpan();
        $telemetry = app(WorkerTelemetry::class);
        $job = $this->job();

        $telemetry->jobStarting(new JobProcessing('redis', $job));
        $telemetry->jobFinished(new JobFailed('redis', $job, new \RuntimeException('nope')));

        // The queue instrumentation ends it, as for any job.
        $this->assertSame([], $this->exportedSpans());
    }

    public function test_shutdown_without_a_fatal_error_leaves_the_span_alone(): void
    {
        $this->startJobSpan();
        $telemetry = app(WorkerTelemetry::class);

        $telemetry->jobStarting(new JobProcessing('redis', $this->job()));
        error_clear_last();
        $telemetry->shutdown();

        $this->assertSame([], $this->exportedSpans());
    }

    public function test_worker_stopping_for_its_memory_limit_is_logged(): void
    {
        $options = new WorkerOptions(memory: 128);

        app(WorkerTelemetry::class)->workerStopping(
            new WorkerStopping(12, $options, WorkerStopReason::MaxMemoryExceeded, 40, null, 130)
        );

        $warnings = $this->logsAt('warning');
        $this->assertCount(1, $warnings);
        $this->assertSame('[Worker] Stopping: using 130MB, over its 128MB limit. It will be restarted.', $warnings[0]->message);
        $this->assertSame(['worker.jobs_processed' => 40], $warnings[0]->context);
    }

    public function test_worker_stopping_normally_logs_nothing(): void
    {
        app(WorkerTelemetry::class)->workerStopping(
            new WorkerStopping(0, new WorkerOptions, WorkerStopReason::Interrupted, 3, null, 40)
        );

        $this->assertSame([], $this->logged);
    }

    public function test_subscriber_is_registered(): void
    {
        foreach ([JobProcessing::class, JobProcessed::class, JobFailed::class, JobTimedOut::class, WorkerStopping::class] as $event) {
            $this->assertTrue(Event::hasListeners($event), "No listener for {$event}");
        }
    }
}

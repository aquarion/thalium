<?php

namespace App\Support;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobTimedOut;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Queue\WorkerStopReason;
use Illuminate\Support\Facades\Log;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\StatusCode;

/**
 * Reports how queue jobs and workers end, so that memory trouble shows up in
 * OpenTelemetry instead of vanishing with the process.
 *
 * - Each job's span gets its peak memory, and a warning is logged when a job
 *   comes close to PHP's memory_limit.
 * - Logs written while a job runs carry the job's name and id, until the worker
 *   moves on. That includes the worker's report of the job's exception, written
 *   after the attempt ends, and Laravel's report of a fatal "Allowed memory
 *   size exhausted".
 * - A job that dies of a fatal error or a timeout has its span ended as an
 *   error. Otherwise the span is never ended, and never exported.
 * - A worker stopping for its memory limit, or killed for a timeout, is logged.
 *   A kill is a SIGKILL, which skips the OpenTelemetry SDK's shutdown flush,
 *   so the telemetry is flushed first.
 */
class WorkerTelemetry
{
    /** Warn when a job's peak memory reaches this share of memory_limit. */
    public const WARN_RATIO = 0.8;

    private const LOG_CONTEXT = ['job.name', 'job.id'];

    private ?SpanInterface $jobSpan = null;

    private ?string $jobName = null;

    private bool $shutdownRegistered = false;

    public function subscribe(Dispatcher $events): void
    {
        $events->listen(JobProcessing::class, $this->jobStarting(...));
        // Fired once at the end of every attempt: success, failure, or release for a retry.
        $events->listen(JobAttempted::class, $this->jobFinished(...));
        $events->listen(JobTimedOut::class, $this->jobTimedOut(...));
        // Top of the worker's loop: the last job's exception, if any, has been reported.
        $events->listen(Looping::class, $this->clearLogContext(...));
        $events->listen(WorkerStopping::class, $this->workerStopping(...));
    }

    public function jobStarting(JobProcessing $event): void
    {
        if (! $this->shutdownRegistered) {
            // Registered after Laravel's own handler, so Laravel has already freed its reserved
            // memory and logged the error. The OpenTelemetry SDK flushes after both.
            register_shutdown_function($this->shutdown(...));
            $this->shutdownRegistered = true;
        }

        memory_reset_peak_usage();

        // The queue instrumentation's "process" span is current while the job runs.
        $this->jobSpan = Span::getCurrent();
        $this->jobName = $event->job->resolveName();

        Log::withContext([
            'job.name' => $this->jobName,
            'job.id' => (string) $event->job->getJobId(),
        ]);
    }

    public function jobFinished(JobAttempted $event): void
    {
        if ($this->jobName === null) {
            return; // Already ended, by a timeout.
        }

        $peak = memory_get_peak_usage(true);
        $limit = self::memoryLimit();

        $this->jobSpan?->setAttribute('process.memory.peak', $peak);

        if ($limit !== null && $peak >= $limit * self::WARN_RATIO) {
            Log::warning(sprintf(
                '[Worker] %s peaked at %s of the %s memory limit',
                $this->jobName,
                self::megabytes($peak),
                self::megabytes($limit),
            ), ['process.memory.peak' => $peak, 'process.memory.limit' => $limit]);
        }

        $this->forgetJob();
    }

    public function jobTimedOut(JobTimedOut $event): void
    {
        $message = sprintf('[Worker] %s timed out after %ds', $event->job->resolveName(), $event->timeout);

        Log::error($message, ['process.memory.peak' => memory_get_peak_usage(true)]);

        $this->failJobSpan($message);
    }

    public function workerStopping(WorkerStopping $event): void
    {
        $this->clearLogContext();

        if ($event->reason === WorkerStopReason::MaxMemoryExceeded) {
            Log::warning(sprintf(
                '[Worker] Stopping: using %dMB, over its %sMB limit. It will be restarted.',
                $event->memoryUsage,
                $event->workerOptions?->memory ?? '?',
            ), ['worker.jobs_processed' => $event->jobsProcessed]);
        }

        if ($event->reason === WorkerStopReason::TimedOut) {
            // Worker::kill() sends SIGKILL next, so nothing would be exported otherwise.
            self::flush();
        }
    }

    /**
     * End the running job's span if the process is dying of a fatal error.
     */
    public function shutdown(): void
    {
        $error = error_get_last();

        if ($this->jobSpan === null || $error === null || ! in_array($error['type'], [E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_PARSE], true)) {
            return;
        }

        $this->failJobSpan($error['message']);
    }

    private function failJobSpan(string $message): void
    {
        if ($this->jobSpan === null) {
            return;
        }

        $this->jobSpan
            ->setAttribute('process.memory.peak', memory_get_peak_usage(true))
            ->setStatus(StatusCode::STATUS_ERROR, $message)
            ->end();

        $this->forgetJob();
    }

    private function forgetJob(): void
    {
        $this->jobSpan = null;
        $this->jobName = null;
    }

    public function clearLogContext(): void
    {
        Log::withoutContext(self::LOG_CONTEXT);
    }

    private static function flush(): void
    {
        foreach ([Globals::tracerProvider(), Globals::loggerProvider()] as $provider) {
            if (method_exists($provider, 'forceFlush')) {
                $provider->forceFlush();
            }
        }
    }

    /**
     * PHP's memory_limit in bytes, or null when unlimited.
     */
    public static function memoryLimit(): ?int
    {
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));

        return $limit > 0 ? $limit : null;
    }

    private static function megabytes(int $bytes): string
    {
        return round($bytes / 1024 / 1024).'MB';
    }
}

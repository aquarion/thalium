<?php

namespace App\Console\Commands;

use Illuminate\Bus\UniqueLock;
use Illuminate\Console\Command;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Queue\RedisQueue;
use Illuminate\Support\Facades\Queue;

/**
 * Empty a Redis queue and free the unique locks its jobs hold.
 *
 * `horizon:clear` deletes the jobs but leaves the locks of ShouldBeUnique jobs (ScanFile,
 * ScanDirectory) in the cache, because a lock is only freed when its job finishes or fails. Until
 * the lock lapses (24h), libris:update and libris:update_media skip those files without a word.
 */
class LibrisClearQueue extends Command
{
    protected $signature = 'libris:clear_queue
        {--queue= : The queue to clear (default: the redis connection\'s default queue)}
        {--force : Clear without asking}';

    protected $description = 'Delete every job waiting on a queue and free the unique locks they hold';

    public function handle(Cache $cache): int
    {
        $queue = Queue::connection('redis');

        if (! $queue instanceof RedisQueue) {
            $this->error('The redis queue connection is not a Redis queue');

            return self::FAILURE;
        }

        $name = $this->option('queue') ?: null;
        $key = $queue->getQueue($name);

        if (! $this->option('force') && ! $this->confirm("Delete every job on $key?")) {
            return self::FAILURE;
        }

        $released = 0;
        $lock = new UniqueLock($cache);

        foreach ($this->payloads($queue, $key) as $payload) {
            $job = $this->command($payload);

            if ($job instanceof ShouldBeUnique) {
                $lock->release($job);
                $released++;
            }
        }

        $cleared = $queue->clear($name);

        $this->line("Cleared $cleared jobs from $key and freed $released unique locks");

        return self::SUCCESS;

    }// end handle()

    /**
     * Raw payloads of the jobs waiting, delayed (released by the funnel) and reserved.
     *
     * @return iterable<string>
     */
    private function payloads(RedisQueue $queue, string $key): iterable
    {
        $redis = $queue->getConnection();

        yield from $redis->lrange($key, 0, -1);
        yield from $redis->zrange($key.':delayed', 0, -1);
        yield from $redis->zrange($key.':reserved', 0, -1);

    }// end payloads()

    /**
     * The job object a payload carries, or null if it can't be read.
     */
    private function command(string $payload): ?object
    {
        $command = json_decode($payload, true)['data']['command'] ?? null;

        if (! is_string($command)) {
            return null;
        }

        try {
            $job = unserialize($command);
        } catch (\Throwable) {
            return null;
        }

        return is_object($job) ? $job : null;

    }// end command()

}// end class

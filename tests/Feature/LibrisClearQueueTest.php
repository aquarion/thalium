<?php

namespace Tests\Feature;

use App\Jobs\ScanDirectory;
use App\Jobs\ScanFile;
use Illuminate\Bus\UniqueLock;
use Illuminate\Queue\RedisQueue;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;

class LibrisClearQueueTest extends TestCase
{
    /**
     * A queued job as the Redis queue stores it, its unique lock taken as dispatch takes it.
     */
    private function queued(object $job): string
    {
        (new UniqueLock(Cache::store()))->acquire($job);

        return json_encode(['data' => ['command' => serialize($job)]]);
    }

    /**
     * Whether the job's unique lock is held (if it isn't, this takes it).
     */
    private function locked(object $job): bool
    {
        return ! Cache::lock(UniqueLock::getKey($job), 10)->get();
    }

    /**
     * @param  array{waiting?: list<string>, delayed?: list<string>, reserved?: list<string>}  $jobs
     */
    private function redisQueue(array $jobs, bool $expectClear = true): void
    {
        $redis = Mockery::mock(Connection::class);
        $redis->shouldReceive('lrange')->with('queues:default', 0, -1)->andReturn($jobs['waiting'] ?? []);
        $redis->shouldReceive('zrange')->with('queues:default:delayed', 0, -1)->andReturn($jobs['delayed'] ?? []);
        $redis->shouldReceive('zrange')->with('queues:default:reserved', 0, -1)->andReturn($jobs['reserved'] ?? []);

        $queue = Mockery::mock(RedisQueue::class);
        $queue->shouldReceive('getQueue')->with(null)->andReturn('queues:default');
        $queue->shouldReceive('getConnection')->andReturn($redis);
        $queue->shouldReceive('clear')->with(null)->times($expectClear ? 1 : 0)->andReturn(count($jobs, COUNT_RECURSIVE) - count($jobs));

        Queue::shouldReceive('connection')->with('redis')->andReturn($queue);
    }

    public function test_clearing_the_queue_frees_the_unique_locks_of_its_jobs(): void
    {
        $file = new ScanFile('S/a.pdf');
        $map = new ScanFile('S/a.pdf', 'maps');
        $directory = new ScanDirectory('S/Core');
        $notQueued = new ScanFile('S/elsewhere.pdf');
        $this->redisQueue([
            'waiting' => [$this->queued($file), $this->queued($directory)],
            'delayed' => [$this->queued($map)],
            'reserved' => ['not a payload'],
        ]);
        (new UniqueLock(Cache::store()))->acquire($notQueued);

        $this->artisan('libris:clear_queue', ['--force' => true])
            ->expectsOutput('Cleared 4 jobs from queues:default and freed 3 unique locks')
            ->assertSuccessful();

        $this->assertFalse($this->locked($file));
        $this->assertFalse($this->locked($map));
        $this->assertFalse($this->locked($directory));
        $this->assertTrue($this->locked($notQueued), 'a lock whose job is not on the queue is left alone');
    }

    public function test_a_freed_file_can_be_queued_again(): void
    {
        $this->redisQueue(['waiting' => [$this->queued(new ScanFile('S/a.pdf'))]]);

        $this->artisan('libris:clear_queue', ['--force' => true])->assertSuccessful();

        $this->assertTrue((new UniqueLock(Cache::store()))->acquire(new ScanFile('S/a.pdf')));
    }

    public function test_nothing_is_cleared_without_confirmation(): void
    {
        $this->redisQueue(['waiting' => [$this->queued(new ScanFile('S/a.pdf'))]], expectClear: false);

        $this->artisan('libris:clear_queue')
            ->expectsConfirmation('Delete every job on queues:default?', 'no')
            ->assertFailed();
    }
}

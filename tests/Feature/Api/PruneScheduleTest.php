<?php

namespace Tests\Feature\Api;

use Illuminate\Console\Scheduling\Schedule;
use Tests\TestCase;

class PruneScheduleTest extends TestCase
{
    public function test_expired_tokens_are_pruned_daily(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($e) => str_contains($e->command, 'sanctum:prune-expired'));

        $this->assertNotNull($event, 'sanctum:prune-expired is not scheduled');
        $this->assertStringContainsString('--hours=24', $event->command);
        $this->assertSame('0 0 * * *', $event->expression);

    }// end test_expired_tokens_are_pruned_daily()

}// end class

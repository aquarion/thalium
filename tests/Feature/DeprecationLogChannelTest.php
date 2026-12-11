<?php

namespace Tests\Feature;

use Illuminate\Log\Events\MessageLogged;
use Illuminate\Log\LogManager;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class DeprecationLogChannelTest extends TestCase
{
    /**
     * Under Octane, Laravel's runtime fallback lands in a config the log manager doesn't read, so
     * the channel has to exist in config/logging.php itself. Resolve it from a fresh manager, with
     * no fallback set up, the way the Octane sandbox sees it.
     */
    public function test_deprecations_channel_resolves_without_falling_back_to_the_emergency_logger(): void
    {
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $log) use (&$logged) {
            $logged[] = $log;
        });

        (new LogManager($this->app))->channel('deprecations')->warning('Some deprecation');

        $levels = array_map(fn (MessageLogged $log) => $log->level, $logged);
        $this->assertNotContains('emergency', $levels);
        $this->assertContains('warning', $levels);
    }

    public function test_deprecations_are_discarded_unless_a_channel_is_configured(): void
    {
        $this->assertSame(['null'], config('logging.channels.deprecations.channels'));
    }
}

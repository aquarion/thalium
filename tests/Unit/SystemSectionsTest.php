<?php

namespace Tests\Unit;

use App\Libris\LibrisInterface;
use App\Service\Media\SystemSections;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery\MockInterface;
use Tests\TestCase;

class SystemSectionsTest extends TestCase
{
    use RefreshDatabase;

    private function failingLibris(): MockInterface
    {
        $libris = $this->mock(LibrisInterface::class);
        $libris->shouldReceive('docsBySystem')->with('S', 1, 1, false)->andThrow(new \RuntimeException('index down'));

        return $libris;

    }// end failingLibris()

    public function test_web_default_is_zero_when_the_count_fails(): void
    {
        $sections = new SystemSections($this->failingLibris());

        $this->assertSame(0, $sections->counts('S')['documents']);

    }// end test_web_default_is_zero_when_the_count_fails()

    public function test_fallback_can_be_null_for_unknown(): void
    {
        $sections = new SystemSections($this->failingLibris());

        $this->assertNull($sections->counts('S', null, null)['documents']);

    }// end test_fallback_can_be_null_for_unknown()

    public function test_working_count_ignores_the_fallback(): void
    {
        $libris = $this->mock(LibrisInterface::class);
        $libris->shouldReceive('docsBySystem')->with('S', 1, 1, false)
            ->andReturn(['hits' => ['total' => ['value' => 7], 'hits' => []]]);

        $this->assertSame(7, (new SystemSections($libris))->counts('S', null, null)['documents']);

    }// end test_working_count_ignores_the_fallback()

}// end class

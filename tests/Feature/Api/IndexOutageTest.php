<?php

namespace Tests\Feature\Api;

use App\Libris\LibrisInterface;
use Database\Factories\UserFactory;
use Elastic\Elasticsearch\Exception\ClientResponseException;
use Elastic\Elasticsearch\Exception\ServerResponseException;
use Elastic\Transport\Exception\NoNodeAvailableException;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class IndexOutageTest extends TestCase
{
    use RefreshDatabase;

    public static function outages(): array
    {
        return [
            'documents, 5xx' => ['/api/v1/systems/S/documents', 'docsBySystem', fn () => new ServerResponseException('es 503')],
            'documents, no node' => ['/api/v1/systems/S/documents', 'docsBySystem', fn () => new NoNodeAvailableException('no node')],
            'search, 5xx' => ['/api/v1/search?q=x', 'searchPages', fn () => new ServerResponseException('es 500')],
            'search, no node' => ['/api/v1/search?q=x', 'searchPages', fn () => new NoNodeAvailableException('no node')],
            'systems, no node' => ['/api/v1/systems', 'systems', fn () => new NoNodeAvailableException('no node')],
            'document, 5xx' => ['/api/v1/document?id=a.pdf', 'fetchDocument', fn () => new ServerResponseException('es 500')],
        ];

    }// end outages()

    #[DataProvider('outages')]
    public function test_index_outage_is_a_503_json_body(string $url, string $method, \Closure $exception): void
    {
        Sanctum::actingAs(UserFactory::new()->create());
        $this->mock(LibrisInterface::class, function (MockInterface $mock) use ($method, $exception) {
            $mock->shouldReceive($method)->andThrow($exception());
        });

        $this->getJson($url)
            ->assertStatus(503)
            ->assertExactJson(['message' => 'Search is temporarily unavailable.', 'code' => 'index_unavailable']);

    }// end test_index_outage_is_a_503_json_body()

    public function test_client_error_from_elasticsearch_stays_a_500(): void
    {
        Sanctum::actingAs(UserFactory::new()->create());
        $this->mock(LibrisInterface::class, function (MockInterface $mock) {
            $mock->shouldReceive('searchPages')->andThrow(new ClientResponseException('result window is too large'));
        });

        $this->getJson('/api/v1/search?q=x&page=99999')->assertStatus(500);

    }// end test_client_error_from_elasticsearch_stays_a_500()

    public function test_outage_is_still_reported(): void
    {
        Sanctum::actingAs(UserFactory::new()->create());
        $this->mock(LibrisInterface::class, function (MockInterface $mock) {
            $mock->shouldReceive('searchPages')->andThrow(new NoNodeAvailableException('no node'));
        });
        $reported = [];
        $this->app->make(ExceptionHandler::class)
            ->reportable(function (NoNodeAvailableException $e) use (&$reported) {
                $reported[] = $e;
            })->stop();

        $this->getJson('/api/v1/search?q=x')->assertStatus(503);

        $this->assertCount(1, $reported);

    }// end test_outage_is_still_reported()

}// end class

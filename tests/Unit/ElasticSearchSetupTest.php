<?php

namespace Tests\Unit;

use App\Facades\Elasticsearch as ElasticSearchClient;
use App\Service\Indexer\ElasticSearch;
use Elastic\Elasticsearch\Exception\ClientResponseException;
use Mockery;
use Tests\TestCase;

class ElasticSearchSetupTest extends TestCase
{
    /**
     * Pages are indexed without an ingest pipeline, so setup never touches pipelines: the app's
     * Elasticsearch user has no cluster privileges for them.
     */
    public function test_setup_maps_the_page_text_and_does_not_touch_pipelines(): void
    {
        $mapping = null;
        $indices = Mockery::mock();
        $indices->shouldReceive('putMapping')->once()->andReturnUsing(function ($params) use (&$mapping) {
            $mapping = $params['body']['properties'];
        });
        $client = Mockery::mock();
        $client->shouldReceive('indices')->andReturn($indices);
        $client->shouldNotReceive('ingest');
        ElasticSearchClient::swap($client);

        (new ElasticSearch)->setup();

        // The same mapping the pipeline's output got dynamically, so existing indexes accept it.
        $this->assertSame([
            'type' => 'text',
            'fields' => ['keyword' => ['type' => 'keyword', 'ignore_above' => 256]],
        ], $mapping['attachment']['properties']['content']);
    }

    private function indexerWithOpenPointInTime(int $closeStatus): ElasticSearch
    {
        $client = Mockery::mock();
        $client->shouldReceive('openPointInTime')->andReturn(['id' => 'pit-1']);
        $client->shouldReceive('closePointInTime')->once()->andThrow(new ClientResponseException('closing', $closeStatus));
        ElasticSearchClient::swap($client);

        $indexer = new ElasticSearch;
        $indexer->openPointInTime();

        return $indexer;
    }

    public function test_an_expired_point_in_time_is_not_an_error_when_the_indexer_is_destroyed(): void
    {
        $indexer = $this->indexerWithOpenPointInTime(404);

        unset($indexer); // __destruct closes the point in time

        $this->addToAssertionCount(1); // reaching here means the 404 was swallowed
    }

    public function test_other_errors_closing_a_point_in_time_still_surface(): void
    {
        $indexer = $this->indexerWithOpenPointInTime(500);

        $this->expectException(ClientResponseException::class);

        unset($indexer);
    }
}

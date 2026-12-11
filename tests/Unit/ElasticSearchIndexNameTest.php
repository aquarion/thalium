<?php

namespace Tests\Unit;

use App\Service\Indexer\ElasticSearch;
use Tests\TestCase;

class ElasticSearchIndexNameTest extends TestCase
{
    public function test_the_index_defaults_to_libris(): void
    {
        config(['elasticsearch.index' => null]);

        $this->assertSame('libris', (new ElasticSearch)->elasticSearchIndex);
    }

    public function test_the_index_comes_from_config(): void
    {
        config(['elasticsearch.index' => 'libris-staging']);

        $this->assertSame('libris-staging', (new ElasticSearch)->elasticSearchIndex);
    }

    public function test_a_blank_index_falls_back_to_libris(): void
    {
        config(['elasticsearch.index' => '']);

        $this->assertSame('libris', (new ElasticSearch)->elasticSearchIndex);
    }
}

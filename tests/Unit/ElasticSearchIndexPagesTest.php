<?php

namespace Tests\Unit;

use App\Facades\Elasticsearch as ElasticSearchClient;
use App\Service\Indexer\ElasticSearch;
use App\Service\ParserService;
use Mockery;
use Tests\TestCase;

class ElasticSearchIndexPagesTest extends TestCase
{
    /**
     * PDFBox has already extracted the text: it goes straight into the field search reads, with no
     * ingest pipeline to parse it a second time on the Elasticsearch nodes.
     */
    public function test_page_text_is_indexed_directly_without_a_pipeline(): void
    {
        $parser = Mockery::mock(ParserService::class);
        $parser->filename = 'Sys/book.pdf';
        $parser->system = 'Sys';
        $parser->tags = ['Core'];
        $parser->title = 'Book';
        $parser->shouldReceive('getPageCount')->andReturn(3);
        $parser->shouldReceive('getPages')->andReturn(['Fireball deals damage', '', 'Third page lore']);

        $indexed = [];
        $client = Mockery::mock();
        $client->shouldReceive('index')->andReturnUsing(function ($params) use (&$indexed) {
            $indexed[] = $params;
        });
        ElasticSearchClient::swap($client);

        (new ElasticSearch)->indexPages($parser);

        $this->assertCount(2, $indexed, 'the blank page has nothing to index');
        $this->assertSame(['Sys/book.pdf/1', 'Sys/book.pdf/3'], array_column($indexed, 'id'));

        foreach ($indexed as $params) {
            $this->assertArrayNotHasKey('pipeline', $params);
            $this->assertArrayNotHasKey('data', $params['body']);
        }

        $this->assertSame(['content' => 'Fireball deals damage'], $indexed[0]['body']['attachment']);
        $this->assertSame(['content' => 'Third page lore'], $indexed[1]['body']['attachment']);
        $this->assertSame(3, $indexed[1]['body']['pageNo']);
    }
}

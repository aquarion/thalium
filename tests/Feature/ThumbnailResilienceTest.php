<?php

namespace Tests\Feature;

use App\Interfaces\IndexerInterface;
use App\Libris\LibrisInterface;
use App\Libris\LibrisService;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * A LibrisService whose thumbnail generation result is chosen by the test.
 */
class StubbedImageLibrisService extends LibrisService
{
    public mixed $generated = false;

    public function generateDocThumbnail($file)
    {
        return $this->generated;
    }// end generateDocThumbnail()
}

/**
 * One bad document must not fail the page that lists it (the iOS app asks for 60 at a time).
 */
class ThumbnailResilienceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('libris');
        Storage::fake('thumbnails');
        config([
            'filesystems.disks.thumbnails.url' => 'https://t.example/_thumbnails',
            'filesystems.disks.libris.url' => 'https://t.example/_libris',
        ]);
    }// end setUp()

    private function service(MockInterface $indexer): StubbedImageLibrisService
    {
        $service = new StubbedImageLibrisService;
        (new \ReflectionProperty(LibrisService::class, 'indexer'))->setValue($service, $indexer);

        return $service;
    }// end service()

    private function image(): \Imagick
    {
        $image = \Mockery::mock(\Imagick::class);
        $image->shouldReceive('__toString')->andReturn('PNGBYTES');

        return $image;
    }// end image()

    private function doc(string $path, array $extra = []): array
    {
        return [
            '_id' => $path,
            '_index' => 'idx',
            '_source' => array_merge(['doc_type' => 'document', 'title' => $path, 'path' => $path, 'tags' => ['a', 'b']], $extra),
        ];
    }// end doc()

    public function test_a_file_with_no_parser_yields_no_thumbnail_instead_of_a_type_error(): void
    {
        Storage::disk('libris')->put('S/x.xyz', 'data');
        $indexer = \Mockery::mock(IndexerInterface::class);
        $indexer->shouldReceive('getLocalFilename')->andReturn('S/x.xyz');
        $indexer->shouldReceive('getDocThumbnail')->andReturn(false);
        $indexer->shouldNotReceive('updateSingleField');
        Log::spy();

        $this->assertFalse($this->service($indexer)->getDocThumbnail($this->doc('S/x.xyz')));
        Log::shouldHaveReceived('warning')->once();
    }// end test_a_file_with_no_parser_yields_no_thumbnail_instead_of_a_type_error()

    public function test_a_failing_index_write_back_is_logged_and_the_read_still_succeeds(): void
    {
        Storage::disk('libris')->put('S/x.pdf', 'data');
        $indexer = \Mockery::mock(IndexerInterface::class);
        $indexer->shouldReceive('getLocalFilename')->andReturn('S/x.pdf');
        $indexer->shouldReceive('getDocThumbnail')->andReturn(false);
        $indexer->shouldReceive('updateSingleField')->once()->andThrow(new \RuntimeException('index down'));
        Log::spy();

        $service = $this->service($indexer);
        $service->generated = $this->image();

        $url = $service->getDocThumbnail($this->doc('S/x.pdf'));

        $this->assertSame('https://t.example/_thumbnails/'.md5('S/x.pdf').'.png', $url);
        Storage::disk('thumbnails')->assertExists(md5('S/x.pdf').'.png');
        Log::shouldHaveReceived('warning')->withArgs(fn ($m) => str_contains($m, 'S/x.pdf') && str_contains($m, 'index down'))->once();
    }// end test_a_failing_index_write_back_is_logged_and_the_read_still_succeeds()

    private function listing(array $hits): void
    {
        $this->mock(LibrisInterface::class, function (MockInterface $mock) use ($hits) {
            $mock->shouldReceive('docsBySystem')
                ->andReturn(['hits' => ['total' => ['value' => count($hits)], 'hits' => $hits]]);
            $mock->shouldReceive('getDocThumbnail')->andReturnUsing(function ($doc) {
                if ($doc['_id'] === 'S/bad.pdf') {
                    throw new \RuntimeException('corrupt pdf');
                }

                return 'https://t.example/_thumbnails/ok.png';
            });
            $mock->shouldReceive('tagsForSystem')->andReturn([]);
        });

    }// end listing()

    public function test_api_listing_gives_null_for_the_bad_document_and_still_returns_the_others(): void
    {
        Sanctum::actingAs(UserFactory::new()->create());
        $this->listing([$this->doc('S/good1.pdf'), $this->doc('S/bad.pdf'), $this->doc('S/good2.pdf')]);
        Log::spy();

        $response = $this->getJson('/api/v1/systems/S/documents')->assertOk();

        $this->assertSame(
            ['https://t.example/_thumbnails/ok.png', null, 'https://t.example/_thumbnails/ok.png'],
            array_column($response->json('data'), 'thumbnail'),
        );
        Log::shouldHaveReceived('warning')
            ->withArgs(fn ($m) => str_contains($m, 'S/bad.pdf') && str_contains($m, 'corrupt pdf'))
            ->once();
    }// end test_api_listing_gives_null_for_the_bad_document_and_still_returns_the_others()

    public function test_api_document_gives_null_thumbnail_when_generation_throws(): void
    {
        Sanctum::actingAs(UserFactory::new()->create());
        $this->mock(LibrisInterface::class, function (MockInterface $mock) {
            $mock->shouldReceive('fetchDocument')->andReturn($this->doc('S/bad.pdf'));
            $mock->shouldReceive('getDocThumbnail')->andThrow(new \RuntimeException('corrupt pdf'));
        });
        Log::spy();

        $this->getJson('/api/v1/document?id='.rawurlencode('S/bad.pdf'))
            ->assertOk()
            ->assertJsonPath('thumbnail', null)
            ->assertJsonPath('path', 'S/bad.pdf');

        Log::shouldHaveReceived('warning')->withArgs(fn ($m) => str_contains($m, 'S/bad.pdf'))->once();
    }// end test_api_document_gives_null_thumbnail_when_generation_throws()

    public function test_a_malformed_record_is_skipped_or_defaulted_not_a_500(): void
    {
        Sanctum::actingAs(UserFactory::new()->create());
        $noPath = ['_id' => 'S/nopath', '_source' => ['title' => 'No path']];
        $bare = ['_id' => 'S/bare.pdf', '_source' => ['path' => 'S/bare.pdf']];
        $this->listing([$noPath, $bare, $this->doc('S/good.pdf')]);
        Log::spy();

        $response = $this->getJson('/api/v1/systems/S/documents')->assertOk();

        $data = $response->json('data');
        $this->assertSame(['S/bare.pdf', 'S/good.pdf'], array_column($data, 'path'));
        $this->assertSame('', $data[0]['title']);
        $this->assertSame([], $data[0]['tags']);
        Log::shouldHaveReceived('warning')->withArgs(fn ($m) => str_contains($m, 'S/nopath'))->once();
    }// end test_a_malformed_record_is_skipped_or_defaulted_not_a_500()
}

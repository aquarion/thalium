<?php

namespace Tests\Feature;

use App\Interfaces\IndexerInterface;
use App\Libris\LibrisInterface;
use App\Libris\LibrisService;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * A LibrisService whose thumbnail generation returns fixed bytes (Imagick is not needed to test naming/storage).
 */
class FakeImageLibrisService extends LibrisService
{
    public function generateDocThumbnail($file)
    {
        return self::image();
    }// end generateDocThumbnail()

    /**
     * An Imagick stand-in (the extension is not always installed) whose string form is the PNG bytes.
     */
    public static function image(): \Imagick
    {
        $image = \Mockery::mock(\Imagick::class);
        $image->shouldReceive('__toString')->andReturn('PNGBYTES');

        return $image;
    }// end image()

    public function save($image, $file)
    {
        return $this->saveDocThumbnail($image, $file);
    }// end save()
}

class LibrisThumbnailTest extends TestCase
{
    use RefreshDatabase;

    private const NAME = 'cb2b2dd8dfd0a7ff3b4d0aab5a3f1b8c.png';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('libris');
        Storage::fake('thumbnails');
        config(['filesystems.disks.thumbnails.url' => 'https://staging.example.test/_thumbnails']);
    }// end setUp()

    private function service(?MockInterface $indexer = null): FakeImageLibrisService
    {
        $service = new FakeImageLibrisService;
        if ($indexer) {
            (new \ReflectionProperty(LibrisService::class, 'indexer'))->setValue($service, $indexer);
        }

        return $service;
    }// end service()

    public function test_resolver_turns_a_bare_name_into_a_current_host_url(): void
    {
        $this->assertSame('https://staging.example.test/_thumbnails/abc.png', $this->service()->thumbnailUrl('abc.png'));
    }// end test_resolver_turns_a_bare_name_into_a_current_host_url()

    public function test_resolver_rewrites_a_legacy_absolute_url_onto_the_current_host(): void
    {
        $this->assertSame(
            'https://staging.example.test/_thumbnails/abc.png',
            $this->service()->thumbnailUrl('https://thalium.aquarionics.com/_thumbnails/abc.png'),
        );
    }// end test_resolver_rewrites_a_legacy_absolute_url_onto_the_current_host()

    public function test_resolver_is_idempotent_and_handles_a_trailing_slash(): void
    {
        $service = $this->service();
        $current = 'https://staging.example.test/_thumbnails/abc.png';
        $this->assertSame($current, $service->thumbnailUrl($current));

        config(['filesystems.disks.thumbnails.url' => 'https://staging.example.test/_thumbnails/']);
        $this->assertSame($current, $service->thumbnailUrl($current));
        $this->assertSame($current, $service->thumbnailUrl('abc.png'));
        $this->assertSame($current, $service->thumbnailUrl('https://thalium.aquarionics.com/_thumbnails/abc.png'));
    }// end test_resolver_is_idempotent_and_handles_a_trailing_slash()

    public function test_resolver_leaves_data_uris_and_unrecognised_forms_alone(): void
    {
        $service = $this->service();

        foreach ([
            'data:image/png;base64,iVBORw0KGgo=',
            'https://other.example/thumbs/abc.png',
            'https://thalium.aquarionics.com/_thumbnails/',
            'sub/dir.png',
        ] as $stored) {
            $this->assertSame($stored, $service->thumbnailUrl($stored));
        }
    }// end test_resolver_leaves_data_uris_and_unrecognised_forms_alone()

    public function test_resolver_returns_false_for_missing_values(): void
    {
        $service = $this->service();

        $this->assertFalse($service->thumbnailUrl(false));
        $this->assertFalse($service->thumbnailUrl(null));
        $this->assertFalse($service->thumbnailUrl(''));
    }// end test_resolver_returns_false_for_missing_values()

    public function test_resolver_keeps_a_query_string_and_fragment(): void
    {
        $this->assertSame(
            'https://staging.example.test/_thumbnails/abc.png?v=2#top',
            $this->service()->thumbnailUrl('https://thalium.aquarionics.com/_thumbnails/abc.png?v=2#top'),
        );
    }// end test_resolver_keeps_a_query_string_and_fragment()

    public function test_save_returns_the_bare_name_and_writes_the_file(): void
    {
        Storage::disk('libris')->put('Sys/doc.pdf', '%PDF-1.4');

        $name = $this->service()->save(FakeImageLibrisService::image(), 'Sys/doc.pdf');

        $this->assertSame(md5('Sys/doc.pdf').'.png', $name);
        Storage::disk('thumbnails')->assertExists($name);
        $this->assertSame('PNGBYTES', Storage::disk('thumbnails')->get($name));
    }// end test_save_returns_the_bare_name_and_writes_the_file()

    public function test_update_with_no_stored_thumbnail_stores_the_bare_name_and_passes_the_doc(): void
    {
        Storage::disk('libris')->put('Sys/doc.pdf', '%PDF-1.4');
        $doc = ['_id' => 'Sys/doc.pdf', '_index' => 'libris', '_source' => ['path' => 'Sys/doc.pdf']];
        $name = md5('Sys/doc.pdf').'.png';

        $indexer = \Mockery::mock(IndexerInterface::class);
        $indexer->shouldReceive('getLocalFilename')->with($doc)->andReturn('Sys/doc.pdf');
        $indexer->shouldReceive('updateSingleField')->once()->with($doc, 'thumbnail', $name);

        $this->assertSame(
            'https://staging.example.test/_thumbnails/'.$name,
            $this->service($indexer)->updateDocThumbnail($doc),
        );
    }// end test_update_with_no_stored_thumbnail_stores_the_bare_name_and_passes_the_doc()

    public function test_update_rewrites_a_legacy_absolute_value_to_the_bare_name(): void
    {
        Storage::disk('libris')->put('Sys/doc.pdf', '%PDF-1.4');
        $name = md5('Sys/doc.pdf').'.png';
        $doc = ['_id' => 'Sys/doc.pdf', '_index' => 'libris', '_source' => [
            'path' => 'Sys/doc.pdf', 'thumbnail' => 'https://thalium.aquarionics.com/_thumbnails/'.$name,
        ]];

        $indexer = \Mockery::mock(IndexerInterface::class);
        $indexer->shouldReceive('getLocalFilename')->andReturn('Sys/doc.pdf');
        $indexer->shouldReceive('updateSingleField')->once()->with($doc, 'thumbnail', $name);

        $this->service($indexer)->updateDocThumbnail($doc);
    }// end test_update_rewrites_a_legacy_absolute_value_to_the_bare_name()

    public function test_update_does_not_write_when_the_stored_bare_name_is_current(): void
    {
        Storage::disk('libris')->put('Sys/doc.pdf', '%PDF-1.4');
        $name = md5('Sys/doc.pdf').'.png';
        $doc = ['_id' => 'Sys/doc.pdf', '_index' => 'libris', '_source' => ['path' => 'Sys/doc.pdf', 'thumbnail' => $name]];

        $indexer = \Mockery::mock(IndexerInterface::class);
        $indexer->shouldReceive('getLocalFilename')->andReturn('Sys/doc.pdf');
        $indexer->shouldNotReceive('updateSingleField');

        $this->assertSame(
            'https://staging.example.test/_thumbnails/'.$name,
            $this->service($indexer)->updateDocThumbnail($doc),
        );
    }// end test_update_does_not_write_when_the_stored_bare_name_is_current()

    public function test_get_doc_thumbnail_resolves_a_stored_legacy_url(): void
    {
        $doc = ['_id' => 'x', '_source' => ['path' => 'Sys/doc.pdf', 'thumbnail' => 'https://thalium.aquarionics.com/_thumbnails/abc.png']];
        $indexer = \Mockery::mock(IndexerInterface::class);
        $indexer->shouldReceive('getDocThumbnail')->with($doc)->andReturn('https://thalium.aquarionics.com/_thumbnails/abc.png');

        $this->assertSame('https://staging.example.test/_thumbnails/abc.png', $this->service($indexer)->getDocThumbnail($doc));
    }// end test_get_doc_thumbnail_resolves_a_stored_legacy_url()

    public function test_api_document_carries_the_current_host_with_the_real_service(): void
    {
        $doc = ['_id' => 'Sys/doc.pdf', '_source' => [
            'doc_type' => 'document', 'path' => 'Sys/doc.pdf', 'system' => 'Sys', 'title' => 'Doc', 'tags' => ['a'],
            'thumbnail' => 'https://thalium.aquarionics.com/_thumbnails/abc.png',
        ]];
        $indexer = \Mockery::mock(IndexerInterface::class);
        $indexer->shouldReceive('fetchDocument')->with('Sys/doc.pdf')->andReturn($doc);
        $indexer->shouldReceive('getDocThumbnail')->andReturn($doc['_source']['thumbnail']);
        $this->app->instance(LibrisInterface::class, $this->service($indexer));

        $user = UserFactory::new()->create();
        Sanctum::actingAs($user);

        $this->getJson('/api/v1/document?id='.rawurlencode('Sys/doc.pdf'))
            ->assertOk()
            ->assertJsonPath('thumbnail', 'https://staging.example.test/_thumbnails/abc.png');
    }// end test_api_document_carries_the_current_host_with_the_real_service()

}// end class

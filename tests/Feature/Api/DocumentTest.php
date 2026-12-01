<?php

namespace Tests\Feature\Api;

use App\Libris\LibrisInterface;
use App\Models\User;
use Database\Factories\UserFactory;
use Elastic\Elasticsearch\Response\Elasticsearch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Mockery;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DocumentTest extends TestCase
{
    use RefreshDatabase;

    private function actingToken(): string
    {
        /** @var User $user */
        $user = UserFactory::new()->create();

        return $user->createToken('t')->plainTextToken;

    }// end actingToken()

    private function fakeDoc(string $path): array
    {
        return [
            '_id' => $path,
            '_source' => [
                'doc_type' => 'document',
                'path' => $path,
                'system' => 'Sys',
                'title' => 'A%20Doc',
                'tags' => ['rulebook', 'last'],
            ],
        ];

    }// end fakeDoc()

    private function mockLibris(mixed $doc, string $id = 'Sys/doc.pdf', string|false $thumbnail = false): void
    {
        $this->mock(LibrisInterface::class, function (MockInterface $mock) use ($doc, $id, $thumbnail) {
            $mock->shouldReceive('fetchDocument')->once()->with($id)->andReturn($doc);
            $mock->shouldReceive('getDocThumbnail')->andReturn($thumbnail);
        });

    }// end mockLibris()

    public function test_requires_auth(): void
    {
        $this->getJson('/api/v1/document?id=Sys/doc.pdf')->assertStatus(401);

    }// end test_requires_auth()

    public function test_returns_document_with_file_url(): void
    {
        $this->mockLibris($this->fakeDoc('Sys/doc.pdf'));

        $this->withToken($this->actingToken())
            ->getJson('/api/v1/document?id='.rawurlencode('Sys/doc.pdf'))
            ->assertOk()
            ->assertExactJson([
                'id' => 'Sys/doc.pdf',
                'title' => 'A Doc',
                'system' => 'Sys',
                'tags' => ['rulebook'],
                'path' => 'Sys/doc.pdf',
                'thumbnail' => null,
                'page_count' => null,
                'file_url' => config('filesystems.disks.libris.url').'/Sys/doc.pdf',
            ]);

    }// end test_returns_document_with_file_url()

    public function test_thumbnail_stored_for_another_host_is_served_from_the_current_one(): void
    {
        config(['filesystems.disks.thumbnails.url' => 'https://staging.example.test/_thumbnails']);
        $this->mockLibris($this->fakeDoc('Sys/doc.pdf'), 'Sys/doc.pdf', 'https://thalium.aquarionics.com/_thumbnails/0123abcd.png');

        $this->withToken($this->actingToken())
            ->getJson('/api/v1/document?id='.rawurlencode('Sys/doc.pdf'))
            ->assertOk()
            ->assertExactJson([
                'id' => 'Sys/doc.pdf',
                'title' => 'A Doc',
                'system' => 'Sys',
                'tags' => ['rulebook'],
                'path' => 'Sys/doc.pdf',
                'thumbnail' => 'https://staging.example.test/_thumbnails/0123abcd.png',
                'page_count' => null,
                'file_url' => config('filesystems.disks.libris.url').'/Sys/doc.pdf',
            ]);

    }// end test_thumbnail_stored_for_another_host_is_served_from_the_current_one()

    public static function awkwardPaths(): array
    {
        $base = 'https://t.example/_libris/';

        return [
            'space' => ['My System/a b.pdf', $base.'My%20System/a%20b.pdf'],
            'ampersand' => ['R&D/x.pdf', $base.'R%26D/x.pdf'],
            'percent' => ['S/100%.pdf', $base.'S/100%25.pdf'],
            'hash' => ['S/#1.pdf', $base.'S/%231.pdf'],
            'plus' => ['S/a+b.pdf', $base.'S/a%2Bb.pdf'],
            'double space' => ['S/a  b.pdf', $base.'S/a%20%20b.pdf'],
            'non-ascii' => ['S/café.pdf', $base.'S/caf%C3%A9.pdf'],
        ];

    }// end awkwardPaths()

    #[DataProvider('awkwardPaths')]
    public function test_file_url_encodes_awkward_paths(string $path, string $expected): void
    {
        config(['filesystems.disks.libris.url' => 'https://t.example/_libris']);
        $this->mockLibris($this->fakeDoc($path), $path);

        $this->withToken($this->actingToken())
            ->getJson('/api/v1/document?id='.rawurlencode($path))
            ->assertOk()
            ->assertJsonPath('file_url', $expected)
            ->assertJsonPath('id', $path);

    }// end test_file_url_encodes_awkward_paths()

    public function test_page_record_is_404_and_thumbnail_never_generated(): void
    {
        $page = ['_id' => 'Sys/doc.pdf/3', '_source' => ['doc_type' => 'page', 'path' => 'Sys/doc.pdf', 'pageNo' => 3]];
        $this->mock(LibrisInterface::class, function (MockInterface $mock) use ($page) {
            $mock->shouldReceive('fetchDocument')->once()->with('Sys/doc.pdf/3')->andReturn($page);
            $mock->shouldNotReceive('getDocThumbnail');
        });

        $this->withToken($this->actingToken())
            ->getJson('/api/v1/document?id='.rawurlencode('Sys/doc.pdf/3'))
            ->assertStatus(404)
            ->assertJsonPath('message', 'Document not found.');

    }// end test_page_record_is_404_and_thumbnail_never_generated()

    public function test_record_without_path_is_404_and_logged(): void
    {
        Log::spy();
        $doc = ['_id' => 'Sys/nopath', '_source' => ['doc_type' => 'document', 'title' => 'X']];
        $this->mock(LibrisInterface::class, function (MockInterface $mock) use ($doc) {
            $mock->shouldReceive('fetchDocument')->once()->with('Sys/nopath')->andReturn($doc);
            $mock->shouldNotReceive('getDocThumbnail');
        });

        $this->withToken($this->actingToken())
            ->getJson('/api/v1/document?id=Sys/nopath')
            ->assertStatus(404)
            ->assertJsonPath('message', 'Document not found.');

        Log::shouldHaveReceived('warning')->once()->withArgs(fn ($message) => str_contains($message, 'Sys/nopath'));

    }// end test_record_without_path_is_404_and_logged()

    public function test_missing_title_and_system_default_to_empty_strings(): void
    {
        $doc = ['_id' => 'a.pdf', '_source' => ['doc_type' => 'document', 'path' => 'a.pdf']];
        $this->mockLibris($doc, 'a.pdf');

        $this->withToken($this->actingToken())
            ->getJson('/api/v1/document?id=a.pdf')
            ->assertOk()
            ->assertJsonPath('title', '')
            ->assertJsonPath('system', '');

    }// end test_missing_title_and_system_default_to_empty_strings()

    public function test_response_object_gives_same_output_as_array(): void
    {
        $object = Mockery::mock(Elasticsearch::class);
        $object->shouldReceive('asArray')->once()->andReturn($this->fakeDoc('Sys/doc.pdf'));
        $this->mockLibris($object);
        $fromObject = $this->withToken($this->actingToken())
            ->getJson('/api/v1/document?id='.rawurlencode('Sys/doc.pdf'))
            ->assertOk()
            ->json();

        $this->assertSame('Sys/doc.pdf', $fromObject['id']);
        $this->assertSame('A Doc', $fromObject['title']);
        $this->assertSame(['rulebook'], $fromObject['tags']);

    }// end test_response_object_gives_same_output_as_array()

    public function test_unknown_document_is_404(): void
    {
        $this->mockLibris(false, 'Nope/missing.pdf');

        $this->withToken($this->actingToken())
            ->getJson('/api/v1/document?id=Nope/missing.pdf')
            ->assertStatus(404)
            ->assertJsonStructure(['message']);

    }// end test_unknown_document_is_404()

    public function test_missing_id_is_422(): void
    {
        $this->mock(LibrisInterface::class)->shouldNotReceive('fetchDocument');

        $this->withToken($this->actingToken())
            ->getJson('/api/v1/document')
            ->assertStatus(422)
            ->assertJsonValidationErrors('id');

    }// end test_missing_id_is_422()

}// end class

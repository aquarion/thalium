<?php

namespace Tests\Feature\Api;

use App\Libris\LibrisInterface;
use App\Models\User;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery\MockInterface;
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
                'path' => $path,
                'system' => 'Sys',
                'title' => 'A%20Doc',
                'tags' => ['rulebook', 'last'],
            ],
        ];

    }// end fakeDoc()

    private function mockLibris(array|false $doc): void
    {
        $this->mock(LibrisInterface::class, function (MockInterface $mock) use ($doc) {
            $mock->shouldReceive('fetchDocument')->andReturn($doc);
            $mock->shouldReceive('getDocThumbnail')->andReturn(false);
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

    public function test_file_url_encodes_awkward_paths(): void
    {
        $path = 'My System/Rock & Roll #1 100%.pdf';
        $this->mockLibris($this->fakeDoc($path));

        $expected = rtrim(config('filesystems.disks.libris.url'), '/').'/'
            .implode('/', array_map('rawurlencode', explode('/', $path)));

        $this->withToken($this->actingToken())
            ->getJson('/api/v1/document?id='.rawurlencode($path))
            ->assertOk()
            ->assertJsonPath('file_url', $expected)
            ->assertJsonPath('id', $path);

    }// end test_file_url_encodes_awkward_paths()

    public function test_unknown_document_is_404(): void
    {
        $this->mockLibris(false);

        $this->withToken($this->actingToken())
            ->getJson('/api/v1/document?id=Nope/missing.pdf')
            ->assertStatus(404)
            ->assertJsonStructure(['message']);

    }// end test_unknown_document_is_404()

    public function test_missing_id_is_422(): void
    {
        $this->mockLibris(false);

        $this->withToken($this->actingToken())
            ->getJson('/api/v1/document')
            ->assertStatus(422)
            ->assertJsonValidationErrors('id');

    }// end test_missing_id_is_422()

}// end class

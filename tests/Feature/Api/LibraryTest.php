<?php

namespace Tests\Feature\Api;

use App\Libris\LibrisInterface;
use App\Models\MediaItem;
use App\Service\Media\MediaKind;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Mockery\MockInterface;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

class LibraryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('libris');
        config(['filesystems.disks.libris.url' => 'https://t.example/_libris']);
    }// end setUp()

    private function login(): void
    {
        Sanctum::actingAs(UserFactory::new()->create());
    }// end login()

    private function doc(string $path, string $title = 'Book', array $tags = ['Maps', 'x']): array
    {
        return ['_id' => $path, '_source' => ['title' => $title, 'path' => $path, 'tags' => $tags]];
    }// end doc()

    private function mockDocs(string $system, int|string $tag, int $total = 1, array $hits = [], $thumb = 'https://t.example/_thumbnails/a.png'): MockInterface
    {
        return $this->mock(LibrisInterface::class, function (MockInterface $mock) use ($system, $tag, $total, $hits, $thumb) {
            $mock->shouldReceive('docsBySystem')->once()
                ->with($system, 1, 60, Mockery::on(fn ($v) => $v === $tag))
                ->andReturn(['hits' => ['total' => ['value' => $total], 'hits' => $hits]]);
            // SystemSections asks for the unfiltered-by-top-level document count.
            $mock->shouldReceive('docsBySystem')->with($system, 1, 1, Mockery::on(fn ($v) => $v === ($tag ?: false)))
                ->andReturn(['hits' => ['total' => ['value' => 9], 'hits' => []]]);
            $mock->shouldReceive('getDocThumbnail')->andReturn($thumb);
            $mock->shouldReceive('tagsForSystem')->andReturn([['key' => 'Maps', 'doc_count' => 3]]);
        });
    }// end mockDocs()

    private function media(string $path, MediaKind $kind, string $system, array $tags = []): void
    {
        MediaItem::create([
            'path' => $path, 'kind' => $kind, 'system' => $system, 'tags' => $tags,
            'title' => $path, 'mtime' => 1, 'size' => 1,
        ]);
    }// end media()

    public function test_media_counts_come_from_media_items(): void
    {
        $this->login();
        $this->media('S/a.png', MediaKind::Art, 'S');
        $this->media('S/b.png', MediaKind::Art, 'S');
        $this->media('S/c.mp3', MediaKind::Music, 'S');
        $this->media('S/d.png', MediaKind::Map, 'S');
        $this->media('S/e.png', MediaKind::Map, 'S');
        $this->media('S/f.png', MediaKind::Map, 'S');
        $this->media('Other/a.png', MediaKind::Art, 'Other');
        $this->mockDocs('S', 0, 1);

        $this->getJson('/api/v1/systems/S/documents')
            ->assertOk()
            ->assertJsonPath('counts', ['documents' => 9, 'art' => 2, 'music' => 1, 'maps' => 3]);
    }// end test_media_counts_come_from_media_items()

    public function test_tag_narrows_every_count(): void
    {
        $this->login();
        $this->media('S/a.png', MediaKind::Art, 'S', ['Maps']);
        $this->media('S/b.png', MediaKind::Art, 'S', ['Other']);
        $this->media('S/c.mp3', MediaKind::Music, 'S', ['Maps']);
        $this->media('S/d.mp3', MediaKind::Music, 'S', ['Other']);
        $this->media('S/e.png', MediaKind::Map, 'S', ['Other']);
        $this->mock(LibrisInterface::class, function (MockInterface $mock) {
            $mock->shouldReceive('docsBySystem')->with('S', 1, 60, Mockery::on(fn ($v) => $v === 'Maps'))
                ->andReturn(['hits' => ['total' => ['value' => 4], 'hits' => []]]);
            // With a tag the count query is filtered by that tag, not left unfiltered.
            $mock->shouldReceive('docsBySystem')->with('S', 1, 1, Mockery::on(fn ($v) => $v === 'Maps'))
                ->andReturn(['hits' => ['total' => ['value' => 4], 'hits' => []]]);
            $mock->shouldReceive('tagsForSystem')->andReturn([]);
        });

        $this->getJson('/api/v1/systems/S/documents?tag=Maps')
            ->assertOk()
            ->assertJsonPath('counts', ['documents' => 4, 'art' => 1, 'music' => 1, 'maps' => 0]);
    }// end test_tag_narrows_every_count()

    /**
     * @return array<string, mixed>
     */
    private function openApiSchemas(): array
    {
        return Yaml::parseFile(base_path('docs/api/openapi.yaml'))['components']['schemas'];
    }// end openApiSchemas()

    public function test_systems_requires_auth(): void
    {
        $this->getJson('/api/v1/systems')->assertUnauthorized();
        $this->getJson('/api/v1/systems/S/documents')->assertUnauthorized();
    }// end test_systems_requires_auth()

    public function test_systems_lists_systems(): void
    {
        $this->login();
        $this->mock(LibrisInterface::class, function (MockInterface $mock) {
            $mock->shouldReceive('systems')->andReturn([
                ['system' => 'S', 'count' => 4, 'thumbnail' => 'https://t.example/s.png'],
                ['system' => 'T', 'count' => 1, 'thumbnail' => false],
            ]);
        });

        $this->getJson('/api/v1/systems')
            ->assertOk()
            ->assertExactJson(['data' => [
                ['system' => 'S', 'count' => 4, 'thumbnail' => 'https://t.example/s.png'],
                ['system' => 'T', 'count' => 1, 'thumbnail' => null],
            ]]);

        $system = $this->openApiSchemas()['System'];
        $first = $this->getJson('/api/v1/systems')->json('data.0');
        foreach ($system['required'] as $key) {
            $this->assertArrayHasKey($key, $first);
        }
        $this->assertEqualsCanonicalizing(array_keys($system['properties']), array_keys($first));
    }// end test_systems_lists_systems()

    public function test_system_documents_are_paged_60_and_report_total(): void
    {
        $this->login();
        $this->mockDocs('S', 0, 130);

        $this->getJson('/api/v1/systems/S/documents')
            ->assertOk()
            ->assertJsonPath('meta', ['page' => 1, 'per_page' => 60, 'total' => 130]);
    }// end test_system_documents_are_paged_60_and_report_total()

    public function test_tag_filter_is_passed_through(): void
    {
        $this->login();
        $this->mockDocs('S', 'Maps');

        $this->getJson('/api/v1/systems/S/documents?tag=Maps')->assertOk();
    }// end test_tag_filter_is_passed_through()

    public function test_page_is_passed_through(): void
    {
        $this->login();
        $this->mock(LibrisInterface::class, function (MockInterface $mock) {
            $mock->shouldReceive('docsBySystem')->once()->with('S', 3, 60, Mockery::on(fn ($v) => $v === 0))
                ->andReturn(['hits' => ['total' => ['value' => 200], 'hits' => []]]);
            $mock->shouldReceive('docsBySystem')->once()->with('S', 1, 1, Mockery::on(fn ($v) => $v === false))
                ->andReturn(['hits' => ['total' => ['value' => 200], 'hits' => []]]);
            $mock->shouldReceive('tagsForSystem')->andReturn([]);
        });

        $this->getJson('/api/v1/systems/S/documents?page=3')
            ->assertOk()
            ->assertJsonPath('meta.page', 3)
            ->assertJsonPath('counts', ['documents' => 200, 'art' => 0, 'music' => 0, 'maps' => 0])
            ->assertJsonPath('data', []);
    }// end test_page_is_passed_through()

    public function test_empty_tag_and_page_behave_as_omitted(): void
    {
        $this->login();
        $this->mock(LibrisInterface::class, function (MockInterface $mock) {
            $mock->shouldReceive('docsBySystem')->once()
                ->with('S', Mockery::on(fn ($p) => $p === 1), 60, Mockery::on(fn ($t) => $t === 0))
                ->andReturn(['hits' => ['total' => ['value' => 0], 'hits' => []]]);
            $mock->shouldReceive('docsBySystem')->with('S', 1, 1, Mockery::on(fn ($v) => $v === false))
                ->andReturn(['hits' => ['total' => ['value' => 0], 'hits' => []]]);
            $mock->shouldReceive('tagsForSystem')->andReturn([]);
        });

        $this->getJson('/api/v1/systems/S/documents?tag=&page=')
            ->assertOk()
            ->assertJsonPath('meta.page', 1);
    }// end test_empty_tag_and_page_behave_as_omitted()

    public function test_system_named_null_is_the_empty_system(): void
    {
        $this->login();
        $this->mockDocs('', 0, 1, [$this->doc('loose.pdf', 'Loose', ['x'])]);

        $this->getJson('/api/v1/systems/null/documents')
            ->assertOk()
            ->assertJsonPath('data.0.system', '');
    }// end test_system_named_null_is_the_empty_system()

    public function test_unknown_system_is_an_empty_list(): void
    {
        $this->login();
        $this->mockDocs('Nope', 0, 0);

        $this->getJson('/api/v1/systems/Nope/documents')
            ->assertOk()
            ->assertJsonPath('data', [])
            ->assertJsonPath('meta.total', 0);
    }// end test_unknown_system_is_an_empty_list()

    public function test_response_matches_openapi_example_keys(): void
    {
        $this->login();
        $this->mockDocs('Dungeons & Dragons', 0, 412, [
            $this->doc('Dungeons & Dragons/5e/Players Handbook.pdf', "C++ Player's 100% Handbook", ['5e', 'rulebook']),
        ]);

        $json = $this->getJson('/api/v1/systems/'.rawurlencode('Dungeons & Dragons').'/documents')
            ->assertOk()
            ->json();

        $schemas = $this->openApiSchemas();
        $document = $schemas['Document'];

        $this->assertEqualsCanonicalizing(['data', 'meta', 'tags', 'counts'], array_keys($json));
        $this->assertEqualsCanonicalizing(['page', 'per_page', 'total'], array_keys($json['meta']));
        // The contract's required lists and property names must match the real response.
        $this->assertEqualsCanonicalizing(array_keys($document['properties']), array_keys($json['data'][0]));
        foreach ($document['required'] as $key) {
            $this->assertArrayHasKey($key, $json['data'][0]);
        }
        $this->assertEqualsCanonicalizing($schemas['SectionCounts']['required'], array_keys($json['counts']));
        $this->assertEqualsCanonicalizing(['key', 'doc_count'], array_keys($json['tags'][0]));

        $this->assertSame(9, $json['counts']['documents']);
        $this->assertSame([
            'id' => 'Dungeons & Dragons/5e/Players Handbook.pdf',
            'title' => "C++ Player's 100% Handbook",
            'system' => 'Dungeons & Dragons',
            'tags' => ['5e'],
            'path' => 'Dungeons & Dragons/5e/Players Handbook.pdf',
            'thumbnail' => 'https://t.example/_thumbnails/a.png',
            'page_count' => null,
            'file_url' => 'https://t.example/_libris/Dungeons%20%26%20Dragons/5e/Players%20Handbook.pdf',
        ], $json['data'][0]);
    }// end test_response_matches_openapi_example_keys()

    public function test_unknown_document_count_is_null_not_zero(): void
    {
        $this->login();
        $this->mock(LibrisInterface::class, function (MockInterface $mock) {
            $mock->shouldReceive('docsBySystem')->with('S', 1, 60, Mockery::on(fn ($v) => $v === 0))
                ->andReturn(['hits' => ['total' => ['value' => 0], 'hits' => []]]);
            $mock->shouldReceive('docsBySystem')->with('S', 1, 1, Mockery::on(fn ($v) => $v === false))
                ->andThrow(new \RuntimeException('index down'));
            $mock->shouldReceive('tagsForSystem')->andReturn([]);
        });

        $this->getJson('/api/v1/systems/S/documents')
            ->assertOk()
            ->assertJsonPath('counts', ['documents' => null, 'art' => 0, 'music' => 0, 'maps' => 0]);
    }// end test_unknown_document_count_is_null_not_zero()

    public function test_missing_thumbnail_is_null(): void
    {
        $this->login();
        $this->mockDocs('S', 0, 1, [$this->doc('S/a.pdf')], false);

        $this->getJson('/api/v1/systems/S/documents')->assertJsonPath('data.0.thumbnail', null);
    }// end test_missing_thumbnail_is_null()

    private function mockStrictDocs(int $page, int|string $tag, int|string|false $countTag): void
    {
        $this->mock(LibrisInterface::class, function (MockInterface $mock) use ($page, $tag, $countTag) {
            $mock->shouldReceive('docsBySystem')->once()
                ->with('S', Mockery::on(fn ($v) => $v === $page), 60, Mockery::on(fn ($v) => $v === $tag))
                ->andReturn(['hits' => ['total' => ['value' => 0], 'hits' => []]]);
            $mock->shouldReceive('docsBySystem')->once()
                ->with('S', 1, 1, Mockery::on(fn ($v) => $v === $countTag))
                ->andReturn(['hits' => ['total' => ['value' => 0], 'hits' => []]]);
            $mock->shouldReceive('tagsForSystem')->andReturn([]);
        });
    }// end mockStrictDocs()

    public function test_tag_zero_is_a_tag_filter_for_the_string_zero(): void
    {
        $this->login();
        $this->mockStrictDocs(1, '0', '0');

        $this->getJson('/api/v1/systems/S/documents?tag=0')->assertOk();
    }// end test_tag_zero_is_a_tag_filter_for_the_string_zero()

    public function test_last_page_inside_the_result_window_is_allowed(): void
    {
        $this->login();
        $this->mockStrictDocs(166, 0, false);

        $this->getJson('/api/v1/systems/S/documents?page=166')
            ->assertOk()
            ->assertJsonPath('meta.page', 166);
    }// end test_last_page_inside_the_result_window_is_allowed()

    public function test_page_beyond_the_result_window_is_422_and_not_queried(): void
    {
        $this->login();
        $this->mock(LibrisInterface::class)->shouldNotReceive('docsBySystem');

        $this->getJson('/api/v1/systems/S/documents?page=167')
            ->assertStatus(422)->assertJsonValidationErrors(['page']);
    }// end test_page_beyond_the_result_window_is_422_and_not_queried()

    public function test_openapi_documents_page_maximum_and_tag_note(): void
    {
        $spec = Yaml::parseFile(base_path('docs/api/openapi.yaml'));
        $params = $spec['paths']['/systems/{system}/documents']['get']['parameters'];

        $this->assertSame(166, collect($params)->firstWhere('name', 'page')['schema']['maximum']);
        $this->assertStringNotContainsString('applies no tag filter', collect($params)->firstWhere('name', 'tag')['description']);
    }// end test_openapi_documents_page_maximum_and_tag_note()

}// end class

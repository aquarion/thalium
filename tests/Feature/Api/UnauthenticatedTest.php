<?php

namespace Tests\Feature\Api;

use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class UnauthenticatedTest extends TestCase
{
    use RefreshDatabase;

    public static function protectedRoutes(): array
    {
        return [
            'me' => ['get', '/api/v1/me'],
            'logout' => ['post', '/api/v1/logout'],
            'systems' => ['get', '/api/v1/systems'],
            'documents' => ['get', '/api/v1/systems/S/documents'],
            'document' => ['get', '/api/v1/document?id=x'],
            'search' => ['get', '/api/v1/search?q=x'],
        ];

    }// end protectedRoutes()

    #[DataProvider('protectedRoutes')]
    public function test_protected_route_is_a_json_401_without_accept_header(string $method, string $url): void
    {
        // Plain get/post: no Accept header, as a careless client would send.
        $response = $this->{$method}($url);

        $response->assertStatus(401);
        $this->assertStringContainsString('application/json', (string) $response->headers->get('Content-Type'));
        $this->assertFalse($response->isRedirect());

    }// end test_protected_route_is_a_json_401_without_accept_header()

}// end class

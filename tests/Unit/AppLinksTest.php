<?php

namespace Tests\Unit;

use App\Support\AppLinks;
use PHPUnit\Framework\TestCase;

class AppLinksTest extends TestCase
{
    public function test_parse_list_trims_and_drops_empty_items(): void
    {
        $this->assertSame(
            ['com.example.a', 'com.example.b'],
            AppLinks::parseList(' com.example.a , ,com.example.b,, ')
        );

    }// end test_parse_list_trims_and_drops_empty_items()

    public function test_parse_list_of_nothing_is_empty(): void
    {
        $this->assertSame([], AppLinks::parseList(null));
        $this->assertSame([], AppLinks::parseList(''));
        $this->assertSame([], AppLinks::parseList(' , '));

    }// end test_parse_list_of_nothing_is_empty()

    public function test_team_id_validation(): void
    {
        $this->assertTrue(AppLinks::validTeamId('ABCDE12345')); // pragma: allowlist secret
        $this->assertTrue(AppLinks::validTeamId('0123456789')); // pragma: allowlist secret
        $this->assertFalse(AppLinks::validTeamId('ABCDE1234')); // pragma: allowlist secret
        $this->assertFalse(AppLinks::validTeamId('ABCDE123456')); // pragma: allowlist secret
        $this->assertFalse(AppLinks::validTeamId('abcde12345')); // pragma: allowlist secret
        $this->assertFalse(AppLinks::validTeamId("ABCDE12345\n")); // pragma: allowlist secret
        $this->assertFalse(AppLinks::validTeamId(null));

    }// end test_team_id_validation()

    public function test_bundle_id_validation(): void
    {
        $this->assertTrue(AppLinks::validBundleId('com.example.thalium'));
        $this->assertTrue(AppLinks::validBundleId('com.example-app.x1'));
        $this->assertFalse(AppLinks::validBundleId('nodot'));
        $this->assertFalse(AppLinks::validBundleId('has space.app'));
        $this->assertFalse(AppLinks::validBundleId('.leading.dot'));
        $this->assertFalse(AppLinks::validBundleId('trailing.dot.'));
        $this->assertFalse(AppLinks::validBundleId("com.example.app\n"));
        $this->assertFalse(AppLinks::validBundleId(''));

    }// end test_bundle_id_validation()

}// end class

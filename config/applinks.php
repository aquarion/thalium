<?php

use App\Support\AppLinks;

/*
|--------------------------------------------------------------------------
| iOS Universal Links / shared web credentials
|--------------------------------------------------------------------------
|
| Feeds /.well-known/apple-app-site-association. Both team_id and at least one
| valid bundle ID are required, otherwise the route returns 404.
|
*/

return [

    // The 10-character Apple Team ID (capitals and digits).
    'team_id' => env('APPLE_TEAM_ID'),

    // Comma-separated in the env, an array here (trimmed, empty items dropped).
    'bundle_ids' => AppLinks::parseList(env('APPLE_APP_BUNDLE_IDS')),

    // Association components. Evaluated in order, first match wins, so the
    // excludes stay first. Query strings are ignored by path matching.
    'paths' => [
        ['/' => '/api/*', 'exclude' => true],
        ['/' => '/auth/*', 'exclude' => true],
        ['/' => '/login*', 'exclude' => true],
        ['/' => '/logout*', 'exclude' => true],
        ['/' => '/password/*', 'exclude' => true],
        ['/' => '/_libris/*', 'exclude' => true],
        ['/' => '/_maps/*', 'exclude' => true],
        ['/' => '/_thumbnails/*', 'exclude' => true],
        ['/' => '/document'],
        ['/' => '/system/*'],
        ['/' => '/search'],
    ],

];

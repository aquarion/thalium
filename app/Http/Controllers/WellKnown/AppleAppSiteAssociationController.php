<?php

namespace App\Http\Controllers\WellKnown;

use App\Support\AppLinks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/**
 * Apple's association file for Universal Links and shared web credentials.
 * Registered in bootstrap/app.php outside the web group: public, no session, no cookie.
 */
class AppleAppSiteAssociationController
{
    public function __invoke(): JsonResponse|Response
    {
        $appIds = AppLinks::appIds();

        if ($appIds === []) {
            return response('Not Found', 404)->header('Content-Type', 'text/plain');
        }

        $body = [
            'applinks' => [
                'details' => [
                    ['appIDs' => $appIds, 'components' => config('applinks.paths')],
                ],
            ],
            'webcredentials' => ['apps' => $appIds],
        ];

        return response()
            ->json($body, 200, [], JSON_UNESCAPED_SLASHES)
            ->header('Cache-Control', 'public, max-age=3600');

    }// end __invoke()

}// end class

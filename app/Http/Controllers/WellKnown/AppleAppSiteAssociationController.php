<?php

namespace App\Http\Controllers\WellKnown;

use App\Support\AppLinks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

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
            Log::warning('[AASA] Serving 404: '.$this->problem());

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

    /**
     * Which setting leaves the association file with nothing to serve.
     */
    private function problem(): string
    {
        $teamId = config('applinks.team_id');

        if ($teamId === null || $teamId === '') {
            return 'APPLE_TEAM_ID is missing';
        }

        if (! AppLinks::validTeamId($teamId)) {
            return 'APPLE_TEAM_ID is invalid (expected 10 upper-case letters or digits)';
        }

        return 'APPLE_APP_BUNDLE_IDS has no valid bundle id';

    }// end problem()

}// end class

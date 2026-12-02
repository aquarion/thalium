<?php

namespace App\Support;

use Illuminate\Support\Facades\Log;

/**
 * Parsing and validation for the iOS Universal Links association file
 * (see config/applinks.php and AppleAppSiteAssociationController).
 */
class AppLinks
{
    private const TEAM_ID_PATTERN = '/^[A-Z0-9]{10}$/D';

    private const BUNDLE_ID_PATTERN = '/^[A-Za-z0-9]([A-Za-z0-9.-]*[A-Za-z0-9])?$/D';

    /**
     * Turn a comma-separated env value into a list: items trimmed, empty ones dropped.
     *
     * @return list<string>
     */
    public static function parseList(?string $value): array
    {
        if ($value === null) {
            return [];
        }

        return array_values(array_filter(
            array_map('trim', explode(',', $value)),
            fn (string $item): bool => $item !== ''
        ));

    }// end parseList()

    public static function validTeamId(mixed $teamId): bool
    {
        return is_string($teamId) && preg_match(self::TEAM_ID_PATTERN, $teamId) === 1;

    }// end validTeamId()

    public static function validBundleId(mixed $bundleId): bool
    {
        return is_string($bundleId)
            && str_contains($bundleId, '.')
            && preg_match(self::BUNDLE_ID_PATTERN, $bundleId) === 1;

    }// end validBundleId()

    /**
     * The `<team_id>.<bundle_id>` app IDs for the current config, in configured order.
     * Invalid bundle IDs are skipped (and logged). Empty when the team ID is missing or
     * invalid, or no valid bundle ID remains: the caller must then not serve the file.
     *
     * @return list<string>
     */
    public static function appIds(): array
    {
        $teamId = config('applinks.team_id');
        if (! self::validTeamId($teamId)) {
            return [];
        }

        $bundleIds = config('applinks.bundle_ids');
        if (is_string($bundleIds)) {
            $bundleIds = self::parseList($bundleIds);
        }

        $appIds = [];
        foreach ((array) $bundleIds as $bundleId) {
            if (! self::validBundleId($bundleId)) {
                Log::warning('Ignoring invalid iOS bundle ID in APPLE_APP_BUNDLE_IDS: '.(is_scalar($bundleId) ? $bundleId : gettype($bundleId)));

                continue;
            }
            $appIds[] = $teamId.'.'.$bundleId;
        }

        return $appIds;

    }// end appIds()

}// end class

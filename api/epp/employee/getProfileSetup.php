<?php
/*
 * User Profiles page start-up: the profiles for the picker and what a profile can be given.
 * Response: { canEdit, profiles: [{code, label}], catalog, sizes }
 */

require_once __DIR__ . "/profileCommon.php";

try {
    eppProfAccess($empCode);
    apiResponse(true, "OK", [
        'canEdit'  => true,
        'profiles' => eppProfList(),
        'catalog'  => eppProfCatalog(),
        'sizes'    => eppVndTextSizes(['BCS_PROFILES']),
    ]);
} catch (Throwable $e) {
    error_log("getProfileSetup: " . $e->getMessage());
    apiResponse(false, "Unable to load the user profiles page. Please try again.", null, 500);
}

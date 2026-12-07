<?php
/*
 * Users page start-up: the employees for the picker and the select / tick lists.
 * Response: { canEdit, users: [{code, label, status}], options, sizes }
 */

require_once __DIR__ . "/userCommon.php";

try {
    eppUsrAccess($empCode);
    apiResponse(true, "OK", [
        'canEdit' => true,
        'users'   => eppUsrList(),
        'options' => eppUsrOptions(),
        'sizes'   => eppVndTextSizes(['BCS_USERS']),
    ]);
} catch (Throwable $e) {
    error_log("getUserSetup: " . $e->getMessage());
    apiResponse(false, "Unable to load the users page. Please try again.", null, 500);
}

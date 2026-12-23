<?php

require_once __DIR__ . "/../../config/session.php";
require_once __DIR__ . "/../../cors.php";
require_once __DIR__ . "/../../config/db.php";
require_once __DIR__ . "/../../config/validateCsrf.php";   // X-CSRF-Token must match the session
require_once __DIR__ . "/../../config/utils.php";

$sql___func___con = db_eportal();

require_once __DIR__ . "/../../config/functions.php";
require_once __DIR__ . "/../../config/emp_func.php";

header("Content-Type: application/json");

/*
 * Admin (EPT_PROFILES 1) is no longer given or taken away on this page: the people who
 * need it have it. Their Admin rows are kept as they are and Admin sent by the page is
 * ignored. Changing it now needs a deliberate SQL change.
 */
const EA_LOCKED_PROFILE_ID = 1;

/* EPT_SUBMENU.PROG_URL of the Employee Access page: only people who have it in their menu may save. */
const EA_PAGE_ROUTE = 'eportal/employee-access';

try {

    /* ===========================================
       SESSION VALIDATION
    =========================================== */

    $empCode = $_SESSION['emp_code'] ?? '';

    if (empty($empCode)) {
        apiResponse(false, "Unauthorized access.", null, 401);
    }

    /* POST only: validateCsrf.php does not check GET requests. */
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        apiResponse(false, "Invalid request method.", null, 405);
    }

    /* The caller must have the Employee Access page in their own menu. */
    $access = singRec("
        SELECT 1 AS Y FROM DUAL
         WHERE EXISTS (SELECT 1
                         FROM EPT_PROFILE_MENU PM
                         JOIN EPT_EMP_PROFILE EP ON EP.PROFILE_ID = PM.PROFILE_ID
                         JOIN EPT_SUBMENU S ON S.ID = PM.SUB_MENU_ID
                        WHERE EP.EMP_CODE = :emp_code
                          AND LOWER(TRIM(S.PROG_URL)) = :route
                          AND S.STATUS = 'A')
    ", [':emp_code' => $empCode, ':route' => EA_PAGE_ROUTE]);

    if (empty($access['Y'])) {
        apiResponse(false, "You do not have access to Employee Access.", null, 403);
    }

    /* ===========================================
       READ REQUEST
    =========================================== */

    $data = json_decode(file_get_contents("php://input"), true);

    if (!is_array($data)) {
        apiResponse(false, "Invalid request data.");
    }

    /* ===========================================
       SAVE EMPLOYEE PROFILES
    =========================================== */

    startQry();

    foreach ($data as $row) {

        $employeeCode = trim((string)($row['empCode'] ?? ''));
        $profiles = $row['profiles'] ?? [];

        if ($employeeCode === '') {
            continue;
        }

        /* Delete Existing Profiles (Admin stays: see EA_LOCKED_PROFILE_ID) */

        executeQry("
            DELETE FROM EPT_EMP_PROFILE
            WHERE EMP_CODE = :emp_code
              AND PROFILE_ID <> :locked_id
        ", '', '', [':emp_code' => $employeeCode, ':locked_id' => EA_LOCKED_PROFILE_ID]);

        $profiles = is_array($profiles)
            ? array_values(array_unique(array_filter(
                array_map('intval', $profiles),
                fn($id) => $id > 0 && $id !== EA_LOCKED_PROFILE_ID
            )))
            : [];

        /* Insert Selected Profiles */

        if (!empty($profiles) && is_array($profiles)) {

            foreach ($profiles as $profileId) {

                $profileId = (int)$profileId;

                if ($profileId <= 0) {
                    continue;
                }

                executeQry("
                    INSERT INTO EPT_EMP_PROFILE
                    (
                        EMP_CODE,
                        PROFILE_ID
                    )
                    VALUES
                    (
                        :emp_code,
                        :profile_id
                    )
                ", '', '', [':emp_code' => $employeeCode, ':profile_id' => $profileId]);
            }
        }
    }

    if (!endQry()) {
        apiResponse(false, "Unable to save employee profiles. Nothing was changed.", null, 500);
    }

    /* ===========================================
       SUCCESS RESPONSE
    =========================================== */

    apiResponse(true, "Employee profiles saved successfully.");

} catch (Throwable $e) {

    logOracleError(
        [
            "message" => $e->getMessage()
        ],
        "saveEmployeeProfiles.php"
    );

    apiResponse(false, "Unable to save employee profiles.", null, 500 );
}
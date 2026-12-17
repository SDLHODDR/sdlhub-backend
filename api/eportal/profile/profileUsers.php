<?php
/*
 * Profile Maintenance -> Profile Users: add / remove employees of a profile.
 *
 *   GET  ?profileId=N                              active employees NOT yet in the profile (for the picker)
 *   POST {action:"add",    profileId, empCodes:[]} add employees to the profile (already-linked ones are skipped)
 *   POST {action:"remove", profileId, empCode}     remove one employee from this profile only; their other
 *                                                  profiles are kept. Nobody can remove themselves.
 *
 * Only users who can open Profile Maintenance may call it (same check as the masters).
 * EPT_EMP_PROFILE.ID is filled by trigger BI_EPT_EMP_PROFILE.
 */
require_once __DIR__ . "/../masters/mastersCommon.php";

header("Content-Type: application/json");

const PU_MAX_ADD = 200;

try {
    mastersRequireMenu(['eportal/profile-maintenance', 'emp_profile.php'], $empCode);

    $method = $_SERVER['REQUEST_METHOD'];
    $profileId = (int)($method === 'GET' ? ($_GET['profileId'] ?? 0) : ($data['profileId'] ?? 0));
    if ($profileId <= 0) {
        apiResponse(false, "Profile is required.", null, 400);
    }
    $profile = singRec("SELECT PROFILE_ID FROM EPT_PROFILES WHERE PROFILE_ID = :id", [':id' => $profileId]);
    if (empty($profile['PROFILE_ID'])) {
        apiResponse(false, "Profile not found.", null, 404);
    }

    /* ---------- candidates for the picker ---------- */
    if ($method === 'GET') {
        $rows = multiRec("
            SELECT E.EMP_CODE,
                   TRIM(REGEXP_REPLACE(NVL(E.EMP_FNAME,'') || ' ' || NVL(E.EMP_MNAME,'') || ' ' || NVL(E.EMP_LNAME,''), ' +', ' ')) AS EMP_NAME,
                   EPT_GET_DEPT_NAME(HR_GET_DEPTCODE_ID(E.DEPT_CODE)) AS DEPT_NAME
              FROM EPT_BCS_EMPLOYEE E
             WHERE E.STATUS = 'A'
               AND NOT EXISTS (SELECT 1 FROM EPT_EMP_PROFILE P
                                WHERE P.EMP_CODE = E.EMP_CODE AND P.PROFILE_ID = :pid)
             ORDER BY E.EMP_CODE
        ", [':pid' => $profileId]);

        $list = [];
        foreach ($rows ?: [] as $r) {
            $list[] = [
                'empCode'    => $r['EMP_CODE'],
                'empName'    => $r['EMP_NAME'] ?? '',
                'department' => $r['DEPT_NAME'] ?? '',
            ];
        }
        apiResponse(true, "Employees fetched.", $list);
    }

    if ($method !== 'POST') {
        apiResponse(false, "Invalid request method.", null, 405);
    }

    $action = (string)($data['action'] ?? '');

    /* ---------- add ---------- */
    if ($action === 'add') {
        $codes = array_values(array_unique(array_filter(array_map(
            fn($c) => trim((string)$c),
            is_array($data['empCodes'] ?? null) ? $data['empCodes'] : []
        ), fn($c) => $c !== '' && strlen($c) <= 30)));

        if (!$codes) {
            apiResponse(false, "Select at least one employee.", null, 400, ['empCodes' => 'Select at least one employee']);
        }
        if (count($codes) > PU_MAX_ADD) {
            apiResponse(false, "You can add up to " . PU_MAX_ADD . " employees at a time.", null, 400);
        }

        $added = 0;
        $skipped = [];
        startQry();
        foreach ($codes as $code) {
            // only active employees, and only if not already in this profile
            $ok = singRec("
                SELECT 1 AS Y FROM EPT_BCS_EMPLOYEE E
                 WHERE E.EMP_CODE = :code AND E.STATUS = 'A'
                   AND NOT EXISTS (SELECT 1 FROM EPT_EMP_PROFILE P WHERE P.EMP_CODE = :code AND P.PROFILE_ID = :pid)
            ", [':code' => $code, ':pid' => $profileId]);
            if (empty($ok['Y'])) {
                $skipped[] = $code;
                continue;
            }
            executeQry("
                INSERT INTO EPT_EMP_PROFILE (EMP_CODE, PROFILE_ID, CHG_ON, CHG_BY)
                VALUES (:code, :pid, SYSDATE, :chgby)
            ", '', '', [':code' => $code, ':pid' => $profileId, ':chgby' => $empCode]);
            $added++;
        }
        if (!endQry()) {
            apiResponse(false, "Unable to add employees. Please try again.", null, 500);
        }

        $msg = $added === 1 ? "1 employee added to the profile." : "$added employees added to the profile.";
        if ($skipped) {
            $msg .= " " . count($skipped) . " skipped (already in the profile or not active).";
        }
        apiResponse(true, $msg, ['added' => $added, 'skipped' => $skipped]);
    }

    /* ---------- remove ---------- */
    if ($action === 'remove') {
        $code = trim((string)($data['empCode'] ?? ''));
        if ($code === '') {
            apiResponse(false, "Employee is required.", null, 400);
        }
        // An admin removing their own access by mistake could not give it back.
        if ($code === (string)$empCode) {
            apiResponse(false, "You can't remove yourself from a profile. Please ask another admin.", null, 400);
        }
        startQry();
        executeQry("DELETE FROM EPT_EMP_PROFILE WHERE EMP_CODE = :code AND PROFILE_ID = :pid",
            '', '', [':code' => $code, ':pid' => $profileId]);
        if (!endQry()) {
            apiResponse(false, "Unable to remove the employee. Please try again.", null, 500);
        }
        apiResponse(true, "Employee removed from the profile.");
    }

    apiResponse(false, "Invalid action.", null, 400);
} catch (Throwable $e) {
    error_log("profileUsers.php: " . $e->getMessage() . " @" . $e->getLine());
    apiResponse(false, "Unable to process the request.", null, 500);
}

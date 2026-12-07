<?php
/*
 * Changes a holiday's description, or deletes it (old holiday_cal_details.php's Edit / Delete;
 * today's and later holidays only, as before).
 * Request: POST { id, action: 'edit' | 'delete', DESCR (edit) }
 * Response: the group's holidays of that year (as getHolidays).
 */

require_once __DIR__ . "/holidayCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppHolAccess($empCode, true);
    $action = (string)($data['action'] ?? '');
    if (!in_array($action, ['edit', 'delete'], true)) {
        apiResponse(false, "Invalid request.", null, 400);
    }
    $row = eppHolRow(trim((string)($data['id'] ?? '')));
    $binds = [':p_hol_id' => $row['ID']];
    if ($action === 'edit') {
        $errors = [];
        $sizes = eppVndSizes(['BCS_HOLIDAYS'])['BCS_HOLIDAYS'] ?? [];
        $binds[':p_descr'] = eppVndValue($errors, 'DESCR', 'Description', $data['DESCR'] ?? null, $sizes['DESCR'] ?? null, 'text', true);
        eppVndStopOnErrors($errors);
        $binds[':p_chg_by'] = mb_substr($empCode, 0, 10);
        eppTaskExec(
            "UPDATE BCS_HOLIDAYS SET DESCR = :p_descr, CHG_ON = SYSDATE, CHG_BY = :p_chg_by, STATUS = 'A' WHERE ID = :p_hol_id",
            $binds
        );
    } else {
        eppTaskExec("DELETE FROM BCS_HOLIDAYS WHERE ID = :p_hol_id", $binds);
    }
    oci_commit($sql___func___con);

    apiResponse(true, $action === 'edit' ? "Holiday updated." : "Holiday deleted.", eppHolYear($row['HOL_GRP'], (int)$row['Y']));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("updateHoliday: " . $e->getMessage());
    apiResponse(false, "Unable to save. Please try again.", null, 500);
}

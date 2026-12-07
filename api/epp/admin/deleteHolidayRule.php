<?php
/*
 * Deletes a holiday rule (old holiday_sv.php?deleteData).
 * Request: POST { id }
 * Response: { rules } (as getHolidayRuleSetup).
 */

require_once __DIR__ . "/holidayRuleCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppHrlAccess($empCode, true);
    $id = trim((string)($data['id'] ?? ''));
    if (eppHrlYearOf($id) === null) {
        apiResponse(false, "This rule no longer exists. Please reload.", null, 404);
    }
    $binds = [':p_rule_id' => $id];
    eppTaskExec("DELETE FROM " . EPP_HRL_TABLE . " WHERE ID = :p_rule_id", $binds);
    oci_commit($sql___func___con);

    apiResponse(true, "Rule deleted.", ['rules' => eppHrlList()]);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("deleteHolidayRule: " . $e->getMessage());
    apiResponse(false, "Unable to delete. Please try again.", null, 500);
}

<?php
/*
 * BMR Machine Process Map: sets the machine types of a process.
 * Request:  POST { processId, typeIds: [BMTYP_ID] }   (an empty list removes the process's mapping)
 * Response: { list }
 */

require_once __DIR__ . "/bmrProcMapCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppBpmAccess($empCode, true);
    $proc = trim((string)($data['processId'] ?? ''));
    // Only a real list may empty the mapping, never a missing value.
    if (!is_array($data['typeIds'] ?? null)) {
        apiResponse(false, "Please select the machine types.", null, 400, ['typeIds' => "Please select the machine types."]);
    }
    $want = array_values(array_unique(array_map(fn($t) => is_scalar($t) ? trim((string)$t) : '', $data['typeIds'])));

    $found = ctype_digit($proc)
        ? multiRec("SELECT BPROC_DESC FROM BCS_BMR_PROCESSES WHERE BPROC_ID = :p_proc", [':p_proc' => $proc])
        : [];
    if (!$found) {
        apiResponse(false, "Please select the process.", null, 400, ['processId' => "Please select the process."]);
    }
    if (array_diff($want, array_column(eppBpmTypes(), 'value'))) {
        apiResponse(false, "Please select machine types from the list.", null, 400,
            ['typeIds' => "Please select machine types from the list."]);
    }

    $have = array_values(array_unique(array_map(
        fn($r) => trim((string)$r['BMTYP_ID']),
        multiRec("SELECT BMTYP_ID FROM BCS_BMR_PROC_MACH_MAP WHERE BPROC_ID = :p_proc", [':p_proc' => $proc]) ?: []
    )));
    $add = array_diff($want, $have);
    $remove = array_diff($have, $want);
    if (!$add && !$remove) {
        $msg = $have ? "Nothing was changed." : "Please select the machine types.";
        apiResponse(false, $msg, null, 400, ['typeIds' => $msg]);
    }

    foreach ($remove as $type) {
        $b = [':p_proc' => $proc];
        if ($type !== '') {
            $b[':p_type'] = $type;
        }
        eppItemExec(
            "DELETE FROM BCS_BMR_PROC_MACH_MAP WHERE BPROC_ID = :p_proc AND BMTYP_ID " . ($type !== '' ? "= :p_type" : "IS NULL"),
            $b
        );
    }
    foreach ($add as $type) {
        // ID is set by the table's trigger.
        $b = [':p_proc' => $proc, ':p_type' => $type, ':p_user' => mb_substr($empCode, 0, 10)];
        eppItemExec(
            "INSERT INTO BCS_BMR_PROC_MACH_MAP (BPROC_ID, BMTYP_ID, CHG_ON, CHG_BY) VALUES (:p_proc, :p_type, SYSDATE, :p_user)",
            $b
        );
    }
    oci_commit($sql___func___con);

    $name = trim((string)$found[0]['BPROC_DESC']);
    apiResponse(true, $want ? "Machine types of {$name} saved." : "Mapping of {$name} removed.", ['list' => eppBpmList()]);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveBmrProcMap: " . $e->getMessage());
    apiResponse(false, "Unable to save the process map. Please try again.", null, 500);
}

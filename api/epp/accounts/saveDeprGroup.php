<?php
/*
 * Accounts > Asset > Item Group saves.
 *   POST { action: "group", id ('' = new), descr, itemGroup, method, purpose, type }
 *   POST { action: "addRate", id, perc, from, to }        (dates YYYY-MM-DD)
 *   POST { action: "deleteRate", id, rateId }
 * Response: as getDeprGroup for the group.
 */

require_once __DIR__ . "/deprGroupCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppDigAccess($empCode, true);
    $action = (string)($data['action'] ?? '');
    $id = trim((string)($data['id'] ?? ''));
    $grp = null;
    if ($action === 'addRate' || $action === 'deleteRate') {
        $grp = eppDigRow($id);
        if (!$grp) {
            apiResponse(false, "This item group wasn't found.", null, 404);
        }
    }
    switch ($action) {
        case 'group':
            $msg = $id === '' ? "Item group saved." : "Item group updated.";
            $id = eppDigSave($id, $data, $empCode);
            break;
        case 'addRate':
            eppDigAddRate($grp, $data, $empCode);
            $msg = "Rate added.";
            break;
        case 'deleteRate':
            eppDigDeleteRate($grp, trim((string)($data['rateId'] ?? '')), $empCode);
            $msg = "Rate deleted.";
            break;
        default:
            apiResponse(false, "Unknown action.", null, 400);
    }
    oci_commit($sql___func___con);
    apiResponse(true, $msg, eppDigLoad(true, $id));
} catch (Throwable $e) {
    eppAcFail($e, 'saveDeprGroup', "Unable to save. Please try again.");
}

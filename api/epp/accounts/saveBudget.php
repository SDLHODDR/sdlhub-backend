<?php
/*
 * Accounts > Budget > Budget Groups saves.
 *   POST { action: "budget", id ('' = new), descr, from, to, sites [], copyFrom (new only) }
 *   POST { action: "deleteBudget", id }
 *   POST { action: "group", budgetId, id ('' = new), type, ser, descr, seq, parent, formula }
 *   POST { action: "deleteGroup", budgetId, id }
 *   POST { action: "line", budgetId, gid, key ('' = new), acct, cctr, anal, check, refSer [], amounts { YYYYMM: amount } }
 *   POST { action: "deleteLine", budgetId, gid, key }
 *   POST { action: "reprocess", budgetId }       (budget_rebuild: the actuals again)
 * Response: as getBudget for the budget (and group) open.
 */

require_once __DIR__ . "/budgetCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppBdgAccess($empCode, true);
    $action = (string)($data['action'] ?? '');
    $t = fn($k) => trim((string)($data[$k] ?? ''));
    $bud = null;
    if (!in_array($action, ['budget', 'deleteBudget'], true)) {
        $bud = eppBdgRow($t('budgetId'));
        if (!$bud) {
            apiResponse(false, "This budget wasn't found.", null, 404);
        }
    }
    $grp = null;
    if (in_array($action, ['line', 'deleteLine'], true)) {
        foreach (eppBdgGroups($bud['id']) as $g) {
            if ($g['id'] === $t('gid')) {
                $grp = $g;
            }
        }
        if (!$grp) {
            apiResponse(false, "This group isn't in the budget. Please reload.", null, 404);
        }
    }
    $id = $bud['id'] ?? '';
    $gid = $grp['id'] ?? '';
    switch ($action) {
        case 'budget':
            $id = eppBdgSave($t('id'), $data, $empCode);
            $msg = $t('id') === '' ? "Budget saved." : "Budget updated.";
            break;
        case 'deleteBudget':
            eppBdgDelete($t('id'));
            $id = '';
            $msg = "Budget deleted.";
            break;
        case 'group':
            eppBdgSaveGroup($bud, $data, $empCode);
            $msg = $t('id') === '' ? "Group saved." : "Group updated.";
            break;
        case 'deleteGroup':
            eppBdgDeleteGroup($bud, $t('id'));
            $msg = "Group deleted.";
            break;
        case 'line':
            eppBdgSaveLine($bud, $grp, $data, $empCode);
            $msg = $t('key') === '' ? "Account added." : "Account updated.";
            break;
        case 'deleteLine':
            eppBdgDeleteLine($bud, $grp, $t('key'), $empCode);
            $msg = "Account removed.";
            break;
        case 'reprocess':
            eppBdgProc('budget_rebuild', $bud['id']);
            $msg = "Processing done.";
            break;
        default:
            apiResponse(false, "Unknown action.", null, 400);
    }
    oci_commit($sql___func___con);
    apiResponse(true, $msg, eppBdgLoad($empCode, true, $id, $gid));
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("saveBudget: " . $e->getMessage());
    apiResponse(false, "Unable to save. Please try again.", null, 500);
}

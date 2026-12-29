<?php
/*
 * Claims: a claim (or the empty page) with what the page needs.
 * Request:  GET ?id=<BCS_STK_CLAIM.ID>            from the menu (view only)
 *           GET ?task=<BCS_USER_TASKS.ID>         from a claim task (its claim; the step's actions when the task is the user's)
 *           GET ?expired=1[&id=]                      Claims - Expired (menu): closed claims with Expired items, only those
 *                                                 items, step { step: "E", canEditLines } and expAmt
 * Response: { list, claim|null, lines, totals, step|null, storeEmps, transporters, creditNotes, expAmt }
 *   step: { step, canEditLines, canAddItem, canMark, canDelete, canReceipt, canSettle, canReject, action } while the task is open
 *         and the user's, at the claim's step; else null.
 */

require_once __DIR__ . "/claimCommon.php";

try {
    $taskId = trim((string)($_GET['task'] ?? ''));
    $id = trim((string)($_GET['id'] ?? ''));
    $step = null;
    if (!empty($_GET['expired'])) {
        eppClmMenuAccess($empCode, true);
        $loaded = $id !== '' ? eppClmxLoad($id) : null;
        if ($id !== '' && !$loaded) {
            apiResponse(false, "Claim {$id} isn't a closed claim with expired items.", null, 404);
        }
        oci_rollback($sql___func___con);
        apiResponse(true, "OK", [
            'list'   => eppClmxList(),
            'claim'  => $loaded['claim'] ?? null,
            'lines'  => $loaded['lines'] ?? [],
            'totals' => $loaded['totals'] ?? null,
            'expAmt' => $loaded['expAmt'] ?? '0.00',
            'step'   => $loaded ? ['step' => 'E', 'canEditLines' => true] : null,
        ]);
    }
    if ($taskId !== '') {
        $task = eppTaskLoad($taskId, $empCode);
        if (!$task || !in_array($task['group'], eppClmGroups(), true)) {
            apiResponse(false, "This claim task wasn't found.", null, 404);
        }
        if (!eppTaskHasProfile($task['taskTypeId'], $empCode)) {
            eppItemAccess($empCode, EPP_CLM_PROC, EPP_CLM_SCREEN);
        }
        $id = $task['tranCode'];
        $c = eppClmRow($id);
        if (!$c) {
            apiResponse(false, "Claim {$id} no longer exists.", null, 404);
        }
        $st = eppSoT($c['ST']);
        if ($task['status'] === 'O' && $task['canDecide'] && (EPP_CLM_TASKS[$st] ?? '') === $task['group']) {
            $step = eppClmStepInfo($st);
        }
        $list = [];
    } else {
        eppItemAccess($empCode, EPP_CLM_PROC, EPP_CLM_SCREEN);
        $list = eppClmList();
        $c = $id !== '' ? eppClmRow($id) : null;
        if ($id !== '' && !$c) {
            apiResponse(false, "Claim {$id} wasn't found.", null, 404);
        }
    }
    $loaded = $c ? eppClmLoad((string)$c['ID']) : null;
    $s = $step['step'] ?? '';
    oci_rollback($sql___func___con);
    apiResponse(true, "OK", [
        'list'         => $list,
        'claim'        => $loaded['claim'] ?? null,
        'lines'        => $loaded['lines'] ?? [],
        'totals'       => $loaded['totals'] ?? null,
        'step'         => $step,
        'storeEmps'    => $s === 'N' ? eppClmStoreEmps() : [],
        'transporters' => $s === 'T' ? eppClmTransporters() : [],
        'creditNotes'  => $s === 'C' ? eppClmCreditNotes($c) : [],
    ]);
} catch (Throwable $e) {
    error_log("getClaim: " . $e->getMessage());
    apiResponse(false, "Unable to load the claim. Please try again.", null, 500);
}

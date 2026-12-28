<?php
/*
 * Accounts > Receipt > Receipt: save, Bill Details, Send For Authorization.
 * Request:  POST { action: "save", id ('' = new), date, cust, mode, custBank, bank, acct, cctr, refNo, refDate, amount,
 *                  anal, divsn, remarks, rndAcct, rnd }
 *           POST { action: "bills", id, bills: { <bill key>: amount } }   (the ticked bills)
 *           POST { action: "send", id }
 * Response: as getReceipt.php ?id=
 */

require_once __DIR__ . "/receiptCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppItemAccess($empCode, EPP_RCP_PROC, EPP_RCP_SCREEN, null, true);
    $ctx = eppVchContext();
    $action = trim((string)($data['action'] ?? ''));
    $id = trim((string)($data['id'] ?? ''));
    $rcp = null;
    if ($id !== '') {
        $lock = [':p_id' => $id, ':p_site' => $ctx['site']];
        if (eppTaskExec("UPDATE BCS_RECEIPT SET STATUS = STATUS WHERE TRAN_ID = :p_id AND SITE_CODE = :p_site", $lock) !== 1) {
            eppRcpFail("Receipt {$id} wasn't found at your site.", [], 404);
        }
        $rcp = eppRcpRow($id, $ctx['site']);
    }
    if ($action === 'save') {
        $id = eppRcpSave($rcp, $data, $ctx, $empCode);
        $message = $rcp ? "Receipt {$id} saved." : "Receipt {$id} added.";
    } elseif ($rcp && $action === 'bills') {
        // Bills can't be on two unauthorized receipts: one Bill Details save at a time.
        $none = [];
        eppTaskExec("LOCK TABLE BCS_RECEIPT_DETAILS IN EXCLUSIVE MODE", $none);
        eppRcpSaveBills($rcp, is_array($data['bills'] ?? null) ? $data['bills'] : [], $ctx);
        $message = "Bill details saved.";
    } elseif ($rcp && $action === 'send') {
        eppRcpSend($rcp, $empCode);
        $message = "Receipt {$id} sent for authorization.";
    } else {
        eppRcpFail("Invalid request.");
    }
    eppTsCommit();
    apiResponse(true, $message, eppRcpLoad($ctx, eppRcpRow($id, $ctx['site']), true));
} catch (Throwable $e) {
    eppAcFail($e, "saveReceipt", "Unable to save the receipt. Please try again.");
}

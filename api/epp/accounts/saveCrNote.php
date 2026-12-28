<?php
/*
 * Accounts > Receipt > Misc Credit Note / Misc Debit Note: save (with an optional document), Add Details, delete a
 * line, the bills adjusted (Invoice, credit notes only), Send For Authorization. Every request: kind=C (default) | D.
 * Request:  POST multipart { action: "save", id ('' = new), date, cust, divsn, acct, cctr, remarks, document? }
 *           POST { action: "line", id, acct, cctr, anal, amount }
 *           POST { action: "deleteLine", id, lineId }
 *           POST { action: "bills", id, bills: {<receivable TRAN_ID>: amount} }
 *           POST { action: "send", id }
 * Response: as getCrNote.php ?id=
 */

require_once __DIR__ . "/crNoteCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

$stored = '';
try {
    $in = !empty($_POST) ? $_POST : $data;
    $kd = eppCrnKind($in['kind'] ?? '');
    eppItemAccess($empCode, $kd['proc'], $kd['screen'], null, true);
    $ctx = eppVchContext();
    $action = trim((string)($in['action'] ?? ''));
    $id = trim((string)($in['id'] ?? ''));
    $crn = null;
    if ($id !== '') {
        $lock = [':p_id' => $id, ':p_site' => $ctx['site'], ':p_ser' => $kd['ser']];
        if (eppTaskExec("UPDATE BCS_MISC_DRCR_RCP SET CONFIRMED = CONFIRMED WHERE TRAN_ID = :p_id AND SITE_CODE = :p_site AND TRAN_SER = :p_ser", $lock) !== 1) {
            eppRcpFail("{$kd['name']} {$id} wasn't found at your site.", [], 404);
        }
        $crn = eppCrnRow($id, $ctx['site'], $kd);
    }
    $oldDocs = [];
    if ($action === 'save') {
        $doc = eppVchDocument();
        $id = eppCrnSave($kd, $crn, $in, $ctx, $empCode);
        if ($doc) {
            [$stored, $oldDocs] = eppCrnStoreDoc($kd, $id, $doc, $empCode);
        }
        $message = $crn ? "{$kd['name']} {$id} saved." : "{$kd['name']} {$id} added. Now add its details.";
    } elseif ($crn && $action === 'line') {
        eppCrnAddLine($crn, $in);
        $message = "Detail added.";
    } elseif ($crn && $action === 'deleteLine') {
        eppCrnDeleteLine($crn, trim((string)($in['lineId'] ?? '')));
        $message = "Detail deleted.";
    } elseif ($crn && $action === 'bills') {
        eppCrnSaveBills($crn, is_array($in['bills'] ?? null) ? $in['bills'] : [], $ctx, $empCode);
        $message = "Invoice adjustments saved.";
    } elseif ($crn && $action === 'send') {
        eppCrnSend($crn, $empCode);
        $message = "{$kd['name']} {$id} sent for authorization.";
    } else {
        eppRcpFail("Invalid request.");
    }
    eppTsCommit();
    if ($oldDocs) {
        eppUploadDelete($oldDocs); // only files this server stored
    }
    apiResponse(true, $message, eppCrnLoad($ctx, $kd, eppCrnRow($id, $ctx['site'], $kd), true));
} catch (Throwable $e) {
    if ($stored !== '') {
        eppUploadDelete([$stored]);
    }
    eppAcFail($e, "saveCrNote", "Unable to save the note. Please try again.");
}

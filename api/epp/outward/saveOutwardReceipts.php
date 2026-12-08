<?php
/*
 * Outward: Receipt tab save, the delivery status and receipt number of several outwards.
 * Request:  POST { rows: [{ id, dlvStatus (P / D / N), receiptNo }] }   (only the changed rows)
 * Response: { rows: [record] } the outwards as saved; errors keyed "<id>.receiptNo".
 * The old page marked every listed outward as delivered; here each keeps the status chosen.
 */

require_once __DIR__ . "/outwardCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}
[$site] = eppOutContext();
$in = is_array($data['rows'] ?? null) ? $data['rows'] : [];
if (!$in || count($in) > 1000) {
    apiResponse(false, "There is nothing to save.", null, 400);
}
$statuses = array_column(EPP_OUT_STATUSES, 'value');
$rows = [];
$errors = [];
foreach ($in as $r) {
    $id = trim((string)($r['id'] ?? ''));
    $st = (string)($r['dlvStatus'] ?? '');
    $rcpt = eppOutText($r['receiptNo'] ?? '');
    if ($id === '' || !ctype_digit($id) || !in_array($st, $statuses, true)) {
        apiResponse(false, "Invalid request.", null, 400);
    }
    if (mb_strlen($rcpt) > EPP_OUT_MAX['receiptNo']) {
        $errors["{$id}.receiptNo"] = "At most " . EPP_OUT_MAX['receiptNo'] . " characters.";
    }
    $rows[$id] = ['st' => $st, 'rcpt' => $rcpt];
}
if ($errors) {
    apiResponse(false, "Please correct the receipt numbers shown.", null, 400, $errors);
}

try {
    $by = mb_substr(mb_strtoupper($empCode), 0, 10);
    foreach ($rows as $id => $r) {
        $b = [':p_id' => (string)$id, ':p_st' => $r['st'], ':p_rcpt' => $r['rcpt'] === '' ? null : $r['rcpt'], ':p_by' => $by, ':p_site' => $site];
        $n = eppItemExec(
            "UPDATE BCS_OUTWARD SET DLV_STATUS = :p_st, RECPT_NO = :p_rcpt, CHG_ON = SYSDATE, CHG_BY = :p_by
              WHERE ID = TO_NUMBER(:p_id) AND STATUS = 'A' AND SITE_CODE = :p_site",
            $b
        );
        if ($n !== 1) {
            eppOutFail("An outward is no longer there. Please reload.", [], 409);
        }
    }
    oci_commit($sql___func___con);
    $saved = array_values(array_filter(array_map(fn($id) => eppOutGet((string)$id, $site), array_keys($rows))));
    apiResponse(true, count($rows) === 1 ? "Receipt saved." : count($rows) . " receipts saved.", ['rows' => $saved]);
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("saveOutwardReceipts: " . $e->getMessage());
    apiResponse(false, "Unable to save the receipts. Nothing was changed.", null, 500);
}

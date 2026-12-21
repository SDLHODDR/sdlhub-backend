<?php
/*
 * SO Despatch actions on a New despatch:
 *   POST { action: "declarations", id, ids: [DECL_ID] }   the S-INV declarations printed on the invoice (the ticked ones)
 *   POST { action: "send", id }                           Send For Authorization (task "sales_despatch", "CUSTOMER - Rs.x"),
 *                                                         not for a proforma; needs lots
 * Response: the despatch, as getDespatch.php's { desp, summary, declarations }
 *
 * Send, as the old page: the despatch goes to T, lines without a lot are dropped and BCS_DESPATCH_LOG keeps one row of
 * each repeated entry. The task is dated with the despatch date.
 */

require_once __DIR__ . "/despCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppSdpAccess($empCode, true);
    $site = eppPoSite();
    $action = (string)($data['action'] ?? '');
    $id = mb_strtoupper(trim((string)($data['id'] ?? '')));
    $d = eppSdpEditable($id, $site);
    eppSdpLock($id);

    if ($action === 'declarations') {
        $ids = array_values(array_unique(array_filter(array_map(fn($x) => trim((string)$x), (array)($data['ids'] ?? [])), 'ctype_digit')));
        $current = [];
        foreach (eppSdpDeclarations($id, $site, true) as $x) {
            $current[$x['id']] = $x['descr'];
        }
        foreach ($ids as $x) {
            if (!isset($current[$x])) {
                apiResponse(false, "A declaration is no longer active. Please reload the tab.", null, 400);
            }
        }
        $b = [':p_id' => $id];
        eppTaskExec("DELETE FROM BCS_TRAN_DECLARATION WHERE TRAN_ID = :p_id", $b);
        foreach ($ids as $x) {
            $ib = [':p_id' => $id, ':p_descr' => $current[$x], ':p_decl' => $x];
            eppTaskExec("INSERT INTO BCS_TRAN_DECLARATION (TRAN_ID, DESCR, DECL_ID) VALUES (:p_id, :p_descr, TO_NUMBER(:p_decl))", $ib);
        }
        oci_commit($sql___func___con);
        apiResponse(true, "Declarations saved.", eppSdpLoad($id, true));
    }

    if ($action === 'send') {
        $loaded = eppSdpLoad($id, true);
        if (eppSdpIsProforma($d)) {
            apiResponse(false, "A proforma isn't sent for authorization. Turn it into an invoice first.", $loaded, 409);
        }
        if (!$loaded['desp']['canSend']) {
            apiResponse(false, "Please save the despatch details first.", $loaded, 409);
        }
        if (eppSoT($d['SO_ST']) !== 'O') {
            apiResponse(false, "Sale order " . eppSoT($d['SORD_NO']) . " is no longer open.", $loaded, 409);
        }
        require_once __DIR__ . "/despPost.php";
        $tot = round((float)eppPoNumText($d['TOT_TXT'] ?? ''), 0);
        eppSdpRaiseTask(EPP_SDP_TASK, $id, eppSoT($d['CUST_NAME']) . ' - Rs.' . number_format($tot, 2, '.', ''), $site, '', (string)$d['DESP_ISO'], $empCode);
        foreach ([
            "UPDATE BCS_SO_DESPATCH SET STATUS = 'T', CHG_ON = SYSDATE WHERE DESP_ID = :p_id",
            "DELETE FROM BCS_DESPATCH_DETAILS WHERE DESP_ID = :p_id AND LOT_NO IS NULL AND LINE_TYPE = 'C'",
            "DELETE FROM BCS_DESPATCH_LOG L
              WHERE L.DESP_ID = :p_id
                AND L.ID <> (SELECT MIN(X.ID) FROM BCS_DESPATCH_LOG X
                              WHERE X.DESP_ID = L.DESP_ID AND DECODE(X.SODET_ID, L.SODET_ID, 1, 0) = 1
                                AND DECODE(X.ITEM_CODE, L.ITEM_CODE, 1, 0) = 1 AND DECODE(X.LOT_NO, L.LOT_NO, 1, 0) = 1
                                AND DECODE(X.BIN_NO, L.BIN_NO, 1, 0) = 1 AND DECODE(X.LOC_CODE, L.LOC_CODE, 1, 0) = 1
                                AND DECODE(X.QUANTITY, L.QUANTITY, 1, 0) = 1)",
        ] as $sql) {
            $b = [':p_id' => $id];
            eppTaskExec($sql, $b);
        }
        oci_commit($sql___func___con);
        apiResponse(true, "Despatch {$id} sent for authorization.", eppSdpLoad($id));
    }

    apiResponse(false, "Unknown action.", null, 400);
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("despAction: " . $e->getMessage());
    apiResponse(false, "Unable to complete the action. Please try again.", null, 500);
}

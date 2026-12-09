<?php
/*
 * Purchase Order actions:
 *   POST { action: "deleteLine", po, lineId }       a line (with its tax rows and specifications)      New order
 *   POST { action: "addTerm", po, code?, descr }     a term (picked from Purchase Terms, or typed)      New order
 *   POST { action: "deleteTerm", po, id }            a term (not the site's declarations)               New order
 *   POST { action: "send", po }                      Send For Authorization (task "purc_order"); needs lines and terms
 *   POST { action: "reopen", po, remarks }           an Authorized order with no receipt back to New (its task closed
 *                                                    with the reason, as before)
 * Response: the order, as getPurchaseOrder.php's { po, lines, terms }
 */

require_once __DIR__ . "/poCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppPoAccess($empCode, true);
    $site = eppPoSite();
    $action = (string)($data['action'] ?? '');
    $poNo = mb_strtoupper(trim((string)($data['po'] ?? '')));
    $by = mb_substr(mb_strtoupper($empCode), 0, 10);

    if ($action === 'reopen') {
        $po = eppPoRow($poNo);
        if (!$po || trim((string)$po['SITE_CODE_ORD']) !== $site) {
            apiResponse(false, "This purchase order wasn't found for the chosen company.", null, 404);
        }
        if ($po['STATUS'] !== 'O') {
            apiResponse(false, "Only an authorized purchase order can be re-opened.", null, 409);
        }
        if ((int)$po['RCPT'] > 0) {
            apiResponse(false, "Goods have been received against this purchase order; it can't be re-opened.", null, 409);
        }
        $rem = mb_strtoupper(eppPoText($data['remarks'] ?? ''));
        if ($rem === '') {
            apiResponse(false, "Please enter the reason for re-opening.", null, 400, ['remarks' => "Please enter the reason for re-opening."]);
        }
        $rem = mb_substr('PO RE-OPENED ' . $rem, 0, 200);
        eppPoLock($poNo);
        $master = eppTaskMaster(EPP_PO_TASK);
        if ($master) {
            $t = multiRec(
                "SELECT MAX(ID) AS ID FROM BCS_USER_TASKS WHERE TASK_ID = :p_tid AND TRAN_CODE = :p_po AND SITE_CODE = :p_site",
                [':p_tid' => $master['ID'], ':p_po' => $poNo, ':p_site' => $site]
            )[0]['ID'] ?? '';
            if ((string)$t !== '') {
                $tb = [':p_rem' => $rem, ':p_by' => $by, ':p_id' => (string)$t];
                eppTaskExec("UPDATE BCS_USER_TASKS SET STATUS = 'X', REMARKS = :p_rem, AUTH_BY = :p_by, AUTH_ON = SYSDATE WHERE ID = TO_NUMBER(:p_id)", $tb);
                eppTaskLog((string)$t, (string)$master['ID'], $poNo, $site, 'X', $rem, $empCode);
            }
        }
        $b = [':p_po' => $poNo];
        eppTaskExec("UPDATE BCS_PURCHASE_ORDER SET CONFIRMED = 'N', STATUS = 'N', STATUS_DATE = SYSDATE WHERE PURC_ORDER = :p_po", $b);
        oci_commit($sql___func___con);
        apiResponse(true, "Purchase order {$poNo} re-opened.", eppPoLoad($poNo));
    }

    $po = eppPoEditable($poNo, $site);
    eppPoLock($poNo);

    if ($action === 'deleteLine') {
        $id = trim((string)($data['lineId'] ?? ''));
        $det = ctype_digit($id) ? (multiRec(
            "SELECT ITEM_CODE FROM BCS_PO_DETAILS WHERE ID = TO_NUMBER(:p_id) AND PURC_ORDER = :p_po",
            [':p_id' => $id, ':p_po' => $poNo]
        )[0] ?? null) : null;
        if (!$det) {
            apiResponse(false, "This line is no longer on the order.", eppPoLoad($poNo), 409);
        }
        $item = trim((string)$det['ITEM_CODE']);
        $b = [':p_po' => $poNo, ':p_item' => $item];
        eppTaskExec("DELETE FROM BCS_TAX_TRAN WHERE TRAN_ID = :p_po AND ITEM_CODE = :p_item", $b);
        $sb = [':p_po' => $poNo, ':p_item' => $item, ':p_id' => $id];
        eppTaskExec("DELETE FROM BCS_PO_ITEM_SPECS WHERE PURC_ORDER = :p_po AND ITEM_CODE = :p_item AND NVL(DET_ID, TO_NUMBER(:p_id)) = TO_NUMBER(:p_id)", $sb);
        $db = [':p_id' => $id];
        eppTaskExec("DELETE FROM BCS_PO_DETAILS WHERE ID = TO_NUMBER(:p_id)", $db);
        eppPoUpdateTotals($poNo);
        $msg = "Item {$item} deleted.";
    } elseif ($action === 'addTerm') {
        $code = mb_strtoupper(eppPoText($data['code'] ?? ''));
        $descr = eppPoText($data['descr'] ?? '');
        $max = eppPoSize('BCS_PO_TERMS', 'DESCR', 500);
        if ($descr === '') {
            apiResponse(false, "Please pick or type the term.", null, 400, ['descr' => "Please pick or type the term."]);
        }
        if (mb_strlen($descr) > $max) {
            apiResponse(false, "A term can be at most {$max} characters.", null, 400, ['descr' => "A term can be at most {$max} characters."]);
        }
        if ($code !== '' && !in_array($code, array_column(eppPoTermOptions(), 'value'), true)) {
            $code = '';
        }
        $b = [':p_po' => $poNo, ':p_code' => $code === '' ? null : $code, ':p_descr' => $descr];
        eppTaskExec("INSERT INTO BCS_PO_TERMS (PURC_ORDER, TERM_CODE, DESCR) VALUES (:p_po, :p_code, :p_descr)", $b);
        $msg = "Term added.";
    } elseif ($action === 'deleteTerm') {
        $id = trim((string)($data['id'] ?? ''));
        $b = [':p_po' => $poNo, ':p_id' => $id];
        if (!ctype_digit($id) || eppTaskExec("DELETE FROM BCS_PO_TERMS WHERE ID = TO_NUMBER(:p_id) AND PURC_ORDER = :p_po", $b) < 1) {
            apiResponse(false, "This term is no longer on the order.", eppPoLoad($poNo), 409);
        }
        $msg = "Term deleted.";
    } elseif ($action === 'send') {
        $loaded = eppPoLoad($poNo);
        if (!$loaded['lines']) {
            apiResponse(false, "Please add the order's items first.", null, 400);
        }
        if (!$loaded['terms']) {
            apiResponse(false, "Please add the order's terms first.", null, 400);
        }
        $desc = trim((string)$po['SUPP_CODE']) . ' - ' . trim((string)$po['SUPP_NAME']);
        if (eppTaskRaise(EPP_PO_TASK, $poNo, $desc, $empCode) === null) {
            apiResponse(false, "The \"purc_order\" task isn't set up (BCS_TASK_MASTER). Please contact the administrator.", null, 400);
        }
        $b = [':p_po' => $poNo];
        eppTaskExec("UPDATE BCS_PURCHASE_ORDER SET STATUS = 'T', STATUS_DATE = SYSDATE WHERE PURC_ORDER = :p_po", $b);
        $msg = "Purchase order {$poNo} sent for authorization.";
    } else {
        apiResponse(false, "Invalid action.", null, 400);
    }
    oci_commit($sql___func___con);
    apiResponse(true, $msg, eppPoLoad($poNo));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("poAction: " . $e->getMessage());
    apiResponse(false, "Unable to save. Please try again.", null, 500);
}

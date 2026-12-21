<?php
/*
 * Sales Order actions:
 *   POST { action: "deleteLine", so, lineId }   a line and its split                                   New order
 *   POST { action: "deleteAll", so }            every line                                             New order
 *   POST { action: "send", so }                 Send For Authorization (task "soposo"); needs lines with tax environments
 *   POST { action: "reopen", so, remarks }      an Authorized order with no despatch (nor on the order made from it) back
 *                                               to New: its task closed with the reason, the S4 order total taken off
 *   POST { action: "copy", so }                 an order whose proforma despatch was cancelled, copied to a new New order
 *                                               (QUOT_NO = this one), once
 * Response: the order, as getSalesOrder.php's { so, lines } (copy: the new order)
 */

require_once __DIR__ . "/soCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppSoAccess($empCode, true);
    $site = eppPoSite();
    $action = (string)($data['action'] ?? '');
    $soNo = mb_strtoupper(trim((string)($data['so'] ?? '')));
    $by = eppSoBy($empCode);

    if ($action === 'reopen' || $action === 'copy') {
        $so = eppSoRow($soNo);
        if (!$so || eppSoT($so['SITE_CODE']) !== $site) {
            apiResponse(false, "This sale order wasn't found for the chosen company.", null, 404);
        }
        $loaded = eppSoLoad($soNo);
        if ($action === 'reopen') {
            if (!$loaded['so']['canReopen']) {
                apiResponse(false, $so['ST'] !== 'O' ? "Only an authorized sale order can be re-opened."
                    : "A despatch has been made against this order (or the order made from it); it can't be re-opened.", $loaded, 409);
            }
            $rem = mb_strtoupper(eppSoT($data['remarks'] ?? ''));
            if ($rem === '') {
                apiResponse(false, "Please enter the reason for re-opening.", null, 400, ['remarks' => "Please enter the reason for re-opening."]);
            }
            $rem = mb_substr('SO RE-OPENED ' . $rem, 0, 200);
            eppSoLock($soNo);
            $master = eppTaskMaster(EPP_SO_TASK);
            if ($master) {
                foreach (multiRec(
                    "SELECT ID FROM BCS_USER_TASKS WHERE TASK_ID = :p_tid AND TRAN_CODE = :p_so AND STATUS = 'C'",
                    [':p_tid' => $master['ID'], ':p_so' => $soNo]
                ) ?: [] as $t) {
                    $tb = [':p_rem' => $rem, ':p_id' => (string)$t['ID']];
                    eppTaskExec("UPDATE BCS_USER_TASKS SET STATUS = 'X', REMARKS = :p_rem WHERE ID = TO_NUMBER(:p_id)", $tb);
                    eppTaskLog((string)$t['ID'], (string)$master['ID'], $soNo, $site, 'X', $rem, $empCode);
                }
            }
            $b = [':p_so' => $soNo];
            eppTaskExec("UPDATE BCS_SALES_ORDER SET CONFIRMED = 'N', CONF_DATE = SYSDATE, STATUS = 'N', STATUS_DATE = SYSDATE WHERE SALE_ORDER = :p_so", $b);
            eppSoS4($soNo, -1);
            oci_commit($sql___func___con);
            apiResponse(true, "Sale order {$soNo} re-opened.", eppSoLoad($soNo));
        }
        if (!$loaded['so']['canCopy']) {
            apiResponse(false, "Only an order whose proforma despatch was cancelled can be copied, once.", $loaded, 409);
        }
        $cat = eppSoT($so['ORDER_CAT']);
        try {
            $newNo = eppSoTranId($site, $cat === 'SP' ? 'SO' : $cat);
        } catch (RuntimeException $e) {
            error_log("soAction copy: " . $e->getMessage());
            apiResponse(false, "Unable to generate the sale order number for {$site}. Please check its number series set-up.", null, 500);
        }
        $cols = "ORDER_TYPE, ORDER_DATE, CUST_CODE, CUST_CODE_DLV, CUST_CODE_BIL, ITEM_SER, CUST_PORD, PORD_DATE, TAX_CLASS, TAX_CHAP, TAX_ENV,
                 PRICE_LIST, PL_DATE, CR_TERM, SITE_CODE, CURR_CODE, EXCH_RATE, DUE_DATE, REMARKS, DLV_ADD1, DLV_ADD2, DLV_ADD3, DLV_CITY,
                 STATE_CODE_DLV, COUNT_CODE_DLV, DLV_PIN, STAN_CODE, PART_QTY, ORD_AMT, TAX_AMT, TOT_AMT, DLV_TERM, FRT_AMT, CURR_CODE_FRT,
                 EXCH_RATE_FRT, ALLOC_FLAG, FRT_TERM, CONTRACT_NO, EMP_CODE_ORD, USER_ID_AUTH, AMD_NO_LAST, ORDER_MODE, PURC_ORDER,
                 SHIP_STATUS, DLV_TO, TOT_ORD_VALUE, SITE_CODE_SHIP, PRICE_LIST_CLG, TERR_CODE, ORDER_CAT, DLV_TELE1, DLV_TELE2, DLV_TELE3,
                 DLV_EMAIL, DIVSN, BILL_ADD1, BILL_ADD2, BILL_ADD3, BILL_EMAIL, BILL_PIN, BILL_TELE1, BILL_TELE2, BILL_TELE3, BILL_CITY, DISC_FLAG";
        $b = [':p_new' => $newNo, ':p_so' => $soNo, ':p_by' => $by];
        eppTaskExec(
            "INSERT INTO BCS_SALES_ORDER (SALE_ORDER, QUOT_NO, CONFIRMED, STATUS, CHG_ON, CHG_BY, {$cols})
             SELECT :p_new, SALE_ORDER, 'N', 'N', SYSDATE, :p_by, {$cols} FROM BCS_SALES_ORDER WHERE SALE_ORDER = :p_so",
            $b
        );
        foreach (multiRec("SELECT ID FROM BCS_SO_DETAILS WHERE SALE_ORDER = :p_so ORDER BY ID", [':p_so' => $soNo]) ?: [] as $d) {
            $db = [':p_new' => $newNo, ':p_site' => $site, ':p_by' => $by, ':p_id' => (string)$d['ID']];
            eppTaskExec(
                "INSERT INTO BCS_SO_DETAILS (SALE_ORDER, LINE_NO, SITE_CODE, ITEM_FLG, QUANTITY, UNIT, RATE, DISCOUNT, TAX_AMT, TAX_CLASS,
                                             TAX_CHAP, TAX_ENV, NET_AMT, REMARKS, STATUS, STATUS_DATE, UNIT_RATE, CONV_QTY_STDUOM,
                                             CONV_RTUOM_STDUOM, UNIT_STD, QUANTITY_STDUOM, RATE_STDUOM, NO_ART, PACK_CODE, SPEC_REF, ITEM_CODE,
                                             PACK_QTY, MIN_SHELF_LIFE, ITEM_SER, PACK_INSTR, FREE_GOODS, RATE_CLG, ORD_VALUE, ITEM_SER_PROM,
                                             OVER_SHIP_PERC, SCHEME_CODE, CHG_ON, CHG_BY)
                 SELECT :p_new, LINE_NO, :p_site, ITEM_FLG, QUANTITY, UNIT, RATE, DISCOUNT, TAX_AMT, TAX_CLASS,
                        TAX_CHAP, TAX_ENV, NET_AMT, REMARKS, 'O', SYSDATE, UNIT_RATE, CONV_QTY_STDUOM,
                        CONV_RTUOM_STDUOM, UNIT_STD, QUANTITY_STDUOM, RATE_STDUOM, NO_ART, PACK_CODE, SPEC_REF, ITEM_CODE,
                        PACK_QTY, MIN_SHELF_LIFE, ITEM_SER, PACK_INSTR, FREE_GOODS, RATE_CLG, ORD_VALUE, ITEM_SER_PROM,
                        OVER_SHIP_PERC, SCHEME_CODE, SYSDATE, :p_by
                   FROM BCS_SO_DETAILS WHERE ID = TO_NUMBER(:p_id)",
                $db
            );
            // INSERT ... SELECT can't return the new ID: the new order's latest line (no one else writes to it yet).
            $newId = (string)(multiRec("SELECT TO_CHAR(MAX(ID)) AS ID FROM BCS_SO_DETAILS WHERE SALE_ORDER = :p_new", [':p_new' => $newNo])[0]['ID'] ?? '');
            $ib = [':p_new' => $newNo, ':p_site' => $site, ':p_ref' => $newId, ':p_so' => $soNo, ':p_old' => (string)$d['ID']];
            eppTaskExec(
                "INSERT INTO BCS_SO_ITEMS (SALE_ORDER, SITE_CODE, SCHEME_CODE, ITEM_FLAG, ITEM_CODE, ITEM_REF, QUANTITY, UNIT, NATURE)
                 SELECT :p_new, :p_site, SCHEME_CODE, ITEM_FLAG, ITEM_CODE, TO_NUMBER(:p_ref), QUANTITY, UNIT, NATURE
                   FROM BCS_SO_ITEMS WHERE SALE_ORDER = :p_so AND ITEM_REF = TO_NUMBER(:p_old)",
                $ib
            );
        }
        oci_commit($sql___func___con);
        apiResponse(true, "Sale order {$soNo} copied to {$newNo}.", eppSoLoad($newNo));
    }

    $so = eppSoEditable($soNo, $site);
    eppSoLock($soNo);

    if ($action === 'deleteLine') {
        $id = trim((string)($data['lineId'] ?? ''));
        $b = [':p_id' => $id, ':p_so' => $soNo];
        if (!ctype_digit($id) || eppTaskExec("DELETE FROM BCS_SO_DETAILS WHERE ID = TO_NUMBER(:p_id) AND SALE_ORDER = :p_so", $b) < 1) {
            apiResponse(false, "This line is no longer on the order.", eppSoLoad($soNo), 409);
        }
        $ib = [':p_id' => $id, ':p_so' => $soNo];
        eppTaskExec("DELETE FROM BCS_SO_ITEMS WHERE ITEM_REF = TO_NUMBER(:p_id) AND SALE_ORDER = :p_so", $ib);
        $msg = "Item deleted.";
    } elseif ($action === 'deleteAll') {
        foreach (['BCS_SO_ITEMS', 'BCS_SO_DETAILS'] as $t) {
            $b = [':p_so' => $soNo];
            eppTaskExec("DELETE FROM {$t} WHERE SALE_ORDER = :p_so", $b);
        }
        $msg = "All items deleted.";
    } elseif ($action === 'send') {
        $loaded = eppSoLoad($soNo);
        if (!$loaded['lines']) {
            apiResponse(false, "Please add the order's items first.", null, 400);
        }
        $noEnv = array_column(array_filter($loaded['lines'], fn($l) => $l['taxEnv'] === ''), 'itemCode');
        if ($noEnv) {
            apiResponse(false, "Please set the tax environment of " . implode(', ', $noEnv) . " first.", null, 400);
        }
        $desc = eppSoT($so['CUST_CODE']) . ' - ' . eppSoT($so['CUST_NAME']) . ' - Rs.'
            . number_format(array_sum(array_map(fn($l) => (float)$l['amount'], $loaded['lines'])), 2, '.', '');
        if (eppTaskRaise(EPP_SO_TASK, $soNo, $desc, $empCode) === null) {
            apiResponse(false, "The \"soposo\" task isn't set up (BCS_TASK_MASTER). Please contact the administrator.", null, 400);
        }
        $b = [':p_so' => $soNo];
        eppTaskExec("UPDATE BCS_SALES_ORDER SET STATUS = 'T', STATUS_DATE = SYSDATE WHERE SALE_ORDER = :p_so", $b);
        $msg = "Sale order {$soNo} sent for authorization.";
    } else {
        apiResponse(false, "Invalid action.", null, 400);
    }
    oci_commit($sql___func___con);
    apiResponse(true, $msg, eppSoLoad($soNo));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("soAction: " . $e->getMessage());
    apiResponse(false, "Unable to save. Please try again.", null, 500);
}

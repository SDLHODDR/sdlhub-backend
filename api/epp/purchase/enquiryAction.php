<?php
/*
 * Enquiry actions on a New enquiry:
 *   POST { action: "deleteItem", enq, itemCode }   the item (and its indent links); suppliers left with
 *                                                  none of the enquiry's items are taken off too
 *   POST { action: "deleteSupp", enq, id }         a supplier
 *   POST { action: "send", enq }                   Send For Authorization (task "enquiry"): needs items,
 *                                                  and a supplier for every item
 * Response: the enquiry, as getEnquiry.php's { enquiry, items, suppliers }
 */

require_once __DIR__ . "/enquiryCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppEnqAccess($empCode, true);
    $site = eppEnqSite();
    $action = (string)($data['action'] ?? '');
    $enqNo = mb_strtoupper(trim((string)($data['enq'] ?? '')));
    $enq = eppEnqEditable($enqNo, $site);

    if ($action === 'deleteItem') {
        $code = mb_strtoupper(trim((string)($data['itemCode'] ?? '')));
        eppEnqLock($enqNo);
        $b = [':p_enq' => $enqNo, ':p_item' => $code];
        if (eppTaskExec("DELETE FROM BCS_ENQUIRY_DETAILS WHERE ENQ_NO = :p_enq AND ITEM_CODE = :p_item", $b) < 1) {
            apiResponse(false, "Item {$code} isn't in this enquiry any more.", eppEnqLoad($enqNo), 409);
        }
        eppTaskExec("DELETE FROM BCS_ENQUIRY_ITEMS WHERE ENQ_NO = :p_enq AND ITEM_CODE = :p_item", $b);
        $sb = [':p_enq' => $enqNo, ':p_site' => $site];
        eppTaskExec(
            "DELETE FROM BCS_ENQUIRY_SUPPLIER S
              WHERE S.ENQ_NO = :p_enq
                AND NOT EXISTS (SELECT 1 FROM BCS_ENQUIRY_DETAILS D
                                  JOIN BCS_SUPP_SITE_ITEM SI ON SI.ITEM_CODE = D.ITEM_CODE AND SI.SITE_CODE = :p_site
                                 WHERE D.ENQ_NO = S.ENQ_NO AND SI.SUPP_CODE = S.SUPP_CODE)",
            $sb
        );
        $msg = "Item {$code} deleted.";
    } elseif ($action === 'deleteSupp') {
        $id = trim((string)($data['id'] ?? ''));
        eppEnqLock($enqNo);
        $b = [':p_enq' => $enqNo, ':p_id' => $id];
        if (!ctype_digit($id) || eppTaskExec("DELETE FROM BCS_ENQUIRY_SUPPLIER WHERE ENQ_NO = :p_enq AND ID = TO_NUMBER(:p_id)", $b) < 1) {
            apiResponse(false, "This supplier isn't in the enquiry any more.", eppEnqLoad($enqNo), 409);
        }
        $msg = "Supplier removed.";
    } elseif ($action === 'send') {
        eppEnqLock($enqNo);
        $items = eppEnqItems($enqNo, $site);
        if (!$items) {
            apiResponse(false, "Please add the enquiry's items first.", null, 400);
        }
        $none = array_column(array_filter($items, fn($i) => $i['suppCount'] < 1), 'itemCode');
        if ($none) {
            apiResponse(false, "No supplier is asked for item" . (count($none) > 1 ? "s " : " ") . implode(', ', $none)
                . ". Delete " . (count($none) > 1 ? "them" : "it") . " or set up its suppliers first.", null, 400);
        }
        $desc = trim((string)$enq['ITEM_SER']) . ', Valid upto:' . $enq['VALID_TXT'] . ', Site Code:' . trim((string)$enq['SITE_CODE_DLV']);
        if (eppTaskRaise(EPP_ENQ_TASK, $enqNo, $desc, $empCode) === null) {
            apiResponse(false, "The \"enquiry\" task isn't set up (BCS_TASK_MASTER). Please contact the administrator.", null, 400);
        }
        $b = [':p_enq' => $enqNo];
        eppTaskExec("UPDATE BCS_ENQUIRY SET STATUS = 'T', STATUS_DATE = SYSDATE WHERE ENQ_NO = :p_enq", $b);
        $msg = "Enquiry {$enqNo} sent for authorization.";
    } else {
        apiResponse(false, "Invalid action.", null, 400);
    }
    oci_commit($sql___func___con);

    apiResponse(true, $msg, eppEnqLoad($enqNo));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("enquiryAction: " . $e->getMessage());
    apiResponse(false, "Unable to save. Please try again.", null, 500);
}

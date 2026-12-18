<?php
/*
 * Adhoc Issue Request: the changes of a New request.
 * Request:  POST { action: "save", id?, workOrder, remarks }                 the request (dated today when new)
 *           POST { action: "addItem", id, operation, itemCode, quantity }    adds an item
 *           POST { action: "deleteItem", id, lineId }                        deletes one
 *           POST { action: "send", id }                                      Send For Authorization (the "adhoc_req" task)
 * Response: the request, as getAdhocReq.php?id= ({ request, operations, lines })
 * Errors:   workOrder, remarks; operation, itemCode, quantity
 */

require_once __DIR__ . "/adhocReqCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

/** Stops with the first error when there are any. */
function eppArStop(array $errors): void
{
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }
}

try {
    eppArAccess($empCode, true);
    $site = eppAdiSite();
    $action = (string)($data['action'] ?? '');
    $id = trim((string)($data['id'] ?? ''));
    $by = mb_substr(mb_strtoupper($empCode), 0, 10);
    $message = '';

    if ($action === 'save') {
        $row = $id !== '' ? eppArEditable($id, $site) : null;
        $wo = trim((string)($data['workOrder'] ?? ''));
        $remarks = eppAdiText($data['remarks'] ?? '');
        $max = eppArRemarksMax();
        $errors = [];
        if ($wo === '') {
            $errors['workOrder'] = "Please select the work order.";
        } elseif (!in_array($wo, array_column(eppArOrders($site, eppWoTrim($row['WORK_ORDER'] ?? '')), 'value'), true)) {
            $errors['workOrder'] = "Please select a released work order of this company (issued, not fully received).";
        } elseif ($row && $wo !== eppWoTrim($row['WORK_ORDER']) && eppArLines($id)) {
            $errors['workOrder'] = "The work order can't be changed once items are added. Please delete them first.";
        }
        if ($remarks === '') {
            $errors['remarks'] = "Please enter the remark.";
        } elseif (mb_strlen($remarks) > $max) {
            $errors['remarks'] = "The remark can be at most {$max} characters.";
        }
        eppArStop($errors);

        if (!$row) {
            [, $fr, $to] = eppAdiYear();
            $today = date('Y-m-d');
            if (($fr !== '' && $today < $fr) || ($to !== '' && $today > $to)) {
                apiResponse(false, "Today isn't in the chosen year. Please choose the current year to add a request.", null, 400);
            }
            $b = [':p_wo' => $wo, ':p_rem' => $remarks, ':p_by' => $by, ':p_new' => ''];
            eppTaskExec(
                "INSERT INTO BCS_WO_ADHOC_REQ (WORK_ORDER, ORD_DATE, REL_DATE, COMMENTS, STATUS, STATUS_DATE, CHG_ON, CHG_BY)
                 VALUES (:p_wo, TRUNC(SYSDATE), TRUNC(SYSDATE), :p_rem, 'N', SYSDATE, SYSDATE, :p_by)
                 RETURNING TO_CHAR(ID) INTO :p_new",
                $b,
                [':p_new']
            );
            $id = trim((string)$b[':p_new']);
            if ($id === '') {
                throw new RuntimeException("BCS_WO_ADHOC_REQ gave no ID (its ID trigger is missing?)");
            }
        } else {
            $b = [':p_wo' => $wo, ':p_rem' => $remarks, ':p_by' => $by, ':p_id' => $id];
            eppTaskExec("UPDATE BCS_WO_ADHOC_REQ SET WORK_ORDER = :p_wo, COMMENTS = :p_rem, CHG_ON = SYSDATE, CHG_BY = :p_by WHERE ID = TO_NUMBER(:p_id)", $b);
        }
        $message = "Saved.";
    } elseif ($action === 'addItem') {
        $r = eppArEditable($id, $site);
        $no = eppWoTrim($r['WORK_ORDER']);
        $opr = trim((string)($data['operation'] ?? ''));
        $code = trim((string)($data['itemCode'] ?? ''));
        $qty = eppAdiQty($data['quantity'] ?? '');
        $item = $code === '' ? null : (eppArItems($site, '', $code)[0] ?? null);
        $errors = [];
        if ($opr === '' || !in_array($opr, eppArOperations($no), true)) {
            $errors['operation'] = "Please select an operation of the work order.";
        }
        if ($code === '') {
            $errors['itemCode'] = "Please select the item.";
        } elseif (!$item) {
            $errors['itemCode'] = "This item isn't an active item of this company.";
        } elseif (!isset($errors['operation']) && array_filter(eppArLines($id), fn($l) => $l['operation'] === $opr && $l['itemCode'] === $code)) {
            $errors['itemCode'] = "This item is already on operation {$opr}.";
        }
        if ($qty === '') {
            $errors['quantity'] = "Please enter a quantity above 0 (up to 3 decimals).";
        } elseif ($item && strtoupper($item['unit']) === 'NOS' && floor((float)$qty) != (float)$qty) {
            $errors['quantity'] = "The quantity of a NOS item must be a whole number.";
        }
        eppArStop($errors);
        $b = [':p_id' => $id, ':p_no' => $no, ':p_item' => $code, ':p_unit' => $item['unit'] === '' ? null : $item['unit'], ':p_qty' => $qty, ':p_opr' => $opr];
        eppTaskExec(
            "INSERT INTO BCS_WO_ADHOC_REQ_DETAILS (ADHOC_REQ_ID, WORK_ORDER, ITEM_CODE, UNIT, QUANTITY, OPERATION)
             VALUES (TO_NUMBER(:p_id), :p_no, :p_item, :p_unit, " . eppItemNumSql(':p_qty') . ", TO_NUMBER(:p_opr))",
            $b
        );
        $message = "Item added.";
    } elseif ($action === 'deleteItem') {
        eppArEditable($id, $site);
        $b = [':p_lid' => trim((string)($data['lineId'] ?? '')), ':p_id' => $id];
        if (!ctype_digit($b[':p_lid']) || !eppTaskExec("DELETE FROM BCS_WO_ADHOC_REQ_DETAILS WHERE ID = TO_NUMBER(:p_lid) AND ADHOC_REQ_ID = TO_NUMBER(:p_id)", $b)) {
            apiResponse(false, "This item was already deleted. Please reload.", null, 404);
        }
        $message = "Item deleted.";
    } elseif ($action === 'send') {
        $r = eppArEditable($id, $site);
        if (!eppArLines($id)) {
            apiResponse(false, "Please add at least one item first.", null, 400);
        }
        $b = [':p_id' => $id];
        eppTaskExec("UPDATE BCS_WO_ADHOC_REQ SET STATUS = 'T', STATUS_DATE = SYSDATE WHERE ID = TO_NUMBER(:p_id)", $b);
        $taskId = eppTaskRaise(EPP_AR_TASK, $id, eppWoTrim($r['WORK_ORDER']) . ' - ' . eppWoTrim($r['BOM_DESCR']), $empCode);
        if ($taskId === null) {
            eppAdiFail("The \"" . EPP_AR_TASK . "\" task isn't set up (BCS_TASK_MASTER).");
        }
        $ser = eppWoTrim(multiRec(
            "SELECT MAX(ITEM_SER) AS S FROM BCS_SITE_ITEMS WHERE ITEM_CODE = :p_i AND SITE_CODE = :p_s",
            [':p_i' => eppWoTrim($r['ITEM_CODE']), ':p_s' => $site]
        )[0]['S'] ?? '');
        eppWoTaskMore($taskId, $ser);
        $b = [':p_tid' => $taskId, ':p_id' => $id];
        eppTaskExec("UPDATE BCS_WO_ADHOC_REQ SET TASK_ID = TO_NUMBER(:p_tid) WHERE ID = TO_NUMBER(:p_id)", $b);
        $message = "Sent for authorization.";
    } else {
        apiResponse(false, "Invalid action.", null, 400);
    }

    oci_commit($sql___func___con);
    apiResponse(true, $message, eppArLoad($id));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveAdhocReq: " . $e->getMessage());
    apiResponse(false, "Unable to save the adhoc issue request. Please try again.", null, 500);
}

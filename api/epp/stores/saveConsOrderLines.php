<?php
/*
 * Consumption Order: adds items to a New order, or changes a line's quantity.
 * Request:  POST { no, lines: [{ itemCode, quantity }] }   adds (as the old popup's rows)
 *           POST { no, id, quantity }                     changes the line's quantity
 * Response: the order, as getConsOrder.php's { order, lines }
 *
 * Each line takes the site item's unit and approved location (as the old page).
 */

require_once __DIR__ . "/consOrderCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppCoAccess($empCode, true);
    $site = eppCoSite();
    $no = mb_strtoupper(trim((string)($data['no'] ?? '')));
    $co = eppCoEditable($no, $site);
    $id = trim((string)($data['id'] ?? ''));

    if ($id !== '') {
        $qty = eppCoQty($data['quantity'] ?? '');
        if ($qty === '') {
            $e = "Please enter a quantity above 0 (up to 3 decimals).";
            apiResponse(false, $e, null, 400, ['quantity' => $e]);
        }
        eppCoLock($no);
        $b = [':p_qty' => $qty, ':p_no' => $no, ':p_id' => $id];
        if (eppTaskExec(
            "UPDATE BCS_CONS_ORDER_DETAILS SET QUANTITY = TO_NUMBER(:p_qty)
              WHERE CONS_ORDER = :p_no AND ID = :p_id",
            $b
        ) < 1) {
            apiResponse(false, "This line isn't in the consumption order any more.", eppCoLoad($no), 409);
        }
        $msg = "Quantity updated.";
    } else {
        $rows = is_array($data['lines'] ?? null) ? $data['lines'] : [];
        $allowed = array_column(eppCoItemOptions($co), 'value');
        $lines = [];
        $errors = [];
        foreach ($rows as $i => $r) {
            $item = mb_strtoupper(trim((string)($r['itemCode'] ?? '')));
            $raw = trim((string)($r['quantity'] ?? ''));
            if ($item === '' && $raw === '') {
                continue; // an empty row
            }
            if ($item === '') {
                $errors["row{$i}"] = "Please select the item.";
            } elseif (!in_array($item, $allowed, true)) {
                $errors["row{$i}"] = "{$item} can't be added (not an active item of the series, or already in the order).";
            } elseif (isset($lines[$item])) {
                $errors["row{$i}"] = "{$item} is selected twice.";
            } elseif (($qty = eppCoQty($raw)) === '') {
                $errors["row{$i}"] = "Please enter a quantity above 0 (up to 3 decimals).";
            } else {
                $lines[$item] = $qty;
            }
        }
        if ($errors) {
            apiResponse(false, reset($errors), null, 400, $errors);
        }
        if (!$lines) {
            apiResponse(false, "Please select the items and their quantity.", null, 400);
        }
        eppCoLock($no);
        foreach ($lines as $item => $qty) {
            $b = [':p_no' => $no, ':p_item' => $item, ':p_qty' => $qty, ':p_site' => $site];
            eppTaskExec(
                "INSERT INTO BCS_CONS_ORDER_DETAILS (CONS_ORDER, ITEM_CODE, UNIT, ACCT_CODE, QUANTITY, CCTR_CODE, LOC_CODE,
                                                     REMARKS, RETURN_QTY, STATUS)
                 SELECT :p_no, S.ITEM_CODE, S.UNIT, NULL, TO_NUMBER(:p_qty),
                        NULL, S.LOC_CODE_APRV, NULL, 0, 'N'
                   FROM BCS_SITE_ITEMS S
                  WHERE S.ITEM_CODE = :p_item AND S.SITE_CODE = :p_site",
                $b
            );
        }
        $msg = count($lines) === 1 ? "Item added." : count($lines) . " items added.";
    }
    oci_commit($sql___func___con);

    apiResponse(true, $msg, eppCoLoad($no));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveConsOrderLines: " . $e->getMessage());
    apiResponse(false, "Unable to save the items. Please try again.", null, 500);
}

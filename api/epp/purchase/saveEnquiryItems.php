<?php
/*
 * Enquiry: adds items to a New enquiry; their suppliers (the site's) are asked with them.
 * Request:  POST { enq, from: "indent" | "item", items: [{ itemCode, reqDate (YYYY-MM-DD), quantity }] }
 *   indent: items of the open indents (each linked to its indents in BCS_ENQUIRY_ITEMS)
 *   item:   any of the site's items of the item series
 * Response: the enquiry, as getEnquiry.php's { enquiry, items, suppliers }
 * Errors:   field messages keyed "<itemCode>" (indent rows) or "itemCode" / "quantity" / "reqDate" (one item)
 */

require_once __DIR__ . "/enquiryCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppEnqAccess($empCode, true);
    $site = eppEnqSite();
    $enqNo = mb_strtoupper(trim((string)($data['enq'] ?? '')));
    $from = (string)($data['from'] ?? '');
    $items = is_array($data['items'] ?? null) ? $data['items'] : [];
    if (!in_array($from, ['indent', 'item'], true)) {
        apiResponse(false, "Invalid request.", null, 400);
    }
    $enq = eppEnqEditable($enqNo, $site);
    if (!$items) {
        apiResponse(false, $from === 'indent' ? "Please tick the items to add." : "Please select the item.", null, 400,
            $from === 'item' ? ['itemCode' => "Please select the item."] : null);
    }

    $allowed = $from === 'indent'
        ? array_column(eppEnqIndentItems($enq), null, 'itemCode')
        : array_column(eppEnqSiteItems($enq), null, 'value');

    $errors = [];
    $rows = [];
    foreach ($items as $it) {
        $code = mb_strtoupper(trim((string)($it['itemCode'] ?? '')));
        $qty = eppEnqQty($it['quantity'] ?? '');
        $req = eppEnqDate($it['reqDate'] ?? '');
        if ($from === 'item') {
            if ($code === '' || !isset($allowed[$code])) {
                $errors['itemCode'] = $code === '' ? "Please select the item." : "This item can't be added (already in the enquiry?).";
            }
            if ($qty === '') {
                $errors['quantity'] = trim((string)($it['quantity'] ?? '')) === '' ? "Please enter the quantity." : "Please enter a quantity above 0.";
            }
            if ($req === '') {
                $errors['reqDate'] = "Please enter the required date.";
            }
        } else {
            if ($code === '' || !isset($allowed[$code])) {
                $errors[$code ?: '-'] = "Item {$code} is no longer on an open indent or is already in the enquiry.";
            } elseif ($qty === '') {
                $errors[$code] = "Please enter a quantity above 0 for item {$code}.";
            } elseif ($req === '') {
                $errors[$code] = "Please enter the required date for item {$code}.";
            }
        }
        if (isset($rows[$code])) {
            $errors[$code] = "Item {$code} is given twice.";
        }
        $rows[$code] = [$qty, $req];
    }
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    eppEnqLock($enqNo);
    foreach ($rows as $code => [$qty, $req]) {
        eppEnqInsertItem($enq, (string)$code, $qty, $req);
        if ($from === 'indent') {
            $b = [
                ':p_enq' => $enqNo, ':p_item' => (string)$code, ':p_ser' => trim((string)$enq['ITEM_SER']),
                ':p_dlv' => trim((string)$enq['SITE_CODE_DLV']),
            ];
            eppTaskExec(
                "INSERT INTO BCS_ENQUIRY_ITEMS (ENQ_NO, IND_NO, ITEM_CODE, QUANTITY)
                 SELECT :p_enq, D.IND_NO, D.ITEM_CODE, D.QUANTITY
                   FROM BCS_INDENT_DETAILS D
                  WHERE D.ITEM_CODE = :p_item AND D.IND_NO IN (" . EPP_ENQ_INDENTS . ")",
                $b
            );
        }
    }
    oci_commit($sql___func___con);

    $n = count($rows);
    apiResponse(true, $n === 1 ? "Item added." : "{$n} items added.", eppEnqLoad($enqNo));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveEnquiryItems: " . $e->getMessage());
    apiResponse(false, "Unable to add the items. Please try again.", null, 500);
}

<?php
/*
 * Indent: adds a line to a New indent, or changes one.
 * Request:  POST { ind, id? (the line, when changing), itemCode, priority, quantity, suppCode?, packCode?,
 *                  reqDate (YYYY-MM-DD), instruction?, remarks? }
 * Response: the indent, as getIndent.php's { indent, lines }
 *
 * The item is one of the site's active items of the indent's series, once per indent; its unit is the
 * site item's. Quantity above 0 (up to 3 decimals); the required date can't be before the indent date.
 */

require_once __DIR__ . "/indentCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppIndAccess($empCode, true);
    $site = eppIndSite();
    $indNo = mb_strtoupper(trim((string)($data['ind'] ?? '')));
    $ind = eppIndEditable($indNo, $site);
    $lineId = trim((string)($data['id'] ?? ''));

    $own = '';
    if ($lineId !== '') {
        $line = multiRec(
            "SELECT ITEM_CODE FROM BCS_INDENT_DETAILS WHERE ID = :p_id AND IND_NO = :p_ind",
            [':p_id' => $lineId, ':p_ind' => $indNo]
        );
        if (!$line) {
            apiResponse(false, "This line isn't in the indent any more.", eppIndLoad($indNo), 409);
        }
        $own = trim((string)$line[0]['ITEM_CODE']);
    }

    $v = [
        'itemCode'    => mb_strtoupper(eppIndText($data['itemCode'] ?? '')),
        'priority'    => eppIndText($data['priority'] ?? ''),
        'quantity'    => trim((string)($data['quantity'] ?? '')),
        'suppCode'    => mb_strtoupper(eppIndText($data['suppCode'] ?? '')),
        'packCode'    => mb_strtoupper(eppIndText($data['packCode'] ?? '')),
        'reqDate'     => eppIndDate($data['reqDate'] ?? ''),
        'instruction' => mb_strtoupper(eppIndText($data['instruction'] ?? '')),
        'remarks'     => mb_strtoupper(eppIndText($data['remarks'] ?? '')),
    ];
    $opts = eppIndLineOptions($ind, $own);
    $in = fn(string $value, string $list) => in_array($value, array_column($opts[$list], 'value'), true);

    $errors = [];
    if ($v['itemCode'] === '') {
        $errors['itemCode'] = "Please select the item.";
    } elseif (!$in($v['itemCode'], 'items')) {
        $errors['itemCode'] = "Please select an item of the indent's series (once per indent).";
    }
    if ($v['priority'] === '' || !$in($v['priority'], 'priorities')) {
        $errors['priority'] = "Please select the priority.";
    }
    if ($v['quantity'] === '') {
        $errors['quantity'] = "Please enter the quantity.";
    } elseif (!preg_match('/^\d{1,11}(\.\d{1,3})?$/', $v['quantity']) || (float)$v['quantity'] <= 0) {
        $errors['quantity'] = "Please enter a quantity above 0 (up to 3 decimals).";
    }
    if ($v['suppCode'] !== '' && !$in($v['suppCode'], 'suppliers')) {
        $errors['suppCode'] = "Please select a supplier of this item series.";
    }
    if ($v['packCode'] !== '' && !$in($v['packCode'], 'packings')) {
        $errors['packCode'] = "Please select an active packing.";
    }
    if (trim((string)($data['reqDate'] ?? '')) === '') {
        $errors['reqDate'] = "Please enter the required date.";
    } elseif ($v['reqDate'] === '') {
        $errors['reqDate'] = "Please enter a valid date.";
    } elseif ($v['reqDate'] < (string)$ind['IND_ISO']) {
        $errors['reqDate'] = "The required date can't be before the indent date ({$ind['IND_TXT']}).";
    }
    foreach (['instruction' => 'The instruction', 'remarks' => 'The remark'] as $k => $label) {
        if (mb_strlen($v[$k]) > EPP_IND_LINE_TEXT_MAX) {
            $errors[$k] = "{$label} can be at most " . EPP_IND_LINE_TEXT_MAX . " characters.";
        }
    }
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    eppIndLock($indNo);
    $b = [
        ':p_ind' => $indNo, ':p_item' => $v['itemCode'], ':p_site' => $site, ':p_pri' => $v['priority'],
        ':p_qty' => $v['quantity'], ':p_supp' => $v['suppCode'], ':p_pack' => $v['packCode'],
        ':p_instr' => $v['instruction'], ':p_rem' => $v['remarks'], ':p_req' => $v['reqDate'],
    ];
    $unit = "(SELECT MAX(U.UNIT) FROM BCS_SITE_ITEMS U WHERE U.ITEM_CODE = :p_item AND U.SITE_CODE = :p_site)";
    if ($lineId !== '') {
        $b[':p_id'] = $lineId;
        eppTaskExec(
            "UPDATE BCS_INDENT_DETAILS
                SET ITEM_CODE = :p_item, UNIT = {$unit}, PRIORITY = :p_pri, QUANTITY = TO_NUMBER(:p_qty),
                    SUPP_CODE_PREF = :p_supp, PACK_CODE = :p_pack, SPECIFIC_INSTR = :p_instr, REMARKS = :p_rem,
                    REQ_DATE = TO_DATE(:p_req, 'YYYY-MM-DD')
              WHERE ID = :p_id AND IND_NO = :p_ind",
            $b
        );
        $msg = "Item {$v['itemCode']} updated.";
    } else {
        eppTaskExec(
            "INSERT INTO BCS_INDENT_DETAILS (IND_NO, ITEM_CODE, UNIT, PRIORITY, QUANTITY, SUPP_CODE_PREF, PACK_CODE,
                                             SPECIFIC_INSTR, REMARKS, REQ_DATE)
             VALUES (:p_ind, :p_item, {$unit}, :p_pri, TO_NUMBER(:p_qty), :p_supp, :p_pack,
                     :p_instr, :p_rem, TO_DATE(:p_req, 'YYYY-MM-DD'))",
            $b
        );
        $msg = "Item {$v['itemCode']} added.";
    }
    oci_commit($sql___func___con);

    apiResponse(true, $msg, eppIndLoad($indNo));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveIndentLine: " . $e->getMessage());
    apiResponse(false, "Unable to save the item. Please try again.", null, 500);
}

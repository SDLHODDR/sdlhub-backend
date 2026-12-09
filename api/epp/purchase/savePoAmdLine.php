<?php
/*
 * PO Amendment lines (New amendment).
 * Request:  POST { amd, itemCode, quantity, rate, taxEnv, id? (change), preview? }
 *   preview: only works the tax out -> { amount, tax, total } (nothing saved)
 * Response: as getPoAmendment.php's { amendment, lines, orderLines }
 *
 * The item must be on the order (once per amendment); the new quantity can't be below what was received.
 * Tax by utility_proc.get_tax('P-AMD') on the amendment date, with the order line's tax chapter / class.
 */

require_once __DIR__ . "/poAmdCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppPamAccess($empCode, true);
    $site = eppPoSite();
    $amdNo = mb_strtoupper(trim((string)($data['amd'] ?? '')));
    $a = eppPamEditable($amdNo, $site);
    $id = trim((string)($data['id'] ?? ''));
    $item = mb_strtoupper(trim((string)($data['itemCode'] ?? '')));
    $qty = eppPoNum($data['quantity'] ?? '', 3, true);
    $rate = eppPoNum($data['rate'] ?? '', 4);
    $env = mb_strtoupper(eppPoText($data['taxEnv'] ?? ''));
    $preview = !empty($data['preview']);

    $poLines = array_column(eppPamOrderLines(trim((string)$a['PURC_ORDER'])), null, 'itemCode');
    $pod = $poLines[$item] ?? null;
    $taxPo = ['PURC_ORDER' => $amdNo, 'ORD_ISO' => (string)$a['AMD_ISO']];

    if ($preview) {
        if (!$pod || $qty === '' || $rate === '') {
            apiResponse(true, "OK", null);
        }
        $tax = eppPoTax($taxPo, $item, $pod['taxChap'], $pod['taxClass'], $env, $qty, $rate, '', $empCode, 'P-AMD');
        oci_rollback($sql___func___con);
        if (!$tax) {
            apiResponse(false, "Unable to work out the tax with this tax environment.", null, 400);
        }
        apiResponse(true, "OK", $tax);
    }

    $errors = [];
    if (!$pod) {
        $errors['itemCode'] = $item === '' ? "Please select the item." : "Item {$item} isn't on purchase order {$a['PURC_ORDER']}.";
    } else {
        $dup = multiRec(
            "SELECT ID FROM BCS_PO_AMND_DETAILS WHERE AMD_NO = :p_amd AND ITEM_CODE = :p_item AND ID <> NVL(TO_NUMBER(:p_id), -1)",
            [':p_amd' => $amdNo, ':p_item' => $item, ':p_id' => $id === '' ? null : $id]
        );
        if ($dup) {
            $errors['itemCode'] = "Item {$item} is already in this amendment.";
        }
    }
    if ($qty === '') {
        $errors['quantity'] = "Please enter a quantity above 0 (up to 3 decimals).";
    } elseif ($pod && (float)$qty < (float)$pod['dlvQty']) {
        $errors['quantity'] = "The quantity can't be below the {$pod['dlvQty']} already received.";
    }
    if ($rate === '') {
        $errors['rate'] = "Please enter the rate (up to 4 decimals).";
    }
    if ($env !== '' && !in_array($env, array_column(eppPamTaxEnvs($pod['taxEnv'] ?? ''), 'value'), true)) {
        $errors['taxEnv'] = "Please select a tax environment set up for amendments.";
    }
    if ($id !== '' && !ctype_digit($id)) {
        $errors['itemCode'] = "This line wasn't found.";
    }
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    eppPamLock($amdNo);
    $num = fn($x) => eppItemNumSql($x);
    $b = [':p_amd' => $amdNo, ':p_item' => $item, ':p_qty' => $qty, ':p_rate' => $rate, ':p_env' => $env === '' ? null : $env];
    if ($id !== '') {
        $b[':p_id'] = $id;
        if (eppTaskExec(
            "UPDATE BCS_PO_AMND_DETAILS SET ITEM_CODE = :p_item, QUANTITY = {$num(':p_qty')}, RATE = {$num(':p_rate')}, TAX_ENV = :p_env
              WHERE ID = TO_NUMBER(:p_id) AND AMD_NO = :p_amd",
            $b
        ) < 1) {
            apiResponse(false, "This line is no longer on the amendment. Please reload.", null, 404);
        }
        $lineId = $id;
    } else {
        $b[':o_id'] = '';
        eppTaskExec(
            "INSERT INTO BCS_PO_AMND_DETAILS (AMD_NO, ITEM_CODE, QUANTITY, RATE, TAX_AMT, TOT_AMT, TAX_ENV, STATUS)
             VALUES (:p_amd, :p_item, {$num(':p_qty')}, {$num(':p_rate')}, 0, 0, :p_env, 'N')
             RETURNING TO_CHAR(ID) INTO :o_id",
            $b,
            [':o_id']
        );
        $lineId = (string)$b[':o_id'];
    }
    $tb = [':p_amd' => $amdNo, ':p_item' => $item];
    eppTaskExec("DELETE FROM BCS_TAX_TRAN WHERE TRAN_ID = :p_amd AND ITEM_CODE = :p_item", $tb);
    $tax = eppPoTax($taxPo, $item, $pod['taxChap'], $pod['taxClass'], $env, $qty, $rate, $lineId, $empCode, 'P-AMD');
    if (!$tax) {
        oci_rollback($sql___func___con);
        apiResponse(false, "Unable to work out the tax for {$item} with this tax environment.", null, 400, ['taxEnv' => "Unable to work out the tax with this tax environment."]);
    }
    $ub = [':p_tax' => $tax['tax'], ':p_tot' => $tax['total'], ':p_id' => $lineId];
    eppTaskExec("UPDATE BCS_PO_AMND_DETAILS SET TAX_AMT = {$num(':p_tax')}, TOT_AMT = {$num(':p_tot')} WHERE ID = TO_NUMBER(:p_id)", $ub);
    oci_commit($sql___func___con);

    $loaded = eppPamLoad($amdNo);
    $loaded['orderLines'] = array_values($poLines);
    apiResponse(true, $id !== '' ? "Item {$item} updated." : "Item {$item} added.", $loaded);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("savePoAmdLine: " . $e->getMessage());
    apiResponse(false, "Unable to save the item. Please try again.", null, 500);
}

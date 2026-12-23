<?php
/*
 * Budgeted Price List: saves the rates of an item series for a period.
 * Request:  POST { list, itemSer, effFrom, effTo, rates: { ITEM_CODE: rate } }   only rates above 0 are sent
 * Response: { saved }; field errors come back as errors: { itemSer | effFrom | effTo | <ITEM_CODE>: message }.
 *
 * As the old page: each item with a rate gets one Active List slab (slab 1, lots 00-ZZ, fixed rate) with
 * its unit, replacing every earlier slab of the item in the list; an item left empty (or 0) is not changed.
 */

require_once __DIR__ . "/priceListCommon.php";

const EPP_PL_BUDGET_MAX = 5000;

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

$kind = eppPlKind($empCode, 'budgeted');

try {
    $list = eppPlList($empCode, $kind, $data['list'] ?? '');
    if (!$list['saved']) {
        apiResponse(false, "Please save the price list first.", null, 400);
    }
    $pl = $list['value'];
    $ser = eppItemText($data['itemSer'] ?? '');
    $from = eppPlDate($data['effFrom'] ?? '');
    $to = eppPlDate($data['effTo'] ?? '');
    $errors = [];
    if ($ser === '') {
        $errors['itemSer'] = "Please select the item series.";
    }
    if (!$from) {
        $errors['effFrom'] = "Please enter the effective from date.";
    }
    if (!$to) {
        $errors['effTo'] = "Please enter the effective to date.";
    } elseif ($from && $to < $from) {
        $errors['effTo'] = "Effective to can't be before effective from.";
    }
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    // The series' items and units.
    $units = [];
    foreach (multiRec("SELECT ITEM_CODE, MAX(UNIT) AS UNIT FROM BCS_SITE_ITEMS WHERE ITEM_SER = :p_ser GROUP BY ITEM_CODE", [':p_ser' => $ser]) ?: [] as $r) {
        $units[trim((string)$r['ITEM_CODE'])] = trim((string)($r['UNIT'] ?? ''));
    }
    $rates = [];
    foreach (is_array($data['rates'] ?? null) ? $data['rates'] : [] as $item => $rate) {
        $item = eppItemText($item);
        $rate = trim((string)$rate);
        if ($rate === '' || (is_numeric($rate) && (float)$rate == 0)) {
            continue;
        }
        if (!isset($units[$item])) {
            $errors[$item] = "This item isn't in the series.";
        } elseif ($err = eppItemNumError($rate, [15, 4], 'rate')) {
            $errors[$item] = $err;
        } else {
            $rates[$item] = $rate;
        }
    }
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }
    if (!$rates) {
        apiResponse(false, "Please enter the rate of at least one item.", null, 400);
    }
    if (count($rates) > EPP_PL_BUDGET_MAX) {
        apiResponse(false, "Please save at most " . EPP_PL_BUDGET_MAX . " items at a time.", null, 400);
    }

    $by = eppAcBy($empCode, eppPlSizes()['BCS_PRICE_LIST_DETAILS']['CHG_BY'] ?? 10);
    foreach ($rates as $item => $rate) {
        $b = [':p_pl' => $pl, ':p_item' => $item];
        eppItemExec("DELETE FROM BCS_PRICE_LIST_DETAILS WHERE PRICE_LIST = :p_pl AND ITEM_CODE = :p_item", $b);
        $b = [':p_pl' => $pl, ':p_item' => $item, ':p_ser' => $ser, ':p_unit' => mb_substr($units[$item], 0, 3), ':p_from' => $from,
              ':p_to' => $to, ':p_rate' => $rate, ':p_by' => $by];
        eppItemExec(
            "INSERT INTO BCS_PRICE_LIST_DETAILS (ID, PRICE_LIST, ITEM_SER, ITEM_CODE, UNIT, LIST_TYPE, SLAB_NO, EFF_FROM, EFF_TO,
                                                 LOT_NO_FROM, LOT_NO_TO, RATE, RATE_TYPE, STATUS, CHG_ON, CHG_BY)
             VALUES (NULL, :p_pl, :p_ser, :p_item, :p_unit, 'L', 1, " . eppPlDateSql(':p_from') . ", " . eppPlDateSql(':p_to') . ",
                     '00', 'ZZ', " . eppItemNumSql(':p_rate') . ", 'F', 'A', SYSDATE, :p_by)",
            $b
        );
    }
    oci_commit($sql___func___con);
    $n = count($rates);
    apiResponse(true, "{$n} item rate" . ($n === 1 ? '' : 's') . " saved.", ['saved' => $n]);
} catch (Throwable $e) {
    eppAcFail($e, "saveBudgetedPriceList", "Unable to save. Please try again.");
}

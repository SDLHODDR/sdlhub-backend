<?php
/*
 * Derived Price List: Recalculate - rebuilds the ticked items' slabs of a derived list from a base list
 * with utility_proc.gen_base_drv_plist (as the old page): each slab of the base list valid today becomes
 * rate less ratio %, rounded to 2 decimals (added, or the derived slab of the same number changed).
 * The ticked items' derived slabs are then made Active.
 * Request:  POST { list, base, ratio, items: [ITEM_CODE] }
 * Response: { items }
 */

require_once __DIR__ . "/priceListCommon.php";

const EPP_PL_RECALC_MAX = 3000;

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

$kind = eppPlKind($empCode, 'derived');

try {
    $list = eppPlList($empCode, $kind, $data['list'] ?? '');
    if (!$list['saved']) {
        apiResponse(false, "Please save the price list first.", null, 400);
    }
    $pl = $list['value'];
    $base = eppItemText($data['base'] ?? '');
    $ratio = trim((string)($data['ratio'] ?? ''));
    $items = array_values(array_unique(array_filter(array_map('eppItemText', is_array($data['items'] ?? null) ? $data['items'] : []))));
    $errors = [];
    if ($base === '' || empty(multiRec(
        "SELECT 1 AS OK FROM BCS_PRICE_LIST WHERE PRICE_LIST = :p_b AND BASE = 'B' AND STATUS = 'A' AND CONFIRM = 'Y'",
        [':p_b' => $base]
    ))) {
        $errors['base'] = "Please select the base price list.";
    }
    if ($ratio === '') {
        $errors['ratio'] = "Please enter the ratio.";
    } elseif ($err = eppItemNumError($ratio, [15, 4], 'ratio')) {
        $errors['ratio'] = $err;
    } elseif ((float)$ratio > 100) {
        $errors['ratio'] = "Ratio can be at most 100.";
    }
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }
    if (!$items) {
        apiResponse(false, "Please tick the items to recalculate.", null, 400);
    }
    if (count($items) > EPP_PL_RECALC_MAX) {
        apiResponse(false, "Please recalculate at most " . EPP_PL_RECALC_MAX . " items at a time.", null, 400);
    }

    $user = eppAcBy($empCode, eppPlSizes()['BCS_PRICE_LIST_DETAILS']['CHG_BY'] ?? 10);
    $stmt = oci_parse(
        $sql___func___con,
        "BEGIN utility_proc.gen_base_drv_plist(:p_base, :p_drv, :p_item, " . eppItemNumSql(':p_ratio') . ", :p_user, :p_ret); END;"
    );
    $ret = null;
    $item = '';
    oci_bind_by_name($stmt, ':p_base', $base);
    oci_bind_by_name($stmt, ':p_drv', $pl);
    oci_bind_by_name($stmt, ':p_item', $item, 10);
    oci_bind_by_name($stmt, ':p_ratio', $ratio);
    oci_bind_by_name($stmt, ':p_user', $user);
    oci_bind_by_name($stmt, ':p_ret', $ret, 40);
    foreach ($items as $code) {
        $item = $code;
        if (!@oci_execute($stmt, OCI_NO_AUTO_COMMIT)) {
            throw new RuntimeException(oci_error($stmt)['message'] ?? 'Recalculation failed.');
        }
        if ((string)$ret === '-1') {
            oci_rollback($sql___func___con);
            apiResponse(false, "Unable to recalculate item {$code}. Nothing was changed.", null, 400);
        }
    }
    oci_free_statement($stmt);

    // The ticked items' derived slabs: Active (the old page did this for the whole list).
    $binds = [':p_pl' => $pl];
    $names = [];
    foreach ($items as $i => $code) {
        $binds[":p_i{$i}"] = $code;
        $names[] = ":p_i{$i}";
    }
    foreach (array_chunk($names, 900) as $chunk) {
        $b = array_intersect_key($binds, array_flip(array_merge([':p_pl'], $chunk)));
        eppItemExec(
            "UPDATE BCS_PRICE_LIST_DETAILS SET STATUS = 'A' WHERE PRICE_LIST = :p_pl AND NVL(STATUS, 'N') <> 'A' AND ITEM_CODE IN (" . implode(', ', $chunk) . ")",
            $b
        );
    }
    oci_commit($sql___func___con);
    $n = count($items);
    apiResponse(true, "{$n} item" . ($n === 1 ? '' : 's') . " recalculated.", ['items' => $n]);
} catch (Throwable $e) {
    eppAcFail($e, "recalcDerivedPriceList", "Unable to recalculate. Please try again.");
}

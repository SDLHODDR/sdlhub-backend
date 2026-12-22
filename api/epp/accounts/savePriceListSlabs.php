<?php
/*
 * Price List / Special Price List: changes an item's slabs and adds a new one (the old pages' Add and Edit popups).
 * Request:  POST { kind: base|special, list, item,
 *                  slabs: [{ id, listType, effFrom, effTo, lotFrom, lotTo, rate }]   the item's slabs, changed or not
 *                  add:   { listType, effFrom, effTo, lotFrom, lotTo, rate } | null    a new slab (number = last + 1) }
 * Response: { slabs, nextSlab, summary: { slabs, pending, last } }
 *           field errors as errors: { "<id>.<field>" | "add.<field>": message }.
 *
 * Only changed slabs are written. A new slab of a base list is Unconfirmed (N) until Confirm; a special
 * list's is Active, with the item's series and its unit at the chosen site (as the old pages).
 */

require_once __DIR__ . "/priceListCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

$kind = eppPlKind($empCode, $data['kind'] ?? '');
if (!in_array($kind, ['base', 'special'], true)) {
    apiResponse(false, "Unknown price list screen.", null, 400);
}

try {
    $list = eppPlList($empCode, $kind, $data['list'] ?? '');
    if (!$list['saved']) {
        apiResponse(false, "Please save the price list first.", null, 400);
    }
    $pl = $list['value'];
    $item = eppItemText($data['item'] ?? '');
    if ($item === '' || !eppPlItemAllowed($empCode, $kind, $item)) {
        apiResponse(false, "This item isn't available here. Please reload.", null, 404);
    }

    $current = [];
    foreach (eppPlSlabs($pl, $item) as $s) {
        $current[$s['id']] = $s;
    }
    $errors = [];
    $updates = [];
    foreach (is_array($data['slabs'] ?? null) ? $data['slabs'] : [] as $in) {
        $id = trim((string)($in['id'] ?? ''));
        if (!isset($current[$id])) {
            apiResponse(false, "Some slabs were changed by someone else. Please reload.", null, 409);
        }
        [$s, $e] = eppPlCheckSlab(is_array($in) ? $in : []);
        foreach ($e as $f => $m) {
            $errors["{$id}.{$f}"] = $m;
        }
        $c = $current[$id];
        if (!$e && ($s['listType'] !== $c['listType'] || $s['effFrom'] !== $c['effFrom'] || $s['effTo'] !== $c['effTo']
            || $s['lotFrom'] !== $c['lotFrom'] || $s['lotTo'] !== $c['lotTo'] || (float)$s['rate'] !== (float)$c['rate'])) {
            $updates[$id] = $s;
        }
    }
    $add = is_array($data['add'] ?? null) ? $data['add'] : null;
    if ($add) {
        [$addValues, $e] = eppPlCheckSlab($add);
        foreach ($e as $f => $m) {
            $errors["add.{$f}"] = $m;
        }
    }
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }
    if (!$updates && !$add) {
        apiResponse(false, "Nothing has changed.", null, 400);
    }

    $by = eppAcBy($empCode, eppPlSizes()['BCS_PRICE_LIST_DETAILS']['CHG_BY'] ?? 10);
    $from = eppPlDateSql(':p_from');
    $to = eppPlDateSql(':p_to');
    $rate = eppItemNumSql(':p_rate');
    foreach ($updates as $id => $s) {
        $b = [':p_id' => $id, ':p_pl' => $pl, ':p_item' => $item, ':p_type' => $s['listType'], ':p_from' => $s['effFrom'],
              ':p_to' => $s['effTo'], ':p_lf' => $s['lotFrom'], ':p_lt' => $s['lotTo'], ':p_rate' => $s['rate'], ':p_by' => $by];
        eppItemExec(
            "UPDATE BCS_PRICE_LIST_DETAILS SET LIST_TYPE = :p_type, EFF_FROM = {$from}, EFF_TO = {$to}, LOT_NO_FROM = :p_lf,
                    LOT_NO_TO = :p_lt, RATE = {$rate}, CHG_ON = SYSDATE, CHG_BY = :p_by
              WHERE ID = :p_id AND PRICE_LIST = :p_pl AND ITEM_CODE = :p_item",
            $b
        );
    }
    if ($add) {
        $isSpecial = $kind === 'special';
        $ser = $isSpecial ? trim((string)(multiRec("SELECT ITEM_SER FROM BCS_ITEM WHERE ITEM_CODE = :p_item", [':p_item' => $item])[0]['ITEM_SER'] ?? '')) : '';
        $b = [':p_pl' => $pl, ':p_item' => $item, ':p_ser' => $ser, ':p_type' => $addValues['listType'],
              ':p_from' => $addValues['effFrom'], ':p_to' => $addValues['effTo'], ':p_lf' => $addValues['lotFrom'],
              ':p_lt' => $addValues['lotTo'], ':p_rate' => $addValues['rate'], ':p_by' => $by,
              ':p_unit' => $isSpecial ? eppPlSiteUnit($item, (string)($_SESSION['epp_context']['site'] ?? '')) : '',
              ':p_status' => $isSpecial ? 'A' : 'N'];
        eppItemExec(
            "INSERT INTO BCS_PRICE_LIST_DETAILS (ID, PRICE_LIST, ITEM_SER, ITEM_CODE, UNIT, LIST_TYPE, SLAB_NO, EFF_FROM, EFF_TO,
                                                 LOT_NO_FROM, LOT_NO_TO, RATE, STATUS, CHG_ON, CHG_BY)
             SELECT NULL, :p_pl, :p_ser, :p_item, :p_unit, :p_type, NVL(MAX(SLAB_NO), 0) + 1, {$from}, {$to},
                    :p_lf, :p_lt, {$rate}, :p_status, SYSDATE, :p_by
               FROM BCS_PRICE_LIST_DETAILS WHERE PRICE_LIST = :p_pl AND ITEM_CODE = :p_item",
            $b
        );
    }
    oci_commit($sql___func___con);

    $slabs = eppPlSlabs($pl, $item);
    $last = null;
    foreach ($slabs as $s) {
        $last = $s; // ordered by slab
    }
    apiResponse(true, $add ? "Slab added successfully." : "Slabs updated successfully.", [
        'slabs'    => $slabs,
        'nextSlab' => (string)(($last ? (int)$last['slab'] : 0) + 1),
        'summary'  => [
            'slabs'   => count($slabs),
            'pending' => count(array_filter($slabs, fn($s) => $s['status'] === 'N')),
            'last'    => $last,
        ],
    ]);
} catch (Throwable $e) {
    eppAcFail($e, "savePriceListSlabs", "Unable to save. Please try again.");
}

<?php
/*
 * Price List / Special Price List: adds slabs from a CSV file (read by the page and sent as rows).
 * Request:  POST { kind: base|special, list,
 *                  rows: [{ itemCode, itemSer, unit, listType (B|L), slab, effFrom, effTo, lotFrom, lotTo, rate }] }
 * Response: { added, unchanged }; row errors come back as errors: { "<row index>": message } and nothing is saved.
 *
 * As the old upload: a base list's item must be an item of the user's sites of the list's company; the
 * new slab is Unconfirmed (N) and closes the item's latest slab of the same list type (Batch: its To Lot
 * becomes the new From Lot less one, keeping the zeros; List: its To Date becomes the day before the new
 * From Date). A special list's slab is Active and closes nothing.
 * Unlike the old upload, a row that repeats a saved slab unchanged is skipped (so a downloaded file can be
 * uploaded again), a saved slab number with other values is refused, and every line is added once.
 */

require_once __DIR__ . "/priceListCommon.php";

const EPP_PL_UPLOAD_MAX = 5000;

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
    $rows = is_array($data['rows'] ?? null) ? array_values($data['rows']) : [];
    if (!$rows) {
        apiResponse(false, "The file has no rows with a rate.", null, 400);
    }
    if (count($rows) > EPP_PL_UPLOAD_MAX) {
        apiResponse(false, "Please upload at most " . EPP_PL_UPLOAD_MAX . " rows at a time.", null, 400);
    }
    $fin = $kind === 'base' ? eppPlFinEntity($pl) : '';
    $site = (string)($_SESSION['epp_context']['site'] ?? '');

    $allowed = [];
    $saved = []; // item => slab => slab row
    $seen = [];
    $errors = [];
    $todo = [];
    $unchanged = 0;
    foreach ($rows as $i => $in) {
        $in = is_array($in) ? $in : [];
        $item = eppItemText($in['itemCode'] ?? '');
        $slabNo = trim((string)($in['slab'] ?? ''));
        if ($item === '') {
            $errors[(string)$i] = "Please give the item code.";
            continue;
        }
        if (!isset($allowed[$item])) {
            $allowed[$item] = eppPlItemAllowed($empCode, $kind, $item, $fin);
        }
        if (!$allowed[$item]) {
            $errors[(string)$i] = $kind === 'base'
                ? "Item {$item} isn't an item of your sites of this price list's company."
                : "Item {$item} isn't a site item.";
            continue;
        }
        [$s, $e] = eppPlCheckSlab($in);
        if ($e) {
            $errors[(string)$i] = reset($e);
            continue;
        }
        if ($slabNo !== '' && (!ctype_digit($slabNo) || (int)$slabNo < 1 || strlen($slabNo) > 4)) {
            $errors[(string)$i] = "Slab must be a whole number from 1.";
            continue;
        }
        if (!isset($saved[$item])) {
            $saved[$item] = [];
            foreach (eppPlSlabs($pl, $item) as $r) {
                $saved[$item][(int)$r['slab']] = $r;
            }
        }
        if ($slabNo !== '') {
            $key = "{$item}|" . (int)$slabNo;
            if (isset($seen[$key])) {
                $errors[(string)$i] = "Slab {$slabNo} of item {$item} is in the file twice.";
                continue;
            }
            $seen[$key] = true;
            $old = $saved[$item][(int)$slabNo] ?? null;
            if ($old) {
                if ($old['listType'] === $s['listType'] && $old['effFrom'] === $s['effFrom'] && $old['effTo'] === $s['effTo']
                    && $old['lotFrom'] === $s['lotFrom'] && $old['lotTo'] === $s['lotTo'] && (float)$old['rate'] === (float)$s['rate']) {
                    $unchanged++;
                    continue;
                }
                $errors[(string)$i] = "Slab {$slabNo} of item {$item} is already saved with other values. Give the new slab the next number, or change the saved one in the item's slabs.";
                continue;
            }
        }
        $s['unit'] = eppItemText($in['unit'] ?? '');
        $s['itemSer'] = eppItemText($in['itemSer'] ?? '');
        $todo[] = [$item, $slabNo, $s];
    }
    if ($errors) {
        apiResponse(false, count($errors) === 1 ? reset($errors) : count($errors) . " rows can't be uploaded. Please correct them and upload again.", null, 400, $errors);
    }
    if (!$todo) {
        apiResponse(true, "Nothing new to upload: every row is already saved.", ['added' => 0, 'unchanged' => $unchanged]);
    }

    $by = eppAcBy($empCode, eppPlSizes()['BCS_PRICE_LIST_DETAILS']['CHG_BY'] ?? 10);
    $isSpecial = $kind === 'special';
    $units = [];
    $series = [];
    foreach ($todo as [$item, $slabNo, $s]) {
        if (!$isSpecial) {
            // Close the item's latest slab of the same list type.
            $prev = multiRec(
                "SELECT ID FROM (SELECT ID FROM BCS_PRICE_LIST_DETAILS WHERE PRICE_LIST = :p_pl AND ITEM_CODE = :p_item AND LIST_TYPE = :p_type
                                  ORDER BY SLAB_NO DESC, ID DESC) WHERE ROWNUM = 1",
                [':p_pl' => $pl, ':p_item' => $item, ':p_type' => $s['listType']]
            )[0]['ID'] ?? null;
            if ($prev !== null) {
                if ($s['listType'] === 'B') {
                    $b = [':p_id' => $prev, ':p_lot' => eppPlPrevLot($s['lotFrom']), ':p_by' => $by];
                    eppItemExec("UPDATE BCS_PRICE_LIST_DETAILS SET LOT_NO_TO = :p_lot, CHG_ON = SYSDATE, CHG_BY = :p_by WHERE ID = :p_id", $b);
                } else {
                    $b = [':p_id' => $prev, ':p_from' => $s['effFrom'], ':p_by' => $by];
                    eppItemExec("UPDATE BCS_PRICE_LIST_DETAILS SET EFF_TO = TO_DATE(:p_from, 'YYYY-MM-DD') - 1, CHG_ON = SYSDATE, CHG_BY = :p_by WHERE ID = :p_id", $b);
                }
            }
        }
        $unit = $s['unit'];
        $ser = '';
        if ($isSpecial) {
            $unit = $unit !== '' ? $unit : ($units[$item] ??= eppPlSiteUnit($item, $site));
            $ser = $s['itemSer'] !== '' ? $s['itemSer']
                : ($series[$item] ??= trim((string)(multiRec("SELECT ITEM_SER FROM BCS_ITEM WHERE ITEM_CODE = :p_item", [':p_item' => $item])[0]['ITEM_SER'] ?? '')));
        }
        $b = [':p_pl' => $pl, ':p_item' => $item, ':p_ser' => $ser, ':p_unit' => mb_substr($unit, 0, 3), ':p_type' => $s['listType'],
              ':p_slab' => $slabNo, ':p_from' => $s['effFrom'], ':p_to' => $s['effTo'], ':p_lf' => $s['lotFrom'], ':p_lt' => $s['lotTo'],
              ':p_rate' => $s['rate'], ':p_status' => $isSpecial ? 'A' : 'N', ':p_by' => $by];
        eppItemExec(
            "INSERT INTO BCS_PRICE_LIST_DETAILS (ID, PRICE_LIST, ITEM_SER, ITEM_CODE, UNIT, LIST_TYPE, SLAB_NO, EFF_FROM, EFF_TO,
                                                 LOT_NO_FROM, LOT_NO_TO, RATE, STATUS, CHG_ON, CHG_BY)
             SELECT NULL, :p_pl, :p_ser, :p_item, :p_unit, :p_type, NVL(" . eppItemNumSql(':p_slab') . ", NVL(MAX(SLAB_NO), 0) + 1),
                    " . eppPlDateSql(':p_from') . ", " . eppPlDateSql(':p_to') . ", :p_lf, :p_lt, " . eppItemNumSql(':p_rate') . ",
                    :p_status, SYSDATE, :p_by
               FROM BCS_PRICE_LIST_DETAILS WHERE PRICE_LIST = :p_pl AND ITEM_CODE = :p_item",
            $b
        );
    }
    oci_commit($sql___func___con);

    $added = count($todo);
    apiResponse(true, "{$added} slab" . ($added === 1 ? '' : 's') . " uploaded" . ($unchanged ? ", {$unchanged} unchanged skipped" : '') . ".", [
        'added' => $added, 'unchanged' => $unchanged,
    ]);
} catch (Throwable $e) {
    eppAcFail($e, "uploadPriceList", "Unable to upload the file. Please try again.");
}

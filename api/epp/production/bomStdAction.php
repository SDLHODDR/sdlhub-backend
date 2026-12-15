<?php
/*
 * BOM (Standard), and the BOM page through bomAction.php: changes a saved BOM's items and other details. Any change on
 * the BOM page sets the BOM back to not sent (eppBomChanged).
 * Request:  POST { id, action, ... }
 *   addItem     { operation, itemCode, quantity, reqType }   removeItem { lineId }
 *   addAlt      { itemCode, altCode, quantity }              removeAlt  { lineId }
 *   addProd     { itemCode, quantity }                       removeProd { itemCode }
 *   addTest     { operation, testId }                        removeTest { operation, testId }
 *   saveDays    { days: [{ operation, days }] }              (empty days: not kept)
 *   inherit     { kind: lot | qc, itemCode }                 (empty item: none)
 * BOM page only: addItem also takes actId; saveTimes, saveRate, addMap, removeMap, send (bomCommon.php, eppBomAct)
 * Response: as getBomStd.php?part=bom; field errors by the names above (days: day_<operation>)
 */

require_once __DIR__ . "/bomStdCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    $S = EPP_BSD_S;
    eppBsdAccess($empCode);
    $site = eppBsdSite();
    $bom = mb_strtoupper(trim((string)($data['id'] ?? '')));
    $h = eppBsdRow($bom, $site, true);

    $in = fn($k) => trim((string)(is_scalar($data[$k] ?? '') ? ($data[$k] ?? '') : ''));
    $item = $in('itemCode');
    $lineId = $in('lineId');
    $n = fn($b) => eppBsdNum($b);
    $by = fn($table) => eppItemBy($empCode, $table, 'CHG_BY');
    $exists = fn($sql, $b) => !empty(multiRec("SELECT 1 AS OK FROM {$sql} AND ROWNUM = 1", $b));
    $errors = [];
    $opName = EPP_BSD_MAIN ? 'stage' : 'operation';
    /** The operation, when one of the BOM's current items has it; else an error. */
    $operation = function () use ($in, $exists, $n, $bom, $S, $opName, &$errors): string {
        $op = $in('operation');
        if ($op === '' || !is_numeric($op)) {
            $errors['operation'] = "Please select the {$opName}.";
        } elseif (!$exists("BCS_BOMDET{$S} D WHERE D.BOM_CODE = :p_bom AND D.OPERATION = {$n(':p_op')} AND " . EPP_BSD_CURRENT, [':p_bom' => $bom, ':p_op' => $op])) {
            $errors['operation'] = ucfirst($opName) . " {$op} has no items on this BOM.";
        }
        return $op;
    };
    // A ROWID (bomStdCommon.php, eppBsdLoad).
    if ((in_array($in('action'), ['removeItem', 'removeAlt', 'removeMap'], true) || $lineId !== '') && !preg_match('~^[A-Za-z0-9+/]{18}$~', $lineId)) {
        apiResponse(false, "Invalid line.", null, 400);
    }

    switch ($in('action')) {
        case 'addItem':
            $op = eppBsdCheckNum($errors, 'operation', $opName, $in('operation'), "BCS_BOMDET{$S}", 'OPERATION', true);
            $qty = eppBsdCheckNum($errors, 'quantity', 'quantity', $in('quantity'), "BCS_BOMDET{$S}", 'QTY_PER', true);
            $req = $in('reqType');
            if ($req !== '' && !in_array($req, array_column(EPP_BSD_REQ_TYPES, 'value'), true)) {
                $errors['reqType'] = "Please select the type from the list.";
            }
            $act = $in('actId');
            if (EPP_BSD_MAIN && ($act === '' || !$exists("BCS_PROD_ACTIVITY P WHERE TO_CHAR(P.ACT_ID) = :p_act", [':p_act' => $act]))) {
                $errors['actId'] = "Please select the activity.";
            }
            if ($item === '') {
                $errors['itemCode'] = "Please select the item.";
            } elseif ($item === trim((string)$h['ITEM_CODE'])) {
                $errors['itemCode'] = "This is the item the BOM makes.";
            } elseif (!eppBsdItems($site, 'site', '', '', $item)) {
                $errors['itemCode'] = "{$item} isn't an item of this company.";
            } elseif ($op !== '' && $exists("BCS_BOMDET{$S} D WHERE D.BOM_CODE = :p_bom AND D.ITEM_CODE = :p_item AND D.OPERATION = {$n(':p_op')} AND " . EPP_BSD_CURRENT,
                [':p_bom' => $bom, ':p_item' => $item, ':p_op' => $op])) {
                $errors['itemCode'] = "{$item} is already on {$opName} {$op}.";
            }
            eppBsdStopOnErrors($errors);
            $b = [':p_bom' => $bom, ':p_item' => $item, ':p_op' => $op, ':p_qty' => $qty, ':p_req' => $req ?: null, ':p_site' => $site, ':p_by' => $by("BCS_BOMDET{$S}")];
            [$col, $val] = EPP_BSD_MAIN ? ['ACT_ID, ', ':p_act, '] : ['', ''];
            if (EPP_BSD_MAIN) {
                $b[':p_act'] = $act;
            }
            eppItemExec(
                "INSERT INTO BCS_BOMDET{$S} ({$col}BOM_CODE, ITEM_CODE, OPERATION, QTY_PER, REQ_TYPE, EFF_FROM, UNIT, CHG_ON, CHG_BY)
                 VALUES ({$val}:p_bom, :p_item, {$n(':p_op')}, {$n(':p_qty')}, :p_req, SYSDATE,
                         (SELECT MAX(S.UNIT) FROM BCS_SITE_ITEMS S WHERE S.ITEM_CODE = :p_item AND S.SITE_CODE = :p_site), SYSDATE, :p_by)",
                $b
            );
            $msg = "Item {$item} added.";
            break;

        case 'removeItem':
            $b = [':p_bom' => $bom, ':p_id' => $lineId];
            $line = multiRec("SELECT D.ITEM_CODE FROM BCS_BOMDET{$S} D WHERE D.BOM_CODE = :p_bom AND D.ROWID = CHARTOROWID(:p_id) AND " . EPP_BSD_CURRENT, $b);
            if (!$line) {
                eppBsdStopOnErrors(['lineId' => "This item was already removed. Please open the BOM again."]);
            }
            $item = trim((string)$line[0]['ITEM_CODE']);
            // Added today: it was never in use. Else it ends yesterday (the old page's way).
            $d = $b;
            if (eppItemExec("DELETE FROM BCS_BOMDET{$S} WHERE BOM_CODE = :p_bom AND ROWID = CHARTOROWID(:p_id) AND EFF_FROM >= TRUNC(SYSDATE)", $d) < 1) {
                $rate = EPP_BSD_MAIN ? 'EFF_COST = NULL, ' : ''; // no longer the by products' rate item
                $u = $b + [':p_by' => $by("BCS_BOMDET{$S}")];
                eppItemExec("UPDATE BCS_BOMDET{$S} SET VALID_UPTO = TRUNC(SYSDATE) - 1, {$rate}CHG_ON = SYSDATE, CHG_BY = :p_by WHERE BOM_CODE = :p_bom AND ROWID = CHARTOROWID(:p_id)", $u);
            }
            if (!$exists("BCS_BOMDET{$S} D WHERE D.BOM_CODE = :p_bom AND D.ITEM_CODE = :p_item AND " . EPP_BSD_CURRENT, [':p_bom' => $bom, ':p_item' => $item])) {
                $a = [':p_bom' => $bom, ':p_item' => $item];
                eppItemExec("UPDATE BCS_BOM_ALT{$S} SET CONFIRMED = 'D' WHERE BOM_CODE = :p_bom AND ITEM_CODE = :p_item", $a);
                foreach (['ITEM_CODE_LOT', 'ITEM_CODE_QC'] as $col) {
                    eppItemExec("UPDATE BCS_BOM{$S} SET {$col} = NULL WHERE BOM_CODE = :p_bom AND {$col} = :p_item", $a);
                }
            }
            $msg = "Item {$item} removed.";
            break;

        case 'addAlt':
            $alt = $in('altCode');
            $qty = eppBsdCheckNum($errors, 'quantity', 'quantity', $in('quantity'), "BCS_BOM_ALT{$S}", 'QUANTITY', true);
            if ($item === '') {
                $errors['itemCode'] = "Please select the item.";
            } elseif (!$exists("BCS_BOMDET{$S} D WHERE D.BOM_CODE = :p_bom AND D.ITEM_CODE = :p_item AND " . EPP_BSD_CURRENT, [':p_bom' => $bom, ':p_item' => $item])) {
                $errors['itemCode'] = "{$item} isn't an item of this BOM.";
            }
            if ($alt === '') {
                $errors['altCode'] = "Please select the alternative item.";
            } elseif (!eppBsdItems($site, 'alt', '', $bom, $alt)) {
                $errors['altCode'] = "{$alt} can't be an alternative: it isn't an item of this company, or is already on this BOM.";
            } elseif ($exists("BCS_BOM_ALT{$S} A WHERE A.BOM_CODE = :p_bom AND A.ITEM_CODE = :p_item AND A.ITEM_CODE_ALT = :p_alt AND NVL(A.CONFIRMED, 'Y') <> 'D'",
                [':p_bom' => $bom, ':p_item' => $item, ':p_alt' => $alt])) {
                $errors['altCode'] = "{$alt} is already an alternative of {$item}.";
            }
            eppBsdStopOnErrors($errors);
            $b = [':p_bom' => $bom, ':p_item' => $item, ':p_alt' => $alt, ':p_qty' => $qty, ':p_by' => $by("BCS_BOM_ALT{$S}")];
            eppItemExec(
                "INSERT INTO BCS_BOM_ALT{$S} (BOM_CODE, ITEM_CODE, ITEM_REF, ITEM_CODE_ALT, QUANTITY, CONFIRMED, CONF_DATE, CHG_ON, CHG_BY)
                 VALUES (:p_bom, :p_item, :p_item, :p_alt, {$n(':p_qty')}, 'Y', SYSDATE, SYSDATE, :p_by)",
                $b
            );
            $msg = "Alternative item added.";
            break;

        case 'removeAlt':
            $b = [':p_bom' => $bom, ':p_id' => $lineId];
            eppItemExec("DELETE FROM BCS_BOM_ALT{$S} WHERE BOM_CODE = :p_bom AND ROWID = CHARTOROWID(:p_id)", $b);
            $msg = "Alternative item removed.";
            break;

        case 'addProd':
            $qty = eppBsdCheckNum($errors, 'quantity', 'quantity', $in('quantity'), "BCS_BOM_BY{$S}", 'QUANTITY', true);
            if ($item === '') {
                $errors['itemCode'] = "Please select the item.";
            } elseif (!eppBsdItems($site, 'site', '', '', $item)) {
                $errors['itemCode'] = "{$item} isn't an item of this company.";
            } elseif ($exists("BCS_BOM_BY{$S} A WHERE A.BOM_CODE = :p_bom AND A.ITEM_CODE = :p_item", [':p_bom' => $bom, ':p_item' => $item])) {
                $errors['itemCode'] = "{$item} is already a by product of this BOM.";
            }
            eppBsdStopOnErrors($errors);
            $b = [':p_bom' => $bom, ':p_item' => $item, ':p_qty' => $qty, ':p_by' => $by("BCS_BOM_BY{$S}")];
            eppItemExec(
                "INSERT INTO BCS_BOM_BY{$S} (BOM_CODE, ITEM_CODE, ITEM_REF, QUANTITY, CHG_ON, CHG_BY) VALUES (:p_bom, :p_item, :p_item, {$n(':p_qty')}, SYSDATE, :p_by)",
                $b
            );
            $msg = "By product added.";
            break;

        case 'removeProd':
            $b = [':p_bom' => $bom, ':p_item' => $item];
            eppItemExec("DELETE FROM BCS_BOM_BY{$S} WHERE BOM_CODE = :p_bom AND ITEM_CODE = :p_item", $b);
            if (EPP_BSD_MAIN && !$exists("BCS_BOM_BY A WHERE A.BOM_CODE = :p_bom", [':p_bom' => $bom])) {
                $b = [':p_bom' => $bom];
                eppItemExec("UPDATE BCS_BOMDET SET EFF_COST = NULL WHERE BOM_CODE = :p_bom AND EFF_COST = 'N'", $b);
            }
            $msg = "By product removed.";
            break;

        case 'addTest':
            $op = $operation();
            $test = $in('testId');
            if ($test === '' || !ctype_digit($test) || !$exists("BCS_INTRM_TEST T WHERE T.ID = TO_NUMBER(:p_t)", [':p_t' => $test])) {
                $errors['testId'] = "Please select the intermediate description.";
            } elseif (!$errors && $exists("BCS_BOM_INTRM_TEST{$S} A WHERE A.BOM_CODE = :p_bom AND A.INTRM_ID = TO_NUMBER(:p_t) AND A.OPERATION = {$n(':p_op')}",
                [':p_bom' => $bom, ':p_t' => $test, ':p_op' => $op])) {
                $errors['testId'] = "This test is already on {$opName} {$op}.";
            }
            eppBsdStopOnErrors($errors);
            $b = [':p_bom' => $bom, ':p_op' => $op, ':p_t' => $test, ':p_by' => $by("BCS_BOM_INTRM_TEST{$S}")];
            eppItemExec(
                "INSERT INTO BCS_BOM_INTRM_TEST{$S} (BOM_CODE, OPERATION, INTRM_ID, CHG_ON, CHG_BY) VALUES (:p_bom, {$n(':p_op')}, TO_NUMBER(:p_t), SYSDATE, :p_by)",
                $b
            );
            $msg = "Intermediate test added.";
            break;

        case 'removeTest':
            $op = $in('operation');
            $test = $in('testId');
            if (!is_numeric($op) || !ctype_digit($test)) {
                apiResponse(false, "Invalid test.", null, 400);
            }
            $b = [':p_bom' => $bom, ':p_op' => $op, ':p_t' => $test];
            eppItemExec("DELETE FROM BCS_BOM_INTRM_TEST{$S} WHERE BOM_CODE = :p_bom AND OPERATION = {$n(':p_op')} AND INTRM_ID = TO_NUMBER(:p_t)", $b);
            $msg = "Intermediate test removed.";
            break;

        case 'saveDays':
            $ops = array_map(fn($r) => eppBsdVal($r['OPR']), multiRec(
                "SELECT DISTINCT " . eppBsdTxt('D.OPERATION') . " AS OPR FROM BCS_BOMDET{$S} D WHERE D.BOM_CODE = :p_bom AND " . EPP_BSD_CURRENT, [':p_bom' => $bom]
            ) ?: []);
            $days = [];
            foreach (is_array($data['days'] ?? null) ? $data['days'] : [] as $d) {
                $op = is_array($d) ? trim((string)($d['operation'] ?? '')) : '';
                if (!in_array($op, $ops, true)) {
                    continue; // an operation without items any more
                }
                $v = trim((string)($d['days'] ?? ''));
                if ($v !== '' && (float)$v === 0.0 && is_numeric($v)) {
                    $days[$op] = '0'; // done the same day
                } elseif (($v = eppBsdCheckNum($errors, "day_{$op}", 'days', $v, "BCS_BOM_TIMESPAN{$S}", 'OPR_DAYS')) !== '') {
                    $days[$op] = $v;
                }
            }
            eppBsdStopOnErrors($errors);
            $b = [':p_bom' => $bom];
            eppItemExec("DELETE FROM BCS_BOM_TIMESPAN{$S} WHERE BOM_CODE = :p_bom", $b);
            foreach ($days as $op => $v) {
                $b = [':p_bom' => $bom, ':p_op' => (string)$op, ':p_days' => $v, ':p_by' => $by("BCS_BOM_TIMESPAN{$S}")];
                eppItemExec("INSERT INTO BCS_BOM_TIMESPAN{$S} (BOM_CODE, OPERATION, OPR_DAYS, CHG_ON, CHG_BY) VALUES (:p_bom, {$n(':p_op')}, {$n(':p_days')}, SYSDATE, :p_by)", $b);
            }
            $msg = "Operation days saved.";
            break;

        case 'inherit':
            $col = ['lot' => 'ITEM_CODE_LOT', 'qc' => 'ITEM_CODE_QC'][$in('kind')] ?? null;
            if ($col === null || (int)$h['SELLABLE'] < 1) {
                apiResponse(false, "This BOM's item can't inherit a lot or QC result.", null, 400);
            }
            if ($item !== '' && !$exists("BCS_BOMDET{$S} D WHERE D.BOM_CODE = :p_bom AND D.ITEM_CODE = :p_item AND " . EPP_BSD_CURRENT, [':p_bom' => $bom, ':p_item' => $item])) {
                eppBsdStopOnErrors(['itemCode' => "{$item} isn't an item of this BOM."]);
            }
            $b = [':p_item' => $item ?: null, ':p_bom' => $bom, ':p_by' => $by("BCS_BOM{$S}")];
            eppItemExec("UPDATE BCS_BOM{$S} SET {$col} = :p_item, CHG_ON = SYSDATE, CHG_BY = :p_by WHERE BOM_CODE = :p_bom", $b);
            $what = $in('kind') === 'lot' ? 'Lot' : 'QC result';
            $msg = $item !== '' ? "{$what} is inherited from {$item}." : "{$what} isn't inherited any more.";
            break;

        default:
            $msg = EPP_BSD_MAIN ? eppBomAct($in('action'), $h, $site, $data, $empCode) : null;
            if ($msg === null) {
                apiResponse(false, "Invalid action.", null, 400);
            }
    }
    if (EPP_BSD_MAIN && $in('action') !== 'send') {
        eppBomChanged($bom, $empCode);
    }
    oci_commit($sql___func___con);

    apiResponse(true, $msg, eppBsdLoad($bom, $site));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("bomStdAction: " . $e->getMessage());
    if ($e->getCode() === 1) { // unique key
        apiResponse(false, "This is already on the BOM.", null, 409);
    }
    apiResponse(false, "Unable to save. Please try again.", null, 500);
}

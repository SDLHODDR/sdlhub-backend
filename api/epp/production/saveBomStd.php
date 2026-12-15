<?php
/*
 * BOM (Standard), and the BOM page through saveBom.php: saves a new BOM, or changes one. A saved BOM of the BOM page
 * is to be sent for authorization (again).
 * Request:  POST { bomCode?, itemCode, descr, batchQty, minQty, maxQty, yieldPerc, unit, active, type, base }
 * Response: as getBomStd.php?part=bom; field errors by those names
 */

require_once __DIR__ . "/bomStdCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    $S = EPP_BSD_S;
    eppBsdAccess($empCode);
    $site = eppBsdSite();
    $bom = mb_strtoupper(trim((string)($data['bomCode'] ?? '')));
    $item = trim((string)($data['itemCode'] ?? ''));
    $descr = eppItemText($data['descr'] ?? '');
    $unit = trim((string)($data['unit'] ?? ''));
    $active = ($data['active'] ?? 'Y') === 'N' ? 'N' : 'Y';
    $type = in_array($data['type'] ?? '', ['R', 'D'], true) ? $data['type'] : 'B';
    $base = ($data['base'] ?? 'N') === 'Y' ? 'Y' : 'N';

    $old = $bom !== '' ? eppBsdRow($bom, $site, true) : null;
    $was = fn($col) => trim((string)($old[$col] ?? ''));

    $errors = [];
    if ($item === '') {
        $errors['itemCode'] = "Please select the item.";
    } elseif ($item !== $was('ITEM_CODE')) {
        if (!eppBsdItems($site, 'main', '', '', $item)) {
            $errors['itemCode'] = "{$item} isn't an item of this company with BOM enabled.";
        } elseif ($old && multiRec("SELECT 1 AS OK FROM BCS_BOMDET{$S} D WHERE D.BOM_CODE = :p_bom AND D.ITEM_CODE = :p_item AND " . EPP_BSD_CURRENT . " AND ROWNUM = 1",
            [':p_bom' => $bom, ':p_item' => $item])) {
            $errors['itemCode'] = "{$item} is one of this BOM's own items.";
        }
    }
    $max = min(120, eppBsdSize("BCS_BOM{$S}", 'DESCR') ?: 120);
    if ($descr === '') {
        $errors['descr'] = "Please enter the description.";
    } elseif (mb_strlen($descr) > $max) {
        $errors['descr'] = "Description can be at most {$max} characters.";
    } elseif (!EPP_BSD_MAIN && $descr !== mb_strtoupper($was('DESCR'))) { // the old BOM page allowed it
        $dup = multiRec(
            "SELECT MAX(BOM_CODE) AS C FROM BCS_BOM{$S} WHERE UPPER(TRIM(DESCR)) = :p_d AND BOM_CODE <> NVL(:p_bom, '#')",
            [':p_d' => $descr, ':p_bom' => $bom === '' ? null : $bom]
        );
        if (trim((string)($dup[0]['C'] ?? '')) !== '') {
            $errors['descr'] = "This description is already used by " . trim((string)$dup[0]['C']) . ".";
        }
    }
    $batch = eppBsdCheckNum($errors, 'batchQty', 'batch quantity', $data['batchQty'] ?? '', "BCS_BOM{$S}", 'BATCH_QTY', true);
    $min = eppBsdCheckNum($errors, 'minQty', 'minimum batch quantity', $data['minQty'] ?? '', "BCS_BOM{$S}", 'MIN_BATCH_QTY');
    $maxQ = eppBsdCheckNum($errors, 'maxQty', 'maximum batch quantity', $data['maxQty'] ?? '', "BCS_BOM{$S}", 'MAX_BATCH_QTY');
    $yield = eppBsdCheckNum($errors, 'yieldPerc', 'yield', $data['yieldPerc'] ?? '', "BCS_BOM{$S}", 'YIELD_PERC');
    if ($min !== '' && $maxQ !== '' && (float)$min > (float)$maxQ) {
        $errors['maxQty'] = "The maximum batch quantity can't be below the minimum.";
    }
    if ($unit === '') {
        $errors['unit'] = "Please select the unit.";
    } elseif ($unit !== $was('UNIT') && !multiRec("SELECT 1 AS OK FROM BCS_UOM WHERE UNIT = :p_u AND STATUS = 'A'", [':p_u' => $unit])) {
        $errors['unit'] = "Please select a unit from the list.";
    }
    // Only when newly ticked: a BOM that already is a base one can be saved.
    if ($base === 'Y' && $item !== '' && ($was('BASE') !== 'Y' || $item !== $was('ITEM_CODE')) && ($other = eppBsdOtherBase($item, $bom)) !== '') {
        $errors['base'] = "{$other} is already the base BOM of this item.";
    }
    eppBsdStopOnErrors($errors);

    $n = fn($b) => eppBsdNum($b);
    if (EPP_BSD_MAIN && $old && [$item, $descr, $unit, $active, $type, $base] === [$was('ITEM_CODE'), mb_strtoupper($was('DESCR')), $was('UNIT'),
            $was('ACTIVE') === 'N' ? 'N' : 'Y', in_array($was('TYPE'), ['R', 'D'], true) ? $was('TYPE') : 'B', $was('BASE') === 'Y' ? 'Y' : 'N']
        && [(float)$batch, (float)$min, (float)$maxQ, (float)$yield] === [(float)$was('BATCH'), (float)$was('MINQ'), (float)$was('MAXQ'), (float)$was('YLD')]) {
        oci_rollback($sql___func___con);
        apiResponse(false, "Nothing was changed.", null, 400); // an authorized BOM stays authorized
    }
    $b = [
        ':p_item' => $item, ':p_descr' => $descr, ':p_batch' => $batch, ':p_min' => $min ?: null, ':p_max' => $maxQ ?: null, ':p_yield' => $yield ?: null,
        ':p_unit' => $unit, ':p_active' => $active, ':p_type' => $type, ':p_base' => $base, ':p_by' => eppItemBy($empCode, "BCS_BOM{$S}", 'CHG_BY'),
        ':p_site' => $site,
    ];
    if ($old) {
        $b[':p_bom'] = $bom;
        eppItemExec(
            "UPDATE BCS_BOM{$S} SET ITEM_CODE = :p_item, DESCR = :p_descr, BATCH_QTY = {$n(':p_batch')}, MIN_BATCH_QTY = {$n(':p_min')},
                    MAX_BATCH_QTY = {$n(':p_max')}, YIELD_PERC = {$n(':p_yield')}, UNIT = :p_unit, ACTIVE = :p_active, TYPE = :p_type, BASE = :p_base,
                    " . (EPP_BSD_MAIN ? '' : "CONFIRMED = 'Y', CONF_DATE = TRUNC(SYSDATE), ") . "CHG_ON = SYSDATE, CHG_BY = :p_by
              WHERE BOM_CODE = :p_bom AND SITE_CODE = :p_site",
            $b
        );
        if (EPP_BSD_MAIN) {
            eppBomChanged($bom, $empCode);
        }
    } elseif (EPP_BSD_MAIN) {
        $b[':p_bom'] = $bom = eppBomNewCode($site);
    } else {
        // The site's own sequence, as the old page; a number another site already has is passed over.
        if (!preg_match('/^[A-Z0-9]{1,10}$/', $site)) {
            apiResponse(false, "Invalid company code.", null, 400);
        }
        // The table has no unique key and the sequences can be far behind the numbers in use (SDLPN's was at 3 with 255 BOMs).
        $used = array_flip(array_map(fn($r) => trim((string)$r['C']), multiRec("SELECT DISTINCT BOM_CODE AS C FROM BCS_BOM{$S}") ?: []));
        for ($i = 0; $i < 5000 && $bom === ''; $i++) {
            $seq = multiRec("SELECT TO_CHAR(TRAN_BOM_STD_{$site}_SEQ.NEXTVAL) AS NO FROM DUAL");
            $no = trim((string)($seq[0]['NO'] ?? ''));
            if ($no === '') {
                error_log("saveBomStd: no number from TRAN_BOM_STD_{$site}_SEQ");
                apiResponse(false, "Unable to generate the BOM number for {$site}: its sequence TRAN_BOM_STD_{$site}_SEQ isn't set up.", null, 500);
            }
            $try = 'BOM' . str_pad($no, 5, '0', STR_PAD_LEFT);
            if (!isset($used[$try])) {
                $bom = $try;
            }
        }
        if ($bom === '') {
            apiResponse(false, "Unable to find a free BOM number. Please try again.", null, 500);
        }
        $b[':p_bom'] = $bom;
    }
    if (!$old) {
        $confirmed = EPP_BSD_MAIN ? "'N', NULL" : "'Y', TRUNC(SYSDATE)";
        eppItemExec(
            "INSERT INTO BCS_BOM{$S} (BOM_CODE, SITE_CODE, ITEM_CODE, DESCR, BATCH_QTY, MIN_BATCH_QTY, MAX_BATCH_QTY, YIELD_PERC, UNIT, ACTIVE, TYPE, BASE,
                                      CONFIRMED, CONF_DATE, CHG_ON, CHG_BY)
             VALUES (:p_bom, :p_site, :p_item, :p_descr, {$n(':p_batch')}, {$n(':p_min')}, {$n(':p_max')}, {$n(':p_yield')}, :p_unit, :p_active, :p_type, :p_base,
                     {$confirmed}, SYSDATE, :p_by)",
            $b
        );
    }
    oci_commit($sql___func___con);

    apiResponse(true, "BOM {$bom} " . ($old ? "updated." : "saved."), eppBsdLoad($bom, $site));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveBomStd: " . $e->getMessage());
    apiResponse(false, "Unable to save the BOM. Please try again.", null, 500);
}

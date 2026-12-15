<?php
/*
 * EPP > Production > Masters > BOM (Standard) (old bom_std.php / bom_std_details.php / bom_std_sv.php): an item's standard
 * bill of materials.
 *
 *   BCS_BOM_STD             the BOM: BOM_CODE ('BOM' + 5 digits of the site's sequence tran_bom_std_<site>_seq), SITE_CODE,
 *                           ITEM_CODE, DESCR, BATCH_QTY, MIN_ / MAX_BATCH_QTY, YIELD_PERC, UNIT, ACTIVE Y/N, TYPE B normal /
 *                           R reprocess / D disintegration, BASE Y/N (one BOM per item), ITEM_CODE_LOT / ITEM_CODE_QC (the
 *                           line whose lot number / QC result the product inherits; items of a sellable series only).
 *   BCS_BOMDET_STD          its items per operation: QTY_PER, UNIT (the site item's), REQ_TYPE P / S / F, EFF_FROM, VALID_UPTO.
 *                           An item is never deleted but ended (VALID_UPTO = yesterday), as the old page.
 *   BCS_BOM_ALT_STD         alternatives of its items (CONFIRMED 'D' once the item is removed).
 *   BCS_BOM_BY_STD          by-products.
 *   BCS_BOM_TIMESPAN_STD    days per operation.
 *   BCS_BOM_INTRM_TEST_STD  intermediate tests per operation (BCS_INTRM_TEST).
 *
 * No authorization, as the old page in effect: every save set CONFIRMED 'Y', so its Send For Authorization button never
 * showed (and its "bom" task opens the other BOM page).
 *
 * The BOM page (bomCommon.php) runs the same code on the tables without _STD: EPP_BSD_S is the tables' suffix. It adds
 * an activity per item, stage times, process mapping and authorization.
 *
 * Changed from the old page:
 * - saving the BOM no longer empties its columns that aren't on the form (remarks, usage type, ...);
 * - an item that was removed can be added again (the old check also counted ended lines);
 * - an item added today and removed today is deleted (its end date would be before its start);
 * - removing an item ends only that line, drops its alternatives only when no other operation has it, and clears the
 *   lot / QC inheritance when it was that item;
 * - removed alternatives aren't listed; alternatives, by-products and tests can't be added twice;
 * - operation days keep what was entered before (the old popup opened empty and replaced everything);
 * - every change checks the BOM is the chosen company's.
 */

require_once __DIR__ . "/../vendor/vendorCommon.php"; // eppVndSizes
require_once __DIR__ . "/../item/itemCommon.php";     // eppItemAccess, eppItemOpts, eppItemText, eppItemNumError, eppItemExec

/** Suffix of the tables: '_STD' here, '' for the BOM page (set by bomCommon.php). */
defined('EPP_BSD_S') || define('EPP_BSD_S', '_STD');
/** The BOM page, with authorization. */
const EPP_BSD_MAIN = EPP_BSD_S === '';
const EPP_BSD_PROC = EPP_BSD_MAIN ? '%bom.php' : '%bom_std.php'; // or edit_...
const EPP_BSD_SCREEN = EPP_BSD_MAIN ? 'BOM' : 'BOM (Standard)';
const EPP_BSD_TABLES = ['BCS_BOM' . EPP_BSD_S, 'BCS_BOMDET' . EPP_BSD_S, 'BCS_BOM_ALT' . EPP_BSD_S, 'BCS_BOM_BY' . EPP_BSD_S, 'BCS_BOM_TIMESPAN' . EPP_BSD_S, 'BCS_BOM_INTRM_TEST' . EPP_BSD_S];
const EPP_BSD_TYPES = [['value' => 'B', 'label' => 'Normal'], ['value' => 'R', 'label' => 'Reprocess'], ['value' => 'D', 'label' => 'Disintegration']];
const EPP_BSD_REQ_TYPES = [['value' => 'P', 'label' => 'Proportionate'], ['value' => 'S', 'label' => 'Slab'], ['value' => 'F', 'label' => 'Fixed']];
/** A line that is still in use. */
const EPP_BSD_CURRENT = "(D.VALID_UPTO IS NULL OR D.VALID_UPTO >= TRUNC(SYSDATE))";

/** Stops without access. $view: who may authorize BOMs can open them too. */
function eppBsdAccess(string $empCode, bool $view = false): string
{
    return eppItemAccess($empCode, EPP_BSD_PROC, EPP_BSD_SCREEN, EPP_BSD_MAIN ? 'bom' : null, !(EPP_BSD_MAIN && $view));
}

/** The EPP site chosen for this login; stops when none. */
function eppBsdSite(): string
{
    $site = eppTaskSite();
    if ($site === '') {
        apiResponse(false, "Please choose the EPP year and company first.", null, 400);
    }
    return $site;
}

function eppBsdSize(string $table, string $column)
{
    return eppVndSizes(EPP_BSD_TABLES)[$table][$column] ?? 0;
}

/** A number column as text with a point. */
function eppBsdTxt(string $col): string
{
    return "TO_CHAR({$col}, 'TM9', 'NLS_NUMERIC_CHARACTERS=''.,''')";
}

/** A number bind (empty = NULL), up to 8 decimals. */
function eppBsdNum(string $bind): string
{
    return "TO_NUMBER({$bind}, '999999999999999999D99999999', 'NLS_NUMERIC_CHARACTERS=''.,''')";
}

/** Numbers from eppBsdTxt(): '.5' -> '0.5'. */
function eppBsdVal($v): string
{
    $s = trim((string)$v);
    return $s !== '' && $s[0] === '.' ? "0{$s}" : $s;
}

/** Checks a posted number against its column; adds to $errors. Returns it as text, '' when empty or wrong. */
function eppBsdCheckNum(array &$errors, string $field, string $label, $raw, string $table, string $column, bool $required = false): string
{
    $v = trim((string)$raw);
    if ($v === '') {
        if ($required) {
            $errors[$field] = "Please enter the {$label}.";
        }
        return '';
    }
    $e = eppItemNumError($v, eppBsdSize($table, $column), $label);
    if ($e === '' && strlen(explode('.', $v, 2)[1] ?? '') > 8) {
        $e = ucfirst($label) . " has too many decimals.";
    }
    if ($e === '' && (float)$v <= 0) {
        $e = ucfirst($label) . " must be above 0.";
    }
    if ($e !== '') {
        $errors[$field] = $e;
        return '';
    }
    return $v;
}

function eppBsdStopOnErrors(array $errors): void
{
    if ($errors) {
        global $sql___func___con;
        oci_rollback($sql___func___con);
        apiResponse(false, reset($errors), null, 400, $errors);
    }
}

/** Y authorized, T pending authorization, N not sent (also when empty). BOM (Standard) has no authorization. */
function eppBsdStatus($confirmed): string
{
    $c = trim((string)$confirmed);
    return in_array($c, ['Y', 'T'], true) ? $c : 'N';
}

/** The site's BOMs for the picker, last changed first (the numbers have several prefixes, so they don't sort by age): [{value, label}]. */
function eppBsdList(string $site): array
{
    $S = EPP_BSD_S;
    return eppItemOpts(multiRec(
        "SELECT BOM_CODE AS V, DESCR AS D FROM BCS_BOM{$S} WHERE SITE_CODE = :p_site ORDER BY CHG_ON DESC NULLS LAST, BOM_CODE DESC",
        [':p_site' => $site]
    ));
}

/** The site's BOMs for the table view (all fields), last changed first. */
function eppBsdRows(string $site): array
{
    $S = EPP_BSD_S;
    $types = array_column(EPP_BSD_TYPES, 'label', 'value');
    return array_map(fn($r) => [
        'code'      => trim((string)$r['BOM_CODE']),
        'item'      => trim((string)$r['ITEM_CODE']) . ' - ' . trim((string)$r['ITEM_DESCR']),
        'descr'     => trim((string)$r['DESCR']),
        'batchQty'  => eppBsdVal($r['BATCH']),
        'minQty'    => eppBsdVal($r['MINQ']),
        'maxQty'    => eppBsdVal($r['MAXQ']),
        'yieldPerc' => eppBsdVal($r['YLD']),
        'unit'      => trim((string)$r['UNIT']),
        'type'      => $types[trim((string)$r['TYPE'])] ?? $types['B'],
        'base'      => trim((string)$r['BASE']) === 'Y' ? 'Yes' : 'No',
        'active'    => trim((string)$r['ACTIVE']) === 'N' ? 'No' : 'Yes',
        'items'     => (int)$r['ITEMS'],
        'status'    => eppBsdStatus($r['CONFIRMED']),
        'changedOn' => (string)$r['ON_TXT'],
        'changedBy' => trim((string)($r['BY_NAME'] ?? '')),
    ], multiRec(
        "SELECT B.BOM_CODE, B.ITEM_CODE, I.DESCR AS ITEM_DESCR, B.DESCR, " . eppBsdTxt('B.BATCH_QTY') . " AS BATCH, " . eppBsdTxt('B.MIN_BATCH_QTY') . " AS MINQ,
                " . eppBsdTxt('B.MAX_BATCH_QTY') . " AS MAXQ, " . eppBsdTxt('B.YIELD_PERC') . " AS YLD, B.UNIT, B.TYPE, B.BASE, B.ACTIVE, B.CONFIRMED, NVL(L.CNT, 0) AS ITEMS,
                TO_CHAR(B.CHG_ON, 'DD-Mon-YYYY') AS ON_TXT, NVL(GET_EMP_NAME(B.CHG_BY), B.CHG_BY) AS BY_NAME
           FROM BCS_BOM{$S} B
           LEFT JOIN BCS_ITEM I ON I.ITEM_CODE = B.ITEM_CODE
           LEFT JOIN (SELECT D.BOM_CODE, COUNT(*) AS CNT FROM BCS_BOMDET{$S} D WHERE " . EPP_BSD_CURRENT . " GROUP BY D.BOM_CODE) L ON L.BOM_CODE = B.BOM_CODE
          WHERE B.SITE_CODE = :p_site
          ORDER BY B.CHG_ON DESC NULLS LAST, B.BOM_CODE DESC",
        [':p_site' => $site]
    ) ?: []);
}

/**
 * Items matching $q for a picker, at most 50: 'main' the site's items of BOM series, 'site' any of the site's items,
 * 'alt' the site's items of active series that aren't the BOM's item or on its lines. $only: just that item, to check it.
 */
function eppBsdItems(string $site, string $kind, string $q, string $bom = '', string $only = ''): array
{
    $S = EPP_BSD_S;
    $q = mb_strtoupper(trim($q));
    $b = [':p_site' => $site];
    $where = '';
    if ($only !== '') {
        $where = " AND A.ITEM_CODE = :p_only";
        $b[':p_only'] = $only;
        $order = "B.ITEM_CODE";
    } else {
        $where = " AND (:p_q = '%%' OR B.ITEM_CODE LIKE :p_q ESCAPE '\\' OR UPPER(B.DESCR) LIKE :p_q ESCAPE '\\')";
        $b += [':p_q' => '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%', ':p_code' => $q];
        $order = "CASE WHEN B.ITEM_CODE = :p_code THEN 0 ELSE 1 END, B.ITEM_CODE";
    }
    if ($kind === 'main') {
        $where .= " AND EXISTS (SELECT 1 FROM BCS_SITE_ITEMSER S WHERE S.SITE_CODE = A.SITE_CODE AND S.ITEM_SER = A.ITEM_SER AND S.BOM_ENABLE = 'Y')";
    } elseif ($kind === 'alt') {
        $where .= " AND EXISTS (SELECT 1 FROM BCS_ITEMSER S JOIN BCS_SITE_ITEMSER E ON E.ITEM_SER = S.ITEM_SER
                                 WHERE S.ITEM_SER = B.ITEM_SER AND S.STATUS = 'A' AND E.SITE_CODE = A.SITE_CODE)
                    AND A.ITEM_CODE NOT IN (SELECT H.ITEM_CODE FROM BCS_BOM{$S} H WHERE H.BOM_CODE = :p_bom AND H.ITEM_CODE IS NOT NULL)
                    AND A.ITEM_CODE NOT IN (SELECT D.ITEM_CODE FROM BCS_BOMDET{$S} D WHERE D.BOM_CODE = :p_bom AND " . EPP_BSD_CURRENT . ")";
        $b[':p_bom'] = $bom;
    }
    return eppItemOpts(multiRec(
        "SELECT V, D FROM (
            SELECT A.ITEM_CODE AS V, B.DESCR AS D FROM BCS_SITE_ITEMS A JOIN BCS_ITEM B ON B.ITEM_CODE = A.ITEM_CODE
             WHERE A.SITE_CODE = :p_site{$where}
             ORDER BY {$order}
         ) WHERE ROWNUM <= 50",
        $b
    ));
}

/** The item's base BOM other than $bom (any company, as the old page): its code, or ''. */
function eppBsdOtherBase(string $item, string $bom): string
{
    $S = EPP_BSD_S;
    $r = multiRec(
        "SELECT MAX(BOM_CODE) AS C FROM BCS_BOM{$S} WHERE ITEM_CODE = :p_item AND BASE = 'Y' AND BOM_CODE <> NVL(:p_bom, '#')",
        [':p_item' => $item, ':p_bom' => $bom === '' ? null : $bom]
    );
    return trim((string)($r[0]['C'] ?? ''));
}

/** The BOM's row if it is the company's; stops otherwise. $lock: held for the rest of the transaction. */
function eppBsdRow(string $bom, string $site, bool $lock = false): array
{
    $S = EPP_BSD_S;
    if ($bom !== '' && $lock) {
        multiRec("SELECT BOM_CODE FROM BCS_BOM{$S} WHERE BOM_CODE = :p_bom FOR UPDATE", [':p_bom' => $bom]);
    }
    $r = $bom === '' ? [] : multiRec(
        "SELECT B.BOM_CODE, B.ITEM_CODE, B.DESCR, B.UNIT, B.ACTIVE, B.TYPE, B.BASE, B.CONFIRMED, B.ITEM_CODE_LOT, B.ITEM_CODE_QC,
                " . eppBsdTxt('B.BATCH_QTY') . " AS BATCH, " . eppBsdTxt('B.MIN_BATCH_QTY') . " AS MINQ, " . eppBsdTxt('B.MAX_BATCH_QTY') . " AS MAXQ,
                " . eppBsdTxt('B.YIELD_PERC') . " AS YLD, TO_CHAR(B.CHG_ON, 'DD-Mon-YYYY') AS ON_TXT, NVL(GET_EMP_NAME(B.CHG_BY), B.CHG_BY) AS BY_NAME,
                (SELECT MAX(I.DESCR) FROM BCS_ITEM I WHERE I.ITEM_CODE = B.ITEM_CODE) AS ITEM_DESCR,
                (SELECT COUNT(*) FROM BCS_SITE_ITEMS A JOIN BCS_SITE_ITEMSER S ON S.ITEM_SER = A.ITEM_SER AND S.SITE_CODE = A.SITE_CODE
                  WHERE A.ITEM_CODE = B.ITEM_CODE AND A.SITE_CODE = B.SITE_CODE AND S.SELLABLE = 'Y') AS SELLABLE
           FROM BCS_BOM{$S} B
          WHERE B.BOM_CODE = :p_bom AND B.SITE_CODE = :p_site",
        [':p_bom' => $bom, ':p_site' => $site]
    );
    if (!$r) {
        apiResponse(false, "This BOM wasn't found for the chosen company.", null, 404);
    }
    return $r[0];
}

/** { bom, lines, alts, prods, days, tests, maps } for the screen. A line's id is its ROWID: the tables' ID can be empty (no key). */
function eppBsdLoad(string $bom, string $site): array
{
    $S = EPP_BSD_S;
    $h = eppBsdRow($bom, $site);
    $b = [':p_bom' => $bom];
    $t = fn($v) => trim((string)($v ?? ''));
    $reqTypes = array_column(EPP_BSD_REQ_TYPES, 'label', 'value');
    // The BOM page's own columns.
    $extra = EPP_BSD_MAIN ? "D.EFF_COST, (SELECT MAX(P.ACT_DESC) FROM BCS_PROD_ACTIVITY P WHERE P.ACT_ID = D.ACT_ID) AS ACT_DESC" : "NULL AS EFF_COST, NULL AS ACT_DESC";
    $order = EPP_BSD_MAIN ? 'D.ACT_ID, ' : '';
    $lines = array_map(fn($r) => [
        'id'        => $t($r['ID']),
        'operation' => eppBsdVal($r['OPR']),
        'itemCode'  => $t($r['ITEM_CODE']),
        'descr'     => $t($r['DESCR']),
        'quantity'  => eppBsdVal($r['QTY']),
        'unit'      => $t($r['UNIT']),
        'reqType'   => $reqTypes[$t($r['REQ_TYPE'])] ?? $t($r['REQ_TYPE']),
        'from'      => (string)$r['FR'],
        'to'        => (string)$r['UPTO'],
        'current'   => $r['CUR'] === 'Y',
        'activity'  => $t($r['ACT_DESC']),
        'rate'      => $t($r['EFF_COST']) === 'N',
    ], multiRec(
        "SELECT ROWIDTOCHAR(D.ROWID) AS ID, " . eppBsdTxt('D.OPERATION') . " AS OPR, D.ITEM_CODE, I.DESCR, " . eppBsdTxt('D.QTY_PER') . " AS QTY, D.UNIT, D.REQ_TYPE,
                TO_CHAR(D.EFF_FROM, 'YYYY-MM-DD') AS FR, TO_CHAR(D.VALID_UPTO, 'YYYY-MM-DD') AS UPTO,
                CASE WHEN " . EPP_BSD_CURRENT . " THEN 'Y' ELSE 'N' END AS CUR, {$extra}
           FROM BCS_BOMDET{$S} D LEFT JOIN BCS_ITEM I ON I.ITEM_CODE = D.ITEM_CODE
          WHERE D.BOM_CODE = :p_bom
          ORDER BY D.OPERATION, {$order}D.VALID_UPTO DESC, I.DESCR",
        $b
    ) ?: []);
    $days = [];
    $times = EPP_BSD_MAIN ? 'TOT_TIME, CLEAN_TIME' : 'NULL AS TOT_TIME, NULL AS CLEAN_TIME';
    foreach (multiRec("SELECT " . eppBsdTxt('OPERATION') . " AS OPR, " . eppBsdTxt('OPR_DAYS') . " AS DAYS, {$times} FROM BCS_BOM_TIMESPAN{$S} WHERE BOM_CODE = :p_bom ORDER BY OPERATION", $b) ?: [] as $r) {
        $days[] = ['operation' => eppBsdVal($r['OPR']), 'days' => eppBsdVal($r['DAYS']), 'time' => $t($r['TOT_TIME']), 'clean' => $t($r['CLEAN_TIME'])];
    }
    return [
        'bom' => [
            'bomCode'    => $t($h['BOM_CODE']),
            'itemCode'   => $t($h['ITEM_CODE']),
            'itemName'   => $t($h['ITEM_CODE']) . ' - ' . $t($h['ITEM_DESCR']),
            'descr'      => $t($h['DESCR']),
            'batchQty'   => eppBsdVal($h['BATCH']),
            'minQty'     => eppBsdVal($h['MINQ']),
            'maxQty'     => eppBsdVal($h['MAXQ']),
            'yieldPerc'  => eppBsdVal($h['YLD']),
            'unit'       => $t($h['UNIT']),
            'active'     => $t($h['ACTIVE']) === 'N' ? 'N' : 'Y',
            'type'       => in_array($t($h['TYPE']), ['R', 'D'], true) ? $t($h['TYPE']) : 'B',
            'base'       => $t($h['BASE']) === 'Y' ? 'Y' : 'N',
            'otherBase'  => eppBsdOtherBase($t($h['ITEM_CODE']), $bom),
            'itemLot'    => $t($h['ITEM_CODE_LOT']),
            'itemQc'     => $t($h['ITEM_CODE_QC']),
            'status'     => eppBsdStatus($h['CONFIRMED']),
            'sent'       => EPP_BSD_MAIN && eppBsdStatus($h['CONFIRMED']) === 'T' && eppVndOpenTask('bom', $bom) !== '', // has an open request
            'canInherit' => (int)$h['SELLABLE'] > 0,
            'changedOn'  => (string)$h['ON_TXT'],
            'changedBy'  => $t($h['BY_NAME']),
        ],
        'lines' => $lines,
        'alts'  => array_map(fn($r) => [
            'id' => $t($r['ID']), 'item' => $t($r['ITEM_CODE']) . ' - ' . $t($r['D1']), 'altItem' => $t($r['ITEM_CODE_ALT']) . ' - ' . $t($r['D2']),
            'quantity' => eppBsdVal($r['QTY']), 'unit' => $t($r['UNIT']),
        ], multiRec(
            "SELECT ROWIDTOCHAR(A.ROWID) AS ID, A.ITEM_CODE, A.ITEM_CODE_ALT, " . eppBsdTxt('A.QUANTITY') . " AS QTY,
                    (SELECT MAX(I.DESCR) FROM BCS_ITEM I WHERE I.ITEM_CODE = A.ITEM_CODE) AS D1,
                    (SELECT MAX(I.DESCR) FROM BCS_ITEM I WHERE I.ITEM_CODE = A.ITEM_CODE_ALT) AS D2,
                    (SELECT MAX(S.UNIT) FROM BCS_SITE_ITEMS S WHERE S.ITEM_CODE = A.ITEM_CODE_ALT AND S.SITE_CODE = :p_site) AS UNIT
               FROM BCS_BOM_ALT{$S} A
              WHERE A.BOM_CODE = :p_bom AND NVL(A.CONFIRMED, 'Y') <> 'D'
              ORDER BY A.ITEM_CODE, A.QUANTITY",
            $b + [':p_site' => $site]
        ) ?: []),
        'prods' => array_map(fn($r) => [
            'itemCode' => $t($r['ITEM_CODE']), 'item' => $t($r['ITEM_CODE']) . ' - ' . $t($r['DESCR']), 'quantity' => eppBsdVal($r['QTY']),
        ], multiRec(
            "SELECT A.ITEM_CODE, " . eppBsdTxt('A.QUANTITY') . " AS QTY, (SELECT MAX(I.DESCR) FROM BCS_ITEM I WHERE I.ITEM_CODE = A.ITEM_CODE) AS DESCR
               FROM BCS_BOM_BY{$S} A WHERE A.BOM_CODE = :p_bom ORDER BY A.ITEM_CODE",
            $b
        ) ?: []),
        'days'  => $days,
        'tests' => array_map(fn($r) => [
            'key' => eppBsdVal($r['OPR']) . '|' . $t($r['INTRM_ID']), 'operation' => eppBsdVal($r['OPR']), 'testId' => $t($r['INTRM_ID']), 'test' => $t($r['REQUEST_LABEL']),
        ], multiRec(
            "SELECT " . eppBsdTxt('A.OPERATION') . " AS OPR, TO_CHAR(A.INTRM_ID) AS INTRM_ID, B.REQUEST_LABEL
               FROM BCS_BOM_INTRM_TEST{$S} A JOIN BCS_INTRM_TEST B ON B.ID = A.INTRM_ID
              WHERE A.BOM_CODE = :p_bom ORDER BY A.OPERATION, A.CHG_ON",
            $b
        ) ?: []),
        'maps'  => EPP_BSD_MAIN ? eppBomMaps($bom) : [],
    ];
}

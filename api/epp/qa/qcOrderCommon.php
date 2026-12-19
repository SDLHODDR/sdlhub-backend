<?php
/*
 * EPP > QA > Transaction > QC Order (old qc_order.php / qc_order_sv.php / qc_order_details.php / reports/pdfReport/qc_coa.php).
 * The old page in the menu only showed a completed order; the work was done from its tasks.
 *
 *   BCS_QC_ORDER          one per lot to test, made by the Purchase Receipt (QORDER_TYPE 'I', PORCP_NO = the GRN) or the
 *                         Work Order Receipt (type 'M', PORCP_NO = the WO receipt), at the inspection location: QUANTITY,
 *                         LOT_NO (BATCH_NO: the lot the GRN put in stock), REL_DATE (the test's date), QTY_SAMPLE /
 *                         RET_SAMPLE / QTY_PASSED / QTY_REJECTED, INTR_REMARKS (test remarks), LOT_NO_NEW, LOC_CODE,
 *                         EFFECT_STOCK, REMARKS (the authorizer's), STATUS U new / N sent back / T pending / C completed
 *                         (E, W, P: older ones).
 *   BCS_QC_ORDER_DETAILS  the results, one per specification (SAMPLE_SEQ 1: the old page always had one sample):
 *                         SPEC_CODE, SPEC_SEQ, EXPECTED_RESULT, ACTUAL_RESULT, ITEM_CODE, ANALYSIS_DATE, CHG_ON / CHG_BY.
 *   BCS_QC_ORDER_DOC      documents: ID (trigger), DOC_LABEL, DOC_PATH.
 *
 * The specifications come from QC Item Specs (BCS_QC_SPEC_ITEM_DETAILS of the company, by SPEC_SEQ). For a work order's lot
 * the results of the BOM's QC item (ITEM_CODE_QC) lot issued to the order come first, filled in, as the old page did.
 *
 * Flow:
 * - "qc_order" (QC): enter the date, lot (only when PO_AUTO_LOT_NO is N, for a GRN's lot), test remarks, the results and the
 *   quantities (sample + retention + passed + failed = the quantity; failed is worked out). Save; Send For Authorization
 *   closes the task and raises "qc_conf". A work order's lot can't be saved while its interim tests aren't authorized.
 * - "qc_conf": rejecting sends it back (status N, the "qc_order" task again for the one who sent it, with the reason).
 *   Authorizing, with the quantities saved on the order:
 *     GRN lot: the lot becomes the order's lot (PO_AUTO_LOT_NO N) or the QC order number; a failed quantity is returned
 *     (a P-RET receipt, RECIEPT_TYPE 'Q', taxed by utility_proc.get_tax, and the "po_return" task; the order line's
 *     DLV_QTY goes down); the receipt line and (when all is received) the order line and order are closed.
 *     Both: the stock moves from inspection to approved (passed; sample and retention used up) and rejected
 *     (store_bin_proc.trf_item_stock 'QC-ORD'), or, when the series needs bins, a "stock_bin_allocation" task is raised
 *     instead (as the old page; this Hub has no bin allocation page yet); the samples are posted (bcs_gentran 'QC-ORD')
 *     when something passed and a sample was taken; the order is Completed.
 *
 * Not carried over from the old page:
 * - authorizing took the quantities and lot from the authorizer's form; here it uses what QC saved and sent;
 * - the old lot field for a work order's lot was editable, but the stock stays under the receipt's lot: it is read-only;
 * - "Update Remark" doesn't copy the remark onto the task (the Hub shows task remarks as the rejection reason);
 * - the release date must be in the chosen year, not before the order date and not after today.
 */

require_once __DIR__ . "/../stores/adjIssueCommon.php";   // eppAdiYear, eppAdiFail, eppAdiText, eppAdiDate; poCommon, itemCommon, eppTaskFlow
require_once __DIR__ . "/../purchase/prcCommon.php";      // eppPrcUploaded, EPP_PRC_DOC_TYPES, documentRootPath
require_once __DIR__ . "/../vendor/vendorCommon.php";     // eppVndSizes

const EPP_QCO_PROC = 'qc_order.php';
const EPP_QCO_SCREEN = 'QC Order';
const EPP_QCO_TASK = 'qc_order';
const EPP_QCO_CONF = 'qc_conf';
const EPP_QCO_STATUS = ['U' => 'Pending Test', 'N' => 'Sent Back', 'T' => 'Pending Authorization', 'C' => 'Completed'];
const EPP_QCO_DOC_DIR = "uploads/epp/qc_order";
const EPP_QCO_DOC_LEGACY_DIR = "assets/tran_doc/qc"; // old EPP uploads (on the old EPP server)
const EPP_QCO_RESULT_MAX = 100;                      // the old page's limit (the column holds 1000)

function eppQcoT($v): string
{
    return trim(preg_replace('/\s+/u', ' ', (string)($v ?? '')));
}

/** 'edit' (QC Order is in the menu), 'view' (holds one of its tasks), or stops with 403. */
function eppQcoAccess(string $empCode): string
{
    $menu = multiRec(
        "SELECT 1 AS OK
           FROM BCS_USER_RIGHTS B
           JOIN BCS_PROFILE_MENU C ON C.PROFILE_ID = B.PROFILE_ID AND C.STATUS = 'A'
           JOIN BCS_SUBMENU F ON F.ID = C.SUB_MENU_ID AND F.STATUS = 'A'
          WHERE TRIM(B.USER_CODE) = :p_emp_code AND NVL(B.STATUS, 'A') = 'A' AND LOWER(TRIM(F.PROC)) LIKE :p_proc AND ROWNUM = 1",
        [':p_emp_code' => $empCode, ':p_proc' => EPP_QCO_PROC . '%']
    );
    if ($menu) {
        return 'edit';
    }
    foreach ([EPP_QCO_TASK, EPP_QCO_CONF] as $g) {
        $m = eppTaskMaster($g);
        if ($m && eppTaskHasProfile((string)$m['ID'], $empCode)) {
            return 'view';
        }
    }
    apiResponse(false, "You don't have access to " . EPP_QCO_SCREEN . ".", null, 403);
}

/** A text column's length ($default when unknown). */
function eppQcoLen(string $table, string $col, int $default): int
{
    $n = eppVndSizes([$table])[$table][$col] ?? null;
    return is_int($n) && $n > 0 ? $n : $default;
}

function eppQcoSizes(): array
{
    $s = eppVndSizes(['BCS_QC_ORDER', 'BCS_QC_ORDER_DOC']);
    $len = fn($t, $c, $d) => is_int($s[$t][$c] ?? null) && $s[$t][$c] > 0 ? $s[$t][$c] : $d;
    return [
        'lotNo'   => $len('BCS_QC_ORDER', 'LOT_NO', 15),
        'remarks' => $len('BCS_QC_ORDER', 'INTR_REMARKS', 500),
        'result'  => EPP_QCO_RESULT_MAX,
        'docName' => $len('BCS_QC_ORDER_DOC', 'DOC_LABEL', 100),
    ];
}

/** A quantity: up to 11 digits and 3 decimals, zero allowed; '' when not one. */
function eppQcoQty($value): string
{
    $v = trim((string)$value);
    if ($v === '') {
        return '0';
    }
    return preg_match('/^\d{1,11}(\.\d{1,3})?$/', $v) ? $v : '';
}

/** Thousandths, so the quantities add up exactly. */
function eppQcoMilli($v): int
{
    return (int)round((float)$v * 1000);
}

function eppQcoFromMilli(int $m): string
{
    return eppPoNumText(number_format($m / 1000, 3, '.', '')) ?: '0';
}

/** The order's row with its item, receipt and the site item's settings, or null. */
function eppQcoRow(string $no): ?array
{
    if ($no === '' || mb_strlen($no) > 10) {
        return null;
    }
    return multiRec(
        "SELECT Q.QORDER_NO, Q.QORDER_TYPE, TO_CHAR(Q.QORDER_DATE, 'YYYY-MM-DD') AS QDATE, Q.SITE_CODE, Q.ITEM_CODE,
                TO_CHAR(Q.QUANTITY) AS QTY, TO_CHAR(NVL(Q.QTY_PASSED, 0)) AS PASSED, TO_CHAR(NVL(Q.QTY_REJECTED, 0)) AS REJECTED,
                TO_CHAR(NVL(Q.QTY_SAMPLE, 0)) AS SAMPLE, TO_CHAR(NVL(Q.RET_SAMPLE, 0)) AS RET, TO_CHAR(Q.REL_DATE, 'YYYY-MM-DD') AS REL,
                Q.PORCP_NO, Q.LOT_NO, Q.BATCH_NO, Q.LOT_NO_NEW, Q.UNIT, Q.INTR_REMARKS, Q.REMARKS, NVL(Q.STATUS, 'U') AS STATUS,
                TO_CHAR(Q.MFG_DATE, 'YYYY-MM-DD') AS MFG, TO_CHAR(Q.EXPIRY_DATE, 'YYYY-MM-DD') AS EXP, TO_CHAR(Q.CHG_ON, 'YYYY-MM-DD HH24:MI:SS') AS CHG_ON,
                Q.CHG_BY, I.DESCR AS ITEM_DESCR, SI.ITEM_SER,
                (SELECT MAX(R.PURC_ORDER) FROM BCS_PO_RECEIPT R WHERE R.TRAN_ID = Q.PORCP_NO AND Q.QORDER_TYPE = 'I') AS PURC_ORDER,
                (SELECT MAX(W.WORK_ORDER) FROM BCS_WO_RECEIPT W WHERE W.TRAN_ID = Q.PORCP_NO AND Q.QORDER_TYPE = 'M') AS WORK_ORDER,
                (SELECT MAX(S.FIN_ENTITY) FROM BCS_SITE S WHERE S.SITE_CODE = Q.SITE_CODE) AS FIN_ENTITY
           FROM BCS_QC_ORDER Q
           LEFT JOIN BCS_ITEM I ON I.ITEM_CODE = Q.ITEM_CODE
           LEFT JOIN BCS_SITE_ITEMS SI ON SI.ITEM_CODE = Q.ITEM_CODE AND SI.SITE_CODE = Q.SITE_CODE
          WHERE Q.QORDER_NO = :p_no",
        [':p_no' => $no]
    )[0] ?? null;
}

/** A finance entity's PO_AUTO_LOT_NO / WO_AUTO_LOT_NO ('' when not set). */
function eppQcoParam(string $fe, string $name): string
{
    return eppQcoT(multiRec(
        "SELECT MAX(PARAM_VALUE) AS V FROM BCS_FINENT_PARAMS WHERE PARAM_NAME = :p_n AND STATUS = 'A' AND FIN_ENTITY = :p_fe",
        [':p_n' => $name, ':p_fe' => $fe]
    )[0]['V'] ?? '');
}

/** QC may change the lot: a GRN's lot when PO_AUTO_LOT_NO is N (authorizing gives the others the QC order number). */
function eppQcoLotEditable(array $r): bool
{
    return eppQcoT($r['QORDER_TYPE']) === 'I' && eppQcoParam(eppQcoT($r['FIN_ENTITY']), 'PO_AUTO_LOT_NO') === 'N';
}

/** A work order's interim tests not authorized yet (a GRN's lot: 0). */
function eppQcoPendingInterim(array $r): int
{
    $wo = eppQcoT($r['WORK_ORDER']);
    if (eppQcoT($r['QORDER_TYPE']) !== 'M' || $wo === '') {
        return 0;
    }
    return (int)(multiRec(
        "SELECT COUNT(1) AS N FROM BCS_WO_INTRM_TEST WHERE WORK_ORDER = :p_wo AND NVL(STATUS, 'N') <> 'A'",
        [':p_wo' => $wo]
    )[0]['N'] ?? 0);
}

/** The results saved on the order: [specCode => {seq, expected, actual}], by SPEC_SEQ. */
function eppQcoSaved(string $no): array
{
    $out = [];
    foreach (multiRec(
        "SELECT TRIM(SPEC_CODE) AS SPEC_CODE, TO_CHAR(SPEC_SEQ) AS SEQ, EXPECTED_RESULT, ACTUAL_RESULT
           FROM BCS_QC_ORDER_DETAILS WHERE QORDER_NO = :p_no AND NVL(SAMPLE_SEQ, 1) = 1
          ORDER BY SPEC_SEQ, CHG_ON",
        [':p_no' => $no]
    ) ?: [] as $d) {
        $out[(string)$d['SPEC_CODE']] ??= [
            'expected' => (string)($d['EXPECTED_RESULT'] ?? ''),
            'actual'   => (string)($d['ACTUAL_RESULT'] ?? ''),
        ];
    }
    return $out;
}

/** The specifications' descriptions: [code => descr]. */
function eppQcoSpecNames(array $codes): array
{
    $codes = array_values(array_unique(array_filter($codes, fn($c) => $c !== '')));
    if (!$codes) {
        return [];
    }
    $binds = [];
    foreach ($codes as $i => $c) {
        $binds[":p_c{$i}"] = $c;
    }
    $out = [];
    foreach (multiRec(
        "SELECT TRIM(SPEC_CODE) AS C, MAX(SPEC_DESCR) AS D FROM BCS_QUALITY_SPECS
          WHERE TRIM(SPEC_CODE) IN (" . implode(', ', array_keys($binds)) . ") GROUP BY TRIM(SPEC_CODE)",
        $binds
    ) ?: [] as $s) {
        $out[(string)$s['C']] = eppQcoT($s['D']);
    }
    return $out;
}

/** The earlier results of the BOM's QC item lot issued to a work order: [specCode => {expected, actual}], and its label. */
function eppQcoCarried(array $r): array
{
    if (eppQcoT($r['QORDER_TYPE']) !== 'M' || !isset(eppVndSizes(['BCS_BOM'])['BCS_BOM']['ITEM_CODE_QC'])) {
        return [[], ''];
    }
    $src = multiRec(
        "SELECT * FROM (
            SELECT DISTINCT B.ITEM_CODE_QC, D.LOT_NO
              FROM BCS_WO_RECEIPT P
              JOIN BCS_WORK_ORDER W ON W.WORK_ORDER = P.WORK_ORDER
              JOIN BCS_BOM B ON B.BOM_CODE = W.BOM_CODE
              JOIN BCS_WORK_ORDER_ISSUE S ON S.WORK_ORDER = W.WORK_ORDER
              JOIN BCS_WO_ISSUE_DETAILS D ON D.TRAN_ID = S.TRAN_ID AND D.ITEM_CODE = B.ITEM_CODE_QC
             WHERE P.TRAN_ID = :p_rcp AND D.LOT_NO IS NOT NULL
             ORDER BY D.LOT_NO
         ) WHERE ROWNUM = 1",
        [':p_rcp' => eppQcoT($r['PORCP_NO'])]
    )[0] ?? null;
    if (!$src) {
        return [[], ''];
    }
    $out = [];
    foreach (multiRec(
        "SELECT TRIM(D.SPEC_CODE) AS SPEC_CODE, SD.EXPCT_RESULT, D.ACTUAL_RESULT
           FROM BCS_QC_ORDER_DETAILS D
           JOIN BCS_QC_ORDER Q ON Q.QORDER_NO = D.QORDER_NO
           JOIN BCS_QC_SPEC_ITEM_DETAILS SD ON SD.SPEC_CODE = D.SPEC_CODE AND SD.ITEM_CODE = D.ITEM_CODE AND SD.SITE_CODE = :p_site
          WHERE D.ITEM_CODE = :p_item AND Q.LOT_NO = :p_lot
          ORDER BY SD.SPEC_SEQ, D.SPEC_CODE",
        [':p_site' => eppQcoT($r['SITE_CODE']), ':p_item' => eppQcoT($src['ITEM_CODE_QC']), ':p_lot' => eppQcoT($src['LOT_NO'])]
    ) ?: [] as $d) {
        $out[(string)$d['SPEC_CODE']] ??= ['expected' => (string)($d['EXPCT_RESULT'] ?? ''), 'actual' => (string)($d['ACTUAL_RESULT'] ?? '')];
    }
    return [$out, $out ? eppQcoT($src['ITEM_CODE_QC']) . ' lot ' . eppQcoT($src['LOT_NO']) : ''];
}

/**
 * The tests: [{specCode, descr, expected, actual, carried}]. $live (QC working on it): the earlier lot's results, then the
 * item's specifications for the company, each with what is saved; then anything saved that is no longer in them.
 * Otherwise what was saved (or, when nothing was, the item's specifications).
 */
function eppQcoSpecs(array $r, bool $live): array
{
    $no = eppQcoT($r['QORDER_NO']);
    $saved = eppQcoSaved($no);
    $rows = [];
    if ($live || !$saved) {
        [$carried] = $live ? eppQcoCarried($r) : [[]];
        foreach ($carried as $code => $c) {
            $rows[$code] = ['expected' => $c['expected'], 'actual' => $c['actual'], 'carried' => true];
        }
        foreach (multiRec(
            "SELECT TRIM(A.SPEC_CODE) AS SPEC_CODE, A.EXPCT_RESULT
               FROM BCS_QC_SPEC_ITEM_DETAILS A
              WHERE A.ITEM_CODE = :p_item AND A.SITE_CODE = :p_site
                AND EXISTS (SELECT 1 FROM BCS_QC_SPEC_ITEM C WHERE C.ITEM_CODE = A.ITEM_CODE AND C.SITE_CODE = A.SITE_CODE)
              ORDER BY A.SPEC_SEQ, A.SPEC_CODE",
            [':p_item' => eppQcoT($r['ITEM_CODE']), ':p_site' => eppQcoT($r['SITE_CODE'])]
        ) ?: [] as $a) {
            $rows[(string)$a['SPEC_CODE']] ??= ['expected' => (string)($a['EXPCT_RESULT'] ?? ''), 'actual' => '', 'carried' => false];
        }
    }
    foreach ($saved as $code => $s) {
        if (isset($rows[$code])) {
            if ($s['actual'] !== '') {
                $rows[$code]['actual'] = $s['actual'];
            }
        } else {
            $rows[$code] = ['expected' => $s['expected'], 'actual' => $s['actual'], 'carried' => false];
        }
    }
    $names = eppQcoSpecNames(array_map('strval', array_keys($rows)));
    $out = [];
    foreach ($rows as $code => $v) {
        $code = (string)$code;
        $out[] = ['specCode' => $code, 'descr' => $names[$code] ?? ''] + $v;
    }
    return $out;
}

function eppQcoDocPath(string $path): string
{
    if ($path === '' || strpos($path, '..') !== false) {
        return '';
    }
    if (strpos($path, EPP_QCO_DOC_DIR . '/') === 0) {
        return documentRootPath($path);
    }
    if (strpos($path, EPP_QCO_DOC_LEGACY_DIR . '/') === 0 && !empty($_ENV['EPP_OLD_ROOT'])) {
        return rtrim($_ENV['EPP_OLD_ROOT'], '/') . '/' . $path;
    }
    return '';
}

/** The order's documents: [{id, name, available}]. */
function eppQcoDocs(string $no): array
{
    return array_map(function ($d) {
        $full = eppQcoDocPath(trim((string)$d['DOC_PATH']));
        $ext = strtolower(pathinfo(trim((string)$d['DOC_PATH']), PATHINFO_EXTENSION));
        $name = eppQcoT($d['DOC_LABEL']) ?: 'Document';
        return ['id' => (string)$d['ID'], 'name' => $ext === '' ? $name : "{$name}.{$ext}", 'available' => $full !== '' && is_file($full)];
    }, multiRec(
        "SELECT TO_CHAR(ID) AS ID, DOC_LABEL, DOC_PATH FROM BCS_QC_ORDER_DOC WHERE QORDER_NO = :p_no AND DOC_PATH IS NOT NULL ORDER BY ID",
        [':p_no' => $no]
    ) ?: []);
}

/** The interim tests of a work order's lot with their results (the old "Interim QC Result"). */
function eppQcoInterim(array $r): array
{
    $wo = eppQcoT($r['WORK_ORDER']);
    if (eppQcoT($r['QORDER_TYPE']) !== 'M' || $wo === '') {
        return [];
    }
    $tests = [];
    foreach (multiRec(
        "SELECT TO_CHAR(T.ID) AS ID, TO_CHAR(T.REQUEST_DATE, 'YYYY-MM-DD') AS REQ, T.REQUEST_LABEL, NVL(T.STATUS, 'N') AS STATUS,
                TRIM(D.SPEC_CODE) AS SPEC_CODE, D.EXPECTED_RESULT, D.ACTUAL_RESULT,
                (SELECT MAX(S.SPEC_DESCR) FROM BCS_QUALITY_SPECS S WHERE S.SPEC_CODE = D.SPEC_CODE) AS SPEC_DESCR
           FROM BCS_WO_INTRM_TEST T
           LEFT JOIN BCS_WO_INTRM_TEST_DET D ON D.INTRM_ID = T.ID
          WHERE T.WORK_ORDER = :p_wo
          ORDER BY T.ID, D.ID",
        [':p_wo' => $wo]
    ) ?: [] as $x) {
        $id = (string)$x['ID'];
        $tests[$id] ??= [
            'id' => $id, 'date' => (string)$x['REQ'], 'requestFor' => eppQcoT($x['REQUEST_LABEL']),
            'authorized' => eppQcoT($x['STATUS']) === 'A', 'specs' => [],
        ];
        if (eppQcoT($x['SPEC_CODE']) !== '') {
            $tests[$id]['specs'][] = [
                'specCode' => eppQcoT($x['SPEC_CODE']), 'descr' => eppQcoT($x['SPEC_DESCR']),
                'expected' => (string)($x['EXPECTED_RESULT'] ?? ''), 'actual' => (string)($x['ACTUAL_RESULT'] ?? ''),
            ];
        }
    }
    return array_values($tests);
}

/**
 * The order's open "qc_order" task this user works on: an open one they may act on, or one the old page rejected
 * (status X, for the one who sent it). Null when none.
 */
function eppQcoEntryTask(string $no, string $empCode): ?array
{
    $m = eppTaskMaster(EPP_QCO_TASK);
    if (!$m) {
        return null;
    }
    $t = multiRec(
        "SELECT TO_CHAR(MAX(ID)) AS ID FROM BCS_USER_TASKS WHERE TASK_ID = :p_tid AND TRAN_CODE = :p_code AND STATUS = 'O'",
        [':p_tid' => $m['ID'], ':p_code' => $no]
    )[0]['ID'] ?? '';
    if ((string)$t !== '') {
        $task = eppTaskLoad((string)$t, $empCode);
        return $task && $task['canDecide'] ? $task : null;
    }
    $x = multiRec(
        "SELECT TO_CHAR(MAX(ID)) AS ID FROM BCS_USER_TASKS
          WHERE TASK_ID = :p_tid AND TRAN_CODE = :p_code AND STATUS = 'X' AND TRIM(CREATED_BY) = :p_emp",
        [':p_tid' => $m['ID'], ':p_code' => $no, ':p_emp' => mb_strtoupper($empCode)]
    )[0]['ID'] ?? '';
    return (string)$x === '' ? null : eppTaskLoad((string)$x, $empCode);
}

/** 'entry' (QC: not sent or sent back, holding its "qc_order" task, in its company) or ''. */
function eppQcoCan(array $r, string $empCode): string
{
    if (eppQcoT($r['SITE_CODE']) !== eppTaskSite() || in_array(eppQcoT($r['STATUS']), ['T', 'C'], true)) {
        return '';
    }
    return eppQcoEntryTask(eppQcoT($r['QORDER_NO']), $empCode) ? 'entry' : '';
}

/** The order for the page. */
function eppQcoLoad(string $no, string $empCode, string $access): ?array
{
    $r = eppQcoRow($no);
    if (!$r) {
        return null;
    }
    $can = eppQcoCan($r, $empCode);
    $st = eppQcoT($r['STATUS']);
    $type = eppQcoT($r['QORDER_TYPE']);
    $num = fn($v) => eppPoNumText($v) ?: '0';
    $item = eppQcoT($r['ITEM_CODE']);
    $tested = eppQcoMilli($r['PASSED']) + eppQcoMilli($r['REJECTED']) > 0;
    [, $carriedFrom] = $can === 'entry' ? eppQcoCarried($r) : [[], ''];
    return [
        'order' => [
            'no'          => eppQcoT($r['QORDER_NO']),
            'type'        => $type,
            'typeText'    => $type === 'I' ? 'Purchase Receipt' : ($type === 'M' ? 'Work Order Receipt' : $type),
            'date'        => (string)$r['QDATE'],
            'site'        => eppQcoT($r['SITE_CODE']),
            'itemCode'    => $item,
            'itemName'    => $item . (eppQcoT($r['ITEM_DESCR']) === '' ? '' : ' - ' . eppQcoT($r['ITEM_DESCR'])),
            'unit'        => eppQcoT($r['UNIT']),
            'quantity'    => $num($r['QTY']),
            'receiptNo'   => eppQcoT($r['PORCP_NO']),
            'poNo'        => eppQcoT($r['PURC_ORDER']),
            'workOrder'   => eppQcoT($r['WORK_ORDER']),
            'batchNo'     => eppQcoT($r['BATCH_NO']),
            'lotNo'       => eppQcoT($r['LOT_NO']),
            'lotNoNew'    => eppQcoT($r['LOT_NO_NEW']),
            'relDate'     => (string)($r['REL'] ?? ''),
            'remarks'     => (string)($r['INTR_REMARKS'] ?? ''),
            'authRemarks' => eppQcoT($r['REMARKS']),
            'sampleQty'   => $num($r['SAMPLE']),
            'retQty'      => $num($r['RET']),
            // As the old page: an order not tested yet starts with everything passed.
            'passedQty'   => $tested ? $num($r['PASSED']) : $num($r['QTY']),
            'rejectedQty' => $num($r['REJECTED']),
            'tested'      => $tested,
            'status'      => $st,
            'statusText'  => EPP_QCO_STATUS[$st] ?? $st,
        ],
        'can'            => $can,
        'canDocs'        => $can === 'entry' || ($access === 'edit' && eppQcoT($r['SITE_CODE']) === eppTaskSite()),
        'lotEditable'    => $can === 'entry' && eppQcoLotEditable($r),
        'pendingInterim' => eppQcoPendingInterim($r),
        'hasResults'     => (bool)eppQcoSaved(eppQcoT($r['QORDER_NO'])),
        'carriedFrom'    => $carriedFrom,
        'specs'          => eppQcoSpecs($r, $can === 'entry'),
        'docs'           => eppQcoDocs(eppQcoT($r['QORDER_NO'])),
        'interim'        => eppQcoInterim($r),
    ];
}

/** The picker: the company's completed orders of the chosen year (as the old page), with $keep. */
function eppQcoList(string $site, string $keep = ''): array
{
    [, $fr, $to] = eppAdiYear();
    if ($fr === '' || $to === '') {
        return [];
    }
    return array_map(fn($r) => [
        'value' => eppQcoT($r['QORDER_NO']),
        'label' => eppQcoT($r['QORDER_NO']) . ' - ' . eppQcoT($r['LOT_NO']) . ' - ' . eppQcoT($r['DESCR']),
    ], multiRec(
        "SELECT Q.QORDER_NO, Q.LOT_NO, I.DESCR
           FROM BCS_QC_ORDER Q LEFT JOIN BCS_ITEM I ON I.ITEM_CODE = Q.ITEM_CODE
          WHERE Q.SITE_CODE = :p_site AND Q.QORDER_DATE BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')
            AND (Q.STATUS = 'C' OR Q.QORDER_NO = :p_keep)
          ORDER BY Q.QORDER_DATE DESC, Q.QORDER_NO DESC",
        [':p_site' => $site, ':p_fr' => $fr, ':p_to' => $to, ':p_keep' => $keep]
    ) ?: []);
}

/** The company's orders of a month, every status (the table view). */
function eppQcoMonth(string $site, string $month): array
{
    return array_map(function ($r) {
        $st = eppQcoT($r['STATUS']);
        return [
            'no'         => eppQcoT($r['QORDER_NO']),
            'date'       => (string)$r['QDATE'],
            'typeText'   => eppQcoT($r['QORDER_TYPE']) === 'I' ? 'GRN' : 'WO Receipt',
            'receiptNo'  => eppQcoT($r['PORCP_NO']),
            'item'       => eppQcoT($r['ITEM_CODE']) . ' - ' . eppQcoT($r['DESCR']),
            'lotNo'      => eppQcoT($r['LOT_NO']),
            'quantity'   => eppPoNumText($r['QTY']) ?: '0',
            'passed'     => eppPoNumText($r['PASSED']) ?: '0',
            'rejected'   => eppPoNumText($r['REJECTED']) ?: '0',
            'status'     => $st,
            'statusText' => EPP_QCO_STATUS[$st] ?? $st,
        ];
    }, multiRec(
        "SELECT Q.QORDER_NO, TO_CHAR(Q.QORDER_DATE, 'YYYY-MM-DD') AS QDATE, Q.QORDER_TYPE, Q.PORCP_NO, Q.ITEM_CODE, I.DESCR, Q.LOT_NO,
                TO_CHAR(Q.QUANTITY) AS QTY, TO_CHAR(NVL(Q.QTY_PASSED, 0)) AS PASSED, TO_CHAR(NVL(Q.QTY_REJECTED, 0)) AS REJECTED,
                NVL(Q.STATUS, 'U') AS STATUS
           FROM BCS_QC_ORDER Q LEFT JOIN BCS_ITEM I ON I.ITEM_CODE = Q.ITEM_CODE
          WHERE Q.SITE_CODE = :p_site AND TRUNC(Q.QORDER_DATE, 'MM') = TO_DATE(:p_mon, 'YYYY-MM')
          ORDER BY Q.QORDER_DATE DESC, Q.QORDER_NO DESC",
        [':p_site' => $site, ':p_mon' => $month]
    ) ?: []);
}

/** Locks the order for a change; QC must be working on it. Returns its row. */
function eppQcoLock(string $no, string $empCode): array
{
    $b = [':p_no' => $no];
    if ($no === '' || eppTaskExec("UPDATE BCS_QC_ORDER SET STATUS = STATUS WHERE QORDER_NO = :p_no", $b) !== 1) {
        apiResponse(false, "QC order {$no} wasn't found.", null, 404);
    }
    $r = eppQcoRow($no);
    if (eppQcoT($r['SITE_CODE']) !== eppTaskSite()) {
        apiResponse(false, "QC order {$no} belongs to " . eppQcoT($r['SITE_CODE']) . ". Please choose that company.", null, 400);
    }
    if (eppQcoCan($r, $empCode) !== 'entry') {
        $st = eppQcoT($r['STATUS']);
        apiResponse(false, in_array($st, ['T', 'C'], true)
            ? "QC order {$no} is " . (EPP_QCO_STATUS[$st] ?? $st) . ": it can't be changed."
            : "QC order {$no}'s task isn't yours, so you can't change it.", null, 409);
    }
    return $r;
}

/** Closes the order's open (and old rejected) "qc_order" tasks. Returns the last one closed. */
function eppQcoCloseTask(string $no, string $site, string $empCode): ?string
{
    $m = eppTaskMaster(EPP_QCO_TASK);
    if (!$m) {
        return null;
    }
    $last = null;
    foreach (multiRec(
        "SELECT TO_CHAR(ID) AS ID FROM BCS_USER_TASKS WHERE TASK_ID = :p_tid AND TRAN_CODE = :p_code AND STATUS IN ('O', 'X') ORDER BY ID",
        [':p_tid' => $m['ID'], ':p_code' => $no]
    ) ?: [] as $t) {
        $b = [':p_by' => mb_substr(mb_strtoupper($empCode), 0, 20), ':p_id' => (string)$t['ID']];
        if (eppTaskExec("UPDATE BCS_USER_TASKS SET STATUS = 'C', AUTH_BY = :p_by, AUTH_ON = SYSDATE WHERE ID = TO_NUMBER(:p_id) AND STATUS IN ('O', 'X')", $b)) {
            eppTaskLog((string)$t['ID'], (string)$m['ID'], $no, $site, 'C', null, $empCode);
            $last = (string)$t['ID'];
        }
    }
    return $last;
}

/** Raises a task for the order (its description and the item's series on it); stops when it isn't set up. */
function eppQcoRaise(string $group, string $code, string $desc, string $itemSer, ?string $ref, string $empCode, array $extra = []): string
{
    $tid = eppTaskRaise($group, $code, $desc, $empCode);
    if ($tid === null) {
        eppAdiFail("The \"{$group}\" task isn't set up (BCS_TASK_MASTER).");
    }
    $b = [
        ':p_g' => $itemSer === '' ? null : $itemSer, ':p_ref' => $ref, ':p_for' => $extra['for'] ?? null,
        ':p_rem' => $extra['remarks'] ?? null, ':p_u2' => $extra['udf2'] ?? null, ':p_id' => $tid,
    ];
    eppTaskExec(
        "UPDATE BCS_USER_TASKS SET TASK_GRP_DESC = :p_g, REF_TASK_ID = TO_NUMBER(:p_ref), EMP_CODE_FOR = :p_for, REMARKS = :p_rem,
                UDF_2 = NVL(:p_u2, UDF_2)
          WHERE ID = TO_NUMBER(:p_id)",
        $b
    );
    return $tid;
}

/** The "qc_conf" task's description, as the old page: "item, GRN-<receipt>" / "item, WO RECEIPT-<receipt>". */
function eppQcoConfDesc(array $r): string
{
    return (eppQcoT($r['ITEM_DESCR']) ?: eppQcoT($r['ITEM_CODE'])) . ', '
        . (eppQcoT($r['QORDER_TYPE']) === 'I' ? 'GRN' : 'WO RECEIPT') . '-' . eppQcoT($r['PORCP_NO']);
}

/* ---------------------------------------------------------------- authorization */

/** "qc_conf" may be decided: pending, from the order's company. Returns its row. */
function eppQcoCheckDecide(string $no, string $decision): array
{
    $r = eppQcoRow($no);
    if (!$r) {
        apiResponse(false, "This QC order no longer exists.", null, 404);
    }
    $st = eppQcoT($r['STATUS']);
    if ($st !== 'T') {
        apiResponse(false, "This QC order is " . (EPP_QCO_STATUS[$st] ?? $st) . ", not pending authorization.", null, 409);
    }
    $site = eppQcoT($r['SITE_CODE']);
    if ($site !== eppTaskSite()) {
        apiResponse(false, "This QC order belongs to {$site}. Please choose that company to authorize it.", null, 400);
    }
    if ($decision !== 'C') {
        return $r;
    }
    if (!in_array(eppQcoT($r['QORDER_TYPE']), ['I', 'M'], true)) {
        apiResponse(false, "This QC order's type (" . eppQcoT($r['QORDER_TYPE']) . ") can't be authorized here.", null, 400);
    }
    if (eppQcoT($r['REL']) === '') {
        apiResponse(false, "This QC order has no test date. Please reject it so QC can fill it in.", null, 400);
    }
    return $r;
}

/** Moves stock of the lot between the site item's locations (store_bin_proc.trf_item_stock 'QC-ORD'), or stops. */
function eppQcoMove(array $r, array $p): void
{
    $num = fn($x) => eppItemNumSql($x);
    $k = eppPurPlsql(
        "BEGIN :o_k := TO_CHAR(store_bin_proc.trf_item_stock(TO_DATE(:p_date, 'YYYY-MM-DD'), :p_item, :p_site, :p_from_lot, :p_to_lot, 'NA',
             {$num(':p_qty')}, {$num(':p_smpl')}, :p_from, :p_to, 'QC-ORD', :p_no, {$num(':p_rate')},
             TO_DATE(:p_mfg, 'YYYY-MM-DD'), TO_DATE(:p_exp, 'YYYY-MM-DD'))); END;",
        [
            ':p_date' => eppQcoT($r['REL']), ':p_item' => eppQcoT($r['ITEM_CODE']), ':p_site' => eppQcoT($r['SITE_CODE']),
            ':p_from_lot' => $p['fromLot'], ':p_to_lot' => $p['toLot'], ':p_qty' => $p['qty'], ':p_smpl' => $p['sample'],
            ':p_from' => $p['from'], ':p_to' => $p['to'], ':p_no' => eppQcoT($r['QORDER_NO']), ':p_rate' => $p['rate'],
            ':p_mfg' => $p['mfg'] ?: null, ':p_exp' => $p['exp'] ?: null,
        ],
        [':o_k']
    )[':o_k'];
    if ((string)$k === '-1') {
        eppAdiFail("Unable to move {$p['qty']} of " . eppQcoT($r['ITEM_CODE']) . " (lot {$p['fromLot']}) from {$p['from']} to {$p['to']}.");
    }
}

/** Posts the samples' value (bcs_gentran 'QC-ORD', P1 = P2 = value, as the old page), or stops. */
function eppQcoPost(array $r, string $value, string $empCode): void
{
    $year = eppAdiYear()[0];
    $prd = multiRec(
        "SELECT ACCT_PRD, CODE FROM BCS_PERIOD WHERE TO_DATE(:p_date, 'YYYY-MM-DD') BETWEEN FR_DATE AND TO_DATE AND ACCT_PRD = :p_yr AND ROWNUM = 1",
        [':p_date' => eppQcoT($r['REL']), ':p_yr' => $year]
    )[0] ?? null;
    if (!$prd) {
        eppAdiFail("No accounting period of year {$year} covers the test date " . eppQcoT($r['REL']) . ".");
    }
    $curr = eppQcoT(multiRec(
        "SELECT F.CURR_CODE FROM BCS_SITE S JOIN BCS_FINENT F ON F.FIN_ENTITY = S.FIN_ENTITY WHERE S.SITE_CODE = :p_site",
        [':p_site' => eppQcoT($r['SITE_CODE'])]
    )[0]['CURR_CODE'] ?? '');
    $nulls = implode(', ', array_fill(0, 18, 'NULL'));
    $res = eppPurPlsql(
        "DECLARE l_res NUMBER;
         BEGIN
             bcs_gentran.gentran('QC-ORD', :p_no, TO_DATE(:p_date, 'YYYY-MM-DD'), :p_site, :p_ser, :p_yr, :p_prd, NULL, NULL, :p_curr,
                                 NULL, NULL, :p_user, " . eppItemNumSql(':p_v') . ", " . eppItemNumSql(':p_v') . ", {$nulls}, l_res);
             :o_res := TO_CHAR(l_res);
         END;",
        [
            ':p_no' => eppQcoT($r['QORDER_NO']), ':p_date' => eppQcoT($r['REL']), ':p_site' => eppQcoT($r['SITE_CODE']),
            ':p_ser' => eppQcoT($r['ITEM_SER']), ':p_yr' => eppQcoT($prd['ACCT_PRD']), ':p_prd' => eppQcoT($prd['CODE']),
            ':p_curr' => $curr, ':p_user' => mb_substr(mb_strtoupper($empCode), 0, 10), ':p_v' => $value,
        ],
        [':o_res']
    );
    $k = trim((string)$res[':o_res']);
    if ($k === '0' || $k === '-1' || $k === '') {
        eppAdiFail($k === '-1' ? "The samples weren't posted: debit and credit don't tally (QC-ORD)." : "The samples weren't posted (QC-ORD).");
    }
}

/** Returns a GRN lot's failed quantity: a P-RET receipt (type Q) with its tax, and the "po_return" task. Returns its number. */
function eppQcoReturn(array $r, array $det, string $lot, string $retQty, string $empCode): string
{
    $site = eppQcoT($r['SITE_CODE']);
    $year = eppAdiYear()[0];
    $no = eppQcoT($r['QORDER_NO']);
    $rcp = eppQcoT($r['PORCP_NO']);
    $num = fn($x) => eppItemNumSql($x);
    $by = mb_substr(mb_strtoupper($empCode), 0, 10);
    $retId = eppQcoT(multiRec("SELECT utility_proc.get_tranId(:p_site, :p_yr, 'GN') AS T FROM DUAL", [':p_site' => $site, ':p_yr' => $year])[0]['T'] ?? '');
    if ($retId === '') {
        eppAdiFail("Unable to generate the purchase return number for {$site} (transaction series GN, year {$year}).");
    }
    $hb = [':p_id' => $retId, ':p_date' => eppQcoT($r['REL']), ':p_by' => $by, ':p_rem' => mb_substr(eppQcoT($r['INTR_REMARKS']), 0, eppQcoLen('BCS_PO_RECEIPT', 'REMARKS', 200)) ?: null, ':p_grn' => $rcp];
    eppTaskExec(
        "INSERT INTO BCS_PO_RECEIPT (TRAN_ID, TRAN_DATE, EFF_DATE, TRAN_TYPE, SITE_CODE, PURC_ORDER, SUPP_CODE, DC_NO, DC_DATE, AMOUNT, TAX,
                                     NET_AMT, TRAN_SER, LR_NO, CONFIRMED, LR_DATE, LORRY_NO, VOUCH_CREATED, STATUS, CHG_ON, CURR_CODE,
                                     EXCH_RATE, ITEM_SER, CHG_BY, REMARKS, TRAN_ID_REF, RECIEPT_TYPE)
         SELECT :p_id, TO_DATE(:p_date, 'YYYY-MM-DD'), TO_DATE(:p_date, 'YYYY-MM-DD'), G.TRAN_TYPE, G.SITE_CODE, G.PURC_ORDER, G.SUPP_CODE,
                G.DC_NO, G.DC_DATE, 0, 0, 0, 'P-RET', G.LR_NO, 'N', G.LR_DATE, G.LORRY_NO, 'N', 'T', SYSDATE, G.CURR_CODE, G.EXCH_RATE,
                G.ITEM_SER, :p_by, :p_rem, G.TRAN_ID, 'Q'
           FROM BCS_PO_RECEIPT G WHERE G.TRAN_ID = :p_grn",
        $hb
    );
    $rate = eppPoNumText($det['RATE']) ?: '0';
    $amt = number_format((float)$retQty * (float)$rate, 2, '.', '');
    $db = [
        ':p_id' => $retId, ':p_item' => eppQcoT($r['ITEM_CODE']), ':p_po' => eppQcoT($r['PURC_ORDER']), ':p_qty' => $retQty, ':p_rate' => $rate,
        ':p_clg' => eppPoNumText($det['RATE_CLG']) ?: null, ':p_unit' => eppQcoT($det['UNIT']) ?: null, ':p_amt' => $amt, ':p_lot' => $lot,
        ':p_batch' => eppQcoT($det['BATCH_NO']) ?: null, ':p_class' => $det['TAX_CLASS'], ':p_chap' => $det['TAX_CHAP'], ':p_env' => $det['TAX_ENV'],
        ':p_mfg' => (string)$det['MFG'] ?: null, ':p_exp' => (string)$det['EXP'] ?: null, ':p_rem' => "QC Return No :{$no}", ':o_id' => '',
    ];
    eppTaskExec(
        "INSERT INTO BCS_PO_RECEIPT_DETAILS (TRAN_ID, ITEM_CODE, PURC_ORDER, QUANTITY, RATE, RATE_CLG, UNIT, AMOUNT, TAX_AMT, NET_AMT, LOT_NO,
                                             BATCH_NO, MFG_DATE, EXPIRY_DATE, TAX_CLASS, TAX_CHAP, TAX_ENV, NO_ART, ADDITIONAL_COST, REMARKS)
         VALUES (:p_id, :p_item, :p_po, {$num(':p_qty')}, {$num(':p_rate')}, {$num(':p_clg')}, :p_unit, {$num(':p_amt')}, 0, {$num(':p_amt')},
                 :p_lot, :p_batch, TO_DATE(:p_mfg, 'YYYY-MM-DD'), TO_DATE(:p_exp, 'YYYY-MM-DD'), :p_class, :p_chap, :p_env, 1, 0, :p_rem)
         RETURNING TO_CHAR(ID) INTO :o_id",
        $db,
        [':o_id']
    );
    $detId = (string)$db[':o_id'];
    $res = eppPurPlsql(
        "DECLARE vtax NUMBER; vamt NUMBER; vedit VARCHAR2(10); vret NUMBER;
         BEGIN
           utility_proc.get_tax(:p_id, TO_DATE(:p_date, 'YYYY-MM-DD'), :p_item, 'P-RET', :p_chap, :p_class, :p_env,
                                {$num(':p_qty')}, {$num(':p_rate')}, {$num(':p_clg')}, :p_user, :p_det, vtax, vamt, vedit, vret);
           :o_ret := TO_CHAR(vret);
           :o_tax := TO_CHAR(NVL(vtax, 0), 'TM9', 'NLS_NUMERIC_CHARACTERS=''.,''');
         END;",
        [
            ':p_id' => $retId, ':p_date' => eppQcoT($r['REL']), ':p_item' => eppQcoT($r['ITEM_CODE']), ':p_chap' => $det['TAX_CHAP'],
            ':p_class' => $det['TAX_CLASS'], ':p_env' => $det['TAX_ENV'], ':p_qty' => $retQty, ':p_rate' => $rate,
            ':p_clg' => eppPoNumText($det['RATE_CLG']) ?: null, ':p_user' => $by, ':p_det' => $detId,
        ],
        [':o_ret', ':o_tax']
    );
    if ((string)$res[':o_ret'] === '-1') {
        eppAdiFail("Unable to work out the tax of the purchase return.");
    }
    $tax = eppPoNumText($res[':o_tax']) ?: '0';
    $ub = [':p_tax' => $tax, ':p_net' => number_format((float)$amt + (float)$tax, 2, '.', ''), ':p_det' => $detId];
    eppTaskExec("UPDATE BCS_PO_RECEIPT_DETAILS SET TAX_AMT = {$num(':p_tax')}, NET_AMT = {$num(':p_net')} WHERE ID = TO_NUMBER(:p_det)", $ub);
    $tb = [':p_id' => $retId];
    eppTaskExec(
        "UPDATE BCS_PO_RECEIPT R
            SET (AMOUNT, TAX, NET_AMT) = (SELECT NVL(SUM(D.QUANTITY * D.RATE), 0), NVL(SUM(D.TAX_AMT), 0), NVL(SUM(D.NET_AMT), 0)
                                            FROM BCS_PO_RECEIPT_DETAILS D WHERE D.TRAN_ID = R.TRAN_ID)
          WHERE R.TRAN_ID = :p_id",
        $tb
    );
    eppQcoRaise('po_return', $retId, (eppQcoT($r['ITEM_DESCR']) ?: eppQcoT($r['ITEM_CODE'])) . ' (' . eppQcoT($r['PURC_ORDER']) . ')',
        eppQcoT($r['ITEM_SER']), null, $empCode);
    return $retId;
}

/**
 * "qc_conf" was decided (inside decideEppTask's transaction). Rejected: back to QC (status N, "qc_order" again for the one who
 * sent it, with the reason). Authorized: see the top of this file.
 */
function eppQcoDecided(array $r, string $decision, string $remarks, array $task, string $empCode): void
{
    $no = eppQcoT($r['QORDER_NO']);
    $b = [':p_no' => $no];
    eppTaskExec("UPDATE BCS_QC_ORDER SET STATUS = STATUS WHERE QORDER_NO = :p_no", $b);
    $r = eppQcoRow($no);
    if (eppQcoT($r['STATUS']) !== 'T') {
        eppAdiFail("QC order {$no} is no longer pending authorization.");
    }
    if ($decision !== 'C') {
        $b = [':p_no' => $no];
        eppTaskExec("UPDATE BCS_QC_ORDER SET STATUS = 'N', STATUS_DATE = SYSDATE WHERE QORDER_NO = :p_no", $b);
        $desc = (eppQcoT($r['ITEM_DESCR']) ?: eppQcoT($r['ITEM_CODE'])) . ' ' . (eppQcoT($r['QORDER_TYPE']) === 'I' ? 'GRN' : 'LOT') . '-' . eppQcoT($r['LOT_NO']);
        eppQcoRaise(EPP_QCO_TASK, $no, $desc, eppQcoT($r['ITEM_SER']), $task['id'], $empCode, [
            'for' => $task['createdBy'] === '' ? null : mb_substr($task['createdBy'], 0, 10),
            'remarks' => mb_substr(mb_strtoupper($remarks), 0, eppQcoLen('BCS_USER_TASKS', 'REMARKS', 200)) ?: null,
        ]);
        return;
    }

    $site = eppQcoT($r['SITE_CODE']);
    $item = eppQcoT($r['ITEM_CODE']);
    $type = eppQcoT($r['QORDER_TYPE']);
    $qtyM = eppQcoMilli($r['QTY']);
    $passM = eppQcoMilli($r['PASSED']);
    $rejM = eppQcoMilli($r['REJECTED']);
    $smplM = eppQcoMilli($r['SAMPLE']) + eppQcoMilli($r['RET']);
    if ($passM + $rejM + $smplM !== $qtyM || $qtyM <= 0) {
        eppAdiFail("QC order {$no}'s quantities don't add up to " . eppQcoFromMilli($qtyM) . ". Please reject it so QC can correct them.");
    }
    $locs = multiRec(
        "SELECT A.LOC_CODE_INSP, A.LOC_CODE_APRV, A.LOC_CODE_REJ, A.ITEM_SER, S.BIN_NO_REQD
           FROM BCS_SITE_ITEMS A LEFT JOIN BCS_SITE_ITEMSER S ON S.ITEM_SER = A.ITEM_SER AND S.SITE_CODE = A.SITE_CODE
          WHERE A.ITEM_CODE = :p_item AND A.SITE_CODE = :p_site",
        [':p_item' => $item, ':p_site' => $site]
    )[0] ?? null;
    if (!$locs) {
        eppAdiFail("{$item} isn't an item of {$site}.");
    }
    $insp = eppQcoT($locs['LOC_CODE_INSP']);
    $aprv = eppQcoT($locs['LOC_CODE_APRV']);
    $rejc = eppQcoT($locs['LOC_CODE_REJ']);
    $bins = eppQcoT($locs['BIN_NO_REQD']) === 'Y';
    $num = fn($x) => eppItemNumSql($x);

    if ($type === 'I') {
        $rcp = eppQcoT($r['PORCP_NO']);
        $fromLot = eppQcoLotEditable($r) ? (eppQcoT($r['BATCH_NO']) ?: eppQcoT($r['LOT_NO'])) : eppQcoT($r['LOT_NO']);
        $lot = eppQcoLotEditable($r) ? eppQcoT($r['LOT_NO']) : $no;
        $det = multiRec(
            "SELECT * FROM (
                SELECT TO_CHAR(ID) AS ID, TO_CHAR(RATE) AS RATE, TO_CHAR(RATE_CLG) AS RATE_CLG, UNIT, BATCH_NO, TAX_CLASS, TAX_CHAP, TAX_ENV,
                       TO_CHAR(MFG_DATE, 'YYYY-MM-DD') AS MFG, TO_CHAR(EXPIRY_DATE, 'YYYY-MM-DD') AS EXP, TO_CHAR(LINE_NO_ORD) AS LINE
                  FROM BCS_PO_RECEIPT_DETAILS WHERE TRAN_ID = :p_rcp AND ITEM_CODE = :p_item
                 ORDER BY CASE WHEN LOT_NO = :p_lot THEN 0 ELSE 1 END, ID
             ) WHERE ROWNUM = 1",
            [':p_rcp' => $rcp, ':p_item' => $item, ':p_lot' => $fromLot]
        )[0] ?? null;
        if (!$det) {
            eppAdiFail("The line of {$item} on GRN {$rcp} wasn't found.");
        }
        $rate = eppPoNumText($det['RATE']) ?: '0';
        $mfg = (string)$det['MFG'];
        $exp = (string)$det['EXP'];
        $lb = [':p_lot' => $lot, ':p_id' => (string)$det['ID']];
        eppTaskExec("UPDATE BCS_PO_RECEIPT_DETAILS SET LOT_NO = :p_lot WHERE ID = TO_NUMBER(:p_id)", $lb);
        $poNo = eppQcoT($r['PURC_ORDER']);
        $line = (string)$det['LINE'];
        $lineSql = $line === '' ? "PURC_ORDER = :p_po AND ITEM_CODE = :p_item" : "PURC_ORDER = :p_po AND ITEM_CODE = :p_item AND ID = TO_NUMBER(:p_line)";
        $lineBinds = fn() => [':p_po' => $poNo, ':p_item' => $item] + ($line === '' ? [] : [':p_line' => $line]);

        if ($rejM > 0) {
            $retQty = eppQcoFromMilli($passM > 0 ? $rejM : $rejM + $smplM);
            $db = [':p_qty' => $retQty] + $lineBinds();
            eppTaskExec("UPDATE BCS_PO_DETAILS SET DLV_QTY = NVL(DLV_QTY, 0) - {$num(':p_qty')} WHERE {$lineSql}", $db);
            eppQcoReturn($r, $det, $lot, $retQty, $empCode);
        }
    } else {
        $fromLot = eppQcoT($r['LOT_NO']);
        $lot = $fromLot;
        $rate = eppPoNumText(multiRec("SELECT TO_CHAR(RATE) AS R FROM BCS_WO_RECEIPT WHERE TRAN_ID = :p_id", [':p_id' => eppQcoT($r['PORCP_NO'])])[0]['R'] ?? '') ?: '0';
        $mfg = (string)$r['MFG'];
        $exp = (string)$r['EXP'];
    }

    $effect = 'N';
    if ($bins) {
        // As the old page: the bin allocation moves the stock.
        eppQcoRaise('stock_bin_allocation', $no, ($r['ITEM_DESCR'] ? eppQcoT($r['ITEM_DESCR']) : $item) . ' (' . eppQcoT($r['PORCP_NO']) . ')',
            eppQcoT($locs['ITEM_SER']), null, $empCode, ['udf2' => $item]);
    } else {
        $move = ['fromLot' => $fromLot, 'toLot' => $lot, 'from' => $insp, 'rate' => $rate, 'mfg' => $mfg, 'exp' => $exp];
        if ($passM > 0) {
            $effect = 'Y';
            eppQcoMove($r, $move + ['qty' => eppQcoFromMilli($passM), 'sample' => eppQcoFromMilli($smplM), 'to' => $aprv]);
            if ($rejM > 0) {
                eppQcoMove($r, $move + ['qty' => eppQcoFromMilli($rejM), 'sample' => '0', 'to' => $rejc]);
            }
        } elseif ($type === 'I') {
            eppQcoMove($r, $move + ['qty' => eppQcoFromMilli($rejM + $smplM), 'sample' => eppQcoFromMilli($smplM), 'to' => $rejc]);
        } else {
            eppQcoMove($r, $move + ['qty' => eppQcoFromMilli($rejM), 'sample' => eppQcoFromMilli($smplM), 'to' => $rejc]);
        }
    }

    if ($type === 'I') {
        $cb = [':p_id' => (string)$det['ID']];
        eppTaskExec("UPDATE BCS_PO_RECEIPT_DETAILS SET STATUS = 'C' WHERE ID = TO_NUMBER(:p_id)", $cb);
        $pb = $lineBinds();
        eppTaskExec("UPDATE BCS_PO_DETAILS SET STATUS = 'C' WHERE {$lineSql} AND DLV_QTY >= QUANTITY AND NVL(STATUS, 'O') = 'O'", $pb);
        $ob = [':p_po' => $poNo];
        eppTaskExec(
            "UPDATE BCS_PURCHASE_ORDER SET STATUS = 'C'
              WHERE PURC_ORDER = :p_po AND NOT EXISTS (SELECT 1 FROM BCS_PO_DETAILS D WHERE D.PURC_ORDER = :p_po AND NVL(D.STATUS, 'O') <> 'C')",
            $ob
        );
    }
    // As the old page, once something passed; nothing to post when no sample was taken.
    $value = number_format((float)$rate * $smplM / 1000, 2, '.', '');
    if ($passM > 0 && (float)$value > 0) {
        eppQcoPost($r, $value, $empCode);
    }

    $ub = [
        ':p_new' => $type === 'I' ? $lot : null, ':p_loc' => $type === 'I' ? ($aprv ?: null) : null, ':p_rem' => mb_substr(mb_strtoupper($remarks), 0, eppQcoLen('BCS_QC_ORDER', 'REMARKS', 200)) ?: null,
        ':p_eff' => $effect, ':p_mfg' => $mfg === '' ? null : $mfg, ':p_no' => $no,
    ];
    eppTaskExec(
        "UPDATE BCS_QC_ORDER SET LOT_NO_NEW = NVL(:p_new, LOT_NO_NEW), LOC_CODE = NVL(:p_loc, LOC_CODE), STATUS = 'C', STATUS_DATE = SYSDATE,
                REMARKS = :p_rem, EFFECT_STOCK = :p_eff, MFG_DATE = NVL(TO_DATE(:p_mfg, 'YYYY-MM-DD'), MFG_DATE)
          WHERE QORDER_NO = :p_no AND STATUS = 'T'",
        $ub
    );
}

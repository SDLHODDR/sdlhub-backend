<?php
/*
 * EPP > QA > Transaction > PDO Entry (old pdo_epp_edit.php / pdo_epp_sv.php; no menu row in the old EPP, and its
 * BCS_PDO_DETAILS table was never created there). A consumer's product complaint (PDO) and its hand-overs:
 *
 *   BCS_PDO          the complaint: ID / REF_NO (BCS_PDO_SEQ; REF_NO = number + MMYY + source, as the old pdo_ref_no()),
 *                    consumer, nature, source, physical PDO received, description, date, product (item), division
 *                    (from the item's PHY_ATTRIB_4), region (TEAMSDL.SFM_GEO_REGION), HQ, concern manager (cadre K1),
 *                    batch, mfg date, units, store, PDO_FWD_TO_HCS (the HCS person), PDO_STATUS, PDO_END_DATE.
 *   BCS_PDO_DETAILS  one per complaint (REF_NO): the QC, HCS, Marketing and closing parts (see the setup script).
 *   BCS_PDO_DOC      attachments: DOC_KIND C complaint (entry), R HCS report (to Marketing), D dispatch copy (closing).
 *
 * Steps (PDO_STATUS, the old page's numbers and names; who holds it; the Hub task raised for them):
 *   1  PDO Added                          the one who registered it (draft)
 *   2  PDO Confirmed                      the HCS person (PDO_FWD_TO_HCS)        task "pdo_hcs"
 *   4  PDO Forwarded To QC By HCS         the QC person (PDO_FWD_TO_QC)          task "pdo_qc"
 *   6  PDO Forwarded To HCS By QC         the HCS person                         task "pdo_hcs"
 *   8  PDO Forwarded To Marketing By HCS  the Marketing person (PDO_FWD_TO_MRKT) task "pdo_mkt"
 *  10  PDO Forwarded To HCS By Marketing  the HCS person                         task "pdo_hcs"
 *  14  PDO Closed
 * Save keeps the step; Send (Close at 10) closes the holder's open PDO tasks and raises the next one. Only the holder
 * changes their step's part; everyone with access sees the whole complaint.
 *
 * Not carried over: the e-mails (consumer acknowledgement, consumer + DM on forwarding to Marketing, HCS, concern
 * manager: the old ones went to a hardcoded test address); the old "At ..." in-between statuses (3, 5, 7, 9, 11) and
 * the manager's steps (12, 13), which had no page.
 */

require_once __DIR__ . "/../stores/adjIssueCommon.php";   // eppAdiYear, eppAdiText, eppAdiDate; eppTaskFlow
require_once __DIR__ . "/../purchase/prcCommon.php";      // eppPrcUploaded, EPP_PRC_DOC_TYPES, documentRootPath
require_once __DIR__ . "/../vendor/vendorCommon.php";     // eppVndSizes

const EPP_PDO_PROC = 'pdo_epp_edit.php';
const EPP_PDO_SCREEN = 'PDO Entry';
const EPP_PDO_TASKS = ['hcs' => 'pdo_hcs', 'qc' => 'pdo_qc', 'mkt' => 'pdo_mkt'];
const EPP_PDO_STATUS = [
    1  => 'PDO Added',
    2  => 'PDO Confirmed',
    4  => 'PDO Forwarded To QC By HCS',
    6  => 'PDO Forwarded To HCS By QC',
    8  => 'PDO Forwarded To Marketing By HCS',
    10 => 'PDO Forwarded To HCS By Marketing',
    14 => 'PDO Closed',
];
/** The part each status's holder fills in. */
const EPP_PDO_STEP = [1 => 'entry', 2 => 'toQc', 4 => 'qc', 6 => 'toMkt', 8 => 'mkt', 10 => 'close'];
const EPP_PDO_NATURES = ['Packing Related', 'Quality Related', 'Efficacy Related', 'Other'];
const EPP_PDO_SOURCES = ['HO' => 'Head Office', 'HP' => 'Helpline', 'TL' => 'Telegram', 'HC' => 'Health Care'];
const EPP_PDO_ACTIONS = ['Provide Credit Note', 'Provide Replacement'];
const EPP_PDO_DIVISIONS = ['VKT' => 'SDL-Vikrant', 'SHL' => 'SHL-India', 'VST' => 'SDL-Vistaar', 'VKM' => 'SDL-Vikram'];
const EPP_PDO_DOC_KINDS = ['C' => 'Complaint', 'R' => 'HCS Report', 'D' => 'Dispatch Copy'];
const EPP_PDO_DOC_DIR = "uploads/epp/pdo";
const EPP_PDO_DEPT_HCS = '26';
const EPP_PDO_DEPT_QC = '09';
const EPP_PDO_LOOKUP_MAX = 50;

function eppPdoT($v): string
{
    return trim(preg_replace('/\s+/u', ' ', (string)($v ?? '')));
}

/** 'edit' (PDO Entry is in the menu: may register), 'view' (holds a PDO task type), or stops with 403. */
function eppPdoAccess(string $empCode): string
{
    $menu = multiRec(
        "SELECT 1 AS OK
           FROM BCS_USER_RIGHTS B
           JOIN BCS_PROFILE_MENU C ON C.PROFILE_ID = B.PROFILE_ID AND C.STATUS = 'A'
           JOIN BCS_SUBMENU F ON F.ID = C.SUB_MENU_ID AND F.STATUS = 'A'
          WHERE TRIM(B.USER_CODE) = :p_emp_code AND NVL(B.STATUS, 'A') = 'A' AND LOWER(TRIM(F.PROC)) LIKE :p_proc AND ROWNUM = 1",
        [':p_emp_code' => $empCode, ':p_proc' => EPP_PDO_PROC . '%']
    );
    if ($menu) {
        return 'edit';
    }
    foreach (EPP_PDO_TASKS as $g) {
        $m = eppTaskMaster($g);
        if ($m && eppTaskHasProfile((string)$m['ID'], $empCode)) {
            return 'view';
        }
    }
    apiResponse(false, "You don't have access to " . EPP_PDO_SCREEN . ".", null, 403);
}

/** The login company's financial entity ('' when none). */
function eppPdoFin(): string
{
    $site = eppTaskSite();
    if ($site === '') {
        return '';
    }
    return eppPdoT(multiRec("SELECT FIN_ENTITY FROM BCS_SITE WHERE SITE_CODE = :p_site", [':p_site' => $site])[0]['FIN_ENTITY'] ?? '');
}

/** Text column lengths of the PDO tables (defaults when a column isn't there yet). */
function eppPdoSizes(): array
{
    $s = eppVndSizes(['BCS_PDO', 'BCS_PDO_DETAILS', 'BCS_PDO_DOC']);
    $len = fn($t, $c, $d) => is_int($s[$t][$c] ?? null) && $s[$t][$c] > 0 ? $s[$t][$c] : $d;
    return [
        'consName'     => $len('BCS_PDO', 'CONSUMER_NAME', 50),
        'consContact'  => $len('BCS_PDO', 'CONSUMER_CONTACT', 10),
        'consContact2' => $len('BCS_PDO', 'CONSUMER_ALTER_CONTACT', 10),
        'consEmail'    => $len('BCS_PDO', 'CONSUMER_EMAIL', 50),
        'consAddress'  => $len('BCS_PDO', 'CONSUMER_ADDRESS', 500),
        'complaint'    => $len('BCS_PDO', 'COMPLAIN_DESC', 20),
        'hq'           => $len('BCS_PDO', 'HQ', 20),
        'batchNo'      => $len('BCS_PDO', 'PRODUCT_BATCH_NO', 20),
        'store'        => $len('BCS_PDO', 'PRODUCT_PURCHASED_FROM', 255),
        'region'       => $len('BCS_PDO', 'PDO_REGION', 20),
        'qcRemark'     => $len('BCS_PDO_DETAILS', 'QC_REMARK_TO_HCS', 1000),
        'oplRemark'    => $len('BCS_PDO_DETAILS', 'OPL_QC_REMARK', 1000),
        'dmRemark'     => $len('BCS_PDO_DETAILS', 'REMARK_DM', 1000),
        'creditNote'   => $len('BCS_PDO_DETAILS', 'CREDIT_NOTE', 30),
        'soNo'         => $len('BCS_PDO_DETAILS', 'SALES_ORDER_NO', 30),
        'invoiceNo'    => $len('BCS_PDO_DETAILS', 'INVOICE_NO', 30),
        'msgToHcs'     => $len('BCS_PDO_DETAILS', 'MSG_TO_HCS', 1000),
        'newBatchNo'   => $len('BCS_PDO_DETAILS', 'NEW_PRODUCT_BATCH_NO', 20),
        'closeRemarks' => $len('BCS_PDO_DETAILS', 'CLOSE_REMARKS', 1000),
        'docName'      => $len('BCS_PDO_DOC', 'DOC_LABEL', 100),
    ];
}

const EPP_PDO_EMP_NAME = "TRIM(E.EMP_FNAME || ' ' || E.EMP_LNAME)";

/** Employees as options [{value, label}] (code - name). $where uses alias E; $binds its binds. */
function eppPdoEmpOptions(string $where, array $binds): array
{
    return array_map(fn($r) => [
        'value' => eppPdoT($r['EMP_CODE']),
        'label' => eppPdoT($r['NM']) . ' (' . eppPdoT($r['EMP_CODE']) . ')',
    ], multiRec(
        "SELECT E.EMP_CODE, " . EPP_PDO_EMP_NAME . " AS NM FROM BCS_EMPLOYEE E WHERE E.STATUS = 'A' AND {$where} ORDER BY 2",
        $binds
    ) ?: []);
}

/** The fixed lists of the page. */
function eppPdoOptions(): array
{
    $fin = eppPdoFin();
    $regions = array_map(fn($r) => ['value' => eppPdoT($r['REGN_ID']), 'label' => eppPdoT($r['REGN_DESC'])],
        multiRec("SELECT REGN_ID, REGN_DESC FROM TEAMSDL.SFM_GEO_REGION ORDER BY REGN_DESC", []) ?: []);
    return [
        'natures'   => array_map(fn($n) => ['value' => $n, 'label' => $n], EPP_PDO_NATURES),
        'sources'   => array_map(fn($k, $v) => ['value' => $k, 'label' => $v], array_keys(EPP_PDO_SOURCES), EPP_PDO_SOURCES),
        'received'  => [['value' => 'Yes', 'label' => 'Yes'], ['value' => 'No', 'label' => 'No']],
        'actions'   => array_map(fn($n) => ['value' => $n, 'label' => $n], EPP_PDO_ACTIONS),
        'regions'   => $regions,
        'hcs'       => eppPdoEmpOptions(
            "E.DEPT_CODE = :p_dept AND E.PAY_SITE IN (SELECT SITE_CODE FROM BCS_SITE WHERE FIN_ENTITY = :p_fin)",
            [':p_dept' => EPP_PDO_DEPT_HCS, ':p_fin' => $fin]
        ),
        'qc'        => eppPdoEmpOptions("E.DEPT_CODE = :p_dept", [':p_dept' => EPP_PDO_DEPT_QC]),
    ];
}

/** The item series PDO products come from (BCS_FINENT_PARAMS PDO_ITEM_SER, comma list); [] when not set. */
function eppPdoItemSeries(string $fin): array
{
    $v = eppPdoT(multiRec(
        "SELECT PARAM_VALUE FROM BCS_FINENT_PARAMS WHERE PARAM_NAME = 'PDO_ITEM_SER' AND FIN_ENTITY = :p_fin",
        [':p_fin' => $fin]
    )[0]['PARAM_VALUE'] ?? '');
    return array_values(array_filter(array_map('trim', explode(',', $v)), fn($s) => $s !== ''));
}

/**
 * Searches as the user types: item (products, with their division), mkt (any active employee), mgr (cadre K1 of the
 * company), cust (super stockists / stockists of the company). [{value, label, division?}], at most EPP_PDO_LOOKUP_MAX.
 */
function eppPdoLookup(string $kind, string $q): array
{
    $fin = eppPdoFin();
    $like = '%' . mb_strtoupper(eppPdoT($q)) . '%';
    $max = EPP_PDO_LOOKUP_MAX;
    if ($kind === 'item') {
        $series = eppPdoItemSeries($fin);
        $binds = [':p_fin' => $fin, ':p_q' => $like];
        $serSql = '';
        if ($series) {
            $names = [];
            foreach ($series as $i => $s) {
                $names[] = ":p_ser{$i}";
                $binds[":p_ser{$i}"] = $s;
            }
            $serSql = " AND SI.ITEM_SER IN (" . implode(', ', $names) . ")";
        }
        $rows = multiRec(
            "SELECT * FROM (
               SELECT I.ITEM_CODE, I.SH_DESCR, I.DESCR, I.PHY_ATTRIB_4
                 FROM BCS_ITEM I
                WHERE I.STATUS = 'A' AND I.PHY_ATTRIB_4 IN ('VKT', 'SHL', 'VST', 'VKM')
                  AND I.ITEM_CODE IN (SELECT SI.ITEM_CODE FROM BCS_SITE_ITEMS SI
                                       WHERE SI.SITE_CODE IN (SELECT SITE_CODE FROM BCS_SITE WHERE FIN_ENTITY = :p_fin){$serSql})
                  AND (UPPER(I.ITEM_CODE) LIKE :p_q OR UPPER(I.SH_DESCR) LIKE :p_q OR UPPER(I.DESCR) LIKE :p_q)
                ORDER BY I.SH_DESCR, I.ITEM_CODE
             ) WHERE ROWNUM <= {$max}",
            $binds
        ) ?: [];
        return array_map(fn($r) => [
            'value'    => eppPdoT($r['ITEM_CODE']),
            'label'    => eppPdoT($r['ITEM_CODE']) . ' - ' . (eppPdoT($r['SH_DESCR']) ?: eppPdoT($r['DESCR'])),
            'division' => EPP_PDO_DIVISIONS[eppPdoT($r['PHY_ATTRIB_4'])] ?? '',
        ], $rows);
    }
    if ($kind === 'mkt' || $kind === 'mgr') {
        $binds = [':p_q' => $like, ':p_q2' => $like];
        $extra = '';
        if ($kind === 'mgr') {
            $extra = " AND E.CADRE = 'K1' AND E.PAY_SITE IN (SELECT SITE_CODE FROM BCS_SITE WHERE FIN_ENTITY = :p_fin)";
            $binds[':p_fin'] = $fin;
        }
        $rows = multiRec(
            "SELECT * FROM (
               SELECT E.EMP_CODE, " . EPP_PDO_EMP_NAME . " AS NM FROM BCS_EMPLOYEE E
                WHERE E.STATUS = 'A'{$extra}
                  AND (UPPER(E.EMP_CODE) LIKE :p_q OR UPPER(E.EMP_FNAME || ' ' || E.EMP_LNAME) LIKE :p_q2)
                ORDER BY 2
             ) WHERE ROWNUM <= {$max}",
            $binds
        ) ?: [];
        return array_map(fn($r) => [
            'value' => eppPdoT($r['EMP_CODE']),
            'label' => eppPdoT($r['NM']) . ' (' . eppPdoT($r['EMP_CODE']) . ')',
        ], $rows);
    }
    if ($kind === 'cust') {
        $rows = multiRec(
            "SELECT * FROM (
               SELECT C.CUST_CODE, C.CUST_NAME FROM BCS_CUSTOMER C
                WHERE C.STATUS = 'A' AND C.CUST_TYPE IN ('S', 'T')
                  AND C.CUST_CODE IN (SELECT SC.CUST_CODE FROM BCS_SITE_CUSTOMER SC
                                       WHERE SC.SITE_CODE IN (SELECT SITE_CODE FROM BCS_SITE WHERE FIN_ENTITY = :p_fin))
                  AND (UPPER(C.CUST_CODE) LIKE :p_q OR UPPER(C.CUST_NAME) LIKE :p_q2)
                ORDER BY C.CUST_NAME
             ) WHERE ROWNUM <= {$max}",
            [':p_fin' => $fin, ':p_q' => $like, ':p_q2' => $like]
        ) ?: [];
        return array_map(fn($r) => [
            'value' => eppPdoT($r['CUST_CODE']),
            'label' => eppPdoT($r['CUST_NAME']) . ' (' . eppPdoT($r['CUST_CODE']) . ')',
        ], $rows);
    }
    return [];
}

/** A sales order's invoice (the old "Sales Order Number" look-up): {invoiceNo, invoiceDate} or null. */
function eppPdoInvoice(string $so): ?array
{
    $r = multiRec(
        "SELECT * FROM (SELECT DESP_ID, TO_CHAR(DESP_DATE, 'YYYY-MM-DD') AS DD FROM BCS_SO_DESPATCH
                         WHERE SORD_NO = :p_so ORDER BY DESP_DATE DESC) WHERE ROWNUM = 1",
        [':p_so' => mb_strtoupper(eppPdoT($so))]
    )[0] ?? null;
    return $r ? ['invoiceNo' => eppPdoT($r['DESP_ID']), 'invoiceDate' => (string)$r['DD']] : null;
}

/** One complaint with its details and the names of its codes, or null. */
function eppPdoRow(string $ref): ?array
{
    $d = fn($c) => "TO_CHAR({$c}, 'YYYY-MM-DD')";
    $name = fn($c) => "(SELECT " . EPP_PDO_EMP_NAME . " FROM BCS_EMPLOYEE E WHERE E.EMP_CODE = {$c})";
    $rows = multiRec(
        "SELECT P.REF_NO, TO_CHAR(P.ID) AS ID, P.CONSUMER_NAME, TO_CHAR(P.CONSUMER_CONTACT) AS CONTACT,
                TO_CHAR(P.CONSUMER_ALTER_CONTACT) AS CONTACT2, P.CONSUMER_EMAIL, P.CONSUMER_ADDRESS, P.NATURE_OF_COMPLAINT,
                P.COMPLAINT_SOURCE, P.PDO_RECEIVED, P.COMPLAIN_DESC, {$d('P.COMPLAIN_DATE')} AS COMP_DATE,
                P.PRODUCT_CODE, (SELECT NVL(I.SH_DESCR, I.DESCR) FROM BCS_ITEM I WHERE I.ITEM_CODE = P.PRODUCT_CODE) AS PRODUCT_NAME,
                P.PDO_DIVISION, P.PDO_REGION, P.HQ, P.PDO_CONCERN_MANAGER, {$name('P.PDO_CONCERN_MANAGER')} AS MGR_NAME,
                P.PRODUCT_BATCH_NO, {$d('P.PRODUCT_MNF_DATE')} AS MFG_DATE, TO_CHAR(P.PRODUCT_UNIT) AS UNITS,
                P.PRODUCT_PURCHASED_FROM, P.PDO_FWD_TO_HCS, {$name('P.PDO_FWD_TO_HCS')} AS HCS_NAME,
                {$d('P.PDO_REGISTER_DATE')} AS REG_DATE, NVL(P.PDO_STATUS, 1) AS STATUS, {$d('P.PDO_END_DATE')} AS END_DATE,
                P.PDO_REGISTER_FROM, TO_CHAR(P.CHG_ON, 'DD-Mon-YYYY HH:MI AM') AS CHG_TXT, TO_CHAR(P.CHG_ON, 'YYYYMMDDHH24MISS') AS CHG_KEY,
                P.CHG_BY,
                D.CREATED_BY, {$name('D.CREATED_BY')} AS CREATED_NAME, {$d('D.PDO_REC_DATE')} AS REC_DATE,
                D.PDO_FWD_TO_QC, {$name('D.PDO_FWD_TO_QC')} AS QC_NAME, {$d('D.PDO_FW_TO_QC_DATE')} AS QC_FWD_DATE,
                D.QC_REMARK_TO_HCS, D.OPL_QC_REMARK, {$d('D.QC_REMARK_DATE')} AS QC_DATE, D.CHG_BY_QC,
                D.PDO_FWD_TO_MRKT, {$name('D.PDO_FWD_TO_MRKT')} AS MKT_NAME, D.HCS_REMARK_TO_MRKT, D.REMARK_DM,
                {$d('D.SENT_TO_MRKT_DATE')} AS MKT_FWD_DATE,
                D.SSTK, (SELECT C.CUST_NAME FROM BCS_CUSTOMER C WHERE C.CUST_CODE = D.SSTK) AS SSTK_NAME,
                D.CREDIT_NOTE, {$d('D.CREDIT_NOTE_DATE')} AS CN_DATE, D.SALES_ORDER_NO, D.INVOICE_NO,
                {$d('D.INVOICE_DATE')} AS INV_DATE, D.MSG_TO_HCS, {$d('D.MRKT_REMARK_DATE')} AS MKT_DATE, D.CHG_BY_MRKT,
                {$d('D.NEW_PRD_MFG_DATE')} AS NEW_MFG_DATE, {$d('D.REPLACEMENT_DATE')} AS REPL_DATE, D.NEW_PRODUCT_BATCH_NO,
                D.REPLACEMENT_GIVEN_BY, {$name('D.REPLACEMENT_GIVEN_BY')} AS REPL_NAME, D.CLOSE_REMARKS
           FROM BCS_PDO P LEFT JOIN BCS_PDO_DETAILS D ON D.REF_NO = P.REF_NO
          WHERE P.REF_NO = :p_ref",
        [':p_ref' => $ref]
    );
    return $rows[0] ?? null;
}

/** Who holds the complaint now (employee code; '' when closed). */
function eppPdoHolder(array $r): string
{
    switch ((int)$r['STATUS']) {
        case 1:
            return eppPdoT($r['CREATED_BY']);
        case 2:
        case 6:
        case 10:
            return eppPdoT($r['PDO_FWD_TO_HCS']);
        case 4:
            return eppPdoT($r['PDO_FWD_TO_QC']);
        case 8:
            return eppPdoT($r['PDO_FWD_TO_MRKT']);
    }
    return '';
}

/** The part this user may fill in now ('' when none). */
function eppPdoCan(array $r, string $empCode): string
{
    $holder = eppPdoHolder($r);
    if ($holder === '' || mb_strtoupper($holder) !== mb_strtoupper(trim($empCode))) {
        return '';
    }
    return EPP_PDO_STEP[(int)$r['STATUS']] ?? '';
}

/** Which attachment kinds the part may add / remove. */
function eppPdoDocKinds(string $can): array
{
    return ['entry' => ['C'], 'toQc' => ['C'], 'toMkt' => ['R'], 'close' => ['D']][$can] ?? [];
}

function eppPdoDocPath(string $path): string
{
    if ($path === '' || strpos($path, '..') !== false || strpos($path, EPP_PDO_DOC_DIR . '/') !== 0) {
        return '';
    }
    return documentRootPath($path);
}

/** The complaint's attachments: [{id, kind, kindText, name, available}]. */
function eppPdoDocs(string $ref): array
{
    return array_map(function ($d) {
        $full = eppPdoDocPath(trim((string)$d['DOC_PATH']));
        $ext = strtolower(pathinfo(trim((string)$d['DOC_PATH']), PATHINFO_EXTENSION));
        $name = eppPdoT($d['DOC_LABEL']) ?: 'Document';
        $kind = eppPdoT($d['DOC_KIND']);
        return [
            'id'        => (string)$d['ID'],
            'kind'      => $kind,
            'kindText'  => EPP_PDO_DOC_KINDS[$kind] ?? $kind,
            'name'      => $ext === '' ? $name : "{$name}.{$ext}",
            'available' => $full !== '' && is_file($full),
        ];
    }, multiRec(
        "SELECT TO_CHAR(ID) AS ID, DOC_KIND, DOC_LABEL, DOC_PATH FROM BCS_PDO_DOC WHERE REF_NO = :p_ref ORDER BY ID",
        [':p_ref' => $ref]
    ) ?: []);
}

/** The complaint for the page. */
function eppPdoLoad(string $ref, string $empCode): ?array
{
    $r = eppPdoRow($ref);
    if (!$r) {
        return null;
    }
    $st = (int)$r['STATUS'];
    $can = eppPdoCan($r, $empCode);
    $t = fn($k) => eppPdoT($r[$k] ?? '');
    $opt = fn($code, $label) => $code === '' ? null : ['value' => $code, 'label' => $label === '' ? $code : "{$label} ({$code})"];
    return [
        'pdo' => [
            'ref'          => $t('REF_NO'),
            'status'       => $st,
            'statusText'   => EPP_PDO_STATUS[$st] ?? (string)$st,
            'holder'       => eppPdoHolder($r),
            'regDate'      => (string)($r['REG_DATE'] ?? ''),
            'endDate'      => (string)($r['END_DATE'] ?? ''),
            'createdBy'    => $t('CREATED_BY'),
            'createdName'  => $t('CREATED_NAME'),
            'changedOn'    => (string)($r['CHG_TXT'] ?? ''),
            // entry
            'consName'     => $t('CONSUMER_NAME'),
            'consContact'  => $t('CONTACT'),
            'consContact2' => $t('CONTACT2'),
            'consEmail'    => $t('CONSUMER_EMAIL'),
            'consAddress'  => (string)($r['CONSUMER_ADDRESS'] ?? ''),
            'nature'       => $t('NATURE_OF_COMPLAINT'),
            'source'       => $t('COMPLAINT_SOURCE'),
            'received'     => $t('PDO_RECEIVED'),
            'complaint'    => (string)($r['COMPLAIN_DESC'] ?? ''),
            'compDate'     => (string)($r['COMP_DATE'] ?? ''),
            'product'      => $t('PRODUCT_CODE'),
            'division'     => $t('PDO_DIVISION'),
            'region'       => $t('PDO_REGION'),
            'hq'           => $t('HQ'),
            'manager'      => $t('PDO_CONCERN_MANAGER'),
            'batchNo'      => $t('PRODUCT_BATCH_NO'),
            'mfgDate'      => (string)($r['MFG_DATE'] ?? ''),
            'units'        => $t('UNITS'),
            'store'        => $t('PRODUCT_PURCHASED_FROM'),
            'hcsEmp'       => $t('PDO_FWD_TO_HCS'),
            // HCS to QC
            'recDate'      => (string)($r['REC_DATE'] ?? ''),
            'qcEmp'        => $t('PDO_FWD_TO_QC'),
            'qcFwdDate'    => (string)($r['QC_FWD_DATE'] ?? ''),
            // QC
            'qcRemark'     => (string)($r['QC_REMARK_TO_HCS'] ?? ''),
            'oplRemark'    => (string)($r['OPL_QC_REMARK'] ?? ''),
            'qcDate'       => (string)($r['QC_DATE'] ?? ''),
            // HCS to Marketing
            'mktEmp'       => $t('PDO_FWD_TO_MRKT'),
            'action'       => $t('HCS_REMARK_TO_MRKT'),
            'dmRemark'     => (string)($r['REMARK_DM'] ?? ''),
            'mktFwdDate'   => (string)($r['MKT_FWD_DATE'] ?? ''),
            // Marketing
            'sstk'         => $t('SSTK'),
            'creditNote'   => $t('CREDIT_NOTE'),
            'cnDate'       => (string)($r['CN_DATE'] ?? ''),
            'soNo'         => $t('SALES_ORDER_NO'),
            'invoiceNo'    => $t('INVOICE_NO'),
            'invoiceDate'  => (string)($r['INV_DATE'] ?? ''),
            'msgToHcs'     => (string)($r['MSG_TO_HCS'] ?? ''),
            'mktDate'      => (string)($r['MKT_DATE'] ?? ''),
            // closing
            'newMfgDate'   => (string)($r['NEW_MFG_DATE'] ?? ''),
            'replDate'     => (string)($r['REPL_DATE'] ?? ''),
            'newBatchNo'   => $t('NEW_PRODUCT_BATCH_NO'),
            'replBy'       => $t('REPLACEMENT_GIVEN_BY'),
            'closeRemarks' => (string)($r['CLOSE_REMARKS'] ?? ''),
        ],
        // The chosen codes as options, so the searched selects show them.
        'chosen' => array_filter([
            'product' => $opt($t('PRODUCT_CODE'), $t('PRODUCT_NAME')),
            'manager' => $opt($t('PDO_CONCERN_MANAGER'), $t('MGR_NAME')),
            'hcsEmp'  => $opt($t('PDO_FWD_TO_HCS'), $t('HCS_NAME')),
            'qcEmp'   => $opt($t('PDO_FWD_TO_QC'), $t('QC_NAME')),
            'mktEmp'  => $opt($t('PDO_FWD_TO_MRKT'), $t('MKT_NAME')),
            'sstk'    => $opt($t('SSTK'), $t('SSTK_NAME')),
            'replBy'  => $opt($t('REPLACEMENT_GIVEN_BY'), $t('REPL_NAME')),
        ]),
        'can'      => $can,
        'docKinds' => eppPdoDocKinds($can),
        'docs'     => eppPdoDocs($t('REF_NO')),
    ];
}

/** Rows of a list: [{code, ref, regDate, consumer, product, statusText, status, holderName, changedOn, changedBy, changedKey}]. */
function eppPdoListRows(string $where, array $binds): array
{
    $rows = multiRec(
        "SELECT * FROM (
           SELECT P.REF_NO, TO_CHAR(P.PDO_REGISTER_DATE, 'YYYY-MM-DD') AS REG_DATE, P.CONSUMER_NAME, P.PRODUCT_CODE,
                  (SELECT NVL(I.SH_DESCR, I.DESCR) FROM BCS_ITEM I WHERE I.ITEM_CODE = P.PRODUCT_CODE) AS PRODUCT_NAME,
                  NVL(P.PDO_STATUS, 1) AS STATUS, P.PDO_FWD_TO_HCS, D.CREATED_BY, D.PDO_FWD_TO_QC, D.PDO_FWD_TO_MRKT,
                  TO_CHAR(P.CHG_ON, 'DD-Mon-YYYY HH:MI AM') AS CHG_TXT, TO_CHAR(P.CHG_ON, 'YYYYMMDDHH24MISS') AS CHG_KEY,
                  (SELECT " . EPP_PDO_EMP_NAME . " FROM BCS_EMPLOYEE E WHERE E.EMP_CODE = P.CHG_BY) AS CHG_NAME
             FROM BCS_PDO P LEFT JOIN BCS_PDO_DETAILS D ON D.REF_NO = P.REF_NO
            WHERE {$where}
            ORDER BY P.CHG_ON DESC, P.ID DESC
         ) WHERE ROWNUM <= 2000",
        $binds
    ) ?: [];
    $codes = [];
    foreach ($rows as $r) {
        $h = eppPdoHolder($r);
        if ($h !== '') {
            $codes[$h] = true;
        }
    }
    $names = [];
    if ($codes) {
        $b = [];
        $in = [];
        foreach (array_keys($codes) as $i => $c) {
            $in[] = ":p_e{$i}";
            $b[":p_e{$i}"] = $c;
        }
        foreach (multiRec("SELECT E.EMP_CODE, " . EPP_PDO_EMP_NAME . " AS NM FROM BCS_EMPLOYEE E WHERE E.EMP_CODE IN (" . implode(', ', $in) . ")", $b) ?: [] as $e) {
            $names[eppPdoT($e['EMP_CODE'])] = eppPdoT($e['NM']);
        }
    }
    return array_map(function ($r) use ($names) {
        $st = (int)$r['STATUS'];
        $h = eppPdoHolder($r);
        $product = eppPdoT($r['PRODUCT_CODE']);
        return [
            'code'       => eppPdoT($r['REF_NO']),
            'ref'        => eppPdoT($r['REF_NO']),
            'regDate'    => (string)($r['REG_DATE'] ?? ''),
            'consumer'   => eppPdoT($r['CONSUMER_NAME']),
            'product'    => $product === '' ? '' : $product . (eppPdoT($r['PRODUCT_NAME']) === '' ? '' : ' - ' . eppPdoT($r['PRODUCT_NAME'])),
            'status'     => $st,
            'statusText' => EPP_PDO_STATUS[$st] ?? (string)$st,
            'holderName' => $h === '' ? '' : (($names[$h] ?? '') !== '' ? "{$names[$h]} ({$h})" : $h),
            'changedOn'  => (string)($r['CHG_TXT'] ?? ''),
            'changedBy'  => eppPdoT($r['CHG_NAME'] ?? ''),
            'changedKey' => (string)($r['CHG_KEY'] ?? ''),
        ];
    }, $rows);
}

/** The complaints registered in the chosen EPP year. */
function eppPdoYearRows(): array
{
    [, $fr, $to] = eppAdiYear();
    if ($fr === '' || $to === '') {
        return [];
    }
    return eppPdoListRows(
        "P.PDO_REGISTER_DATE BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')",
        [':p_fr' => $fr, ':p_to' => $to]
    );
}

/** The open complaints this user holds (any year). */
function eppPdoPendingRows(string $empCode): array
{
    $me = mb_strtoupper(trim($empCode));
    return eppPdoListRows(
        "((NVL(P.PDO_STATUS, 1) = 1 AND D.CREATED_BY = :p_e1)
           OR (P.PDO_STATUS IN (2, 6, 10) AND P.PDO_FWD_TO_HCS = :p_e2)
           OR (P.PDO_STATUS = 4 AND D.PDO_FWD_TO_QC = :p_e3)
           OR (P.PDO_STATUS = 8 AND D.PDO_FWD_TO_MRKT = :p_e4))",
        [':p_e1' => $me, ':p_e2' => $me, ':p_e3' => $me, ':p_e4' => $me]
    );
}

/** The picker: the year's complaints [{value, label}], with $keep. */
function eppPdoPicker(array $yearRows): array
{
    return array_map(fn($r) => [
        'value' => $r['ref'],
        'label' => $r['ref'] . ' - ' . $r['consumer'] . ' - ' . $r['statusText'],
    ], $yearRows);
}

/** Closes the complaint's open PDO tasks (any of the three). */
function eppPdoCloseTasks(string $ref, string $empCode): void
{
    foreach (EPP_PDO_TASKS as $g) {
        $m = eppTaskMaster($g);
        if (!$m) {
            continue;
        }
        foreach (multiRec(
            "SELECT TO_CHAR(ID) AS ID, SITE_CODE FROM BCS_USER_TASKS WHERE TASK_ID = :p_tid AND TRAN_CODE = :p_code AND STATUS = 'O'",
            [':p_tid' => $m['ID'], ':p_code' => $ref]
        ) ?: [] as $t) {
            $b = [':p_by' => mb_substr(mb_strtoupper($empCode), 0, 20), ':p_id' => (string)$t['ID']];
            if (eppTaskExec("UPDATE BCS_USER_TASKS SET STATUS = 'C', AUTH_BY = :p_by, AUTH_ON = SYSDATE WHERE ID = TO_NUMBER(:p_id) AND STATUS = 'O'", $b)) {
                eppTaskLog((string)$t['ID'], (string)$m['ID'], $ref, eppPdoT($t['SITE_CODE']), 'C', null, $empCode);
            }
        }
    }
}

/** Raises the next holder's task; stops when the task type isn't set up. */
function eppPdoRaise(string $who, string $ref, string $desc, string $for, string $empCode): void
{
    $group = EPP_PDO_TASKS[$who];
    if (eppTaskRaise($group, $ref, $desc, $empCode, $for, null, true) === null) {
        throw new RuntimeException("The task type '{$group}' isn't set up in BCS_TASK_MASTER.");
    }
}

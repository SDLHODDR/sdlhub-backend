<?php
/*
 * EPP > Purchase > Transaction > Purchase Receipt (GRN) (old po_receipt.php; saved by po_receipt_sv.php
 * saveData / saveDataDet / sendAuth / auth / uploadDocument).
 *
 *   BCS_PO_RECEIPT          the receipt: TRAN_ID (utility_proc.get_tranId(site, year, 'MR' for the item series in
 *                           the site parameter SMPL_SER, else 'GR')), TRAN_SER 'P-RCP', TRAN_DATE / EFF_DATE,
 *                           PURC_ORDER (an authorized open order of the site), SUPP_CODE, ITEM_SER, TRAN_TYPE (the
 *                           order's), DC_NO / DC_DATE (invoice), LR_NO / LR_DATE, LORRY_NO, EWAYB_NO / EWAYB_DATE,
 *                           CURR_CODE, EXCH_RATE, ANAL_CODE, REMARKS, AMOUNT / TAX / NET_AMT, STATUS N new /
 *                           T pending / C authorized, CONFIRMED, CONF_DATE, EMP_CODE_APRV, VOUCH_CREATED.
 *   BCS_PO_RECEIPT_DETAILS  the lots received per order line (LINE_NO_ORD): QUANTITY, BATCH_NO, MFG_DATE,
 *                           EXPIRY_DATE, NO_ART, ADDITIONAL_COST (freight), REMARKS (manufacturer name), the order
 *                           line's RATE / TAX_* / UNIT; TAX_AMT by utility_proc.get_tax('P-RCP').
 *   BCS_TRAN_DOC            the invoice copy (REF_ID null) and, once authorized, more documents (REF_ID = the
 *                           receipt's ID).
 *
 * Flow, as the old page: save the header (an invoice no. that is a despatch of the sister site fills the lots from
 * it); enter the lots of each order line; Send For Authorization (task "po_receipt"). Authorizing posts the GRN to
 * the GL (getInv_Param_Val / gentran), adds the quantity to the order lines' DLV_QTY and, for a stock item series,
 * puts the stock in: at the approved location (QC not needed, or a lot despatched by this site), or through a QC
 * order ("qc_order" task) at the inspection location, or a "stock_bin_allocation" task when the series needs bins.
 * An order fully received is closed (when no QC is needed). Item series AS raises the "add_asset" task.
 *
 * Not carried over from the old page:
 * - a receipt can only be changed while New; the order can't change once it has lots;
 * - the receipt date must be in the chosen year and not before the order date;
 * - lots: shelf-life items need the mfg / expiry dates (the old check never ran), the expiry can't be before the
 *   mfg date, and the item's total can't go over what is left to receive (+ tolerance), checked on the server too;
 * - rejecting keeps the lots' tax rows (the old page deleted them, leaving the lots' tax without its rows);
 * - authorizing needs the order to be still open;
 * - documents are stored under a random name (uploads/epp/po_receipt), not <GRN no>.<ext>.
 */

require_once __DIR__ . "/poCommon.php";
require_once __DIR__ . "/../../config/path.php"; // documentRootPath()

const EPP_PRC_PROC = 'po_receipt.php';
const EPP_PRC_TASK = 'po_receipt';
const EPP_PRC_SER = 'P-RCP';
const EPP_PRC_STATUS = [
    'N' => 'New',
    'T' => 'Pending Authorization',
    'C' => 'Authorized',
];
const EPP_PRC_DOC_DIR = "uploads/epp/po_receipt";
const EPP_PRC_DOC_LEGACY_DIR = "assets/tran_doc/tran_doc"; // old EPP uploads (on the old EPP server)
const EPP_PRC_DOC_MAX_BYTES = 2 * 1024 * 1024;             // PHP upload_max_filesize on this server is 2M
const EPP_PRC_DOC_TYPES = [                                // extension => accepted content types
    'pdf'  => ['application/pdf'],
    'jpg'  => ['image/jpeg'],
    'jpeg' => ['image/jpeg'],
    'png'  => ['image/png'],
    'doc'  => ['application/msword', 'application/vnd.ms-office', 'application/octet-stream'],
    'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip', 'application/octet-stream'],
    'xls'  => ['application/vnd.ms-excel', 'application/vnd.ms-office', 'application/octet-stream'],
    'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip', 'application/octet-stream'],
];
const EPP_PRC_INVOICE_TYPES = ['pdf', 'jpg', 'jpeg', 'png'];

function eppPrcAccess(string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, EPP_PRC_PROC, 'Purchase Receipt', EPP_PRC_TASK, $needEdit);
}

/* ---------------------------------------------------------------- pickers */

/** Authorized, open orders of the site: [{value, label}]. $keep: an order to list anyway (the receipt's own). */
function eppPrcOrders(string $site, string $keep = ''): array
{
    return eppPoOptions(
        "SELECT P.PURC_ORDER AS V, P.PURC_ORDER || ' - ' || P.SUPP_CODE || ' - ' || S.SUPP_NAME AS D
           FROM BCS_PURCHASE_ORDER P JOIN BCS_SUPPLIER S ON S.SUPP_CODE = P.SUPP_CODE
          WHERE P.SITE_CODE_ORD = :p_site AND ((P.STATUS = 'O' AND P.CONFIRMED = 'Y') OR P.PURC_ORDER = :p_keep)
          ORDER BY 1 DESC",
        [':p_site' => $site, ':p_keep' => $keep === '' ? null : $keep]
    );
}

/** The site's receipts of the year for the picker, latest first: [{value, label}]. */
function eppPrcList(string $site): array
{
    [, $fr, $to] = eppPoYear();
    if ($fr === '' || $to === '') {
        return [];
    }
    return eppPoOptions(
        "SELECT R.TRAN_ID AS V, R.TRAN_ID || ' - ' || S.SUPP_NAME || ' (' || R.PURC_ORDER || ')' AS D
           FROM BCS_PO_RECEIPT R LEFT JOIN BCS_SUPPLIER S ON S.SUPP_CODE = R.SUPP_CODE
          WHERE R.SITE_CODE = :p_site AND R.TRAN_SER = 'P-RCP'
            AND R.TRAN_DATE BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')
          ORDER BY R.TRAN_ID DESC",
        [':p_site' => $site, ':p_fr' => $fr, ':p_to' => $to]
    );
}

/** The site's receipts of one month (the old list): [{tranId, date, poNo, supplier, dcNo, amount, taxAmt, total, status, statusText}]. */
function eppPrcMonth(string $site, string $month): array
{
    return array_map(fn($r) => [
        'tranId'     => trim((string)$r['TRAN_ID']),
        'date'       => (string)$r['DT'],
        'poNo'       => trim((string)$r['PURC_ORDER']),
        'supplier'   => trim((string)$r['SUPP_NAME']),
        'dcNo'       => trim((string)$r['DC_NO']),
        'amount'     => eppPoNumText($r['AMOUNT']),
        'taxAmt'     => eppPoNumText($r['TAX']),
        'total'      => eppPoNumText($r['NET_AMT']),
        'status'     => trim((string)$r['STATUS']),
        'statusText' => EPP_PRC_STATUS[trim((string)$r['STATUS'])] ?? trim((string)$r['STATUS']),
    ], multiRec(
        "SELECT R.TRAN_ID, TO_CHAR(R.TRAN_DATE, 'YYYY-MM-DD') AS DT, R.PURC_ORDER, S.SUPP_NAME, R.DC_NO,
                TO_CHAR(NVL(R.AMOUNT, 0)) AS AMOUNT, TO_CHAR(NVL(R.TAX, 0)) AS TAX, TO_CHAR(NVL(R.NET_AMT, 0)) AS NET_AMT, R.STATUS
           FROM BCS_PO_RECEIPT R LEFT JOIN BCS_SUPPLIER S ON S.SUPP_CODE = R.SUPP_CODE
          WHERE R.SITE_CODE = :p_site AND R.TRAN_SER = 'P-RCP' AND TO_CHAR(R.TRAN_DATE, 'YYYY-MM') = :p_mon
          ORDER BY R.TRAN_DATE DESC, R.TRAN_ID DESC",
        [':p_site' => $site, ':p_mon' => $month]
    ) ?: []);
}

function eppPrcAnalCodes(): array
{
    return eppPoOptions("SELECT ANAL_CODE AS V, ANAL_CODE || ' - ' || DESCR AS D FROM BCS_ANALYSIS WHERE STATUS = 'A' ORDER BY 2");
}

/** Item series whose receipts need the analysis code (BCS_SYS_PARAMS PORCP_ITEM_SER). */
function eppPrcAnalSeries(): array
{
    $v = (string)(multiRec("SELECT VALUE FROM BCS_SYS_PARAMS WHERE KEY = 'PORCP_ITEM_SER'")[0]['VALUE'] ?? '');
    return array_values(array_filter(array_map('trim', explode(',', $v))));
}

/** The company's currency and its exchange rate (the default for a new receipt). */
function eppPrcCurrency(string $site): array
{
    $curr = trim((string)(multiRec(
        "SELECT F.CURR_CODE FROM BCS_SITE X JOIN BCS_FINENT F ON F.FIN_ENTITY = X.FIN_ENTITY WHERE X.SITE_CODE = :p_s",
        [':p_s' => $site]
    )[0]['CURR_CODE'] ?? ''));
    return ['currency' => $curr, 'exchRate' => eppPoExchRate($curr) ?: '1'];
}

/** An order for a receipt: {poNo, ordDate, suppCode, suppName, itemSer, ordType, site, status, confirmed}. */
function eppPrcOrder(string $poNo): ?array
{
    $r = multiRec(
        "SELECT P.PURC_ORDER, TO_CHAR(P.ORD_DATE, 'YYYY-MM-DD') AS ORD_ISO, P.SUPP_CODE, S.SUPP_NAME, P.ITEM_SER, P.PORD_TYPE,
                P.SITE_CODE_ORD, P.STATUS, P.CONFIRMED
           FROM BCS_PURCHASE_ORDER P LEFT JOIN BCS_SUPPLIER S ON S.SUPP_CODE = P.SUPP_CODE
          WHERE P.PURC_ORDER = :p_po",
        [':p_po' => $poNo]
    )[0] ?? null;
    if (!$r) {
        return null;
    }
    return [
        'poNo' => trim((string)$r['PURC_ORDER']), 'ordDate' => (string)$r['ORD_ISO'], 'suppCode' => trim((string)$r['SUPP_CODE']),
        'suppName' => trim((string)$r['SUPP_NAME']), 'itemSer' => trim((string)$r['ITEM_SER']), 'ordType' => trim((string)$r['PORD_TYPE']),
        'site' => trim((string)$r['SITE_CODE_ORD']), 'status' => trim((string)$r['STATUS']), 'confirmed' => trim((string)$r['CONFIRMED']),
    ];
}

/* ---------------------------------------------------------------- the receipt */

/** The raw receipt row (with its order's status / date), or null. */
function eppPrcRow(string $tranId): ?array
{
    return multiRec(
        "SELECT R.ID, R.TRAN_ID, TO_CHAR(R.TRAN_DATE, 'YYYY-MM-DD') AS TRAN_ISO, R.PURC_ORDER, R.SUPP_CODE, S.SUPP_NAME, R.SITE_CODE,
                R.DC_NO, TO_CHAR(R.DC_DATE, 'YYYY-MM-DD') AS DC_ISO, R.LR_NO, TO_CHAR(R.LR_DATE, 'YYYY-MM-DD') AS LR_ISO, R.LORRY_NO,
                R.EWAYB_NO, TO_CHAR(R.EWAYB_DATE, 'YYYY-MM-DD') AS EWAYB_ISO, R.CURR_CODE, TO_CHAR(R.EXCH_RATE) AS EXCH_RATE,
                R.ANAL_CODE, R.REMARKS, R.STATUS, R.CONFIRMED, R.ITEM_SER, R.TRAN_TYPE, R.VOUCH_CREATED,
                TO_CHAR(NVL(R.AMOUNT, 0)) AS AMOUNT, TO_CHAR(NVL(R.TAX, 0)) AS TAX, TO_CHAR(NVL(R.NET_AMT, 0)) AS NET_AMT,
                P.STATUS AS PO_STATUS, TO_CHAR(P.ORD_DATE, 'YYYY-MM-DD') AS ORD_ISO
           FROM BCS_PO_RECEIPT R
           LEFT JOIN BCS_PURCHASE_ORDER P ON P.PURC_ORDER = R.PURC_ORDER
           LEFT JOIN BCS_SUPPLIER S ON S.SUPP_CODE = R.SUPP_CODE
          WHERE R.TRAN_ID = :p_id AND R.TRAN_SER = 'P-RCP'",
        [':p_id' => $tranId]
    )[0] ?? null;
}

/** The receipt, New and of this site (else stops). */
function eppPrcEditable(string $tranId, string $site): array
{
    $r = $tranId === '' ? null : eppPrcRow($tranId);
    if (!$r || trim((string)$r['SITE_CODE']) !== $site) {
        apiResponse(false, "Receipt {$tranId} wasn't found for the chosen company.", null, 404);
    }
    if ($r['STATUS'] !== 'N') {
        $what = EPP_PRC_STATUS[$r['STATUS']] ?? $r['STATUS'];
        apiResponse(false, "This receipt is {$what}; it can't be changed.", null, 409);
    }
    return $r;
}

/** Locks the receipt row for this transaction. */
function eppPrcLock(string $tranId): void
{
    $b = [':p_id' => $tranId];
    eppTaskExec("UPDATE BCS_PO_RECEIPT SET TRAN_ID = TRAN_ID WHERE TRAN_ID = :p_id", $b);
}

/** Puts the receipt's totals in step with its lots (old update_amt). */
function eppPrcUpdateTotals(string $tranId): void
{
    $b = [':p_id' => $tranId];
    eppTaskExec(
        "UPDATE BCS_PO_RECEIPT R
            SET (AMOUNT, TAX, NET_AMT) = (SELECT NVL(SUM(D.QUANTITY * D.RATE), 0), NVL(SUM(D.TAX_AMT), 0), NVL(SUM(D.NET_AMT), 0)
                                            FROM BCS_PO_RECEIPT_DETAILS D WHERE D.TRAN_ID = R.TRAN_ID)
          WHERE R.TRAN_ID = :p_id",
        $b
    );
}

/**
 * The order's lines with what is received and the receipt's lots:
 * [{lineId, itemCode, descr, unit, orderQty, rate, received, returned, balance, tolPerc, tolQty, maxQty, shelfLife, lots: [...]}].
 * received: on other receipts (all receipts once this one is authorized). maxQty: what this receipt can take
 * (order + tolerance - received + returned).
 */
function eppPrcItems(array $r, string $site): array
{
    $tranId = trim((string)$r['TRAN_ID']);
    $poNo = trim((string)$r['PURC_ORDER']);
    $lines = multiRec(
        "SELECT D.ID, D.ITEM_CODE, B.DESCR, D.UNIT, TO_CHAR(D.QUANTITY) AS QTY, TO_CHAR(D.RATE) AS RATE,
                NVL(B.TRACK_SHELF_LIFE, 'N') AS TSL,
                TO_CHAR(NVL((SELECT MAX(I.QTY_VAR_PERC) FROM BCS_SITE_ITEMS I WHERE I.ITEM_CODE = D.ITEM_CODE AND I.SITE_CODE = :p_site), 0)) AS PERC,
                TO_CHAR((SELECT NVL(SUM(X.QUANTITY), 0) FROM BCS_PO_RECEIPT_DETAILS X JOIN BCS_PO_RECEIPT Y ON Y.TRAN_ID = X.TRAN_ID
                          WHERE Y.PURC_ORDER = :p_po AND X.ITEM_CODE = D.ITEM_CODE AND Y.TRAN_ID_REF IS NULL
                            AND (:p_all = 'Y' OR Y.TRAN_ID <> :p_id))) AS RECV,
                TO_CHAR((SELECT NVL(SUM(X.QUANTITY), 0) FROM BCS_PO_RECEIPT_DETAILS X JOIN BCS_PO_RECEIPT Y ON Y.TRAN_ID = X.TRAN_ID
                          WHERE X.PURC_ORDER = :p_po AND X.ITEM_CODE = D.ITEM_CODE AND Y.TRAN_SER = 'P-RET' AND Y.TRAN_ID_REF IS NOT NULL)) AS RET
           FROM BCS_PO_DETAILS D JOIN BCS_ITEM B ON B.ITEM_CODE = D.ITEM_CODE
          WHERE D.PURC_ORDER = :p_po
          ORDER BY D.ID",
        [':p_po' => $poNo, ':p_site' => $site, ':p_id' => $tranId, ':p_all' => $r['CONFIRMED'] === 'Y' ? 'Y' : 'N']
    ) ?: [];
    $lots = multiRec(
        "SELECT ID, LINE_NO_ORD, ITEM_CODE, TO_CHAR(QUANTITY) AS QTY, BATCH_NO, LOT_NO, TO_CHAR(MFG_DATE, 'YYYY-MM-DD') AS MFG,
                TO_CHAR(EXPIRY_DATE, 'YYYY-MM-DD') AS EXP, TO_CHAR(NO_ART) AS NO_ART, TO_CHAR(ADDITIONAL_COST) AS FREIGHT, REMARKS,
                TO_CHAR(NVL(TAX_AMT, 0)) AS TAX_AMT, TO_CHAR(NVL(NET_AMT, 0)) AS NET_AMT, TO_CHAR(QUANTITY * RATE) AS AMOUNT, STATUS
           FROM BCS_PO_RECEIPT_DETAILS WHERE TRAN_ID = :p_id ORDER BY ID",
        [':p_id' => $tranId]
    ) ?: [];

    $out = [];
    foreach ($lines as $l) {
        $lineId = (string)$l['ID'];
        $item = trim((string)$l['ITEM_CODE']);
        $mine = array_values(array_filter($lots, fn($x) => trim((string)$x['ITEM_CODE']) === $item
            && ((string)$x['LINE_NO_ORD'] === '' || (string)$x['LINE_NO_ORD'] === $lineId)));
        $qty = (float)$l['QTY'];
        $recv = (float)$l['RECV'];
        $ret = (float)$l['RET'];
        $tol = round($qty * (float)$l['PERC'] / 100, 3);
        $out[] = [
            'lineId'    => $lineId,
            'itemCode'  => $item,
            'descr'     => trim((string)$l['DESCR']),
            'unit'      => trim((string)$l['UNIT']),
            'orderQty'  => eppPoNumText($l['QTY']),
            'rate'      => eppPoNumText($l['RATE']),
            'received'  => eppPoNumText($l['RECV']),
            'returned'  => eppPoNumText($l['RET']),
            'balance'   => (string)max(0, round($qty - ($recv - $ret), 3)),
            'tolPerc'   => eppPoNumText($l['PERC']),
            'tolQty'    => (string)$tol,
            'maxQty'    => (string)round($qty + $tol - ($recv - $ret), 3),
            'shelfLife' => $l['TSL'] === 'Y',
            'lots'      => array_map(fn($x) => [
                'id'       => (string)$x['ID'],
                'quantity' => eppPoNumText($x['QTY']),
                'batchNo'  => trim((string)$x['BATCH_NO']),
                'lotNo'    => trim((string)$x['LOT_NO']),
                'mfgDate'  => (string)$x['MFG'],
                'expDate'  => (string)$x['EXP'],
                'noArt'    => eppPoNumText($x['NO_ART']),
                'freight'  => eppPoNumText($x['FREIGHT']),
                'remarks'  => trim((string)$x['REMARKS']),
                'amount'   => (string)round((float)$x['AMOUNT'], 2),
                'taxAmt'   => eppPoNumText($x['TAX_AMT']),
                'total'    => eppPoNumText($x['NET_AMT']),
                'status'   => trim((string)$x['STATUS']),
            ], $mine),
        ];
    }
    return $out;
}

/** The receipt's documents: { invoice: {id, name, available}|null, others: [...] }. */
function eppPrcDocs(string $tranId): array
{
    $docs = ['invoice' => null, 'others' => []];
    foreach (multiRec(
        "SELECT ID, DOC_NAME, DOC_PATH, REF_ID FROM BCS_TRAN_DOC WHERE TRAN_ID = :p_id AND TRAN_SER = 'P-RCP' ORDER BY ID",
        [':p_id' => $tranId]
    ) ?: [] as $d) {
        $path = trim((string)$d['DOC_PATH']);
        $full = eppPrcDocPath($path);
        $doc = [
            'id'        => (string)$d['ID'],
            'name'      => trim((string)$d['DOC_NAME']) . ($path !== '' ? '.' . pathinfo($path, PATHINFO_EXTENSION) : ''),
            'available' => $full !== '' && is_file($full),
        ];
        if ((string)$d['REF_ID'] === '') {
            $docs['invoice'] = $doc;
        } else {
            $docs['others'][] = $doc;
        }
    }
    return $docs;
}

/** { receipt, items, docs } or null. */
function eppPrcLoad(string $tranId, string $site): ?array
{
    $r = eppPrcRow($tranId);
    if (!$r) {
        return null;
    }
    $items = eppPrcItems($r, $site);
    if ($r['STATUS'] !== 'N') {
        // Once sent, only the lines that were received.
        $items = array_values(array_filter($items, fn($i) => count($i['lots']) > 0));
    }
    $ser = trim((string)$r['ITEM_SER']);
    return [
        'receipt' => [
            'tranId'     => trim((string)$r['TRAN_ID']),
            'tranDate'   => (string)$r['TRAN_ISO'],
            'poNo'       => trim((string)$r['PURC_ORDER']),
            'ordDate'    => (string)$r['ORD_ISO'],
            'suppCode'   => trim((string)$r['SUPP_CODE']),
            'suppName'   => trim((string)$r['SUPP_NAME']),
            'site'       => trim((string)$r['SITE_CODE']),
            'itemSer'    => $ser,
            'lorryNo'    => trim((string)$r['LORRY_NO']),
            'dcNo'       => trim((string)$r['DC_NO']),
            'dcDate'     => (string)$r['DC_ISO'],
            'lrNo'       => trim((string)$r['LR_NO']),
            'lrDate'     => (string)$r['LR_ISO'],
            'ewaybNo'    => trim((string)$r['EWAYB_NO']),
            'ewaybDate'  => (string)$r['EWAYB_ISO'],
            'currency'   => trim((string)$r['CURR_CODE']),
            'exchRate'   => eppPoNumText($r['EXCH_RATE']),
            'analCode'   => trim((string)$r['ANAL_CODE']),
            'remarks'    => trim((string)$r['REMARKS']),
            'status'     => $r['STATUS'],
            'statusText' => EPP_PRC_STATUS[$r['STATUS']] ?? $r['STATUS'],
            'confirmed'  => $r['CONFIRMED'] === 'Y',
            'poOpen'     => $r['PO_STATUS'] === 'O',
            'analNeeded' => $ser !== '' && in_array($ser, eppPrcAnalSeries(), true),
            'amount'     => eppPoNumText($r['AMOUNT']),
            'taxAmt'     => eppPoNumText($r['TAX']),
            'total'      => eppPoNumText($r['NET_AMT']),
        ],
        'items' => $items,
        'docs'  => eppPrcDocs(trim((string)$r['TRAN_ID'])),
    ];
}

/* ---------------------------------------------------------------- tax and lots */

/** utility_proc.get_tax for a lot ('P-RCP'): its tax, or null when the procedure failed. */
function eppPrcTax(string $tranId, string $dateIso, string $item, string $chap, string $class, string $env, string $qty, string $rate, string $clgRate, string $detId, string $empCode): ?string
{
    $num = fn($b) => eppItemNumSql($b);
    $res = eppPurPlsql(
        "DECLARE vtax NUMBER; vamt NUMBER; vedit VARCHAR2(10); vret NUMBER;
         BEGIN
           utility_proc.get_tax(:p_id, TO_DATE(:p_date, 'YYYY-MM-DD'), :p_item, 'P-RCP', :p_chap, :p_class, :p_env,
                                {$num(':p_qty')}, {$num(':p_rate')}, {$num(':p_clg')}, :p_user, :p_det,
                                vtax, vamt, vedit, vret);
           :o_ret := TO_CHAR(vret);
           :o_tax := TO_CHAR(NVL(vtax, 0), 'TM9', 'NLS_NUMERIC_CHARACTERS=''.,''');
         END;",
        [
            ':p_id' => $tranId, ':p_date' => $dateIso, ':p_item' => $item,
            ':p_chap' => $chap === '' ? null : $chap, ':p_class' => $class === '' ? null : $class, ':p_env' => $env === '' ? null : $env,
            ':p_qty' => $qty, ':p_rate' => $rate, ':p_clg' => $clgRate === '' ? $rate : $clgRate,
            ':p_user' => mb_substr(mb_strtoupper($empCode), 0, 10), ':p_det' => $detId,
        ],
        [':o_ret', ':o_tax']
    );
    if ((string)$res[':o_ret'] === '-1') {
        return null;
    }
    return eppPoNumText($res[':o_tax']) ?: '0';
}

/**
 * Adds one lot (and its tax). $lot: {lineId, item, qty, rate, clgRate, unit, chap, class, env, batch, lot, mfg, exp,
 * noArt, freight, remarks}; $taxChapClass: pass the order line's chapter / class to the tax (the despatch fill does,
 * the lots entered by hand don't, as the old page). Returns false when the tax couldn't be worked out.
 */
function eppPrcInsertLot(array $r, array $lot, bool $taxChapClass, string $empCode): bool
{
    $num = fn($b) => eppItemNumSql($b);
    $tranId = trim((string)$r['TRAN_ID']);
    $amount = (string)round((float)$lot['qty'] * (float)$lot['rate'], 2);
    $b = [
        ':p_id' => $tranId, ':p_item' => $lot['item'], ':p_po' => trim((string)$r['PURC_ORDER']), ':p_qty' => $lot['qty'],
        ':p_rate' => $lot['rate'], ':p_clg' => $lot['clgRate'] === '' ? null : $lot['clgRate'], ':p_amt' => $amount,
        ':p_lot' => $lot['lot'] === '' ? null : $lot['lot'], ':p_batch' => $lot['batch'],
        ':p_mfg' => $lot['mfg'] === '' ? null : $lot['mfg'], ':p_exp' => $lot['exp'] === '' ? null : $lot['exp'],
        ':p_class' => $lot['class'] === '' ? null : $lot['class'], ':p_chap' => $lot['chap'] === '' ? null : $lot['chap'],
        ':p_env' => $lot['env'] === '' ? null : $lot['env'], ':p_unit' => $lot['unit'] === '' ? null : $lot['unit'],
        ':p_art' => $lot['noArt'] === '' ? null : $lot['noArt'], ':p_frt' => $lot['freight'] === '' ? '0' : $lot['freight'],
        ':p_rem' => $lot['remarks'] === '' ? null : $lot['remarks'], ':p_line' => $lot['lineId'] === '' ? null : $lot['lineId'],
        ':o_id' => '',
    ];
    eppTaskExec(
        "INSERT INTO BCS_PO_RECEIPT_DETAILS (TRAN_ID, ITEM_CODE, PURC_ORDER, QUANTITY, RATE, RATE_CLG, AMOUNT, TAX_AMT, NET_AMT,
                                             LOT_NO, BATCH_NO, MFG_DATE, EXPIRY_DATE, TAX_CLASS, TAX_CHAP, TAX_ENV, UNIT, NO_ART,
                                             ADDITIONAL_COST, REMARKS, LINE_NO_ORD, STATUS)
         VALUES (:p_id, :p_item, :p_po, {$num(':p_qty')}, {$num(':p_rate')}, {$num(':p_clg')}, {$num(':p_amt')}, 0, {$num(':p_amt')},
                 :p_lot, :p_batch, TO_DATE(:p_mfg, 'YYYY-MM-DD'), TO_DATE(:p_exp, 'YYYY-MM-DD'), :p_class, :p_chap, :p_env, :p_unit,
                 {$num(':p_art')}, {$num(':p_frt')}, :p_rem, TO_NUMBER(:p_line), 'N')
         RETURNING TO_CHAR(ID) INTO :o_id",
        $b,
        [':o_id']
    );
    $detId = (string)$b[':o_id'];
    $tax = eppPrcTax(
        $tranId, (string)$r['TRAN_ISO'], $lot['item'], $taxChapClass ? $lot['chap'] : '', $taxChapClass ? $lot['class'] : '',
        $lot['env'], $lot['qty'], $lot['rate'], $lot['clgRate'], $detId, $empCode
    );
    if ($tax === null) {
        return false;
    }
    $ub = [':p_tax' => $tax, ':p_net' => (string)round((float)$amount + (float)$tax, 2), ':p_det' => $detId];
    eppTaskExec("UPDATE BCS_PO_RECEIPT_DETAILS SET TAX_AMT = {$num(':p_tax')}, NET_AMT = {$num(':p_net')} WHERE ID = TO_NUMBER(:p_det)", $ub);
    return true;
}

/** Removes the receipt's lots and their tax rows. */
function eppPrcClearLots(string $tranId): void
{
    $b = [':p_id' => $tranId];
    eppTaskExec("DELETE FROM BCS_PO_RECEIPT_DETAILS WHERE TRAN_ID = :p_id", $b);
    $b = [':p_id' => $tranId];
    eppTaskExec("DELETE FROM BCS_TAX_TRAN WHERE TRAN_ID = :p_id", $b);
}

/**
 * Invoice no. that is a despatch (sister site's SO to this PO): the lots come from it (old insertDataByDc).
 * Returns null when it isn't a despatch, else false when a lot's tax failed, true when filled.
 */
function eppPrcFillFromDespatch(string $tranId, string $dcNo, string $empCode): ?bool
{
    if ($dcNo === '') {
        return null;
    }
    $desp = multiRec(
        "SELECT ITEM_CODE, LOT_NO, TO_CHAR(QUANTITY) AS QTY, TO_CHAR(MFG_DATE, 'YYYY-MM-DD') AS MFG, TO_CHAR(EXP_DATE, 'YYYY-MM-DD') AS EXP,
                TO_CHAR(NO_ART) AS NO_ART, TO_CHAR(RATE_STDUOM) AS RATE_STD, TO_CHAR(RATE_CLG) AS RATE_CLG
           FROM BCS_DESPATCH_DETAILS WHERE DESP_ID = :p_dc",
        [':p_dc' => $dcNo]
    ) ?: [];
    if (!$desp) {
        return null;
    }
    $r = eppPrcRow($tranId);
    $cat = trim((string)(multiRec(
        "SELECT S.ORDER_CAT FROM BCS_SO_DESPATCH D JOIN BCS_SALES_ORDER S ON S.SALE_ORDER = D.SORD_NO WHERE D.DESP_ID = :p_dc",
        [':p_dc' => $dcNo]
    )[0]['ORDER_CAT'] ?? ''));
    eppPrcClearLots($tranId);
    foreach ($desp as $d) {
        $item = trim((string)$d['ITEM_CODE']);
        $pod = multiRec(
            "SELECT ID, TO_CHAR(RATE) AS RATE, TO_CHAR(RATE_CLG) AS RATE_CLG, TAX_CLASS, TAX_CHAP, TAX_ENV, UNIT
               FROM BCS_PO_DETAILS WHERE PURC_ORDER = :p_po AND ITEM_CODE = :p_item ORDER BY ID",
            [':p_po' => trim((string)$r['PURC_ORDER']), ':p_item' => $item]
        )[0] ?? null;
        if (!$pod) {
            continue; // not on this order
        }
        $rate = eppPoNumText($pod['RATE']);
        $clg = eppPoNumText($pod['RATE_CLG']);
        if ($cat === 'BO') {
            $rate = eppPoNumText($d['RATE_STD']);
            $clg = eppPoNumText($d['RATE_CLG']);
        }
        $ok = eppPrcInsertLot($r, [
            'lineId' => (string)$pod['ID'], 'item' => $item, 'qty' => eppPoNumText($d['QTY']), 'rate' => (string)round((float)$rate, 3),
            'clgRate' => $clg, 'unit' => trim((string)$pod['UNIT']), 'chap' => trim((string)$pod['TAX_CHAP']),
            'class' => trim((string)$pod['TAX_CLASS']), 'env' => trim((string)$pod['TAX_ENV']),
            'batch' => trim((string)$d['LOT_NO']), 'lot' => trim((string)$d['LOT_NO']), 'mfg' => (string)$d['MFG'], 'exp' => (string)$d['EXP'],
            'noArt' => eppPoNumText($d['NO_ART']), 'freight' => '0', 'remarks' => '',
        ], true, $empCode);
        if (!$ok) {
            return false;
        }
    }
    eppPrcUpdateTotals($tranId);
    return true;
}

/* ---------------------------------------------------------------- documents */

/** The uploaded file under $field, checked; null when none. $types: allowed extensions. */
function eppPrcUploaded(string $field, array $types): ?array
{
    $file = $_FILES[$field] ?? null;
    $error = $file['error'] ?? UPLOAD_ERR_NO_FILE;
    if (!$file || $error === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    $tooBig = "The document must not be larger than 2 MB.";
    $allowed = "Only " . strtoupper(implode(', ', array_unique(array_map(fn($t) => $t === 'jpeg' ? 'jpg' : $t, $types)))) . " files are allowed.";
    if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
        apiResponse(false, $tooBig, null, 400, [$field => $tooBig]);
    }
    $tmp = (string)($file['tmp_name'] ?? '');
    if ($error !== UPLOAD_ERR_OK || !is_uploaded_file($tmp)) {
        apiResponse(false, "The document could not be uploaded. Please try again.", null, 400, [$field => "The document could not be uploaded."]);
    }
    $base = basename((string)$file['name']);
    $ext = strtolower(pathinfo($base, PATHINFO_EXTENSION));
    if (!in_array($ext, $types, true) || !isset(EPP_PRC_DOC_TYPES[$ext])) {
        apiResponse(false, $allowed, null, 400, [$field => $allowed]);
    }
    if (($file['size'] ?? 0) > EPP_PRC_DOC_MAX_BYTES) {
        apiResponse(false, $tooBig, null, 400, [$field => $tooBig]);
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmp) ?: '';
    if (!in_array($mime, EPP_PRC_DOC_TYPES[$ext], true)) {
        apiResponse(false, $allowed, null, 400, [$field => $allowed]);
    }
    $name = mb_substr(trim(preg_replace('/[^\p{L}\p{N} ._()-]/u', '_', pathinfo($base, PATHINFO_FILENAME))), 0, 80) ?: 'document';
    return ['tmp' => $tmp, 'ext' => $ext, 'name' => $name];
}

/** Stores a checked upload under a random name; returns its path (relative to DOCUMENT_ROOT). */
function eppPrcStore(array $doc): string
{
    $relativeDir = EPP_PRC_DOC_DIR . '/' . date('Y/m');
    $dir = documentRootPath($relativeDir);
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException("Unable to create the folder " . $relativeDir);
    }
    $relativePath = $relativeDir . '/grn_' . bin2hex(random_bytes(12)) . '.' . $doc['ext'];
    if (!move_uploaded_file($doc['tmp'], documentRootPath($relativePath))) {
        throw new RuntimeException("Unable to store the uploaded document.");
    }
    return $relativePath;
}

/** A stored document's full path ('' when it isn't one this server can open). */
function eppPrcDocPath(string $path): string
{
    if ($path === '' || strpos($path, '..') !== false) {
        return '';
    }
    if (strpos($path, EPP_PRC_DOC_DIR . '/') === 0) {
        return documentRootPath($path);
    }
    if (strpos($path, EPP_PRC_DOC_LEGACY_DIR . '/') === 0 && !empty($_ENV['EPP_OLD_ROOT'])) {
        return rtrim($_ENV['EPP_OLD_ROOT'], '/') . '/' . $path;
    }
    return '';
}

/** Removes a document this server stored (not old EPP files). */
function eppPrcDeleteFile(string $path): void
{
    if (strpos($path, EPP_PRC_DOC_DIR . '/') === 0 && strpos($path, '..') === false && is_file(documentRootPath($path))) {
        @unlink(documentRootPath($path));
    }
}

/** Adds a document row; $refId null = the invoice copy. */
function eppPrcAddDoc(string $tranId, ?string $refId, string $name, string $path, string $empCode): void
{
    $b = [':p_id' => $tranId, ':p_ref' => $refId, ':p_name' => $name, ':p_path' => $path, ':p_by' => mb_substr($empCode, 0, 10)];
    eppTaskExec(
        "INSERT INTO BCS_TRAN_DOC (TRAN_ID, TRAN_SER, REF_ID, DOC_NAME, DOC_PATH, CHG_BY, CHG_ON)
         VALUES (:p_id, 'P-RCP', TO_NUMBER(:p_ref), :p_name, :p_path, :p_by, SYSDATE)",
        $b
    );
}

/* ---------------------------------------------------------------- authorization */

/** Before deciding the "po_receipt" task: pending, this company, (to authorize) the order still open. */
function eppPrcCheckDecide(string $tranId, string $decision): void
{
    $r = eppPrcRow($tranId);
    if (!$r) {
        apiResponse(false, "This receipt no longer exists.", null, 404);
    }
    if ($r['STATUS'] !== 'T') {
        $what = EPP_PRC_STATUS[$r['STATUS']] ?? $r['STATUS'];
        apiResponse(false, "This receipt is {$what}, not pending authorization.", null, 409);
    }
    $site = trim((string)$r['SITE_CODE']);
    if ($site !== eppTaskSite()) {
        apiResponse(false, "This receipt belongs to {$site}. Please choose that company to authorize it.", null, 400);
    }
    if ($decision === 'C' && $r['PO_STATUS'] !== 'O') {
        apiResponse(false, "Purchase order {$r['PURC_ORDER']} is no longer open; this receipt can only be rejected.", null, 409);
    }
}

/** Stops the decision with a message (the transaction is rolled back). */
function eppPrcFail(string $message): void
{
    global $sql___func___con;
    oci_rollback($sql___func___con);
    apiResponse(false, $message . " Nothing was changed.", null, 400);
}

/** store_bin_proc.upd_stock_bal_recp: the lot's stock in at $loc. */
function eppPrcStockIn(string $dateIso, string $item, string $site, string $lot, string $qty, string $loc, string $tranId, string $rate, string $mfg, string $exp): void
{
    $num = fn($b) => eppItemNumSql($b);
    $res = eppPurPlsql(
        "BEGIN
           :o_k := TO_CHAR(store_bin_proc.upd_stock_bal_recp(TO_DATE(:p_date, 'YYYY-MM-DD'), :p_item, :p_site, :p_lot, 'NA',
                       {$num(':p_qty')}, :p_loc, 'P-RCP', :p_id, {$num(':p_rate')},
                       TO_DATE(:p_mfg, 'YYYY-MM-DD'), TO_DATE(:p_exp, 'YYYY-MM-DD')));
         END;",
        [
            ':p_date' => $dateIso, ':p_item' => $item, ':p_site' => $site, ':p_lot' => $lot === '' ? null : $lot, ':p_qty' => $qty,
            ':p_loc' => $loc === '' ? null : $loc, ':p_id' => $tranId, ':p_rate' => $rate,
            ':p_mfg' => $mfg === '' ? null : $mfg, ':p_exp' => $exp === '' ? null : $exp,
        ],
        [':o_k']
    );
    if ((string)$res[':o_k'] === '-1') {
        eppPrcFail("Unable to update the stock of {$item} (lot {$lot}).");
    }
}

/**
 * The "po_receipt" task was decided (tasks/decideEppTask.php, inside its transaction). Reject: back to New.
 * Authorize: as the old po_receipt_sv.php?auth (see the top of this file).
 */
function eppPrcDecided(string $tranId, string $decision, string $empCode): void
{
    $by = mb_substr(mb_strtoupper($empCode), 0, 10);
    if ($decision !== 'C') {
        $b = [':p_id' => $tranId];
        eppTaskExec("UPDATE BCS_PO_RECEIPT SET STATUS = 'N' WHERE TRAN_ID = :p_id AND STATUS = 'T'", $b);
        return;
    }

    $site = eppTaskSite();
    $year = trim((string)($_SESSION['epp_context']['year'] ?? ''));
    eppPrcLock($tranId);
    $b = [':p_id' => $tranId, ':p_by' => $by];
    eppTaskExec(
        "UPDATE BCS_PO_RECEIPT SET EMP_CODE_APRV = :p_by, CONF_DATE = SYSDATE, CONFIRMED = 'Y', STATUS = 'C'
          WHERE TRAN_ID = :p_id AND STATUS = 'T'",
        $b
    );
    $rcp = multiRec(
        "SELECT TO_CHAR(R.TRAN_DATE, 'YYYY-MM-DD') AS TRAN_ISO, R.PURC_ORDER, R.TRAN_TYPE, R.ITEM_SER, R.REMARKS,
                (SELECT P.CODE FROM BCS_PERIOD P WHERE TRUNC(R.TRAN_DATE) BETWEEN P.FR_DATE AND P.TO_DATE
                    AND P.ACCT_PRD = :p_year AND ROWNUM = 1) AS PRD_CODE,
                (SELECT F.CURR_CODE FROM BCS_SITE S JOIN BCS_FINENT F ON F.FIN_ENTITY = S.FIN_ENTITY WHERE S.SITE_CODE = :p_site) AS CURR_CODE,
                (SELECT S.FIN_ENTITY FROM BCS_SITE S WHERE S.SITE_CODE = :p_site) AS FIN_ENTITY
           FROM BCS_PO_RECEIPT R WHERE R.TRAN_ID = :p_id",
        [':p_id' => $tranId, ':p_year' => $year, ':p_site' => $site]
    )[0] ?? null;
    if (!$rcp) {
        throw new RuntimeException("eppPrcDecided: receipt {$tranId} not found");
    }
    if (trim((string)$rcp['PRD_CODE']) === '') {
        eppPrcFail("No accounting period of year {$year} covers the receipt date.");
    }
    $dateIso = (string)$rcp['TRAN_ISO'];
    $poNo = trim((string)$rcp['PURC_ORDER']);
    $itemSer = trim((string)$rcp['ITEM_SER']);

    // GL posting (as GRN correction, without the reversal).
    $amounts = implode(', ', array_map(fn($i) => "v{$i}", range(6, 20)));
    $sumAmounts = implode(' + ', array_map(fn($i) => "NVL(v{$i}, 0)", range(6, 20)));
    $declare = implode(' ', array_map(fn($i) => "v{$i} NUMBER;", range(6, 20)));
    $res = eppPurPlsql(
        "DECLARE {$declare} vparam NUMBER; vgen NUMBER; vp2 NUMBER; vdate DATE := TO_DATE(:p_date, 'YYYY-MM-DD');
         BEGIN
           bcs_gentran.getInv_Param_Val('P-RCP', :p_id, :p_site, :p_ser, :p_type, {$amounts}, vparam);
           :o_param := TO_CHAR(vparam);
           IF vparam = -1 THEN
             RETURN;
           END IF;
           SELECT NVL(SUM(NET_AMT), 0) INTO vp2 FROM BCS_PO_RECEIPT_DETAILS WHERE TRAN_ID = :p_id;
           bcs_gentran.gentran('P-RCP', :p_id, vdate, :p_site, :p_ser, :p_year, :p_prd, NULL, NULL, :p_curr, :p_type,
                               :p_remark, :p_user, vp2 - ({$sumAmounts}), vp2, NULL, NULL, NULL, {$amounts}, vgen);
           :o_gen := TO_CHAR(vgen);
         END;",
        [
            ':p_id' => $tranId, ':p_date' => $dateIso, ':p_site' => $site, ':p_ser' => $itemSer,
            ':p_type' => trim((string)$rcp['TRAN_TYPE']), ':p_year' => $year, ':p_prd' => trim((string)$rcp['PRD_CODE']),
            ':p_curr' => trim((string)$rcp['CURR_CODE']), ':p_remark' => "Against purchase order no. {$poNo}", ':p_user' => $by,
        ],
        [':o_param', ':o_gen']
    );
    if ((string)$res[':o_param'] === '-1') {
        eppPrcFail("Unable to read the GL posting values for this receipt.");
    }
    $gen = (string)$res[':o_gen'];
    if ($gen !== '1') {
        eppPrcFail($gen === '-1' ? "GL posting failed: debit and credit don't tally (P-RCP)." : "GL posting failed.");
    }

    // The debit account / cost centre on the lots (as the old page).
    $acct = multiRec(
        "SELECT ACCT_CODE, CCTR_CODE FROM BCS_GL_TRACE
          WHERE REF_ID = :p_id AND REF_SER = 'P-RCP' AND DR_AMT > 0
            AND ACCT_CODE NOT IN (SELECT ACCT_CODE_RECO FROM BCS_TAX_TRAN WHERE TRAN_ID = :p_id)
            AND ROWNUM = 1",
        [':p_id' => $tranId]
    )[0] ?? [];
    $ab = [':p_acct' => $acct['ACCT_CODE'] ?? null, ':p_cctr' => $acct['CCTR_CODE'] ?? null, ':p_id' => $tranId];
    eppTaskExec("UPDATE BCS_PO_RECEIPT_DETAILS SET ACCT_CODE_DR = :p_acct, CCTR_CODE_DR = :p_cctr WHERE TRAN_ID = :p_id", $ab);

    $ser = multiRec(
        "SELECT ITEM_SER, STK_OPT, QC_REQD, BIN_NO_REQD, LOC_CODE_REJ, LOC_CODE_INSP, LOC_CODE_APRV
           FROM BCS_SITE_ITEMSER WHERE ITEM_SER = :p_ser AND SITE_CODE = :p_site",
        [':p_ser' => $itemSer, ':p_site' => $site]
    )[0] ?? [];
    $autoLot = trim((string)(multiRec(
        "SELECT PARAM_VALUE FROM BCS_FINENT_PARAMS WHERE PARAM_NAME = 'PO_AUTO_LOT_NO' AND STATUS = 'A' AND FIN_ENTITY = :p_fe",
        [':p_fe' => trim((string)$rcp['FIN_ENTITY'])]
    )[0]['PARAM_VALUE'] ?? ''));

    $lots = multiRec(
        "SELECT ID, ITEM_CODE, TO_CHAR(QUANTITY) AS QTY, UNIT, TO_CHAR(AMOUNT) AS AMOUNT, LOT_NO, BATCH_NO,
                TO_CHAR(MFG_DATE, 'YYYY-MM-DD') AS MFG, TO_CHAR(EXPIRY_DATE, 'YYYY-MM-DD') AS EXP,
                TO_CHAR(NVL(ADDITIONAL_COST, 0)) AS FREIGHT, TO_CHAR(LINE_NO_ORD) AS LINE_NO_ORD
           FROM BCS_PO_RECEIPT_DETAILS WHERE TRAN_ID = :p_id ORDER BY ITEM_CODE",
        [':p_id' => $tranId]
    ) ?: [];
    $num = fn($b) => eppItemNumSql($b);
    $qcCount = 0;
    foreach ($lots as $v) {
        $detId = (string)$v['ID'];
        $item = trim((string)$v['ITEM_CODE']);
        $qty = eppPoNumText($v['QTY']);
        $batch = trim((string)$v['BATCH_NO']);
        $lotNo = trim((string)$v['LOT_NO']);
        $lineOrd = (string)$v['LINE_NO_ORD'];

        $db = [':p_qty' => $qty, ':p_date' => $dateIso, ':p_item' => $item, ':p_po' => $poNo, ':p_line' => $lineOrd === '' ? null : $lineOrd];
        eppTaskExec(
            "UPDATE BCS_PO_DETAILS SET DLV_QTY = NVL(DLV_QTY, 0) + {$num(':p_qty')}, DLV_DATE = TO_DATE(:p_date, 'YYYY-MM-DD')
              WHERE ITEM_CODE = :p_item AND PURC_ORDER = :p_po AND ID = TO_NUMBER(:p_line)",
            $db
        );

        $itemDet = multiRec(
            "SELECT TO_CHAR(NVL(SI.QC_LEAD_TIME, 0)) AS QC_LEAD_TIME, I.DESCR, SI.ITEM_SER, SI.LOC_CODE_APRV, SI.LOC_CODE_INSP
               FROM BCS_ITEM I LEFT JOIN BCS_SITE_ITEMS SI ON SI.ITEM_CODE = I.ITEM_CODE AND SI.SITE_CODE = :p_site
              WHERE I.ITEM_CODE = :p_item",
            [':p_site' => $site, ':p_item' => $item]
        )[0] ?? [];
        // Stock rate: (amount + freight + the lot's non-recoverable tax) / quantity.
        $tax = (float)(multiRec(
            "SELECT TO_CHAR(ABS(NVL(SUM(TAX_AMT), 0))) AS T FROM BCS_TAX_TRAN
              WHERE TRIM(TRAN_ID) = :p_id AND ACCT_CODE_RECO IS NULL AND ITEM_CODE = :p_item AND TAX_ON = :p_det",
            [':p_id' => $tranId, ':p_item' => $item, ':p_det' => $detId]
        )[0]['T'] ?? 0);
        $stkRate = (float)$qty > 0
            ? number_format(((float)$v['AMOUNT'] + (float)$v['FREIGHT'] + $tax) / (float)$qty, 3, '.', '')
            : '0';

        if (($ser['STK_OPT'] ?? '') !== 'Y') {
            continue;
        }
        $despatched = multiRec(
            "SELECT D.ID FROM BCS_DESPATCH_DETAILS D JOIN BCS_SO_DESPATCH M ON M.DESP_ID = D.DESP_ID
              WHERE M.SITE_CODE = :p_site AND D.ITEM_CODE = :p_item AND D.LOT_NO = :p_lot AND ROWNUM = 1",
            [':p_site' => $site, ':p_item' => $item, ':p_lot' => $batch]
        );
        if ($despatched) {
            // A lot this site despatched comes back straight to the approved location.
            eppPrcStockIn($dateIso, $item, $site, $batch, $qty, trim((string)($itemDet['LOC_CODE_APRV'] ?? '')), $tranId, $stkRate, (string)$v['MFG'], (string)$v['EXP']);
        } elseif (($ser['QC_REQD'] ?? '') === 'Y') {
            $qcCount++;
            $qcNo = trim((string)(multiRec(
                "SELECT utility_proc.get_qc_tranid(:p_site, SYSDATE, :p_ser) AS QC FROM DUAL",
                [':p_site' => $site, ':p_ser' => trim((string)$ser['ITEM_SER'])]
            )[0]['QC'] ?? ''));
            if ($qcNo === '') {
                eppPrcFail("Unable to generate the QC order number for {$site} (item series {$itemSer}).");
            }
            if ($autoLot === 'Y') {
                $lotNo = $qcNo;
                $batch = $qcNo;
            } elseif ($autoLot === 'N') {
                $lotNo = $batch;
            }
            $lb = [':p_lot' => $lotNo === '' ? null : $lotNo, ':p_det' => $detId];
            eppTaskExec("UPDATE BCS_PO_RECEIPT_DETAILS SET LOT_NO = :p_lot, STATUS = 'O' WHERE ID = TO_NUMBER(:p_det)", $lb);
            $qb = [
                ':p_qc' => $qcNo, ':p_date' => $dateIso, ':p_site' => $site, ':p_item' => $item, ':p_qty' => $qty,
                ':p_lead' => eppPoNumText($itemDet['QC_LEAD_TIME'] ?? '0') ?: '0', ':p_rcp' => $tranId, ':p_lot' => $lotNo === '' ? null : $lotNo,
                ':p_insp' => $ser['LOC_CODE_INSP'] ?? null, ':p_aprv' => $ser['LOC_CODE_APRV'] ?? null, ':p_rej' => $ser['LOC_CODE_REJ'] ?? null,
                ':p_rem' => trim((string)$rcp['REMARKS']) === '' ? null : trim((string)$rcp['REMARKS']), ':p_by' => $by,
                ':p_unit' => trim((string)$v['UNIT']) === '' ? null : trim((string)$v['UNIT']), ':p_batch' => $batch === '' ? null : $batch,
                ':p_exp' => (string)$v['EXP'] === '' ? null : (string)$v['EXP'], ':p_mfg' => (string)$v['MFG'] === '' ? null : (string)$v['MFG'],
                ':p_stk' => $ser['STK_OPT'] ?? null,
            ];
            eppTaskExec(
                "INSERT INTO BCS_QC_ORDER (QORDER_NO, QORDER_TYPE, QORDER_DATE, SITE_CODE, ITEM_CODE, QUANTITY, QTY_PASSED, QTY_REJECTED,
                                           START_DATE, DUE_DATE, REL_DATE, PORCP_NO, LOT_NO, LOC_CODE, LOC_CODE_APRV, QTY_SAMPLE,
                                           RET_SAMPLE, STATUS, STATUS_DATE, REMARKS, CHG_ON, CHG_BY, LOC_CODE_REJ, UNIT_SAMPLE, UNIT,
                                           BATCH_NO, EXPIRY_DATE, EFFECT_STOCK, ITEM_CODE_NEW, MFG_DATE)
                 VALUES (:p_qc, 'I', TO_DATE(:p_date, 'YYYY-MM-DD'), :p_site, :p_item, {$num(':p_qty')}, 0, 0,
                         TO_DATE(:p_date, 'YYYY-MM-DD'), TO_DATE(:p_date, 'YYYY-MM-DD') + {$num(':p_lead')}, NULL, :p_rcp, :p_lot, :p_insp,
                         :p_aprv, 0, 0, 'U', TO_DATE(:p_date, 'YYYY-MM-DD'), :p_rem, SYSDATE, :p_by, :p_rej, :p_unit, :p_unit,
                         :p_batch, TO_DATE(:p_exp, 'YYYY-MM-DD'), :p_stk, :p_item, TO_DATE(:p_mfg, 'YYYY-MM-DD'))",
                $qb
            );
            $taskId = eppTaskRaise('qc_order', $qcNo, trim((string)($itemDet['DESCR'] ?? $item)) . " GRN-{$lotNo}", $empCode);
            if ($taskId === null) {
                eppPrcFail("The \"qc_order\" task isn't set up (BCS_TASK_MASTER).");
            }
            $tb = [':p_g' => trim((string)($itemDet['ITEM_SER'] ?? '')), ':p_id' => $taskId];
            eppTaskExec("UPDATE BCS_USER_TASKS SET TASK_GRP_DESC = :p_g WHERE ID = TO_NUMBER(:p_id)", $tb);
            eppPrcStockIn($dateIso, $item, $site, $lotNo, $qty, trim((string)($itemDet['LOC_CODE_INSP'] ?? '')), $tranId, $stkRate, (string)$v['MFG'], (string)$v['EXP']);
        } else {
            if (($ser['BIN_NO_REQD'] ?? '') === 'Y') {
                // One bin allocation task per lot (several per receipt, so not through eppTaskRaise).
                $master = eppTaskMaster('stock_bin_allocation');
                if (!$master) {
                    eppPrcFail("The \"stock_bin_allocation\" task isn't set up (BCS_TASK_MASTER).");
                }
                $kb = [
                    ':p_tid' => (string)$master['ID'], ':p_by' => $by, ':p_code' => $tranId,
                    ':p_desc' => mb_substr(mb_strtoupper("{$item} - " . trim((string)($itemDet['DESCR'] ?? '')) . " - {$lotNo}"), 0, 120),
                    ':p_grp' => trim((string)($itemDet['ITEM_SER'] ?? '')), ':p_site' => $site, ':p_det' => $detId, ':p_item' => $item, ':p_new' => '',
                ];
                eppTaskExec(
                    "INSERT INTO BCS_USER_TASKS (TASK_ID, CREATED_ON, CREATED_BY, EXPIRE_ON, STATUS, TRAN_CODE, TASK_TYPE, TRAN_DESC,
                                                 TASK_GRP_DESC, SITE_CODE, UDF_1, UDF_2)
                     VALUES (:p_tid, SYSDATE, :p_by, SYSDATE + 2, 'O', :p_code, 'A', :p_desc, :p_grp, :p_site, :p_det, :p_item)
                     RETURNING TO_CHAR(ID) INTO :p_new",
                    $kb,
                    [':p_new']
                );
                eppTaskLog((string)$kb[':p_new'], (string)$master['ID'], $tranId, $site, 'O', null, $empCode);
            } else {
                eppPrcStockIn($dateIso, $item, $site, $batch, $qty, trim((string)($itemDet['LOC_CODE_APRV'] ?? '')), $tranId, $stkRate, (string)$v['MFG'], (string)$v['EXP']);
            }
            $cb = [':p_det' => $detId];
            eppTaskExec("UPDATE BCS_PO_RECEIPT_DETAILS SET STATUS = 'C' WHERE ID = TO_NUMBER(:p_det)", $cb);
            $pb = [':p_po' => $poNo, ':p_item' => $item, ':p_line' => $lineOrd === '' ? null : $lineOrd];
            eppTaskExec(
                "UPDATE BCS_PO_DETAILS SET STATUS = 'C'
                  WHERE PURC_ORDER = :p_po AND ITEM_CODE = :p_item AND ID = TO_NUMBER(:p_line) AND DLV_QTY >= QUANTITY AND NVL(STATUS, 'O') = 'O'",
                $pb
            );
        }
    }

    if ($qcCount === 0) {
        // Every line received in full: the order is closed (with QC, the QC order closes it).
        $ob = [':p_po' => $poNo];
        eppTaskExec(
            "UPDATE BCS_PURCHASE_ORDER SET STATUS = 'C'
              WHERE PURC_ORDER = :p_po
                AND NOT EXISTS (SELECT 1 FROM BCS_PO_DETAILS WHERE PURC_ORDER = :p_po AND NVL(STATUS, 'O') <> 'C')",
            $ob
        );
    }
    if ($itemSer === 'AS') {
        if (eppTaskRaise('add_asset', $tranId, $poNo, $empCode) === null) {
            eppPrcFail("The \"add_asset\" task isn't set up (BCS_TASK_MASTER).");
        }
    }
}

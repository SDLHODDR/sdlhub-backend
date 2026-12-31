<?php
/*
 * EPP > Sales > Masters > Scheme (old scheme_master.php / scheme_master_sv.php; task 59 "scheme", PROG_URL
 * scheme_master.php): a sales scheme, e.g. "(0+1) AFRODET PLUS - 10 C", with its items and the sites it runs at.
 *
 *   BCS_SCHEME_MASTER   BOM_CODE (10, typed, fixed once saved), DESCR (120), SUB_TYPE (Y = Base), EFF_FROM / VALID_UPTO,
 *                       STATUS N / T / A, CONFIRMED Y once authorized, CONF_DATE, ACTIVE A, SITE_CODE (the site that made
 *                       it), CHG_DATE / CHG_USER / CHG_TERM (not null). No key, no trigger.
 *   BCS_SCHEME_DETAILS  BOM_CODE, ITEM_CODE, ITEM_REF (= the item), QTY_PER, NATURE C chargeable / F free, EFF_FROM /
 *                       VALID_UPTO (some rows have their own), ID (trigger). Many other BOM-like columns, unused.
 *   BCS_SCHEME_SITES    SCHEME_CODE, SITE_CODE, ID (trigger)
 *
 * Sales orders offer a scheme for an item when it is STATUS A and CONFIRMED Y, at the order's site, and the order date is
 * within the item's or the scheme's dates. The sales pages read one C and one F row per item, so an item can be on a
 * scheme once per type.
 *
 * As the masters with a task: any change (the scheme, its items or sites) sets it Not Sent (CONFIRMED N) and takes back
 * an open request; Send For Authorization raises "scheme"; authorizing sets A + CONFIRMED Y, rejecting N.
 *
 * Not carried over from the old page: its reject authorized the scheme (the flag check was always false); the Base box
 * never showed ticked; an item could be added twice with the same type. Sites: only the user's own sites are changed,
 * the others a scheme runs at are kept.
 */

require_once __DIR__ . "/../item/itemCommon.php"; // eppItemAccess; eppTaskFlow
require_once __DIR__ . "/../vendor/vendorCommon.php"; // eppVndSizes, eppVndOpenTask

const EPP_SCH_PROC = 'scheme_master.php';
const EPP_SCH_SCREEN = 'Scheme';
const EPP_SCH_TASK = 'scheme';
const EPP_SCH_STATUS = ['N' => 'Not Sent', 'T' => 'Pending Authorization', 'A' => 'Authorized'];
const EPP_SCH_NATURE = ['C' => 'Chargeable', 'F' => 'Free'];

function eppSchAccess(string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, EPP_SCH_PROC, EPP_SCH_SCREEN, EPP_SCH_TASK, $needEdit);
}

function eppSchT($v): string
{
    return trim(preg_replace('/\s+/u', ' ', (string)($v ?? '')));
}

function eppSchStatus($v): string
{
    $s = strtoupper(trim((string)$v));
    return isset(EPP_SCH_STATUS[$s]) ? $s : 'N';
}

/** "YYYY-MM-DD" when valid, else ''. */
function eppSchDate($v): string
{
    $v = trim((string)$v);
    $d = DateTime::createFromFormat('!Y-m-d', $v);
    return $d && $d->format('Y-m-d') === $v ? $v : '';
}

function eppSchDateText(string $iso): string
{
    $d = DateTime::createFromFormat('!Y-m-d', $iso);
    return $d ? $d->format('d-M-Y') : '';
}

/** The chosen company, or stops. */
function eppSchSite(): string
{
    $site = eppTaskSite();
    if ($site === '') {
        apiResponse(false, "Please choose the EPP year and company first.", null, 400);
    }
    return $site;
}

function eppSchSizes(): array
{
    $s = eppVndSizes(['BCS_SCHEME_MASTER', 'BCS_SCHEME_DETAILS']);
    $n = fn($t, $c, $d) => is_int($s[$t][$c] ?? null) && $s[$t][$c] > 0 ? $s[$t][$c] : $d;
    return ['code' => $n('BCS_SCHEME_MASTER', 'BOM_CODE', 10), 'descr' => $n('BCS_SCHEME_MASTER', 'DESCR', 120)];
}

function eppSchBy(string $empCode): string
{
    return mb_substr(mb_strtoupper($empCode), 0, 10);
}

/** Every scheme (or one): [{ code, descr, base, from, upto, fromText, uptoText, status, statusText, items, sent, changed... }]. */
function eppSchList(string $code = ''): array
{
    $b = [];
    $where = '';
    if ($code !== '') {
        $where = 'WHERE M.BOM_CODE = :p_code';
        $b[':p_code'] = $code;
    }
    $master = eppTaskMaster(EPP_SCH_TASK);
    $sentSql = $master
        ? "(SELECT COUNT(1) FROM BCS_USER_TASKS U WHERE U.TASK_ID = " . (int)$master['ID'] . " AND TRIM(U.TRAN_CODE) = M.BOM_CODE AND U.STATUS = 'O')"
        : "0";
    $countSql = $code !== ''
        ? "(SELECT COUNT(1) FROM BCS_SCHEME_DETAILS D WHERE D.BOM_CODE = M.BOM_CODE)"
        : "NVL(D.N, 0)";
    $countJoin = $code !== ''
        ? ''
        : "LEFT JOIN (SELECT BOM_CODE, COUNT(1) AS N FROM BCS_SCHEME_DETAILS GROUP BY BOM_CODE) D ON D.BOM_CODE = M.BOM_CODE";
    return array_map(function ($r) {
        $t = fn($k) => eppSchT($r[$k] ?? '');
        $status = eppSchStatus($r['STATUS']);
        return [
            'code'       => $t('BOM_CODE'),
            'descr'      => $t('DESCR'),
            'base'       => $t('SUB_TYPE') === 'Y',
            'from'       => $t('FR_ISO'),
            'upto'       => $t('TO_ISO'),
            'fromText'   => eppSchDateText($t('FR_ISO')),
            'uptoText'   => eppSchDateText($t('TO_ISO')),
            'ended'      => $t('TO_ISO') !== '' && $t('TO_ISO') < date('Y-m-d'),
            'status'     => $status,
            'statusText' => EPP_SCH_STATUS[$status],
            'confirmed'  => $t('CONFIRMED') === 'Y',
            'items'      => (int)$r['ITEMS'],
            'sent'       => (int)$r['SENT'] > 0,
            'site'       => $t('SITE_CODE'),
            'changedOn'  => $t('CHG_TXT'),
            'changedBy'  => $t('BY_NAME'),
            'changedKey' => $t('CHG_KEY'),
        ];
    }, multiRec(
        "SELECT M.BOM_CODE, M.DESCR, M.SUB_TYPE, TO_CHAR(M.EFF_FROM, 'YYYY-MM-DD') AS FR_ISO, TO_CHAR(M.VALID_UPTO, 'YYYY-MM-DD') AS TO_ISO,
                M.STATUS, M.CONFIRMED, M.SITE_CODE, {$countSql} AS ITEMS, {$sentSql} AS SENT,
                TO_CHAR(M.CHG_DATE, 'DD-Mon-YYYY HH:MI AM') AS CHG_TXT, TO_CHAR(M.CHG_DATE, 'YYYYMMDDHH24MISS') AS CHG_KEY,
                NVL(GET_EMP_NAME(M.CHG_USER), M.CHG_USER) AS BY_NAME
           FROM BCS_SCHEME_MASTER M {$countJoin}
           {$where}
          ORDER BY M.BOM_CODE",
        $b
    ) ?: []);
}

/** The scheme's items: [{ id, itemCode, descr, series, qty, nature, natureText, from, upto, fromText, uptoText }], by ID. */
function eppSchItems(string $code, string $site): array
{
    return array_map(fn($r) => [
        'id'         => (string)$r['ID'],
        'itemCode'   => eppSchT($r['ITEM_CODE']),
        'descr'      => eppSchT($r['DESCR']),
        'series'     => eppSchT($r['SER']),
        'qty'        => (string)($r['QTY'] ?? ''),
        'nature'     => eppSchT($r['NATURE']),
        'natureText' => EPP_SCH_NATURE[eppSchT($r['NATURE'])] ?? eppSchT($r['NATURE']),
        'from'       => eppSchT($r['FR_ISO']),
        'upto'       => eppSchT($r['TO_ISO']),
        'fromText'   => eppSchDateText(eppSchT($r['FR_ISO'])),
        'uptoText'   => eppSchDateText(eppSchT($r['TO_ISO'])),
    ], multiRec(
        "SELECT D.ID, D.ITEM_CODE, I.DESCR, NVL(S.ITEM_SER, I.ITEM_SER) AS SER, D.NATURE,
                TO_CHAR(D.QTY_PER, 'FM99999999999990D999', 'NLS_NUMERIC_CHARACTERS=''.,''') AS QTY,
                TO_CHAR(D.EFF_FROM, 'YYYY-MM-DD') AS FR_ISO, TO_CHAR(D.VALID_UPTO, 'YYYY-MM-DD') AS TO_ISO
           FROM BCS_SCHEME_DETAILS D
           LEFT JOIN BCS_ITEM I ON I.ITEM_CODE = D.ITEM_CODE
           LEFT JOIN BCS_SITE_ITEMS S ON S.ITEM_CODE = D.ITEM_CODE AND S.SITE_CODE = :p_site
          WHERE D.BOM_CODE = :p_code
          ORDER BY D.ID",
        [':p_code' => $code, ':p_site' => $site]
    ) ?: []);
}

/** The scheme's sites: [code]. */
function eppSchSites(string $code): array
{
    return array_values(array_unique(array_map(
        fn($r) => eppSchT($r['SITE_CODE']),
        multiRec("SELECT SITE_CODE FROM BCS_SCHEME_SITES WHERE SCHEME_CODE = :p_code ORDER BY SITE_CODE", [':p_code' => $code]) ?: []
    )));
}

/** The user's sites: [{ value, label }]. */
function eppSchUserSites(string $empCode): array
{
    return array_map(fn($r) => [
        'value' => eppSchT($r['SITE_CODE']),
        'label' => eppSchT($r['SITE_CODE']) . (eppSchT($r['D']) !== '' ? ' - ' . eppSchT($r['D']) : ''),
    ], multiRec(
        "SELECT DISTINCT U.SITE_CODE, NVL(S.DESCR, S.SH_DESCR) AS D FROM BCS_USER_SITE U LEFT JOIN BCS_SITE S ON S.SITE_CODE = U.SITE_CODE
          WHERE TRIM(U.USER_ID) = :p_emp AND NVL(U.STATUS, 'A') = 'A' ORDER BY U.SITE_CODE",
        [':p_emp' => $empCode]
    ) ?: []);
}

/** Sellable item series of the site: [{ value, label }]. */
function eppSchSeriesOptions(string $site): array
{
    return array_map(fn($r) => [
        'value' => eppSchT($r['ITEM_SER']),
        'label' => eppSchT($r['ITEM_SER']) . ' - ' . eppSchT($r['DESCR']),
    ], multiRec(
        "SELECT A.ITEM_SER, A.DESCR FROM BCS_ITEMSER A JOIN BCS_SITE_ITEMSER B ON B.ITEM_SER = A.ITEM_SER
          WHERE B.SITE_CODE = :p_site AND B.SELLABLE = 'Y' AND A.STATUS = 'A'
          ORDER BY A.DESCR",
        [':p_site' => $site]
    ) ?: []);
}

/** Active items of the series at the site: [{ value, label }]. */
function eppSchItemOptions(string $site, string $series): array
{
    if ($series === '') {
        return [];
    }
    return array_map(fn($r) => [
        'value' => eppSchT($r['ITEM_CODE']),
        'label' => eppSchT($r['ITEM_CODE']) . ' - ' . eppSchT($r['DESCR']),
    ], multiRec(
        "SELECT I.ITEM_CODE, I.DESCR FROM BCS_ITEM I JOIN BCS_SITE_ITEMS SI ON SI.ITEM_CODE = I.ITEM_CODE
          WHERE SI.ITEM_SER = :p_ser AND SI.SITE_CODE = :p_site AND NVL(I.STOP_BUSINESS, 'N') = 'N' AND I.STATUS = 'A' AND SI.STATUS = 'A'
          ORDER BY I.DESCR",
        [':p_ser' => $series, ':p_site' => $site]
    ) ?: []);
}

/** One scheme for the page: { scheme, items, sites } or null. */
function eppSchLoad(string $code, string $site): ?array
{
    $code = mb_strtoupper(trim($code));
    if ($code === '' || mb_strlen($code) > 10) {
        return null;
    }
    $s = eppSchList($code)[0] ?? null;
    return $s ? ['scheme' => $s, 'items' => eppSchItems($code, $site), 'sites' => eppSchSites($code)] : null;
}

/** The scheme was changed: to be sent (again), no longer confirmed, an open request taken back. Doesn't commit. */
function eppSchChanged(string $code, string $empCode): void
{
    $b = [':p_code' => $code, ':p_by' => eppSchBy($empCode)];
    eppTaskExec(
        "UPDATE BCS_SCHEME_MASTER SET STATUS = 'N', CONFIRMED = 'N', CHG_DATE = SYSDATE, CHG_USER = :p_by WHERE BOM_CODE = :p_code",
        $b
    );
    eppTaskWithdraw(EPP_SCH_TASK, $code, 'CHANGED AFTER SENDING, SEND AGAIN', $empCode);
}

/* ---------- the "scheme" task (tasks/decideEppTask.php) ---------- */

/** Stops unless the scheme is pending authorization. */
function eppSchCheckDecide(string $code): void
{
    $r = multiRec("SELECT STATUS FROM BCS_SCHEME_MASTER WHERE BOM_CODE = :p_code", [':p_code' => trim($code)]);
    if (!$r) {
        apiResponse(false, "This scheme no longer exists.", null, 404);
    }
    if (eppSchStatus($r[0]['STATUS']) !== 'T') {
        apiResponse(false, "This scheme isn't pending authorization.", null, 409);
    }
}

/** Authorize ('C'): A, confirmed. Reject ('X'): back to Not Sent. Runs inside the caller's transaction. */
function eppSchDecided(string $code, string $decision): void
{
    $b = [':p_code' => trim($code)];
    $set = $decision === 'C' ? "STATUS = 'A', CONFIRMED = 'Y', CONF_DATE = SYSDATE" : "STATUS = 'N', CONFIRMED = 'N'";
    if (eppTaskExec("UPDATE BCS_SCHEME_MASTER SET {$set} WHERE BOM_CODE = :p_code AND STATUS = 'T'", $b) !== 1) {
        global $sql___func___con;
        oci_rollback($sql___func___con);
        apiResponse(false, "This scheme isn't pending authorization any more. Please reload.", null, 409);
    }
}

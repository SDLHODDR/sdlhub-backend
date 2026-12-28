<?php
/*
 * EPP > Accounts > Asset > Asset Sales (old asset_sales.php): the sale of an asset of the site (BCS_ASSET_SALES, one
 * per asset).
 *
 * The old page left most of it unbuilt (its Tax Chapter / Class / Tax / Total / Profit boxes were never filled and the
 * TRAN_ID was a fixed '454' / '11'). Chosen with the user (2026-12-25):
 *   Tax      Tax Chapter = the asset item's site item (else the item's), Tax Class = the customer's at the site (else
 *            the customer's), Tax Environment one of those set up for both; Tax Amount by utility_proc.get_tax (ref
 *            FASALE, qty 1, rate = sale amount; its BCS_TAX_TRAN rows are made again on each save); Total = Sale + Tax.
 *   Profit / Loss  against the asset's book value, the register's Residual Value Comp: Sale above it = Profit, below
 *            it = Loss (both worked out, not typed).
 *   Save     only, CONFIRMED 'N', as the old page (no authorization, no GL, the register isn't changed).
 *   TRAN_ID  a running number, the highest + 1 under the table lock (FASALE is too long for a number series).
 * As the old page: TRAN_TYPE 'C', the customer's currency and its standard exchange rate, AR account = the customer's,
 * Profit A/c and Loss A/c required, cost centres optional.
 */

require_once __DIR__ . "/acctCommon.php";        // eppAcSizes, eppAcBy, eppAcSite, eppAcFail
require_once __DIR__ . "/tranSetupCommon.php";   // eppTsDate
require_once __DIR__ . "/../item/itemCommon.php"; // eppItemAccess

const EPP_ASL_PROC = 'asset_sales.php';
const EPP_ASL_SCREEN = 'Asset Sales';
const EPP_ASL_REF = 'FASALE';
const EPP_ASL_NUM = "'FM99999999999990.00'";
const EPP_ASL_AMOUNT_RE = '/^\d{1,12}(\.\d{1,2})?$/';

function eppAslT($v): string
{
    return trim((string)($v ?? ''));
}

function eppAslFail(string $message, array $errors = [], int $code = 400): void
{
    global $sql___func___con;
    oci_rollback($sql___func___con);
    apiResponse(false, $message, null, $code, $errors);
}

/** [{value, label}] from a V / D query. */
function eppAslOptions(string $sql, array $binds = []): array
{
    return array_map(fn($r) => ['value' => eppAslT($r['V']), 'label' => eppAslT($r['D'])], multiRec($sql, $binds) ?: []);
}

/** The accounts and cost centres (active), as the old page. */
function eppAslLists(): array
{
    return [
        'accounts' => eppAslOptions(
            "SELECT TRIM(ACCT_CODE) AS V, TRIM(ACCT_CODE) || ' - ' || NVL(TRIM(DESCR), TRIM(SH_DESCR)) AS D
               FROM BCS_ACCOUNTS WHERE STATUS = 'A' ORDER BY 1"
        ),
        'costCentres' => eppAslOptions(
            "SELECT TRIM(CCTR_CODE) AS V, TRIM(CCTR_CODE) || ' - ' || NVL(TRIM(DESCR), TRIM(SH_DESCR)) AS D
               FROM BCS_COSTCTR WHERE STATUS = 'A' ORDER BY 2"
        ),
    ];
}

/** Customers matching what is typed (code or name), at most 50: [{value, label}]. */
function eppAslCustomerSearch(string $q): array
{
    $q = mb_strtoupper(trim($q));
    return eppAslOptions(
        "SELECT * FROM (
            SELECT TRIM(CUST_CODE) AS V, TRIM(CUST_CODE) || ' - ' || CUST_NAME AS D FROM BCS_CUSTOMER
             WHERE :p_q IS NULL OR UPPER(CUST_CODE) LIKE '%' || :p_q2 || '%' OR UPPER(CUST_NAME) LIKE '%' || :p_q3 || '%'
             ORDER BY CUST_NAME
         ) WHERE ROWNUM <= 50",
        [':p_q' => $q === '' ? null : $q, ':p_q2' => $q, ':p_q3' => $q]
    );
}

/** The site's sales (picker, table view): [{id, tranId, code, label, cust, date, sale, total, changed*}]. */
function eppAslList(string $site): array
{
    $n = EPP_ASL_NUM;
    return array_map(fn($r) => [
        'id' => eppAslT($r['ID']), 'tranId' => eppAslT($r['TRAN_ID']), 'code' => eppAslT($r['ASSET_CODE']),
        'label' => eppAslT($r['ASSET_CODE']) . (eppAslT($r['DESCR']) !== '' ? ' - ' . eppAslT($r['DESCR']) : ''),
        'cust' => eppAslT($r['CUST']), 'date' => eppAslT($r['DT']), 'sale' => eppAslT($r['SALE']), 'total' => eppAslT($r['TOT']),
        'changedOn' => eppAslT($r['CHG_TXT']), 'changedBy' => eppAslT($r['BY_NAME']), 'changedKey' => eppAslT($r['CHG_KEY']),
    ], multiRec(
        "SELECT TO_CHAR(S.ID) AS ID, S.TRAN_ID, S.ASSET_CODE, A.DESCR, TRIM(S.CUST_CODE) || ' - ' || C.CUST_NAME AS CUST,
                TO_CHAR(S.TRAN_DATE, 'DD-Mon-YYYY') AS DT, TO_CHAR(S.SALE_AMT, {$n}) AS SALE, TO_CHAR(S.TOTAL_AMT, {$n}) AS TOT,
                TO_CHAR(S.CHG_ON, 'DD-Mon-YYYY HH:MI AM') AS CHG_TXT, TO_CHAR(S.CHG_ON, 'YYYYMMDDHH24MISS') AS CHG_KEY,
                NVL(GET_EMP_NAME(S.CHG_BY), S.CHG_BY) AS BY_NAME
           FROM BCS_ASSET_SALES S
           JOIN BCS_ASSET_REGISTER A ON A.ASSET_CODE = S.ASSET_CODE
           LEFT JOIN BCS_CUSTOMER C ON C.CUST_CODE = S.CUST_CODE
          WHERE A.SITE_CODE = :p_site
          ORDER BY S.ASSET_CODE",
        [':p_site' => $site]
    ) ?: []);
}

/** The site's register assets that can be sold: not sold yet, plus $keep (the open sale's): [{value, label, book}]. */
function eppAslAssets(string $site, string $keep = ''): array
{
    $n = EPP_ASL_NUM;
    return array_map(fn($r) => [
        'value' => eppAslT($r['ASSET_CODE']),
        'label' => eppAslT($r['ASSET_CODE']) . (eppAslT($r['DESCR']) !== '' ? ' - ' . eppAslT($r['DESCR']) : ''),
        'book' => eppAslT($r['BOOK']),
    ], multiRec(
        "SELECT A.ASSET_CODE, A.DESCR, TO_CHAR(NVL(A.RESIDUAL_VALUE_COMP, 0), {$n}) AS BOOK
           FROM BCS_ASSET_REGISTER A
          WHERE A.SITE_CODE = :p_site
            AND (A.ASSET_CODE = :p_keep OR NOT EXISTS (SELECT 1 FROM BCS_ASSET_SALES S WHERE S.ASSET_CODE = A.ASSET_CODE))
          ORDER BY A.ASSET_CODE",
        [':p_site' => $site, ':p_keep' => $keep]
    ) ?: []);
}

/** One sale, as the form shows it, or null. */
function eppAslRow(string $id): ?array
{
    if (!ctype_digit($id)) {
        return null;
    }
    $n = EPP_ASL_NUM;
    $num = fn($c) => "TO_CHAR(S.{$c}, {$n}) AS {$c}";
    $r = multiRec(
        "SELECT TO_CHAR(S.ID) AS ID, S.TRAN_ID, TO_CHAR(S.TRAN_DATE, 'YYYY-MM-DD') AS TRAN_DATE, S.ASSET_CODE,
                TRIM(S.CUST_CODE) AS CUST_CODE, TRIM(S.CUST_CODE) || ' - ' || C.CUST_NAME AS CUST_TEXT,
                TRIM(S.TAX_CHAP) AS TAX_CHAP, TRIM(S.TAX_CLASS) AS TAX_CLASS, TRIM(S.TAX_ENV) AS TAX_ENV,
                {$num('SALE_AMT')}, {$num('TAX_AMT')}, {$num('TOTAL_AMT')}, {$num('AMOUNT_PROFIT')}, {$num('AMOUNT_LOSS')},
                TRIM(S.ACCT_CODE_PL) AS ACCT_CODE_PL, TRIM(S.CCTR_CODE_PL) AS CCTR_CODE_PL,
                TRIM(S.ACCT_CODE_LOSS) AS ACCT_CODE_LOSS, TRIM(S.CCTR_CODE_LOSS) AS CCTR_CODE_LOSS,
                TRIM(S.CONFIRMED) AS CONFIRMED, A.SITE_CODE, TO_CHAR(NVL(A.RESIDUAL_VALUE_COMP, 0), {$n}) AS BOOK
           FROM BCS_ASSET_SALES S
           JOIN BCS_ASSET_REGISTER A ON A.ASSET_CODE = S.ASSET_CODE
           LEFT JOIN BCS_CUSTOMER C ON C.CUST_CODE = S.CUST_CODE
          WHERE S.ID = TO_NUMBER(:p_id)",
        [':p_id' => $id]
    );
    if (empty($r)) {
        return null;
    }
    $t = fn($c) => eppAslT($r[0][$c] ?? '');
    return [
        'id' => $t('ID'), 'tranId' => $t('TRAN_ID'), 'date' => $t('TRAN_DATE'), 'code' => $t('ASSET_CODE'),
        'cust' => $t('CUST_CODE'), 'custText' => $t('CUST_TEXT'), 'chap' => $t('TAX_CHAP'), 'class' => $t('TAX_CLASS'),
        'env' => $t('TAX_ENV'), 'sale' => $t('SALE_AMT'), 'tax' => $t('TAX_AMT'), 'total' => $t('TOTAL_AMT'),
        'profit' => $t('AMOUNT_PROFIT'), 'loss' => $t('AMOUNT_LOSS'), 'acctPl' => $t('ACCT_CODE_PL'),
        'cctrPl' => $t('CCTR_CODE_PL'), 'acctLoss' => $t('ACCT_CODE_LOSS'), 'cctrLoss' => $t('CCTR_CODE_LOSS'),
        'confirmed' => $t('CONFIRMED'), 'site' => $t('SITE_CODE'), 'book' => $t('BOOK'),
    ];
}

/** The page's data. $sale: the open one (or null, a new one). */
function eppAslLoad(string $site, ?array $sale, bool $canEdit): array
{
    $env = $sale ? eppAslEnvs($sale['chap'], $sale['class']) : [];
    return [
        'list'    => eppAslList($site),
        'sale'    => $sale,
        'assets'  => eppAslAssets($site, $sale['code'] ?? ''),
        'envs'    => $env,
        'canEdit' => $canEdit,
    ] + eppAslLists();
}

/** The tax environments set up for a chapter + class: [{value, label}] (none without both). */
function eppAslEnvs(string $chap, string $class): array
{
    if ($chap === '' || $class === '') {
        return [];
    }
    return eppAslOptions(
        "SELECT DISTINCT E.TAX_ENV AS V, E.TAX_ENV || ' - ' || E.DESCR AS D
           FROM BCS_TAX_ENVIRONMENTS E JOIN BCS_TAX_ENV_STATE S ON S.TAX_ENV = E.TAX_ENV
          WHERE S.TAX_CHAP = :p_chap AND S.TAX_CLASS = :p_class AND E.STATUS = 'A'
          ORDER BY 1",
        [':p_chap' => $chap, ':p_class' => $class]
    );
}

/** The asset of the site: {item, book} or null. */
function eppAslAsset(string $code, string $site): ?array
{
    $r = multiRec(
        "SELECT ITEM_CODE, TO_CHAR(NVL(RESIDUAL_VALUE_COMP, 0), " . EPP_ASL_NUM . ") AS BOOK
           FROM BCS_ASSET_REGISTER WHERE ASSET_CODE = :p_code AND SITE_CODE = :p_site",
        [':p_code' => $code, ':p_site' => $site]
    )[0] ?? null;
    return $r ? ['item' => eppAslT($r['ITEM_CODE']), 'book' => eppAslT($r['BOOK'])] : null;
}

/** The customer: {curr, ar, class (at the site, else the customer's)} or null. */
function eppAslCustomer(string $cust, string $site): ?array
{
    $r = multiRec(
        "SELECT TRIM(C.CURR_CODE) AS CURR_CODE, TRIM(C.ACCT_CODE_AR) AS ACCT_CODE_AR,
                TRIM(NVL((SELECT SC.TAX_CLASS FROM BCS_SITE_CUSTOMER SC WHERE SC.CUST_CODE = C.CUST_CODE AND SC.SITE_CODE = :p_site),
                         C.TAX_CLASS)) AS TAX_CLASS
           FROM BCS_CUSTOMER C WHERE C.CUST_CODE = :p_cust",
        [':p_site' => $site, ':p_cust' => $cust]
    )[0] ?? null;
    return $r ? ['curr' => eppAslT($r['CURR_CODE']), 'ar' => eppAslT($r['ACCT_CODE_AR']), 'class' => eppAslT($r['TAX_CLASS'])] : null;
}

/** The item's tax chapter: its site item's, else the item's. */
function eppAslChapter(string $item, string $site): string
{
    return eppAslT(multiRec(
        "SELECT TRIM(NVL(B.TAX_CHAP, A.TAX_CHAP)) AS C
           FROM BCS_ITEM A LEFT JOIN BCS_SITE_ITEMS B ON B.ITEM_CODE = A.ITEM_CODE AND B.SITE_CODE = :p_site
          WHERE A.ITEM_CODE = :p_item",
        [':p_site' => $site, ':p_item' => $item]
    )[0]['C'] ?? '');
}

/**
 * utility_proc.get_tax for the sale (qty 1, rate = the sale amount): the tax as text. Writes BCS_TAX_TRAN rows of
 * $tranId / FASALE (the caller clears the old ones, or rolls back for a preview).
 */
function eppAslGetTax(string $tranId, string $date, string $item, string $chap, string $class, string $env, string $amount, string $empCode, ?string $taxOn): string
{
    $b = [
        ':p_tran' => $tranId, ':p_date' => $date, ':p_item' => $item, ':p_ref' => EPP_ASL_REF,
        ':p_chap' => $chap, ':p_class' => $class, ':p_env' => $env, ':p_amt' => $amount,
        ':p_user' => eppAcBy($empCode), ':p_on' => $taxOn, ':o_ret' => '', ':o_tax' => '',
    ];
    eppTaskExec(
        "DECLARE vtax NUMBER; vamt NUMBER; vedit VARCHAR2(10); vret NUMBER;
         BEGIN
           utility_proc.get_tax(:p_tran, TO_DATE(:p_date, 'YYYY-MM-DD'), :p_item, :p_ref, :p_chap, :p_class, :p_env, 1,
                                TO_NUMBER(:p_amt, '999999999999999D99', 'NLS_NUMERIC_CHARACTERS=''.,'''), NULL,
                                :p_user, :p_on, vtax, vamt, vedit, vret);
           :o_ret := TO_CHAR(vret);
           :o_tax := TO_CHAR(ROUND(NVL(vtax, 0), 2), 'FM99999999999990.00', 'NLS_NUMERIC_CHARACTERS=''.,''');
         END;",
        $b,
        [':o_ret', ':o_tax']
    );
    if ((string)$b[':o_ret'] === '-1') {
        throw new RuntimeException("get_tax failed for {$tranId} / {$env}");
    }
    return (string)$b[':o_tax'] ?: '0.00';
}

/**
 * What the form shows for the picks so far: {chap, class, envs, env, book, tax, total, profit, loss}. The tax is worked
 * out and rolled back (nothing kept). $in: code, cust, env, sale, date; $tranId: the open sale's (else a dummy).
 */
function eppAslCalc(array $in, string $site, string $empCode, string $tranId = ''): array
{
    $v = fn($k) => eppAslT($in[$k] ?? '');
    $asset = $v('code') !== '' ? eppAslAsset($v('code'), $site) : null;
    $cust = $v('cust') !== '' ? eppAslCustomer($v('cust'), $site) : null;
    $chap = $asset ? eppAslChapter($asset['item'], $site) : '';
    $class = $cust['class'] ?? '';
    $envs = eppAslEnvs($chap, $class);
    $ids = array_column($envs, 'value');
    $env = in_array($v('env'), $ids, true) ? $v('env') : ($ids[0] ?? '');
    $sale = preg_match(EPP_ASL_AMOUNT_RE, $v('sale')) ? $v('sale') : '0';
    $date = eppTsDate($v('date')) ?: date('Y-m-d');

    $tax = '0.00';
    if ($asset && $env !== '' && (float)$sale > 0) {
        $none = [];
        eppTaskExec("SAVEPOINT EPP_ASL_TAX", $none);
        try {
            $tax = eppAslGetTax($tranId !== '' ? $tranId : 'ASLPREVIEW', $date, $asset['item'], $chap, $class, $env, $sale, $empCode, null);
        } finally {
            eppTaskExec("ROLLBACK TO SAVEPOINT EPP_ASL_TAX", $none);
        }
    }
    return ['chap' => $chap, 'class' => $class, 'envs' => $envs, 'env' => $env, 'book' => $asset['book'] ?? ''] + eppAslSums($sale, $tax, $asset['book'] ?? '0');
}

/** {tax, total, profit, loss} as text: Total = Sale + Tax; Profit / Loss = Sale against the book value. */
function eppAslSums(string $sale, string $tax, string $book): array
{
    $diff = round((float)$sale - (float)$book, 2);
    $f = fn($x) => number_format($x, 2, '.', '');
    return [
        'tax' => $f((float)$tax), 'total' => $f(round((float)$sale + (float)$tax, 2)),
        'profit' => $f(max($diff, 0)), 'loss' => $f(max(-$diff, 0)),
    ];
}

/**
 * Saves a new sale ($sale null) or the open one; returns its ID. The caller holds the table lock (one sale per asset)
 * and commits. Field errors: code, cust, date, env, sale, acctPl, cctrPl, acctLoss, cctrLoss.
 */
function eppAslSave(?array $sale, array $in, string $site, string $empCode): string
{
    $v = fn($k) => eppAslT($in[$k] ?? '');
    $errors = [];
    $lists = eppAslLists();
    $inList = fn($val, $list) => in_array($val, array_column($lists[$list], 'value'), true)
        || ($sale && in_array($val, [$sale['acctPl'], $sale['cctrPl'], $sale['acctLoss'], $sale['cctrLoss']], true));

    $asset = null;
    if ($v('code') === '') {
        $errors['code'] = "Please select the asset.";
    } elseif (!($asset = eppAslAsset($v('code'), $site))) {
        $errors['code'] = "This asset isn't in your site's asset register.";
    } elseif (multiRec(
        "SELECT 1 AS X FROM BCS_ASSET_SALES WHERE ASSET_CODE = :p_code AND ID <> NVL(TO_NUMBER(:p_id), -1) AND ROWNUM = 1",
        [':p_code' => $v('code'), ':p_id' => $sale['id'] ?? '']
    )) {
        $errors['code'] = "This asset is already sold.";
    }
    $cust = null;
    if ($v('cust') === '') {
        $errors['cust'] = "Please select the customer.";
    } elseif (!($cust = eppAslCustomer($v('cust'), $site))) {
        $errors['cust'] = "Please select a customer from the list.";
    } elseif ($cust['curr'] === '') {
        $errors['cust'] = "This customer has no currency set up.";
    }
    $date = eppTsDate($v('date'));
    if (!$date) {
        $errors['date'] = $date === false ? "Please enter a valid date." : "Please enter the date.";
    }
    if ($v('sale') === '') {
        $errors['sale'] = "Please enter the sale amount.";
    } elseif (!preg_match(EPP_ASL_AMOUNT_RE, $v('sale'))) {
        $errors['sale'] = "Please enter the sale amount as an amount of 0 or more (2 decimals).";
    }
    foreach (['acctPl' => ['accounts', 'Profit A/c', true], 'acctLoss' => ['accounts', 'Loss A/c', true],
              'cctrPl' => ['costCentres', 'profit cost centre', false], 'cctrLoss' => ['costCentres', 'loss cost centre', false]] as $k => [$list, $what, $req]) {
        if ($v($k) === '') {
            if ($req) {
                $errors[$k] = "Please select the {$what}.";
            }
        } elseif (!$inList($v($k), $list)) {
            $errors[$k] = "Please select the {$what} from the list.";
        }
    }
    $chap = $asset ? eppAslChapter($asset['item'], $site) : '';
    $class = $cust['class'] ?? '';
    $envs = array_column(eppAslEnvs($chap, $class), 'value');
    if ($v('env') !== '' && !in_array($v('env'), $envs, true)) {
        $errors['env'] = "Please select a tax environment from the list.";
    }
    if ($errors) {
        eppAslFail(reset($errors), $errors);
    }

    $tranId = $sale['tranId'] ?? '';
    if ($tranId === '') {
        $tranId = eppAslT(multiRec(
            "SELECT TO_CHAR(NVL(MAX(CASE WHEN REGEXP_LIKE(TRIM(TRAN_ID), '^[0-9]+$') THEN TO_NUMBER(TRIM(TRAN_ID)) END), 0) + 1) AS T
               FROM BCS_ASSET_SALES"
        )[0]['T'] ?? '');
        if ($tranId === '') {
            eppAslFail("The sale number couldn't be made. Please try again.", [], 500);
        }
    }
    $rate = eppAslT(multiRec(
        "SELECT TO_CHAR(NVL(STD_EXCHRT, 1), 'FM9999990.0999') AS R FROM BCS_CURRENCY WHERE CURR_CODE = :p_curr",
        [':p_curr' => $cust['curr']]
    )[0]['R'] ?? '') ?: '1';

    // The sale's tax rows are made again: clear the old ones (also left by an earlier failed save), then get_tax.
    $clear = [':p_tran' => $tranId, ':p_ref' => EPP_ASL_REF];
    eppTaskExec("DELETE FROM BCS_TAX_TRAN WHERE TRAN_ID = :p_tran AND TRAN_REF = :p_ref", $clear);
    $env = $v('env');
    $tax = $env !== '' && (float)$v('sale') > 0
        ? eppAslGetTax($tranId, $date, $asset['item'], $chap, $class, $env, $v('sale'), $empCode, $tranId)
        : '0.00';
    $sums = eppAslSums($v('sale'), $tax, $asset['book']);

    $nul = fn($x) => $x === '' ? null : $x;
    $b = [
        ':p_tran' => $tranId, ':p_date' => $date, ':p_code' => $v('code'), ':p_cust' => $v('cust'), ':p_curr' => $cust['curr'],
        ':p_rate' => $rate, ':p_sale' => $v('sale'), ':p_tax' => $sums['tax'], ':p_total' => $sums['total'],
        ':p_class' => $nul($class), ':p_chap' => $nul($chap), ':p_env' => $nul($env), ':p_ar' => $nul($cust['ar']),
        ':p_apl' => $v('acctPl'), ':p_cpl' => $nul($v('cctrPl')), ':p_aloss' => $v('acctLoss'), ':p_closs' => $nul($v('cctrLoss')),
        ':p_profit' => $sums['profit'], ':p_loss' => $sums['loss'], ':p_by' => eppAcBy($empCode),
    ];
    $set = [
        'TRAN_ID' => ':p_tran', 'TRAN_DATE' => "TO_DATE(:p_date, 'YYYY-MM-DD')", 'TRAN_TYPE' => "'C'", 'ASSET_CODE' => ':p_code',
        'CUST_CODE' => ':p_cust', 'CURR_CODE' => ':p_curr', 'EXCH_RATE' => "TO_NUMBER(:p_rate, '9999990D9999', 'NLS_NUMERIC_CHARACTERS=''.,''')",
        'SALE_AMT' => 'TO_NUMBER(:p_sale)', 'TAX_AMT' => 'TO_NUMBER(:p_tax)', 'TOTAL_AMT' => 'TO_NUMBER(:p_total)',
        'TAX_CLASS' => ':p_class', 'TAX_CHAP' => ':p_chap', 'TAX_ENV' => ':p_env', 'ACCT_CODE_AR' => ':p_ar',
        'ACCT_CODE_PL' => ':p_apl', 'CCTR_CODE_PL' => ':p_cpl', 'ACCT_CODE_LOSS' => ':p_aloss', 'CCTR_CODE_LOSS' => ':p_closs',
        'AMOUNT_PROFIT' => 'TO_NUMBER(:p_profit)', 'AMOUNT_LOSS' => 'TO_NUMBER(:p_loss)', 'CONFIRMED' => "'N'",
        'CHG_ON' => 'SYSDATE', 'CHG_BY' => ':p_by',
    ];
    // SITE_CODE isn't in the columns seen so far (1-18) nor in the old save: written only when the table has it.
    if (isset((eppAcSizes(['BCS_ASSET_SALES'])['BCS_ASSET_SALES'] ?? [])['SITE_CODE'])) {
        $set['SITE_CODE'] = ':p_site';
        $b[':p_site'] = $site;
    }

    if ($sale) {
        $b[':p_id'] = $sale['id'];
        eppTaskExec(
            "UPDATE BCS_ASSET_SALES
                SET " . implode(', ', array_map(fn($c, $x) => "{$c} = {$x}", array_keys($set), $set)) . "
              WHERE ID = TO_NUMBER(:p_id)",
            $b
        );
        return $sale['id'];
    }
    $b[':p_new'] = '';
    eppTaskExec(
        "INSERT INTO BCS_ASSET_SALES (" . implode(', ', array_keys($set)) . ")
         VALUES (" . implode(', ', $set) . ")
         RETURNING TO_CHAR(ID) INTO :p_new",
        $b,
        [':p_new']
    );
    $id = (string)$b[':p_new'];
    if ($id === '') {
        eppAslFail("The sale was not saved (no ID came back). Please contact IT.", [], 500);
    }
    return $id;
}

<?php
/*
 * EPP > QA > Masters > QC Item Specs (old qc_spec_item.php / qc_spec_item_sv.php / qc_spec_item_details.php, "Item
 * Specification"): the tests of an item for the chosen company. QC Order lists them (by SPEC_SEQ) as the tests to enter.
 *
 *   BCS_QC_SPEC_ITEM          one per item and company: ITEM_CODE, SPEC_REF (= the item code), SITE_CODE (the primary key),
 *                             ID (trigger), CHG_ON / CHG_BY. QC Order needs it to show the item's tests.
 *   BCS_QC_SPEC_ITEM_DETAILS  the tests: ITEM_CODE, SPEC_REF, SPEC_CODE (BCS_QUALITY_SPECS), EXPCT_RESULT (1000), SPEC_SEQ
 *                             (5,2), SITE_CODE. No key: some items have the same test twice.
 *
 * As the old page: pick a company item; add the tests of Authorized QC tables (the table's expected result; tests the item
 * already has are skipped) or one Authorized specification (its expected result, which may be changed); change the sequence
 * and expected results; remove a test. Saved straight away: there is no authorization task.
 *
 * Not carried over from the old page:
 * - an item can have a test once: saving keeps the first of a repeated test (the old save made more of them, as it deleted
 *   only the SPEC_REF = item rows and inserted them all again);
 * - each row keeps its SPEC_REF; a test added gets the next sequence number (the old page left it empty);
 * - the header row (BCS_QC_SPEC_ITEM) is added with any change when missing, and its CHG_ON / CHG_BY are set;
 * - rows without a company (SITE_CODE null) are not shown, as before.
 */

require_once __DIR__ . "/../item/itemCommon.php"; // eppItemAccess; eppTaskFlow (eppTaskSite)
require_once __DIR__ . "/../vendor/vendorCommon.php"; // eppVndSizes

const EPP_QSI_PROC = 'qc_spec_item.php';
const EPP_QSI_SCREEN = 'QC Item Specs';

function eppQsiAccess(string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, EPP_QSI_PROC, EPP_QSI_SCREEN, null, $needEdit);
}

function eppQsiT($v): string
{
    return trim(preg_replace('/\s+/u', ' ', (string)($v ?? '')));
}

/** The chosen company, or stops. */
function eppQsiSite(): string
{
    $site = eppTaskSite();
    if ($site === '') {
        apiResponse(false, "Please choose the EPP year and company first.", null, 400);
    }
    return $site;
}

function eppQsiSizes(): array
{
    $n = eppVndSizes(['BCS_QC_SPEC_ITEM_DETAILS'])['BCS_QC_SPEC_ITEM_DETAILS']['EXPCT_RESULT'] ?? null;
    return ['expected' => is_int($n) && $n > 0 ? $n : 1000];
}

/** A sequence for SPEC_SEQ NUMBER(5,2): up to 3 digits and 2 decimals; '' when not one. */
function eppQsiSeq($v): string
{
    $v = trim((string)$v);
    return preg_match('/^\d{1,3}(\.\d{1,2})?$/', $v) ? $v : '';
}

/** "1", "1.5" for a stored sequence. */
function eppQsiSeqText($v): string
{
    if ($v === null || trim((string)$v) === '') {
        return '';
    }
    $s = rtrim(rtrim(number_format((float)$v, 2, '.', ''), '0'), '.');
    return $s === '' ? '0' : $s;
}

/** The company's items with tests (or a header row): [{ code, descr, specs, changedOn / By / Key }], by item code. */
function eppQsiList(string $site): array
{
    return array_map(fn($r) => [
        'code'       => eppQsiT($r['ITEM_CODE']),
        'descr'      => eppQsiT($r['DESCR']),
        'specs'      => (int)$r['N'],
        'changedOn'  => eppQsiT($r['CHG_TXT']),
        'changedBy'  => eppQsiT($r['BY_NAME']),
        'changedKey' => eppQsiT($r['CHG_KEY']),
    ], multiRec(
        "SELECT X.ITEM_CODE, I.DESCR, NVL(D.N, 0) AS N, TO_CHAR(H.CHG_ON, 'DD-Mon-YYYY HH:MI AM') AS CHG_TXT,
                TO_CHAR(H.CHG_ON, 'YYYYMMDDHH24MISS') AS CHG_KEY, NVL(GET_EMP_NAME(H.CHG_BY), H.CHG_BY) AS BY_NAME
           FROM (SELECT ITEM_CODE FROM BCS_QC_SPEC_ITEM_DETAILS WHERE SITE_CODE = :p_site
                 UNION SELECT ITEM_CODE FROM BCS_QC_SPEC_ITEM WHERE SITE_CODE = :p_site) X
           LEFT JOIN BCS_ITEM I ON I.ITEM_CODE = X.ITEM_CODE
           LEFT JOIN (SELECT ITEM_CODE, COUNT(DISTINCT SPEC_CODE) AS N FROM BCS_QC_SPEC_ITEM_DETAILS WHERE SITE_CODE = :p_site
                       GROUP BY ITEM_CODE) D ON D.ITEM_CODE = X.ITEM_CODE
           LEFT JOIN (SELECT ITEM_CODE, MAX(CHG_ON) AS CHG_ON, MAX(CHG_BY) KEEP (DENSE_RANK LAST ORDER BY CHG_ON NULLS FIRST) AS CHG_BY
                        FROM BCS_QC_SPEC_ITEM WHERE SITE_CODE = :p_site GROUP BY ITEM_CODE) H ON H.ITEM_CODE = X.ITEM_CODE
          ORDER BY X.ITEM_CODE",
        [':p_site' => $site]
    ) ?: []);
}

/** The company's items with no tests yet, matching $q: [{ value, label, descr }], at most 50. */
function eppQsiNewItems(string $site, string $q): array
{
    $q = mb_strtoupper(trim($q));
    $b = [':p_site' => $site, ':p_q' => '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%', ':p_code' => $q];
    return array_map(fn($r) => [
        'value' => eppQsiT($r['ITEM_CODE']),
        'label' => eppQsiT($r['ITEM_CODE']) . ' - ' . eppQsiT($r['DESCR']),
        'descr' => eppQsiT($r['DESCR']),
    ], multiRec(
        "SELECT ITEM_CODE, DESCR FROM (
            SELECT DISTINCT I.ITEM_CODE, I.DESCR FROM BCS_ITEM I
              JOIN BCS_SITE_ITEMS S ON S.ITEM_CODE = I.ITEM_CODE AND S.SITE_CODE = :p_site
             WHERE NOT EXISTS (SELECT 1 FROM BCS_QC_SPEC_ITEM_DETAILS D WHERE D.SITE_CODE = :p_site AND D.ITEM_CODE = I.ITEM_CODE)
               AND NOT EXISTS (SELECT 1 FROM BCS_QC_SPEC_ITEM H WHERE H.SITE_CODE = :p_site AND H.ITEM_CODE = I.ITEM_CODE)
               AND (:p_q = '%%' OR I.ITEM_CODE LIKE :p_q ESCAPE '\\' OR UPPER(I.DESCR) LIKE :p_q ESCAPE '\\')
             ORDER BY CASE WHEN I.ITEM_CODE = :p_code THEN 0 ELSE 1 END, I.DESCR, I.ITEM_CODE
         ) WHERE ROWNUM <= 50",
        $b
    ) ?: []);
}

/** The company item, or null: { code, descr }. */
function eppQsiItem(string $site, string $code): ?array
{
    if ($code === '' || mb_strlen($code) > 10) {
        return null;
    }
    $r = multiRec(
        "SELECT I.ITEM_CODE, I.DESCR FROM BCS_ITEM I JOIN BCS_SITE_ITEMS S ON S.ITEM_CODE = I.ITEM_CODE AND S.SITE_CODE = :p_site
          WHERE I.ITEM_CODE = :p_code AND ROWNUM = 1",
        [':p_site' => $site, ':p_code' => $code]
    )[0] ?? null;
    return $r ? ['code' => eppQsiT($r['ITEM_CODE']), 'descr' => eppQsiT($r['DESCR'])] : null;
}

/**
 * The item's tests for the company, a repeated test once (the first by sequence): [{ specCode, descr, expected, seq, ref }].
 * As the old page, when none has a sequence they are numbered 1, 2, ...; otherwise one without gets the next number.
 */
function eppQsiSpecs(string $site, string $item): array
{
    $rows = [];
    foreach (multiRec(
        "SELECT TRIM(D.SPEC_CODE) AS SPEC_CODE, D.SPEC_REF, D.EXPCT_RESULT, TO_CHAR(D.SPEC_SEQ, 'FM990D00', 'NLS_NUMERIC_CHARACTERS=''.,''') AS SEQ,
                (SELECT MAX(S.SPEC_DESCR) FROM BCS_QUALITY_SPECS S WHERE TRIM(S.SPEC_CODE) = TRIM(D.SPEC_CODE)) AS DESCR
           FROM BCS_QC_SPEC_ITEM_DETAILS D
          WHERE D.ITEM_CODE = :p_item AND D.SITE_CODE = :p_site
          ORDER BY D.SPEC_SEQ NULLS LAST, D.SPEC_CODE",
        [':p_item' => $item, ':p_site' => $site]
    ) ?: [] as $d) {
        $code = (string)$d['SPEC_CODE'];
        $rows[$code] ??= [
            'specCode' => $code,
            'descr'    => eppQsiT($d['DESCR']),
            'expected' => (string)($d['EXPCT_RESULT'] ?? ''),
            'seq'      => eppQsiSeqText($d['SEQ']),
            'ref'      => eppQsiT($d['SPEC_REF']) ?: $item,
        ];
    }
    $max = 0.0;
    foreach ($rows as $r) {
        if ($r['seq'] !== '') {
            $max = max($max, (float)$r['seq']);
        }
    }
    foreach ($rows as $k => $r) {
        if ($r['seq'] === '') {
            $max = floor($max) + 1;
            $rows[$k]['seq'] = eppQsiSeqText($max);
        }
    }
    return array_values($rows);
}

/** Authorized QC tables: [{ value, label }]. */
function eppQsiTableOptions(): array
{
    return array_map(fn($r) => [
        'value' => eppQsiT($r['QC_TABLE']),
        'label' => eppQsiT($r['QC_TABLE']) . ' - ' . eppQsiT($r['TABLE_DESCR']),
    ], multiRec("SELECT QC_TABLE, TABLE_DESCR FROM BCS_QC_TABLES WHERE STATUS = 'A' ORDER BY QC_TABLE") ?: []);
}

/** Authorized specifications the item doesn't have: [{ value, label, expected }]. */
function eppQsiSpecOptions(array $have): array
{
    $have = array_flip(array_column($have, 'specCode'));
    $out = [];
    foreach (multiRec("SELECT TRIM(SPEC_CODE) AS SPEC_CODE, SPEC_DESCR, EXPECTED_RESULT FROM BCS_QUALITY_SPECS WHERE STATUS = 'A' ORDER BY SPEC_CODE") ?: [] as $s) {
        $code = (string)$s['SPEC_CODE'];
        if ($code !== '' && !isset($have[$code])) {
            $out[] = ['value' => $code, 'label' => $code . ' - ' . eppQsiT($s['SPEC_DESCR']), 'expected' => (string)($s['EXPECTED_RESULT'] ?? '')];
        }
    }
    return $out;
}

/** The item for the page. */
function eppQsiLoad(string $site, array $item, bool $canEdit): array
{
    $specs = eppQsiSpecs($site, $item['code']);
    $head = multiRec(
        "SELECT * FROM (SELECT TO_CHAR(CHG_ON, 'DD-Mon-YYYY HH:MI AM') AS CHG_TXT, NVL(GET_EMP_NAME(CHG_BY), CHG_BY) AS BY_NAME
                          FROM BCS_QC_SPEC_ITEM WHERE ITEM_CODE = :p_item AND SITE_CODE = :p_site ORDER BY CHG_ON DESC NULLS LAST)
          WHERE ROWNUM = 1",
        [':p_item' => $item['code'], ':p_site' => $site]
    )[0] ?? null;
    return [
        'item'      => $item + ['hasHeader' => (bool)$head, 'changedOn' => eppQsiT($head['CHG_TXT'] ?? ''), 'changedBy' => eppQsiT($head['BY_NAME'] ?? '')],
        'specs'     => $specs,
        'specOpts'  => $canEdit ? eppQsiSpecOptions($specs) : [],
        'tableOpts' => $canEdit ? eppQsiTableOptions() : [],
    ];
}

/** Adds the header row when the item has none for the company, and marks it changed. */
function eppQsiTouch(string $site, string $item, string $empCode): void
{
    $by = mb_substr(mb_strtoupper($empCode), 0, 10);
    $b = [':p_by' => $by, ':p_item' => $item, ':p_site' => $site];
    if (eppTaskExec("UPDATE BCS_QC_SPEC_ITEM SET CHG_ON = SYSDATE, CHG_BY = :p_by WHERE ITEM_CODE = :p_item AND SITE_CODE = :p_site", $b) === 0) {
        $b = [':p_item' => $item, ':p_by' => $by, ':p_site' => $site];
        eppTaskExec(
            "INSERT INTO BCS_QC_SPEC_ITEM (ITEM_CODE, SPEC_REF, CHG_ON, CHG_BY, SITE_CODE) VALUES (:p_item, :p_item, SYSDATE, :p_by, :p_site)",
            $b
        );
    }
}

/** Inserts one test. */
function eppQsiInsert(string $site, string $item, string $ref, string $spec, string $expected, string $seq): void
{
    $b = [':p_item' => $item, ':p_ref' => $ref, ':p_spec' => $spec, ':p_exp' => $expected === '' ? null : $expected, ':p_site' => $site, ':p_seq' => $seq];
    eppTaskExec(
        "INSERT INTO BCS_QC_SPEC_ITEM_DETAILS (ITEM_CODE, SPEC_REF, SPEC_CODE, EXPCT_RESULT, SITE_CODE, SPEC_SEQ)
         VALUES (:p_item, :p_ref, :p_spec, :p_exp, :p_site, " . eppItemNumSql(':p_seq') . ")",
        $b
    );
}

/** The next sequence after the item's tests. */
function eppQsiNextSeq(array $specs): float
{
    $max = 0.0;
    foreach ($specs as $s) {
        $max = max($max, (float)$s['seq']);
    }
    return floor($max) + 1;
}

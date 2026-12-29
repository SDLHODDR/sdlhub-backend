<?php
/*
 * EPP > Sales > Pricelist > Pricelist (old pricelist.php / pricelist_sv.php; no task): a company's pricelist as on a
 * date, and the rate of each of the company's packs on it.
 *
 *   BCS_PRICELIST       PRICELIST_ID (made by the database), COMP_ID, ASON_DATE, CHG_ON, CHG_BY
 *   BCS_PRICELIST_DET   ID (made by the database), PRICELIST_ID, PACK_ID, AMOUNT, CHG_ON, CHG_BY: one row per pack
 *   The company's packs: BCS_PRICE_COMP_PACK (COMP_ID -> PROD_CODE) -> BCS_PRICE_PROD (PROD_CODE -> PROD_ID, CAT_ID)
 *   -> BCS_PRICE_PACK (PROD_ID -> PACK_ID, PACK_CODE, PACK_NAME); the category from BCS_PRICE_CATEGORY.
 *
 * As the old page: Company + Pricelist Date, then the Pricing tab with a rate per pack. The old page saved a rate as
 * soon as it was typed; here the changed rates are saved together. Not carried over: its picker opened nothing (it sent
 * the wrong field); a second pricelist of the same company and date (refused here); a cleared rate stayed saved (here
 * it is removed); the company could be changed after rates were saved for its packs (here only while it has none).
 */

require_once __DIR__ . "/../item/itemCommon.php"; // eppItemAccess, eppItemNumSql; eppTaskFlow
require_once __DIR__ . "/../vendor/vendorCommon.php"; // eppVndSizes
require_once __DIR__ . "/../purchase/poCommon.php"; // eppPoNumText, eppPoOptions

const EPP_PRL_PROC = 'pricelist.php';
const EPP_PRL_SCREEN = 'Pricelist';

function eppPrlAccess(string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, EPP_PRL_PROC, EPP_PRL_SCREEN, null, $needEdit);
}

function eppPrlT($v): string
{
    return trim(preg_replace('/\s+/u', ' ', (string)($v ?? '')));
}

function eppPrlBy(string $empCode): string
{
    return mb_substr(mb_strtoupper($empCode), 0, 10);
}

/** "YYYY-MM-DD" when valid, else ''. */
function eppPrlDate($v): string
{
    $v = trim((string)$v);
    $d = DateTime::createFromFormat('!Y-m-d', $v);
    return $d && $d->format('Y-m-d') === $v ? $v : '';
}

function eppPrlNumSql(string $col): string
{
    return "TO_CHAR({$col}, 'TM9', 'NLS_NUMERIC_CHARACTERS=''.,''')";
}

/** The rate's digits: [whole digits, decimals], from BCS_PRICELIST_DET.AMOUNT (an unsized NUMBER: 12, 2). */
function eppPrlRateDigits(): array
{
    $s = eppVndSizes(['BCS_PRICELIST_DET'])['BCS_PRICELIST_DET']['AMOUNT'] ?? null;
    if (!is_array($s) || $s[0] <= 0) {
        return [12, 2];
    }
    return [max(1, $s[0] - max(0, $s[1])), max(0, $s[1])];
}

/** The price companies: [{value, label}]. */
function eppPrlCompanies(): array
{
    return eppPoOptions(
        "SELECT TO_CHAR(COMP_ID) AS V, TO_CHAR(COMP_ID) || ' - ' || COMP_NAME AS D FROM BCS_PRICE_COMP ORDER BY COMP_NAME"
    );
}

/** Every pricelist (picker + table view): [{id, compId, company, date, rates, packs, changedOn, changedBy, changedKey}]. */
function eppPrlList(): array
{
    return array_map(fn($r) => [
        'id'         => (string)$r['ID'],
        'compId'     => eppPrlT($r['COMP_ID']),
        'company'    => eppPrlT($r['COMP_NAME']),
        'date'       => (string)$r['DT'],
        'rates'      => (int)$r['RATES'],
        'packs'      => (int)$r['PACKS'],
        'changedOn'  => eppPrlT($r['CHG_TXT']),
        'changedBy'  => eppPrlT($r['BY_NAME']),
        'changedKey' => eppPrlT($r['CHG_KEY']),
    ], multiRec(
        "SELECT TO_CHAR(A.PRICELIST_ID) AS ID, TO_CHAR(A.COMP_ID) AS COMP_ID, B.COMP_NAME, TO_CHAR(A.ASON_DATE, 'YYYY-MM-DD') AS DT,
                (SELECT COUNT(1) FROM BCS_PRICELIST_DET D WHERE D.PRICELIST_ID = A.PRICELIST_ID AND D.AMOUNT IS NOT NULL) AS RATES,
                (SELECT COUNT(1) FROM BCS_PRICE_PACK P JOIN BCS_PRICE_PROD R ON R.PROD_ID = P.PROD_ID
                  WHERE R.PROD_CODE IN (SELECT M.PROD_CODE FROM BCS_PRICE_COMP_PACK M WHERE M.COMP_ID = A.COMP_ID)) AS PACKS,
                TO_CHAR(A.CHG_ON, 'DD-Mon-YYYY HH:MI AM') AS CHG_TXT, TO_CHAR(A.CHG_ON, 'YYYYMMDDHH24MISS') AS CHG_KEY,
                NVL(GET_EMP_NAME(A.CHG_BY), A.CHG_BY) AS BY_NAME
           FROM BCS_PRICELIST A LEFT JOIN BCS_PRICE_COMP B ON B.COMP_ID = A.COMP_ID
          ORDER BY B.COMP_NAME, A.ASON_DATE DESC"
    ) ?: []);
}

/** One pricelist's row (as eppPrlList), or null. */
function eppPrlRow(string $id): ?array
{
    if (!ctype_digit($id)) {
        return null;
    }
    foreach (eppPrlList() as $r) {
        if ($r['id'] === $id) {
            return $r;
        }
    }
    return null;
}

/** The company's packs with the pricelist's rates: [{packId, category, packCode, packName, rate}]. */
function eppPrlPacks(string $compId, string $id): array
{
    return array_map(fn($r) => [
        'packId'   => (string)$r['PACK_ID'],
        'category' => eppPrlT($r['CAT_DESCR']),
        'packCode' => eppPrlT($r['PACK_CODE']),
        'packName' => eppPrlT($r['PACK_NAME']),
        'rate'     => eppPoNumText($r['AMT']),
    ], multiRec(
        "SELECT TO_CHAR(P.PACK_ID) AS PACK_ID, P.PACK_CODE, P.PACK_NAME, C.CAT_DESCR,
                (SELECT " . eppPrlNumSql('MAX(D.AMOUNT)') . " FROM BCS_PRICELIST_DET D
                  WHERE D.PRICELIST_ID = TO_NUMBER(:p_id) AND D.PACK_ID = P.PACK_ID) AS AMT
           FROM BCS_PRICE_PACK P
           JOIN BCS_PRICE_PROD R ON R.PROD_ID = P.PROD_ID
           LEFT JOIN BCS_PRICE_CATEGORY C ON C.CAT_ID = R.CAT_ID
          WHERE R.PROD_CODE IN (SELECT M.PROD_CODE FROM BCS_PRICE_COMP_PACK M WHERE M.COMP_ID = :p_comp)
          ORDER BY C.CAT_DESCR, P.PACK_CODE",
        [':p_id' => $id, ':p_comp' => $compId]
    ) ?: []);
}

/** The page's data: {list, companies[, pricelist, packs]}. */
function eppPrlLoad(string $id = ''): array
{
    $out = ['list' => eppPrlList(), 'companies' => eppPrlCompanies(), 'rateDigits' => eppPrlRateDigits()];
    if ($id !== '') {
        $p = null;
        foreach ($out['list'] as $r) {
            if ($r['id'] === $id) {
                $p = $r;
            }
        }
        if (!$p) {
            apiResponse(false, "This pricelist wasn't found.", null, 404);
        }
        $out['pricelist'] = $p;
        $out['packs'] = eppPrlPacks($p['compId'], $id);
    }
    return $out;
}

/** Saves the pricelist (new when $id is ''); returns its id. Errors stop with a 400. */
function eppPrlSave(string $id, array $in, string $empCode): string
{
    $comp = eppPrlT($in['compId'] ?? '');
    $date = eppPrlDate($in['date'] ?? '');
    $e = [];
    if ($comp === '' || !in_array($comp, array_column(eppPrlCompanies(), 'value'), true)) {
        $e['compId'] = "Please select the company.";
    }
    if ($date === '') {
        $e['date'] = "Please select the pricelist date.";
    }
    $old = $id !== '' ? eppPrlRow($id) : null;
    if ($id !== '' && !$old) {
        apiResponse(false, "This pricelist wasn't found.", null, 404);
    }
    if ($old && !$e && $comp !== $old['compId'] && $old['rates'] > 0) {
        $e['compId'] = "The company can't be changed once rates are saved for its packs.";
    }
    if (!$e) {
        $dup = multiRec(
            "SELECT 1 AS OK FROM BCS_PRICELIST WHERE COMP_ID = :p_comp AND TRUNC(ASON_DATE) = TO_DATE(:p_dt, 'YYYY-MM-DD')
                AND PRICELIST_ID <> NVL(TO_NUMBER(:p_id), -1) AND ROWNUM = 1",
            [':p_comp' => $comp, ':p_dt' => $date, ':p_id' => $id === '' ? null : $id]
        );
        if (!empty($dup)) {
            $e['date'] = "This company already has a pricelist on this date.";
        }
    }
    if ($e) {
        apiResponse(false, reset($e), null, 400, $e);
    }
    if ($old) {
        $b = [':p_comp' => $comp, ':p_dt' => $date, ':p_by' => eppPrlBy($empCode), ':p_id' => $id];
        eppTaskExec(
            "UPDATE BCS_PRICELIST SET COMP_ID = :p_comp, ASON_DATE = TO_DATE(:p_dt, 'YYYY-MM-DD'), CHG_ON = SYSDATE, CHG_BY = :p_by
              WHERE PRICELIST_ID = TO_NUMBER(:p_id)",
            $b
        );
        return $id;
    }
    $b = [':p_comp' => $comp, ':p_dt' => $date, ':p_by' => eppPrlBy($empCode), ':p_new' => ''];
    eppTaskExec(
        "INSERT INTO BCS_PRICELIST (COMP_ID, ASON_DATE, CHG_ON, CHG_BY) VALUES (:p_comp, TO_DATE(:p_dt, 'YYYY-MM-DD'), SYSDATE, :p_by)
         RETURNING TO_CHAR(PRICELIST_ID) INTO :p_new",
        $b,
        [':p_new']
    );
    return (string)$b[':p_new'];
}

/**
 * Saves the changed rates: rates {packId: rate} ('' clears a saved rate). Only the company's packs; errors (per pack)
 * stop with a 400 and nothing saved. Returns how many changed.
 */
function eppPrlSaveRates(string $id, array $rates, string $empCode): int
{
    $p = eppPrlRow($id);
    if (!$p) {
        apiResponse(false, "This pricelist wasn't found.", null, 404);
    }
    $packs = [];
    foreach (eppPrlPacks($p['compId'], $id) as $k) {
        $packs[$k['packId']] = $k;
    }
    [$whole, $dec] = eppPrlRateDigits();
    $e = [];
    $todo = [];
    foreach ($rates as $packId => $raw) {
        $packId = (string)$packId;
        if (!isset($packs[$packId])) {
            apiResponse(false, "A pack isn't one of {$p['company']}'s packs. Please reload the page.", null, 400);
        }
        $v = trim(str_replace(',', '', (string)$raw));
        $re = '/^\d{1,' . $whole . '}' . ($dec > 0 ? '(\.\d{1,' . $dec . '})?' : '') . '$/';
        if ($v !== '' && !preg_match($re, $v)) {
            $e[$packId] = $dec > 0
                ? "Please enter a rate of 0 or more, with at most {$dec} decimals."
                : "Please enter a whole rate of 0 or more.";
            continue;
        }
        $was = $packs[$packId]['rate'];
        if ($v === '' ? $was === '' : ($was !== '' && abs((float)$was - (float)$v) < 0.000001)) {
            continue; // unchanged
        }
        $todo[$packId] = $v;
    }
    if ($e) {
        apiResponse(false, count($e) === 1 ? reset($e) : "Please correct the rates shown in red.", null, 400, $e);
    }
    $num = eppItemNumSql(':p_amt');
    foreach ($todo as $packId => $v) {
        if ($v === '') {
            $b = [':p_id' => $id, ':p_pack' => $packId];
            eppTaskExec("DELETE FROM BCS_PRICELIST_DET WHERE PRICELIST_ID = TO_NUMBER(:p_id) AND PACK_ID = TO_NUMBER(:p_pack)", $b);
            continue;
        }
        $b = [':p_amt' => $v, ':p_by' => eppPrlBy($empCode), ':p_id' => $id, ':p_pack' => $packId];
        $n = eppTaskExec(
            "UPDATE BCS_PRICELIST_DET SET AMOUNT = {$num}, CHG_ON = SYSDATE, CHG_BY = :p_by
              WHERE PRICELIST_ID = TO_NUMBER(:p_id) AND PACK_ID = TO_NUMBER(:p_pack)",
            $b
        );
        if ($n === 0) {
            $b = [':p_id' => $id, ':p_pack' => $packId, ':p_amt' => $v, ':p_by' => eppPrlBy($empCode)];
            eppTaskExec(
                "INSERT INTO BCS_PRICELIST_DET (PRICELIST_ID, PACK_ID, AMOUNT, CHG_ON, CHG_BY)
                 VALUES (TO_NUMBER(:p_id), TO_NUMBER(:p_pack), {$num}, SYSDATE, :p_by)",
                $b
            );
        }
    }
    if ($todo) {
        $b = [':p_by' => eppPrlBy($empCode), ':p_id' => $id];
        eppTaskExec("UPDATE BCS_PRICELIST SET CHG_ON = SYSDATE, CHG_BY = :p_by WHERE PRICELIST_ID = TO_NUMBER(:p_id)", $b);
    }
    return count($todo);
}

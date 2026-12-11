<?php
/*
 * EPP > Admin > Masters > AD Slabs (old ad_slabs.php): the slabs of an allowance / deduction
 * (BCS_AD_SLABS), each an effective period, a base-amount range and an amount.
 *
 * As the old page: only current slabs (no expiry date, or not yet expired) can be changed or
 * deleted; a new slab gets the next slab number of its AD code; the slab's AD_TYPE is the AD
 * code's. (The old page treated a slab without an expiry date as expired; here it is current.)
 *
 * Access: users with the page's screen.
 */

require_once __DIR__ . "/../vendor/vendorCommon.php";

const EPP_ADS_PROC = 'ad_slabs.php';
const EPP_ADS_TABLE = 'BCS_AD_SLABS';
// Form fields: name => [label, type, required]
const EPP_ADS_FIELDS = [
    'EFF_DATE'     => ['Effective Date', 'date', true],
    'EXP_DATE'     => ['Expiry Date', 'date', false],
    'AMOUNT'       => ['Amount', 'number', false],
    'MIN_BASE_AMT' => ['Minimum Base Amount', 'number', true],
    'MAX_BASE_AMT' => ['Maximum Base Amount', 'number', true],
];

/** 'edit' / 'view' (403 otherwise). */
function eppAdsAccess(string $empCode, bool $needEdit = false): string
{
    return eppVndAccess($empCode, EPP_ADS_PROC, EPP_ADS_PROC, 'AD slabs', $needEdit);
}

/** AD codes for the picker: [{code, label}]. */
function eppAdsCodes(): array
{
    return array_map(fn($r) => [
        'code'  => trim((string)$r['V']),
        'label' => trim((string)$r['V']) . ' - ' . trim((string)$r['D']),
    ], multiRec("SELECT AD_CODE AS V, DESCR AS D FROM BCS_ALLW_DEDN ORDER BY AD_CODE") ?: []);
}

/** The AD code's row (AD_CODE, DESCR, AD_TYPE, SLAB_OPTION); null when not found. */
function eppAdsCode(string $code): ?array
{
    return multiRec(
        "SELECT TRIM(AD_CODE) AS AD_CODE, DESCR, TRIM(AD_TYPE) AS AD_TYPE, TRIM(SLAB_OPTION) AS SLAB_OPTION
           FROM BCS_ALLW_DEDN WHERE TRIM(AD_CODE) = :p_code",
        [':p_code' => $code]
    )[0] ?? null;
}

/** Oracle gives .5 for 0.5. */
function eppAdsNum($value): string
{
    $value = trim((string)($value ?? ''));
    return str_starts_with($value, '.') ? "0{$value}" : $value;
}

/** The AD code with its slabs (newest first, as the old page); null when the code isn't found. */
function eppAdsGet(string $code): ?array
{
    $ad = eppAdsCode($code);
    if (!$ad) {
        return null;
    }
    $rows = multiRec(
        "SELECT TO_CHAR(ID) AS ID, TRIM(SLAB_NO) AS SLAB_NO,
                TO_CHAR(EFF_DATE, 'YYYY-MM-DD') AS EFF_DATE, TO_CHAR(EXP_DATE, 'YYYY-MM-DD') AS EXP_DATE,
                AMOUNT, MIN_BASE_AMT, MAX_BASE_AMT,
                CASE WHEN EXP_DATE IS NULL OR TRUNC(EXP_DATE) >= TRUNC(SYSDATE) THEN 1 ELSE 0 END AS CUR
           FROM " . EPP_ADS_TABLE . "
          WHERE TRIM(AD_CODE) = :p_code
          ORDER BY CASE WHEN REGEXP_LIKE(TRIM(SLAB_NO), '^[0-9]+$') THEN TO_NUMBER(TRIM(SLAB_NO)) END DESC NULLS LAST, EFF_DATE DESC",
        [':p_code' => $ad['AD_CODE']]
    ) ?: [];
    return [
        'code'       => $ad['AD_CODE'],
        'name'       => trim((string)$ad['DESCR']),
        'slabOption' => (string)$ad['SLAB_OPTION'],
        'rows'       => array_map(fn($r) => [
            'id'           => trim((string)$r['ID']),
            'slabNo'       => (string)$r['SLAB_NO'],
            'EFF_DATE'     => (string)$r['EFF_DATE'],
            'EXP_DATE'     => (string)($r['EXP_DATE'] ?? ''),
            'AMOUNT'       => eppAdsNum($r['AMOUNT']),
            'MIN_BASE_AMT' => eppAdsNum($r['MIN_BASE_AMT']),
            'MAX_BASE_AMT' => eppAdsNum($r['MAX_BASE_AMT']),
            'current'      => (int)$r['CUR'] === 1,
        ], $rows),
    ];
}

/** One slab of the AD code (with CUR: current); null when not found. */
function eppAdsSlab(string $code, string $id): ?array
{
    return multiRec(
        "SELECT TO_CHAR(ID) AS ID, CASE WHEN EXP_DATE IS NULL OR TRUNC(EXP_DATE) >= TRUNC(SYSDATE) THEN 1 ELSE 0 END AS CUR
           FROM " . EPP_ADS_TABLE . " WHERE ID = :p_id AND TRIM(AD_CODE) = :p_code",
        [':p_id' => $id, ':p_code' => $code]
    )[0] ?? null;
}

/**
 * Every slab of every AD code, for the table view (AD code, then newest slab first):
 * [{code (slab ID), adCode, adName, slabNo, EFF_DATE, EXP_DATE, AMOUNT, MIN_BASE_AMT, MAX_BASE_AMT, current}].
 */
function eppAdsAll(): array
{
    $rows = multiRec(
        "SELECT TO_CHAR(S.ID) AS ID, TRIM(S.AD_CODE) AS AD_CODE, A.DESCR AS AD_NAME, TRIM(S.SLAB_NO) AS SLAB_NO,
                TO_CHAR(S.EFF_DATE, 'YYYY-MM-DD') AS EFF_DATE, TO_CHAR(S.EXP_DATE, 'YYYY-MM-DD') AS EXP_DATE,
                S.AMOUNT, S.MIN_BASE_AMT, S.MAX_BASE_AMT,
                CASE WHEN S.EXP_DATE IS NULL OR TRUNC(S.EXP_DATE) >= TRUNC(SYSDATE) THEN 1 ELSE 0 END AS CUR
           FROM " . EPP_ADS_TABLE . " S LEFT JOIN BCS_ALLW_DEDN A ON TRIM(A.AD_CODE) = TRIM(S.AD_CODE)
          ORDER BY TRIM(S.AD_CODE),
                   CASE WHEN REGEXP_LIKE(TRIM(S.SLAB_NO), '^[0-9]+$') THEN TO_NUMBER(TRIM(S.SLAB_NO)) END DESC NULLS LAST,
                   S.EFF_DATE DESC"
    ) ?: [];
    return array_map(fn($r) => [
        'code'         => trim((string)$r['ID']),
        'adCode'       => (string)$r['AD_CODE'],
        'adName'       => trim((string)($r['AD_NAME'] ?? '')),
        'slabNo'       => (string)$r['SLAB_NO'],
        'EFF_DATE'     => (string)$r['EFF_DATE'],
        'EXP_DATE'     => (string)($r['EXP_DATE'] ?? ''),
        'AMOUNT'       => eppAdsNum($r['AMOUNT']),
        'MIN_BASE_AMT' => eppAdsNum($r['MIN_BASE_AMT']),
        'MAX_BASE_AMT' => eppAdsNum($r['MAX_BASE_AMT']),
        'current'      => (int)$r['CUR'] === 1,
    ], $rows);
}

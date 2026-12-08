<?php
/*
 * EPP > Admin > Masters > Cadre Ad Code (old cadre_allw_dedn.php): the allowances / deductions
 * of a pay table + cadre (BCS_CADRE_ALLW_DEDN), each with its period and amount, and copying
 * one pay table + cadre's list onto another.
 *
 * Access: users with the page's screen.
 */

require_once __DIR__ . "/../vendor/vendorCommon.php";
require_once __DIR__ . "/adSlabCommon.php";

const EPP_CAD_PROC = 'cadre_allw_dedn.php';
const EPP_CAD_TABLE = 'BCS_CADRE_ALLW_DEDN';
// AD codes never set per cadre (as the old page).
const EPP_CAD_EXCLUDED = ['TALL', 'TDED'];

/** 'edit' / 'view' (403 otherwise). */
function eppCadAccess(string $empCode, bool $needEdit = false): string
{
    return eppVndAccess($empCode, EPP_CAD_PROC, EPP_CAD_PROC, 'cadre AD codes', $needEdit);
}

/** Pay tables and (active) cadres: [{value, label}]. */
function eppCadOptions(): array
{
    return [
        'payTables' => eppVndOpts(multiRec("SELECT TRIM(PTAB_CODE) AS V, PTAB_DESC AS D FROM BCS_PAY_TABLE ORDER BY PTAB_CODE") ?: []),
        'cadres'    => eppVndOpts(multiRec("SELECT TRIM(CADRE_CODE) AS V, DESCR AS D FROM BCS_CADRE WHERE STATUS = 'A' ORDER BY CADRE_CODE") ?: []),
    ];
}

/** The pay table + cadre exist (the cadre active); 400 otherwise. Returns the trimmed codes. */
function eppCadPair(string $payTable, string $cadre): array
{
    $options = eppCadOptions();
    if (!in_array($payTable, array_column($options['payTables'], 'value'), true)) {
        apiResponse(false, "Please select the pay table.", null, 400);
    }
    if (!in_array($cadre, array_column($options['cadres'], 'value'), true)) {
        apiResponse(false, "Please select the cadre.", null, 400);
    }
    return [$payTable, $cadre];
}

/** The pay table + cadre's rows (by AD code, newest first, as the old page). */
function eppCadRows(string $payTable, string $cadre): array
{
    return array_map(fn($r) => [
        'id'        => trim((string)$r['ID']),
        'AD_CODE'   => trim((string)$r['AD_CODE']),
        'DESCR'     => trim((string)($r['DESCR'] ?? '')),
        'EFF_DATE'  => (string)($r['EFF_DATE'] ?? ''),
        'EXP_DATE'  => (string)($r['EXP_DATE'] ?? ''),
        'AMOUNT'    => eppAdsNum($r['AMOUNT']),
        'confirmed' => trim((string)$r['CONFIRMED']) === 'Y',
        'status'    => trim((string)$r['STATUS']),
    ], multiRec(
        "SELECT TO_CHAR(C.ID) AS ID, C.AD_CODE, A.DESCR, TO_CHAR(C.EFF_DATE, 'YYYY-MM-DD') AS EFF_DATE,
                TO_CHAR(C.EXP_DATE, 'YYYY-MM-DD') AS EXP_DATE, C.AMOUNT, C.CONFIRMED, C.STATUS
           FROM " . EPP_CAD_TABLE . " C
           LEFT JOIN BCS_ALLW_DEDN A ON TRIM(A.AD_CODE) = TRIM(C.AD_CODE)
          WHERE TRIM(C.PAY_TABLE) = :p_ptab AND TRIM(C.CADRE_CODE) = :p_cadre
          ORDER BY C.AD_CODE, C.EFF_DATE DESC",
        [':p_ptab' => $payTable, ':p_cadre' => $cadre]
    ) ?: []);
}

/** AD codes that can be added: not yet on the pay table + cadre (nor TALL / TDED). */
function eppCadAvailable(string $payTable, string $cadre): array
{
    return eppVndOpts(multiRec(
        "SELECT TRIM(AD_CODE) AS V, DESCR AS D FROM BCS_ALLW_DEDN
          WHERE TRIM(AD_CODE) NOT IN ('" . implode("', '", EPP_CAD_EXCLUDED) . "')
            AND TRIM(AD_CODE) NOT IN (SELECT TRIM(AD_CODE) FROM " . EPP_CAD_TABLE . "
                                       WHERE TRIM(PAY_TABLE) = :p_ptab AND TRIM(CADRE_CODE) = :p_cadre)
          ORDER BY AD_CODE",
        [':p_ptab' => $payTable, ':p_cadre' => $cadre]
    ) ?: []);
}

/** The page's data for a pay table + cadre. */
function eppCadGet(string $payTable, string $cadre): array
{
    return [
        'payTable'  => $payTable,
        'cadre'     => $cadre,
        'rows'      => eppCadRows($payTable, $cadre),
        'available' => eppCadAvailable($payTable, $cadre),
    ];
}

/** One row of the pay table + cadre (ID, CONFIRMED); null when not found. */
function eppCadRow(string $payTable, string $cadre, string $id): ?array
{
    if (!ctype_digit($id)) {
        return null;
    }
    return multiRec(
        "SELECT TO_CHAR(ID) AS ID, TRIM(CONFIRMED) AS CONFIRMED FROM " . EPP_CAD_TABLE . "
          WHERE ID = :p_id AND TRIM(PAY_TABLE) = :p_ptab AND TRIM(CADRE_CODE) = :p_cadre",
        [':p_id' => $id, ':p_ptab' => $payTable, ':p_cadre' => $cadre]
    )[0] ?? null;
}

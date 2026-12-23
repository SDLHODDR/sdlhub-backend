<?php
/*
 * EPP > Accounts > Masters: helpers shared by Chart of Account (chartCommon.php) and the
 * price lists (priceListCommon.php). Access is checked by each of those files.
 */

require_once __DIR__ . "/../item/itemCommon.php";

/** Column sizes of $tables: {TABLE: {COLUMN: length, or [precision, scale] for numbers}}. */
function eppAcSizes(array $tables): array
{
    $binds = [];
    foreach (array_values($tables) as $i => $t) {
        $binds[":p_t{$i}"] = $t;
    }
    $sizes = [];
    foreach (multiRec(
        "SELECT TABLE_NAME, COLUMN_NAME, DATA_TYPE, CHAR_LENGTH, DATA_PRECISION, DATA_SCALE FROM ALL_TAB_COLUMNS
          WHERE OWNER = SYS_CONTEXT('USERENV', 'CURRENT_SCHEMA') AND TABLE_NAME IN (" . implode(', ', array_keys($binds)) . ")",
        $binds
    ) ?: [] as $c) {
        $sizes[$c['TABLE_NAME']][$c['COLUMN_NAME']] = $c['DATA_TYPE'] === 'NUMBER'
            ? [(int)$c['DATA_PRECISION'], (int)$c['DATA_SCALE']]
            : (int)$c['CHAR_LENGTH'];
    }
    return $sizes;
}

/** The chosen EPP site and its company: [site, finEntity, currency]; stops when no site is chosen. */
function eppAcSite(): array
{
    $site = (string)($_SESSION['epp_context']['site'] ?? '');
    if ($site === '') {
        apiResponse(false, "Please choose your EPP year and site first.", null, 400);
    }
    $row = multiRec(
        "SELECT TRIM(S.FIN_ENTITY) AS FIN_ENTITY, TRIM(F.CURR_CODE) AS CURR_CODE
           FROM BCS_SITE S LEFT JOIN BCS_FINENT F ON TRIM(F.FIN_ENTITY) = TRIM(S.FIN_ENTITY)
          WHERE S.SITE_CODE = :p_site",
        [':p_site' => $site]
    );
    return [$site, (string)($row[0]['FIN_ENTITY'] ?? ''), (string)($row[0]['CURR_CODE'] ?? '')];
}

/** "Who changed it" for a CHG_BY column. */
function eppAcBy(string $empCode, int $size = 10): string
{
    return mb_substr(mb_strtoupper($empCode), 0, $size);
}

/** Rolls back, logs and answers 500 (for the endpoints' catch blocks). */
function eppAcFail(Throwable $e, string $where, string $message): void
{
    global $sql___func___con;
    if (isset($sql___func___con) && $sql___func___con) {
        oci_rollback($sql___func___con);
    }
    error_log("{$where}: " . $e->getMessage());
    apiResponse(false, $message, null, 500);
}

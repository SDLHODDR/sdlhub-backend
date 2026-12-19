<?php
/*
 * Small HRMS master lists (id => label), read on the HRMS connection (db_hrms()):
 * EPORTAL has no access to these tables. Employee records store only the id.
 * Returns [] when HRMS can't be read (the error is logged).
 */

const HR_MASTER_SQL = [
    'marital' => 'SELECT MARI_ID AS ID, MARI_DESC AS LABEL FROM HR_MARITAL ORDER BY MARI_ID',
    'blood'   => 'SELECT BLD_ID AS ID, BLD_DESC AS LABEL FROM HR_BGROUP ORDER BY BLD_ID',
    // States by GST state code (27 = Maharashtra), the code HR_EMPLOYEE_INFO.STATE holds.
    'state'   => 'SELECT GSTAT_CODE AS ID, GSTAT_DESC AS LABEL FROM HR_BCS_GST_STATES ORDER BY GSTAT_DESC',
];

function hrMaster($hrmsConn, string $name): array
{
    $sql = HR_MASTER_SQL[$name];
    $stmt = $hrmsConn ? oci_parse($hrmsConn, $sql) : false;
    if (!$stmt || !oci_execute($stmt, OCI_NO_AUTO_COMMIT)) {
        logOracleError(oci_error($stmt ?: ($hrmsConn ?: null)) ?: ['message' => 'HRMS connection failed'], $sql);
        return [];
    }

    $list = [];
    while ($row = oci_fetch_assoc($stmt)) {
        $list[(string)$row['ID']] = trim((string)$row['LABEL']);
    }
    oci_free_statement($stmt);
    return $list;
}

/* Marital statuses: "Married", "Unmarried" ... (stored in capitals). */
function hrMaritalStatuses($hrmsConn): array
{
    return array_map(fn($label) => ucwords(strtolower($label)), hrMaster($hrmsConn, 'marital'));
}

/* How long a master list read from HRMS is kept in the user's session (seconds). */
const HR_MASTER_CACHE_SECONDS = 3600;

/**
 * hrMaster() for screens that only show the lists (My Profile): kept in the PHP
 * session for HR_MASTER_CACHE_SECONDS, so most page loads need no HRMS connection
 * (opening one costs about 2 seconds). Saves still validate against hrMaster().
 * An empty list (HRMS not reachable) is not kept.
 */
function hrMasterCached(string $name): array
{
    $cache = $_SESSION['hr_master_cache'][$name] ?? null;
    if (is_array($cache) && ($cache['until'] ?? 0) > time()) {
        return $cache['list'];
    }
    $list = hrMaster(db_hrms(), $name);
    if ($list && session_status() === PHP_SESSION_ACTIVE) {
        $_SESSION['hr_master_cache'][$name] = ['until' => time() + HR_MASTER_CACHE_SECONDS, 'list' => $list];
    }
    return $list;
}


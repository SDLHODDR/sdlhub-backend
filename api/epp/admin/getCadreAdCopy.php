<?php
/*
 * Copy Pay Table's Get Data: both pay table + cadre lists side by side.
 * Request: GET ?fromPayTable=&fromCadre=&toPayTable=&toCadre=
 * Response: { from: rows, to: rows }
 */

require_once __DIR__ . "/cadreAdCommon.php";

try {
    eppCadAccess($empCode);
    $up = fn($k) => mb_strtoupper(trim((string)($_GET[$k] ?? '')));
    [$fromTable, $fromCadre] = eppCadPair($up('fromPayTable'), $up('fromCadre'));
    [$toTable, $toCadre] = eppCadPair($up('toPayTable'), $up('toCadre'));
    apiResponse(true, "OK", ['from' => eppCadRows($fromTable, $fromCadre), 'to' => eppCadRows($toTable, $toCadre)]);
} catch (Throwable $e) {
    error_log("getCadreAdCopy: " . $e->getMessage());
    apiResponse(false, "Unable to load the data. Please try again.", null, 500);
}

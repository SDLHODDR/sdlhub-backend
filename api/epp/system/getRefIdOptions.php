<?php
/*
 * Form options for Ref ID A/c Instruction.
 * Response: { year: { code, label }, series: [{ value, label }] }
 *   year    the chosen EPP accounting year (fixed, as before)
 *   series  transaction series (BCS_TRAN_REF)
 */

require_once __DIR__ . "/refIdCommon.php";

try {
    $series = multiRec("SELECT TRAN_REF, DESCR FROM BCS_TRAN_REF ORDER BY TRAN_REF");

    apiResponse(true, "Options loaded.", [
        "year"   => ["code" => $eppContext['year'], "label" => $eppContext['yearLabel'] ?? $eppContext['year']],
        "series" => array_map(fn($r) => [
            "value" => trim((string)$r['TRAN_REF']),
            "label" => trim((string)$r['TRAN_REF']) . " - " . trim((string)$r['DESCR']),
        ], $series),
    ]);
} catch (Throwable $e) {
    error_log("getRefIdOptions: " . $e->getMessage());
    apiResponse(false, "Unable to load the transaction series.", null, 500);
}

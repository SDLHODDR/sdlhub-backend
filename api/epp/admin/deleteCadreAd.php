<?php
/*
 * Deletes an unconfirmed AD code row of a pay table + cadre (old cadre_allw_dedn_sv.php?deleteData;
 * confirmed rows stay, as before).
 * Request: POST { payTable, cadre, id }
 * Response: the pay table + cadre's data (as getCadreAds).
 */

require_once __DIR__ . "/cadreAdCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppCadAccess($empCode, true);
    [$payTable, $cadre] = eppCadPair(
        mb_strtoupper(trim((string)($data['payTable'] ?? ''))),
        mb_strtoupper(trim((string)($data['cadre'] ?? '')))
    );
    $id = trim((string)($data['id'] ?? ''));
    $row = eppCadRow($payTable, $cadre, $id);
    if (!$row) {
        apiResponse(false, "This row no longer exists. Please reload.", null, 404);
    }
    if ($row['CONFIRMED'] === 'Y') {
        apiResponse(false, "A confirmed row can't be deleted.", null, 400);
    }
    $binds = [':p_row_id' => $id];
    eppTaskExec("DELETE FROM " . EPP_CAD_TABLE . " WHERE ID = :p_row_id AND NVL(TRIM(CONFIRMED), 'N') <> 'Y'", $binds);
    oci_commit($sql___func___con);

    apiResponse(true, "Deleted.", eppCadGet($payTable, $cadre));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("deleteCadreAd: " . $e->getMessage());
    apiResponse(false, "Unable to delete. Please try again.", null, 500);
}

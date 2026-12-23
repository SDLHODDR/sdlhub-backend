<?php
/*
 * SO Amendment: an amendment (or the empty form) with what the page needs.
 * Request:  GET ?id=<AMD_NO>[&task=1]
 * Response: { canEdit, site, today, list, orders, amd|null, lines, lineOptions }
 */

require_once __DIR__ . "/soAmdCommon.php";

try {
    $access = eppSamAccess($empCode);
    $site = eppTaskSite();
    $id = mb_strtoupper(trim((string)($_GET['id'] ?? '')));
    $fromTask = ($_GET['task'] ?? '') === '1';

    $loaded = null;
    if ($id !== '') {
        $loaded = eppSamLoad($id);
        if (!$loaded || (!$fromTask && $loaded['amd']['site'] !== $site)) {
            apiResponse(false, "SO amendment {$id} wasn't found for the chosen company.", null, 404);
        }
    } elseif ($access !== 'edit') {
        apiResponse(false, "You don't have access to SO Amendment.", null, 403);
    }
    $editable = $access === 'edit' && !$fromTask && $site !== '';
    oci_rollback($sql___func___con);
    apiResponse(true, "OK", [
        'canEdit'     => $editable,
        'site'        => $site,
        'today'       => eppSdpToday(),
        'remarksMax'  => eppSamSize('REMARKS', 500),
        'list'        => $editable ? eppSamList($site) : [],
        'orders'      => $editable ? eppSamOrders($site, $loaded['amd']['saleOrder'] ?? '') : [],
        'amd'         => $loaded['amd'] ?? null,
        'lines'       => $loaded['lines'] ?? [],
        'lineOptions' => $editable ? ($loaded['lineOptions'] ?? []) : [],
    ]);
} catch (Throwable $e) {
    error_log("getSoAmd: " . $e->getMessage());
    apiResponse(false, "Unable to load the SO amendment. Please try again.", null, 500);
}

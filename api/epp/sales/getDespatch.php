<?php
/*
 * SO Despatch: the pickers and one despatch.
 * Request:  GET [?id=<DESP_ID>][&task=1]   (task=1: opened from its "sales_despatch" task)
 * Response: { canEdit, site, year: {fr, to}, today, list, orders, invTypes, eInvPending, rounding, sizes, desp|null, summary,
 *             declarations }
 *
 * today is '' when today isn't in the EPP year (a new despatch can't be made then). eInvPending: e-invoice tasks of this
 * company older than 5 days are still open, so despatches can't be saved (as the old page).
 */

require_once __DIR__ . "/despCommon.php";

try {
    $access = eppSdpAccess($empCode);
    $site = eppTaskSite();
    $id = mb_strtoupper(trim((string)($_GET['id'] ?? '')));
    $fromTask = ($_GET['task'] ?? '') === '1';
    [, $fr, $to] = eppPoYear();

    $loaded = null;
    if ($id !== '') {
        $loaded = eppSdpLoad($id, $access === 'edit' && !$fromTask);
        if (!$loaded || (!$fromTask && $loaded['desp']['site'] !== $site)) {
            apiResponse(false, "Despatch {$id} wasn't found for the chosen company.", null, 404);
        }
    } elseif ($access !== 'edit') {
        apiResponse(false, "You don't have access to SO Despatch.", null, 403);
    }

    $sizes = eppSdpSizes();
    $sz = fn($t, $c, $d) => ($sizes[$t][$c] ?? 0) > 0 ? $sizes[$t][$c] : $d;
    $editable = $access === 'edit' && !$fromTask && $site !== '';

    apiResponse(true, "OK", [
        'canEdit'      => $editable,
        'site'         => $site,
        'year'         => ['fr' => $fr, 'to' => $to],
        'today'        => eppSdpToday(),
        'list'         => $editable ? eppSdpList($site) : [],
        'orders'       => $editable ? eppSdpOrders($site, $loaded['desp']['soNo'] ?? '') : [],
        'invTypes'     => eppSdpInvTypes(),
        'eInvPending'  => $editable && eppSdpEInvPending($site),
        'rounding'     => eppSdpRounding(),
        'sizes'        => [
            'remarks' => $sz('BCS_SO_DESPATCH', 'REMARKS', 100), 'gst' => $sz('BCS_SO_DESPATCH', 'DLV_GST_NO', 20),
            'add' => $sz('BCS_SO_DESPATCH', 'DLV_ADD1', 40), 'city' => $sz('BCS_SO_DESPATCH', 'DLV_CITY', 20),
            'pin' => $sz('BCS_SO_DESPATCH', 'DLV_PIN', 10), 'email' => $sz('BCS_SO_DESPATCH', 'DLV_EMAIL', 100),
            'tele' => $sz('BCS_SO_DESPATCH', 'DLV_TELE1', 15), 'declr' => $sz('BCS_TRAN_DECLARATION', 'DESCR', 500),
        ],
        'desp'         => $loaded['desp'] ?? null,
        'summary'      => $loaded['summary'] ?? null,
        'declarations' => $loaded['declarations'] ?? [],
    ]);
} catch (Throwable $e) {
    error_log("getDespatch: " . $e->getMessage());
    apiResponse(false, "Unable to load the despatch. Please try again.", null, 500);
}

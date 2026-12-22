<?php
/*
 * IBCA Payment / IBCA Receipt / Fund Transfer: the company's rows and the form's lists.
 * Request:  GET ?kind=pay|rcp|fund
 * Response: { company, rows, options: { sites, accounts, cctrs } }
 */

require_once __DIR__ . "/ctrlCommon.php";

try {
    $k = eppCtrlKind((string)($_GET['kind'] ?? ''), $empCode);
    [, $fin] = eppAcSite();
    $rows = eppCtrlRows($k, $fin);
    apiResponse(true, "Loaded.", ['company' => $fin, 'rows' => $rows, 'options' => eppCtrlOptions($rows, $fin)]);
} catch (Throwable $e) {
    eppAcFail($e, "getAcctCtrl", "Unable to load the setup.");
}

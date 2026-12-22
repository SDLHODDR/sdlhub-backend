<?php
/*
 * Shiprocket Remittance.
 *   GET                                  { canUpload, from, to, utrs }  (from: the month's first day, to: today)
 *   GET ?kind=utrs&from=&to=             the UTRs of the range -> [{value, label}]
 *   GET ?kind=rows&from=&to=[&utr=]      the report -> [...]
 */

require_once __DIR__ . "/shiprocketCommon.php";

try {
    eppSprAccess($empCode);
    $kind = (string)($_GET['kind'] ?? '');
    if ($kind === '') {
        $from = date('Y-m-01');
        $to = date('Y-m-d');
        $out = ['canUpload' => eppSprCanUpload($empCode), 'from' => $from, 'to' => $to, 'utrs' => eppSprUtrs($from, $to)];
        oci_rollback($sql___func___con);
        apiResponse(true, "OK", $out);
    }
    $from = trim((string)($_GET['from'] ?? ''));
    $to = trim((string)($_GET['to'] ?? ''));
    $iso = fn($d) => (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && checkdate((int)substr($d, 5, 2), (int)substr($d, 8, 2), (int)substr($d, 0, 4));
    $e = [];
    if (!$iso($from)) {
        $e['from'] = "Please choose the From Date.";
    }
    if (!$iso($to)) {
        $e['to'] = "Please choose the To Date.";
    } elseif ($iso($from) && $from > $to) {
        $e['to'] = "The To Date can't be before the From Date.";
    }
    if ($e) {
        apiResponse(false, reset($e), null, 400, $e);
    }
    if ($kind === 'utrs') {
        $out = eppSprUtrs($from, $to);
    } elseif ($kind === 'rows') {
        $out = eppSprRows($from, $to, trim((string)($_GET['utr'] ?? '')));
    } else {
        apiResponse(false, "Unknown option.", null, 400);
    }
    oci_rollback($sql___func___con);
    apiResponse(true, "OK", $out);
} catch (Throwable $e) {
    error_log("getShiprocketRemit: " . $e->getMessage());
    apiResponse(false, "Unable to load the Shiprocket remittances. Please try again.", null, 500);
}

<?php
/*
 * Balance Confirmation Mail (see balConfCommon.php): a party's ageing or ledger (what the mail
 * encloses), as PDF.
 * Request:  GET ?type=&sub=&date=&code=<party>&doc=ageing|ledger
 * Response: application/pdf (inline); a JSON error otherwise.
 */

require_once __DIR__ . "/balConfCommon.php";

try {
    eppBcmAccess($empCode);
    [$site, $fin] = eppAcSite();
    [$type, $sub, $date] = eppBcmFilter($_GET);
    $row = eppBcmRows($site, $type, $sub, $date, [eppItemText($_GET['code'] ?? '')])[0] ?? null;
    if (!$row) {
        apiResponse(false, "This party isn't in the list for {$site}.", null, 404);
    }
    $company = eppPdcmCompany($fin);
    if (($_GET['doc'] ?? '') === 'ledger') {
        eppPdcmSendPdf(eppBcmLedgerPdf($company, $site, $type, $row, $date), "ledger_{$row['code']}.pdf");
    }
    eppPdcmSendPdf(eppBcmAgeingPdf($company, $site, $type, $row, $date), "ageing_{$row['code']}.pdf");
} catch (Throwable $e) {
    eppAcFail($e, "printBalConf", "Unable to make the report.");
}

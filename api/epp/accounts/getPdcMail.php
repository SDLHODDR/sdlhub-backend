<?php
/*
 * PDC Mail (see pdcMailCommon.php).
 * Request:  GET                                  -> { site, company, period, types, templates, mailOn }
 *           GET ?type=T                          -> the same with rows (the site's PDC customers of the type)
 *           GET ?type=T&preview=<cust>&template= -> { subject, paras, to, cc } (the mail it would get)
 */

require_once __DIR__ . "/pdcMailCommon.php";

try {
    eppPdcmAccess($empCode);
    [$site, $fin] = eppAcSite();
    $period = eppPdcmPeriod();

    if (isset($_GET['preview'])) {
        $type = eppPdcmType($_GET['type'] ?? '');
        $template = in_array((string)($_GET['template'] ?? ''), ['1', '2'], true) ? (string)$_GET['template'] : '1';
        $row = eppPdcmRows($site, $type, $period, [eppItemText($_GET['preview'])])[0] ?? null;
        if (!$row) {
            apiResponse(false, "This customer isn't set up for PDC at {$site}.", null, 404);
        }
        [$subject, $paras] = eppPdcmCompose($template, $type, $row, $period);
        apiResponse(true, "Loaded.", ['subject' => $subject, 'paras' => $paras, 'to' => $row['email'], 'cc' => $row['cc']]);
    }

    $out = [
        'site'      => $site,
        'company'   => eppPdcmCompany($fin),
        'period'    => $period,
        'types'     => EPP_PDCM_TYPES,
        'templates' => EPP_PDCM_TEMPLATES,
        'mailOn'    => eppPdcmMailOn(),
    ];
    if (isset($_GET['type'])) {
        $type = eppPdcmType($_GET['type']);
        $out['type'] = $type;
        $out['rows'] = eppPdcmPageRows(eppPdcmRows($site, $type, $period));
    }
    apiResponse(true, "Loaded.", $out);
} catch (Throwable $e) {
    eppAcFail($e, "getPdcMail", "Unable to load the PDC customers.");
}

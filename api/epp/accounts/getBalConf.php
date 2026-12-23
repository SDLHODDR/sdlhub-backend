<?php
/*
 * Balance Confirmation Mail (see balConfCommon.php).
 * Request:  GET                               -> { site, fin, types, date (default), mailOn }
 *           GET ?subs=<type>                  -> { subs }
 *           GET ?type=&sub=&date=             -> { filter, yearStart, rows }
 *           GET ?type=&sub=&date=&preview=<code>[&auditor=&represented=&replyBy=&signatory=&cc=]
 *                                             -> { subject, paras, to, cc } (parts not typed yet show as {..})
 */

require_once __DIR__ . "/balConfCommon.php";

try {
    eppBcmAccess($empCode);
    [$site, $fin] = eppAcSite();

    if (isset($_GET['subs'])) {
        $type = strtoupper(trim((string)$_GET['subs']));
        apiResponse(true, "Loaded.", ['subs' => isset(EPP_BCM_KINDS[$type]) ? eppBcmSubTypes($type) : []]);
    }

    if (isset($_GET['type'])) {
        [$type, $sub, $date] = eppBcmFilter($_GET);
        if (isset($_GET['preview'])) {
            $row = eppBcmRows($site, $type, $sub, $date, [eppItemText($_GET['preview'])])[0] ?? null;
            if (!$row) {
                apiResponse(false, "This party isn't in the list for {$site}.", null, 404);
            }
            $t = fn($k, $ph) => trim((string)($_GET[$k] ?? '')) !== '' ? trim((string)$_GET[$k]) : $ph;
            $replyBy = eppTsDate($_GET['replyBy'] ?? '') ?: '';
            $d = ['auditor' => $t('auditor', '{auditors}'), 'represented' => $t('represented', '{represented by}'),
                  'signatory' => $t('signatory', '{signatory}'), 'replyBy' => $replyBy ?: $date];
            [$subject, $paras] = eppBcmCompose($row, $date, $d, $fin);
            if (!$replyBy) {
                $paras = array_map(fn($p) => preg_replace('/statement by .*? the BALANCE/', 'statement by {reply-by date} the BALANCE', $p), $paras);
            }
            $cc = array_values(array_filter(preg_split('/[\s,;]+/', (string)($_GET['cc'] ?? '')), 'strlen'));
            apiResponse(true, "Loaded.", ['subject' => $subject, 'paras' => $paras, 'to' => $row['email'], 'cc' => $cc]);
        }
        apiResponse(true, "Loaded.", [
            'filter' => ['type' => $type, 'sub' => $sub, 'date' => $date],
            'yearStart' => eppBcmYearStart($date), // the ledger runs from here to the date
            'rows'   => eppBcmPageRows(eppBcmRows($site, $type, $sub, $date)),
        ]);
    }

    apiResponse(true, "Loaded.", [
        'site'   => $site,
        'fin'    => $fin,
        'types'  => eppBcmTypes(),
        'date'   => eppBcmDefaultDate(),
        'mailOn' => eppBcmMailOn(),
    ]);
} catch (Throwable $e) {
    eppAcFail($e, "getBalConf", "Unable to load the balances.");
}

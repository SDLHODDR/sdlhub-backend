<?php
/*
 * Ticket Booking: the page's data.
 * Request:  GET ?kind=setup (default) | ticket&id= | list&from=&to=&person=&supp=
 * Response: setup  { site, options: {persons, events, suppliers, modes, descs, classes},
 *                    listOptions: {persons, suppliers}, monthFrom, monthTo, mailOn }
 *           ticket { code, personName, status, billed, docs, values, changedOn, changedBy }
 *           list   [{ code, travelDate, person, tfno, from, to, desc, pnr, remarks, status, cancelled,
 *                     invRef, invVoucher, invAmt, cnRef, cnNote, cnAmt, mailed, docs }]
 */

require_once __DIR__ . "/ticketBookCommon.php";

eppItemAccess($empCode, EPP_TKT_PROC, EPP_TKT_SCREEN);
$ctx = eppTktContext();
$kind = (string)($_GET['kind'] ?? 'setup');

try {
    if ($kind === 'ticket') {
        $t = eppTktGet(trim((string)($_GET['id'] ?? '')), $ctx['site']);
        if (!$t) {
            apiResponse(false, "This ticket is not of your EPP site.", null, 404);
        }
        apiResponse(true, "Ticket", eppTkbRecord($t));
    }
    if ($kind === 'list') {
        $from = eppTktDate($_GET['from'] ?? '');
        $to = eppTktDate($_GET['to'] ?? '');
        $errors = [];
        if ($from === '') {
            $errors['from'] = "Please select the from date.";
        }
        if ($to === '') {
            $errors['to'] = "Please select the to date.";
        } elseif ($from !== '' && $to < $from) {
            $errors['to'] = "The to date can't be before the from date.";
        }
        if ($errors) {
            apiResponse(false, reset($errors), null, 400, $errors);
        }
        apiResponse(true, "Tickets", eppTkbList(
            $ctx['site'], $from, $to,
            mb_substr(trim((string)($_GET['person'] ?? '')), 0, 100),
            mb_substr(trim((string)($_GET['supp'] ?? '')), 0, 10)
        ));
    }
    apiResponse(true, "Ticket Booking", [
        'site'        => $ctx['site'],
        'options'     => eppTkbOptions($ctx['site']),
        'listOptions' => eppTkbListOptions($ctx['site']),
        'monthFrom'   => date('Y-m-01'),
        'monthTo'     => date('Y-m-t'),
        'mailOn'      => ($_ENV['EPP_TICKET_MAIL'] ?? '') === '1',
    ]);
} catch (Throwable $e) {
    error_log("getTicketBook: " . $e->getMessage());
    apiResponse(false, "Unable to load the ticket booking page.", null, 500);
}

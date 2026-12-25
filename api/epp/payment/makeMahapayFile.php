<?php
/*
 * Payment > Mahapay Upload (old misc_payment_sv.php createTextFile, see mhCommon.php): makes the
 * bank's upload file of the payments ticked and marks them done (AUTO_PAID Y), in one
 * transaction: each must still be the site's, Maha Pay, authorized, not in a file yet and have
 * all its bank details; otherwise nothing is marked and the reasons come back (field "pay_<id>").
 * Request:  POST { date, ids: [TRAN_ID] }
 * Response: text/plain attachment "<dd-Mon-yyyy>_<hhmmss>.txt"; a JSON error otherwise.
 */

require_once __DIR__ . "/mhCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppMhAccess($empCode, true);
    $ctx = eppVchContext();
    $date = eppMhDate($data['date'] ?? '');
    $ids = array_values(array_unique(array_filter(array_map(fn($v) => eppItemText($v), is_array($data['ids'] ?? null) ? $data['ids'] : []))));
    if (!$ids) {
        eppTsErrors(['ids' => "Please tick the payments to put in the file."]);
    }
    if (count($ids) > 500) {
        eppTsErrors(['ids' => "Please tick at most 500 payments at a time."]);
    }

    $pays = [];
    foreach (eppMhPayments($ctx, $date) as $p) {
        $pays[$p['id']] = $p;
    }
    $lines = eppMhLines($ctx, $ids);
    $errors = [];
    foreach ($ids as $id) {
        $p = $pays[$id] ?? null;
        if (!$p) {
            $errors["pay_{$id}"] = "{$id} isn't a Maha Pay payment of {$ctx['site']} on this day.";
        } elseif ($p['state'] !== 'Y') {
            $errors["pay_{$id}"] = "{$id} isn't authorized yet.";
        } elseif ($p['uploaded']) {
            $errors["pay_{$id}"] = "{$id} is already in a file.";
        } elseif (($lines[$id]['problem'] ?? '') !== '') {
            $errors["pay_{$id}"] = "{$id}: {$lines[$id]['problem']}";
        }
    }
    eppTsErrors($errors);

    $text = EPP_MH_HEAD . "\n";
    foreach ($ids as $id) {
        $b = [':p_id' => $id, ':p_site' => $ctx['site']];
        // Only if still authorized and not in a file: two people making a file at once can't both put it in.
        if (eppTaskExec(
            "UPDATE BCS_MISC_PAYMENT SET AUTO_PAID = 'Y'
              WHERE TRAN_ID = :p_id AND SITE_CODE = :p_site AND PAY_MODE = 'M' AND CONFIRMED = 'Y' AND AUTO_PAID = 'N'",
            $b
        ) !== 1) {
            eppTsRollback();
            apiResponse(false, "Payment {$id} was just put in a file or changed by someone else. Please reload the page.", null, 409);
        }
        foreach ($lines[$id]['lines'] as $l) {
            $text .= $l . "\n";
        }
    }
    eppTsCommit();

    if (ob_get_length()) {
        ob_clean();
    }
    $name = date('d-M-Y', strtotime($date)) . '_' . date('His') . '.txt';
    header('Content-Type: text/plain; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Cache-Control: no-store');
    header('Content-Length: ' . strlen($text));
    echo $text;
    exit;
} catch (Throwable $e) {
    eppAcFail($e, "makeMahapayFile", "Unable to make the Maha Pay file.");
}

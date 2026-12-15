<?php
/*
 * Cancel Indent: cancel the ticked indents (STATUS 'C').
 * Request:  POST { indents: [IND_NO, ...], date }   (date: the list's date, to send the list back)
 * Response: as getCancelIndent.php ?date=
 *
 * Each indent must still be open and of the chosen site; otherwise nothing is cancelled.
 */

require_once __DIR__ . "/cancelIndentCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppCinAccess($empCode);
    $site = eppIndSite();
    $date = eppIndDate($data['date'] ?? '') ?: date('Y-m-d');
    $indents = array_values(array_unique(array_filter(array_map(
        fn($x) => is_scalar($x) ? mb_strtoupper(trim((string)$x)) : '',
        is_array($data['indents'] ?? null) ? $data['indents'] : []
    ))));
    if (!$indents) {
        apiResponse(false, "Please tick the indents to cancel.", null, 400);
    }
    if (count($indents) > 500) {
        apiResponse(false, "Please cancel at most 500 indents at a time.", null, 400);
    }

    $problems = [];
    foreach ($indents as $indNo) {
        // Only while it is still open: an indent changed by someone else meanwhile isn't touched.
        $b = [':p_by' => mb_substr(mb_strtoupper($empCode), 0, 10), ':p_ind' => $indNo, ':p_site' => $site];
        if (eppTaskExec(
            "UPDATE BCS_INDENT SET STATUS = 'C', STATUS_DATE = SYSDATE, CHG_ON = SYSDATE, CHG_BY = :p_by
              WHERE IND_NO = :p_ind AND SITE_CODE_ORI = :p_site AND STATUS = 'O'",
            $b
        ) !== 1) {
            $problems[] = $indNo;
        }
    }
    if ($problems) {
        oci_rollback($sql___func___con);
        apiResponse(false, "Nothing was cancelled: no longer open for this company - " . implode(', ', $problems) . ". Please reload.", null, 409);
    }
    oci_commit($sql___func___con);

    $n = count($indents);
    apiResponse(true, $n === 1 ? "Indent {$indents[0]} cancelled." : "{$n} indents cancelled.", [
        'date' => $date,
        'indents' => eppCinIndents($site, $date),
    ]);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("cancelIndents: " . $e->getMessage());
    apiResponse(false, "Unable to cancel the indents. Please try again.", null, 500);
}

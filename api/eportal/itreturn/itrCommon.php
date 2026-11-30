<?php
/*
 * Shared checks for the IT Return save APIs.
 * Needs config/db.php ($sql___func___con), config/functions.php and config/utils.php.
 */

/**
 * Returns "" while today is inside EPT_SYS_PARAM IT_RETURN_EDIT_DATES ("YYYY-MM-DD,YYYY-MM-DD"),
 * otherwise the message to show. The frontend hides the save buttons outside the window;
 * this stops a direct request from saving anyway.
 */
function itrEditWindowError(): string
{
    $param = singRec("SELECT SYS_VAL FROM EPT_SYS_PARAM WHERE SYS_LBL = 'IT_RETURN_EDIT_DATES'");
    $dates = array_map('trim', explode(',', trim($param['SYS_VAL'] ?? '')));

    if (count($dates) !== 2 || !strtotime($dates[0]) || !strtotime($dates[1])) {
        return "IT Return edit dates are not configured.";
    }

    // The window is in Indian dates; the server's PHP time zone may be UTC.
    $today = (new DateTime('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
    $from = date('Y-m-d', strtotime($dates[0]));
    $to = date('Y-m-d', strtotime($dates[1]));

    if ($today < $from || $today > $to) {
        return "IT Return can be changed only from " . date('d-M-Y', strtotime($from))
            . " to " . date('d-M-Y', strtotime($to)) . ".";
    }
    return "";
}

/** Stops the request when the IT Return edit window is closed. */
function itrRequireEditWindow(): void
{
    $error = itrEditWindowError();
    if ($error !== "") {
        apiResponse(false, $error, null, 403);
    }
}

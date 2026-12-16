<?php
/*
 * Header bell notifications (EPT_NOTIFICATION) that a request was approved or rejected.
 * Used by Ticket Booking (tb_auth_common.php) and Conference Room (authConferenceRooms.php).
 * The popup shows the text in parts (parsers in the frontend's notificationText.js): keep
 * the wording here and there the same.
 *
 * Needs the sql helpers (functions.php) and emp_func.php. Call inside startQry() / endQry():
 * a failed insert makes endQry() roll the whole decision back.
 */

/** "16-Dec-2026" from a database date text; the text itself when it is not a date. */
function decisionDate($value): string
{
    $time = strtotime(trim((string)$value));
    return $time ? date('d-M-Y', $time) : trim((string)$value);
}

/** The approver's remarks, as the end of the notification text ('' when none). */
function decisionRemarks(bool $approved, ?string $remarks): string
{
    $remarks = trim((string)$remarks);
    return $remarks === '' ? '' : ($approved ? ' Remarks: ' : ' Reason for rejection: ') . $remarks;
}

/**
 * Sends the notification once to each of these employees, except the approver.
 * $type is EPT_NOTIFICATION.ATTN_TYPE (at most 10 characters).
 */
function notifyDecision(array $empCodes, string $approverCode, string $type, string $descr): void
{
    $empCodes = array_unique(array_filter(array_map(static fn($code) => trim((string)$code), $empCodes), 'strlen'));
    foreach ($empCodes as $code) {
        if ($code === trim($approverCode)) continue;
        executeQry("
            INSERT INTO EPT_NOTIFICATION (ID, EMP_CODE, ASON_DATE, ATTN_TYPE, DESCR, VIEWED_ON)
            VALUES (NULL, :emp_code, SYSDATE, :attn_type, :descr, NULL)", '', '', [
            ':emp_code'  => $code,
            ':attn_type' => $type,
            ':descr'     => mb_strcut($descr, 0, 4000, 'UTF-8'),
        ]);
    }
}

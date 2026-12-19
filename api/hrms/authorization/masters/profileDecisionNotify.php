<?php
/*
 * HRMS approval of a My Profile change request (bank details, family member):
 * tells the employee in the ePortal bell (EPT_NOTIFICATION).
 *
 * EPT_NOTIFICATION is in the ePortal schema, so it is written on the ePortal
 * connection, after HR's decision is committed on the HRMS one: a failed
 * notification never undoes the decision, it is only logged.
 * The popup shows the text in parts (frontend notificationText.js): keep the
 * wording of the callers and the parsers there the same.
 */

/** "Savita Jagtap" for an employee code, read from ePortal; the code itself when not found. */
function profileDecisionName($con, string $empCode): string
{
    $s = oci_parse($con, "SELECT INITCAP(TRIM(EMP_FNAME) || ' ' || TRIM(EMP_LNAME)) NAME FROM EPT_BCS_EMPLOYEE WHERE EMP_CODE = :c");
    oci_bind_by_name($s, ':c', $empCode);
    oci_execute($s, OCI_DEFAULT);
    $row = oci_fetch_assoc($s) ?: [];
    oci_free_statement($s);
    return trim((string)($row['NAME'] ?? '')) ?: $empCode;
}

/** HR's remarks as the end of the text ('' when none). */
function profileDecisionRemarks(bool $approved, string $remarks): string
{
    $remarks = trim(preg_replace('/\s+/u', ' ', $remarks));
    return $remarks === '' ? '' : ($approved ? ' Remarks: ' : ' Reason for rejection: ') . $remarks;
}

/**
 * Sends the notification. $buildText(string $approverName): string makes the text.
 * $type is ATTN_TYPE (at most 10 characters). Nothing is sent when HR decided their own request.
 */
function profileNotifyDecision(string $empCode, string $authEmpCode, string $type, callable $buildText, string $source): void
{
    $empCode = trim($empCode);
    if ($empCode === '' || $empCode === trim($authEmpCode)) {
        return;
    }
    try {
        $con  = db_eportal();
        $text = mb_strcut($buildText(profileDecisionName($con, trim($authEmpCode))), 0, 4000, 'UTF-8');
        $s = oci_parse($con, "INSERT INTO EPT_NOTIFICATION (ID, EMP_CODE, ASON_DATE, ATTN_TYPE, DESCR, VIEWED_ON)
                              VALUES (NULL, :emp_code, SYSDATE, :attn_type, :descr, NULL)");
        oci_bind_by_name($s, ':emp_code', $empCode);
        oci_bind_by_name($s, ':attn_type', $type);
        oci_bind_by_name($s, ':descr', $text);
        if (oci_execute($s, OCI_DEFAULT) && oci_commit($con)) {
            return;
        }
        $err = oci_error($s) ?: [];
        oci_rollback($con);
        error_log("$source: notification not sent to $empCode: " . ($err['message'] ?? 'unknown'));
    } catch (Throwable $e) {
        error_log("$source: notification not sent to $empCode: " . $e->getMessage());
    }
}

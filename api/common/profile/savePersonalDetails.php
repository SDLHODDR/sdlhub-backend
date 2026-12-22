<?php
require_once __DIR__ . '/../../config/path.php';

require_once __DIR__ . '/../../config/session.php';
require_once __DIR__ . '/../../cors.php';
require_once __DIR__ . '/../../config/db.php';

$sql___func___con = db_eportal();

require_once __DIR__ . '/../../config/functions.php';
require_once __DIR__ . '/../../config/utils.php';
require_once __DIR__ . '/../../config/employeeSync.php';
require_once __DIR__ . '/../../config/emp_func.php';   // queueEportalMail(): the OTP email
require_once __DIR__ . '/../../config/sms.php';        // otpDebug() only: no SMS is sent
require_once __DIR__ . '/../../config/profileMask.php';
require_once __DIR__ . '/../../config/hrMasters.php'; // marital status and state lists

/*
 * Contact change OTP (mobile, personal email, marital status).
 * Emailed to the employee's official address (COM_EMAIL), the same address the profile
 * "view details" OTP and Forgot Password use. No SMS is sent.
 */
const CONTACT_OTP_VALID_MINUTES = 10;
const CONTACT_OTP_RESEND_SECONDS = 60;
const CONTACT_OTP_MAX_ATTEMPTS = 5;

/* The OTP email: the changes being confirmed and the code. */
function contactOtpMail(string $name, string $otp, array $changes): string
{
    $h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $rows = '';
    foreach ($changes as $label => $value) {
        $rows .= '<li><b>' . $h($label) . ':</b> ' . $h($value) . '</li>';
    }
    return 'Dear ' . $h($name) . ',<br><br>'
        . 'We received a request to update the contact details on your SDL ePortal profile:'
        . '<ul>' . $rows . '</ul>'
        . 'Your OTP is: <b style="font-size:18px;letter-spacing:3px;">' . $otp . '</b><br><br>'
        . 'This OTP is valid for ' . CONTACT_OTP_VALID_MINUTES . ' minutes. Do not share it with anyone.<br>'
        . 'If you did not make this request, please change your password and inform IT.<br><br>'
        . 'Regards,<br>SDL Hub';
}

header('Content-Type: application/json; charset=UTF-8');

/* ==========================================================
   EMPLOYEE CODE
========================================================== */

$emp_code = $_SESSION['emp_code'] ?? $_SESSION['EMP_CODE'] ?? $_SESSION['employee_code'] ?? null;

if (!$emp_code) apiResponse(false, 'Employee session not found.', null, 401);

/* ==========================================================
   ACTION
========================================================== */

$action = $_POST['action'] ?? $_GET['action'] ?? '';

if (!$action) apiResponse(false, 'Invalid request action.', null, 400);

/* ==========================================================
   COMMON INPUTS
========================================================== */

$cell = trim($_POST['cell'] ?? '');
$per_email = trim($_POST['per_email'] ?? '');
$m_status = trim($_POST['m_status'] ?? '');

/* Profile masking: a field sent back still masked (XXXXXX1234, ab***@x.com)
   was not changed, so use the stored value (config/profileMask.php). */
if (looksMasked($cell) || looksMasked($per_email, 'email')) {
    $stored = singRec("
        SELECT TRIM(HEI.CELL) HEI_CELL, TRIM(HEI.PER_EMAIL) HEI_EMAIL,
               TRIM(BE.MOBILE_NO) BE_CELL, TRIM(BE.EMAIL_ID_PER) BE_EMAIL
        FROM EPT_BCS_EMPLOYEE BE
        LEFT JOIN EPT_HR_EMPLOYEE_INFO HEI ON HEI.EMP_CODE = BE.EMP_CODE
        WHERE BE.EMP_CODE = :emp_code
    ", [':emp_code' => (string)$emp_code]) ?: [];

    if (looksMasked($cell)) {
        foreach (['HEI_CELL', 'BE_CELL'] as $k) {
            if (isUnchangedMasked($cell, $stored[$k] ?? '', 'number')) { $cell = trim((string)$stored[$k]); break; }
        }
        if (looksMasked($cell)) apiResponse(false, 'Please enter the full mobile number, or click "Show details" first.', null, 400);
    }
    if (looksMasked($per_email, 'email')) {
        foreach (['HEI_EMAIL', 'BE_EMAIL'] as $k) {
            if (isUnchangedMasked($per_email, $stored[$k] ?? '', 'email')) { $per_email = trim((string)$stored[$k]); break; }
        }
        if (looksMasked($per_email, 'email')) apiResponse(false, 'Please enter the full personal email, or click "Show details" first.', null, 400);
    }
}

/* ==========================================================
   SEND OTP
========================================================== */

if ($action === 'send_otp') {

    if ($cell === '') apiResponse(false, 'Mobile number is required.', null, 400);
    if (!preg_match('/^[0-9]{10}$/', $cell)) apiResponse(false, 'Invalid mobile number.', null, 400);

    if ($per_email === '') apiResponse(false, 'Personal email is required.', null, 400);
    if (!filter_var($per_email, FILTER_VALIDATE_EMAIL)) apiResponse(false, 'Invalid personal email.', null, 400);
    if (strlen($per_email) > 50) apiResponse(false, 'Personal email can be at most 50 characters.', null, 400); // EPT_EMP_INFO_REQ.NEW_PER_EMAIL

    if (!isset(hrMaritalStatuses(db_hrms())[$m_status])) apiResponse(false, 'Please select a valid marital status.', null, 400);

    $masterSql = '
        SELECT
            EMP_CODE,
            MOBILE_NO AS CELL,
            EMAIL_ID_PER AS PER_EMAIL,
            CUR_ADD1,
            CUR_ADD2,
            CUR_ADD3,
            CUR_CITY AS CITY,
            CUR_STATE AS STATE,
            CUR_PIN AS PINCODE,
            PER_ADD1,
            PER_ADD2,
            PER_ADD3,
            PER_CITY,
            PER_STATE,
            PER_PIN,
            M_STATUS
        FROM EPT_BCS_EMPLOYEE
        WHERE EMP_CODE = :emp_code
    ';

    $stmt = oci_parse($sql___func___con, $masterSql);

    if (!$stmt) {
        $error = oci_error($sql___func___con);
        logOracleError($error, $masterSql);
        apiResponse(false, 'Unable to prepare employee query.', null, 500);
    }

    oci_bind_by_name($stmt, ':emp_code', $emp_code);

    if (!oci_execute($stmt)) {
        $error = oci_error($stmt);
        logOracleError($error, $masterSql);
        oci_free_statement($stmt);
        apiResponse(false, 'Unable to fetch employee details.', null, 500);
    }

    $employee = oci_fetch_assoc($stmt);
    oci_free_statement($stmt);

    if (!$employee) apiResponse(false, 'Employee details not found.', null, 404);

    /* ======================================================
       VALIDATE THAT DETAILS ACTUALLY CHANGED
    ====================================================== */
    $existingCell    = trim($employee['CELL'] ?? '');
    $existingEmail   = strtolower(trim($employee['PER_EMAIL'] ?? ''));
    $existingMStatus = strval($employee['M_STATUS'] ?? '');

    $newCell         = trim($cell);
    $newEmail        = strtolower(trim($per_email));
    $newMStatus      = strval($m_status);

    if ($existingCell === $newCell && $existingEmail === $newEmail && $existingMStatus === $newMStatus) {
        apiResponse(false, 'No changes detected in contact details. OTP will not be sent.', null, 400);
    }

    /* ======================================================
       ONE OTP PER MINUTE, SENT TO THE OFFICIAL EMAIL
    ====================================================== */
    $recent = singRec("
        SELECT COUNT(*) AS CNT
        FROM EPT_EMP_INFO_REQ
        WHERE EMP_CODE = :emp_code
          AND ASON_DATE > SYSDATE - " . CONTACT_OTP_RESEND_SECONDS . " / 86400
    ", [':emp_code' => $emp_code]);
    if ((int)($recent['CNT'] ?? 0) > 0) {
        apiResponse(false, 'An OTP was sent less than a minute ago. Please wait a moment before asking for a new one.', null, 429);
    }

    // The OTP goes to the official email address only.
    $official = singRec("
        SELECT TRIM(HEI.COM_EMAIL) COM_EMAIL, TRIM(HEI.FNAME) FNAME
        FROM EPT_HR_EMPLOYEE_INFO HEI
        WHERE HEI.EMP_CODE = :emp_code
    ", [':emp_code' => $emp_code]) ?: [];
    $otpEmail = strtolower(trim(html_entity_decode((string)($official['COM_EMAIL'] ?? ''), ENT_QUOTES, 'UTF-8')));
    if (!filter_var($otpEmail, FILTER_VALIDATE_EMAIL)) {
        apiResponse(false, 'No official email address is registered on your profile. Please contact HR.', null, 422);
    }
    // MAIL_SKIP_EMAILS is not checked: it keeps notification mails (outdoor duty, ticket booking)
    // from an address, not the OTP the employee asks for themselves.
    $otpName = ucwords(strtolower(html_entity_decode((string)($official['FNAME'] ?? ''), ENT_QUOTES, 'UTF-8'))) ?: 'Employee';

    $otp = (string)random_int(100000, 999999);

    /* EPT_EMP_INFO_REQ (EPORTAL): one row per contact change, the old and the new
       values with who/when, kept as the history of what the employee changed.
       ID comes from trigger BI_EPT_EMP_INFO_REQ (sequence EPT_EMP_INFO_REQ_SEQ). */
    $insertSql = "
        INSERT INTO EPT_EMP_INFO_REQ
        (
            ASON_DATE,
            EMP_CODE,
            CELL,
            PER_EMAIL,
            M_STATUS,
            NEW_CELL,
            NEW_PER_EMAIL,
            NEW_M_STATUS,
            OTP_NO,
            OTP_AUTH,
            CHG_ON,
            CHG_BY
        )
        VALUES
        (
            SYSDATE,
            :emp_code,
            :old_cell,
            :old_email,
            :old_m_status,
            :new_cell,
            :new_email,
            :new_m_status,
            :otp,
            'N',
            SYSDATE,
            :chg_by
        )
        RETURNING ID INTO :request_id
    ";

    $stmt = oci_parse($sql___func___con, $insertSql);

    if (!$stmt) {
        $error = oci_error($sql___func___con);
        logOracleError($error, $insertSql);
        apiResponse(false, 'Unable to prepare OTP request.', null, 500);
    }

    $request_id = null;

    oci_bind_by_name($stmt, ':emp_code', $emp_code);
    oci_bind_by_name($stmt, ':old_cell', $employee['CELL']);
    oci_bind_by_name($stmt, ':old_email', $employee['PER_EMAIL']);
    oci_bind_by_name($stmt, ':old_m_status', $employee['M_STATUS']);
    oci_bind_by_name($stmt, ':new_cell', $cell);
    oci_bind_by_name($stmt, ':new_email', $per_email);
    oci_bind_by_name($stmt, ':new_m_status', $m_status);
    oci_bind_by_name($stmt, ':otp', $otp);
    oci_bind_by_name($stmt, ':chg_by', $emp_code);
    oci_bind_by_name($stmt, ':request_id', $request_id, 10);

    if (!oci_execute($stmt, OCI_NO_AUTO_COMMIT)) {
        $error = oci_error($stmt);
        logOracleError($error, $insertSql);
        oci_rollback($sql___func___con);
        oci_free_statement($stmt);
        apiResponse(false, 'Unable to create OTP request.', null, 500);
    }

    oci_free_statement($stmt);

    // The email is queued in the same transaction: the request is kept only with its email.
    $changes = [];
    if ($newCell !== $existingCell)       $changes['Mobile'] = $newCell;
    if ($newEmail !== $existingEmail)     $changes['Personal email'] = $per_email;
    if ($newMStatus !== $existingMStatus) {
        $changes['Marital status'] = hrMaritalStatuses(db_hrms())[(string)$m_status] ?? (string)$m_status;
    }
    $mailId = queueEportalMail('SDL ePortal contact update OTP', contactOtpMail($otpName, $otp, $changes),
        $otpEmail, null, 'Contact Update OTP', (string)$emp_code, true);
    if (!$mailId) {
        oci_rollback($sql___func___con);
        apiResponse(false, 'The OTP email could not be sent. Please try again in a few minutes.', null, 500);
    }

    if (!oci_commit($sql___func___con)) {
        $error = oci_error($sql___func___con);
        logOracleError($error, $insertSql);
        oci_rollback($sql___func___con);
        apiResponse(false, 'Unable to save the OTP request.', null, 500);
    }

    $_SESSION['contact_otp_attempts'][(string)$request_id] = 0;

    $response = [
        'request_id' => $request_id,
        'sent_to'    => maskProfileEmail($otpEmail),
    ];
    $message = 'OTP sent to your official email ' . maskProfileEmail($otpEmail) . '.';
    if (otpDebug()) {
        // Development only ([otp] debug = 1): show the OTP as well.
        $response['test_otp'] = $otp;
        $message = "Development mode. Your OTP is {$otp} (also emailed to " . maskProfileEmail($otpEmail) . ").";
    }
    apiResponse(true, $message, $response, 200);

/* ==========================================================
   VERIFY OTP
========================================================== */

} elseif ($action === 'verify_otp') {

    $request_id = intval($_POST['request_id'] ?? 0);
    $otp = trim($_POST['otp'] ?? '');

    if ($request_id <= 0) apiResponse(false, 'Invalid OTP request.', null, 400);
    if (!preg_match('/^[0-9]{6}$/', $otp)) apiResponse(false, 'Please enter the 6 digit OTP.', null, 400);

    $attempts = (int)($_SESSION['contact_otp_attempts'][(string)$request_id] ?? 0);
    if ($attempts >= CONTACT_OTP_MAX_ATTEMPTS) {
        apiResponse(false, 'Too many wrong attempts. Please click Resend OTP to get a new one.', null, 429);
    }

    $sql = "
        SELECT ID, OTP_NO, OTP_AUTH,
               CASE WHEN ASON_DATE >= SYSDATE - " . CONTACT_OTP_VALID_MINUTES . " / 1440 THEN 'Y' ELSE 'N' END AS OTP_VALID
        FROM EPT_EMP_INFO_REQ
        WHERE ID = :request_id
          AND EMP_CODE = :emp_code
    ";

    $stmt = oci_parse($sql___func___con, $sql);

    if (!$stmt) {
        $error = oci_error($sql___func___con);
        logOracleError($error, $sql);
        apiResponse(false, 'Unable to prepare OTP verification.', null, 500);
    }

    oci_bind_by_name($stmt, ':request_id', $request_id);
    oci_bind_by_name($stmt, ':emp_code', $emp_code);

    if (!oci_execute($stmt)) {
        $error = oci_error($stmt);
        logOracleError($error, $sql);
        oci_free_statement($stmt);
        apiResponse(false, 'Unable to verify OTP.', null, 500);
    }

    $row = oci_fetch_assoc($stmt);
    oci_free_statement($stmt);

    if (!$row) apiResponse(false, 'OTP request not found.', null, 404);

    $otpState = strtoupper(trim($row['OTP_AUTH'] ?? ''));
    if ($otpState === 'Y') {
        apiResponse(true, 'OTP already verified.', ['request_id' => $request_id], 200);
    }
    if ($otpState === 'U') {
        apiResponse(false, 'These changes have already been saved. Please start again for a new change.', null, 400);
    }
    if (($row['OTP_VALID'] ?? 'N') !== 'Y') {
        apiResponse(false, 'This OTP has expired. Please click Resend OTP to get a new one.', null, 400);
    }

    if (!hash_equals(str_pad((string)$row['OTP_NO'], 6, '0', STR_PAD_LEFT), $otp)) {
        $_SESSION['contact_otp_attempts'][(string)$request_id] = $attempts + 1;
        $left = CONTACT_OTP_MAX_ATTEMPTS - $attempts - 1;
        apiResponse(false, $left > 0
            ? "Incorrect OTP. {$left} attempt" . ($left === 1 ? '' : 's') . " left."
            : 'Too many wrong attempts. Please click Resend OTP to get a new one.', null, 400);
    }

    $updateSql = "
        UPDATE EPT_EMP_INFO_REQ
        SET
            OTP_AUTH = 'Y',
            AUTH_ON = SYSDATE,
            AUTH_BY = :emp_code,
            CHG_ON = SYSDATE,
            CHG_BY = :emp_code
        WHERE ID = :request_id
          AND EMP_CODE = :emp_code
    ";

    $stmt = oci_parse($sql___func___con, $updateSql);

    if (!$stmt) {
        $error = oci_error($sql___func___con);
        logOracleError($error, $updateSql);
        apiResponse(false, 'Unable to prepare OTP update.', null, 500);
    }

    oci_bind_by_name($stmt, ':request_id', $request_id);
    oci_bind_by_name($stmt, ':emp_code', $emp_code);

    if (!oci_execute($stmt, OCI_NO_AUTO_COMMIT)) {
        $error = oci_error($stmt);
        logOracleError($error, $updateSql);
        oci_rollback($sql___func___con);
        oci_free_statement($stmt);
        apiResponse(false, 'Unable to verify OTP.', null, 500);
    }

    oci_free_statement($stmt);

    if (!oci_commit($sql___func___con)) {
        $error = oci_error($sql___func___con);
        logOracleError($error, $updateSql);
        oci_rollback($sql___func___con);
        apiResponse(false, 'Unable to commit OTP verification.', null, 500);
    }

    apiResponse(true, 'OTP verified successfully.', ['request_id' => $request_id], 200);

/* ==========================================================
   SAVE CONTACT
========================================================== */

} elseif ($action === 'save_contact') {

    $request_id = intval($_POST['request_id'] ?? 0);

    if ($request_id <= 0) apiResponse(false, 'Invalid request.', null, 400);
    if (!preg_match('/^[0-9]{10}$/', $cell)) apiResponse(false, 'Invalid mobile number.', null, 400);
    if (!filter_var($per_email, FILTER_VALIDATE_EMAIL)) apiResponse(false, 'Invalid personal email.', null, 400);

    $sql = '
        SELECT ID, OTP_AUTH, NEW_CELL, NEW_PER_EMAIL, NEW_M_STATUS
        FROM EPT_EMP_INFO_REQ
        WHERE ID = :request_id
          AND EMP_CODE = :emp_code
    ';

    $stmt = oci_parse($sql___func___con, $sql);

    if (!$stmt) {
        $error = oci_error($sql___func___con);
        logOracleError($error, $sql);
        apiResponse(false, 'Unable to prepare request validation.', null, 500);
    }

    oci_bind_by_name($stmt, ':request_id', $request_id);
    oci_bind_by_name($stmt, ':emp_code', $emp_code);

    if (!oci_execute($stmt)) {
        $error = oci_error($stmt);
        logOracleError($error, $sql);
        oci_free_statement($stmt);
        apiResponse(false, 'Unable to validate request.', null, 500);
    }

    $row = oci_fetch_assoc($stmt);
    oci_free_statement($stmt);

    if (!$row) apiResponse(false, 'Request not found.', null, 404);

    if (strtoupper(trim($row['OTP_AUTH'] ?? '')) === 'U') {
        apiResponse(false, 'These changes have already been saved.', null, 400);
    }
    if (strtoupper(trim($row['OTP_AUTH'] ?? '')) !== 'Y') {
        apiResponse(false, 'OTP verification is required.', null, 400);
    }

    /* One save per verified request: OTP_AUTH Y -> U (used). Claimed first, so the
       same request cannot be saved twice; given back if the update below fails. */
    $claimSql = "UPDATE EPT_EMP_INFO_REQ SET OTP_AUTH = 'U', CHG_ON = SYSDATE, CHG_BY = :emp_code
                  WHERE ID = :request_id AND EMP_CODE = :emp_code AND OTP_AUTH = 'Y'";
    $claim = oci_parse($sql___func___con, $claimSql);
    oci_bind_by_name($claim, ':request_id', $request_id);
    oci_bind_by_name($claim, ':emp_code', $emp_code);
    if (!@oci_execute($claim, OCI_COMMIT_ON_SUCCESS) || oci_num_rows($claim) !== 1) {
        logOracleError(oci_error($claim) ?: ['message' => 'request already used'], $claimSql);
        apiResponse(false, 'These changes have already been saved, or the request is no longer valid.', null, 400);
    }

    /* ======================================================
       UPDATE EVERY APPLICATION
       Mobile, personal email and marital status go to HRMS, EPP (employee + login),
       the SDL Hub login and SFM in one transaction (config/employeeSync.php).
       The values come from the OTP-verified request, not from the browser.
    ====================================================== */

    $hrmsConn = db_hrms();
    if (!$hrmsConn) {
        apiResponse(false, 'Database connection failed.', null, 500);
    }

    try {
        syncEmployeeIdentity($hrmsConn, (string)$emp_code, [
            'mobile'    => (string)($row['NEW_CELL'] ?? ''),
            'per_email' => (string)($row['NEW_PER_EMAIL'] ?? ''),
            'm_status'  => (string)($row['NEW_M_STATUS'] ?? ''),
        ], (string)$emp_code);

        if (!oci_commit($hrmsConn)) {
            $error = oci_error($hrmsConn);
            logOracleError($error, 'COMMIT employee contact sync');
            throw new RuntimeException('commit failed');
        }
    } catch (Throwable $e) {
        oci_rollback($hrmsConn);
        // Give the verified request back so the employee can press Submit again.
        $undo = oci_parse($sql___func___con, "UPDATE EPT_EMP_INFO_REQ SET OTP_AUTH = 'Y' WHERE ID = :request_id AND EMP_CODE = :emp_code AND OTP_AUTH = 'U'");
        oci_bind_by_name($undo, ':request_id', $request_id);
        oci_bind_by_name($undo, ':emp_code', $emp_code);
        @oci_execute($undo, OCI_COMMIT_ON_SUCCESS);
        apiResponse(false, 'Failed to update personal details. Nothing was changed.', null, 500);
    }

    unset($_SESSION['contact_otp_attempts'][(string)$request_id]);
    apiResponse(true, 'Personal details updated successfully.', ['request_id' => $request_id], 200);

/* =========================================================================
   SAVE ADDRESS
============================================================================ */

} elseif ($action === 'save_address') {

    $address = trim($_POST['address'] ?? '');
    $city = trim($_POST['city'] ?? '');
    $state = trim($_POST['state'] ?? '');
    $pincode = trim($_POST['pincode'] ?? '');
    $permnt_address = trim($_POST['permnt_address'] ?? '');
    $permnt_city = trim($_POST['permnt_city'] ?? '');
    $permnt_state = trim($_POST['permnt_state'] ?? '');
    $permnt_pincode = trim($_POST['permnt_pincode'] ?? '');

    if ($address === '') apiResponse(false, 'Current address is required.', null, 400);
    if ($city === '') apiResponse(false, 'Current city is required.', null, 400);
    if ($state === '') apiResponse(false, 'Current state is required.', null, 400);
    if (!preg_match('/^[0-9]{6}$/', $pincode)) apiResponse(false, 'Invalid current pincode.', null, 400);

    if ($permnt_address === '') apiResponse(false, 'Permanent address is required.', null, 400);
    if ($permnt_city === '') apiResponse(false, 'Permanent city is required.', null, 400);
    if ($permnt_state === '') apiResponse(false, 'Permanent state is required.', null, 400);
    if (!preg_match('/^[0-9]{6}$/', $permnt_pincode)) apiResponse(false, 'Invalid permanent pincode.', null, 400);

    // HR_EMPLOYEE_INFO keeps the GST state code ("27"): only a code from the list is saved.
    $stateList = hrMaster(db_hrms(), 'state');
    if ($stateList) {
        if (!isset($stateList[$state])) apiResponse(false, 'Select the current state from the list.', null, 400);
        if (!isset($stateList[$permnt_state])) apiResponse(false, 'Select the permanent state from the list.', null, 400);
    }

    /* ======================================================
       CHECK PENDING REQUEST - New, Transit (N, T)
    ====================================================== */

    $pendingSql = "
        SELECT
            ID,
            STATUS,
            ASON_DATE,
            NEW_ADDRESS,
            NEW_CITY,
            NEW_STATE,
            NEW_PINCODE,
            NEW_PERMNT_ADDRESS,
            NEW_PERMNT_CITY,
            NEW_PERMNT_STATE,
            NEW_PERMNT_PINCODE,
            DOC_NAME1,
            DOC_PATH1
        FROM EPT_HR_EMP_INFO_REQ
        WHERE EMP_CODE = :emp_code
          AND STATUS IN ('N', 'T')
        ORDER BY ID DESC
    ";

    $pendingStmt = oci_parse($sql___func___con, $pendingSql);

    if (!$pendingStmt) {
        $error = oci_error($sql___func___con);
        logOracleError($error, $pendingSql);
        apiResponse(false, 'Unable to check existing address request.', null, 500);
    }

    oci_bind_by_name($pendingStmt, ':emp_code', $emp_code);

    if (!oci_execute($pendingStmt)) {
        $error = oci_error($pendingStmt);
        logOracleError($error, $pendingSql);
        oci_free_statement($pendingStmt);
        apiResponse(false, 'Unable to check existing address request.', null, 500);
    }

    $pendingRequest = oci_fetch_assoc($pendingStmt);
    oci_free_statement($pendingStmt);

    if ($pendingRequest) {
        apiResponse(false, 'An address change request already exists and is pending for authorisation.', [
            'request_id' => $pendingRequest['ID'],
            'status' => $pendingRequest['STATUS'],
            'requested_on' => $pendingRequest['ASON_DATE'],
            'new_address' => [
                'address' => $pendingRequest['NEW_ADDRESS'] ?? '',
                'city' => $pendingRequest['NEW_CITY'] ?? '',
                'state' => $pendingRequest['NEW_STATE'] ?? '',
                'pincode' => $pendingRequest['NEW_PINCODE'] ?? ''
            ],
            'new_permanent_address' => [
                'address' => $pendingRequest['NEW_PERMNT_ADDRESS'] ?? '',
                'city' => $pendingRequest['NEW_PERMNT_CITY'] ?? '',
                'state' => $pendingRequest['NEW_PERMNT_STATE'] ?? '',
                'pincode' => $pendingRequest['NEW_PERMNT_PINCODE'] ?? ''
            ],
            'document' => [
                'name' => $pendingRequest['DOC_NAME1'] ?? '',
                'path' => $pendingRequest['DOC_PATH1'] ?? ''
            ]
        ], 400);
    }

    /* ======================================================
       ADDRESS PROOF VALIDATION & UPLOAD
    ====================================================== */

    if (!isset($_FILES['address_proof'])) {
        apiResponse(false, 'Address proof is required.', null, 400);
    }

    $file = $_FILES['address_proof'];

    if ($file['error'] !== UPLOAD_ERR_OK) {
        apiResponse(false, 'Unable to upload address proof.', null, 400);
    }

    $maxFileSize = 5 * 1024 * 1024;

    if (($file['size'] ?? 0) > $maxFileSize) {
        apiResponse(false, 'Address proof file must not exceed 5 MB.', null, 400);
    }

    $allowedExtensions = ['pdf', 'jpg', 'jpeg', 'png'];
    $originalName = basename($file['name']);
    $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));

    if (!in_array($extension, $allowedExtensions, true)) {
        apiResponse(false, 'Invalid address proof file type.', null, 400);
    }

    $allowedMimeTypes = ['application/pdf', 'image/jpeg', 'image/png'];

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mimeType = $finfo->file($file['tmp_name']);

    if (!in_array($mimeType, $allowedMimeTypes, true)) {
        apiResponse(false, 'Invalid address proof file content.', null, 400);
    }

    $uploadDir = documentRootPath(ADDRESS_PROOF_DIR) . '/';

    if (!is_dir($uploadDir) && !mkdir($uploadDir, 0755, true)) {
        apiResponse(false, 'Unable to create document directory.', null, 500);
    }

    $safeFileName = $emp_code . '_' . date('YmdHis') . '_address_proof.' . $extension;
    $targetFile = $uploadDir . $safeFileName;

    if (!move_uploaded_file($file['tmp_name'], $targetFile)) {
        apiResponse(false, 'Unable to save address proof.', null, 500);
    }

    $documentPath = ADDRESS_PROOF_DIR . '/' . $safeFileName;

    /* ======================================================
       FETCH ALL REQUIRED READ DATA BEFORE STARTING TRANSACTIONS
    ====================================================== */

    $masterSql = '
        SELECT
            MOBILE_NO AS CELL,
            EMAIL_ID_PER AS PER_EMAIL,
            CUR_ADD1,
            CUR_ADD2,
            CUR_ADD3,
            CUR_CITY AS CITY,
            CUR_STATE AS STATE,
            CUR_PIN AS PINCODE,
            PER_ADD1,
            PER_ADD2,
            PER_ADD3,
            PER_CITY,
            PER_STATE,
            PER_PIN,
            M_STATUS
        FROM EPT_BCS_EMPLOYEE
        WHERE EMP_CODE = :emp_code
    ';

    $stmt = oci_parse($sql___func___con, $masterSql);

    if (!$stmt) {
        $error = oci_error($sql___func___con);
        logOracleError($error, $masterSql);
        if (file_exists($targetFile)) @unlink($targetFile);
        apiResponse(false, 'Unable to prepare employee query.', null, 500);
    }

    oci_bind_by_name($stmt, ':emp_code', $emp_code);

    if (!oci_execute($stmt)) {
        $error = oci_error($stmt);
        logOracleError($error, $masterSql);
        oci_free_statement($stmt);
        if (file_exists($targetFile)) @unlink($targetFile);
        apiResponse(false, 'Unable to fetch employee details.', null, 500);
    }

    $employee = oci_fetch_assoc($stmt);
    oci_free_statement($stmt);

    if (!$employee) {
        if (file_exists($targetFile)) @unlink($targetFile);
        apiResponse(false, 'Employee details not found.', null, 404);
    }

    $oldAddress = trim(($employee['CUR_ADD1'] ?? '') . ' ' . ($employee['CUR_ADD2'] ?? '') . ' ' . ($employee['CUR_ADD3'] ?? ''));
    $oldPermanentAddress = trim(($employee['PER_ADD1'] ?? '') . ' ' . ($employee['PER_ADD2'] ?? '') . ' ' . ($employee['PER_ADD3'] ?? ''));

    $task = singRec("
        SELECT
            t.*,
            TO_CHAR(TRUNC(SYSDATE) + t.EXPIRY_DAYS, 'YYYY-MM-DD HH24:MI:SS') AS EXPDT
        FROM EPT_HR_TASK_MASTER t
        WHERE TASK_LABEL = 'Change Personal Info'
    ");

    if ($task === false || empty($task) || empty($task['ID']) || empty($task['EXPDT'])) {
        if (file_exists($targetFile)) @unlink($targetFile);
        apiResponse(false, 'Task configuration not found or incomplete for address details update.', null, 500);
    }

    $empOfficeInfo = singRec("
        SELECT
            o.DIVSN_ID,
            o.DEPT_ID
        FROM EPT_HR_EMP_OFFICE_DET o
        WHERE o.EMP_CODE = :emp_code
    ", [':emp_code' => $emp_code]);

    $DIVSN_ID = !empty($empOfficeInfo['DIVSN_ID']) ? $empOfficeInfo['DIVSN_ID'] : 0;
    $DEPT_ID = !empty($empOfficeInfo['DEPT_ID']) ? $empOfficeInfo['DEPT_ID'] : 0;
    $status = 'N';
    $tran_desc = "Employee address details update request submitted by employee {$emp_code} for authorization.";

    /* ======================================================
       EXECUTE ATOMIC INSERT TRANSACTIONS
    ====================================================== */

    $request_id = null;

    $insertSql = "
        INSERT INTO EPT_HR_EMP_INFO_REQ
        (
            ASON_DATE,
            EMP_CODE,
            CELL,
            PER_EMAIL,
            ADDRESS,
            CITY,
            STATE,
            PINCODE,
            PERMNT_ADDRESS,
            PERMNT_CITY,
            PERMNT_STATE,
            PERMNT_PINCODE,
            M_STATUS,
            NEW_ADDRESS,
            NEW_CITY,
            NEW_STATE,
            NEW_PINCODE,
            NEW_PERMNT_ADDRESS,
            NEW_PERMNT_CITY,
            NEW_PERMNT_STATE,
            NEW_PERMNT_PINCODE,
            DOC_NAME1,
            DOC_PATH1,
            STATUS,
            OTP_AUTH,
            CHG_ON,
            CHG_BY
        )
        VALUES
        (
            SYSDATE,
            :emp_code,
            :cell,
            :per_email,
            :old_address,
            :old_city,
            :old_state,
            :old_pincode,
            :old_perm_address,
            :old_perm_city,
            :old_perm_state,
            :old_perm_pincode,
            :m_status,
            :new_address,
            :new_city,
            :new_state,
            :new_pincode,
            :new_perm_address,
            :new_perm_city,
            :new_perm_state,
            :new_perm_pincode,
            :doc_name,
            :doc_path,
            :status,
            'Y',
            SYSDATE,
            :chg_by
        )
        RETURNING ID INTO :request_id
    ";

    $stmt = oci_parse($sql___func___con, $insertSql);

    if (!$stmt) {
        $error = oci_error($sql___func___con);
        logOracleError($error, $insertSql);
        if (file_exists($targetFile)) @unlink($targetFile);
        apiResponse(false, 'Unable to prepare address request.', null, 500);
    }

    oci_bind_by_name($stmt, ':emp_code', $emp_code);
    oci_bind_by_name($stmt, ':cell', $employee['CELL']);
    oci_bind_by_name($stmt, ':per_email', $employee['PER_EMAIL']);
    oci_bind_by_name($stmt, ':old_address', $oldAddress);
    oci_bind_by_name($stmt, ':old_city', $employee['CITY']);
    oci_bind_by_name($stmt, ':old_state', $employee['STATE']);
    oci_bind_by_name($stmt, ':old_pincode', $employee['PINCODE']);
    oci_bind_by_name($stmt, ':old_perm_address', $oldPermanentAddress);
    oci_bind_by_name($stmt, ':old_perm_city', $employee['PER_CITY']);
    oci_bind_by_name($stmt, ':old_perm_state', $employee['PER_STATE']);
    oci_bind_by_name($stmt, ':old_perm_pincode', $employee['PER_PIN']);
    oci_bind_by_name($stmt, ':m_status', $employee['M_STATUS']);
    oci_bind_by_name($stmt, ':new_address', $address);
    oci_bind_by_name($stmt, ':new_city', $city);
    oci_bind_by_name($stmt, ':new_state', $state);
    oci_bind_by_name($stmt, ':new_pincode', $pincode);
    oci_bind_by_name($stmt, ':new_perm_address', $permnt_address);
    oci_bind_by_name($stmt, ':new_perm_city', $permnt_city);
    oci_bind_by_name($stmt, ':new_perm_state', $permnt_state);
    oci_bind_by_name($stmt, ':new_perm_pincode', $permnt_pincode);
    oci_bind_by_name($stmt, ':doc_name', $originalName);
    oci_bind_by_name($stmt, ':doc_path', $documentPath);
    oci_bind_by_name($stmt, ':status', $status);
    oci_bind_by_name($stmt, ':chg_by', $emp_code);
    oci_bind_by_name($stmt, ':request_id', $request_id, 10);

    if (!oci_execute($stmt, OCI_NO_AUTO_COMMIT)) { 
        $error = oci_error($stmt);
        logOracleError($error, $insertSql);
        oci_rollback($sql___func___con);
        oci_free_statement($stmt);
        if (file_exists($targetFile)) @unlink($targetFile);
        apiResponse(false, 'Unable to create address request.', null, 500);
    }

    oci_free_statement($stmt);

    if (empty($request_id)) {
        oci_rollback($sql___func___con);
        if (file_exists($targetFile)) @unlink($targetFile);
        apiResponse(false, 'Address request was created but request ID could not be generated.', null, 500);
    }

    $user_task_id = null;

    /* ==========================================================
       RESOLVE CLIENT IP ADDRESS
    ========================================================== */

    // Client IP for the task log (X-Forwarded-For only from trusted proxies, see config/logger.php)

    $clientIp = authClientIp();

    $taskInsertSql = "
        INSERT INTO EPT_HR_USER_TASKS
        (           
            TASK_ID,
            STATUS,
            TRAN_CODE,
            TASK_TYPE,
            TRAN_DESC,
            TASK_GRP_DESC,
            EMP_CODE_FOR,
            REMARKS,
            COMP_ID,
            DIVSN_ID,
            DEPT_ID,
            EXPIRE_ON,
            CREATED_ON,
            CREATED_BY,
            IP_ADDR
        )
            
        VALUES
        (           
            :task_id,
            'O',
            :tran_code,
            'A',
            :tran_desc,
            :task_grp_desc,
            NULL,   -- EMP_CODE_FOR: unassigned, so HR users with this task access get it (the requester is CREATED_BY)
            'SENT FOR CONFIRMATION',
            1,
            :divsn_id,
            :dept_id,
            TO_DATE(:expire_on, 'YYYY-MM-DD HH24:MI:SS'),
            SYSDATE,
            :created_by,
            :ip_addr
        )
        RETURNING ID INTO :user_task_id
    ";

    $taskStmt = oci_parse($sql___func___con, $taskInsertSql);

    if (!$taskStmt) {
        $error = oci_error($sql___func___con);
        logOracleError($error, $taskInsertSql);
        oci_rollback($sql___func___con);
        if (file_exists($targetFile)) @unlink($targetFile);
        apiResponse(false, 'Unable to prepare authorization task.', null, 500);
    }

    oci_bind_by_name($taskStmt, ':task_id', $task['ID']);
    oci_bind_by_name($taskStmt, ':tran_code', $request_id);
    oci_bind_by_name($taskStmt, ':tran_desc', $tran_desc);
    oci_bind_by_name($taskStmt, ':task_grp_desc', $task['TASK_LABEL']);
    oci_bind_by_name($taskStmt, ':divsn_id', $DIVSN_ID);
    oci_bind_by_name($taskStmt, ':dept_id', $DEPT_ID);
    oci_bind_by_name($taskStmt, ':expire_on', $task['EXPDT']);
    oci_bind_by_name($taskStmt, ':created_by', $emp_code);
    oci_bind_by_name($taskStmt, ':user_task_id', $user_task_id, 10);
    oci_bind_by_name($taskStmt, ':ip_addr', $clientIp, 100);

    if (!oci_execute($taskStmt, OCI_NO_AUTO_COMMIT)) {
        $error = oci_error($taskStmt);
        logOracleError($error, $taskInsertSql);
        oci_rollback($sql___func___con);
        oci_free_statement($taskStmt);
        if (file_exists($targetFile)) @unlink($targetFile);
        apiResponse(false, 'Unable to create authorization task for address details update.', null, 500);
    }

    oci_free_statement($taskStmt);

    if (empty($user_task_id)) {
        oci_rollback($sql___func___con);
        if (file_exists($targetFile)) @unlink($targetFile);
        apiResponse(false, 'Authorization task was created but task reference ID could not be generated.', null, 500);
    }

    /* ======================================================
       FIXED: CHANGED "TASKID" TO "TASK_ID"
    ====================================================== */
    $updateReqSql = "
        UPDATE EPT_HR_EMP_INFO_REQ
        SET TASK_ID = :user_task_id
        WHERE ID = :request_id
    ";

    $updateReqStmt = oci_parse($sql___func___con, $updateReqSql);

    if (!$updateReqStmt) {
        $error = oci_error($sql___func___con);
        logOracleError($error, $updateReqSql);
        oci_rollback($sql___func___con);
        if (file_exists($targetFile)) @unlink($targetFile);
        apiResponse(false, 'Unable to prepare update for task linkage.', null, 500);
    }

    oci_bind_by_name($updateReqStmt, ':user_task_id', $user_task_id);
    oci_bind_by_name($updateReqStmt, ':request_id', $request_id);

    if (!oci_execute($updateReqStmt, OCI_NO_AUTO_COMMIT)) {
        $error = oci_error($updateReqStmt);
        logOracleError($error, $updateReqSql);
        oci_rollback($sql___func___con);
        oci_free_statement($updateReqStmt);
        if (file_exists($targetFile)) @unlink($targetFile);
        apiResponse(false, 'Unable to link authorization task to request.', null, 500);
    }

    oci_free_statement($updateReqStmt);

    if (!oci_commit($sql___func___con)) {
        $error = oci_error($sql___func___con);
        logOracleError($error, 'Address request and authorization task commit');
        oci_rollback($sql___func___con);
        if (file_exists($targetFile)) @unlink($targetFile);
        apiResponse(false, 'Unable to complete address details update request.', null, 500);
    }

    apiResponse(true, 'Address change request submitted successfully for authorisation.', [
        'request_id'   => $request_id,
        'user_task_id' => $user_task_id,
        'status'       => $status
    ], 200);

} else {

    apiResponse(false, 'Invalid request action.', null, 400);
}
<?php
/*
 * Profile: unlock the masked key data with an OTP emailed to the employee's
 * official address (COM_EMAIL), the same address Forgot Password uses.
 *
 *   POST action=send_otp            -> emails a 6-digit OTP
 *   POST action=verify, otp=123456  -> unlocks for PROFILE_REVEAL_MINUTES
 *   POST action=hide                -> masks the data again straight away
 *
 * The OTP is kept hashed in the PHP session, so nothing is stored in the DB
 * apart from the queued mail.
 *
 * Development ([otp] debug = 1 in the server config, see config/sms.php): no mail
 * is queued and the OTP is returned as test_otp (the frontend logs it in dev mode).
 */
require_once __DIR__ . '/../../config/path.php';

require_once __DIR__ . '/../../config/session.php';
require_once __DIR__ . '/../../cors.php';
require_once __DIR__ . '/../../config/db.php';

$sql___func___con = db_eportal();

require_once __DIR__ . '/../../config/functions.php';
require_once __DIR__ . '/../../config/utils.php';
require_once __DIR__ . '/../../config/emp_func.php';
require_once __DIR__ . '/../../config/profileMask.php';
require_once __DIR__ . '/../../config/sms.php';   // otpDebug()

header('Content-Type: application/json; charset=UTF-8');

try {
    $empCode = (string)($_SESSION['emp_code'] ?? '');
    if ($empCode === '') {
        apiResponse(false, 'Unauthorized access', null, 401);
    }

    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        apiResponse(false, 'Invalid request method.', null, 405);
    }

    $input = $_POST;
    if (!$input) {
        $json = json_decode((string)file_get_contents('php://input'), true);
        $input = is_array($json) ? $json : [];
    }
    $action = (string)($input['action'] ?? '');

    /* ---------------- hide again ---------------- */
    if ($action === 'hide') {
        unset($_SESSION['profile_reveal_until'], $_SESSION['profile_reveal_emp']);
        apiResponse(true, 'Details hidden.', ['masked' => true]);
    }

    /* ---------------- send OTP ---------------- */
    if ($action === 'send_otp') {
        $last = $_SESSION['profile_otp'] ?? null;
        if ($last && ($last['emp'] ?? '') === $empCode && time() - (int)$last['sent_at'] < PROFILE_OTP_RESEND_SECONDS) {
            $wait = PROFILE_OTP_RESEND_SECONDS - (time() - (int)$last['sent_at']);
            // That OTP is still valid: the screen shows the OTP box (otp_pending) to enter it.
            apiResponse(false, "An OTP was already sent less than a minute ago. Please enter it below, or request a new one in {$wait} seconds.", [
                'resend_in'     => $wait,
                'otp_pending'   => time() < (int)($last['expires'] ?? 0),
                'email'         => (string)($last['email'] ?? ''),
                'valid_minutes' => PROFILE_OTP_VALID_MINUTES,
            ]);
        }

        $emp = singRec("
            SELECT TRIM(HEI.COM_EMAIL) COM_EMAIL,
                   TRIM(HEI.FNAME)     FNAME
            FROM EPT_HR_EMPLOYEE_INFO HEI
            WHERE HEI.EMP_CODE = :emp_code
        ", [':emp_code' => $empCode]) ?: [];

        $email = strtolower((string)($emp['COM_EMAIL'] ?? ''));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            apiResponse(false, 'No official email address is registered on your profile. Please contact HR.');
        }
        $debug = otpDebug();
        // MAIL_SKIP_EMAILS is not checked: it keeps notification mails (outdoor duty, ticket booking)
        // from an address, not the OTP the employee asks for themselves.

        $otp = (string)random_int(100000, 999999);
        $name = ucwords(strtolower((string)($emp['FNAME'] ?? ''))) ?: 'Employee';
        $minutes = PROFILE_OTP_VALID_MINUTES;

        $body = 'Dear ' . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . ',<br><br>'
            . 'We received a request to view the protected details on your SDL Hub profile '
            . '(mobile, personal email, bank account, PAN, Aadhaar, UAN and ESI).<br><br>'
            . 'Your OTP is: <b style="font-size:18px;letter-spacing:3px;">' . $otp . '</b><br><br>'
            . "This OTP is valid for {$minutes} minutes. Do not share it with anyone.<br>"
            . 'If you did not make this request, please change your password and inform IT.<br><br>'
            . 'Regards,<br>SDL Hub';

        if (!$debug) {
            startQry();
            $mailId = queueEportalMail('SDL Hub profile OTP', $body, $email, null, 'Profile View OTP', $empCode, true);
            $ok = endQry();

            if (!$ok || !$mailId) {
                apiResponse(false, 'Unable to send the OTP email. Please try again later.', null, 500);
            }
        }

        $_SESSION['profile_otp'] = [
            'emp'      => $empCode,
            'email'    => maskProfileEmail($email),
            'hash'     => password_hash($otp, PASSWORD_DEFAULT),
            'sent_at'  => time(),
            'expires'  => time() + PROFILE_OTP_VALID_MINUTES * 60,
            'attempts' => 0,
        ];

        $masked = maskProfileEmail($email);
        $data = [
            'email'         => $masked,
            'valid_minutes' => PROFILE_OTP_VALID_MINUTES,
            'resend_in'     => PROFILE_OTP_RESEND_SECONDS,
        ];
        if ($debug) {
            // Development only: no email is sent, so hand the OTP to the screen.
            $data['test_otp'] = $otp;
            apiResponse(true, "Development mode, no email sent. Your OTP is {$otp}.", $data);
        }
        apiResponse(true, "OTP sent to your official email {$masked}.", $data);
    }

    /* ---------------- verify OTP ---------------- */
    if ($action === 'verify') {
        $otp = trim((string)($input['otp'] ?? ''));
        if (!preg_match('/^\d{6}$/', $otp)) {
            apiResponse(false, 'Enter the 6-digit OTP.', ['field' => 'otp']);
        }

        $rec = $_SESSION['profile_otp'] ?? null;
        if (!$rec || ($rec['emp'] ?? '') !== $empCode) {
            apiResponse(false, 'Please request an OTP first.', ['field' => 'otp']);
        }
        if (time() > (int)$rec['expires']) {
            unset($_SESSION['profile_otp']);
            apiResponse(false, 'This OTP has expired. Please request a new one.', ['field' => 'otp']);
        }
        if ((int)$rec['attempts'] >= PROFILE_OTP_MAX_ATTEMPTS) {
            unset($_SESSION['profile_otp']);
            apiResponse(false, 'Too many wrong attempts. Please request a new OTP.', ['field' => 'otp']);
        }

        if (!password_verify($otp, (string)$rec['hash'])) {
            $_SESSION['profile_otp']['attempts'] = (int)$rec['attempts'] + 1;
            $left = PROFILE_OTP_MAX_ATTEMPTS - $_SESSION['profile_otp']['attempts'];
            if ($left <= 0) {
                unset($_SESSION['profile_otp']);
                apiResponse(false, 'Too many wrong attempts. Please request a new OTP.', ['field' => 'otp']);
            }
            apiResponse(false, "Incorrect OTP. {$left} attempt(s) left.", ['field' => 'otp']);
        }

        unset($_SESSION['profile_otp']);
        $_SESSION['profile_reveal_until'] = time() + PROFILE_REVEAL_MINUTES * 60;
        $_SESSION['profile_reveal_emp'] = $empCode;

        apiResponse(true, 'Verified. Your details are visible for ' . PROFILE_REVEAL_MINUTES . ' minutes.', [
            'masked'              => false,
            'reveal_seconds_left' => PROFILE_REVEAL_MINUTES * 60,
        ]);
    }

    apiResponse(false, 'Invalid action.', null, 400);

} catch (Throwable $e) {
    logOracleError(['message' => $e->getMessage()], 'profileRevealOtp.php');
    apiResponse(false, 'Unable to process your request.', null, 500);
}

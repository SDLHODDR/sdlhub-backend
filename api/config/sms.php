<?php
/*
 * SMS (cell24x7 DLT gateway) and the OTP debug switch, for every portal.
 *
 * The gateway login is NOT kept in git: it is read from the server config
 * (/etc/sdlhub/db.ini, see config/db.php):
 *
 *   [sms]
 *   url    = https://sms.cell24x7.com:1111/mspProducerM/sendSMS
 *   user   = ...
 *   pass   = "..."
 *   sender = AyHelp
 *
 *   [otp]
 *   debug = 0        ; 1 only on a development machine: OTPs are not sent, but returned
 *
 * DLT rule: every message must match its registered template word for word,
 * with only the variable parts (e.g. the OTP) changed.
 */

require_once __DIR__ . '/db.php';

/** Development switch: true = OTPs are not sent by SMS / email but returned to the browser. */
function otpDebug(): bool
{
    $value = strtolower(trim((string)(serverConfig('otp')['debug'] ?? '0')));
    return in_array($value, ['1', 'true', 'yes', 'on'], true);
}

/** True when the [sms] section is filled in. */
function smsConfigured(): bool
{
    $sms = serverConfig('sms');
    return !empty($sms['url']) && !empty($sms['user']) && isset($sms['pass']);
}

/**
 * Sends one SMS. Never throws; returns true when the gateway accepted it.
 * $mobile: Indian mobile number (the last 10 digits are used).
 * In OTP debug mode nothing is sent and true is returned.
 */
function smsSend(string $mobile, string $message, string $templateId): bool
{
    if (otpDebug()) {
        return true;
    }

    $mobile = preg_replace('/[^0-9]/', '', $mobile);
    if (strlen($mobile) > 10) {
        $mobile = substr($mobile, -10);
    }
    if (strlen($mobile) !== 10) {
        return false;
    }
    if (!smsConfigured()) {
        error_log('SDL Hub: SMS not sent, the [sms] section of the server config is missing.');
        return false;
    }

    $sms = serverConfig('sms');
    $url = $sms['url'] . '?' . http_build_query([
        'user'   => $sms['user'],
        'pwd'    => $sms['pass'],
        'sender' => $sms['sender'] ?? '',
        'mobile' => $mobile,
        'msg'    => $message,
        'mt'     => '0',
        'tempId' => $templateId,
    ], '', '&', PHP_QUERY_RFC3986);

    $curl = curl_init($url);
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT        => 10,
    ]);
    $response = curl_exec($curl);
    $status = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $error = curl_error($curl);
    curl_close($curl);

    if ($response === false || $status >= 400) {
        // The URL holds the password: log only the outcome.
        $msg = "SMS to ...". substr($mobile, -4) . " failed (HTTP {$status}): {$error}";
        error_log('SDL Hub: ' . $msg);
        if (function_exists('writeErrorLog')) {
            @writeErrorLog($msg);
        }
        return false;
    }
    return true;
}

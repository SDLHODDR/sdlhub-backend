<?php
/*
 * GET ?prd=YYYYMM  -> the logged-in employee's payslip PDF for that month,
 * fetched from EPP (shown in the My Documents iframe).
 *
 * Only the month comes from the browser. The employee is always the one in the
 * session and the EPP URL is built here (payslipCommon.php), so nobody can open
 * another employee's payslip by editing the link.
 */

require_once __DIR__ . "/../../config/session.php";
require_once __DIR__ . "/../../config/db.php";

$sql___func___con = db_eportal();

require_once __DIR__ . "/../../config/functions.php";
require_once __DIR__ . "/../../config/env.php";
require_once __DIR__ . "/payslipCommon.php";

function payslipFail(int $code, string $message): void
{
    http_response_code($code);
    header("Content-Type: text/plain; charset=UTF-8");
    exit($message);
}

if (empty($_SESSION['emp_code'])) {
    payslipFail(401, "Your session has ended. Please log in again.");
}

$empCode = trim((string)$_SESSION['emp_code']);
session_write_close();

$prdCode = (string)($_GET['prd'] ?? '');
if (!preg_match('/^\d{4}(0[1-9]|1[0-2])$/', $prdCode)) {
    payslipFail(400, "Invalid payslip month.");
}

$employee = payslipEmployee($empCode);
if (empty($employee) || !payslipExists($empCode, $prdCode)) {
    payslipFail(404, "Payslip not found.");
}

$ch = curl_init(payslipRemoteUrl($empCode, $employee, $prdCode));
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER  => true,
    CURLOPT_FOLLOWLOCATION  => true,
    CURLOPT_MAXREDIRS       => 3,
    CURLOPT_PROTOCOLS       => CURLPROTO_HTTPS,
    CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
    CURLOPT_SSL_VERIFYPEER  => true,
    CURLOPT_SSL_VERIFYHOST  => 2,
    CURLOPT_CONNECTTIMEOUT  => 10,
    CURLOPT_TIMEOUT         => 30,
    CURLOPT_USERAGENT       => 'SDLHub-Payslip',
]);

$response = curl_exec($ch);
$httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
$curlError = curl_error($ch);
curl_close($ch);

if ($response === false || $httpCode !== 200) {
    writeErrorLog("Payslip.pdf.php: EPP fetch failed for {$empCode} {$prdCode} (HTTP {$httpCode}) {$curlError}");
    payslipFail(502, "The payslip could not be loaded right now. Please try again later.");
}

$filename = substr($prdCode, 0, 4) . '-' . substr($prdCode, 4, 2) . '-Payslip.pdf';

header("Content-Type: application/pdf");
header('Content-Disposition: inline; filename="' . $filename . '"');
header("Cache-Control: private, no-store");
header("X-Content-Type-Options: nosniff");

echo $response;
exit;

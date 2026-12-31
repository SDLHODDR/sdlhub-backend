<?php
/*
 * Notification History page: the logged-in user's own notifications between two dates
 * (read and unread), for the ones the bell panel no longer lists (its Archived tab keeps
 * only this month's, see getNotifications.php).
 *
 * GET ?portal=eportal|hrms&from=YYYY-MM-DD&to=YYYY-MM-DD   (at most one year apart)
 * -> { rows: [{ ID, ASON_DATE, ATTN_TYPE, DESCR, VIEWED_ON }], from, to }
 *    ASON_DATE / VIEWED_ON as "YYYY-MM-DD HH24:MI" (VIEWED_ON null = unread).
 */
ob_start();

define('CURRENT_PORTAL', 'hrms');
require_once __DIR__ . "/../../config/session.php";
require_once __DIR__ . "/../../cors.php";
require_once __DIR__ . "/../../config/db.php";
require_once __DIR__ . "/../../config/validateCsrf.php";

// Same database choice as the list: EPT_NOTIFICATION is in EPORTAL, HR_NOTIFICATION in HRMS.
$portalParam = (($_GET['portal'] ?? '') === 'eportal') ? 'eportal' : 'hrms';
$conn = $portalParam === 'eportal' ? db_eportal() : db_hrms();
$sql___func___con = $conn;

require_once __DIR__ . "/../../config/functions.php";
require_once __DIR__ . "/../../config/utils.php";

header("Content-Type: application/json");

const NH_MAX_DAYS = 366;
const NH_MAX_ROWS = 5000;

if (!$sql___func___con) {
    apiResponse(false, "Database connection failed.", null, 500);
}

$empCode = $_SESSION['emp_code'] ?? $_SESSION['EmpCode'] ?? '';
if (empty($empCode)) {
    apiResponse(false, "Unauthorized access.", null, 401);
}
session_write_close();

$from = trim((string)($_GET['from'] ?? ''));
$to = trim((string)($_GET['to'] ?? ''));
$fromDate = DateTime::createFromFormat('!Y-m-d', $from);
$toDate = DateTime::createFromFormat('!Y-m-d', $to);

$errors = [];
if (!$fromDate || $fromDate->format('Y-m-d') !== $from) $errors['from'] = "Please choose the From Date.";
if (!$toDate || $toDate->format('Y-m-d') !== $to) $errors['to'] = "Please choose the To Date.";
if (!$errors && $fromDate > $toDate) $errors['to'] = "To Date can't be before From Date.";
if (!$errors && (int)$fromDate->diff($toDate)->days >= NH_MAX_DAYS) {
    $errors['to'] = "Please choose at most one year.";
}
if ($errors) {
    apiResponse(false, reset($errors), null, 400, $errors);
}

$table = fetchNoficaitonTable($portalParam);

try {
    $rows = multiRec(
        "SELECT * FROM (
            SELECT ID, ATTN_TYPE, DESCR,
                   TO_CHAR(ASON_DATE, 'YYYY-MM-DD HH24:MI') AS ASON_DATE,
                   TO_CHAR(VIEWED_ON, 'YYYY-MM-DD HH24:MI') AS VIEWED_ON
              FROM {$table}
             WHERE EMP_CODE = :emp_code
               AND ASON_DATE >= TO_DATE(:from_date, 'YYYY-MM-DD')
               AND ASON_DATE < TO_DATE(:to_date, 'YYYY-MM-DD') + 1
             ORDER BY ASON_DATE DESC, ID DESC
         ) WHERE ROWNUM <= " . NH_MAX_ROWS,
        [':emp_code' => $empCode, ':from_date' => $from, ':to_date' => $to]
    );

    $out = [];
    foreach ($rows as $r) {
        $out[] = [
            'ID' => $r['ID'],
            'ASON_DATE' => $r['ASON_DATE'],
            'ATTN_TYPE' => $r['ATTN_TYPE'],
            // As in getNotifications.php: undo multiRec()'s escaping of saved HTML number codes.
            'DESCR' => preg_replace('/&amp;#(\d{2,7});/', '&#$1;', (string)$r['DESCR']),
            'VIEWED_ON' => $r['VIEWED_ON'] ?: null,
        ];
    }

    apiResponse(true, "Notifications fetched successfully.", [
        'rows' => $out,
        'from' => $from,
        'to' => $to,
        'limited' => count($out) >= NH_MAX_ROWS,
    ]);
} catch (Throwable $e) {
    logOracleError(["message" => $e->getMessage()], "getNotificationHistory.php");
    apiResponse(false, "Unable to load notifications.", null, 500);
}

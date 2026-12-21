<?php
/*
 * "Happy Birthday" popup for the logged-in employee (Maintenance > Birthday Greetings sets the text).
 * GET  -> null when it is not their birthday or they have already clicked "Thank you!";
 *         else { title, message (HTML), signedBy, firstName, wishCount }
 *         wishCount: colleagues' wishes for this birthday (EPT_USER_MESSAGES, the header cake icon).
 * POST -> "Thank you!": not shown again for this birthday.
 */
require_once __DIR__ . "/../../config/session.php";
require_once __DIR__ . "/../../cors.php";
require_once __DIR__ . "/../../config/db.php";
require_once __DIR__ . "/../../config/validateCsrf.php";

$sql___func___con = db_eportal();

require_once __DIR__ . "/../../config/functions.php";
require_once __DIR__ . "/../../config/utils.php";
require_once __DIR__ . "/../common/birthdayGreeting.php";

header("Content-Type: application/json");

if (empty($_SESSION["emp_code"])) {
    apiResponse(false, "Unauthorized Access.", null, 401);
}
$empCode = trim((string)$_SESSION["emp_code"]);
// Only reads the session: release its lock so the page's other calls do not wait.
session_write_close();

try {
    $me = singRec("
        SELECT E.EMP_FNAME, E.EMP_LNAME,
               CASE WHEN EXISTS (SELECT 1 FROM EPT_BDAY_GREETING_SEEN S
                                  WHERE S.EMP_CODE = E.EMP_CODE AND S.BDAY_DATE = TRUNC(SYSDATE)) THEN 'Y' ELSE 'N' END AS SEEN
          FROM EPT_BCS_EMPLOYEE E
         WHERE E.EMP_CODE = :emp AND " . bdgIsBirthdayTodaySql('E'), [':emp' => $empCode]);
    $isBirthday = !empty($me['EMP_FNAME']) || !empty($me['EMP_LNAME']);

    if ($_SERVER["REQUEST_METHOD"] === "GET") {
        if (!$isBirthday || $me['SEEN'] === 'Y') {
            apiResponse(true, "No birthday greeting.", null);
        }
        $me = plainRec($me);
        [$first, $full] = bdgNames($me['EMP_FNAME'], $me['EMP_LNAME']);
        $g = bdgTodayGreeting();

        // Colleagues' wishes for this birthday, the advance ones included (as birthdayWishes.php)
        $wishes = singRec("
            SELECT COUNT(*) AS N FROM EPT_USER_MESSAGES M
             WHERE M.CREATED_FOR = :emp AND M.CREATED_ON >= TRUNC(SYSDATE) - " . WISH_ADVANCE_DAYS,
            [':emp' => $empCode]);

        apiResponse(true, "Birthday greeting loaded.", [
            'title'     => bdgPersonalise((string)$g['TITLE'], $first, $full, false),
            'message'   => bdgPersonalise((string)$g['MESSAGE'], $first, $full, true),
            'signedBy'  => (string)$g['SIGNED_BY'],
            'firstName' => $first,
            'wishCount' => (int)($wishes['N'] ?? 0),
        ]);
    }

    if ($_SERVER["REQUEST_METHOD"] !== "POST") {
        apiResponse(false, "Invalid request method.", null, 405);
    }
    if (!$isBirthday) {
        apiResponse(true, "Noted.");   // the day is over: nothing to record
    }

    $g = bdgTodayGreeting();
    // Once per birthday (unique key); a second click or a second tab changes nothing.
    startQry();
    executeQry("
        INSERT INTO EPT_BDAY_GREETING_SEEN (EMP_CODE, BDAY_DATE, GREETING_ID, SEEN_ON)
        SELECT :emp, TRUNC(SYSDATE), :gid, SYSDATE FROM DUAL
         WHERE NOT EXISTS (SELECT 1 FROM EPT_BDAY_GREETING_SEEN S WHERE S.EMP_CODE = :emp AND S.BDAY_DATE = TRUNC(SYSDATE))",
        '', '', [':emp' => $empCode, ':gid' => $g['ID']]);
    if (!endQry()) {
        apiResponse(false, "Unable to save. Please try again.", null, 500);
    }
    apiResponse(true, "Noted.");
} catch (Throwable $e) {
    logOracleError(['message' => $e->getMessage(), 'file' => $e->getFile(), 'line' => $e->getLine()], 'myGreeting.php');
    apiResponse(false, "Unable to load the birthday greeting.", null, 500);
}

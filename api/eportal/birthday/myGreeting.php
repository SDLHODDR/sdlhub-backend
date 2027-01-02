<?php
/*
 * Birthday / work anniversary popup for the logged-in employee
 * (Maintenance > Birthday & Anniversary Greetings sets the text).
 * GET  -> { greetings: [ { type: B|W, title, message (HTML), signedBy, firstName, years, wishCount } ] }
 *         today's occasions not yet thanked, birthday first; empty when none. An occasion not thanked on
 *         its day (absent) comes as a belated greeting (belated: true) on the next working day only
 *         (holidays / weekly offs in between are skipped).
 *         wishCount (birthday): colleagues' wishes (EPT_USER_MESSAGES, the header cake icon).
 * POST { type: B|W } -> "Thank you!": that greeting (or its belated one) is not shown again for this occasion.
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

/* "Y" when $type has been thanked for its latest occasion (today, or the day a belated one is for) */
function bdgSeenSql(string $type): string
{
    return "CASE WHEN EXISTS (SELECT 1 FROM EPT_BDAY_GREETING_SEEN S
                               WHERE S.EMP_CODE = E.EMP_CODE AND S.GREETING_TYPE = '$type'
                                 AND S.BDAY_DATE = " . bdgLastOccasionSql($type, 'E') . ") THEN 'Y' ELSE 'N' END";
}

try {
    // Which occasions are today, and which are already thanked (one row, or none)
    $me = singRec("
        SELECT E.EMP_FNAME, E.EMP_LNAME,
               CASE WHEN " . bdgIsTodaySql(BDG_BIRTHDAY, 'E') . " THEN 'Y' ELSE 'N' END AS IS_B,
               CASE WHEN " . bdgIsTodaySql(BDG_ANNIVERSARY, 'E') . " THEN 'Y' ELSE 'N' END AS IS_W,
               CASE WHEN " . bdgIsBelatedSql(BDG_BIRTHDAY, 'E') . " THEN 'Y' ELSE 'N' END AS LATE_B,
               CASE WHEN " . bdgIsBelatedSql(BDG_ANNIVERSARY, 'E') . " THEN 'Y' ELSE 'N' END AS LATE_W,
               TO_CHAR(" . bdgLastOccasionSql(BDG_BIRTHDAY, 'E') . ", 'YYYY-MM-DD') AS DAY_B,
               TO_CHAR(" . bdgLastOccasionSql(BDG_ANNIVERSARY, 'E') . ", 'YYYY-MM-DD') AS DAY_W,
               " . bdgSeenSql(BDG_BIRTHDAY) . " AS SEEN_B,
               " . bdgSeenSql(BDG_ANNIVERSARY) . " AS SEEN_W,
               " . bdgYearsSql('E') . " AS YEARS
          FROM EPT_BCS_EMPLOYEE E
         WHERE E.EMP_CODE = :emp", [':emp' => $empCode]);
    $today = [
        BDG_BIRTHDAY    => ($me['IS_B'] ?? 'N') === 'Y',
        BDG_ANNIVERSARY => ($me['IS_W'] ?? 'N') === 'Y',
    ];
    // The occasion's date (YYYY-MM-DD): the day the thanks are recorded for
    $dayOf = [BDG_BIRTHDAY => (string)($me['DAY_B'] ?? ''), BDG_ANNIVERSARY => (string)($me['DAY_W'] ?? '')];
    // Not thanked on the day (absent): a belated greeting on the next working day only
    // (only holidays / weekly offs between the occasion and today).
    $todayYmd = (new DateTime('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
    $belated = [];
    foreach ([BDG_BIRTHDAY, BDG_ANNIVERSARY] as $type) {
        $belated[$type] = ($me['LATE_' . $type] ?? 'N') === 'Y' && ($me['SEEN_' . $type] ?? 'N') !== 'Y'
            && bdgOnlyOffDaysBetween($empCode, $dayOf[$type], $todayYmd);
    }

    if ($_SERVER["REQUEST_METHOD"] === "GET") {
        $greetings = [];
        if (in_array(true, $today, true) || in_array(true, $belated, true)) {
            $me = plainRec($me);
            [$first, $full] = bdgNames($me['EMP_FNAME'], $me['EMP_LNAME']);
            $years = (int)$me['YEARS'];
            foreach ([BDG_BIRTHDAY, BDG_ANNIVERSARY] as $type) {
                if ((!$today[$type] && !$belated[$type]) || $me['SEEN_' . $type] === 'Y') continue;
                $late = !$today[$type];
                $g = $late ? BDG_BELATED[$type] : bdgTodayGreeting($type);
                $wishCount = 0;
                if ($type === BDG_BIRTHDAY) {
                    // Colleagues' wishes for this birthday, the advance ones included (as birthdayWishes.php)
                    $w = singRec("
                        SELECT COUNT(*) AS N FROM EPT_USER_MESSAGES M
                         WHERE M.CREATED_FOR = :emp AND M.CREATED_ON >= TO_DATE(:p_day, 'YYYY-MM-DD') - " . WISH_ADVANCE_DAYS,
                        [':emp' => $empCode, ':p_day' => $dayOf[$type]]);
                    $wishCount = (int)($w['N'] ?? 0);
                }
                $greetings[] = [
                    'type'      => $type,
                    'title'     => bdgPersonalise((string)$g['TITLE'], $first, $full, false, $years),
                    'message'   => bdgPersonalise((string)$g['MESSAGE'], $first, $full, true, $years),
                    'signedBy'  => (string)$g['SIGNED_BY'],
                    'firstName' => $first,
                    'years'     => $type === BDG_ANNIVERSARY ? $years : null,
                    'wishCount' => $wishCount,
                    'belated'   => $late,
                ];
            }
        }
        apiResponse(true, $greetings ? "Greetings loaded." : "No greeting today.", ['greetings' => $greetings]);
    }

    if ($_SERVER["REQUEST_METHOD"] !== "POST") {
        apiResponse(false, "Invalid request method.", null, 405);
    }
    $data = json_decode(file_get_contents("php://input"), true);
    $type = (string)($data['type'] ?? BDG_BIRTHDAY);
    if (!isset(BDG_TYPES[$type])) {
        apiResponse(false, "Invalid greeting.", null, 422);
    }
    if (!$today[$type] && !$belated[$type]) {
        apiResponse(true, "Noted.");   // no greeting due: nothing to record
    }

    $g = $today[$type] ? bdgTodayGreeting($type) : BDG_BELATED[$type];
    // Once per employee, kind and day (unique key); a second click or tab changes nothing.
    startQry();
    executeQry("
        INSERT INTO EPT_BDAY_GREETING_SEEN (EMP_CODE, GREETING_TYPE, BDAY_DATE, GREETING_ID, SEEN_ON)
        SELECT :emp, :typ, TO_DATE(:p_day, 'YYYY-MM-DD'), :gid, SYSDATE FROM DUAL
         WHERE NOT EXISTS (SELECT 1 FROM EPT_BDAY_GREETING_SEEN S
                            WHERE S.EMP_CODE = :emp AND S.GREETING_TYPE = :typ
                              AND S.BDAY_DATE = TO_DATE(:p_day, 'YYYY-MM-DD'))",
        '', '', [':emp' => $empCode, ':typ' => $type, ':gid' => $g['ID'], ':p_day' => $dayOf[$type]]);
    if (!endQry()) {
        apiResponse(false, "Unable to save. Please try again.", null, 500);
    }
    apiResponse(true, "Noted.");
} catch (Throwable $e) {
    logOracleError(['message' => $e->getMessage(), 'file' => $e->getFile(), 'line' => $e->getLine()], 'myGreeting.php');
    apiResponse(false, "Unable to load the greeting.", null, 500);
}

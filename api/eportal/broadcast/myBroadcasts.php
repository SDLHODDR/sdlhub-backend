<?php
/*
 * Broadcast messages for the logged-in employee (Maintenance > Broadcast Messages writes them).
 * GET  -> unread active messages shown today, for every department or the employee's
 *         department (latest EPT_HR_EMP_OFFICE_DET posting), urgent first:
 *         [{ id, title, message, msgType, typeLabel, showFrom, by }]
 * POST { id } -> "OK, got it": the message is not shown to this employee again.
 */
require_once __DIR__ . "/../../config/session.php";
require_once __DIR__ . "/../../cors.php";
require_once __DIR__ . "/../../config/db.php";
require_once __DIR__ . "/../../config/validateCsrf.php";

$sql___func___con = db_eportal();

require_once __DIR__ . "/../../config/functions.php";
require_once __DIR__ . "/../../config/utils.php";
require_once __DIR__ . "/../common/masterData.php";

header("Content-Type: application/json");

if (empty($_SESSION["emp_code"])) {
    apiResponse(false, "Unauthorized Access.", null, 401);
}
$empCode = trim((string)$_SESSION["emp_code"]);
// Only reads the session: release its lock so the page's other calls do not wait.
session_write_close();

try {
    if ($_SERVER["REQUEST_METHOD"] === "GET") {
        $rows = multiRec("
            SELECT B.ID, B.TITLE, B.MESSAGE, B.MSG_TYPE,
                   " . masterDataLabelSql(MASTER_BROADCAST_TYPE, 'B.MSG_TYPE') . " AS TYPE_LABEL,
                   TO_CHAR(B.SHOW_FROM, 'DD-Mon-YYYY') AS SHOW_FROM,
                   (SELECT TRIM(E.EMP_FNAME || ' ' || E.EMP_LNAME) FROM EPT_BCS_EMPLOYEE E WHERE E.EMP_CODE = B.CREATED_BY) AS BY_NAME
              FROM EPT_BROADCAST B
             WHERE B.STATUS = 'A'
               AND SYSDATE >= B.SHOW_FROM AND SYSDATE < B.SHOW_TO + 1
               AND (B.FOR_ALL = 'Y' OR EXISTS (
                    SELECT 1
                      FROM EPT_BROADCAST_DEPT BD
                      JOIN EPT_HR_EMP_OFFICE_DET O ON O.DEPT_ID = BD.DEPT_ID
                     WHERE BD.BROADCAST_ID = B.ID
                       AND O.EMP_CODE = :emp
                       -- latest posting (as Maintenance > Broadcast Messages counts it)
                       AND O.EFFEC_FROM = (SELECT MAX(O2.EFFEC_FROM) FROM EPT_HR_EMP_OFFICE_DET O2 WHERE O2.EMP_CODE = O.EMP_CODE AND O2.EFFEC_FROM <= SYSDATE)))
               AND NOT EXISTS (SELECT 1 FROM EPT_BROADCAST_READ R WHERE R.BROADCAST_ID = B.ID AND R.EMP_CODE = :emp)
             ORDER BY DECODE(B.MSG_TYPE, 'U', 1, 'A', 2, 3), B.SHOW_FROM DESC, B.ID DESC",
            [':emp' => $empCode]) ?: [];

        apiResponse(true, "Broadcast messages loaded.", array_map(fn($r) => [
            'id'        => $r['ID'],
            'title'     => (string)$r['TITLE'],
            'message'   => (string)$r['MESSAGE'],
            'msgType'   => $r['MSG_TYPE'],
            'typeLabel' => (string)$r['TYPE_LABEL'],
            'showFrom'  => $r['SHOW_FROM'],
            'by'        => ucwords(mb_strtolower(trim((string)$r['BY_NAME']))),
        ], $rows));
    }

    if ($_SERVER["REQUEST_METHOD"] !== "POST") {
        apiResponse(false, "Invalid request method.", null, 405);
    }

    $data = json_decode(file_get_contents("php://input"), true);
    $id = trim((string)($data['id'] ?? ''));
    if (!ctype_digit($id)) {
        apiResponse(false, "Invalid message.", null, 422);
    }

    // Once per employee (unique key); a second click or a second tab changes nothing.
    startQry();
    executeQry("
        INSERT INTO EPT_BROADCAST_READ (BROADCAST_ID, EMP_CODE, READ_ON)
        SELECT B.ID, :emp, SYSDATE FROM EPT_BROADCAST B
         WHERE B.ID = :id
           AND NOT EXISTS (SELECT 1 FROM EPT_BROADCAST_READ R WHERE R.BROADCAST_ID = B.ID AND R.EMP_CODE = :emp)",
        '', '', [':id' => $id, ':emp' => $empCode]);
    if (!endQry()) {
        apiResponse(false, "Unable to save. Please try again.", null, 500);
    }
    apiResponse(true, "Noted.");
} catch (Throwable $e) {
    logOracleError(['message' => $e->getMessage(), 'file' => $e->getFile(), 'line' => $e->getLine()], 'myBroadcasts.php');
    apiResponse(false, "Unable to load the messages.", null, 500);
}

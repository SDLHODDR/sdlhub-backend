<?php
/*
 * GET -> what the reception board shows now (same rules as the old standee.php):
 *   conferences: today's approved room bookings that have not ended yet
 *   birthdays:   today's birthdays at the head offices, from 9 am to 5 pm
 *   visitors:    Visitor Master, while the visit is on
 *   images:      Standee Image Master, on their days
 */
require_once __DIR__ . "/standeeCommon.php";
header('Content-Type: application/json');
header('Cache-Control: no-store');

try {
    // The company "divisions" SDLHO / SHLHO say nothing about the meeting: show the department.
    $conferences = multiRec("
        SELECT TO_CHAR(C.START_TIME, 'HH24:MI') AS FROM_TIME,
               TO_CHAR(C.END_TIME, 'HH24:MI') AS TO_TIME,
               R.ROOM_LABEL AS ROOM,
               CASE WHEN D.DIVSN_DESC IS NULL OR D.DIVSN_DESC IN ('SDLHO', 'SHLHO')
                    THEN HD.DEPT_DESC ELSE D.DIVSN_DESC END AS MEETING_OF,
               CASE WHEN D.DIVSN_DESC IS NULL OR D.DIVSN_DESC IN ('SDLHO', 'SHLHO')
                    THEN 'Department' ELSE 'Division' END AS MEETING_TYPE
          FROM EPT_CONF_ROOM_TRAN C
          JOIN EPT_CONF_ROOMS R ON R.ID = C.ROOM_ID
          JOIN EPT_BCS_EMPLOYEE E ON E.EMP_CODE = C.BOOK_BY_EMP
          LEFT JOIN EPT_HR_DIVISIONS D ON D.DIVSN_ID = C.DIVSN_ID
          LEFT JOIN EPT_HR_DEPARTMENT HD ON HD.DEPT_CODE = E.DEPT_CODE
         WHERE C.START_TIME >= TRUNC(SYSDATE) AND C.START_TIME < TRUNC(SYSDATE) + 1
           AND C.STATUS = 'A'
           AND C.END_TIME > SYSDATE
         ORDER BY C.START_TIME, C.END_TIME");

    $birthdays = multiRec("
        SELECT CASE TO_CHAR(NAME_PREFIX)
                    WHEN '1' THEN 'Mr. ' WHEN '2' THEN 'Miss ' WHEN '3' THEN 'Mrs. '
                    WHEN '4' THEN 'Dr. ' WHEN '5' THEN 'Vd. '
                    ELSE CASE TO_CHAR(SEX) WHEN '1' THEN 'Mr. ' WHEN '2' THEN 'Ms. ' END
               END || INITCAP(TRIM(EMP_FNAME) || ' ' || TRIM(EMP_LNAME)) AS NAME
          FROM EPT_BCS_EMPLOYEE
         WHERE TO_CHAR(BIRTH_DATE, 'MMDD') = TO_CHAR(SYSDATE, 'MMDD')
           AND STATUS = 'A'
           AND PAY_SITE IN ('SDLHO', 'SHLHO')
           AND SYSDATE >= TRUNC(SYSDATE) + 9 / 24
           AND SYSDATE < TRUNC(SYSDATE) + 17 / 24
           AND EXISTS (SELECT 1 FROM EPT_BCS_SYS_PARAMS P
                        WHERE P.KEY = 'BDAY_GRP'
                          AND INSTR(',' || REPLACE(P.VALUE, ' ') || ',', ',' || TRIM(PROC_GROUP) || ',') > 0)
         ORDER BY EMP_CODE");

    $visitors = multiRec("
        SELECT INITCAP(V_NAME) AS NAME, DESCR
          FROM EPT_VISITORS
         WHERE STATUS = 'A' AND SYSDATE BETWEEN EFFEC_FROM AND EFFEC_TO
         ORDER BY EFFEC_FROM, ID");

    $images = multiRec("
        SELECT ID, DESCR, TO_CHAR(CHG_ON, 'YYYYMMDDHH24MISS') AS VERSION
          FROM EPT_STANDEE_IMG
         WHERE " . STANDEE_IMAGE_ACTIVE . "
         ORDER BY EFFEC_FROM, ID");

    apiResponse(true, "Board loaded.", [
        'conferences' => $conferences,
        'birthdays'   => $birthdays,
        'visitors'    => $visitors,
        'images'      => $images,
    ]);
} catch (Throwable $e) {
    logOracleError(["message" => $e->getMessage()], "standee/board.php");
    apiResponse(false, "Unable to load the board.", null, 500);
}

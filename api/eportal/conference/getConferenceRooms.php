<?php

require_once __DIR__ . "/../../config/session.php";
require_once __DIR__ . "/../../config/guest.php";   // guestName(): guest users are not in the employee tables
require_once __DIR__ . "/../../cors.php";
require_once __DIR__ . "/../../config/db.php";

$sql___func___con = db_eportal();

require_once __DIR__ . "/../../config/functions.php";
require_once __DIR__ . "/../../config/utils.php";

header("Content-Type: application/json");

$checkStmt = null;
$stmt = null;

try {

    /*
    |--------------------------------------------------------------------------
    | METHOD CHECK
    |--------------------------------------------------------------------------
    */

    if ($_SERVER["REQUEST_METHOD"] !== "GET") {
        apiResponse(false, "Invalid request method", null, 405);
    }

    /*
    |--------------------------------------------------------------------------
    | SESSION CHECK
    |--------------------------------------------------------------------------
    */

    if (!isset($_SESSION["emp_code"])) {
        apiResponse(false, "Unauthorized Access", null, 401);
    }

    $empCode = trim($_SESSION["emp_code"]);

    /*
    |--------------------------------------------------------------------------
    | READ INPUT
    |--------------------------------------------------------------------------
    */

    $dataReq = $_GET;
    /*
    |--------------------------------------------------------------------------
    | PAGINATION
    |--------------------------------------------------------------------------
    */

    $page = max((int)($dataReq["page"] ?? 1), 1);

    $limit = min(
        max((int)($dataReq["limit"] ?? 10), 1),
        100
    );

    $offset = ($page - 1) * $limit;

    /*
     * DATE RANGE: bookings from $historyMonths months before today onwards,
     * always counted from the current date (SYSDATE), never a fixed date.
     */
    $historyMonths = 12;

    /*
    |--------------------------------------------------------------------------
    | TOTAL RECORDS
    |--------------------------------------------------------------------------
    */

    $countSql = "
        SELECT COUNT(*) AS TOTAL
        FROM EPT_CONF_ROOM_TRAN C
        WHERE
            (
                C.CHG_BY = :emp_code
                OR C.BOOK_BY_EMP = :emp_code
            )
        AND C.STATUS IN ('A','X','N','T','R')
        AND C.START_TIME >= ADD_MONTHS( TRUNC(SYSDATE), -:history_months )
    ";

    $checkStmt = oci_parse(
        $sql___func___con,
        $countSql
    );

    if (!$checkStmt) {
        $e = oci_error($sql___func___con);
        throw new Exception($e["message"]);
    }

    oci_bind_by_name(
        $checkStmt,
        ":emp_code",
        $empCode
    );
    oci_bind_by_name($checkStmt, ":history_months", $historyMonths, -1, SQLT_INT);

    if (!oci_execute($checkStmt)) {
        $e = oci_error($checkStmt);
        throw new Exception($e["message"]);
    }

    $countRow = oci_fetch_assoc($checkStmt);

    $totalRecords = (int)($countRow["TOTAL"] ?? 0);

    oci_free_statement($checkStmt);
    $checkStmt = null;

        /*
    |--------------------------------------------------------------------------
    | FETCH PAGINATED DATA
    |--------------------------------------------------------------------------
    */

    // Page of rows with ROWNUM: OFFSET / FETCH NEXT need Oracle 12c, the database is 11g.
    $sql = "
      SELECT * FROM (
        SELECT q.*, ROWNUM RN__ FROM (
        SELECT
            C.ID,
            C.ROOM_ID,
            R.ROOM_LABEL,

            TO_CHAR(C.START_TIME,'dd-Mon-yyyy') DT,
            TO_CHAR(C.START_TIME,'HH24:MI') STARTTIME,
            TO_CHAR(C.END_TIME,'HH24:MI') ENDTIME,

            C.BOOK_TIME,
            C.STATUS,
            C.BOOK_BY_EMP,
            C.NOOF_ATTD,
            C.REMARKS,

            TO_CHAR(C.CHG_ON,'dd-Mon-yyyy') CHG_ON,

            C.ROOM_FACL1,
            C.ROOM_FACL2,
            C.ROOM_FACL3,
            C.CHG_BY,
            C.DIVSN_ID,

            -- a confirmed booking can be cancelled until it ends
            CASE WHEN C.END_TIME <= SYSDATE THEN 'Y' ELSE 'N' END IS_OVER,

            INITCAP(E.FNAME || ' ' || E.LNAME) AS BOOK_BY_NAME,

            -- the admin's decision, from the booking's latest closed approval task
            -- (the Details popup shows who confirmed / rejected it, when, and the remark)
            (SELECT MAX(T.AUTH_BY) KEEP (DENSE_RANK LAST ORDER BY T.ID)
               FROM EPT_USER_TASKS T
              WHERE T.TRAN_CODE = TO_CHAR(C.ID) AND T.STATUS = 'C'
                AND T.TASK_ID IN (SELECT M.ID FROM EPT_TASK_MASTER M WHERE M.TASK_GRP = 'conf_room')) AUTH_BY_CODE,
            (SELECT MAX(TO_CHAR(T.AUTH_ON, 'dd-Mon-yyyy HH24:MI')) KEEP (DENSE_RANK LAST ORDER BY T.ID)
               FROM EPT_USER_TASKS T
              WHERE T.TRAN_CODE = TO_CHAR(C.ID) AND T.STATUS = 'C'
                AND T.TASK_ID IN (SELECT M.ID FROM EPT_TASK_MASTER M WHERE M.TASK_GRP = 'conf_room')) AUTH_ON_TXT,
            (SELECT MAX(T.REMARKS) KEEP (DENSE_RANK LAST ORDER BY T.ID)
               FROM EPT_USER_TASKS T
              WHERE T.TRAN_CODE = TO_CHAR(C.ID) AND T.STATUS = 'C'
                AND T.TASK_ID IN (SELECT M.ID FROM EPT_TASK_MASTER M WHERE M.TASK_GRP = 'conf_room')) AUTH_REMARKS

        FROM EPT_CONF_ROOM_TRAN C

        LEFT JOIN EPT_CONF_ROOMS R
            ON R.ID = C.ROOM_ID

        LEFT JOIN EPT_HR_EMPLOYEE_INFO E
            ON E.EMP_CODE = C.BOOK_BY_EMP

        WHERE
            (
                C.CHG_BY = :emp_code
                OR C.BOOK_BY_EMP = :emp_code
            )
        AND C.STATUS IN ('A','X','N','T','R')

        AND C.START_TIME >= ADD_MONTHS( TRUNC(SYSDATE), -:history_months )

        ORDER BY C.START_TIME DESC
        ) q
        WHERE ROWNUM <= :row_to
      )
      WHERE RN__ > :row_from
    ";

    $rowFrom = $offset;
    $rowTo = $offset + $limit;

    $stmt = oci_parse(
        $sql___func___con,
        $sql
    );

    if (!$stmt) {
        $e = oci_error($sql___func___con);
        throw new Exception($e["message"]);
    }

    oci_bind_by_name(
        $stmt,
        ":emp_code",
        $empCode
    );
    oci_bind_by_name($stmt, ":history_months", $historyMonths, -1, SQLT_INT);

    oci_bind_by_name($stmt, ":row_from", $rowFrom, -1, SQLT_INT);
    oci_bind_by_name($stmt, ":row_to", $rowTo, -1, SQLT_INT);

    if (!oci_execute($stmt)) {
        $e = oci_error($stmt);
        throw new Exception($e["message"]);
    }

    $data = [];

    $names = [];   // emp code => name of the admin who decided
    while ($row = oci_fetch_assoc($stmt)) {
        unset($row["RN__"]);
        // The task remark may hold the old status markup ("<span ...>SENT FOR CONFIRMATION</span>").
        $remark = trim(html_entity_decode(strip_tags((string)($row["AUTH_REMARKS"] ?? "")), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $row["AUTH_REMARKS"] = strcasecmp($remark, 'SENT FOR CONFIRMATION') === 0 ? '' : $remark;
        $authBy = trim((string)($row["AUTH_BY_CODE"] ?? ""));
        if ($authBy !== '' && !array_key_exists($authBy, $names)) {
            $n = oci_parse($sql___func___con, "SELECT INITCAP(FNAME || ' ' || LNAME) NM FROM EPT_HR_EMPLOYEE_INFO WHERE EMP_CODE = :c");
            oci_bind_by_name($n, ":c", $authBy);
            $names[$authBy] = (oci_execute($n) && ($r = oci_fetch_assoc($n))) ? trim((string)$r["NM"]) : $authBy;
            oci_free_statement($n);
        }
        $row["AUTH_BY_NAME"] = $authBy !== '' ? $names[$authBy] : '';
        if (trim((string)($row["BOOK_BY_NAME"] ?? "")) === '') {
            $row["BOOK_BY_NAME"] = guestName($row["BOOK_BY_EMP"] ?? "");   // guests (config/guest.php)
        }
        $data[] = $row;
    }

    oci_free_statement($stmt);
    $stmt = null;

        /*
    |--------------------------------------------------------------------------
    | SUCCESS RESPONSE
    |--------------------------------------------------------------------------
    */

    apiResponse(
        true,
        "Booking history fetched successfully.",
        [
            "data" => $data,
            "page" => $page,
            "limit" => $limit,
            "totalRecords" => $totalRecords,
            "totalPages" => (int) ceil($totalRecords / $limit)
        ]
    );

} catch (Throwable $e) {

    /*
    |--------------------------------------------------------------------------
    | LOG ERROR
    |--------------------------------------------------------------------------
    */

    logOracleError($e);
    apiResponse(false, "Unable to fetch booking history.", null, 500);

} finally {

    /*
    |--------------------------------------------------------------------------
    | FREE OCI STATEMENTS
    |--------------------------------------------------------------------------
    */

    if ($checkStmt) {
        oci_free_statement($checkStmt);
    }

    if ($stmt) {
        oci_free_statement($stmt);
    }

    /*
    |--------------------------------------------------------------------------
    | CLOSE DATABASE CONNECTION
    |--------------------------------------------------------------------------
    */

    if ($sql___func___con) {
        oci_close($sql___func___con);
    }
}
<?php
/*
 * Header quick search (every logged-in employee): find a colleague's extension fast.
 *
 * GET ?q=TEXT  -> JSON: { results: [{ id, empName, designation, department, extension, email, manager }], more }
 *
 * The employee code is the login ID, so it is kept private: it is neither searched nor returned
 * (id is only the row's position in this answer).
 *
 * TEXT: at least 2 characters; every word must match the name, department or extension (e.g. "pra acc" = Prasanna in Accounts). Active employees only, at most
 * QS_MAX_ROWS, names starting with the text first.
 * Office details only (no mobile number or address): this is open to every employee,
 * unlike Reports > Telephone Extension List.
 * Extension: EPT_BCS_EMPLOYEE.TEL_EXTN as stored (also e.g. "**683").
 * Department / designation: the current EPT_HR_EMP_OFFICE_DET row; manager: HRMS rule
 * (ept_hr_get_emp_mgr), as the timesheet report.
 */
require_once __DIR__ . "/../masters/mastersCommon.php"; // session, DB, $empCode (no menu check: open to all)

header('Content-Type: application/json');
// Changes only when HR edits the employee: let the browser reuse an answer for a minute.
header('Cache-Control: private, max-age=60');

const QS_MAX_ROWS = 10;
const QS_MAX_WORDS = 4;
const QS_MAX_LEN = 60;

/** "&amp;" etc. back to text. */
function qsText($v): string
{
    return trim(html_entity_decode(strip_tags((string)$v), ENT_QUOTES, 'UTF-8'));
}

try {
    $q = trim(preg_replace('/\s+/u', ' ', (string)($_GET['q'] ?? '')));
    $q = mb_substr($q, 0, QS_MAX_LEN);
    if (mb_strlen($q) < 2) {
        apiResponse(true, "Type at least 2 characters.", ['results' => [], 'more' => false]);
    }

    $binds = [];
    $conds = [];
    $words = array_slice(array_values(array_filter(explode(' ', $q), 'strlen')), 0, QS_MAX_WORDS);
    foreach ($words as $i => $w) {
        // LIKE wildcards typed by the user are taken literally.
        $binds[":w$i"] = '%' . strtr(mb_strtoupper($w), ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']) . '%';
        $conds[] = "(UPPER(X.EMP_NAME) LIKE :w$i ESCAPE '\\'
                     OR UPPER(X.DEPT_DESC) LIKE :w$i ESCAPE '\\'
                     OR UPPER(X.TEL_EXTN) LIKE :w$i ESCAPE '\\')";
    }
    $binds[':starts'] = strtr(mb_strtoupper($q), ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']) . '%';

    // Filter and sort first, then the HR functions for the rows shown only (they are slow).
    $rows = multiRec("
        SELECT T.*,
               HR_GET_DESIGN_NAME(T.DESI_ID) AS DESIG,
               INITCAP(EPT_GET_EMP_NAME(EPT_HR_GET_EMP_MGR(T.EMP_CODE, SYSDATE))) AS MGR_NAME
          FROM (SELECT X.*
                  FROM (SELECT TRIM(E.EMP_CODE) AS EMP_CODE,
                               TRIM(E.EMP_FNAME || ' ' || E.EMP_LNAME) AS EMP_NAME,
                               TRIM(E.TEL_EXTN) AS TEL_EXTN,
                               TRIM(E.EMAIL_ID_OFF) AS EMAIL,
                               O.DESI_ID, D.DEPT_DESC
                          FROM EPT_BCS_EMPLOYEE E
                          LEFT JOIN EPT_HR_EMP_OFFICE_DET O
                                 ON O.EMP_CODE = E.EMP_CODE
                                AND SYSDATE BETWEEN O.EFFEC_FROM AND NVL(O.EFFEC_TO, DATE '3000-01-01')
                          LEFT JOIN EPT_HR_DEPARTMENT D ON D.DEPT_ID = O.DEPT_ID
                         WHERE E.STATUS = 'A') X
                 WHERE " . implode(' AND ', $conds) . "
                 ORDER BY CASE WHEN UPPER(X.EMP_NAME) LIKE :starts ESCAPE '\\' THEN 0 ELSE 1 END,
                          CASE WHEN X.TEL_EXTN IS NOT NULL THEN 0 ELSE 1 END,
                          UPPER(X.EMP_NAME), X.EMP_CODE) T
         WHERE ROWNUM <= " . (QS_MAX_ROWS + 1) . "
    ", $binds) ?: [];

    $seen = [];
    $list = [];
    foreach ($rows as $r) {
        $code = qsText($r['EMP_CODE']);
        if (isset($seen[$code])) continue; // two current office rows: list the employee once
        $seen[$code] = true;
        $list[] = [
            'id'          => count($list) + 1,
            'empName'     => ucwords(mb_strtolower(qsText($r['EMP_NAME']))),
            'designation' => qsText($r['DESIG']),
            'department'  => qsText($r['DEPT_DESC']),
            'extension'   => qsText($r['TEL_EXTN']),
            'email'       => mb_strtolower(qsText($r['EMAIL'])),
            'manager'     => qsText($r['MGR_NAME']),
        ];
    }
    // more: there are other matches; the user types more of the name to narrow it down.
    apiResponse(true, "OK", ['results' => array_slice($list, 0, QS_MAX_ROWS), 'more' => count($list) > QS_MAX_ROWS]);
} catch (Throwable $e) {
    logOracleError(['message' => $e->getMessage(), 'file' => $e->getFile(), 'line' => $e->getLine()], 'searchEmployees.php');
    apiResponse(false, "Unable to search employees.", null, 500);
}

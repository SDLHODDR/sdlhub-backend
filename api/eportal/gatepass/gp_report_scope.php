<?php
/*
 * Outdoor Duty Report: who may open it and whose outdoor duties they see.
 * No side effects, so the report APIs and viewAttachment.php (through gp_access.php) can include it.
 * Needs the sql helpers (functions.php) with $sql___func___con set up.
 *
 *  - Open it: the report is in the employee's ePortal menu profile (EPT_PROFILE_MENU, given by HR
 *    in Profile Maintenance), the same way as the Daily Timesheet Report.
 *  - See: their own outdoor duties, everyone under them in HRMS (direct and indirect reports,
 *    reporting manager from ept_hr_get_emp_mgr, EPT_BCS_EMPLOYEE.REPORT_TO when HRMS has none),
 *    and every request they approved or reviewed. Admins (Maintenance > Pending Authorizations)
 *    see everyone.
 */

require_once __DIR__ . "/../common/taskAuthAccess.php";   // taskAuthIsAdmin()

const GP_REPORT_ROUTE = 'eportal/outdoor-duty-report';   // EPT_SUBMENU.PROG_URL

/** Whether the report is in the employee's menu profile. */
function gpReportCanOpen(string $empCode): bool
{
    $row = singRec(
        "SELECT 1 AS Y FROM DUAL
          WHERE EXISTS (SELECT 1
                          FROM EPT_PROFILE_MENU PM
                          JOIN EPT_EMP_PROFILE EP ON EP.PROFILE_ID = PM.PROFILE_ID
                          JOIN EPT_SUBMENU S ON S.ID = PM.SUB_MENU_ID
                          JOIN EPT_MENU M ON M.ID = S.MENU_ID
                         WHERE EP.EMP_CODE = :emp_code
                           AND LOWER(TRIM(S.PROG_URL)) = :route
                           AND S.STATUS = 'A' AND M.STATUS = 'A')",
        [':emp_code' => $empCode, ':route' => GP_REPORT_ROUTE]
    );
    return !empty($row['Y']);
}

/*
 * SQL parts limiting EPT_EMPLOYEE_GPASS (alias G) to what :me may see:
 *   [with, where]. "with" goes in front of the SELECT (WITH ... ), "where" is a condition.
 * Admins get no limit.
 */
function gpReportScopeSql(string $empCode): array
{
    if (taskAuthIsAdmin($empCode)) {
        return ['', '1 = 1'];
    }
    $with = "WITH GP_MGR AS (
                 SELECT E.EMP_CODE, NVL(ept_hr_get_emp_mgr(E.EMP_CODE, SYSDATE), E.REPORT_TO) AS MGR
                   FROM EPT_BCS_EMPLOYEE E
                  WHERE E.STATUS = 'A'),
             GP_TEAM AS (
                 SELECT EMP_CODE FROM GP_MGR
                  START WITH MGR = :me
                  CONNECT BY NOCYCLE PRIOR EMP_CODE = MGR)";
    $where = "(G.EMP_CODE = :me
               OR G.AUTH_BY = :me
               OR G.EMP_CODE IN (SELECT EMP_CODE FROM GP_TEAM)
               OR EXISTS (SELECT 1 FROM EPT_USER_TASKS T
                           WHERE T.TASK_ID IN ('349', '21') AND T.TRAN_CODE = TO_CHAR(G.ID)
                             AND T.EMP_CODE_FOR = :me))";
    return [$with, $where];
}

/** Whether :me may see this one request in the report (also used to open its attachments). */
function gpReportCanSee(string $id, string $empCode): bool
{
    if (!preg_match('/^\d{1,15}$/', $id) || !gpReportCanOpen($empCode)) {
        return false;
    }
    [$with, $where] = gpReportScopeSql($empCode);
    $binds = [':id' => $id];
    if ($with !== '') {
        $binds[':me'] = $empCode;
    }
    $row = singRec("{$with} SELECT 1 AS Y FROM EPT_EMPLOYEE_GPASS G WHERE G.ID = :id AND {$where}", $binds);
    return !empty($row['Y']);
}

/** Employees for the report's filter: the same people as the scope, active ones, by name. */
function gpReportEmployees(string $empCode): array
{
    if (taskAuthIsAdmin($empCode)) {
        return multiRec(
            "SELECT E.EMP_CODE, TRIM(E.EMP_FNAME || ' ' || E.EMP_LNAME) AS EMP_NAME
               FROM EPT_BCS_EMPLOYEE E
              WHERE E.STATUS = 'A'
                 OR E.EMP_CODE IN (SELECT G.EMP_CODE FROM EPT_EMPLOYEE_GPASS G WHERE G.GPASS_DATE >= ADD_MONTHS(TRUNC(SYSDATE), -24))
              ORDER BY EMP_NAME"
        ) ?: [];
    }
    [$with, $where] = gpReportScopeSql($empCode);
    return multiRec(
        "{$with}
         SELECT E.EMP_CODE, TRIM(E.EMP_FNAME || ' ' || E.EMP_LNAME) AS EMP_NAME
           FROM EPT_BCS_EMPLOYEE E
          WHERE E.EMP_CODE = :me
             OR E.EMP_CODE IN (SELECT EMP_CODE FROM GP_TEAM)
             OR E.EMP_CODE IN (SELECT G.EMP_CODE FROM EPT_EMPLOYEE_GPASS G WHERE {$where})
          ORDER BY EMP_NAME",
        [':me' => $empCode]
    ) ?: [];
}

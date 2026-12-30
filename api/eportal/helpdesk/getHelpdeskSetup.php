<?php
/*
 * Maintenance > Helpdesk Setup: the departments that accept tickets.
 * Request:  POST {}
 * Response: { desks[], departments[], employees[] }
 *   desks:       { id, deptId, dept, managerCode, manager, status, members[{value,label}], open, total }
 *   departments: HRMS departments without a desk, for "Add department"
 *   employees:   active employees for the pickers, names only (value = code, never shown)
 * Only for the menu profiles that have this page (hdIsAdmin).
 */

require_once __DIR__ . "/hdCommon.php";

try {
    if (!hdIsAdmin((string)$empCode)) {
        apiResponse(false, "You do not have access to Helpdesk Setup.", null, 403);
    }

    $open = "'" . implode("','", HD_OPEN) . "'";
    $desks = array_map('plainRec', multiRec(
        "SELECT K.ID, K.DEPT_ID, D.DEPT_DESC, K.MANAGER_CODE, K.STATUS,
                (SELECT COUNT(*) FROM EPT_HD_TICKET T WHERE T.DESK_ID = K.ID AND T.STATUS IN ({$open})) AS OPEN_CNT,
                (SELECT COUNT(*) FROM EPT_HD_TICKET T WHERE T.DESK_ID = K.ID) AS TOTAL_CNT
           FROM EPT_HD_DESK K
           JOIN EPT_HR_DEPARTMENT D ON D.DEPT_ID = K.DEPT_ID
          ORDER BY UPPER(D.DEPT_DESC)"
    ) ?: []);

    $members = [];
    foreach (multiRec("SELECT DESK_ID, EMP_CODE FROM EPT_HD_DESK_MEMBER ORDER BY ID") ?: [] as $m) {
        $members[(string)$m['DESK_ID']][] = ['value' => trim((string)$m['EMP_CODE']), 'label' => hdName($m['EMP_CODE'])];
    }

    $departments = array_map(fn($r) => [
        'value' => (string)$r['DEPT_ID'],
        'label' => html_entity_decode((string)$r['DEPT_DESC'], ENT_QUOTES),
    ], multiRec(
        "SELECT D.DEPT_ID, D.DEPT_DESC
           FROM EPT_HR_DEPARTMENT D
          WHERE NOT EXISTS (SELECT 1 FROM EPT_HD_DESK K WHERE K.DEPT_ID = D.DEPT_ID)
          ORDER BY UPPER(D.DEPT_DESC)"
    ) ?: []);

    /* Name + department, so two people of the same name can be told apart without the code. */
    $employees = array_map(fn($r) => [
        'value' => (string)$r['EMP_CODE'],
        'label' => ucwords(strtolower(html_entity_decode((string)$r['EMP_NAME'], ENT_QUOTES)))
            . ($r['DEPT_DESC'] ? " (" . html_entity_decode((string)$r['DEPT_DESC'], ENT_QUOTES) . ")" : ""),
    ], multiRec(
        "SELECT E.EMP_CODE, TRIM(E.EMP_FNAME || ' ' || E.EMP_LNAME) AS EMP_NAME,
                (SELECT MAX(D.DEPT_DESC) FROM EPT_HR_EMP_OFFICE_DET O JOIN EPT_HR_DEPARTMENT D ON D.DEPT_ID = O.DEPT_ID
                  WHERE O.EMP_CODE = E.EMP_CODE AND " . HD_CURRENT_POSTING . ") AS DEPT_DESC
           FROM EPT_BCS_EMPLOYEE E
          WHERE E.STATUS = 'A'
          ORDER BY UPPER(TRIM(E.EMP_FNAME || ' ' || E.EMP_LNAME))"
    ) ?: []);

    apiResponse(true, "Helpdesk setup loaded.", [
        'desks' => array_map(fn($d) => [
            'id'          => (string)$d['ID'],
            'deptId'      => (string)$d['DEPT_ID'],
            'dept'        => (string)$d['DEPT_DESC'],
            'managerCode' => trim((string)$d['MANAGER_CODE']),
            'manager'     => hdName($d['MANAGER_CODE']),
            'status'      => (string)$d['STATUS'],
            'members'     => $members[(string)$d['ID']] ?? [],
            'open'        => (int)$d['OPEN_CNT'],
            'total'       => (int)$d['TOTAL_CNT'],
        ], $desks),
        'departments' => $departments,
        'employees'   => $employees,
        // Guest users who can log in today (config/guest.php): extra members only, never manager.
        'guests'      => array_map(fn($g) => ['value' => $g['code'], 'label' => $g['name'] . ' - Guest'], guestActiveList()),
    ]);
} catch (Throwable $e) {
    error_log("helpdesk getHelpdeskSetup: " . $e->getMessage());
    apiResponse(false, "Unable to load Helpdesk Setup.", null, 500);
}

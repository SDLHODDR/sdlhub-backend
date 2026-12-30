<?php
/*
 * Add or change one helpdesk desk (Maintenance > Helpdesk Setup).
 * Request:  POST { id? (empty = new), deptId (new only), managerCode, status A/I, members[] (emp codes) }
 * A desk is never deleted: its tickets keep it. Inactive desks are no longer offered to raisers,
 * but their open tickets can still be worked on.
 */

require_once __DIR__ . "/hdCommon.php";

try {
    $me = (string)$empCode;
    if (!hdIsAdmin($me)) {
        apiResponse(false, "You do not have access to Helpdesk Setup.", null, 403);
    }

    $id = trim((string)($data['id'] ?? ''));
    $deptId = trim((string)($data['deptId'] ?? ''));
    $manager = trim((string)($data['managerCode'] ?? ''));
    $status = trim((string)($data['status'] ?? 'A'));
    $members = array_values(array_unique(array_filter(array_map(
        fn($c) => trim((string)$c), is_array($data['members'] ?? null) ? $data['members'] : []
    ), fn($c) => $c !== '' && $c !== $manager)));

    $errors = [];
    $active = fn(string $code) => $code !== '' && preg_match('/^[A-Za-z0-9]{1,10}$/', $code)
        && singRec("SELECT 1 AS Y FROM EPT_BCS_EMPLOYEE WHERE EMP_CODE = :c AND STATUS = 'A'", [':c' => $code]);

    $current = null;
    if ($id !== '') {
        $current = preg_match('/^\d{1,10}$/', $id) ? plainRec(singRec("SELECT ID, DEPT_ID FROM EPT_HD_DESK WHERE ID = :id", [':id' => $id]) ?: []) : [];
        if (!$current) apiResponse(false, "This helpdesk no longer exists. Please reload the page.", null, 404);
    } else {
        if (!preg_match('/^\d{1,10}$/', $deptId) || !singRec("SELECT 1 AS Y FROM EPT_HR_DEPARTMENT WHERE DEPT_ID = :d", [':d' => $deptId])) {
            $errors['deptId'] = "Please select the department.";
        } elseif (singRec("SELECT 1 AS Y FROM EPT_HD_DESK WHERE DEPT_ID = :d", [':d' => $deptId])) {
            $errors['deptId'] = "This department already has a helpdesk.";
        }
    }
    if (!$active($manager)) $errors['managerCode'] = "Please select the helpdesk manager.";
    if (!in_array($status, ['A', 'I'], true)) $errors['status'] = "Please select the status.";
    if (count($members) > 50) $errors['members'] = "At most 50 extra members.";
    // A guest (config/guest.php) can be an extra member while their login is valid.
    $activeGuests = guestActiveNames($members);
    foreach ($members as $m) {
        if (!$active($m) && !isset($activeGuests[$m])) { $errors['members'] = "An extra member is no longer active. Please remove them."; break; }
    }
    if ($errors) apiResponse(false, reset($errors), null, 400, $errors);

    startQry();
    if ($id === '') {
        $id = (string)executeQry(
            "INSERT INTO EPT_HD_DESK (ID, DEPT_ID, MANAGER_CODE, STATUS, CREATED_BY, CREATED_ON)
             VALUES (NULL, :dept, :mgr, :st, :me, SYSDATE) RETURNING ID INTO :rid", 'rid', '',
            [':dept' => $deptId, ':mgr' => $manager, ':st' => $status, ':me' => $me]
        );
        if ($id === '') throw new RuntimeException("desk insert failed");
    } else {
        executeQry(
            "UPDATE EPT_HD_DESK SET MANAGER_CODE = :mgr, STATUS = :st, CHG_BY = :me, CHG_ON = SYSDATE WHERE ID = :id",
            '', '', [':mgr' => $manager, ':st' => $status, ':me' => $me, ':id' => $id]
        );
    }
    executeQry("DELETE FROM EPT_HD_DESK_MEMBER WHERE DESK_ID = :id", '', '', [':id' => $id]);
    foreach ($members as $m) {
        executeQry(
            "INSERT INTO EPT_HD_DESK_MEMBER (ID, DESK_ID, EMP_CODE, CREATED_BY, CREATED_ON) VALUES (NULL, :id, :emp, :me, SYSDATE)",
            '', '', [':id' => $id, ':emp' => $m, ':me' => $me]
        );
    }
    if (!endQry()) throw new RuntimeException("desk save rolled back");

    apiResponse(true, $current ? "Helpdesk updated." : "Helpdesk added.", ['id' => $id]);
} catch (Throwable $e) {
    error_log("helpdesk saveHelpdeskDesk: " . $e->getMessage());
    apiResponse(false, "Unable to save the helpdesk. Nothing was changed.", null, 500);
}

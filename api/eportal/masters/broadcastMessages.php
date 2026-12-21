<?php
/*
 * Maintenance > Broadcast Messages (EPT_BROADCAST, EPT_BROADCAST_DEPT, EPT_BROADCAST_READ).
 * A message for every department or chosen ones (EPT_HR_DEPARTMENT), shown as a popup in
 * ePortal from SHOW_FROM to the end of SHOW_TO until the employee clicks "OK, got it"
 * (eportal/broadcast/myBroadcasts.php).
 *
 * GET                 -> { rows, departments, types, statuses } (types / statuses: EPT_MASTER_DATA)
 * GET ?readers=<id>   -> who has read message <id>: [{ empCode, name, dept, readOn }]
 * POST { id?, title, message (editor HTML), msgType, forAll: Y|N, deptIds: [], showFrom: YYYY-MM-DD,
 *        showTo: YYYY-MM-DD, status: A|C, showAgain: bool }
 *      showAgain (edit only): forget who has read it, so everyone sees it again.
 * POST { action: 'delete', id } -> delete; refused once someone has read it (close it instead).
 */
require_once __DIR__ . "/mastersCommon.php";
require_once __DIR__ . "/../common/masterData.php";
require_once __DIR__ . "/../common/richText.php";
require_once __DIR__ . "/../common/broadcastStamp.php";
header('Content-Type: application/json');

const BC_ROUTE = 'eportal/broadcast-messages';
mastersRequireMenu(BC_ROUTE, $empCode);

/* The employee's department: their latest posting (one row per posting). Not "EFFEC_TO not
   passed": some active employees' last row has an end date, and they would be missed. */
const BC_CURRENT_DEPT = "O.EFFEC_FROM = (SELECT MAX(O2.EFFEC_FROM) FROM EPT_HR_EMP_OFFICE_DET O2 WHERE O2.EMP_CODE = O.EMP_CODE AND O2.EFFEC_FROM <= SYSDATE)";

try {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $readersOf = trim((string)($_GET['readers'] ?? ''));
        if ($readersOf !== '') {
            if (!ctype_digit($readersOf)) {
                apiResponse(false, "Invalid message.", null, 422);
            }
            $rows = multiRec("
                SELECT R.EMP_CODE, TRIM(E.EMP_FNAME || ' ' || E.EMP_LNAME) AS EMP_NAME,
                       (SELECT MAX(D.DEPT_DESC) FROM EPT_HR_EMP_OFFICE_DET O
                          JOIN EPT_HR_DEPARTMENT D ON D.DEPT_ID = O.DEPT_ID
                         WHERE O.EMP_CODE = R.EMP_CODE AND " . BC_CURRENT_DEPT . ") AS DEPT_DESC,
                       TO_CHAR(R.READ_ON, 'DD-Mon-YYYY HH24:MI') AS READ_ON
                  FROM EPT_BROADCAST_READ R
                  LEFT JOIN EPT_BCS_EMPLOYEE E ON E.EMP_CODE = R.EMP_CODE
                 WHERE R.BROADCAST_ID = :id
                 ORDER BY R.READ_ON DESC", [':id' => $readersOf]) ?: [];
            apiResponse(true, "Readers loaded.", array_map(fn($r) => [
                'empCode' => $r['EMP_CODE'],
                'name'    => ucwords(mb_strtolower(trim((string)$r['EMP_NAME']))) ?: $r['EMP_CODE'],
                'dept'    => (string)$r['DEPT_DESC'],
                'readOn'  => $r['READ_ON'],
            ], $rows));
        }

        // Employees a message is for: active, and (every department, or currently in one of its departments)
        $rows = multiRec("
            SELECT B.ID, B.TITLE, B.MESSAGE, B.MSG_TYPE, " . masterDataLabelSql(MASTER_BROADCAST_TYPE, 'B.MSG_TYPE') . " AS TYPE_LABEL,
                   B.FOR_ALL, B.STATUS,
                   TO_CHAR(B.SHOW_FROM, 'YYYY-MM-DD') AS SHOW_FROM,
                   TO_CHAR(B.SHOW_TO, 'YYYY-MM-DD') AS SHOW_TO,
                   CASE WHEN B.STATUS = 'A' AND SYSDATE >= B.SHOW_FROM AND SYSDATE < B.SHOW_TO + 1 THEN 'LIVE'
                        WHEN B.STATUS = 'A' AND SYSDATE < B.SHOW_FROM THEN 'SCHEDULED'
                        WHEN B.STATUS = 'A' THEN 'ENDED'
                        ELSE 'CLOSED' END AS STATE,
                   (SELECT LISTAGG(BD.DEPT_ID, ',') WITHIN GROUP (ORDER BY BD.DEPT_ID)
                      FROM EPT_BROADCAST_DEPT BD WHERE BD.BROADCAST_ID = B.ID) AS DEPT_IDS,
                   (SELECT LISTAGG(D.DEPT_DESC, ', ') WITHIN GROUP (ORDER BY D.DEPT_DESC)
                      FROM EPT_BROADCAST_DEPT BD JOIN EPT_HR_DEPARTMENT D ON D.DEPT_ID = BD.DEPT_ID
                     WHERE BD.BROADCAST_ID = B.ID) AS DEPT_NAMES,
                   (SELECT COUNT(*) FROM EPT_BROADCAST_READ R WHERE R.BROADCAST_ID = B.ID) AS READ_COUNT,
                   (SELECT COUNT(*) FROM EPT_BCS_EMPLOYEE E
                     WHERE E.STATUS = 'A'
                       -- B.ID only in WHERE: the live DB (11g) rejects it in a nested JOIN ... ON (ORA-00904)
                       AND (B.FOR_ALL = 'Y' OR EXISTS (
                            SELECT 1 FROM EPT_HR_EMP_OFFICE_DET O, EPT_BROADCAST_DEPT BD
                             WHERE BD.BROADCAST_ID = B.ID
                               AND BD.DEPT_ID = O.DEPT_ID
                               AND O.EMP_CODE = E.EMP_CODE AND " . BC_CURRENT_DEPT . "))) AS TARGET_COUNT,
                   B.CREATED_BY,
                   (SELECT TRIM(E.EMP_FNAME || ' ' || E.EMP_LNAME) FROM EPT_BCS_EMPLOYEE E WHERE E.EMP_CODE = B.CREATED_BY) AS CREATED_NAME,
                   TO_CHAR(B.CREATED_ON, 'DD-Mon-YYYY HH24:MI') AS CREATED_ON
              FROM EPT_BROADCAST B
             ORDER BY B.SHOW_FROM DESC, B.ID DESC") ?: [];

        $departments = multiRec("
            SELECT DEPT_ID, DEPT_DESC FROM EPT_HR_DEPARTMENT
             WHERE DEPT_DESC IS NOT NULL
             ORDER BY UPPER(DEPT_DESC)") ?: [];

        apiResponse(true, "Broadcast messages loaded.", [
            'rows' => array_map(fn($r) => [
                'id'          => $r['ID'],
                'title'       => (string)$r['TITLE'],
                'message'     => (string)$r['MESSAGE'],
                'msgType'     => $r['MSG_TYPE'],
                'typeLabel'   => (string)$r['TYPE_LABEL'],
                'forAll'      => $r['FOR_ALL'],
                'deptIds'     => $r['DEPT_IDS'] ? explode(',', $r['DEPT_IDS']) : [],
                'deptNames'   => (string)$r['DEPT_NAMES'],
                'showFrom'    => $r['SHOW_FROM'],
                'showTo'      => $r['SHOW_TO'],
                'status'      => $r['STATUS'],
                'state'       => $r['STATE'],
                'readCount'   => (int)$r['READ_COUNT'],
                'targetCount' => (int)$r['TARGET_COUNT'],
                'createdBy'   => ucwords(mb_strtolower(trim((string)$r['CREATED_NAME']))) ?: $r['CREATED_BY'],
                'createdOn'   => $r['CREATED_ON'],
            ], $rows),
            'departments' => array_map(fn($d) => ['value' => (string)$d['DEPT_ID'], 'label' => (string)$d['DEPT_DESC']], $departments),
            'types'       => masterDataCodeOptions(MASTER_BROADCAST_TYPE),
            // the list, or Active / Closed until its SQL is run
            'statuses'    => masterDataCodeOptions(MASTER_BROADCAST_STATUS)
                ?: [['value' => 'A', 'label' => 'Active'], ['value' => 'C', 'label' => 'Closed']],
        ]);
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        apiResponse(false, "Invalid request method.", null, 405);
    }

    if (($data['action'] ?? '') === 'delete') {
        $id = trim((string)($data['id'] ?? ''));
        if (!ctype_digit($id)) {
            apiResponse(false, "Invalid message.", null, 422);
        }
        $row = singRec("
            SELECT B.ID, (SELECT COUNT(*) FROM EPT_BROADCAST_READ R WHERE R.BROADCAST_ID = B.ID) AS READ_COUNT
              FROM EPT_BROADCAST B WHERE B.ID = :id", [':id' => $id]);
        if (empty($row['ID'])) {
            apiResponse(false, "This message no longer exists.", null, 404);
        }
        if ((int)$row['READ_COUNT'] > 0) {
            apiResponse(false, "This message has already been read by {$row['READ_COUNT']} employee(s), so it cannot be deleted. Edit it and set the status to Closed instead.", null, 409);
        }
        startQry();
        // Its departments go with it (on delete cascade); the check again for a read in between.
        executeQry("
            DELETE FROM EPT_BROADCAST B
             WHERE B.ID = :id
               AND NOT EXISTS (SELECT 1 FROM EPT_BROADCAST_READ R WHERE R.BROADCAST_ID = B.ID)", '', '', [':id' => $id]);
        if (!endQry()) {
            apiResponse(false, "Unable to delete the message. Please try again.", null, 500);
        }
        bcTouchStamp();   // open popups drop it
        apiResponse(true, "Broadcast message deleted.");
    }

    $id        = trim((string)($data['id'] ?? ''));
    $title     = trim((string)($data['title'] ?? ''));
    // Editor HTML, cleaned to simple formatting (no scripts, links, event handlers, classes).
    $message   = gpCleanHtml((string)($data['message'] ?? ''));
    $msgType   = trim((string)($data['msgType'] ?? ''));
    $forAll    = ($data['forAll'] ?? 'Y') === 'N' ? 'N' : 'Y';
    $deptIds   = array_values(array_unique(array_map(fn($v) => trim((string)$v), (array)($data['deptIds'] ?? []))));
    $showFrom  = trim((string)($data['showFrom'] ?? ''));
    $showTo    = trim((string)($data['showTo'] ?? ''));
    $status    = (string)($data['status'] ?? 'A');
    $showAgain = !empty($data['showAgain']);

    $errors = [];
    if ($id !== '' && !ctype_digit($id)) $errors['id'] = "Invalid message.";
    if ($title === '') $errors['title'] = "Enter the title.";
    elseif (mastersTooLong($title, 200)) $errors['title'] = "Title can be at most 200 characters.";
    if ($message === '') $errors['message'] = "Enter the message.";
    elseif (mastersTooLong($message, 4000)) $errors['message'] = "Message is too long with its formatting (at most 4000 characters). Shorten it or remove some formatting.";
    if (!masterDataIsActiveCode(MASTER_BROADCAST_TYPE, $msgType)) $errors['msgType'] = "Select the message type.";
    if ($forAll === 'N') {
        if (!$deptIds || array_filter($deptIds, fn($d) => !ctype_digit($d))) {
            $errors['deptIds'] = "Select at least one department.";
        } else {
            $known = multiRec("SELECT DEPT_ID FROM EPT_HR_DEPARTMENT") ?: [];
            if (array_diff($deptIds, array_map(fn($r) => (string)$r['DEPT_ID'], $known))) {
                $errors['deptIds'] = "One of the departments no longer exists. Select again.";
            }
        }
    }
    if (!mastersIsDate($showFrom)) $errors['showFrom'] = "Select the date to show it from.";
    if (!mastersIsDate($showTo)) $errors['showTo'] = "Select the last date to show it.";
    elseif (empty($errors['showFrom']) && $showTo < $showFrom) $errors['showTo'] = "Must be on or after the From date.";
    // A / C only (table check): the list in Maintenance > Masters can rename them, not add codes.
    // Before sql/eportal/2026-12-21_broadcast_status_master.sql is run the list is empty: A / C are accepted.
    $statusList = masterDataRows(MASTER_BROADCAST_STATUS, true);
    if (!in_array($status, ['A', 'C'], true)
        || ($statusList && !masterDataIsActiveCode(MASTER_BROADCAST_STATUS, $status))) {
        $errors['status'] = "Select the status.";
    }

    $old = null;
    if ($id !== '' && empty($errors['id'])) {
        $old = singRec("SELECT ID, MSG_TYPE, STATUS FROM EPT_BROADCAST WHERE ID = :id", [':id' => $id]);
        if (empty($old['ID'])) {
            apiResponse(false, "This message no longer exists.", null, 404);
        }
    }
    // A closed (renamed) type that the message already has stays allowed on edit.
    if (!empty($errors['msgType']) && $old && $old['MSG_TYPE'] === $msgType) {
        unset($errors['msgType']);
    }
    if (!empty($errors['status']) && $old && $old['STATUS'] === $status && in_array($status, ['A', 'C'], true)) {
        unset($errors['status']);
    }
    // An active message whose last day is already over would never be shown.
    if (empty($errors['showTo']) && $status === 'A') {
        $today = singRec("SELECT TO_CHAR(SYSDATE, 'YYYY-MM-DD') AS D FROM DUAL");
        if ($showTo < ($today['D'] ?? '')) $errors['showTo'] = "The last date is over: nobody would see it.";
    }
    if ($errors) {
        apiResponse(false, "Please correct the highlighted fields.", null, 422, $errors);
    }

    $binds = [
        ':title' => $title,
        ':msg'   => $message,
        ':typ'   => $msgType,
        ':fa'    => $forAll,
        ':fr'    => $showFrom,
        ':todt'  => $showTo,
        ':st'    => $status,
        ':chgby' => $empCode,
    ];

    startQry();
    if ($old) {
        executeQry("
            UPDATE EPT_BROADCAST
               SET TITLE = :title, MESSAGE = :msg, MSG_TYPE = :typ, FOR_ALL = :fa,
                   SHOW_FROM = TO_DATE(:fr, 'YYYY-MM-DD'), SHOW_TO = TO_DATE(:todt, 'YYYY-MM-DD'),
                   STATUS = :st, CHG_BY = :chgby, CHG_ON = SYSDATE
             WHERE ID = :id", '', '', $binds + [':id' => $id]);
        executeQry("DELETE FROM EPT_BROADCAST_DEPT WHERE BROADCAST_ID = :id", '', '', [':id' => $id]);
        if ($showAgain) {
            executeQry("DELETE FROM EPT_BROADCAST_READ WHERE BROADCAST_ID = :id", '', '', [':id' => $id]);
        }
    } else {
        $seq = singRec("SELECT EPT_BROADCAST_SEQ.NEXTVAL AS N FROM DUAL");
        $id = (string)($seq['N'] ?? '');
        executeQry("
            INSERT INTO EPT_BROADCAST (ID, TITLE, MESSAGE, MSG_TYPE, FOR_ALL, SHOW_FROM, SHOW_TO, STATUS, CREATED_BY, CREATED_ON)
            VALUES (:id, :title, :msg, :typ, :fa, TO_DATE(:fr, 'YYYY-MM-DD'), TO_DATE(:todt, 'YYYY-MM-DD'), :st, :chgby, SYSDATE)",
            '', '', $binds + [':id' => $id]);
    }
    if ($forAll === 'N') {
        foreach ($deptIds as $deptId) {
            executeQry("INSERT INTO EPT_BROADCAST_DEPT (BROADCAST_ID, DEPT_ID) VALUES (:id, :dept)",
                '', '', [':id' => $id, ':dept' => $deptId]);
        }
    }
    if (!endQry()) {
        apiResponse(false, "Unable to save the message. Please try again.", null, 500);
    }
    bcTouchStamp();   // logged-in employees' popups pick it up within seconds
    apiResponse(true, $old ? "Broadcast message updated." : "Broadcast message saved.");
} catch (Throwable $e) {
    logOracleError(['message' => $e->getMessage(), 'file' => $e->getFile(), 'line' => $e->getLine()], 'broadcastMessages.php');
    apiResponse(false, "Unable to process the request.", null, 500);
}

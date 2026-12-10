<?php
/*
 * Maintenance > Visitor Master (EPT_VISITORS): visitors welcomed on the reception
 * standee / digital board while SYSDATE is between EFFEC_FROM and EFFEC_TO.
 * GET  -> list (latest visit first)
 * POST { id?, name, descr, visitDate: YYYY-MM-DD, fromTime: HH:MM, toTime: HH:MM, status: A|C }
 */
require_once __DIR__ . "/mastersCommon.php";
header('Content-Type: application/json');

mastersRequireMenu('eportal/visitor-master', $empCode);

try {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $rows = multiRec("
            SELECT V.ID, V.V_NAME, V.DESCR, V.STATUS,
                   TO_CHAR(V.EFFEC_FROM, 'YYYY-MM-DD') AS VISIT_DATE,
                   TO_CHAR(V.EFFEC_FROM, 'HH24:MI') AS FROM_TIME,
                   TO_CHAR(V.EFFEC_TO, 'HH24:MI') AS TO_TIME,
                   TO_CHAR(V.EFFEC_TO, 'YYYY-MM-DD') AS TO_DATE,
                   CASE WHEN V.STATUS = 'A' AND SYSDATE BETWEEN V.EFFEC_FROM AND V.EFFEC_TO THEN 'Y' ELSE 'N' END AS ON_BOARD,
                   TO_CHAR(V.CHG_ON, 'DD-Mon-YYYY') AS CHG_ON
              FROM EPT_VISITORS V
             ORDER BY V.EFFEC_FROM DESC NULLS LAST, V.ID DESC");
        apiResponse(true, "Visitors loaded.", $rows);
    }

    $id        = trim((string)($data['id'] ?? ''));
    $name      = trim((string)($data['name'] ?? ''));
    $descr     = trim((string)($data['descr'] ?? ''));
    $visitDate = trim((string)($data['visitDate'] ?? ''));
    $fromTime  = trim((string)($data['fromTime'] ?? ''));
    $toTime    = trim((string)($data['toTime'] ?? ''));
    $status    = (string)($data['status'] ?? 'A');

    $timeRe = '/^([01]\d|2[0-3]):[0-5]\d$/';
    $errors = [];
    if ($name === '') $errors['name'] = "Enter the visitor's name.";
    elseif (mastersTooLong($name, 50)) $errors['name'] = "Name can be at most 50 characters.";
    if ($descr === '') $errors['descr'] = "Enter the company / designation.";
    elseif (mastersTooLong($descr, 50)) $errors['descr'] = "Company / designation can be at most 50 characters.";
    if (!mastersIsDate($visitDate)) $errors['visitDate'] = "Select the visit date.";
    if (!preg_match($timeRe, $fromTime)) $errors['fromTime'] = "Select the start time.";
    if (!preg_match($timeRe, $toTime)) $errors['toTime'] = "Select the end time.";
    elseif (empty($errors['fromTime']) && $toTime <= $fromTime) $errors['toTime'] = "End time must be after the start time.";
    if (!in_array($status, ['A', 'C'], true)) $errors['status'] = "Select the status.";
    if ($id !== '' && !ctype_digit($id)) $errors['id'] = "Invalid visitor.";
    if ($errors) {
        apiResponse(false, "Please correct the highlighted fields.", null, 422, $errors);
    }

    $binds = [
        ':name'  => $name,
        ':descr' => $descr,
        ':fr'    => "$visitDate $fromTime",
        ':todt'    => "$visitDate $toTime",
        ':st'    => $status,
        ':chgby'    => $empCode,
    ];

    startQry();
    if ($id !== '') {
        $exists = singRec("SELECT ID FROM EPT_VISITORS WHERE ID = :id", [':id' => $id]);
        if (empty($exists['ID'])) {
            apiResponse(false, "This visitor no longer exists.", null, 404);
        }
        executeQry("
            UPDATE EPT_VISITORS
               SET V_NAME = :name, DESCR = :descr,
                   EFFEC_FROM = TO_DATE(:fr, 'YYYY-MM-DD HH24:MI'), EFFEC_TO = TO_DATE(:todt, 'YYYY-MM-DD HH24:MI'),
                   STATUS = :st, CHG_ON = SYSDATE, CHG_BY = :chgby
             WHERE ID = :id", '', '', $binds + [':id' => $id]);
    } else {
        executeQry("
            INSERT INTO EPT_VISITORS (ID, V_NAME, DESCR, EFFEC_FROM, EFFEC_TO, STATUS, CHG_ON, CHG_BY)
            VALUES (:id, :name, :descr, TO_DATE(:fr, 'YYYY-MM-DD HH24:MI'), TO_DATE(:todt, 'YYYY-MM-DD HH24:MI'), :st, SYSDATE, :chgby)",
            '', '', $binds + [':id' => mastersNewId('EPT_VISITORS')]);
    }
    if (!endQry()) {
        apiResponse(false, "Unable to save the visitor. Please try again.", null, 500);
    }
    apiResponse(true, $id !== '' ? "Visitor updated." : "Visitor added.");
} catch (Throwable $e) {
    logOracleError(['message' => $e->getMessage(), 'file' => $e->getFile(), 'line' => $e->getLine()], 'visitors.php');
    apiResponse(false, "Unable to process the request.", null, 500);
}

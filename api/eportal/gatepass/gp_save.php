<?php
require_once __DIR__ . '/../../config/path.php';

require_once "gp_head.php";

/*
 * Outdoor Duty (gate pass): save a new request (optionally sending it for authorization),
 * edit / add post remarks, or cancel.
 * Every value is sent as a bind variable, so quotes in remarks are stored as typed.
 */

$data = json_decode(file_get_contents("php://input"), true);
if (empty($data)) {
    $data = $_POST;          // multipart request (post remarks with a document)
}
$isSave = !empty($data['saveGpData']);
$isEdit = !empty($data['editGpData']);
$withAuth = !empty($data['withAuth']) && $data['withAuth'] !== 'false';

$requestId = trim((string)($data['ID'] ?? ''));
if ($requestId !== '' && !ctype_digit($requestId)) {
    apiResponse(false, "Invalid request.", null, 400);
}

// REMARKS is VARCHAR2(500 BYTE) in EPT_EMPLOYEE_GPASS
// (sql/eportal/2026-12-09_outdoor_duty_remarks_500.sql): refuse longer text with a clear
// message instead of an Oracle error (strlen counts bytes).
if (strlen((string)($data['REMARKS'] ?? '')) > 500) {
    apiResponse(false, "Remarks can be at most 500 characters.", null, 400);
}

// POST_REMARKS keeps the editor's formatting (HTML), cleaned here. The text the employee
// typed is limited to 3000 characters; with the formatting tags it is stored in
// VARCHAR2(4000 BYTE) (sql/eportal/2026-12-09_outdoor_duty_post_remarks_4000.sql).
if (isset($data['POST_REMARKS'])) {
    $data['POST_REMARKS'] = gpCleanHtml((string)$data['POST_REMARKS']);
    if (strlen(gpHtmlText($data['POST_REMARKS'])) > 3000) {
        apiResponse(false, "Post Meeting Remarks can be at most 3000 characters.", null, 400);
    }
    if (strlen($data['POST_REMARKS']) > 4000) {
        apiResponse(false, "Post Meeting Remarks have too much formatting. Please remove some formatting and try again.", null, 400);
    }
}

if ($isSave) {
    if ($requestId !== '') {
        apiResponse(false, "This request is already saved.", null, 400);
    }

    startQry();

    $gpEmpCode = trim((string)($data['EMP_CODE'] ?? ''));
    $gpDate    = trim((string)($data['GPASS_DATE'] ?? ''));
    $newType   = trim((string)($data['OUT_TYPE'] ?? ''));
    $remarks   = (string)($data['REMARKS'] ?? '');

    if ($gpEmpCode === '' || $gpDate === '' || !masterDataIsActiveCode(MASTER_OUTDOOR_DUTY_TYPE, $newType)) {
        apiResponse(false, "Please fill in the employee, date and out type.", null, 400);
    }

    // Existing requests for the same date. Cancelled (X) ones no longer block the date;
    // rejected ones still count, because the employee can resend them for authorization.
    $existingTypes = array_column(multiRec("
        SELECT OUT_TYPE
          FROM EPT_EMPLOYEE_GPASS
         WHERE EMP_CODE = :emp_code
           AND GPASS_DATE = :gp_date
           AND NVL(STATUS, 'N') <> 'X'
    ", [':emp_code' => $gpEmpCode, ':gp_date' => $gpDate]), 'OUT_TYPE');

    // RULE 1: OD / FW / TO (full day) must be the only entry of the date.
    if (in_array($newType, ["OD", "FW", "TO"], true) && count($existingTypes) > 0) {
        apiResponse(false, "Only one " . $newType . " entry allowed for this date", null, 200);
    }
    // RULE 2: a full-day entry blocks every other entry.
    if (array_intersect($existingTypes, ["OD", "FW", "TO"])) {
        apiResponse(false, "Full-day/Field/Tour entry already exists for this date", null, 200);
    }
    // RULE 3: FO / SO once each per date (FO + SO together is allowed). OI is always allowed.
    if ($newType === "FO" && in_array("FO", $existingTypes, true)) {
        apiResponse(false, "First Half already exists for this date", null, 200);
    }
    if ($newType === "SO" && in_array("SO", $existingTypes, true)) {
        apiResponse(false, "Second Half already exists for this date", null, 200);
    }

    $manager = gpManagerOf($gpEmpCode);

    $insertId = executeQry("
        INSERT INTO EPT_EMPLOYEE_GPASS (ID, GPASS_NO, GPASS_DATE, EMP_CODE, OUT_TYPE, REMARKS, STATUS, CHG_ON, CHG_BY, AUTH_BY)
        VALUES (NULL, 'null', :gp_date, :emp_code, :out_type, :remarks, 'N', SYSDATE, :chg_by, NULL)
        RETURNING ID INTO :newId", 'newId', '', [
        ':gp_date'  => $gpDate,
        ':emp_code' => $gpEmpCode,
        ':out_type' => $newType,
        ':remarks'  => $remarks,
        ':chg_by'   => (string)$empCode,
    ]);

    if (!$insertId) {
        endQry();
        apiResponse(false, "Unable to save Outdoor Duty.", null, 500);
    }

    executeQry("
        INSERT INTO EPT_USER_TASKS_LOG (ID, USER_TASKID, TASK_ID, TRAN_CODE, STATUS, REMARKS, SITE_CODE, EMP_CODE_FOR, IP_ADDR, CHG_ON, CHG_BY)
        VALUES (NULL, NULL, '2', :tran_code, 'O', :remarks, :site_code, :emp_code_for, NULL, SYSDATE, :chg_by)", '', '', [
        ':tran_code'    => (string)$insertId,
        ':remarks'      => $remarks,
        ':site_code'    => $_SESSION['eppSiteCode'] ?? null,
        ':emp_code_for' => $manager,
        ':chg_by'       => $_SESSION['eppEmpCode'] ?? null,
    ]);

    if (!$withAuth) {
        if (!endQry()) {
            apiResponse(false, "Unable to save Outdoor Duty.", null, 500);
        }
        apiResponse(true, "Gatepass generated successfully", [
            "task_id"  => $insertId,
            "gpass_id" => $insertId,
        ]);
    }

    $gpass = gpRequest($insertId);
    // Step 1 only: the post meeting remarks task is created when the request is approved.
    $taskId = gpCreateAuthTask($gpass, $manager, (string)$empCode);

    executeQry("UPDATE EPT_EMPLOYEE_GPASS SET STATUS = 'T', CHG_BY = :chg_by, CHG_ON = SYSDATE WHERE ID = :id", '', '',
        [':chg_by' => (string)$empCode, ':id' => (string)$insertId]);

    gpMailManager($gpass, $manager, (string)$empCode, 'Hi<br><br>The Following Outdoor Duty Request has been Raised.');

    if (!endQry()) {
        apiResponse(false, "Unable to save Outdoor Duty.", null, 500);
    }
    apiResponse(true, "Gatepass generated and send for Authorization successfully", [
        "task_id"  => $taskId,
        "gpass_id" => $insertId,
    ]);
}
else if ($isEdit) {
    if ($requestId === '') {
        apiResponse(false, "Invalid request.", null, 400);
    }

    startQry();

    $set   = ["OUT_TYPE = :out_type", "REMARKS = :remarks"];
    $binds = [
        ':out_type' => (string)($data['OUT_TYPE'] ?? ''),
        ':remarks'  => (string)($data['REMARKS'] ?? ''),
        ':id'       => $requestId,
    ];

    $postRemarks = (string)($data['POST_REMARKS'] ?? '');
    $docPath = '';

    if ($postRemarks !== '') {
        if (!empty($_FILES['POST_REMARKS_DOC']['name'])) {
            // Safe, collision-free file name instead of the client's name (path traversal / overwrite).
            $ext = strtolower(pathinfo($_FILES['POST_REMARKS_DOC']['name'], PATHINFO_EXTENSION));
            $safeExt = preg_replace('/[^a-z0-9]/', '', $ext);
            $generatedName = 'gatepass_' . bin2hex(random_bytes(8)) . ($safeExt ? '.' . $safeExt : '');

            $uploadDir = hrmsDocPath(GATEPASS_DOCS_DIR) . '/';
            if (!is_dir($uploadDir)) {
                mkdir($uploadDir, 0755, true);
            }
            if (!move_uploaded_file($_FILES['POST_REMARKS_DOC']['tmp_name'], $uploadDir . $generatedName)) {
                apiResponse(false, "Unable to store uploaded document.", null, 500);
            }
            // Web-relative path saved to the DB / returned to the frontend
            $docPath = GATEPASS_DOCS_DIR . '/' . $generatedName;
        }

        $set[] = "POST_REMARKS = :post_remarks";
        $set[] = "CHG_BY = :chg_by";
        $set[] = "CHG_ON = SYSDATE";
        $binds[':post_remarks'] = $postRemarks;
        $binds[':chg_by'] = (string)$empCode;

        if ($docPath !== '') {
            $set[] = "POST_REMARKS_DOC = :doc_path";
            $binds[':doc_path'] = $docPath;
        }
    }

    $editedId = executeQry("UPDATE EPT_EMPLOYEE_GPASS SET " . implode(", ", $set) . " WHERE ID = :id RETURNING ID INTO :editId",
        'editId', '', $binds);

    if ($editedId && $postRemarks !== '') {
        // The employee's post remarks task (22) stays open: the employee closes it after the
        // approver has read the remarks. Step 3: open the approver's review task (21) now;
        // for a request still pending, approving it opens the review (gpApproveRequest).
        $gpass = gpRequest($requestId);
        $manager = gpManagerOf($gpass['EMP_CODE']);
        if (($gpass['STATUS'] ?? '') === 'A') {
            $reviewer = trim((string)($gpass['AUTH_BY'] ?? '')) ?: $manager;
            gpCreateReviewTask($gpass, $reviewer, (string)$empCode);
        }

        $extra = ['Post OD Remarks' => $postRemarks];
        if ($docPath !== '') {
            $extra['Post OD Document'] = '<a href="' . htmlspecialchars(EPORTAL_LEGACY_URL . $docPath, ENT_QUOTES, 'UTF-8') . '">Click Here</a>';
        }
        gpMailManager(
            $gpass,
            $manager,
            (string)$empCode,
            'Hi ' . htmlspecialchars(ucwords(strtolower(getEmpInfoByCode($manager))), ENT_QUOTES, 'UTF-8') . ',<br><br>'
                . htmlspecialchars(ucwords(strtolower(getEmpInfoByCode($empCode))), ENT_QUOTES, 'UTF-8')
                . ' has modified the post remarks for the outdoor.',
            $extra,
            ''
        );
    }

    if (!endQry()) {
        apiResponse(false, "Unable to update Outdoor Duty.", null, 500);
    }
    apiResponse(true, "Gatepass updated successfully");
}
else if (!empty($data['closeTicket'])) {
    if ($requestId === '') {
        apiResponse(false, "Invalid request.", null, 400);
    }

    /*
     * Self cancel: only the employee's own request, and only before approval
     * (N = saved, not sent; T = pending authorization; R = rejected).
     * An approved request cannot be cancelled: the reason goes in the post remarks.
     * The manager's pending approval task (349) is withdrawn and the HOD gets an
     * information notification (EPT_NOTIFICATION), read and closed from the header bell.
     * A cancelled request (X) no longer blocks the date, so a new one can be raised.
     */
    $gpass = gpRequest($requestId);
    $me = (string)$empCode;
    if (empty($gpass['ID']) || ((string)$gpass['EMP_CODE'] !== $me && (string)$gpass['CHG_BY'] !== $me)) {
        apiResponse(false, "Outdoor Duty request not found.", null, 404);
    }
    $status = trim((string)($gpass['STATUS'] ?? ''));
    if ($status === 'A') {
        apiResponse(false, "An approved Outdoor Duty cannot be cancelled. Please give the reason in the Post Meeting Remarks.", null, 409);
    }
    if ($status === 'X') {
        apiResponse(false, "This Outdoor Duty request is already cancelled.", null, 409);
    }
    if (!in_array($status, ['N', 'T', 'R'], true)) {
        apiResponse(false, "This Outdoor Duty request cannot be cancelled.", null, 409);
    }

    // Who has it pending: the assignee of the open approval task, else the manager.
    $pendingWith = '';
    if ($status === 'T') {
        $row = singRec("
            SELECT EMP_CODE_FOR FROM (
                SELECT EMP_CODE_FOR FROM EPT_USER_TASKS
                 WHERE TASK_ID = '349' AND TRAN_CODE = :id AND STATUS = 'O' AND EMP_CODE_FOR IS NOT NULL
                 ORDER BY CREATED_ON DESC
            ) WHERE ROWNUM = 1", [':id' => $requestId]);
        $pendingWith = trim((string)($row['EMP_CODE_FOR'] ?? '')) ?: gpManagerOf($gpass['EMP_CODE']);
    }

    startQry();
    // STATUS in the WHERE: if the manager approved it meanwhile, nothing is cancelled.
    $cancelledId = executeQry("
        UPDATE EPT_EMPLOYEE_GPASS SET STATUS = 'X', CHG_BY = :chg_by, CHG_ON = SYSDATE
         WHERE ID = :id AND STATUS = :old_status
        RETURNING ID INTO :cancelId", 'cancelId', '',
        [':chg_by' => $me, ':id' => $requestId, ':old_status' => $status]);
    if (!$cancelledId) {
        endQry();
        apiResponse(false, "This Outdoor Duty request has just been updated. Please refresh and try again.", null, 409);
    }

    // Withdraw the manager's pending approval task. Not approved, so there is no
    // post remarks (22) or review (21) task to close.
    executeQry("
        UPDATE EPT_USER_TASKS
           SET STATUS = 'C', AUTH_ON = SYSDATE, CHG_ON = SYSDATE, REMARKS = 'Withdrawn: cancelled by the employee'
         WHERE TASK_ID = '349' AND TRAN_CODE = :id AND STATUS = 'O'", '', '', [':id' => $requestId]);

    // Intimation to the HOD: only when it was pending with them.
    if ($pendingWith !== '' && $pendingWith !== $me) {
        // Plain text: singRec() HTML-escapes the values, undo that here.
        $plain = fn($v) => trim(html_entity_decode((string)$v, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $descr = 'Outdoor Duty cancelled: ' . ucwords(strtolower($plain(getEmpInfoByCode($gpass['EMP_CODE']))))
            . ' (' . $plain($gpass['EMP_CODE']) . ') has cancelled the Outdoor Duty request dated ' . $plain($gpass['GPASS_DATE'])
            . ' (' . masterDataLabel(MASTER_OUTDOOR_DUTY_TYPE, $plain($gpass['OUT_TYPE'])) . ') that was pending your authorization.';
        if ($plain($gpass['REMARKS']) !== '') {
            $descr .= ' Remarks: ' . $plain($gpass['REMARKS']);
        }
        executeQry("
            INSERT INTO EPT_NOTIFICATION (ID, EMP_CODE, ASON_DATE, ATTN_TYPE, DESCR, VIEWED_ON)
            VALUES (NULL, :emp_code, SYSDATE, 'OD_CANCEL', :descr, NULL)", '', '', [
            ':emp_code' => $pendingWith,
            ':descr'    => mb_strcut($descr, 0, 4000, 'UTF-8'),
        ]);
    }

    if (!endQry()) {
        apiResponse(false, "Unable to cancel Outdoor Duty.", null, 500);
    }
    apiResponse(true, "Outdoor Duty request cancelled successfully.");
}

apiResponse(false, "Invalid action.", null, 400);

<?php
/*
 * My Profile: ask HR to change the bank details (approved in HRMS, authorizeBankDetails.php).
 *
 * Supporting documents (PDF, JPG or PNG, at most 1MB each):
 *   cheque_doc   cancelled cheque: required when the bank name, branch, IFSC or account
 *                number changes                              -> DOC_NAME1 / DOC_PATH1
 *   nominee_doc  Aadhaar card of the nominee: required when a new nominee is given
 *                                                            -> DOC_NAME2 / DOC_PATH2
 * A missing document is refused with 422 and data.field, shown under that field.
 */
require_once __DIR__ . '/../../config/path.php';

require_once __DIR__ . '/../../config/session.php';
require_once __DIR__ . '/../../cors.php';
require_once __DIR__ . '/../../config/db.php';

$sql___func___con = db_eportal();

require_once __DIR__ . '/../../config/functions.php';
require_once __DIR__ . '/../../config/utils.php';
require_once __DIR__ . '/../../config/profileMask.php';

header('Content-Type: application/json; charset=UTF-8');

try {
    /* ===========================================
       SESSION VALIDATION
    =========================================== */

    $empCode = $_SESSION['emp_code'] ?? $_SESSION['EMP_CODE'] ?? $_SESSION['employee_code'] ?? '';

    if (empty($empCode)) {
        apiResponse(false, 'Unauthorized access.', null, 401);
    }

    /* ===========================================
       READ & PARSE INPUT (Supports FormData & JSON)
    =========================================== */

    if (!empty($_POST)) {
        $data = $_POST;
    } else {
        $raw = file_get_contents('php://input');
        $data = json_decode($raw, true) ?? [];
    }

    if (!is_array($data)) {
        apiResponse(false, 'Invalid request data.', null, 400);
    }

    /* ===========================================
       READ NEW BANK DETAILS
    =========================================== */

    $newBankName = strtoupper(trim((string) ($data['bank_name'] ?? '')));
    $newBranch   = strtoupper(trim((string) ($data['bank_branch'] ?? '')));
    $newIfsc     = strtoupper(trim((string) ($data['bank_ifsc'] ?? '')));
    $newAcno     = trim((string) ($data['bank_acno'] ?? ''));
    $newNominee  = trim((string) ($data['bank_nominee'] ?? ''));

    /* ===========================================
       VALIDATION
    =========================================== */

    if (
        $newBankName === '' ||
        $newBranch === '' ||
        $newIfsc === '' ||
        $newAcno === ''
    ) {
        apiResponse(false, 'Please enter all required bank details.', null, 400);
    }

    // HR_EMP_BANK_DET.BANK_NOMINEE is VARCHAR2(20): a longer name would fail at approval.
    if (mb_strlen($newNominee, 'UTF-8') > 20) {
        apiResponse(false, 'Bank Nominee can be at most 20 characters.', ['field' => 'bank_nominee'], 422);
    }

    if (!preg_match('/^[A-Z0-9]+$/', $newIfsc) || strlen($newIfsc) !== 11) {
        apiResponse(false, 'IFSC must be exactly 11 alphanumeric characters.', null, 400);
    }

    /* Profile masking: the account number sent back still masked (XXXXXX1234)
       was not changed, so keep the stored one (config/profileMask.php). */
    if (looksMasked($newAcno)) {
        $storedAcct = singRec("SELECT TRIM(BANK_ACCT) BANK_ACCT FROM EPT_BCS_EMPLOYEE WHERE EMP_CODE = :emp_code",
            [':emp_code' => (string)$empCode]) ?: [];
        if (isUnchangedMasked($newAcno, $storedAcct['BANK_ACCT'] ?? '', 'number')) {
            $newAcno = trim((string)$storedAcct['BANK_ACCT']);
        } else {
            apiResponse(false, 'Please enter the full account number, or click "Show details" first.', null, 400);
        }
    }

    if (!preg_match('/^[0-9]+$/', $newAcno)) {
        apiResponse(false, 'Account number should contain digits only.', null, 400);
    }

    /* ===========================================
       PRE-FETCH TASK MASTER & OFFICE DETAILS
    =========================================== */

    $task = singRec("
        SELECT
            t.*,
            TO_CHAR(TRUNC(SYSDATE) + t.EXPIRY_DAYS, 'YYYY-MM-DD HH24:MI:SS') AS EXPDT
        FROM EPT_HR_TASK_MASTER t
        WHERE TASK_LABEL = 'Change Bank Info'
    ");

    if (empty($task) || empty($task['ID']) || empty($task['EXPDT'])) {
        apiResponse(false, 'Task configuration not found or incomplete for bank details authorization.', null, 500);
    }

    $empOfficeInfo = singRec("
        SELECT o.DIVSN_ID, o.DEPT_ID
        FROM EPT_HR_EMP_OFFICE_DET o
        WHERE o.EMP_CODE = :emp_code
    ", [':emp_code' => $empCode]);

    $divsnId = !empty($empOfficeInfo['DIVSN_ID']) ? (int) $empOfficeInfo['DIVSN_ID'] : 0;
    $deptId  = !empty($empOfficeInfo['DEPT_ID'])  ? (int) $empOfficeInfo['DEPT_ID']  : 0;

    /* ===========================================
       FETCH CURRENT BANK DETAILS
    =========================================== */

    $oldSql = "
        SELECT
            BANK_NAME,
            AC_BRANCH_NAME,
            AC_IFSC_NO,
            BANK_ACCT,
            BANK_NOMINEE
        FROM EPT_BCS_EMPLOYEE
        WHERE EMP_CODE = :emp_code
    ";

    $stmtOld = oci_parse($sql___func___con, $oldSql);
    oci_bind_by_name($stmtOld, ':emp_code', $empCode);
    oci_execute($stmtOld);
    $oldRec = oci_fetch_assoc($stmtOld);
    oci_free_statement($stmtOld);

    if (!$oldRec) {
        apiResponse(false, 'Employee profile record not found.', null, 404);
    }

    $oldBankName = strtoupper(trim((string) ($oldRec['BANK_NAME'] ?? '')));
    $oldBranch   = strtoupper(trim((string) ($oldRec['AC_BRANCH_NAME'] ?? '')));
    $oldIfsc     = strtoupper(trim((string) ($oldRec['AC_IFSC_NO'] ?? '')));
    $oldAcno     = trim((string) ($oldRec['BANK_ACCT'] ?? ''));
    $oldNominee  = trim((string) ($oldRec['BANK_NOMINEE'] ?? ''));

    /* ===========================================
       CHECK FOR EXISTING PENDING REQUEST
    =========================================== */

    $checkPendingSql = "
        SELECT
            ID,
            NEW_BANK_NAME,
            NEW_BANK_BRANCH,
            NEW_BANK_IFSC,
            NEW_BANK_ACNO,
            NEW_BANK_NOMINEE,
            DOC_NAME1,
            TO_CHAR(CHG_ON, 'DD-Mon-YYYY HH24:MI') AS REQ_DATE
        FROM EPT_HR_EMP_BANK_REQ
        WHERE EMP_CODE = :emp_code
          AND STATUS IN ('N', 'T')
        ORDER BY ID DESC
    ";

    $stmtPending = oci_parse($sql___func___con, $checkPendingSql);
    oci_bind_by_name($stmtPending, ':emp_code', $empCode);
    oci_execute($stmtPending);
    $pendingRec = oci_fetch_assoc($stmtPending);
    oci_free_statement($stmtPending);

    if ($pendingRec) {
        apiResponse(
            false,
            'A bank details update request is already pending for authorization.',
            [
                'pending_req_id' => $pendingRec['ID'],
                'req_date'       => $pendingRec['REQ_DATE'],
                'pending_data'   => [
                    'bank_name'    => $pendingRec['NEW_BANK_NAME'] ?? '',
                    'bank_branch'  => $pendingRec['NEW_BANK_BRANCH'] ?? '',
                    'bank_ifsc'    => $pendingRec['NEW_BANK_IFSC'] ?? '',
                    'bank_acno'    => $pendingRec['NEW_BANK_ACNO'] ?? '',
                    'bank_nominee' => $pendingRec['NEW_BANK_NOMINEE'] ?? '',
                    'document'     => $pendingRec['DOC_NAME1'] ?? '',
                ]
            ],
            409
        );
    }

    /* ===========================================
       CHECK FOR DATA CHANGES
    =========================================== */

    $bankNameChanged = ($oldBankName !== $newBankName);
    $branchChanged   = ($oldBranch !== $newBranch);
    $ifscChanged     = ($oldIfsc !== $newIfsc);
    $accountChanged  = ($oldAcno !== $newAcno);
    $nomineeChanged  = ($oldNominee !== $newNominee);

    // The account itself (bank, branch, IFSC, number): proved by a cancelled cheque.
    $accountDetailsChanged = $bankNameChanged || $branchChanged || $ifscChanged || $accountChanged;
    // A new nominee is proved by the nominee's Aadhaar card (removing the nominee needs none).
    $nomineeNeedsProof = $nomineeChanged && $newNominee !== '';

    if (!$accountDetailsChanged && !$nomineeChanged) {
        apiResponse(false, 'No changes found in bank details.', null, 400);
    }

    /* ===========================================
       SUPPORTING DOCUMENTS (1MB max each)
    =========================================== */

    $chequeDoc  = bankDocUpload('cheque_doc', 'cancelled cheque', $accountDetailsChanged);
    $nomineeDoc = bankDocUpload('nominee_doc', "nominee's Aadhaar card", $nomineeNeedsProof);

    // Only now, with everything checked, are the files kept.
    $docName1 = $docPath1 = $docName2 = $docPath2 = null;
    if ($chequeDoc) {
        [$docName1, $docPath1] = bankDocStore($chequeDoc, 'B_' . $empCode);
    }
    if ($nomineeDoc) {
        [$docName2, $docPath2] = bankDocStore($nomineeDoc, 'BN_' . $empCode);
    }

    /* ===========================================
       RESOLVE CLIENT IP ADDRESS
    =========================================== */

    // Client IP for the task log (X-Forwarded-For only from trusted proxies, see config/logger.php)

    $clientIp = authClientIp();

    /* ===========================================
       STEP 1: INSERT INTO EPT_HR_EMP_BANK_REQ
    =========================================== */

    $reqId = null;
    $status = 'N';

    $insertReqSql = "
        INSERT INTO EPT_HR_EMP_BANK_REQ
        (
            EMP_CODE,
            BANK_NAME,
            BANK_BRANCH,
            BANK_IFSC,
            BANK_ACNO,
            BANK_NOMINEE,
            NEW_BANK_NAME,
            NEW_BANK_BRANCH,
            NEW_BANK_IFSC,
            NEW_BANK_ACNO,
            NEW_BANK_NOMINEE,
            DOC_NAME1,
            DOC_PATH1,
            DOC_NAME2,
            DOC_PATH2,
            STATUS,
            CHG_ON,
            CHG_BY
        )
        VALUES
        (
            :emp_code,
            :old_bank_name,
            :old_bank_branch,
            :old_bank_ifsc,
            :old_bank_acno,
            :old_bank_nominee,
            :new_bank_name,
            :new_bank_branch,
            :new_bank_ifsc,
            :new_bank_acno,
            :new_bank_nominee,
            :doc_name1,
            :doc_path1,
            :doc_name2,
            :doc_path2,
            :status,
            SYSDATE,
            :chg_by
        )
        RETURNING ID INTO :req_id
    ";

    $stmtReq = oci_parse($sql___func___con, $insertReqSql);
    if (!$stmtReq) {
        $err = oci_error($sql___func___con);
        logOracleError($err, $insertReqSql);
        apiResponse(false, 'Failed to prepare bank request statement.', null, 500);
    }

    oci_bind_by_name($stmtReq, ':emp_code', $empCode);
    oci_bind_by_name($stmtReq, ':old_bank_name', $oldBankName);
    oci_bind_by_name($stmtReq, ':old_bank_branch', $oldBranch);
    oci_bind_by_name($stmtReq, ':old_bank_ifsc', $oldIfsc);
    oci_bind_by_name($stmtReq, ':old_bank_acno', $oldAcno);
    oci_bind_by_name($stmtReq, ':old_bank_nominee', $oldNominee);

    oci_bind_by_name($stmtReq, ':new_bank_name', $newBankName);
    oci_bind_by_name($stmtReq, ':new_bank_branch', $newBranch);
    oci_bind_by_name($stmtReq, ':new_bank_ifsc', $newIfsc);
    oci_bind_by_name($stmtReq, ':new_bank_acno', $newAcno);
    oci_bind_by_name($stmtReq, ':new_bank_nominee', $newNominee);

    oci_bind_by_name($stmtReq, ':doc_name1', $docName1);
    oci_bind_by_name($stmtReq, ':doc_path1', $docPath1);
    oci_bind_by_name($stmtReq, ':doc_name2', $docName2);
    oci_bind_by_name($stmtReq, ':doc_path2', $docPath2);
    oci_bind_by_name($stmtReq, ':status', $status);
    oci_bind_by_name($stmtReq, ':chg_by', $empCode);
    oci_bind_by_name($stmtReq, ':req_id', $reqId, 32);

    if (!oci_execute($stmtReq, OCI_NO_AUTO_COMMIT)) {
        $err = oci_error($stmtReq);
        logOracleError($err, $insertReqSql);
        oci_rollback($sql___func___con);
        oci_free_statement($stmtReq);
        apiResponse(false, 'Unable to record bank update request: ' . ($err['message'] ?? ''), null, 500);
    }
    oci_free_statement($stmtReq);

    if (empty($reqId)) {
        oci_rollback($sql___func___con);
        apiResponse(false, 'Failed to generate authorization request ID.', null, 500);
    }

    /* ===========================================
       STEP 2: INSERT INTO EPT_HR_USER_TASKS
    =========================================== */

    $tranDesc = "Bank details update request submitted by employee {$empCode} for authorization.";
    $userTaskId = null;

    $insertTaskSql = "
        INSERT INTO EPT_HR_USER_TASKS
        (
            TASK_ID,
            STATUS,
            TRAN_CODE,
            TASK_TYPE,
            TRAN_DESC,
            TASK_GRP_DESC,
            EMP_CODE_FOR,
            REMARKS,
            COMP_ID,
            DIVSN_ID,
            DEPT_ID,
            EXPIRE_ON,
            CREATED_ON,
            CREATED_BY,
            IP_ADDR
        )
        VALUES
        (
            :task_id,
            'O',
            :tran_code,
            'A',
            :tran_desc,
            :task_grp_desc,
            NULL,   -- EMP_CODE_FOR: unassigned, so HR users with this task access get it (the requester is CREATED_BY)
            'SENT FOR CONFIRMATION',
            1,
            :divsn_id,
            :dept_id,
            TO_DATE(:expire_on, 'YYYY-MM-DD HH24:MI:SS'),
            SYSDATE,
            :created_by,
            :ip_addr
        )
        RETURNING ID INTO :user_task_id
    ";

    $stmtTask = oci_parse($sql___func___con, $insertTaskSql);
    if (!$stmtTask) {
        $err = oci_error($sql___func___con);
        logOracleError($err, $insertTaskSql);
        oci_rollback($sql___func___con);
        apiResponse(false, 'Failed to prepare authorization task statement.', null, 500);
    }

    oci_bind_by_name($stmtTask, ':task_id', $task['ID']);
    oci_bind_by_name($stmtTask, ':tran_code', $reqId);
    oci_bind_by_name($stmtTask, ':tran_desc', $tranDesc);
    oci_bind_by_name($stmtTask, ':task_grp_desc', $task['TASK_LABEL']);
    oci_bind_by_name($stmtTask, ':divsn_id', $divsnId);
    oci_bind_by_name($stmtTask, ':dept_id', $deptId);
    oci_bind_by_name($stmtTask, ':expire_on', $task['EXPDT']);
    oci_bind_by_name($stmtTask, ':created_by', $empCode);
    oci_bind_by_name($stmtTask, ':ip_addr', $clientIp);
    oci_bind_by_name($stmtTask, ':user_task_id', $userTaskId, 32);

    if (!oci_execute($stmtTask, OCI_NO_AUTO_COMMIT)) {
        $err = oci_error($stmtTask);
        logOracleError($err, $insertTaskSql);
        oci_rollback($sql___func___con);
        oci_free_statement($stmtTask);
        apiResponse(false, 'Unable to create workflow authorization task.', null, 500);
    }
    oci_free_statement($stmtTask);

    if (empty($userTaskId)) {
        oci_rollback($sql___func___con);
        apiResponse(false, 'Failed to generate workflow task ID.', null, 500);
    }

    /* ===========================================
       STEP 3: LINK TASK_ID BACK TO REQUEST
    =========================================== */

    $updateLinkSql = "
        UPDATE EPT_HR_EMP_BANK_REQ
        SET TASK_ID = :user_task_id
        WHERE ID = :req_id
    ";

    $stmtLink = oci_parse($sql___func___con, $updateLinkSql);
    if (!$stmtLink) {
        $err = oci_error($sql___func___con);
        logOracleError($err, $updateLinkSql);
        oci_rollback($sql___func___con);
        apiResponse(false, 'Failed to prepare task linkage statement.', null, 500);
    }

    oci_bind_by_name($stmtLink, ':user_task_id', $userTaskId);
    oci_bind_by_name($stmtLink, ':req_id', $reqId);

    if (!oci_execute($stmtLink, OCI_NO_AUTO_COMMIT)) {
        $err = oci_error($stmtLink);
        logOracleError($err, $updateLinkSql);
        oci_rollback($sql___func___con);
        oci_free_statement($stmtLink);
        apiResponse(false, 'Unable to link task ID with bank request.', null, 500);
    }
    oci_free_statement($stmtLink);

    /* ===========================================
       STEP 4: COMMIT TRANSACTION
    =========================================== */

    if (!oci_commit($sql___func___con)) {
        $err = oci_error($sql___func___con);
        logOracleError($err, 'Commit failed for EPT_HR_EMP_BANK_REQ');
        oci_rollback($sql___func___con);
        apiResponse(false, 'Unable to finalize bank request submission.', null, 500);
    }

    bankDocsCleanup(null, true);   // committed: keep the documents

    /* ===========================================
       SUCCESS RESPONSE
    =========================================== */

    apiResponse(
        true,
        'Bank details update request submitted successfully for authorization.',
        [
            'request_id'   => $reqId,
            'user_task_id' => $userTaskId,
            'doc_name'     => $docName1,
            'nominee_doc'  => $docName2,
        ],
        200
    );
} catch (Throwable $e) {
    if (isset($sql___func___con) && $sql___func___con) {
        oci_rollback($sql___func___con);
    }

    logOracleError(['message' => $e->getMessage()], 'saveBankDetails.php');
    apiResponse(false, 'An internal error occurred while processing your request.', null, 500);
}

/**
 * Checks one uploaded document. Returns null when none was sent and it is not required,
 * otherwise ['tmp', 'name', 'ext']. Refuses with 422 and data.field = $field.
 */
function bankDocUpload(string $field, string $label, bool $required): ?array
{
    $file = $_FILES[$field] ?? null;
    if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        if ($required) {
            apiResponse(false, "Please upload the {$label}.", ['field' => $field], 422);
        }
        return null;
    }
    if ($file['error'] !== UPLOAD_ERR_OK) {
        $tooBig = in_array($file['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true);
        apiResponse(false, $tooBig ? 'The document cannot exceed 1MB.' : "Unable to upload the {$label}. Please try again.",
            ['field' => $field], 422);
    }

    $name = basename((string)$file['name']);
    $ext  = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    if (!in_array($ext, ['pdf', 'jpg', 'jpeg', 'png'], true)) {
        apiResponse(false, 'Only PDF, JPG or PNG files are allowed.', ['field' => $field], 422);
    }
    if ((int)$file['size'] > 1024 * 1024) {
        apiResponse(false, 'The document cannot exceed 1MB.', ['field' => $field], 422);
    }
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime  = finfo_file($finfo, $file['tmp_name']);
    finfo_close($finfo);
    if (!in_array($mime, ['application/pdf', 'image/jpeg', 'image/png'], true)) {
        apiResponse(false, 'The file is not a valid PDF, JPG or PNG.', ['field' => $field], 422);
    }

    return ['tmp' => $file['tmp_name'], 'name' => $name, 'ext' => $ext];
}

/**
 * Files saved by this request are deleted again when the request ends without the
 * commit (any error after the upload), so no orphan documents stay on the server.
 * bankDocsCleanup(null, true) after the commit keeps them.
 */
function bankDocsCleanup(?string $file = null, bool $keep = false): void
{
    static $files = [], $registered = false, $kept = false;
    if ($keep) {
        $kept = true;
        return;
    }
    $files[] = $file;
    if (!$registered) {
        $registered = true;
        register_shutdown_function(static function () use (&$files, &$kept) {
            if ($kept) return;
            foreach ($files as $f) {
                if ($f && is_file($f)) @unlink($f);
            }
        });
    }
}

/** Moves a checked upload into the bank documents folder: [DOC_NAME, DOC_PATH]. */
function bankDocStore(array $doc, string $prefix): array
{
    $dir = documentRootPath(BANK_DOCS_DIR) . '/';
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    // e.g. "B_00575_1726918293_ab12.pdf"; the shown name is the original, shortened
    $path = $prefix . '_' . time() . '_' . bin2hex(random_bytes(2)) . '.' . $doc['ext'];
    if (!move_uploaded_file($doc['tmp'], $dir . $path)) {
        apiResponse(false, 'Failed to save the uploaded document.', null, 500);
    }
    bankDocsCleanup($dir . $path);
    $name = mb_substr(pathinfo($doc['name'], PATHINFO_FILENAME), 0, 40, 'UTF-8') . '.' . $doc['ext'];
    return [$name, $path];
}


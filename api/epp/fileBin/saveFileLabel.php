<?php
/*
 * File Label: adds a file (next file number of the site + department) or renames one that has no
 * associate files yet.
 * Request:  POST { id?, site, dept, name }
 * Response: { id, fileNo }
 */

require_once __DIR__ . "/fileLabelCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppFlbAccess($empCode, true);
    $id = trim((string)($data['id'] ?? ''));
    $site = trim((string)($data['site'] ?? ''));
    $dept = trim((string)($data['dept'] ?? ''));
    $name = trim(preg_replace('/\s+/u', ' ', (string)($data['name'] ?? '')));

    $errors = [];
    if ($id === '') {
        if (eppFlbPick($site, eppFlbSites($empCode)) === '') $errors['site'] = "Please select the site.";
        if (eppFlbPick($dept, eppFlbDepts($empCode)) === '') $errors['dept'] = "Please select the department.";
    }
    if ($name === '') $errors['name'] = "Please enter the file name.";
    elseif (mb_strlen($name) > EPP_FLB_MAX['name']) $errors['name'] = "File name can be at most " . EPP_FLB_MAX['name'] . " characters.";
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    $by = mb_substr(mb_strtoupper($empCode), 0, 10);

    if ($id !== '') {
        $file = eppFlbOwnFile($empCode, $id);
        eppFlbRequireActive($file);
        $has = multiRec("SELECT COUNT(*) AS N FROM BCS_FILE_DET WHERE FILE_ID = TO_NUMBER(:p_id)", [':p_id' => $id]);
        if ((int)($has[0]['N'] ?? 0) > 0) {
            apiResponse(false, "File {$file['FILE_NO']} already has associate files; its name can't be changed.", null, 409);
        }
        eppFlbExec(
            "UPDATE BCS_FILE_LABEL SET FILE_NAME = :p_name, CHG_ON = SYSDATE, CHG_BY = :p_by WHERE ID = TO_NUMBER(:p_id)",
            [':p_name' => $name, ':p_by' => $by, ':p_id' => $id]
        );
        oci_commit($sql___func___con);
        apiResponse(true, "File {$file['FILE_NO']} updated.", ['id' => $id, 'fileNo' => (string)$file['FILE_NO']]);
    }

    // Next number per site + department; the table is locked so two users can't take the same one.
    eppFlbExec("LOCK TABLE BCS_FILE_LABEL IN EXCLUSIVE MODE", []);
    $next = multiRec(
        "SELECT NVL(MAX(FILE_NO), 0) + 1 AS N FROM BCS_FILE_LABEL WHERE SITE_CODE = :p_site AND DEPT_CODE = :p_dept",
        [':p_site' => $site, ':p_dept' => $dept]
    );
    $fileNo = (string)($next[0]['N'] ?? '1');
    $binds = [
        ':p_site' => $site, ':p_no' => $fileNo, ':p_dept' => $dept, ':p_name' => $name,
        ':p_by' => $by, ':p_emp' => $empCode, ':o_id' => '',
    ];
    eppTaskExec(   // by reference: :o_id comes back
        "INSERT INTO BCS_FILE_LABEL (SITE_CODE, FILE_NO, DEPT_CODE, FILE_NAME, CHG_ON, CHG_BY, CREATED_BY, STATUS, STATUS_DATE)
         VALUES (:p_site, TO_NUMBER(:p_no), :p_dept, :p_name, SYSDATE, :p_by, :p_emp, 'A', SYSDATE)
         RETURNING ID INTO :o_id",
        $binds,
        [':o_id']
    );
    oci_commit($sql___func___con);
    apiResponse(true, "File {$fileNo} added.", ['id' => (string)$binds[':o_id'], 'fileNo' => $fileNo]);
} catch (Throwable $e) {
    if (isset($sql___func___con)) oci_rollback($sql___func___con);
    error_log("saveFileLabel: " . $e->getMessage());
    apiResponse(false, "Unable to save the file. Please try again.", null, 500);
}

<?php
/*
 * Insurance Docs: Save (old insurance_docs_sv.php?saveData). For the current year, each ticked
 * document not added yet is added with its common file (if chosen) and its individual-file
 * flag (lower case; not with a common file, as the old page disabled it then).
 * Request:  POST multipart { docs: JSON [{docId, flag}], FILE_<docId> }
 * Response: { fy, rows, list }
 */

require_once __DIR__ . "/insuranceCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}
eppItemAccess($empCode, EPP_INSD_PROC, EPP_INSD_SCREEN, null, true);

$fy = eppInsFy();
$docs = json_decode((string)($_POST['docs'] ?? '[]'), true);
if (!is_array($docs) || !$docs) {
    apiResponse(false, "Please tick the documents to add.", null, 400, ['docs' => "Please tick the documents to add."]);
}
$rows = [];
foreach (eppInsDocRows($fy) as $r) {
    $rows[$r['docId']] = $r;
}
$add = [];
$errors = [];
foreach ($docs as $d) {
    $id = trim((string)($d['docId'] ?? ''));
    if (!isset($rows[$id])) {
        apiResponse(false, "Unknown document. Please reload.", null, 400);
    }
    if ($rows[$id]['checked']) {
        continue; // already added this year (as before: kept as it is)
    }
    $files = eppUploadFiles("FILE_{$id}", EPP_UPLOAD_DOCS, 1);
    $flag = mb_strtolower(trim((string)($d['flag'] ?? '')));
    if ($files) {
        $flag = '';
    }
    if (mb_strlen($flag) > 200) {
        $errors["flag_{$id}"] = "The flag can be at most 200 characters.";
    }
    $add[$id] = ['file' => $files[0] ?? null, 'flag' => $flag];
}
if ($errors) {
    apiResponse(false, reset($errors), null, 400, $errors);
}
if (!$add) {
    apiResponse(false, "The ticked documents are already added for {$fy}.", null, 400, ['docs' => "The ticked documents are already added for {$fy}."]);
}

$stored = [];
try {
    $by = mb_substr(mb_strtoupper($empCode), 0, 10);
    foreach ($add as $docId => $a) {
        $path = null;
        if ($a['file']) {
            $base = preg_replace('/[^A-Za-z0-9._ -]/', '_', pathinfo($a['file']['name'], PATHINFO_FILENAME)) ?: 'document';
            $path = eppUploadStore($a['file'], "insurance/{$fy}", mb_substr($base, 0, 80) . '__');
            $stored[] = $path;
        }
        $b = [':p_doc' => (string)$docId, ':p_fy' => $fy, ':p_path' => $path, ':p_flag' => $a['flag'] !== '' ? $a['flag'] : null, ':p_by' => $by];
        eppItemExec(
            "INSERT INTO BCS_INSURANCE (DOC_CODE, FY, DOC_PATH, FLAG, CHG_ON, CHG_BY)
             SELECT :p_doc, :p_fy, :p_path, :p_flag, SYSDATE, :p_by FROM DUAL
              WHERE NOT EXISTS (SELECT 1 FROM BCS_INSURANCE WHERE FY = :p_fy AND DOC_CODE = :p_doc)",
            $b
        );
    }
    if (!oci_commit($sql___func___con)) {
        throw new RuntimeException(oci_error($sql___func___con)['message'] ?? 'Commit failed.');
    }
    apiResponse(true, "Saved successfully.", ['fy' => $fy, 'rows' => eppInsDocRows($fy), 'list' => eppInsDocList()]);
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    eppUploadDelete($stored);
    error_log("saveInsuranceDocs: " . $e->getMessage());
    apiResponse(false, "Unable to save the documents.", null, 500);
}

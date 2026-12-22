<?php
/*
 * Voucher > Expense Voucher (old exp_voucher_sv.php saveDocument, see expenseCommon.php): adds
 * documents to a voucher of the EPP year (also after its voucher was made, as before).
 * Request:  POST multipart { tranId (the voucher's ID) } + files "documents[]" (at most 10)
 * Response: the page (getExpense.php ?id=).
 */

require_once __DIR__ . "/expenseCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

$stored = [];
try {
    eppExAccess($empCode, true);
    $ctx = eppVchContext();
    $ex = eppExRow(trim((string)($_POST['tranId'] ?? '')), $ctx['site']);
    if (!$ex) {
        apiResponse(false, "This expense voucher isn't there any more. Please reload the page.", null, 404);
    }
    if ($ex['TRAN_DATE'] < $ctx['yearStart'] || $ex['TRAN_DATE'] > $ctx['yearEnd']) {
        apiResponse(false, "Expense voucher {$ex['ID']} is dated in another year. Please choose that year to add documents.", null, 409);
    }
    $files = eppUploadFiles('documents', EPP_UPLOAD_DOCS, 10);
    if (!$files) {
        apiResponse(false, "Please choose the documents to add.", null, 400, ['documents' => "Please choose the documents to add."]);
    }
    $by = eppAcBy($empCode);
    foreach ($files as $file) {
        $path = eppUploadStore($file, 'expense_voucher', "exp{$ex['ID']}_");
        $stored[] = $path;
        $b = [':p_id' => $ex['ID'], ':p_lbl' => mb_substr(pathinfo($file['name'], PATHINFO_FILENAME) ?: "exp{$ex['ID']}", 0, 100),
              ':p_path' => $path, ':p_by' => $by];
        eppTaskExec(
            "INSERT INTO BCS_EXP_TRAN_DOC (EXP_TRAN_ID, DOC_LBL, DOC_PATH, STATUS, CHG_ON, CHG_BY)
             VALUES (TO_NUMBER(:p_id), :p_lbl, :p_path, 'A', SYSDATE, :p_by)",
            $b
        );
    }
    eppTsCommit();
    $stored = [];

    apiResponse(true, count($files) === 1 ? "Document added." : count($files) . " documents added.", eppExPage($ctx, 'edit', $ex['ID']));
} catch (Throwable $e) {
    if ($stored) {
        eppUploadDelete($stored);
    }
    eppAcFail($e, "saveExpenseDocs", "Unable to add the documents.");
}

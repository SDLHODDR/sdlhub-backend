<?php
/*
 * PDC: adds a cheque, changes one, deletes a new one or cancels an active one, at the chosen site.
 * Request:  POST { id (empty for a new one), values: { ASON_DATE (YYYY-MM-DD), CUST_CODE, BANK_NAME, BRANCH_NAME,
 *                  ACCT_NO, IFSC_NO, REF_NO, SEC_FLAG: "" | Y (security) | W (written) } }
 *           POST { id, action: delete | cancel }
 * Response: { view } (the customer's cheques); field errors come back as errors: { FIELD: message }.
 * A new or changed cheque is New (N), to be sent for authorization.
 */

require_once __DIR__ . "/pdcCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppPdcAccess($empCode, true);
    [$site] = eppAcSite();
    $id = trim((string)($data['id'] ?? ''));
    $isNew = $id === '';
    $old = null;
    if (!$isNew) {
        $old = ctype_digit($id) ? (multiRec(
            "SELECT ID, CUST_CODE, STATUS FROM BCS_CUST_PDC WHERE ID = TO_NUMBER(:p_id) AND SITE_CODE = :p_site",
            [':p_id' => $id, ':p_site' => $site]
        )[0] ?? null) : null;
        if (!$old) {
            apiResponse(false, "This cheque no longer exists at {$site}. Please reload.", null, 404);
        }
    }
    $oldStatus = $old ? trim((string)$old['STATUS']) : '';
    if ($oldStatus === 'T') {
        apiResponse(false, "This cheque is awaiting authorization, so it can't be changed now.", null, 409);
    }

    $action = strtolower(trim((string)($data['action'] ?? '')));
    if ($action === 'delete' || $action === 'cancel') {
        if ($isNew) {
            apiResponse(false, "Please choose the cheque.", null, 400);
        }
        $from = $action === 'delete' ? 'N' : 'A';
        if ($oldStatus !== $from) {
            apiResponse(false, $action === 'delete' ? "Only a new cheque can be deleted." : "Only an active cheque can be cancelled.", null, 400);
        }
        $b = [':p_id' => $id, ':p_from' => $from];
        $done = eppItemExec(
            $action === 'delete'
                ? "DELETE FROM BCS_CUST_PDC WHERE ID = TO_NUMBER(:p_id) AND STATUS = :p_from"
                : "UPDATE BCS_CUST_PDC SET STATUS = 'D' WHERE ID = TO_NUMBER(:p_id) AND STATUS = :p_from",
            $b
        );
        if ($done !== 1) {
            eppTsRollback();
            apiResponse(false, "This cheque was just changed. Please reload.", null, 409);
        }
        eppTsCommit();
        apiResponse(true, $action === 'delete' ? "Cheque deleted successfully." : "Cheque cancelled successfully.", [
            'view' => eppPdcView(trim((string)$old['CUST_CODE']), $site),
        ]);
    }
    if ($oldStatus === 'C') {
        apiResponse(false, "This cheque is already used, so it can't be changed.", null, 400);
    }

    $in = is_array($data['values'] ?? null) ? $data['values'] : [];
    $sizes = eppAcSizes(['BCS_CUST_PDC'])['BCS_CUST_PDC'] ?? [];
    $errors = [];
    $v = [
        'ASON_DATE'   => eppTsDate($in['ASON_DATE'] ?? ''),
        'CUST_CODE'   => $old ? trim((string)$old['CUST_CODE']) : eppItemText($in['CUST_CODE'] ?? ''),
        'BANK_NAME'   => eppTsText($errors, 'BANK_NAME', $in['BANK_NAME'] ?? '', 'bank name', $sizes['BANK_NAME'] ?? 100),
        'BRANCH_NAME' => eppTsText($errors, 'BRANCH_NAME', $in['BRANCH_NAME'] ?? '', 'branch name', $sizes['BRANCH_NAME'] ?? 100),
        'ACCT_NO'     => eppTsText($errors, 'ACCT_NO', $in['ACCT_NO'] ?? '', 'account no', $sizes['ACCT_NO'] ?? 20),
        'IFSC_NO'     => eppTsText($errors, 'IFSC_NO', $in['IFSC_NO'] ?? '', 'IFSC no', $sizes['IFSC_NO'] ?? 20),
        'REF_NO'      => eppTsText($errors, 'REF_NO', $in['REF_NO'] ?? '', 'cheque no', $sizes['REF_NO'] ?? 10),
        'SEC_FLAG'    => eppItemText($in['SEC_FLAG'] ?? ''),
    ];
    if ($v['ASON_DATE'] === '' || $v['ASON_DATE'] === false) {
        $errors['ASON_DATE'] = "Please select the date.";
    }
    if (!$old && !eppTsIn($v['CUST_CODE'], eppPdcCustomers($site))) {
        $errors['CUST_CODE'] = "Please select the customer.";
    }
    if ($v['SEC_FLAG'] !== '' && !isset(EPP_PDC_TYPES[$v['SEC_FLAG']])) {
        $errors['SEC_FLAG'] = "Please choose security or written cheque.";
    }
    if (!isset($errors['BANK_NAME']) && !isset($errors['REF_NO']) && !isset($errors['CUST_CODE']) && multiRec(
        "SELECT 1 AS OK FROM BCS_CUST_PDC
          WHERE CUST_CODE = :p_cust AND UPPER(TRIM(BANK_NAME)) = :p_bank AND UPPER(TRIM(REF_NO)) = :p_ref
            AND ID <> NVL(TO_NUMBER(:p_id), -1) AND ROWNUM = 1",
        [':p_cust' => $v['CUST_CODE'], ':p_bank' => $v['BANK_NAME'], ':p_ref' => $v['REF_NO'], ':p_id' => $isNew ? null : $id]
    )) {
        $errors['REF_NO'] = "This cheque of this bank is already entered for the customer.";
    }
    eppTsErrors($errors);

    $binds = [
        ':p_dt' => $v['ASON_DATE'], ':p_ref' => $v['REF_NO'], ':p_bank' => $v['BANK_NAME'], ':p_branch' => $v['BRANCH_NAME'],
        ':p_acct' => $v['ACCT_NO'], ':p_ifsc' => $v['IFSC_NO'], ':p_flag' => $v['SEC_FLAG'] === '' ? null : $v['SEC_FLAG'],
        ':p_by' => eppAcBy($empCode, $sizes['CHG_BY'] ?? 10),
    ];
    if ($isNew) {
        $binds += [':p_cust' => $v['CUST_CODE'], ':p_site' => $site];
        eppItemExec(
            "INSERT INTO BCS_CUST_PDC (CUST_CODE, SITE_CODE, ASON_DATE, BANK_NAME, REF_NO, CHQ_SEQ, STATUS, CHG_ON, CHG_BY,
                                       IFSC_NO, ACCT_NO, SEC_FLAG, BRANCH_NAME)
             VALUES (:p_cust, :p_site, TO_DATE(:p_dt, 'YYYY-MM-DD'), :p_bank, :p_ref, 0, 'N', SYSDATE, :p_by, :p_ifsc, :p_acct, :p_flag, :p_branch)",
            $binds
        );
    } else {
        $binds[':p_id'] = $id;
        $done = eppItemExec(
            "UPDATE BCS_CUST_PDC SET ASON_DATE = TO_DATE(:p_dt, 'YYYY-MM-DD'), BANK_NAME = :p_bank, REF_NO = :p_ref, BRANCH_NAME = :p_branch,
                    ACCT_NO = :p_acct, IFSC_NO = :p_ifsc, SEC_FLAG = :p_flag, STATUS = 'N', CHG_ON = SYSDATE, CHG_BY = :p_by
              WHERE ID = TO_NUMBER(:p_id) AND STATUS IN ('N', 'A', 'D')",
            $binds
        );
        if ($done !== 1) {
            eppTsRollback();
            apiResponse(false, "This cheque was just changed. Please reload.", null, 409);
        }
    }
    eppTsCommit();
    apiResponse(true, $isNew ? "Cheque added successfully." : "Cheque updated successfully. Send it for authorization again.", [
        'view' => eppPdcView($v['CUST_CODE'], $site),
    ]);
} catch (Throwable $e) {
    eppAcFail($e, "savePdc", "Unable to save. Please try again.");
}

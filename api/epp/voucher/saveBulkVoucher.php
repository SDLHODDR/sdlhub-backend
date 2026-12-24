<?php
/*
 * Voucher > Bulk Voucher (old misc_voucher_bulk_sv.php saveData, see bulkCommon.php): adds or
 * changes a New bulk voucher's head. Groups taken out lose their employees' amounts.
 * Request:  POST { id ("" = new), date, type M-ADV|M-VOUC, remarks1, remarks2, acctCr, cctrCr, acctDr, cctrDr, groups: [..] }
 * Response: the page (getBulkVoucher.php ?id=) of the bulk voucher saved.
 */

require_once __DIR__ . "/bulkCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppBvAccess($empCode, true);
    $ctx = eppVchContext();
    $id = trim((string)($data['id'] ?? ''));
    $old = $id !== '' ? eppBvRow($id, $ctx['site']) : null;
    if ($id !== '' && !$old) {
        apiResponse(false, "This bulk voucher isn't there any more. Please reload the page.", null, 404);
    }

    $errors = [];
    $date = eppVchYearDate($errors, 'date', $data['date'] ?? '', 'date', $ctx);
    $type = strtoupper(trim((string)($data['type'] ?? '')));
    if (!isset(EPP_BV_TYPES[$type])) {
        $errors['type'] = "Please select the voucher type.";
    }
    $rem1 = eppTsText($errors, 'remarks1', $data['remarks1'] ?? '', 'header remarks', 100);
    $rem2 = eppTsText($errors, 'remarks2', $data['remarks2'] ?? '', 'details remarks', 100);
    $pair = function (string $side) use (&$errors, $data, $old): array {
        $e = [];
        $kept = $old ? [(string)$old["ACCT_{$side}"], (string)$old["CCTR_{$side}"]] : ['', ''];
        $s = ucfirst(strtolower($side));
        [$acct, $cctr] = eppObAcctCctr($e, ['acct' => $data["acct{$s}"] ?? '', 'cctr' => $data["cctr{$s}"] ?? ''], 'mapped', true, $kept);
        foreach ($e as $k => $msg) {
            $errors[$k . $s] = $msg;
        }
        return [$acct, $cctr];
    };
    [$acctCr, $cctrCr] = $pair('CR');
    [$acctDr, $cctrDr] = $pair('DR');
    $groups = [];
    foreach (is_array($data['groups'] ?? null) ? $data['groups'] : [] as $g) {
        $g = trim((string)$g);
        if ($g !== '') {
            $groups[$g] = $g;
        }
    }
    $groups = array_values($groups);
    $keepGroups = $old ? eppBvGroupList($old['PROC_GRP']) : [];
    $options = eppBvGroups($ctx, $keepGroups);
    if (!$groups) {
        $errors['groups'] = "Please select the groups.";
    } elseif (array_filter($groups, fn($g) => !eppTsPickable($g, $options, $keepGroups))) {
        $errors['groups'] = "Please select groups of {$ctx['site']}'s employees.";
    } elseif (strlen(implode(',', $groups)) > 500) {
        $errors['groups'] = "Too many groups for one bulk voucher.";
    }
    eppTsErrors($errors);

    $by = eppAcBy($empCode);
    $b = [
        ':p_date' => $date, ':p_type' => $type, ':p_adr' => $acctDr, ':p_cdr' => $cctrDr, ':p_acr' => $acctCr, ':p_ccr' => $cctrCr,
        ':p_r1' => $rem1, ':p_r2' => $rem2, ':p_grp' => implode(',', $groups), ':p_site' => $ctx['site'], ':p_by' => $by,
    ];
    $removed = 0;
    if ($old) {
        $old = eppBvLockNew($old['ID'], $ctx);
        $b[':p_id'] = $old['ID'];
        eppTaskExec(
            "UPDATE BCS_BULK_VOUCHER
                SET TRAN_DATE = TO_DATE(:p_date, 'YYYY-MM-DD'), VOUCH_TYPE = :p_type, ACCT_CODE_DR = :p_adr, CCTR_CODE_DR = :p_cdr,
                    ACCT_CODE_CR = :p_acr, CCTR_CODE_CR = :p_ccr, REMARKS1 = :p_r1, REMARKS2 = :p_r2, PROC_GRP = :p_grp,
                    SITE_CODE = :p_site, STATUS = 'N', CHG_ON = SYSDATE, CHG_BY = :p_by
              WHERE ID = :p_id",
            $b
        );
        // Employees no longer in the groups lose their amounts.
        $d = [':p_ref' => $old['ID']];
        $names = [];
        foreach ($groups as $i => $g) {
            $d[":p_g{$i}"] = $g;
            $names[] = ":p_g{$i}";
        }
        $removed = eppTaskExec(
            "DELETE FROM BCS_BULK_VOUCHER_DET D WHERE D.REF_ID = :p_ref AND D.VOUCH_NO IS NULL
                AND NOT EXISTS (SELECT 1 FROM BCS_EMPLOYEE E WHERE E.EMP_CODE = D.EMP_CODE AND TRIM(E.PROC_GROUP) IN (" . implode(', ', $names) . "))",
            $d
        );
        $id = $old['ID'];
    } else {
        $b[':o_id'] = '';
        eppTaskExec(
            "INSERT INTO BCS_BULK_VOUCHER (TRAN_DATE, VOUCH_TYPE, ACCT_CODE_DR, CCTR_CODE_DR, ACCT_CODE_CR, CCTR_CODE_CR, REMARKS1, REMARKS2,
                                           PROC_GRP, SITE_CODE, STATUS, CHG_ON, CHG_BY)
             VALUES (TO_DATE(:p_date, 'YYYY-MM-DD'), :p_type, :p_adr, :p_cdr, :p_acr, :p_ccr, :p_r1, :p_r2, :p_grp, :p_site, 'N', SYSDATE, :p_by)
             RETURNING ID INTO :o_id",
            $b,
            [':o_id']
        );
        $id = trim((string)$b[':o_id']);
        if ($id === '') {
            throw new RuntimeException("No ID for the new bulk voucher");
        }
    }
    eppTsCommit();

    $msg = $old ? "Bulk voucher {$id} saved." : "Bulk voucher {$id} created. Now enter the employees' amounts.";
    if ($removed) {
        $msg .= " {$removed} amount" . ($removed === 1 ? '' : 's') . " of employees outside the groups removed.";
    }
    apiResponse(true, $msg, eppBvPage($ctx, 'edit', $id));
} catch (Throwable $e) {
    eppAcFail($e, "saveBulkVoucher", "Unable to save the bulk voucher.");
}

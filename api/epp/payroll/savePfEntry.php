<?php
/*
 * Saves one popup (old pf_contribution_sv.php ?opening / ?openingAdjusted / ?updatePF).
 * Request: POST { emp, kind, ... }
 *   opening: PRD_CODE, PF_AMT, EPF_AMT, EFPF_AMT   the employee's opening for the month (added or changed)
 *   adjust:  id, PF_AMT_ADJ, EPF_AMT_ADJ, EFPF_AMT_ADJ (may be negative)
 *   month:   id ('' = add), PRD_CODE (add), INT_PERC, PF_AMT, EPF_AMT, EFPF_AMT, PF_WDR, EPF_WDR
 *            (the month's interest is worked out here, as the old popup did on screen)
 * Doesn't recalculate: Recalculate does. Response: the ledger (as getPf). Field errors in `errors`.
 */

require_once __DIR__ . "/pfCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppPfAccess($empCode);
    $employee = eppPfRequireEmployee($data['emp'] ?? '', $empCode);
    $emp = $employee['code'];
    $kind = (string)($data['kind'] ?? '');
    $by = mb_substr(mb_strtoupper($empCode), 0, 10);
    $errors = [];
    $num = fn($v) => $v === null ? '0' : $v;

    if ($kind === 'opening') {
        if (!eppPfHasOpening($employee)) {
            apiResponse(false, "Opening balances are only for employees who joined by 31-Mar-2009.", null, 400);
        }
        $prd = trim((string)($data['PRD_CODE'] ?? ''));
        if (!in_array($prd, array_column(eppPfPeriods(EPP_PF_START, date('Ym')), 'code'), true)) {
            $errors['PRD_CODE'] = "Please select the month.";
        }
        $v = [];
        foreach (['PF_AMT' => 'Employee share', 'EPF_AMT' => 'Employer share', 'EFPF_AMT' => 'Pension contribution'] as $c => $l) {
            $v[$c] = $num(eppPfAmount($errors, $c, $l, $data[$c] ?? null));
        }
        eppVndStopOnErrors($errors);
        $b = [':p_emp' => $emp, ':p_prd' => $prd, ':p_pf' => $v['PF_AMT'], ':p_epf' => $v['EPF_AMT'], ':p_efpf' => $v['EFPF_AMT']];
        $changed = eppTaskExec(
            "UPDATE BCS_PF_OPNBAL SET PF_AMT = TO_NUMBER(:p_pf), EPF_AMT = TO_NUMBER(:p_epf), EFPF_AMT = TO_NUMBER(:p_efpf)
              WHERE TRIM(EMP_CODE) = :p_emp AND TRIM(PRD_CODE) = :p_prd",
            $b
        );
        if ($changed === 0) {
            eppTaskExec(
                "INSERT INTO BCS_PF_OPNBAL (EMP_CODE, PRD_CODE, PF_AMT, EPF_AMT, EFPF_AMT)
                 VALUES (:p_emp, :p_prd, TO_NUMBER(:p_pf), TO_NUMBER(:p_epf), TO_NUMBER(:p_efpf))",
                $b
            );
        }
    } elseif ($kind === 'adjust') {
        $id = eppVndRowId($data['id'] ?? '');
        if ($id === '' || !multiRec("SELECT 1 AS OK FROM BCS_PF_OPNBAL WHERE ID = :p_id AND TRIM(EMP_CODE) = :p_emp", [':p_id' => $id, ':p_emp' => $emp])) {
            apiResponse(false, "This opening balance no longer exists. Please reload.", null, 404);
        }
        $v = [];
        foreach (['PF_AMT_ADJ' => 'Employee adjustment', 'EPF_AMT_ADJ' => 'Employer adjustment', 'EFPF_AMT_ADJ' => 'Pension adjustment'] as $c => $l) {
            $v[$c] = $num(eppPfAmount($errors, $c, $l, $data[$c] ?? null, true));
        }
        eppVndStopOnErrors($errors);
        $b = [':p_pf' => $v['PF_AMT_ADJ'], ':p_epf' => $v['EPF_AMT_ADJ'], ':p_efpf' => $v['EFPF_AMT_ADJ'], ':p_id' => $id];
        eppTaskExec(
            "UPDATE BCS_PF_OPNBAL SET PF_AMT_ADJ = TO_NUMBER(:p_pf), EPF_AMT_ADJ = TO_NUMBER(:p_epf), EFPF_AMT_ADJ = TO_NUMBER(:p_efpf)
              WHERE ID = :p_id",
            $b
        );
    } elseif ($kind === 'month') {
        $id = eppVndRowId($data['id'] ?? '');
        if ($id !== '') {
            $prd = (string)(multiRec(
                "SELECT TRIM(PRD_CODE) AS PRD FROM BCS_PF_CNTRY WHERE ID = :p_id AND TRIM(EMP_CODE) = :p_emp",
                [':p_id' => $id, ':p_emp' => $emp]
            )[0]['PRD'] ?? '');
            if ($prd === '') {
                apiResponse(false, "This month no longer exists. Please reload.", null, 404);
            }
        } else {
            $prd = trim((string)($data['PRD_CODE'] ?? ''));
            $ok = in_array($prd, array_column(eppPfPeriods(EPP_PF_START, date('Ym')), 'code'), true) && $prd > $employee['dojPrd'];
            if (!$ok) {
                $errors['PRD_CODE'] = "Please select the month.";
            } elseif (multiRec("SELECT 1 AS OK FROM BCS_PF_CNTRY WHERE TRIM(EMP_CODE) = :p_emp AND TRIM(PRD_CODE) = :p_prd", [':p_emp' => $emp, ':p_prd' => $prd])) {
                $errors['PRD_CODE'] = eppPfMonth($prd) . " is already there. Edit it instead.";
            }
        }
        $v = [];
        foreach ([
            'INT_PERC' => 'Interest %', 'PF_AMT' => 'Employee share', 'EPF_AMT' => 'Employer share',
            'EFPF_AMT' => 'Pension contribution', 'PF_WDR' => 'Employee withdrawal', 'EPF_WDR' => 'Employer withdrawal',
        ] as $c => $l) {
            $v[$c] = $num(eppPfAmount($errors, $c, $l, $data[$c] ?? null));
        }
        if (empty($errors['INT_PERC']) && (float)$v['INT_PERC'] > 100) {
            $errors['INT_PERC'] = "Interest % can't be more than 100.";
        }
        eppVndStopOnErrors($errors);

        $left = eppPfMonthsLeft($prd);
        $rate = (float)$v['INT_PERC'];
        $pfInt = round(((float)$v['PF_AMT'] - (float)$v['PF_WDR']) * $rate / 1200 * $left, 2);
        $epfInt = round(((float)$v['EPF_AMT'] - (float)$v['EPF_WDR']) * $rate / 1200 * $left, 2);
        $b = [
            ':p_rate' => $v['INT_PERC'], ':p_pf' => $v['PF_AMT'], ':p_pfi' => (string)$pfInt, ':p_epf' => $v['EPF_AMT'],
            ':p_epfi' => (string)$epfInt, ':p_efpf' => $v['EFPF_AMT'], ':p_by' => $by,
        ];
        if ($id !== '') {
            $b[':p_id'] = $id;
            eppTaskExec(
                "UPDATE BCS_PF_CNTRY SET INT_PERC = TO_NUMBER(:p_rate), PF_AMT = TO_NUMBER(:p_pf), PF_INT = TO_NUMBER(:p_pfi),
                        EPF_AMT = TO_NUMBER(:p_epf), EPF_INT = TO_NUMBER(:p_epfi), EFPF_AMT = TO_NUMBER(:p_efpf),
                        CHG_ON = SYSDATE, CHG_BY = :p_by
                  WHERE ID = :p_id",
                $b
            );
        } else {
            $b += [':p_emp' => $emp, ':p_prd' => $prd];
            eppTaskExec(
                "INSERT INTO BCS_PF_CNTRY (EMP_CODE, PRD_CODE, INT_PERC, PF_AMT, PF_INT, EPF_AMT, EPF_INT, EFPF_AMT, EFPF_INT, CHG_ON, CHG_BY)
                 VALUES (:p_emp, :p_prd, TO_NUMBER(:p_rate), TO_NUMBER(:p_pf), TO_NUMBER(:p_pfi), TO_NUMBER(:p_epf), TO_NUMBER(:p_epfi),
                         TO_NUMBER(:p_efpf), 0, SYSDATE, :p_by)",
                $b
            );
        }

        // The month's withdrawal: changed, added when there is one, removed when cleared.
        $wb = [':p_emp' => $emp, ':p_prd' => $prd, ':p_pf' => $v['PF_WDR'], ':p_epf' => $v['EPF_WDR']];
        $hasWdr = (float)$v['PF_WDR'] != 0 || (float)$v['EPF_WDR'] != 0;
        $changed = eppTaskExec(
            "UPDATE BCS_PF_WITHDRAW SET PF_AMT = TO_NUMBER(:p_pf), EPF_AMT = TO_NUMBER(:p_epf)
              WHERE TRIM(EMP_CODE) = :p_emp AND TRIM(PRD_CODE) = :p_prd",
            $wb
        );
        if ($changed === 0 && $hasWdr) {
            eppTaskExec(
                "INSERT INTO BCS_PF_WITHDRAW (EMP_CODE, PRD_CODE, PF_AMT, EPF_AMT, EFPF_AMT)
                 VALUES (:p_emp, :p_prd, TO_NUMBER(:p_pf), TO_NUMBER(:p_epf), 0)",
                $wb
            );
        }
    } else {
        apiResponse(false, "Invalid request.", null, 400);
    }
    oci_commit($sql___func___con);

    apiResponse(true, "Saved. Click Recalculate to update the interest and balances.", eppPfGet($employee));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("savePfEntry: " . $e->getMessage());
    apiResponse(false, "Unable to save. Please try again.", null, 500);
}

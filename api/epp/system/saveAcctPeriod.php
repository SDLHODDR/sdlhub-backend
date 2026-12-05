<?php
/*
 * Account Period: adds a period and its months.
 * Request:  POST { code, fromDate, toDate (YYYY-MM-DD), docPrefix, status (A | C) }
 * Response: { record, list }
 *
 * The code (letters, digits, - and _) must be new; the dates must run forwards, not overlap
 * another period and cover at most 24 months; the document prefix is required. As before the
 * description is the code, and every month from the from date's to the to date's is written
 * to BCS_PERIOD (code YYYYMM, first to last day). A month another period already has is refused.
 * Values are saved in capitals.
 */

require_once __DIR__ . "/acctPeriodCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppApAccess($empCode);
    $sizes = eppApSizes();
    $clean = fn($v) => mb_strtoupper(trim((string)($v ?? '')));

    $code = $clean($data['code'] ?? '');
    $from = trim((string)($data['fromDate'] ?? ''));
    $to = trim((string)($data['toDate'] ?? ''));
    $prefix = $clean($data['docPrefix'] ?? '');
    $status = $clean($data['status'] ?? '');
    $isDate = fn($d) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && checkdate((int)substr($d, 5, 2), (int)substr($d, 8, 2), (int)substr($d, 0, 4));

    $errors = [];
    if ($code === '') {
        $errors['code'] = "Please enter the code.";
    } elseif (!preg_match('/^[A-Z0-9_\-]+$/', $code)) {
        $errors['code'] = "Code can have only letters, digits, - and _.";
    } elseif (mb_strlen($code) > $sizes['CODE']) {
        $errors['code'] = "Code can be at most {$sizes['CODE']} characters.";
    } elseif (!empty(multiRec("SELECT 1 AS OK FROM BCS_ACCT_PERIOD WHERE UPPER(TRIM(CODE)) = :p_code", [':p_code' => $code]))) {
        $errors['code'] = "Period {$code} already exists.";
    }

    if ($from === '') {
        $errors['fromDate'] = "Please select the from date.";
    } elseif (!$isDate($from)) {
        $errors['fromDate'] = "Please select a valid from date.";
    }
    if ($to === '') {
        $errors['toDate'] = "Please select the to date.";
    } elseif (!$isDate($to)) {
        $errors['toDate'] = "Please select a valid to date.";
    }

    $months = [];
    if (empty($errors['fromDate']) && empty($errors['toDate'])) {
        if ($to <= $from) {
            $errors['toDate'] = "To date must be after the from date.";
        } else {
            $months = eppApMonths($from, $to);
            if (count($months) > 24) {
                $errors['toDate'] = "A period can cover at most 24 months.";
            } else {
                $overlap = multiRec(
                    "SELECT CODE FROM BCS_ACCT_PERIOD
                      WHERE FR_DATE <= TO_DATE(:p_to, 'YYYY-MM-DD') AND TO_DATE >= TO_DATE(:p_from, 'YYYY-MM-DD')
                        AND ROWNUM = 1",
                    [':p_from' => $from, ':p_to' => $to]
                );
                if (!empty($overlap)) {
                    $errors['fromDate'] = "These dates overlap period " . trim((string)$overlap[0]['CODE']) . ".";
                } else {
                    $binds = [];
                    foreach ($months as $i => $m) {
                        $binds[":p_m{$i}"] = $m['code'];
                    }
                    $taken = multiRec(
                        "SELECT TRIM(CODE) AS CODE, TRIM(ACCT_PRD) AS ACCT_PRD FROM BCS_PERIOD
                          WHERE TRIM(CODE) IN (" . implode(', ', array_keys($binds)) . ") AND ROWNUM = 1",
                        $binds
                    );
                    if (!empty($taken)) {
                        $errors['fromDate'] = "Month {$taken[0]['CODE']} already belongs to period {$taken[0]['ACCT_PRD']}.";
                    }
                }
            }
        }
    }

    if ($prefix === '') {
        $errors['docPrefix'] = "Please enter the document prefix.";
    } elseif (!preg_match('/^[A-Z0-9]+$/', $prefix)) {
        $errors['docPrefix'] = "Document prefix can have only letters and digits.";
    } elseif (mb_strlen($prefix) > $sizes['DOC_PREFIX']) {
        $errors['docPrefix'] = "Document prefix can be at most {$sizes['DOC_PREFIX']} character"
            . ($sizes['DOC_PREFIX'] > 1 ? "s." : ".");
    }

    if ($status === '') {
        $errors['status'] = "Please select the status.";
    } elseif (!isset(EPP_AP_STATUSES[$status])) {
        $errors['status'] = "Please select a valid status.";
    }

    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    /* ---------- save ---------- */
    $chgBy = mb_substr($empCode, 0, $sizes['CHG_BY']);
    eppApExec(
        "INSERT INTO BCS_ACCT_PERIOD (CODE, DESCR, FR_DATE, TO_DATE, DOC_PREFIX, STATUS, CHG_ON, CHG_BY)
         VALUES (:p_code, :p_code, TO_DATE(:p_from, 'YYYY-MM-DD'), TO_DATE(:p_to, 'YYYY-MM-DD'), :p_prefix, :p_status, SYSDATE, :p_chg_by)",
        [':p_code' => $code, ':p_from' => $from, ':p_to' => $to, ':p_prefix' => $prefix, ':p_status' => $status, ':p_chg_by' => $chgBy]
    );
    foreach ($months as $m) {
        eppApExec(
            "INSERT INTO BCS_PERIOD (ACCT_PRD, CODE, DESCR, FR_DATE, TO_DATE, CHG_ON, CHG_BY)
             VALUES (:p_code, :p_month, :p_month, TO_DATE(:p_from, 'YYYY-MM-DD'), TO_DATE(:p_to, 'YYYY-MM-DD'), SYSDATE, :p_chg_by)",
            [':p_code' => $code, ':p_month' => $m['code'], ':p_from' => $m['from'], ':p_to' => $m['to'], ':p_chg_by' => $chgBy]
        );
    }

    oci_commit($sql___func___con);

    apiResponse(true, "Period {$code} added with " . count($months) . " months.", [
        'record' => eppApGet($code),
        'list'   => eppApList(),
    ]);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveAcctPeriod: " . $e->getMessage());
    if (str_contains($e->getMessage(), 'ORA-00001')) {
        apiResponse(false, "This period or one of its months already exists.", null, 409);
    }
    apiResponse(false, "Unable to save. Please try again.", null, 500);
}

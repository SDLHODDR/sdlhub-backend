<?php
/*
 * One popup's data (old pf_contribution_details.php).
 * Request: GET ?emp=&kind=opening            the first opening balance (pre-2009 joiners)
 *          GET ?emp=&kind=adjust&id=         an opening row's figures and adjustments
 *          GET ?emp=&kind=month[&id=]        a month (new: id blank) with its withdrawal
 * Response: opening: { id, PRD_CODE, PF_AMT, EPF_AMT, EFPF_AMT, periods }
 *           adjust:  { id, month, PF_AMT, PF_INT, PF_AMT_ADJ, EPF_..., EFPF_... }
 *           month:   { id, PRD_CODE, monthLabel, INT_PERC, PF_AMT, EPF_AMT, EFPF_AMT, PF_WDR, EPF_WDR, periods, rates }
 */

require_once __DIR__ . "/pfCommon.php";

try {
    eppPfAccess($empCode);
    $employee = eppPfRequireEmployee($_GET['emp'] ?? '', $empCode);
    $emp = $employee['code'];
    $kind = (string)($_GET['kind'] ?? '');
    $id = trim((string)($_GET['id'] ?? ''));
    $n = fn($v) => eppPfF($v);
    $periodOpts = fn(array $codes) => array_map(fn($c) => ['value' => $c, 'label' => eppPfMonth($c)], $codes);

    if ($kind === 'opening') {
        if (!eppPfHasOpening($employee)) {
            apiResponse(false, "Opening balances are only for employees who joined by 31-Mar-2009.", null, 400);
        }
        $r = multiRec(
            "SELECT * FROM (SELECT TO_CHAR(ID) AS ID, TRIM(PRD_CODE) AS PRD, PF_AMT, EPF_AMT, EFPF_AMT FROM BCS_PF_OPNBAL
              WHERE TRIM(EMP_CODE) = :p_emp ORDER BY PRD_CODE) WHERE ROWNUM = 1",
            [':p_emp' => $emp]
        )[0] ?? null;
        $codes = array_column(eppPfPeriods(EPP_PF_START, date('Ym')), 'code');
        apiResponse(true, "OK", [
            'id' => $r['ID'] ?? '', 'PRD_CODE' => $r['PRD'] ?? EPP_PF_START,
            'PF_AMT' => $n($r['PF_AMT'] ?? 0), 'EPF_AMT' => $n($r['EPF_AMT'] ?? 0), 'EFPF_AMT' => $n($r['EFPF_AMT'] ?? 0),
            'periods' => $periodOpts($codes),
        ]);
    }

    if ($kind === 'adjust') {
        $r = ctype_digit($id) ? (multiRec(
            "SELECT TO_CHAR(ID) AS ID, TRIM(PRD_CODE) AS PRD, PF_AMT, PF_INT, PF_AMT_ADJ, EPF_AMT, EPF_INT, EPF_AMT_ADJ,
                    EFPF_AMT, EFPF_INT, EFPF_AMT_ADJ
               FROM BCS_PF_OPNBAL WHERE ID = :p_id AND TRIM(EMP_CODE) = :p_emp",
            [':p_id' => $id, ':p_emp' => $emp]
        )[0] ?? null) : null;
        if (!$r) {
            apiResponse(false, "This opening balance no longer exists. Please reload.", null, 404);
        }
        $out = ['id' => $r['ID'], 'month' => eppPfMonth($r['PRD'])];
        foreach (['PF_AMT', 'PF_INT', 'PF_AMT_ADJ', 'EPF_AMT', 'EPF_INT', 'EPF_AMT_ADJ', 'EFPF_AMT', 'EFPF_INT', 'EFPF_AMT_ADJ'] as $c) {
            $out[$c] = $n($r[$c] ?? 0);
        }
        apiResponse(true, "OK", $out);
    }

    if ($kind === 'month') {
        $r = null;
        if ($id !== '') {
            $r = ctype_digit($id) ? (multiRec(
                "SELECT TO_CHAR(ID) AS ID, TRIM(PRD_CODE) AS PRD, INT_PERC, PF_AMT, EPF_AMT, EFPF_AMT
                   FROM BCS_PF_CNTRY WHERE ID = :p_id AND TRIM(EMP_CODE) = :p_emp",
                [':p_id' => $id, ':p_emp' => $emp]
            )[0] ?? null) : null;
            if (!$r) {
                apiResponse(false, "This month no longer exists. Please reload.", null, 404);
            }
        }
        // Months that can be added: from April 2009, after joining, not yet in the ledger.
        $taken = array_column(multiRec("SELECT TRIM(PRD_CODE) AS PRD FROM BCS_PF_CNTRY WHERE TRIM(EMP_CODE) = :p_emp", [':p_emp' => $emp]) ?: [], 'PRD');
        $periods = $r ? [] : array_values(array_filter(
            eppPfPeriods(EPP_PF_START, date('Ym')),
            fn($p) => $p['code'] > $employee['dojPrd'] && !in_array($p['code'], $taken, true)
        ));
        $rates = eppPfRates($employee['company']);
        $w = eppPfWithdrawals($emp)[$r['PRD'] ?? ''] ?? ['pf' => 0.0, 'epf' => 0.0];
        apiResponse(true, "OK", [
            'id'         => $r['ID'] ?? '',
            'PRD_CODE'   => $r['PRD'] ?? '',
            'monthLabel' => $r ? eppPfMonth($r['PRD']) : '',
            'INT_PERC'   => $r ? $n($r['INT_PERC']) : '',
            'PF_AMT'     => $n($r['PF_AMT'] ?? 0),
            'EPF_AMT'    => $n($r['EPF_AMT'] ?? 0),
            'EFPF_AMT'   => $n($r['EFPF_AMT'] ?? 0),
            'PF_WDR'     => $w['pf'],
            'EPF_WDR'    => $w['epf'],
            'periods'    => $periodOpts(array_column($periods, 'code')),
            // The year's rate per month, to fill Interest % when a month is picked.
            'rates'      => (object)array_filter(array_combine(
                array_column($periods, 'code'),
                array_map(fn($p) => $rates[$p['year']] ?? null, $periods)
            ) ?: [], fn($v) => $v !== null),
        ]);
    }

    apiResponse(false, "Invalid request.", null, 400);
} catch (Throwable $e) {
    error_log("getPfEntry: " . $e->getMessage());
    apiResponse(false, "Unable to load the details. Please try again.", null, 500);
}

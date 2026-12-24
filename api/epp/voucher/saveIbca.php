<?php
/*
 * Voucher > IBCA Payable / Receivable (old ibca_payable_sv.php saveDataIbca, ibca_receivable_sv.php
 * saveDataRcv, see ibcaCommon.php): adds or changes an IBCA's head. The accounts come from the
 * IBCA setup of the two sites; the amount is the total of the lines (0 for a new one).
 * Request:  POST { kind, id ("" = new), date, siteTo, remarks }
 * Response: the page (getIbca.php ?id=) of the IBCA saved.
 */

require_once __DIR__ . "/ibcaCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    $kind = eppIbcaKind($data['kind'] ?? '');
    $k = eppIbcaCfg($kind);
    eppIbcaAccess($empCode, $kind, true);
    $ctx = eppVchContext();
    $id = eppItemText($data['id'] ?? '');
    $old = $id !== '' ? eppIbcaMustEdit(eppIbcaRow($kind, $id, $ctx['site']), $ctx) : null;

    $errors = [];
    $date = eppVchYearDate($errors, 'date', $data['date'] ?? '', 'date', $ctx);
    $siteTo = eppItemText($data['siteTo'] ?? '');
    $ctrl = null;
    if ($old && (int)$old['LINES'] > 0 && $siteTo !== $old['SITE_TO']) {
        $errors['siteTo'] = "Site To can't be changed once the IBCA has lines. Remove its lines first.";
    } elseif ($siteTo === '') {
        $errors['siteTo'] = "Please select the site to.";
    } elseif (!eppTsIn($siteTo, eppIbcaSites($ctx, $old['SITE_TO'] ?? ''))) {
        $errors['siteTo'] = "Please select another site of the company.";
    } elseif (!($ctrl = eppIbcaCtrl($ctx, $siteTo))) {
        $errors['siteTo'] = "There is no IBCA setup from {$ctx['site']} to {$siteTo}. Please define it in Transaction Setup > IBCA Payment.";
    }
    $remarks = eppTsText($errors, 'remarks', $data['remarks'] ?? '', 'remarks', 60, false);
    eppTsErrors($errors);

    $by = eppAcBy($empCode);
    $b = [
        ':p_date' => $date, ':p_st' => $siteTo, ':p_af' => $ctrl['acctFrom'], ':p_cf' => $ctrl['cctrFrom'], ':p_at' => $ctrl['acctTo'],
        ':p_ct' => $ctrl['cctrTo'], ':p_rem' => $remarks === '' ? null : $remarks, ':p_by' => $by,
    ];
    if ($old) {
        $b[':p_id'] = $old['TRAN_ID'];
        $done = eppTaskExec(
            "UPDATE {$k['table']}
                SET TRAN_DATE = TO_DATE(:p_date, 'YYYY-MM-DD'), EFF_DATE = TO_DATE(:p_date, 'YYYY-MM-DD'), SITE_CODE_TO = :p_st,
                    ACCT_CODE_IFR = :p_af, CCTR_CODE_IFR = :p_cf, ACCT_CODE_ITO = :p_at, CCTR_CODE_ITO = :p_ct, REMARKS = :p_rem,
                    CONFIRMED = 'N', CONF_DATE = NULL, CHG_ON = SYSDATE, CHG_BY = :p_by
              WHERE TRAN_ID = :p_id AND NVL(CONFIRMED, 'N') IN ('N', 'T')",
            $b
        );
        if ($done !== 1) {
            eppTsRollback();
            apiResponse(false, "IBCA {$old['TRAN_ID']} was just authorized or changed by someone else. Please reload the page.", null, 409);
        }
        $id = $old['TRAN_ID'];
        if ($old['STATUS'] === 'T') {
            eppTaskWithdraw($k['task'], $id, 'IBCA changed after it was sent', $empCode);
        }
    } else {
        $id = trim((string)(multiRec(
            "SELECT UTILITY_PROC.GET_TRANID(:p_site, :p_year, :p_code) AS TRAN_ID FROM DUAL",
            [':p_site' => $ctx['site'], ':p_year' => $ctx['year'], ':p_code' => $k['code']]
        )[0]['TRAN_ID'] ?? ''));
        if ($id === '') {
            throw new RuntimeException("No IBCA number from GET_TRANID for {$ctx['site']} {$ctx['year']} {$k['code']}");
        }
        $b += [
            ':p_id' => $id, ':p_sf' => $ctx['site'], ':p_fin' => $ctx['fin'], ':p_curr' => $ctx['curr'], ':p_rate' => $ctx['rate'],
            ':p_ser' => $k['ser'],
        ];
        $rate = "TO_NUMBER(:p_rate, '99999999999D999999', 'NLS_NUMERIC_CHARACTERS=''.,''')";
        // As the old pages: amount 0 until lines are added, LINK_TYPE A; ID from the trigger.
        eppTaskExec(
            "INSERT INTO {$k['table']} (TRAN_ID, TRAN_DATE, EFF_DATE, SITE_CODE_FROM, SITE_CODE_TO, FIN_ENTITY_FROM, FIN_ENTITY_TO,
                                        AMOUNT, CURR_CODE, EXCH_RATE, ACCT_CODE_IFR, CCTR_CODE_IFR, ACCT_CODE_ITO, CCTR_CODE_ITO,
                                        REMARKS, AMOUNT_BC, TRAN_SER, CONFIRMED, LINK_TYPE, CHG_ON, CHG_BY)
             VALUES (:p_id, TO_DATE(:p_date, 'YYYY-MM-DD'), TO_DATE(:p_date, 'YYYY-MM-DD'), :p_sf, :p_st, :p_fin, :p_fin,
                     0, :p_curr, {$rate}, :p_af, :p_cf, :p_at, :p_ct, :p_rem, 0, :p_ser, 'N', 'A', SYSDATE, :p_by)",
            $b
        );
    }
    eppTsCommit();

    apiResponse(true, $old ? "{$k['title']} {$id} saved." : "{$k['title']} {$id} created. Now add its details.", eppIbcaPage($kind, $ctx, 'edit', $id));
} catch (Throwable $e) {
    eppAcFail($e, "saveIbca", "Unable to save the IBCA.");
}

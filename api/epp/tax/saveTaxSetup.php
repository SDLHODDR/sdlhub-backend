<?php
/*
 * Tax set-up: saves one part.
 * Request:  POST { section, key, row }
 *   section  code | base | baseSeq | set | rate     key = the tax code ('' for a new code)
 *            env | envState | envSeq                key = the environment ('' for a new one)
 *   row      the form's fields (EPP_TAX_FIELDS[section])
 * Response: tax sections { taxCode, codes, seqCodes }; environment sections { env, envs }.
 * Field errors come back as errors: { FIELD: message }.
 *
 * New records are saved pending ('T'); a change of an Active record keeps it Active; other
 * records become pending (see taxSetupCommon.php). Base / set descriptions are the tax
 * code's (cut to their column size). Rates, base-sequence, state and sequence rows are added
 * (not changed), as before; those lists can delete rows (deleteTaxRow.php) except rates.
 */

require_once __DIR__ . "/taxSetupCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppTaxAccess($empCode, true);
    $section = (string)($data['section'] ?? '');
    if (!isset(EPP_TAX_FIELDS[$section])) {
        apiResponse(false, "Invalid request.", null, 400);
    }
    $key = mb_strtoupper(trim((string)($data['key'] ?? '')));
    $row = is_array($data['row'] ?? null) ? $data['row'] : [];
    $sizes = eppTaxSizes();
    $chgBy = mb_substr(mb_strtoupper($empCode), 0, 10);
    $isEnv = in_array($section, ['env', 'envState', 'envSeq'], true);
    $message = "Saved successfully.";

    /* ---------- the record the part belongs to ---------- */
    $code = null; // tax code row (tax sections)
    $env = null;  // environment (environment sections)
    if ($isEnv) {
        if ($key !== '') {
            $env = eppTaxEnvGet($key);
            if (!$env) {
                apiResponse(false, "This tax environment no longer exists. Please reload.", null, 404);
            }
        } elseif ($section !== 'env') {
            apiResponse(false, "Please save the tax environment first.", null, 400);
        }
    } else {
        if ($key !== '') {
            $code = eppTaxCodeGet($key);
            if (!$code) {
                apiResponse(false, "This tax code no longer exists. Please reload.", null, 404);
            }
        } elseif ($section !== 'code') {
            apiResponse(false, "Please save the tax code first.", null, 400);
        }
    }

    switch ($section) {
        case 'code': {
            $isNew = $code === null;
            [$v, $errors] = eppTaxCheck('code', $row, $code['values'] ?? null);
            if (!$isNew) {
                $v['TAX_CODE'] = $code['code'];
                unset($errors['TAX_CODE']);
            } elseif (empty($errors['TAX_CODE']) && eppTaxStatusOf('BCS_TAX_CODES', 'TAX_CODE', $v['TAX_CODE']) !== null) {
                $errors['TAX_CODE'] = "This tax code already exists.";
            }
            eppTaxFail($errors);

            $cols = array_diff(array_keys(EPP_TAX_FIELDS['code']), ['TAX_CODE']);
            $binds = [':p_key' => $v['TAX_CODE'], ':p_by' => $chgBy, ':p_st' => $isNew ? 'T' : eppTaxNextStatus($code['status'])];
            foreach ($cols as $c) {
                $binds[':p_' . strtolower($c)] = eppTaxBind($v[$c]);
            }
            // Numbers go through TO_NUMBER with "." as the decimal point, whatever the session's NLS.
            $ph = fn($c) => EPP_TAX_FIELDS['code'][$c][1] === 'num'
                ? "TO_NUMBER(:p_" . strtolower($c) . ", '999999999999D999', 'NLS_NUMERIC_CHARACTERS=''.,''')"
                : ':p_' . strtolower($c);
            if ($isNew) {
                $sql = "INSERT INTO BCS_TAX_CODES (TAX_CODE, " . implode(', ', $cols) . ", STATUS, CHG_ON, CHG_BY)
                        VALUES (:p_key, " . implode(', ', array_map($ph, $cols)) . ", :p_st, SYSDATE, :p_by)";
            } else {
                // SH_DESCR, NON_PAYABLE, PAY_DIRECT, FORM_REQD, TAX_METHOD aren't on the form: kept as they are.
                $sql = "UPDATE BCS_TAX_CODES SET " . implode(', ', array_map(fn($c) => "{$c} = " . $ph($c), $cols)) . ",
                               STATUS = :p_st, CHG_ON = SYSDATE, CHG_BY = :p_by
                         WHERE TAX_CODE = :p_key";
            }
            try {
                $n = eppTaxExec($sql, $binds);
            } catch (RuntimeException $e) {
                if ($isNew && $e->getCode() === 1) {
                    oci_rollback($sql___func___con);
                    eppTaxFail(['TAX_CODE' => "This tax code already exists."]);
                }
                throw $e;
            }
            if ($n !== 1) {
                throw new RuntimeException("Tax code {$v['TAX_CODE']} not saved.");
            }
            // Base / set carry the code's description.
            if (!$isNew) {
                foreach (['BCS_TAX_BASE' => 'TAX_BASE', 'BCS_TAX_SET' => 'TAX_SET'] as $t => $k) {
                    $db = [':p_d' => mb_substr($v['DESCR'], 0, (int)($sizes[$t]['DESCR'] ?? 30)), ':p_key' => $v['TAX_CODE']];
                    eppTaxExec("UPDATE {$t} SET DESCR = :p_d WHERE {$k} = :p_key", $db);
                }
            }
            $key = $v['TAX_CODE'];
            $message = $isNew ? "Tax code added. Add its tax base and tax set next." : "Tax code updated successfully.";
            break;
        }

        case 'base': {
            [$v, $errors] = eppTaxCheck('base', $row, $code['base']['values'] ?? null);
            eppTaxFail($errors);
            $isNew = $code['base'] === null;
            $binds = [
                ':p_key' => $key, ':p_d' => mb_substr($code['descr'], 0, (int)($sizes['BCS_TAX_BASE']['DESCR'] ?? 40)),
                ':p_on' => $v['APPLY_ON'], ':p_perc' => $v['APPLY_PERC'], ':p_op' => eppTaxBind($v['APPLY_OPERATOR']),
                ':p_st' => $isNew ? 'T' : eppTaxNextStatus($code['base']['status']), ':p_by' => $chgBy,
            ];
            $n = eppTaxExec($isNew
                ? "INSERT INTO BCS_TAX_BASE (TAX_BASE, DESCR, APPLY_ON, APPLY_PERC, APPLY_OPERATOR, STATUS, CHG_ON, CHG_BY)
                   VALUES (:p_key, :p_d, :p_on, TO_NUMBER(:p_perc, '999999999999D999', 'NLS_NUMERIC_CHARACTERS=''.,'''), :p_op, :p_st, SYSDATE, :p_by)"
                : "UPDATE BCS_TAX_BASE SET DESCR = :p_d, APPLY_ON = :p_on,
                          APPLY_PERC = TO_NUMBER(:p_perc, '999999999999D999', 'NLS_NUMERIC_CHARACTERS=''.,'''),
                          APPLY_OPERATOR = :p_op, STATUS = :p_st, CHG_ON = SYSDATE, CHG_BY = :p_by
                    WHERE TAX_BASE = :p_key", $binds);
            if ($n !== 1) {
                throw new RuntimeException("Tax base {$key} not saved.");
            }
            $message = $isNew ? "Tax base added." : "Tax base updated successfully.";
            break;
        }

        case 'baseSeq': {
            if ($code['base'] === null) {
                apiResponse(false, "Please save the tax base first.", null, 400);
            }
            [$v, $errors] = eppTaxCheck('baseSeq', $row);
            if (empty($errors['TAX_CODE']) && in_array($v['TAX_CODE'], array_column($code['baseSeq'], 'taxCode'), true)) {
                $errors['TAX_CODE'] = "This tax code is already in the sequence.";
            }
            eppTaxFail($errors);
            $binds = [':p_key' => $key, ':p_code' => $v['TAX_CODE'], ':p_seq' => $v['SEQ_NO']];
            eppTaxExec("INSERT INTO BCS_TAX_BASED_SEQ (TAX_BASE, TAX_CODE, SEQ_NO) VALUES (:p_key, :p_code, :p_seq)", $binds);
            $message = "Tax base sequence added.";
            break;
        }

        case 'set': {
            if ($code['base'] === null) {
                apiResponse(false, "Please save the tax base first (the tax set uses it).", null, 400);
            }
            [$v, $errors] = eppTaxCheck('set', $row, $code['set']['values'] ?? null);
            eppTaxFail($errors);
            $isNew = $code['set'] === null;
            $binds = [
                ':p_key' => $key, ':p_d' => mb_substr($code['descr'], 0, (int)($sizes['BCS_TAX_SET']['DESCR'] ?? 30)),
                ':p_slab' => $v['SLAB_BASE'], ':p_reco' => eppTaxBind($v['RECO_PERC']), ':p_acct' => eppTaxBind($v['ACCT_CODE_RECO']),
                ':p_cctr' => eppTaxBind($v['CCTR_CODE_RECO']), ':p_hold' => eppTaxBind($v['HOLD_TAX']),
                ':p_st' => $isNew ? 'T' : eppTaxNextStatus($code['set']['status']), ':p_by' => $chgBy,
            ];
            $reco = "TO_NUMBER(:p_reco, '999999999999D999', 'NLS_NUMERIC_CHARACTERS=''.,''')";
            $n = eppTaxExec($isNew
                ? "INSERT INTO BCS_TAX_SET (TAX_SET, TAX_CODE, TAX_BASE, DESCR, SLAB_BASE, RECO_PERC, ACCT_CODE_RECO, CCTR_CODE_RECO, HOLD_TAX, STATUS, CHG_ON, CHG_BY)
                   VALUES (:p_key, :p_key, :p_key, :p_d, :p_slab, {$reco}, :p_acct, :p_cctr, :p_hold, :p_st, SYSDATE, :p_by)"
                : "UPDATE BCS_TAX_SET SET DESCR = :p_d, SLAB_BASE = :p_slab, RECO_PERC = {$reco}, ACCT_CODE_RECO = :p_acct,
                          CCTR_CODE_RECO = :p_cctr, HOLD_TAX = :p_hold, STATUS = :p_st, CHG_ON = SYSDATE, CHG_BY = :p_by
                    WHERE TAX_SET = :p_key", $binds);
            if ($n !== 1) {
                throw new RuntimeException("Tax set {$key} not saved.");
            }
            $message = $isNew ? "Tax set added. Add its rates below." : "Tax set updated successfully.";
            break;
        }

        case 'rate': {
            if ($code['set'] === null) {
                apiResponse(false, "Please save the tax set first.", null, 400);
            }
            [$v, $errors] = eppTaxCheck('rate', $row);
            if (empty($errors['EFF_FROM']) && empty($errors['EFF_TO']) && $v['EFF_TO'] !== '' && $v['EFF_TO'] < $v['EFF_FROM']) {
                $errors['EFF_TO'] = "Effect to can't be before effect from.";
            }
            if (empty($errors['MIN_SLAB']) && empty($errors['MAX_SLAB']) && $v['MIN_SLAB'] !== '' && $v['MAX_SLAB'] !== ''
                && (float)$v['MAX_SLAB'] < (float)$v['MIN_SLAB']) {
                $errors['MAX_SLAB'] = "Maximum slab can't be less than the minimum slab.";
            }
            if (empty($errors['EFF_FROM']) && multiRec(
                "SELECT 1 AS OK FROM BCS_TAX_SET_RATE WHERE TAX_SET = :p_key AND EFF_FROM = TO_DATE(:p_from, 'YYYY-MM-DD')",
                [':p_key' => $key, ':p_from' => $v['EFF_FROM']]
            )) {
                $errors['EFF_FROM'] = "This tax set already has a rate from this date.";
            }
            eppTaxFail($errors);
            $num = fn($b) => "TO_NUMBER({$b}, '999999999999999D999', 'NLS_NUMERIC_CHARACTERS=''.,''')";
            $binds = [
                ':p_key' => $key, ':p_from' => $v['EFF_FROM'], ':p_to' => eppTaxBind($v['EFF_TO']), ':p_rate' => $v['RATE'],
                ':p_slab' => $v['RATE_SLAB'], ':p_type' => eppTaxBind($v['TAX_TYPE']), ':p_min' => eppTaxBind($v['MIN_SLAB']),
                ':p_max' => eppTaxBind($v['MAX_SLAB']), ':p_by' => $chgBy,
            ];
            try {
                eppTaxExec(
                    "INSERT INTO BCS_TAX_SET_RATE (TAX_SET, EFF_FROM, EFF_TO, RATE, RATE_SLAB, TAX_TYPE, MIN_SLAB, MAX_SLAB, STATUS, CHG_ON, CHG_BY)
                     VALUES (:p_key, TO_DATE(:p_from, 'YYYY-MM-DD'), TO_DATE(:p_to, 'YYYY-MM-DD'), " . $num(':p_rate') . ", :p_slab, :p_type,
                             " . $num(':p_min') . ", " . $num(':p_max') . ", 'T', SYSDATE, :p_by)",
                    $binds
                );
            } catch (RuntimeException $e) {
                if ($e->getCode() === 1) {
                    oci_rollback($sql___func___con);
                    eppTaxFail(['EFF_FROM' => "This tax set already has a rate from this date."]);
                }
                throw $e;
            }
            $message = "Rate added.";
            break;
        }

        case 'env': {
            $isNew = $env === null;
            [$v, $errors] = eppTaxCheck('env', $row);
            if (!$isNew) {
                $v['TAX_ENV'] = $env['code'];
                unset($errors['TAX_ENV']);
            } elseif (empty($errors['TAX_ENV']) && eppTaxStatusOf('BCS_TAX_ENVIRONMENTS', 'TAX_ENV', $v['TAX_ENV']) !== null) {
                $errors['TAX_ENV'] = "This tax environment code already exists.";
            }
            // A new or changed "valid up to" can't be in the past (orders after it can't use the environment).
            if (empty($errors['STATUS_DATE']) && $v['STATUS_DATE'] !== '' && $v['STATUS_DATE'] !== ($env['validTo'] ?? '')
                && $v['STATUS_DATE'] < date('Y-m-d')) {
                $errors['STATUS_DATE'] = "Valid up to can't be in the past.";
            }
            eppTaxFail($errors);
            $binds = [':p_key' => $v['TAX_ENV'], ':p_d' => $v['DESCR'], ':p_by' => $chgBy, ':p_sd' => eppTaxBind($v['STATUS_DATE']),
                      ':p_st' => $isNew ? 'T' : eppTaxNextStatus($env['status'])];
            if ($isNew) {
                $binds[':p_site'] = eppTaskSite() === '' ? null : mb_substr(eppTaskSite(), 0, (int)($sizes['BCS_TAX_ENVIRONMENTS']['SITE_CODE'] ?? 5));
                $sql = "INSERT INTO BCS_TAX_ENVIRONMENTS (TAX_ENV, DESCR, SITE_CODE, STATUS, STATUS_DATE, CHG_ON, CHG_BY)
                        VALUES (:p_key, :p_d, :p_site, :p_st, TO_DATE(:p_sd, 'YYYY-MM-DD'), SYSDATE, :p_by)";
            } else {
                $sql = "UPDATE BCS_TAX_ENVIRONMENTS
                           SET DESCR = :p_d, STATUS_DATE = TO_DATE(:p_sd, 'YYYY-MM-DD'), STATUS = :p_st, CHG_ON = SYSDATE, CHG_BY = :p_by
                         WHERE TAX_ENV = :p_key";
            }
            try {
                $n = eppTaxExec($sql, $binds);
            } catch (RuntimeException $e) {
                if ($isNew && $e->getCode() === 1) {
                    oci_rollback($sql___func___con);
                    eppTaxFail(['TAX_ENV' => "This tax environment code already exists."]);
                }
                throw $e;
            }
            if ($n !== 1) {
                throw new RuntimeException("Tax environment {$v['TAX_ENV']} not saved.");
            }
            $key = $v['TAX_ENV'];
            $message = $isNew ? "Tax environment added. Add its states and tax code sequence next." : "Tax environment updated successfully.";
            break;
        }

        case 'envState': {
            [$v, $errors] = eppTaxCheck('envState', $row);
            if (!$errors && multiRec(
                "SELECT 1 AS OK FROM BCS_TAX_ENV_STATE WHERE TAX_ENV = :p_key AND STATE_CODE_FR = :p_fr AND STATE_CODE_TO = :p_to
                    AND TAX_CLASS = :p_cls AND TAX_CHAP = :p_chap",
                [':p_key' => $key, ':p_fr' => $v['STATE_CODE_FR'], ':p_to' => $v['STATE_CODE_TO'], ':p_cls' => $v['TAX_CLASS'], ':p_chap' => $v['TAX_CHAP']]
            )) {
                $errors['TAX_CHAP'] = "This state / tax class / tax chapter combination is already in the list.";
            }
            eppTaxFail($errors);
            $binds = [':p_key' => $key, ':p_fr' => $v['STATE_CODE_FR'], ':p_to' => $v['STATE_CODE_TO'], ':p_cls' => $v['TAX_CLASS'], ':p_chap' => $v['TAX_CHAP']];
            eppTaxExec(
                "INSERT INTO BCS_TAX_ENV_STATE (TAX_ENV, STATE_CODE_FR, STATE_CODE_TO, TAX_CLASS, TAX_CHAP) VALUES (:p_key, :p_fr, :p_to, :p_cls, :p_chap)",
                $binds
            );
            $message = "Tax environment state added.";
            break;
        }

        case 'envSeq': {
            [$v, $errors] = eppTaxCheck('envSeq', $row);
            if (empty($errors['REF_SER']) && empty($errors['SEQ_NO']) && multiRec(
                "SELECT 1 AS OK FROM BCS_TAX_ENV_SEQ WHERE TAX_ENV = :p_key AND TRIM(REF_SER) = :p_ref AND SEQ_NO = TO_NUMBER(:p_seq)",
                [':p_key' => $key, ':p_ref' => $v['REF_SER'], ':p_seq' => $v['SEQ_NO']]
            )) {
                $errors['SEQ_NO'] = "This sequence number is already used for this reference series.";
            }
            eppTaxFail($errors);
            $binds = [':p_key' => $key, ':p_ref' => $v['REF_SER'], ':p_seq' => $v['SEQ_NO'], ':p_code' => $v['TAX_CODE']];
            eppTaxExec(
                "INSERT INTO BCS_TAX_ENV_SEQ (TAX_ENV, REF_SER, SEQ_NO, TAX_CODE) VALUES (:p_key, :p_ref, TO_NUMBER(:p_seq), :p_code)",
                $binds
            );
            $message = "Tax environment sequence added.";
            break;
        }
    }

    oci_commit($sql___func___con);

    apiResponse(true, $message, $isEnv
        ? ['env' => eppTaxEnvGet($key), 'envs' => $section === 'env' ? eppTaxEnvList() : null]
        : ['taxCode' => eppTaxCodeGet($key), 'codes' => $section === 'code' ? eppTaxCodeList() : null, 'seqCodes' => eppTaxSeqCodes()]);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveTaxSetup: " . $e->getMessage());
    apiResponse(false, "Unable to save. Please try again.", null, 500);
}

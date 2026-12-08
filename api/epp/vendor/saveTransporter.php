<?php
/*
 * Saves a transporter (old transporter_sv.php): the form and its sites. Sets it pending ('T')
 * and raises its "transporter" task, as before (a further change while pending refreshes the
 * same open task).
 *
 * Request: POST { code ('' = new), row: form fields + SITE_CODE: [site codes] }
 *   new: code 'TR' || BCS_TRANSPORTER_SEQ, type 'T', its own group / payee, login site currency
 *   Site: only the user's sites (BCS_USER_SITE) are offered and changed; the transporter's
 *         other sites are kept.
 * Response: { transporter (reloaded), transporters (picker list) }
 *
 * Not carried over from the old page: an update no longer resets the currency, blanks the
 * columns the form doesn't show (short name, fax, credit, freight term, tax ...) or drops the
 * transporter's sites the user can't see.
 */

require_once __DIR__ . "/transporterCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    $code = mb_strtoupper(trim((string)($data['code'] ?? '')));
    $row = is_array($data['row'] ?? null) ? $data['row'] : [];
    eppTranAccess($empCode, true);
    $current = $code !== '' ? eppTranGet($code) : null;
    if ($code !== '' && !$current) {
        apiResponse(false, "This transporter no longer exists. Please reload.", null, 404);
    }
    $currentBasic = $current['basic'] ?? [];
    $sizes = eppVndSizes(EPP_TRAN_TABLES)['BCS_TRANSPORTER'] ?? [];
    $options = eppTranOptions($empCode);
    $errors = [];

    $values = [];
    foreach (EPP_TRAN_BASIC as $col => [$label, $type, $required]) {
        $values[$col] = eppVndValue($errors, $col, $label, $row[$col] ?? null, $sizes[$col] ?? null, $type, $required);
    }
    eppVndPan($errors, 'PAN_NO', $values['PAN_NO'], ($currentBasic['PAN_NO'] ?? '') ?: null);
    $lists = [
        'STATE_CODE' => $options['states'], 'ACCT_CODE_AP' => $options['accounts'],
        'CCTR_CODE_AP' => eppVndCctrs((string)$values['ACCT_CODE_AP']), 'ACCT_CODE_ADV' => $options['accounts'],
        'CCTR_CODE_ADV' => eppVndCctrs((string)$values['ACCT_CODE_ADV']), 'CR_TERM' => $options['creditTerms'],
    ];
    foreach ($lists as $col => $list) {
        eppVndInList($errors, $col, EPP_TRAN_BASIC[$col][0], $values[$col], $list, ($currentBasic[$col] ?? '') ?: null);
    }

    // Sites: only the user's own sites can be ticked / unticked.
    $userSites = array_column($options['userSites'], 'value');
    $picked = [];
    foreach (is_array($row['SITE_CODE'] ?? null) ? $row['SITE_CODE'] : [] as $site) {
        $site = mb_strtoupper(trim((string)$site));
        if ($site === '') {
            continue;
        }
        if (!in_array($site, $userSites, true)) {
            $errors['SITE_CODE'] = "Site {$site} isn't one of your sites.";
            break;
        }
        $picked[$site] = true;
    }
    eppVndStopOnErrors($errors);

    $by = mb_substr($empCode, 0, 10);
    $binds = [];
    $sets = eppVndSetList($values, [], $binds);
    $binds[':p_chg_by'] = $by;
    if ($code === '') {
        $login = eppVndLoginSite('transporter');
        $seq = multiRec("SELECT 'TR' || BCS_TRANSPORTER_SEQ.NEXTVAL AS CODE FROM DUAL");
        $code = trim((string)($seq[0]['CODE'] ?? ''));
        if ($code === '') {
            throw new RuntimeException("BCS_TRANSPORTER_SEQ returned no code");
        }
        $binds[':p_code'] = $code;
        $binds[':p_curr_code'] = $login['currency'] !== '' ? $login['currency'] : null;
        eppTaskExec(
            "INSERT INTO BCS_TRANSPORTER (TRAN_CODE, TRANSPORTER_TYPE, GROUP_CODE, TRAN_CODE_PAY, SH_NAME, CURR_CODE, STATUS, CHG_ON, CHG_BY, "
                . implode(', ', array_keys($sets)) . ")
             VALUES (:p_code, 'T', :p_code, :p_code, :p_tran_name, :p_curr_code, 'T', SYSDATE, :p_chg_by, "
                . implode(', ', $sets) . ")",
            $binds
        );
    } else {
        $binds[':p_code'] = $code;
        eppTaskExec(
            "UPDATE BCS_TRANSPORTER SET " . eppVndAssign($sets) . ", SH_NAME = :p_tran_name, CHG_ON = SYSDATE, CHG_BY = :p_chg_by
              WHERE TRAN_CODE = :p_code",
            $binds
        );
    }

    // Sites: replace the user's sites of this transporter with the ticked ones.
    $had = array_flip($code !== '' && $current ? $current['basic']['SITE_CODE'] : []);
    foreach ($userSites as $site) {
        $want = isset($picked[$site]);
        if ($want && !isset($had[$site])) {
            $b = [':p_site' => $site, ':p_code' => $code];
            eppTaskExec("INSERT INTO BCS_SITE_TRANSPORTER (SITE_CODE, TRAN_CODE) VALUES (:p_site, :p_code)", $b);
        } elseif (!$want && isset($had[$site])) {
            $b = [':p_site' => $site, ':p_code' => $code];
            eppTaskExec("DELETE FROM BCS_SITE_TRANSPORTER WHERE SITE_CODE = :p_site AND TRAN_CODE = :p_code", $b);
        }
    }

    eppVndPending('BCS_TRANSPORTER', 'TRAN_CODE', EPP_TRAN_TASK, $code, $values['TRAN_NAME'], $empCode);
    oci_commit($sql___func___con);

    apiResponse(true, "Saved. The transporter is sent for authorization.", [
        'transporter'  => eppTranGet($code),
        'transporters' => eppTranList(),
    ]);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveTransporter: " . $e->getMessage());
    apiResponse(false, "Unable to save. Please try again.", null, 500);
}

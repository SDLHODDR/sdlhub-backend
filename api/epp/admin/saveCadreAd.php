<?php
/*
 * Adds or changes an AD code of a pay table + cadre (old cadre_allw_dedn_sv.php?saveData).
 * Request: POST { payTable, cadre, row: { id ('' = add), AD_CODE (add only), EFF_DATE, EXP_DATE, AMOUNT } }
 *   add: an AD code not yet on the pay table + cadre; saved unconfirmed with status N, as before
 *   change: the dates and amount; unconfirmed again and Active, as before. The AD code, pay
 *   table and cadre stay; TYPE, MIN/MAX_BASIC, MIN/MAX_AMT and PROP_YN aren't on the form and
 *   are kept (the old update blanked them)
 * Response: the pay table + cadre's data (as getCadreAds). Field errors come back in `errors` (400).
 */

require_once __DIR__ . "/cadreAdCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppCadAccess($empCode, true);
    [$payTable, $cadre] = eppCadPair(
        mb_strtoupper(trim((string)($data['payTable'] ?? ''))),
        mb_strtoupper(trim((string)($data['cadre'] ?? '')))
    );
    $row = is_array($data['row'] ?? null) ? $data['row'] : [];
    $id = trim((string)($row['id'] ?? ''));
    if ($id !== '' && !eppCadRow($payTable, $cadre, $id)) {
        apiResponse(false, "This row no longer exists. Please reload.", null, 404);
    }

    $sizes = eppVndSizes([EPP_CAD_TABLE])[EPP_CAD_TABLE] ?? [];
    $errors = [];
    $adCode = null;
    if ($id === '') {
        $adCode = eppVndValue($errors, 'AD_CODE', 'Ad Code', $row['AD_CODE'] ?? null, $sizes['AD_CODE'] ?? null, 'select', true);
        eppVndInList($errors, 'AD_CODE', 'Ad Code', $adCode, eppCadAvailable($payTable, $cadre));
    }
    $values = [
        'EFF_DATE' => eppVndValue($errors, 'EFF_DATE', 'Effective From', $row['EFF_DATE'] ?? null, null, 'date', true),
        'EXP_DATE' => eppVndValue($errors, 'EXP_DATE', 'Effective To', $row['EXP_DATE'] ?? null, null, 'date'),
        'AMOUNT'   => eppVndValue($errors, 'AMOUNT', 'Amount', $row['AMOUNT'] ?? null, $sizes['AMOUNT'] ?? null, 'number'),
    ];
    if ($values['EXP_DATE'] !== null && $values['EFF_DATE'] !== null && empty($errors['EXP_DATE']) && $values['EXP_DATE'] < $values['EFF_DATE']) {
        $errors['EXP_DATE'] = "Effective to can't be before effective from.";
    }
    eppVndStopOnErrors($errors);

    $binds = [];
    $sets = eppVndSetList($values, ['EFF_DATE' => 'date', 'EXP_DATE' => 'date', 'AMOUNT' => 'number'], $binds);
    $binds[':p_chg_by'] = mb_substr($empCode, 0, 10);
    if ($id !== '') {
        $binds[':p_row_id'] = $id;
        eppTaskExec(
            "UPDATE " . EPP_CAD_TABLE . " SET " . eppVndAssign($sets) . ", CHG_ON = SYSDATE, CHG_BY = :p_chg_by,
                    CONFIRMED = 'N', CONF_DATE = NULL, CONF_BY = NULL, STATUS = 'A'
              WHERE ID = :p_row_id",
            $binds
        );
    } else {
        $binds += [':p_ptab' => $payTable, ':p_cadre' => $cadre, ':p_ad_code' => $adCode];
        eppTaskExec(
            "INSERT INTO " . EPP_CAD_TABLE . " (PAY_TABLE, CADRE_CODE, AD_CODE, CHG_ON, CHG_BY, CONFIRMED, STATUS, " . implode(', ', array_keys($sets)) . ")
             VALUES (:p_ptab, :p_cadre, :p_ad_code, SYSDATE, :p_chg_by, 'N', 'N', " . implode(', ', $sets) . ")",
            $binds
        );
    }
    oci_commit($sql___func___con);

    apiResponse(true, $id !== '' ? "Updated." : "Added.", eppCadGet($payTable, $cadre));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveCadreAd: " . $e->getMessage());
    apiResponse(false, "Unable to save. Please try again.", null, 500);
}

<?php
/*
 * Adds or changes a slab of an AD code (old ad_slabs_sv.php).
 * Request: POST { code (AD code), row: { id ('' = add), EFF_DATE, EXP_DATE, AMOUNT, MIN_BASE_AMT, MAX_BASE_AMT } }
 *   add: the next slab number of the AD code; AD_TYPE from the AD code; Active
 *   change: only a current slab (no expiry date, or not yet expired), as the old page
 *   a slab may not overlap another of the AD code in both period and base-amount range (the
 *   old page checked the period only, and missed open-ended slabs); MIN_AMT, MAX_AMT,
 *   EXTRA_1/2 aren't on the form and are kept (the old update blanked them)
 * Response: the AD code's slabs (as getAdSlabs). Field errors come back in `errors` (400).
 */

require_once __DIR__ . "/adSlabCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppAdsAccess($empCode, true);
    $code = mb_strtoupper(trim((string)($data['code'] ?? '')));
    $row = is_array($data['row'] ?? null) ? $data['row'] : [];
    $ad = $code === '' ? null : eppAdsCode($code);
    if (!$ad) {
        apiResponse(false, "Please select the AD code.", null, 400);
    }
    $id = trim((string)($row['id'] ?? ''));
    if ($id !== '') {
        $slab = ctype_digit($id) ? eppAdsSlab($ad['AD_CODE'], $id) : null;
        if (!$slab) {
            apiResponse(false, "This slab no longer exists. Please reload.", null, 404);
        }
        if ((int)$slab['CUR'] !== 1) {
            apiResponse(false, "An expired slab can't be changed.", null, 400);
        }
    }

    $sizes = eppVndSizes([EPP_ADS_TABLE])[EPP_ADS_TABLE] ?? [];
    $errors = [];
    $values = [];
    foreach (EPP_ADS_FIELDS as $col => [$label, $type, $required]) {
        $values[$col] = eppVndValue($errors, $col, $label, $row[$col] ?? null, $sizes[$col] ?? null, $type, $required);
    }
    if ($values['EXP_DATE'] !== null && $values['EFF_DATE'] !== null && empty($errors['EXP_DATE']) && $values['EXP_DATE'] < $values['EFF_DATE']) {
        $errors['EXP_DATE'] = "Expiry date can't be before the effective date.";
    }
    if ($values['MIN_BASE_AMT'] !== null && $values['MAX_BASE_AMT'] !== null && empty($errors['MIN_BASE_AMT'])
        && empty($errors['MAX_BASE_AMT']) && (float)$values['MAX_BASE_AMT'] < (float)$values['MIN_BASE_AMT']) {
        $errors['MAX_BASE_AMT'] = "Maximum base amount can't be less than the minimum.";
    }
    eppVndStopOnErrors($errors);

    // Another slab covering part of the same period and base-amount range (touching ends allowed).
    $clash = multiRec(
        "SELECT TRIM(SLAB_NO) AS SLAB_NO FROM " . EPP_ADS_TABLE . "
          WHERE TRIM(AD_CODE) = :p_code AND (:p_id IS NULL OR ID <> TO_NUMBER(:p_id))
            AND EFF_DATE <= NVL(TO_DATE(:p_exp, 'YYYY-MM-DD'), DATE '9999-12-31')
            AND NVL(EXP_DATE, DATE '9999-12-31') >= TO_DATE(:p_eff, 'YYYY-MM-DD')
            AND MIN_BASE_AMT < TO_NUMBER(:p_max) AND MAX_BASE_AMT > TO_NUMBER(:p_min)
            AND ROWNUM = 1",
        [
            ':p_code' => $ad['AD_CODE'], ':p_id' => $id !== '' ? $id : null,
            ':p_eff' => $values['EFF_DATE'], ':p_exp' => $values['EXP_DATE'],
            ':p_min' => $values['MIN_BASE_AMT'], ':p_max' => $values['MAX_BASE_AMT'],
        ]
    )[0] ?? null;
    if ($clash) {
        $errors['MIN_BASE_AMT'] = "Slab {$clash['SLAB_NO']} already covers this base amount range in this period.";
        eppVndStopOnErrors($errors);
    }

    $binds = [];
    $sets = eppVndSetList($values, ['EFF_DATE' => 'date', 'EXP_DATE' => 'date', 'AMOUNT' => 'number', 'MIN_BASE_AMT' => 'number', 'MAX_BASE_AMT' => 'number'], $binds);
    $binds += [':p_ad_type' => $ad['AD_TYPE'] !== '' ? $ad['AD_TYPE'] : null, ':p_chg_by' => mb_substr($empCode, 0, 10)];
    if ($id !== '') {
        $binds[':p_slab_id'] = $id;
        eppTaskExec(
            "UPDATE " . EPP_ADS_TABLE . " SET " . eppVndAssign($sets) . ", AD_TYPE = :p_ad_type, STATUS = 'A',
                    CHG_ON = SYSDATE, CHG_BY = :p_chg_by
              WHERE ID = :p_slab_id",
            $binds
        );
    } else {
        $next = multiRec(
            "SELECT NVL(MAX(CASE WHEN REGEXP_LIKE(TRIM(SLAB_NO), '^[0-9]+$') THEN TO_NUMBER(TRIM(SLAB_NO)) END), 0) + 1 AS N
               FROM " . EPP_ADS_TABLE . " WHERE TRIM(AD_CODE) = :p_code",
            [':p_code' => $ad['AD_CODE']]
        )[0]['N'] ?? 1;
        $binds += [':p_ad_code' => $ad['AD_CODE'], ':p_slab_no' => (string)$next];
        eppTaskExec(
            "INSERT INTO " . EPP_ADS_TABLE . " (AD_CODE, SLAB_NO, AD_TYPE, STATUS, CHG_ON, CHG_BY, " . implode(', ', array_keys($sets)) . ")
             VALUES (:p_ad_code, :p_slab_no, :p_ad_type, 'A', SYSDATE, :p_chg_by, " . implode(', ', $sets) . ")",
            $binds
        );
    }
    oci_commit($sql___func___con);

    apiResponse(true, $id !== '' ? "Slab updated." : "Slab added.", eppAdsGet($ad['AD_CODE']));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveAdSlab: " . $e->getMessage());
    apiResponse(false, "Unable to save. Please try again.", null, 500);
}

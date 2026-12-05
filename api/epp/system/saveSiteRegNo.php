<?php
/*
 * Site Reg No.: adds a registration, or changes one.
 * Request:  POST { id?, siteCode, refCode, regNo, usage, regDate, validUpto, renewDate, renewApplied
 *                  (dates YYYY-MM-DD or ''), display (Y | N) }        (no id = new)
 * Response: the page data (as getSiteRegNos.php) plus { saved: id }
 *
 * New: site and reference code are required; the company is the site's; the site can't
 * have the code yet (company + site + code is the key). New rows are saved Active. Change:
 * site, code and company stay as they are; the status is kept. Registration no. and display
 * are required; valid upto can't be before the registration date. Text is saved in capitals.
 */

require_once __DIR__ . "/siteRegNoCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppSrnAccess($empCode);
    $sizes = eppSrnSizes();
    $tidy = fn($v) => mb_strtoupper(trim(preg_replace('/\s+/u', ' ', (string)($v ?? ''))));
    $isDate = fn($d) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)
        && checkdate((int)substr($d, 5, 2), (int)substr($d, 8, 2), (int)substr($d, 0, 4));

    $id = trim((string)($data['id'] ?? ''));
    $isNew = $id === '';
    if (!$isNew && !ctype_digit($id)) {
        apiResponse(false, "This registration no longer exists. Please reload.", null, 404);
    }

    $errors = [];
    $current = null;
    if ($isNew) {
        $siteCode = $tidy($data['siteCode'] ?? '');
        $refCode = $tidy($data['refCode'] ?? '');
        $finEntity = '';
        if ($siteCode === '') {
            $errors['siteCode'] = "Please select the site.";
        } else {
            $site = multiRec("SELECT FIN_ENTITY FROM BCS_SITE WHERE SITE_CODE = :p_site AND STATUS = 'A'", [':p_site' => $siteCode]);
            if (empty($site)) {
                $errors['siteCode'] = "Please select a valid site.";
            } else {
                $finEntity = trim((string)$site[0]['FIN_ENTITY']);
            }
        }
        if ($refCode === '') {
            $errors['refCode'] = "Please select the reference code.";
        } elseif (!in_array($refCode, array_column(eppSrnRefCodes(), 'value'), true)) {
            $errors['refCode'] = "Please select a valid reference code.";
        } elseif (mb_strlen($refCode) > $sizes['REF_CODE']) {
            $errors['refCode'] = "This reference code is longer than {$sizes['REF_CODE']} characters and can't be used.";
        } elseif ($finEntity !== '' && !empty(multiRec(
            "SELECT 1 AS OK FROM BCS_SITE_REGNO
              WHERE FIN_ENTITY = :p_fin AND SITE_CODE = :p_site AND TRIM(REF_CODE) = :p_ref AND ROWNUM = 1",
            [':p_fin' => $finEntity, ':p_site' => $siteCode, ':p_ref' => $refCode]
        ))) {
            $errors['refCode'] = "Site {$siteCode} already has {$refCode}. Edit that one instead.";
        }
    } else {
        $found = multiRec("SELECT ID FROM BCS_SITE_REGNO WHERE ID = TO_NUMBER(:p_id)", [':p_id' => $id]);
        if (empty($found)) {
            apiResponse(false, "This registration no longer exists. Please reload.", null, 404);
        }
    }

    $regNo = $tidy($data['regNo'] ?? '');
    if ($regNo === '') {
        $errors['regNo'] = "Please enter the registration no.";
    } elseif (mb_strlen($regNo) > $sizes['REG_NO']) {
        $errors['regNo'] = "Registration no. can be at most {$sizes['REG_NO']} characters.";
    }

    $usage = $tidy($data['usage'] ?? '');
    if (mb_strlen($usage) > $sizes['USAGE_DESC']) {
        $errors['usage'] = "Usage description can be at most {$sizes['USAGE_DESC']} characters.";
    }

    $dates = [];
    foreach (['regDate' => 'registration date', 'validUpto' => 'valid upto date', 'renewDate' => 'renewal date',
              'renewApplied' => 'renewal applied date'] as $name => $what) {
        $value = trim((string)($data[$name] ?? ''));
        if ($value !== '' && !$isDate($value)) {
            $errors[$name] = "Please select a valid {$what}.";
        }
        $dates[$name] = $value === '' ? null : $value;
    }
    if (empty($errors['validUpto']) && empty($errors['regDate']) && $dates['regDate'] && $dates['validUpto']
        && $dates['validUpto'] < $dates['regDate']) {
        $errors['validUpto'] = "Valid upto can't be before the registration date.";
    }

    $display = $tidy($data['display'] ?? '');
    if (!in_array($display, ['Y', 'N'], true)) {
        $errors['display'] = "Please select whether to display it.";
    }

    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    /* ---------- save ---------- */
    $binds = [
        ':p_reg_no' => $regNo, ':p_usage' => $usage === '' ? null : $usage,
        ':p_reg_date' => $dates['regDate'], ':p_valid' => $dates['validUpto'],
        ':p_renew' => $dates['renewDate'], ':p_renew_appl' => $dates['renewApplied'],
        ':p_enabled' => $display, ':p_chg_by' => mb_substr($empCode, 0, $sizes['CHG_BY']),
    ];
    $dateExpr = fn($bind) => "TO_DATE({$bind}, 'YYYY-MM-DD')";

    if ($isNew) {
        $binds += [':p_fin' => $finEntity, ':p_site' => $siteCode, ':p_ref' => $refCode, ':p_new_id' => ''];
        eppSrnExec(
            "INSERT INTO BCS_SITE_REGNO
                 (FIN_ENTITY, SITE_CODE, REF_CODE, REG_NO, USAGE_DESC, REG_DATE, VALID_UPTO, RENEW_DATE, RENEW_APPL,
                  ENABLED, STATUS, CHG_ON, CHG_BY)
             VALUES (:p_fin, :p_site, :p_ref, :p_reg_no, :p_usage, {$dateExpr(':p_reg_date')}, {$dateExpr(':p_valid')},
                     {$dateExpr(':p_renew')}, {$dateExpr(':p_renew_appl')}, :p_enabled, 'A', SYSDATE, :p_chg_by)
             RETURNING TO_CHAR(ID) INTO :p_new_id",
            $binds,
            [':p_new_id']
        );
        $id = (string)$binds[':p_new_id'];
    } else {
        $binds[':p_id'] = $id;
        $changed = eppSrnExec(
            "UPDATE BCS_SITE_REGNO
                SET REG_NO = :p_reg_no, USAGE_DESC = :p_usage, REG_DATE = {$dateExpr(':p_reg_date')},
                    VALID_UPTO = {$dateExpr(':p_valid')}, RENEW_DATE = {$dateExpr(':p_renew')},
                    RENEW_APPL = {$dateExpr(':p_renew_appl')}, ENABLED = :p_enabled,
                    CHG_ON = SYSDATE, CHG_BY = :p_chg_by
              WHERE ID = TO_NUMBER(:p_id)",
            $binds
        );
        if ($changed !== 1) {
            oci_rollback($sql___func___con);
            apiResponse(false, "This registration no longer exists. Please reload.", null, 404);
        }
    }

    oci_commit($sql___func___con);

    apiResponse(true, $isNew ? "Registration added successfully." : "Registration updated successfully.",
        eppSrnPageData() + ['saved' => $id]);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveSiteRegNo: " . $e->getMessage());
    if (str_contains($e->getMessage(), 'ORA-00001')) {
        apiResponse(false, "This site already has this reference code.", null, 409, ['refCode' => "This site already has this reference code."]);
    }
    if (str_contains($e->getMessage(), 'ORA-02291')) {
        apiResponse(false, "The site's company no longer exists. Please reload.", null, 409);
    }
    apiResponse(false, "Unable to save. Please try again.", null, 500);
}

<?php
/*
 * PO Amendment: saves the header of a new amendment, or of a New one.
 * Request:  POST { amdNo?, amdDate (YYYY-MM-DD), poNo, remarks }
 * Response: as getPoAmendment.php's { amendment, lines, orderLines }
 *
 * A new amendment's number: utility_proc.get_tranId(site, year, 'PA'). The order must be authorized and open,
 * with no other amendment in progress; it can't change once the amendment has lines.
 */

require_once __DIR__ . "/poAmdCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppPamAccess($empCode, true);
    $site = eppPoSite();
    [$year, $fr, $to] = eppPoYear();
    $amdNo = mb_strtoupper(trim((string)($data['amdNo'] ?? '')));
    $date = eppPoDate($data['amdDate'] ?? '');
    $poNo = mb_strtoupper(eppPoText($data['poNo'] ?? ''));
    $remarks = mb_strtoupper(eppPoText($data['remarks'] ?? ''));

    $old = $amdNo !== '' ? eppPamEditable($amdNo, $site) : null;
    $hasLines = $old && !empty(multiRec("SELECT 1 AS OK FROM BCS_PO_AMND_DETAILS WHERE AMD_NO = :p_amd AND ROWNUM = 1", [':p_amd' => $amdNo]));
    if ($hasLines) {
        $poNo = trim((string)$old['PURC_ORDER']);
    }

    $errors = [];
    $po = null;
    if ($poNo === '') {
        $errors['poNo'] = "Please select the purchase order.";
    } else {
        $po = eppPoRow($poNo);
        if (!$po || trim((string)$po['SITE_CODE_ORD']) !== $site || $po['STATUS'] !== 'O') {
            $errors['poNo'] = "Please select an authorized, open purchase order of this company.";
        } elseif (($other = eppPamOpenOther($poNo, $amdNo)) !== '') {
            $errors['poNo'] = "Purchase order {$poNo} already has amendment {$other} in progress.";
        }
    }
    if ($date === '') {
        $errors['amdDate'] = "Please enter the amendment date.";
    } elseif ($fr !== '' && ($date < $fr || $date > $to)) {
        $errors['amdDate'] = "The date must be in the chosen year (" . date('d-M-Y', strtotime($fr)) . " to " . date('d-M-Y', strtotime($to)) . ").";
    } elseif ($po && $date < (string)$po['ORD_ISO']) {
        $errors['amdDate'] = "The date can't be before the order date (" . date('d-M-Y', strtotime((string)$po['ORD_ISO'])) . ").";
    }
    $max = eppPoSize('BCS_PO_AMND', 'REMARKS', 500);
    if ($remarks === '') {
        $errors['remarks'] = "Please enter the remarks.";
    } elseif (mb_strlen($remarks) > $max) {
        $errors['remarks'] = "Remarks can be at most {$max} characters.";
    }
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    $by = mb_substr(mb_strtoupper($empCode), 0, 10);
    $b = [':p_date' => $date, ':p_po' => $poNo, ':p_ord' => (string)$po['ORD_ISO'], ':p_rem' => $remarks, ':p_by' => $by];
    if ($old) {
        eppPamLock($amdNo);
        $b[':p_amd'] = $amdNo;
        eppTaskExec(
            "UPDATE BCS_PO_AMND
                SET AMD_DATE = TO_DATE(:p_date, 'YYYY-MM-DD'), PURC_ORDER = :p_po, ORD_DATE = TO_DATE(:p_ord, 'YYYY-MM-DD'),
                    REMARKS = :p_rem, CHG_DATE = SYSDATE, CHG_USER = :p_by
              WHERE AMD_NO = :p_amd AND NVL(TRIM(STATUS), 'N') = 'N'",
            $b
        );
        $msg = "Amendment {$amdNo} updated.";
    } else {
        if ($year === '') {
            apiResponse(false, "Please choose the EPP year first.", null, 400);
        }
        $no = multiRec("SELECT utility_proc.get_tranId(:p_site, :p_yr, 'PA') AS A FROM DUAL", [':p_site' => $site, ':p_yr' => $year]);
        $amdNo = trim((string)($no[0]['A'] ?? ''));
        if ($amdNo === '') {
            error_log("savePoAmendment: utility_proc.get_tranId('{$site}', '{$year}', 'PA') returned no number");
            apiResponse(false, "Unable to generate the amendment number for {$site} (transaction series PA). "
                . "Please check its number series set-up.", null, 500);
        }
        $b[':p_amd'] = $amdNo;
        eppTaskExec(
            "INSERT INTO BCS_PO_AMND (AMD_NO, AMD_DATE, PURC_ORDER, ORD_DATE, STATUS, CONFIRMED, CHG_DATE, CHG_USER, REMARKS)
             VALUES (:p_amd, TO_DATE(:p_date, 'YYYY-MM-DD'), :p_po, TO_DATE(:p_ord, 'YYYY-MM-DD'), 'N', 'N', SYSDATE, :p_by, :p_rem)",
            $b
        );
        $msg = "Amendment {$amdNo} saved. Now add the items to change.";
    }
    oci_commit($sql___func___con);

    $loaded = eppPamLoad($amdNo);
    $loaded['orderLines'] = eppPamOrderLines($poNo);
    apiResponse(true, $msg, $loaded);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("savePoAmendment: " . $e->getMessage());
    apiResponse(false, "Unable to save the amendment. Please try again.", null, 500);
}

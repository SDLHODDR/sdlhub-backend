<?php
/*
 * Item Specs: changes one of the company's rows, or adds one for an item with none (saved straight away).
 * Request:  POST { code, isNew?, standard, revisionDate (YYYY-MM-DD), revisionNo, active (Y / N) }
 * Response: { code, row, list }
 * Errors:   code (new), standard, revisionDate, revisionNo, active
 */

require_once __DIR__ . "/itemSpecCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppIspAccess($empCode, true);
    $site = eppIspSite();
    $code = eppIspT($data['code'] ?? '');
    $isNew = !empty($data['isNew']);
    $item = null;
    if ($isNew) {
        $code = mb_strtoupper($code);
        $item = $code === '' ? null : (array_values(array_filter(eppIspNewItems($site, $code), fn($r) => $r['value'] === $code))[0] ?? null);
        if (!$item) {
            $msg = $code === '' ? "Please select the item."
                : (eppIspList($site, $code) ? "This item already has a specification. Pick it from the list to change it."
                    : "This item isn't one of {$site}'s items.");
            apiResponse(false, $msg, null, 400, ['code' => $msg]);
        }
        if (mb_strlen($code) > 10) {
            apiResponse(false, "This item code is too long for an item specification (at most 10).", null, 400, ['code' => "This item code is too long for an item specification (at most 10)."]);
        }
    } elseif ($code === '' || !eppIspList($site, $code)) {
        apiResponse(false, "This item specification wasn't found for {$site}. Please reload.", null, 404);
    }
    $sizes = eppIspSizes();
    $f = [
        'standard'     => eppIspT($data['standard'] ?? ''),
        'revisionDate' => eppIspDate($data['revisionDate'] ?? ''),
        'revisionNo'   => trim((string)($data['revisionNo'] ?? '')),
        'active'       => strtoupper(trim((string)($data['active'] ?? ''))),
    ];
    $e = [];
    if (mb_strlen($f['standard']) > $sizes['standard']) {
        $e['standard'] = "The standard can be at most {$sizes['standard']} characters.";
    }
    if ($f['revisionDate'] === '') {
        $e['revisionDate'] = "Please select the revision date.";
    }
    if (!preg_match('/^\d{1,5}$/', $f['revisionNo'])) {
        $e['revisionNo'] = "Please enter the revision number (a whole number, up to 5 digits).";
    }
    if (!in_array($f['active'], ['Y', 'N'], true)) {
        $e['active'] = "Please select Active.";
    }
    if ($e) {
        apiResponse(false, reset($e), null, 400, $e);
    }
    $b = [
        ':p_s' => $f['standard'], ':p_no' => $f['revisionNo'], ':p_dt' => $f['revisionDate'], ':p_a' => $f['active'],
        ':p_by' => eppItemBy($empCode, 'BCS_QC_SPECIFICATION', 'CHG_BY'), ':p_code' => $code, ':p_site' => $site,
    ];
    if ($isNew) {
        $b[':p_d'] = mb_substr($item['descr'], 0, 120);
        eppTaskExec(
            "INSERT INTO BCS_QC_SPECIFICATION (SPEC_REF, SPEC_CODE, DESCR, STANDRD, REVISION_NO, REVISION_DATE, ACTIVE_YN, CHG_ON, CHG_BY, SITE_CODE)
             VALUES (:p_code, :p_code, :p_d, :p_s, TO_NUMBER(:p_no), TO_DATE(:p_dt, 'YYYY-MM-DD'), :p_a, SYSDATE, :p_by, :p_site)",
            $b
        );
    } else {
        eppTaskExec(
            "UPDATE BCS_QC_SPECIFICATION SET STANDRD = :p_s, REVISION_NO = TO_NUMBER(:p_no), REVISION_DATE = TO_DATE(:p_dt, 'YYYY-MM-DD'),
                    ACTIVE_YN = :p_a, CHG_ON = SYSDATE, CHG_BY = :p_by
              WHERE TRIM(SPEC_REF) = :p_code AND SITE_CODE = :p_site",
            $b
        );
    }
    oci_commit($sql___func___con);
    apiResponse(true, $isNew ? "Item specification saved." : "Item specification updated.", ['code' => $code, 'row' => eppIspList($site, $code)[0] ?? null, 'list' => eppIspList($site)]);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveItemSpec: " . $e->getMessage());
    apiResponse(false, "Unable to save the item specification. Please try again.", null, 500);
}

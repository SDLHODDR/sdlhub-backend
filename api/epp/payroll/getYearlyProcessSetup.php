<?php
/*
 * EPP > Admin > Payroll Process > Yearly Process (old yearly_process.php) start-up: the lists of
 * its one process, Depreciation Calculation.
 *
 * Process is not ported: the old calculation (yearly_process_sv.php?type=deprcal) printed the form
 * and stopped before committing, so it never saved anything, and its rules have gaps (first-year
 * assets get nothing). It is to be built once Accounts confirms the depreciation rules.
 *
 * Response: { acctPeriods, itemGroups }
 */

require_once __DIR__ . "/../vendor/vendorCommon.php";

try {
    eppVndAccess($empCode, 'yearly_process.php', 'yearly_process', 'yearly process', true);
    apiResponse(true, "OK", [
        'acctPeriods' => eppVndOpts(multiRec(
            "SELECT TRIM(CODE) AS V, TRIM(DESCR) AS D FROM BCS_ACCT_PERIOD WHERE STATUS = 'A' ORDER BY FR_DATE DESC"
        ) ?: [], true),
        'itemGroups' => eppVndOpts(multiRec(
            "SELECT TRIM(IGRP_ID) AS V, TRIM(IGRP_DESC) AS D FROM BCS_ITEM_GROUPS ORDER BY IGRP_DESC"
        ) ?: []),
    ]);
} catch (Throwable $e) {
    error_log("getYearlyProcessSetup: " . $e->getMessage());
    apiResponse(false, "Unable to load the page. Please try again.", null, 500);
}

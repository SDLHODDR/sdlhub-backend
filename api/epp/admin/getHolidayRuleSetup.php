<?php
/*
 * Holiday Rules page: the rules and the lists.
 * Response: { canEdit, years, groups, rules: [{id, HOL_YEAR, HOL_GRP, groupName, DESCR, text}] }
 */

require_once __DIR__ . "/holidayRuleCommon.php";

try {
    $mode = eppHrlAccess($empCode);
    apiResponse(true, "OK", [
        'canEdit' => $mode === 'edit',
        'years'   => eppHrlYears(),
        'groups'  => eppHolGroups(),
        'rules'   => eppHrlList(),
    ]);
} catch (Throwable $e) {
    error_log("getHolidayRuleSetup: " . $e->getMessage());
    apiResponse(false, "Unable to load the holiday rules. Please try again.", null, 500);
}

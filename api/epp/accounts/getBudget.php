<?php
/*
 * Accounts > Budget > Budget Groups.
 * Request:  GET [?id=<BUDGET_ID>[&gid=<GRP_ID>]]   { canEdit, list, sites, types, checks, sizes[, budget, groups, periods
 *                                                   [, group, lines, accounts, refs]] }
 *           GET ?kind=acct&acct=<ACCT_CODE>[&cctr&anal]   { cctrs, analyses }  a line's lists for the account
 */

require_once __DIR__ . "/budgetCommon.php";

try {
    $canEdit = eppBdgAccess($empCode) === 'edit';
    if (($_GET['kind'] ?? '') === 'acct') {
        apiResponse(true, "OK", eppBdgAcctOptions(trim((string)($_GET['acct'] ?? '')), trim((string)($_GET['cctr'] ?? '')), trim((string)($_GET['anal'] ?? ''))));
    }
    apiResponse(true, "OK", eppBdgLoad($empCode, $canEdit, trim((string)($_GET['id'] ?? '')), trim((string)($_GET['gid'] ?? ''))));
} catch (Throwable $e) {
    error_log("getBudget: " . $e->getMessage());
    apiResponse(false, "Unable to load the budget. Please try again.", null, 500);
}

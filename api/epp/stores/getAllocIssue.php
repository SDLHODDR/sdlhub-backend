<?php
/*
 * Allocation Issue: the picker and one issue.
 * Request:  GET [?id=<BCS_ITEM_ISSUE.ID>]
 * Response: { issues: [{value, label}], issue|null, lines } (see eppAliLoad)
 */

require_once __DIR__ . "/allocIssueCommon.php";

try {
    eppAliAccess($empCode);
    $site = eppTaskSite();
    $id = trim((string)($_GET['id'] ?? ''));

    $loaded = null;
    if ($id !== '') {
        $loaded = $site !== '' ? eppAliLoad($id, $site) : null;
        if (!$loaded) {
            apiResponse(false, "Issue {$id} wasn't found for the chosen company.", null, 404);
        }
    }

    apiResponse(true, "OK", [
        'issues' => $site !== '' ? eppAliList($site) : [],
        'issue'  => $loaded['issue'] ?? null,
        'lines'  => $loaded['lines'] ?? [],
    ]);
} catch (Throwable $e) {
    error_log("getAllocIssue: " . $e->getMessage());
    apiResponse(false, "Unable to load the allocation issue. Please try again.", null, 500);
}

<?php
/*
 * Bank page start-up: the banks for the picker, the select lists (Site: the login company's
 * sites) and what the user may do (canEdit: has the Bank screen).
 * Response: { canEdit, banks: [{code, label, status}], options, sizes }
 */

require_once __DIR__ . "/bankCommon.php";

try {
    $mode = eppBankAccess($empCode);
    apiResponse(true, "OK", [
        'canEdit' => $mode === 'edit',
        'banks'   => eppBankList(),
        'options' => eppBankOptions(),
        'sizes'   => eppVndTextSizes(EPP_BANK_TABLES),
    ]);
} catch (Throwable $e) {
    error_log("getBankSetup: " . $e->getMessage());
    apiResponse(false, "Unable to load the bank page. Please try again.", null, 500);
}

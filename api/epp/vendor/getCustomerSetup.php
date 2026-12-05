<?php
/*
 * Customer page start-up: the customers for the picker, the select lists and what the user
 * may do (canEdit: has the Customer screen; otherwise view only, as an authorizer).
 * Response: { canEdit, customers: [{code, label, status}], options, sizes }
 */

require_once __DIR__ . "/customerCommon.php";

try {
    $mode = eppCustAccess($empCode);
    $sizes = [];
    foreach (eppCustSizes() as $table => $cols) {
        foreach ($cols as $col => $size) {
            if (is_int($size)) {
                $sizes[$table][$col] = $size;
            }
        }
    }
    apiResponse(true, "OK", [
        'canEdit'   => $mode === 'edit',
        'customers' => eppCustList(),
        'options'   => eppCustOptions(),
        'sizes'     => $sizes,
    ]);
} catch (Throwable $e) {
    error_log("getCustomerSetup: " . $e->getMessage());
    apiResponse(false, "Unable to load the customer page. Please try again.", null, 500);
}

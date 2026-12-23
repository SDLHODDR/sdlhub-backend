<?php
/*
 * Pricelist Company Product Map: the mappings and the form's lists.
 * Request:  GET   Response: { canEdit, list, companies, categories, products, bookSize }
 */

require_once __DIR__ . "/priceMapCommon.php";

try {
    apiResponse(true, "OK", eppPmpLoad(eppPmpAccess($empCode) === 'edit'));
} catch (Throwable $e) {
    error_log("getPriceMap: " . $e->getMessage());
    apiResponse(false, "Unable to load the mappings. Please try again.", null, 500);
}

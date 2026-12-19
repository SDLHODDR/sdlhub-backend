<?php
/*
 * Scheme: the picker and one scheme.
 * Request:  GET                  { canEdit, site, list, sizes, siteOpts, seriesOpts }
 *           GET ?code=<code>     the same, with { scheme, items, sites } (see eppSchLoad)
 *           GET ?series=<code>   { itemOpts } the series' active items at the company
 */

require_once __DIR__ . "/schemeCommon.php";

try {
    $canEdit = eppSchAccess($empCode) === 'edit';
    $site = eppSchSite();
    if (isset($_GET['series'])) {
        apiResponse(true, "OK", ['itemOpts' => eppSchItemOptions($site, mb_strtoupper(trim((string)$_GET['series'])))]);
    }
    $out = [
        'canEdit'    => $canEdit,
        'site'       => $site,
        'list'       => eppSchList(),
        'sizes'      => eppSchSizes(),
        'siteOpts'   => $canEdit ? eppSchUserSites($empCode) : [],
        'seriesOpts' => $canEdit ? eppSchSeriesOptions($site) : [],
    ];
    $code = trim((string)($_GET['code'] ?? ''));
    if ($code !== '') {
        $one = eppSchLoad($code, $site);
        if (!$one) {
            apiResponse(false, "This scheme wasn't found.", null, 404);
        }
        $out += $one;
    }
    apiResponse(true, "OK", $out);
} catch (Throwable $e) {
    error_log("getScheme: " . $e->getMessage());
    apiResponse(false, "Unable to load the schemes. Please try again.", null, 500);
}

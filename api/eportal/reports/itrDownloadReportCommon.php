<?php
/*
 * Shared by getItrDownloadReport.php and exportItrDownloadReport.php.
 *
 * Binds the report filters. The arguments are by reference on purpose:
 * oci_bind_by_name() binds the variable itself and reads it at oci_execute()
 * time, so it must be the caller's variable (still alive then), not a copy
 * local to this function.
 */
function bindFilters(
    $stmt,
    &$financialYear,
    &$empCode,
    &$downloadType,
    &$fromDate,
    &$toDate
) {
    if (!empty($financialYear)) {
        oci_bind_by_name($stmt, ":financial_year", $financialYear);
    }

    if (!empty($empCode)) {
        oci_bind_by_name($stmt, ":emp_code", $empCode);
    }

    if (!empty($downloadType)) {
        oci_bind_by_name($stmt, ":download_type", $downloadType);
    }

    if (!empty($fromDate)) {
        oci_bind_by_name($stmt, ":from_date", $fromDate);
    }

    if (!empty($toDate)) {
        oci_bind_by_name($stmt, ":to_date", $toDate);
    }
}

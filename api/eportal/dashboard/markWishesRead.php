<?php
/*
 * Birthday wishes popup opened: mark the logged-in employee's unread wishes as read
 * (EPT_USER_MESSAGES.READ_ON = SYSDATE), so the header cake badge goes to 0 on every
 * browser / device. Only the employee's own messages are touched.
 *
 * POST (no body) -> { marked: n }
 * Needs column READ_ON: sql/eportal/2026-12-10_user_messages_read_on.sql
 */

require_once __DIR__ . "/../../config/session.php";
require_once __DIR__ . "/../../cors.php";
require_once __DIR__ . "/../../config/db.php";
require_once __DIR__ . "/../../config/validateCsrf.php";

$sql___func___con = db_eportal();

require_once __DIR__ . "/../../config/functions.php";
require_once __DIR__ . "/../../config/utils.php";

header("Content-Type: application/json");

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    apiResponse(false, "Invalid request method", null, 405);
}

$empCode = $_SESSION["emp_code"] ?? null;
if (!$empCode) {
    apiResponse(false, "Unauthorized Access", null, 401);
}
session_write_close();

$stmt = null;
try {
    $sql = "UPDATE EPT_USER_MESSAGES SET READ_ON = SYSDATE
             WHERE CREATED_FOR = :emp_code AND READ_ON IS NULL";

    $stmt = @oci_parse($sql___func___con, $sql);
    if (!$stmt) {
        throw new Exception("Parse failed");
    }
    oci_bind_by_name($stmt, ":emp_code", $empCode);

    if (!@oci_execute($stmt, OCI_COMMIT_ON_SUCCESS)) {
        $err = oci_error($stmt);
        if (($err['code'] ?? 0) == 904) {
            // READ_ON column not added yet: nothing to store, not an error for the user
            apiResponse(true, "Read status not available yet.", ["marked" => 0]);
        }
        logOracleError($err, $sql);
        throw new Exception("Update failed");
    }

    apiResponse(true, "Wishes marked as read.", ["marked" => oci_num_rows($stmt)]);

} catch (Throwable $e) {
    error_log("markWishesRead.php: " . $e->getMessage());
    apiResponse(false, "Unable to update the wishes.", null, 500);
} finally {
    if ($stmt) {
        oci_free_statement($stmt);
    }
}

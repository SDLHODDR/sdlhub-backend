<?php
/*
 * Active conference room facilities (EPT_MASTER_DATA, category CONF_ROOM_FACILITY), in display order.
 * Used by Conference Room Maintenance for the "Room Facilities" checkboxes.
 * GET; response data: [{ id, name }]
 */

ob_start();

require_once __DIR__ . "/../../config/session.php";
require_once __DIR__ . "/../../cors.php";
require_once __DIR__ . "/../../config/db.php";

$sql___func___con = db_eportal();

require_once __DIR__ . "/../../config/functions.php";
require_once __DIR__ . "/../../config/utils.php";
require_once __DIR__ . "/../common/masterData.php";

header("Content-Type: application/json");

try {

    if (empty($_SESSION['emp_code'])) {
        apiResponse(false, "Unauthorized Access", null, 401);
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        apiResponse(false, "Invalid request method.", null, 405);
    }

    // Only reads the session: release its lock so the page's other requests are not held up.
    session_write_close();

    $facilities = [];
    foreach (masterDataRows(MASTER_CONF_ROOM_FACILITY) as $row) {
        $name = trim(html_entity_decode((string)($row["DISPLAY_VALUE"] ?? ""), ENT_QUOTES, 'UTF-8'));
        if ($name !== "") {
            $facilities[] = [
                "id"   => (int)$row["ID"],
                "name" => $name,
            ];
        }
    }

    apiResponse(true, "Conference room facilities fetched successfully.", $facilities);

} catch (Throwable $e) {

    logOracleError(["message" => $e->getMessage()], "getConferenceRoomFacilities.php");
    apiResponse(false, "Unable to fetch conference room facilities.", null, 500);
}

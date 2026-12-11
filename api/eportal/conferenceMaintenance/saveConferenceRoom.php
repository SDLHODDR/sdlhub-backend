<?php

ob_start();

require_once __DIR__ . "/../../config/session.php";
require_once __DIR__ . "/../../cors.php";
require_once __DIR__ . "/../../config/db.php";

$sql___func___con = db_eportal();

require_once __DIR__ . "/../../config/functions.php";
require_once __DIR__ . "/../../config/utils.php";
require_once __DIR__ . "/../conference/conferenceFacilities.php";

header("Content-Type: application/json");

try {

    /* ============================================================
       SESSION VALIDATION
    ============================================================ */

    $empCode = $_SESSION['emp_code'] ?? '';

    if (empty($empCode)) {

        apiResponse(
            false,
            "Unauthorized Access",
            null,
            401
        );
    }

    /* ============================================================
       REQUEST METHOD
    ============================================================ */

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {

        apiResponse(
            false,
            "Invalid request method.",
            null,
            405
        );
    }

    /* ============================================================
       READ JSON
    ============================================================ */

    $input = json_decode(
        file_get_contents("php://input"),
        true
    );

    if (!is_array($input)) {

        apiResponse(
            false,
            "Invalid request data.",
            null,
            400
        );
    }

    /* ============================================================
       INPUT VALUES
    ============================================================ */

    $id = $input["id"] ?? null;

    $roomLabel = trim(
        (string)($input["roomLabel"] ?? "")
    );

    $roomLocation = trim(
        (string)($input["roomLocation"] ?? "")
    );

    $roomCapacity = $input["roomCapacity"] ?? null;

    // IDs of EPT_CONF_ROOM_FACILITIES, e.g. [1, 3, 4]
    $roomFacility = $input["roomFacilityIds"] ?? [];

    $teleExt = trim(
        (string)($input["teleExt"] ?? "")
    );

    /* ============================================================
       VALIDATE ID
    ============================================================ */

    if (
        $id === null ||
        $id === "" ||
        !is_numeric($id)
    ) {

        apiResponse(
            false,
            "Invalid conference room ID.",
            null,
            422
        );
    }

    $id = (int)$id;

    /* ============================================================
       VALIDATE ROOM LABEL
    ============================================================ */

    if ($roomLabel === "") {

        apiResponse(
            false,
            "Room name is required.",
            null,
            422
        );
    }

    /* ============================================================
       VALIDATE LOCATION
    ============================================================ */

    $allowedLocations = [
        "5th Floor",
        "6th Floor"
    ];

    if (!in_array(
        $roomLocation,
        $allowedLocations,
        true
    )) {

        apiResponse(
            false,
            "Invalid room location.",
            null,
            422
        );
    }

    /* ============================================================
       VALIDATE CAPACITY
    ============================================================ */

    if (
        $roomCapacity === null ||
        $roomCapacity === "" ||
        !is_numeric($roomCapacity)
    ) {

        apiResponse(
            false,
            "Room capacity must be numeric.",
            null,
            422
        );
    }

    $roomCapacity = (int)$roomCapacity;

    if ($roomCapacity <= 0) {

        apiResponse(
            false,
            "Room capacity must be greater than zero.",
            null,
            422
        );
    }

    /* ============================================================
       VALIDATE FACILITIES
    ============================================================ */

    // Allowed: the active facilities of the master (EPT_CONF_ROOM_FACILITIES).
    $allowedFacilityIds = [];
    foreach (confFacilityMaster() as $facilityId => $facility) {
        if ($facility['active']) {
            $allowedFacilityIds[] = $facilityId;
        }
    }

    if (!is_array($roomFacility)) {
        $roomFacility = [];
    }

    $facilityIds = [];
    foreach ($roomFacility as $facilityId) {
        $facilityId = trim((string)$facilityId);
        if ($facilityId === '') {
            continue;
        }
        if (!ctype_digit($facilityId) || !in_array((int)$facilityId, $allowedFacilityIds, true)) {
            apiResponse(
                false,
                "Invalid room facility selected.",
                null,
                422
            );
        }
        $facilityIds[] = (int)$facilityId;
    }

    /* ============================================================
       FACILITY IDS AS A COMMA SEPARATED STRING, e.g. "1,3,4"
    ============================================================ */

    $facilityIds = array_values(array_unique($facilityIds));
    sort($facilityIds);

    $facilityString = implode(",", $facilityIds);

    // EPT_CONF_ROOMS.ROOM_FACILITY is VARCHAR2(100).
    if (strlen($facilityString) > 100) {
        apiResponse(
            false,
            "Too many facilities selected for one room.",
            null,
            422
        );
    }

    /* ============================================================
       CHECK ROOM EXISTS
    ============================================================ */

    $existingRoom = multiRec("
        SELECT
            ID,
            ROOM_LABEL
        FROM EPT_CONF_ROOMS
        WHERE ID = :id
    ", [':id' => $id]);

    if (empty($existingRoom)) {

        apiResponse(
            false,
            "Conference room not found.",
            null,
            404
        );
    }

    /* ============================================================
       CHECK DUPLICATE ROOM NAME
    ============================================================ */

    $duplicateRoom = multiRec("
        SELECT
            ID
        FROM EPT_CONF_ROOMS
        WHERE UPPER(TRIM(ROOM_LABEL))
              = UPPER(TRIM(:room_label))
        AND ID <> :id
    ", [':room_label' => $roomLabel, ':id' => $id]);

    if (!empty($duplicateRoom)) {

        apiResponse(
            false,
            "A conference room with this name already exists.",
            null,
            409
        );
    }

    /* ============================================================
       UPDATE ROOM
    ============================================================ */

    $updateSql = "
        UPDATE EPT_CONF_ROOMS
        SET
            ROOM_LABEL = :room_label,
            ROOM_LOCATION = :room_location,
            ROOM_CAPACITY = :room_capacity,
            ROOM_FACILITY = :room_facility,
            TELE_EXT = :tele_ext
        WHERE ID = :id
    ";

    $stmt = oci_parse(
        $sql___func___con,
        $updateSql
    );

    if (!$stmt) {

        $error = oci_error(
            $sql___func___con
        );

        throw new Exception(
            $error["message"]
                ?? "Unable to prepare update query."
        );
    }

    $updateBinds = [
        ':room_label'    => $roomLabel,
        ':room_location' => $roomLocation,
        ':room_capacity' => $roomCapacity,
        ':room_facility' => $facilityString,
        ':tele_ext'      => $teleExt,
        ':id'            => $id,
    ];
    foreach ($updateBinds as $bindName => &$bindValue) {
        oci_bind_by_name($stmt, $bindName, $bindValue);
    }
    unset($bindValue);

    if (!oci_execute(
        $stmt,
        OCI_NO_AUTO_COMMIT
    )) {

        $error = oci_error($stmt);

        throw new Exception(
            $error["message"]
                ?? "Unable to update conference room."
        );
    }

    /* ============================================================
       COMMIT
    ============================================================ */

    oci_commit(
        $sql___func___con
    );

    oci_free_statement($stmt);

    /* ============================================================
       LOG SUCCESS
    ============================================================ */

    /* ============================================================
       RESPONSE
    ============================================================ */

    apiResponse(
        true,
        "Conference room updated successfully.",
        [
            "id" => $id
        ]
    );

} catch (Throwable $e) {

    /* ============================================================
       ROLLBACK
    ============================================================ */

    if (isset($sql___func___con)) {

        @oci_rollback(
            $sql___func___con
        );
    }

    /* ============================================================
       ERROR LOG
    ============================================================ */

    logOracleError(
        [
            "message" => $e->getMessage()
        ],
        "saveConferenceRoom.php"
    );

    apiResponse(
        false,
        "Unable to update conference room.",
        null,
        500
    );
}

/*
{
    "id": 7,
    "roomLabel": "CF-602 + 603",
    "roomLocation": "6th Floor",
    "roomCapacity": 40,
    "roomFacilityIds": [1, 2],
    "teleExt": "123"
}*/
<?php

require_once __DIR__ . "/../../config/session.php";
require_once __DIR__ . "/../../cors.php";
require_once __DIR__ . "/../../config/db.php";

$sql___func___con = db_eportal();

require_once __DIR__ . "/../../config/functions.php";
require_once __DIR__ . "/conferenceFacilities.php";

if (empty($_SESSION['emp_code'])) {
    http_response_code(401);
    header("Content-Type: application/json; charset=utf-8");
    echo json_encode(["status" => false, "message" => "Unauthorized access", "data" => null]);
    exit;
}
session_write_close();

try {

    /* ==========================================================
       GET ACTIVE CONFERENCE ROOMS
    ========================================================== */

    $roomSql = "
        SELECT
            ID,
            ROOM_LABEL,
            " . masterDataLabelSql(MASTER_CONF_ROOM_LOCATION, 'ROOM_LOCATION') . " AS ROOM_LOCATION,
            ROOM_CAPACITY,
            ROOM_FACILITY,
            TELE_EXT,
            STATUS
        FROM EPT_CONF_ROOMS
        WHERE STATUS = 'A'
        ORDER BY ROOM_LABEL
    ";

    $roomOptions = multiRec($roomSql);


    /* ==========================================================
       FORMAT RESPONSE
    ========================================================== */

    $rooms = [];

    foreach ($roomOptions as $room) {

        // ROOM_FACILITY holds facility IDs of EPT_MASTER_DATA: send the names.
        $facilities = confFacilityNames($room['ROOM_FACILITY'] ?? '');

        $rooms[] = [
            "ID" => $room['ID'],
            "ROOM_LABEL" => $room['ROOM_LABEL'],
            "ROOM_LOCATION" => $room['ROOM_LOCATION'],
            "ROOM_CAPACITY" => $room['ROOM_CAPACITY'],
            "ROOM_FACILITY" => implode(", ", $facilities),
            "TELE_EXT" => $room['TELE_EXT'],
            "STATUS" => $room['STATUS'],
            "FACILITIES" => $facilities,
        ];
    }

    /* ==========================================================
       RESPONSE
    ========================================================== */

    echo json_encode([
        "status" => true,
        "room_options" => $rooms,
    ]);


} catch (Exception $e) {

    http_response_code(500);

    echo json_encode([
        "status" => false,
        "message" => $e->getMessage(),
    ]);
}

/*Response

{
  "status": true,
  "room_options": [
    {
      "ID": 1,
      "ROOM_LABEL": "Conference Room A",
      "ROOM_LOCATION": "First",
      "ROOM_CAPACITY": 30,
      "ROOM_FACILITY": "Projector, Air Conditioner, White Board",
      "TELE_EXT": "1234",
      "STATUS": "A",
      "REASON": null,
      "FACILITIES": [
        "Projector",
        "Air Conditioner",
        "White Board"
      ]
    }
  ]
} */    
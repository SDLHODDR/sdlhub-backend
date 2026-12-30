<?php

require_once __DIR__ . "/../config/session.php";
require_once __DIR__ . "/../cors.php";
require_once __DIR__ . "/../config/db.php";
require_once __DIR__ . "/../config/validateCsrf.php";

$sql___func___con = db_eportal();

require_once __DIR__ . "/../config/functions.php";
require_once __DIR__ . "/../config/utils.php";
require_once __DIR__ . "/../config/guest.php";   // guest users: guestModuleRoute()

header("Content-Type: application/json");

/* ===========================================
   OLD EPORTAL PAGE -> SDL HUB ROUTE
   EPT_SUBMENU.PROG_URL may still hold the old ePortal page name (e.g. on the
   live DB, which cannot be changed). Those pages exist in SDL Hub under new
   routes; values already in "eportal/..." form, and old pages not yet built
   in SDL Hub, are returned unchanged.
=========================================== */

function menuRoute(?string $progUrl): string
{
    static $oldPages = [
        'dashboard.php'           => 'eportal/dashboard',
        'profile.php'             => 'eportal/my-profile',
        'leave.php'               => 'eportal/leave',
        'attendance_info.php'     => 'eportal/attendance-info',
        'holid_cal.php'           => 'eportal/holiday-calendar',
        'policies.php'            => 'eportal/policies',
        'document_management.php' => 'eportal/my-documents',
        'it_return.php'           => 'eportal/it-return',
        'it_12b.php'              => 'eportal/download-itr',
        'emp_profile.php'         => 'eportal/profile-maintenance',
        'emp_access.php'          => 'eportal/employee-access',
        'ticket_booking_req.php'  => 'eportal/ticket-booking-req',
        'gatepass.php'            => 'eportal/gatepass',
        'conf_room_req.php'       => 'eportal/conference-room',
    ];

    $url = trim((string)$progUrl);
    return $oldPages[strtolower($url)] ?? $url;
}

/* ===========================================
   DATABASE CONNECTION
=========================================== */

if (!$sql___func___con) {
    apiResponse(false, "Database connection failed.", null, 500);
}

try {

    /* ===========================================
       SESSION VALIDATION
    =========================================== */

    $empCode = $_SESSION['emp_code'] ?? '';

    if (empty($empCode)) {
        apiResponse(false, "Unauthorized access.", null, 401);
    }

    /* ===========================================
       FETCH MAIN MENUS
    =========================================== */

    $menuData = [];
    $isGuest = !empty($_SESSION['is_guest']);

    $menus = multiRec(
        "
        SELECT *
        FROM EPT_MENU
        WHERE ID IN
        (
            SELECT DISTINCT MENU_ID
            FROM EPT_PROFILE_MENU
            WHERE PROFILE_ID IN
            (
                SELECT PROFILE_ID
                FROM EPT_EMP_PROFILE
                WHERE EMP_CODE = :emp_code
            )
        )
        AND STATUS = 'A'
        ORDER BY SEQ
        ",
        [':emp_code' => $empCode],
        [
            "encodeHtml" => false
        ]
    );

    foreach ($menus as $menu) {

        /* ===========================================
           FETCH SUB MENUS
        =========================================== */

        $subMenus = multiRec(
            "
            SELECT *
            FROM EPT_SUBMENU SUB
            WHERE ID IN
            (
                SELECT SUB_MENU_ID
                FROM EPT_PROFILE_MENU
                WHERE PROFILE_ID IN
                (
                    SELECT PROFILE_ID
                    FROM EPT_EMP_PROFILE
                    WHERE EMP_CODE = :emp_code
                )
            )
            AND SUB.MENU_ID = :menu_id
            AND SUB.STATUS = 'A'
            ORDER BY SEQ
            ",
            [':emp_code' => $empCode, ':menu_id' => $menu['ID']],
            [
                "encodeHtml" => false
            ]
        );

        $children = [];

        foreach ($subMenus as $sub) {
            // Guest users (config/guest.php): only the pages guests can use.
            if ($isGuest && guestModuleRoute($sub["PROG_URL"]) === '') {
                continue;
            }

            $children[] = [
                "id"    => (int)$sub["ID"],
                "label" => $sub["LABEL"],
                "route" => menuRoute($sub["PROG_URL"])
            ];
        }

        if ($isGuest && !$children) {
            continue;
        }

        $menuData[] = [
            "id"       => (int)$menu["ID"],
            "label"    => $menu["LABEL"],
            "icon"     => $menu["MENU_ICON"],
            "children" => $children
        ];
    }
    // The Daily Timesheet Report is an ordinary profile menu item: HR gives it in
    // Profile Maintenance. Inside it each person sees only their own team
    // (timesheet/tsCommon.php).

    apiResponse(true, "Menu loaded successfully.", $menuData);

} catch (Throwable $e) {

    logOracleError(
        [
            "message" => $e->getMessage(),
            "file"    => $e->getFile(),
            "line"    => $e->getLine()
        ],
        "getMenu.php"
    );

    apiResponse(false, "Unable to load menu.", null, 500);

} finally {

    if (!empty($sql___func___con)) {
        oci_close($sql___func___con);
    }
}
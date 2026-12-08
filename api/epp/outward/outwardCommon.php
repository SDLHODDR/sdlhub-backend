<?php
/*
 * EPP > Admin > Transaction > Outward: start-up of the outward/ endpoints.
 * Access: users whose EPP profiles have the screen (BCS_SUBMENU.PROC outward.php).
 * The helpers are in outwardLib.php (shared with Outward Reference).
 */

require_once __DIR__ . "/outwardLib.php";

eppItemAccess($empCode, EPP_OUT_PROC, 'Outward', null, true);

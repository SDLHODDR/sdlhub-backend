<?php
/*
 * Who may open the HRMS portal in SDL Hub, for now. The frontend shows HRMS in the portal
 * switcher and opens /hrms pages only for these employees (sent by auth.php and
 * session_check.php). To give someone access, add their employee code; they see HRMS
 * after they refresh the page.
 */
const HRMS_PORTAL_EMP_CODES = [
    '00575', // Samir Mohite
    '05831', // Harshada Patil
    '05362', // Savita Jagtap
];

function hasHrmsPortalAccess($empCode): bool
{
    return in_array(trim((string)$empCode), HRMS_PORTAL_EMP_CODES, true);
}

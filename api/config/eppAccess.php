<?php
/*
 * Who may open the EPP portal on this server, while it is being developed.
 * Set per server in the server config (the file db.php reads), not in git:
 *
 *   [epp_access]
 *   mode = testers            ; off = nobody, testers = the codes below, all = everybody
 *   testers = "00001,00002"   ; employee codes, comma separated
 *
 * Read on every request: a change counts at once, without a deploy. No section, or a mode
 * that isn't known, means nobody. This only opens the portal: the sites and menus a user
 * gets there still come from BCS_USER_SITE and BCS_USER_RIGHTS.
 */

require_once __DIR__ . '/db.php'; // serverConfig()

function eppAccessAllowed(string $empCode): bool
{
    $empCode = strtoupper(trim($empCode));
    if ($empCode === '') {
        return false;
    }

    $conf = serverConfig('epp_access');

    switch (strtolower(trim((string)($conf['mode'] ?? '')))) {
        case 'all':
            return true;
        case 'testers':
            $testers = preg_split('/[\s,]+/', strtoupper((string)($conf['testers'] ?? '')), -1, PREG_SPLIT_NO_EMPTY);
            return in_array($empCode, $testers, true);
        default:
            return false;
    }
}

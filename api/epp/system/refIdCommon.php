<?php
/*
 * EPP > System > Masters > Ref ID A/c Instruction (old ref_id_acct_inst.php).
 * Read-only: the accounting entries of one transaction (series + transaction no) in the
 * chosen EPP year, with its authorization log. Needs the EPP context (year).
 */

require_once __DIR__ . "/../common/eppHead.php";

$eppContext = $_SESSION['epp_context'] ?? null;
if (!$eppContext) {
    apiResponse(false, "Please select the EPP year and company first.", null, 409);
}

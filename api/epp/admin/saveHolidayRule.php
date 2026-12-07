<?php
/*
 * Adds or changes holiday rules (old holiday_sv.php?saveData).
 * Request: POST { row: { id ('' = add), HOL_YEAR, groups: [codes], DESCR (HTML) } }
 *   add: one rule per group, as before; change: the rule's year, group (one) and instructions
 *   stored as "<html>...</html>", as before (ePortal strips it)
 * Response: { rules } (as getHolidayRuleSetup). Field errors come back in `errors` (400).
 */

require_once __DIR__ . "/holidayRuleCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppHrlAccess($empCode, true);
    $row = is_array($data['row'] ?? null) ? $data['row'] : [];
    $id = trim((string)($row['id'] ?? ''));
    $currentYear = $id !== '' ? eppHrlYearOf($id) : null;
    if ($id !== '' && $currentYear === null) {
        apiResponse(false, "This rule no longer exists. Please reload.", null, 404);
    }

    $errors = [];
    $year = trim((string)($row['HOL_YEAR'] ?? ''));
    $years = array_column(eppHrlYears(), 'value');
    if ($year === '') {
        $errors['HOL_YEAR'] = "Please select the holiday year.";
    } elseif (!in_array($year, $years, true) && $year !== $currentYear) {
        $errors['HOL_YEAR'] = "Please select a valid holiday year.";
    }

    $valid = array_column(eppHolGroups(), 'value');
    $groups = array_values(array_unique(array_filter(array_map(
        fn($g) => mb_strtoupper(trim((string)$g)),
        is_array($row['groups'] ?? null) ? $row['groups'] : []
    ))));
    if (!$groups) {
        $errors['groups'] = "Please select the holiday group.";
    } elseif (array_diff($groups, $valid)) {
        $errors['groups'] = "Please select valid holiday groups.";
    } elseif ($id !== '' && count($groups) > 1) {
        $errors['groups'] = "A rule has one holiday group; add the rule again for the others.";
    }

    $html = eppHrlClean((string)($row['DESCR'] ?? ''));
    $stored = "<html>{$html}</html>";
    $size = eppHrlDescrSize();
    if (trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8')) === '') {
        $errors['DESCR'] = "Please add the instructions.";
    } elseif (mb_strlen($stored) > ($size > 0 ? $size : EPP_HRL_MAX)) {
        $errors['DESCR'] = "The instructions are too long. Please shorten them.";
    }
    eppVndStopOnErrors($errors);

    if ($id !== '') {
        eppHrlExec(
            "UPDATE " . EPP_HRL_TABLE . " SET HOL_YEAR = :p_year, HOL_GRP = :p_grp, DESCR = :p_descr WHERE ID = :p_rule_id",
            [':p_year' => $year, ':p_grp' => $groups[0], ':p_rule_id' => $id],
            $stored
        );
    } else {
        foreach ($groups as $group) {
            eppHrlExec(
                "INSERT INTO " . EPP_HRL_TABLE . " (HOL_YEAR, HOL_GRP, DESCR) VALUES (:p_year, :p_grp, :p_descr)",
                [':p_year' => $year, ':p_grp' => $group],
                $stored
            );
        }
    }
    oci_commit($sql___func___con);

    apiResponse(true, $id !== '' ? "Rule updated." : (count($groups) > 1 ? "Rules saved for " . count($groups) . " groups." : "Rule saved."), ['rules' => eppHrlList()]);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveHolidayRule: " . $e->getMessage());
    apiResponse(false, "Unable to save. Please try again.", null, 500);
}

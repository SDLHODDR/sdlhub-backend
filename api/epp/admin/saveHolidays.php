<?php
/*
 * Marks the chosen days as holidays of the chosen groups (old holiday_cal_sv.php?saveData):
 * a day the group already has is updated (type, description), otherwise added; Active.
 * Request: POST { groups: [codes], dates: [YYYY-MM-DD], HOL_TYPE, DESCR }
 * Response: { saved: count }. Field errors come back in `errors` (400).
 */

require_once __DIR__ . "/holidayCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppHolAccess($empCode, true);
    $sizes = eppVndSizes(['BCS_HOLIDAYS'])['BCS_HOLIDAYS'] ?? [];
    $errors = [];
    $type = eppVndValue($errors, 'HOL_TYPE', 'Type', $data['HOL_TYPE'] ?? null, null, 'select', true);
    eppVndInList($errors, 'HOL_TYPE', 'Type', $type, eppVndFixed(EPP_HOL_TYPES));
    $descr = eppVndValue($errors, 'DESCR', 'Description', $data['DESCR'] ?? null, $sizes['DESCR'] ?? null, 'text', true);

    $valid = array_flip(array_column(eppHolGroups(), 'value'));
    $groups = array_values(array_unique(array_filter(array_map(
        fn($g) => mb_strtoupper(trim((string)$g)),
        is_array($data['groups'] ?? null) ? $data['groups'] : []
    ))));
    if (!$groups) {
        $errors['groups'] = "Please select the holiday groups.";
    } elseif (array_diff($groups, array_keys($valid))) {
        $errors['groups'] = "Some of the groups are no longer there. Please reload.";
    }
    $dates = array_values(array_unique(array_map('strval', is_array($data['dates'] ?? null) ? $data['dates'] : [])));
    $badDate = array_filter($dates, fn($d) => !preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)
        || !checkdate((int)substr($d, 5, 2), (int)substr($d, 8, 2), (int)substr($d, 0, 4)));
    if (!$dates) {
        $errors['dates'] = "Please select the days.";
    } elseif ($badDate || count($dates) > 400) {
        $errors['dates'] = "Some of the days aren't valid. Please select them again.";
    }
    eppVndStopOnErrors($errors);

    $by = mb_substr($empCode, 0, 10);
    $saved = 0;
    foreach ($groups as $group) {
        foreach ($dates as $date) {
            $existing = multiRec(
                "SELECT TO_CHAR(ID) AS ID FROM BCS_HOLIDAYS
                  WHERE TRIM(HOL_GRP) = :p_grp AND TRUNC(HOL_DATE) = TO_DATE(:p_dt, 'YYYY-MM-DD') AND ROWNUM = 1",
                [':p_grp' => $group, ':p_dt' => $date]
            )[0]['ID'] ?? null;
            $binds = [':p_type' => $type, ':p_descr' => $descr, ':p_chg_by' => $by];
            if ($existing) {
                $binds[':p_hol_id'] = $existing;
                eppTaskExec(
                    "UPDATE BCS_HOLIDAYS SET HOL_TYPE = :p_type, DESCR = :p_descr, CHG_ON = SYSDATE, CHG_BY = :p_chg_by, STATUS = 'A'
                      WHERE ID = :p_hol_id",
                    $binds
                );
            } else {
                $binds += [':p_grp' => $group, ':p_dt' => $date];
                eppTaskExec(
                    "INSERT INTO BCS_HOLIDAYS (HOL_GRP, HOL_DATE, HOL_TYPE, DESCR, CHG_ON, CHG_BY, STATUS)
                     VALUES (:p_grp, TO_DATE(:p_dt, 'YYYY-MM-DD'), :p_type, :p_descr, SYSDATE, :p_chg_by, 'A')",
                    $binds
                );
            }
            $saved++;
        }
    }
    oci_commit($sql___func___con);

    apiResponse(true, "Saved " . count($dates) . " day(s) for " . count($groups) . " group(s).", ['saved' => $saved]);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveHolidays: " . $e->getMessage());
    apiResponse(false, "Unable to save. Please try again.", null, 500);
}

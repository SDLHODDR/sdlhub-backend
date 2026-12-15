<?php
/*
 * DMS Setup: saves a DMS (old project_mst_sv.php?saveData).
 * Request:  POST { id? (empty = new), label, descr, site, freqDays, nextExec (Y-m-d), execDays, notcDays, profile, owner }
 * Response: the DMS reloaded (as getDmsSetup.php's record)
 * All fields are required (as the old form); text is saved as typed.
 */

require_once __DIR__ . "/dmsCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}
eppItemAccess($empCode, EPP_DMS_SETUP_PROC, EPP_DMS_SETUP_SCREEN, null, true);

try {
    $ctx = eppDmsContext();
    $id = trim((string)($data['id'] ?? ''));
    $v = [
        'label' => trim(preg_replace('/\s+/u', ' ', (string)($data['label'] ?? ''))),
        'descr' => trim(preg_replace('/\s+/u', ' ', (string)($data['descr'] ?? ''))),
        'site' => trim((string)($data['site'] ?? '')),
        'nextExec' => eppDmsDate($data['nextExec'] ?? ''),
        'profile' => trim((string)($data['profile'] ?? '')),
        'owner' => trim((string)($data['owner'] ?? '')),
    ];
    $errors = [];
    if ($v['label'] === '') $errors['label'] = "Please enter the title.";
    elseif (mb_strlen($v['label']) > 100) $errors['label'] = "Title can be at most 100 characters.";
    if ($v['descr'] === '') $errors['descr'] = "Please enter the description.";
    elseif (mb_strlen($v['descr']) > 500) $errors['descr'] = "Description can be at most 500 characters.";
    if ($v['site'] === '' || !in_array($v['site'], array_column(eppDmsSetupOptions($ctx['fin'])['sites'], 'value'), true)) {
        $errors['site'] = "Please select the site.";
    }
    foreach (['freqDays' => ['Frequency days', 99999], 'execDays' => ['Execution days', 99999], 'notcDays' => ['Notice days', 99]] as $k => [$label, $max]) {
        $raw = trim((string)($data[$k] ?? ''));
        $n = eppDmsInt($raw, $max);
        if ($raw === '') $errors[$k] = "Please enter the " . strtolower($label) . ".";
        elseif ($n === null) $errors[$k] = "{$label} must be a whole number up to {$max}.";
        $v[$k] = $n;
    }
    if ($v['nextExec'] === '') $errors['nextExec'] = "Please enter the next execution date.";
    if ($v['profile'] === '' || !ctype_digit($v['profile'])) $errors['profile'] = "Please select the profile.";
    if ($v['owner'] === '') {
        $errors['owner'] = "Please select the owner.";
    } elseif (!isset($errors['profile']) && !in_array($v['owner'], array_column(eppDmsOwners($v['profile']), 'value'), true)) {
        $errors['owner'] = "The owner must be a user of the selected profile.";
    }
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    $b = [
        ':p_label' => $v['label'], ':p_descr' => $v['descr'], ':p_site' => $v['site'], ':p_freq' => $v['freqDays'],
        ':p_next' => $v['nextExec'], ':p_exec' => $v['execDays'], ':p_notc' => $v['notcDays'], ':p_prof' => $v['profile'],
        ':p_owner' => $v['owner'], ':p_by' => mb_substr(mb_strtoupper($empCode), 0, 15),
    ];
    if ($id !== '') {
        if (!eppDmsRecord($id)) {
            apiResponse(false, "This DMS was not found.", null, 404);
        }
        $b[':p_id'] = $id;
        eppItemExec(
            "UPDATE BCS_PROJ_SETUP SET PROJ_LABEL = :p_label, PROJ_DESCR = :p_descr, SITE_CODE = :p_site, FREQ_DAYS = :p_freq,
                    NEXT_EXEC = TO_DATE(:p_next, 'YYYY-MM-DD'), EXEC_DAYS = :p_exec, NOTC_DAYS = :p_notc,
                    PROFILE_ID = TO_NUMBER(:p_prof), PROJ_OWNER = :p_owner, CHG_ON = SYSDATE, CHG_BY = :p_by
              WHERE ID = TO_NUMBER(:p_id)",
            $b
        );
        $msg = "Updated successfully.";
    } else {
        $b[':p_new'] = '';
        eppTaskExec(
            "INSERT INTO BCS_PROJ_SETUP (PROJ_LABEL, PROJ_DESCR, SITE_CODE, FREQ_DAYS, NEXT_EXEC, EXEC_DAYS, NOTC_DAYS, PROFILE_ID, PROJ_OWNER, CHG_ON, CHG_BY)
             VALUES (:p_label, :p_descr, :p_site, :p_freq, TO_DATE(:p_next, 'YYYY-MM-DD'), :p_exec, :p_notc, TO_NUMBER(:p_prof), :p_owner, SYSDATE, :p_by)
             RETURNING TO_CHAR(ID) INTO :p_new",
            $b,
            [':p_new']
        );
        $id = (string)$b[':p_new'];
        $msg = "Saved successfully.";
    }
    oci_commit($sql___func___con);
    apiResponse(true, $msg, eppDmsRecord($id));
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("saveDmsSetup: " . $e->getMessage());
    apiResponse(false, "Unable to save the DMS. Please try again.", null, 500);
}

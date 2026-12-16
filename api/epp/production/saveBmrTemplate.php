<?php
/*
 * BMR Template: adds a template to the chosen company, or changes one (id).
 * Request:  POST { id?, processId, descr, layout }
 * Response: { id, list }
 *
 * As before all three are required, except that an older template without a recorded layout (REF_URL empty; it has only
 * its own file in the old EPP) can be changed without choosing one. New: two templates of a company can't share a description (BOMs show only that);
 * checked when the description changes, so existing ones can still be saved.
 */

require_once __DIR__ . "/bmrTemplateCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppBtpAccess($empCode, true);
    $in = fn($k) => trim((string)($data[$k] ?? ''));
    $id = $in('id');
    $proc = $in('processId');
    $descr = $in('descr');
    $layout = strtolower($in('layout'));

    $old = null;
    if ($id !== '') {
        $old = ctype_digit($id) ? (multiRec(
            "SELECT BPROC_ID, TEMP_DESCR, SITE_CODE, REF_URL FROM BCS_BMR_TEMPLATE WHERE ID = :p_id",
            [':p_id' => $id]
        )[0] ?? null) : null;
        if (!$old) {
            apiResponse(false, "This template wasn't found. Please reload the page.", null, 404);
        }
    }
    $was = fn($k) => trim((string)($old[$k] ?? ''));
    $site = $was('SITE_CODE') ?: trim(eppTaskSite());
    if ($site === '') {
        apiResponse(false, "Please choose the EPP year and company first.", null, 400);
    }

    $errors = [];
    if ($proc === '') {
        $errors['processId'] = "Please select the process.";
    } elseif ($proc !== $was('BPROC_ID') && !in_array($proc, array_column(eppBtpProcesses(), 'value'), true)) {
        $errors['processId'] = "Please select a process from the list.";
    }
    if ($descr === '') {
        $errors['descr'] = "Please enter the template description.";
    } elseif (strlen($descr) > EPP_BTP_MAX) {
        $errors['descr'] = "At most " . EPP_BTP_MAX . " characters.";
    } elseif (mb_strtoupper($descr) !== mb_strtoupper($was('TEMP_DESCR')) && multiRec(
        "SELECT 1 AS OK FROM BCS_BMR_TEMPLATE
          WHERE TRIM(SITE_CODE) = :p_site AND UPPER(TRIM(TEMP_DESCR)) = UPPER(:p_descr) AND ID <> :p_id AND ROWNUM = 1",
        [':p_site' => $site, ':p_descr' => $descr, ':p_id' => $id === '' ? '-1' : $id]
    )) {
        $errors['descr'] = "{$site} already has a template with this description.";
    }
    $newLayout = $layout !== strtolower($was('REF_URL'));
    if ($layout === '' && (!$old || $newLayout)) {
        $errors['layout'] = "Please select the template.";
    } elseif ($newLayout && !in_array($layout, array_column(eppBtpLayouts(), 'value'), true)) {
        $errors['layout'] = "Please select a template from the list.";
    }
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    $b = [':p_proc' => $proc, ':p_descr' => $descr, ':p_site' => $site, ':p_user' => mb_substr($empCode, 0, 10)];
    if ($old) {
        $b[':p_id'] = $id;
        eppTaskExec(
            "UPDATE BCS_BMR_TEMPLATE SET BPROC_ID = :p_proc, TEMP_DESCR = :p_descr, SITE_CODE = :p_site,
                    CHG_ON = SYSDATE, CHG_BY = :p_user
              WHERE ID = :p_id",
            $b
        );
    } else {
        // ID is set by the table's trigger.
        $b[':p_new'] = null;
        eppTaskExec(
            "INSERT INTO BCS_BMR_TEMPLATE (BPROC_ID, TEMP_DESCR, SITE_CODE, CHG_ON, CHG_BY)
             VALUES (:p_proc, :p_descr, :p_site, SYSDATE, :p_user) RETURNING ID INTO :p_new",
            $b,
            [':p_new']
        );
        $id = trim((string)$b[':p_new']);
        if ($id === '') {
            throw new RuntimeException("No ID for the new template; is the table's trigger enabled?");
        }
    }
    if ($newLayout) {
        $u = [':p_url' => "assets/bmr/inc/{$id}.php", ':p_ref' => $layout, ':p_id' => $id];
        eppTaskExec("UPDATE BCS_BMR_TEMPLATE SET TEMP_URL = :p_url, REF_URL = :p_ref WHERE ID = :p_id", $u);
    }
    oci_commit($sql___func___con);

    apiResponse(true, $old ? "Template updated." : "Template added to {$site}.", ['id' => $id, 'list' => eppBtpList()]);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveBmrTemplate: " . $e->getMessage());
    apiResponse(false, "Unable to save the template. Please try again.", null, 500);
}

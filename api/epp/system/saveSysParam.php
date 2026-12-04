<?php
/*
 * System Params: adds a parameter, or changes one.
 * Request:  POST { rid?, key, description, value, site, status }   (no rid = new row)
 * Response: the page data, as getSysParams.php gives it, plus { saved: rid }
 *
 * - key: only when adding; letters, digits and _ (kept as typed: the code matches it
 *   exactly). A key that already exists in another spelling (acct_rnd / ACCT_RND) is
 *   refused, so the code keeps finding it.
 * - site: a site code, or empty for every site.
 * - The same key + site + value twice is refused.
 */

require_once __DIR__ . "/sysParamsCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    $clean = fn($v) => trim(preg_replace('/\s+/u', ' ', (string)$v));

    $rid = trim((string)($data['rid'] ?? ''));
    $isNew = $rid === '';
    if (!$isNew && !preg_match(EPP_SYS_PARAM_ROWID, $rid)) {
        apiResponse(false, "This parameter no longer exists. Please reload.", null, 404);
    }

    $key = trim((string)($data['key'] ?? ''));
    $description = $clean($data['description'] ?? '');
    $value = $clean($data['value'] ?? '');
    $site = strtoupper(trim((string)($data['site'] ?? '')));
    $status = strtoupper(trim((string)($data['status'] ?? 'A')));

    /* ---------- the row being changed ---------- */
    $current = null;
    if (!$isNew) {
        $found = multiRec(
            "SELECT KEY, SITE_CODE FROM BCS_SYS_PARAMS WHERE ROWID = CHARTOROWID(:p_rid)",
            [':p_rid' => $rid]
        );
        if (empty($found)) {
            apiResponse(false, "This parameter no longer exists. Please reload.", null, 404);
        }
        $current = $found[0];
        $key = trim((string)$current['KEY']); // the key can't change
    }

    /* ---------- checks ---------- */
    $sizes = eppSysParamSizes();
    $keyMax = (int)($sizes['KEY'] ?? 0) ?: 15;
    $descMax = (int)($sizes['DESCRIPTION'] ?? 0) ?: 50;
    $valueMax = (int)($sizes['VALUE'] ?? 0) ?: 500;

    $errors = [];
    if ($isNew) {
        if ($key === '') {
            $errors['key'] = "Please enter the key.";
        } elseif (!preg_match(EPP_SYS_PARAM_KEY, $key)) {
            $errors['key'] = "Key can have only letters, digits and _, starting with a letter.";
        } elseif (mb_strlen($key) > $keyMax) {
            $errors['key'] = "Key can be at most {$keyMax} characters.";
        }
    }
    if ($description === '') {
        $errors['description'] = "Please enter the description.";
    } elseif (mb_strlen($description) > $descMax) {
        $errors['description'] = "Description can be at most {$descMax} characters.";
    }
    if ($value === '') {
        $errors['value'] = "Please enter the value.";
    } elseif (mb_strlen($value) > $valueMax) {
        $errors['value'] = "Value can be at most {$valueMax} characters.";
    }
    if (!isset(EPP_SYS_PARAM_STATUSES[$status])) {
        $errors['status'] = "Please select the status.";
    }
    // An active site, or the site the parameter already has.
    $currentSite = strtoupper(trim((string)($current['SITE_CODE'] ?? '')));
    if ($site !== '' && $site !== $currentSite && !in_array($site, array_column(eppSysParamSites(), 'value'), true)) {
        $errors['site'] = "Please select a valid site.";
    }

    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    // A key spelt differently from the existing one would never be read by the code.
    if ($isNew) {
        $spelling = multiRec(
            "SELECT DISTINCT TRIM(KEY) AS KEY FROM BCS_SYS_PARAMS
              WHERE UPPER(TRIM(KEY)) = UPPER(:p_key) AND TRIM(KEY) <> :p_key2",
            [':p_key' => $key, ':p_key2' => $key]
        );
        if (!empty($spelling)) {
            $existing = $spelling[0]['KEY'];
            apiResponse(false, "This key already exists as \"{$existing}\". Please use the same spelling.", null, 409, [
                'key' => "This key already exists as \"{$existing}\". Please use the same spelling.",
            ]);
        }
    }

    $sameBinds = [':p_key' => $key, ':p_site' => $site === '' ? null : $site, ':p_value' => $value];
    if (!$isNew) {
        $sameBinds[':p_rid'] = $rid;
    }
    $same = multiRec(
        "SELECT 1 AS OK FROM BCS_SYS_PARAMS
          WHERE TRIM(KEY) = :p_key
            AND NVL(TRIM(SITE_CODE), '~') = NVL(:p_site, '~')
            AND TRIM(VALUE) = :p_value"
            . ($isNew ? "" : " AND ROWID <> CHARTOROWID(:p_rid)")
            . " AND ROWNUM = 1",
        $sameBinds
    );
    if (!empty($same)) {
        $where = $site === '' ? "all sites" : $site;
        apiResponse(false, "{$key} already has this value for {$where}.", null, 409, [
            'value' => "{$key} already has this value for {$where}.",
        ]);
    }

    /* ---------- save ---------- */
    if ($isNew) {
        $binds = [
            ':p_descr' => $description, ':p_key' => $key, ':p_value' => $value,
            ':p_site' => $site === '' ? null : $site, ':p_status' => $status, ':p_new_rid' => '',
        ];
        eppSysParamExec(
            "INSERT INTO BCS_SYS_PARAMS (DESCRIPTION, KEY, VALUE, SITE_CODE, STATUS)
             VALUES (:p_descr, :p_key, :p_value, :p_site, :p_status)
             RETURNING ROWIDTOCHAR(ROWID) INTO :p_new_rid",
            $binds,
            [':p_new_rid']
        );
        $rid = (string)$binds[':p_new_rid'];
    } else {
        $binds = [
            ':p_descr' => $description, ':p_value' => $value, ':p_site' => $site === '' ? null : $site,
            ':p_status' => $status, ':p_rid' => $rid,
        ];
        $changed = eppSysParamExec(
            "UPDATE BCS_SYS_PARAMS
                SET DESCRIPTION = :p_descr, VALUE = :p_value, SITE_CODE = :p_site, STATUS = :p_status
              WHERE ROWID = CHARTOROWID(:p_rid)",
            $binds
        );
        if ($changed !== 1) {
            oci_rollback($sql___func___con);
            apiResponse(false, "This parameter no longer exists. Please reload.", null, 404);
        }
    }

    oci_commit($sql___func___con);

    apiResponse(true, $isNew ? "Parameter added successfully." : "Parameter updated successfully.",
        eppSysParamPageData() + ['saved' => $rid]);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveSysParam: " . $e->getMessage());
    apiResponse(false, "Unable to save. Please try again.", null, 500);
}

<?php
/*
 * Adds a row to a master, or changes a row's description.
 * Request:  POST { kind, tab, id?, code?, description }   (no id = new row)
 * Response: { id, [code,] description }
 *
 * Masters ("master"): the description is saved as typed (trimmed); the same description
 * twice in one master (ignoring case and spaces) is refused. Entries can only be added:
 * changing an existing one is refused.
 * Master Code ("code"): code and description are saved in capitals (as before); the code
 * is required when adding, must be new in that table, and can't be changed afterwards.
 */

require_once __DIR__ . "/eppMasterCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

/** 400 with the message under the field. */
function eppMasterFieldError(string $field, string $message, int $status = 400): void
{
    apiResponse(false, $message, null, $status, [$field => $message]);
}

try {
    $kind = eppMasterKind($data['kind'] ?? '');
    $table = eppMasterTable($kind, $empCode, $data['tab'] ?? '');
    $hasCode = $table['hasCode'];

    $id = trim((string)($data['id'] ?? ''));
    $isNew = $id === '';
    if (!$isNew && $kind === 'master') {
        apiResponse(false, "Master entries can't be changed once added.", null, 403);
    }
    $clean = fn($v) => trim(preg_replace('/\s+/u', ' ', (string)$v));
    $description = $clean($data['description'] ?? '');
    $code = $hasCode ? $clean($data['code'] ?? '') : '';
    if ($hasCode) {
        $description = mb_strtoupper($description);
        $code = mb_strtoupper($code);
    }

    /* ---------- checks ---------- */
    if ($hasCode && $isNew) {
        if ($code === '') {
            eppMasterFieldError('code', "Please enter the code.");
        }
        if ($table['codeMax'] && mb_strlen($code) > $table['codeMax']) {
            eppMasterFieldError('code', "Code can be at most {$table['codeMax']} characters.");
        }
    }
    if ($description === '') {
        eppMasterFieldError('description', "Please enter the description.");
    }
    if ($table['descMax'] && mb_strlen($description) > $table['descMax']) {
        eppMasterFieldError('description', "Description can be at most {$table['descMax']} characters.");
    }

    $tab = $table['tab'];
    $idCol = $table['idCol'];
    $descCol = $table['descCol'];
    $codeCol = $table['codeCol'];

    if ($hasCode) {
        if ($isNew) {
            $same = multiRec(
                "SELECT {$idCol} AS ID FROM {$tab} WHERE UPPER(TRIM({$codeCol})) = :p_code",
                [':p_code' => $code]
            );
            if (!empty($same)) {
                eppMasterFieldError('code', "Code \"{$code}\" is already in {$table['title']}.", 409);
            }
        }
    } else {
        $same = multiRec(
            "SELECT {$idCol} AS ID FROM {$tab}
              WHERE UPPER(TRIM({$descCol})) = UPPER(:p_descr)
                AND (:p_id IS NULL OR TO_CHAR({$idCol}) <> :p_id2)",
            [':p_descr' => $description, ':p_id' => $isNew ? null : $id, ':p_id2' => $id]
        );
        if (!empty($same)) {
            eppMasterFieldError('description', "\"{$description}\" is already in {$table['title']}.", 409);
        }
    }

    /* ---------- save ---------- */
    if (!$isNew) {
        // Only the description changes (a code stays as it was created).
        $binds = [':p_descr' => $description, ':p_id' => $id];
        $changed = eppMasterExec("UPDATE {$tab} SET {$descCol} = :p_descr WHERE TO_CHAR({$idCol}) = :p_id", $binds);
        if ($changed !== 1) {
            oci_rollback($sql___func___con);
            apiResponse(false, "This entry no longer exists. Please reload.", null, 404);
        }
        if ($hasCode) {
            $row = multiRec("SELECT {$codeCol} AS CODE FROM {$tab} WHERE TO_CHAR({$idCol}) = :p_id", [':p_id' => $id]);
            $code = (string)($row[0]['CODE'] ?? '');
        }
    } else {
        // The ID comes from the table (sequence trigger / identity), as in the old EPP.
        $cols = $hasCode ? "{$codeCol}, {$descCol}" : $descCol;
        $vals = $hasCode ? ":p_code, :p_descr" : ":p_descr";
        $binds = [':p_descr' => $description, ':p_new_id' => null];
        if ($hasCode) {
            $binds[':p_code'] = $code;
        }
        eppMasterExec(
            "INSERT INTO {$tab} ({$cols}) VALUES ({$vals}) RETURNING {$idCol} INTO :p_new_id",
            $binds,
            [':p_new_id']
        );
        $id = (string)$binds[':p_new_id'];
    }

    oci_commit($sql___func___con);

    $saved = ["id" => $id];
    if ($hasCode) {
        $saved["code"] = $code;
    }
    $saved["description"] = $description;
    apiResponse(true, "Saved successfully.", $saved);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveEppMasterRow: " . $e->getMessage());
    apiResponse(false, "Unable to save. Please try again.", null, 500);
}

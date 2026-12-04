<?php
/*
 * Target Capturing: adds a regional target, or changes one.
 * Request:  POST { id?, values: {COL: value} }   (no id = new row; its ID comes from the trigger)
 * Response: the page data (as getR4Targets.php) plus { saved: id }
 *
 * State, description, MIS flag and target value are required; a state can have one row only.
 * Numbers must fit the column (digits / decimals); the period code is 6 digits (e.g. 201707);
 * the month 1 - 12. Text is saved in capitals.
 */

require_once __DIR__ . "/r4TargetCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    $id = trim((string)($data['id'] ?? ''));
    $isNew = $id === '';
    if (!$isNew && !ctype_digit($id)) {
        apiResponse(false, "This target no longer exists. Please reload.", null, 404);
    }
    $input = is_array($data['values'] ?? null) ? $data['values'] : [];
    $fields = eppR4Fields();

    $current = null;
    if (!$isNew) {
        $found = multiRec("SELECT STATE_CODE FROM BCS_R4_TGT WHERE ID = TO_NUMBER(:p_id)", [':p_id' => $id]);
        if (empty($found)) {
            apiResponse(false, "This target no longer exists. Please reload.", null, 404);
        }
        $current = $found[0];
    }

    /* ---------- checks ---------- */
    $states = array_column(eppR4States(), 'value');
    $errors = [];
    $values = [];
    foreach ($fields as $f) {
        $name = $f['name'];
        $value = mb_strtoupper(trim(preg_replace('/\s+/u', ' ', (string)($input[$name] ?? ''))));
        $what = strtolower($f['label']);

        if ($value === '') {
            if ($f['required']) {
                $errors[$name] = ($f['type'] === 'select' ? "Please select the " : "Please enter the ") . "{$what}.";
            }
            $values[$name] = null;
            continue;
        }

        if ($f['type'] === 'number') {
            if (!preg_match('/^\d*\.?\d*$/', $value) || !preg_match('/\d/', $value)) {
                $errors[$name] = "{$f['label']} must be a number.";
            } else {
                [$whole, $frac] = array_pad(explode('.', $value, 2), 2, '');
                if (strlen(ltrim($whole, '0')) > $f['digits']) {
                    $errors[$name] = "{$f['label']} can have at most {$f['digits']} digits"
                        . ($f['scale'] ? " before the point." : ".");
                } elseif (strlen(rtrim($frac, '0')) > $f['scale']) {
                    $errors[$name] = $f['scale']
                        ? "{$f['label']} can have at most {$f['scale']} decimals."
                        : "{$f['label']} must be a whole number.";
                } elseif ($name === 'MTH' && ((int)$value < 1 || (int)$value > 12)) {
                    $errors[$name] = "Month must be between 1 and 12.";
                }
            }
        } elseif ($f['type'] === 'select') {
            // An active state, or the one the row already has.
            if (!in_array($value, $states, true) && $value !== trim((string)($current['STATE_CODE'] ?? ''))) {
                $errors[$name] = "Please select a valid state.";
            }
        } else {
            if ($f['max'] && mb_strlen($value) > $f['max']) {
                $errors[$name] = "{$f['label']} can be at most {$f['max']} characters.";
            } elseif ($name === 'PRD_CODE' && !preg_match('/^\d{6}$/', $value)) {
                $errors[$name] = "Period code is 6 digits (year and month, e.g. 201707).";
            }
        }
        $values[$name] = $value;
    }

    // One row per state.
    if (empty($errors['STATE_CODE']) && $values['STATE_CODE'] !== null) {
        $same = multiRec(
            "SELECT 1 AS OK FROM BCS_R4_TGT WHERE TRIM(STATE_CODE) = :p_state"
                . ($isNew ? "" : " AND ID <> TO_NUMBER(:p_id)") . " AND ROWNUM = 1",
            $isNew ? [':p_state' => $values['STATE_CODE']] : [':p_state' => $values['STATE_CODE'], ':p_id' => $id]
        );
        if (!empty($same)) {
            $errors['STATE_CODE'] = "This state already has a target.";
        }
    }

    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    /* ---------- save ---------- */
    $binds = [':p_chg_by' => mb_substr($empCode, 0, 10)];
    $set = [];
    $i = 0;
    foreach ($values as $col => $value) {
        $bind = ':p_v' . $i++;
        $binds[$bind] = $value;
        $set[$col] = $bind;
    }

    if ($isNew) {
        $binds[':p_new_id'] = '';
        eppR4Exec(
            "INSERT INTO BCS_R4_TGT (" . implode(', ', array_keys($set)) . ", CHG_ON, CHG_BY)
             VALUES (" . implode(', ', array_values($set)) . ", SYSDATE, :p_chg_by)
             RETURNING TO_CHAR(ID) INTO :p_new_id",
            $binds,
            [':p_new_id']
        );
        $id = (string)$binds[':p_new_id'];
    } else {
        $binds[':p_id'] = $id;
        $assign = array_map(fn($col, $bind) => "{$col} = {$bind}", array_keys($set), array_values($set));
        $changed = eppR4Exec(
            "UPDATE BCS_R4_TGT SET " . implode(', ', $assign) . ", CHG_ON = SYSDATE, CHG_BY = :p_chg_by
              WHERE ID = TO_NUMBER(:p_id)",
            $binds
        );
        if ($changed !== 1) {
            oci_rollback($sql___func___con);
            apiResponse(false, "This target no longer exists. Please reload.", null, 404);
        }
    }

    oci_commit($sql___func___con);

    apiResponse(true, $isNew ? "Target added successfully." : "Target updated successfully.",
        eppR4PageData() + ['saved' => $id]);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveR4Target: " . $e->getMessage());
    apiResponse(false, "Unable to save. Please try again.", null, 500);
}

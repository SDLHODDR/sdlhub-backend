<?php
/*
 * Code table screens (State, Station, ..., Companies, Sites): adds a record, or changes one.
 * Request:  POST { kind, isNew, code, values: {FIELD: value} }   (kind as codeTableCommon.php)
 * Response: { record, list }
 *
 * New: the code is required, saved in capitals (letters, digits, - and _), and must not
 * exist yet; with an automatic key (Dist Order) the record gets MAX + 1 instead. Change: the code is the record's code exactly as listed and doesn't change.
 * Text is saved in capitals with single spaces (as before; keepCase fields as typed); a select
 * must hold one of its options (or the value the record already has); a number must be whole
 * and fit the column; a pin code is digits only, an email one valid address. Read-only fields
 * are never saved.
 */

require_once __DIR__ . "/codeTableCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    $cfg = eppCtKind($data['kind'] ?? '', $empCode);
    $isNew = !empty($data['isNew']);
    $input = is_array($data['values'] ?? null) ? $data['values'] : [];
    $tidy = fn($v) => trim(preg_replace('/\s+/u', ' ', (string)($v ?? '')));
    $clean = fn($v) => mb_strtoupper($tidy($v));

    $errors = [];
    $current = null;

    /* ---------- the code ---------- */
    if ($isNew && $cfg['autoKey']) {
        $code = ''; // given by the table on insert
    } elseif ($isNew) {
        $code = $clean($data['code'] ?? '');
        if ($code === '') {
            $errors['code'] = "Please enter the " . strtolower($cfg['keyLabel']) . ".";
        } elseif (!preg_match('/^[A-Z0-9_\-]+$/', $code)) {
            $errors['code'] = "{$cfg['keyLabel']} can have only letters, digits, - and _.";
        } elseif ($cfg['keyMax'] && mb_strlen($code) > $cfg['keyMax']) {
            $errors['code'] = "{$cfg['keyLabel']} can be at most {$cfg['keyMax']} characters.";
        } else {
            $same = multiRec(
                "SELECT {$cfg['key']} AS CODE FROM {$cfg['table']} WHERE UPPER(TRIM({$cfg['key']})) = :p_code",
                [':p_code' => $code]
            );
            if (!empty($same)) {
                $errors['code'] = "{$cfg['keyLabel']} {$code} already exists.";
            }
        }
    } else {
        $code = (string)($data['code'] ?? '');
        $current = $code === '' ? null : eppCtGet($cfg, $code);
        if (!$current) {
            apiResponse(false, "This record no longer exists. Please reload.", null, 404);
        }
    }

    /* ---------- the fields ---------- */
    $options = eppCtOptions($cfg);
    $values = [];
    foreach ($cfg['fields'] as $f) {
        if (!empty($f['readonly'])) {
            continue;
        }
        $col = $f['col'];
        $name = strtolower($f['label']);
        $value = !empty($f['keepCase']) ? $tidy($input[$col] ?? '') : $clean($input[$col] ?? '');

        if ($value === '') {
            if ($f['required']) {
                $errors[$col] = ($f['type'] === 'select' ? "Please select the " : "Please enter the ") . "{$name}.";
            }
            $values[$col] = null;
            continue;
        }

        if ($f['type'] === 'number') {
            if (!ctype_digit($value)) {
                $errors[$col] = "{$f['label']} must be a whole number.";
            } elseif (strlen(ltrim($value, '0')) > $f['digits']) {
                $errors[$col] = "{$f['label']} can have at most {$f['digits']} digits.";
            }
        } elseif ($f['type'] === 'decimal') {
            if (!preg_match('/^\d*\.?\d*$/', $value) || !preg_match('/\d/', $value)) {
                $errors[$col] = "{$f['label']} must be a number.";
            } else {
                [$whole, $frac] = array_pad(explode('.', $value, 2), 2, '');
                if (strlen(ltrim($whole, '0')) > $f['digits']) {
                    $errors[$col] = "{$f['label']} can have at most {$f['digits']} digits before the point.";
                } elseif (strlen(rtrim($frac, '0')) > $f['scale']) {
                    $errors[$col] = "{$f['label']} can have at most {$f['scale']} decimals.";
                }
            }
        } elseif ($f['type'] === 'select') {
            $allowed = array_column($options[$f['options']] ?? [], 'value');
            if (!in_array($value, $allowed, true) && $value !== ($current['values'][$col] ?? null)) {
                $errors[$col] = "Please select a valid " . $name . ".";
            }
        } elseif ($f['max'] && mb_strlen($value) > $f['max']) {
            $errors[$col] = "{$f['label']} can be at most {$f['max']} characters.";
        } elseif (($f['format'] ?? '') === 'pin' && !ctype_digit($value)) {
            $errors[$col] = "{$f['label']} can have only digits.";
        } elseif (($f['format'] ?? '') === 'email' && !filter_var($value, FILTER_VALIDATE_EMAIL)) {
            $errors[$col] = "Please enter a valid email address.";
        }
        // A unique field (e.g. the transaction type) can't repeat another record's value.
        if (!empty($f['unique']) && empty($errors[$col])) {
            $other = multiRec(
                "SELECT 1 AS OK FROM {$cfg['table']}
                  WHERE UPPER(TRIM({$col})) = :p_val"
                    . ($isNew ? "" : " AND TO_CHAR({$cfg['key']}) <> :p_self") . " AND ROWNUM = 1",
                $isNew ? [':p_val' => $value] : [':p_val' => $value, ':p_self' => $code]
            );
            if (!empty($other)) {
                $errors[$col] = "{$f['label']} {$value} already exists.";
            }
        }
        $values[$col] = $value;
    }

    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    /* ---------- save ---------- */
    $binds = [':p_code' => $code];
    $set = [];
    $i = 0;
    foreach ($values as $col => $value) {
        $bind = ':p_v' . $i++;
        $binds[$bind] = $value;
        $set[$col] = $bind;
    }
    $chgBy = $cfg['chgByMax'] ? mb_substr($empCode, 0, $cfg['chgByMax']) : $empCode;

    if ($isNew) {
        if ($cfg['autoKey']) {
            // Next number, with the table locked until commit (a table trigger may still set its own:
            // the ID actually saved comes back through RETURNING).
            $noBinds = [];
            eppCtExec("LOCK TABLE {$cfg['table']} IN EXCLUSIVE MODE", $noBinds);
            $next = multiRec("SELECT NVL(MAX({$cfg['key']}), 0) + 1 AS NEW_ID FROM {$cfg['table']}");
            $binds[':p_code'] = (string)$next[0]['NEW_ID'];
        }
        $cols = array_merge([$cfg['key']], array_keys($set));
        $vals = array_merge([':p_code'], array_values($set));
        foreach ($cfg['insertFromCode'] as $col) {
            if (!isset($set[$col])) {
                $cols[] = $col;
                $vals[] = ':p_code';
            }
        }
        foreach (array_keys($cfg['insertFixed']) as $n => $col) {
            $cols[] = $col;
            $vals[] = ":p_f{$n}";
            $binds[":p_f{$n}"] = $cfg['insertFixed'][$col];
        }
        if ($cfg['insertSite']) {
            $site = (string)($_SESSION['epp_context']['site'] ?? '');
            if ($site === '') {
                apiResponse(false, "Please choose the EPP site first.", null, 400);
            }
            foreach ($cfg['insertSite'] as $n => $col) {
                if (!isset($set[$col])) {
                    $cols[] = $col;
                    $vals[] = ':p_site';
                    $binds[':p_site'] = $site;
                }
            }
        }
        foreach ($cfg['insertSysdate'] as $col) {
            if (!isset($set[$col])) {
                $cols[] = $col;
                $vals[] = 'SYSDATE';
            }
        }
        if ($cfg['hasStatus']) {
            $cols[] = 'STATUS';
            $vals[] = ':p_status';
            $binds[':p_status'] = $cfg['newStatus'];
        }
        if ($cfg['hasChg']) {
            array_push($cols, $cfg['chgOn'], $cfg['chgBy']);
            array_push($vals, 'SYSDATE', ':p_chg_by');
            $binds[':p_chg_by'] = $chgBy;
        }
        $binds[':p_saved'] = '';
        eppCtExec(
            "INSERT INTO {$cfg['table']} (" . implode(', ', $cols) . ") VALUES (" . implode(', ', $vals) . ")
             RETURNING TO_CHAR({$cfg['key']}) INTO :p_saved",
            $binds,
            [':p_saved']
        );
        $code = (string)$binds[':p_saved'];
    } else {
        $assign = array_map(fn($col, $bind) => "{$col} = {$bind}", array_keys($set), array_values($set));
        if ($cfg['hasChg']) {
            array_push($assign, "{$cfg['chgOn']} = SYSDATE", "{$cfg['chgBy']} = :p_chg_by");
            $binds[':p_chg_by'] = $chgBy;
        }
        $changed = eppCtExec(
            "UPDATE {$cfg['table']} SET " . implode(', ', $assign) . " WHERE "
                . ($cfg['autoKey'] ? "TO_CHAR({$cfg['key']}) = :p_code" : "{$cfg['key']} = :p_code"),
            $binds
        );
        if ($changed !== 1) {
            oci_rollback($sql___func___con);
            apiResponse(false, "This record no longer exists. Please reload.", null, 404);
        }
    }

    oci_commit($sql___func___con);

    apiResponse(true, $isNew ? "{$cfg['title']} added successfully." : "{$cfg['title']} updated successfully.", [
        'record' => eppCtGet($cfg, $code),
        'list'   => eppCtList($cfg),
    ]);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveCodeTableRow: " . $e->getMessage());
    if (str_contains($e->getMessage(), 'ORA-00001')) {
        apiResponse(false, "This code already exists.", null, 409, ['code' => "This code already exists."]);
    }
    if (str_contains($e->getMessage(), 'ORA-02291')) {
        apiResponse(false, "A selected value no longer exists. Please reload and pick again.", null, 409);
    }
    apiResponse(false, "Unable to save. Please try again.", null, 500);
}

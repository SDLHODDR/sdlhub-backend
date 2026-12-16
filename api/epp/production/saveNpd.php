<?php
/*
 * NPD: adds or changes a product, a stage or an activity.
 * Request:  POST { kind: "setup",    id?, label, finent, descr, start, end, owner, viewers: [] }
 *           POST { kind: "stage",    id, stageId?, seq, label, descr, start, end, owner, viewers: [] }
 *           POST { kind: "activity", id, stageId, activityId?, seq, label, descr, start, end, owners: [], stageDep, activityDep }
 *           (dates YYYY-MM-DD, people as employee codes)
 * Response: { id, itemId, record, list (setup only) }
 *
 * Dates: a stage lies within the product's dates and an activity within its stage's; the product's are fixed once it has a
 * stage, a stage's once it has an activity (or another depends on it). Sequences are unique within the product / stage.
 * In a published NPD new stages and activities are published too, and new activity owners get their task.
 */

require_once __DIR__ . "/npdCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppNpdAccess($empCode);
    $in = fn($k) => is_scalar($data[$k] ?? null) ? trim((string)$data[$k]) : '';
    $kind = $in('kind');
    if (!in_array($kind, ['setup', 'stage', 'activity'], true)) {
        apiResponse(false, "Invalid request.", null, 400);
    }
    $id = $in('id');
    $record = $kind === 'setup' && $id === '' ? null : eppNpdNeed($id, $empCode);
    $errors = [];
    $by = mb_substr(mb_strtoupper(trim($empCode)), 0, 10);

    /* ---- what all three have: label, description, dates ---- */
    [$table, $labelCol, $descrCol] = [
        'setup'    => ['BCS_NPD_SETUP', 'PROD_LABEL', 'PROD_DESCR'],
        'stage'    => ['BCS_NPD_STAGES', 'STAG_LABEL', 'STAG_DESC'],
        'activity' => ['BCS_NPD_ACTVT', 'ACTVT_LABEL', 'ACTVT_DESC'],
    ][$kind];
    $what = ['setup' => 'product', 'stage' => 'stage', 'activity' => 'activity'][$kind];

    // The stage / activity being changed, and its stage.
    $stage = null;
    $item = $kind === 'setup' ? $record : null;
    if ($kind !== 'setup') {
        $find = fn($list, $key) => array_values(array_filter($list, fn($x) => $x['id'] === $key))[0] ?? null;
        $stageId = $in('stageId');
        $stage = $stageId !== '' ? $find($record['stages'], $stageId) : null;
        if (($stageId !== '' || $kind === 'activity') && !$stage) {
            apiResponse(false, "This stage wasn't found. Please reload the page.", null, 404);
        }
        $item = $stage;
        if ($kind === 'activity') {
            $actId = $in('activityId');
            $item = $actId !== '' ? $find($stage['activities'], $actId) : null;
            if ($actId !== '' && !$item) {
                apiResponse(false, "This activity wasn't found. Please reload the page.", null, 404);
            }
        }
    }
    if ($record && $record['status'] === 'C') {
        apiResponse(false, "This NPD is closed.", null, 409);
    }

    $label = eppItemText($in('label'));
    $descr = mb_strtoupper(trim(str_replace("\r\n", "\n", $in('descr'))));
    foreach (['label' => [$label, $labelCol, 100], 'descr' => [$descr, $descrCol, 500]] as $k => [$v, $col, $limit]) {
        $max = eppNpdMax($table, $col, $limit);
        if ($v === '') {
            $errors[$k] = "Please enter the {$what} " . ($k === 'label' ? 'label' : 'description') . ".";
        } elseif (mb_strlen($v) > $max) {
            $errors[$k] = "At most {$max} characters.";
        }
    }

    $start = eppNpdDate($in('start'));
    $end = eppNpdDate($in('end'));
    if ($item && ($kind === 'setup' || $kind === 'stage') && $item['datesLocked']) {
        // Fixed: whatever was sent, the saved dates stay.
        [$start, $end] = [$item['start'], $item['end']];
    } else {
        if ($start === '') {
            $errors['start'] = "Please select the expected start date.";
        }
        if ($end === '') {
            $errors['end'] = "Please select the expected end date.";
        } elseif ($start !== '' && $end < $start) {
            $errors['end'] = "The end date can't be before the start date.";
        }
        $within = $kind === 'stage' ? $record : ($kind === 'activity' ? $stage : null);
        if ($within) {
            $of = $kind === 'stage' ? 'product' : 'stage';
            foreach (['start' => $start, 'end' => $end] as $k => $d) {
                if ($d !== '' && !isset($errors[$k]) && ($d < $within['start'] || $d > $within['end'])) {
                    $errors[$k] = "Must be within the {$of}'s dates, " . eppNpdShow($within['start']) . " to " . eppNpdShow($within['end']) . ".";
                }
            }
        }
    }

    /* ---- people: active employees, or those already saved ---- */
    $active = array_flip(array_column(eppNpdEmployees(), 'value'));
    $people = function (array $codes, array $saved, string $key, string $table, string $col) use ($active, &$errors): string {
        foreach ($codes as $c) {
            if (!isset($active[$c]) && !in_array($c, $saved, true)) {
                $errors[$key] = "{$c} isn't an active employee.";
            }
        }
        $text = implode(', ', $codes);
        $max = eppNpdSizes()[$table][$col] ?? 4000;
        if (strlen($text) > $max) {
            $errors[$key] = "Too many people: at most " . intdiv($max + 2, 7) . " fit.";
        }
        return $text;
    };

    $b = [':p_label' => $label, ':p_descr' => $descr, ':p_start' => $start, ':p_end' => $end, ':p_by' => $by];
    $set = "EXP_START_DATE = TO_DATE(:p_start, 'YYYY-MM-DD'), EXP_END_DATE = TO_DATE(:p_end, 'YYYY-MM-DD'), CHG_ON = SYSDATE, CHG_BY = :p_by";
    $dates = "TO_DATE(:p_start, 'YYYY-MM-DD'), TO_DATE(:p_end, 'YYYY-MM-DD'), SYSDATE, :p_by";
    $newOwners = [];

    if ($kind === 'setup') {
        $owner = $in('owner');
        $viewers = eppNpdCodes($data['viewers'] ?? []);
        if ($owner === '') {
            $errors['owner'] = "Please select the NPD owner.";
        } else {
            $people([$owner], $item ? [$item['owner']] : [], 'owner', $table, 'NPD_OWNER');
        }
        if (!$viewers) {
            $errors['viewers'] = "Please select the NPD viewers.";
        }
        $viewText = $people($viewers, $item['viewers'] ?? [], 'viewers', $table, 'NPD_VIEWERS');
        $finent = $in('finent');
        if ($finent === '') {
            $errors['finent'] = "Please select the financial entity.";
        } elseif ($finent !== ($item['finent'] ?? '') && !in_array($finent, array_column(eppNpdFinents(), 'value'), true)) {
            $errors['finent'] = "Please select the financial entity of the chosen company.";
        }
        $b += [':p_fin' => $finent, ':p_owner' => $owner, ':p_view' => $viewText];
    } else {
        $seq = $in('seq');
        $others = array_filter($kind === 'stage' ? $record['stages'] : $stage['activities'], fn($x) => $x['id'] !== ($item['id'] ?? ''));
        if (!preg_match('/^\d{1,3}$/', $seq) || (int)$seq < 1) {
            $errors['seq'] = "Please enter a sequence from 1 to 999.";
        } elseif (in_array((int)$seq, array_map(fn($x) => (int)$x['seq'], $others), true)) {
            $errors['seq'] = "Sequence " . (int)$seq . " is already used; please enter another.";
        }
        $b += [':p_seq' => (string)(int)$seq];
        if ($kind === 'stage') {
            $owner = $in('owner');
            if ($owner !== '') {
                $people([$owner], $item ? [$item['owner']] : [], 'owner', $table, 'STAG_OWNER');
            }
            $b += [':p_owner' => $owner, ':p_view' => $people(eppNpdCodes($data['viewers'] ?? []), $item['viewers'] ?? [], 'viewers', $table, 'STAG_VIEWERS')];
        } else {
            $owners = eppNpdCodes($data['owners'] ?? []);
            if (!$owners) {
                $errors['owners'] = "Please select the activity owner.";
            }
            $newOwners = $record['status'] === 'T' ? array_diff($owners, $item['owners'] ?? []) : [];
            $b += [':p_owner' => $people($owners, $item['owners'] ?? [], 'owners', $table, 'ACTVT_OWNER')];

            // Depends on an activity of the product: both or neither, and never in a circle.
            $sDep = $in('stageDep');
            $aDep = $in('activityDep');
            if ($sDep !== '' || $aDep !== '') {
                $depOf = [];
                $stageOf = [];
                foreach ($record['stages'] as $s) {
                    foreach ($s['activities'] as $a) {
                        $depOf[$a['id']] = $a['activityDep'];
                        $stageOf[$a['id']] = $s['id'];
                    }
                }
                if ($sDep === '') {
                    $errors['stageDep'] = "Please select the stage of the activity it depends on.";
                } elseif ($aDep === '') {
                    $errors['activityDep'] = "Please select the activity it depends on.";
                } elseif (($stageOf[$aDep] ?? '') !== $sDep) {
                    $errors['activityDep'] = "Please select an activity of that stage.";
                } elseif ($item) {
                    for ($x = $aDep, $i = 0; $x !== '' && $i < 1000; $x = $depOf[$x] ?? '', $i++) {
                        if ($x === $item['id']) {
                            $errors['activityDep'] = $aDep === $item['id']
                                ? "An activity can't depend on itself."
                                : "That activity already depends on this one.";
                            break;
                        }
                    }
                }
            }
            $b += [':p_sdep' => $sDep, ':p_adep' => $aDep];
        }
    }
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    /* ---- save ---- */
    $out = [];
    if ($item) {
        $b[':p_id'] = $item['id'];
        $cols = [
            'setup'    => "PROD_LABEL = :p_label, PROD_DESCR = :p_descr, FINENT = :p_fin, NPD_OWNER = :p_owner, NPD_VIEWERS = :p_view",
            'stage'    => "STAG_SEQ = :p_seq, STAG_LABEL = :p_label, STAG_DESC = :p_descr, STAG_OWNER = :p_owner, STAG_VIEWERS = :p_view",
            'activity' => "ACTVT_SEQ = :p_seq, ACTVT_LABEL = :p_label, ACTVT_DESC = :p_descr, ACTVT_OWNER = :p_owner,
                           STG_DPND = TO_NUMBER(:p_sdep), STG_ACTVT_DPND = TO_NUMBER(:p_adep)",
        ][$kind];
        if (eppTaskExec("UPDATE {$table} SET {$cols}, {$set} WHERE ID = TO_NUMBER(:p_id)", $b) !== 1) {
            throw new RuntimeException("{$table} {$item['id']} wasn't updated.");
        }
        $itemId = $item['id'];
    } else {
        $b[':p_new'] = '';
        $out = [':p_new'];
        $status = $record['status'] ?? 'N'; // added to a published NPD: published too
        if ($kind === 'setup') {
            $sql = "INSERT INTO BCS_NPD_SETUP (PROD_LABEL, PROD_DESCR, FINENT, NPD_OWNER, NPD_VIEWERS, STATUS, EXP_START_DATE, EXP_END_DATE, CHG_ON, CHG_BY)
                    VALUES (:p_label, :p_descr, :p_fin, :p_owner, :p_view, 'N', {$dates})";
        } else {
            $b += [':p_npd' => $record['id'], ':p_status' => $status];
            if ($kind === 'stage') {
                $sql = "INSERT INTO BCS_NPD_STAGES (NPD_ID, STAG_SEQ, STAG_LABEL, STAG_DESC, STAG_OWNER, STAG_VIEWERS, STATUS, EXP_START_DATE, EXP_END_DATE, CHG_ON, CHG_BY)
                        VALUES (TO_NUMBER(:p_npd), :p_seq, :p_label, :p_descr, :p_owner, :p_view, :p_status, {$dates})";
            } else {
                $b[':p_stage'] = $stage['id'];
                $sql = "INSERT INTO BCS_NPD_ACTVT (NPD_ID, STG_ID, ACTVT_SEQ, ACTVT_LABEL, ACTVT_DESC, ACTVT_OWNER, STG_DPND, STG_ACTVT_DPND, STATUS, EXP_START_DATE, EXP_END_DATE, CHG_ON, CHG_BY)
                        VALUES (TO_NUMBER(:p_npd), TO_NUMBER(:p_stage), :p_seq, :p_label, :p_descr, :p_owner, TO_NUMBER(:p_sdep), TO_NUMBER(:p_adep), :p_status, {$dates})";
            }
        }
        eppTaskExec("{$sql} RETURNING TO_CHAR(ID) INTO :p_new", $b, $out);
        $itemId = trim((string)$b[':p_new']);
        if ($itemId === '') {
            throw new RuntimeException("No ID for the new row of {$table}; is its trigger enabled?");
        }
    }
    $tasks = 0;
    foreach ($newOwners as $o) {
        $tasks += eppNpdRaise($record['id'], $record['label'], $o, $empCode) ? 1 : 0;
    }
    eppNpdCommit();

    $npdId = $record['id'] ?? $itemId;
    $msg = ucfirst($what) . ($item ? ' updated.' : ' added.') . ($tasks ? " {$tasks} new owner" . ($tasks > 1 ? 's' : '') . " got a task." : '');
    apiResponse(true, $msg, ['id' => $npdId, 'itemId' => $itemId, 'record' => eppNpdRecord($npdId, $empCode, true)]
        + ($kind === 'setup' ? ['list' => eppNpdList()] : []));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveNpd: " . $e->getMessage());
    apiResponse(false, "Unable to save. Please try again.", null, 500);
}

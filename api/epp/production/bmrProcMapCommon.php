<?php
/*
 * EPP > Production > Masters > BMR Machine Process Map (old bmr_machine_process_edit.php / bmr_machine_process_sv.php):
 * the machine types each BMR process can run on. A work order offers a process the machines of these types only.
 *
 *   BCS_BMR_PROC_MACH_MAP  ID (set by the database), BPROC_ID (BCS_BMR_PROCESSES), BMTYP_ID (BCS_BMR_MACHINE_TYPES),
 *                          CHG_ON, CHG_BY. One row per process and machine type, the same for every company.
 *
 * As before: the types of one process are saved together; no authorization. Not carried over: each save deleted and
 * re-added every row of the process; only the types added or removed are written now, so the others keep who set them
 * and when.
 */

require_once __DIR__ . "/../item/itemCommon.php"; // eppItemAccess, eppItemExec, with eppHead + eppTaskFlow

const EPP_BPM_PROC = 'bmr_machine_process_edit.php';
const EPP_BPM_SCREEN = 'BMR Machine Process Map';

function eppBpmAccess(string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, EPP_BPM_PROC, EPP_BPM_SCREEN, null, $needEdit);
}

/** Machine types: [{value: BMTYP_ID, label}]. */
function eppBpmTypes(): array
{
    return array_map(fn($r) => [
        'value' => trim((string)$r['BMTYP_ID']),
        'label' => trim((string)$r['BMTYP_DESC']),
    ], multiRec("SELECT BMTYP_ID, BMTYP_DESC FROM BCS_BMR_MACHINE_TYPES ORDER BY BMTYP_DESC") ?: []);
}

/** Every process, mapped or not: [{ code: BPROC_ID, label, changedOn, changedBy, changedKey (latest; the key sorts), types: [{ id, name, changedOn, changedBy }] }]. */
function eppBpmList(): array
{
    $types = [];
    $last = [];
    // Latest first, to find each process's last change; its types are sorted by name below.
    foreach (multiRec(
        "SELECT M.BPROC_ID, M.BMTYP_ID, T.BMTYP_DESC, TO_CHAR(M.CHG_ON, 'DD-Mon-YYYY HH:MI AM') AS CHG_ON_TXT,
                TO_CHAR(M.CHG_ON, 'YYYYMMDDHH24MISS') AS CHG_KEY,
                NVL(GET_EMP_NAME(M.CHG_BY), M.CHG_BY) AS BY_NAME
           FROM BCS_BMR_PROC_MACH_MAP M
           JOIN BCS_BMR_MACHINE_TYPES T ON T.BMTYP_ID = M.BMTYP_ID
          ORDER BY M.CHG_ON DESC NULLS LAST, M.ID DESC"
    ) ?: [] as $r) {
        $proc = trim((string)$r['BPROC_ID']);
        $row = [
            'id'        => trim((string)$r['BMTYP_ID']),
            'name'      => trim((string)$r['BMTYP_DESC']),
            'changedOn' => trim((string)($r['CHG_ON_TXT'] ?? '')),
            'changedBy' => trim((string)($r['BY_NAME'] ?? '')),
        ];
        $last[$proc] ??= [
            'changedOn' => $row['changedOn'], 'changedBy' => $row['changedBy'], 'changedKey' => trim((string)($r['CHG_KEY'] ?? '')),
        ];
        $types[$proc][$row['id']] ??= $row; // a type mapped twice shows once
    }

    return array_map(function ($r) use ($types, $last) {
        $proc = trim((string)$r['BPROC_ID']);
        $own = array_values($types[$proc] ?? []);
        usort($own, fn($a, $b) => strcasecmp($a['name'], $b['name']));
        return ['code' => $proc, 'label' => trim((string)$r['BPROC_DESC'])]
            + ($last[$proc] ?? ['changedOn' => '', 'changedBy' => '', 'changedKey' => ''])
            + ['types' => $own];
    }, multiRec("SELECT BPROC_ID, BPROC_DESC FROM BCS_BMR_PROCESSES ORDER BY BPROC_DESC") ?: []);
}

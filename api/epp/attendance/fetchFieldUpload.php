<?php
/*
 * Field Upload: bring the month's field attendance from TeamSDL (old "Get Data":
 * sfm_exp_voucher_sv.php?getDataAttd -> teamsdl.in salary_exp_sv.php?getAttdEPP).
 * Request:  POST { prd, divsn }
 * Response: { message, data: { fetched, added, updated, skipped } }
 *
 * The division's pending (P) rows of the month in TeamSDL (SFM_EPP_ATTD, with the employee
 * code from SFM_EMPLOYEE_INFO) are added to / updated in EPP's BCS_SFM_ATTD (status N), and
 * once that is saved they are removed from TeamSDL, as before.
 * Changed from the old page: TeamSDL is read directly (db_teamsdl) instead of through the
 * teamsdl.in page, which removed the rows before EPP had saved them (a failed save lost them);
 * now only the rows EPP saved are removed, after the save. Rows without an employee code are
 * left in TeamSDL (the old page saved them with no code).
 */

require_once __DIR__ . "/fieldUploadCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}
eppAttAccess($empCode, 'fieldupload');
[$prd, $divsn, $fr, $to] = eppFuFilters($data);
$by = mb_substr(mb_strtoupper($empCode), 0, 10);

$team = db_teamsdl();
if (!$team) {
    apiResponse(false, "Unable to reach TeamSDL. Please try again.", null, 502);
}

/** Runs a statement on the TeamSDL connection (no commit); returns rows for a SELECT. */
function eppFuTeam($con, string $sql, array $binds, bool $select)
{
    $stmt = oci_parse($con, $sql);
    foreach ($binds as $k => $v) {
        oci_bind_by_name($stmt, $k, $binds[$k]);
    }
    if (!@oci_execute($stmt, OCI_NO_AUTO_COMMIT)) {
        $m = oci_error($stmt)['message'] ?? 'TeamSDL query failed';
        oci_free_statement($stmt);
        throw new RuntimeException($m);
    }
    if (!$select) {
        $n = oci_num_rows($stmt);
        oci_free_statement($stmt);
        return $n;
    }
    $rows = [];
    while ($r = oci_fetch_assoc($stmt)) {
        $rows[] = $r;
    }
    oci_free_statement($stmt);
    return $rows;
}

try {
    $src = eppFuTeam(
        $team,
        "SELECT A.ID, TRIM(I.EMP_CODE) AS EMP_CODE, TO_CHAR(A.ATTD_DATE, 'YYYY-MM-DD') AS DT, A.IN_TIME, A.OUT_TIME
           FROM SFM_EPP_ATTD A LEFT JOIN SFM_EMPLOYEE_INFO I ON I.ID = A.EMP_ID
          WHERE A.STATUS = 'P' AND A.DIVSN_ID = TO_NUMBER(:p_div)
            AND A.ATTD_DATE BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')
          ORDER BY A.ID
          FOR UPDATE OF A.STATUS",
        [':p_div' => $divsn, ':p_fr' => $fr, ':p_to' => $to],
        true
    );

    $added = 0;
    $updated = 0;
    $saved = [];
    foreach ($src as $r) {
        $emp = (string)($r['EMP_CODE'] ?? '');
        if ($emp === '' || $r['DT'] === null) {
            continue;
        }
        $b = [
            ':p_emp' => mb_substr($emp, 0, 10), ':p_div' => $divsn, ':p_dt' => $r['DT'],
            ':p_in' => mb_substr(trim((string)($r['IN_TIME'] ?? '')), 0, 10),
            ':p_out' => mb_substr(trim((string)($r['OUT_TIME'] ?? '')), 0, 10), ':p_by' => $by,
        ];
        $n = eppItemExec(
            "UPDATE BCS_SFM_ATTD SET IN_TIME = :p_in, OUT_TIME = :p_out, CHG_ON = SYSDATE, CHG_BY = :p_by
              WHERE EMP_CODE = :p_emp AND DIVSN_ID = TO_NUMBER(:p_div) AND ATTD_DATE = TO_DATE(:p_dt, 'YYYY-MM-DD')",
            $b
        );
        if ($n > 0) {
            $updated++;
        } else {
            $b = [
                ':p_emp' => mb_substr($emp, 0, 10), ':p_div' => $divsn, ':p_dt' => $r['DT'],
                ':p_in' => mb_substr(trim((string)($r['IN_TIME'] ?? '')), 0, 10),
                ':p_out' => mb_substr(trim((string)($r['OUT_TIME'] ?? '')), 0, 10), ':p_by' => $by,
            ];
            eppItemExec(
                "INSERT INTO BCS_SFM_ATTD (ID, EMP_CODE, DIVSN_ID, ATTD_DATE, IN_TIME, OUT_TIME, STATUS, CHG_ON, CHG_BY)
                 VALUES (NULL, :p_emp, TO_NUMBER(:p_div), TO_DATE(:p_dt, 'YYYY-MM-DD'), :p_in, :p_out, 'N', SYSDATE, :p_by)",
                $b
            );
            $added++;
        }
        $saved[] = (string)$r['ID'];
    }

    // EPP first: once it is saved, the rows it took are removed from TeamSDL.
    oci_commit($sql___func___con);
    foreach (array_chunk($saved, 500) as $chunk) {
        $binds = [];
        foreach ($chunk as $i => $id) {
            $binds[":p_id{$i}"] = $id;
        }
        eppFuTeam(
            $team,
            "DELETE FROM SFM_EPP_ATTD WHERE STATUS = 'P' AND ID IN (" . implode(', ', array_map(fn($k) => "TO_NUMBER({$k})", array_keys($binds))) . ")",
            $binds,
            false
        );
    }
    oci_commit($team);

    $skipped = count($src) - count($saved);
    $msg = count($src) === 0
        ? "Nothing new in TeamSDL for this month and division."
        : "Brought " . count($saved) . " row(s) from TeamSDL ({$added} new, {$updated} updated)" . ($skipped ? "; {$skipped} without an employee code were left there" : "") . ".";
    apiResponse(true, $msg, ['fetched' => count($src), 'added' => $added, 'updated' => $updated, 'skipped' => $skipped]);
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    oci_rollback($team);
    error_log("fetchFieldUpload: " . $e->getMessage());
    apiResponse(false, "Unable to bring the field attendance from TeamSDL. Nothing was changed.", null, 500);
}

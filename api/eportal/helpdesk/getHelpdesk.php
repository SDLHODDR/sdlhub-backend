<?php
/*
 * My Activities > Helpdesk: lists.
 * Request:  POST { view: "mine" | "queue", from?: "YYYY-MM-DD", to?: "YYYY-MM-DD" }
 * Response: { view, rows[], roles { admin, manages[], hasQueue }, desks[], categories[], priorities[], statuses[] }
 *   mine   tickets the employee raised (all of them)
 *   queue  tickets of the desks they manage and tickets assigned to them (admins: every desk);
 *          open tickets always, closed / cancelled ones raised from..to (default: the last 90 days;
 *          noFrom: 1 = no lower limit, everything raised up to "to")
 *   both lists: last changed first (raised, reply, note, assign, status change...; NVL(CHG_ON, RAISED_ON))
 */

require_once __DIR__ . "/hdCommon.php";

try {
    $me = (string)$empCode;
    hdAutoClose();

    $view = ($data['view'] ?? 'mine') === 'queue' ? 'queue' : 'mine';
    $admin = hdIsAdmin($me);
    $manages = hdManagedDesks($me);
    $everAssigned = singRec("SELECT COUNT(*) AS N FROM EPT_HD_TICKET WHERE ASSIGNED_TO = :me", [':me' => $me]);
    $hasQueue = $admin || $manages || (int)($everAssigned['N'] ?? 0) > 0;

    $from = $to = '';
    if ($view === 'mine') {
        $rows = multiRec(
            "SELECT " . HD_LIST_COLUMNS . "
               FROM EPT_HD_TICKET T
               JOIN EPT_HD_DESK K ON K.ID = T.DESK_ID
               JOIN EPT_HR_DEPARTMENT D ON D.DEPT_ID = K.DEPT_ID
              WHERE T.RAISED_BY = :me
              ORDER BY NVL(T.CHG_ON, T.RAISED_ON) DESC, T.ID DESC",
            [':me' => $me]
        ) ?: [];
    } else {
        if (!$hasQueue) {
            apiResponse(false, "You do not handle any helpdesk tickets.", null, 403);
        }
        $isoDate = function ($v) {
            $v = trim((string)$v);
            $d = DateTime::createFromFormat('!Y-m-d', $v);
            return ($d && $d->format('Y-m-d') === $v) ? $v : '';
        };
        $to = $isoDate($data['to'] ?? '') ?: date('Y-m-d');
        $noFrom = !empty($data['noFrom']);
        $from = $noFrom ? '' : ($isoDate($data['from'] ?? '') ?: date('Y-m-d', strtotime($to . ' -89 days')));
        if ($from !== '' && $from > $to) {
            hdFail("The From date must be on or before the To date.");
        }
        $scope = $admin ? "1 = 1" : "(K.MANAGER_CODE = :me OR T.ASSIGNED_TO = :me)";
        $binds = [':d_to' => $to];
        $raisedFrom = '';
        if ($from !== '') {
            $binds[':d_from'] = $from;
            $raisedFrom = "T.RAISED_ON >= TO_DATE(:d_from, 'YYYY-MM-DD') AND ";
        }
        if (!$admin) {
            $binds[':me'] = $me;
        }
        $rows = multiRec(
            "SELECT " . HD_LIST_COLUMNS . ", K.MANAGER_CODE
               FROM EPT_HD_TICKET T
               JOIN EPT_HD_DESK K ON K.ID = T.DESK_ID
               JOIN EPT_HR_DEPARTMENT D ON D.DEPT_ID = K.DEPT_ID
              WHERE {$scope}
                AND (T.STATUS IN ('N', 'A', 'P', 'W', 'R')
                     OR ({$raisedFrom}T.RAISED_ON < TO_DATE(:d_to, 'YYYY-MM-DD') + 1))
              ORDER BY NVL(T.CHG_ON, T.RAISED_ON) DESC, T.ID DESC",
            $binds
        ) ?: [];
    }

    $out = array_map(function ($r) use ($me) {
        $row = hdRowOut(plainRec($r));
        $row['isMineToWork'] = trim((string)$r['ASSIGNED_TO']) === $me;
        return $row;
    }, $rows);

    apiResponse(true, "Helpdesk loaded.", [
        'view'       => $view,
        'from'       => $from,
        'to'         => $to,
        'rows'       => $out,
        'roles'      => ['admin' => $admin, 'manages' => $manages, 'hasQueue' => $hasQueue],
        'desks'      => hdDeskOptions(),
        'categories' => masterDataCodeOptions(MASTER_HD_CATEGORY),
        'priorities' => masterDataCodeOptions(MASTER_HD_PRIORITY),
        'dueHours'   => HD_DUE_HOURS,
        'statuses'   => array_map(fn($k) => ['value' => $k, 'label' => HD_STATUS[$k]], array_keys(HD_STATUS)),
        'limits'     => ['title' => HD_TITLE_MAX, 'descr' => HD_DESCR_MAX, 'files' => HD_DOC_MAX_FILES, 'fileMb' => 2, 'autoCloseDays' => HD_AUTO_CLOSE_DAYS],
    ]);
} catch (Throwable $e) {
    error_log("helpdesk getHelpdesk: " . $e->getMessage());
    apiResponse(false, "Unable to load the helpdesk.", null, 500);
}

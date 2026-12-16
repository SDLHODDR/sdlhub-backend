<?php
/*
 * Who may look at an Outdoor Duty request (its attachments, the employee's punches of that
 * day): the employee of the request or who entered it, the person it was sent to for
 * approval / review, and admins (Maintenance > Pending Authorizations).
 *
 * Needs the sql helpers (functions.php) with $sql___func___con set up.
 */

require_once __DIR__ . "/../common/taskAuthAccess.php";

/** EMP_CODE, DUTY_DATE (15-Dec-2026) and POST_REMARKS_DOC of the request, or [] when not allowed / not found. */
function gpViewableRequest(string $id, string $empCode): array
{
    if (!preg_match('/^\d{1,15}$/', $id)) {
        return [];
    }
    $gp = singRec("
        SELECT G.EMP_CODE, G.POST_REMARKS_DOC,
               TO_CHAR(G.GPASS_DATE, 'DD-Mon-YYYY', 'NLS_DATE_LANGUAGE=ENGLISH') AS DUTY_DATE,
               CASE WHEN G.EMP_CODE = :emp_code OR G.CHG_BY = :emp_code OR G.AUTH_BY = :emp_code
                      OR EXISTS (SELECT 1 FROM EPT_USER_TASKS T
                                  WHERE T.TASK_ID IN (349, 21) AND T.TRAN_CODE = TO_CHAR(G.ID)
                                    AND T.EMP_CODE_FOR = :emp_code)
                    THEN 'Y' ELSE 'N' END AS CAN_VIEW
          FROM EPT_EMPLOYEE_GPASS G
         WHERE G.ID = :id
    ", [":id" => $id, ":emp_code" => $empCode]);

    if (empty($gp) || (($gp["CAN_VIEW"] ?? "") !== "Y" && !taskAuthIsAdmin($empCode))) {
        return [];
    }
    return $gp;
}

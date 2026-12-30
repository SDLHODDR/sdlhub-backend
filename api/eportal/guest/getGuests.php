<?php
/*
 * Maintenance > Guest Users: every guest, plus the lists of the form.
 * Response: guests[{ code, name, organisation, mobile, email, deptCode, dept, sponsorCode, sponsor, purpose,
 *                    validFrom, validTo, status A/I, state active|expired|upcoming|disabled, createdBy, createdOn,
 *                    profileId, profile }],
 *           profiles[{value, label, pages[]}] (guest menu profiles),
 *           departments[{value,label}], sponsors[{value,label}] (active employees), today, maxDays
 */

require_once __DIR__ . "/guestCommon.php";

try {
    guestRequireAdmin((string)$empCode);

    $rows = array_map('plainRec', multiRec(
        "SELECT G.GUEST_CODE, G.NAME, G.ORGANISATION, G.MOBILE_NO, G.EMAIL, G.DEPT_CODE, D.DESCR AS DEPT_DESC,
                G.SPONSOR_CODE, TRIM(S.EMP_FNAME || ' ' || S.EMP_LNAME) AS SPONSOR_NAME, G.PURPOSE, G.STATUS,
                TO_CHAR(G.VALID_FROM, 'YYYY-MM-DD') AS VALID_FROM, TO_CHAR(G.VALID_TO, 'YYYY-MM-DD') AS VALID_TO,
                G.CREATED_BY, TO_CHAR(G.CREATED_ON, 'DD-Mon-YYYY') AS CREATED_TXT
           FROM EPT_GUEST G
           LEFT JOIN EPT_BCS_DEPARTMENT D ON D.DEPT_CODE = G.DEPT_CODE
           LEFT JOIN EPT_BCS_EMPLOYEE S ON S.EMP_CODE = G.SPONSOR_CODE
          ORDER BY G.GUEST_CODE DESC"
    ) ?: []);

    $profiles = guestProfiles();
    $profileName = array_column($profiles, 'label', 'value');
    $profileOf = guestProfileOf();

    $today = guestToday();
    $title = fn($v) => ucwords(strtolower(trim((string)$v)));
    $guests = array_map(fn($r) => [
        'code'         => $r['GUEST_CODE'],
        'name'         => $r['NAME'],
        'organisation' => $r['ORGANISATION'],
        'mobile'       => (string)$r['MOBILE_NO'],
        'email'        => (string)$r['EMAIL'],
        'deptCode'     => $r['DEPT_CODE'],
        'dept'         => (string)$r['DEPT_DESC'],
        'sponsorCode'  => $r['SPONSOR_CODE'],
        'sponsor'      => $title($r['SPONSOR_NAME']),
        'purpose'      => $r['PURPOSE'],
        'validFrom'    => $r['VALID_FROM'],
        'validTo'      => $r['VALID_TO'],
        'status'       => $r['STATUS'],
        'state'        => $r['STATUS'] !== 'A' ? 'disabled'
            : ($today < $r['VALID_FROM'] ? 'upcoming' : ($today > $r['VALID_TO'] ? 'expired' : 'active')),
        'createdBy'    => $title(getEmpInfoByCode($r['CREATED_BY'])),
        'createdOn'    => $r['CREATED_TXT'],
        'profileId'    => $profileOf[$r['GUEST_CODE']] ?? '',
        'profile'      => $profileName[$profileOf[$r['GUEST_CODE']] ?? ''] ?? '',
    ], $rows);

    $departments = array_map(fn($r) => ['value' => $r['DEPT_CODE'], 'label' => trim((string)$r['DESCR'])], array_map('plainRec', multiRec(
        "SELECT D.DEPT_CODE, D.DESCR FROM EPT_BCS_DEPARTMENT D
          WHERE EXISTS (SELECT 1 FROM EPT_BCS_EMPLOYEE E WHERE E.DEPT_CODE = D.DEPT_CODE AND E.STATUS = 'A')
          ORDER BY UPPER(D.DESCR)"
    ) ?: []));

    /* Name + department, so two people of the same name can be told apart without the code. */
    $sponsors = array_map(fn($r) => [
        'value' => $r['EMP_CODE'],
        'label' => $title($r['EMP_NAME']) . ($r['DESCR'] ? ' (' . trim((string)$r['DESCR']) . ')' : ''),
    ], array_map('plainRec', multiRec(
        "SELECT E.EMP_CODE, TRIM(E.EMP_FNAME || ' ' || E.EMP_LNAME) AS EMP_NAME, D.DESCR
           FROM EPT_BCS_EMPLOYEE E
           LEFT JOIN EPT_BCS_DEPARTMENT D ON D.DEPT_CODE = E.DEPT_CODE
          WHERE E.STATUS = 'A'
          ORDER BY UPPER(TRIM(E.EMP_FNAME || ' ' || E.EMP_LNAME))"
    ) ?: []));

    apiResponse(true, "Guest users loaded.", [
        'guests'      => $guests,
        'departments' => $departments,
        'sponsors'    => $sponsors,
        'profiles'    => $profiles,
        'today'       => $today,
        'maxDays'     => GUEST_MAX_DAYS,
    ]);
} catch (Throwable $e) {
    error_log("guest getGuests: " . $e->getMessage());
    apiResponse(false, "Unable to load Guest Users.", null, 500);
}

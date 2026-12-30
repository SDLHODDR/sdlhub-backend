<?php
/*
 * Add or change a guest user (Maintenance > Guest Users).
 * Request:  POST { code? (empty = new), name, organisation, mobile, email, deptCode, sponsorCode, purpose,
 *                  validFrom, validTo (YYYY-MM-DD), profileId (a guest menu profile), status A/I (edit only) }
 * New guest: the next code (G00001 ...), the login (SDL_USERS, Employee Portal access), the chosen guest
 * menu profile and a temporary password, returned once as data.password for IT to give to the guest.
 * Edit: a different profile replaces the guest's guest profiles (their pages change within 5 minutes).
 */

require_once __DIR__ . "/guestCommon.php";

try {
    $me = (string)$empCode;
    guestRequireAdmin($me);

    $text = fn($k) => trim(preg_replace('/\s+/u', ' ', (string)($data[$k] ?? '')));
    $code = strtoupper($text('code'));
    $isNew = $code === '';
    $in = [
        'name'         => $text('name'),
        'organisation' => $text('organisation'),
        'mobile'       => preg_replace('/\D/', '', $text('mobile')),
        'email'        => strtolower($text('email')),
        'deptCode'     => $text('deptCode'),
        'sponsorCode'  => $text('sponsorCode'),
        'purpose'      => trim((string)($data['purpose'] ?? '')),
        'validFrom'    => guestDate($data['validFrom'] ?? ''),
        'validTo'      => guestDate($data['validTo'] ?? ''),
        'status'       => $isNew ? 'A' : $text('status'),
        'profileId'    => $text('profileId'),
    ];

    $current = [];
    if (!$isNew) {
        $current = guestIsCode($code) ? plainRec(singRec(
            "SELECT GUEST_CODE, TO_CHAR(VALID_FROM, 'YYYY-MM-DD') AS VALID_FROM FROM EPT_GUEST WHERE GUEST_CODE = :c", [':c' => $code]
        ) ?: []) : [];
        if (!$current) {
            apiResponse(false, "This guest no longer exists. Please reload the page.", null, 404);
        }
    }

    $errors = [];
    $len = fn($v) => mb_strlen($v, 'UTF-8');
    if ($in['name'] === '') $errors['name'] = "Please enter the guest's name.";
    elseif ($len($in['name']) > GUEST_NAME_MAX) $errors['name'] = "At most " . GUEST_NAME_MAX . " characters.";
    if ($in['organisation'] === '') $errors['organisation'] = "Please enter the company the guest works for.";
    elseif ($len($in['organisation']) > GUEST_ORG_MAX) $errors['organisation'] = "At most " . GUEST_ORG_MAX . " characters.";
    if ($in['mobile'] !== '' && !preg_match('/^[6-9]\d{9}$/', $in['mobile'])) $errors['mobile'] = "Please enter a 10-digit mobile number.";
    if ($in['email'] !== '' && (strlen($in['email']) > GUEST_EMAIL_MAX || !filter_var($in['email'], FILTER_VALIDATE_EMAIL))) {
        $errors['email'] = "Please enter a valid email address.";
    }
    if (!preg_match('/^[A-Za-z0-9]{1,5}$/', $in['deptCode'])
        || !singRec("SELECT 1 AS Y FROM EPT_BCS_DEPARTMENT WHERE DEPT_CODE = :d", [':d' => $in['deptCode']])) {
        $errors['deptCode'] = "Please select the department.";
    }
    if (!preg_match('/^[A-Za-z0-9]{1,10}$/', $in['sponsorCode'])
        || !singRec("SELECT 1 AS Y FROM EPT_BCS_EMPLOYEE WHERE EMP_CODE = :c AND STATUS = 'A'", [':c' => $in['sponsorCode']])) {
        $errors['sponsorCode'] = "Please select the employee the guest works with.";
    }
    if ($in['purpose'] === '') $errors['purpose'] = "Please enter why the guest needs a login.";
    elseif ($len($in['purpose']) > GUEST_PURPOSE_MAX) $errors['purpose'] = "At most " . GUEST_PURPOSE_MAX . " characters.";
    if (!in_array($in['status'], ['A', 'I'], true)) $errors['status'] = "Please select the status.";
    $chosen = array_column(guestProfiles(), 'pages', 'value')[$in['profileId']] ?? null;
    if ($chosen === null) {
        $errors['profileId'] = "Please select what the guest can open.";
    } elseif (!$chosen) {
        $errors['profileId'] = "This profile has no pages a guest can open. Please choose another.";
    }

    $today = guestToday();
    if ($in['validFrom'] === '') {
        $errors['validFrom'] = "Please select the first day.";
    } elseif ($isNew && $in['validFrom'] < $today) {
        $errors['validFrom'] = "The first day cannot be in the past.";
    }
    if ($in['validTo'] === '') {
        $errors['validTo'] = "Please select the last day.";
    } elseif ($in['validFrom'] !== '' && $in['validTo'] < $in['validFrom']) {
        $errors['validTo'] = "The last day must be on or after the first day.";
    } elseif ($in['validTo'] < $today && $in['status'] === 'A') {
        $errors['validTo'] = "The last day cannot be in the past.";
    } elseif ($in['validFrom'] !== '' && (new DateTime($in['validFrom']))->diff(new DateTime($in['validTo']))->days >= GUEST_MAX_DAYS) {
        $errors['validTo'] = "A guest login can be valid for at most " . GUEST_MAX_DAYS . " days at a time.";
    }
    if ($errors) {
        guestFail($errors);
    }

    global $sql___func___con;
    $portal = $sql___func___con;
    $login = db_login();
    if (!$portal || !$login) {
        apiResponse(false, "Unable to save the guest right now. Please try again.", null, 500);
    }

    $binds = [
        ':name' => $in['name'], ':org' => $in['organisation'], ':mobile' => $in['mobile'] !== '' ? $in['mobile'] : null,
        ':email' => $in['email'] !== '' ? $in['email'] : null, ':dept' => $in['deptCode'], ':sponsor' => $in['sponsorCode'],
        ':purpose' => $in['purpose'], ':vfrom' => $in['validFrom'], ':vto' => $in['validTo'], ':st' => $in['status'], ':me' => $me,
    ];
    $password = null;
    $ok = true;

    if ($isNew) {
        // The next free code: the sequence, skipping any code already used as a login.
        for ($try = 0; $try < 5 && $isNew && $code === ''; $try++) {
            $next = guestFetch($portal, "SELECT 'G' || LPAD(EPT_GUEST_SEQ.NEXTVAL, 5, '0') AS CODE FROM DUAL");
            $candidate = (string)($next['CODE'] ?? '');
            if ($candidate === '' || !guestIsCode($candidate)) {
                break;
            }
            if (!guestFetch($login, "SELECT 1 AS Y FROM SDL_USERS WHERE LOGIN_CODE = :c OR EMP_CODE = :c", [':c' => $candidate])) {
                $code = $candidate;
            }
        }
        if ($code === '') {
            apiResponse(false, "Unable to give the guest a login code. Please try again.", null, 500);
        }
        $password = guestTempPassword();
        $binds[':code'] = $code;

        $ok = guestExec($portal,
            "INSERT INTO EPT_GUEST (GUEST_CODE, NAME, ORGANISATION, MOBILE_NO, EMAIL, DEPT_CODE, SPONSOR_CODE, PURPOSE,
                                    VALID_FROM, VALID_TO, STATUS, CREATED_BY, CREATED_ON)
             VALUES (:code, :name, :org, :mobile, :email, :dept, :sponsor, :purpose,
                     TO_DATE(:vfrom, 'YYYY-MM-DD'), TO_DATE(:vto, 'YYYY-MM-DD'), :st, :me, SYSDATE)", $binds)
            && guestExec($portal,
                "INSERT INTO EPT_EMP_PROFILE (EMP_CODE, PROFILE_ID, CHG_ON, CHG_BY) VALUES (:code, :pid, SYSDATE, :me)",
                [':code' => $code, ':pid' => $in['profileId'], ':me' => $me])
            && guestExec($login,
                "INSERT INTO SDL_USERS (LOGIN_CODE, EMP_CODE, NAME, PASS_WD, STATUS, MOBILE_NO, PASSWD_FREQ, VALID_UPTO, CHG_ON, CHG_BY)
                 VALUES (:code, :code, :name, :pw, 'A', :mobile, 0, TO_DATE(:vto, 'YYYY-MM-DD'), SYSDATE, :me)",
                [':code' => $code, ':name' => $in['name'], ':pw' => encodel($password), ':mobile' => $binds[':mobile'],
                 ':vto' => $in['validTo'], ':me' => $me])
            && guestExec($login,
                "INSERT INTO SDL_APP_ACCESS (APP_ID, EMP_CODE) VALUES (:app, :code)",
                [':app' => GUEST_APP_ID, ':code' => $code]);
    } else {
        $binds[':code'] = $code;
        $ok = guestExec($portal,
            "UPDATE EPT_GUEST SET NAME = :name, ORGANISATION = :org, MOBILE_NO = :mobile, EMAIL = :email, DEPT_CODE = :dept,
                    SPONSOR_CODE = :sponsor, PURPOSE = :purpose, VALID_FROM = TO_DATE(:vfrom, 'YYYY-MM-DD'),
                    VALID_TO = TO_DATE(:vto, 'YYYY-MM-DD'), STATUS = :st, CHG_BY = :me, CHG_ON = SYSDATE
              WHERE GUEST_CODE = :code", $binds)
            && guestExec($login,
                "UPDATE SDL_USERS SET NAME = :name, MOBILE_NO = :mobile, VALID_UPTO = TO_DATE(:vto, 'YYYY-MM-DD'),
                        STATUS = :st, CHG_ON = SYSDATE, CHG_BY = :me
                  WHERE LOGIN_CODE = :code AND EMP_CODE = :code",
                [':name' => $in['name'], ':mobile' => $binds[':mobile'], ':vto' => $in['validTo'],
                 ':st' => $in['status'] === 'A' ? 'A' : 'N', ':me' => $me, ':code' => $code]);
        // A different profile replaces the guest's guest profiles (any other profile is left as it is).
        if ($ok && (guestProfileOf()[$code] ?? '') !== $in['profileId']) {
            $ok = guestExec($portal,
                    "DELETE FROM EPT_EMP_PROFILE WHERE EMP_CODE = :code AND PROFILE_ID IN (" . GUEST_PROFILE_SQL . ")",
                    [':code' => $code, ':gp_prefix' => GUEST_PROFILE_PREFIX])
                && guestExec($portal,
                    "INSERT INTO EPT_EMP_PROFILE (EMP_CODE, PROFILE_ID, CHG_ON, CHG_BY) VALUES (:code, :pid, SYSDATE, :me)",
                    [':code' => $code, ':pid' => $in['profileId'], ':me' => $me]);
        }
    }

    // The login database first: if the ePortal commit then failed, the new login is taken away again.
    if (!$ok || !oci_commit($login)) {
        oci_rollback($login);
        oci_rollback($portal);
        apiResponse(false, "Unable to save the guest. Please try again.", null, 500);
    }
    if (!oci_commit($portal)) {
        oci_rollback($portal);
        if ($isNew) {
            guestExec($login, "DELETE FROM SDL_APP_ACCESS WHERE EMP_CODE = :code AND APP_ID = :app", [':code' => $code, ':app' => GUEST_APP_ID]);
            guestExec($login, "DELETE FROM SDL_USERS WHERE LOGIN_CODE = :code AND EMP_CODE = :code", [':code' => $code]);
            oci_commit($login);
        }
        apiResponse(false, "Unable to save the guest. Please try again.", null, 500);
    }

    apiResponse(true, $isNew ? "Guest login {$code} created." : "Guest {$code} saved.", [
        'code'     => $code,
        'password' => $password,   // new guests only: shown once to IT
    ]);
} catch (Throwable $e) {
    error_log("guest saveGuest: " . $e->getMessage());
    apiResponse(false, "Unable to save the guest.", null, 500);
}

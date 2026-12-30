<?php
/*
 * Opening a user's session after their login has been checked: used by the login page (auth.php) and by the link
 * from the SFM mobile app (remoteLogin.php), so both logins leave the same session behind.
 * Needs config/session.php (session started) and config/path.php (profileImageUrl).
 */

/**
 * The checked user ($user: EMP_CODE, NAME) becomes this browser's logged-in user: a new session id, this session as
 * the user's only valid one, the session values the portals read, and a CSRF token. Returns the profile image URL.
 * The caller has already ended or refused the user's other session and written the login log.
 */
function loginOpenSession(array $user): ?string
{
    session_regenerate_id(true);

    // This session is now the user's only valid one (see config/session.php).
    setActiveSession((string)$user['EMP_CODE'], session_id());
    unset($_SESSION['ended_reason']);

    // EPP year / site are chosen once per login: a new login asks again.
    unset($_SESSION['epp_context']);
    // The first portal opened after this login is written to the login log (portalVisit.php).
    unset($_SESSION['portal_current']);

    $_SESSION['emp_code'] = $user['EMP_CODE'];
    $_SESSION['name'] = $user['NAME'];
    $_SESSION['last_activity'] = time();

    $profileImage = profileImageUrl($user['EMP_CODE']);
    $_SESSION['profile_image'] = $profileImage;

    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $profileImage;
}

/**
 * Marks the session just opened as a guest's (config/guest.php) or an employee's: config/session.php
 * limits a guest to the APIs of their pages ($routes) and ends the session after $validTo (YYYY-MM-DD).
 */
function loginMarkGuest(bool $isGuest, ?string $validTo = null, array $routes = []): void
{
    if ($isGuest) {
        $_SESSION['is_guest'] = true;
        $_SESSION['guest_valid_to'] = (string)$validTo;
        $_SESSION['guest_routes'] = $routes;   // pages of their menu profile they can use (config/guest.php)
        $_SESSION['guest_checked_at'] = time();
    } else {
        unset($_SESSION['is_guest'], $_SESSION['guest_valid_to'], $_SESSION['guest_routes'], $_SESSION['guest_checked_at']);
    }
}

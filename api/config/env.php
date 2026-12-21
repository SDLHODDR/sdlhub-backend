<?php

$_ENV["LOCAL_REACT_APP_URL"] = "http://localhost:5173";

$_ENV["APP_URL"] = "http://localhost/sdlhub/public/"; //-- need to remove

$_ENV["API_ROOT_PATH"] = "http://localhost/sdlhub-backend/api";

/*
|--------------------------------------------------------------------------
| Trusted proxies (login log IP address)
|--------------------------------------------------------------------------
| X-Forwarded-For is believed only from these addresses. This server itself
| (a local reverse proxy or the Vite dev server) is trusted by default; add the
| IP of any load balancer / reverse proxy in front of the API, comma separated.
*/

// 192.168.10.144: the live frontend server (nginx), which passes every API request on to
// this server. Without it the login log showed 192.168.10.144 for every login. nginx there
// must send "proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;" (if it does not,
// the log keeps showing 192.168.10.144: nothing else changes).
$_ENV["TRUSTED_PROXIES"] = "127.0.0.1,::1,192.168.10.144";

/*
|--------------------------------------------------------------------------
| Public Download Folder
|--------------------------------------------------------------------------
*/

// The sdlhub-public folder sits next to the backend folder, wherever that is installed:
//   local:  /var/www/html/sdlhub-backend  ->  /var/www/html/sdlhub-public
//   server: /var/www/sdlhub-backend       ->  /var/www/sdlhub-public
// (this file is sdlhub-backend/api/config/env.php). A fixed "/var/www/html/..." path
// broke the profile photo and standee uploads on the server.
$_ENV["PUBLIC_PATH"] = dirname(__DIR__, 3) . "/sdlhub-public";

// Built from the host the browser called (localhost, 192.168.10.151, ...), so links to
// profile images and downloads work on every server. A fixed "http://localhost" would make
// the browser look on the user's own PC. Falls back to localhost for CLI / bad Host headers.
$sdlhubScheme = (
    (!empty($_SERVER['HTTPS']) && strtolower($_SERVER['HTTPS']) !== 'off')
    || strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https'
) ? 'https' : 'http';
$sdlhubHost = $_SERVER['HTTP_HOST'] ?? '';
if (!preg_match('/^[A-Za-z0-9.\-]+(:\d{1,5})?$/', $sdlhubHost)) {
    $sdlhubHost = 'localhost';
}
$_ENV["PUBLIC_URL"] = $sdlhubScheme . "://" . $sdlhubHost . "/sdlhub-public";
unset($sdlhubScheme, $sdlhubHost);

$_ENV["PROFILES_URL"] = $_ENV["PUBLIC_URL"] . "/profiles"; //"http://localhost/sdlhub-public/profiles/";

// Standee images (Maintenance > Standee Image Master). EPT_STANDEE_IMG.FILE_PATH keeps the old
// form "assets/standee/<file>" (what the reception board page reads); the file itself is saved
// in / read from this folder. Point it at the board's assets/standee folder if both run on
// the same server.
$_ENV["STANDEE_PATH"] = $_ENV["PUBLIC_PATH"] . "/standee";

/*
|--------------------------------------------------------------------------
| Documents Root
|--------------------------------------------------------------------------
*/

$_ENV["DOCUMENT_ROOT"] = "/mnt/eportal/documents";

/*
|--------------------------------------------------------------------------
| HRMS Document Uploads
|--------------------------------------------------------------------------
| HRMS_DOC_ROOT: folder holding the legacy "input/..." upload folders
| (input/emp_docs, input/jd_docs, input/policy_doc, input/gatepass). The DB
| DOC_PATH columns store paths relative to it, e.g. "input/emp_docs/...".
| HRMS_LEGACY_DOC_URL: old HRMS server serving the same relative paths for
| documents uploaded before SDL Hub (also VITE_HRMS_DOC_BASE_URL in the frontend .env).
| Folder names live in config/path.php.
*/

$_ENV["HRMS_DOC_ROOT"] = $_ENV["DOCUMENT_ROOT"]; // /mnt/documents (was the sdlhub-backend folder)

$_ENV["HRMS_LEGACY_DOC_URL"] = "https://hrms.sdlindia.com/hradmin/";

/*
|--------------------------------------------------------------------------
| ePortal / EPP links (used in mails and payslip downloads)
|--------------------------------------------------------------------------
*/

$_ENV["EPORTAL_LEGACY_URL"] = "https://eportal.sdlindia.com/";

$_ENV["EPP_PAYSLIP_URL"] = "https://epp.sdlindia.com/reports/pdfReport/payslip.php";

/*
|--------------------------------------------------------------------------
| Mail skip list
|--------------------------------------------------------------------------
| Outdoor duty / ticket booking mails are not queued for these addresses.
| Comma separated; matched case-insensitively.
*/

$_ENV["MAIL_SKIP_EMAILS"] = "rap@sdlindia.com";

/*
|--------------------------------------------------------------------------
| Careers (candidate portal)
|--------------------------------------------------------------------------
| The SMS gateway login and the OTP debug switch are not kept here (this file
| is in git): they are the [sms] and [otp] sections of /etc/sdlhub/db.ini,
| read by config/sms.php.
*/

// CVs and photos uploaded by candidates (outside the web root; www-data must be able to write).
$_ENV["CAREERS_UPLOAD_ROOT"] = $_ENV["DOCUMENT_ROOT"] . "/careers";

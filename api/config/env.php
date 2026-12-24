<?php

/*
|--------------------------------------------------------------------------
| Per-server settings
|--------------------------------------------------------------------------
| This file is in git and is the same on every server: NEVER edit it on a server
| (a local edit there makes the next "git pull" conflict). A server that needs a
| different value puts it in the [env] section of its own config file,
| /etc/sdlhub/db.ini (outside git; SDLHUB_DB_CONFIG to use another file), e.g.
|
|   [env]
|   TRUSTED_PROXIES = 127.0.0.1,::1,192.168.10.151,192.168.10.144
|   DOCUMENT_ROOT = /mnt/eportal/documents
|
| Any $_ENV name below can be set there; a value from [env] replaces the default
| written here, and the values built from it (e.g. HRMS_DOC_ROOT from DOCUMENT_ROOT)
| follow. No [env] section, or no file: the defaults below.
*/

if (!function_exists('sdlhubEnvSetting')) {
    function sdlhubEnvSetting(string $name, $default)
    {
        static $overrides = null;

        if ($overrides === null) {
            $overrides = [];
            $path = getenv('SDLHUB_DB_CONFIG') ?: '/etc/sdlhub/db.ini';
            $config = is_readable($path) ? @parse_ini_file($path, true, INI_SCANNER_RAW) : false;
            $section = is_array($config) ? ($config['env'] ?? $config['ENV'] ?? []) : [];
            if (is_array($section)) {
                foreach ($section as $key => $value) {
                    if (is_string($value)) {
                        $overrides[strtoupper(trim((string)$key))] = trim($value, " \t\"'");
                    }
                }
            }
        }

        return $overrides[$name] ?? $default;
    }
}

$_ENV["LOCAL_REACT_APP_URL"] = sdlhubEnvSetting("LOCAL_REACT_APP_URL", "http://localhost:5173");

$_ENV["APP_URL"] = sdlhubEnvSetting("APP_URL", "http://localhost/sdlhub/public/"); //-- need to remove

$_ENV["API_ROOT_PATH"] = sdlhubEnvSetting("API_ROOT_PATH", "http://localhost/sdlhub-backend/api");

/*
|--------------------------------------------------------------------------
| Trusted proxies (login log IP address)
|--------------------------------------------------------------------------
| X-Forwarded-For is believed only from these addresses. This server itself
| (a local reverse proxy or the Vite dev server) is trusted by default; add the
| IP of any load balancer / reverse proxy in front of the API, comma separated.
*/

// Live (API server 152): set in its /etc/sdlhub/db.ini [env], e.g.
//   TRUSTED_PROXIES = 127.0.0.1,::1,192.168.10.151,192.168.10.144
// Without the proxy's IP the login log shows the proxy for every login; nginx there must send
// "proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;".
$_ENV["TRUSTED_PROXIES"] = sdlhubEnvSetting("TRUSTED_PROXIES", "127.0.0.1,::1");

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
$_ENV["PUBLIC_PATH"] = sdlhubEnvSetting("PUBLIC_PATH", dirname(__DIR__, 3) . "/sdlhub-public");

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
$_ENV["PUBLIC_URL"] = sdlhubEnvSetting("PUBLIC_URL", $sdlhubScheme . "://" . $sdlhubHost . "/sdlhub-public");
unset($sdlhubScheme, $sdlhubHost);

$_ENV["PROFILES_URL"] = sdlhubEnvSetting("PROFILES_URL", $_ENV["PUBLIC_URL"] . "/profiles"); //"http://localhost/sdlhub-public/profiles/";

// Standee images (Maintenance > Standee Image Master). EPT_STANDEE_IMG.FILE_PATH keeps the old
// form "assets/standee/<file>" (what the reception board page reads); the file itself is saved
// in / read from this folder. Point it at the board's assets/standee folder if both run on
// the same server.
$_ENV["STANDEE_PATH"] = sdlhubEnvSetting("STANDEE_PATH", $_ENV["PUBLIC_PATH"] . "/standee");

/*
|--------------------------------------------------------------------------
| Documents Root
|--------------------------------------------------------------------------
*/

$_ENV["DOCUMENT_ROOT"] = sdlhubEnvSetting("DOCUMENT_ROOT", "/mnt/eportal/documents");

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

$_ENV["HRMS_DOC_ROOT"] = sdlhubEnvSetting("HRMS_DOC_ROOT", $_ENV["DOCUMENT_ROOT"]); // /mnt/documents (was the sdlhub-backend folder)

$_ENV["HRMS_LEGACY_DOC_URL"] = sdlhubEnvSetting("HRMS_LEGACY_DOC_URL", "https://hrms.sdlindia.com/hradmin/");

/*
|--------------------------------------------------------------------------
| ePortal / EPP links (used in mails and payslip downloads)
|--------------------------------------------------------------------------
*/

$_ENV["EPORTAL_LEGACY_URL"] = sdlhubEnvSetting("EPORTAL_LEGACY_URL", "https://eportal.sdlindia.com/");

// The old EPP site: its uploaded documents (assets/tran_doc/...) are fetched from here when they
// aren't on this server. "" = don't fetch them.
$_ENV["EPP_OLD_URL"] = sdlhubEnvSetting("EPP_OLD_URL", "https://epp.sdlindia.com/");

// The SFM system the SFM Expense / Incentive Voucher screens read from and report voucher numbers
// to (old EPP: https://teamsdl.in). "" = off: those screens refuse Get Data / Create / Reject.
// Off by default so a test server never changes the live SFM data; set it on the live API server's
// /etc/sdlhub/db.ini [env]:  EPP_SFM_URL = https://teamsdl.in
$_ENV["EPP_SFM_URL"] = sdlhubEnvSetting("EPP_SFM_URL", "");

$_ENV["EPP_PAYSLIP_URL"] =sdlhubEnvSetting("EPP_PAYSLIP_URL", "https://epp.sdlindia.com/reports/pdfReport/payslip.php");

/*
|--------------------------------------------------------------------------
| Mail skip list
|--------------------------------------------------------------------------
| Outdoor duty / ticket booking mails are not queued for these addresses.
| Comma separated; matched case-insensitively.
*/

$_ENV["MAIL_SKIP_EMAILS"] = sdlhubEnvSetting("MAIL_SKIP_EMAILS", "rap@sdlindia.com");

/*
|--------------------------------------------------------------------------
| Careers (candidate portal)
|--------------------------------------------------------------------------
| The SMS gateway login and the OTP debug switch are not kept here (this file
| is in git): they are the [sms] and [otp] sections of /etc/sdlhub/db.ini,
| read by config/sms.php.
*/

// CVs and photos uploaded by candidates (outside the web root; www-data must be able to write).
$_ENV["CAREERS_UPLOAD_ROOT"] = sdlhubEnvSetting("CAREERS_UPLOAD_ROOT", $_ENV["DOCUMENT_ROOT"] . "/careers");

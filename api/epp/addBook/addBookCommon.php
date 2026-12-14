<?php
/*
 * EPP > Admin > Transaction > Address Book (old add_book.php, add_book_sv.php).
 *
 * Contacts of the company of the chosen EPP site (BCS_ADD_BOOK.FIN_ENTITY, ID from trigger):
 * list owner, title, name, company, mobiles, phones, e-mail, address, area, state, city,
 * PIN, speed dial, remark and a photo. The List tab shows these ("Others List") or the
 * active employees ("Employee List"), as the old page.
 *
 * The old page saved the photo as assets/tran_doc/add_book/<id>.<ext> (the insert used an
 * empty id, so no photo was ever kept); here it goes under uploads/epp/addbook.
 */

require_once __DIR__ . "/../item/itemCommon.php";
require_once __DIR__ . "/../common/eppUpload.php";

const EPP_ADB_PROC = 'add_book';
const EPP_ADB_SCREEN = 'Address Book';
const EPP_ADB_TEXT = ['NAME', 'COMPANY', 'ADDRESS', 'AREA', 'CITY', 'PIN', 'SPEED_DIAL', 'REMARK', 'EMAIL'];
const EPP_ADB_NUMS = ['MOBILE_1' => 10, 'MOBILE_2' => 10, 'PHONE_1' => 15, 'PHONE_2' => 15];
const EPP_ADB_PICKS = ['LIST_OWNER', 'TITLE', 'STATE'];

/** The company (finance entity) of the chosen EPP site; stops when none is chosen. */
function eppAdbFinEntity(): string
{
    $site = (string)($_SESSION['epp_context']['site'] ?? '');
    if ($site === '') {
        apiResponse(false, "Please choose your EPP year and site first.", null, 400);
    }
    $row = multiRec("SELECT FIN_ENTITY FROM BCS_SITE WHERE SITE_CODE = :p_site", [':p_site' => $site]);
    return trim((string)($row[0]['FIN_ENTITY'] ?? ''));
}

/** Column sizes of BCS_ADD_BOOK: {COLUMN: length}. */
function eppAdbSizes(): array
{
    $out = [];
    foreach (multiRec(
        "SELECT COLUMN_NAME, CHAR_LENGTH FROM ALL_TAB_COLUMNS
          WHERE OWNER = SYS_CONTEXT('USERENV', 'CURRENT_SCHEMA') AND TABLE_NAME = 'BCS_ADD_BOOK' AND DATA_TYPE = 'VARCHAR2'"
    ) ?: [] as $c) {
        $out[$c['COLUMN_NAME']] = (int)$c['CHAR_LENGTH'];
    }
    $out['PIN'] = min($out['PIN'] ?? 6, 6);
    foreach (EPP_ADB_NUMS as $k => $n) {
        $out[$k] = $n;
    }
    return $out;
}

/** {owners, titles, states}: [{value, label}]. */
function eppAdbOptions(): array
{
    $opts = fn($sql) => array_map(fn($r) => [
        'value' => trim((string)$r['V']),
        'label' => trim(html_entity_decode((string)$r['D'], ENT_QUOTES)),
    ], multiRec($sql) ?: []);
    return [
        'owners' => $opts("SELECT BLO_ID AS V, BLO_DESC AS D FROM BCS_LIST_OWNERS ORDER BY BLO_DESC"),
        'titles' => $opts("SELECT TITLE_ID AS V, TITLE_DESC AS D FROM BCS_TITLE ORDER BY TITLE_ID"),
        // BCS_ADD_BOOK.STATE is a number: the GST state code without its leading 0.
        'states' => $opts("SELECT TO_NUMBER(GSTAT_CODE) AS V, TRIM(GSTAT_DESC) AS D FROM BCS_GST_STATES
                            WHERE REGEXP_LIKE(TRIM(GSTAT_CODE), '^[0-9]+$') ORDER BY TRIM(GSTAT_DESC)"),
    ];
}

/** Decoded, trimmed string of a row value. */
function eppAdbStr($v): string
{
    return trim(html_entity_decode((string)($v ?? ''), ENT_QUOTES));
}

/** The company's contacts, for the list: [{code, name, company, mobile, phone, city, owner, speedDial, remark, ...}]. */
function eppAdbList(string $fin, ?string $id = null): array
{
    $binds = [':p_fin' => $fin];
    $one = '';
    if ($id !== null) {
        $one = "AND A.ID = :p_id";
        $binds[':p_id'] = $id;
    }
    $rows = multiRec(
        "SELECT A.ID, A.TITLE, T.TITLE_DESC, A.NAME, A.COMPANY, A.MOBILE_1, A.MOBILE_2, A.PHONE_1, A.PHONE_2,
                A.EMAIL, A.ADDRESS, A.AREA, A.STATE, A.CITY, A.PIN, A.LIST_OWNER, O.BLO_DESC, A.SPEED_DIAL,
                A.REMARK, A.PHOTO, TO_CHAR(A.CHG_ON, 'DD-Mon-YYYY') AS CHG_ON, A.CHG_BY
           FROM BCS_ADD_BOOK A
           LEFT JOIN BCS_TITLE T ON T.TITLE_ID = A.TITLE
           LEFT JOIN BCS_LIST_OWNERS O ON O.BLO_ID = A.LIST_OWNER
          WHERE A.FIN_ENTITY = :p_fin {$one}
          ORDER BY A.NAME, A.ID",
        $binds
    ) ?: [];
    return array_map(function ($r) {
        $s = fn($k) => eppAdbStr($r[$k] ?? '');
        $pair = fn($a, $b) => trim($s($a) . ($s($b) !== '' ? ' / ' . $s($b) : ''), ' /');
        return [
            'code'      => $s('ID'),
            'name'      => trim($s('TITLE_DESC') . ' ' . $s('NAME')),
            'company'   => $s('COMPANY'),
            'mobile'    => $pair('MOBILE_1', 'MOBILE_2'),
            'phone'     => $pair('PHONE_1', 'PHONE_2'),
            'email'     => $s('EMAIL'),
            'city'      => $s('CITY'),
            'owner'     => $s('BLO_DESC'),
            'speedDial' => $s('SPEED_DIAL'),
            'remark'    => $s('REMARK'),
            'hasPhoto'  => $s('PHOTO') !== '',
            'changedOn' => $s('CHG_ON'),
            'changedBy' => $s('CHG_BY'),
            'values'    => [
                'LIST_OWNER' => $s('LIST_OWNER'), 'COMPANY' => $s('COMPANY'), 'TITLE' => $s('TITLE'), 'NAME' => $s('NAME'),
                'MOBILE_1' => $s('MOBILE_1'), 'MOBILE_2' => $s('MOBILE_2'), 'PHONE_1' => $s('PHONE_1'), 'PHONE_2' => $s('PHONE_2'),
                'EMAIL' => $s('EMAIL'), 'ADDRESS' => $s('ADDRESS'), 'AREA' => $s('AREA'), 'STATE' => $s('STATE'),
                'CITY' => $s('CITY'), 'PIN' => $s('PIN'), 'SPEED_DIAL' => $s('SPEED_DIAL'), 'REMARK' => $s('REMARK'),
            ],
        ];
    }, $rows);
}

/** Active employees (old "Employee List"). */
function eppAdbEmployees(): array
{
    return array_map(fn($r) => [
        'code'      => eppAdbStr($r['EMP_CODE']),
        'name'      => preg_replace('/\s+/', ' ', trim(eppAdbStr($r['TITLE_DESC']) . ' ' . eppAdbStr($r['EMP_FNAME']) . ' ' . eppAdbStr($r['EMP_MNAME']) . ' ' . eppAdbStr($r['EMP_LNAME']))),
        'company'   => eppAdbStr($r['PAY_SITE']),
        'group'     => eppAdbStr($r['PGRP_DESC']),
        'mobile'    => eppAdbStr($r['MOBILE_NO']),
        'email'     => eppAdbStr($r['EMAIL_ID_OFF']),
        'city'      => eppAdbStr($r['CUR_CITY']),
        'speedDial' => eppAdbStr($r['TEL_EXTN']),
    ], multiRec(
        "SELECT E.EMP_CODE, T.TITLE_DESC, E.EMP_FNAME, E.EMP_MNAME, E.EMP_LNAME, E.PAY_SITE, G.PGRP_DESC,
                E.MOBILE_NO, E.EMAIL_ID_OFF, E.CUR_CITY, E.TEL_EXTN
           FROM BCS_EMPLOYEE E
           LEFT JOIN BCS_TITLE T ON T.TITLE_ID = E.TITLE_ID
           LEFT JOIN BCS_PAYROLL_GROUPS G ON G.PGRP_CODE = E.PROC_GROUP
          WHERE E.STATUS = 'A'
          ORDER BY E.PAY_SITE, E.PROC_GROUP, E.EMP_CODE"
    ) ?: []);
}

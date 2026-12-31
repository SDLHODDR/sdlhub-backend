<?php
/*
 * EPP > Admin > Transaction > Nominee Mail (old nominee_mail.php, nomineeform_sv.php?sendMailManually).
 *
 * Choose a site (the user's sites, BCS_USER_SITE) and a payroll group: its active employees
 * (work site) are listed with their office e-mail, joining date and ESI / NON ESI (from
 * BCS_EMP_NOMINEE.EMP_FLAG, ESI when none); rows already mailed (MAIL_DATE) are marked.
 *
 * Send Mail, for each ticked employee, as the old page:
 *   - BCS_EMP_NOMINEE: EMP_FLAG = <company>_<ESI|NON_ESI>, STATUS 'N'; a new AUTH_KEY and
 *     MAIL_DATE when the employee had no key yet (row added when there is none),
 *   - the cover-letter mail (same subject, text, nomination form link and attachment
 *     assets/tran_doc/nominee/<flag>_202106_CoverLetter.pdf, of the old EPP folder that the
 *     mail job runs from) queued in BCS_MAILBOX_EPP for the employee's office e-mail.
 * Only when EPP_NOMINEE_MAIL=1 in .env, as the mails go to the employees.
 */

require_once __DIR__ . "/../item/itemCommon.php";

const EPP_NOM_PROC = 'nominee_mail';
const EPP_NOM_SCREEN = 'Nominee Mail';
const EPP_NOM_SUBJECT = 'Cover letter for Covid death policy';
const EPP_NOM_FORM_URL = 'http://hrms.sdlindia.com/nomineeform.php';

/** The user's sites: [{value, label}]. */
function eppNomSites(string $empCode): array
{
    return array_map(fn($r) => ['value' => trim($r['S']), 'label' => trim($r['S'])], multiRec(
        "SELECT DISTINCT TRIM(SITE_CODE) AS S FROM BCS_USER_SITE WHERE NVL(STATUS, 'A') = 'A' AND TRIM(USER_ID) = :p_emp ORDER BY 1",
        [':p_emp' => $empCode]
    ) ?: []);
}

/** Stops unless $site is one of the user's sites. */
function eppNomCheckSite(string $site, string $empCode): void
{
    if ($site === '' || !in_array($site, array_column(eppNomSites($empCode), 'value'), true)) {
        apiResponse(false, "Please select one of your sites.", null, 400, ['site' => "Please select one of your sites."]);
    }
}

/** Payroll groups of the site's active employees: [{value, label}]. */
function eppNomGroups(string $site): array
{
    return array_map(fn($r) => [
        'value' => trim($r['V']),
        'label' => trim($r['V']) . ' - ' . trim(html_entity_decode((string)$r['D'], ENT_QUOTES)),
    ], multiRec(
        "SELECT DISTINCT E.PROC_GROUP AS V, P.PGRP_DESC AS D
           FROM BCS_EMPLOYEE E JOIN BCS_PAYROLL_GROUPS P ON P.PGRP_CODE = E.PROC_GROUP
          WHERE E.WORK_SITE = :p_site AND E.STATUS = 'A'
          ORDER BY 1",
        [':p_site' => $site]
    ) ?: []);
}

/** Active employees of the site and group, with their nominee mail state. */
function eppNomEmployees(string $site, string $group): array
{
    return array_map(function ($r) {
        $s = fn($k) => trim(html_entity_decode((string)($r[$k] ?? ''), ENT_QUOTES));
        return [
            'code'     => $s('EMP_CODE'),
            'name'     => preg_replace('/\s+/', ' ', $s('NM')),
            'email'    => $s('EMAIL_ID_OFF'),
            'doj'      => $s('DOJ'),
            'esi'      => substr($s('EMP_FLAG'), -7) === 'NON_ESI' ? 'NON_ESI' : 'ESI',
            'mailedOn' => $s('MAIL_ON'),
        ];
    }, multiRec(
        "SELECT E.EMP_CODE, E.EMP_FNAME || ' ' || E.EMP_MNAME || ' ' || E.EMP_LNAME AS NM, E.EMAIL_ID_OFF,
                TO_CHAR(E.DATE_JOIN, 'YYYY-MM-DD') AS DOJ, N.EMP_FLAG, TO_CHAR(N.MAIL_DATE, 'DD-Mon-YYYY') AS MAIL_ON
           FROM BCS_EMPLOYEE E
           LEFT JOIN BCS_EMP_NOMINEE N ON N.EMP_CODE = E.EMP_CODE
          WHERE E.PROC_GROUP = :p_grp AND E.STATUS = 'A' AND E.WORK_SITE = :p_site
          ORDER BY E.EMP_CODE",
        [':p_grp' => $group, ':p_site' => $site]
    ) ?: []);
}

/** The old page's mail text for an employee. */
function eppNomMailBody(string $name, string $url): string
{
    return '
		Dear,<br>

		' . ucwords(strtolower($name)) . '<br><br>

		PFA herewith the cover letter for Health Insurance, Accident Insurance and Covid death Insurance. A detail letter regarding the entitlements under
		the scheme shall follow soon.
		<br><br>

		Following is the link for your Nomination form. Kindly follow the below mentioned steps one by one to complete the nomination procedure.
		<br><br>

		Kindly fill this nomination form completely. (Please note nominee can only be an adult person.
		i.e., He/She should have completed the age of 18 yrs. As on 31/05/2021.) <br><br>

		Take a print of the completely filled form.<br>
		Put your signatures along with the signature of 1 witness (Witness should be a person other than the nominated person.)<br>
		Upload the signed Nomination form on the same link.<br><br>
		Send the hard copy of this nomination form to our Panvel Factory <br>
		(Address - Shree Dhootapapeshwar Ltd., Near Ballaleshwar Mandir, Veer Savarkar chowk, Panvel, Raigad - 410 206.),
		addressed to Mr. Avinash G. Thakur (Sr. Manager - Administration).

		<br><br>
		' . $url . '
		<br><br>

		In case of any queries feel free to contact the undersigned.

		<br><br>

		Best Regards,<br><br>

		Dr. Mandar Mone,<br>
		H. R. Manager<br>
		SHREE DHOOTAPAPESHWAR LTD.,<br>
		Email - career@teamsdl.in<br>
		Website - http://www.sdlindia.com<br>
		Contact - 022 62346326
		<br><br>

		Note: This is a system generated Email, please do not reply to it. It is also subject to E & O.E.<br><br>';
}

/** Queues one mail in BCS_MAILBOX_EPP (body in 3500-character parts, as the old bcs_bulk_mail). */
function eppNomQueueMail(string $to, string $subject, string $body, array $attachments, string $descr, string $empCode): void
{
    $mb = [':p_sub' => trim($subject), ':p_by' => mb_substr(mb_strtoupper($empCode), 0, 10), ':p_descr' => mb_substr($descr, 0, 50), ':o_id' => ''];
    for ($i = 0; $i < 5; $i++) {
        $mb[":p_b{$i}"] = trim(substr($body, $i * 3500, 3500));
    }
    eppTaskExec(
        "INSERT INTO BCS_MAILBOX_EPP (SUBJECT, MAIL_BODY, MAIL_BODY1, MAIL_BODY2, MAIL_BODY3, MAIL_BODY4, ATTACHMENT, STATUS, CHG_ON, CHG_BY, MAIL_DESCR)
         VALUES (:p_sub, :p_b0, :p_b1, :p_b2, :p_b3, :p_b4, NULL, 'N', SYSDATE, :p_by, :p_descr) RETURNING TO_CHAR(ID) INTO :o_id",
        $mb,
        [':o_id']
    );
    foreach ($attachments as $att) {
        $ab = [':p_id' => $mb[':o_id'], ':p_att' => $att];
        eppTaskExec("INSERT INTO BCS_MAILBOX_EPP_ATTACHMENT (MAIL_ID, ATTACHMENT) VALUES (TO_NUMBER(:p_id), :p_att)", $ab);
    }
    $db = [':p_id' => $mb[':o_id'], ':p_to' => $to];
    eppTaskExec("INSERT INTO BCS_MAILBOX_EPP_DETAILS (MAIL_ID, EMAIL_TO, EMAIL_CC, EMAIL_BCC) VALUES (TO_NUMBER(:p_id), :p_to, NULL, NULL)", $db);
}

<?php
/*
 * EPP > Admin > Payroll > Loans (old loans.php, BCS_LOANS): employee loans of the login site's
 * employees (paid at the site).
 *
 * A loan is saved un-authorized (STATUS N); Send For Authorization raises its "loans" task
 * (STATUS T). Authorizing (eppLoanDecided, called by tasks/decideEppTask.php) does what the old
 * page did: creates the advance payment voucher (BCS_MISC_VOUCHER + _DET, tran id from
 * UTILITY_PROC.GET_TRANID for 'MV'), sets the loan Active with its balance = loan amount and
 * Reference Voucher No = the voucher, and raises the voucher's "misc_voucher_adv" task.
 * Rejecting sets the loan back to N.
 *
 * Changes to the old page:
 *   - only un-authorized loans can be changed (the old page let an authorized loan, whose
 *     voucher was already made, or one awaiting authorization be changed and set back to N)
 *   - the voucher uses the loan's own Loan Account / Cost Center (the old page always took the
 *     scheme's, ignoring the form); the scheme's are used when the loan's are blank
 *   - Balance is worked out as Loan Amount - Recover Amount on the server too
 *   - documents are stored under a random name (uploads/epp/loans), not <loan no>.<ext>
 *
 * Access: users with the page's screen; checkers of the loans task may view.
 */

require_once __DIR__ . "/../vendor/vendorCommon.php";
require_once __DIR__ . "/../../config/path.php"; // DOCUMENT_ROOT, documentRootPath()

const EPP_LOAN_PROC = 'loans.php';
const EPP_LOAN_TASK = 'loans';
const EPP_LOAN_VOUCHER_TASK = 'misc_voucher_adv';
const EPP_LOAN_TABLE = 'BCS_LOANS';

const EPP_LOAN_DOC_DIR = "uploads/epp/loans";
const EPP_LOAN_DOC_LEGACY_DIR = "assets/tran_doc/loan"; // old EPP uploads (on the old EPP server)
const EPP_LOAN_DOC_MAX_BYTES = 2 * 1024 * 1024;         // PHP upload_max_filesize on this server is 2M
const EPP_LOAN_DOC_TYPES = [                            // extension => accepted content types
    'pdf'  => ['application/pdf'],
    'doc'  => ['application/msword', 'application/vnd.ms-office', 'application/octet-stream'],
    'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip', 'application/octet-stream'],
    'xls'  => ['application/vnd.ms-excel', 'application/vnd.ms-office', 'application/octet-stream'],
    'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip', 'application/octet-stream'],
    'jpg'  => ['image/jpeg'],
    'jpeg' => ['image/jpeg'],
    'png'  => ['image/png'],
];

/** Form fields: column => [label, type, required]. */
const EPP_LOAN_FIELDS = [
    'ISSUE_DATE'     => ['Application Date', 'date', true],
    'EMP_CODE'       => ['Employee', 'select', true],
    'SCHEME_NO'      => ['Scheme No', 'select', true],
    'INTEREST'       => ['Interest Percentage', 'number', true],
    'ACCT_CODE_LOAN' => ['Loan Account', 'select', false],
    'CCTR_CODE_LOAN' => ['Cost Center', 'select', false],
    'BANK_CODE'      => ['Bank Code', 'select', true],
    'PAY_MODE'       => ['Payment Mode', 'select', true],
    'LOAN_AMT'       => ['Loan Amount', 'number', true],
    'TERM'           => ['Term (In Months)', 'number', true],
    'START_RECO'     => ['Recovery Start Date', 'date', true],
    'MON_INST'       => ['EMI', 'number', true],
    'RECOVER_AMT'    => ['Recover Amount', 'number', false],
    'LOAN_NO_REF'    => ['Reference Voucher No', 'text', false],
    'REMARKS'        => ['Remarks', 'text', false],
];

/** 'edit' / 'view' (403 otherwise). */
function eppLoanAccess(string $empCode, bool $needEdit = false): string
{
    return eppVndAccess($empCode, EPP_LOAN_PROC, EPP_LOAN_TASK, 'loans', $needEdit);
}

/** The login site; 400 when none is chosen. */
function eppLoanSite(): string
{
    $site = trim(eppTaskSite());
    if ($site === '') {
        apiResponse(false, "Please select the EPP site first.", null, 400);
    }
    return $site;
}

/** Number as text, 0.5 not .5. */
function eppLoanNum($value): string
{
    $value = trim((string)($value ?? ''));
    return str_starts_with($value, '.') ? "0{$value}" : $value;
}

/** The change-date column (the old table names it CHG_0N, with a zero). */
function eppLoanChgCol(): string
{
    $cols = eppVndSizes([EPP_LOAN_TABLE])[EPP_LOAN_TABLE] ?? [];
    return isset($cols['CHG_0N']) ? 'CHG_0N' : 'CHG_ON';
}

/**
 * Loans of the site's employees (the picker and the table view), newest first:
 * [{code, label, empCode, empName, scheme, issueDate, loanAmt, term, emi, balance, status, changedOn, changedBy}].
 */
function eppLoanList(string $site): array
{
    $chg = eppLoanChgCol();
    return array_map(fn($r) => [
        'code'      => trim((string)$r['LOAN_NO']),
        'label'     => trim((string)$r['LOAN_NO']) . ' - ' . trim((string)$r['EMP_CODE']) . ' - ' . trim((string)$r['NAME']),
        'empCode'   => trim((string)$r['EMP_CODE']),
        'empName'   => trim((string)$r['NAME']),
        'scheme'    => trim((string)($r['SCHEME_NO'] ?? '')),
        'issueDate' => (string)($r['ISSUE_TXT'] ?? ''),
        'loanAmt'   => eppLoanNum($r['LOAN_AMT']),
        'term'      => eppLoanNum($r['TERM']),
        'emi'       => eppLoanNum($r['MON_INST']),
        'balance'   => eppLoanNum($r['BALANCE_AMT']),
        'status'    => trim((string)$r['STATUS']) ?: 'N',
        'changedOn' => (string)($r['CHANGED_ON'] ?? ''),
        'changedBy' => trim((string)($r['CHG_BY'] ?? '')),
    ], multiRec(
        "SELECT L.LOAN_NO, L.EMP_CODE, TRIM(E.EMP_FNAME) || ' ' || TRIM(E.EMP_LNAME) AS NAME,
                TRIM(L.SCHEME_NO) AS SCHEME_NO, TO_CHAR(L.ISSUE_DATE, 'DD-Mon-YYYY') AS ISSUE_TXT,
                L.LOAN_AMT, L.TERM, L.MON_INST, L.BALANCE_AMT, TRIM(L.STATUS) AS STATUS,
                TO_CHAR(L.{$chg}, 'DD-Mon-YYYY') AS CHANGED_ON, TRIM(L.CHG_BY) AS CHG_BY
           FROM " . EPP_LOAN_TABLE . " L JOIN BCS_EMPLOYEE E ON TRIM(E.EMP_CODE) = TRIM(L.EMP_CODE)
          WHERE TRIM(E.PAY_SITE) = :p_site
          ORDER BY L.LOAN_NO DESC",
        [':p_site' => $site]
    ) ?: []);
}

/** The form's lists for the site. */
function eppLoanOptions(string $site): array
{
    return [
        'employees' => eppVndOpts(multiRec(
            "SELECT TRIM(EMP_CODE) AS V, TRIM(EMP_FNAME) || ' ' || TRIM(EMP_LNAME) AS D
               FROM BCS_EMPLOYEE WHERE TRIM(PAY_SITE) = :p_site ORDER BY EMP_CODE",
            [':p_site' => $site]
        ) ?: []),
        'schemes' => eppVndOpts(multiRec(
            "SELECT TRIM(SCHEME_NO) AS V, DESCR AS D FROM BCS_LOAN_SCHEME WHERE STATUS = 'A' ORDER BY DESCR"
        ) ?: []),
        'accounts' => eppVndOpts(multiRec(
            "SELECT TRIM(ACCT_CODE) AS V, DESCR AS D FROM BCS_ACCOUNTS WHERE STATUS = 'A' ORDER BY ACCT_CODE"
        ) ?: []),
        'banks' => eppVndOpts(multiRec(
            "SELECT TRIM(S.BANK_CODE) AS V, B.SH_NAME AS D
               FROM BCS_BANK B JOIN BCS_BANK_SITES S ON TRIM(S.BANK_CODE) = TRIM(B.BANK_CODE)
              WHERE TRIM(S.SITE_CODE) = :p_site AND B.STATUS = 'A'
              ORDER BY S.BANK_CODE",
            [':p_site' => $site]
        ) ?: []),
        'payModes' => eppVndOpts(multiRec(
            "SELECT TRIM(PAYMOD_CODE) AS V, PAYMOD_DESC AS D FROM BCS_PAYMENT_MODE ORDER BY PAYMOD_DESC"
        ) ?: [], true),
    ];
}

/** A scheme's interest, loan account and cost center (old loans_sv.php?getData); null when not found. */
function eppLoanScheme(string $scheme): ?array
{
    $r = multiRec(
        "SELECT INTEREST, TRIM(ACCT_CODE_LOAN) AS ACCT_CODE_LOAN, TRIM(CCTR_CODE_LOAN) AS CCTR_CODE_LOAN,
                TRIM(ACCT_CODE_PAY) AS ACCT_CODE_PAY, TRIM(CCTR_CODE_PAY) AS CCTR_CODE_PAY
           FROM BCS_LOAN_SCHEME WHERE TRIM(SCHEME_NO) = :p_scheme",
        [':p_scheme' => $scheme]
    )[0] ?? null;
    return $r ? [
        'interest'   => eppLoanNum($r['INTEREST']),
        'acct'       => (string)($r['ACCT_CODE_LOAN'] ?? ''),
        'cctr'       => (string)($r['CCTR_CODE_LOAN'] ?? ''),
        'acctPay'    => (string)($r['ACCT_CODE_PAY'] ?? ''),
        'cctrPay'    => (string)($r['CCTR_CODE_PAY'] ?? ''),
    ] : null;
}

/** A loan of the site's employees: the record for the page; null when not found. */
function eppLoanGet(string $loanNo, string $site): ?array
{
    if ($loanNo === '') {
        return null;
    }
    $chg = eppLoanChgCol();
    $r = multiRec(
        "SELECT L.LOAN_NO, TRIM(L.STATUS) AS STATUS, TRIM(L.EMP_CODE) AS EMP_CODE,
                TRIM(E.EMP_FNAME) || ' ' || TRIM(E.EMP_LNAME) AS EMP_NAME,
                TO_CHAR(L.ISSUE_DATE, 'YYYY-MM-DD') AS ISSUE_DATE, TO_CHAR(L.START_RECO, 'YYYY-MM-DD') AS START_RECO,
                TRIM(L.SCHEME_NO) AS SCHEME_NO, L.INTEREST, TRIM(L.ACCT_CODE_LOAN) AS ACCT_CODE_LOAN,
                TRIM(L.CCTR_CODE_LOAN) AS CCTR_CODE_LOAN, TRIM(L.BANK_CODE) AS BANK_CODE, TRIM(L.PAY_MODE) AS PAY_MODE,
                L.LOAN_AMT, L.TERM, L.MON_INST, L.RECOVER_AMT, L.BALANCE_AMT, L.LOAN_NO_REF, L.REMARKS, L.DOC_URL,
                TO_CHAR(L.{$chg}, 'DD-Mon-YYYY HH:MI AM') AS CHANGED_ON, L.CHG_BY, NVL(GET_EMP_NAME(L.CHG_BY), L.CHG_BY) AS CHANGED_BY
           FROM " . EPP_LOAN_TABLE . " L JOIN BCS_EMPLOYEE E ON TRIM(E.EMP_CODE) = TRIM(L.EMP_CODE)
          WHERE TRIM(L.LOAN_NO) = :p_loan AND TRIM(E.PAY_SITE) = :p_site",
        [':p_loan' => $loanNo, ':p_site' => $site]
    )[0] ?? null;
    if (!$r) {
        return null;
    }
    $values = [];
    foreach (array_keys(EPP_LOAN_FIELDS) as $col) {
        $value = $r[$col] ?? '';
        $values[$col] = in_array($col, ['INTEREST', 'LOAN_AMT', 'MON_INST', 'RECOVER_AMT'], true)
            ? eppLoanNum($value) : trim((string)$value);
    }
    $values['BALANCE_AMT'] = eppLoanNum($r['BALANCE_AMT']);
    $acct = $values['ACCT_CODE_LOAN'];

    return [
        'code'      => trim((string)$r['LOAN_NO']),
        'status'    => (string)($r['STATUS'] ?: 'N'),
        'empName'   => trim((string)$r['EMP_NAME']),
        'values'    => $values,
        'cctrs'     => eppVndCctrs($acct),
        'document'  => trim((string)($r['DOC_URL'] ?? '')) !== '' ? basename((string)$r['DOC_URL']) : '',
        'changedOn' => (string)($r['CHANGED_ON'] ?? ''),
        'changedBy' => trim((string)($r['CHANGED_BY'] ?? '')),
        'openTask'  => eppVndOpenTask(EPP_LOAN_TASK, trim((string)$r['LOAN_NO'])),
    ];
}

/**
 * The uploaded document (field "document"), checked: {tmp, ext} or null when none.
 * Ends the request with a field error when it isn't acceptable.
 */
function eppLoanUploaded(): ?array
{
    $file = $_FILES['document'] ?? null;
    $error = $file['error'] ?? UPLOAD_ERR_NO_FILE;
    if (!$file || $error === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    $tooBig = "The document must not be larger than 2 MB.";
    $allowed = "Only PDF, Word, Excel, JPG and PNG files are allowed.";
    if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
        apiResponse(false, $tooBig, null, 400, ['document' => $tooBig]);
    }
    $tmp = (string)($file['tmp_name'] ?? '');
    if ($error !== UPLOAD_ERR_OK || !is_uploaded_file($tmp)) {
        apiResponse(false, "The document could not be uploaded. Please try again.", null, 400, ['document' => "The document could not be uploaded."]);
    }
    $ext = strtolower(pathinfo(basename((string)$file['name']), PATHINFO_EXTENSION));
    if (!isset(EPP_LOAN_DOC_TYPES[$ext])) {
        apiResponse(false, $allowed, null, 400, ['document' => $allowed]);
    }
    if (($file['size'] ?? 0) > EPP_LOAN_DOC_MAX_BYTES) {
        apiResponse(false, $tooBig, null, 400, ['document' => $tooBig]);
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmp) ?: '';
    if (!in_array($mime, EPP_LOAN_DOC_TYPES[$ext], true)) {
        apiResponse(false, $allowed, null, 400, ['document' => $allowed]);
    }
    return ['tmp' => $tmp, 'ext' => $ext];
}

/** Stores a checked document under a random name; returns its path (relative to DOCUMENT_ROOT). */
function eppLoanStore(array $doc): string
{
    $relativeDir = EPP_LOAN_DOC_DIR . '/' . date('Y/m');
    $dir = documentRootPath($relativeDir);
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException("Unable to create the folder " . $relativeDir);
    }
    $relativePath = $relativeDir . '/loan_' . bin2hex(random_bytes(12)) . '.' . $doc['ext'];
    if (!move_uploaded_file($doc['tmp'], documentRootPath($relativePath))) {
        throw new RuntimeException("Unable to store the uploaded document.");
    }
    return $relativePath;
}

/** The full path of a stored document ('' when it isn't on this server). */
function eppLoanDocPath(string $path): string
{
    if ($path === '' || strpos($path, '..') !== false) {
        return '';
    }
    if (strpos($path, EPP_LOAN_DOC_DIR . '/') === 0) {
        return documentRootPath($path);
    }
    if (strpos($path, EPP_LOAN_DOC_LEGACY_DIR . '/') === 0 && !empty($_ENV['EPP_OLD_ROOT'])) {
        return rtrim($_ENV['EPP_OLD_ROOT'], '/') . '/' . $path;
    }
    return '';
}

/** Removes a document this server stored (not old EPP files). */
function eppLoanDeleteDoc(string $path): void
{
    if (strpos($path, EPP_LOAN_DOC_DIR . '/') === 0 && strpos($path, '..') === false && is_file(documentRootPath($path))) {
        @unlink(documentRootPath($path));
    }
}

/**
 * The loans task was decided (tasks/decideEppTask.php, inside its transaction). Authorized:
 * the advance payment voucher, the loan Active, the voucher's task. Rejected: the loan back to N.
 */
function eppLoanDecided(string $loanNo, string $decision, string $empCode): void
{
    $by = mb_substr($empCode, 0, 10);
    if ($decision !== 'C') {
        $b = [':p_loan' => $loanNo];
        eppTaskExec("UPDATE " . EPP_LOAN_TABLE . " SET STATUS = 'N' WHERE TRIM(LOAN_NO) = :p_loan AND TRIM(STATUS) = 'T'", $b);
        return;
    }

    $loan = multiRec(
        "SELECT TRIM(LOAN_NO) AS LOAN_NO, TRIM(EMP_CODE) AS EMP_CODE, TRIM(SCHEME_NO) AS SCHEME_NO,
                TO_CHAR(ISSUE_DATE, 'YYYY-MM-DD') AS ISSUE_DATE, LOAN_AMT, REMARKS,
                TRIM(ACCT_CODE_LOAN) AS ACCT_CODE_LOAN, TRIM(CCTR_CODE_LOAN) AS CCTR_CODE_LOAN,
                NVL(GET_EMP_NAME(EMP_CODE), EMP_CODE) AS EMP_NAME
           FROM " . EPP_LOAN_TABLE . " WHERE TRIM(LOAN_NO) = :p_loan AND TRIM(STATUS) = 'T'",
        [':p_loan' => $loanNo]
    )[0] ?? null;
    if (!$loan) {
        throw new RuntimeException("eppLoanDecided: loan {$loanNo} isn't awaiting authorization");
    }
    $site = trim(eppTaskSite());
    $year = trim((string)($_SESSION['epp_context']['year'] ?? ''));
    if ($site === '' || $year === '') {
        apiResponse(false, "Please select the EPP site first.", null, 400);
    }
    $company = multiRec(
        "SELECT TRIM(A.FIN_ENTITY) AS FIN_ENTITY, TRIM(B.CURR_CODE) AS CURR_CODE, C.STD_EXCHRT
           FROM BCS_SITE A JOIN BCS_FINENT B ON B.FIN_ENTITY = A.FIN_ENTITY
           LEFT JOIN BCS_CURRENCY C ON C.CURR_CODE = B.CURR_CODE
          WHERE TRIM(A.SITE_CODE) = :p_site",
        [':p_site' => $site]
    )[0] ?? null;
    $scheme = eppLoanScheme((string)$loan['SCHEME_NO']) ?? ['acct' => '', 'cctr' => '', 'acctPay' => '', 'cctrPay' => ''];
    $tranId = trim((string)(multiRec(
        "SELECT UTILITY_PROC.GET_TRANID(:p_site, :p_year, 'MV') AS TRAN_ID FROM DUAL",
        [':p_site' => $site, ':p_year' => $year]
    )[0]['TRAN_ID'] ?? ''));
    if ($tranId === '' || !$company) {
        throw new RuntimeException("eppLoanDecided: no voucher number / company for site {$site}");
    }

    $amount = eppLoanNum($loan['LOAN_AMT']);
    $remarks = $loan['REMARKS'] ?? null;
    $vb = [
        ':p_tran' => $tranId, ':p_emp' => $loan['EMP_CODE'], ':p_loan' => $loan['LOAN_NO'], ':p_issue' => $loan['ISSUE_DATE'],
        ':p_acct' => $scheme['acctPay'] ?: null, ':p_cctr' => $scheme['cctrPay'] ?: null, ':p_amt' => $amount,
        ':p_rem' => $remarks, ':p_curr' => $company['CURR_CODE'], ':p_rate' => eppLoanNum($company['STD_EXCHRT'] ?? '1') ?: '1',
        ':p_site' => $site, ':p_fin' => $company['FIN_ENTITY'], ':p_by' => $by,
    ];
    eppTaskExec(
        "INSERT INTO BCS_MISC_VOUCHER (TRAN_ID, TRAN_DATE, EFF_DATE, TRAN_TYPE, SUNDRY_CODE, VOUCH_TYPE, BILL_NO, BILL_DATE,
                ACCT_CODE_AP, CCTR_CODE_AP, DUE_DATE, BILL_AMT, REMARKS, TAX_AMT, TOT_AMT, CONFIRMED, CURR_CODE, EXCH_RATE,
                SUNDRY_TYPE, SITE_CODE, FIN_ENTITY, CHG_ON, CHG_BY)
         VALUES (:p_tran, SYSDATE, SYSDATE, 'AV', :p_emp, 'P', :p_loan, TO_DATE(:p_issue, 'YYYY-MM-DD'),
                :p_acct, :p_cctr, ADD_MONTHS(TO_DATE(:p_issue, 'YYYY-MM-DD'), 12), TO_NUMBER(:p_amt), :p_rem, 0, TO_NUMBER(:p_amt),
                'T', :p_curr, TO_NUMBER(:p_rate), 'E', :p_site, :p_fin, SYSDATE, :p_by)",
        $vb
    );
    $db = [
        ':p_tran' => $tranId, ':p_emp' => $loan['EMP_CODE'],
        ':p_acct' => ($loan['ACCT_CODE_LOAN'] ?: $scheme['acct']) ?: null,
        ':p_cctr' => ($loan['ACCT_CODE_LOAN'] ? $loan['CCTR_CODE_LOAN'] : $scheme['cctr']) ?: null,
        ':p_amt' => $amount, ':p_rem' => $remarks,
    ];
    eppTaskExec(
        "INSERT INTO BCS_MISC_VOUCHER_DET (TRAN_ID, EMP_CODE, SUNDRY_TYPE_FOR, ACCT_CODE, AMOUNT, CCTR_CODE, BILL_AMT, REMARKS)
         VALUES (:p_tran, :p_emp, 'E', :p_acct, TO_NUMBER(:p_amt), :p_cctr, TO_NUMBER(:p_amt), :p_rem)",
        $db
    );
    $lb = [':p_tran' => mb_substr($tranId, 0, 15), ':p_loan' => $loan['LOAN_NO']];
    eppTaskExec(
        "UPDATE " . EPP_LOAN_TABLE . " SET STATUS = 'A', BALANCE_AMT = LOAN_AMT, LOAN_NO_REF = :p_tran
          WHERE TRIM(LOAN_NO) = :p_loan",
        $lb
    );
    eppTaskRaise(EPP_LOAN_VOUCHER_TASK, $tranId, (string)$loan['EMP_NAME'], $empCode);
}

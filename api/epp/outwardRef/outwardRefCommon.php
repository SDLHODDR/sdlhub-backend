<?php
/*
 * EPP > Admin > Transaction > Outward Reference (old outward_ref.php / outward_sv.php
 * saveDataRef): takes a reference number for a letter going out. Helpers shared by the
 * outwardRef/ endpoints.
 *
 *   BCS_OUTWARD_REF  the reference: OUTWARD_DATE, OUTWARD_TYPE (BCS_OUTWARD_TYPE), DOC_REF,
 *                    DEPT_CODE, OUTWARD_FROM, OUTWARD_TO, PLACE, REMARKS, SITE_CODE,
 *                    REMARK_CANCEL (set = cancelled). ID from trigger BI_BCS_OUTWARD_REF.
 *   Each reference also has an outward (BCS_OUTWARD with DOC_REF = the reference) holding the
 *   mode, subject and documents (BCS_OUTWARD_DOCS, STATUS 'R'), as the old page.
 *
 * - Reference number: MMYY/SITE/DEPT SHORT CODE/TYPE/<sequence TRAN_OR_<site>_<year prefix>_SEQ>.
 * - Access: users whose EPP profiles have the screen (BCS_SUBMENU.PROC outward_ref.php); they
 *   see and choose only the departments given to them (BCS_USER_DEPT_ACCESS), at the EPP site.
 * - Text is saved in capitals. Dates are ISO (YYYY-MM-DD).
 */

require_once __DIR__ . "/../outward/outwardLib.php";

const EPP_ORF_PROC = 'outward_ref.php';
const EPP_ORF_MODES = ['COURIER', 'EMAIL', 'HAND DELIVERY'];   // as the old page
const EPP_ORF_MAX = ['to' => 100, 'place' => 100, 'subject' => 500, 'remarks' => 500, 'cancelRemark' => 100];

eppItemAccess($empCode, EPP_ORF_PROC, 'Outward Reference', null, true);

/** The EPP site and year: [site, frDate, toDate, year]; stops when not chosen. */
function eppOrfContext(): array
{
    $ctx = $_SESSION['epp_context'] ?? [];
    $site = (string)($ctx['site'] ?? '');
    if ($site === '' || empty($ctx['frDate']) || empty($ctx['toDate']) || empty($ctx['year'])) {
        apiResponse(false, "Please choose your EPP year and site first.", null, 400);
    }
    return [$site, (string)$ctx['frDate'], (string)$ctx['toDate'], (string)$ctx['year']];
}

/** Departments given to the user (BCS_USER_DEPT_ACCESS), by name: [{value, label, short}]. */
function eppOrfDepts(string $empCode): array
{
    return array_map(fn($r) => [
        'value' => trim((string)$r['V']),
        'label' => trim((string)$r['D']),
        'short' => trim((string)($r['S'] ?? '')),
    ], multiRec(
        "SELECT D.DEPT_CODE AS V, D.DEPT_DESC AS D, D.SHORT_CODE AS S
           FROM HRMSLIVE.HR_DEPARTMENT D
          WHERE D.DEPT_CODE IN (SELECT A.DEPT_CODE FROM BCS_USER_DEPT_ACCESS A WHERE A.EMP_CODE = :p_emp)
          ORDER BY D.DEPT_DESC",
        [':p_emp' => $empCode]
    ) ?: []);
}

/** Outward types (BCS_OUTWARD_TYPE): [{value, label}]. */
function eppOrfTypes(): array
{
    return array_map(fn($r) => ['value' => trim((string)$r['V']), 'label' => trim((string)$r['D'])], multiRec(
        "SELECT TYPE_CODE AS V, TYPE_DESC AS D FROM BCS_OUTWARD_TYPE WHERE TYPE_CODE IS NOT NULL ORDER BY TYPE_DESC"
    ) ?: []);
}

/** Modes allowed here: [{value, label}] (those of BCS_IO_MODE among EPP_ORF_MODES). */
function eppOrfModes(): array
{
    $all = array_column(eppOutModes(), 'value');
    return array_values(array_map(fn($m) => ['value' => $m, 'label' => $m], array_filter(EPP_ORF_MODES, fn($m) => in_array($m, $all, true))));
}

/**
 * "From" of a department, as the old page: its active employees, the inward employee master
 * and those given the department: [{value, label}].
 */
function eppOrfEmps(string $dept): array
{
    return eppItemOpts(multiRec(
        "SELECT V, MAX(D) AS D FROM (
            SELECT EMP_CODE AS V, TRIM(EMP_FNAME || ' ' || EMP_LNAME) AS D FROM BCS_EMPLOYEE WHERE STATUS = 'A' AND DEPT_CODE = :p_dept
            UNION
            SELECT EMP_CODE AS V, TRIM(EMP_DESC) AS D FROM BCS_INWARD_EMPMST WHERE STATUS = 'A'
            UNION
            SELECT A.EMP_CODE AS V, (SELECT MAX(TRIM(E.EMP_FNAME || ' ' || E.EMP_LNAME)) FROM BCS_EMPLOYEE E WHERE E.EMP_CODE = A.EMP_CODE) AS D
              FROM BCS_USER_DEPT_ACCESS A WHERE A.DEPT_CODE = :p_dept
         ) WHERE V IS NOT NULL GROUP BY V ORDER BY V",
        [':p_dept' => $dept]
    ));
}

/** Errors of a from / to date range (at most EPP_OUT_LIST_DAYS days). */
function eppOrfRangeErrors(string $from, string $to): array
{
    return eppOutRangeErrors($from, $to);
}

/**
 * Reference row SELECT: R = BCS_OUTWARD_REF, O = its (first) outward. Binds :p_emp (the
 * user's departments) and :p_site.
 */
const EPP_ORF_SELECT = "SELECT R.ID, TO_CHAR(R.OUTWARD_DATE, 'YYYY-MM-DD') AS DT, R.DOC_REF, TRIM(R.OUTWARD_TYPE) AS OUTWARD_TYPE,
            (SELECT MAX(T.TYPE_DESC) FROM BCS_OUTWARD_TYPE T WHERE T.TYPE_CODE = R.OUTWARD_TYPE) AS TYPE_NAME,
            TRIM(R.DEPT_CODE) AS DEPT_CODE,
            (SELECT MAX(D.DEPT_DESC) FROM HRMSLIVE.HR_DEPARTMENT D WHERE D.DEPT_CODE = R.DEPT_CODE) AS DEPT_NAME,
            TRIM(R.OUTWARD_FROM) AS FROM_EMP,
            NVL((SELECT MAX(TRIM(E.EMP_FNAME || ' ' || E.EMP_LNAME)) FROM BCS_EMPLOYEE E WHERE E.EMP_CODE = R.OUTWARD_FROM),
                (SELECT MAX(M.EMP_DESC) FROM BCS_INWARD_EMPMST M WHERE M.EMP_CODE = R.OUTWARD_FROM)) AS FROM_NAME,
            R.OUTWARD_TO, R.PLACE, R.REMARKS, R.REMARK_CANCEL, R.SITE_CODE,
            O.ID AS OUTWARD_ID, O.IOMOD_DESC, O.OUTWARD_SUB, O.RECPT_NO
       FROM BCS_OUTWARD_REF R
       LEFT JOIN (SELECT X.DOC_REF, MIN(X.ID) AS OID FROM BCS_OUTWARD X WHERE X.DOC_REF IS NOT NULL GROUP BY X.DOC_REF) M
              ON M.DOC_REF = R.DOC_REF
       LEFT JOIN BCS_OUTWARD O ON O.ID = M.OID
      WHERE R.SITE_CODE = :p_site
        AND R.DEPT_CODE IN (SELECT A.DEPT_CODE FROM BCS_USER_DEPT_ACCESS A WHERE A.EMP_CODE = :p_emp)";

/** Documents of the references' outwards (the old page: those added here, STATUS 'R'): {outwardId: [{id, name}]}. */
function eppOrfDocs(array $outwardIds): array
{
    $ids = array_values(array_unique(array_filter(array_map('strval', $outwardIds), 'ctype_digit')));
    $out = [];
    foreach (array_chunk($ids, 500) as $chunk) {
        $rows = multiRec(
            "SELECT ID, OUTWARD_ID, NVL(DOC_NAME, DOC_PATH) AS NM, DOC_PATH FROM BCS_OUTWARD_DOCS
              WHERE OUTWARD_ID IN (" . implode(',', $chunk) . ") AND STATUS = 'R' AND DOC_PATH IS NOT NULL ORDER BY ID"
        ) ?: [];
        foreach ($rows as $r) {
            $name = basename((string)$r['NM']);
            if (!pathinfo($name, PATHINFO_EXTENSION)) {
                $name .= '.' . pathinfo((string)$r['DOC_PATH'], PATHINFO_EXTENSION);
            }
            $out[(string)$r['OUTWARD_ID']][] = ['id' => (string)$r['ID'], 'name' => $name];
        }
    }
    return $out;
}

/** A DB row as the page's record. */
function eppOrfRecord(array $r, array $docs): array
{
    $t = fn($k) => trim((string)($r[$k] ?? ''));
    $oid = $t('OUTWARD_ID');
    return [
        'id'           => $t('ID'),
        'date'         => $t('DT'),
        'docRef'       => $t('DOC_REF'),
        'type'         => $t('OUTWARD_TYPE'),
        'typeName'     => $t('TYPE_NAME'),
        'dept'         => $t('DEPT_CODE'),
        'deptName'     => $t('DEPT_NAME'),
        'fromEmp'      => $t('FROM_EMP'),
        'fromName'     => $t('FROM_NAME'),
        'to'           => $t('OUTWARD_TO'),
        'place'        => $t('PLACE'),
        'remarks'      => $t('REMARKS'),
        'mode'         => $t('IOMOD_DESC'),
        'subject'      => $t('OUTWARD_SUB'),
        'receiptNo'    => $t('RECPT_NO'),
        'cancelled'    => $t('REMARK_CANCEL') !== '',
        'cancelRemark' => $t('REMARK_CANCEL'),
        'outwardId'    => $oid,
        'docs'         => $oid !== '' ? ($docs[$oid] ?? []) : [],
    ];
}

/** One reference the user can see as the page's record, or null. */
function eppOrfGet(string $id, string $site, string $empCode): ?array
{
    if ($id === '' || !ctype_digit($id)) {
        return null;
    }
    $rows = multiRec(EPP_ORF_SELECT . " AND R.ID = TO_NUMBER(:p_id)", [':p_id' => $id, ':p_site' => $site, ':p_emp' => $empCode]);
    if (empty($rows)) {
        return null;
    }
    $oid = trim((string)($rows[0]['OUTWARD_ID'] ?? ''));
    return eppOrfRecord($rows[0], $oid !== '' ? eppOrfDocs([$oid]) : []);
}

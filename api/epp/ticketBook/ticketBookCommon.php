<?php
/*
 * Ticket Booking (old ticket_book.php): book / change a ticket of the chosen EPP site and
 * list the site's tickets. See ticketCommon.php.
 *
 * The person is an employee (pay site of the same company prefix as the EPP site), a person
 * of BCS_INWARD_EMPMST, or a free name (one already used, or typed in):
 *   "E:<code>"  employee / inward person (EMP_CODE saved with the name),
 *   "N:<name>"  a free name (no EMP_CODE).
 */

require_once __DIR__ . "/ticketCommon.php";

/** The form's lists: {persons, events, suppliers, modes, descs, classes}. */
function eppTkbOptions(string $site): array
{
    $persons = [];
    foreach (multiRec(
        "SELECT EMP_CODE AS V, EMP_CODE || ' - ' || EMP_FNAME || ' ' || EMP_LNAME AS D FROM BCS_EMPLOYEE
          WHERE STATUS = 'A' AND SUBSTR(PAY_SITE, 1, 3) = SUBSTR(:p_site, 1, 3)
         UNION
         SELECT EMP_CODE AS V, EMP_CODE || ' - ' || EMP_DESC AS D FROM BCS_INWARD_EMPMST WHERE EMP_CODE IS NOT NULL
         ORDER BY 1",
        [':p_site' => $site]
    ) ?: [] as $r) {
        $persons[] = ['value' => 'E:' . eppTktStr($r['V']), 'label' => preg_replace('/\s+/', ' ', eppTktStr($r['D']))];
    }
    foreach (multiRec(
        "SELECT DISTINCT TRIM(PERSON_NAME) AS V FROM BCS_TRVL_TICKET WHERE EMP_CODE IS NULL AND TRIM(PERSON_NAME) IS NOT NULL ORDER BY 1"
    ) ?: [] as $r) {
        $persons[] = ['value' => 'N:' . eppTktStr($r['V']), 'label' => eppTktStr($r['V'])];
    }
    $distinct = fn($col) => array_map(fn($r) => ['value' => eppTktStr($r['V']), 'label' => eppTktStr($r['V'])], multiRec(
        "SELECT DISTINCT TRIM({$col}) AS V FROM BCS_TRVL_TICKET WHERE TRIM({$col}) IS NOT NULL ORDER BY 1"
    ) ?: []);
    return [
        'persons'   => $persons,
        'events'    => eppTktOpts(multiRec("SELECT EVENT_ID AS V, EVENT_DESC AS D FROM BCS_EVENTS ORDER BY EVENT_DESC") ?: [], false),
        'suppliers' => eppTktSuppliers($site),
        'modes'     => array_map(fn($k, $v) => ['value' => $k, 'label' => $v], array_keys(EPP_TKT_MODES), EPP_TKT_MODES),
        'descs'     => $distinct('TRVL_DESC'),
        'classes'   => $distinct('TRVL_CLASS'),
    ];
}

/** List filters: persons and suppliers with tickets at the site. */
function eppTkbListOptions(string $site): array
{
    return [
        'persons'   => array_map(fn($r) => ['value' => eppTktStr($r['V']), 'label' => eppTktStr($r['V'])], multiRec(
            "SELECT DISTINCT PERSON_NAME AS V FROM BCS_TRVL_TICKET WHERE SITE_CODE = :p_site AND PERSON_NAME IS NOT NULL ORDER BY 1",
            [':p_site' => $site]
        ) ?: []),
        'suppliers' => eppTktOpts(multiRec(
            "SELECT DISTINCT A.SUPP_CODE AS V, A.SUPP_NAME AS D
               FROM BCS_SUPPLIER A JOIN BCS_SITE_SUPPLIER B ON B.SUPP_CODE = A.SUPP_CODE
              WHERE B.SITE_CODE = :p_site AND A.STATUS = 'A' AND NVL(A.BLACK_LIST, 'N') = 'N'
                AND EXISTS (SELECT 1 FROM BCS_TRVL_TICKET T WHERE T.SUPP_CODE = A.SUPP_CODE)
              ORDER BY 2",
            [':p_site' => $site]
        ) ?: []),
    ];
}

/** A ticket for the form: {code, values, docs, billed, status, cancelled, changedOn, changedBy}. */
function eppTkbRecord(array $t): array
{
    $s = fn($k) => eppTktStr($t[$k] ?? '');
    $person = $s('EMP_CODE') !== '' ? 'E:' . $s('EMP_CODE') : ($s('PERSON_NAME') !== '' ? 'N:' . $s('PERSON_NAME') : '');
    return [
        'code'       => $s('ID'),
        'personName' => $s('PERSON_NAME'),
        'status'     => $s('STATUS'),
        'billed'     => (int)$s('BILLED') > 0,
        'changedOn'  => $s('CHG_ON'),
        'changedBy'  => $s('CHG_BY'),
        'docs'       => eppTktDocs($s('ID')),
        'values'     => [
            'BOOK_DATE' => $s('BOOK_DATE'), 'PERSON' => $person, 'EVENT_ID' => $s('EVENT_ID'), 'SUPP_CODE' => $s('SUPP_CODE'),
            'TRVL_MODE' => $s('TRVL_MODE'), 'TRVL_LOC_FROM' => $s('TRVL_LOC_FROM'), 'TRVL_LOC' => $s('TRVL_LOC'),
            'TRVL_DESC' => $s('TRVL_DESC'), 'TRVL_DATE' => $s('TRVL_DATE'),
            'TRVL_DPAR' => $s('DPAR_TIME') === '00:00' ? '' : $s('DPAR_TIME'),
            'TRVL_ARVL' => $s('ARVL_DATE'), 'ARVL_TIME' => $s('ARVL_TIME') === '00:00' ? '' : $s('ARVL_TIME'),
            'TRVL_TFNO' => $s('TRVL_TFNO'), 'TRVL_CLASS' => $s('TRVL_CLASS'), 'TRVL_PNR' => $s('TRVL_PNR'),
            'REMARKS' => $s('REMARKS'), 'PERS_BOOK' => $s('PERS_BOOK') === 'Y' ? 'Y' : 'N',
            'TRVL_CANCEL' => ($s('TRVL_CANCEL') === 'Y' || $s('STATUS') === 'X') ? 'Y' : 'N',
            'TRVL_NOTUSE' => $s('STATUS') === 'X' ? 'Y' : 'N',
        ],
    ];
}

/** Tickets of the site travelling between two dates (Y-m-d), optionally for a person / supplier. */
function eppTkbList(string $site, string $from, string $to, string $person, string $supp): array
{
    $rows = multiRec(
        "WITH T AS (
            SELECT ID, PERSON_NAME, TRVL_LOC, TRVL_LOC_FROM, TO_CHAR(TRVL_DPAR, 'DD-Mon-YYYY HH24:MI') AS TRVL_DT,
                   TO_CHAR(TRVL_DATE, 'YYYY-MM-DD') AS TRVL_ISO, TRVL_DESC, TRVL_TFNO, TRVL_PNR, REMARKS, STATUS,
                   NVL(TRVL_CANCEL, STATUS) AS CANCEL_FLAG, BOOK_CONF, TRVL_DPAR
              FROM BCS_TRVL_TICKET
             WHERE TRVL_DATE BETWEEN TO_DATE(:p_from, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')
               AND PERSON_NAME = NVL(:p_person, PERSON_NAME)
               AND SUPP_CODE = NVL(:p_supp, SUPP_CODE)
               AND SITE_CODE = :p_site
         ),
         BL AS (
            SELECT D.TICKET_ID, B.TRAN_TYPE, MIN(B.REF_NO) AS REF_NO, MIN(B.VOUCHER_NO) AS VOUCHER_NO,
                   MIN(B.DEBIT_NOTE) AS DEBIT_NOTE, MIN(B.NET_AMT) AS NET_AMT
              FROM BCS_TRVL_BILLS_DET D JOIN BCS_TRVL_BILLS B ON B.ID = D.BILL_ID
             WHERE D.TICKET_ID IN (SELECT ID FROM T)
             GROUP BY D.TICKET_ID, B.TRAN_TYPE
         ),
         DC AS (
            SELECT TICKET_ID, LISTAGG(ID, ',') WITHIN GROUP (ORDER BY ID) AS DOC_IDS FROM BCS_TRVL_BILLS_DOC
             WHERE TICKET_ID IN (SELECT ID FROM T) AND DOC_PATH IS NOT NULL GROUP BY TICKET_ID
         )
         SELECT T.*, I.REF_NO AS INV_REF, I.VOUCHER_NO AS INV_VOUCHER, I.NET_AMT AS INV_AMT,
                C.REF_NO AS CN_REF, C.DEBIT_NOTE AS CN_NOTE, C.NET_AMT AS CN_AMT, DC.DOC_IDS
           FROM T
           LEFT JOIN BL I ON I.TICKET_ID = T.ID AND I.TRAN_TYPE = 'I'
           LEFT JOIN BL C ON C.TICKET_ID = T.ID AND C.TRAN_TYPE = 'C'
           LEFT JOIN DC ON DC.TICKET_ID = T.ID
          ORDER BY T.TRVL_DPAR DESC NULLS LAST, T.ID DESC",
        [':p_from' => $from, ':p_to' => $to, ':p_person' => $person, ':p_supp' => $supp, ':p_site' => $site]
    ) ?: [];
    return array_map(function ($r) {
        $s = fn($k) => eppTktStr($r[$k] ?? '');
        return [
            'code'       => $s('ID'),
            'travelDate' => $s('TRVL_DT'),
            'travelIso'  => $s('TRVL_ISO'),
            'person'     => $s('PERSON_NAME'),
            'tfno'       => $s('TRVL_TFNO'),
            'from'       => $s('TRVL_LOC_FROM'),
            'to'         => $s('TRVL_LOC'),
            'desc'       => $s('TRVL_DESC'),
            'pnr'        => $s('TRVL_PNR'),
            'remarks'    => $s('REMARKS'),
            'status'     => $s('STATUS'),
            'cancelled'  => $s('CANCEL_FLAG') === 'Y',
            'invRef'     => $s('INV_REF'),
            'invVoucher' => $s('INV_VOUCHER'),
            'invAmt'     => $s('INV_AMT'),
            'cnRef'      => $s('CN_REF'),
            'cnNote'     => $s('CN_NOTE'),
            'cnAmt'      => $s('CN_AMT'),
            'mailed'     => $s('BOOK_CONF') === 'Y',
            'docs'       => $s('DOC_IDS') === '' ? [] : explode(',', $s('DOC_IDS')),
        ];
    }, $rows);
}

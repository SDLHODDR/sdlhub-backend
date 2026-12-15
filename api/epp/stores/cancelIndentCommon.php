<?php
/*
 * EPP > Stores > Transaction > Cancel Indent (old cancel_indent.php; cancelled by indent_sv.php cancelIndent).
 *
 * Lists the chosen site's authorized, open indents (BCS_INDENT.STATUS 'O') dated on or before the date given,
 * whoever raised them; the ticked ones are cancelled (STATUS 'C', STATUS_DATE today), so Purchase > Enquiry no
 * longer offers their items. The eye icon shows an indent's details and items. An indent already taken into an
 * enquiry can still be cancelled, as before: the page shows which, and the enquiry isn't changed.
 *
 * Not carried over from the old page:
 * - cancelling checks each indent again (still open, of this site) inside one transaction: all or nothing;
 * - who cancelled it is kept (CHG_BY / CHG_ON).
 */

require_once __DIR__ . "/indentCommon.php";

const EPP_CIN_PROC = 'edit_cancel_indent.php'; // the page its menu entry names

function eppCinAccess(string $empCode): string
{
    return eppItemAccess($empCode, EPP_CIN_PROC, 'Cancel Indent', null, true);
}

/** "X", "X and 2 more", or '' from the first number and how many there are. */
function eppCinRefs(array $r, string $first, string $count): string
{
    $n = (int)($r[$count] ?? 0);
    return $n === 0 ? '' : trim((string)$r[$first]) . ($n > 1 ? ' and ' . ($n - 1) . ' more' : '');
}

/**
 * The site's open indents dated up to $upTo, oldest first: [{indNo, date, itemSer, dept, remarks, requestedBy,
 * approvedBy, confDate, lines, enquiry}] (enquiry: the active ones that took its items, or '').
 */
function eppCinIndents(string $site, string $upTo): array
{
    return array_map(fn($r) => [
        'indNo'       => trim((string)$r['IND_NO']),
        'date'        => (string)$r['DT'],
        'itemSer'     => trim((string)$r['ITEM_SER']) . ($r['SER_DESCR'] ? ' - ' . trim((string)$r['SER_DESCR']) : ''),
        'dept'        => trim((string)($r['DEPT_DESCR'] ?? '')),
        'remarks'     => trim((string)($r['REMARKS'] ?? '')),
        'requestedBy' => trim((string)($r['REQ_NAME'] ?? '')),
        'approvedBy'  => trim((string)($r['APRV_NAME'] ?? '')),
        'confDate'    => (string)($r['CONF_DT'] ?? ''),
        'lines'       => (int)$r['LINES'],
        'enquiry'     => eppCinRefs($r, 'ENQ_NO', 'ENQ_N'),
    ], multiRec(
        "SELECT N.IND_NO, TO_CHAR(N.IND_DATE, 'YYYY-MM-DD') AS DT, N.ITEM_SER, N.REMARKS,
                TO_CHAR(N.CONF_DATE, 'YYYY-MM-DD') AS CONF_DT,
                (SELECT MAX(I.DESCR) FROM BCS_ITEMSER I WHERE I.ITEM_SER = N.ITEM_SER) AS SER_DESCR,
                (SELECT MAX(D.DESCR) FROM BCS_DEPARTMENT D WHERE D.DEPT_CODE = N.DEPT_CODE) AS DEPT_DESCR,
                NVL(GET_EMP_NAME(N.EMP_CODE_REQ), N.EMP_CODE_REQ) AS REQ_NAME,
                NVL(GET_EMP_NAME(N.EMP_CODE_APRV), N.EMP_CODE_APRV) AS APRV_NAME,
                (SELECT COUNT(*) FROM BCS_INDENT_DETAILS D WHERE D.IND_NO = N.IND_NO) AS LINES, E.ENQ_NO, NVL(E.ENQ_N, 0) AS ENQ_N
           FROM BCS_INDENT N
           LEFT JOIN (SELECT X.IND_NO, MIN(X.ENQ_NO) AS ENQ_NO, COUNT(DISTINCT X.ENQ_NO) AS ENQ_N
                        FROM BCS_ENQUIRY_ITEMS X JOIN BCS_ENQUIRY Q ON Q.ENQ_NO = X.ENQ_NO
                       WHERE NVL(Q.STATUS, 'N') <> 'C'
                       GROUP BY X.IND_NO) E ON E.IND_NO = N.IND_NO
          WHERE N.SITE_CODE_ORI = :p_site AND N.STATUS = 'O' AND TRUNC(N.IND_DATE) <= TO_DATE(:p_upto, 'YYYY-MM-DD')
          ORDER BY N.IND_DATE, N.IND_NO",
        [':p_site' => $site, ':p_upto' => $upTo]
    ) ?: []);
}

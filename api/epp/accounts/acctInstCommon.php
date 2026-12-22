<?php
/*
 * EPP > Accounts > Transaction Setup > A/c Instruction (old acct_inst.php / acct_inst_sv.php).
 *
 * BCS_ACCT_INST: for a site, item series, transaction reference and (optional) order type, the
 * account each posting parameter (P1..P20) goes to, debit or credit. ID from its trigger;
 * PARAM_DESC is the account's description, as before.
 *
 * Get Data lists the rows of the site / series / reference; with an order type chosen, only that
 * order type's rows (without one, all of them, as before). A new row is added with the chosen
 * order type and a parameter that the listed rows don't use yet. A row keeps its site, series,
 * reference and order type when changed (the old page took them from the search fields).
 *
 * Changes to the old page: rows whose account was closed are listed too (marked) instead of
 * being hidden; a closed account can't be picked for a new row.
 */

require_once __DIR__ . "/tranSetupCommon.php";

const EPP_ACI_PROC = 'acct_inst.php';
const EPP_ACI_SCREEN = 'A/c Instruction';
const EPP_ACI_PARAM_MAX = 20; // the posting procedures read parameters P1..P20
const EPP_ACI_ACTIONS = [['value' => 'D', 'label' => 'Debit'], ['value' => 'C', 'label' => 'Credit']];

eppItemAccess($empCode, EPP_ACI_PROC, EPP_ACI_SCREEN);

/** The search lists: sites, item series, transaction references, order types; and the row form's. */
function eppAciOptions(): array
{
    return [
        'sites'    => array_map(fn($r) => ['value' => trim((string)$r['V']), 'label' => trim((string)$r['V'])], multiRec(
            "SELECT SITE_CODE AS V FROM BCS_SITE WHERE STATUS = 'A' ORDER BY SITE_CODE"
        ) ?: []),
        'series'   => eppItemOpts(multiRec("SELECT ITEM_SER AS V, DESCR AS D FROM BCS_ITEMSER WHERE STATUS = 'A' ORDER BY ITEM_SER")),
        'tranRefs' => eppItemOpts(multiRec("SELECT TRAN_REF AS V, DESCR AS D FROM BCS_TRAN_REF ORDER BY TRAN_REF")),
        'ordTypes' => eppItemOpts(multiRec("SELECT PORD_CODE AS V, PORD_DESC AS D FROM BCS_PORD_TYPES ORDER BY PORD_CODE")),
        'params'   => array_map(fn($i) => ['value' => "P{$i}", 'label' => "P{$i}"], range(1, EPP_ACI_PARAM_MAX)),
        'actions'  => EPP_ACI_ACTIONS,
        'statuses' => EPP_TS_STATUSES,
    ];
}

/** A checked search {site, series, tranRef, ordType}; stops with field errors. */
function eppAciFilter(array $in, array $opts): array
{
    $f = [
        'site'    => eppItemText($in['site'] ?? ''),
        'series'  => eppItemText($in['series'] ?? ''),
        'tranRef' => eppItemText($in['tranRef'] ?? ''),
        'ordType' => eppItemText($in['ordType'] ?? ''),
    ];
    $errors = [];
    if (!eppTsIn($f['site'], $opts['sites'])) {
        $errors['site'] = "Please select the site.";
    }
    if (!eppTsIn($f['series'], $opts['series'])) {
        $errors['series'] = "Please select the item series.";
    }
    if (!eppTsIn($f['tranRef'], $opts['tranRefs'])) {
        $errors['tranRef'] = "Please select the transaction reference.";
    }
    if ($f['ordType'] !== '' && !eppTsIn($f['ordType'], $opts['ordTypes'])) {
        $errors['ordType'] = "Please select a listed order type.";
    }
    eppTsErrors($errors);
    return $f;
}

/** The rows of a search: [{id, ordType, ordTypeDescr, param, acct, acctDescr, acctActive, action, status}]. */
function eppAciRows(array $f): array
{
    return array_map(fn($r) => [
        'id'           => (string)$r['ID'],
        'ordType'      => trim((string)($r['ORD_TYPE'] ?? '')),
        'ordTypeDescr' => trim((string)($r['PORD_DESC'] ?? '')),
        'param'        => trim((string)$r['PARAM_ID']),
        'acct'         => trim((string)($r['ACCT_CODE'] ?? '')),
        'acctDescr'    => trim((string)($r['ACCT_DESCR'] ?? $r['PARAM_DESC'] ?? '')),
        'acctActive'   => trim((string)($r['ACCT_STATUS'] ?? '')) === 'A',
        'action'       => trim((string)($r['ACTION'] ?? '')),
        'status'       => trim((string)($r['STATUS'] ?? '')),
    ], multiRec(
        "SELECT A.ID, A.ORD_TYPE, P.PORD_DESC, A.PARAM_ID, A.PARAM_DESC, A.ACCT_CODE, B.DESCR AS ACCT_DESCR, B.STATUS AS ACCT_STATUS,
                A.ACTION, A.STATUS
           FROM BCS_ACCT_INST A
           LEFT JOIN BCS_ACCOUNTS B ON B.ACCT_CODE = A.ACCT_CODE
           LEFT JOIN BCS_PORD_TYPES P ON P.PORD_CODE = A.ORD_TYPE
          WHERE A.SITE_CODE = :p_site AND A.ITEM_SER = :p_ser AND A.TRAN_REF = :p_ref
            AND (:p_ord IS NULL OR A.ORD_TYPE = :p_ord)
          ORDER BY A.ORD_TYPE, A.ACTION DESC, TO_NUMBER(REGEXP_SUBSTR(A.PARAM_ID, '[0-9]+')), A.ID",
        [':p_site' => $f['site'], ':p_ser' => $f['series'], ':p_ref' => $f['tranRef'], ':p_ord' => $f['ordType'] === '' ? null : $f['ordType']]
    ) ?: []);
}

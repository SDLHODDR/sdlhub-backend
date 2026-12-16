<?php
/*
 * EPP > Production > Masters > BMR Machine (old bmr_machine_edit.php / bmr_machine_sv.php): the machines a work order's
 * process can be given. Work orders offer the machines of their own company whose type is mapped to the process.
 *
 *   BCS_BMR_MACHINES  ID (set by the database), BMTYP_ID (BCS_BMR_MACHINE_TYPES), SITE_CODE, MACHINE_DESCR,
 *                     MACHINE_CAPACITY, PROCESS_MIN_QTY, UNIT (BCS_UOM), ASSET_CODE, CHG_ON, CHG_BY.
 *
 * As before: every company's machines are listed; they are added and changed, not deleted; no authorization.
 * Not carried over: the old page blanked SITE_CODE on every change (the form never sent it), which took the machine out
 * of the work orders. A change keeps the company now; a machine without one gets the chosen company.
 */

require_once __DIR__ . "/../item/itemCommon.php"; // eppItemAccess, eppItemOpts, eppItemExec, with eppHead + eppTaskFlow

const EPP_BMC_PROC = 'bmr_machine_edit.php';
const EPP_BMC_SCREEN = 'BMR Machine';
const EPP_BMC_SIZES = ['descr' => 500, 'capacity' => 15, 'minQty' => 15, 'assetCode' => 50];

function eppBmcAccess(string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, EPP_BMC_PROC, EPP_BMC_SCREEN, null, $needEdit);
}

/** Machine types: [{value: BMTYP_ID, label}]. */
function eppBmcTypes(): array
{
    return array_map(fn($r) => [
        'value' => trim((string)$r['BMTYP_ID']),
        'label' => trim((string)$r['BMTYP_DESC']),
    ], multiRec("SELECT BMTYP_ID, BMTYP_DESC FROM BCS_BMR_MACHINE_TYPES ORDER BY BMTYP_DESC") ?: []);
}

/** Every machine by description: [{ id, code, label, typeId, typeName, site, descr, capacity, minQty, unit, assetCode, changedOn, changedBy, changedKey }]. */
function eppBmcList(): array
{
    return array_map(function ($r) {
        $t = fn($k) => trim((string)($r[$k] ?? ''));
        return [
            'id'        => $t('ID'),
            'code'      => $t('ID'),
            'label'     => $t('MACHINE_DESCR') . ($t('SITE_CODE') !== '' ? " ({$t('SITE_CODE')})" : ''),
            'typeId'    => $t('BMTYP_ID'),
            'typeName'  => $t('BMTYP_DESC'),
            'site'      => $t('SITE_CODE'),
            'descr'     => $t('MACHINE_DESCR'),
            'capacity'  => $t('MACHINE_CAPACITY'),
            'minQty'    => $t('PROCESS_MIN_QTY'),
            'unit'      => $t('UNIT'),
            'assetCode' => $t('ASSET_CODE'),
            'changedOn' => $t('CHG_ON_TXT'),
            'changedBy' => $t('BY_NAME'),
            'changedKey' => $t('CHG_KEY'), // sorts by last change
        ];
    }, multiRec(
        "SELECT M.ID, M.BMTYP_ID, T.BMTYP_DESC, M.SITE_CODE, M.MACHINE_DESCR, M.MACHINE_CAPACITY, M.PROCESS_MIN_QTY, M.UNIT,
                M.ASSET_CODE, TO_CHAR(M.CHG_ON, 'DD-Mon-YYYY HH:MI AM') AS CHG_ON_TXT,
                TO_CHAR(M.CHG_ON, 'YYYYMMDDHH24MISS') AS CHG_KEY,
                NVL(GET_EMP_NAME(M.CHG_BY), M.CHG_BY) AS BY_NAME
           FROM BCS_BMR_MACHINES M
           LEFT JOIN BCS_BMR_MACHINE_TYPES T ON T.BMTYP_ID = M.BMTYP_ID
          ORDER BY M.MACHINE_DESCR, M.SITE_CODE, M.ID"
    ) ?: []);
}

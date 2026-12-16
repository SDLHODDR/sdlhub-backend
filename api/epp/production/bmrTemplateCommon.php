<?php
/*
 * EPP > Production > Masters > BMR Template (old bmr_template_edit.php / bmr_template_sv.php): the batch manufacturing
 * record forms a BOM's process mapping can use. BOMs offer the templates of their own company.
 *
 *   BCS_BMR_TEMPLATE  ID (set by the database), BPROC_ID (BCS_BMR_PROCESSES), TEMP_DESCR, SITE_CODE, CHG_ON, CHG_BY,
 *                     REF_URL   the layout's old file name (bulk_drying.php),
 *                     TEMP_URL  the old EPP's own copy of it (assets/bmr/inc/<ID>.php), which its work order page runs.
 *
 * Layouts: the old EPP kept them as PHP pages (assets/bmr/templates). bmrLayouts/<name>.html here is each one's blank
 * form, as the old blank print made it. The choices are these plus any other layout a template already uses.
 *
 * No files are copied here, so the OLD EPP's work order page has no form for a template added (or given another layout)
 * here, until that page is in SDL Hub.
 *
 * Not carried over: each update moved the template to the company the user was in (its BOMs then lost it) and copied the
 * layout over the template's own file, wiping changes made there. An update keeps the company now; a template without
 * one gets the chosen company.
 */

require_once __DIR__ . "/../item/itemCommon.php"; // eppItemAccess, eppItemExec, with eppHead + eppTaskFlow

const EPP_BTP_PROC = 'bmr_template_edit.php';
const EPP_BTP_SCREEN = 'BMR Template';
const EPP_BTP_MAX = 50; // description

function eppBtpAccess(string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, EPP_BTP_PROC, EPP_BTP_SCREEN, null, $needEdit);
}

/** The blank form of a layout (REF_URL), or null when there is none here. */
function eppBtpLayoutFile(string $ref): ?string
{
    $name = strtolower(preg_replace('/\.php$/i', '', trim($ref)));
    if (!preg_match('/^[a-z0-9_-]+$/', $name)) {
        return null;
    }
    $file = __DIR__ . "/bmrLayouts/{$name}.html";
    return is_file($file) ? $file : null;
}

/** "bulk_yield_reconciliation.php" -> "Bulk Yield Reconciliation". */
function eppBtpLayoutName(string $ref): string
{
    return ucwords(strtolower(str_replace(['_', '-'], ' ', preg_replace('/\.php$/i', '', trim($ref)))));
}

/** The layouts to choose from: [{value: REF_URL, label}]. */
function eppBtpLayouts(): array
{
    $refs = array_map(fn($f) => basename($f, '.html') . '.php', glob(__DIR__ . '/bmrLayouts/*.html') ?: []);
    foreach (multiRec("SELECT DISTINCT TRIM(REF_URL) AS REF FROM BCS_BMR_TEMPLATE WHERE REF_URL IS NOT NULL") ?: [] as $r) {
        $refs[] = strtolower(trim((string)$r['REF']));
    }
    $refs = array_values(array_unique($refs));
    sort($refs);
    return array_map(fn($ref) => ['value' => $ref, 'label' => eppBtpLayoutName($ref)], $refs);
}

/** Every process: [{value: BPROC_ID, label}]. */
function eppBtpProcesses(): array
{
    return array_map(fn($r) => [
        'value' => trim((string)$r['BPROC_ID']),
        'label' => trim((string)$r['BPROC_DESC']),
    ], multiRec("SELECT BPROC_ID, BPROC_DESC FROM BCS_BMR_PROCESSES ORDER BY BPROC_DESC") ?: []);
}

/** Every template by process: [{ id, code, processId, processName, descr, site, layout, layoutName, canPrint, changedOn, changedBy, changedKey }]. */
function eppBtpList(): array
{
    return array_map(function ($r) {
        $t = fn($k) => trim((string)($r[$k] ?? ''));
        return [
            'id'          => $t('ID'),
            'code'        => $t('ID'),
            'processId'   => $t('BPROC_ID'),
            'processName' => $t('BPROC_DESC'),
            'descr'       => $t('TEMP_DESCR'),
            'site'        => $t('SITE_CODE'),
            'layout'      => strtolower($t('REF_URL')),
            'layoutName'  => eppBtpLayoutName($t('REF_URL')),
            'canPrint'    => eppBtpLayoutFile($t('REF_URL')) !== null,
            'changedOn'   => $t('CHG_ON_TXT'),
            'changedBy'   => $t('BY_NAME'),
            'changedKey'  => $t('CHG_KEY'), // sorts by last change
        ];
    }, multiRec(
        "SELECT M.ID, M.BPROC_ID, P.BPROC_DESC, M.TEMP_DESCR, M.SITE_CODE, M.REF_URL,
                TO_CHAR(M.CHG_ON, 'DD-Mon-YYYY HH:MI AM') AS CHG_ON_TXT, TO_CHAR(M.CHG_ON, 'YYYYMMDDHH24MISS') AS CHG_KEY,
                NVL(GET_EMP_NAME(M.CHG_BY), M.CHG_BY) AS BY_NAME
           FROM BCS_BMR_TEMPLATE M
           LEFT JOIN BCS_BMR_PROCESSES P ON P.BPROC_ID = M.BPROC_ID
          ORDER BY P.BPROC_DESC, M.TEMP_DESCR, M.ID"
    ) ?: []);
}

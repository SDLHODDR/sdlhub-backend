<?php
/*
 * EPP > Sales > Pricelist > Pricelist Company Product Map (old price_cmp_prod_map.php, "Company Product Mapping";
 * pricelist_sv.php saveMapping / delmapping / FetchCatProducts; no task): which pricelist products each company takes.
 *
 *   BCS_PRICE_COMP_PACK  ID (made here: MAX + 1 when the database doesn't), COMP_ID (BCS_PRICE_COMP), PROD_CODE
 *                        (BCS_PRICE_PROD), BOOK_REF, CHG_ON, CHG_BY
 *   A company's pricelist (pricelistCommon) prices the packs of the products mapped to it.
 *
 * As the old page: a company + category, the products of that category picked, one book reference for them; a mapping
 * deleted from the table. Not carried over: the old save deleted ALL the company's mappings before adding the picked
 * products (of one category), so saving one category dropped the others. Here a save sets the company's products of
 * that category only: picked ones are added (or get the book reference), unpicked ones are removed.
 */

require_once __DIR__ . "/priceProdCommon.php"; // eppPpk* (categories, ids, text), item / vendor / po commons

const EPP_PMP_PROC = 'price_cmp_prod_map.php';
const EPP_PMP_SCREEN = 'Pricelist Company Product Map';

function eppPmpAccess(string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, EPP_PMP_PROC, EPP_PMP_SCREEN, null, $needEdit);
}

function eppPmpBookSize(): int
{
    $s = eppVndTextSizes(['BCS_PRICE_COMP_PACK']);
    return ($s['BCS_PRICE_COMP_PACK']['BOOK_REF'] ?? 0) > 0 ? $s['BCS_PRICE_COMP_PACK']['BOOK_REF'] : 255;
}

function eppPmpCompanies(): array
{
    return eppPoOptions("SELECT TO_CHAR(COMP_ID) AS V, COMP_NAME AS D FROM BCS_PRICE_COMP ORDER BY COMP_NAME");
}

/** Every product: [{value: PROD_CODE, label, catId}]. */
function eppPmpProducts(): array
{
    return array_map(fn($r) => [
        'value' => eppPpkT($r['PROD_CODE']),
        'label' => eppPpkT($r['PROD_CODE']) . ' - ' . eppPpkT($r['PROD_NAME']),
        'catId' => (string)$r['CAT_ID'],
    ], multiRec("SELECT PROD_CODE, PROD_NAME, TO_CHAR(CAT_ID) AS CAT_ID FROM BCS_PRICE_PROD ORDER BY PROD_CODE") ?: []);
}

/** Every mapping: [{id, compId, company, prodCode, product, catId, category, bookRef, changedOn, changedBy, changedKey}]. */
function eppPmpList(): array
{
    return array_map(fn($r) => [
        'id'         => (string)$r['ID'],
        'compId'     => (string)$r['COMP_ID'],
        'company'    => eppPpkT($r['COMP_NAME']),
        'prodCode'   => eppPpkT($r['PROD_CODE']),
        'product'    => eppPpkT($r['PROD_NAME']),
        'catId'      => (string)$r['CAT_ID'],
        'category'   => eppPpkT($r['CAT_TXT']),
        'bookRef'    => eppPpkT($r['BOOK_REF']),
        'changedOn'  => eppPpkT($r['CHG_TXT']),
        'changedBy'  => eppPpkT($r['BY_NAME']),
        'changedKey' => eppPpkT($r['CHG_KEY']),
    ], multiRec(
        "SELECT TO_CHAR(M.ID) AS ID, TO_CHAR(M.COMP_ID) AS COMP_ID, B.COMP_NAME, M.PROD_CODE, P.PROD_NAME,
                TO_CHAR(P.CAT_ID) AS CAT_ID, C.CAT_CODE || ' - ' || C.CAT_DESCR AS CAT_TXT, M.BOOK_REF,
                TO_CHAR(M.CHG_ON, 'DD-Mon-YYYY HH:MI AM') AS CHG_TXT, TO_CHAR(M.CHG_ON, 'YYYYMMDDHH24MISS') AS CHG_KEY,
                NVL(GET_EMP_NAME(M.CHG_BY), M.CHG_BY) AS BY_NAME
           FROM BCS_PRICE_COMP_PACK M
           LEFT JOIN BCS_PRICE_COMP B ON B.COMP_ID = M.COMP_ID
           LEFT JOIN BCS_PRICE_PROD P ON P.PROD_CODE = M.PROD_CODE
           LEFT JOIN BCS_PRICE_CATEGORY C ON C.CAT_ID = P.CAT_ID
          ORDER BY B.COMP_NAME, M.PROD_CODE"
    ) ?: []);
}

/** The page's data: {canEdit, list, companies, categories, products, bookSize}. */
function eppPmpLoad(bool $canEdit): array
{
    return [
        'canEdit' => $canEdit, 'list' => eppPmpList(), 'companies' => eppPmpCompanies(),
        'categories' => eppPpkCategories(), 'products' => eppPmpProducts(), 'bookSize' => eppPmpBookSize(),
    ];
}

/**
 * Sets the company's products of the category to $codes (each with the book reference); returns
 * {added, removed, kept}. Errors stop with a 400.
 */
function eppPmpSave(array $in, string $empCode): array
{
    $comp = eppPpkT($in['compId'] ?? '');
    $cat = eppPpkT($in['catId'] ?? '');
    $book = eppPpkT($in['bookRef'] ?? '');
    $codes = array_values(array_unique(array_filter(array_map('eppPpkT', (array)($in['prodCodes'] ?? [])), 'strlen')));
    $size = eppPmpBookSize();
    $e = [];
    if ($comp === '' || !in_array($comp, array_column(eppPmpCompanies(), 'value'), true)) {
        $e['compId'] = "Please select the company.";
    }
    if ($cat === '' || !in_array($cat, array_column(eppPpkCategories(), 'value'), true)) {
        $e['catId'] = "Please select the category.";
    }
    $inCat = array_column(array_filter(eppPmpProducts(), fn($p) => $p['catId'] === $cat), 'value');
    if (!$codes) {
        $e['prodCodes'] = "Please select at least one product.";
    } elseif (!isset($e['catId']) && ($bad = array_diff($codes, $inCat))) {
        $e['prodCodes'] = "Not products of this category: " . implode(', ', $bad) . ".";
    }
    if (mb_strlen($book) > $size) {
        $e['bookRef'] = "The book reference can be at most {$size} characters.";
    }
    if ($e) {
        apiResponse(false, reset($e), null, 400, $e);
    }
    $by = eppPpkBy($empCode);
    $have = array_filter(eppPmpList(), fn($m) => $m['compId'] === $comp && in_array($m['prodCode'], $inCat, true));
    $out = ['added' => 0, 'removed' => 0, 'kept' => 0];
    $seen = [];
    foreach ($have as $m) {
        if (!in_array($m['prodCode'], $codes, true) || isset($seen[$m['prodCode']])) {
            $b = [':p_id' => $m['id']];
            eppTaskExec("DELETE FROM BCS_PRICE_COMP_PACK WHERE ID = TO_NUMBER(:p_id)", $b);
            $out['removed'] += isset($seen[$m['prodCode']]) ? 0 : 1; // a duplicate row isn't counted
            continue;
        }
        $seen[$m['prodCode']] = true;
        $out['kept']++;
        if ($m['bookRef'] !== $book) {
            $b = [':p_book' => $book === '' ? null : $book, ':p_by' => $by, ':p_id' => $m['id']];
            eppTaskExec("UPDATE BCS_PRICE_COMP_PACK SET BOOK_REF = :p_book, CHG_ON = SYSDATE, CHG_BY = :p_by WHERE ID = TO_NUMBER(:p_id)", $b);
        }
    }
    foreach ($codes as $code) {
        if (isset($seen[$code])) {
            continue;
        }
        $b = [':p_id' => eppPpkNextId('BCS_PRICE_COMP_PACK', 'ID'), ':p_comp' => $comp, ':p_code' => $code,
              ':p_book' => $book === '' ? null : $book, ':p_by' => $by];
        eppTaskExec(
            "INSERT INTO BCS_PRICE_COMP_PACK (ID, COMP_ID, PROD_CODE, BOOK_REF, CHG_ON, CHG_BY)
             VALUES (TO_NUMBER(:p_id), :p_comp, :p_code, :p_book, SYSDATE, :p_by)",
            $b
        );
        $out['added']++;
    }
    return $out;
}

/** Deletes one mapping. */
function eppPmpDelete(string $id): void
{
    if (!ctype_digit($id) || !in_array($id, array_column(eppPmpList(), 'id'), true)) {
        apiResponse(false, "This mapping wasn't found. Please reload.", null, 404);
    }
    $b = [':p_id' => $id];
    eppTaskExec("DELETE FROM BCS_PRICE_COMP_PACK WHERE ID = TO_NUMBER(:p_id)", $b);
}

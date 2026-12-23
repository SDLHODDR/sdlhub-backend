<?php
/*
 * EPP > Sales > Pricelist > Pricelist Prods and Packs (old price_pack.php, "Product Maintenance"; pricelist_sv.php
 * saveProd / savePack / Fetchcatcode / FetchPackCode; no task): the pricelist products and their packs.
 *
 *   BCS_PRICE_PROD   PROD_ID (made here: MAX + 1 when the database doesn't), PROD_CODE, PROD_NAME, CAT_ID
 *                    (BCS_PRICE_CATEGORY), CHG_ON, CHG_BY
 *   BCS_PRICE_PACK   PACK_ID (the same), PROD_ID, PACK_CODE, PACK_NAME, TRADE_ID (= BCS_PACKING.PACK_CODE, the "trade"),
 *                    SDL_PACK_CODE (BCS_ITEM.ITEM_CODE whose PHY_ATTRIB_1 holds the pack code), CHG_ON, CHG_BY
 *   Companies take products by PROD_CODE (BCS_PRICE_COMP_PACK); pricelist rates are per PACK_ID (BCS_PRICELIST_DET).
 *
 * As the old page: a new product's code is suggested from its category (category code + the next 4-digit number,
 * e.g. 01 + 0002); a pack's code / name from the product + the trade (product code + trade code, product name + trade
 * description). The SDL pack lists the old page's items (PHY_ATTRIB_1 holds the pack code) and, as the user types, any item. Codes and names are unique, as its checks.
 *
 * Not carried over: a pack's update never saved (it read the wrong field); the pack list's edit link opened the wrong
 * product; the suggested product code went wrong after a category's first product (MAX + 1 of the whole code).
 * Added: a product's code can't change once it has packs or is mapped to a company (both use it); a pack's code is
 * fixed once saved (as the old form); a product takes each trade once.
 */

require_once __DIR__ . "/../item/itemCommon.php"; // eppItemAccess; eppTaskFlow (eppTaskExec)
require_once __DIR__ . "/../vendor/vendorCommon.php"; // eppVndTextSizes
require_once __DIR__ . "/../purchase/poCommon.php"; // eppPoOptions

const EPP_PPK_PROC = 'price_pack.php';
const EPP_PPK_SCREEN = 'Pricelist Prods and Packs';

function eppPpkAccess(string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, EPP_PPK_PROC, EPP_PPK_SCREEN, null, $needEdit);
}

function eppPpkT($v): string
{
    return trim(preg_replace('/\s+/u', ' ', (string)($v ?? '')));
}

function eppPpkBy(string $empCode): string
{
    return mb_substr(mb_strtoupper($empCode), 0, 10);
}

/** Text sizes for the forms: {prodCode, prodName, packCode, packName}. */
function eppPpkSizes(): array
{
    $s = eppVndTextSizes(['BCS_PRICE_PROD', 'BCS_PRICE_PACK']);
    $n = fn($t, $c, $d) => ($s[$t][$c] ?? 0) > 0 ? $s[$t][$c] : $d;
    return [
        'prodCode' => $n('BCS_PRICE_PROD', 'PROD_CODE', 50), 'prodName' => $n('BCS_PRICE_PROD', 'PROD_NAME', 255),
        'packCode' => $n('BCS_PRICE_PACK', 'PACK_CODE', 50), 'packName' => $n('BCS_PRICE_PACK', 'PACK_NAME', 50),
    ];
}

function eppPpkCategories(): array
{
    return eppPoOptions("SELECT TO_CHAR(CAT_ID) AS V, CAT_CODE || ' - ' || CAT_DESCR AS D FROM BCS_PRICE_CATEGORY ORDER BY CAT_CODE");
}

/**
 * The trades (BCS_PACKING): [{value, label}]. BCS_PRICE_PACK.TRADE_ID is a NUMBER, so only all-digit packing codes
 * can be a trade (others would fail the insert).
 */
function eppPpkTrades(): array
{
    return array_values(array_filter(
        eppPoOptions("SELECT PACK_CODE AS V, PACK_CODE || ' - ' || DESCR AS D FROM BCS_PACKING ORDER BY DESCR"),
        fn($o) => $o['value'] !== '' && ctype_digit($o['value'])
    ));
}

/** Every product (picker + table view). */
function eppPpkList(): array
{
    return array_map(fn($r) => [
        'id'         => (string)$r['ID'],
        'code'       => eppPpkT($r['PROD_CODE']),
        'name'       => eppPpkT($r['PROD_NAME']),
        'catId'      => (string)$r['CAT_ID'],
        'category'   => eppPpkT($r['CAT_TXT']),
        'packs'      => (int)$r['PACKS'],
        'companies'  => (int)$r['COMPS'],
        'changedOn'  => eppPpkT($r['CHG_TXT']),
        'changedBy'  => eppPpkT($r['BY_NAME']),
        'changedKey' => eppPpkT($r['CHG_KEY']),
    ], multiRec(
        "SELECT TO_CHAR(P.PROD_ID) AS ID, P.PROD_CODE, P.PROD_NAME, TO_CHAR(P.CAT_ID) AS CAT_ID,
                C.CAT_CODE || ' - ' || C.CAT_DESCR AS CAT_TXT,
                (SELECT COUNT(1) FROM BCS_PRICE_PACK K WHERE K.PROD_ID = P.PROD_ID) AS PACKS,
                (SELECT COUNT(DISTINCT M.COMP_ID) FROM BCS_PRICE_COMP_PACK M WHERE M.PROD_CODE = P.PROD_CODE) AS COMPS,
                TO_CHAR(P.CHG_ON, 'DD-Mon-YYYY HH:MI AM') AS CHG_TXT, TO_CHAR(P.CHG_ON, 'YYYYMMDDHH24MISS') AS CHG_KEY,
                NVL(GET_EMP_NAME(P.CHG_BY), P.CHG_BY) AS BY_NAME
           FROM BCS_PRICE_PROD P LEFT JOIN BCS_PRICE_CATEGORY C ON C.CAT_ID = P.CAT_ID
          ORDER BY P.PROD_NAME"
    ) ?: []);
}

function eppPpkRow(string $id): ?array
{
    if (!ctype_digit($id)) {
        return null;
    }
    foreach (eppPpkList() as $r) {
        if ($r['id'] === $id) {
            return $r;
        }
    }
    return null;
}

/**
 * The packing code a pack's TRADE_ID stands for: the same text, else the same number (TRADE_ID may be a number column,
 * (confirmed), so 001 comes back as 1). Matched here, not joined in SQL: comparing it with the text PACK_CODE gave ORA-01722.
 */
function eppPpkTradeOf($tradeId, array $trades): array
{
    $t = eppPpkT($tradeId);
    foreach ($trades as $o) {
        if ($o['value'] === $t) {
            return $o;
        }
    }
    if ($t !== '' && ctype_digit($t)) {
        foreach ($trades as $o) {
            if (ctype_digit($o['value']) && (int)$o['value'] === (int)$t) {
                return $o;
            }
        }
    }
    return ['value' => $t, 'label' => $t];
}

/** The product's packs: [{id, code, name, trade, tradeText, sdlCode, sdlText, rates, changedOn, changedBy}]. */
function eppPpkPacks(string $prodId): array
{
    $trades = eppPpkTrades();
    return array_map(function ($r) use ($trades) {
        $t = eppPpkTradeOf($r['TRADE_ID'], $trades);
        return [
            'id'        => (string)$r['ID'],
            'code'      => eppPpkT($r['PACK_CODE']),
            'name'      => eppPpkT($r['PACK_NAME']),
            'trade'     => $t['value'],
            'tradeText' => $t['label'],
            'sdlCode'   => eppPpkT($r['SDL_PACK_CODE']),
            'sdlText'   => eppPpkT($r['SDL_TXT']),
            'rates'     => (int)$r['RATES'],
            'changedOn' => eppPpkT($r['CHG_TXT']),
            'changedBy' => eppPpkT($r['BY_NAME']),
        ];
    }, multiRec(
        "SELECT TO_CHAR(K.PACK_ID) AS ID, K.PACK_CODE, K.PACK_NAME, TO_CHAR(K.TRADE_ID) AS TRADE_ID, K.SDL_PACK_CODE,
                (SELECT MAX(I.DESCR) FROM BCS_ITEM I WHERE I.ITEM_CODE = K.SDL_PACK_CODE) AS SDL_TXT,
                (SELECT COUNT(1) FROM BCS_PRICELIST_DET D WHERE D.PACK_ID = K.PACK_ID) AS RATES,
                TO_CHAR(K.CHG_ON, 'DD-Mon-YYYY HH:MI AM') AS CHG_TXT, NVL(GET_EMP_NAME(K.CHG_BY), K.CHG_BY) AS BY_NAME
           FROM BCS_PRICE_PACK K
          WHERE K.PROD_ID = TO_NUMBER(:p_prod)
          ORDER BY K.PACK_CODE",
        [':p_prod' => $prodId]
    ) ?: []);
}

/** The page's data: {list, categories, trades, sizes[, product, packs]}. */
function eppPpkLoad(string $id = ''): array
{
    $out = ['list' => eppPpkList(), 'categories' => eppPpkCategories(), 'trades' => eppPpkTrades(), 'sizes' => eppPpkSizes()];
    if ($id !== '') {
        $p = null;
        foreach ($out['list'] as $r) {
            if ($r['id'] === $id) {
                $p = $r;
            }
        }
        if (!$p) {
            apiResponse(false, "This product wasn't found.", null, 404);
        }
        $out['product'] = $p;
        $out['packs'] = eppPpkPacks($id);
    }
    return $out;
}

/** A new product's code for the category: its code + the next 4-digit number among its products (e.g. 010002). */
function eppPpkNextCode(string $catId): string
{
    if (!ctype_digit($catId)) {
        return '';
    }
    $cat = eppPpkT(multiRec("SELECT CAT_CODE FROM BCS_PRICE_CATEGORY WHERE CAT_ID = TO_NUMBER(:p_cat)", [':p_cat' => $catId])[0]['CAT_CODE'] ?? '');
    if ($cat === '') {
        return '';
    }
    $max = 0;
    foreach (multiRec(
        "SELECT PROD_CODE FROM BCS_PRICE_PROD WHERE CAT_ID = TO_NUMBER(:p_cat) OR PROD_CODE LIKE :p_like",
        [':p_cat' => $catId, ':p_like' => $cat . '%']
    ) ?: [] as $r) {
        $code = eppPpkT($r['PROD_CODE']);
        $rest = str_starts_with($code, $cat) ? substr($code, strlen($cat)) : '';
        if ($rest !== '' && ctype_digit($rest)) {
            $max = max($max, (int)$rest);
        }
    }
    return $cat . str_pad((string)($max + 1), 4, '0', STR_PAD_LEFT);
}

/**
 * SDL items for a pack: those whose PHY_ATTRIB_1 holds the pack code (as the old page) first, then, when $q has 2+
 * characters, any item whose code or description has it (the attribute is seldom filled). [{value, label}].
 */
function eppPpkSdlItems(string $packCode, string $q = ''): array
{
    $out = $packCode === '' ? [] : eppPoOptions(
        "SELECT V, D FROM (SELECT ITEM_CODE AS V, ITEM_CODE || ' - ' || DESCR AS D FROM BCS_ITEM
                             WHERE PHY_ATTRIB_1 LIKE :p_like ORDER BY ITEM_CODE) WHERE ROWNUM <= 200",
        [':p_like' => '%' . $packCode . '%']
    );
    $q = mb_strtoupper(eppPpkT($q));
    if (mb_strlen($q) >= 2) {
        $seen = array_column($out, 'value');
        foreach (eppPoOptions(
            "SELECT V, D FROM (SELECT ITEM_CODE AS V, ITEM_CODE || ' - ' || DESCR AS D FROM BCS_ITEM
                                 WHERE UPPER(ITEM_CODE) LIKE :p_q OR UPPER(DESCR) LIKE :p_q2 ORDER BY ITEM_CODE)
              WHERE ROWNUM <= 50",
            [':p_q' => '%' . $q . '%', ':p_q2' => '%' . $q . '%']
        ) as $o) {
            if (!in_array($o['value'], $seen, true)) {
                $out[] = $o;
            }
        }
    }
    return $out;
}

/** True when the item exists. */
function eppPpkItemExists(string $code): bool
{
    return !empty(multiRec("SELECT 1 AS OK FROM BCS_ITEM WHERE ITEM_CODE = :p_code AND ROWNUM = 1", [':p_code' => $code]));
}

/** A pack's suggested code / name and SDL items for the trade: {packCode, packName, sdlItems}. */
function eppPpkPackDefaults(array $prod, string $trade): array
{
    $t = multiRec("SELECT PACK_CODE, DESCR FROM BCS_PACKING WHERE PACK_CODE = :p_trade", [':p_trade' => $trade])[0] ?? null;
    if (!$t) {
        apiResponse(false, "This trade wasn't found.", null, 404);
    }
    $code = $prod['code'] . eppPpkT($t['PACK_CODE']);
    $sizes = eppPpkSizes();
    return [
        'packCode' => mb_substr($code, 0, $sizes['packCode']),
        'packName' => mb_substr(trim($prod['name'] . ' ' . eppPpkT($t['DESCR'])), 0, $sizes['packName']),
        'sdlItems' => eppPpkSdlItems($code),
    ];
}

/** Next ID of a table (when its insert gives none), the table locked until commit. */
function eppPpkNextId(string $table, string $col): string
{
    $none = [];
    eppTaskExec("LOCK TABLE {$table} IN EXCLUSIVE MODE", $none);
    return (string)(multiRec("SELECT NVL(MAX({$col}), 0) + 1 AS N FROM {$table}")[0]['N'] ?? '1');
}

/** True when another row of the table has this value in the column (case and spaces ignored). */
function eppPpkTaken(string $table, string $col, string $value, string $keyCol, string $selfId): bool
{
    return !empty(multiRec(
        "SELECT 1 AS OK FROM {$table} WHERE UPPER(TRIM({$col})) = UPPER(:p_val) AND {$keyCol} <> NVL(TO_NUMBER(:p_self), -1)
            AND ROWNUM = 1",
        [':p_val' => $value, ':p_self' => $selfId === '' ? null : $selfId]
    ));
}

/** Saves a product (new when $id is ''); returns its id. Errors stop with a 400. */
function eppPpkSaveProd(string $id, array $in, string $empCode): string
{
    $sizes = eppPpkSizes();
    $cat = eppPpkT($in['catId'] ?? '');
    $code = mb_strtoupper(eppPpkT($in['code'] ?? ''));
    $name = mb_strtoupper(eppPpkT($in['name'] ?? ''));
    $old = $id !== '' ? eppPpkRow($id) : null;
    if ($id !== '' && !$old) {
        apiResponse(false, "This product wasn't found.", null, 404);
    }
    $e = [];
    if ($cat === '' || !in_array($cat, array_column(eppPpkCategories(), 'value'), true)) {
        $e['catId'] = "Please select the category.";
    }
    if ($code === '') {
        $e['code'] = "Please enter the product code.";
    } elseif (mb_strlen($code) > $sizes['prodCode']) {
        $e['code'] = "The product code can be at most {$sizes['prodCode']} characters.";
    } elseif ($old && $code !== $old['code'] && ($old['packs'] > 0 || $old['companies'] > 0)) {
        $e['code'] = "The product code can't change: its packs and company mappings use it.";
    } elseif (eppPpkTaken('BCS_PRICE_PROD', 'PROD_CODE', $code, 'PROD_ID', $id)) {
        $e['code'] = "Product code {$code} already exists.";
    }
    if ($name === '') {
        $e['name'] = "Please enter the product name.";
    } elseif (mb_strlen($name) > $sizes['prodName']) {
        $e['name'] = "The product name can be at most {$sizes['prodName']} characters.";
    } elseif (eppPpkTaken('BCS_PRICE_PROD', 'PROD_NAME', $name, 'PROD_ID', $id)) {
        $e['name'] = "A product named {$name} already exists.";
    }
    if ($e) {
        apiResponse(false, reset($e), null, 400, $e);
    }
    if ($old) {
        $b = [':p_code' => $code, ':p_name' => $name, ':p_cat' => $cat, ':p_by' => eppPpkBy($empCode), ':p_id' => $id];
        eppTaskExec(
            "UPDATE BCS_PRICE_PROD SET PROD_CODE = :p_code, PROD_NAME = :p_name, CAT_ID = TO_NUMBER(:p_cat), CHG_ON = SYSDATE,
                    CHG_BY = :p_by
              WHERE PROD_ID = TO_NUMBER(:p_id)",
            $b
        );
        return $id;
    }
    $b = [':p_id' => eppPpkNextId('BCS_PRICE_PROD', 'PROD_ID'), ':p_code' => $code, ':p_name' => $name, ':p_cat' => $cat,
          ':p_by' => eppPpkBy($empCode), ':p_new' => ''];
    eppTaskExec(
        "INSERT INTO BCS_PRICE_PROD (PROD_ID, PROD_CODE, PROD_NAME, CAT_ID, CHG_ON, CHG_BY)
         VALUES (TO_NUMBER(:p_id), :p_code, :p_name, TO_NUMBER(:p_cat), SYSDATE, :p_by)
         RETURNING TO_CHAR(PROD_ID) INTO :p_new",
        $b,
        [':p_new']
    );
    return (string)$b[':p_new'];
}

/** Saves a pack of the product (new when $in['id'] is ''). Errors stop with a 400. */
function eppPpkSavePack(array $prod, array $in, string $empCode): void
{
    $sizes = eppPpkSizes();
    $packId = eppPpkT($in['id'] ?? '');
    $packs = eppPpkPacks($prod['id']);
    $old = null;
    foreach ($packs as $k) {
        if ($k['id'] === $packId) {
            $old = $k;
        }
    }
    if ($packId !== '' && !$old) {
        apiResponse(false, "This pack is no longer in the product. Please reload.", null, 404);
    }
    $trade = eppPpkT($in['trade'] ?? '');
    $code = $old ? $old['code'] : mb_strtoupper(eppPpkT($in['code'] ?? ''));
    $name = mb_strtoupper(eppPpkT($in['name'] ?? ''));
    $sdl = eppPpkT($in['sdlCode'] ?? '');
    $e = [];
    if ($trade === '' || !in_array($trade, array_column(eppPpkTrades(), 'value'), true)) {
        $e['trade'] = "Please select the trade.";
    } else {
        foreach ($packs as $k) {
            if ($k['id'] !== $packId && $k['trade'] === $trade) {
                $e['trade'] = "{$prod['name']} already has a pack of this trade ({$k['code']}).";
            }
        }
    }
    if ($code === '') {
        $e['code'] = "Please enter the pack code.";
    } elseif (mb_strlen($code) > $sizes['packCode']) {
        $e['code'] = "The pack code can be at most {$sizes['packCode']} characters.";
    } elseif (!$old && eppPpkTaken('BCS_PRICE_PACK', 'PACK_CODE', $code, 'PACK_ID', '')) {
        $e['code'] = "Pack code {$code} already exists.";
    }
    if ($name === '') {
        $e['name'] = "Please enter the pack name.";
    } elseif (mb_strlen($name) > $sizes['packName']) {
        $e['name'] = "The pack name can be at most {$sizes['packName']} characters.";
    } elseif (eppPpkTaken('BCS_PRICE_PACK', 'PACK_NAME', $name, 'PACK_ID', $packId)) {
        $e['name'] = "A pack named {$name} already exists.";
    }
    if ($sdl !== '' && !($old && $sdl === $old['sdlCode']) && !eppPpkItemExists($sdl)) {
        $e['sdlCode'] = "SDL item {$sdl} wasn't found.";
    }
    if ($e) {
        apiResponse(false, reset($e), null, 400, $e);
    }
    $by = eppPpkBy($empCode);
    if ($old) {
        $b = [':p_name' => $name, ':p_trade' => $trade, ':p_sdl' => $sdl === '' ? null : $sdl, ':p_by' => $by, ':p_id' => $packId];
        eppTaskExec(
            "UPDATE BCS_PRICE_PACK SET PACK_NAME = :p_name, TRADE_ID = :p_trade, SDL_PACK_CODE = :p_sdl, CHG_ON = SYSDATE, CHG_BY = :p_by
              WHERE PACK_ID = TO_NUMBER(:p_id)",
            $b
        );
    } else {
        $b = [':p_id' => eppPpkNextId('BCS_PRICE_PACK', 'PACK_ID'), ':p_prod' => $prod['id'], ':p_code' => $code,
              ':p_name' => $name, ':p_trade' => $trade, ':p_sdl' => $sdl === '' ? null : $sdl, ':p_by' => $by];
        eppTaskExec(
            "INSERT INTO BCS_PRICE_PACK (PACK_ID, PROD_ID, PACK_CODE, PACK_NAME, TRADE_ID, SDL_PACK_CODE, CHG_ON, CHG_BY)
             VALUES (TO_NUMBER(:p_id), TO_NUMBER(:p_prod), :p_code, :p_name, :p_trade, :p_sdl, SYSDATE, :p_by)",
            $b
        );
    }
    $b = [':p_by' => $by, ':p_prod' => $prod['id']];
    eppTaskExec("UPDATE BCS_PRICE_PROD SET CHG_ON = SYSDATE, CHG_BY = :p_by WHERE PROD_ID = TO_NUMBER(:p_prod)", $b);
}

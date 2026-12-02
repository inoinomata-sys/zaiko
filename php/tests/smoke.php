<?php
// 全部の画面・機能を、本物の MySQL につないだ状態で通しで動かして確かめる（GitHub Actions で自動実行）。
// 使い方: php php/tests/smoke.php http://127.0.0.1:8080   （先に php -S でサーバーを起動し、seed.sql を入れておく）
declare(strict_types=1);

$BASE = rtrim($argv[1] ?? 'http://127.0.0.1:8080', '/');
$fail = 0;
$count = 0;
$failures = [];
require __DIR__ . '/navigation.php';

/** 失敗の説明を短くする（500 のエラー画面なら、PHP のエラー文の部分を取り出す） */
function brief(string $detail): string
{
    if (($p = strpos($detail, '<pre')) !== false) {
        $detail = html_entity_decode(strip_tags(substr($detail, $p)));
    }
    return substr(preg_replace('/\s+/', ' ', $detail), 0, 700);
}

function ok(bool $cond, string $label, string $detail = ''): void
{
    global $fail, $count, $failures;
    $count++;
    if (!$cond) {
        $fail++;
        $failures[] = ['label' => $label, 'detail' => $detail];
        echo "NG  {$label}" . ($detail !== '' ? "\n      " . brief($detail) : '') . "\n";
    }
}

/** [状態コード, 本文, 見出し] */
// 管理者の鍵：試験用の設定（この場だけの、使い捨ての config.php）に合言葉を足し、鍵を開けた印（Cookie）で試す
require_once dirname(__DIR__) . '/src/admin.php';
$cfgPath = dirname(__DIR__) . '/config.php';
$cfgSrc = is_file($cfgPath) ? (string)file_get_contents($cfgPath) : '';
if ($cfgSrc !== '' && !str_contains($cfgSrc, "'admin_pass'")) {
    file_put_contents($cfgPath, preg_replace('/return \[/', "return [\n    'admin_pass' => 'ci-admin-pass',\n    'web_orders_key' => str_repeat('1',64),", $cfgSrc, 1));
    sleep(4);   // サーバーが、書き換えた設定を読み直すまで待つ（PHP の読み込みの保存が、数秒残るため）
}
$ADMIN_COOKIE = '';
$WEB_SECRET_COOKIE = '';
$NO_ADMIN = true;

function http(string $method, string $path, ?array $json = null, ?array $form = null, string $accept = 'text/html'): array
{
    global $BASE, $ADMIN_COOKIE, $NO_ADMIN, $LINE_ENTRY_COOKIE, $WEB_SECRET_COOKIE;
    $header = "Accept: {$accept}\r\n" . ($NO_ADMIN ? '' : "Cookie: {$ADMIN_COOKIE}; " . ($LINE_ENTRY_COOKIE ?? '') . "; {$WEB_SECRET_COOKIE}\r\n");
    $opts = ['http' => ['method' => $method, 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 180]];
    if ($json !== null) {
        $header .= "Content-Type: application/json\r\n";
        $opts['http']['content'] = json_encode($json, JSON_UNESCAPED_UNICODE);
    } elseif ($form !== null) {
        $header .= "Content-Type: application/x-www-form-urlencoded\r\n";
        $opts['http']['content'] = http_build_query($form);
    } elseif ($method === 'POST') {
        $opts['http']['content'] = '';
    }
    $opts['http']['header'] = $header;
    $body = @file_get_contents($BASE . $path, false, stream_context_create($opts));
    $status = 0;
    foreach ($http_response_header ?? [] as $h) {
        if (preg_match('#^HTTP/\S+ (\d+)#', $h, $m)) {
            $status = (int)$m[1];
        }
    }
    if ($method === 'GET' && $status === 200 && is_string($body) && str_contains($body, '<html')) $GLOBALS['AUDIT_PAGES'][$path] = $body;
    return [$status, $body === false ? '' : $body, $http_response_header ?? []];
}

function api(string $path, array $data): array
{
    [$st, $body] = http('POST', $path, $data, null, 'application/json');
    $j = json_decode($body, true);
    return [$st, is_array($j) ? $j : ['_raw' => substr($body, 0, 300)]];
}

function page_ok(string $path, string $mustContain = ''): string
{
    [$st, $body] = http('GET', $path);
    ok($st === 200, "GET {$path} が 200", "status={$st} " . substr(strip_tags($body), 0, 300));
    ok(!preg_match('/(Warning|Notice|Deprecated|Fatal error|Parse error):/', $body), "GET {$path} に PHP の警告がない",
        (string)(preg_match('/(Warning|Notice|Deprecated|Fatal error)[^\n]{0,200}/', $body, $m) ? $m[0] : ''));
    if ($mustContain !== '') {
        ok(str_contains($body, $mustContain), "GET {$path} に「{$mustContain}」がある");
    }
    return $body;
}

function pdf_ok(string $path, array $mustContainText = []): string
{
    [$st, $body] = http('GET', $path);
    ok($st === 200 && str_starts_with($body, '%PDF') && strlen($body) > 1500, "PDF {$path}", "status={$st} bytes=" . strlen($body) . ' ' . (str_contains($body, '<pre') ? $body : substr($body, 0, 200)));
    if ($mustContainText && str_starts_with($body, '%PDF')) {
        $f = tempnam(sys_get_temp_dir(), 'pdf');
        file_put_contents($f, $body);
        $text = (string)shell_exec('python3 ' . escapeshellarg(__DIR__ . '/pdf_text.py') . ' ' . escapeshellarg($f));
        unlink($f);
        foreach ($mustContainText as $t) {
            ok(str_contains($text, $t), "PDF {$path} の文字に「{$t}」がある", substr($text, 0, 400));
        }
    }
    return $body;
}

function db_val(string $sql): mixed
{
    $cfg = require dirname(__DIR__) . '/config.php';
    static $pdo = null;
    $pdo ??= new PDO("mysql:host={$cfg['db_host']};dbname={$cfg['db_name']};charset=utf8mb4", $cfg['db_user'], $cfg['db_pass']);
    $r = $pdo->query($sql)->fetch(PDO::FETCH_NUM);
    return $r ? $r[0] : null;
}

// 本物の流れで、鍵を開ける（暗証番号を送り、返ってきた印を、以降の試験で使う）
$NO_ADMIN = true;
[$st, , $hdr] = http('POST', '/admin/unlock', null, ['pass' => 'ci-admin-pass', 'next' => '/settings']);
foreach ($hdr as $h) {
    if (preg_match('/^Set-Cookie:\s*(zadmin=[^;]+)/i', $h, $m)) {
        $ADMIN_COOKIE = $m[1];
    }
    if (preg_match('/^Set-Cookie:\s*(zweborders=[^;]+)/i', $h, $m)) $WEB_SECRET_COOKIE = $m[1];
}
ok($ADMIN_COOKIE !== '', '管理者の鍵: 暗証番号で開けられる', 'status=' . $st . ' / config に admin_pass が入っているか: ' . (str_contains((string)@file_get_contents(dirname(__DIR__) . '/config.php'), 'admin_pass') ? 'はい' : 'いいえ'));
$NO_ADMIN = false;

echo "== 画面 ==\n";
ok(trim(http('GET', '/ping')[1]) === 'ok', '/ping');
$h = json_decode(http('GET', '/health')[1], true);
ok(($h['db'] ?? false) === true && ($h['extensions']['pdo_mysql'] ?? false), '/health で DB につながる', json_encode($h));
ok(($h['font'] ?? false) === true, 'PDF のフォントが置かれている');
page_ok('/stock', 'ホーユートリートメント');
[$st, $stockBody] = http('GET', '/stock?store=' . rawurlencode('リッチ'));
ok($st === 200 && str_contains($stockBody, 'class="chip store-chip on">リッチ'), 'リッチに切り替えても在庫画面を表示');
preg_match_all('/class="chip store-chip[^"]*"/', $stockBody, $storeChips);
preg_match_all('~<a href="(/stock\?store=[^"]+)" class="chip store-chip[^"]*"~', $stockBody, $storeLinks);
ok(count($storeLinks[1]) === 2 && count($storeChips[0]) === 2, '店舗ボタンはトップでなく在庫画面へ移動');
page_ok('/', '在庫管理');
page_ok('/', '出勤スケジュール');
page_ok('/', 'href="/web-orders"');
$webOrders = page_ok('/web-orders', 'Web注文');
$webLinks = [
    'アリミノコアミー' => 'https://market.arimino.co.jp/shop/salontop.aspx',
    'ナプラ' => 'https://www.naplatag.jp/Form/Salon/SalonLogin.aspx',
    'オーガニックノート' => 'https://www.dresspoint.co.jp/NoteOrder/',
    'リファ' => 'https://b2b-online.mtg.gr.jp',
    'リーディアル' => 'https://ledeal-ec.com/aec/user/login',
];
foreach ($webLinks as $brand => $url) {
    ok(str_contains($webOrders, $brand) && str_contains($webOrders, 'href="' . $url . '" target="_blank" rel="noopener noreferrer"'), "Web注文: {$brand}の指定URLを別タブで開く");
}
ok(substr_count($webOrders, 'class="web-site"') === 5, 'Web注文: 指定の5社だけを掲載');
page_ok('/settings', 'href="/settings/web-orders"');
$webSettings = page_ok('/settings/web-orders', '会社を追加');
preg_match('/name="form_key" value="([^"]+)"/', $webSettings, $webKey);
$webKey = $webKey[1] ?? '';
ok($webKey !== '', 'Web注文管理: 保存用の鍵がある');
$firstWebId = (int)db_val("SELECT id FROM web_order_sites WHERE seed_key='initial-0'");
$editWeb = ['id'=>$firstWebId,'form_key'=>$webKey,'name'=>'アリミノコアミー','url'=>'https://example.com/updated-order','is_active'=>'1'];
[$st] = http('POST', '/settings/web-orders/save', null, array_replace($editWeb, ['form_key'=>'wrong']));
ok($st === 403, 'Web注文管理: 正しい画面から以外の保存を拒否');
[$st] = http('POST', '/settings/web-orders/save', null, array_replace($editWeb, ['url'=>'javascript:alert(1)']));
ok($st === 400 && db_val("SELECT url FROM web_order_sites WHERE id={$firstWebId}") === $webLinks['アリミノコアミー'], 'Web注文管理: 危険なURLは保存せず元の値を維持');
[$st] = http('POST', '/settings/web-orders/save', null, array_replace($editWeb, ['url'=>'https://user:password@example.com']));
ok($st === 400, 'Web注文管理: パスワードを含んだURLは保存しない');
[$st] = http('POST', '/settings/web-orders/save', null, $editWeb);
ok($st === 302, 'Web注文管理: URL変更を保存');
page_ok('/web-orders', 'https://example.com/updated-order');
ok(db_val("SELECT url FROM web_order_sites WHERE id={$firstWebId}") === $editWeb['url'], 'Web注文管理: 開き直しても初期URLで上書きされない');
[$st] = http('POST', '/settings/web-orders/save', null, array_replace($editWeb, ['is_active'=>'0']));
$hiddenWeb = page_ok('/web-orders');
ok($st === 302 && !str_contains($hiddenWeb, 'class="web-name">アリミノコアミー'), 'Web注文管理: 非表示にした会社を一覧から外す');
[$st] = http('POST', '/settings/web-orders/save', null, array_replace($editWeb, ['url'=>$webLinks['アリミノコアミー']]));
ok($st === 302 && str_contains(page_ok('/web-orders'), $webLinks['アリミノコアミー']), 'Web注文管理: 再表示して元のURLに戻せる');
$addWeb = ['id'=>0,'form_key'=>$webKey,'name'=>'試験用メーカー','url'=>'https://example.com/new-order','is_active'=>'1'];
[$st] = http('POST', '/settings/web-orders/save', null, $addWeb);
$newWebId = (int)db_val("SELECT id FROM web_order_sites WHERE name='試験用メーカー'");
ok($st === 302 && $newWebId > 0 && str_contains(page_ok('/web-orders'), '試験用メーカー'), 'Web注文管理: 新しい会社を追加できる');
http('POST', '/settings/web-orders/save', null, array_replace($addWeb, ['id'=>$newWebId,'is_active'=>'0']));
$NO_ADMIN = true;
[$st] = http('GET', '/settings/web-orders');
ok($st === 302, 'Web注文管理: 管理者解除なしでは編集画面を開けない');
[$st] = http('POST', '/settings/web-orders/save', null, $editWeb);
ok($st === 403, 'Web注文管理: 管理者解除なしでは保存できない');
$NO_ADMIN = false;
$secretForm = ['id'=>$newWebId,'form_key'=>$webKey,'name'=>'試験用メーカー','url'=>'https://example.com/new-order','is_active'=>'0','login_id'=>'fake-salon@example.test','password'=>'TestOnly-Not-A-Real-Password!'];
$correctSecretCookie = $WEB_SECRET_COOKIE;
$WEB_SECRET_COOKIE = '';
[$st] = http('POST','/settings/web-orders/save',null,$secretForm);
ok($st===403, 'Web注文ログイン情報: 通常の設定解除だけでは保存不可');
$WEB_SECRET_COOKIE = $correctSecretCookie;
ok($WEB_SECRET_COOKIE !== '', 'Web注文ログイン情報: 正しい管理者合言葉で専用の鍵が発行される');
[$st] = http('POST','/settings/web-orders/save',null,$secretForm);
$encrypted = (string)db_val("SELECT credentials FROM web_order_sites WHERE id={$newWebId}");
ok($st===302 && str_starts_with($encrypted,'v1:') && !str_contains($encrypted,$secretForm['password']) && !str_contains($encrypted,$secretForm['login_id']), 'Web注文ログイン情報: IDとパスワードを暗号化して保存');
$secretPage=page_ok('/settings/web-orders','保存したログイン情報を表示');
ok(!str_contains($secretPage,$secretForm['password']) && !str_contains($secretPage,$secretForm['login_id']) && !str_contains($secretPage,$encrypted), 'Web注文ログイン情報: HTMLに平文や暗号文を埋め込まない');
[$st,$secretBody,$secretHeaders]=http('POST',"/settings/web-orders/{$newWebId}/credentials",null,['form_key'=>$webKey]);
$revealed=json_decode($secretBody,true);
ok($st===200 && ($revealed['password']??'')===$secretForm['password'] && ($revealed['login_id']??'')===$secretForm['login_id'], 'Web注文ログイン情報: 管理者だけが表示用に復号できる');
ok((bool)array_filter($secretHeaders,static fn($h)=>stripos($h,'Cache-Control:')===0 && str_contains($h,'no-store')), 'Web注文ログイン情報: 復号結果をキャッシュしない');
[$st]=http('POST',"/settings/web-orders/{$newWebId}/credentials",null,['form_key'=>'wrong']);
ok($st===403,'Web注文ログイン情報: 不正な表示リクエストを拒否');
$WEB_SECRET_COOKIE='';
[$st]=http('POST',"/settings/web-orders/{$newWebId}/credentials",null,['form_key'=>$webKey]);
ok($st===403,'Web注文ログイン情報: 専用の解除なしでは復号不可');
$WEB_SECRET_COOKIE=$correctSecretCookie;
$blankSecret=array_replace($secretForm,['login_id'=>'','password'=>'']);
[$st]=http('POST','/settings/web-orders/save',null,$blankSecret);
ok($st===302 && db_val("SELECT credentials FROM web_order_sites WHERE id={$newWebId}")===$encrypted,'Web注文ログイン情報: 空欄でURLを保存してもログイン情報は消えない');
[$st]=http('POST','/settings/web-orders/save',null,array_replace($blankSecret,['clear_credentials'=>'1']));
ok($st===302 && db_val("SELECT credentials FROM web_order_sites WHERE id={$newWebId}")===null,'Web注文ログイン情報: 明示した時だけ保存情報を削除');



page_ok('/?store=' . rawurlencode('リッチ'));
page_ok('/usage', 'NCSシャンプー');
page_ok('/usage?supplier=' . rawurlencode('株式会社ワールド美容'));
page_ok('/order', '店舗を選択');
page_ok('/order?store=' . rawurlencode('イノ'), '株式会社ワールド美容');
page_ok('/order/form?store=' . rawurlencode('イノ') . '&supplier=' . rawurlencode('株式会社ワールド美容'), 'ミントトリートメント');
page_ok('/order/form?store=' . rawurlencode('イノ') . '&supplier=' . rawurlencode('株式会社ワールド美容'), 'data-def=');
// 両店舗のナビゲーションと各仕入先の入口を実画面で検査。
foreach (['イノ', 'リッチ'] as $testStore) {
    $storeQuery = rawurlencode($testStore);
    foreach (['/stock', '/usage', '/order'] as $screen) {
        $screenBody = page_ok($screen . '?store=' . $storeQuery);
        foreach (['/stock', '/usage', '/order'] as $destination) {
            ok(str_contains($screenBody, 'href="' . $destination . '?store=' . $storeQuery . '" class="nav-link'), "{$screen}: {$destination}へ{$testStore}を引き継ぐ");
        }
    }
    $supplierBody = page_ok('/order?store=' . $storeQuery);
    preg_match_all('~href="(/order/form\?[^"]+)"~', $supplierBody, $supplierLinks);
    ok(count($supplierLinks[1]) >= 2, "{$testStore}: 仕入先への入口がある");
    foreach ($supplierLinks[1] as $href) {
        $formBody = page_ok(html_entity_decode($href, ENT_QUOTES, 'UTF-8'));
        ok(str_contains($formBody, 'href="/order?store=' . $storeQuery . '"'), "仕入先一覧に{$testStore}を維持して戻る");
        if (str_contains($formBody, '在庫画面で数える')) {
            ok(str_contains($formBody, 'href="/stock?store=' . $storeQuery . '"'), "在庫確認へ{$testStore}を維持して戻る");
        }
    }
}
page_ok('/order/history');
page_ok('/settings', '発注の取り消し');
page_ok('/settings/orders');
page_ok('/settings/contacts', '山田');
page_ok('/products', 'ホーユートリートメント');
page_ok('/products?supplier=all');
page_ok('/prices', 'アルマダ1000ml');
page_ok('/customer-orders');
ok(http('GET', '/no-such-page')[0] === 404, '存在しない画面は 404');

echo "== 在庫 ==\n";
[$st, $j] = api('/api/stock', ['product_id' => 1, 'store' => 'イノ', 'op' => 'delta', 'value' => 2]);
ok($st === 200 && ($j['qty'] ?? null) == 7, '＋2で在庫が7になる', json_encode($j, JSON_UNESCAPED_UNICODE));
$ver = $j['version'] ?? 0;
[$st, $j] = api('/api/stock', ['product_id' => 1, 'store' => 'イノ', 'op' => 'set', 'value' => 4, 'version' => $ver - 1]);
ok($st === 409 && !empty($j['conflict']), '古い version での上書きは 409', json_encode($j, JSON_UNESCAPED_UNICODE));
[$st, $j] = api('/api/stock', ['product_id' => 1, 'store' => 'イノ', 'op' => 'set', 'value' => 4, 'version' => $ver]);
ok($st === 200 && ($j['qty'] ?? null) == 4 && $j['checked_at'] !== '', '数を直接入力すると保存され、確認日時が付く', json_encode($j, JSON_UNESCAPED_UNICODE));
[$st, $j] = api('/api/stock', ['product_id' => 1, 'store' => 'イノ', 'op' => 'delta', 'value' => -10]);
ok($st === 200 && ($j['qty'] ?? null) == 0, '－で0未満にはならない', json_encode($j, JSON_UNESCAPED_UNICODE));
[$st, $j] = api('/api/stock', ['product_id' => 99999, 'store' => 'イノ', 'op' => 'delta', 'value' => 1]);
ok($st === 404, '存在しない商品は 404');
[$st, $j] = api('/api/stock', ['product_id' => 1, 'store' => 'イノ', 'op' => 'set', 'value' => -1]);
ok($st === 400, '0未満は 400');
[$st, $j] = api('/api/stock', ['product_id' => 1, 'store' => 'リッチ', 'op' => 'check']);
ok($st === 200 && ($j['qty'] ?? null) == 0 && $j['checked_at'] !== '', '店舗リッチで初めて「確認」すると、在庫0の行ができる', json_encode($j, JSON_UNESCAPED_UNICODE));
[$st, $j] = api('/api/stock/check_category', ['store' => 'イノ', 'category' => 'トリートメント']);
ok($st === 200 && ($j['count'] ?? 0) >= 2, '棚の一括確認', json_encode($j, JSON_UNESCAPED_UNICODE));
[$st, $j] = api('/api/stock', ['product_id' => 1, 'store' => 'イノ', 'op' => 'set', 'value' => 5]);

echo "== 使用入力と発注 ==\n";
[$st, $j] = api('/api/usage', ['product_id' => 2, 'store' => 'イノ', 'delta' => 3]);
ok($st === 200 && $j['pending'] == 3 && $j['today'] == 3, '使用 +3', json_encode($j));
ok($st === 200 && preg_match('#^\d+/\d+ \d{2}:\d{2}$#', (string)($j['last'] ?? '')), '使用入力: 入力した日時が返る', json_encode($j));
[$st, $j] = api('/api/usage', ['product_id' => 2, 'store' => 'イノ', 'delta' => -1]);
ok($st === 200 && $j['pending'] == 2, '使用 −1', json_encode($j));
[$st, $j] = api('/api/usage', ['product_id' => 2, 'store' => 'イノ', 'delta' => -5]);
ok($st === 400 && $j['pending'] == 2, '使用を0より少なくはできない', json_encode($j, JSON_UNESCAPED_UNICODE));
ok((float)db_val("SELECT current_qty FROM stock WHERE product_id=2 AND store='イノ'") == -1.0, '使用入力で在庫が減る（1 − 2 = −1）');

$body = page_ok('/order/form?store=' . rawurlencode('イノ') . '&supplier=' . rawurlencode('株式会社ワールド美容'));
preg_match('/USAGE_UPTO\s*=\s*(\d+)/', $body, $m);
$upto = (int)($m[1] ?? 0);
ok($upto > 0, '発注画面に使用入力の範囲(USAGE_UPTO)が出る');
preg_match('/REQUEST_KEY\s*=\s*"([0-9a-f]{32})"/', $body, $m);
$rk = $m[1] ?? '';
ok($rk !== '', '発注画面に二重送信防止の鍵が出る');

[$st, $j] = api('/api/order_draft', ['store' => 'イノ', 'supplier' => '株式会社ワールド美容', 'items' => ['1' => [2, 0.0]], 'custom' => [['name' => '手入力', 'spec' => '', 'qty' => 1]]]);
ok($st === 200 && !empty($j['saved_at']), '発注の下書きを保存', json_encode($j, JSON_UNESCAPED_UNICODE));
page_ok('/order/form?store=' . rawurlencode('イノ') . '&supplier=' . rawurlencode('株式会社ワールド美容'), '手入力');

$before1 = (float)db_val("SELECT current_qty FROM stock WHERE product_id=1 AND store='イノ'");
$payload = ['store' => 'イノ', 'supplier' => '株式会社ワールド美容', 'month' => (int)date('n'), 'day' => (int)date('j'), 'usage_upto' => $upto, 'request_key' => $rk,
    'items' => [['product_id' => 1, 'order_qty' => 3, 'base_qty' => 3, 'stock_qty' => 5], ['product_id' => 2, 'order_qty' => 2],
        ['custom_name' => '手入力の品', 'order_qty' => 1], ['product_id' => 3, 'order_qty' => 0]]];
[$st, $j] = api('/order/save', $payload);
ok($st === 200 && !empty($j['order_id']), '発注を確定', json_encode($j, JSON_UNESCAPED_UNICODE));
$oid = (int)($j['order_id'] ?? 0);
ok((float)db_val("SELECT current_qty FROM stock WHERE product_id=1 AND store='イノ'") == $before1 + 3, '発注した分が在庫に足される');
ok((int)db_val("SELECT COUNT(*) FROM order_items WHERE order_id={$oid}") === 3, '数量0の行は入らない');
ok((int)db_val('SELECT COUNT(*) FROM order_drafts') === 0, '確定すると下書きが消える');
[$st, $j2] = api('/order/save', $payload);
ok($st === 200 && ($j2['order_id'] ?? 0) === $oid && !empty($j2['repeated']), '同じ鍵の二重送信は、最初の1件を返す', json_encode($j2));
// 前年の同じ月日は、今年の二重発注として扱わない。
$originalCreatedAt = db_val("SELECT created_at FROM orders WHERE id={$oid}");
db_val("UPDATE orders SET created_at=DATE_SUB(created_at, INTERVAL 1 YEAR) WHERE id={$oid}");
$priorYearPayload = $payload;
$priorYearPayload['request_key'] = bin2hex(random_bytes(16));
[$st, $prior] = api('/order/save', $priorYearPayload);
ok($st === 200 && !empty($prior['order_id']), '前年の同じ月日の発注は今年の重複にならない', json_encode($prior));
if (!empty($prior['order_id'])) api('/order/' . (int)$prior['order_id'] . '/delete', []);
db_val("UPDATE orders SET created_at='" . (new DateTimeImmutable($originalCreatedAt))->format('Y-m-d H:i:s') . "' WHERE id={$oid}");
$payload['request_key'] = bin2hex(random_bytes(16));
[$st, $j3] = api('/order/save', $payload);
ok($st === 409 && !empty($j3['duplicate']), '同じ日・同じ仕入先は、確認なしでは確定しない', json_encode($j3, JSON_UNESCAPED_UNICODE));
$payload['allow_duplicate'] = true;
[$st, $j4] = api('/order/save', $payload);
ok($st === 200 && ($j4['order_id'] ?? 0) !== $oid, '確認ありなら確定できる');
$oid2 = (int)($j4['order_id'] ?? 0);

[$st, $j] = api('/api/usage', ['product_id' => 2, 'store' => 'イノ', 'delta' => 1]);
ok($st === 200 && $j['pending'] == 1, '発注確定のあとは、使用数が数え直しになる（前の分は引き継がない）', json_encode($j));

page_ok("/order/{$oid}/print", '株式会社ワールド美容');
pdf_ok("/order/{$oid}/pdf", ['株式会社ワールド美容 御中', '手入力の品']);
pdf_ok("/order/{$oid}/pdf?inline=1");
ok(db_val("SELECT pdf_ver FROM orders WHERE id={$oid}") === '4', '作ったPDFは保存される');
[$st, $j] = http('POST', "/order/{$oid}/remark", ['remark' => '午前中の配達希望']);
ok($st === 200, '備考を保存できる', (string)$st);
ok(db_val("SELECT pdf FROM orders WHERE id={$oid}") === null, '備考を直すとPDFは作り直しになる');
page_ok("/order/{$oid}/print", '午前中の配達希望');
pdf_ok("/order/{$oid}/pdf", ['午前中の配達希望']);
[$st] = http('POST', "/order/{$oid}/email", null, []);
ok($st === 400, 'メールアドレスがなければ、メールは送らない', (string)$st);
page_ok('/settings/contacts', 'メール');
page_ok('/order/history', '株式会社ワールド美容');
page_ok('/settings/orders', '取り消す');

$after1 = (float)db_val("SELECT current_qty FROM stock WHERE product_id=1 AND store='イノ'");
[$st, $j] = api("/order/{$oid2}/delete", []);
ok($st === 200, '発注の取り消し');
ok((float)db_val("SELECT current_qty FROM stock WHERE product_id=1 AND store='イノ'") == $after1 - 3, '取り消すと、足した分が在庫から引かれる');
ok((int)db_val("SELECT COUNT(*) FROM orders WHERE id={$oid2}") === 0, '取り消した発注は消える');
[$st, $j] = api("/order/{$oid2}/delete", []);
ok($st === 404, '2回目の取り消しは 404');

echo "== お客様注文 ==\n";
[$st,$stockOrder]=api('/customer-orders/save',['customer'=>'在庫連動テスト','store'=>'イノ','customs'=>[['name'=>'在庫で用意する商品','price'=>100,'qty'=>2]]]);
$sid=(int)$stockOrder['id']; $siid=(int)db_val("SELECT id FROM customer_order_items WHERE order_id={$sid}");
api("/customer-orders/{$sid}/items/{$siid}/ready",['qty'=>1]);
pdf_ok("/customer-orders/unordered/pdf?order={$sid}",['在庫で用意する商品','× 1']);
api("/customer-orders/{$sid}/items/{$siid}/ready",['qty'=>2]);
pdf_ok("/customer-orders/unordered/pdf?order={$sid}",['未発注の商品はありません']);
api("/customer-orders/{$sid}/ordered",['ordered'=>true]);
ok((int)db_val("SELECT ordered FROM customer_order_items WHERE id={$siid}")===0,'全部準備済の商品は一括発注の記録対象にしない');
$listReady=page_ok('/customer-orders','発注不要');
ok(str_contains($listReady,'data-ordered="1"'),'準備済みの注文は未発注フィルターから外れる');
api("/customer-orders/{$sid}/items/{$siid}/ready",['qty'=>1]);
pdf_ok("/customer-orders/unordered/pdf?order={$sid}",['× 1']);
api("/customer-orders/{$sid}/delete",[]);

$cust = ['customer' => '田中 花子', 'phone' => '090-1111-2222', 'memo' => 'テスト', 'store' => 'リッチ', 'campaign' => true, 'discount_pct' => 16,
    'request_key' => bin2hex(random_bytes(16)),
    'items' => [['price_id' => 1, 'qty' => 3], ['price_id' => 2, 'qty' => 7], ['price_id' => 3, 'qty' => 2]],
    'customs' => [['name' => '手書きの品', 'price' => 1000, 'qty' => 1]]];
[$st, $j] = api('/customer-orders/save', $cust);
ok($st === 200 && !empty($j['id']), 'お客様注文を保存', json_encode($j, JSON_UNESCAPED_UNICODE));
$cid = (int)($j['id'] ?? 0);
[$st, $jr] = api('/customer-orders/save', $cust);
ok($st === 200 && ($jr['id'] ?? 0) === $cid && !empty($jr['repeated']), '同じ鍵の二重送信は、最初の1件を返す');
$body = page_ok("/customer-orders/{$cid}", 'アルマダ特別割引');
// 手書きの品（1,000円）を含めた金額。アルマダ1000mlだけ、16%引きのあとに、1本につき460円引き（レジの「アルマダ5%」）
$expected = [[13200, 16.0], [5300, 16.0], [1000, 16.0]];
$sub = 0; $pay = 7 * (intdiv(11000 * 8400 + 99999, 100000) * 10 - 460);
foreach ($expected as [$a, $pct]) {
    $sub += $a;
    $p100 = (int)round($pct * 100);
    $pay += min($a, intdiv($a * (10000 - $p100) + 100000 - 1, 100000) * 10);
}
ok(str_contains($body, '¥' . number_format($pay)), "お客様注文の合計に ¥" . number_format($pay) . ' が出る', substr(strip_tags($body), 0, 0));
ok(str_contains($body, '16%引き'), '行ごとに「16%引き」が出る');
page_ok('/customer-orders', '田中');
page_ok("/prices?order={$cid}", '田中');
pdf_ok("/customer-orders/{$cid}/pdf", ['ご注文用紙', '合計', number_format($pay)]);
pdf_ok('/customer-orders/unordered/pdf', ['未発注の商品']);
pdf_ok("/customer-orders/unordered/pdf?order={$cid}&store=" . rawurlencode('リッチ'), ['田中']);
[$st, $j] = api("/customer-orders/{$cid}/ordered", ['ordered' => true]);
ok($st === 200 && (int)db_val("SELECT COUNT(*) FROM customer_order_items WHERE order_id={$cid} AND ordered=1") === 4, '全部を発注済みにする');
[$st, $j] = api("/customer-orders/{$cid}/ordered", ['ordered' => false]);
// 今後の変更には操作履歴と取り消しがある。部分発注を丸ごと戻しても直前を復元できる。
$historyBody=page_ok("/customer-orders/{$cid}",'直前の操作を元に戻す');
preg_match('/const historyKey = "([a-f0-9]+)"/', $historyBody,$hm);
$historyKey=$hm[1]??'';
ok($historyKey!=='','操作を戻すための画面の鍵がある');
$firstIid=(int)db_val("SELECT MIN(id) FROM customer_order_items WHERE order_id={$cid}");
[$st,$marked]=api("/customer-orders/{$cid}/items/{$firstIid}/ordered",['ordered'=>true]);
[$st,$cleared]=api("/customer-orders/{$cid}/ordered",['ordered'=>false]);
$hid=(int)($cleared['history'][0]['id']??0);
[$st]=api("/customer-orders/{$cid}/history/{$hid}/undo",['form_key'=>'wrong']);
ok($st===403,'履歴を戻す操作は画面の鍵が必要');
[$st,$restored]=api("/customer-orders/{$cid}/history/{$hid}/undo",['form_key'=>$historyKey,'state_key'=>$cleared['state_key']]);
ok($st===200 && count($restored['ordered_items'])===1 && (int)$restored['ordered_items'][0]===$firstIid,'一括で未発注にした直前の部分発注を正確に戻せる');
[$st]=api("/customer-orders/{$cid}/history/{$hid}/undo",['form_key'=>$historyKey]);
ok($st===409,'同じ操作の取り消しを繰り返して適用しない');
[$st]=api("/customer-orders/{$cid}/items/{$firstIid}/ready",['qty'=>1,'state_key'=>$cleared['state_key']]);
ok($st===409,'古い画面から最新の状態を上書きしない');
api("/customer-orders/{$cid}/ordered",['ordered'=>false]);

$iid = (int)db_val("SELECT id FROM customer_order_items WHERE order_id={$cid} AND price_id=2");
[$st, $j] = api("/customer-orders/{$cid}/items/{$iid}/ordered", ['ordered' => true]);
ok($st === 200 && (int)db_val("SELECT ordered FROM customer_order_items WHERE id={$iid}") === 1, '商品1つを発注済みにする');
[$st, $editBody] = http('GET', "/prices?order={$cid}");
ok($st === 200 && str_contains($editBody, 'class="order-state done">発注済み') && str_contains($editBody, 'class="order-state">未発注'), '注文編集に未発注と発注済みを表示');
[$st, $j] = api("/customer-orders/{$cid}/items/99999/ordered", ['ordered' => true]);
ok($st === 404, '存在しない商品は 404');
[$st,$part] = api("/customer-orders/{$cid}/items/{$iid}/ready", ['qty'=>1]);
ok($st===200 && $part['ready_units']===1 && !$part['ready'], '同じ商品7個のうち1個だけ準備済みにできる');
$partialHistory=(int)$part['history'][0]['id'];
[$st,$undone]=api("/customer-orders/{$cid}/history/{$partialHistory}/undo",['form_key'=>$historyKey]);
ok($st===200 && $undone['ready_units']===0,'準備数量の変更も直前の個数へ戻せる');
api("/customer-orders/{$cid}/items/{$iid}/ready",['qty'=>1]);

[$st] = api("/customer-orders/{$cid}/items/{$iid}/ready", ['qty'=>8]);
ok($st===400, '注文数を超える準備数は拒否する');
[$st] = api("/customer-orders/{$cid}/items/{$iid}/ready", ['qty'=>-1]);
ok($st===400, '準備数のマイナスは拒否する');
[$st, $j] = api("/customer-orders/{$cid}/items/{$iid}/ready", ['ready'=>true]);
ok($st===200 && $j['ready_count']===1 && !$j['ready'], '商品1つだけ準備済みにでき、注文全体は未準備のまま');
page_ok('/customer-orders', '一部準備 7/13点');
page_ok("/customer-orders/{$cid}", 'ready-control');
[$st] = api('/customer-orders/' . ($cid+9999) . "/items/{$iid}/ready", ['ready'=>true]);
ok($st===404, '別注文の商品を準備済みにできない');
[$st] = api("/customer-orders/{$cid}/items/{$iid}/ready", ['ready'=>'yes']);
ok($st===400, '商品別準備は不正な入力を拒否');
$cust['id'] = $cid;
$cust['items'][] = ['price_id' => 4, 'qty' => 1];
$cust['request_key'] = null;
[$st, $j] = api('/customer-orders/save', $cust);
ok($st === 200 && ($j['id'] ?? 0) === $cid, '直して保存');
page_ok("/prices?order={$cid}", 'id="edit-save"');
page_ok("/prices?order={$cid}", '変更を保存');
ok((int)db_val("SELECT ordered FROM customer_order_items WHERE order_id={$cid} AND price_id=2") === 1, '直して保存しても、発注済みの印は残る');
ok((int)db_val("SELECT COUNT(*) FROM customer_order_items WHERE order_id={$cid}") === 5, '商品が増えた分だけ行が増える');
ok((float)db_val("SELECT discount_pct FROM customer_order_items WHERE order_id={$cid} AND price_id=4")===5.0,'リファの年末キャンペーンは通常割引率にかかわらず5%で保存');
pdf_ok("/customer-orders/{$cid}/pdf",['5%引き']);
ok((int)db_val("SELECT ready FROM customer_order_items WHERE order_id={$cid} AND price_id=2")===1, '編集しても数量が同じ商品の準備済みは残る');
$cust['items'][1]['qty']=8;
[$st] = api('/customer-orders/save',$cust);
ok($st===200 && (int)db_val("SELECT ready FROM customer_order_items WHERE order_id={$cid} AND price_id=2")===0, '数量を変更した商品は再確認のため未準備に戻る');
$partialId=(int)db_val("SELECT id FROM customer_order_items WHERE order_id={$cid} AND price_id=2");
api("/customer-orders/{$cid}/items/{$partialId}/ready",['qty'=>1]);
api('/customer-orders/save',$cust);
ok((int)db_val("SELECT ready_qty FROM customer_order_items WHERE order_id={$cid} AND price_id=2")===1,'編集保存でも1個だけ準備済の状態を保持する');
$cust['items'][1]['qty']=7;
api('/customer-orders/save',$cust);

[$st, $j] = api('/customer-orders/save', ['customer' => '', 'items' => []]);
ok($st === 400, 'お客様名なしは 400');
[$st, $j] = api('/customer-orders/save', ['customer' => 'A', 'store' => 'イノ', 'items' => [['price_id' => 999, 'qty' => 1]]]);
ok($st === 400, '価格表にない商品は 400');
pdf_ok('/prices/pdf', ['商品価格表', 'アルマダ1000ml', '11,000']);
pdf_ok('/prices/pdf');
[$st, $j] = api("/customer-orders/{$cid}/status", ['field' => 'delivered', 'on' => true]);
ok($st === 200 && !empty($j['delivered']) && !empty($j['ready']) && $j['delivered_at'] !== '', 'お渡し済にすると、準備済にもなる');
ok((int)db_val("SELECT COUNT(*) FROM customer_order_items WHERE order_id={$cid} AND ready=1")===5, '一括お渡し済は商品別の準備済みにも反映');
$iid=(int)db_val("SELECT id FROM customer_order_items WHERE order_id={$cid} AND price_id=2");
[$st,$j]=api("/customer-orders/{$cid}/items/{$iid}/ready",['ready'=>false]);
ok($st===200 && !$j['ready'] && !$j['delivered'] && $j['ready_count']===4, '1商品を未準備に戻すと全体の準備済とお渡し済も解除');
[$st,$j]=api("/customer-orders/{$cid}/items/{$iid}/ready",['ready'=>true]);
ok($st===200 && $j['ready'] && !$j['delivered'] && $j['ready_count']===5, '全商品が準備済になると注文全体も準備済になる');
api("/customer-orders/{$cid}/status",['field'=>'delivered','on'=>true]);
// 旧DBからの移行を再現。従来の一括準備済が失われないことを確認する。
db_val('ALTER TABLE customer_order_items DROP COLUMN ready');
page_ok("/customer-orders/{$cid}", 'ready-control');
ok((int)db_val("SELECT COUNT(*) FROM customer_order_items WHERE order_id={$cid} AND ready=1")===5, '既存DB移行で一括準備済を商品別に引き継ぐ');

page_ok("/customer-orders/{$cid}", 'お渡し済');
page_ok('/customer-orders', 'お渡し済');
[$st, $j] = api("/customer-orders/{$cid}/status", ['field' => 'ready', 'on' => false]);
ok($st === 200 && empty($j['ready']) && empty($j['delivered']), '準備済を外すと、お渡し済も外れる');
[$st] = api("/customer-orders/{$cid}/status", ['field' => 'bogus', 'on' => true]);
ok($st === 400, '準備済・お渡し済以外の指定は断る');
[$st, $j] = api("/customer-orders/{$cid}/delete", []);
ok($st === 200 && (int)db_val("SELECT COUNT(*) FROM customer_order_items WHERE order_id={$cid}") === 0, 'お客様注文を削除すると、明細も消える');

echo "== 商品マスターと担当者 ==\n";
[$st, $body] = http('POST', '/products/add', null, ['name' => 'テスト新商品', 'category' => 'トリートメント', 'supplier' => '株式会社ワールド美容',
    'base_qty_ino' => '3', 'base_qty_rich' => '1', 'request_key' => 'k' . bin2hex(random_bytes(8))], 'application/json');
$j = json_decode($body, true);
ok($st === 200 && !empty($j['ok']) && str_contains((string)($j['url'] ?? ''), '#p'), '商品を追加（JSON）', $body);
$newId = (int)db_val("SELECT id FROM products WHERE name='テスト新商品'");
ok($newId > 0, '追加した商品がある');
ok((int)db_val("SELECT COUNT(*) FROM product_base WHERE product_id={$newId}") === 2, '店舗ごとの基準数が2つ入る');
ok((float)db_val("SELECT base_qty FROM product_base WHERE product_id={$newId} AND store='リッチ'") == 1.0, 'リッチの基準数が入る');
[$st] = http('POST', '/products/add', null, ['name' => '', 'supplier' => '株式会社ワールド美容']);
ok($st === 302, '商品名が空ならもどる（302）');
[$st, $j] = api("/products/{$newId}/move", ['dir' => 'up']);
ok($st === 200 && !empty($j['ok']), '商品を上へ', json_encode($j));
[$st, $j] = api("/products/{$newId}/move", ['dir' => 'sideways']);
ok($st === 400, '向きが不正なら 400');
[$st, $body] = http('POST', "/products/{$newId}/base", null, ['store' => 'イノ', 'base_qty' => '9']);
ok($st === 200 && (float)db_val("SELECT base_qty FROM product_base WHERE product_id={$newId} AND store='イノ'") == 9.0, '基準数を変える');
[$st, $body] = http('POST', "/products/{$newId}/supplier", null, ['supplier' => '株式会社クリエイティブブレーン']);
ok($st === 200 && db_val("SELECT supplier FROM products WHERE id={$newId}") === '株式会社クリエイティブブレーン', '仕入先を変える');
[$st] = http('POST', "/products/{$newId}/toggle", null, []);
ok($st === 302 && (int)db_val("SELECT is_active FROM products WHERE id={$newId}") === 0, '無効化する');
[$st] = http('POST', '/settings/contacts/add', null, ['supplier_name' => '株式会社クリエイティブブレーン', 'contact_name' => '鈴木', 'fax' => '06-1234-5678']);
ok($st === 302 && (int)db_val("SELECT COUNT(*) FROM supplier_contacts WHERE contact_name='鈴木'") === 1, '担当者を足す');
$cidc = (int)db_val("SELECT id FROM supplier_contacts WHERE contact_name='鈴木'");
[$st] = http('POST', "/settings/contacts/{$cidc}/update", null, ['contact_name' => '鈴木二郎', 'fax' => '']);
ok($st === 302 && (int)db_val("SELECT COUNT(*) FROM supplier_contacts WHERE contact_name='鈴木二郎'") === 1, '担当者を直す');
page_ok('/settings/contacts', '鈴木二郎');
[$st] = http('POST', "/settings/contacts/{$cidc}/delete", null, []);
ok($st === 302 && (int)db_val("SELECT COUNT(*) FROM supplier_contacts WHERE id={$cidc}") === 0, '担当者を消す');

// ── メニュー・シフト（新しい表だけを使う。在庫・発注には触らない） ──
page_ok('/', '出勤スケジュール');
page_ok('/prices', 'V3 エキサイティング ファンデーション レフィル');
ok((int)db_val("SELECT COUNT(*) FROM data_migrations WHERE name = '2026-11-02-v3-foundation'") === 1, 'データの書き換え: 記録が残る');
ok((int)db_val("SELECT COUNT(*) FROM data_migrations WHERE name = '2026-11-04-cota-products'") === 1, 'データの書き換え: コタ商品の追加が済んでいる');
ok((int)db_val("SELECT COUNT(*) FROM product_base b JOIN products p ON p.id = b.product_id WHERE p.supplier = '株式会社クリエイティブブレーン' AND b.store = 'リッチ'") >= 1, 'コタ商品に、店ごとの基準数がある');
ok((int)db_val("SELECT COUNT(*) FROM products WHERE supplier = 'コアミー・エクラリティWEB注文'") === 30, '新しい仕入先: コアミー・エクラリティとアリミノの商品が入っている');
page_ok('/order/form?store=' . rawurlencode('イノ') . '&supplier=' . rawurlencode('コアミー・エクラリティWEB注文'), 'ダイヤボンドシールド');
ok((int)db_val("SELECT COUNT(*) FROM products WHERE supplier = 'コアミー・エクラリティWEB注文' AND category = 'コアミー STEP3.5' AND is_active = 1") === 0, 'コアミーSTEP3.5は外れている');
ok((int)db_val("SELECT COUNT(*) FROM products WHERE supplier = 'コアミー・エクラリティWEB注文' AND name = '新コアミーシャンプーS 250ml' AND sort_order < 0") === 1, 'アリミノ商品が、サロンケアの前に入っている');
ok((int)db_val("SELECT COUNT(*) FROM data_migrations WHERE name = '2026-11-06-line-contacts-supplier-rename'") === 1, 'データの書き換え: LINEの紐付けの仕入先名も直っている');
ok((int)db_val("SELECT COUNT(*) FROM data_migrations WHERE name = '2026-11-02-supplier-mitsui'") === 1, 'データの書き換え: 仕入先の名前の変更が済んでいる');
ok((int)db_val("SELECT COUNT(*) FROM products WHERE supplier = '三井コーポレーション'") === 0, '商品に、古い仕入先の名前が残っていない');
ok((int)db_val("SELECT COUNT(*) FROM price_items WHERE name = 'V3 エキサイティング ファンデーション レフィル'") === 1, 'データの書き換え: 追加が1件だけ');
[$st] = http('GET', '/menu');
ok($st === 302, '/menu は、トップの画面に移す', "status={$st}");
page_ok('/schedule');
$storeCalendar = page_ok('/schedule?month=2026-11', 'href="/schedule/pdf?month=2026-11"');
ok(!str_contains($storeCalendar, 'LINE自動送信'), '店舗カレンダーにLINE配信の枠を表示しない');
pdf_ok('/schedule/pdf?month=2026-11', ['2026年11月', '店舗スケジュール', '店休日', 'ゴミ出し']);
$NO_ADMIN = true;
[$filterStatus, , $filterHeaders] = http('GET', '/products?supplier=all');
$filterLocation = '';
foreach ($filterHeaders as $header) { if (stripos($header, 'Location:') === 0) $filterLocation = trim(substr($header, 9)); }
parse_str((string)parse_url($filterLocation, PHP_URL_QUERY), $filterArgs);
ok($filterStatus === 302 && ($filterArgs['next'] ?? '') === '/products?supplier=all', '管理者解除の後も商品の仕入先条件を維持する');
[$st] = http('GET', '/settings/line');
ok($st === 302, 'LINE設定: 鍵がかかっている（合言葉の画面へ）', "status={$st}");
[$st] = http('GET', '/settings');
ok($st === 302, '設定: 鍵がかかっている');
[$st] = http('GET', '/products');
ok($st === 302, '商品マスター: 鍵がかかっている');
[$st] = http('POST', '/order/1/delete', null, []);
ok($st === 403, '発注の取り消し: 鍵なしでは断る', "status={$st}");
page_ok('/admin/unlock', '暗証番号');
[$st] = http('POST', '/settings/line/assign', null, ['user_id' => 'U' . str_repeat('0', 32), 'supplier' => '株式会社クリエイティブブレーン']);
ok($st === 403, 'LINE設定: 鍵なしでは、ひも付けできない', "status={$st}");
$NO_ADMIN = false;
[$st, $lockBody, $lockHeaders] = http('GET', '/settings/line');
ok($st === 302, 'LINE登録: 設定の鍵が開いていても改めて解除が必要');
[$st] = http('POST', '/settings/line/assign', null, ['user_id'=>'U'.str_repeat('0',32), 'supplier'=>'']);
ok($st === 403, 'LINE登録: 設定の解除だけでは直接変更できない');
[$st, $unlockBody, $unlockHeaders] = http('POST', '/admin/unlock', null, ['pass'=>'ci-admin-pass', 'next'=>'/settings/line']);
$LINE_ENTRY_COOKIE = '';
foreach ($unlockHeaders as $h) { if (preg_match('/^Set-Cookie:\s*(zline_entry=[^;]+)/i', $h, $cookieMatch)) { $LINE_ENTRY_COOKIE=$cookieMatch[1]; } }
ok($st === 302 && $LINE_ENTRY_COOKIE !== '', 'LINE登録: 同じ合言葉で専用の入室を許可');
page_ok('/settings/line', 'LINE');
$LINE_ENTRY_COOKIE = '';
[$st] = http('GET', '/settings/line');
ok($st === 302, 'LINE登録: 開き直すと再ロック');
$recipientId = 'U' . str_repeat('0', 32);
db_val("INSERT INTO line_contacts (user_id, display_name, supplier, last_text, last_at) VALUES ('{$recipientId}', '送信先ロック試験', '株式会社ワールド美容', '', NOW())");
[$st, $b, $headers] = http('POST', '/admin/unlock', null, ['pass'=>'ci-admin-pass','next'=>'/settings/line']);
foreach ($headers as $h) { if (preg_match('/^Set-Cookie:\s*(zline_entry=[^;]+)/i', $h, $mCookie)) { $LINE_ENTRY_COOKIE=$mCookie[1]; } }
[$st, $recipientPage] = http('GET', '/settings/line');
$LINE_ENTRY_COOKIE='';
ok($st === 200 && str_contains($recipientPage, '<fieldset disabled class="ln-fields">'), 'LINE送信先: 登録画面を開いても選択欄はロック');
preg_match('/name="line_registration_key" value="([^"]+)"/', $recipientPage, $keyMatch);
$recipientForm = ['line_registration_key'=>$keyMatch[1]??'', 'user_id'=>$recipientId, 'supplier'=>'株式会社トピー商事','previous_supplier'=>'株式会社ワールド美容'];
[$st] = http('POST', '/settings/line/assign', null, $recipientForm);
ok($st === 403 && db_val("SELECT supplier FROM line_contacts WHERE user_id='{$recipientId}'") === '株式会社ワールド美容', 'LINE送信先: 明示的な保存確認なしでは変えない');
$recipientForm['confirm_change']='1';
[$st] = http('POST', '/settings/line/assign', null, $recipientForm);
ok($st === 302 && db_val("SELECT supplier FROM line_contacts WHERE user_id='{$recipientId}'") === '株式会社トピー商事', 'LINE送信先: 確認した変更だけ保存');
$recipientForm['supplier']='';
[$st] = http('POST', '/settings/line/assign', null, $recipientForm);
ok($st === 302 && db_val("SELECT supplier FROM line_contacts WHERE user_id='{$recipientId}'") === '株式会社トピー商事', 'LINE送信先: 古い画面からの上書きを拒否');

[$st] = http('POST', '/line/webhook', null, []);
ok($st === 403, 'LINE: 署名がない知らせは断る');
[$st] = http('GET', '/pub/order?id=1&exp=2000000000&sig=00000000000000000000000000000000');
ok($st === 403, 'LINE: 署名の違う発注書リンクは断る');
[$st] = http('POST', '/order/1/line', null, []);
ok($st === 400 || $st === 404, 'LINE: 送り先がなければ送らない', "status={$st}");
page_ok('/schedule/rules', 'ゴミ出し');
ok((int)db_val("SELECT COUNT(*) FROM schedule_rules") === 6, '予定: 最初の6件が入っている');
[$st, $oncePage] = http('GET', '/schedule/add?date=2031-03-05');
ok($st === 200 && str_contains($oncePage, 'value="2031-03-05"') && !str_contains($oncePage, 'name="kind"'), '単発予定: 日付を引き継ぎ繰り返し種別を聞かない');
preg_match('/name="form_key" value="([^"]+)"/', $oncePage, $onceKey);
$onceForm = ['form_key'=>$onceKey[1]??'', 'once_date'=>'2031-03-05','title'=>'単発だけのテスト','store'=>'イノ','kind'=>'weekly'];
[$st, $onceBody, $onceHeaders] = http('POST', '/schedule/add', null, $onceForm);
$onceId = (int)db_val("SELECT id FROM schedule_rules WHERE title='単発だけのテスト' LIMIT 1");
ok($st === 302 && db_val("SELECT kind FROM schedule_rules WHERE id={$onceId}") === 'once', '単発予定: 必ずこの日だけの予定として保存');
ok((int)db_val("SELECT COUNT(*) FROM staff_line_visibility WHERE kind='rule' AND entity_id={$onceId}") === 0, '単発予定: 共有を選ばなければLINEには含めない');
$onceForm['title']='単発LINE共有テスト';$onceForm['share_line']='on';
[$st] = http('POST', '/schedule/add', null, $onceForm);
$sharedId = (int)db_val("SELECT id FROM schedule_rules WHERE title='単発LINE共有テスト' LIMIT 1");
ok($st === 302 && (int)db_val("SELECT is_public FROM staff_line_visibility WHERE kind='rule' AND entity_id={$sharedId}") === 1, '単発予定: 明示的に選んだ予定だけLINE共有');
[$st] = http('GET', '/schedule/add?date=2031-02-31');ok($st === 400, '単発予定: 不正な日付を拒否');
$onceForm['form_key']='invalid';[$st] = http('POST', '/schedule/add', null, $onceForm);ok($st === 403, '単発予定: 不正なフォームからの保存を拒否');

[$st] = http('POST', '/schedule/rules/add', null, ['title' => 'テスト大掃除', 'store' => 'イノ', 'kind' => 'nth', 'weekday' => 3, 'nth' => 2]);
ok($st === 302 && (int)db_val("SELECT COUNT(*) FROM schedule_rules WHERE title='テスト大掃除'") === 1, '予定: 足せる（第2水曜）');
[$st] = http('POST', '/schedule/rules/add', null, ['title' => '', 'kind' => 'weekly', 'weekday' => 1]);
ok($st === 400, '予定: 名前なしは断る');
[$st] = http('POST', '/schedule/rules/add', null, ['title' => 'x', 'kind' => 'monthly', 'day_of_month' => 40]);
ok($st === 400, '予定: 変な日は断る');
$rid = (int)db_val("SELECT id FROM schedule_rules WHERE title='テスト大掃除'");
http('POST', "/schedule/rules/{$rid}/toggle", null, []);
ok((int)db_val("SELECT is_active FROM schedule_rules WHERE id={$rid}") === 0, '予定: 止められる');
http('POST', "/schedule/rules/{$rid}/delete", null, []);
ok((int)db_val("SELECT COUNT(*) FROM schedule_rules WHERE id={$rid}") === 0, '予定: 消せる');
page_ok('/shift');
page_ok('/settings/staff');
page_ok('/shift/edit');
page_ok('/shift/default');
[$st] = http('POST', '/settings/staff/add', null, ['name' => 'テスト太郎', 'home_store' => 'イノ']);
ok($st === 302 && (int)db_val("SELECT COUNT(*) FROM shift_staff WHERE name='テスト太郎'") === 1, 'シフト: スタッフを足せる');
http('POST', '/settings/staff/add', null, ['name' => 'テスト花子', 'home_store' => 'リッチ']);
[$st] = http('POST', '/settings/staff/add', null, ['name' => '曜日登録テスト', 'holiday_off' => '1', 'role' => 'stylist', 'home_store' => 'イノ', 'work_days_present' => '1', 'work' => ['2','3','4','5','6'], 'work_from' => '09:00', 'work_to' => '17:00']);
ok($st === 302 && db_val("SELECT off_days FROM shift_staff WHERE name='曜日登録テスト'") === '0,1', 'スタッフ新規登録で勤務曜日を保存できる');
ok(db_val("SELECT role FROM shift_staff WHERE name='曜日登録テスト'") === 'stylist', 'スタッフ新規登録で職種を保存できる');
ok((int)db_val("SELECT holiday_off FROM shift_staff WHERE name='曜日登録テスト'") === 1, 'スタッフ新規登録で祝日休みを保存できる');
[$st] = http('POST', '/settings/staff/add', null, ['name' => '曜日未選択テスト', 'work_days_present' => '1']);
ok($st === 302 && db_val("SELECT off_days FROM shift_staff WHERE name='曜日未選択テスト'") === '0,1,2,3,4,5,6', 'スタッフ新規登録で勤務曜日なしも保持できる');
foreach (['曜日登録テスト','曜日未選択テスト'] as $testStaffName) {
    $testStaffId = (int)db_val("SELECT id FROM shift_staff WHERE name='{$testStaffName}'");
    http('POST', "/settings/staff/{$testStaffId}/toggle", null, ['is_active' => '0']);
}
$snsForm = page_ok('/sns-memo', 'テスト太郎');
ok(str_contains($snsForm, 'テスト花子') && !str_contains($snsForm, '曜日未選択テスト'), 'SNS投稿者は両店舗の有効な勤務スタッフから選べる');
foreach (['https://ino-vifare.com/', 'https://rich-color.life/', 'https://www.instagram.com/ino_kusege_yao/', 'https://www.instagram.com/richyao1359/'] as $site) {
    ok(str_contains($snsForm, 'href="' . $site . '"'), 'SNSメモから店舗の公開先を開ける ' . $site);
}
page_ok('/sns-memo/history', '受付履歴');
page_ok('/settings/staff', 'テスト太郎');
$sid = (int)db_val("SELECT id FROM shift_staff WHERE name='テスト太郎'");
$m = date('Y-m');
page_ok('/shift/edit?month=' . $m, 'テスト花子');
page_ok('/shift?month=2026-05', 'こどもの日');
page_ok('/shift/customer-print?month=2026-11&store=' . rawurlencode('イノ'), 'PDF共有・印刷');
page_ok('/shift/customer-print?month=2027-03', 'March');
page_ok('/shift/customer-print?month=2026-11', 'share-pdf');
page_ok('/shift?month=2026-05', '振替休日');
page_ok('/shift?month=2026-09', '国民の休日');
page_ok('/shift?month=2027-03', '振替休日');
page_ok('/shift?month=2026-11', '勤労感謝の日');
[$st] = http('POST', "/settings/staff/{$sid}/off", null, ['work' => ['0', '1', '4', '5', '6'], 'role' => 'stylist', 'work_from' => '9:00', 'work_to' => '18:00']);
ok($st === 302 && db_val("SELECT off_days FROM shift_staff WHERE id={$sid}") === '2,3', 'シフト: 毎週の休みの曜日を保存できる');
page_ok('/settings/staff', 'checked');
pdf_ok('/shift/customer/pdf?month=2026-11', ['スタイリストのお休み', 'テスト太郎']);
[$st, $j] = api('/api/shift', ['staff_id'=>$sid, 'date'=>'2026-11-15', 'store'=>'休']);
ok($st === 200, 'お客様休み表: 日曜の個別休みを登録できる');
$sundayPrint = page_ok('/shift/customer-print?month=2026-11');
preg_match('~class="day-number sun">15</div><div class="names[^"]*">(.*?)</div></div>~s', $sundayPrint, $sundayCell);
ok(str_contains($sundayCell[1] ?? '', 'テスト太郎休み'), 'お客様休み表: 日曜の個別休みをその日の日付に掲載する');
api('/api/shift', ['staff_id'=>$sid, 'date'=>'2026-11-15', 'store'=>'']);

page_ok('/shift/edit?month=' . $m . '&staff=' . $sid, 'テスト太郎');
page_ok('/shift/edit?month=' . $m . '&staff=' . $sid, '定休');
page_ok('/shift/edit?month=' . $m . '&staff=' . $sid, 'day-editor');
page_ok('/shift?month=' . $m, '出勤・休みを登録／変更');
[$st] = http('GET', '/shift/edit?staff=999999');
ok($st === 404, 'シフト: いないスタッフの入力画面は 404');
page_ok('/shift/edit?month=' . $m, '定休');
[$st, $calendar] = http('GET', '/shift?month=' . $m . '&view=changes');
ok($st === 200 && !preg_match('/class="cal-bar (?:rest|work)/', $calendar), 'シフト: 通常の勤務日・定休はカレンダーに自動表示しない');
[$st, $fullCalendar] = http('GET', '/shift?month=' . $m . '&view=all');
ok($st === 200 && str_contains($fullCalendar, 'class="cal-bar work dflt') && !str_contains($fullCalendar, 'class="cal-bar rest'), 'シフト: 出勤表示は勤務だけを補完し休みを載せない');
ok(str_contains($fullCalendar, '&view=all'), 'シフト: 月移動でも表示モードを維持する');
[$st, $j] = api('/api/shift', ['staff_id' => $sid, 'date' => $m . '-10', 'store' => 'リッチ']);
ok($st === 200 && ($j['ok'] ?? false), 'シフト: 入れられる（イノの人がリッチへ）', json_encode($j, JSON_UNESCAPED_UNICODE));
page_ok('/shift?month=' . $m, 'イノから');
[$st] = api('/api/shift', ['staff_id' => $sid, 'date' => $m . '-10', 'store' => 'イノ']);
ok($st === 200 && db_val("SELECT prev_store FROM shift_entries WHERE staff_id={$sid}") === 'リッチ', 'シフト: 変えると、前の店が残る');
page_ok('/shift?month=' . $m, '変更');
[$st] = api('/api/shift', ['staff_id' => $sid, 'date' => $m . '-10', 'store' => '休', 'time_from' => '9:00', 'time_to' => '13:00']);
ok($st === 200 && db_val("SELECT time_from FROM shift_entries WHERE staff_id={$sid}") === '9:00' && db_val("SELECT time_to FROM shift_entries WHERE staff_id={$sid}") === '13:00', 'シフト: 休みの時間を入れられる');
page_ok('/shift?month=' . $m . '&view=changes', '9:00〜13:00だけ休み');
[$st] = api('/api/shift', ['staff_id' => $sid, 'date' => $m . '-10', 'store' => '休', 'time_from' => '25:99', 'time_to' => '']);
ok($st === 400, 'シフト: 変な時刻は断る');
$extraDate = $m . '-11';
[$st] = api('/api/shift', ['staff_id' => $sid, 'date' => $extraDate, 'store' => 'イノ', 'time_from' => '9:30', 'time_to' => '14:00']);
ok($st === 200 && db_val("SELECT time_from FROM shift_entries WHERE staff_id={$sid} AND work_date='{$extraDate}'") === '9:30', 'シフト: 個別出勤の時間を保存できる');
page_ok('/shift?month=' . $m, '9:30〜14:00');
[$st] = api('/api/shift', ['staff_id' => $sid, 'date' => $extraDate, 'store' => 'イノ', 'time_from' => '10:00', 'time_to' => '15:00']);
ok($st === 200 && db_val("SELECT time_to FROM shift_entries WHERE staff_id={$sid} AND work_date='{$extraDate}'") === '15:00', 'シフト: 店舗が同じでも個別時間を変更できる');
[$st] = api('/api/shift', ['staff_id' => $sid, 'date' => $extraDate, 'store' => 'イノ', 'time_from' => '18:00', 'time_to' => '9:00']);
ok($st === 400, 'シフト: 終了が開始より前なら断る');
api('/api/shift', ['staff_id' => $sid, 'date' => $extraDate, 'store' => '']);
page_ok('/shift/log', 'テスト太郎');
page_ok('/shift?month=' . $m, '最終入力');
[$st, $j] = api('/api/shift/note', ['date' => $m . '-12', 'author' => 'テスト太郎', 'body' => '12時半から']);
ok($st === 200 && !empty($j['ok']), 'シフト: 日ごとのメモを書ける');
page_ok('/shift?month=' . $m, '12時半から');
[$st] = api('/api/shift/note', ['date' => '2025-13-40', 'body' => 'x']);
ok($st === 400, 'シフト: メモの日付が変だと 400');
[$st] = api('/api/shift/note', ['date' => $m . '-12', 'body' => '  ']);
ok($st === 400, 'シフト: 空のメモは 400');
$nid = (int)db_val("SELECT id FROM shift_notes WHERE body='12時半から' LIMIT 1");
[$st] = api('/api/shift/note/delete', ['id' => $nid]);
ok($st === 200 && (int)db_val("SELECT COUNT(*) FROM shift_notes WHERE id={$nid}") === 0, 'シフト: メモを消せる');
page_ok('/shift/edit?month=' . $m . '&staff=' . $sid, '複数日をまとめて登録');
ok((int)db_val("SELECT COUNT(*) FROM shift_log WHERE staff_id={$sid}") >= 3, 'シフト: 記入履歴が残る');
[$st] = api('/api/shift', ['staff_id' => $sid, 'date' => $m . '-10', 'store' => '']);
ok($st === 200 && (int)db_val("SELECT COUNT(*) FROM shift_entries WHERE staff_id={$sid}") === 0, 'シフト: 消せる');
[$st] = api('/api/shift', ['staff_id' => $sid, 'date' => '2025-13-40', 'store' => 'イノ']);
ok($st === 400, 'シフト: 変な日付は断る');
[$st] = api('/api/shift', ['staff_id' => $sid, 'date' => $m . '-10', 'store' => 'ほか']);
ok($st === 400, 'シフト: 変な店名は断る');
[$st] = api('/api/shift', ['staff_id' => 999999, 'date' => $m . '-10', 'store' => 'イノ']);
ok($st === 404, 'シフト: いないスタッフは断る');
http('POST', "/settings/staff/{$sid}/toggle", null, []);
ok((int)db_val("SELECT is_active FROM shift_staff WHERE id={$sid}") === 0, 'シフト: スタッフを外せる');

// 暗証番号を、3回まちがえると、鍵が開く（オーナーの指定）。1回目「残念！」、2回目「もう少し！」、3回目「正解！」
$NO_ADMIN = true;
[$st1, $b1] = http('POST', '/admin/unlock', null, ['pass' => 'x1', 'next' => '/settings']);
[$st2, $b2] = http('POST', '/admin/unlock', null, ['pass' => 'x2', 'next' => '/settings']);
ok($st1 === 401 && str_contains($b1, '残念！'), '暗証番号: 1回目は「残念！」で開かない', "{$st1}");
ok($st2 === 401 && str_contains($b2, 'もう少し！'), '暗証番号: 2回目は「もう少し！」で開かない', "{$st2}");
[$st3, $b3, $h3] = http('POST', '/admin/unlock', null, ['pass' => 'x3', 'next' => '/settings']);
$opened = false;
foreach ($h3 as $h) {
    if (preg_match('/^Set-Cookie:\s*zadmin=/i', $h)) {
        $opened = true;
    }
}
ok($st3 === 200 && $opened && str_contains($b3, '正解！'), '暗証番号: 3回目は「正解！」で開く', "status={$st3}");
$NO_ADMIN = false;

// 店舗予定と出勤の共有画面と、外部からの入口。
page_ok('/settings/staff-line?stream=store', '店舗スケジュールのLINE共有');
[$st] = http('GET', '/settings/staff-line?stream=shift');
ok($st === 400, '出勤のLINE共有画面は提供しない');
[$st] = http('GET', '/settings/staff-line?stream=unknown');
ok($st === 400, 'スタッフLINE: 不正な種類を拒否');
[$st, $body] = http('POST', '/settings/staff-line/save', null, ['stream' => 'store', 'staff_password' => 'wrong']);
ok($st === 403 && str_contains($body, 'もう一度確認'), 'スタッフLINE: 専用パスワードなしの操作を拒否して案内');
[$st] = http('POST', '/staff-line/webhook', ['events' => []]);
ok($st === 403, 'スタッフLINE: 署名のないWebhookを拒否');

// 新しい共有処理は、CI専用DBでLINE通信を完全に模擬して確認する。
if (getenv('CI') === 'true') {
    putenv('STAFF_LINE_TEST_MYSQL=1');
    $staffLineStatus = 0;
    passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/staff_line.php'), $staffLineStatus);
    ok($staffLineStatus === 0, '店舗予定・出勤のLINE共有テスト');
}
audit_rendered_pages();
echo "\n{$count} 件を確認、失敗 {$fail} 件\n";
if ($failures) {
    echo "=== 失敗の一覧 ===\n";
    $seen = [];
    foreach ($failures as $f) {
        $b = brief($f['detail']);
        $key = md5($f['label'] . $b);
        if (isset($seen[$key])) {
            continue;
        }
        $seen[$key] = true;
        echo "NG {$f['label']} :: " . substr($b, 0, 600) . "\n";
    }
}

exit($fail ? 1 : 0);

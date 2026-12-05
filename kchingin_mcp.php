<?php
/**
 * Kurage 最低賃金・賃上げ助成金チェック（kchingin）— MCP サーバー（stdio・1ファイル・依存なし・2026-12-05）。
 *
 * Claude Code / Claude Desktop / Codex などの AI から、画面と同じ数字と計算を呼ぶ。
 *   - chingin_minimum_wage … 都道府県の最低賃金（改定後・改定前・引上げ額・発効日）と、業務改善助成金の申請締切・申請できるか・残り日数
 *   - chingin_calc         … 時給の一覧から、新しい最低賃金を下回る人・月と年の人件費の増加・業務改善助成金の50/70/90円コースごとの目安（画面の「計算する」と同じ）
 * 数字と式は同じフォルダの php/kchingin.php の MW・JOSEI_*・pref()・chingin_calc() をそのまま読む（2か所に書かない）。
 * ネットワークにもサーバーにも出ない。入力（時給・名前）はどこにも保存しない。計算は目安で、要件と金額は労働局の審査で決まる。
 *
 * 登録（Claude Code）:
 *   claude mcp add kchingin -- php /path/to/kchingin/kchingin_mcp.php
 * プロトコル: MCP stdio transport（JSON-RPC 2.0・1行1メッセージ）。
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('KCHINGIN_AS_LIBRARY', true);
$_SERVER['PATH_INFO'] = '';
require __DIR__ . '/php/kchingin.php';

function kc_pref_code($v): string
{
    $v = trim((string)$v);
    if (preg_match('/^\d{1,2}$/', $v) && isset(MW[sprintf('%02d', (int)$v)])) { return sprintf('%02d', (int)$v); }
    foreach (PREFS as $c => $n) { if ($v !== '' && ($n === $v || pref_short($n) === $v)) { return sprintf('%02d', (int)$c); } }
    throw new InvalidArgumentException('pref は都道府県の名前（愛知県・愛知）か2桁のコード（23）で入れてください');
}
function kc_minimum_wage(array $a): array
{
    $codes = isset($a['pref']) && $a['pref'] !== '' ? [kc_pref_code($a['pref'])] : array_map(fn($c) => sprintf('%02d', (int)$c), array_keys(MW));
    $rows = array_map(function ($c) { $p = pref($c);
        return ['pref' => $p['name'], 'code' => $p['code'], 'minimum_wage' => $p['new'], 'previous' => $p['old'], 'raise' => $p['up'], 'effective' => $p['eff'], 'in_effect' => $p['in_effect'],
            'josei_deadline' => $p['deadline'], 'josei_open' => $p['open'], 'josei_days_left' => $p['open'] ? $p['left'] : null]; }, $codes);
    return ['fiscal_year' => FY, 'today' => today(), 'prefectures' => $rows,
        'note' => '業務改善助成金の申請期間は ' . JOSEI_OPEN . ' から「発効日の前日」と「' . JOSEI_LAST . '」の早い方まで。出典: ' . SRC_MW . ' ・ ' . SRC_JOSEI . '（' . CHECKED . ' 確認）'];
}
function kc_calc(array $a): array
{
    $c = kc_pref_code($a['pref'] ?? '');
    $ws = [];
    foreach ((array)($a['wages'] ?? []) as $i => $x) {
        if (is_array($x)) { $w = $x['wage'] ?? null; $label = (string)($x['label'] ?? ''); } else { $w = $x; $label = ''; }
        $w = is_string($w) ? str_replace([',', '，', '円'], '', mb_convert_kana($w, 'n')) : $w;
        if (is_numeric($w)) { $ws[] = ['label' => mb_substr($label, 0, 40) ?: '#' . ($i + 1), 'w' => (float)$w]; }
    }
    if (count($ws) > 1000) { throw new InvalidArgumentException('一度に入れられるのは1000人までです'); }
    $hours = (float)($a['hours_per_month'] ?? 120);
    if ($hours <= 0 || $hours > 300) { throw new InvalidArgumentException('hours_per_month は1〜300の時間で入れてください'); }
    return chingin_calc($c, $ws, $hours, (bool)($a['under_30_employees'] ?? true), max(0, (float)($a['invest_yen'] ?? 1000000)), (bool)($a['special_case'] ?? false));
}

$N = fn($d) => ['type' => 'number', 'description' => $d];
$B = fn($d) => ['type' => 'boolean', 'description' => $d];
$PREF = ['type' => 'string', 'description' => '都道府県（愛知県・愛知・23 のどれでも）'];
$TOOLS = [
    ['name' => 'chingin_minimum_wage', 'description' => '都道府県の地域別最低賃金（' . FY . '・改定後・改定前・引上げ額・発効日・もう適用中か）と、業務改善助成金の申請締切・いま申請できるか・残り日数。pref を省くと47都道府県すべて。',
        'inputSchema' => ['type' => 'object', 'properties' => ['pref' => $PREF]]],
    ['name' => 'chingin_calc', 'description' => '時給の一覧から、新しい最低賃金を下回る人と不足額、最低賃金まで上げたときの月・年の人件費の増加、業務改善助成金を申請できるかと 50/70/90円コースごとの引上げ後の最低時給・人数・助成上限・助成額の目安・自己負担。月給の人は月給÷1か月平均の所定労働時間で時給にしてから入れる。',
        'inputSchema' => ['type' => 'object', 'properties' => ['pref' => $PREF,
            'wages' => ['type' => 'array', 'description' => '時給の一覧。数字だけ（[1100,1150]）か、[{"label":"山田","wage":1100}] の形', 'items' => ['anyOf' => [['type' => 'number'], ['type' => 'object', 'properties' => ['label' => ['type' => 'string'], 'wage' => ['type' => 'number']]]]]],
            'hours_per_month' => $N('1人あたり月の労働時間（既定120）'), 'under_30_employees' => $B('事業場の規模が30人未満か（既定 true）'),
            'invest_yen' => $N('導入を考えている設備・システムの費用・税抜（既定1,000,000）'), 'special_case' => $B('特例事業者（物価高騰等で利益率が3ポイント以上低下・既定 false）')],
            'required' => ['pref', 'wages']]],
];
$FN = ['chingin_minimum_wage' => 'kc_minimum_wage', 'chingin_calc' => 'kc_calc'];

function kc_send(array $o): void { fwrite(STDOUT, json_encode($o, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n"); fflush(STDOUT); }

while (($line = fgets(STDIN)) !== false) {
    $line = trim($line);
    if ($line === '') { continue; }
    $m = json_decode($line, true);
    if (!is_array($m)) { kc_send(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32700, 'message' => 'Parse error']]); continue; }
    $id = $m['id'] ?? null; $method = (string)($m['method'] ?? '');
    if ($id === null) { continue; }
    if ($method === 'initialize') {
        kc_send(['jsonrpc' => '2.0', 'id' => $id, 'result' => ['protocolVersion' => (string)($m['params']['protocolVersion'] ?? '2025-06-18'), 'capabilities' => ['tools' => new stdClass()],
            'serverInfo' => ['name' => 'kchingin', 'version' => '1.0.0'],
            'instructions' => 'Kurage 最低賃金・賃上げ助成金チェック（地域別最低賃金と、時給の一覧から人件費の増加と業務改善助成金の目安を計算する）の数字と計算を使う窓口です。給与台帳の時給を渡して、最低賃金を下回る人と人件費の増加を確かめる、賃上げと設備投資の計画を考える、社内への説明の下書きを作る、といった使い方をします。計算は目安で、要件と金額は労働局の審査で決まることを添えてください。何も書き換えず、入力も保存しません。']]);
    } elseif ($method === 'ping') {
        kc_send(['jsonrpc' => '2.0', 'id' => $id, 'result' => new stdClass()]);
    } elseif ($method === 'tools/list') {
        kc_send(['jsonrpc' => '2.0', 'id' => $id, 'result' => ['tools' => $TOOLS]]);
    } elseif ($method === 'tools/call') {
        $name = (string)($m['params']['name'] ?? ''); $args = (array)($m['params']['arguments'] ?? []);
        if (!isset($FN[$name])) { kc_send(['jsonrpc' => '2.0', 'id' => $id, 'result' => ['content' => [['type' => 'text', 'text' => 'この道具は使えません: ' . $name]], 'isError' => true]]); continue; }
        try { $text = json_encode(($FN[$name])($args), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT); $err = false; }
        catch (InvalidArgumentException | TypeError $e) { $text = $e->getMessage(); $err = true; }
        kc_send(['jsonrpc' => '2.0', 'id' => $id, 'result' => ['content' => [['type' => 'text', 'text' => $text]], 'isError' => $err]]);
    } else {
        kc_send(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32601, 'message' => 'Method not found: ' . $method]]);
    }
}

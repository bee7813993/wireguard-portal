<?php
// =========================================================
//  admin.php  – 管理画面: 内部パラメーター設定
// =========================================================
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/wg_manager.php';
session_start();

$error   = '';
$success = '';

// ---- ログアウト -----------------------------------------
if (isset($_GET['logout'])) {
    $_SESSION = [];
    session_destroy();
    header('Location: admin.php');
    exit;
}

// ---- ログイン認証必須 ----------------------------------------
if (!isset($_SESSION[ADMIN_SESSION_KEY])) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['password'])) {
        $stored = get_setting('admin_pass');
        if (password_verify($_POST['password'], $stored)) {
            $_SESSION[ADMIN_SESSION_KEY] = true;
            header('Location: admin.php');
            exit;
        }
        $error = 'パスワードが正しくありません。';
    }
    ?>
<!DOCTYPE html>
<html lang="ja">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>管理画面ログイン – WireGuard Portal</title>
<link href="https://fonts.googleapis.com/css2?family=IBM+Plex+Mono:wght@400;500&family=IBM+Plex+Sans+JP:wght@300;400;500&display=swap" rel="stylesheet">
<style>
:root{--bg:#f0f4f8;--surface:#fff;--border:#dde5ef;--border2:#c9d5e4;--accent:#059669;--text:#1e293b;--muted:#6b7f96;--mono:'IBM Plex Mono',monospace;--sans:'IBM Plex Sans JP',sans-serif;}
*{box-sizing:border-box;margin:0;padding:0}
body{font-family:var(--sans);background:var(--bg);color:var(--text);min-height:100vh;display:grid;place-items:center}
.card{background:var(--surface);border:1px solid var(--border);border-radius:14px;padding:2.5rem 2rem;width:100%;max-width:360px;box-shadow:0 4px 20px rgba(30,50,80,.1)}
h1{font-family:var(--mono);font-size:18px;font-weight:500;margin-bottom:1.75rem;color:var(--text)}
h1 span{color:var(--accent)}
label{display:block;font-size:11px;font-family:var(--mono);color:var(--muted);letter-spacing:.06em;text-transform:uppercase;margin-bottom:8px}
input[type=password]{width:100%;background:var(--bg);border:1.5px solid var(--border2);border-radius:9px;padding:11px 14px;font-family:var(--mono);font-size:15px;color:var(--text);outline:none;transition:border-color .15s,box-shadow .15s;margin-bottom:1rem}
input:focus{border-color:var(--accent);box-shadow:0 0 0 3px rgba(5,150,105,.1)}
button{width:100%;padding:12px;background:var(--accent);color:#fff;font-family:var(--mono);font-size:14px;font-weight:500;border:none;border-radius:9px;cursor:pointer;transition:opacity .15s;box-shadow:0 2px 8px rgba(5,150,105,.3)}
button:hover{opacity:.9}
.err{font-size:13px;color:#dc2626;font-family:var(--mono);margin-bottom:1rem;background:#fef2f2;border:1px solid #fca5a5;padding:8px 12px;border-radius:7px}
.back{display:block;text-align:center;margin-top:1.25rem;font-size:12px;font-family:var(--mono);color:var(--muted);text-decoration:none}
.back:hover{color:var(--accent)}
</style>
</head>
<body>
<div class="card">
  <h1>Admin <span>Login</span></h1>
  <?php if ($error): ?><p class="err"><?= htmlspecialchars($error) ?></p><?php endif; ?>
  <form method="post">
    <label>パスワード</label>
    <input type="password" name="password" autofocus autocomplete="current-password">
    <button type="submit">ログイン</button>
  </form>
  <a href="index.php" class="back">← トップへ戻る</a>
</div>
</body>
</html>
    <?php exit; }

// ---- 期限切れのお試し用ポートを削除 ----------------------
$purged_ports = WgManager::purge_expired();

// ---- クライアント設定を JSON で返す (Ajax) ---------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'get_client_conf') {
    header('Content-Type: application/json; charset=utf-8');
    $port = (int)($_POST['port'] ?? 0);
    if ($port < 1024 || $port > 65535) {
        echo json_encode(['error' => '不正なポート番号です。']);
        exit;
    }
    $result = WgManager::rebuild_client_conf($port);
    if ($result === null) {
        echo json_encode(['error' => "ポート {$port} は登録されていません。"]);
        exit;
    }
    echo json_encode(['ok' => true, 'data' => $result]);
    exit;
}

// ---- WireGuard 設定を IPv6 対応で再適用 ------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'apply_ipv6') {
    // 全部を作り直す (wg syncconf ではなく wg-quick down → up)
    $res = WgManager::apply_all(true, true, true);
    if ($res['success']) {
        $success = '全ポートを再適用しました (WireGuard / iptables / nginx)。';
    } else {
        $error = 'サーバー設定の適用に失敗しました: ' . $res['output'];
    }
    write_log('INFO', '管理者が IPv6 対応で設定を再適用しました');
}

// ---- WireGuard停止 & iptablesクリア ---------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'teardown') {
    $res = WgManager::teardown();
    if ($res['success']) {
        $success = 'WireGuardを停止し、iptablesルールをクリアしました。';
    } else {
        $error = 'WireGuard停止に失敗しました: ' . $res['output'];
    }
    write_log('INFO', '管理者がWireGuardを停止しiptablesをクリアしました');
}

// ---- ポート削除 ------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_port') {
    $del_port = (int)($_POST['del_port'] ?? 0);
    if ($del_port >= 1024 && $del_port <= 65535) {
        $res = WgManager::remove($del_port);
        write_log('INFO', "管理者がポート {$del_port} を削除しました");
        if ($res === null) {
            $error = "ポート {$del_port} は登録されていません。";
        } elseif ($res['applied'] !== null) {
            $res = $res['applied'];
            if ($res['success']) {
                $success = "ポート {$del_port} を削除し、サーバーへ反映しました。";
            } else {
                $error = "ポート {$del_port} を削除しましたが、サーバーへの適用に失敗しました: " . $res['output'];
            }
        } else {
            $success = "ポート {$del_port} を削除しました。";
        }
    }
}

// ---- 公開方式の切り替え (鍵は変えない) --------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'set_mode') {
    $mode_port = (int)($_POST['mode_port'] ?? 0);
    try {
        $info = WgManager::port_info($mode_port);
        if ($info === null) throw new InvalidArgumentException("ポート {$mode_port} は登録されていません。");
        $res   = WgManager::update_port($mode_port, (string)($_POST['proxy_mode'] ?? ''), $info['dest_port']);
        $label = PROXY_MODES[$res['info']['proxy_mode']];
        write_log('INFO', "管理者がポート {$mode_port} の公開方式を変更しました");
        if ($res['applied'] === null) {
            $success = "ポート {$mode_port} を {$label} に変更しました" . ($res['changed'] ? ' (自動適用が無効のため未反映です)。' : '。');
        } elseif ($res['applied']['success']) {
            $success = "ポート {$mode_port} を {$label} に変更し、サーバーへ反映しました。";
        } else {
            $error = "ポート {$mode_port} の変更をサーバーへ反映できなかったため、元に戻しました: " . $res['applied']['output'];
        }
    } catch (InvalidArgumentException $e) {
        $error = $e->getMessage();
    }
}

// ---- 追加ポートの追加・削除 (管理者は数の上限を見ない) ----
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? '', ['add_extra', 'remove_extra'], true)) {
    $extra_owner = (int)($_POST['extra_owner'] ?? 0);
    try {
        $extra_port = validate_port($_POST['extra_port'] ?? null);
        if ($_POST['action'] === 'add_extra') {
            $res  = WgManager::add_extra_port(
                $extra_owner, $extra_port,
                validate_dest_port($_POST['extra_dest'] ?? null),
                (string)($_POST['extra_mode'] ?? 'dnat'),
                true
            );
            $done = "ポート {$extra_owner} に追加ポート {$extra_port} を追加しました";
            $undo = "追加ポート {$extra_port} をサーバーへ反映できなかったため、取り消しました: ";
        } else {
            $res  = WgManager::remove_extra_port($extra_owner, $extra_port, true);
            $done = "ポート {$extra_owner} の追加ポート {$extra_port} を削除しました";
            $undo = "追加ポート {$extra_port} の削除をサーバーへ反映できなかったため、元に戻しました: ";
        }
        if ($res['applied'] === null) {
            $success = "{$done} (自動適用が無効のため未反映です)。";
        } elseif ($res['applied']['success']) {
            $success = "{$done}。サーバーへ反映しました。";
        } else {
            $error = $undo . $res['applied']['output'];
        }
    } catch (InvalidArgumentException $e) {
        $error = $e->getMessage();
    }
}

// ---- 登録者の名前の変更 ----------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'set_owner') {
    $owner_port = (int)($_POST['owner_port'] ?? 0);
    try {
        $name = validate_owner_name($_POST['owner_name'] ?? '', false);
        WgManager::set_owner_name($owner_port, $name);
        $success = "ポート {$owner_port} の名前を保存しました。";
    } catch (InvalidArgumentException $e) {
        $error = $e->getMessage();
    }
}

// ---- 管理トークンの発行 ----------------------------------
$issued_token = null;  // [port, token] 一度だけ表示する
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'reset_token') {
    $tok_port = (int)($_POST['tok_port'] ?? 0);
    $tok = WgManager::reset_token($tok_port);
    if ($tok === null) {
        $error = "ポート {$tok_port} は登録されていません。";
    } else {
        $issued_token = [$tok_port, $tok];
    }
}

// ---- 設定保存 --------------------------------------------
// action=save_settings のマーカーを持つ設定フォームのみ処理する
// (マーカーのない POST — 認証済みセッションでのログインフォーム再送信等 —
//  が設定を書き換えてしまうのを防ぐ)
$invalid_specs = [];  // 書式不正で保存されなかった入力の再表示用
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_settings') {
    $save_errors = [];
    $fields = ['vps_ip','wg_port','nic','subnet','subnet_ipv6','wg_interface'];
    foreach ($fields as $f) {
        if (isset($_POST[$f])) set_setting($f, trim($_POST[$f]));
    }
    set_setting('auto_apply',   isset($_POST['auto_apply'])   ? '1' : '0');
    set_setting('check_listen', isset($_POST['check_listen']) ? '1' : '0');
    // 転送先ポートの既定値: 範囲を検証してから保存
    if (isset($_POST['default_dest_port'])) {
        try {
            set_setting('default_dest_port', (string)validate_dest_port(trim($_POST['default_dest_port'])));
        } catch (InvalidArgumentException $e) {
            $save_errors[]                    = $e->getMessage();
            $invalid_specs['default_dest_port'] = trim($_POST['default_dest_port']);
        }
    }
    // 発行する .conf の MTU: 範囲を検証してから保存 (空欄は MTU 行なし)
    if (isset($_POST['client_mtu'])) {
        try {
            set_setting('client_mtu', validate_client_mtu($_POST['client_mtu']));
        } catch (InvalidArgumentException $e) {
            $save_errors[]               = $e->getMessage();
            $invalid_specs['client_mtu'] = trim($_POST['client_mtu']);
        }
    }
    // 追加ポートの上限 (1 トンネルあたり)
    if (isset($_POST['extra_ports_max'])) {
        try {
            set_setting('extra_ports_max', validate_extra_ports_max($_POST['extra_ports_max']));
        } catch (InvalidArgumentException $e) {
            $save_errors[]                    = $e->getMessage();
            $invalid_specs['extra_ports_max'] = trim($_POST['extra_ports_max']);
        }
    }
    // ポート制限リスト: 書式を検証してから保存
    foreach (['blocked_ports' => '禁止ポート', 'allowed_ports' => '許可ポート', 'trial_ports' => 'お試し用ポート'] as $f => $label) {
        if (!isset($_POST[$f])) continue;
        $spec   = trim($_POST[$f]);
        $ranges = parse_port_ranges($spec);
        if ($ranges === null) {
            $save_errors[]     = "{$label}の書式が不正です (例: 2222, 8000-8100)。";
            $invalid_specs[$f] = $spec;
            continue;
        }
        // 許可ポートは基本範囲 (1024〜65535) と組み合わされるため、
        // 全範囲が 1024 未満だと全ポートが生成不能になる
        if ($f === 'allowed_ports' && $ranges !== []) {
            $usable = false;
            foreach ($ranges as [, $hi]) {
                if ($hi >= 1024) { $usable = true; break; }
            }
            if (!$usable) {
                $save_errors[]     = '許可ポートには 1024 以上のポートを含めてください (1024 未満は範囲チェックで常に拒否されます)。';
                $invalid_specs[$f] = $spec;
                continue;
            }
        }
        set_setting($f, $spec);
    }
    // お試し用ポートの期限 (時間)
    if (isset($_POST['trial_hours'])) {
        $h = trim($_POST['trial_hours']);
        if (preg_match('/^\d+$/', $h) && (int)$h >= 1 && (int)$h <= TRIAL_HOURS_MAX) {
            set_setting('trial_hours', (string)(int)$h);
        } else {
            $save_errors[]              = 'お試し用ポートの期限は 1〜' . TRIAL_HOURS_MAX . ' 時間で指定してください。';
            $invalid_specs['trial_hours'] = $h;
        }
    }
    // HTTPS 公開: nginx 設定に埋め込む値は書式を検証してから保存
    $https_fields = [
        'https_host'     => fn($v) => validate_hostname($v),
        'https_cert'     => fn($v) => validate_abs_path($v, '証明書のパス'),
        'https_cert_key' => fn($v) => validate_abs_path($v, '秘密鍵のパス'),
        'nginx_conf_dir' => fn($v) => validate_abs_path($v, 'nginx 設定の置き場所'),
    ];
    foreach ($https_fields as $f => $check) {
        if (!isset($_POST[$f])) continue;
        $v = trim($_POST[$f]);
        try {
            set_setting($f, $check($v));
        } catch (InvalidArgumentException $e) {
            $save_errors[]     = $e->getMessage();
            $invalid_specs[$f] = $v;
        }
    }
    foreach (['https_note', 'notice'] as $f) {
        if (isset($_POST[$f])) set_setting($f, normalize_message($_POST[$f]));
    }
    $new_default_mode = $_POST['default_proxy_mode'] ?? 'dnat';
    set_setting('default_proxy_mode', array_key_exists($new_default_mode, PROXY_MODES) ? $new_default_mode : 'dnat');

    $allowed_modes = ['none', 'token', 'admin'];
    $new_mode = $_POST['delete_mode'] ?? 'none';
    set_setting('delete_mode', in_array($new_mode, $allowed_modes, true) ? $new_mode : 'none');
    if (!empty($_POST['new_pass'])) {
        if ($_POST['new_pass'] === ($_POST['new_pass_confirm'] ?? '')) {
            set_setting('admin_pass', password_hash($_POST['new_pass'], PASSWORD_DEFAULT));
            $success = 'パスワードを変更しました。';
        } else {
            $save_errors[] = '新しいパスワードが一致しません。';
        }
    }
    if ($save_errors) {
        $error = implode(' ', $save_errors) . ' エラーになった項目以外の設定は保存されています。';
    } else {
        $success = $success ?: '設定を保存しました。';
    }
    write_log('INFO', '管理者が設定を変更しました');
}

// ---- 現在値 -----------------------------------------------
$cfg = [
    'vps_ip'       => get_setting('vps_ip'),
    'wg_port'      => get_setting('wg_port'),
    'nic'          => get_setting('nic'),
    'subnet'       => get_setting('subnet'),
    'subnet_ipv6'  => get_setting('subnet_ipv6'),
    'wg_interface' => get_setting('wg_interface') ?: 'wg0',
    'auto_apply'   => get_setting('auto_apply'),
    'delete_mode'  => get_setting('delete_mode') ?: 'none',
    'check_listen'  => get_setting('check_listen') !== '0' ? '1' : '0',
    'blocked_ports' => $invalid_specs['blocked_ports'] ?? get_setting('blocked_ports'),
    'allowed_ports' => $invalid_specs['allowed_ports'] ?? get_setting('allowed_ports'),
    'trial_ports'   => $invalid_specs['trial_ports'] ?? get_setting('trial_ports'),
    'trial_hours'   => $invalid_specs['trial_hours'] ?? (get_setting('trial_hours') ?: '24'),
    'default_dest_port' => $invalid_specs['default_dest_port'] ?? (get_setting('default_dest_port') ?: '80'),
    'client_mtu'        => $invalid_specs['client_mtu'] ?? get_setting('client_mtu'),
    'extra_ports_max'   => $invalid_specs['extra_ports_max'] ?? (string)extra_ports_max(),
    'default_proxy_mode' => get_setting('default_proxy_mode') ?: 'dnat',
    'https_host'     => $invalid_specs['https_host']     ?? get_setting('https_host'),
    'https_cert'     => $invalid_specs['https_cert']     ?? get_setting('https_cert'),
    'https_cert_key' => $invalid_specs['https_cert_key'] ?? get_setting('https_cert_key'),
    'nginx_conf_dir' => $invalid_specs['nginx_conf_dir'] ?? (get_setting('nginx_conf_dir') ?: '/etc/nginx/wgportal.d'),
    'https_note'     => get_setting('https_note'),
    'notice'         => get_setting('notice'),
];

// ---- 現在 LISTEN 中の TCP ポート (参考表示用) --------------
$listening_ports = get_listening_tcp_ports();
if ($listening_ports !== null) sort($listening_ports);

// ---- 発行済みポート一覧 -----------------------------------
// 並べ替えは画面側で行う (初期表示は最終更新の新しい順)
$rows = get_db()->query("SELECT id, port, dest_port, proxy_mode, owner_name, client_pub, delete_token, expires_at, last_handshake, created_at, updated_at FROM wg_configs ORDER BY updated_at DESC")->fetchAll();
$https_ready = WgManager::https_ready();

// ---- 最終接続 (WireGuard の最終ハンドシェイク) -------------
$handshakes = WgManager::latest_handshakes();


// ---- ログ読み込み ----------------------------------------
$log_path  = dirname(DB_PATH) . '/portal.log';
$log_lines = [];
if (file_exists($log_path)) {
    $all       = file($log_path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    $log_lines = array_reverse(array_slice($all, -200));
}
?>
<html lang="ja">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>管理画面 – WireGuard Portal</title>
<link href="https://fonts.googleapis.com/css2?family=IBM+Plex+Mono:wght@400;500&family=IBM+Plex+Sans+JP:wght@300;400;500&display=swap" rel="stylesheet">
<style>
:root{
  --bg:#f0f4f8;--surface:#fff;--border:#dde5ef;--border2:#c9d5e4;
  --accent:#059669;--accent2:#0284c7;--text:#1e293b;--muted:#6b7f96;
  --err:#dc2626;--mono:'IBM Plex Mono',monospace;--sans:'IBM Plex Sans JP',sans-serif;
  --shadow:0 2px 12px rgba(30,50,80,.08);--shadow2:0 1px 4px rgba(30,50,80,.06);
}
*{box-sizing:border-box;margin:0;padding:0}
body{font-family:var(--sans);background:var(--bg);color:var(--text);min-height:100vh}
header{background:var(--surface);border-bottom:1px solid var(--border);padding:1rem 2rem;display:flex;align-items:center;justify-content:space-between;box-shadow:var(--shadow2)}
.logo{font-family:var(--mono);font-size:14px;letter-spacing:.06em;color:var(--text)}
.logo span{color:var(--accent)}
.header-links{display:flex;align-items:center;gap:.75rem}
.top-link{font-family:var(--mono);font-size:12px;color:var(--accent2);text-decoration:none;padding:4px 12px;border:1px solid #bae6fd;border-radius:6px;background:#f0f9ff;transition:background .12s,border-color .12s}
.top-link:hover{background:#e0f2fe;border-color:var(--accent2)}
.logout{font-family:var(--mono);font-size:12px;color:var(--muted);text-decoration:none;padding:4px 12px;border:1px solid var(--border2);border-radius:6px;background:var(--surface);transition:background .12s,color .12s}
.logout:hover{color:var(--text);background:#f3f7fa}
main{max-width:960px;margin:0 auto;padding:2.5rem 1.5rem;display:flex;flex-direction:column;gap:2rem}
.section-title{font-family:var(--mono);font-size:11px;font-weight:500;color:var(--muted);letter-spacing:.1em;text-transform:uppercase;margin-bottom:1rem}
.card{background:var(--surface);border:1px solid var(--border);border-radius:14px;padding:1.75rem;box-shadow:var(--shadow)}
.field{margin-bottom:1rem}
.field:last-of-type{margin-bottom:0}
label{display:block;font-size:11px;font-family:var(--mono);color:var(--muted);letter-spacing:.06em;text-transform:uppercase;margin-bottom:7px}
.desc{font-size:12px;color:var(--muted);margin-bottom:7px}
textarea{resize:vertical;min-height:4.5em;line-height:1.6;font-family:var(--sans) !important}
input[type=text],input[type=number],input[type=password],select,textarea{width:100%;background:var(--bg);border:1.5px solid var(--border2);border-radius:9px;padding:9px 13px;font-family:var(--mono);font-size:14px;color:var(--text);outline:none;transition:border-color .15s,box-shadow .15s;appearance:none}
input:focus,select:focus,textarea:focus{border-color:var(--accent);box-shadow:0 0 0 3px rgba(5,150,105,.1)}
.divider{border:none;border-top:1px solid var(--border);margin:1.5rem 0}
.save-btn{padding:10px 28px;background:var(--accent);color:#fff;font-family:var(--mono);font-size:13px;font-weight:500;border:none;border-radius:9px;cursor:pointer;transition:opacity .15s;box-shadow:0 2px 8px rgba(5,150,105,.25)}
.save-btn:hover{opacity:.9}
.msg-ok{font-size:13px;color:#166534;font-family:var(--mono);margin-bottom:1rem;background:#f0fdf4;border:1px solid #86efac;padding:10px 14px;border-radius:8px}
.msg-err{font-size:13px;color:var(--err);font-family:var(--mono);margin-bottom:1rem;background:#fef2f2;border:1px solid #fca5a5;padding:10px 14px;border-radius:8px}
table{width:100%;border-collapse:collapse;font-family:var(--mono);font-size:12px}
th{text-align:left;padding:10px 14px;color:var(--muted);font-weight:500;background:#f8fafc;border-bottom:1px solid var(--border);letter-spacing:.04em;font-size:11px}
td{padding:10px 14px;border-bottom:1px solid var(--border);color:var(--text);word-break:break-all;vertical-align:middle}
tr:last-child td{border-bottom:none}
tr:hover td{background:#fafbfc}
.ports-wrap{overflow-x:auto}
.ports th,.ports td{white-space:nowrap;word-break:normal;padding:10px 8px}
.ports .dt{display:flex;flex-direction:column;line-height:1.35}
.ports .dt .time{font-size:11px;color:#94a3b8}
.cell-stack{display:flex;flex-direction:column;align-items:flex-start;gap:5px}
.cell-row{display:flex;gap:6px;align-items:center}
.name-edit{display:flex;align-items:center;gap:4px}
.name-view,.name-input{display:flex;align-items:center;gap:4px}
.name-view[hidden],.name-input[hidden]{display:none}
.name-text{font-family:var(--sans);font-size:13px;color:var(--text);max-width:7em;overflow:hidden;text-overflow:ellipsis}
.name-text.empty{color:var(--muted);font-size:12px}
.icon-btn{width:26px;height:26px;display:inline-grid;place-items:center;padding:0;background:transparent;border:1px solid transparent;border-radius:6px;color:var(--muted);font-size:13px;line-height:1;cursor:pointer;transition:background .12s,border-color .12s,color .12s}
.icon-btn:hover{background:#f1f5f9;border-color:var(--border2);color:var(--text)}
.icon-btn.ok{color:var(--accent);border-color:#a7f3d0}
.icon-btn.ok:hover{background:#ecfdf5;border-color:var(--accent)}
.sort-btn{display:inline-flex;align-items:center;gap:4px;padding:0;background:none;border:none;font:inherit;color:inherit;letter-spacing:inherit;cursor:pointer}
.sort-btn:hover{color:var(--text)}
.sort-mark{display:inline-block;width:1em;color:var(--border2)}
th[aria-sort=ascending] .sort-btn,th[aria-sort=descending] .sort-btn{color:var(--text)}
th[aria-sort=ascending] .sort-mark,th[aria-sort=descending] .sort-mark{color:var(--accent)}
.trial-tag{display:inline-flex;flex-direction:column;line-height:1.35;padding:2px 7px;background:#fffbeb;border:1px solid #fde68a;border-radius:5px;color:#92400e;font-size:11px}
.port-badge{display:inline-block;padding:3px 11px;background:#d1fae5;color:#065f46;border-radius:5px;font-size:11px;font-weight:500}
.extra-row{display:flex;align-items:center;gap:2px;font-size:11px;color:#065f46}
.extra-row .icon-btn{width:20px;height:20px;font-size:11px}
.extra-dest{color:var(--muted)}
.extra-add summary{cursor:pointer;font-size:11px;color:var(--accent2);list-style:none}
.extra-add summary::-webkit-details-marker{display:none}
.extra-add-form{display:flex;gap:4px;align-items:center;margin-top:5px}
.extra-add-form input,.extra-add-form select{width:auto;padding:3px 6px;font-size:11px;border-radius:6px}
.extra-add-form input[type=number]{width:6.5em}
.no-rows{text-align:center;padding:2rem;color:var(--muted);font-family:var(--mono);font-size:13px}
.del-btn{padding:4px 13px;background:transparent;border:1px solid #fca5a5;border-radius:5px;color:var(--err);font-family:var(--mono);font-size:11px;cursor:pointer;transition:background .12s,border-color .12s;white-space:nowrap}
.del-btn:hover{background:#fef2f2;border-color:var(--err)}
.stop-btn{padding:10px 24px;background:transparent;border:1.5px solid #fca5a5;border-radius:9px;color:var(--err);font-family:var(--mono);font-size:13px;font-weight:500;cursor:pointer;transition:background .12s,border-color .12s}
.stop-btn:hover{background:#fef2f2;border-color:var(--err)}
.apply-btn{padding:10px 24px;background:var(--accent);color:#fff;font-family:var(--mono);font-size:13px;font-weight:500;border:none;border-radius:9px;cursor:pointer;transition:opacity .15s;box-shadow:0 2px 8px rgba(5,150,105,.25)}
.apply-btn:hover{opacity:.9}
.conf-btn{padding:4px 13px;background:transparent;border:1px solid #a5b4fc;border-radius:5px;color:#4338ca;font-family:var(--mono);font-size:11px;cursor:pointer;transition:background .12s,border-color .12s;white-space:nowrap}
.conf-btn:hover{background:#ede9fe;border-color:#6366f1}
.conf-modal{display:none;position:fixed;inset:0;background:rgba(0,0,0,.45);z-index:1000;place-items:center}
.conf-modal.open{display:grid}
.conf-modal-box{background:#fff;border-radius:14px;padding:1.75rem;width:min(640px,92vw);box-shadow:0 8px 40px rgba(0,0,0,.18);max-height:90vh;overflow-y:auto}
.conf-modal-header{display:flex;justify-content:space-between;align-items:center;margin-bottom:1.1rem}
.conf-modal-title{font-family:var(--mono);font-size:13px;font-weight:500;color:var(--text)}
.conf-modal-close{background:none;border:none;font-size:20px;color:var(--muted);cursor:pointer;line-height:1;padding:2px 6px;border-radius:5px;transition:color .12s}
.conf-modal-close:hover{color:var(--text)}
.conf-code{background:#f8fafc;border:1px solid var(--border);border-radius:9px;padding:14px 16px;font-family:var(--mono);font-size:12px;line-height:1.75;color:var(--text);white-space:pre;overflow-x:auto;margin-bottom:1rem}
.conf-dl-btn{display:inline-block;padding:8px 18px;background:var(--accent2);color:#fff;font-family:var(--mono);font-size:12px;border:none;border-radius:7px;cursor:pointer;transition:opacity .15s}
.conf-dl-btn:hover{opacity:.9}
.conf-copy-btn{display:inline-block;padding:8px 18px;background:transparent;color:var(--accent);border:1px solid var(--accent);font-family:var(--mono);font-size:12px;border-radius:7px;cursor:pointer;transition:background .12s;margin-left:8px}
.conf-copy-btn:hover{background:#f0fdf4}
.log-area{max-height:360px;overflow-y:auto;padding:1rem;background:#f8fafc;font-family:var(--mono);font-size:11px;line-height:1.75;border-radius:0 0 14px 14px}
.log-line{color:var(--muted);white-space:pre-wrap;word-break:break-all}
.log-line.info{color:var(--text)}
.log-line.error{color:var(--err)}
.no-log{text-align:center;padding:2rem;color:var(--muted);font-family:var(--mono);font-size:13px}
</style>
</head>
<body>
<header>
  <span class="logo">WireGuard <span>Portal</span> — Admin</span>
  <div class="header-links">
    <a href="index.php" class="top-link">← トップ</a>
    <a href="?logout=1" class="logout">ログアウト</a>
  </div>
</header>

<main>

  <!-- システム設定 -->
  <div>
    <div class="section-title">システム設定</div>
    <div class="card">
      <?php if ($success): ?><p class="msg-ok"><?= htmlspecialchars($success) ?></p><?php endif; ?>
      <?php if ($error):   ?><p class="msg-err"><?= htmlspecialchars($error) ?></p><?php endif; ?>
      <form method="post">
        <input type="hidden" name="action" value="save_settings">
        <div class="field">
          <label>VPS のアドレス (IP またはホスト名)</label>
          <div class="desc">クライアントが接続する WireGuard サーバーの IP アドレスかホスト名。HTTP の公開 URL にも使います</div>
          <input type="text" name="vps_ip" value="<?= htmlspecialchars($cfg['vps_ip']) ?>" placeholder="203.0.113.1">
        </div>
        <div class="field">
          <label>WireGuard ポート (UDP)</label>
          <div class="desc">VPS が待ち受ける WireGuard のポート</div>
          <input type="number" name="wg_port" value="<?= htmlspecialchars($cfg['wg_port']) ?>" min="1024" max="65535">
        </div>
        <div class="field">
          <label>外向き NIC 名</label>
          <div class="desc">iptables PREROUTING で使う VPS のネットワークインターフェース名 (ip a で確認)</div>
          <input type="text" name="nic" value="<?= htmlspecialchars($cfg['nic']) ?>" placeholder="eth0">
        </div>
        <div class="field">
          <label>WireGuard サブネット (先頭3オクテット)</label>
          <div class="desc">例: 10.0.0 → サーバー 10.0.0.1, クライアントは 10.0.0.2〜</div>
          <input type="text" name="subnet" value="<?= htmlspecialchars($cfg['subnet']) ?>" placeholder="10.0.0">
        </div>
        <div class="field">
          <label>WireGuard IPv6 サブネット</label>
          <div class="desc">例: fd00:: → サーバー fd00::1, クライアントは fd00::2〜 (ULA推奨)</div>
          <input type="text" name="subnet_ipv6" value="<?= htmlspecialchars($cfg['subnet_ipv6']) ?>" placeholder="fd00::">
        </div>
        <div class="field">
          <label>WireGuard インターフェース名</label>
          <div class="desc">wg0 がすでに使用中の場合は wg1 や vpn0 など別名を指定</div>
          <input type="text" name="wg_interface" value="<?= htmlspecialchars($cfg['wg_interface']) ?>" placeholder="wg0">
        </div>
        <div class="field">
          <label>転送先ポートの既定値 (PC 側)</label>
          <div class="desc">DNAT の宛先となるトンネル内 PC の待ち受けポート。トップ画面のフォームの初期値として使われ、利用者が個別に変更できます (例: 80, 8000)</div>
          <input type="number" name="default_dest_port" value="<?= htmlspecialchars($cfg['default_dest_port']) ?>" min="1" max="65535" placeholder="80">
        </div>
        <div class="field">
          <label>発行する設定の MTU</label>
          <div class="desc">利用者に渡す .conf の [Interface] に書く MTU (<?= CLIENT_MTU_MIN ?>〜<?= CLIENT_MTU_MAX ?>)。PPPoE など MTU の小さい回線では、既定の 1420 のままだと長い URL のリクエストなど大きい通信だけが届かなくなります。空欄にすると MTU 行を出しません。変更は、これから発行する設定と「.conf 再取得」で取り直した設定に反映されます</div>
          <input type="number" name="client_mtu" value="<?= htmlspecialchars($cfg['client_mtu']) ?>" min="<?= CLIENT_MTU_MIN ?>" max="<?= CLIENT_MTU_MAX ?>" placeholder="1360">
        </div>
        <div class="field">
          <label>設定生成時に自動適用</label>
          <div class="desc">有効にすると生成ボタン押下時に /etc/wireguard/{interface}.conf へ書き込み wg-quick で適用します (要 root 権限)</div>
          <label style="display:flex;align-items:center;gap:8px;font-size:13px;color:var(--text);text-transform:none;letter-spacing:0;margin-top:6px;cursor:pointer">
            <input type="checkbox" name="auto_apply" value="1" <?= $cfg['auto_apply'] === '1' ? 'checked' : '' ?> style="width:16px;height:16px;accent-color:var(--accent)">
            自動適用を有効にする
          </label>
        </div>
        <div class="field">
          <label>ユーザー削除モード</label>
          <div class="desc">
            <b>none</b>: ポート番号のみで削除可（認証なし）<br>
            <b>token</b>: 設定生成時に発行される管理トークンが必要<br>
            <b>admin</b>: 管理者のみ削除可（一般ユーザーの削除UIを非表示）
          </div>
          <select name="delete_mode" style="margin-top:6px">
            <option value="none"  <?= $cfg['delete_mode'] === 'none'  ? 'selected' : '' ?>>none — ポート番号のみ（認証なし）</option>
            <option value="token" <?= $cfg['delete_mode'] === 'token' ? 'selected' : '' ?>>token — ポート番号 + 管理トークン</option>
            <option value="admin" <?= $cfg['delete_mode'] === 'admin' ? 'selected' : '' ?>>admin — 管理者のみ</option>
          </select>
        </div>

        <div class="field">
          <label>お知らせ</label>
          <div class="desc">トップ画面と設定変更画面の上部に表示します (メンテナンスの予定など)。空欄なら表示しません。改行はそのまま表示されます。HTML は使えません</div>
          <textarea name="notice" rows="3"><?= htmlspecialchars($cfg['notice']) ?></textarea>
        </div>

        <div class="divider"></div>
        <div class="section-title" style="margin-bottom:.5rem">HTTPS 公開 (nginx)</div>
        <div class="desc" style="margin-bottom:1rem">HTTPS を選んだポートは、このサーバーの nginx が TLS を終端し、トンネル内の PC へ HTTP で転送します。利用者が HTTPS を選べるのは、ホスト名が決まっていて (下の欄か、VPS のアドレスがホスト名のとき)、nginx 設定の置き場所のディレクトリがあるときです。HTTPS のポートがある状態でホスト名や証明書のパスを変えたときは、「全ポートを再適用」で nginx 設定を書き直してください。事前準備は README の「HTTPS 公開の準備」を参照してください。</div>
        <?php if (!WgManager::https_ready()): ?>
        <div class="desc" style="color:#b45309;margin-bottom:1rem">現在、利用者は HTTPS を選べません (<?= WgManager::https_host() === '' ? 'ホスト名が決まっていません' : 'nginx 設定の置き場所 ' . htmlspecialchars($cfg['nginx_conf_dir']) . ' がありません' ?>)。</div>
        <?php endif; ?>
        <div class="field">
          <label>HTTPS のホスト名</label>
          <div class="desc">証明書のホスト名。公開 URL (https://ホスト名:ポート) と、PC へ渡す Host ヘッダーに使います。空欄なら、VPS のアドレスがホスト名のときはそれを使います<?= ($cfg['https_host'] === '' && WgManager::https_host() !== '') ? ' (現在: ' . htmlspecialchars(WgManager::https_host()) . ')' : '' ?></div>
          <input type="text" name="https_host" value="<?= htmlspecialchars($cfg['https_host']) ?>" placeholder="<?= htmlspecialchars(WgManager::https_host() ?: 'portal.example.com') ?>">
        </div>
        <div class="field">
          <label>証明書のパス (省略可)</label>
          <div class="desc">空欄なら /etc/letsencrypt/live/{ホスト名}/fullchain.pem</div>
          <input type="text" name="https_cert" value="<?= htmlspecialchars($cfg['https_cert']) ?>" placeholder="/etc/letsencrypt/live/portal.example.com/fullchain.pem">
        </div>
        <div class="field">
          <label>秘密鍵のパス (省略可)</label>
          <div class="desc">空欄なら /etc/letsencrypt/live/{ホスト名}/privkey.pem</div>
          <input type="text" name="https_cert_key" value="<?= htmlspecialchars($cfg['https_cert_key']) ?>" placeholder="/etc/letsencrypt/live/portal.example.com/privkey.pem">
        </div>
        <div class="field">
          <label>nginx 設定の置き場所</label>
          <div class="desc">ポートごとの設定ファイル (https-{ポート}.conf) を書き込むディレクトリ。www-data が書き込めて、nginx から include されている必要があります</div>
          <input type="text" name="nginx_conf_dir" value="<?= htmlspecialchars($cfg['nginx_conf_dir']) ?>" placeholder="/etc/nginx/wgportal.d">
        </div>
        <div class="field">
          <label>新規発行時の公開方式の既定値</label>
          <div class="desc">トップ画面で最初に選ばれている方式。利用者が発行時に選び直せます</div>
          <select name="default_proxy_mode">
            <option value="dnat"  <?= $cfg['default_proxy_mode'] === 'dnat'  ? 'selected' : '' ?>>HTTP (iptables で転送)</option>
            <option value="https" <?= $cfg['default_proxy_mode'] === 'https' ? 'selected' : '' ?>>HTTPS (nginx で TLS を終端)</option>
          </select>
        </div>
        <div class="field">
          <label>HTTPS の注意書き</label>
          <div class="desc">トップ画面と設定変更画面で、HTTPS の選択肢の下に表示します (PC 側のアプリに必要な対応など)。改行はそのまま表示されます。HTML は使えません</div>
          <textarea name="https_note" rows="3"><?= htmlspecialchars($cfg['https_note']) ?></textarea>
        </div>

        <div class="divider"></div>
        <div class="section-title" style="margin-bottom:.5rem">ポート制限</div>
        <div class="desc" style="margin-bottom:1rem">制限は新規ポートの発行時のみ適用されます。発行済みポートの設定変更・削除は制限されません。</div>
        <div class="field">
          <label>使用中ポートの自動ブロック</label>
          <div class="desc">サーバー上で LISTEN 中の TCP ポート (SSH・Web サーバー等) への設定生成を拒否します。既存サービスへのアクセス遮断を防ぎます。ループバック (127.0.0.1 / ::1) のみで待ち受けるサービスは外部ポート転送と競合しないため対象外です。</div>
          <label style="display:flex;align-items:center;gap:8px;font-size:13px;color:var(--text);text-transform:none;letter-spacing:0;margin-top:6px;cursor:pointer">
            <input type="checkbox" name="check_listen" value="1" <?= $cfg['check_listen'] === '1' ? 'checked' : '' ?> style="width:16px;height:16px;accent-color:var(--accent)">
            自動ブロックを有効にする (推奨)
          </label>
          <?php if ($listening_ports !== null): ?>
          <div class="desc" style="margin-top:8px;margin-bottom:0">
            現在 LISTEN 中の TCP ポート (ループバック専用を除く):
            <span style="font-family:var(--mono);color:var(--text)"><?= htmlspecialchars(implode(', ', $listening_ports)) ?></span>
          </div>
          <?php else: ?>
          <div class="desc" style="margin-top:8px;margin-bottom:0;color:#b45309">
            ⚠ LISTEN 中ポートを取得できません (ss / netstat / exec が利用不可)。この環境では自動ブロックは動作しないため、禁止ポートを手動で設定してください。
          </div>
          <?php endif; ?>
        </div>
        <div class="field">
          <label>禁止ポート</label>
          <div class="desc">設定生成を禁止するポート。カンマ区切り・範囲指定可 (例: 2222, 8000-8100)。一時停止中のサービスのポートなど、自動ブロックで検出できないポートの保護に使用します。</div>
          <input type="text" name="blocked_ports" value="<?= htmlspecialchars($cfg['blocked_ports']) ?>" placeholder="2222, 8000-8100">
        </div>
        <div class="field">
          <label>許可ポート</label>
          <div class="desc">指定すると、このリストのポートのみ設定生成を許可します (例: 11000-12000)。空欄なら制限なし。基本範囲 (1024〜65535) と組み合わせて適用されるため 1024 以上を含める必要があります。禁止ポートより優先度は低く、両方に該当する場合は禁止されます。</div>
          <input type="text" name="allowed_ports" value="<?= htmlspecialchars($cfg['allowed_ports']) ?>" placeholder="11000-12000">
        </div>
        <div class="field">
          <label>追加ポートの上限 (1 トンネルあたり)</label>
          <div class="desc">利用者が設定変更画面の「追加ポート」から、1 本のトンネルに足せるポートの数 (0〜<?= EXTRA_PORTS_LIMIT ?>)。0 にすると利用者は新しく足せなくなります (今ある追加ポートの削除はできます)。追加ポートにも上の制限 (使用中・禁止・許可) がかかり、お試し用ポートは使えません。管理者はポート一覧から上限に関係なく足せます</div>
          <input type="number" name="extra_ports_max" value="<?= htmlspecialchars($cfg['extra_ports_max']) ?>" min="0" max="<?= EXTRA_PORTS_LIMIT ?>" placeholder="5">
        </div>

        <div class="divider"></div>
        <div class="section-title" style="margin-bottom:.5rem">お試し用ポート</div>
        <div class="desc" style="margin-bottom:1rem">ここに含まれるポートは、登録から決まった時間が過ぎると自動的に削除されます。削除予定は発行時に決まるため、設定を変えても発行済みのポートには影響しません (この設定より前に発行したポートは削除されません)。削除は、だれかがポータルの画面を開いたときに行われます。時間どおりに削除したいときは README の「お試し用ポート」の cron を設定してください。</div>
        <div class="field">
          <label>お試し用ポート</label>
          <div class="desc">カンマ区切り・範囲指定可 (例: 11090-11100)。空欄ならお試し用ポートはありません。許可ポートを設定している場合は、その範囲にも含めてください</div>
          <input type="text" name="trial_ports" value="<?= htmlspecialchars($cfg['trial_ports']) ?>" placeholder="11090-11100">
        </div>
        <div class="field">
          <label>削除までの時間</label>
          <div class="desc">登録から削除までの時間 (1〜<?= TRIAL_HOURS_MAX ?>)。例: 24 = 1 日, 168 = 1 週間</div>
          <input type="number" name="trial_hours" value="<?= htmlspecialchars($cfg['trial_hours']) ?>" min="1" max="<?= TRIAL_HOURS_MAX ?>" placeholder="24">
        </div>

        <div class="divider"></div>
        <div class="section-title" style="margin-bottom:1rem">パスワード変更 (省略可)</div>
        <div class="field">
          <label>新しいパスワード</label>
          <input type="password" name="new_pass" autocomplete="new-password">
        </div>
        <div class="field">
          <label>新しいパスワード (確認)</label>
          <input type="password" name="new_pass_confirm" autocomplete="new-password">
        </div>

        <div class="divider"></div>
        <button type="submit" class="save-btn">保存する</button>
      </form>
    </div>
  </div>

  <!-- WireGuard制御 -->
  <div>
    <div class="section-title">WireGuard 制御</div>
    <div class="card" style="display:flex;flex-direction:column;gap:1.25rem">
      <div>
        <p style="font-size:13px;color:var(--text);font-weight:500;margin-bottom:.4rem">全ポートを再適用</p>
        <p style="font-size:13px;color:var(--muted);margin-bottom:.9rem;line-height:1.7">
          既存の全ポートを含む WireGuard 設定 (IPv4 / IPv6 のルール付き) と、HTTPS のポートの nginx 設定を書き直して反映します。全トンネルが数秒切れます。<br>
          適用後、各クライアントはポート一覧の「設定を表示」から新しい .conf を取得してください。
        </p>
        <details style="margin-bottom:.9rem;font-size:12px;color:var(--muted)">
          <summary style="cursor:pointer;font-family:var(--mono);color:var(--accent2)">事前確認: VPS で必要な設定</summary>
          <div style="margin-top:.6rem;background:#f8fafc;border:1px solid var(--border);border-radius:7px;padding:10px 14px;line-height:2">
            <code style="display:block;font-family:var(--mono);font-size:11px;white-space:pre"># IPv6 フォワーディング確認 (1 なら OK)
sysctl net.ipv6.conf.all.forwarding
# → 0 の場合:
sudo sysctl -w net.ipv6.conf.all.forwarding=1
echo 'net.ipv6.conf.all.forwarding=1' | sudo tee -a /etc/sysctl.conf

# ip6table_nat モジュール確認
lsmod | grep ip6table_nat
# → 何も出ない場合:
sudo modprobe ip6table_nat
echo 'ip6table_nat' | sudo tee -a /etc/modules</code>
          </div>
        </details>
        <form method="post" onsubmit="return confirm('全ポートの設定を再適用します。よろしいですか？')">
          <input type="hidden" name="action" value="apply_ipv6">
          <button type="submit" class="apply-btn">全ポートを再適用</button>
        </form>
      </div>
      <div style="border-top:1px solid var(--border);padding-top:1.25rem">
        <p style="font-size:13px;color:var(--text);font-weight:500;margin-bottom:.4rem">WireGuard 停止 &amp; iptables クリア</p>
        <p style="font-size:13px;color:var(--muted);margin-bottom:.9rem;line-height:1.7">
          WireGuardインターフェースを停止し、設定された全ての iptables ルール（DNAT / FORWARD / MASQUERADE）を削除します。<br>
          使用をやめる場合や、iptables のルールが残留している場合はこのボタンを押してください。
        </p>
        <form method="post" onsubmit="return confirm('WireGuardを停止し、iptablesルールをすべて削除します。よろしいですか？')">
          <input type="hidden" name="action" value="teardown">
          <button type="submit" class="stop-btn">WireGuard 停止 &amp; iptables クリア</button>
        </form>
      </div>
    </div>
  </div>

  <!-- 発行済みポート一覧 -->
  <div>
    <div class="section-title">発行済みポート一覧</div>
    <?php if ($purged_ports): ?>
    <p class="msg-ok">お試し用ポートの期限が切れたため削除しました: <?= htmlspecialchars(implode(', ', $purged_ports)) ?></p>
    <?php endif; ?>
    <?php if ($issued_token): ?>
    <div class="card" style="margin-bottom:1rem;background:#fffbeb;border-color:#fde68a">
      <p style="font-size:13px;color:#92400e;margin-bottom:.6rem">ポート <?= (int)$issued_token[0] ?> の管理トークンを発行しました。この表示は一度だけです。利用者に伝えてください (以前のトークンは無効になりました)。</p>
      <code style="display:block;font-family:var(--mono);font-size:13px;word-break:break-all;user-select:all;background:#fff;border:1px solid #fde68a;border-radius:7px;padding:10px 12px"><?= htmlspecialchars($issued_token[1]) ?></code>
    </div>
    <?php endif; ?>
    <div class="card" style="padding:0;overflow:hidden">
      <?php if (empty($rows)): ?>
        <p class="no-rows">まだ発行されていません</p>
      <?php else: ?>
      <div class="ports-wrap">
      <table class="ports">
        <thead>
          <tr>
            <?php
              // [並べ替えのキー, 見出し, 値の種類, 最初にクリックしたときの向き]
              $sort_cols = [
                  ['port',      'ポート',   'num',  'asc'],
                  ['owner',     'お名前',   'text', 'asc'],
                  ['mode',      '方式',     'text', 'asc'],
                  ['dest',      '転送先',   'num',  'asc'],
                  ['handshake', '最終接続', 'num',  'desc'],
                  ['created',   '登録日',   'text', 'desc'],
                  ['updated',   '最終更新', 'text', 'desc'],
              ];
            ?>
            <?php foreach ($sort_cols as [$key, $label, $type, $first]): ?>
            <th data-sort="<?= $key ?>" data-type="<?= $type ?>" data-first="<?= $first ?>" aria-sort="none"><button type="button" class="sort-btn" title="<?= $label ?>で並べ替え"><?= $label ?><span class="sort-mark" aria-hidden="true">↕</span></button></th>
            <?php endforeach; ?>
            <th></th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($rows as $r): ?>
          <tr>
            <?php $is_https = ($r['proxy_mode'] ?? 'dnat') === 'https'; ?>
            <?php $extras = WgManager::extra_ports((int)$r['id']); ?>
            <td data-v="<?= (int)$r['port'] ?>">
              <div class="cell-stack">
                <span class="port-badge" title="クライアント公開鍵: <?= htmlspecialchars($r['client_pub']) ?>"><?= (int)$r['port'] ?></span>
                <?php foreach ($extras as $x): ?>
                <form method="post" class="extra-row" onsubmit="return confirm('ポート <?= (int)$r['port'] ?> の追加ポート <?= $x['port'] ?> を削除しますか？')">
                  <input type="hidden" name="action" value="remove_extra">
                  <input type="hidden" name="extra_owner" value="<?= (int)$r['port'] ?>">
                  <input type="hidden" name="extra_port" value="<?= $x['port'] ?>">
                  <span title="追加ポート: <?= PROXY_MODES[$x['proxy_mode']] ?? 'HTTP' ?> → PC のポート <?= $x['dest_port'] ?>">+<?= $x['port'] ?> <span class="extra-dest"><?= $x['proxy_mode'] === 'https' ? 'HTTPS' : 'HTTP' ?> :<?= $x['dest_port'] ?></span></span>
                  <button type="submit" class="icon-btn" title="追加ポート <?= $x['port'] ?> を削除" aria-label="追加ポート <?= $x['port'] ?> を削除">✕</button>
                </form>
                <?php endforeach; ?>
                <details class="extra-add">
                  <summary>＋ 追加ポート</summary>
                  <form method="post" class="extra-add-form">
                    <input type="hidden" name="action" value="add_extra">
                    <input type="hidden" name="extra_owner" value="<?= (int)$r['port'] ?>">
                    <input type="number" name="extra_port" min="1024" max="65535" placeholder="公開" required title="公開ポート">
                    <input type="number" name="extra_dest" min="1" max="65535" value="<?= (int)$cfg['default_dest_port'] ?: 80 ?>" required title="転送先ポート (PC 側)">
                    <select name="extra_mode" title="公開方式">
                      <option value="dnat">HTTP</option>
                      <option value="https" <?= $https_ready ? '' : 'disabled' ?>>HTTPS</option>
                    </select>
                    <button type="submit" class="conf-btn">追加</button>
                  </form>
                </details>
              </div>
            </td>
            <?php $owner = (string)($r['owner_name'] ?? ''); ?>
            <td data-v="<?= htmlspecialchars($owner) ?>">
              <form method="post" class="name-edit">
                <input type="hidden" name="action" value="set_owner">
                <input type="hidden" name="owner_port" value="<?= (int)$r['port'] ?>">
                <span class="name-view">
                  <span class="name-text<?= $owner === '' ? ' empty' : '' ?>"<?= $owner === '' ? '' : ' title="' . htmlspecialchars($owner) . '"' ?>><?= $owner === '' ? '未登録' : htmlspecialchars($owner) ?></span>
                  <button type="button" class="icon-btn" title="名前を編集" aria-label="名前を編集" onclick="editName(this)">✎</button>
                </span>
                <span class="name-input" hidden>
                  <input type="text" name="owner_name" value="<?= htmlspecialchars($owner) ?>" maxlength="<?= OWNER_NAME_MAX ?>" placeholder="名前" style="width:8em;padding:4px 8px;font-size:12px;font-family:var(--sans)" onkeydown="if (event.key === 'Escape') cancelName(this)">
                  <button type="submit" class="icon-btn ok" title="保存 (Enter)" aria-label="保存">✓</button>
                  <button type="button" class="icon-btn" title="やめる (Esc)" aria-label="やめる" onclick="cancelName(this)">✕</button>
                </span>
              </form>
            </td>
            <td data-v="<?= $is_https ? 'HTTPS' : 'HTTP' ?>">
              <form method="post" class="cell-stack"
                    onsubmit="return confirm('ポート <?= (int)$r['port'] ?> を <?= $is_https ? 'HTTP' : 'HTTPS' ?> に切り替えますか？')">
                <input type="hidden" name="action" value="set_mode">
                <input type="hidden" name="mode_port" value="<?= (int)$r['port'] ?>">
                <input type="hidden" name="proxy_mode" value="<?= $is_https ? 'dnat' : 'https' ?>">
                <span><?= $is_https ? 'HTTPS' : 'HTTP' ?></span>
                <button type="submit" class="conf-btn" <?= (!$is_https && !$https_ready) ? 'disabled title="HTTPS 公開のホスト名が未設定です"' : '' ?>>→ <?= $is_https ? 'HTTP' : 'HTTPS' ?></button>
              </form>
            </td>
            <?php $dest = (int)$r['dest_port'] ?: 80; ?>
            <td data-v="<?= $dest ?>" style="color:var(--muted)">:<?= $dest ?></td>
            <?php
              $hs_saved = (int)$r['last_handshake'];
              ['text' => $hs_text, 'title' => $hs_title, 'live' => $hs_live] = WgManager::connection_label($handshakes, (string)$r['client_pub'], $hs_saved);
              $hs_ts = WgManager::handshake_time($handshakes, (string)$r['client_pub'], $hs_saved);  // null = 不明 (並べ替えで最後に回す)
            ?>
            <td data-v="<?= $hs_ts === null ? '' : (int)$hs_ts ?>" title="<?= htmlspecialchars($hs_title) ?>" style="color:<?= $hs_live ? 'var(--accent)' : 'var(--muted)' ?>"><?= $hs_live ? '● ' : '' ?><?= htmlspecialchars($hs_text) ?></td>
            <td data-v="<?= htmlspecialchars((string)$r['created_at']) ?>" style="color:var(--muted)">
              <div class="cell-stack">
                <span class="dt" title="<?= htmlspecialchars(db_time($r['created_at'], 'Y-m-d H:i:s')) ?>"><?= htmlspecialchars(db_time($r['created_at'], 'Y-m-d')) ?><span class="time"><?= htmlspecialchars(db_time($r['created_at'], 'H:i')) ?></span></span>
                <?php if (!empty($r['expires_at'])): ?>
                <span class="trial-tag" title="お試し用のため、この時刻を過ぎると自動的に削除されます"><span>削除予定</span><span><?= htmlspecialchars(db_time($r['expires_at'], 'm-d H:i')) ?></span></span>
                <?php endif; ?>
              </div>
            </td>
            <td data-v="<?= htmlspecialchars((string)$r['updated_at']) ?>" style="color:var(--muted)" title="<?= htmlspecialchars(db_time($r['updated_at'], 'Y-m-d H:i:s')) ?>"><span class="dt"><?= htmlspecialchars(db_time($r['updated_at'], 'Y-m-d')) ?><span class="time"><?= htmlspecialchars(db_time($r['updated_at'], 'H:i')) ?></span></span></td>
            <td><div class="cell-stack">
              <form method="post" onsubmit="return confirm('ポート <?= (int)$r['port'] ?> の管理トークンを<?= empty($r['delete_token']) ? '発行' : '再発行 (以前のトークンは無効)' ?>しますか？')">
                <input type="hidden" name="action" value="reset_token">
                <input type="hidden" name="tok_port" value="<?= (int)$r['port'] ?>">
                <button type="submit" class="conf-btn"><?= empty($r['delete_token']) ? 'トークン発行' : 'トークン再発行' ?></button>
              </form>
              <div class="cell-row">
              <button class="conf-btn" onclick="showClientConf(<?= (int)$r['port'] ?>)">設定を表示</button>
              <form method="post" onsubmit="return confirm('ポート <?= (int)$r['port'] ?> を削除しますか？<?= $extras ? '\n追加ポート (' . count($extras) . ' 個) も一緒に削除されます。' : '' ?>\nこの操作は元に戻せません。')">
                <input type="hidden" name="action" value="delete_port">
                <input type="hidden" name="del_port" value="<?= (int)$r['port'] ?>">
                <button type="submit" class="del-btn">削除</button>
              </form>
              </div>
            </div></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
      </div>
      <?php endif; ?>
    </div>
  </div>

  <!-- ログ -->
  <div>
    <div class="section-title">アクティビティログ</div>
    <div class="card" style="padding:0;overflow:hidden">
      <?php if (empty($log_lines)): ?>
        <p class="no-log">ログがありません</p>
      <?php else: ?>
        <div class="log-area">
          <?php foreach ($log_lines as $line): ?>
            <?php
              $cls = 'log-line';
              if (str_contains($line, '[INFO]'))  $cls .= ' info';
              if (str_contains($line, '[ERROR]')) $cls .= ' error';
            ?>
            <div class="<?= $cls ?>"><?= htmlspecialchars($line) ?></div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>
  </div>

</main>

<!-- クライアント設定モーダル -->
<div class="conf-modal" id="conf-modal" onclick="if(event.target===this)closeModal()">
  <div class="conf-modal-box">
    <div class="conf-modal-header">
      <span class="conf-modal-title" id="conf-modal-title">クライアント設定</span>
      <button class="conf-modal-close" onclick="closeModal()">×</button>
    </div>
    <p style="font-size:12px;color:var(--muted);margin-bottom:.9rem;line-height:1.6">
      このファイルを WireGuard クライアントにインポートしてください。<br>
      既存の設定を <strong>上書き（インポートし直し）</strong> することで IPv6 に対応します。
    </p>
    <div class="conf-code" id="conf-modal-code"></div>
    <button class="conf-dl-btn" id="conf-dl-btn">↓ .conf をダウンロード</button>
    <button class="conf-copy-btn" id="conf-copy-btn" onclick="copyConf()">コピー</button>
  </div>
</div>

<script>
// ---- ポート一覧: 名前の編集 (鉛筆で入力欄に切り替え、Enter か ✓ で保存) ----
function editName(btn) {
  const form  = btn.closest('form');
  const input = form.querySelector('input[name="owner_name"]');
  input.dataset.orig = input.value;
  form.querySelector('.name-view').hidden  = true;
  form.querySelector('.name-input').hidden = false;
  input.focus();
  input.select();
}
function cancelName(el) {
  const form  = el.closest('form');
  const input = form.querySelector('input[name="owner_name"]');
  input.value = input.dataset.orig ?? input.value;
  form.querySelector('.name-input').hidden = true;
  form.querySelector('.name-view').hidden  = false;
}
// ---- ポート一覧の並べ替え (見出しをクリック。選んだ順はこのブラウザに覚える) ----
(function () {
  const table = document.querySelector('table.ports');
  if (!table) return;
  const tbody = table.tBodies[0];
  const ths   = [...table.tHead.rows[0].cells];
  const coll  = new Intl.Collator('ja', { numeric: true, sensitivity: 'base' });
  const KEY   = 'wgportal-admin-port-sort';
  const col   = key => ths.findIndex(th => th.dataset.sort === key);
  const portIdx = col('port');

  function apply(key, dir) {
    const i   = col(key);
    const num = ths[i].dataset.type === 'num';
    const v   = r => r.cells[i].dataset.v ?? '';
    const cmp = (a, b) => {
      const va = v(a), vb = v(b);
      // 空 (名前が未登録・接続状態が不明) は向きに関係なく最後
      if (va === '' || vb === '') return (va === '') - (vb === '');
      const c = num ? Number(va) - Number(vb) : coll.compare(va, vb);
      return dir === 'desc' ? -c : c;
    };
    const port = r => Number(r.cells[portIdx].dataset.v);
    [...tbody.rows]
      .sort((a, b) => cmp(a, b) || port(a) - port(b))
      .forEach(r => tbody.appendChild(r));
    ths.forEach((th, j) => {
      if (!th.dataset.sort) return;
      const on = j === i;
      th.setAttribute('aria-sort', on ? (dir === 'asc' ? 'ascending' : 'descending') : 'none');
      th.querySelector('.sort-mark').textContent = on ? (dir === 'asc' ? '▲' : '▼') : '↕';
    });
  }

  // 初期表示はサーバーの並び (最終更新の新しい順)
  let state = { key: 'updated', dir: 'desc' };
  try {
    const saved = JSON.parse(localStorage.getItem(KEY) || 'null');
    if (saved && (saved.dir === 'asc' || saved.dir === 'desc') && col(saved.key) >= 0) state = saved;
  } catch (e) { /* 覚えられない環境では毎回初期の並び */ }
  apply(state.key, state.dir);

  ths.forEach(th => {
    if (!th.dataset.sort) return;
    th.querySelector('.sort-btn').addEventListener('click', () => {
      const key = th.dataset.sort;
      const dir = state.key === key ? (state.dir === 'asc' ? 'desc' : 'asc') : th.dataset.first;
      state = { key, dir };
      apply(key, dir);
      try { localStorage.setItem(KEY, JSON.stringify(state)); } catch (e) { /* 覚えられなくても並べ替えはできる */ }
    });
  });
})();

let _confText = '';
let _confPort = 0;

async function showClientConf(port) {
  const modal = document.getElementById('conf-modal');
  const codeEl = document.getElementById('conf-modal-code');
  const titleEl = document.getElementById('conf-modal-title');
  titleEl.textContent = `クライアント設定 — ポート ${port}`;
  codeEl.textContent = '読み込み中…';
  modal.classList.add('open');

  const fd = new FormData();
  fd.append('action', 'get_client_conf');
  fd.append('port', port);
  try {
    const res  = await fetch('admin.php', { method: 'POST', body: fd });
    const json = await res.json();
    if (json.ok) {
      _confText = json.data.client_conf;
      _confPort = json.data.port;
      codeEl.textContent = _confText;
      document.getElementById('conf-dl-btn').onclick = () => downloadConf();
    } else {
      codeEl.textContent = 'エラー: ' + (json.error || '不明なエラー');
    }
  } catch (e) {
    codeEl.textContent = '通信エラー: ' + e.message;
  }
}

function closeModal() {
  document.getElementById('conf-modal').classList.remove('open');
}

function downloadConf() {
  const blob = new Blob([_confText], { type: 'text/plain' });
  const a = document.createElement('a');
  a.href = URL.createObjectURL(blob);
  a.download = `wg-client_${_confPort}.conf`;
  a.click();
}

function copyConf() {
  navigator.clipboard.writeText(_confText).then(() => {
    const btn = document.getElementById('conf-copy-btn');
    btn.textContent = 'コピーしました！';
    setTimeout(() => btn.textContent = 'コピー', 1500);
  });
}

document.addEventListener('keydown', e => { if (e.key === 'Escape') closeModal(); });
</script>
</body>
</html>

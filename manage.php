<?php
// =========================================================
//  manage.php  – 利用者向け設定変更画面
//  ポート番号と管理トークンで、そのポートの設定を変更する。
//  GET: 画面表示 / POST (JSON): 操作 API
// =========================================================
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/wg_manager.php';

$delete_mode = get_setting('delete_mode') ?: 'none';
WgManager::purge_expired();

// ---- 操作 API --------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');

    // CSRF 簡易チェック (同一オリジン確認)
    $origin = $_SERVER['HTTP_ORIGIN'] ?? $_SERVER['HTTP_REFERER'] ?? '';
    $host   = $_SERVER['HTTP_HOST'] ?? '';
    if ($host && $origin && !str_contains($origin, $host)) {
        http_response_code(403);
        echo json_encode(['error' => '不正なリクエストです。']);
        exit;
    }

    $body   = json_decode(file_get_contents('php://input'), true) ?: [];
    $action = (string)($body['action'] ?? '');

    try {
        $port = validate_port($body['port'] ?? null);

        // ポートの有無とトークンの誤りを区別しない
        if (!WgManager::verify_token($port, (string)($body['token'] ?? ''))) {
            http_response_code(403);
            echo json_encode(['error' => 'ポート番号か管理トークンが正しくありません。']);
            exit;
        }

        switch ($action) {
            case 'info':
                echo json_encode(['ok' => true, 'data' => WgManager::port_info($port) + [
                    'connection' => WgManager::port_connection($port),
                ]]);
                break;

            case 'conf':
                echo json_encode(['ok' => true, 'data' => WgManager::rebuild_client_conf($port)]);
                break;

            case 'update':
                $info  = WgManager::port_info($port);
                $mode  = validate_proxy_mode($body['proxy_mode'] ?? $info['proxy_mode']);
                $dest  = validate_dest_port($body['dest_port'] ?? $info['dest_port']);
                $owner = array_key_exists('owner_name', $body) ? validate_owner_name($body['owner_name']) : $info['owner_name'];
                // 入力を全部確かめてから保存する (名前はサーバーへの反映が要らない)
                $name_changed = WgManager::set_owner_name($port, $owner);
                $res  = WgManager::update_port($port, $mode, $dest);
                echo json_encode(['ok' => true, 'data' => $res + [
                    'name_changed' => $name_changed,
                    'auto_apply'   => get_setting('auto_apply') === '1',
                ]]);
                break;

            case 'add_extra':
                $extra = validate_port($body['extra_port'] ?? null);
                $dest  = validate_dest_port($body['dest_port'] ?? null);
                $mode  = validate_proxy_mode($body['proxy_mode'] ?? 'dnat');
                $res   = WgManager::add_extra_port($port, $extra, $dest, $mode);
                echo json_encode(['ok' => true, 'data' => $res + ['auto_apply' => get_setting('auto_apply') === '1']]);
                break;

            case 'remove_extra':
                $extra = validate_port($body['extra_port'] ?? null);
                $res   = WgManager::remove_extra_port($port, $extra);
                echo json_encode(['ok' => true, 'data' => $res + ['auto_apply' => get_setting('auto_apply') === '1']]);
                break;

            case 'delete':
                if ($delete_mode === 'admin') {
                    http_response_code(403);
                    echo json_encode(['error' => '削除は管理者のみ行えます。']);
                    break;
                }
                $res = WgManager::remove($port);
                write_log('INFO', "ユーザーが設定変更画面からポート {$port} を削除しました");
                echo json_encode(['ok' => true, 'data' => $res]);
                break;

            default:
                http_response_code(400);
                echo json_encode(['error' => '不正な操作です。']);
        }
    } catch (InvalidArgumentException $e) {
        http_response_code(400);
        echo json_encode(['error' => $e->getMessage()]);
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(['error' => 'サーバーエラー: ' . $e->getMessage()]);
    }
    exit;
}

// ---- 画面表示 --------------------------------------------
$https_ready = WgManager::https_ready();
$https_note  = get_setting('https_note');
$notice      = get_setting('notice');
$auto_apply  = get_setting('auto_apply') === '1';
$prefill     = (int)($_GET['port'] ?? 0);
?>
<!DOCTYPE html>
<html lang="ja">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>設定変更 – WireGuard Portal</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=IBM+Plex+Mono:wght@400;500&family=IBM+Plex+Sans+JP:wght@300;400;500&display=swap" rel="stylesheet">
<link rel="stylesheet" href="portal.css?v=<?= (int)@filemtime(__DIR__ . '/portal.css') ?>">
</head>
<body>

<header>
  <div class="logo-mark">
    <svg viewBox="0 0 16 16" fill="none" xmlns="http://www.w3.org/2000/svg">
      <circle cx="8" cy="4" r="2" stroke="#059669" stroke-width="1.5"/>
      <circle cx="3" cy="12" r="2" stroke="#059669" stroke-width="1.5"/>
      <circle cx="13" cy="12" r="2" stroke="#059669" stroke-width="1.5"/>
      <line x1="8" y1="6" x2="3" y2="10" stroke="#059669" stroke-width="1"/>
      <line x1="8" y1="6" x2="13" y2="10" stroke="#059669" stroke-width="1"/>
    </svg>
  </div>
  <span class="logo-text">WireGuard <span>Portal</span></span>
</header>

<main>
  <div class="hero">
    <h1>発行済みポートの<em>設定変更</em></h1>
    <p>ポート番号と、発行時に表示された管理トークンを入力してください。</p>
  </div>

  <?php if ($notice !== ''): ?>
  <!-- 管理者からのお知らせ -->
  <div class="notice-box"><?= message_html($notice) ?></div>
  <?php endif; ?>

  <!-- 認証 -->
  <div class="card" id="auth-card">
    <div class="input-group">
      <div class="input-wrap">
        <label>ポート番号</label>
        <input type="number" id="port-input" min="1024" max="65535" placeholder="11090"
               value="<?= $prefill ?: '' ?>" autocomplete="off">
      </div>
    </div>
    <div class="input-group">
      <div class="input-wrap">
        <label>管理トークン</label>
        <input type="text" id="token-input" placeholder="設定生成時に表示されたトークン" autocomplete="off">
        <div class="error-msg" id="auth-error"></div>
        <div class="field-hint">管理トークンを忘れた方は、管理者にご連絡ください（再発行すると古いトークンは使えなくなります）。</div>
      </div>
    </div>
    <button class="btn-generate" id="auth-btn" onclick="doOpen()">
      <span id="auth-label">開く</span>
    </button>
  </div>

  <!-- 設定 -->
  <div class="card" id="manage-card" style="display:none">
    <div class="card-tools">
      <button type="button" class="mini-btn" id="reload-btn" onclick="doReload()">↻ 最新の状態にする</button>
      <button type="button" class="mini-btn plain" onclick="doClose()">閉じる</button>
    </div>
    <dl class="info-list">
      <dt>ポート</dt>       <dd id="i-port"></dd>
      <dt>お名前</dt>       <dd id="i-owner"></dd>
      <dt>公開 URL</dt>     <dd id="i-url"></dd>
      <dt>公開方式</dt>     <dd id="i-mode"></dd>
      <dt>転送先</dt>       <dd id="i-dest"></dd>
      <dt>最終接続</dt>     <dd id="i-conn"></dd>
      <dt>最終更新</dt>     <dd id="i-updated"></dd>
      <dt id="i-expires-dt" hidden>削除予定</dt> <dd id="i-expires" hidden></dd>
    </dl>

    <div class="section-head" style="margin-top:0">設定の変更</div>
    <div class="input-group">
      <div class="input-wrap">
        <label>お名前</label>
        <input type="text" id="owner-input" maxlength="<?= OWNER_NAME_MAX ?>" autocomplete="off" placeholder="例: 山田">
        <div class="field-hint">管理者が、誰のポートかを見分けるために使います (ほかの利用者には表示されません)。</div>
      </div>
    </div>
    <label class="field-label">公開方式</label>
    <div class="mode-group">
      <label class="mode-opt"><input type="radio" name="proxy_mode" value="dnat"> HTTP</label>
      <label class="mode-opt<?= $https_ready ? '' : ' disabled' ?>">
        <input type="radio" name="proxy_mode" value="https" <?= $https_ready ? '' : 'disabled' ?>> HTTPS
      </label>
    </div>
    <div class="mode-note">
      <?php if ($https_ready): ?>
        <?= message_html($https_note) ?><br>
      <?php else: ?>
        HTTPS 公開は管理者が設定していないため選べません。<br>
      <?php endif; ?>
      鍵は変わらないので、WireGuard の設定ファイルを入れ直す必要はありません。
      <?php if (!$auto_apply): ?><br>※ 自動適用が無効のため、管理者がサーバーへ反映するまで変更は有効になりません。<?php endif; ?>
    </div>
    <div class="input-group">
      <div class="input-wrap">
        <label>転送先ポート (PC 側)</label>
        <input type="number" id="dest-port-input" min="1" max="65535" autocomplete="off">
      </div>
    </div>
    <button class="btn-generate" id="save-btn" onclick="doUpdate()">
      <span id="save-label">変更を保存する</span>
    </button>
    <div id="save-result"></div>

    <!-- 追加ポート (使う人は少ないので、最初は閉じておく) -->
    <details class="extra-box" id="extra-box" hidden>
      <summary>追加ポート <span class="extra-count" id="extra-count"></span></summary>
      <div class="extra-body">
        <p class="mode-note" style="margin-top:0">
          同じトンネルで、ほかのポートも公開できます (同じ PC の別のポートへ転送します)。
          鍵は変わらないので、WireGuard の設定ファイルを入れ直す必要はありません。
          <?php if (!$auto_apply): ?><br>※ 自動適用が無効のため、管理者がサーバーへ反映するまで変更は有効になりません。<?php endif; ?>
        </p>
        <ul class="extra-list" id="extra-list"></ul>
        <div id="extra-add">
          <div class="input-group">
            <div class="input-wrap">
              <label>公開ポート</label>
              <input type="number" id="extra-port-input" min="1024" max="65535" autocomplete="off" placeholder="11091">
            </div>
            <div class="input-wrap">
              <label>転送先ポート (PC 側)</label>
              <input type="number" id="extra-dest-input" min="1" max="65535" autocomplete="off"
                     value="<?= (int)(get_setting('default_dest_port') ?: 80) ?>">
            </div>
          </div>
          <div class="mode-group" style="margin-bottom:1rem">
            <label class="mode-opt"><input type="radio" name="extra_mode" value="dnat" checked> HTTP</label>
            <label class="mode-opt<?= $https_ready ? '' : ' disabled' ?>">
              <input type="radio" name="extra_mode" value="https" <?= $https_ready ? '' : 'disabled' ?>> HTTPS
            </label>
          </div>
          <button class="dl-btn" style="margin-top:0" id="extra-add-btn" onclick="doAddExtra()">＋ 追加する</button>
        </div>
        <p class="mode-note" id="extra-full" hidden style="margin-bottom:0"></p>
        <div id="extra-result"></div>
      </div>
    </details>

    <div class="section-head">クライアント設定 (WireGuard)</div>
    <p class="mode-note" style="margin-top:0">発行時と同じ設定ファイルをもう一度取得できます。</p>
    <button class="dl-btn" style="margin-top:0" onclick="doConf()">設定を表示する</button>
    <div id="conf-area" style="display:none;margin-top:12px">
      <div class="code-block" id="conf-block">
        <button class="copy-btn" onclick="copyBlock('conf-block')">コピー</button>
      </div>
      <button class="dl-btn" id="dl-btn" onclick="downloadConf()">↓ .conf をダウンロード</button>
    </div>

    <?php if ($delete_mode !== 'admin'): ?>
    <div class="section-head">設定の削除</div>
    <p class="mode-note" style="margin-top:0">このポートの設定を削除します。<strong>この操作は元に戻せません。</strong></p>
    <button class="btn-delete" id="del-btn" onclick="doDelete()">
      <span id="del-label">設定を削除する</span>
    </button>
    <div id="del-result"></div>
    <?php endif; ?>
  </div>
</main>

<footer>
  <a href="index.php">トップ</a> &nbsp;·&nbsp; <a href="admin.php">管理画面</a>
</footer>

<script>
let cur = { port: 0, token: '' };
let confText = '';

// 開いたポートとトークンは、このタブを閉じるまでだけ覚えておく
// (再読み込みしても開き直さなくて済むように。ほかのタブや次回には残らない)
const STORE_KEY = 'wgportal_manage';
function saveCur()  { try { sessionStorage.setItem(STORE_KEY, JSON.stringify(cur)); } catch (e) {} }
function clearCur() { try { sessionStorage.removeItem(STORE_KEY); } catch (e) {} }
function loadCur()  { try { return JSON.parse(sessionStorage.getItem(STORE_KEY) || 'null'); } catch (e) { return null; } }

function escHtml(s) {
  return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');
}

async function api(action, extra = {}) {
  const res = await fetch('manage.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ action, port: cur.port, token: cur.token, ...extra })
  });
  const json = await res.json().catch(() => ({}));
  if (!res.ok || !json.ok) throw new Error(json.error || 'エラーが発生しました。');
  return json.data;
}

function showInfo(d) {
  cur.extraCount = (d.extra_ports || []).length;
  document.getElementById('i-port').textContent = d.port;
  document.getElementById('i-owner').textContent = d.owner_name || '(未登録)';
  document.getElementById('owner-input').value = d.owner_name;
  const url = document.getElementById('i-url');
  url.innerHTML = '';
  const a = document.createElement('a');
  a.href = d.public_url; a.textContent = d.public_url; a.className = 'sub-link';
  a.target = '_blank'; a.rel = 'noopener';
  url.appendChild(a);
  document.getElementById('i-mode').innerHTML = d.proxy_mode === 'https'
    ? '<span class="mode-badge https">HTTPS</span>' : '<span class="mode-badge">HTTP</span>';
  document.getElementById('i-dest').textContent = `PC (${d.client_ip}) のポート ${d.dest_port}`;
  document.getElementById('i-updated').textContent = d.updated_at;
  // お試し用のポートだけ削除予定を出す
  const exp = document.getElementById('i-expires');
  exp.textContent = d.expires_at ? `${d.expires_at} ごろ (お試し用のため自動的に削除されます)` : '';
  exp.hidden = document.getElementById('i-expires-dt').hidden = !d.expires_at;
  if (d.connection) {
    const c = document.getElementById('i-conn');
    c.textContent = (d.connection.live ? '● ' : '') + d.connection.text;
    c.title = d.connection.title;
    c.style.color = d.connection.live ? 'var(--accent)' : '';
  }

  const radio = document.querySelector(`input[name="proxy_mode"][value="${d.proxy_mode}"]`);
  if (radio) radio.checked = true;
  document.getElementById('dest-port-input').value = d.dest_port;
  showExtras(d);
}

// ---- 追加ポート -------------------------------------------
function showExtras(d) {
  const list = d.extra_ports || [];
  const max  = d.extra_max || 0;
  // 上限 0 (管理者が無効) で 1 つもなければ出さない
  document.getElementById('extra-box').hidden = max === 0 && list.length === 0;
  document.getElementById('extra-count').textContent = list.length ? `(${list.length})` : '';

  const ul = document.getElementById('extra-list');
  ul.innerHTML = '';
  ul.hidden = list.length === 0;
  list.forEach(x => {
    const li = document.createElement('li');
    const a  = document.createElement('a');
    a.href = x.public_url; a.textContent = x.public_url; a.className = 'sub-link';
    a.target = '_blank'; a.rel = 'noopener';
    const meta = document.createElement('span');
    meta.className = 'extra-meta';
    meta.innerHTML = (x.proxy_mode === 'https' ? '<span class="mode-badge https">HTTPS</span>' : '<span class="mode-badge">HTTP</span>')
      + ` → PC のポート ${x.dest_port}`;
    const del = document.createElement('button');
    del.type = 'button'; del.className = 'mini-btn plain'; del.textContent = '削除';
    del.onclick = () => doRemoveExtra(x.port, del);
    const text = document.createElement('div');
    text.className = 'extra-text';
    text.append(a, meta);
    li.append(text, del);
    ul.appendChild(li);
  });

  const full = list.length >= max;
  document.getElementById('extra-add').hidden = full;
  const fullEl = document.getElementById('extra-full');
  fullEl.hidden = !full;
  fullEl.textContent = max === 0
    ? '追加ポートは管理者が無効にしているため、新しく足せません (今あるものは削除できます)。'
    : `追加ポートは 1 つのトンネルにつき ${max} 個までです。`;
}

function extraResultHtml(d, okText) {
  if (d.applied) return applyHtml(d.applied);
  return `<div class="del-ok">${okText}${d.auto_apply ? '' : ' 管理者がサーバーへ反映すると有効になります。'}</div>`;
}

async function doAddExtra() {
  const resultEl = document.getElementById('extra-result');
  const btn  = document.getElementById('extra-add-btn');
  const port = parseInt(document.getElementById('extra-port-input').value, 10);
  const dest = parseInt(document.getElementById('extra-dest-input').value, 10);
  const mode = (document.querySelector('input[name="extra_mode"]:checked') || {}).value || 'dnat';
  resultEl.innerHTML = '';
  if (!port || port < 1024 || port > 65535) {
    resultEl.innerHTML = '<div class="del-err">公開ポートは 1024〜65535 の範囲で入力してください。</div>';
    return;
  }
  if (!dest || dest < 1 || dest > 65535) {
    resultEl.innerHTML = '<div class="del-err">転送先ポートは 1〜65535 の範囲で入力してください。</div>';
    return;
  }
  btn.disabled = true;
  try {
    const d = await api('add_extra', { extra_port: port, dest_port: dest, proxy_mode: mode });
    showInfo(d.info);
    resultEl.innerHTML = extraResultHtml(d, `ポート ${port} を追加しました。`);
    if (!d.applied || d.applied.success) document.getElementById('extra-port-input').value = '';
  } catch (e) {
    resultEl.innerHTML = `<div class="del-err">${escHtml(e.message)}</div>`;
  } finally {
    btn.disabled = false;
  }
}

async function doRemoveExtra(port, btn) {
  if (!confirm(`追加ポート ${port} を削除しますか？`)) return;
  const resultEl = document.getElementById('extra-result');
  resultEl.innerHTML = '';
  btn.disabled = true;
  try {
    const d = await api('remove_extra', { extra_port: port });
    showInfo(d.info);
    resultEl.innerHTML = extraResultHtml(d, `ポート ${port} を削除しました。`);
  } catch (e) {
    resultEl.innerHTML = `<div class="del-err">${escHtml(e.message)}</div>`;
    btn.disabled = false;
  }
}

function applyHtml(applied) {
  if (!applied) return '';
  const ok = applied.success;
  return `<div class="apply-card ${ok ? 'apply-ok' : 'apply-err'}" style="margin-top:1rem">` +
    `<div class="apply-title">${ok ? '✓ サーバーへ反映しました' : '✗ サーバーへの反映に失敗したため、変更を元に戻しました'}</div>` +
    (applied.output ? `<div class="apply-output">${escHtml(applied.output)}</div>` : '') +
    `</div>`;
}

async function doOpen() {
  const errEl = document.getElementById('auth-error');
  const btn   = document.getElementById('auth-btn');
  const label = document.getElementById('auth-label');
  errEl.textContent = '';
  cur.port  = parseInt(document.getElementById('port-input').value, 10);
  cur.token = document.getElementById('token-input').value.trim();
  if (!cur.port || cur.port < 1024 || cur.port > 65535) { errEl.textContent = 'ポート番号は 1024〜65535 の範囲で入力してください。'; return; }
  if (!cur.token) { errEl.textContent = '管理トークンを入力してください。'; return; }

  btn.disabled = true;
  label.innerHTML = '<span class="spinner"></span>';
  try {
    showInfo(await api('info'));
    saveCur();
    document.getElementById('auth-card').style.display = 'none';
    document.getElementById('manage-card').style.display = 'block';
  } catch (e) {
    clearCur();
    errEl.textContent = e.message;
  } finally {
    btn.disabled = false;
    label.textContent = '開く';
  }
}

async function doReload() {
  const btn = document.getElementById('reload-btn');
  btn.disabled = true;
  try {
    showInfo(await api('info'));
  } catch (e) {
    alert(e.message);
  } finally {
    btn.disabled = false;
  }
}

function doClose() {
  clearCur();
  cur = { port: 0, token: '' };
  confText = '';
  document.getElementById('token-input').value = '';
  document.getElementById('conf-area').style.display = 'none';
  document.getElementById('save-btn').disabled = false;
  ['save-result', 'del-result', 'extra-result'].forEach(id => { const el = document.getElementById(id); if (el) el.innerHTML = ''; });
  document.getElementById('extra-box').open = false;
  document.getElementById('manage-card').style.display = 'none';
  document.getElementById('auth-card').style.display = 'block';
}

async function doUpdate() {
  const resultEl = document.getElementById('save-result');
  const btn   = document.getElementById('save-btn');
  const label = document.getElementById('save-label');
  const mode  = (document.querySelector('input[name="proxy_mode"]:checked') || {}).value;
  const dest  = parseInt(document.getElementById('dest-port-input').value, 10);
  const owner = document.getElementById('owner-input').value.trim();
  resultEl.innerHTML = '';
  if (!owner) {
    resultEl.innerHTML = '<div class="del-err">お名前を入力してください。</div>';
    return;
  }
  if (!dest || dest < 1 || dest > 65535) {
    resultEl.innerHTML = '<div class="del-err">転送先ポートは 1〜65535 の範囲で入力してください。</div>';
    return;
  }

  btn.disabled = true;
  label.innerHTML = '<span class="spinner"></span>';
  try {
    const d = await api('update', { proxy_mode: mode, dest_port: dest, owner_name: owner });
    showInfo(d.info);
    if (!d.changed) {
      resultEl.innerHTML = d.name_changed
        ? '<div class="del-ok">保存しました。</div>'
        : '<div class="del-ok">変更はありません。</div>';
    } else if (d.applied) {
      resultEl.innerHTML = applyHtml(d.applied);
    } else {
      resultEl.innerHTML = '<div class="del-ok">保存しました。管理者がサーバーへ反映すると有効になります。</div>';
    }
  } catch (e) {
    resultEl.innerHTML = `<div class="del-err">${escHtml(e.message)}</div>`;
  } finally {
    btn.disabled = false;
    label.textContent = '変更を保存する';
  }
}

async function doConf() {
  try {
    const d = await api('conf');
    confText = d.client_conf;
    const block = document.getElementById('conf-block');
    const copy  = block.querySelector('.copy-btn');
    block.textContent = confText;
    block.appendChild(copy);
    document.getElementById('dl-btn').textContent = `↓ wg-client_${d.port}.conf をダウンロード`;
    document.getElementById('conf-area').style.display = 'block';
  } catch (e) {
    alert(e.message);
  }
}

function downloadConf() {
  if (!confText) return;
  const blob = new Blob([confText], { type: 'text/plain' });
  const a = document.createElement('a');
  a.href = URL.createObjectURL(blob);
  a.download = `wg-client_${cur.port}.conf`;
  a.click();
}

function copyBlock(id) {
  const btn = document.getElementById(id).querySelector('.copy-btn');
  navigator.clipboard.writeText(confText).then(() => {
    btn.textContent = '完了';
    btn.classList.add('copied');
    setTimeout(() => { btn.textContent = 'コピー'; btn.classList.remove('copied'); }, 1800);
  });
}

async function doDelete() {
  const extraNote = cur.extraCount ? `\n追加ポート (${cur.extraCount} 個) も一緒に削除されます。` : '';
  if (!confirm(`ポート ${cur.port} の設定を削除しますか？${extraNote}\nこの操作は元に戻せません。`)) return;
  const resultEl = document.getElementById('del-result');
  const btn   = document.getElementById('del-btn');
  const label = document.getElementById('del-label');
  btn.disabled = true;
  label.innerHTML = '<span class="spinner"></span>';
  try {
    await api('delete');
    resultEl.innerHTML = `<div class="del-ok">ポート ${cur.port} の設定を削除しました。</div>`;
    clearCur();
    document.getElementById('save-btn').disabled = true;
  } catch (e) {
    resultEl.innerHTML = `<div class="del-err">${escHtml(e.message)}</div>`;
    btn.disabled = false;
  } finally {
    label.textContent = '設定を削除する';
  }
}

['port-input', 'token-input'].forEach(id => {
  document.getElementById(id).addEventListener('keydown', e => { if (e.key === 'Enter') doOpen(); });
});

// 再読み込みしたときは、覚えておいたポートで開き直す
// (URL の ?port= が別のポートを指しているときは開き直さない)
(function () {
  const saved = loadCur();
  if (!saved || !saved.port || !saved.token) return;
  const urlPort = parseInt(new URLSearchParams(location.search).get('port') || '0', 10);
  if (urlPort && urlPort !== saved.port) { clearCur(); return; }
  document.getElementById('port-input').value  = saved.port;
  document.getElementById('token-input').value = saved.token;
  doOpen();
})();
</script>
</body>
</html>

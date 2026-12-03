# WireGuard Portal

自宅・社内の Web サーバーを WireGuard VPN 経由で外部公開するための管理ポータルです。  
利用者はポート番号を入力するだけで WireGuard 設定ファイルを生成でき、VPS 側の設定は自動で適用されます。

---

## 構成

```
[外部ブラウザ] (IPv4 / IPv6)
      ↓ TCP :XXXX
[VPS (nginx + PHP-FPM)]
      ↓ WireGuard トンネル (UDP :51821, IPv4 + IPv6)
[社内 PC (WireGuard for Windows/Linux/macOS)]
      ↓ localhost
[Web サーバー (XAMPP 等) :80 など]
```

- VPS 上の nginx が PHP-FPM で本ポータルを提供
- 利用者がポート番号を入力 → WireGuard 設定ファイルを生成・自動適用
- iptables/ip6tables DNAT で外部ポートを WireGuard トンネル内の PC ポート（既定 80・変更可）に転送
- ポートごとに公開方式を選べる: **HTTP**（DNAT でそのまま転送）または **HTTPS**（VPS の nginx が TLS を終端し、PC へは HTTP で転送）
- 利用者は発行時に表示される**管理トークン**で、あとから公開方式の変更・設定ファイルの再取得・削除ができる（鍵は作り直さない）
- 1 本のトンネルで複数のポートを公開できる（**追加ポート**。転送先は同じ PC の別のポート）
- IPv4・IPv6 の両方のトラフィックに対応
- ポータルが作成する iptables ルールには `--comment wgportal` が付与され、手動で追加したルールとは区別される

---

## 動作要件

| 項目 | 内容 |
|------|------|
| VPS OS | Ubuntu 22.04 / Debian 12 推奨 |
| PHP | 8.1 以上 (php-fpm, php-sqlite3, php-sodium) |
| Web サーバー | nginx |
| WireGuard | `wireguard-tools` パッケージ |
| iptables/ip6tables | `iptables` パッケージ |
| IPv6 | Linux カーネルの IPv6 フォワーディング + ip6table_nat モジュール（オプション） |
| 権限 | www-data が sudo で wg/iptables/ip6tables を実行できること |

---

## インストール

### 1. パッケージのインストール

```bash
sudo apt update
sudo apt install nginx php8.1-fpm php8.1-sqlite3 php8.1-sodium wireguard-tools iptables -y
```

### 2. ファイルの配置

```bash
sudo cp -r wireguard-portal /var/www/html/
sudo chown -R www-data:www-data /var/www/html/wireguard-portal
sudo chmod -R 750 /var/www/html/wireguard-portal
```

### 3. nginx の設定

`/etc/nginx/sites-available/wireguard-portal`:

```nginx
server {
    listen 80;
    server_name your-domain.example.com;
    root /var/www/html/wireguard-portal;
    index index.php;

    location / {
        try_files $uri $uri/ =404;
    }

    location ~ \.php$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/run/php/php8.1-fpm.sock;
    }

    location ~ /data/ {
        deny all;
    }
}
```

```bash
sudo ln -s /etc/nginx/sites-available/wireguard-portal /etc/nginx/sites-enabled/
sudo nginx -t && sudo systemctl reload nginx
```

### 4. WireGuard ディレクトリの権限設定

```bash
sudo chown root:www-data /etc/wireguard
sudo chmod 750 /etc/wireguard
```

### 5. sudo 権限の設定

`/etc/sudoers.d/wireguard-portal` を作成:

```
www-data ALL=(ALL) NOPASSWD: /usr/bin/wg show *
www-data ALL=(ALL) NOPASSWD: /usr/bin/wg syncconf *
www-data ALL=(ALL) NOPASSWD: /usr/bin/wg-quick up *
www-data ALL=(ALL) NOPASSWD: /usr/bin/wg-quick down *
www-data ALL=(ALL) NOPASSWD: /usr/bin/tee /etc/wireguard/*
www-data ALL=(ALL) NOPASSWD: /bin/chmod 600 /etc/wireguard/*
www-data ALL=(ALL) NOPASSWD: /sbin/iptables -t nat -S PREROUTING
www-data ALL=(ALL) NOPASSWD: /sbin/iptables -t nat -D PREROUTING *
www-data ALL=(ALL) NOPASSWD: /sbin/iptables -t nat -A PREROUTING *
www-data ALL=(ALL) NOPASSWD: /sbin/iptables -S FORWARD
www-data ALL=(ALL) NOPASSWD: /sbin/iptables -D FORWARD *
www-data ALL=(ALL) NOPASSWD: /sbin/iptables -A FORWARD *
www-data ALL=(ALL) NOPASSWD: /sbin/iptables -t nat -S POSTROUTING
www-data ALL=(ALL) NOPASSWD: /sbin/iptables -t nat -D POSTROUTING *
www-data ALL=(ALL) NOPASSWD: /sbin/iptables -t nat -A POSTROUTING *
www-data ALL=(ALL) NOPASSWD: /sbin/ip6tables -t nat -S PREROUTING
www-data ALL=(ALL) NOPASSWD: /sbin/ip6tables -t nat -D PREROUTING *
www-data ALL=(ALL) NOPASSWD: /sbin/ip6tables -t nat -A PREROUTING *
www-data ALL=(ALL) NOPASSWD: /sbin/ip6tables -S FORWARD
www-data ALL=(ALL) NOPASSWD: /sbin/ip6tables -D FORWARD *
www-data ALL=(ALL) NOPASSWD: /sbin/ip6tables -A FORWARD *
www-data ALL=(ALL) NOPASSWD: /sbin/ip6tables -t nat -S POSTROUTING
www-data ALL=(ALL) NOPASSWD: /sbin/ip6tables -t nat -D POSTROUTING *
www-data ALL=(ALL) NOPASSWD: /sbin/ip6tables -t nat -A POSTROUTING *
```

```bash
sudo chmod 440 /etc/sudoers.d/wireguard-portal
sudo visudo -c  # 構文チェック
```

> **v1.6.0 以前から更新する場合:** `wg syncconf *` の行を追加してください。ポートの発行・削除のときに、インターフェースを止めずに接続先（ピア）だけを反映するために使います（後述「設定の反映のしかた」）。追加しなくても動きますが、その場合は従来どおり `wg-quick down` → `up` で反映するため、発行・削除のたびに全トンネルが数秒切れ、ログに WARN が残ります。

> **v1.2.0 以前から更新する場合:** ポータルの iptables ルールに `-m comment --comment wgportal` が付くようになりましたが、上記の `-D` / `-A` 行は末尾がワイルドカード `*` で、sudo は引数列全体を1つの文字列として照合するため、追加された引数もそのまま許可されます。**sudoers の変更は不要です。**
> `-S` 行（`-t nat -S PREROUTING` など）はワイルドカードを持ちませんが、ポータルは引数を追加せずそのまま実行するため、こちらも変更は不要です。

### 6. IP フォワーディングの有効化（IPv4 & IPv6）

```bash
echo "net.ipv4.ip_forward=1" | sudo tee -a /etc/sysctl.conf
echo "net.ipv6.conf.all.forwarding=1" | sudo tee -a /etc/sysctl.conf
sudo sysctl -p
```

### 6.5. ip6table_nat モジュールの有効化（IPv6 NAT が必要な場合）

```bash
sudo modprobe ip6table_nat
echo "ip6table_nat" | sudo tee -a /etc/modules
```

> **注：** 既存の WireGuard 設定を IPv6 対応にする場合は、管理画面の「全ポートを再適用」ボタンを押す前に、このモジュールのロードを完了してください。

### 7. ファイアウォールの開放

```bash
sudo ufw allow 80/tcp       # ポータル
sudo ufw allow 51821/udp    # WireGuard (wg_port に合わせて変更)
```

### 8. HTTPS 公開の準備（使う場合のみ）

HTTPS の公開方式を使う場合だけ必要です。VPS の nginx に、ポータルのホスト名の証明書（Let's Encrypt など）が入っていることが前提です。

ポータルはポートごとの nginx 設定ファイル（`https-<ポート>.conf`）を専用のディレクトリに書き込みます。このディレクトリを www-data の持ち物にしておくことで、ファイルの書き込み・削除に sudo を使いません。

```bash
# ポートごとの設定ファイルを置くディレクトリ (管理画面の「nginx 設定の置き場所」と合わせる)
sudo mkdir -p /etc/nginx/wgportal.d
sudo chown www-data:www-data /etc/nginx/wgportal.d
sudo chmod 755 /etc/nginx/wgportal.d

# nginx から読み込む (http ブロックに include される conf.d に 1 行だけ置く)
echo 'include /etc/nginx/wgportal.d/*.conf;' | sudo tee /etc/nginx/conf.d/wgportal.conf
sudo nginx -t && sudo systemctl reload nginx
```

`/etc/sudoers.d/wireguard-portal` に次の 2 行を追加します（パスは `command -v nginx systemctl` で確認してください）。

```
www-data ALL=(ALL) NOPASSWD: /usr/sbin/nginx -t
www-data ALL=(ALL) NOPASSWD: /usr/bin/systemctl reload nginx
```

```bash
sudo visudo -c  # 構文チェック
```

HTTPS のポートは nginx が VPS 上で直接待ち受ける（DNAT と違い INPUT チェーンを通る）ため、ufw を使っている場合は公開するポートを開けてください。

```bash
sudo ufw allow 11000:12000/tcp   # 例: 許可ポートの範囲に合わせる
```

最後に管理画面の「HTTPS 公開 (nginx)」で **HTTPS のホスト名** を入力します。VPS のアドレスをホスト名で設定していて、証明書もそのホスト名なら空欄で構いません。利用者が HTTPS を選べるのは、ホスト名が決まっていて、上で作った nginx 設定の置き場所があるときだけです。HTTPS のポートがある状態でホスト名や証明書のパスを変えたときは、「全ポートを再適用」を押して nginx 設定を書き直してください。

---

## 初期設定（管理画面）

ブラウザで `http://[VPS-IP]/wireguard-portal/admin.php` にアクセスし、初期パスワード `changeme` でログイン後、以下を設定してください。

| 設定項目 | 説明 |
|---------|------|
| VPS のアドレス | クライアントが接続する VPS の IP アドレスかホスト名。HTTP の公開 URL にも使う |
| WireGuard ポート (UDP) | VPS の WireGuard 待ち受けポート（デフォルト: `51820`） |
| 外向き NIC 名 | VPS のネットワークインターフェース名（`ip a` で確認。例: `ens3`, `eth0`） |
| WireGuard サブネット | VPN 内部ネットワーク（例: `10.100.10`。先頭3オクテット） |
| WireGuard IPv6 サブネット | VPN 内部の IPv6 ネットワーク（例: `fd00::`。ULA推奨） |
| WireGuard インターフェース名 | `wg0` が使用中なら `wg1` や `wg10` など別名を指定 |
| 転送先ポートの既定値 | DNAT の宛先となる PC 側の待ち受けポート（既定: `80`）。トップ画面フォームの初期値になり、利用者が個別に変更できる |
| 発行する設定の MTU | 利用者に渡す `.conf` の `[Interface]` に書く `MTU`（既定: `1360`、`1280`〜`1420`）。空欄なら `MTU` 行を出さない（後述「トンネルの MTU」） |
| 設定生成時に自動適用 | 有効にすると生成・変更・削除のたびに自動でサーバーへ反映する（WireGuard / iptables / nginx） |
| ユーザー削除モード | 一般ユーザーが設定を削除できる方法を選択する（後述） |
| お知らせ | トップ画面と設定変更画面の上部に表示する文（メンテナンスの予定など）。空欄なら表示しない |
| 使用中ポートの自動ブロック | サーバーで LISTEN 中の TCP ポートへの設定生成を拒否する（デフォルト: 有効） |
| 禁止ポート | 設定生成を禁止するポートのリスト（例: `2222, 8000-8100`） |
| 許可ポート | 指定した場合、このリストのポートのみ設定生成を許可（例: `11000-12000`） |
| 追加ポートの上限 | 利用者が 1 本のトンネルに足せる追加ポートの数（既定: `5`、`0`〜`50`）。`0` なら利用者は新しく足せない（後述「追加ポート」） |
| お試し用ポート | このリストのポートは、登録から「削除までの時間」が過ぎると自動で削除する（例: `11090-11100`）。空欄なら使わない（後述「お試し用ポート」） |
| 削除までの時間 | お試し用ポートを登録から削除するまでの時間（時間単位、既定: `24`） |
| HTTPS のホスト名 | HTTPS 公開に使うホスト名（例: `portal.example.com`）。空なら VPS のアドレスがホスト名のときはそれを使う。HTTPS が選べるのは、ホスト名が決まっていて nginx 設定の置き場所があるときだけ |
| 証明書 / 秘密鍵のパス | 省略時は `/etc/letsencrypt/live/<ホスト名>/fullchain.pem` / `privkey.pem` |
| nginx 設定の置き場所 | ポートごとの nginx 設定を書き込むディレクトリ（既定: `/etc/nginx/wgportal.d`） |
| 新規発行時の公開方式の既定値 | トップ画面で最初に選ばれている方式（既定: HTTP） |
| HTTPS の注意書き | HTTPS の選択肢の下に表示する文（PC 側のアプリに必要な対応など）。お知らせと同じく、改行はそのまま表示され、HTML は使えない |
| パスワード | **`changeme` から必ず変更すること** |

---

## ファイル構成

```
wireguard-portal/
├── index.php          # トップ画面（利用者向け）
├── manage.php         # 設定変更画面（利用者向け・管理トークンで操作）
├── portal.css         # 利用者向け画面の共通スタイル
├── admin.php          # 管理画面
├── generate.php       # 設定生成 API
├── delete.php         # 設定削除 API
├── purge_expired.php  # 期限切れのお試し用ポートの削除（cron 用・CLI 専用）
├── wg_manager.php     # WireGuard / nginx 設定の生成・適用ロジック
├── config.php         # DB・共通ユーティリティ
├── data/
│   ├── wg_portal.sqlite   # SQLite DB（自動生成）
│   ├── purge.lock         # お試し用ポートの削除の排他用（自動生成）
│   └── portal.log         # アクティビティログ（自動生成）
└── docs/
    └── 利用ガイド.md       # エンドユーザー向けガイド（Wiki 用）
```

---

## 管理画面の機能

### システム設定

VPS 設定・WireGuard パラメーターを変更できます。変更は次回の設定生成から反映されます。

### ポート制限

設定生成時にポート番号を検査し、既存サービスのポートを WireGuard の転送ルール（iptables DNAT）が乗っ取ってしまう事故を防ぎます。DNAT ルールは指定ポート宛の TCP 通信をすべてトンネル先へ転送するため、SSH や Web サーバーが動作中のポートに設定を生成すると、そのサービスへ外部からアクセスできなくなります。

新規ポートの発行時は以下の順でチェックされ、いずれかに該当するとエラーメッセージを返して生成を拒否します。発行済みのポートはトップ画面から作り直せません（設定変更画面を案内します）。

| チェック | 内容 |
|---------|------|
| 範囲 | `1024`〜`65535` 以外は拒否（well-known ポートは常に保護） |
| 許可ポート | リストが設定されている場合、リスト外のポートを拒否 |
| 禁止ポート | リストに含まれるポートを拒否 |
| 予約ポート | WireGuard ポート（`wg_port`）とポータル自身のポートを拒否 |
| 使用中ポート | サーバー上で LISTEN 中の TCP ポートを拒否（`ss` / `netstat` で検出） |

- 使用中ポートの検出は `ss -tlnH`（なければ `netstat -tln`）を使用します。sudo は不要です。コマンドが使えない環境や PHP の `exec` が無効な環境ではこのチェックはスキップされ、ログに WARN が記録されます。
- ループバック（`127.0.0.1` / `::1`）のみで待ち受けるサービスは、外部 NIC を対象とする DNAT と競合しないため検出の対象外です（内部専用サービスの存在がエラーメッセージから漏れることもありません）。
- 削除にはポート制限を適用しません（誤って衝突したポートも削除で復旧できます）。
- 許可ポートは基本範囲（`1024`〜`65535`）と組み合わせて適用されます。1024 未満のみのリストは全ポートが生成不能になるため、保存時に拒否されます。
- 管理画面には現在 LISTEN 中のポート一覧（ループバック専用を除く）が参考表示されます。
- 一時的に停止しているサービスのポートは LISTEN に現れず検出できません。確実に保護したいポートは「禁止ポート」に登録してください。

### WireGuard 制御

#### 「全ポートを再適用」ボタン

全ポートを含む WireGuard 設定（IPv4 / IPv6 のルール付き）と、HTTPS のポートの nginx 設定を書き直して反映します。旧版で「IPv6 対応で全ポートを再適用」だったボタンです。`wg-quick down` → `up` を行うため、全トンネルが数秒切れます。

実行前に VPS 側で以下を確認してください：
- IPv6 フォワーディングが有効：`sudo sysctl net.ipv6.conf.all.forwarding`（1 なら OK）
- ip6table_nat モジュールがロード：`sudo modprobe ip6table_nat`

#### 「WireGuard 停止 & iptables クリア」ボタン

WireGuard インターフェースを停止し、**ポータルが作成した** iptables・ip6tables ルール（DNAT / FORWARD / MASQUERADE）を削除します。使用をやめる場合や、iptables ルールが残留している場合に使用してください。

手動で追加したルールは削除されません（後述の「iptables ルールの識別」を参照）。

### 発行済みポート一覧

発行されたポートの一覧と削除ができます。各ポートの「設定を表示」ボタンで、IPv6 対応済みのクライアント設定を確認・ダウンロードできます。

- 列の見出し（ポート・お名前・方式・転送先・最終接続・登録日・最終更新）をクリックすると並べ替えられます。もう一度クリックすると逆順になります。選んだ並び順はブラウザに保存され、次に開いたときも同じ順で表示します（初期表示は最終更新の新しい順）。名前が未登録のポートと、接続状態が分からないポートは、向きに関係なく最後に並びます。
- **登録日**列には発行した日時を出します。お試し用ポートには「削除予定」も出します。
- **お名前**列には、利用者が発行時（または設定変更画面）に入力した名前が出ます。旧版で発行したポートは空なので、管理者がここで入力できます。名前は利用者向けの画面には表示しません。
- **最終接続**列には、WireGuard の最終ハンドシェイク（`wg show <インターフェース> latest-handshakes`）を出します。3 分以内なら「● 接続中」、それより前なら「〜分前」などと表示し、マウスを乗せると時刻が出ます。「未接続」は登録してから一度もつながっていないことを表します。WireGuard はこの時刻をインターフェースを止めると忘れるため、ポータルは読んだ時刻を DB（`wg_configs.last_handshake`）にも残し、新しいほうを表示します。「全ポートを再適用」や VPS の再起動のあとも、前回の時刻が残ります。WireGuard には切断の通知がないため、利用者が切断しても最大 3 分ほどは「接続中」のままです（接続中はおおむね 2 分ごとにハンドシェイクするので、これより短くはできません）。利用者の設定変更画面にも同じ表示を出します。
- クライアントの公開鍵は、ポート番号にマウスを乗せると表示されます。
- **方式**列のボタンで、トークンなしで HTTP ⇔ HTTPS を切り替えられます（鍵は変わりません）。
- **ポート**列には、主ポートの下に追加ポート（`+11091 HTTP :8080` のように、方式と転送先ポート）を並べます。✕ で削除、「＋ 追加ポート」で追加できます。管理者は追加ポートの上限に関係なく足せます（ほかの制限は利用者と同じ）。並べ替えは主ポートの番号で行います。
- 「トークン発行」ボタンで、そのポートの管理トークンを発行します（表示は一度だけ。以前のトークンは無効になります）。管理トークンのない旧版で発行したポートを、利用者が設定変更画面で操作できるようにするときに使います。

ポートを削除すると、自動適用が有効な場合は WireGuard 設定が即座に更新されます。管理者はモードにかかわらず常に削除できます。追加ポートも一緒に削除されます。

### アクティビティログ

直近 200 行のログを管理画面から確認できます。ログファイルは `data/portal.log` に保存されます。

---

## お試し用ポート

管理画面の「お試し用ポート」に含まれるポート（例: `11090-11100`）は、登録から「削除までの時間」が過ぎると自動で削除されます。試しに使ってみたい利用者向けの枠を、管理者の手間なく空けるための機能です。

- 削除予定は**発行時に決まります**（`wg_configs.expires_at`）。あとで範囲や時間を変えても、発行済みのポートの削除予定は変わりません。この機能を使い始める前に発行したポートも削除されません。
- 利用者には、トップ画面のポート番号の下にお試し用の範囲と期間を、発行後の画面と設定変更画面に削除予定の日時を表示します。
- 管理画面のポート一覧の「登録日」列に削除予定を表示します。
- 許可ポートを設定している場合は、お試し用ポートも許可ポートの範囲に含めてください（お試し用ポートは許可ポートの代わりにはなりません）。
- 削除は通常の削除と同じ扱いです。自動適用が有効ならサーバーにも反映されます（`wg syncconf` が使えれば、ほかのトンネルは切れません）。無効なら DB から消えるだけなので、「全ポートを再適用」で反映してください。削除したポートはログに記録されます。

### 削除のタイミング

期限切れのポートは、だれかがポータルの画面（トップ・設定変更・管理画面）を開いたとき、または設定を生成したときに削除されます。そのため、だれも開かない間は期限を過ぎても残ります。時間どおりに削除したいときは、`purge_expired.php` を **www-data** の cron で定期的に実行してください（sudo の権限が画面と同じになるよう、必ず www-data で実行します）。

```bash
sudo crontab -u www-data -e
```

```
# 10 分ごとに期限切れのお試し用ポートを削除する
*/10 * * * * php /var/www/html/wireguard-portal/purge_expired.php
```

`purge_expired.php` はコマンドラインからだけ動きます（ブラウザから開いても 404 を返します）。

---

## ユーザー削除モード

一般ユーザーが自身の設定を削除できる方法を3つから選択できます。

| モード | 挙動 |
|--------|------|
| `none` | ポート番号を入力するだけで削除可（認証なし）|
| `token` | 設定生成時に発行される管理トークンが必要 |
| `admin` | 管理者のみ削除可。一般ユーザーの削除フォームを非表示にする |

デフォルトは `none` です。

#### `token` モードの動作

1. 「設定を生成する」を押すと、ページ上に**管理トークン**が一度だけ表示されます
2. ユーザーはトークンを安全な場所に保存しておきます
3. 削除時にポート番号とトークンの両方を入力することで削除できます
4. トークンをなくした場合は、管理者がポート一覧の「トークン再発行」で発行し直します（旧トークンは無効になります）

管理トークンは削除モードに関係なく毎回発行され、設定変更画面でも使います（次節）。

> **注意（`none` モードの場合）:** ポート番号を知っていれば誰でも削除できます。信頼できるユーザーのみがポータルにアクセスできる環境での利用を前提としています。

---

## 設定変更画面（`manage.php`）と管理トークン

発行済みのポートは、ポート番号と管理トークンを入力すると、利用者自身が次の操作を行えます。トップ画面の上部の「設定変更画面を開く」と、発行済みのポートを入力したときのエラーからリンクしています。

| 操作 | 内容 |
|------|------|
| お名前の変更 | 発行時に入力した名前を変える |
| 公開方式の変更 | HTTP ⇔ HTTPS。鍵は変わらないため、WireGuard の設定ファイルを入れ直す必要はない |
| 転送先ポートの変更 | PC 側の待ち受けポートを変える。鍵は変わらない |
| 追加ポート | 同じトンネルで公開するほかのポートを足す・消す（後述「追加ポート」）。画面では最初は閉じている |
| クライアント設定の再取得 | 発行時と同じ `.conf` を表示・ダウンロードする |
| 削除 | 削除モードが `admin` のときは表示しない。追加ポートも一緒に消える |

- 管理トークンは削除モードに関係なく、発行時に毎回表示されます。DB にはハッシュだけを保存します（`wg_configs.delete_token` 列を使用）。
- 削除モードが `none` でも、設定変更画面の操作には管理トークンが必要です（`none` が意味するのは「トップ画面からトークンなしで削除できる」ことだけです）。
- 旧版で発行したポートには管理トークンがありません。管理者がポート一覧の「トークン発行」で発行して利用者に伝えてください。
- 公開方式・転送先ポートの変更ではピアが変わらないため、`wg-quick down/up` をせずに iptables のルールだけを入れ替えます（他のトンネルは切れません）。インターフェースが止まっているときは通常の適用になります。

### 設定の反映のしかた

| 操作 | WireGuard | iptables |
|------|-----------|----------|
| ポートの発行・削除（お試し用ポートの自動削除を含む） | `wg syncconf` で増えた・減ったピアだけを反映 | ポータルのルールを入れ直す |
| 公開方式・転送先ポートの変更、追加ポートの追加・削除 | 変更なし | ポータルのルールを入れ直す |
| 管理画面の「全ポートを再適用」 | `wg-quick down` → `up` で作り直す | 作り直す |
| インターフェースが止まっているとき | `wg-quick up` で起動 | 起動時の PostUp で作る |

- `wg syncconf` では、ほかの利用者のトンネルは切れず、最終接続の時刻も消えません。設定ファイル（`/etc/wireguard/<インターフェース>.conf`）も毎回書き直すので、VPS を再起動しても同じ状態で立ち上がります。
- `wg syncconf` は sudoers に `/usr/bin/wg syncconf *` がないと使えません。使えないときは自動で `wg-quick down` → `up` に切り替え、ログに WARN を残します。
- iptables はポータルのルールを消してから入れ直すため、その一瞬だけ、ほかのポートへの新しい接続が届かないことがあります。
- 自動適用が無効の場合、変更は保存だけされ、管理者が「全ポートを再適用」を押すまで反映されません。
- 開いたポートと管理トークンは、そのタブの `sessionStorage` にだけ保存します。再読み込みしても開いたままで、タブを閉じるか「閉じる」を押すと消えます。

---

## 追加ポート

1 本のトンネル（1 つのピア）で、主ポートのほかにもポートを公開できます。たとえば PC の Web サーバー（80）を主ポートで公開し、同じ PC のほかのサービスを追加ポートで公開する使い方です。以前は VPS で手動で DNAT ルールを足す必要がありましたが、ポータルで管理できるようになりました。

```
外部 :11090 (主ポート)   ──┐
外部 :11091 (追加ポート) ──┼─▶ WireGuard トンネル (1 本) ─▶ PC (10.0.0.2) の :80 / :8080 / :3000
外部 :11092 (追加ポート) ──┘
```

- 転送先はトンネルを張っている PC だけです（PC の先の LAN の機器へは転送しません）。プロトコルは TCP だけです。
- ポートごとに、転送先ポートと公開方式（HTTP / HTTPS）を選べます。
- ピアは増えないので、クライアントの `.conf` は変わりません。追加・削除のときは iptables（と HTTPS なら nginx）だけを入れ替えるため、ほかのトンネルは切れません。
- 利用者は設定変更画面の「追加ポート」（最初は閉じている）から足せます。数は管理画面の「追加ポートの上限」までです（既定 `5`。`0` にすると利用者は新しく足せず、今あるものの削除だけできます）。
- 追加ポートにも、新規発行と同じ制限（許可・禁止ポート、使用中ポート、予約ポート）がかかります。主ポートやほかの追加ポートと同じ番号は使えません。お試し用ポートの範囲のポートは使えません（期限はトンネルごとに決まるため）。
- 主ポートを削除すると（お試し用ポートの期限切れを含む）、追加ポートも一緒に削除されます。
- 追加ポートは DB の `wg_extra_ports` 表に保存します。

### 手動で追加した NAT ルールからの移行

ポータルの外で、トンネル内の PC 宛てに DNAT ルールを手動で足していた場合は、次の順で移します。

1. 設定変更画面（または管理画面のポート一覧）で、同じポート・転送先ポートを追加ポートとして登録する
   - 手動の DNAT ルールは LISTEN に現れないため、登録は拒否されません
2. 手動で足した DNAT（と FORWARD）ルールを削除する
   ```bash
   sudo iptables -t nat -S PREROUTING | grep -- '--dport 11091'   # 手動のルールを確かめる
   sudo iptables -t nat -D PREROUTING -i eth0 -p tcp --dport 11091 -j DNAT --to-destination 10.0.0.2:8080
   ```
   IPv6 のルールも足していた場合は、`ip6tables` で同じように削除します。
3. 外部から公開 URL を開いて確かめる

手動のルールが残っていても、同じ宛先なら動作は変わりません。ただしポータルはそのルールを消さないため、主ポートを削除したあとも転送が残ります。手動のルールが `iptables-persistent` などで保存されている場合は、保存した内容からも消してください。

---

## HTTPS 公開（nginx）

公開方式が HTTPS のポートは、DNAT の代わりに VPS の nginx が TLS を終端し、WireGuard トンネル経由で PC へ HTTP で転送します。PC 側のアプリは HTTP のままで構いません。

```
[外部ブラウザ] ── https://portal.example.com:11090 ──▶ [VPS の nginx (TLS 終端)]
                                                          │ http (WireGuard トンネル内)
                                                          ▼
                                                   [PC 10.0.0.2:80]
```

ポートごとに次のようなファイルが `nginx 設定の置き場所`（既定 `/etc/nginx/wgportal.d`）に作られます。HTTPS をやめたポートや削除したポートのファイルは消えます。

```nginx
# /etc/nginx/wgportal.d/https-11090.conf (自動生成)
server {
    listen 11090 ssl;
    listen [::]:11090 ssl;
    server_name portal.example.com;

    ssl_certificate     /etc/letsencrypt/live/portal.example.com/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/portal.example.com/privkey.pem;

    # 同じポートに http で来たら https へ移す
    error_page 497 =307 https://portal.example.com:11090$request_uri;

    client_max_body_size 1024m;

    location / {
        proxy_pass http://10.0.0.2:80;
        proxy_http_version 1.1;
        proxy_set_header Connection "";
        # Host は固定値にする (利用者が送った Host をそのまま渡さない)
        proxy_set_header Host portal.example.com:11090;
        proxy_set_header X-Forwarded-Proto https;
        proxy_set_header X-Forwarded-For $remote_addr;
        proxy_buffering off;
        proxy_request_buffering off;
        proxy_read_timeout 360s;
    }
}
```

- PC 側のアプリには `Host: <ホスト名>:<ポート>` と `X-Forwarded-Proto: https` が届きます。アプリが `X-Forwarded-Proto` を見て URL を組み立てない場合、リダイレクト先やリンクが `http://` になることがあります。利用者向けの注意は管理画面の「HTTPS の注意書き」で表示できます。
- `proxy_buffering off` のため、アプリが返すストリーミング応答はそのまま流れます。

### 反映の手順と順序

nginx への反映は「ファイルを書き込む → `nginx -t` → 失敗したら書き込み前の内容に戻す → `systemctl reload nginx`」の順で行います。内容が変わらないときは何もしません（HTTPS を使わない環境には影響しません）。

WireGuard（iptables）側との順序は、切り替えで通信が途切れないように変えています。DNAT が残っている間は、外部からの通信を DNAT が nginx より先に取るためです。

| 変更 | 順序 |
|------|------|
| HTTP → HTTPS、HTTPS での新規発行 | nginx に追加 → DNAT を外す |
| HTTPS → HTTP | DNAT を戻す → nginx から外す |

どちらかが失敗したときは、DB の設定を元に戻し、逆の順序で反映し直します。

HTTP から HTTPS に切り替えるとき、そのポートで別のサービスが待ち受けていると拒否します（使用中ポートの自動ブロックが有効な場合）。

### 手動で書いた nginx 設定からの移行

すでに手動の nginx 設定で同じポートを HTTPS 公開している場合は、次の順で移行してください。

1. 手動の設定ファイル（`/etc/nginx/conf.d/` などに置いたもの）を削除またはリネームし、`sudo nginx -t && sudo systemctl reload nginx` を実行する
   - 手動の設定が同じポートで待ち受けたままだと、使用中ポートとして切り替えが拒否されます
2. 管理画面のポート一覧（または設定変更画面）で、そのポートを HTTPS に切り替える
3. `ls /etc/nginx/wgportal.d/` に `https-<ポート>.conf` ができていることと、`https://<ホスト名>:<ポート>/` に接続できることを確認する

---

## iptables ルールの識別（`--comment wgportal`）

ポータルが生成する iptables / ip6tables ルールには、すべて `-m comment --comment wgportal` が付与されます。

```
-A PREROUTING -i ens3 -p tcp -m tcp --dport 11090 -m comment --comment wgportal -j DNAT --to-destination 10.100.10.2:80
-A FORWARD -d 10.100.10.2/32 -p tcp -m tcp --dport 80 -m comment --comment wgportal -j ACCEPT
-A POSTROUTING -o wg0 -m comment --comment wgportal -j MASQUERADE
```

残留ルールの掃除（設定生成・削除・「設定適用」「停止」ボタンのたびに実行される）は、**このコメントを持つルールだけ**を対象にします。したがって、同じサブネット宛であっても管理者が手動で追加したルールは削除されません。目印は設定 `rule_comment` で変えられます（「同じサーバーで検証用のポータルを動かす」を参照）。

```bash
# ポータルが管理しているルールだけを一覧する
sudo iptables-save | grep wgportal
sudo ip6tables-save | grep wgportal
```

> `comment` match は `xt_comment` カーネルモジュールが提供し、iptables と ip6tables で共通です。IPv6 側でも同じ書式で使用できます。

### v1.2.0 以前からの移行

v1.2.0 以前は「ルールにサブネット文字列が含まれるか」だけで削除対象を判定していたため、同じサブネット宛の手動ルールまで削除されていました。

更新後の**初回のポータル操作時に一度だけ**、旧形式（コメント無し）のルールを自動で掃除します。対象は旧バージョンが実際に出力していた形状に完全一致するルールのみ（転送先ポートが `80` 固定の DNAT / FORWARD と、WireGuard インターフェースの MASQUERADE）で、手動ルールは形状が一致しないため残ります。掃除の実行結果はアクティビティログに記録され、以後は再実行されません。

移行手順:

1. `git pull` でファイルを更新する
2. 管理画面の「全ポートを再適用」ボタンを押す（または設定を1件生成する）
   - 旧ルールが削除され、コメント付きの新ルールが投入されます
3. 手動ルールが残っていることを確認する

```bash
sudo iptables-save | grep -v wgportal   # 手動ルールが残っているか確認
sudo iptables-save | grep wgportal      # ポータル製ルールにコメントが付いているか確認
```

`/etc/wireguard/wg0.conf` の `PostUp` / `PostDown` も同じコメント付きの行に書き換わり、`-A` と `-D` で対になります。

---

## 既存 wg0 と共存する場合

`wg0` がすでに使用中の場合は、管理画面で以下を変更してください。

1. **WireGuard インターフェース名** → `wg1` や `wg10` など
2. **WireGuard ポート (UDP)** → `51821` など未使用のポート
3. ファイアウォールを開放: `sudo ufw allow [新しいポート]/udp`

---

## 同じサーバーで検証用のポータルを動かす

更新を本番に入れる前に、同じサーバーの別ディレクトリで実際の転送まで試せます。次の値を本番と分ければ、検証用ポータルの操作（設定適用・停止を含む）は本番のポートに影響しません。

| 項目 | 設定のキー | 例 | 分ける理由 |
|------|-----------|-----|-----------|
| iptables ルールの目印 | `rule_comment` | `wgportal-test` | 掃除の対象は自分の目印のルールだけ |
| WireGuard インターフェース名 | `wg_interface` | `wgtest` | 設定ファイルと `wg-quick down/up` の対象 |
| WireGuard ポート (UDP) | `wg_port` | `51821` | 待ち受けの衝突 |
| サブネット (IPv4 / IPv6) | `subnet` / `subnet_ipv6` | `10.0.99` / `fd00:99::` | 転送先アドレスの衝突 |
| nginx 設定の置き場所 | `nginx_conf_dir` | `/etc/nginx/wgportal-test.d` | HTTPS 用ファイルの管理範囲 |
| 許可ポート | `allowed_ports` | `19000-19009` | 本番で使っている公開ポートとの衝突 |

`rule_comment` は管理画面にない設定です。ブラウザで開く前に、コマンドラインから他の値と一緒に設定してください（未設定の値は管理画面で変えられます）。

```bash
git clone -b <試すブランチ> https://github.com/bee7813993/wireguard-portal.git /path/to/wireguard-portal-test
cd /path/to/wireguard-portal-test
read -rsp '管理パスワード: ' PW; echo
PW="$PW" php -r '
require "config.php";
set_setting("admin_pass", password_hash(getenv("PW"), PASSWORD_DEFAULT));
foreach ([
    "rule_comment"   => "wgportal-test",
    "wg_interface"   => "wgtest",
    "wg_port"        => "51821",
    "subnet"         => "10.0.99",
    "subnet_ipv6"    => "fd00:99::",
    "nginx_conf_dir" => "/etc/nginx/wgportal-test.d",
    "allowed_ports"  => "19000-19009",
    "auto_apply"     => "0",
] as $k => $v) set_setting($k, $v);
echo "ok\n";'
unset PW
```

そのあと:

1. `data/` が外から読めないことを確認する（`curl -I https://<ホスト>/<検証用のパス>/data/wg_portal.sqlite` が 403 か 404）
2. 管理画面で VPS の IP・NIC・HTTPS のホスト名などを本番と同じ値にし、準備ができたら自動適用を有効にする
3. `sudo ufw allow 51821/udp`、HTTPS を試すなら許可ポートの TCP も開ける
4. HTTPS を試す場合は「8. HTTPS 公開の準備」と同じ手順で検証用のディレクトリを作り、`include` 行を足す

本番の許可ポートに検証用の範囲を含めないでください。両方が同じ公開ポートに DNAT を入れると、どちらが効くかが反映の順番で変わります。

片付けるときは、検証用の管理画面で「WireGuard 停止 & iptables クリア」を押してからディレクトリを消し、`/etc/wireguard/wgtest.conf`、検証用の nginx ディレクトリと `include` 行を削除して nginx を再読み込みします。

---

## セキュリティ注意事項

- 管理画面のパスワードは初期値 `changeme` から**必ず変更**してください。
- `data/` ディレクトリへの外部アクセスは nginx 設定で遮断してください（上記設定に含まれています）。
- 本ポータルはポート番号を知っていれば誰でも設定を生成できます。信頼できるネットワーク内、または認証付きのリバースプロキシ配下での運用を推奨します。
- ユーザー削除モードが `none` の場合、ポート番号を知っていれば誰でも他人の設定も削除できます。不特定多数がアクセスできる環境では `token` または `admin` モードを選択してください。
- 発行済みのポートはトップ画面から作り直せません（他人に鍵と管理トークンを作り直されないようにするため）。作り直す場合は管理者が削除してから発行し直してください。
- HTTPS 公開では www-data が nginx の設定ディレクトリに書き込めます。www-data は以前から WireGuard 設定の `PostUp` で root 権限のコマンドを書ける（sudoers の `tee /etc/wireguard/*` と `wg-quick up`）ため、権限の範囲は広がりませんが、ポータルのファイルと `data/` の保護は引き続き重要です。nginx 設定に埋め込む値（ホスト名・証明書のパス）は使える文字を絞って検査しています。
- 本番環境では HTTPS を必ず使用してください（秘密鍵がネットワークを流れます）。
- 使用中ポートの自動ブロックが有効な場合、生成時のエラーメッセージから「そのポートでサービスが動作している」ことが利用者に分かります（外部からのポートスキャンでも判別できる情報です）。ループバック専用の内部サービスはチェック対象外のため、エラーから存在が漏れることはありません。ポートの存在自体を利用者に知らせたくない場合は、許可ポートリストで利用範囲を絞ることを推奨します。

---

## トンネルの MTU

WireGuard の既定の MTU は `1420` で、回線の MTU が `1500` のときに合わせた値です。PPPoE（MTU `1454`）など MTU の小さい回線に PC があると、トンネルを通るパケットのうち大きいものが回線の上限を超え、エラーも返らないまま捨てられます。

このとき次のような症状になり、アプリの不具合と見分けにくくなります。

- 小さい通信（一覧や検索など、URL の短い画面）は普通に動く
- 長い URL のページ（日本語のファイル名を含むリンクなど）や大きいフォーム送信だけが、読み込み中のまま止まる
- PC 上で `localhost` から開くと問題ない
- HTTP 公開でも HTTPS 公開でも起きる

そのため、ポータルは発行する `.conf` に `MTU = 1360` を書きます（管理画面の「発行する設定の MTU」で変更・無効化できる）。クライアント側の MTU を下げると、PC が相手に伝える TCP の MSS も下がるため、PC への通信も PC からの通信もその大きさに収まります。

**確認のしかた**: VPS から PC のトンネル内アドレスへ、分割禁止の ping でサイズを変えて送ると、通る上限が分かります。

```bash
# -s はデータ部分の大きさ。IP パケットは +28 バイト
ping -c 2 -M do -s 1364 10.0.0.2   # 1392 バイト
ping -c 2 -M do -s 1392 10.0.0.2   # 1420 バイト
```

通る上限が 1420 より小さければ、その回線では MTU を下げる必要があります。

**発行済みのポート**: 既存の利用者には、設定変更画面の「設定を表示する」で `.conf` を取り直してもらうか、WireGuard for Windows でトンネルの「編集」を開き、`[Interface]` に `MTU = 1360` を 1 行足してもらいます（鍵は変わらないので、どちらでも VPS 側の作業は不要）。

---

## エンドユーザー向けガイド

利用者への案内は `docs/利用ガイド.md` を GitHub Wiki にコピーして使用してください。

---

## 更新履歴

### v1.9.0 — 追加ポート

**追加**
- 1 本のトンネルで複数のポートを公開できる「追加ポート」を追加した（「追加ポート」）。転送先は同じ PC の別のポートで、ポートごとに HTTP / HTTPS を選べる。ピアは増えないので `.conf` は変わらず、追加・削除でほかのトンネルは切れない
- 設定変更画面に「追加ポート」の欄を追加した（最初は閉じている）。利用者が自分で足す・消すことができる
- 管理画面のポート一覧で、追加ポートの表示・追加・削除ができるようにした
- 管理画面のポート制限に「追加ポートの上限」を追加した（既定 `5`）

**変更**
- 新規発行と追加ポートで、ほかのトンネルが使っているポート（主ポート・追加ポート）を使えないようにした
- 主ポートを削除すると、追加ポートも一緒に削除する
- 同じ PC の同じ転送先ポートへの FORWARD ルールは 1 つにまとめる

**備考**
- DB に `wg_extra_ports` 表が増える（初めて開いたときに自動で作る）。sudoers と nginx の設定の変更は不要

---

### v1.8.0 — 発行する設定に MTU を入れる

**変更**
- 発行する `.conf` の `[Interface]` に `MTU = 1360` を書くようにした。PPPoE など MTU の小さい回線で、長い URL のリクエストなど大きい通信だけが届かなくなる問題を防ぐ（「トンネルの MTU」）
- 管理画面のシステム設定に「発行する設定の MTU」を追加した（`1280`〜`1420`、空欄なら `MTU` 行を出さない）。既存の環境でも、更新後に初めて開いたときに既定値 `1360` が入る
- 設定変更画面の「設定を表示する」で取り直した `.conf` にも反映される。鍵は変わらないので、VPS 側の作業は要らない

---

### v1.7.1 — 管理画面のポート一覧の幅

**修正**
- v1.6.0 で「登録日」列を足したことで、ポート一覧が管理画面の幅に収まらず横にはみ出していたのを直した
  - 登録日・最終更新を日付と時刻の 2 行にし、お試し用の「削除予定」も 2 行にした
  - 1 日以上前の最終接続を「N 日前」（30 日以上前は日付だけ）で表示する
  - 長いお名前は省略して表示する（マウスを乗せると全体が出る）
  - 管理画面の幅を 860px から 960px に広げた

---

### v1.7.0 — ピアの増減でトンネルを切らない / 最終接続の保存

**変更**
- ポートの発行・削除を `wg syncconf` で反映するようにした。`wg-quick down/up` をしないので、ほかの利用者のトンネルが切れず、最終接続の時刻も消えない。sudoers に `/usr/bin/wg syncconf *` が必要で、ない場合は従来どおり `wg-quick down/up` で反映する
- 最終接続の時刻を DB にも保存するようにした（`wg_configs.last_handshake` を追加）。「全ポートを再適用」や VPS の再起動のあとも、前回の時刻を表示する
- 「未接続」は「登録してから一度も接続していない」の意味になった
- WireGuard の状態を取得できないときも、記録した時刻があれば表示する（「接続中」にはしない）

**備考**
- sudoers に 1 行の追加が必要（インストール手順「5. sudo 権限の設定」）。追加しなくても動作は変わらない

---

### v1.6.0 — ポート一覧の並べ替え / お試し用ポート

**新機能**
- **ポート一覧の並べ替え**: 管理画面のポート一覧を、列の見出しのクリックで並べ替えられるようにした。並び順はブラウザに保存する
- **お試し用ポート**: 管理画面で指定した範囲のポートを、登録から指定の時間で自動削除する（`wg_configs.expires_at` を追加）。画面を開いたときに削除するほか、cron 用の `purge_expired.php` を追加

**変更**
- 管理画面のポート一覧に「登録日」列を追加した。表示件数の上限（100 件）をなくした
- 管理画面と設定変更画面の日時を、UTC ではなく PHP のタイムゾーンで表示するようにした

**備考**
- 既存のポートは期限なしのまま移行される。お試し用ポートを使わない場合、設定の変更は不要

---

### v1.5.0 — 登録者名 / HTTPS ホスト名の省略

**新機能**
- **お名前**: 発行時に名前の入力を必須にし（40 文字まで）、管理画面のポート一覧に表示する（`wg_configs.owner_name` を追加）。設定変更画面と管理画面から変更できる。利用者向けの画面には表示しない

**変更**
- 「HTTPS のホスト名」を空欄にすると、VPS のアドレスがホスト名のときはそれを使う
- HTTPS を選べるのは、ホスト名が決まっていて nginx 設定の置き場所（ディレクトリ）があるときだけにした。HTTPS を使わない環境で、VPS のアドレスがホスト名でも選べるようにならない
- 管理画面の「VPS グローバル IP」を「VPS のアドレス (IP またはホスト名)」に改称
- 設定変更画面を再読み込みしても開いたままにした（そのタブの間だけポートとトークンを覚える）。「↻ 最新の状態にする」「閉じる」ボタンを追加
- 管理画面のポート一覧と設定変更画面に「最終接続」（WireGuard の最終ハンドシェイク）を追加。sudoers の既存の `wg show *` で取得するため、設定の変更は不要
- ポート一覧の公開鍵の列をやめ、ポート番号のツールチップに表示する

**備考**
- 既存のポートの名前は空のまま移行される。管理画面のポート一覧で入力できる

---

### v1.4.0 — HTTPS 公開 / 設定変更画面

**新機能**
- **公開方式の選択**: ポートごとに HTTP（DNAT）と HTTPS（nginx で TLS を終端）を選べるように（`wg_configs.proxy_mode` を追加）。新規発行時の既定値は管理画面で設定できる
- **設定変更画面（`manage.php`）**: ポート番号と管理トークンで、公開方式・転送先ポートの変更、クライアント設定の再取得、削除ができる。鍵は作り直さない
- **管理トークン**: 削除モードに関係なく発行時に毎回表示する（旧「削除トークン」と同じもの）。管理画面のポート一覧から発行・再発行できる
- 管理画面のポート一覧から、トークンなしで公開方式を切り替えられる
- 公開方式・転送先ポートの変更は iptables のルールだけを入れ替え、`wg-quick down/up` をしない（他のトンネルが切れない）

**変更**
- 発行済みのポートをトップ画面から作り直せないようにした（設定変更画面を案内する）
- 「IPv6 対応で全ポートを再適用」ボタンを「全ポートを再適用」に改称し、nginx 設定も反映するようにした
- 利用者向け画面のスタイルを `portal.css` に分けた
- iptables ルールの目印を設定 `rule_comment` で変えられるようにした（同じサーバーで検証用のポータルを動かすため）
- 管理画面に「お知らせ」を追加し、「HTTPS の注意書き」とともに複数行で書けるようにした
- 管理ログインを設置ディレクトリごとに分けた（同じドメインの別のポータルとログイン状態を共有しない）。更新後に一度ログインし直しが必要

**備考**
- 既存のポートはすべて HTTP（DNAT）のまま移行される。HTTPS を使わない場合、sudoers と nginx の変更は不要
- HTTPS を使う場合は、インストール手順「8. HTTPS 公開の準備」を行う

---

### v1.3.0 (2026-08-05) — 手動 iptables ルールの保護 / 転送先ポートの設定

**修正**
- **手動 iptables ルールが消える問題を修正**: 残留ルールの掃除がサブネット文字列一致で判定していたため、同じサブネット宛の手動ルールまで削除されていた。ポータル製ルールに `-m comment --comment wgportal` を付与し、掃除はこのコメントを持つルールだけを対象にするよう変更（IPv4 / IPv6 の PREROUTING / FORWARD / POSTROUTING すべて）
- 旧形式（コメント無し）のルールは、更新後の初回操作時に一度だけ自動で掃除される（対象は旧バージョンが出力していた形状に完全一致するルールのみ）
- 削除コマンドを組み立てる際、`iptables -S` の出力をシェルへ素通しせずトークン単位でエスケープするよう変更

**新機能**
- **転送先ポートの設定**: DNAT の宛先ポートが `80` 固定だったのを設定可能に（`wg_configs.dest_port` を追加）。トップ画面のフォームでポートごとに指定でき、既定値は管理画面から変更できる

**備考**
- sudoers の変更は不要（`-D` / `-A` 行のワイルドカードが追加引数を許容する）
- 既存レコードの `dest_port` は `80` として移行される

---

### v1.2.0 (2026-07-24) — ポート制限

**新機能**
- **使用中ポートの自動ブロック**: サーバー上で LISTEN 中の TCP ポート（SSH・Web サーバー等）への設定生成を拒否。既存サービスのポートを DNAT が乗っ取り、アクセス不能になる事故を防止（デフォルト有効）。ループバック専用のサービスは対象外
- **禁止ポート / 許可ポートリスト**: 管理画面からカンマ区切り・範囲指定（例: `2222, 8000-8100`）で設定生成可能なポートを制限可能
- **予約ポートの保護**: WireGuard ポート（`wg_port`）とポータル自身のポートへの設定生成を拒否
- 管理画面に現在 LISTEN 中の TCP ポート一覧を参考表示

**備考**
- ポート制限は**新規ポートの発行時のみ**適用。発行済みポートの再発行（設定更新・トークン再発行）と削除は制限されない
- `ss` / `netstat` / PHP の `exec` が使えない環境では使用中ポートチェックはスキップされる（ログに WARN を記録）
- 管理画面の設定フォームに保存マーカーを追加し、フォーム以外の POST（ログインフォームの再送信等）が設定を書き換えないよう修正

---

### v1.1.0 (2026-05-29) — IPv6 対応

**新機能**
- **IPv6 サポート**: IPv4・IPv6 の両方のポート転送に対応
  - WireGuard に IPv6 アドレス（ULA: `fd00::/64` など）を割り当て可能
  - iptables と ip6tables を並行実装し、IPv4・IPv6 トラフィックを同時処理
  - 既存の IPv4 ルールには影響なし

- **管理画面の拡張**:
  - IPv6 サブネット設定フィールド追加
  - 「IPv6 対応で全ポートを再適用」ボタン（既存ポートを一括 IPv6 対応化）
  - ポート一覧に「設定を表示」ボタン（クライアント設定をモーダルで確認）
  - 事前確認コマンドを折りたたみで表示

- **セットアップ自動化**:
  - セットアップコマンドに IPv6 フォワーディング・ip6table_nat モジュール設定を追加

**修正**
- admin.php の JSON レスポンス生成を PHP ブロックの最初に移動（HTML 出力前に JSON を返すよう修正）
- sudo 権限設定に ip6tables 関連コマンドを追加

**詳細**
- [IPv6 実装コミット](https://github.com/bee7813993/wireguard-portal/commit/8cab606)
- [管理画面 UI 追加](https://github.com/bee7813993/wireguard-portal/commit/4142bf5)
- [セットアップ情報追加](https://github.com/bee7813993/wireguard-portal/commit/db6cc1a)

---

### v1.0.0 (初版)

- WireGuard ポート転送ポータル（IPv4 のみ）
- 管理画面・ユーザーポータル
- iptables DNAT / FORWARD / MASQUERADE 自動化
- SQLite ベースの設定管理

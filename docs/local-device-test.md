# iPhone 実機でのローカル Web Push 確認

この手順では、Mac 上で動かす p-gar に iPhone から HTTPS で接続し、ホーム画面に追加した PWA で Web Push を受信します。実際の iPhone、Tailscale、Apple Push Notification service を使った動作確認は、この手順書の作成時点では行っていません。

## 前提

- iPhone は iOS 16.4 以上です。
- iPhone の Safari で対象サイトを開き、ホーム画面に追加した PWA から購読します。Safari のタブだけでは購読できません。
- 公開されるオリジンは、信頼された証明書の HTTPS です。
- Mac と iPhone は同じネットワークにいる必要はありません。Mac がインターネットへ接続でき、Apple の push サービスへ送る外向き TCP 443 が通る必要があります。
- フロントエンドの API クライアントは `VITE_API_BASE_URL` を参照し、空文字なら同一オリジンを使う変更が必要です。別担当の変更がこのブランチに取り込まれていることを確認してください。現状の `http://localhost` 固定のままでは iPhone から API に接続できません。

## 推奨構成: Tailscale Serve

Mac と iPhone の両方に Tailscale をインストールし、同じ tailnet にサインインします。tailnet の MagicDNS と HTTPS 証明書を有効にし、Mac の `https://<mac名>.<tailnet>.ts.net` をこの端末用の URL として使います。

| 公開パス | Mac 内の転送先 |
| --- | --- |
| `/api` | `http://127.0.0.1:8000` |
| `/sanctum` | `http://127.0.0.1:8000` |
| `/` | `http://127.0.0.1:4173`（Vite の build 結果を `vite preview` で配信） |

Vite の開発サーバーは HMR の WebSocket と service worker の挙動が実機配信に適さないため使いません。上記のパス振り分けを Tailscale Serve に設定します。

```sh
tailscale version
tailscale serve --help
```

この手順書の作成環境には Tailscale CLI がなく、パス指定の正確な書式と停止方法を実際のバージョンで確認できませんでした。未確認の構文は記載しません。利用する Mac で `tailscale serve --help` を確認し、そのバージョンが示す方法で表の3経路を設定してください。表示される HTTPS URL が上記の端末用 URL と一致することも確認します。停止時も同じ help に記載された停止方法を使ってください。

## 代替案

- **Cloudflare Tunnel の quick tunnel**: 一時 URL で素早く試せますが、起動のたびに URL が変わります。URL が変わると購読とホーム画面のアプリを作り直す必要があります。
- **mkcert**: iPhone に CA 証明書をインストールし、証明書を完全に信頼する設定が必要です。ローカル CA の設定後も PWA の Push が通らない例があるため、この手順では推奨しません。

## サーバーと環境の準備

以下はリポジトリのルートから実行します。まずバックエンドのローカル環境ファイルを用意し、表の値を実際の tailnet ホスト名に合わせて設定します。`backend/.env.example` は編集しません。

```sh
cp backend/.env.example backend/.env
chmod 600 backend/.env
```

`backend/.env` で少なくとも次を設定します。`orchid:seed-push-demo` は `APP_ENV=local` のときだけ動くため、ローカル確認では `APP_ENV=local` にします。この実機確認では Gemini を使わないため、`ORCHID_*_GEMINI_API_KEY` は設定しません。

```dotenv
APP_URL=https://<mac名>.<tailnet>.ts.net
APP_ENV=local
SANCTUM_STATEFUL_DOMAINS=<mac名>.<tailnet>.ts.net
TRUSTED_PROXIES=127.0.0.1
```

VAPID キーを生成します。`WEB_PUSH_SUBJECT` は `mailto:` で始まる連絡先に置き換えてください。スクリプトは既に値のある Push 設定を上書きせず停止します。鍵の値をターミナルへ表示しません。

```sh
WEB_PUSH_SUBJECT=mailto:you@example.com scripts/local-device/generate-vapid.sh
```

データベースは `backend/.env.example` に合わせた SQLite、または既存の Docker MySQL を使います。SQLite の場合は `backend/.env` の `DB_CONNECTION=sqlite` を維持し、Laravel が示す database ファイルを用意してからマイグレーションします。MySQL を使う場合は、ホストから到達できる DB 接続値を `backend/.env` に設定します。

```sh
cd backend
touch database/database.sqlite
php artisan key:generate
php artisan migrate
cd ..
```

`orchid:seed-push-demo` は `--email`、`--password`、`--hold-ai`、`--clean` を受け付けます。`--email` の既定値は `demo@example.test` です。新規アカウントを作る場合だけ `--password` を指定します。新規作成時に `--password` を省略すると乱数パスワードが一度だけ表示されるので、安全な場所に控えてください。既存アカウントのパスワードは変更されません。アカウントを用意して iPhone でログインするため、サーバー起動前に一度 seed します。

```sh
cd backend
php artisan orchid:seed-push-demo --email=<通知先アカウント> --hold-ai
cd ..
```

実機確認では Gemini の API キーを設定しません。デモデータを消すときは、同じメールアドレスを指定して `php artisan orchid:seed-push-demo --email=<通知先アカウント> --clean` を実行します。

## ビルドと起動

API クライアントの変更が取り込まれたことを確認し、空の `VITE_API_BASE_URL` でフロントエンドをビルドします。

```sh
cd frontend
VITE_API_BASE_URL= npm run build
cd ..
```

次に補助スクリプトで API、キューワーカー、build 済みフロントエンドを起動します。scheduler は既定では起動しません。API とフロントエンドはデフォルトで loopback のみで待ち受けます。

```sh
scripts/local-device/start.sh start
```

Tailscale Serve 側で前述のパスを設定したら、Safari で `https://<mac名>.<tailnet>.ts.net` を開きます。補助スクリプトは `/up` と public-key API の経路を確認します。

```sh
scripts/local-device/check.sh https://<mac名>.<tailnet>.ts.net
```

`/api/orchid/push/public-key` はログインが必要です。資格情報を渡さない場合は、`/up` の 200 と public-key API の 401（認証付き経路に到達したこと）を確認します。デモアカウントで API の 200 まで確かめる場合は、パスワードを画面や curl の引数に出さずに入力してから実行します。

```sh
read -r -p 'Demo email: ' LOCAL_DEVICE_EMAIL
read -r -s -p 'Demo password: ' LOCAL_DEVICE_PASSWORD
printf '\n'
export LOCAL_DEVICE_EMAIL LOCAL_DEVICE_PASSWORD
scripts/local-device/check.sh https://<mac名>.<tailnet>.ts.net
unset LOCAL_DEVICE_EMAIL LOCAL_DEVICE_PASSWORD
```

## iPhone で購読して送信する

1. iPhone の Safari で `https://<mac名>.<tailnet>.ts.net` を開きます。
2. 共有メニューから「ホーム画面に追加」を選びます。
3. Safari のタブを閉じ、ホーム画面のアイコンからアプリを開きます。
4. アプリ内で Push を購読し、通知の許可を求められたら許可します。
5. アプリが返した購読 ID を確認し、固定文の即時テストを送ります。

```sh
cd backend
php artisan orchid:test-push <購読ID>
```

### 段階1: デモ予報を使った即時確認

誤ったデモ予報が実予報で上書きされないよう、この確認では `--with-scheduler` を付けません。iPhone の購読後、同じアカウントで seed し直し、その直後に手動 dispatch を1回実行します。すぐ通知を確認する場合は 07:00–21:59 JST に行ってください。夜間は `deliver_after` が翌朝 07:00 になることがあります。その場合は scheduler を起動せず、指定時刻以降に手動 dispatch を実行します。

```sh
cd backend
php artisan orchid:seed-push-demo --email=<通知先アカウント> --hold-ai
php artisan orchid:dispatch-push-alerts
cd ..
```

確認時は `push_alert_windows` に `kind=cold` の危険窓ができ、対応する `push_deliveries` の行が `sent` になることと、iPhone に通知が届くことを見ます。`start.sh start` がキューワーカーを起動済みです。固定文の即時テストはこのデモ予報の確認とは別に使えます。

### 段階2（任意）: 実予報で通常運転を確認

実際の天気予報を使う場合だけ scheduler を追加します。scheduler が `orchid:fetch-site-weather` を実行するとデモの偽予報は実予報に上書きされます。実予報に寒波がなければ、デモ由来の寒波窓が出ないのが正常です。

```sh
scripts/local-device/start.sh start --with-scheduler
```

`start.sh stop` は scheduler を付けて起動した場合も含め、PID ファイルに記録された各サービスを停止します。

## トラブルシューティング

- **購読が作られない**: Safari のタブではなくホーム画面のアイコンから開いたか、iOS 16.4 以上か、HTTPS 証明書が信頼されているかを確認します。通知権限も確認してください。
- **通知が届かない**: `WEB_PUSH_PUBLIC_KEY`、`WEB_PUSH_PRIVATE_KEY`、`WEB_PUSH_SUBJECT` が `backend/.env` に設定されているか、キューワーカーが動作しているかを確認します。Mac から Apple の push サービスへ外向き TCP 443 で接続できる必要があります。
- **HTTP 410**: Push サービスが購読 endpoint を無効として返した状態です。古い購読を解除して、ホーム画面のアプリから再度購読します。
- **HTTPS または証明書エラー**: MagicDNS と Tailscale HTTPS 証明書が有効か、Safari で開いたホスト名が証明書の対象と一致するかを確認します。
- **Host の偽装防御で弾かれる**: `TRUSTED_PROXIES` は直近のローカルプロキシ `127.0.0.1` のみにします。`*` を指定せず、転送先が `X-Forwarded-Host` を不必要に変更していないかを確認します。

## 後片付け

1. デモデータを消す場合は、seed 時と同じメールアドレスを指定して `php artisan orchid:seed-push-demo --email=<通知先アカウント> --clean` を実行します。
2. `scripts/local-device/start.sh stop` でローカルの API、worker、scheduler、preview を停止します。
3. Tailscale Serve は利用したバージョンの `tailscale serve --help` に記載された停止方法で停止します。停止の正確な構文は本書の作成環境では確認できていません。

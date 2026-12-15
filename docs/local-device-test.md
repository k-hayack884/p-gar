# iPhone 実機でのローカル Web Push 確認

この手順では、Mac 上で動かす p-gar に iPhone から HTTPS で接続し、ホーム画面に追加した PWA で Web Push を受信します。実際の iPhone、Tailscale、Apple Push Notification service を使った動作確認は、この手順書の作成時点では行っていません。

## 前提

- iPhone は iOS 16.4 以上です。
- iPhone の Safari で対象サイトを開き、ホーム画面に追加した PWA から購読します。Safari のタブだけでは購読できません。
- 公開されるオリジンは、信頼された証明書の HTTPS です。
- Mac と iPhone は同じネットワークにいる必要はありません。Mac がインターネットへ接続でき、Apple の push サービスへ送る外向き TCP 443 が通る必要があります。
- フロントエンドの API クライアントは `VITE_API_BASE_URL` を参照します。空文字なら同一オリジンを使います。`frontend/.env.example` を `frontend/.env` にコピーした場合も、この値は空のままなので同一オリジンになります。

## 推奨構成: Tailscale Serve

Mac と iPhone の両方に Tailscale をインストールし、同じ tailnet にサインインします。tailnet の MagicDNS と HTTPS 証明書を有効にし、Mac の `https://<mac名>.<tailnet>.ts.net` をこの端末用の URL として使います。

| 公開パス | Mac 内の転送先 |
| --- | --- |
| `/api` | `http://127.0.0.1:8000` |
| `/sanctum` | `http://127.0.0.1:8000` |
| `/` | `http://127.0.0.1:4173`（Vite の build 結果を `vite preview` で配信） |

`/api/auth/me` は API 側の認証必須ルートです。未ログインなら HTTP 401 を返すため、`check.sh` は API に到達したことをこの応答で確認します。Vite の開発サーバーは HMR の WebSocket と service worker の挙動が実機配信に適さないため使いません。Vite preview は `.ts.net` の Host を許可し、それ以外の未許可 Host は引き続き拒否します。

```sh
tailscale version
tailscale serve --help
```

この手順書の作成環境には Tailscale CLI がなく、パス指定の正確な書式と停止方法を実際のバージョンで確認できませんでした。未確認の構文は記載しません。利用する Mac で `tailscale serve --help` を確認し、そのバージョンが示す方法で表の3経路を設定してください。表示される HTTPS URL が上記の端末用 URL と一致することも確認します。停止時も同じ help に記載された停止方法を使ってください。

## 代替案

- **Cloudflare Tunnel の quick tunnel**: 一時 URL で素早く試せますが、起動のたびに URL が変わります。URL が変わると購読とホーム画面のアプリを作り直す必要があります。
- **mkcert**: iPhone に CA 証明書をインストールし、証明書を完全に信頼する設定が必要です。ローカル CA の設定後も PWA の Push が通らない例があるため、この手順では推奨しません。

## サーバーと環境の準備

以下はリポジトリのルートから実行します。既存の `backend/.env` がある場合は、最初にタイムスタンプ付きの `backend/.env.bak-local-device.*` へ属性を保ってコピーします。この手順では `DB_CONNECTION`、`DB_HOST`、`DB_PORT`、`DB_DATABASE`、`DB_USERNAME`、`DB_PASSWORD` と、後で明示する `APP_URL` などの必要な行だけを書き換えます。他の行と既存の秘密は変更しません。ファイルがない場合だけ雛形から作成します。`backend/.env.example` は編集しません。

```sh
prepare_local_device_env() {
  if [ -e backend/.env ]; then
    backup="backend/.env.bak-local-device.$(date +%Y%m%d%H%M%S)"
    suffix=1
    while [ -e "$backup" ] && [ "$suffix" -le 99 ]; do
      backup="backend/.env.bak-local-device.$(date +%Y%m%d%H%M%S).$suffix"
      suffix=$((suffix + 1))
    done
    if [ -e "$backup" ]; then
      printf '%s\n' 'Could not choose a unique backup path; stop setup before changing backend/.env.' >&2
      return 1
    fi
    if ! cp -p backend/.env "$backup"; then
      printf '%s\n' 'Could not back up backend/.env; stop setup before changing it.' >&2
      return 1
    fi
    printf 'Using existing backend/.env; backup created at %s. Only the listed local-device settings will be updated.\n' "$backup"
  else
    if ! cp backend/.env.example backend/.env || ! chmod 600 backend/.env; then
      printf '%s\n' 'Could not create backend/.env; stop setup.' >&2
      return 1
    fi
    printf '%s\n' 'Created backend/.env from backend/.env.example.'
  fi
}
prepare_local_device_env || printf '%s\n' 'Setup is paused; resolve the message above before continuing.' >&2
```

この手順では Docker の MySQL 8.4 を既定の DB とします。SQLite は購読が失効したときの処理が止まるため非推奨です。root パスワードをコマンドやシェル履歴へ書かず、ランダム生成した値を環境変数で Docker に渡します。公開ポートは空いている loopback のポートを Docker に割り当てさせます。

```sh
MYSQL_ROOT_PASSWORD="$(openssl rand -base64 32)"
export MYSQL_ROOT_PASSWORD
MYSQL_CONTAINER="p-gar-local-device-mysql-$(date +%s)"
docker run --detach --name "$MYSQL_CONTAINER" \
  --publish 127.0.0.1::3306 \
  --env MYSQL_ROOT_PASSWORD \
  --env MYSQL_DATABASE=p_gar_local_device \
  mysql:8.4
MYSQL_PORT="$(docker port "$MYSQL_CONTAINER" 3306/tcp | sed 's/.*://')"
export MYSQL_PORT

wait_for_mysql() {
  local attempt
  for ((attempt = 1; attempt <= 60; attempt++)); do
    if docker exec "$MYSQL_CONTAINER" mysqladmin ping --silent >/dev/null 2>&1; then
      printf 'MySQL is ready (attempt %s).\n' "$attempt"
      return 0
    fi
    sleep 1
  done
  printf '%s\n' 'MySQL did not become ready within 60 seconds; stop setup before running migrations.' >&2
  return 1
}
wait_for_mysql || printf '%s\n' 'Setup is paused; resolve the message above before continuing.' >&2
```

次の処理で接続項目を `backend/.env` に設定します。パスワードは Python プロセスの環境変数から読み込み、画面に出しません。MySQL の起動を待ってからマイグレーションします。確認が終わったら `docker stop "$MYSQL_CONTAINER"` で停止します。

```sh
python3 - <<'PY'
import os
from pathlib import Path

path = Path('backend/.env')
lines = path.read_text().splitlines()
values = {
    'DB_CONNECTION': 'mysql',
    'DB_HOST': '127.0.0.1',
    'DB_PORT': os.environ['MYSQL_PORT'],
    'DB_DATABASE': 'p_gar_local_device',
    'DB_USERNAME': 'root',
    'DB_PASSWORD': os.environ['MYSQL_ROOT_PASSWORD'],
}
for key, value in values.items():
    matching = [i for i, line in enumerate(lines) if line.startswith(f'{key}=')]
    if matching:
        lines[matching[0]] = f'{key}={value}'
        for index in reversed(matching[1:]):
            del lines[index]
    else:
        lines.append(f'{key}={value}')
path.write_text('\n'.join(lines) + '\n')
PY
```

実機の HTTPS セッションには Secure cookie を使います。`backend/.env` に以下を設定します。`APP_URL` と `SANCTUM_STATEFUL_DOMAINS` は実際の tailnet ホストに置き換えます。

```dotenv
APP_URL=https://<mac名>.<tailnet>.ts.net
APP_ENV=local
SANCTUM_STATEFUL_DOMAINS=<mac名>.<tailnet>.ts.net
TRUSTED_PROXIES=127.0.0.1
SESSION_SECURE_COOKIE=true
```

VAPID キーを生成します。`WEB_PUSH_SUBJECT` は `mailto:` で始まる連絡先に置き換えてください。スクリプトは既に値のある Push 設定を上書きせず停止します。鍵の値をターミナルへ表示しません。

```sh
WEB_PUSH_SUBJECT=mailto:you@example.com scripts/local-device/generate-vapid.sh
```

```sh
cd backend
php artisan key:generate
php artisan migrate
cd ..
```

`orchid:seed-push-demo` は `--email`、`--password`、`--hold-ai`、`--clean` を受け付けます。`--email` の既定値は `demo@example.test` です。`--password` はシェル履歴に残るため省略してください。新規作成時に省略すると乱数パスワードが一度だけ表示されるので、安全な場所に控えてください。既存アカウントのパスワードは変更されません。`--hold-ai` は seed 直後に AI なしで予報窓が1つ出ることを確かめるための指定です。dispatch が AI を使わないようにする条件は API キー未設定です。

```sh
cd backend
php artisan orchid:seed-push-demo --email=<通知先アカウント> --hold-ai
cd ..
```

実機確認では Gemini の API キーを設定しません。デモデータを消すときは、同じメールアドレスを指定して `php artisan orchid:seed-push-demo --email=<通知先アカウント> --clean` を実行します。

## ビルドと起動

空の `VITE_API_BASE_URL` でフロントエンドをビルドします。`frontend/.env.example` を `.env` にコピーした場合も既定値は空なので、API と Sanctum の相対 URL が同一オリジンへ向きます。

```sh
cd frontend
VITE_API_BASE_URL= npm run build
cd ..
```

次に補助スクリプトで API、キューワーカー、build 済みフロントエンドを起動します。API と preview を新規起動するときだけ、それぞれのポートが空いていることを確認します。PID ファイルとプロセスが一致する自分のサービスは起動済みとして扱うため、段階1のサービスを動かしたまま段階2を実行できます。他の listener がポートを使用中なら起動を止めます。API は 8000 に固定し、scheduler は既定では起動しません。

```sh
scripts/local-device/start.sh start
```

Tailscale Serve 側で前述のパスを設定したら、Safari で `https://<mac名>.<tailnet>.ts.net` を開きます。補助スクリプトは API 側の `/api/auth/me` が未認証で 401 を返すことと、public-key が未認証で 401 を返すことを確認します。public-key が未認証で 200 を返した場合は認証が効いていないため FAIL です。

```sh
scripts/local-device/check.sh https://<mac名>.<tailnet>.ts.net
```

デモアカウントでログイン後の API 200 まで確かめる場合は、パスワードを画面や curl の引数に出さずに入力します。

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
4. デモアカウントでログインし、「通知設定」（`/settings/notifications`）を開いて「購読する」を選び、通知を許可します。
5. 購読 ID はアプリに表示されず、ブラウザーの `localStorage` に保存されます。DB から最新の購読 ID だけを取得し、固定文の即時テストを送ります。endpoint と鍵は表示しません。

```sh
cd backend
php artisan tinker --execute='dump(DB::table("push_subscriptions")->orderByDesc("id")->value("id"));'
php artisan orchid:test-push <購読ID>
```

### 段階1: デモ予報を使った即時確認

誤ったデモ予報が実予報で上書きされないよう、この確認では `--with-scheduler` を付けません。iPhone の購読後、同じアカウントで seed し直し、その直後に手動 dispatch を1回実行します。すぐ通知を確認する場合は 07:00〜21:59 JST に行ってください。22:00〜06:59 に seed した場合は、07:00 以降にもう一度 seed してから dispatch します。07:00 には予報が3時間を超えて古くなり `forecast_stale` で届かないためです。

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

段階1のサービスを止めずに実行すると、起動済みサービスを維持したまま scheduler が追加されます。先に `start.sh stop` してから同じコマンドを実行しても構いません。

`start.sh stop` は scheduler を付けて起動した場合も含め、PID ファイルに記録された各サービスを停止します。

## トラブルシューティング

`scripts/local-device/test-contract.sh` は設定と手順の文字列を確認し、`start.sh` の PID・ポート判定と `check.sh` の HTTP 判定を stub で確認する契約チェックです。実サービスの起動までは検証しないため、起動確認はこの手順の手動確認で行います。

- **購読が作られない**: Safari のタブではなくホーム画面のアイコンから開いたか、iOS 16.4 以上か、HTTPS 証明書が信頼されているかを確認します。通知権限も確認してください。
- **通知が届かない**: `WEB_PUSH_PUBLIC_KEY`、`WEB_PUSH_PRIVATE_KEY`、`WEB_PUSH_SUBJECT` が `backend/.env` に設定されているか、キューワーカーが動作しているかを確認します。Mac から Apple の push サービスへ外向き TCP 443 で接続できる必要があります。
- **HTTP 410**: Push サービスが購読 endpoint を無効として返した状態です。古い購読を解除して、ホーム画面のアプリから再度購読します。
- **HTTPS または証明書エラー**: MagicDNS と Tailscale HTTPS 証明書が有効か、Safari で開いたホスト名が証明書の対象と一致するかを確認します。
- **Host の偽装防御で弾かれる**: `TRUSTED_PROXIES` は直近のローカルプロキシ `127.0.0.1` のみにします。`*` を指定せず、転送先が `X-Forwarded-Host` を不必要に変更していないかを確認します。

## 後片付け

1. デモデータを消す場合は、seed 時と同じメールアドレスを指定して `php artisan orchid:seed-push-demo --email=<通知先アカウント> --clean` を実行します。
2. `scripts/local-device/start.sh stop` でローカルの API、worker、scheduler、preview を停止します。
3. MySQL コンテナは `docker stop "$MYSQL_CONTAINER"` で停止します。
4. Tailscale Serve は利用したバージョンの `tailscale serve --help` に記載された停止方法で停止します。停止の正確な構文は本書の作成環境では確認できていません。

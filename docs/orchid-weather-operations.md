# 洋蘭モードの天気予報取得

座標が設定され、洋蘭の置き場がある拠点の時間別予報を毎時取得する。Laravel スケジューラは `orchid:fetch-site-weather` を毎時 0 分に起動する。

## cron に登録する

アプリを実行するサービスユーザーの crontab を `crontab -e` で開き、次の行を追加する。

```cron
* * * * * cd /path/to/p-gar/backend && /path/to/php artisan schedule:run
```

`/path/to/p-gar/backend` を本番の `artisan` があるディレクトリ、`/path/to/php` を本番の PHP CLI の絶対パスに置き換える。サービスユーザーにはアプリの読み取りと `storage/`、`bootstrap/cache/` への書き込み権限が必要。アプリの実行環境からデータベース、キャッシュ、Open-Meteo に接続できることを確認する。

## 動作を確認する

cron と同じユーザー・実行環境で、アプリのディレクトリから `php artisan schedule:list` を実行する。`orchid:fetch-site-weather` が `0 * * * *` で登録されていることを確認する。

取得予定時刻の後に、対象拠点の所有者として `GET /api/orchid/sites/{siteId}/weather` を確認する。

- `last_success_at` は最後に取得できた時刻。失敗時も、その時点の予報が `hourly` に残る。
- `last_failure_at` は最後に取得に失敗した時刻。`last_fetch_succeeded` が `false` なら直近の取得は失敗している。
- `last_fetch_succeeded` が `null` なら取得結果の記録がない。拠点の座標、洋蘭の置き場、cron の実行ログを確認する。

## 失敗の見方

cron の標準出力と標準エラーを保存するには、アプリと PHP のパスに加え、サービスユーザーが書き込めるログファイルのパスを指定する。

```cron
* * * * * (cd <backend-directory> && <php-cli> artisan schedule:run) >> <cron-log-file> 2>&1
```

cron のログで起動時刻と実行エラーを確認する。Laravel がファイルへ記録する設定の場合は、`storage/logs/` 内の設定に対応するログを開き、取得失敗の時刻付近を確認する。

## 停止する

このアプリ専用に追加した cron 行を `crontab -e` で削除またはコメントアウトする。同じ `schedule:run` を他の処理も使っている場合は、cron を維持し、天気取得のスケジュール登録を外したアプリをデプロイする。

# 洋蘭の管理提案一覧 API

## 一覧と単体の差

- 一覧は読み取り専用。移動の `calculated_at` は、同一 fingerprint の保存行があれば保存値、なければ `null`。キーは常に返す。
- 一覧の水やりは `next_check_on` を常に返す。補正が成立しない場合は `null`。単体 API では従来どおり省略する。一致試験では対象のキーが単体で欠落し、一覧で `null` の場合を同値とする。
- `zone.environment` は置き場の `exposure` の原値を返す。環境が未設定なら `null`。

## リクエストと応答

`GET /api/orchid/care-proposals` は `auth:sanctum` で認証する。未認証は HTTP 401。認証された所有者の洋蘭のみを返す。

| 項目 | 型 | 意味 |
| --- | --- | --- |
| `as_of` | string | 全提案に共通する JST 基準時の ISO 8601 表現 |
| `items` | array | 株ごとの提案。対象株がなければ空配列 |
| `items[].plant` | object | `id` は整数、`name` は文字列、`category` は文字列または未設定を示す `null` |
| `items[].zone` | object または null | 所有する置き場がある場合は `id`（整数）、`name`（文字列）、`environment`（文字列または null）。対象の置き場がない場合は null |
| `items[].urgency` | `high\|medium\|low\|null` | 株の提案の最大緊急度。該当する提案がなければ null |
| `items[].proposals` | object | `watering`、`fertilizing`、`repotting`、`movement` の4件を常に含む |

各提案は単体 API の項目と原値を引き継ぎ、`urgency`（`medium`、`low` または `null`）を加える。既存の `action` と該当する `status` は文字列、`due_on` は JST の日付文字列または期限未算出を示す `null`、`reasons` は `type` と `text` を含むオブジェクトの配列、`unconfirmed` は項目キーまたは説明文の配列、`uncertainty` は文字列または注意文がない場合の `null`。`evidence` と移動の `destination_candidates` も単体 API の構造を維持する。`next_check_on` は JST の日付文字列または `null`。移動の `calculated_at` は保存済みの日時文字列または `null`。

## 緊急度と並び順

- 水やりは「今日水やり」で、その日の観察で鉢内の乾きを確認した場合に `medium`。
- 移動は「室内へ移動」で、利用可能な最新予報で最初に目安を下回る日が当日の場合に `medium`。取得に失敗した保存予報に基づく提案には、単体 API の警告を残す。
- 施肥は既存の生育期・製品条件を満たす「次の水やり時に施肥」の場合に `low`。
- 置き場が未設定または環境が不明なら、水やり・施肥の緊急度は `null`。
- 置き場の環境が未確認の場合や、ほかの緊急度条件に該当しない提案は `null`。枯死・感染・長期断水・休眠期の断水（U33）の裁定が未確定のため、現在の規則から `high` は返さない。理由や未確認項目の件数で緊急度を上げない。

株の緊急度は `high`、`medium`、`low`、`null` の順。同じ段階ではその段階に該当する提案の最も早い `due_on` が先、期限なしが後ろ。同じ期限なら `plant.id` の昇順。実施不要・確認待ちを含め、各株の4提案を返す。

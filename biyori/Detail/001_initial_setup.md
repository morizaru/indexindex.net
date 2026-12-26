# WEBまんが日和 初期構築

## 実施日・目的

- 実施日: 2026-09-10
- 公開予定URL: https://morizaru.net/biyori/
- PHP 8.3を対象に、仮画面と独立したPDO接続基盤を作成する。
- 今回はデータ表示・検索処理・自動取得を実装しない。画面はDB未設定・作品0件でも表示できる。

## 作業前の確認

- 直下には `backup/`、空の `biyori/`、`indexindex/`、`indexindextest/`、`php/`、`vendor/` が存在した。
- INDEXINDEXは `indexindex/` に独立したGitリポジトリがあり、設定は `indexindex/app/config.php`、サイト共通処理は `indexindex/indexindex/includes/` に配置されている。
- 既存接続の方式はPDO・utf8mb4・ERRMODE_EXCEPTION。ページ側のプリペアドステートメント使用も確認した。認証値は表示・転用していない。
- INDEXINDEXの `.gitignore` には設定、環境ファイル、DBダンプ等の除外指定がある。変更していない。
- morizaru.net直下にはGitリポジトリと `.gitignore` がなかったため、直下の `.gitignore` だけを新規作成した。Gitリポジトリは新設していない。
- 既存 `.htaccess` は変更していない。本番サーバーでのURL動作は公開時に確認する。

## 作成したフォルダ・ファイル

`biyori/` は既存の空フォルダを利用。配下の以下のフォルダを作成した。

```text
assets/
assets/css/
assets/js/
assets/images/
includes/
app/
admin/
cron/
tools/
Detail/
```

新規作成ファイル（既存ファイルの変更なし）:

```text
morizaru.net/.gitignore
morizaru.net/biyori/index.php
morizaru.net/biyori/works.php
morizaru.net/biyori/work.php
morizaru.net/biyori/updates.php
morizaru.net/biyori/services.php
morizaru.net/biyori/search.php
morizaru.net/biyori/assets/css/style.css
morizaru.net/biyori/assets/js/main.js
morizaru.net/biyori/assets/images/.gitkeep
morizaru.net/biyori/includes/bootstrap.php
morizaru.net/biyori/includes/header.php
morizaru.net/biyori/includes/footer.php
morizaru.net/biyori/includes/functions.php
morizaru.net/biyori/app/db.php
morizaru.net/biyori/app/config.example.php
morizaru.net/biyori/admin/.gitkeep
morizaru.net/biyori/cron/.gitkeep
morizaru.net/biyori/tools/db_check.php
morizaru.net/biyori/Detail/001_initial_setup.md
```

`.gitkeep` は空フォルダ維持用。実際の `app/config.php` は作成していない。

## DB接続構成

1. 各画面は `includes/bootstrap.php` を読み込む。
2. bootstrapは共通関数と `app/db.php` を読み込むが、自動接続しない。
3. `Biyori\db()` が呼ばれたときだけ、専用の `app/config.php` を読み込んで接続する。
4. 同一リクエスト内ではPDOインスタンスを再利用する。

- 必要環境: PHP 8.3、PDO、pdo_mysql。
- DB名: `zq4vi_manga_biyori`。設定が異なる場合は接続を拒否する。
- DSN文字コード: `utf8mb4`。
- `PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION`。
- `PDO::ATTR_EMULATE_PREPARES => false`（ネイティブのプリペアドステートメント）。
- `PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC`。
- 値を扱うSQLは `prepare()` と `execute()` のパラメーターを使用する。入力をSQL文字列に結合しない。
- 接続例外は元の例外やトレースを引き継がない固定文言に置き換える。

## セキュリティ上の注意

- `config.example.php` の接続先・ユーザー名・パスワードはダミー。DB名のみ指定された固定値。
- 実際の接続情報は管理者が別途確認し、専用の `config.php` に設定する。INDEXINDEX設定の読み込みやパスワード転用は禁止。
- 直下の `.gitignore` に `/biyori/app/config.php` を指定した。将来 `biyori/` 自体を独立リポジトリにする場合は、そのリポジトリ内にも除外設定が必要。
- `.gitignore` はWebアクセスを制限しない。本番ではPHPが実行される構成、設定ファイルの適切な読取権限を確認し、設定のバックアップを公開領域へ置かない。
- 動的なHTML出力は `Biyori\e()` による `htmlspecialchars(ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')` でエスケープする。ナビゲーション属性は固定文字列のみ。
- PHPの画面エラー表示を無効化し、例外引数を隠す。DB確認ツールは自動エラーログも無効化し、失敗時は固定文言のみを出力する。設定内容や例外を追加でダンプしない。
- DB確認ツールはCLI判定を設定読込より先に実施し、Web経由では403で終了する。
- SQLは接続情報とinformation_schemaの参照のみ。テーブル変更・データ追加・外部HTTPアクセスは実施していない。

## DB接続確認方法

1. `biyori/app/config.example.php` を同じディレクトリの `config.php` にコピーする。
2. 専用の接続先・ポート・ユーザー名・パスワードをローカルエディター等で設定する。認証情報をコマンド引数や共有ログに記載しない。
3. サーバーのPHP 8.3 CLIとpdo_mysqlが利用できることを確認する。
4. morizaru.net直下から実行する。

```sh
php biyori/tools/db_check.php
```

確認項目:

- DB接続成功と現在のDB名。
- client / connection / results / database の文字コードがすべてutf8mb4か。
- `creators`、`episodes`、`fetch_logs`、`roles`、`services`、`tags`、`work_creators`、`work_sources`、`work_tags`、`works` の10個の実テーブルが存在するか。

全項目OKなら終了コード0。不足テーブル、文字コード不一致、設定不備、接続失敗等は終了コード1。テーブルの列定義やデータ内容は検証しない。確認結果NGでも自動修復しない。

## 画面・構文の確認方法

PHP 8.3のある環境で、全PHPファイルに `php -l ファイルパス` を実行する。ローカル表示はmorizaru.net直下で次を実行する。

```sh
php -S 127.0.0.1:8080 -t .
```

- `http://127.0.0.1:8080/biyori/` を開き「ただいま準備中です」を確認する。
- 4つのナビゲーション、作品検索へのリンク、`work.php` の仮画面を確認する。
- 幅320px、375px、768px、1280pxで横スクロールがなく、PCで中央寄せになることを確認する。
- キーボードでナビゲーション、本文へのスキップリンク、フォーカス表示を確認する。
- `/biyori/tools/db_check.php` はHTTP 403になることを確認する。
- PHP組み込みサーバーは `.htaccess` を適用しないため、本番環境でもURLと403応答を確認する。

## 今回の検証結果

- PATHにPHPなし。`C:/xampp/php/php.exe`（PHP 8.2.4）を使用し、`-n` で既存php.iniを読み込まず検証した。
- 全13個のPHPファイルの構文検査: 成功。
- ローカルHTTPで6ページの200応答、サイト名とh1の出力、CSS・JSの200応答: 成功。
- DB確認ツールのWeb実行拒否（HTTP 403）: 成功。
- config.php未作成時のCLI実行: 固定エラーメッセージ、終了コード1を確認。
- INDEXINDEXのGit作業ツリー: 変更なし。
- PHP 8.3の実機検証、実DB接続と10テーブル存在確認、ブラウザのレスポンシブ目視確認は未実施。PHP 8.3向けの構成だが、今回の実行環境は8.2.4。

## 今後の作業予定

1. 専用の認証情報を設定し、PHP 8.3の本番環境で接続確認を実施する。
2. 既存テーブルの列定義を確認して作品一覧・詳細・検索・更新情報・サービス一覧を実装する。
3. データ0件・不正入力・DB障害時の画面表示を検証する。
4. 管理画面が必要になった段階で認証・認可を設計する。
5. カドコミの自動取得は別作業として仕様を決定する。今回、取得処理・HTTPアクセス・スクレイピングは実装も実行もしていない。

# testman

PHP 7.4+ 向けの軽量テスティングフレームワークです。シンプルなアサーション関数、setup/teardown による変数管理、HTTP テスト用ブラウザ、XML/JSON パーサを備えています。

## インストール

### PHAR を使う場合

```bash
# ビルド済みの testman.phar をプロジェクトに配置
cp testman.phar /path/to/your/project/
```

### ソースからビルド

```bash
git clone <repository-url>
cd testman
./make.sh  # testman.phar を生成
```

## プロジェクト構成

テストを実行するプロジェクトは以下の構成を想定しています。

```
your-project/
├── test/                       # テストディレクトリ（デフォルト）
│   ├── testman.settings.php    # テスト設定ファイル（任意）
│   ├── testman.fixture.php     # フィクスチャ初期化（任意）
│   ├── testman.lib/            # テスト用ライブラリ（任意）
│   ├── testman.resources/      # テスト用リソースファイル（任意）
│   └── case/                   # テストケースファイル
│       ├── __setup__.php       # セットアップ（任意）
│       ├── __teardown__.php    # ティアダウン（任意）
│       ├── sample_test.php     # テストファイル
│       └── sub/
│           ├── __setup__.php   # サブディレクトリ用セットアップ
│           └── sub_test.php
├── testman.phar
└── vendor/autoload.php         # Composer autoload（あれば自動読込）
```

## 基本的な使い方

### テストの実行

```bash
# test/ ディレクトリ配下のテストを実行
php testman.phar

# 特定のディレクトリのテストを実行
php testman.phar test/case/xml/

# 特定のファイルのテストを実行
php testman.phar test/case/eq.php

# 並列実行（CPUコア数を自動検出）
php testman.phar -p

# ワーカー数を指定して並列実行
php testman.phar -p 4
php testman.phar --parallel 4
```

### コマンドオプション

| オプション | 説明 |
|---|---|
| `--help` | ヘルプを表示 |
| `--list [keyword]`, `-l [keyword]` | テストファイル一覧を表示（キーワードで絞り込み可） |
| `--info`, `-i` | setup/teardown の情報を表示 |
| `-I` | setup/teardown の詳細情報（ファイルパス付き）を表示 |
| `-p [N]`, `--parallel [N]` | N個のワーカーで並列実行（省略時はCPUコア数） |
| `-r [N]`, `--retry [N]` | 失敗テストを最大N回、直列で再実行して救済（毎回 fixture を再適用）。**未指定時は並列(`-p`)なら1、逐次なら0** |
| `--fail-fast` | 最初の失敗/例外を検知した時点で残りを実行せず停止する（逐次はその場で中断、並列は新規起動を止め実行中のみ待つ）。**自動 `--retry` を無効化**（`-r` を明示した場合はその回数だけ再実行してから確定）。失敗があれば終了コード `1`。停止時は引き金になったテストと**その直前に実行したテストのパス**を `[n/total]`（一覧の何番目か）付きで表示する（並列は直前に完了したテスト／位置は discover 順） |
| `--seed-workers` | 並列実行前に各ワーカー環境を fixture で seed する。**`-p` 指定時は既定ON**（fixture が無ければ no-op） |
| `--no-seed-workers` | `-p` でもワーカー seed を無効化する |
| `--serve CMD` | テスト実行中だけワーカー毎の HTTP サーバを起動/停止する（[並列テストと HTTP サーバ管理](#並列テストと-http-サーバ管理--serve)参照） |
| `--serve-port N` | `--serve` のベースポート。**既定は `auto`**（連続空きを自動確保）。`N` で固定、`auto` 明示も可 |
| `--stub` | IDE 補完用スタブを標準出力へ出力 |
| `--install [path]` | testman.phar を `/usr/local/bin/testman`（または指定パス）へインストール |
| `--version` | バージョンを表示 |

### 終了コード

| コード | 意味 |
|---|---|
| `0` | 全テスト成功 |
| `1` | テスト失敗またはエラー |
| `130` | 中断（SIGINT） |

## 並列テストと HTTP サーバ管理（--serve）

HTTP アプリ（php built-in server で動くフレームワーク等）を対象にした機能テストを、**ワーカー毎に独立した HTTP サーバへ振り分けて並列実行**するための仕組みです。`--serve` を付けると、testman が**テスト実行中だけ**サーバ群を起動し、終了時（正常・例外・中断のいずれも）に停止します。従来 shell スクリプトで書いていたサーバの起動/停止・ポート確保・後始末を testman 側へ集約したものです。

### 基本

```bash
testman -p \
  --serve 'php -S 127.0.0.1:{port} router.php' \
  test
```

- `--serve` の値は **php -S 等の起動コマンド雛形**です。`{port}` が実ポートに置換されます。
- testman は **base（slot 0）＋ worker（slot 1..N）** のサーバを起動します。ポートは `base + slot`。
- 各サーバには環境変数が注入されます。
  - `TESTMAN_WORKER_ID` … worker のみ（slot 番号）。アプリはこれを見て DB/ストレージ/URL をワーカー毎に分離できます。
  - `TESTMAN_DOCROOT` … testman を起動した作業ディレクトリ（`getcwd()`）。ルーターが docroot/autoload を解決する基準に使えます。
- testman は `TESTMAN_BASE_PORT` を `putenv` し、ワーカーのテストサブプロセスへ引き継ぎます。アプリ側はこれを唯一のソースに「自分のワーカー用ポート = base + worker_id」を算出できます。

### ポート（--serve-port）

| 指定 | 挙動 |
|---|---|
| 未指定（既定） | `auto`。`base+0..base+N` が**連続で空いている**ブロックを自動確保 |
| `--serve-port auto` | 同上（明示） |
| `--serve-port N` | `N` を base に固定（既存サーバがあれば base のみ再利用） |
| （環境変数）`TESTMAN_BASE_PORT` | 未指定時にこの値を base に固定 |

ワーカーのアクセス先が `base + worker_id` と連続前提のため、auto は**連続ブロック**を探します（バラバラの空きポートは使いません）。

### 起動待ち（readiness）

`php -S` は proc 起動直後まだ listen していない一瞬があり、そこへリクエストすると connection refused になります。testman は各サーバの起動（**各ポートへ TCP 接続できること**）を待ってからテストを開始します。パス設定は不要で、`php -S` は bind した時点で処理可能なため TCP 接続確認で十分です（既定タイムアウト 15 秒）。

### 孤児掃除と後始末

- 起動前に、**同じ `--serve` 雛形に一致するプロセス**が対象ポートを占有していれば停止します（中断した前回実行の孤児対策）。雛形一致のみを kill するため、無関係な別サービスは触りません。
- 実行終了時、testman が起動したサーバは `finally` ＋ `register_shutdown_function` ＋ シグナルで確実に停止します（`php -S` のワーカー子プロセスもポート単位で掃除）。

### ルーターファイルについて

`php -S` は**ルーターをファイルパスで受け取る**仕様のため、ルーター用の PHP ファイルが1つ必要です（コード直渡し不可）。このファイルはプロジェクト直下でも、フレームワークが `vendor/` 等に同梱するものでも構いません。`{port}` 置換・`TESTMAN_WORKER_ID`/`TESTMAN_DOCROOT` の env 注入は testman が行うため、ルーターはそれらを読んで docroot/ポートを解決します。

### 設定ファイルで CLI を省く（`testman -p` だけで実行）

`--serve` / `--serve-port` は CLI 未指定時、`testman.settings.php`（`Conf`）の対応キーから補完されます。優先順は **CLI 指定 > `Conf` > 既定（auto 等）**。設定に書いておけば、コマンドは `testman -p` だけで済みます。

```php
<?php
// test/testman.settings.php
\testman\Conf::set([
    'serve'        => 'PHP_CLI_SERVER_WORKERS=2 php -S 127.0.0.1:{port} router.php',
    // 'serve_port'   => 'auto', // 任意（既定 auto。数値で固定も可）
]);
```

フレームワークが設定を供給してもよく、その場合はプロジェクトに一切書かずに `testman -p` だけで並列機能テストが走ります（例: ebi は `\ebi\Dt::testman_config()` が `serve` を返すため、`testman.settings.php` でそれをマージするだけで有効）。

設定で `serve` が有効なとき、一時的に無効化したい場合は `--no-serve` を付けます。

### 実行終了フック（teardown）

`Conf` の `teardown` に callable（またはその配列）を設定すると、**実行の最後に親プロセスで一度だけ**呼ばれます。`--serve` のサーバ停止後、`--retry` も終わった時点で、正常終了・例外・中断のいずれでも実行されます。

ワーカーの slot ID はテスト1件ごとに回収・再利用されるため、「この slot の全テストが終わった」という単位のイベントは存在しません。代わりに**使用した slot 数**を受け取り、`TESTMAN_WORKER_ID` で名前分けしたワーカー毎の資源（SQLite ファイル、作業ディレクトリ等）をまとめて片付けられます。

```php
\testman\Conf::set([
    'teardown' => function(array $info){
        // $info = ['workers'=>int, 'interrupted'=>bool, 'cwd'=>string]
        // workers は使用した slot 数（0 = 逐次実行）
        for($i = 1; $i <= $info['workers']; $i++){
            @unlink($info['cwd'].'/data_w'.$i.'.sqlite3');
        }
    },
]);
```

teardown 内で例外が発生してもテスト結果は壊れません（警告を出して継続します）。

### 並列時の既定値（すべて上書き可能）

`-p` を付けたときの既定は次の通りで、明示指定で上書きできます。

| 項目 | 既定（`-p` 時） | 上書き |
|---|---|---|
| ポート | `auto`（連続空きを確保） | `--serve-port N` / `TESTMAN_BASE_PORT` |
| 起動待ち | TCP 接続待ち | （固定） |
| ワーカー seed | ON | `--no-seed-workers` |
| retry | 1（負荷 flaky を直列再実行で救済） | `--retry 0` / `--retry N` |

retry で回復したテストがあると、サマリ前に `Rescued N flaky test(s) on retry` が表示され、慢性的な flaky に気づけます。

### 例（ebi フレームワークの場合）

ebi は `\ebi\Dt::testman_config()` が `serve`（同梱ルーターでの php -S 起動）を返すため、`testman.settings.php` でそれをマージしていれば **CLI は `testman -p` だけ**で済みます。

```php
<?php
// test/testman.settings.php
\testman\Conf::set(\ebi\Dt::testman_config());
```

```bash
testman -p        # serve/port/seed/retry はすべて既定＋設定由来
```

- ルーターは ebi 同梱の `resources/test_router.php`（絶対パス）を利用。`TESTMAN_DOCROOT` から docroot/autoload を解決します。
- `PHP_CLI_SERVER_WORKERS=2`（自己ネスト HTTP のデッドロック回避）も ebi 側の既定に含まれます。
- 明示指定したい場合は `--serve` / `--serve-port` で上書きできます。

## テストの書き方

テストファイルは通常の PHP ファイルです。アサーション関数を使って検証を行います。

### 一時的にテストを対象外にする（`@skip`）

ファイルを消さずに「その時だけ」テスト対象から外したいときは、ファイル内のコメントに `@skip` と書きます。コメント（`//`・`#`・`/* */`・docコメント）内であればどこでも構いません。

```php
<?php
// @skip  修正中のため一時的に除外
eq(1, 2);
```

- マーカー付きファイルは実行対象から除外され、実行開始時に `Skipping N test(s) marked @skip:` と除外一覧が表示されます（黙って消さず明示）。
- 判定はコメント内のみが対象です。文字列中に `'@skip'` と書いてあっても除外されません。また `@skipped` など別語には反応しません。
- クラス/関数宣言を持たないスクリプト形式のテストでは PHP の Attributes（`#[...]`）は構文上書けないため、マーカーはコメント方式です。

### アサーション関数

#### `eq($expectation, $result, $msg)` - 等しいことを検証

```php
<?php
// 基本的な等値比較
eq(1, 1);
eq('hello', 'hello');
eq(true, true);

// オブジェクトの比較
$obj1 = (object)['a' => 1, 'b' => 2];
$obj2 = (object)['a' => 1, 'b' => 2];
eq($obj1, $obj2);

// 引数1つの場合は true との比較
eq(is_string('hello'));  // eq(true, is_string('hello')) と同じ

// カスタムメッセージ
eq(200, $status, 'ステータスコードが200であること');
```

#### `neq($expectation, $result, $msg)` - 等しくないことを検証

```php
<?php
neq(1, 2);
neq('hello', 'world');
```

#### `meq($keyword, $result, $msg)` - 文字列に含まれることを検証

```php
<?php
meq('hello', 'hello world');       // 'hello world' に 'hello' が含まれる
meq('<title>', $html_string);      // HTML に <title> タグが含まれる
```

#### `mneq($keyword, $result, $msg)` - 文字列に含まれないことを検証

```php
<?php
mneq('error', $response_body);     // レスポンスに 'error' が含まれない
```

#### `img_eq($expected_file, $actual_file, $ignore_antialiasing, $page, $msg)` - 画像が等しいことを検証

PNG, JPG, PDF に対応しています。アンチエイリアスやレンダリングエンジン間の微小な差異は自動的に無視されます。

```php
<?php
// 画像の比較
img_eq('/path/to/expected.png', '/path/to/actual.png');

// リソースファイルとの比較
img_eq(\testman\Resource::path('expected.png'), $output_file);

// アンチエイリアス無視を無効化（厳密比較）
img_eq($expected, $actual, false);

// PDFのページ指定（0始まり）
img_eq($expected_pdf, $actual_pdf, true, 2);  // 3ページ目を比較
```

PDF の比較には Ghostscript (`gs`) が必要です。

```bash
# macOS
brew install ghostscript

# Linux
apt install ghostscript
```

#### `fail($msg)` - テストを明示的に失敗させる

```php
<?php
if($something_unexpected){
    fail('想定外の状態です');
}
```

## Setup / Teardown

`__setup__.php` と `__teardown__.php` を使ってテストの前後処理を定義できます。

### 基本的な使い方

```php
<?php
// test/case/__setup__.php

/**
 * テスト用データの初期化
 * @export string $data_file データファイルパス
 * @export string $var_a テスト用変数A
 */
$data_file = getcwd().'/testdata.dat';
file_put_contents($data_file, 'test content');

$var_a = 'hello';
```

```php
<?php
// test/case/__teardown__.php
unlink($data_file);
```

```php
<?php
// test/case/sample.php

// $data_file と $var_a は __setup__.php で定義された値が利用可能
eq('test content', file_get_contents($data_file));
eq('hello', $var_a);
```

### `@export` アノテーション

setup ファイルの PHPDoc で `@export` を使って変数を宣言します。宣言された変数はテストファイルに自動的に渡されます。

```
@export <型> $<変数名> <説明>
```

サポートされる型:

| 型 | 説明 |
|---|---|
| `string` | 文字列 |
| `int`, `integer` | 整数 |
| `float` | 浮動小数点 |
| `bool`, `boolean` | 真偽値 |
| `ClassName` | クラスのインスタンス |
| `string[]`, `int[]` 等 | 配列（各要素の型チェック付き） |

型を省略した場合は `string` として扱われます。

### ディレクトリ階層と変数の継承

setup ファイルはディレクトリ階層を辿って上位から順に実行されます。子ディレクトリの setup で同名の変数を再定義すると上書きされます。

```
test/case/__setup__.php          # 最初に実行: $var_a = 'XXX'
test/case/sub1/__setup__.php     # 次に実行: $var_a = 'AAA' に上書き、$var_b を追加
test/case/sub1/test.php          # $var_a = 'AAA', $var_b = 'BBB' が利用可能
```

## 設定ファイル

### testman.settings.php

テスト全体の設定を行います。テスト実行時に自動的に読み込まれます。

```php
<?php
// test/testman.settings.php

\testman\Conf::set([
    // URLの短縮名を定義
    'urls' => [
        'select' => 'http://localhost:8000/entry_%s.php',
        'cookie' => 'http://localhost:8000/cookie.php',
    ],
    // URLの書き換えルール（正規表現）
    'url_rewrite' => [
        '/http:\/\/localhost:8000\/cookie2\.php/' => 'cookie',
    ],
    // SSL証明書の検証を無効化（開発環境用）
    'ssl-verify' => false,
    // デフォルトの Accept ヘッダ
    'accept' => 'application/json',
]);
```

### testman.fixture.php

テスト実行前に一度だけ呼ばれるフィクスチャ初期化ファイルです。データベースの初期化やテストデータの作成に利用します。

```php
<?php
// test/testman.fixture.php

// テスト用データベースの初期化など
file_put_contents(getcwd().'/fixture_data.dat', 'testdata');
```

### testman.lib/

テスト用のカスタムライブラリを配置するディレクトリです。`test\` 名前空間で自動的にオートロードされます。

```php
<?php
// test/testman.lib/Helper.php
namespace test;

class Helper{
    public static function create_user(): array{
        return ['name' => 'test', 'email' => 'test@example.com'];
    }
}
```

```php
<?php
// テストファイルから利用
$user = \test\Helper::create_user();
eq('test', $user['name']);
```

### testman.resources/

テスト用のリソースファイルを配置するディレクトリです。`\testman\Resource::path()` でアクセスします。

```php
<?php
$path = \testman\Resource::path('sample.json');
$data = json_decode(file_get_contents($path), true);
```

`testman.resources/` はテストファイルのディレクトリから実行ディレクトリまで遡って探索されます。

```
tests/                          # 実行ディレクトリ (cwd)
├── test/
│   ├── testman.resources/      # ← ここが見つかる
│   └── case/
│       └── sub/
│           └── my_test.php     # ← このテストから探索開始
```

探索順: `test/case/sub/` → `test/case/` → `test/` → `tests/`

## HTTP テスト（Browser）

`b()` 関数で Browser インスタンスを生成し、HTTP リクエストのテストを行えます。

### GET / POST リクエスト

```php
<?php
$b = b();

// GET リクエスト
$b->do_get('http://localhost:8000/api/users');
eq(200, $b->status());
meq('users', $b->body());

// POST リクエスト
$b->vars('name', 'test_user');
$b->vars('email', 'test@example.com');
$b->do_post('http://localhost:8000/api/users');
eq(201, $b->status());
```

### URL短縮名の利用

`testman.settings.php` で定義した URL を利用できます。

```php
<?php
// 'select' => 'http://localhost:8000/entry_%s.php' と定義されている場合
$b = b();
$b->do_get(['select', 1]);  // http://localhost:8000/entry_1.php にアクセス
```

### JSON リクエスト / レスポンス

```php
<?php
$b = b();
$b->vars('name', 'test');
$b->vars('value', 123);
$b->do_json('http://localhost:8000/api/data');  // Content-Type: application/json でPOST

// JSON レスポンスの検証
eq('test', $b->json('name'));
eq(123, $b->json('data/value'));  // ネストしたパスでアクセス
```

### XML レスポンス

```php
<?php
$b = b();
$b->do_get('http://localhost:8000/api/data.xml');

// XML レスポンスの検証
$xml = $b->xml();
eq('root', $xml->name());

// 要素の検索
foreach($xml->find('item') as $item){
    meq('value', $item->value());
}
```

### 認証

```php
<?php
$b = b();

// Basic 認証
$b->basic('username', 'password');
$b->do_get('http://localhost:8000/api/protected');

// Bearer トークン
$b = b();
$b->bearer_token('your-api-token');
$b->do_get('http://localhost:8000/api/protected');
```

### カスタムヘッダ

```php
<?php
$b = b();
$b->header('X-Custom-Header', 'value');
$b->header('Accept', 'application/xml');
$b->do_get('http://localhost:8000/api/data');
```

### ファイルアップロード

```php
<?php
$b = b();
$b->vars('title', 'My File');
$b->file_vars('upload', '/path/to/file.pdf');
$b->do_post('http://localhost:8000/api/upload');
```

### ファイルダウンロード

```php
<?php
$b = b();
$b->do_download('http://localhost:8000/files/report.pdf', '/tmp/report.pdf');
eq(200, $b->status());

// POST でダウンロード
$b->vars('id', 123);
$b->do_post_download('http://localhost:8000/files/export', '/tmp/export.csv');
```

### その他のメソッド

```php
<?php
$b = b();

// PUT / DELETE / HEAD リクエスト
$b->do_put('http://localhost:8000/api/users/1');
$b->do_delete('http://localhost:8000/api/users/1');
$b->do_head('http://localhost:8000/api/users');

// RAW ボディ送信
$b->do_raw('http://localhost:8000/api/data', '<xml>raw content</xml>');

// タイムアウト設定（秒）
$b->timeout(60);

// リダイレクト上限設定
$b->redirect_max(5);

// ユーザエージェント設定
$b->agent('CustomBot/1.0');

// レスポンスヘッダの取得（連想配列）
$headers = $b->explode_head();

// Cookie の取得
$cookies = $b->cookies();

// リクエストの記録
Browser::start_record();
$b->do_get('http://localhost:8000/api/data');
$requests = Browser::stop_record();

// デバッグモード（Accept: application/debug を自動設定）
Browser::debug();
```

## XML パーサ

### XML の生成

```php
<?php
$xml = new \testman\Xml('user', 'John');
echo $xml->get();  // <user>John</user>

// アトリビュート付き
$xml = new \testman\Xml('user');
$xml->attr('id', '1');
$xml->attr('active', true);
$xml->value('John');
echo $xml->get();  // <user id="1" active="true">John</user>

// 子要素を含む
$xml = new \testman\Xml('users');
$child = new \testman\Xml('user', 'John');
$xml->add($child);
echo $xml->get();  // <users><user>John</user></users>

// エンコーディング指定
echo $xml->get('UTF-8');  // <?xml version="1.0" encoding="UTF-8" ?>...

// 整形出力
echo $xml->get(null, true);
```

### XML の解析

```php
<?php
$html = '<html><body><div class="content"><p>Hello</p></div></body></html>';

// タグ名で抽出
$xml = \testman\Xml::extract($html, 'div');
eq('content', $xml->in_attr('class'));

// パスで検索
$xml = \testman\Xml::extract($html, 'body');
$p = $xml->find_get('div/p');
eq('Hello', $p->value());

// 複数要素の検索
$src = '<root><item>A</item><item>B</item><item>C</item></root>';
$xml = \testman\Xml::extract($src, 'root');

foreach($xml->find('item') as $item){
    // $item->value() で A, B, C を順に取得
}

// 要素数の取得
$count = $xml->find_count('item');

// 1件取得（offset指定）
$second = $xml->find_get('item', 1);
eq('B', $second->value());

// 子要素の展開
$children = $xml->children();
```

## JSON パーサ

```php
<?php
$json_str = '{"user":{"name":"John","age":30},"tags":["php","test"]}';
$json = new \testman\Json($json_str);

// パスで値を取得
eq('John', $json->find('user/name'));
eq(30, $json->find('user/age'));
eq('php', $json->find('tags/0'));

// 全体を取得
$all = $json->find();

// エンコード / デコード
$encoded = \testman\Json::encode(['key' => 'value']);
$decoded = \testman\Json::decode('{"key":"value"}');

// 整形エンコード
$formatted = \testman\Json::encode(['key' => 'value'], true);
```

## テストファイルの命名規則

- `_` または `.` で始まるファイルはテスト対象外
- `testman.` で始まるファイルは設定ファイルとして扱われテスト対象外
- それ以外の `.php` ファイルがテスト対象

## テスト結果の見方

テスト実行時にはプログレスバーとともにリアルタイムで結果が表示されます。

```
testman 3.0.1 (PHP 8.2.0)

[15/15] ██████████████████████████████ 100% 15 ✓

Results:
================================================================================
15 tests: 15 passed, 0 failed, 0 errors (2024-01-01 12:00:00 / 0.123s / 2.50MB)
```

失敗時はアサーション失敗箇所の期待値と実際の値が表示されます。

```
Results:

 test/case/sample.php
  [5]: failure equals
   ---------------------------------------------------------- expect ---
   string(5) "hello"
   ---------------------------------------------------------- result ---
   string(5) "world"

================================================================================
10 tests: 9 passed, 1 failed, 0 errors (2024-01-01 12:00:00 / 0.456s / 3.00MB)
```

## Conf 設定項目一覧

| 設定キー | 型 | 説明 |
|---|---|---|
| `urls` | `array` | URL短縮名の定義 |
| `url_rewrite` | `array` | URL書き換えルール（正規表現 => 置換先） |
| `ssl-verify` | `bool` | SSL証明書検証の有無（デフォルト: `true`） |
| `accept` | `string` | デフォルトの Accept ヘッダ |
| `browser_has_error_func` | `callable` | Browser のエラー判定カスタム関数 |
| `browser_find_func` | `callable` | Browser の要素検索カスタム関数 |
| `log_debug_callback` | `callable` | デバッグログのコールバック関数 |
| `image_pdf_converter` | `callable` | カスタムPDF→画像変換関数 `function($file, $page): string` |
| `image_pdf_dpi` | `int` | PDF変換時のDPI（デフォルト: `72`） |
| `resources_dir` | `string` | リソースディレクトリの明示指定（並列実行用） |
| `serve` | `string` | `--serve` 未指定時に使う php -S 等の起動コマンド雛形（`{port}` 置換）。[並列テストと HTTP サーバ管理](#並列テストと-http-サーバ管理--serve)参照 |
| `serve_port` | `int`\|`string` | `--serve-port` 未指定時のベースポート。`'auto'` で連続空きを自動確保 |

## 動作要件

- PHP 7.4 以上
- cURL 拡張（HTTP テスト利用時）
- pcntl 拡張（並列実行利用時、任意）
- mbstring 拡張（推奨）
- GD 拡張（画像比較利用時）
- Ghostscript（PDF 比較利用時）

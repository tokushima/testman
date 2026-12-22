<?php
namespace testman;

class Runner{
	private const LINE_WIDTH = 80;
	private const TAB = '   ';
	private const PROGRESS_WIDTH = 30;

	private const ANSI_RED = '31';
	private const ANSI_GREEN = '32';
	private const ANSI_YELLOW = '33';
	private const ANSI_CYAN = '36';
	private const ANSI_WHITE = '37';
	private const ANSI_GRAY = '90';
	private const ANSI_BOLD = '1';

	private static array $resultset = [];
	private static array $test_paths = []; // test_name => 実行したテストの絶対パス（--retry の再実行に使う）
	private static bool $retry_enabled = false; // --retry 指定時。失敗を「確定」でなく「後でリトライ」として表示する
	private static string $current_test;
	private static bool $start = false;
	private static array $vars = [];
	private static bool $interrupted = false;

	// --fail-fast: 最初の失敗/例外で残りを実行せず停止する。
	private static bool $fail_fast = false;          // --fail-fast 指定
	private static bool $fail_fast_triggered = false; // 失敗を検知して停止した
	private static string $fail_fast_failed_test = ''; // 停止の引き金になったテスト（相対パス）
	private static string $fail_fast_prev_test = '';   // そのテストの直前に実行したテスト（相対パス, 無ければ ''）
	private static int $fail_fast_total = 0;           // テスト総数（[n/total] 表示用）
	private static int $fail_fast_failed_pos = 0;      // 引き金テストが一覧の何番目か（1始まり, 0=不明）
	private static int $fail_fast_prev_pos = 0;        // 直前テストが一覧の何番目か（1始まり, 0=無し/不明）

	// --serve で testman が起動した HTTP サーバ群 [['proc'=>resource,'pid'=>int,'port'=>int,'cmd'=>string], ..]
	private static array $servers = [];

	// 起動したサーバを記録する台帳ファイル。中断で残った「自分の」サーバを次回だけが掃除できるようにする。
	private static string $serve_ledger = '';
	private static bool $servers_shutdown_registered = false;

	// 実行に使用した worker slot 数(0 = 逐次実行)。teardown フックへ渡す。
	private static int $worker_slots = 0;

	// --serve の base サーバ(slot 0)情報。--retry 前の生存確認/復旧に使う。
	private static int $serve_base_port = 0;
	private static string $serve_cmd_tpl = '';
	private static string $serve_cwd = '';

	/**
	 * 現在実行しているテスト
	 */
	public static function current(): string{
		return self::$current_test;
	}

	private static bool $echo_disabled = false;

	/**
	 * ターミナルのエコーを無効化
	 */
	private static function disable_terminal_echo(): void{
		if(function_exists('posix_isatty') && posix_isatty(STDIN)){
			@exec('stty -echo 2>/dev/null');
			self::$echo_disabled = true;
		}
	}

	/**
	 * ターミナルのエコーを復元
	 */
	private static function restore_terminal_echo(): void{
		if(self::$echo_disabled){
			@exec('stty echo 2>/dev/null');
			self::$echo_disabled = false;
		}
	}

	/**
	 * シグナルハンドラを登録
	 */
	private static function register_signal_handlers(): void{
		if(!function_exists('pcntl_signal')){
			return;
		}

		pcntl_async_signals(true);

		$handler = function($signo){
			self::$interrupted = true;
			self::restore_terminal_echo();
			\testman\Std::println();
			\testman\Std::println_warning('Interrupted (signal '.$signo.'), finishing current test...');
		};

		pcntl_signal(SIGINT, $handler);
		pcntl_signal(SIGTERM, $handler);
	}

	/**
	 * 中断されたかどうか
	 */
	public static function is_interrupted(): bool{
		return self::$interrupted;
	}

	/**
	 * 対象のテスト群を実行する
	 * @param string $testdir テストディレクトリ
	 * @param int|bool $parallel 並列数（false=逐次, true=自動, int=指定数）
	 * @param bool $fail_fast 最初の失敗/例外で残りを実行せず停止する
	 */
	public static function start(string $testdir, $parallel = false, int $retry = 0, bool $seed_workers = false, ?array $serve = null, bool $fail_fast = false): array{
		if(self::$start){
			return self::$resultset;
		}
		if(!is_dir($testdir) && !is_file($testdir)){
			throw new \InvalidArgumentException($testdir.' not found');
		}
		self::$start = true;
		self::$interrupted = false;
		self::$worker_slots = 0;
		self::$fail_fast = $fail_fast;
		self::$fail_fast_triggered = false;
		self::$fail_fast_failed_test = '';
		self::$fail_fast_prev_test = '';
		self::$fail_fast_total = 0;
		self::$fail_fast_failed_pos = 0;
		self::$fail_fast_prev_pos = 0;
		self::$retry_enabled = ($retry > 0);

		// シグナルハンドラを登録
		self::register_signal_handlers();

		try{
			ini_set('display_errors','On');
			ini_set('html_errors','Off');
			ini_set('error_reporting',E_ALL);
			ini_set('xdebug.overload_var_dump',0);
			ini_set('xdebug.var_display_max_children',-1);
			ini_set('xdebug.var_display_max_data',-1);
			ini_set('xdebug.var_display_max_depth',-1);
			ini_set('memory_limit',-1);

			if(ini_get('date.timezone') == ''){
				date_default_timezone_set('Asia/Tokyo');
			}
			if(extension_loaded('mbstring')){
				if('neutral' == mb_language()){
					mb_language('Japanese');
				}
				mb_internal_encoding('UTF-8');
			}
			// opcache_resetは速度低下の原因になるため削除
			clearstatcache(true);

			set_error_handler(function($n,$s,$f,$l){
				throw new \ErrorException($s,0,$n,$f,$l);
			});

			$is_head_print = false;
			if(null !== ($f = \testman\Conf::find_settings_path('settings.php'))){
				$msg = 'Settings: '.$f;
				\testman\Std::println($msg,'36');
					include_once($f);
				$is_head_print = true;
			}
			
			if(null !== ($dir = \testman\Conf::find_settings_path('lib'))){
				$dir = realpath($dir);
			
				spl_autoload_register(function($class) use ($dir){
					$cp = str_replace('\\','/',(($class[0] == '\\') ? substr($class,1) : $class));
			
					if(strpos($cp,'test/') === 0 && is_file($f=($dir.'/'.substr($cp,5).'.php'))){
						require_once($f);
			
						if(class_exists($class,false) || interface_exists($class,false) || trait_exists($class,false)){
							return true;
						}
					}
					return false;
				},true,false);
			}

			$testdir = realpath($testdir);
			$success = $fail = $exception = $exe_time = $use_memory = 0;
			
			$msg = 'Finding '.$testdir;
			\testman\Std::p($msg,'36');
			$test_list = \testman\Finder::get_list($testdir);
			\testman\Std::bs(strlen($msg));

			// @skip マーカー付きのテストを対象から除外する（その場限りの一時無視）。
			// 黙って消すと「通った」と誤認するので、除外件数と一覧を明示する。
			$skipped = [];
			$test_list = array_values(array_filter($test_list, function($p) use (&$skipped){
				if(\testman\Finder::is_skipped($p)){
					$skipped[] = self::short_name($p);
					return false;
				}
				return true;
			}));
			if(!empty($skipped)){
				\testman\Std::println_warning(sprintf('Skipping %d test(s) marked @skip:', count($skipped)));
				foreach($skipped as $s){
					\testman\Std::println('  - '.$s, self::ANSI_GRAY);
				}
				\testman\Std::println();
			}

			if(null !== ($f = \testman\Conf::find_settings_path('fixture.php'))){
				$msg = 'Fixture: '.$f;
				\testman\Std::println($msg,'36');
					include_once($f);
				$is_head_print = true;
			}
			
			if($is_head_print){
				\testman\Std::println();
			}

			$start_time = microtime(true);
			$start_mem = round(number_format((memory_get_usage() / 1024 / 1024), 3), 4);
			$testcnt = sizeof($test_list);

			// ターミナルのエコーを無効化（キー入力表示を防ぐ）
			self::disable_terminal_echo();

			$is_parallel = ($parallel !== false && $testcnt > 1 && function_exists('pcntl_fork'));
			$workers = $is_parallel ? min((($parallel === true) ? self::get_cpu_cores() : max(1, (int)$parallel)), $testcnt) : 0;
			self::$worker_slots = $workers;

			// --serve: worker 毎 HTTP サーバを testman が起動する。seed / 本実行より前に立て、
			// teardown は下の finally（＋shutdown/シグナル）で必ず行う。settings(Conf) ロード後に
			// 実効値を解決するため、ここで CLI > Conf > 既定 を確定する。
			$serve = self::resolve_serve($serve);
			if($serve !== null){
				self::start_servers($serve, $workers);
			}

			// 並列実行
			if($is_parallel){
				// --seed-workers: 並列実行の前に worker スロット毎の環境を fixture で用意する
				if($seed_workers){
					self::seed_workers($workers);
				}

				\testman\Std::println_info(sprintf('Running %d tests with %d workers...', $testcnt, $workers));
				\testman\Std::println();

				self::$resultset = self::run_parallel($test_list, $workers);
			}else{
				// 逐次実行
				self::run_sequential($test_list);
			}

			// --retry: 失敗/例外になったテストを親プロセスで再実行する。
			// 並列実行では CPU 競合等で重いテストが稀に落ちる（負荷 flaky）。それを直列(=低競合)で
			// 再実行して救済する。fixture を都度再適用し、__setup__ 連鎖込みでクリーンに走らせる。
			// $retry は fail-fast 時 main.php で既定0に落ちる。明示 -r がある場合はここで尊重し、
			// fail-fast で止めた直後でも失敗分だけを再実行して「確定」させる（fail_fast_triggered は条件に含めない）。
			if($retry > 0 && !self::$interrupted){
				self::retry_failed($retry);
			}

			$exe_time = round((microtime(true) - (float)$start_time), 4);
			$use_memory = round(number_format((memory_get_usage() / 1024 / 1024), 3), 4) - $start_mem;

			// 結果集計と表示
			[$success, $fail, $exception] = self::print_results();

			// サマリ表示
			self::print_summary($success, $fail, $exception, $start_time, $exe_time, $use_memory, self::$interrupted, $testcnt, self::$fail_fast_triggered);

			// --fail-fast 停止時: 引き金になったテストと、その直前に実行したテストのパスを表示する。
			// （状態の持ち越しや順序依存の切り分けに使う。並列は「直前に完了したテスト」を指す）
			if(self::$fail_fast_triggered){
				$failed_pos = (self::$fail_fast_total > 0 && self::$fail_fast_failed_pos > 0)
					? sprintf('[%d/%d] ', self::$fail_fast_failed_pos, self::$fail_fast_total) : '';
				\testman\Std::println_warning('Fail-fast stopped at: '.$failed_pos.self::$fail_fast_failed_test);
				if(self::$fail_fast_prev_test !== ''){
					$prev_pos = (self::$fail_fast_total > 0 && self::$fail_fast_prev_pos > 0)
						? sprintf('[%d/%d] ', self::$fail_fast_prev_pos, self::$fail_fast_total) : '';
					\testman\Std::println('  previous test: '.$prev_pos.self::$fail_fast_prev_test, self::ANSI_GRAY);
				}else{
					\testman\Std::println('  previous test: (none — it was the first test run)', self::ANSI_GRAY);
				}
			}

			\testman\Std::println();

			// ターミナルのエコーを復元
			self::restore_terminal_echo();
		}catch(\Throwable $e){
			self::restore_terminal_echo();
			\testman\Std::println_danger(PHP_EOL.PHP_EOL.'Failure:'.PHP_EOL.PHP_EOL.$e->getMessage().PHP_EOL.$e->getTraceAsString());
		}finally{
			// --serve で立てたサーバは必ず落とす（正常終了・例外・中断いずれも）
			self::stop_servers();

			// サーバ停止後に呼ぶ。worker のファイルが掴まれたままの状態で片付けさせない。
			self::exec_teardown();
		}
		return self::$resultset;
	}

	/**
	 * settings(Conf) の 'teardown' フックを実行する。実行の最後に親プロセスで一度だけ呼ぶ
	 * （正常終了・例外・中断いずれも）。--serve のサーバ停止後、--retry も終わった時点。
	 *
	 * worker slot はテスト1件ごとに回収・再利用されるため「この slot の全テストが終わった」
	 * という単位のイベントは存在しない。代わりに使用した slot 数を渡し、フレームワーク側が
	 * TESTMAN_WORKER_ID で名前分けした worker 毎の資源(SQLite ファイル等)を
	 * まとめて片付けられるようにする。
	 *
	 * Conf 'teardown' には callable かその配列を指定する。受け取る引数は次の1つ:
	 *   ['workers'=>int, 'interrupted'=>bool, 'cwd'=>string]
	 */
	private static function exec_teardown(): void{
		$teardown = \testman\Conf::get('teardown');

		if(empty($teardown)){
			return;
		}
		$info = [
			'workers' => self::$worker_slots,
			'interrupted' => self::$interrupted,
			'cwd' => \testman\Finder::cwd(),
		];
		// 単体の callable と callable の配列の両方を受け付ける。
		// [$obj,'method'] 形式は配列だが callable なので単体として扱う。
		$list = (is_array($teardown) && !is_callable($teardown)) ? $teardown : [$teardown];

		foreach($list as $func){
			if(!is_callable($func)){
				continue;
			}
			try{
				call_user_func_array($func,[$info]);
			}catch(\Throwable $e){
				// teardown の失敗でテスト結果を壊さない
				\testman\Std::println_danger('teardown failed: '.$e->getMessage());
			}
		}
	}

	/**
	 * CPUコア数を取得
	 */
	private static function get_cpu_cores(): int{
		if(is_file('/proc/cpuinfo')){
			$cpuinfo = file_get_contents('/proc/cpuinfo');
			preg_match_all('/^processor/m', $cpuinfo, $matches);
			return count($matches[0]) ?: 4;
		}
		// macOS
		$cores = (int)shell_exec('sysctl -n hw.ncpu 2>/dev/null');
		return $cores > 0 ? $cores : 4;
	}

	/**
	 * --serve の実効設定を解決する。優先順は「CLI 指定 > settings(Conf) > 既定」。
	 * settings.php ロード後に呼ぶこと（Conf を参照するため）。
	 *   cmd  : CLI --serve、無ければ Conf 'serve'。未設定なら serve 無効（null 返し）。
	 *   port : CLI --serve-port、無ければ Conf 'serve_port'、無ければ env TESTMAN_BASE_PORT、無ければ 'auto'。
	 * --no-serve（disabled）指定時は設定に関わらず無効。起動待ちは TCP 接続確認で行う。
	 */
	private static function resolve_serve(?array $cli): ?array{
		$cli = $cli ?? [];
		if(!empty($cli['disabled'])){
			return null;
		}
		$cmd = $cli['cmd'] ?? null;
		if($cmd === null){
			$cmd = \testman\Conf::get('serve');
		}
		if(!is_string($cmd) || $cmd === ''){
			return null;
		}

		$port = $cli['port'] ?? null;
		if($port === null){
			$conf_port = \testman\Conf::get('serve_port');
			if($conf_port !== null){
				$port = (is_string($conf_port) && strtolower($conf_port) === 'auto') ? 'auto' : (int)$conf_port;
			}else{
				$env_base = getenv('TESTMAN_BASE_PORT');
				$port = ($env_base !== false && $env_base !== '') ? (int)$env_base : 'auto';
			}
		}

		return [
			'cmd'  => $cmd,
			'port' => $port,
			'cwd'  => $cli['cwd'] ?? getcwd(),
		];
	}

	/**
	 * --serve: worker 毎の HTTP サーバ(php -S 等)を起動する。
	 *
	 * slot 0        = base サーバ（TESTMAN_WORKER_ID なし。--retry の直列再実行が使う）
	 * slot 1..N     = worker サーバ（TESTMAN_WORKER_ID=slot / ポート base+slot）
	 *
	 * $serve = ['cmd'=>雛形, 'port'=>base_port|'auto', 'cwd'=>起動dir]。
	 * 雛形中の {port} を実ポートへ置換し、TESTMAN_DOCROOT/TESTMAN_WORKER_ID を env 注入する。
	 * ebi の worker URL 計算に合わせて TESTMAN_BASE_PORT も putenv する。
	 * 起動待ちは各ポートへの TCP 接続確認で行う。
	 */
	private static function start_servers(array $serve, int $workers): void{
		$cmd_tpl = (string)($serve['cmd'] ?? '');
		if($cmd_tpl === ''){
			return;
		}
		$port_cfg = $serve['port'] ?? 8888;
		$cwd = $serve['cwd'] ?? getcwd();

		$sig = self::serve_signature($cmd_tpl);
		self::$serve_ledger = self::serve_ledger_path($sig, $cwd);

		// 前回の中断で残った孤児サーバ(台帳に記録された、自分が立てた php -S)を掃除する。
		// ポート選定(find_free_base_port)より前に行い、生きた孤児が空きポート判定を歪めるのを防ぐ。
		// 対象は台帳の pid/port だけなので、手動で立てたサーバ(cmdman ebi.Dt::serve 等)は残る。
		self::kill_orphan_servers($sig);

		// slot 0=base, 1..N=worker。worker=0（逐次）のときは base のみ。
		$slots = ($workers > 0) ? range(0, $workers) : [0];
		$count = count($slots);

		// base ポート: 'auto' なら連続した空きブロックを確保、数値ならそれを固定使用
		$is_auto = ($port_cfg === 'auto');
		$base_port = $is_auto ? self::find_free_base_port($count) : (int)$port_cfg;

		// worker サブプロセス(run_parallel)や ebi が同じ base を見るよう env に固定する
		putenv('TESTMAN_BASE_PORT='.$base_port);

		// 強制終了(fatal 等)でも取りこぼさないよう shutdown でも teardown する
		if(!self::$servers_shutdown_registered){
			register_shutdown_function([self::class, 'stop_servers']);
			self::$servers_shutdown_registered = true;
		}

		// --retry の base 復旧に使うため serve 情報を保持する
		self::$serve_base_port = $base_port;
		self::$serve_cmd_tpl = $cmd_tpl;
		self::$serve_cwd = $cwd;

		foreach($slots as $slot){
			$port = $base_port + $slot;

			// 中断した前 run の孤児(この雛形のプロセス)がポートを掴んでいたら掃除する。
			// 雛形一致のみを kill するので他サービス(別ポートの無関係プロセス)は触らない。
			self::free_serve_port($port, $sig);

			// 掃除後もポートが塞がっている＝この router 以外の無関係プロセス。黙って再利用/衝突すると
			// 原因不明の接続不能や別DB参照(worker混線)を招くため、明示エラーで気づけるようにする。
			if(self::tcp_open($port)){
				throw new \RuntimeException(sprintf(
					'testman: port %d is held by another process (not this test server). free it and retry.',
					$port
				));
			}

			$env = getenv(); // 現在の環境を継承（proc_open は $env 指定時は完全置換のため）
			$env['TESTMAN_DOCROOT'] = $cwd;
			if($slot > 0){
				$env['TESTMAN_WORKER_ID'] = (string)$slot;
			}else{
				unset($env['TESTMAN_WORKER_ID']); // base に worker id を残さない
			}

			$cmd = str_replace('{port}', (string)$port, $cmd_tpl);
			$proc = @proc_open(
				$cmd,
				[0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'a'], 2 => ['file', '/dev/null', 'a']],
				$pipes,
				$cwd,
				$env
			);
			if(is_resource($proc)){
				$status = @proc_get_status($proc);
				self::$servers[] = ['proc' => $proc, 'pid' => (int)($status['pid'] ?? 0), 'port' => $port, 'cmd' => $sig];
				self::write_serve_ledger($sig);
			}else{
				\testman\Std::println_warning(sprintf('  failed to start server on :%d', $port));
			}
		}

		// 起動待ち: 各ポートへ TCP 接続できるまで待つ（php -S の bind レース対策）。
		foreach(self::$servers as $s){
			self::wait_tcp($s['port']);
		}
		\testman\Std::println(sprintf('  started %d server(s) (base :%d)', count(self::$servers), $base_port), self::ANSI_CYAN);
	}

	/**
	 * --serve で起動したサーバを停止する（冪等）。
	 * proc_terminate では php -S の worker 子が残ることがあるため、ポート＋雛形一致でも掃除する。
	 */
	public static function stop_servers(): void{
		if(empty(self::$servers)){
			return;
		}
		$servers = self::$servers;
		self::$servers = []; // 再入・二重実行を防ぐ
		foreach($servers as $s){
			if(is_resource($s['proc'])){
				@proc_terminate($s['proc']);
				@proc_close($s['proc']);
			}
		}
		foreach($servers as $s){
			self::free_serve_port((int)$s['port'], (string)$s['cmd']);
		}
		// 全て落としたので、次回が掃除すべき孤児は無い
		self::clear_serve_ledger();
	}

	/**
	 * 雛形から「ポートに依存しない一致判定用シグネチャ」を作る。
	 * {port} 以降(通常は router スクリプトのパス)を使い、無ければ雛形全体。
	 */
	private static function serve_signature(string $cmd_tpl): string{
		$pos = strpos($cmd_tpl, '{port}');
		$sig = ($pos !== false) ? substr($cmd_tpl, $pos + 6) : $cmd_tpl;
		// ps 出力ではシェルが引用符を除去するため、一致判定用に引用符を落とす
		// （雛形が escapeshellarg 済みパスを含む場合に ps とマッチしなくなるのを防ぐ）
		$sig = str_replace(['"', "'"], '', $sig);
		return trim($sig);
	}

	/**
	 * 外部コマンドを実行する。
	 * testman は警告も例外化する error handler を張っており `@` が効かないため、ここで受け止める。
	 * 掃除処理の途中で ErrorException が飛ぶと、サーバを残したまま終了してしまう。
	 */
	private static function sh(string $cmd): string{
		try{
			return (string)@shell_exec($cmd);
		}catch(\Throwable $e){
			return ''; // ps/lsof/kill が無い・実行できない環境では何もしない
		}
	}

	/**
	 * 起動したサーバを記録する台帳のパス。sig(router パス) + cwd 毎に分ける。
	 */
	private static function serve_ledger_path(string $sig, string $cwd): string{
		return sys_get_temp_dir().'/testman-serve-'.md5($sig.'|'.$cwd).'.json';
	}

	/**
	 * 現在起動しているサーバの pid/port を台帳へ書き出す。
	 * 中断(SIGKILL 含む)されても次回が「自分が立てたサーバ」だけを特定できるようにするため、
	 * 起動の度に更新する。
	 */
	private static function write_serve_ledger(string $sig): void{
		if(self::$serve_ledger === ''){
			return;
		}
		$servers = [];
		foreach(self::$servers as $s){
			if(!empty($s['pid'])){
				$servers[] = ['pid' => (int)$s['pid'], 'port' => (int)$s['port']];
			}
		}
		@file_put_contents(self::$serve_ledger, json_encode(['sig' => $sig, 'servers' => $servers]));
	}

	/**
	 * 台帳を削除する（全て停止し終えた後）。
	 */
	private static function clear_serve_ledger(): void{
		if(self::$serve_ledger !== '' && is_file(self::$serve_ledger)){
			@unlink(self::$serve_ledger);
		}
	}

	/**
	 * 前回の中断で残った「testman 自身が起動したサーバ」だけを停止する。
	 *
	 * 台帳に記録した pid/port だけを対象にするため、手動で立てたサーバ
	 * (例: ebi の cmdman ebi.Dt::serve start)には触れない。
	 * pid 再利用で無関係なプロセスを落とさないよう、コマンドラインの sig 一致も確認する。
	 * ps/kill が無い環境では何もしない。
	 */
	private static function kill_orphan_servers(string $sig): void{
		if($sig === '' || self::$serve_ledger === '' || !is_file(self::$serve_ledger)){
			return;
		}
		$ledger = json_decode((string)@file_get_contents(self::$serve_ledger), true);
		$self = getmypid();

		if(is_array($ledger) && ($ledger['sig'] ?? '') === $sig){
			foreach((array)($ledger['servers'] ?? []) as $s){
				$pid = (int)($s['pid'] ?? 0);

				if($pid > 0 && $pid !== $self && strpos(self::sh(sprintf('ps -o command= -p %d 2>/dev/null', $pid)), $sig) !== false){
					self::sh(sprintf('kill %d 2>/dev/null', $pid));
				}
				// master を落としても worker(php -S の子)がポートを掴んだまま残ることがある
				if(($port = (int)($s['port'] ?? 0)) > 0){
					self::free_serve_port($port, $sig);
				}
			}
		}
		self::clear_serve_ledger();
	}

	/**
	 * 指定ポートを掴む「シグネチャ一致プロセス」だけを停止する。
	 * lsof/ps/kill が無い環境では何もしない（起動できていれば通常存在する）。
	 */
	private static function free_serve_port(int $port, string $sig): void{
		if($sig === ''){
			return;
		}
		$pids = trim(self::sh(sprintf('lsof -ti tcp:%d 2>/dev/null', $port)));
		if($pids === ''){
			return;
		}
		foreach(preg_split('/\s+/', $pids) as $pid){
			$pid = (int)$pid;
			if($pid <= 0){
				continue;
			}
			$cmdline = self::sh(sprintf('ps -o command= -p %d 2>/dev/null', $pid));
			if(strpos($cmdline, $sig) !== false){
				self::sh(sprintf('kill %d 2>/dev/null', $pid));
			}
		}
	}

	/**
	 * ポートへ TCP 接続できるか（listen 開始していれば true）。
	 * testman は set_error_handler で警告も例外化するため、接続拒否(想定内)を握りつぶす。
	 */
	private static function tcp_open(int $port, float $timeout = 0.5): bool{
		try{
			$c = @stream_socket_client('tcp://127.0.0.1:'.$port, $errno, $errstr, $timeout);
		}catch(\Throwable $e){
			$c = false;
		}
		if($c !== false){
			fclose($c);
			return true;
		}
		return false;
	}

	/**
	 * ポートへ TCP 接続できるまで待つ（既定 15 秒。中断されたら即抜ける）。
	 * php -S が listen 開始したことを確認する readiness 判定（bind レース対策）。
	 */
	private static function wait_tcp(int $port, int $timeout_sec = 15): void{
		$deadline = microtime(true) + $timeout_sec;
		while(microtime(true) < $deadline){
			if(self::$interrupted || self::tcp_open($port)){
				return;
			}
			usleep(50000); // 50ms
		}
	}

	/**
	 * --serve-port auto: base+0..base+(count-1) が全て bind 可能な連続ブロックの base を探す。
	 * worker のアクセス先が base+worker_id で連続前提のため、バラバラの空きではなく連続ブロックが要る。
	 * 全ポートを同時に掴んで空きを確認してから解放する（瞬間的な空き確認）。見つからなければ start を返す。
	 */
	private static function find_free_base_port(int $count, int $start = 8888, int $end = 9800): int{
		for($base = $start; $base + $count - 1 <= $end; $base++){
			$socks = [];
			$ok = true;
			for($i = 0; $i < $count; $i++){
				// testman の error handler が警告を例外化するため try/catch で握る
				try{
					$s = @stream_socket_server('tcp://127.0.0.1:'.($base + $i), $errno, $errstr);
				}catch(\Throwable $e){
					$s = false;
				}
				if($s === false){
					$ok = false;
					break;
				}
				$socks[] = $s;
			}
			foreach($socks as $s){
				@fclose($s);
			}
			if($ok){
				return $base;
			}
		}
		return $start; // フォールバック（衝突時は起動待ち(TCP)のタイムアウトで顕在化）
	}

	/**
	 * 逐次実行
	 */
	private static function run_sequential(array $test_list): void{
		$testcnt = sizeof($test_list);
		$cnt = 0;
		$pass_cnt = $fail_cnt = 0;
		$prev_test = ''; // 直前に実行したテスト（相対パス）。--fail-fast 停止時に表示する。

		foreach($test_list as $test_path){
			if(self::$interrupted){
				break;
			}

			$cnt++;
			$test_short = self::short_name($test_path);

			$progress_line = self::render_progress($cnt, $testcnt, $pass_cnt, $fail_cnt, $test_short);
			$cols = \testman\Std::cols();
			if($cols > 0){
				$progress_line = \testman\Std::truncate_visible($progress_line, $cols - 1);
			}
			\testman\Std::p("\r\033[2K".$progress_line);

			[$test_name, $res] = self::exec($test_path);

			if($res[0] == 1){
				$pass_cnt++;
			}else{
				$fail_cnt++;
				// --retry 時は「後でリトライ」なので実行中の確定失敗表示は出さない（最終結果に委ねる）。
				if(!self::$retry_enabled){
					$fail_msg = '  '.$test_name.':'.$res[3];
					\testman\Std::p("\r\033[2K");
					\testman\Std::println($fail_msg, self::ANSI_RED);
				}
				// --fail-fast: 最初の失敗で残りを実行せず停止する。直前テストと一覧内の位置も記録する。
				// 逐次は実行順＝一覧順なので $cnt がそのまま「何個目のテストファイルか」になる。
				if(self::$fail_fast){
					self::$fail_fast_triggered = true;
					self::$fail_fast_failed_test = $test_name;
					self::$fail_fast_prev_test = $prev_test;
					self::$fail_fast_total = $testcnt;
					self::$fail_fast_failed_pos = $cnt;
					self::$fail_fast_prev_pos = ($prev_test !== '') ? $cnt - 1 : 0;
				}
			}
			self::$resultset[$test_name] = $res;

			if(self::$fail_fast_triggered){
				break;
			}
			$prev_test = $test_name; // 次イテレーションのための「直前テスト」（相対パス）
		}

		\testman\Std::p("\r\033[2K");
	}

	/**
	 * --serve の base サーバ(slot 0=TESTMAN_WORKER_ID なし)が生きているか確認し、落ちていれば復旧する。
	 * --retry の直列再実行が base サーバへ do_post するための前提を保証する。
	 * --serve 未使用(base_port 未設定)なら何もしない。
	 */
	private static function ensure_base_server(): void{
		if(self::$serve_base_port <= 0 || self::$serve_cmd_tpl === ''){
			return; // --serve 未使用
		}
		$port = self::$serve_base_port;
		if(self::tcp_open($port)){
			return; // 生存
		}

		\testman\Std::println_warning(sprintf('  base server :%d is down before retry — restarting', $port));

		$sig = self::serve_signature(self::$serve_cmd_tpl);
		self::free_serve_port($port, $sig);

		$env = getenv();
		$env['TESTMAN_DOCROOT'] = self::$serve_cwd;
		unset($env['TESTMAN_WORKER_ID']); // base は worker id なし

		$cmd = str_replace('{port}', (string)$port, self::$serve_cmd_tpl);
		$proc = @proc_open(
			$cmd,
			[0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'a'], 2 => ['file', '/dev/null', 'a']],
			$pipes,
			self::$serve_cwd,
			$env
		);
		if(is_resource($proc)){
			$status = @proc_get_status($proc);
			self::$servers[] = ['proc' => $proc, 'pid' => (int)($status['pid'] ?? 0), 'port' => $port, 'cmd' => $sig];
			self::write_serve_ledger($sig);
			self::wait_tcp($port);
		}
		if(!self::tcp_open($port)){
			throw new \RuntimeException(sprintf('testman: base server :%d could not be restarted for --retry', $port));
		}
	}

	/**
	 * 失敗/例外になったテストを再実行して救済する（--retry N）。
	 *
	 * 並列実行では CPU 競合等で重いテストが稀に落ちる（負荷 flaky）。これを親プロセスで
	 * 直列（＝低競合）に再実行して回復させる。各再実行の前に fixture を再適用し、exec() が
	 * __setup__ 連鎖込みでクリーンに走らせるため、蓄積状態に依存しない。
	 * exec() は resultset[test_name] を上書きするので、回復したものは pass に変わる。
	 */
	private static function retry_failed(int $retry): void{
		$fixture = \testman\Conf::find_settings_path('fixture.php');

		// --retry は wid=0(メインプロセス)から base サーバ(:base+0)へ do_post する。並列実行中に
		// base が落ちていると全 retry が「接続不能」で失敗し、フレークが救済できないどころか
		// 原因が見えにくい大量エラーになる。retry 開始前に base の生存を確認し、必要なら復旧する。
		self::ensure_base_server();

		// retry 開始時点で落ちていたテスト（＝救済対象）を記録し、後で結果を可視化する
		$initial_failed = [];
		foreach(self::$resultset as $name => $info){
			if(($info[0] ?? 1) !== 1){
				$initial_failed[$name] = true;
			}
		}

		for($round = 1; $round <= $retry; $round++){
			$targets = [];
			foreach(self::$resultset as $name => $info){
				if(($info[0] ?? 1) !== 1 && isset(self::$test_paths[$name]) && is_file(self::$test_paths[$name])){
					$targets[$name] = self::$test_paths[$name];
				}
			}
			if(empty($targets)){
				break;
			}

			\testman\Std::println();
			\testman\Std::println_info(sprintf('Retry %d/%d: re-running %d failed test(s)...', $round, $retry, count($targets)));

			foreach($targets as $path){
				if(self::$interrupted){
					break;
				}
				if($fixture !== null){
					ob_start();
					include($fixture); // fixture 再適用でクリーンにする
					ob_end_clean();
				}
				self::exec($path); // resultset[short_name] を上書き更新
			}
		}

		// 救済結果を可視化（慢性 flaky の増加に気づけるように。緑に埋もれさせない）
		if(!empty($initial_failed)){
			$rescued = $still = 0;
			foreach(array_keys($initial_failed) as $name){
				if((self::$resultset[$name][0] ?? 0) === 1){
					$rescued++;
				}else{
					$still++;
				}
			}
			if($rescued > 0){
				\testman\Std::println_info(sprintf(
					'Rescued %d flaky test(s) on retry%s',
					$rescued,
					$still > 0 ? sprintf(' (%d still failing)', $still) : ''
				));
			}
		}
	}

	/**
	 * 並列実行
	 */
	private static function run_parallel(array $test_list, int $workers): array{
		$results = [];
		$running = [];
		$testcnt = count($test_list);
		$completed = 0;
		$pass_cnt = $fail_cnt = 0;
		$last_completed = ''; // 直前に完了したテスト（相対パス）。--fail-fast 停止時に表示する。

		// テスト名 → 一覧内の位置(1始まり)。並列は完了順が不定なので「何個目のテストファイルか」は
		// 一覧(=discover 順)上の位置で示す。--fail-fast 停止時の [n/total] 表示に使う。
		$pos_map = [];
		foreach($test_list as $i => $tp){
			$pos_map[self::short_name($tp)] = $i + 1;
		}

		// テストをキューに入れる
		$queue = $test_list;

		// worker slot プール: 並列度 N に対して 1..N の slot ID を発行・回収する。
		// 同じ slot ID を持つプロセスは同時に走らないため、worker が SQLite ファイル等を
		// slot ID で名前分けすれば書き込み競合を避けられる。
		$available_slots = range(1, $workers);

		while(!empty($queue) || !empty($running)){
			// 中断チェック - 新規ワーカーは起動しない
			// --fail-fast で失敗を検知した場合も同様に新規起動を止め、実行中のものは待つ。
			if(self::$interrupted || self::$fail_fast_triggered){
				$queue = []; // キューをクリア
			}

			// ワーカーを起動
			while(count($running) < $workers && !empty($queue) && !self::$interrupted && !self::$fail_fast_triggered){
				$test_path = array_shift($queue);
				$test_name = self::short_name($test_path);
				$slot_id = array_shift($available_slots);

				// 一時ファイルで結果を受け取る
				$tmp_file = sys_get_temp_dir().'/testman_'.md5($test_path).'.json';

				// サブプロセスでテストを実行 (TESTMAN_WORKER_ID で slot ID を渡す)
				$cmd = sprintf(
					'TESTMAN_WORKER_ID=%d php -r %s %s %s 2>&1',
					$slot_id,
					escapeshellarg(self::get_worker_code()),
					escapeshellarg($test_path),
					escapeshellarg($tmp_file)
				);

				$proc = proc_open($cmd, [
					0 => ['pipe', 'r'],
					1 => ['pipe', 'w'],
					2 => ['pipe', 'w']
				], $pipes);

				if(is_resource($proc)){
					stream_set_blocking($pipes[1], false);
					stream_set_blocking($pipes[2], false);
					$running[] = [
						'proc' => $proc,
						'pipes' => $pipes,
						'test_path' => $test_path,
						'test_name' => $test_name,
						'tmp_file' => $tmp_file,
						'slot_id' => $slot_id,
						'start' => microtime(true)
					];
				}else{
					// 起動失敗時は slot を戻す
					$available_slots[] = $slot_id;
				}
			}

			// 完了したプロセスをチェック
			foreach($running as $key => $job){
				$status = proc_get_status($job['proc']);

				if(!$status['running']){
					// 出力をキャプチャ
					$stdout = stream_get_contents($job['pipes'][1]);
					$stderr = stream_get_contents($job['pipes'][2]);

					fclose($job['pipes'][0]);
					fclose($job['pipes'][1]);
					fclose($job['pipes'][2]);
					$exit_code = proc_close($job['proc']);

					$completed++;
					self::$test_paths[$job['test_name']] = $job['test_path'];

					// 結果を読み取る
					if(is_file($job['tmp_file'])){
						$result = json_decode(file_get_contents($job['tmp_file']), true);
						@unlink($job['tmp_file']);

						if($result){
							$results[$job['test_name']] = $result;
							if($result[0] == 1){
								$pass_cnt++;
							}else{
								$fail_cnt++;
							}
						}else{
							$error_msg = 'Failed to parse result';
							if(!empty($stderr)) $error_msg .= ': '.$stderr;
							$results[$job['test_name']] = [-2, 0, $job['test_path'], 0, $error_msg];
							$fail_cnt++;
						}
					}else{
						$error_msg = 'Result file not found (exit='.$exit_code.')';
						if(!empty($stderr)) $error_msg .= ': '.substr($stderr, 0, 200);
						if(!empty($stdout)) $error_msg .= ' stdout: '.substr($stdout, 0, 200);
						$results[$job['test_name']] = [-2, 0, $job['test_path'], 0, $error_msg];
						$fail_cnt++;
					}

					// --fail-fast: この job が失敗なら以降の新規起動を止める（実行中は待つ）。
					// 並列では実行順が不定なため「直前に完了したテスト」を直前テストとして記録する。
					// 既に別 job で停止済みなら最初の引き金を保持する（上書きしない）。
					if(self::$fail_fast && ($results[$job['test_name']][0] ?? 1) !== 1){
						if(!self::$fail_fast_triggered){
							self::$fail_fast_failed_test = $job['test_name'];
							self::$fail_fast_prev_test = $last_completed;
							self::$fail_fast_total = $testcnt;
							self::$fail_fast_failed_pos = $pos_map[$job['test_name']] ?? 0;
							self::$fail_fast_prev_pos = ($last_completed !== '') ? ($pos_map[$last_completed] ?? 0) : 0;
						}
						self::$fail_fast_triggered = true;
					}

					// プログレス表示
					// --retry 時は失敗を「確定 ✗」ではなく「後でリトライ ⟳」（黄）として見せる。
					$fail_color = self::$retry_enabled ? self::ANSI_YELLOW : self::ANSI_RED;
					$fail_mark  = self::$retry_enabled ? '⟳' : '✗';
					$progress = sprintf(
						"[%d/%d] %s %d%% \033[%sm%d ✓\033[0m \033[%sm%d %s\033[0m",
						$completed, $testcnt,
						str_repeat('█', (int)(($completed / $testcnt) * self::PROGRESS_WIDTH)).
						str_repeat('░', self::PROGRESS_WIDTH - (int)(($completed / $testcnt) * self::PROGRESS_WIDTH)),
						(int)(($completed / $testcnt) * 100),
						self::ANSI_GREEN, $pass_cnt,
						$fail_color, $fail_cnt, $fail_mark
					);
					$cols = \testman\Std::cols();
					if($cols > 0){
						$progress = \testman\Std::truncate_visible($progress, $cols - 1);
					}
					\testman\Std::p("\r\033[2K".$progress);

					// slot を pool に返却して再利用可能にする
					$available_slots[] = $job['slot_id'];
					unset($running[$key]);

					// 次に完了する job から見た「直前に完了したテスト」として記録する
					$last_completed = $job['test_name'];
				}
			}

			// CPU負荷軽減
			if(!empty($running)){
				usleep(10000); // 10ms
			}
		}

		\testman\Std::println();
		return $results;
	}

	/**
	 * ワーカー用のPHPコード
	 */
	private static function get_worker_code(): string{
		$phar = \Phar::running(false);
		if(empty($phar)){
			$phar = __DIR__.'/../../main.php';
		}
		$cwd = \testman\Finder::cwd();

		// 親プロセスでパスを解決しておく
		$settings_path = \testman\Conf::find_settings_path('settings.php');
		$lib_dir = \testman\Conf::find_settings_path('lib');
		if($lib_dir !== null){
			$lib_dir = realpath($lib_dir);
		}
		$resources_dir = \testman\Conf::find_settings_path('resources');
		if($resources_dir !== null){
			$resources_dir = realpath($resources_dir);
		}

		return '
			error_reporting(E_ALL);
			ini_set("display_errors", "Off");

			$test_path = $argv[1] ?? "";
			$tmp_file = $argv[2] ?? "";

			if(empty($test_path) || empty($tmp_file)){
				exit(1);
			}

			// カレントディレクトリを親プロセスと同じにする
			chdir('.var_export($cwd, true).');

			// bootstrap/autoload読み込み
			$bootstrap_files = ['.var_export($cwd, true).'."/bootstrap.php", '.var_export($cwd, true).'."/vendor/autoload.php"];
			foreach($bootstrap_files as $f){
				if(is_file($f)){
					ob_start();
					include_once($f);
					ob_end_clean();
					break;
				}
			}

			try{
				require_once('.var_export($phar, true).');

				// settings.php読み込み（fixture.phpは親で1回のみ実行済み）
				$settings_path = '.var_export($settings_path, true).';
				if($settings_path !== null){
					ob_start();
					include_once($settings_path);
					ob_end_clean();
				}

				// testman.resources パス設定
				$resources_dir = '.var_export($resources_dir, true).';
				if($resources_dir !== null){
					\testman\Conf::set(["resources_dir" => $resources_dir]);
				}

				// testman.lib オートローダー登録
				$lib_dir = '.var_export($lib_dir, true).';
				if($lib_dir !== null){
					$bs = chr(92); // backslash
					spl_autoload_register(function($class) use ($lib_dir, $bs){
						$cp = str_replace($bs,"/",(substr($class,0,1) == $bs ? substr($class,1) : $class));
						if(strpos($cp,"test/") === 0 && is_file($f=($lib_dir."/".substr($cp,5).".php"))){
							require_once($f);
							if(class_exists($class,false) || interface_exists($class,false) || trait_exists($class,false)){
								return true;
							}
						}
						return false;
					},true,false);
				}

				ob_start();
				\testman\Runner::exec_single($test_path);
				ob_end_clean();
			}catch(\Throwable $e){
				@file_put_contents($tmp_file, json_encode([-2, 0, $test_path, $e->getLine(), (string)$e]));
				exit(1);
			}
		';
	}

	/**
	 * worker 毎の環境を seed するサブプロセス用の PHP コード。
	 * fixture.php を新しいプロセスで実行するだけ（DB接続はプロセス毎に張り直されるため、
	 * TESTMAN_WORKER_ID を見てフレームワークが worker 毎の DB を掴む）。テスト実行はしない。
	 */
	private static function get_seed_code(): string{
		$phar = \Phar::running(false);
		if(empty($phar)){
			$phar = __DIR__.'/../../main.php';
		}
		$cwd = \testman\Finder::cwd();
		$fixture_path = \testman\Conf::find_settings_path('fixture.php');
		$lib_dir = \testman\Conf::find_settings_path('lib');
		if($lib_dir !== null){
			$lib_dir = realpath($lib_dir);
		}
		$resources_dir = \testman\Conf::find_settings_path('resources');
		if($resources_dir !== null){
			$resources_dir = realpath($resources_dir);
		}

		return '
			error_reporting(E_ALL);
			ini_set("display_errors", "Off");

			chdir('.var_export($cwd, true).');

			$bootstrap_files = ['.var_export($cwd, true).'."/bootstrap.php", '.var_export($cwd, true).'."/vendor/autoload.php"];
			foreach($bootstrap_files as $f){
				if(is_file($f)){
					ob_start();
					include_once($f);
					ob_end_clean();
					break;
				}
			}

			try{
				require_once('.var_export($phar, true).');

				$resources_dir = '.var_export($resources_dir, true).';
				if($resources_dir !== null){
					\testman\Conf::set(["resources_dir" => $resources_dir]);
				}

				$lib_dir = '.var_export($lib_dir, true).';
				if($lib_dir !== null){
					$bs = chr(92);
					spl_autoload_register(function($class) use ($lib_dir, $bs){
						$cp = str_replace($bs,"/",(substr($class,0,1) == $bs ? substr($class,1) : $class));
						if(strpos($cp,"test/") === 0 && is_file($f=($lib_dir."/".substr($cp,5).".php"))){
							require_once($f);
							if(class_exists($class,false) || interface_exists($class,false) || trait_exists($class,false)){
								return true;
							}
						}
						return false;
					},true,false);
				}

				$fixture_path = '.var_export($fixture_path, true).';
				if($fixture_path !== null){
					ob_start();
					include($fixture_path);
					ob_end_clean();
				}
			}catch(\Throwable $e){
				fwrite(STDERR, (string)$e);
				exit(1);
			}
		';
	}

	/**
	 * 並列実行の前に、worker スロット 1..N の環境を fixture で seed する（--seed-workers）。
	 * 各スロットを TESTMAN_WORKER_ID=<slot> のサブプロセスで並列に実行する。
	 * HTTP サーバを worker 毎に分ける構成（DB/ストレージも worker 毎）で、各 worker の
	 * DB を事前に用意するのに使う。fixture が無ければ何もしない。
	 */
	private static function seed_workers(int $workers): void{
		if(\testman\Conf::find_settings_path('fixture.php') === null){
			return;
		}
		$code = self::get_seed_code();

		$procs = [];
		for($slot = 1; $slot <= $workers; $slot++){
			$cmd = sprintf('TESTMAN_WORKER_ID=%d php -r %s', $slot, escapeshellarg($code));
			$p = proc_open($cmd, [1 => ['pipe','w'], 2 => ['pipe','w']], $pipes);
			if(is_resource($p)){
				stream_set_blocking($pipes[2], false);
				$procs[$slot] = ['proc' => $p, 'pipes' => $pipes, 'err' => ''];
			}
		}

		$total = count($procs);
		$done = 0;
		$failed = [];
		$spin = ['⠋','⠙','⠹','⠸','⠼','⠴','⠦','⠧','⠇','⠏']; // スピナー（並列で動いてる感）
		$tick = 0;
		while(!empty($procs)){
			foreach($procs as $slot => $job){
				$procs[$slot]['err'] .= (string)stream_get_contents($job['pipes'][2]);
				if(!proc_get_status($job['proc'])['running']){
					$procs[$slot]['err'] .= (string)stream_get_contents($job['pipes'][2]);
					fclose($job['pipes'][1]);
					fclose($job['pipes'][2]);
					if(proc_close($job['proc']) !== 0){
						$failed[$slot] = $procs[$slot]['err'];
					}
					unset($procs[$slot]);
					$done++;
				}
			}
			// 毎ポーリングでスピナー＋バーを更新（完了を待つ間も回り続ける）
			$w = 16; $f = (int)($done * $w / max($total, 1));
			$bar = str_repeat('█', $f).str_repeat('░', $w - $f);
			\testman\Std::p(sprintf("\r  \033[%sm%s\033[0m seeding worker envs \033[90m[\033[0m%s\033[90m]\033[0m %d/%d",
				self::ANSI_CYAN, $spin[$tick % 10], $bar, $done, $total));
			$tick++;
			if(!empty($procs)){
				usleep(80000);
			}
		}
		\testman\Std::p("\r\033[2K");

		if(!empty($failed)){
			\testman\Std::println_danger(sprintf('Worker seeding failed on slot(s): %s', implode(', ', array_keys($failed))));
			foreach($failed as $slot => $err){
				\testman\Std::println_danger(sprintf('  [w%d] %s', $slot, substr(trim($err), 0, 300)));
			}
		}else{
			\testman\Std::println(sprintf("  \033[%sm✓\033[0m seeded %d worker env(s)", self::ANSI_GREEN, $total));
		}
	}

	/**
	 * 単一テストを実行（並列用）
	 */
	public static function exec_single(string $test_path): void{
		$tmp_file = $GLOBALS['argv'][2] ?? '';

		self::$vars = [];
		self::$current_test = $test_path;

		try{
			ob_start();
			self::exec_setup_teardown($test_path, true);
			$test_exec_start_time = microtime(true);

			foreach(self::$vars as $k => $v){
				$$k = $v;
			}
			include($test_path);
			ob_get_clean();

			$res = [1, round(microtime(true) - $test_exec_start_time, 3)];
		}catch(\testman\AssertFailure $e){
			[$debug] = $e->getTrace();
			$res = [-1, 0, $debug['file'], $debug['line'], $e->getMessage(), $e->expectation(), $e->result(), $e->has()];
			ob_end_clean();
		}catch(\Throwable $e){
			$res = [-2, 0, $e->getFile(), $e->getLine(), (string)$e];
			ob_end_clean();
		}

		self::exec_setup_teardown($test_path, false);
		file_put_contents($tmp_file, json_encode($res));
	}

	private static function vars_type_validation(string $type, string $name, $var): void{
		$is_a = false;
		if(substr($type,-2) == '[]'){
			$is_a = true;
			$type = substr($type,0,-2);
		}
		if($is_a && !is_array($var)){
			throw new \testman\DefinedVarsInvalidTypeException('expects '.$name.' to be array');
		}
		foreach((($is_a) ? $var : [$var]) as $v){
			switch($type){
				case 'string':
					if(!is_string($v)){
						throw new \testman\DefinedVarsInvalidTypeException($name.' must be an '.$type);
					}
					break;
				case 'integer':
				case 'int':
					if(!is_int($v)){
						throw new \testman\DefinedVarsInvalidTypeException($name.' must be an '.$type);
					}
					break;
				case 'float':
					if(!is_float($v)){
						throw new \testman\DefinedVarsInvalidTypeException($name.' must be an '.$type);
					}
					break;
				case 'bool':					
				case 'boolean':
					if(!is_bool($v)){
						throw new \testman\DefinedVarsInvalidTypeException($name.' must be an '.$type);
					}
					break;
				default:
					if(!is_object($v)){
						throw new \testman\DefinedVarsInvalidTypeException($name.' must be an '.$type);
					}
					if(!($v instanceof $type)){
						throw new \testman\DefinedVarsInvalidTypeException($name.'('.get_class($v).') must be an '.$type);
					}
			}
		}
	}
	private static function exec_include(bool $_is_setup, array $_inc, array $_var_types): void{
		extract(self::$vars);
		include($_inc['path']);
			
		if($_is_setup){
			$_getvars = get_defined_vars();

			foreach($_inc['vars'] as $k){
				$type = $_var_types[$k]['type'];
					
				if(!isset($_getvars[$k])){
					throw new \testman\DefinedVarsRequireException($k.' required');
				}
				self::vars_type_validation($type,$k,$_getvars[$k]);
				self::$vars[$k] = $_getvars[$k];
			}
		}
	}
	private static function exec_setup_teardown(string $test_file, bool $is_setup): void{
		[$var_types, $inc_list, $target_dir] = \testman\Finder::setup_teardown_files($test_file,$is_setup);
			
		foreach($inc_list as $inc){
			self::exec_include($is_setup,$inc,$var_types);
		}
	}
	public static function short_name(string $test_file): string{
		return str_replace(\testman\Finder::cwd().DIRECTORY_SEPARATOR,'',$test_file);
	}

	/**
	 * 最後のディレクトリ/ファイル名のみを取得（プログレス表示用）
	 */
	private static function last_dir_filename(string $path): string{
		$parts = explode('/', $path);
		$count = count($parts);
		if($count >= 2){
			return $parts[$count - 2].'/'.$parts[$count - 1];
		}
		return $path;
	}
	private static function exec(string $test_file): array{
		self::$vars = [];
		self::$current_test = $test_file;
		$res = null;

		\testman\Conf::push();
		try{
			try{
				ob_start();
				self::exec_setup_teardown($test_file,true);
				$test_exec_start_time = microtime(true);

				foreach(self::$vars as $k => $v){
					$$k = $v;
				}
				include($test_file);
				$rtn = ob_get_clean();

				if(preg_match('/(Parse|Fatal) error:.+/',$rtn,$m)){
					$err = (preg_match('/syntax error.+code on line\s*(\d+)/',$rtn,$line) ?
							'Parse error: syntax error '.$test_file.' code on line '.$line[1]
							: $m[0]);
					throw new \RuntimeException($err);
				}
				$res = [1,(round(microtime(true) - $test_exec_start_time,3))];
			}catch(\testman\AssertFailure $e){
				list($debug) = $e->getTrace();
				$res = [-1,0,$debug['file'],$debug['line'],$e->getMessage(),$e->expectation(),$e->result(),$e->has()];
				ob_end_clean();
			}catch(\testman\DefinedVarsRequireException $e){
				list($debug) = $e->getTrace();
				if(!isset($res) && $debug['file'] === __FILE__ && isset($debug['args'][1]['path'])){
					$res = [-2, 0, $debug['args'][1]['path'], 0, ((string)$e)];
				}
			}catch(\Throwable $e){
				$trace = $e->getTrace();
				$root = preg_replace('/^phar:\/\/(.+?)\/src\/testman\/.+$/','\\1',__FILE__);

				for($i=sizeof($trace);$i>=0;$i--){
					if(isset($trace[$i]['file']) && strpos($trace[$i]['file'],$root) === false){
						$res = [-2,0,$trace[$i]['file'],$trace[$i]['line'],((string)$e).PHP_EOL.$trace[$i]['file'].PHP_EOL.$root];
						break;
					}
				}
				if(!isset($res)){
					$res = [-2,0,$e->getFile(),$e->getLine(),((string)$e)];
				}
				ob_end_clean();
			}
			$test_name = self::short_name($test_file);
			self::exec_setup_teardown($test_file,false);

			self::$resultset[$test_name] = $res;
			self::$test_paths[$test_name] = $test_file;
			return [$test_name, $res];
		}finally{
			\testman\Conf::pop();
		}
	}

	/**
	 * 結果を表示して集計を返す
	 */
	private static function print_results(): array{
		$success = $fail = $exception = 0;
		$cwd = \testman\Finder::cwd().DIRECTORY_SEPARATOR;

		\testman\Std::println_info(PHP_EOL.'Results:');

		foreach(self::$resultset as $testfile => $info){
			switch($info[0]){
				case 1:
					$success++;
					break;
				case -1:
					$fail++;
					self::print_failure($testfile, $info, $cwd);
					break;
				case -2:
					$exception++;
					self::print_exception($testfile, $info, $cwd);
					break;
			}
		}
		return [$success, $fail, $exception];
	}

	/**
	 * アサーション失敗の表示
	 */
	private static function print_failure(string $testfile, array $info, string $cwd): void{
		[, $time, $file, $line, $msg, $r1, $r2, $has] = $info;
		$file = str_replace($cwd, '', $file);

		\testman\Std::println();
		\testman\Std::println_primary(' '.$testfile);

		if($testfile != $file){
			\testman\Std::println_white('  ('.$file.')');
		}
		\testman\Std::println_danger('  ['.$line.']: '.$msg);

		if($has){
			self::print_diff('expect', $r1);
			self::print_diff('result', $r2);
		}
	}

	/**
	 * 例外エラーの表示
	 */
	private static function print_exception(string $testfile, array $info, string $cwd): void{
		[, $time, $file, $line, $msg] = $info;
		$file = str_replace($cwd, '', $file);

		$msgarr = explode(PHP_EOL, $msg);
		$summary = array_shift($msgarr);

		\testman\Std::println();
		\testman\Std::println_primary(' '.$testfile);

		if($testfile != $file){
			\testman\Std::println_white('  ('.$file.')');
		}
		\testman\Std::println_danger('  ['.$line.']: '.$summary);
		\testman\Std::println(self::TAB.implode(PHP_EOL.self::TAB, $msgarr));
	}

	/**
	 * 期待値/結果の差分表示
	 */
	private static function print_diff(string $label, $value): void{
		$label = ' '.$label.' ';
		$line_len = self::LINE_WIDTH - strlen(self::TAB) - 3;
		$dashes = str_repeat('-', $line_len - strlen($label));

		\testman\Std::println_white(self::TAB.$dashes.$label.'---');

		ob_start();
		var_dump($value);
		$dump = ob_get_clean();

		\testman\Std::println(self::TAB.str_replace(PHP_EOL, PHP_EOL.self::TAB, $dump));
	}

	/**
	 * サマリ表示
	 */
	private static function print_summary(int $success, int $fail, int $exception, float $start_time, float $exe_time, float $use_memory, bool $interrupted = false, int $total_planned = 0, bool $fail_fast_stopped = false): void{
		\testman\Std::println(str_repeat('=', self::LINE_WIDTH));

		$total = $success + $fail + $exception;
		$status_color = ($fail + $exception > 0) ? self::ANSI_RED : self::ANSI_GREEN;

		if($interrupted){
			$status_color = self::ANSI_YELLOW;
			$summary = sprintf(
				'INTERRUPTED: %d/%d tests run: %d passed, %d failed, %d errors',
				$total, $total_planned, $success, $fail, $exception
			);
		}else if($fail_fast_stopped){
			// --fail-fast で途中停止。残りは未実行なので total/total_planned を併記する。
			$status_color = self::ANSI_RED;
			$summary = sprintf(
				'FAIL-FAST: stopped after first failure — %d/%d tests run: %d passed, %d failed, %d errors',
				$total, $total_planned, $success, $fail, $exception
			);
		}else{
			$summary = sprintf(
				'%d tests: %d passed, %d failed, %d errors',
				$total, $success, $fail, $exception
			);
		}
		$timing = sprintf(
			'(%s / %.03fs / %.02fMB)',
			date('Y-m-d H:i:s', (int)$start_time),
			$exe_time,
			$use_memory
		);

		\testman\Std::println($summary.' '.$timing, $status_color);
	}

	/**
	 * プログレスバーを生成
	 */
	private static function render_progress(int $current, int $total, int $pass, int $fail, string $filename): string{
		$percent = ($total > 0) ? (int)(($current / $total) * 100) : 0;
		$filled = (int)(($current / $total) * self::PROGRESS_WIDTH);
		$empty = self::PROGRESS_WIDTH - $filled;

		// プログレスバー: ████░░░░
		$bar_filled = str_repeat('█', $filled);
		$bar_empty = str_repeat('░', $empty);

		// 色付きプログレスバー
		$bar = "\033[".self::ANSI_GREEN."m".$bar_filled."\033[".self::ANSI_GRAY."m".$bar_empty."\033[0m";

		// カウンター
		$counter = sprintf('[%d/%d]', $current, $total);

		// ステータス (pass/fail)。--retry 時は失敗を「後でリトライ ⟳」（黄）で見せる。
		$status = "\033[".self::ANSI_GREEN."m".$pass." ✓\033[0m";
		if($fail > 0){
			$fc = self::$retry_enabled ? self::ANSI_YELLOW : self::ANSI_RED;
			$fm = self::$retry_enabled ? '⟳' : '✗';
			$status .= " \033[".$fc."m".$fail." ".$fm."\033[0m";
		}

		// ファイル名（最後のディレクトリ/ファイル名のみ）
		$short_filename = self::last_dir_filename($filename);

		$prefix = sprintf('%s %s %3d%% %s ', $counter, $bar, $percent, $status);

		// ターミナル幅に収めてファイル名を切り詰める（折り返しによる表示崩れ対策）
		$cols = \testman\Std::cols();
		if($cols > 0){
			$budget = $cols - self::visible_width($prefix) - 1; // 端での折り返しを避けて1桁マージン
			if($budget > 0 && function_exists('mb_strwidth') && mb_strwidth($short_filename, 'UTF-8') > $budget){
				$short_filename = mb_strimwidth($short_filename, 0, $budget, '…', 'UTF-8');
			}elseif($budget <= 0){
				$short_filename = '';
			}
		}

		return $prefix.$short_filename;
	}

	/**
	 * ANSIエスケープを除いた表示幅を返す
	 */
	private static function visible_width(string $str): int{
		$str = preg_replace('/\033\[[0-9;]*m/', '', $str);
		return function_exists('mb_strwidth') ? mb_strwidth($str, 'UTF-8') : strlen($str);
	}
}
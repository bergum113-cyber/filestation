<?php
/**
 * ★ (2026-12-18 08:33, 650차 펜닐 요청 '인터넷 정보 받기 — 수동은 수동이고(자동이 안 될 경우 대비) 자동으로 다 되었으면'
 *   · 펜닐 결정: 서버가 알아서(따로 등록 없이) · 30분마다)
 *
 * 화면을 열지 않아도 서버가 30분마다 미디어·음악 라이브러리를 돌봄:
 *   ① 자동 다시 읽기 — 라이브러리마다 정한 주기(공통 설정 '자동 다시 읽기')가 지난 것만 다시 읽음(끔이면 안 읽음). 새로 생긴 작품은 그 자리에서 인터넷 정보를 받음(518차 길과 같음)
 *   ② 인터넷 정보 받기 — '자동' 이 켜져 있고(라이브러리 관리 인터넷 정보 받기 상자의 체크) 받을 것이 남았고 지금 돌고 있지 않으면 전체 받기를 시작(갈래마다 따로 — 화면 [시작]과 같음)
 *      [멈춤]을 누른 쪽은 하루 동안 자동으로 다시 시작하지 않음([시작]을 누르면 풀림). 수동 [시작]·[멈춤]은 그대로
 *
 * 방식(따로 등록할 것 없음): 사이트에 오는 아무 요청(5분마다 도는 warmup.bat 포함) 때 config.php 끝에서 poke() — 때가 아니면 파일 하나의 수정 시각만 봄(아주 가벼움).
 *   때가 되면 서버가 자기 자신에게 media_auto.php 요청을 한 번 보냄(비밀 열쇠 + 서버 자신에게서 온 요청만 받음). 그 요청이 응답을 먼저 돌려준 뒤 끝까지 일함 —
 *   부른 요청(warmup·사용자 화면)은 기다리지 않음(연결·첫 줄만 최대 2초)
 * 사람 없이 도는 요청이라 로그인 사용자가 없음 → 폴더 권한 규칙이 없는 곳은 모두 보임(웹하드를 혼자 쓰는 환경 — 받는 것은 정보뿐, 파일은 건드리지 않음)
 */
/*
 * ★ (2026-12-18 09:09, 651차 펜닐 요청 '30분 너무 길어 10분마다 · warmup.bat 같은 것 없이 문제없이 알아서')
 *   스스로 이어 가기: 확인을 마친 그 요청이 10분을 기다렸다가 다음 확인을 스스로 부르고 끝남 → 한번 시작되면 바깥 요청(warmup·사용자)이 없어도 10분마다 계속.
 *   사슬이 끊기면(Apache 재시작 등) 다음에 오는 아무 요청이 poke() 로 다시 시작(때가 지났을 때만). 사슬은 하나만 — 새 확인이 시작되면 옛 사슬은 기다리다 그만둠
 *   (기다리는 동안 Apache 작업 하나를 쥠 — 응답은 이미 보냈으니 부른 쪽과는 상관없음)
 */
class MediaAuto {
    const EVERY = 600;           // ★ (2026-12-18 09:09, 651차 펜닐 요청 '30분 너무 길어 10분마다 · warmup.bat 같은 것 없이 문제없이 알아서') 30분 → 10분
    const STOP_HOLD = 86400;     // [멈춤] 뒤 하루는 자동으로 다시 시작하지 않음

    private static function dir(): string { return defined('DATA_PATH') ? DATA_PATH : (dirname(__DIR__) . '/data'); }
    private static function nextFile(): string { return self::dir() . '/media_auto.next'; }
    private static function stFile(): string { return self::dir() . '/media_auto.json'; }

    public static function state(): array {
        $s = @json_decode((string)@file_get_contents(self::stFile()), true);
        return is_array($s) ? $s : [];
    }
    /** 상태 파일 고치기(잠그고 읽어 고친 뒤 씀) */
    private static function edit(callable $fn): array {
        $f = self::stFile();
        if (!is_dir(dirname($f))) @mkdir(dirname($f), 0755, true);
        $lh = @fopen($f . '.lock', 'c');
        if ($lh) @flock($lh, LOCK_EX);
        $s = self::state();
        $s = $fn($s);
        $tmp = $f . '.tmp' . getmypid();
        if (@file_put_contents($tmp, json_encode($s, JSON_UNESCAPED_UNICODE)) === false || !@rename($tmp, $f)) { @unlink($tmp); }
        if ($lh) { @flock($lh, LOCK_UN); @fclose($lh); }
        return $s;
    }
    private static function token(): string {
        $t = (string)(self::state()['token'] ?? '');
        if (strlen($t) >= 32) return $t;
        $s = self::edit(function ($s) { if (strlen((string)($s['token'] ?? '')) < 32) $s['token'] = bin2hex(random_bytes(24)); return $s; });
        return (string)$s['token'];
    }

    /** 모든 웹 요청에서(config.php 끝). 때가 아니면 파일 수정 시각 하나만 봄 — 실패해도 요청에는 영향 없음 */
    public static function poke(): void {
        if (PHP_SAPI === 'cli' || defined('MEDIA_AUTO_RUN')) return;
        $nf = self::nextFile();
        clearstatcache(true, $nf);
        $due = @filemtime($nf);
        $now = time();
        if ($due !== false && $due > $now) return;
        $lh = @fopen($nf . '.lock', 'c');
        if (!$lh) return;
        if (!flock($lh, LOCK_EX | LOCK_NB)) { fclose($lh); return; }   // 다른 요청이 막 부르는 중
        clearstatcache(true, $nf);
        $due = @filemtime($nf);
        if ($due === false || $due <= $now) {
            if (!is_file($nf)) @file_put_contents($nf, "next\n");
            @touch($nf, $now + self::every());
            clearstatcache(true, $nf);
            if ((int)@filemtime($nf) > $now) self::fire('tick');   // 다음 시각을 못 적었으면(권한 등) 부르지 않음 — 요청마다 부르는 일이 없게
        }
        flock($lh, LOCK_UN);
        fclose($lh);
    }

    /** 서버 자신에게 media_auto.php 요청 — 연결하고 첫 줄(상태)만 읽고 끊음(최대 2초) */
    private static function fire(string $op, array $q = []): bool {   // 720차: 닿았으면(200) true · 종전: void
        $err = '';
        $code = 0;
        try {
            $https = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') || (int)($_SERVER['SERVER_PORT'] ?? 0) === 443;
            $port = (int)($_SERVER['SERVER_PORT'] ?? 0) ?: ($https ? 443 : 80);
            $host = (string)($_SERVER['HTTP_HOST'] ?? ($_SERVER['SERVER_NAME'] ?? ''));
            if (!preg_match('/^[A-Za-z0-9.\-]+(:\d+)?$|^\[[0-9A-Fa-f:.]+\](:\d+)?$/', $host)) $host = '127.0.0.1';
            $addr = (string)($_SERVER['SERVER_ADDR'] ?? '127.0.0.1');
            if ($addr === '' || $addr === '0.0.0.0' || $addr === '::') $addr = '127.0.0.1';
            if (strpos($addr, ':') !== false && $addr[0] !== '[') $addr = '[' . $addr . ']';
            $base = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/'))), '/');
            $path = $base . '/media_auto.php?' . http_build_query(['op' => $op] + $q);
            $ctx = stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false, 'allow_self_signed' => true, 'SNI_enabled' => true, 'peer_name' => preg_replace('/:\d+$/', '', $host)]]);
            $fp = @stream_socket_client(($https ? 'ssl://' : 'tcp://') . $addr . ':' . $port, $en, $es, 2, STREAM_CLIENT_CONNECT, $ctx);
            if (!$fp) { $err = 'connect ' . $en . ' ' . $es; }
            else {
                stream_set_timeout($fp, 2);
                @fwrite($fp, "GET " . $path . " HTTP/1.1\r\nHost: " . $host . "\r\nUser-Agent: Mozilla/5.0 (FileStation media auto)\r\nAccept: */*\r\nX-FS-Auto: " . self::token() . "\r\nConnection: close\r\n\r\n");
                $line = (string)@fgets($fp, 256);
                if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) $code = (int)$m[1]; else $err = 'no reply';
                @fclose($fp);
            }
        } catch (\Throwable $e) { $err = 'fire ' . $e->getMessage(); }
        if ($op === 'tick') self::edit(function ($s) use ($err, $code) { $s['fire_t'] = time(); $s['fire_code'] = $code; $s['fire_err'] = $err === '' && $code !== 200 ? 'HTTP ' . $code : $err; return $s; });
        return $code === 200;
    }

    /**
     * ★ (2026-12-22 22:27, 720차 펜닐 요청 'OPcache 비활성화 원인 보고 개선') OPcache 리셋(Rhymix '캐시파일 재생성' 등)이 이 요청이 끝나기를 기다리는 중인지.
     *   OPcache 는 리셋을 부르면 캐시를 끄고, 그 전에 시작한 요청이 모두 끝나야 비우고 다시 켬(재현) — 오래 도는 요청이 있으면 그동안 모든 사이트가 캐시 없이 돎.
     *   리셋 뒤에 시작한 요청(opcache_enabled=false)은 기다리는 대상이 아님 → false. 그래서 새 요청으로 넘기면 바로 풀리고, 넘겨받은 요청이 또 넘기는 일은 없음
     */
    public static function opcWaiting(): bool {
        if (!function_exists('opcache_get_status')) return false;
        try { $s = @opcache_get_status(false); } catch (\Throwable $e) { return false; }
        return is_array($s) && !empty($s['opcache_enabled']) && !empty($s['restart_pending']);
    }
    /** 720차: 인터넷 정보 받기의 한 갈래를 새 요청으로 이어서(MediaNet::bgRun). 닿지 않으면 false — 부른 쪽이 그대로 계속함 */
    public static function fireShard(string $sec, int $shard, int $gen): bool { return self::fire('shard', ['sec' => $sec, 'shard' => $shard, 'gen' => $gen]); }

    /** [멈춤]·[시작] 표시 — 멈춤이면 하루 동안 자동 시작 안 함 */
    public static function noteStop(string $sec, bool $stopped = true): void {
        $sec = $sec === 'music' ? 'music' : 'video';
        self::edit(function ($s) use ($sec, $stopped) { if ($stopped) $s['stop_' . $sec] = time(); else unset($s['stop_' . $sec]); return $s; });
    }
    /** 화면에 보일 마지막 자동 확인 시각(0 = 아직 없음)과 문제 */
    public static function lastInfo(): array {
        $s = self::state();
        return ['at' => (int)($s['tick_t'] ?? 0), 'err' => (string)($s['fire_err'] ?? '')];
    }

    /** media_auto.php — 서버 자신에게서 온, 열쇠가 맞는 요청만 */
    public static function serve(): void {
        $tok = (string)(self::state()['token'] ?? '');
        $got = (string)($_SERVER['HTTP_X_FS_AUTO'] ?? '');
        $ra = (string)($_SERVER['REMOTE_ADDR'] ?? '');
        $local = in_array($ra, ['127.0.0.1', '::1', (string)($_SERVER['SERVER_ADDR'] ?? '-')], true);
        $op = (string)($_GET['op'] ?? '');
        if (strlen($tok) < 32 || !hash_equals($tok, $got) || !$local || !in_array($op, ['tick', 'shard'], true)) { http_response_code(404); exit; }
        ignore_user_abort(true);
        @set_time_limit(0);
        $resp = 'ok';
        if (function_exists('fastcgi_finish_request')) { header('Content-Type: text/plain'); echo $resp; fastcgi_finish_request(); }
        else {
            while (ob_get_level() > 0) ob_end_clean();
            header('Content-Type: text/plain');
            header('Connection: close');
            header('Content-Length: ' . strlen($resp));
            echo $resp;
            flush();
        }
        $db = JsonDB::getInstance();
        $storage = new Storage();
        $auth = new Auth();
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();   // 사람 없는 요청 — 세션 잠금을 바로 놓음
        $ml = new MediaLibrary($db, $storage, $auth);
        if ($op === 'shard') {
            $sec = (string)($_GET['sec'] ?? '') === 'music' ? 'music' : 'video';
            $shard = (int)($_GET['shard'] ?? -1);
            $gen = (int)($_GET['gen'] ?? 0);
            $st = MediaNet::bgState($sec);
            if (!$st['run'] || $st['gen'] !== $gen || $shard < 0 || $shard >= MediaNet::bgShardsOf($sec)) exit;
            $ml->allowStale = true;   // 화면 [시작]의 갈래와 같음 — 도는 동안 폴더는 다시 읽지 않음
            $ml->allowEmpty = true;
            MediaNet::bgRun($ml, $shard, $gen, $sec);
            exit;
        }
        $chain = bin2hex(random_bytes(8));   // ★ (2026-12-18 09:09, 651차 펜닐 요청 '30분 너무 길어 10분마다 · warmup.bat 같은 것 없이 문제없이 알아서') 이 사슬 표시 — 새 사슬이 생기면 이 사슬은 그만둠
        self::edit(function ($s) use ($chain) { $s['chain'] = $chain; return $s; });
        self::tick($ml);
        self::waitNext($chain);
        exit;
    }

    /** ★ (2026-12-18 09:09, 651차 펜닐 요청 '30분 너무 길어 10분마다 · warmup.bat 같은 것 없이 문제없이 알아서') 확인을 마친 뒤 10분 기다렸다 다음 확인을 스스로 부름(30초마다 깨어 다른 사슬이 생겼는지 봄) */
    private static function every(): int { return defined('MEDIA_AUTO_EVERY') ? max(5, (int)MEDIA_AUTO_EVERY) : self::EVERY; }   // 시험에서만 짧게(정의하지 않으면 10분)
    private static function waitNext(string $chain): void {
        $nf = self::nextFile();
        $next = time() + self::every();
        if (!is_file($nf)) @file_put_contents($nf, "next\n");
        @touch($nf, $next);
        clearstatcache(true, $nf);
        if ((int)@filemtime($nf) !== $next) return;   // 시각을 못 적으면 이어 가지 않음(poke 가 다시 시작)
        while (time() < $next) {
            sleep(max(1, min(30, $next - time())));
            clearstatcache(true, $nf);
            if ((string)(self::state()['chain'] ?? '') !== $chain || (int)@filemtime($nf) !== $next) return;   // 다른 사슬이 시작됨
            if (self::opcWaiting()) break;   // 720차: OPcache 리셋이 이 요청을 기다림 — 남은 시간을 기다리지 않고 새 요청으로 이어감
        }
        @touch($nf, time() + self::every());   // 부르는 동안 poke 가 겹쳐 부르지 않게
        self::fire('tick');
    }

    private static function tick($ml): void {
        $lh = @fopen(self::stFile() . '.run', 'c');
        if (!$lh || !flock($lh, LOCK_EX | LOCK_NB)) { if ($lh) fclose($lh); return; }   // 지난 확인이 아직 도는 중
        $t0 = time();
        self::edit(function ($s) use ($t0) { $s['tick_t'] = $t0; return $s; });
        $rep = ['read' => 0, 'new' => 0, 'start' => []];
        try {
            // ① 자동 다시 읽기 — media_refresh 와 같은 길(주기가 지난 것만, 끔이면 안 읽음)
            foreach ($ml->allLibs() as $lib) {
                $ml->allowStale = false;
                $ml->allowEmpty = false;
                $cf = self::dir() . '/media_cache/lib_' . (int)$lib['id'] . '.json';
                $old = is_file($cf) ? json_decode((string)@file_get_contents($cf), true) : null;
                $m0 = is_file($cf) ? (int)@filemtime($cf) : 0;
                $tL = time();
                for ($i = 0; $i < 200; $i++) {
                    $c = $ml->scanned($lib, false, true);
                    $pend = (int)($c['stat']['tags_pending'] ?? 0) + (int)($c['stat']['walk_pending'] ?? 0);
                    if (!$pend || time() - $tL > 600) break;
                }
                clearstatcache(true, $cf);
                if ((int)@filemtime($cf) === $m0) continue;   // 주기 안 — 안 읽음
                $rep['read']++;
                $oldK = [];
                foreach ((array)($old['items'] ?? []) as $x) if (is_array($x)) $oldK[(string)($x['key'] ?? '')] = true;
                $newK = [];
                foreach ((array)($c['items'] ?? []) as $x) { $k = is_array($x) ? (string)($x['key'] ?? '') : ''; if ($k !== '' && !isset($oldK[$k])) $newK[] = $k; }
                $rep['new'] += count($newK);
                if (MediaNet::autoWants($lib) && MediaNet::autoQueue((int)$lib['id'], $newK)) {
                    $ml->allowStale = true;
                    MediaNet::autoFill($ml, $lib);
                }
            }
            if (MediaNet::sslWarn()) $rep['tls'] = MediaNet::tlsProbe();   // ★ (2026-12-18 10:40, 653차 펜닐 요청 'cacert.pem — 서버 환경에 따라 자동으로 알려 주기') 인증서 경고가 있으면 보안 연결을 한 번 시험 — 고쳐졌으면 경고가 저절로 사라짐
            // ② 인터넷 정보 받기 — 자동이 켜졌고, [멈춤] 뒤 하루가 지났고, 돌고 있지 않고, 받을 것이 남았으면 시작
            $ml->allowStale = true;
            $ml->allowEmpty = true;
            $st0 = self::state();
            foreach (['video', 'music'] as $sec) {
                if (!MediaNet::bgAutoOn($sec)) continue;
                if ($sec === 'music' && (!class_exists('MusicNet') || !MusicNet::on())) continue;
                if ($sec === 'music' && MusicNet::mbHeld()) continue;   // ★ (2026-12-20 11:27, 695차 펜닐 요청 '알아서 안전하게' · 서버 기록 media_2026-12-20.log·bgfill_mu_s0.json) MusicBrainz 쉬는 중이면 음악 받기를 시작하지 않음(10분마다 새 회차가 생기지 않게)
                if (time() - (int)($st0['stop_' . $sec] ?? 0) < self::STOP_HOLD) continue;
                if (MediaNet::bgAlive($sec) > 0) continue;
                $left = 0;
                foreach ($ml->allLibs() as $lib) {
                    if ($sec === 'music' ? ((string)$lib['type'] !== 'music') : (!in_array((string)$lib['type'], ['movie', 'tv', 'home'], true) || !MediaNet::canFill($lib))) continue;
                    $left += count(MediaNet::fillKeys($ml, $lib));
                    if ($left > 0) break;
                }
                if ($left === 0) continue;
                $st = MediaNet::bgStart($sec);
                if (!empty($st['already'])) continue;
                for ($i = 0; $i < MediaNet::bgShardsOf($sec); $i++) self::fire('shard', ['sec' => $sec, 'shard' => $i, 'gen' => (int)$st['gen']]);
                $rep['start'][] = $sec;
            }
        } catch (\Throwable $e) { $rep['err'] = $e->getMessage(); }
        $rep['sec'] = time() - $t0;
        self::edit(function ($s) use ($rep) { $s['tick_rep'] = $rep; $s['tick_end'] = time(); return $s; });
        flock($lh, LOCK_UN);
        fclose($lh);
    }
}

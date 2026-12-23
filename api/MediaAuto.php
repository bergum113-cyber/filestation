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
        if (strlen($tok) < 32 || !hash_equals($tok, $got) || !$local || !in_array($op, ['tick', 'shard', 'thumb'], true)) { http_response_code(404); exit; }   // 723차: thumb 추가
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
        if ($op === 'thumb') { self::thumbRun($ml); exit; }   // 723차: 표지 미리 만들기
        $chain = bin2hex(random_bytes(8));   // ★ (2026-12-18 09:09, 651차 펜닐 요청 '30분 너무 길어 10분마다 · warmup.bat 같은 것 없이 문제없이 알아서') 이 사슬 표시 — 새 사슬이 생기면 이 사슬은 그만둠
        self::edit(function ($s) use ($chain) { $s['chain'] = $chain; return $s; });
        self::tick($ml);
        self::thumbStart();   // 723차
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

    // ===== ★ (2026-12-23 08:22, 723차 펜닐 제보 '스크롤하면 이미지 없는 표시로 있다가 로딩·생성하네 — 원래 백그라운드로 자동으로 되라고 한 거 아니었나') 표지 그림 미리 만들기 =====
    //   종전: 자동 받기는 정보(제목·포스터 주소)만 받고, 그림 파일(포스터 없는 영상의 장면·내 포스터 축소본·MetaTube·애니 표지)은 화면에 보이는 순간에야 만들거나 받았음.
    //   10분 확인이 끝날 때마다 따로 한 요청(op=thumb)이 한 장씩 만듦 — 최근에 들어온 것부터, 사람이 부른 썸네일이 도는 중이면 비켜 줌, 한 장 만든 만큼 쉼.
    //   크기는 실제로 화면을 연 기기의 것만(화면이 목록을 부를 때 tsz 로 알림 — seenSize, 30일). 마친 것은 thumbcache/.media_warm.json 에 적어 다시 보지 않음
    //   (파일이 바뀌면 다시, 14일마다 다시 확인, 썸네일 캐시를 비우면 같이 지워져 처음부터). TMDB·Fanart 포스터는 보는 브라우저가 바로 받으므로 대상 아님
    // ★ (2026-12-23 09:01, 724차 펜닐 요청 '홈/라이브러리 다 백그라운드에서 미리미리 되게 해줘') 723차는 목록·홈의 표지만 → 상세·홈 큰 배경(MetaTube·애니 배경, 연결 안 된 작품의 1280 장면),
    //   이어 보기 그림, 드라마 회차 그림, 배우별 보기 사진, 음악 앨범·가수 그림, 사진 타일까지. 순서: 이어 보기 → 표지 → 배경·회차 → 인터넷 정보 대기 작품 → 배우 사진(하루 한 번 모음)
    private const THUMB_RUN = 480;   // 한 요청이 도는 시간(초) — 남았으면 새 요청으로 이어감
    private const THUMB_SIZES = [400, 640, 960, 1280];   // fs-media.js listThumbSz 와 같음
    /** 화면이 쓰는 카드 그림 크기 기억(하루 한 번만 씀) */
    public static function seenSize(int $sz, string $sec = 'video'): void {
        if (!in_array($sz, self::THUMB_SIZES, true)) return;
        $f = self::dir() . '/media_meta/tsz_' . (in_array($sec, ['music', 'photo'], true) ? $sec : $sz) . '.txt';   // 724차: 음악·사진은 화면을 열었는지만(크기는 늘 같음)
        if (is_file($f) && time() - (int)@filemtime($f) < 86400) return;
        if (!is_dir(dirname($f))) @mkdir(dirname($f), 0755, true);
        @file_put_contents($f, "1\n");
    }
    private static function seenSizes(): array {
        $o = [];
        foreach (self::THUMB_SIZES as $s) { $f = self::dir() . '/media_meta/tsz_' . $s . '.txt'; clearstatcache(true, $f); if (is_file($f) && time() - (int)@filemtime($f) < 30 * 86400) $o[] = $s; }
        return $o;
    }
    private static function seenSec(string $sec): bool { $f = self::dir() . '/media_meta/tsz_' . $sec . '.txt'; clearstatcache(true, $f); return is_file($f) && time() - (int)@filemtime($f) < 30 * 86400; }
    private static function siteThumb(): array {
        $s = @json_decode((string)@file_get_contents(self::dir() . '/site_settings.json'), true);
        $s = is_array($s) ? $s : [];
        return ['on' => !(isset($s['thumbnail_enabled']) && $s['thumbnail_enabled'] === false), 'size' => max(50, min(400, (int)($s['thumbnail_size'] ?? 200))), 'plain' => max(50, min(400, (int)($s['thumbnail_size'] ?? 400)))];   // 목록 보기의 작은 그림 크기(api.php thumbnail 과 같음)
    }
    private static function thumbStart(): void {
        if ((!self::seenSizes() && !self::seenSec('music') && !self::seenSec('photo')) || !self::siteThumb()['on']) return;
        $lh = @fopen(self::stFile() . '.thumb', 'c');
        if (!$lh) return;
        $free = flock($lh, LOCK_EX | LOCK_NB);
        if ($free) flock($lh, LOCK_UN);
        fclose($lh);
        if ($free) self::fire('thumb');
    }
    /** 이어 보기에 나올 만한 파일 — 사용자마다 최근 60개('저장소|경로'). 화면은 그중 볼 수 있는 것 앞쪽만(MediaLibrary::continueWatching) */
    private static function watching(): array {
        $by = [];
        foreach ((array)JsonDB::getInstance()->load('video_progress') as $r) if (is_array($r)) $by[(int)($r['user_id'] ?? 0)][] = [(string)($r['updated_at'] ?? ''), (int)($r['storage_id'] ?? 0) . '|' . ltrim((string)($r['path'] ?? ''), '/')];
        $o = [];
        foreach ($by as $l) { rsort($l); foreach (array_slice($l, 0, 60) as $x) $o[$x[1]] = true; }
        return $o;
    }
    /** ★ (2026-12-23 09:47, 725차 재점검 재현) 그림을 바깥(MetaTube·AniList·음악 그림)에서 받아도 되는지 — '자동'을 껐거나 [멈춤] 뒤 하루 동안은 받지 않음(정보 자동 받기와 같은 기준). 724차까지는 꺼도 받았음 */
    private static function netOk(string $sec): bool { return MediaNet::bgAutoOn($sec) && time() - (int)(self::state()['stop_' . $sec] ?? 0) >= self::STOP_HOLD; }
    private static function thumbRun($ml): void {
        $lh = @fopen(self::stFile() . '.thumb', 'c');
        if (!$lh || !flock($lh, LOCK_EX | LOCK_NB)) { if ($lh) fclose($lh); return; }   // 이미 도는 중
        $t0 = time();
        $again = false;
        $n = ['made' => 0, 'fail' => 0, 'left' => 0];
        $note = '';
        $df = self::dir() . '/thumbcache/.media_warm.json';
        $save = function (array $done) use ($df) {
            $tmp = $df . '.tmp' . getmypid();
            if (@file_put_contents($tmp, json_encode($done)) === false || !@rename($tmp, $df)) @unlink($tmp);
        };
        try {
            $sizes = self::seenSizes();
            $site = self::siteThumb();
            $secM = self::seenSec('music'); $secP = self::seenSec('photo');
            if ((!$sizes && !$secM && !$secP) || !$site['on']) return;
            $ml->allowStale = true;   // 폴더는 다시 읽지 않음(확인은 tick 이)
            $ml->allowEmpty = true;
            $ps = [];
            foreach ($sizes as $s) { if ($s <= 640) $ps[] = 400; if ($s >= 640) $ps[] = 640; }   // 내 포스터 카드 크기 — 화면 배율 1.5 이하 400, 넘으면 640(배율 1~2 는 둘 다)
            $fs = array_values(array_unique(array_merge($sizes, [$site['size']])));
            $ps = array_values(array_unique(array_merge($ps, [$site['size']])));
            $pl = [$site['plain']];   // 음악 폴더 그림·사진 타일(&bg=1 없이 400 을 부름)
            $cw = $sizes ? self::watching() : [];   // 이어 보기에 나올 파일
            $today = intdiv(time(), 86400);
            $done = @json_decode((string)@file_get_contents($df), true);
            $done = is_array($done) ? $done : [];
            $n0 = count($done);
            $done0 = $done;
            $jobs = [];
            $keep = [];
            $netV = self::netOk('video'); $netM = self::netOk('music');
            $push = function (int $at, array $x) use (&$done, &$keep, &$jobs, $today): void {
                $js = json_encode($x, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
                $h = substr(md5($js . '|' . FileManager::THUMB_VER), 0, 12);
                if (isset($done[$h]) && $today < (int)$done[$h]) { $keep[$h] = (int)$done[$h]; return; }
                if (!isset($jobs[$h]) || $jobs[$h][0] < $at) $jobs[$h] = [$at, $js];
            };
            $netJ = function (string $url, int $sid = 0, string $path = '', array $sz = []) use ($netV): ?array {   // media_net_img 주소 → 할 일(못 받으면 만들 장면: sid·path·크기)
                if (!$netV) return null;
                parse_str((string)parse_url($url, PHP_URL_QUERY), $q);
                if (($q['action'] ?? '') !== 'media_net_img' || !in_array($q['k'] ?? '', ['p', 'ap', 'b', 'ab', 'a'], true)) return null;
                return ['n', (int)($q['lib'] ?? 0), (string)($q['key'] ?? ''), (string)$q['k'], (string)($q['v'] ?? ''), $path !== '' ? $sid : 0, $path, $path !== '' ? $sz : [], (int)($q['i'] ?? 0)];
            };
            foreach ($ml->allLibs() as $lib) {
                $type = (string)($lib['type'] ?? '');
                $id = (int)$lib['id'];
                $sid = (int)$lib['storage_id'];
                if ($type === 'photo' || $type === 'music') {
                    if (!($type === 'photo' ? $secP : $secM)) continue;
                    $its = (array)($ml->userItems($lib)['items'] ?? []);
                    if ($type === 'music' && class_exists('MusicNet')) $its = MusicNet::applyCached($lib, $its);
                    foreach ($its as $it) {
                        $at = max((int)($it['mtime'] ?? 0), (int)($it['added'] ?? 0));
                        $mt = (int)($it['mtime'] ?? 0);
                        if ($type === 'photo') { if (!empty($it['path'])) $push($at, ['f', $sid, (string)$it['path'], $pl, $mt]); continue; }
                        // 앨범 그림 — fs-media-music.js albumPick·artTag 와 같은 순서: 고른 그림 → 곡 안 그림 → 폴더 그림 → 인터넷 앨범 그림
                        if (!empty($it['art_i'])) $push($at, ['f', $sid, (string)$it['art_i'], $pl, $mt]);
                        else $push($at, ['a', $sid, (string)(($it['art_t'] ?? '') ?: ($it['first'] ?? '')), (string)($it['cover'] ?? ''), $pl, $id, (string)($it['key'] ?? ''), $netM ? (string)($it['wcov'] ?? '') : '', $mt]);
                        if ($netM && !empty($it['wart'])) $push($at - 2000000000, ['w', $id, trim((string)($it['artist'] ?? '')), md5((string)$it['wart'])]);
                    }
                    continue;
                }
                if (!$sizes || !in_array($type, ['movie', 'tv', 'home'], true)) continue;
                $wait = array_flip(MediaNet::bgAutoOn() && MediaNet::canFill($lib) ? MediaNet::fillKeys($ml, $lib) : []);   // 인터넷 정보를 아직 안 받은 작품 — 포스터가 올 수 있으니 맨 뒤로
                $its = MediaLibrary::applyFrames($id, MediaNet::applyCached($lib, (array)($ml->userItems($lib)['items'] ?? [])));   // 화면 목록과 같은 순서로 붙임
                $eps = [];
                if ($type === 'tv') foreach ((array)($ml->scanned($lib)['items'] ?? []) as $it) if (!empty($it['eps'])) $eps[(string)($it['key'] ?? '')] = $it['eps'];
                foreach ($its as $it) {
                    $key = (string)($it['key'] ?? '');
                    $mt = (int)($it['mtime'] ?? 0);
                    $at = max($mt, (int)($it['added'] ?? 0)) - (isset($wait[$key]) ? 4000000000 : 0);
                    $path = empty($it['is_series']) ? (string)($it['path'] ?? '') : '';
                    $fr = $path !== '' && empty($it['cframe']);   // 자동 장면을 쓰는 작품
                    $has = false;   // 카드에 쓸 포스터가 있는지(fs-media.js posterHtml 과 같은 순서)
                    $j = null;
                    if (!empty($it['poster'])) { $j = ['f', $sid, (string)$it['poster'], $ps, $mt]; $has = true; }
                    elseif (!empty($it['tposter']) || !empty($it['fposter'])) $has = true;
                    elseif (!empty($it['mposter'])) { $has = true; $j = $netJ((string)$it['mposter'], $sid, $fr ? $path : '', $fs); }
                    if ($j) $push($at, $j);
                    $bgNet = !empty($it['fanart']) || !empty($it['tbackdrop']) || !empty($it['fbackdrop']) || !empty($it['mbackdrop']);
                    $bare = !$has && !$bgNet && empty($it['cframe']);   // 그림이 하나도 없음 — 상세 배경도 장면 그림(1280, 666차)
                    if ($fr && (!$has || $type === 'home')) $push($at, ['f', $sid, $path, $bare ? array_values(array_unique(array_merge($fs, [1280]))) : $fs, $mt]);   // 홈 비디오 카드는 가로라 늘 장면 · 724차: 배경 크기도 같이(ffmpeg 한 번)
                    if (!empty($it['mbackdrop']) && ($j = $netJ((string)$it['mbackdrop']))) $push($at - 2000000000, $j);   // 상세 배경·홈 큰 그림
                    if ($path !== '' && isset($cw[$sid . '|' . $path])) {   // 이어 보기(가로 그림): 배경 파일 → 인터넷 배경 → 정한 장면 → 자동 장면
                        if (!empty($it['fanart'])) $push(3000000000, ['f', $sid, (string)$it['fanart'], $sizes, $mt]);
                        elseif (!empty($it['tbackdrop'])) {}
                        elseif (!empty($it['mbackdrop'])) { if ($j = $netJ((string)$it['mbackdrop'], $sid, $fr ? $path : '', $sizes)) $push(3000000000, $j); }
                        elseif ($fr) $push(3000000000, ['f', $sid, $path, $sizes, $mt]);
                    }
                    if (empty($eps[$key])) continue;
                    // 드라마 회차 — 회차 그림 파일, 없으면 그 회차 장면. 시리즈에 그림이 하나도 없으면 첫 시즌 첫 회차가 상세 배경(1280, 622차)
                    $bgE = -1;
                    if ($bare) {
                        $ss = [];
                        foreach ($eps[$key] as $e) { $z = (int)($e['season'] ?? 0); if (!in_array($z, $ss, true)) $ss[] = $z; }
                        usort($ss, function ($a, $b) { return [$a === 0, $a] <=> [$b === 0, $b]; });
                        foreach ($eps[$key] as $n1 => $e) if ((int)($e['season'] ?? 0) === $ss[0]) { $bgE = $n1; break; }
                    }
                    foreach ($eps[$key] as $n1 => $e) {
                        $ep = (string)($e['path'] ?? '');
                        if ($ep === '') continue;
                        $on = isset($cw[$sid . '|' . $ep]);
                        if ($on && empty($e['thumb']) && !empty($it['fanart'])) $push(3000000000, ['f', $sid, (string)$it['fanart'], $sizes, $mt]);
                        $th = (string)($e['thumb'] ?? '');
                        $z = $th !== '' ? ($on ? array_merge([400], $sizes) : [400]) : $sizes;
                        if ($n1 === $bgE) $z[] = 1280;
                        $push($on ? 3000000000 : $at - 2000000000, ['f', $sid, $th !== '' ? $th : $ep, array_values(array_unique($z)), (int)($e['mtime'] ?? $mt)]);
                    }
                }
                unset($its, $eps, $wait);
            }
            $done = $keep;   // 없어진 파일 것은 버림
            unset($keep);
            foreach ($done0 as $h => $d) if (strncmp((string)$h, 'q', 1) === 0 && $today < (int)$d) $done[$h] = (int)$d;   // 배우 사진 표시는 모으지 않는 날에도 남김
            uasort($jobs, function ($a, $b) { return $b[0] <=> $a[0]; });
            $n['left'] = count($jobs);
            $ppl = [];   // 배우별 보기 사진을 모을 라이브러리(하루 한 번 — 배우 모으기가 무거움)
            if ($sizes && $netV) foreach ($ml->allLibs() as $lib) {
                if (!in_array((string)($lib['type'] ?? ''), ['movie', 'tv', 'home'], true)) continue;
                $h = 'p' . (int)$lib['id'];
                if (isset($done0[$h]) && $today < (int)$done0[$h]) $done[$h] = (int)$done0[$h]; else $ppl[$h] = $lib;
            }
            if (!$jobs && !$ppl) { if (count($done) !== $n0 || !is_file($df)) $save($done); return; }
            if (!is_dir(dirname($df))) @mkdir(dirname($df), 0755, true);
            $save($done);   // 표시 파일을 먼저 둠 — 도는 중에 없어지면 관리자가 썸네일 캐시를 비운 것
            clearstatcache(true, $df);
            if (!is_file($df)) { $note = 'write'; return; }   // 쓸 수 없는 폴더 — 끝없이 다시 부르지 않게 그만둠
            $fm = new FileManager();
            $noff = false;
            $lastSave = time();
            if ($jobs) self::edit(function ($s) use ($n, $t0) { $s['thumb'] = ['run' => true, 't' => $t0] + $n; return $s; });
            $one = function (array $x) use ($fm, &$noff): string {
                if (($x[0] === 'n' && !self::netOk('video')) || ($x[0] === 'w' && !self::netOk('music'))) return 'hold';   // 도는 중에 끄거나 멈춤
                if ($x[0] === 'n') {
                    if (MediaNet::warmImg($x[1], $x[2], $x[3], $x[8])) return 'have';
                    if ($x[5] && $x[6] !== '' && !$noff) {   // 포스터를 못 받으면 화면이 장면 그림으로 바꿔 보여줌(data-alt) — 그것을 미리 만듦. 포스터는 내일 다시
                        if ($fm->warmThumb($x[5], $x[6], $x[7]) === 'busy') return 'busy';
                    }
                    return 'fail';
                }
                if ($x[0] === 'a') {
                    $r = $x[2] !== '' ? $fm->warmAudioCover($x[1], $x[2]) : 'none';
                    if ($r !== 'none' && $r !== 'skip') return $r;
                    if ($x[3] !== '') { $r = $fm->warmThumb($x[1], $x[3], $x[4]); if ($r !== 'fail' && $r !== 'slow' && $r !== 'skip') return $r; }
                    if ($x[7] !== '' && !self::netOk('music')) return 'hold';
                    return $x[7] === '' ? 'have' : (MusicNet::warmPic($x[5], $x[6]) ? 'have' : 'fail');
                }
                if ($x[0] === 'w') return MusicNet::warmPic($x[1], '', $x[2]) ? 'have' : 'fail';
                return $noff ? 'noff' : $fm->warmThumb($x[1], $x[2], $x[3]);
            };
            $run = function (array $jobs) use ($one, $df, $save, $today, $t0, &$done, &$n, &$again, &$note, &$noff, &$lastSave): bool {   // 다 돌았으면 true
                foreach ($jobs as $h => $jb) {
                    $x = json_decode($jb[1], true);
                    while (true) {
                        if (time() - $t0 >= self::THUMB_RUN || self::opcWaiting()) { $again = true; return false; }
                        if ((float)@disk_free_space(self::dir()) < 2147483648.0) { $note = 'disk'; return false; }   // 남은 자리 2GB 아래면 만들지 않음
                        $t1 = microtime(true);
                        $r = $one($x);
                        if ($r !== 'busy') break;
                        sleep(2);
                    }
                    if ($r === 'noff') { $noff = true; continue; }
                    if ($r === 'hold') continue;
                    $el = microtime(true) - $t1;
                    $done[$h] = $today + ($r === 'slow' ? 7 : ($r !== 'fail' ? (in_array($x[0], ['f', 'a'], true) ? 1 : 14) : (($x[0] === 'f' || ($x[0] === 'n' && ($x[3] === 'p' || $x[3] === 'ap'))) ? 1 : 7)));   // 이날까지 다시 보지 않음(없는 배경·배우 사진은 7일) · 725차: 내 파일로 만든 그림은 14일 → 1일(재현: 포스터를 같은 이름으로 바꾸면 14일 동안 미리 안 만듦 — 있는지만 보므로 가벼움), 응답 없는 영상은 7일
                    $n['left']--;
                    if ($r === 'fail' || $r === 'slow') $n['fail']++;
                    elseif ($r === 'made' || (in_array($x[0], ['n', 'w', 'a'], true) && $el > 0.05)) $n['made']++;
                    if ($el > 0.02) usleep((int)(min(3.0, max(0.1, $el)) * 1000000));   // 만든 만큼 쉼(최대 3초) — 다른 일을 막지 않게
                    if (time() - $lastSave >= 60) {
                        clearstatcache(true, $df);
                        if (!is_file($df)) { $again = true; $done = null; return false; }   // 비워짐 — 적지 않고 처음부터 다시
                        $save($done); $lastSave = time(); self::edit(function ($s) use ($n) { $s['thumb'] = ['run' => true, 't' => time()] + $n; return $s; });
                    }
                }
                return true;
            };
            $go = $run($jobs);
            foreach ($ppl as $h => $lib) {
                if (!$go) break;
                if (self::opcWaiting()) { $again = true; break; }
                $jobs = [];
                $map = [];
                foreach (MediaNet::applyCached($lib, (array)($ml->userItems($lib)['items'] ?? [])) as $it) $map[(string)($it['key'] ?? '')] = $it;
                unset($map['']);
                foreach ((array)(MediaNet::relPeople($ml, [[$lib, $map]], '', 5000)['people'] ?? []) as $pp) if (strpos((string)($pp['img'] ?? ''), 'api.php?') === 0 && ($j = $netJ((string)$pp['img']))) {
                    $j[4] = '';   // 같은 배우 사진은 이름으로 한 장
                    $k = 'q' . substr(md5(MediaNet::relNorm((string)$pp['name'])), 0, 12);
                    if (isset($done0[$k]) && $today < (int)$done0[$k]) { $done[$k] = (int)$done0[$k]; continue; }
                    $jobs[$k] = [0, json_encode($j)];
                }
                $n['left'] = count($jobs);
                $go = $run($jobs);
                if ($go) $done[$h] = $today + 1;
            }
            clearstatcache(true, $df);
            if ($done !== null) { if (is_file($df)) $save($done); else $again = true; }
        } catch (\Throwable $e) { $note = $e->getMessage(); }
        finally {
            if ($n['left'] || $n['made'] || $note !== '') self::edit(function ($s) use ($n, $note) { $s['thumb'] = ['run' => false, 't' => time(), 'note' => $note] + $n; return $s; });
            flock($lh, LOCK_UN);
            fclose($lh);
        }
        if ($again) self::fire('thumb');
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

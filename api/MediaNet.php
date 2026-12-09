<?php
/**
 * ★ (2026-12-08 01:01, 454차 펜닐 요청) 미디어 상세 정보를 인터넷에서 받기 — 영화·TV 는 TMDB(The Movie Database)
 *
 * 원칙
 *   - 켜는 법: 관리자가 [라이브러리 관리] → [인터넷 정보]에 TMDB API 키를 넣으면 켜짐(키가 없으면 지금처럼 내 파일만 읽음, 바깥 접속 없음).
 *   - .nfo 가 있는 항목은 nfo 가 우선 — 인터넷에서 받지 않음(401차 '내 파일 정보' 그대로).
 *   - 받는 때: 상세 화면을 열 때 그 항목 하나만(미리 몽땅 받지 않음). 받은 것은 data/media_meta/tmdb_<라이브러리>_i/(256조각, 500차) 에 두고 30일 다시 묻지 않음
 *     (못 찾음은 하루, 접속 실패는 10분 뒤 다시). 목록 화면은 이미 받아 둔 것만 씀(포스터·제목).
 *   - 키는 서버(data/media_net.json)에만 — 화면에는 '있음'과 끝 4자리만 보냄. 그림은 보는 사람 브라우저가 image.tmdb.org 에서 받음.
 *   - TMDB 조건: 비상업 무료, 출처 표시('This product uses the TMDB API but is not endorsed or certified by TMDB.') — 관리 창 인터넷 정보 화면과 상세 화면 출처 줄에 표시.
 *   - 시험용: config 에 MEDIA_NET_TMDB_BASE 를 정의하면 그 주소로(이 작업 환경은 바깥 접속이 막혀 가짜 서버로 시험). 실제 서버는 정의하지 않음.
 *
 * ★ (2026-12-08 12:41, 464차 펜닐 요청) MetaTube 연결 — NFO 없는 JAV 를 품번으로
 *   - MetaTube(metatube-sdk-go, Apache-2.0)는 관리자가 따로 켜 두는 정보 서버(FANZA·AVBase·JavBus·MGStage·FC2 … 40여 곳). 사이트가 바뀌어도
 *     MetaTube 만 업데이트하면 되고 FileStation 은 그 REST API(/v1/movies/search · /v1/movies/{정보처}/{번호} · /v1/images/…)만 부름.
 *   - 켜는 법: [공통 설정]에 MetaTube 주소(·토큰) → 라이브러리 설정의 [인터넷 정보]를 MetaTube 로(영화·홈 비디오 종류). 라이브러리마다 고르므로
 *     기존 라이브러리는 지금처럼 TMDB(영화·TV) 그대로.
 *   - 품번은 파일 이름 → 폴더 이름 → 제목 순으로 뽑음(ABP-200 · abp00200 · FC2-PPV-1234567 · HEYZO-1234 · 123456_789 · 300MIUM-123). 못 뽑으면 묻지 않음.
 *     찾은 결과 중 품번이 같은 것만 씀(엉뚱한 작품 방지). nfo 가 있으면 nfo 우선(TMDB 와 같음).
 *   - 그림은 MetaTube 주소가 내부(127.0.0.1 등)일 수 있어 브라우저가 직접 못 받으므로 FileStation 이 대신 받아(권한 확인 후) data/media_meta/mtimg 에 두고 보냄.
 *   - 받은 것은 data/media_meta/mt_<라이브러리>.json(30일·못 찾음 하루·접속 실패 10분 — TMDB 와 같은 규칙).
 */
class MediaNet {
    const OK_TTL = 2592000;    // 30일
    const MISS_TTL = 86400;    // 못 찾음 하루
    const ERR_TTL = 600;       // 접속 실패 10분
    // ★ (2026-12-09 01:13, 495차 펜닐 제보 'TMDB 정보 갱신에서 존윅4 는 되고 나머지는 안 됨 — 파일명 개선')
    //   TMDB 검색어 만드는 방식(tmdbQueries)의 판 — 바꾸면 올림. 못 찾음 기록이 이보다 옛 판이면 하루를 기다리지 않고 한 번 다시 찾음
    //   (재현: 옛 방식으로 못 찾은 6편은 검색어를 고친 뒤에도 하루 동안 다시 묻지 않아 그대로 '못 찾음' — 489·490·493차 개선이 바로 안 보였음)
    const TMDB_QV = 3;   // ★ (2026-12-09 01:22, 497차 펜닐 제보 '노바디 Nobody,2020 을 노바디 웍스(Nobody Walks)로 잘못 연결') 3 — 고르는 방식이 바뀌어 받은 기록(ok)도 옛 판이면 한 번 다시 찾음(잘못 붙은 작품 바로잡기)
    const IMG_RE = '~^/[A-Za-z0-9_\-]{1,80}\.(?:jpg|jpeg|png)$~';

    private static function dataDir(): string { return defined('DATA_PATH') ? DATA_PATH : (__DIR__ . '/../data'); }
    private static function settingsFile(): string { return self::dataDir() . '/media_net.json'; }

    public static function settings(): array {
        $f = self::settingsFile();
        $s = is_file($f) ? json_decode((string)@file_get_contents($f), true) : null;
        return is_array($s) ? $s : [];
    }

    /** 화면(관리자)에 주는 모양 — 키 자체는 보내지 않음 */
    public static function publicSettings(): array {
        $s = self::settings();
        $k = (string)($s['tmdb_key'] ?? '');
        // ★ (2026-12-08 12:41, 464차 펜닐 요청) MetaTube 주소는 관리자 화면에만 그대로(이 함수는 관리자 응답에만 쓰임), 토큰은 '있음'만
        return ['tmdb_set' => $k !== '', 'tmdb_tail' => $k !== '' ? substr($k, -4) : '',
                'mt_url' => (string)($s['mt_url'] ?? ''), 'mt_token_set' => (string)($s['mt_token'] ?? '') !== '',
                'mu_on' => !empty($s['mu_on'])];   // ★ (2026-12-08 14:03, 470차 펜닐 요청) 음악 인터넷 정보(MusicBrainz·LRCLIB) 켬
    }

    /** ★ (2026-12-08 12:41, 464차 펜닐 요청) MetaTube 주소 확인 — http(s)://호스트[:포트][/경로] 만(계정·물음표·# 안 됨). 맞으면 끝 / 뗀 주소, 아니면 null */
    public static function cleanMtUrl(string $u): ?string {
        $u = trim($u);
        if ($u === '' || strlen($u) > 300 || preg_match('/[\s\x00-\x1f\x7f"<>\\^`{|}]/', $u)) return null;
        $p = parse_url($u);
        if (!is_array($p) || !in_array(strtolower((string)($p['scheme'] ?? '')), ['http', 'https'], true) || (string)($p['host'] ?? '') === ''
            || isset($p['user']) || isset($p['pass']) || isset($p['query']) || isset($p['fragment'])) return null;
        return rtrim($u, '/');
    }

    /** 관리자 저장: tmdb_key(빈 값이면 그대로, tmdb_clear=1 이면 지움) */
    public static function save(array $in): array {
        $s = self::settings();
        if (!empty($in['tmdb_clear'])) {
            unset($s['tmdb_key']);
        } elseif (isset($in['tmdb_key']) && trim((string)$in['tmdb_key']) !== '') {
            $k = trim((string)$in['tmdb_key']);
            // v3 키(32자리 16진수) 또는 v4 읽기 토큰(eyJ… JWT) — 그 밖의 글자는 받지 않음(주소·머리글에 그대로 들어가므로)
            if (!preg_match('/^[0-9a-f]{32}$/i', $k) && !preg_match('/^eyJ[A-Za-z0-9_\-]+\.[A-Za-z0-9_\-]+\.[A-Za-z0-9_\-]+$/', $k)) {
                return ['success' => false, 'error' => __('media_net_bad_key', 'TMDB 키 모양이 아닙니다(API 키 32자리 또는 읽기 토큰).')];
            }
            if (strlen($k) > 1024) return ['success' => false, 'error' => __('media_net_bad_key', 'TMDB 키 모양이 아닙니다(API 키 32자리 또는 읽기 토큰).')];
            $s['tmdb_key'] = $k;
        }
        // ★ (2026-12-08 12:41, 464차 펜닐 요청) MetaTube — mt_url 이 오면(빈 값이면 주소·토큰 지움), mt_token 은 새로 적었을 때만, mt_token_clear=1 이면 토큰만 지움
        if (array_key_exists('mt_url', $in)) {
            $mu = trim((string)$in['mt_url']);
            if ($mu === '') { unset($s['mt_url'], $s['mt_token']); }
            else {
                $mc = self::cleanMtUrl($mu);
                if ($mc === null) return ['success' => false, 'error' => __('media_net_bad_url', 'MetaTube 주소 모양이 아닙니다(예: http://127.0.0.1:8080).')];
                $s['mt_url'] = $mc;
            }
        }
        if (array_key_exists('mu_on', $in)) $s['mu_on'] = !empty($in['mu_on']);   // ★ (2026-12-08 14:03, 470차 펜닐 요청) 음악 인터넷 정보 켬·끔
        if (!empty($in['mt_token_clear'])) unset($s['mt_token']);
        elseif (isset($in['mt_token']) && trim((string)$in['mt_token']) !== '') {
            $mt = trim((string)$in['mt_token']);
            if (strlen($mt) > 256 || !preg_match('/^[A-Za-z0-9._~+\/=\-]+$/', $mt)) return ['success' => false, 'error' => __('media_net_bad_token', 'MetaTube 토큰에 쓸 수 없는 글자가 있습니다.')];
            $s['mt_token'] = $mt;
        }
        $f = self::settingsFile();
        $tmp = $f . '.tmp' . getmypid();
        if (@file_put_contents($tmp, json_encode($s, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX) === false || !@rename($tmp, $f)) {
            @unlink($tmp);
            return ['success' => false, 'error' => __('media_net_save_fail', '저장하지 못했습니다.')];
        }
        @chmod($f, 0600);
        return ['success' => true, 'net' => self::publicSettings()];
    }

    /** 진단 기록 — data/debug_logs 폴더가 있을 때만(라이브러리 읽기 기록과 같은 파일·스위치). 키는 적지 않음 */
    private static function log(string $msg): void {
        $d = self::dataDir() . '/debug_logs';
        if (!is_dir($d)) return;
        $f = $d . '/media_' . date('Y-m-d') . '.log';
        if (is_file($f) && (int)@filesize($f) > 5242880) return;
        @file_put_contents($f, date('H:i:s') . ' [net] ' . $msg . "\n", FILE_APPEND | LOCK_EX);
    }

    private static function tmdbKey(): string { return (string)(self::settings()['tmdb_key'] ?? ''); }
    public static function tmdbOn(): bool { return self::tmdbKey() !== '' && function_exists('curl_init'); }

    private static function cacheFile(int $libId): string { return self::dataDir() . '/media_meta/tmdb_' . $libId . '.json'; }

    private static function loadCache(int $libId): array { return self::storeAll('tmdb_' . $libId); }   // ★ (2026-12-09 07:25, 500차 펜닐 요청 '파일이 수백만 개여도 문제없게') 목록 화면용(조각 모두) — 한 항목은 tmRec

    // ★ (2026-12-09 01:50, 499차 펜닐 요청 '파일이 수만 개인데 언제 될지 모르겠네 — 개선 필요')
    //   재현(2만 편·받은 기록 68.5MB): ① 기록 파일 하나에 출연·스틸컷·줄거리까지 모두 들어 있어 목록을 열 때마다 68MB 를 읽고,
    //   ② 미리 받기가 항목마다 그 파일을 다시 읽어(needFetch → loadCache) 2만 번 × 68MB — 120초 안에 끝나지 않아 빈 응답(받은 것 0)
    //   → 색인(tmdb_<번호>.json·mt_<번호>.json)에는 목록·판정에 쓰는 것만(제목·포스터·배경·img_v·받은 시각·판), 자세한 정보는 작품마다 파일
    //     (media_meta/tmdb_<번호>/<2글자>/<열쇠>.json) · 한 요청 안에서 색인은 파일이 바뀌지 않았으면 다시 읽지 않음. 옛 기록은 처음 쓸 때 한 번 옮김
    private static $idxMemo = [];
    const LITE = ['tmdb' => ['title', 'tposter', 'tbackdrop', 'img_v'], 'mt' => ['title']];
    // ★ (2026-12-09 07:25, 500차 펜닐 요청 '파일이 수백만 개여도 문제없게') 같은 요청 안에서 1초 안에 다시 볼 때는 파일 상태(stat)도 다시 묻지 않음 —
    //   30만 편 남은 수 세기가 항목마다 stat(윈도는 한 번에 수십 µs). 내가 쓴 것은 쓸 때 기억을 지워 바로 보임. 기억은 1200개(조각 256개 × 2종류 × 라이브러리 2개쯤)까지
    private static function loadIdx(string $f): array {
        $now = microtime(true);
        if (isset(self::$idxMemo[$f]) && $now - self::$idxMemo[$f][2] < 1.0) return self::$idxMemo[$f][1];
        clearstatcache(true, $f);
        $st = @stat($f);
        if (!$st) { unset(self::$idxMemo[$f]); return []; }
        $sig = $st['mtime'] . ':' . $st['size'];
        if (isset(self::$idxMemo[$f]) && self::$idxMemo[$f][0] === $sig) { self::$idxMemo[$f][2] = $now; return self::$idxMemo[$f][1]; }
        $c = json_decode((string)@file_get_contents($f), true);
        if (!is_array($c)) $c = [];
        if (count(self::$idxMemo) > 1200) self::$idxMemo = [];
        self::$idxMemo[$f] = [$sig, $c, $now];
        return $c;
    }

    // ★ (2026-12-09 07:25, 500차 펜닐 요청 '파일이 수백만 개여도 문제없게') 받은 기록을 열쇠마다 256조각(media_meta/<이름>_i/<00~ff>.json)으로 나눔.
    //   재현(40만 편 기록 67.6MB): ① 한 편 받을 때마다 색인 67MB 를 통째로 다시 씀(1.06초/편 · 메모리 790MB) ② 10만 개를 넘으면 오래된 것부터 8만 개로 줄여
    //   받은 기록 32만 개가 지워짐 → 그 항목들을 끝없이 다시 받음(음악 mb_ 기록도 2만 개를 넘으면 1만5천 개로 — 같은 문제).
    //   → 한 편 쓰기는 그 조각만(40만 편이면 조각 하나 약 260KB), 한도는 조각마다 2만(라이브러리 하나 512만 개), 넘으면 그 조각에서 오래된 것부터 1만6천 개로.
    //   옛 한 파일 기록(<이름>.json)은 처음 읽거나 쓸 때 한 번 조각으로 옮기고 지움. 이름: tmdb_<라이브러리>·mt_<라이브러리>(영상)·mb_<라이브러리>(음악, MusicNet)
    const BUCKET_MAX = 20000;
    const BUCKET_KEEP = 16000;
    private static $migrated = [];
    private static function storeOld(string $name): string { return self::dataDir() . '/media_meta/' . $name . '.json'; }
    private static function storeDir(string $name): string { return self::dataDir() . '/media_meta/' . $name . '_i'; }
    private static function storeFile(string $name, string $key): string { return self::storeDir($name) . '/' . substr(md5($key), 0, 2) . '.json'; }
    /** 조각 파일 쓰기(잠근 쪽이 부름) */
    private static function writeBucket(string $f, array $c): bool {
        $dir = dirname($f);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) return false;
        $tmp = $f . '.tmp' . getmypid();
        $ok = false;
        if (@file_put_contents($tmp, json_encode($c, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)) !== false) { $ok = @rename($tmp, $f); if (!$ok) @unlink($tmp); }
        unset(self::$idxMemo[$f]);
        return $ok;
    }
    /** 영상 기록은 쓸 때 가볍게(자세한 정보는 작품 파일) — 음악은 그대로 */
    private static function prepRec(string $name, string $key, $rec) {
        if (!is_array($rec) || !preg_match('/^(tmdb|mt)_(\d+)$/', $name, $m)) return $rec;
        return self::heavy($m[1], $rec) ? self::lighten($m[1], (int)$m[2], $key, $rec) : $rec;
    }
    /** 조각 하나가 한도를 넘으면 오래된 것부터 줄임(영상은 지운 기록의 자세한 정보 파일도) */
    private static function capBucket(string $name, array &$c): void {
        if (count($c) <= self::BUCKET_MAX) return;
        uasort($c, function ($a, $b) { return (int)($a['t'] ?? 0) - (int)($b['t'] ?? 0); });
        $det = preg_match('/^(tmdb|mt)_(\d+)$/', $name, $m);
        foreach (array_slice(array_keys($c), 0, count($c) - self::BUCKET_KEEP) as $k) { if ($det) @unlink(self::detFile($m[1], (int)$m[2], (string)$k)); unset($c[$k]); }
    }
    /** 옛 한 파일 기록을 조각으로 옮김(한 번). 조각에 이미 있는 것이 더 새것이면 그것을 둠 */
    private static function storeMigrate(string $name): void {
        if (isset(self::$migrated[$name])) return;
        $old = self::storeOld($name);
        clearstatcache(true, $old);
        if (!is_file($old)) { self::$migrated[$name] = true; return; }
        $lh = @fopen($old . '.lock', 'c');
        if (!$lh) return;
        if (!flock($lh, LOCK_EX)) { fclose($lh); return; }
        clearstatcache(true, $old);
        if (is_file($old)) {
            @set_time_limit(300);
            $c = json_decode((string)@file_get_contents($old), true);
            $ok = true;
            $sd = self::storeDir($name);
            if (!is_dir($sd) && !@mkdir($sd, 0755, true) && !is_dir($sd)) $ok = false;
            if ($ok && is_array($c)) {
                $by = [];
                foreach ($c as $k => $r) $by[substr(md5((string)$k), 0, 2)][(string)$k] = $r;
                unset($c);
                foreach ($by as $h => $part) {
                    $f = self::storeDir($name) . '/' . $h . '.json';
                    $bh = @fopen($f . '.lock', 'c');
                    if (!$bh || !flock($bh, LOCK_EX)) { if ($bh) fclose($bh); $ok = false; continue; }
                    unset(self::$idxMemo[$f]);
                    $cur = self::loadIdx($f);
                    foreach ($part as $k => $r) {
                        $k = (string)$k;
                        if (isset($cur[$k]) && (int)($cur[$k]['t'] ?? 0) >= (int)(is_array($r) ? ($r['t'] ?? 0) : 0)) continue;
                        $cur[$k] = self::prepRec($name, $k, $r);
                    }
                    self::capBucket($name, $cur);
                    if (!self::writeBucket($f, $cur)) $ok = false;
                    flock($bh, LOCK_UN);
                    fclose($bh);
                }
            }
            if ($ok) @unlink($old);   // 다 옮겼을 때만 지움(못 옮긴 조각이 있으면 다음에 다시 — 조각에 있는 새것은 그대로 둠)
        }
        flock($lh, LOCK_UN);
        fclose($lh);
        clearstatcache(true, $old);
        if (!is_file($old)) { self::$migrated[$name] = true; @unlink($old . '.lock'); }
    }
    /** 한 열쇠의 기록(없으면 null) */
    public static function storeGet(string $name, string $key) {
        self::storeMigrate($name);
        return self::loadIdx(self::storeFile($name, $key))[$key] ?? null;
    }
    /** 기록 모두(목록 화면 — 조각 256개를 합침) */
    public static function storeAll(string $name): array {
        self::storeMigrate($name);
        $all = [];
        $dir = self::storeDir($name);
        if (!is_dir($dir)) return [];
        for ($i = 0; $i < 256; $i++) { $b = self::loadIdx($dir . '/' . sprintf('%02x', $i) . '.json'); if ($b) $all += $b; }
        return $all;
    }
    /** 한 열쇠 쓰기(그 조각만 잠금). $rec 가 null 이면 그 열쇠를 지움 */
    public static function storePut(string $name, string $key, ?array $rec): void {
        self::storeMigrate($name);
        $f = self::storeFile($name, $key);
        $dir = dirname($f);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) return;
        $lh = @fopen($f . '.lock', 'c');
        if (!$lh) return;
        if (!flock($lh, LOCK_EX)) { fclose($lh); return; }
        unset(self::$idxMemo[$f]);   // 잠근 뒤엔 늘 새로 읽음(다른 요청·전체 받기 작업이 같은 초에 쓴 것도)
        $c = self::loadIdx($f);
        if ($rec === null) unset($c[$key]); else $c[$key] = self::prepRec($name, $key, $rec);
        self::capBucket($name, $c);
        self::writeBucket($f, $c);
        flock($lh, LOCK_UN);
        fclose($lh);
    }
    /** 라이브러리를 지울 때 — 옛 한 파일과 조각 모두 */
    public static function storeDrop(string $name): void {
        $old = self::storeOld($name);
        @unlink($old); @unlink($old . '.lock');
        $dir = self::storeDir($name);
        foreach (glob($dir . '/*') ?: [] as $x) @unlink($x);
        @rmdir($dir);
        unset(self::$migrated[$name]);
        self::$idxMemo = [];
    }
    /** 못 찾음 지우기 등이 볼 기록 파일들(옛 한 파일 + 조각) — $prefix: tmdb_ · mt_ · mb_ */
    public static function storeFiles(string $prefix): array {
        $dir = self::dataDir() . '/media_meta';
        return array_merge(glob($dir . '/' . $prefix . '*.json') ?: [], glob($dir . '/' . $prefix . '*_i/*.json') ?: []);
    }

    private static function detDir(string $kind, int $libId): string { return self::dataDir() . '/media_meta/' . ($kind === 'mt' ? 'mt' : 'tmdb') . '_' . $libId; }
    private static function detFile(string $kind, int $libId, string $key): string {
        $h = md5($key);
        return self::detDir($kind, $libId) . '/' . substr($h, 0, 2) . '/' . (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $key) ? $key : $h) . '.json';
    }
    /** 받은 기록이 자세한 정보(d)를 통째로 들고 있으면 */
    private static function heavy(string $kind, $rec): bool {
        return is_array($rec) && !empty($rec['ok']) && empty($rec['lite']) && is_array($rec['d'] ?? null) && array_diff_key($rec['d'], array_flip(self::LITE[$kind]));
    }
    private static function writeDet(string $kind, int $libId, string $key, array $d): bool {
        $f = self::detFile($kind, $libId, $key);
        $dir = dirname($f);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) return false;
        $tmp = $f . '.tmp' . getmypid();
        if (@file_put_contents($tmp, json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)) === false) { @unlink($tmp); return false; }
        if (!@rename($tmp, $f)) { @unlink($f); if (!@rename($tmp, $f)) { @unlink($tmp); return false; } }
        return true;
    }
    /** 색인용으로 가볍게(자세한 정보는 작품 파일에 써 둔 뒤) */
    private static function lighten(string $kind, int $libId, string $key, array $rec): array {
        if (!self::heavy($kind, $rec)) return $rec;
        if (!self::writeDet($kind, $libId, $key, $rec['d'])) return $rec;   // 못 쓰면 종전처럼 통째로 둠
        $rec['d'] = array_intersect_key($rec['d'], array_flip(self::LITE[$kind]));
        $rec['lite'] = 1;
        return $rec;
    }
    /** 상세·그림에 쓸 때 — 가벼운 기록이면 작품 파일에서 자세한 정보를 붙임(파일이 없으면 가벼운 것 그대로) */
    private static function fullRec(string $kind, int $libId, string $key, $rec) {
        if (!is_array($rec) || empty($rec['lite']) || empty($rec['ok'])) return $rec;
        $f = self::detFile($kind, $libId, $key);
        $d = is_file($f) ? json_decode((string)@file_get_contents($f), true) : null;
        if (is_array($d)) { $rec['d'] = $d; unset($rec['lite']); }
        return $rec;
    }
    /** 한 항목 기록 쓰기 — 받음이면 자세한 정보는 작품 파일, 색인은 가볍게(500차: 그 열쇠의 조각만) */
    private static function putRec(string $kind, int $libId, string $key, ?array $rec): void {
        if ($key === '' || $rec === null) return;
        if (empty($rec['lite']) && empty($rec['ok'])) @unlink(self::detFile($kind, $libId, $key));   // 못 찾음으로 바뀌면(잘못 붙은 것 바로잡기 등) 옛 자세한 정보도 지움
        self::storePut(($kind === 'mt' ? 'mt_' : 'tmdb_') . $libId, $key, $rec);
    }
    /** 옛 한 파일 기록이 남아 있으면 조각으로 옮김(미리 받기·전체 받기를 시작할 때) */
    public static function compact(int $libId): void {
        self::storeMigrate('tmdb_' . $libId);
        self::storeMigrate('mt_' . $libId);
    }

    /** 한 항목 결과를 캐시에 넣음(잠금 — 상세 요청이 겹쳐도 다른 항목 결과를 덮지 않게) */
    private static function putCache(int $libId, string $key, array $rec): void { self::putRec('tmdb', $libId, $key, $rec); }   // ★ (2026-12-09 01:50, 499차 펜닐 요청 '파일이 수만 개인데 언제 될지 모르겠네 — 개선 필요')

    /** 목록 화면용 — 이미 받아 둔 것만(바깥 접속 없음): 포스터·제목 */
    public static function applyCached($lib, array $items): array {
        $mtKeys = [];
        // ★ (2026-12-08 12:41, 464차 펜닐 요청) 라이브러리(배열)를 받으면 그 라이브러리의 인터넷 정보 종류대로(종전처럼 번호만 오면 TMDB)
        if (is_array($lib)) {
            $src = self::srcOf($lib);
            if ($src === 'mt') return self::applyCachedMt((int)$lib['id'], $items);
            if ($src === 'both') { $items = self::applyCachedMt((int)$lib['id'], $items); foreach (self::mtLoad((int)$lib['id']) as $mk => $mr) if (is_array($mr) && !empty($mr['ok']) && is_array($mr['d'] ?? null)) $mtKeys[(string)$mk] = true; }   // ★ (2026-12-09 00:27, 490차 펜닐 요청 '인터넷 정보가 하나씩만 선택 — 복수로도') MetaTube 로 받은 것 먼저, 나머지는 아래 TMDB
            // ★ (2026-12-09 00:50, 492차 재검토 재현) 내 포스터 파일이 있는 항목은 mposter 가 안 붙어 TMDB 제목이 MetaTube 제목을 덮었음(목록 'TMDB 제목' · 상세 'MetaTube 제목', 파일 제목 칸엔 MetaTube 제목) — MetaTube 로 받은 열쇠는 TMDB 를 건너뜀
            elseif ($src !== 'tmdb') return $items;
            $libId = (int)$lib['id'];
        } else $libId = (int)$lib;
        $c = self::loadCache($libId);
        if (!$c) return $items;
        foreach ($items as &$it) {
            if (isset($it['mposter']) || isset($mtKeys[(string)($it['key'] ?? '')])) continue;   // ★ (2026-12-09 00:27, 490차 펜닐 요청 '인터넷 정보가 하나씩만 선택 — 복수로도') 둘 다일 때 MetaTube 로 받은 항목
            $r = $c[(string)($it['key'] ?? '')] ?? null;
            if (!is_array($r) || empty($r['ok']) || !is_array($r['d'] ?? null)) continue;
            $d = $r['d'];
            if (empty($it['poster']) && !empty($d['tposter'])) $it['tposter'] = $d['tposter'];
            if (empty($it['fanart']) && !empty($d['tbackdrop'])) $it['tbackdrop'] = $d['tbackdrop'];   // ★ (2026-12-09 01:25, 498차 펜닐 제보 '홈에서 이어보기/골라보기/새로추가 등등 갱신이 안되네') 홈 이어 보기(가로 그림)·큰 배경도 받은 그림으로
            if (!empty($d['title'])) { $it['file_title'] = (string)($it['title'] ?? ''); $it['title'] = $d['title']; }
        }
        unset($it);
        return $items;
    }

    // ★ (2026-12-09 00:10, 488차 펜닐 요청 '동영상 파일을 클릭해야 tmdb/MetaTube 정보를 불러오는데 미리 불러오게') 목록에서 미리 받기(api.php media_net_fill)가 쓰는 판정 — 상세를 열 때(enrich·enrichMt)와 같은 기준
    /** 이 라이브러리에 인터넷 정보를 받을 수 있는지(종류·켜짐) */
    public static function canFill(array $lib): bool {
        $src = self::srcOf($lib);
        if ($src === 'mt') return self::mtOn();
        if ($src === 'off') return false;
        if ($src === 'both') return self::mtOn() || self::tmdbOn();   // ★ (2026-12-09 00:27, 490차 펜닐 요청 '인터넷 정보가 하나씩만 선택 — 복수로도')
        return in_array((string)($lib['type'] ?? ''), ['movie', 'tv'], true) && self::tmdbOn();
    }
    /** 이 항목을 지금 물어야 하는지 — 기록이 없거나, 다시 물을 때가 됐거나(받음 30일·못 찾음 하루·실패 10분), TMDB 는 스틸컷 없이 받아 둔 것 */
    public static function needFetch(array $lib, array $it): bool {
        $key = (string)($it['key'] ?? '');
        if ($key === '' || !self::canFill($lib)) return false;
        $src = self::srcOf($lib);
        $due = function ($rec, bool $tm): bool {
            if (!is_array($rec)) return true;
            $age = time() - (int)($rec['t'] ?? 0);
            if ($age > (!empty($rec['ok']) ? self::OK_TTL : (!empty($rec['err']) ? self::ERR_TTL : self::MISS_TTL))) return true;
            if ($tm && empty($rec['err']) && (int)($rec['qv'] ?? 0) < self::TMDB_QV) return true;   // 497차: 받은 기록(ok)도   // ★ (2026-12-09 01:13, 495차 펜닐 제보 'TMDB 정보 갱신에서 존윅4 는 되고 나머지는 안 됨 — 파일명 개선') 옛 검색 방식의 못 찾음
            return $tm && !empty($rec['ok']) && empty($rec['d']['img_v']) && $age > self::ERR_TTL;
        };
        if ($src === 'both') {   // ★ (2026-12-09 00:27, 490차 펜닐 요청 '인터넷 정보가 하나씩만 선택 — 복수로도') 품번이 있으면 MetaTube 기록부터 — 받았으면 끝, 못 찾았으면 TMDB 기록을 봄
            if (self::mtOn() && empty($it['is_series']) && self::mtNum($it) !== '') {
                $mrec = self::mtRec((int)$lib['id'], $key);   // ★ (2026-12-09 07:25, 500차 펜닐 요청 '파일이 수백만 개여도 문제없게') 한 항목은 그 조각만
                if ($due($mrec, false)) return true;
                if (!empty($mrec['ok'])) return false;
            }
            return self::tmdbOn() && $due(self::tmRec((int)$lib['id'], $key), true);   // ★ (2026-12-09 07:25, 500차 펜닐 요청 '파일이 수백만 개여도 문제없게') 한 항목은 그 조각만
        }
        $mt = $src === 'mt';
        if ($mt && !empty($it['is_series'])) return false;
        return $due($mt ? self::mtRec((int)$lib['id'], $key) : self::tmRec((int)$lib['id'], $key), !$mt);   // ★ (2026-12-09 07:25, 500차 펜닐 요청 '파일이 수백만 개여도 문제없게') 한 항목은 그 조각만
    }
    // ===================================================================================
    // ★ (2026-12-09 01:53, 499차 펜닐 요청 '파일이 수만 개 — 개선 필요' · 펜닐 결정: 창 닫아도 서버가 끝까지 · TMDB 4편 동시 · MetaTube 한 편씩+1초)
    //   전체 받기 — 관리자가 [시작]하면 창을 닫아도 서버가 끝까지 받음. 4갈래(shard)가 따로 돌며 TMDB 작품을 열쇠로 나눠 받음(4편 동시 —
    //   TMDB 한도 키 하나에 초당 약 40번 안). MetaTube(또는 TMDB+MetaTube) 라이브러리는 0번 갈래 하나만, 작품 사이 1초 쉼(정보처 차단 피하기).
    //   상태: media_meta/bgfill.json {run, gen} · 갈래마다 bgfill_s<i>.json {t(살아 있음 표시), done, got, lib, fin}. 서버를 다시 켜면 갈래가 멈추고
    //   (살아 있음 표시가 90초 넘게 그대로) 관리자가 미디어 화면을 열면 이어서 시작. 접속 실패가 나면 10초 쉬고 다음 작품
    // ===================================================================================
    const BG_SHARDS = 4;
    private static function bgFile(): string { return self::dataDir() . '/media_meta/bgfill.json'; }
    private static function bgShardFile(int $i): string { return self::dataDir() . '/media_meta/bgfill_s' . $i . '.json'; }
    private static function jsonRead(string $f): array { $c = is_file($f) ? json_decode((string)@file_get_contents($f), true) : null; return is_array($c) ? $c : []; }
    private static function jsonWrite(string $f, array $c): void {
        $dir = dirname($f);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) return;
        $tmp = $f . '.tmp' . getmypid();
        if (@file_put_contents($tmp, json_encode($c, JSON_UNESCAPED_UNICODE)) === false || !@rename($tmp, $f)) { @unlink($f); if (!@rename($tmp, $f)) @unlink($tmp); }
    }
    public static function bgState(): array { $s = self::jsonRead(self::bgFile()); return ['run' => !empty($s['run']), 'gen' => (int)($s['gen'] ?? 0), 'started' => (int)($s['started'] ?? 0)]; }
    public static function bgShards(): array { $o = []; for ($i = 0; $i < self::BG_SHARDS; $i++) $o[$i] = self::jsonRead(self::bgShardFile($i)); return $o; }
    /** 지금 돌고 있는 갈래 수(살아 있음 표시가 90초 안) */
    public static function bgAlive(): int {
        $st = self::bgState();
        if (!$st['run']) return 0;
        $n = 0;
        foreach (self::bgShards() as $s) if ((int)($s['gen'] ?? -1) === $st['gen'] && empty($s['fin']) && time() - (int)($s['t'] ?? 0) < 90) $n++;
        return $n;
    }
    /** 시작(이미 돌고 있으면 그대로) — 새 차례 번호를 돌려줌 */
    public static function bgStart(): array {
        $st = self::bgState();
        if (self::bgAlive() > 0) return $st + ['already' => true];
        $st = ['run' => true, 'gen' => $st['gen'] + 1, 'started' => time()];
        self::jsonWrite(self::bgFile(), $st);
        for ($i = 0; $i < self::BG_SHARDS; $i++) @unlink(self::bgShardFile($i));
        return $st;
    }
    public static function bgStop(): void { $st = self::bgState(); $st['run'] = false; self::jsonWrite(self::bgFile(), $st); }
    /** 라이브러리의 받을 작품(NFO 없는·다시 물을 때가 된 것) 열쇠 */
    // ★ (2026-12-09 07:36, 500차 펜닐 요청 '파일이 수백만 개여도 문제없게') 남은 편수 — 화면이 4~5초마다 묻는데 셀 때마다 라이브러리 전체(30만 편이면 4.1초)를 훑음. 라이브러리가 여러 개·수백만 편이면 한 번에 수십 초.
    //   → 30초 동안은 센 값을 다시 씀(사람마다 볼 수 있는 항목이 달라 사람·라이브러리마다 따로 둠: media_meta/left_<라이브러리>_<사람>.json)
    public static function leftCount($ml, array $lib, int $who): int {
        $f = self::dataDir() . '/media_meta/left_' . (int)$lib['id'] . '_' . $who . '.json';
        $r = is_file($f) ? json_decode((string)@file_get_contents($f), true) : null;
        if (is_array($r) && isset($r['n'], $r['t']) && time() - (int)$r['t'] < 30 && time() >= (int)$r['t']) return (int)$r['n'];
        $n = count(self::fillKeys($ml, $lib));
        if (is_dir(dirname($f)) || @mkdir(dirname($f), 0755, true)) @file_put_contents($f, json_encode(['n' => $n, 't' => time()]), LOCK_EX);
        return $n;
    }
    public static function fillKeys($ml, array $lib): array {
        if (!in_array((string)($lib['type'] ?? ''), ['movie', 'tv', 'home'], true) || !self::canFill($lib)) return [];
        $nfo = [];
        foreach (($ml->scanned($lib)['items'] ?? []) as $x) if (!empty($x['nfo'])) $nfo[(string)($x['key'] ?? '')] = true;
        $out = [];
        foreach ($ml->userItems($lib)['items'] as $it) { $k = (string)($it['key'] ?? ''); if ($k !== '' && !isset($nfo[$k]) && self::needFetch($lib, $it)) $out[] = $k; }
        return $out;
    }
    /** 마지막으로 쓴 기록이 접속 실패인지(쉬어 가기) */
    private static function lastErr(array $lib, string $key): bool {
        $src = self::srcOf($lib);
        $id = (int)$lib['id'];
        if ($src === 'mt' || $src === 'both') { $r = self::mtRec($id, $key); if (is_array($r) && !empty($r['err'])) return true; if ($src === 'mt') return false; }
        $r = self::tmRec($id, $key);   // ★ (2026-12-09 07:25, 500차 펜닐 요청 '파일이 수백만 개여도 문제없게') 한 항목은 그 조각만
        return is_array($r) && !empty($r['err']) && empty($r['ok']);
    }
    /** 한 갈래 돌리기(오래 걸림 — 응답을 먼저 보낸 뒤 부름) */
    public static function bgRun($ml, int $shard, int $gen): void {
        if ($shard < 0 || $shard >= self::BG_SHARDS) return;
        $lh = @fopen(self::bgShardFile($shard) . '.lock', 'c');
        if (!$lh || !flock($lh, LOCK_EX | LOCK_NB)) { if ($lh) fclose($lh); return; }   // 같은 갈래가 이미 돌고 있음
        $done = 0; $got = 0; $lastHb = 0;
        $hb = function (int $lib, bool $fin = false) use ($shard, $gen, &$done, &$got, &$lastHb) {
            if (!$fin && time() - $lastHb < 3) return;
            $lastHb = time();
            self::jsonWrite(self::bgShardFile($shard), ['t' => time(), 'gen' => $gen, 'done' => $done, 'got' => $got, 'lib' => $lib, 'fin' => $fin]);
        };
        $on = function () use ($gen): bool { $st = self::bgState(); return $st['run'] && $st['gen'] === $gen; };
        $hb(0, false);
        for ($pass = 0; $pass < 50 && $on(); $pass++) {
            $did = 0;
            foreach ($ml->allLibs() as $lib) {
                if (!$on()) break 2;
                $src = self::srcOf($lib);
                $slow = $src === 'mt' || $src === 'both';
                if ($slow && $shard !== 0) continue;
                self::compact((int)$lib['id']);
                foreach (self::fillKeys($ml, $lib) as $key) {
                    if (!$slow && (crc32($key) % self::BG_SHARDS) !== $shard) continue;
                    if (!$on()) break 3;
                    $d = $ml->detail($lib, $key);
                    if ($d === null || !empty($d['has_nfo'])) continue;
                    self::enrich($lib, $d);
                    $did++; $done++;
                    if (self::hasInfo($lib, $key)) $got++;
                    $hb((int)$lib['id']);
                    if (self::lastErr($lib, $key)) sleep(10);
                    elseif ($slow) usleep(1000000);
                }
            }
            if ($did === 0) break;   // 한 바퀴 돌았는데 받을 것이 없음 — 끝
        }
        $hb(0, true);
        // 이 차례에 아직 돌고 있는 갈래가 없으면 '돌리는 중'을 내림(서버가 다시 켜져 멈춘 것과 구별 — 그때는 이어서 시작).
        //   시작 못 한 갈래(요청이 닿지 않음)는 없는 것으로 봄 — 재현: 시험 서버에서 4갈래 중 1갈래 요청이 닿지 않아 끝나도 '돌리는 중'이 남음
        $all = true;
        foreach (self::bgShards() as $i => $s) if ($i !== $shard && (int)($s['gen'] ?? -1) === $gen && empty($s['fin']) && time() - (int)($s['t'] ?? 0) < 90) $all = false;
        if ($all && $on()) self::bgStop();
        foreach (glob(self::dataDir() . '/media_meta/left_*.json') ?: [] as $x) @unlink($x);   // ★ (2026-12-09 07:43, 500차) 남은 편수 기억(30초)을 버려 끝난 뒤 바로 새로 셈
        flock($lh, LOCK_UN);
        fclose($lh);
    }

    /** 받아 둔 정보가 있는지(ok) */
    public static function hasInfo(array $lib, string $key): bool {
        $src = self::srcOf($lib);
        if ($src === 'mt' || $src === 'both') { $rec = self::mtRec((int)$lib['id'], $key); if (is_array($rec) && !empty($rec['ok'])) return true; if ($src === 'mt') return false; }   // ★ (2026-12-09 00:27, 490차 펜닐 요청 '인터넷 정보가 하나씩만 선택 — 복수로도')
        $rec = self::tmRec((int)$lib['id'], $key);   // ★ (2026-12-09 07:25, 500차 펜닐 요청 '파일이 수백만 개여도 문제없게') 한 항목은 그 조각만
        return is_array($rec) && !empty($rec['ok']);
    }

    /**
     * 상세 항목에 TMDB 정보 채우기 — nfo 가 있거나, 영화·TV 가 아니거나, 키가 없으면 그대로.
     * 파일 정보(포스터·팬아트)가 있으면 그것이 우선, 인터넷 그림은 없을 때만.
     */
    public static function enrich(array $lib, array $it): array {
        $type = (string)($lib['type'] ?? '');
        // ★ (2026-12-08 12:41, 464차 펜닐 요청) 라이브러리마다 인터넷 정보 종류 — MetaTube 면 그쪽, 끔이면 그대로
        $src = self::srcOf($lib);
        if (!empty($it['has_nfo']) || $src === 'off') return $it;
        if ($src === 'mt') return self::enrichMt($lib, $it);
        if ($src === 'both') {   // ★ (2026-12-09 00:27, 490차 펜닐 요청 '인터넷 정보가 하나씩만 선택 — 복수로도') 품번이 있으면 MetaTube 먼저, 못 찾았거나 품번이 없으면 TMDB
            if (self::mtOn() && self::mtNum($it) !== '') { $m = self::enrichMt($lib, $it); if (!empty($m['from_mt'])) return $m; }
            if (!self::tmdbOn()) return $it;
        }
        if (!in_array($type, ['movie', 'tv'], true)) return $it;
        $libId = (int)$lib['id'];
        $key = (string)($it['key'] ?? '');
        if ($key === '') return $it;
        $c = [$key => self::tmRec($libId, $key)];   // ★ (2026-12-09 07:25, 500차 펜닐 요청 '파일이 수백만 개여도 문제없게') 한 항목은 그 조각만
        $rec = $c[$key] ?? null;
        $now = time();
        // 키를 지웠으면 새로 묻지 않고 받아 둔 것만 씀 — 목록(applyCached)과 같게(재현: 키 지운 뒤 목록은 '롱 무비', 상세는 'Long Movie')
        if (!self::tmdbOn()) $rec = (is_array($rec) && !empty($rec['ok'])) ? $rec : null;
        elseif (!is_array($rec) || ($now - (int)($rec['t'] ?? 0)) > (!empty($rec['ok']) ? self::OK_TTL : (!empty($rec['err']) ? self::ERR_TTL : self::MISS_TTL))
            || (!empty($rec['ok']) && empty($rec['d']['img_v']) && ($now - (int)($rec['t'] ?? 0)) > self::ERR_TTL)
            || (empty($rec['err']) && (int)($rec['qv'] ?? 0) < self::TMDB_QV)) {   // ★ (2026-12-09 01:22, 497차 펜닐 제보 '노바디 Nobody,2020 을 노바디 웍스(Nobody Walks)로 잘못 연결') 받은 기록도 옛 판이면   // ★ (2026-12-08 23:12, 484차 펜닐 요청) 스틸컷 없이 받아 둔 것은 한 번 다시(실패하면 10분 뒤)
            $isTv = !empty($it['is_series']) || $type === 'tv';
            $rec = self::fetchTmdb($isTv, (string)($it['title'] ?? ''), (string)($it['year'] ?? ''));
            $rec['t'] = $now;
            if (empty($rec['err'])) $rec['qv'] = self::TMDB_QV;   // 497차: 받은 것에도 판을 적음   // ★ (2026-12-09 01:13, 495차 펜닐 제보 'TMDB 정보 갱신에서 존윅4 는 되고 나머지는 안 됨 — 파일명 개선')
            if (!empty($rec['err']) && is_array($c[$key] ?? null) && !empty($c[$key]['ok'])) {
                $rec = $c[$key];   // 접속이 잠깐 안 될 때는 예전에 받은 것을 그대로 씀 — 10분 뒤 다시 묻게 시각만 당김(종전 모양이면 여는 때마다 다시 접속)
                $rec['t'] = $now - self::OK_TTL + self::ERR_TTL;
                self::putCache($libId, $key, $rec);
            } else {
                self::putCache($libId, $key, $rec);
            }
        }
        $rec = self::fullRec('tmdb', $libId, $key, $rec);   // ★ (2026-12-09 01:50, 499차 펜닐 요청 '파일이 수만 개인데 언제 될지 모르겠네 — 개선 필요') 자세한 정보는 작품 파일
        if (empty($rec['ok']) || !is_array($rec['d'] ?? null)) return $it;
        $d = $rec['d'];
        $it['file_title'] = (string)($it['title'] ?? '');
        foreach (['title', 'original_title', 'plot', 'genres', 'runtime', 'rating', 'directors', 'cast', 'tmdb_id', 'tmdb_type'] as $k) {
            if (isset($d[$k]) && $d[$k] !== '' && $d[$k] !== []) $it[$k] = $d[$k];
        }
        if (empty($it['year']) && !empty($d['year'])) $it['year'] = $d['year'];
        if (!empty($d['cast'])) $it['actors'] = array_column($d['cast'], 'name');
        if (empty($it['poster']) && !empty($d['tposter'])) $it['tposter'] = $d['tposter'];
        if (empty($it['fanart']) && !empty($d['tbackdrop'])) $it['tbackdrop'] = $d['tbackdrop'];
        if (empty($it['stills']) && !empty($d['tstills'])) $it['tstills'] = $d['tstills'];   // ★ (2026-12-08 23:12, 484차 펜닐 요청) 내 폴더 스틸컷이 있으면 그것이 먼저
        $it['from_tmdb'] = true;
        return $it;
    }

    private static function base(): string {
        return defined('MEDIA_NET_TMDB_BASE') ? rtrim((string)MEDIA_NET_TMDB_BASE, '/') : 'https://api.themoviedb.org/3';
    }

    /** TMDB GET — 실패면 null, 그 밖엔 배열. $err 에 접속 실패 여부 */
    // ★ (2026-12-09 01:56, 499차 펜닐 질문 '차단 안 당할 정도의 시간으로 갱신되는 거지?') TMDB 요청 간격 — 서버 전체(전체 받기 4갈래·화면·상세 모두)에서
    //   0.05초에 하나(초당 20번 이하, TMDB 한도 키 하나에 초당 약 40번의 절반). 재현: 가짜 TMDB(응답 0.15초)로 4갈래 초당 22.7번 — 응답이 빠른 실제 TMDB 면 한도에 닿을 수 있음
    private static function tmdbWait(): void {
        $dir = self::dataDir() . '/media_meta';
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        $lh = @fopen($dir . '/tmdb_rate.lock', 'c+');
        if (!$lh) { usleep(50000); return; }
        $slot = 0.0;
        if (flock($lh, LOCK_EX)) {   // 차례(시각)만 잡고 바로 풂 — 기다리기는 잠금 밖에서(다른 갈래가 잠금을 오래 기다리지 않게)
            $now = microtime(true);
            $slot = max($now, (float)stream_get_contents($lh) + 0.05);
            if ($slot > $now + 5) $slot = $now;   // 기록이 이상하면 무시
            ftruncate($lh, 0); rewind($lh); fwrite($lh, sprintf('%.4f', $slot)); fflush($lh);
            flock($lh, LOCK_UN);
        }
        fclose($lh);
        $wait = $slot - microtime(true);
        if ($wait > 0) usleep((int)($wait * 1000000));
    }
    private static function tmdbGet(string $path, array $q, bool &$err): ?array {
        self::tmdbWait();
        $k = self::tmdbKey();
        $hdr = ['Accept: application/json'];
        if (strncmp($k, 'eyJ', 3) === 0) $hdr[] = 'Authorization: Bearer ' . $k; else $q['api_key'] = $k;
        $url = self::base() . $path . '?' . http_build_query($q, '', '&', PHP_QUERY_RFC3986);
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $hdr, CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_MAXFILESIZE => 4194304,
            CURLOPT_USERAGENT => 'FileStation/' . (defined('APP_VERSION') ? APP_VERSION : '5'),
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
        ]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $cerr = curl_errno($ch);
        curl_close($ch);
        if ($cerr || $body === false || $code >= 500 || $code === 429 || $code === 401 || $code === 0) {
            $err = true;
            self::log('TMDB 접속 실패 ' . preg_replace('~[^a-z/0-9]~', '', $path) . ' HTTP ' . $code . ' curl ' . $cerr);
            return null;
        }
        if ($code !== 200) return null;
        $j = json_decode((string)$body, true);
        return is_array($j) ? $j : null;
    }

    private static function cut($v, int $n): string {
        $s = trim(preg_replace('/\s+/u', ' ', (string)$v) ?? '');
        return function_exists('mb_substr') ? mb_substr($s, 0, $n, 'UTF-8') : substr($s, 0, $n);
    }

    private static function img($p): string { $p = (string)$p; return preg_match(self::IMG_RE, $p) ? $p : ''; }

    /**
     * ★ (2026-12-09 00:27, 490차 펜닐 요청) TMDB 검색 결과 고르기 — 띄어쓰기·기호·대소문자를 빼고 비교해 제목(또는 원제)이 검색어와 같은 결과가 있으면 그것,
     *   없으면 종전처럼 TMDB 가 첫째로 준 것. ('노 타임 투 다이' 와 '노타임투다이' 를 같은 제목으로 봄)
     */
    private static function bestHit(array $res, string $q, bool $tv, string $year = '') {
        $n = function ($s) { return (string)preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower((string)$s, 'UTF-8')); };
        $nq = $n($q);
        foreach (array_slice($res, 0, 20) as $x) {
            if (!is_array($x) || !isset($x['id'])) continue;
            foreach ([$tv ? 'name' : 'title', $tv ? 'original_name' : 'original_title'] as $f) if ($nq !== '' && $n($x[$f] ?? '') === $nq) return $x;
        }
        // ★ (2026-12-09 01:22, 497차 펜닐 제보 '노바디 Nobody,2020 을 노바디 웍스(Nobody Walks)로 잘못 연결')
        //   제목이 같은 것이 없을 때 첫 결과를 그대로 쓰면, 연도로 찾을 때 TMDB 가 '그해 어느 나라에서든 개봉한' 비슷한 제목을 줌 — 'Nobody' + 2020 → 2012년 'Nobody Walks'.
        //   연도로 찾은 것이면 첫 결과의 개봉 연도가 파일 연도와 1년 안일 때만 씀(아니면 다음 검색어로). 연도 없이 찾은 것은 종전 그대로
        $x = $res[0] ?? null;
        if ($year !== '' && is_array($x)) {
            $d = (string)($x[$tv ? 'first_air_date' : 'release_date'] ?? '');
            if (!preg_match('/^(\d{4})/', $d, $m) || abs((int)$m[1] - (int)$year) > 1) return null;
        }
        return $x;
    }

    /**
     * ★ (2026-12-09 00:20, 489차 펜닐 제보 'tmdb 에서 왜 못가져 올까') TMDB 검색어 후보 — [후보들, 단어 줄이기 전 후보 수].
     *   ① 그대로 ② 괄호·대괄호 속 표시, 자막·더빙·확장판 같은 말 뺌 ③ ' - ' 뒤(배우·부제) 뗌 ④ 앞 트랙 번호(02 …) 뗌
     *   ⑤ 한글·영문이 섞이면 한글 제목·영문 제목 따로('007 노 타임 투 다이 007 No Time To Die') ⑥ 영문 제목이면 뒤 단어를 하나씩 줄임(3번까지, 3단어까지)
     *   예: '02 John Wick Chapter 2 Wick Vizzed - Keanu Reeves' → … 'John Wick Chapter 2 Wick Vizzed' → 'John Wick Chapter 2 Wick' → 'John Wick Chapter 2'
     */
    public static function tmdbQueries(string $t): array {
        $out = [];
        $add = function (string $q) use (&$out) {
            $q = trim((string)preg_replace('/\s+/u', ' ', $q), " \t-_.,:;");
            if (mb_strlen($q, 'UTF-8') < 2) return;
            foreach ($out as $o) if (mb_strtolower($o, 'UTF-8') === mb_strtolower($q, 'UTF-8')) return;
            $out[] = $q;
        };
        $add($t);
        $c = (string)preg_replace('/\([^)]*\)|\[[^\]]*\]|\{[^}]*\}/u', ' ', $t);
        $c = (string)preg_replace("/(?<![\\p{L}\\p{N}])(eng(?:lish)?[ ._-]*subs?|kor(?:ean)?[ ._-]*subs?|subs?|subbed|dubbed|dub|extended|uncut|unrated|remastered|director'?s[ ._-]*cut|imax|fhdrip|hdrip|정식[ ]*자막|한글[ ]*자막|자막|더빙|무삭제|감독판|확장판)(?![\\p{L}\\p{N}])/iu", ' ', $c);
        $c = trim((string)preg_replace('/\s+/u', ' ', str_replace(',', ' ', $c)));
        $add($c);
        $c2 = preg_match('/^(.+?)\s+-\s+/u', $c, $m) ? $m[1] : $c;
        $add($c2);
        // ★ (2026-12-09 01:01, 493차 재현) '한글 - 영어'(예: '쇼생크의 탈출 - The Shawshank Redemption')는 대시 앞 한글만 찾고 뒤 영어 제목은 묻지 않았음
        //   (대시 없이 '한글 영어'면 영어도 찾음 — 같은 이름이 대시 하나로 못 찾음). 앞이 한글·뒤가 영어(한글 없음)일 때만 뒤도 넣음 — 영어끼리('Mission Impossible - Fallout')는 종전 그대로
        if ($c2 !== $c && preg_match('/^.+?\s+-\s+(.+)$/u', $c, $m) && preg_match('/\p{Hangul}/u', $c2) && preg_match('/[A-Za-z]/', $m[1]) && !preg_match('/\p{Hangul}/u', $m[1])) $add($m[1]);
        $c3 = preg_match('/^(?:0\d|\d)\s+(\S.*)$/u', $c2, $m) ? $m[1] : $c2;
        $add($c3);
        $tok = preg_split('/\s+/u', $c3) ?: [];
        $first = -1;
        foreach ($tok as $i => $w) if (preg_match('/[A-Za-z]/', $w)) { $first = $i; break; }
        $main = $c3;
        if ($first > 0 && preg_match('/\p{Hangul}/u', implode(' ', array_slice($tok, 0, $first)))) {
            $j = $first;
            while ($j > 0 && preg_match('/^\d+$/', $tok[$j - 1]) && $j - 1 > 0 && preg_match('/\p{Hangul}/u', implode(' ', array_slice($tok, 0, $j - 1)))) $j--;
            $add(implode(' ', array_slice($tok, 0, $j)));
            $main = implode(' ', array_slice($tok, $j));
            $add($main);
        }
        // ★ (2026-12-09 01:13, 495차 펜닐 제보 'TMDB 정보 갱신에서 존윅4 는 되고 나머지는 안 됨 — 파일명 개선')
        //   영어 제목 앞의 '0'으로 시작하는 번호('007 No Time To Die' → 'No Time To Die')도 뗀 것을 넣음 — TMDB 영어 제목엔 007 이 없음. '300'·'1917' 같은 제목 숫자는 그대로
        if (preg_match('/^0\d{1,2}\s+(\S.*)$/u', $main, $m) && preg_match('/[A-Za-z]/', $m[1])) { $main = $m[1]; $add($main); }
        $nFull = count($out);
        $w = preg_split('/\s+/u', $main) ?: [];
        //   줄이기는 2단어까지('John Wick Chapter 1' → 'John Wick') — 줄인 검색어는 연도가 있을 때만 묻기 때문에(fetchTmdb) 엉뚱한 작품이 붙기 어려움. 종전 3단어까지
        if (preg_match('/[A-Za-z]/', $main)) for ($k = count($w) - 1, $n = 0; $k >= 2 && $n < 3; $k--, $n++) $add(implode(' ', array_slice($w, 0, $k)));   // 영문 제목만, 3단어까지(한글 제목을 줄이면 같은 해 다른 작품이 붙기 쉬움)
        return [array_slice($out, 0, 9), min($nFull, 9)];
    }

    /** 찾고 → 자세히(출연·감독 함께). 결과: ['ok'=>bool, 'err'=>bool, 'd'=>[...]] */
    private static function fetchTmdb(bool $tv, string $title, string $year): array {
        $title = trim($title);
        if ($title === '') return ['ok' => false];
        $err = false;
        $lang = 'ko-KR';
        $kind = $tv ? 'tv' : 'movie';
        $yq = $tv ? 'first_air_date_year' : 'year';
        // ★ (2026-12-09 00:20, 489차 펜닐 제보 'tmdb 에서 왜 못가져 올까') 처음 검색어로 못 찾으면 정리한 검색어로 차례로 다시(tmdbQueries) — 연도가 있으면 모두 연도로 먼저,
        //   그다음 연도 없이는 '단어 줄이기 전' 검색어만(줄인 검색어를 연도 없이 찾으면 엉뚱한 작품이 붙기 쉬움). 한 작품에 검색 10번까지
        $hit = null;
        $hasYear = (bool)preg_match('/^\d{4}$/', $year);
        [$qs, $nFull] = self::tmdbQueries($title);
        $tries = [];
        if ($hasYear) foreach ($qs as $qq) $tries[] = [$qq, true];
        foreach (array_slice($qs, 0, $nFull) as $qq) $tries[] = [$qq, false];
        foreach (array_slice($tries, 0, 10) as [$qq, $withYear]) {
            $q = ['query' => $qq, 'language' => $lang, 'include_adult' => 'false'];
            $r = self::tmdbGet('/search/' . $kind, $withYear ? $q + [$yq => $year] : $q, $err);
            if ($err) return ['ok' => false, 'err' => true];
            $hit = self::bestHit((array)($r['results'] ?? []), $qq, $tv, $withYear ? $year : '');   // ★ (2026-12-09 01:22, 497차 펜닐 제보 '노바디 Nobody,2020 을 노바디 웍스(Nobody Walks)로 잘못 연결')
            if (is_array($hit)) break;
        }
        if (!is_array($hit) || !isset($hit['id']) || !is_numeric($hit['id'])) return ['ok' => false];
        $id = (int)$hit['id'];
        // ★ (2026-12-08 23:12, 484차 펜닐 요청) 스틸컷 — 배경 그림 목록(images)을 같은 요청에 붙여 받음. 글자 없는 그림(null)만
        $det = self::tmdbGet('/' . $kind . '/' . $id, ['language' => $lang, 'append_to_response' => 'credits,images', 'include_image_language' => 'null'], $err);
        if ($err) return ['ok' => false, 'err' => true];
        if (!is_array($det)) return ['ok' => false];
        $plot = self::cut($det['overview'] ?? '', 4000);
        if ($plot === '') {   // 한국어 줄거리가 없으면 영어로
            $en = self::tmdbGet('/' . $kind . '/' . $id, ['language' => 'en-US'], $err);
            if (is_array($en)) $plot = self::cut($en['overview'] ?? '', 4000);
        }
        $d = ['tmdb_id' => $id, 'tmdb_type' => $kind];
        $d['title'] = self::cut($det[$tv ? 'name' : 'title'] ?? '', 200);
        $ot = self::cut($det[$tv ? 'original_name' : 'original_title'] ?? '', 200);
        if ($ot !== '' && $ot !== $d['title']) $d['original_title'] = $ot;
        if ($plot !== '') $d['plot'] = $plot;
        $date = (string)($det[$tv ? 'first_air_date' : 'release_date'] ?? '');
        if (preg_match('/^(\d{4})/', $date, $m)) $d['year'] = $m[1];
        $g = [];
        foreach ((array)($det['genres'] ?? []) as $x) { $n = self::cut(is_array($x) ? ($x['name'] ?? '') : '', 40); if ($n !== '') $g[] = $n; if (count($g) >= 8) break; }
        if ($g) $d['genres'] = $g;
        $rt = $tv ? (int)(((array)($det['episode_run_time'] ?? []))[0] ?? 0) : (int)($det['runtime'] ?? 0);
        if ($rt > 0 && $rt < 1000) $d['runtime'] = $rt;
        $va = (float)($det['vote_average'] ?? 0);
        if ($va > 0 && (int)($det['vote_count'] ?? 0) > 0) $d['rating'] = number_format(min(10, $va), 1, '.', '');
        $dir = [];
        if ($tv) { foreach ((array)($det['created_by'] ?? []) as $x) { $n = self::cut(is_array($x) ? ($x['name'] ?? '') : '', 80); if ($n !== '') $dir[] = $n; } }
        foreach ((array)($det['credits']['crew'] ?? []) as $x) {
            if (!is_array($x) || ($x['job'] ?? '') !== 'Director') continue;
            $n = self::cut($x['name'] ?? '', 80);
            if ($n !== '' && !in_array($n, $dir, true)) $dir[] = $n;
            if (count($dir) >= 6) break;
        }
        if ($dir) $d['directors'] = array_slice($dir, 0, 6);
        $cast = [];
        foreach ((array)($det['credits']['cast'] ?? []) as $x) {
            if (!is_array($x)) continue;
            $n = self::cut($x['name'] ?? '', 80);
            if ($n === '') continue;
            $cast[] = ['name' => $n, 'role' => self::cut($x['character'] ?? '', 80), 'img' => self::img($x['profile_path'] ?? '')];
            if (count($cast) >= 15) break;
        }
        if ($cast) $d['cast'] = $cast;
        $p = self::img($det['poster_path'] ?? ''); if ($p !== '') $d['tposter'] = $p;
        $b = self::img($det['backdrop_path'] ?? ''); if ($b !== '') $d['tbackdrop'] = $b;
        $st = [];   // ★ (2026-12-08 23:12, 484차 펜닐 요청) 스틸컷(배경 그림 — 대표 배경은 빼고 20장까지)
        foreach ((array)($det['images']['backdrops'] ?? []) as $x) {
            $pp = self::img(is_array($x) ? ($x['file_path'] ?? '') : '');
            if ($pp !== '' && $pp !== $b && !in_array($pp, $st, true)) $st[] = $pp;
            if (count($st) >= 20) break;
        }
        if ($st) $d['tstills'] = $st;
        $d['img_v'] = 1;   // 스틸컷까지 받은 것 — 484차 전에 받아 둔 것(img_v 없음)은 한 번 다시 받음
        return ['ok' => true, 'd' => $d];
    }

    // ===================================================================================
    // ★ (2026-12-08 12:41, 464차 펜닐 요청) MetaTube
    // ===================================================================================

    /** 라이브러리의 인터넷 정보 종류 — 'tmdb'(영화·TV, 기본 — 종전 그대로) · 'mt'(MetaTube, 영화·홈 비디오) · 'off' */
    public static function srcOf(array $lib): string {
        $type = (string)($lib['type'] ?? '');
        $n = (string)($lib['net'] ?? 'tmdb');
        if ($n === 'off') return 'off';
        if ($n === 'metatube') return in_array($type, ['movie', 'home'], true) ? 'mt' : 'off';
        if ($n === 'both') return $type === 'movie' ? 'both' : ($type === 'home' ? 'mt' : ($type === 'tv' ? 'tmdb' : 'off'));   // ★ (2026-12-09 00:27, 490차 펜닐 요청 '인터넷 정보가 하나씩만 선택 — 복수로도') TMDB+MetaTube — 영화만 둘 다(홈 비디오는 MetaTube, TV 는 TMDB)
        return in_array($type, ['movie', 'tv'], true) ? 'tmdb' : 'off';
    }

    private static function mtUrl(): string { $u = (string)(self::settings()['mt_url'] ?? ''); return self::cleanMtUrl($u) ?? ''; }
    public static function mtOn(): bool { return self::mtUrl() !== '' && function_exists('curl_init'); }
    private static function mtCacheFile(int $libId): string { return self::dataDir() . '/media_meta/mt_' . $libId . '.json'; }
    private static function mtImgDir(): string { return self::dataDir() . '/media_meta/mtimg'; }

    // ★ (2026-12-09 07:27, 500차 펜닐 요청 '파일이 수백만 개여도 문제없게') 받아 둔 그림·가사 파일 — 한 폴더에 몰지 않고 이름의 md5 앞 2글자 폴더 256개로 나눔, 개수 한도로 지우지 않음.
    //   재현: 4000장이 넘으면 오래 전에 받은 것부터 1000장을 지워 자주 보는 포스터도 지워짐(100장마다 다시 본 포스터를 MetaTube 에 2번 물음) ·
    //   정리 한 번이 폴더 전체를 시각 순으로 늘어놓아 20만 장이면 4.4초(수백만 장이면 1분 넘음) — 음악 앨범 그림(4000장)·가사(2만 개)도 같은 방식이었음.
    //   → 볼 때 파일 시각을 새로 해 두고(하루 한 번만) 180일 동안 아무도 안 본 것만 지움. 정리는 새로 받을 때 50번에 한 번, 256개 중 폴더 하나만
    const CACHE_KEEP_DAYS = 180;
    /** 그림·가사 파일 자리(옛 자리 = 폴더 바로 아래에 있으면 새 자리로 옮김). 폴더는 만들지 않음 — 쓰기 전에 cacheDir */
    public static function cachePath(string $dir, string $name): string {
        $f = $dir . '/' . substr(md5($name), 0, 2) . '/' . $name;
        if (!is_file($f) && is_file($dir . '/' . $name) && self::cacheDir($f)) @rename($dir . '/' . $name, $f);
        return $f;
    }
    /** 그 파일이 들어갈 폴더 만들기 */
    public static function cacheDir(string $f): bool { $d = dirname($f); return is_dir($d) || @mkdir($d, 0755, true) || is_dir($d); }
    /** 보았음 — 하루에 한 번만 시각을 새로 함 */
    public static function cacheTouch(string $f): void { $m = (int)@filemtime($f); if ($m > 0 && $m < time() - 86400) @touch($f); }
    /** 정리 — 폴더 256개 중 하나(마구 고름)와 옛 자리: 180일 안 본 파일, 하루 지난 실패 표시, 한 시간 지난 쓰다 만 파일 */
    public static function cacheSweep(string $dir): void {
        $now = time();
        foreach ([$dir . '/' . sprintf('%02x', mt_rand(0, 255)), $dir] as $d) {
            foreach (glob($d . '/*', GLOB_NOSORT) ?: [] as $x) {
                if (is_dir($x)) continue;
                $age = $now - (int)@filemtime($x);
                if (preg_match('/\.(err|miss)$/', $x)) { if ($age > self::MISS_TTL) @unlink($x); }
                elseif (strpos(basename($x), '.tmp') !== false) { if ($age > 3600) @unlink($x); }
                elseif ($age > self::CACHE_KEEP_DAYS * 86400) @unlink($x);
            }
        }
    }

    /** 라이브러리를 지울 때 받아 둔 정보도 지움(그림은 여러 라이브러리가 같이 쓸 수 있어 그대로 — 500차: 180일 안 본 것만 저절로 정리) */
    public static function dropLib(int $libId): void {
        self::storeDrop('mt_' . $libId);   // ★ (2026-12-09 07:25, 500차 펜닐 요청 '파일이 수백만 개여도 문제없게') 옛 한 파일과 조각 모두
        self::storeDrop('tmdb_' . $libId);
        foreach (['tmdb', 'mt'] as $kind) {   // ★ (2026-12-09 01:50, 499차 펜닐 요청 '파일이 수만 개인데 언제 될지 모르겠네 — 개선 필요') 작품별 자세한 정보 폴더도
            $dd = self::detDir($kind, $libId);
            foreach (glob($dd . '/*', GLOB_ONLYDIR) ?: [] as $sub) { foreach (glob($sub . '/*') ?: [] as $x) @unlink($x); @rmdir($sub); }
            @rmdir($dd);
        }
        @unlink(self::dataDir() . '/media_meta/fill_' . $libId . '.lock');   // ★ (2026-12-09 00:17, 488차) 미리 받기 잠금 파일도
        foreach (glob(self::dataDir() . '/media_meta/left_' . $libId . '_*.json') ?: [] as $x) @unlink($x);   // ★ (2026-12-09 07:36, 500차 펜닐 요청 '파일이 수백만 개여도 문제없게') 남은 편수 기억도
    }

    /**
     * 파일·폴더 이름에서 품번 뽑기 — 못 찾으면 ''.
     *   ABP-200 · abp200 · abp00200(DMM 번호, 앞 0 은 세 자리까지 뗌) · 300MIUM-123 · FC2-PPV-1234567 · FC2PPV 1234567 · HEYZO-1234 · 123456_789 · 123456-789
     *   화질·코덱·디스크 같은 말(HD1080 · FLAC24 · CD01 · PART02 …)은 품번으로 보지 않음
     */
    public static function avNumber(string $s): string {
        $s = str_replace(['＿', '－', '　'], ['_', '-', ' '], $s);
        if (preg_match('/FC2[-_ ]?(?:PPV[-_ ]?)?(\d{5,8})(?!\d)/i', $s, $m)) return 'FC2-PPV-' . $m[1];
        if (preg_match('/HEYZO[-_ ]?(\d{3,5})(?!\d)/i', $s, $m)) return 'HEYZO-' . $m[1];
        if (preg_match('/(?<![0-9A-Za-z])(\d{6})([-_])(\d{2,3})(?![0-9])/', $s, $m)) return $m[1] . $m[2] . $m[3];
        static $bad = ['HD', 'FHD', 'UHD', 'QHD', 'SD', 'CD', 'DVD', 'BD', 'DISC', 'DISK', 'PART', 'PT', 'VOL', 'EP', 'CH', 'AV', 'AVC', 'HEVC',
                       'DTS', 'AAC', 'AC', 'DDP', 'DD', 'FLAC', 'MP', 'MKV', 'WEB', 'WEBRIP', 'BLURAY', 'REMUX', 'HDR', 'BIT', 'FPS', 'KBPS', 'MBPS',
                       'SEASON', 'EPISODE', 'CAM', 'VR', 'TS', 'TC', 'NO', 'NUM', 'PAGE', 'SAMPLE', 'TRAILER', 'COPY'];
        if (preg_match_all('/(?<![A-Za-z0-9])(\d{3}[A-Za-z]{2,6}|[A-Za-z]{2,6})([-_ ]?)(\d{2,5})(?![0-9])/', $s, $mm, PREG_SET_ORDER)) {
            foreach ($mm as $m) {
                $pre = strtoupper($m[1]);
                if (in_array($pre, $bad, true)) continue;
                if ($m[2] !== '-' && $m[2] !== '_' && preg_match('/^(19|20)\d\d$/', $m[3])) continue;   // 'Movie 2019' 처럼 띄어쓰기 뒤 연도는 품번 아님
                $m[2] = $m[3];
                $num = ltrim($m[2], '0');
                if ($num === '') continue;
                return $pre . '-' . str_pad($num, 3, '0', STR_PAD_LEFT);
            }
        }
        return '';
    }

    /** 항목의 품번 — 파일 이름 → 폴더 이름 → 제목 순(종전 enrichMt 안의 것을 ★ (2026-12-09 00:27, 490차 펜닐 요청 '인터넷 정보가 하나씩만 선택 — 복수로도') 함께 쓰게 함수로, 순서·규칙 그대로) */
    public static function mtNum(array $it): string {
        $p = (string)($it['path'] ?? '');
        $num = self::avNumber(pathinfo(basename($p), PATHINFO_FILENAME));
        if ($num === '') { $dn = basename(str_replace('\\', '/', dirname($p))); if ($dn !== '.' && $dn !== '') $num = self::avNumber($dn); }
        if ($num === '') $num = self::avNumber((string)($it['title'] ?? ''));
        return $num;
    }

    /** 품번 비교용 — 대문자·구분 글자 뺌·FC2PPV→FC2·숫자 앞 0 뺌 */
    private static function numKey(string $n): string {
        $k = preg_replace('/[^A-Z0-9]/', '', strtoupper($n));
        $k = str_replace('FC2PPV', 'FC2', (string)$k);
        return (string)preg_replace_callback('/\d+/', function ($m) { $t = ltrim($m[0], '0'); return $t === '' ? '0' : $t; }, $k);
    }

    private static function mtLoad(int $libId): array { return self::storeAll('mt_' . $libId); }   // ★ (2026-12-09 07:25, 500차 펜닐 요청 '파일이 수백만 개여도 문제없게') 목록 화면용(조각 모두) — 한 항목은 mtRec
    private static function mtRec(int $libId, string $key) { return self::storeGet('mt_' . $libId, $key); }
    private static function tmRec(int $libId, string $key) { return self::storeGet('tmdb_' . $libId, $key); }

    private static function mtPut(int $libId, string $key, array $rec): void { self::putRec('mt', $libId, $key, $rec); }   // ★ (2026-12-09 01:50, 499차 펜닐 요청 '파일이 수만 개인데 언제 될지 모르겠네 — 개선 필요')

    /** 그림 주소(FileStation 이 대신 받음) — k: p 포스터 · b 배경 · s 스틸컷(i 번째) */
    private static function imgUrl(int $libId, string $key, string $k, int $t, int $i = 0): string {
        return 'api.php?action=media_net_img&lib=' . $libId . '&key=' . rawurlencode($key) . '&k=' . $k . (($k === 's' || $k === 'a') ? '&i=' . $i : '') . '&v=' . $t;
    }

    /** 목록 화면 — 받아 둔 것만(바깥 접속 없음): 제목(품번 붙임)·포스터 */
    private static function applyCachedMt(int $libId, array $items): array {
        $c = self::mtLoad($libId);
        if (!$c) return $items;
        foreach ($items as &$it) {
            $key = (string)($it['key'] ?? '');
            $r = $c[$key] ?? null;
            if (!is_array($r) || empty($r['ok']) || !is_array($r['d'] ?? null)) continue;
            $d = $r['d'];
            if (empty($it['poster'])) $it['mposter'] = self::imgUrl($libId, $key, 'p', (int)($r['t'] ?? 0));
            if (empty($it['fanart'])) $it['mbackdrop'] = self::imgUrl($libId, $key, 'b', (int)($r['t'] ?? 0));   // ★ (2026-12-09 01:25, 498차 펜닐 제보 '홈에서 이어보기/골라보기/새로추가 등등 갱신이 안되네') 홈 이어 보기·큰 배경
            if (!empty($d['title'])) { $it['file_title'] = (string)($it['title'] ?? ''); $it['title'] = $d['title']; }
        }
        unset($it);
        return $items;
    }

    /** 상세 — 품번으로 MetaTube 에 묻고(받아 둔 것이 새것이면 그대로) 채움. 내 파일 그림·스틸컷이 있으면 그것이 우선 */
    private static function enrichMt(array $lib, array $it): array {
        $libId = (int)$lib['id'];
        $key = (string)($it['key'] ?? '');
        if ($key === '' || !empty($it['is_series'])) return $it;
        $c = [$key => self::mtRec($libId, $key)];   // ★ (2026-12-09 07:25, 500차 펜닐 요청 '파일이 수백만 개여도 문제없게') 한 항목은 그 조각만
        $rec = $c[$key] ?? null;
        $now = time();
        if (!self::mtOn()) $rec = (is_array($rec) && !empty($rec['ok'])) ? $rec : null;
        elseif (!is_array($rec) || ($now - (int)($rec['t'] ?? 0)) > (!empty($rec['ok']) ? self::OK_TTL : (!empty($rec['err']) ? self::ERR_TTL : self::MISS_TTL))) {
            $num = self::mtNum($it);
            $rec = $num === '' ? ['ok' => false, 'nonum' => true] : self::fetchMt($num);
            $rec['t'] = $now;
            if (!empty($rec['err']) && is_array($c[$key] ?? null) && !empty($c[$key]['ok'])) {
                $rec = $c[$key];   // 잠깐 안 될 때는 예전 것을 쓰고 10분 뒤 다시(TMDB 와 같음)
                $rec['t'] = $now - self::OK_TTL + self::ERR_TTL;
            }
            self::mtPut($libId, $key, $rec);
        }
        $rec = self::fullRec('mt', $libId, $key, $rec);   // ★ (2026-12-09 01:50, 499차 펜닐 요청 '파일이 수만 개인데 언제 될지 모르겠네 — 개선 필요')
        if (empty($rec['ok']) || !is_array($rec['d'] ?? null)) return $it;
        $d = $rec['d'];
        $t = (int)($rec['t'] ?? 0);
        $it['file_title'] = (string)($it['title'] ?? '');
        foreach (['title', 'original_title', 'plot', 'genres', 'runtime', 'rating', 'directors', 'actors', 'num', 'release', 'studio', 'label', 'set'] as $k) {
            if (isset($d[$k]) && $d[$k] !== '' && $d[$k] !== []) $it[$k] = $d[$k];
        }
        if (empty($it['year']) && !empty($d['year'])) $it['year'] = $d['year'];
        if (empty($it['poster'])) $it['mposter'] = self::imgUrl($libId, $key, 'p', $t);
        if (empty($it['fanart']) && empty($it['landscape'])) $it['mbackdrop'] = self::imgUrl($libId, $key, 'b', $t);
        if (empty($it['stills']) && !empty($d['stills'])) {
            $it['mstills'] = [];
            foreach (array_keys($d['stills']) as $i) $it['mstills'][] = self::imgUrl($libId, $key, 's', $t, (int)$i);
        }
        if (!empty($d['actors'])) {   // ★ (2026-12-08 23:12, 484차 펜닐 요청) 출연 — 이름 + 사진(배우 검색으로 FileStation 이 대신 받음, 그림을 볼 때 하나씩)
            $it['mcast'] = [];
            foreach (array_slice(array_values((array)$d['actors']), 0, 20) as $i => $n) $it['mcast'][] = ['name' => (string)$n, 'img' => self::imgUrl($libId, $key, 'a', $t, $i)];
        }
        $it['from_mt'] = (string)($d['provider'] ?? '');
        return $it;
    }

    /** MetaTube GET — JSON 의 data 를 돌려줌(없으면 null). $err: 접속 실패·서버 오류·토큰 틀림 */
    private static function mtGet(string $path, array $q, bool &$err, int $timeout = 25, ?int &$code = null) {
        $url = self::mtUrl() . $path . ($q ? '?' . http_build_query($q, '', '&', PHP_QUERY_RFC3986) : '');
        $hdr = ['Accept: application/json'];
        $tok = (string)(self::settings()['mt_token'] ?? '');
        if ($tok !== '') $hdr[] = 'Authorization: Bearer ' . $tok;
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $hdr, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_MAXFILESIZE => 8388608,
            CURLOPT_USERAGENT => 'FileStation/' . (defined('APP_VERSION') ? APP_VERSION : '5'),
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
        ]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $cerr = curl_errno($ch);
        curl_close($ch);
        if ($cerr || $body === false || $code === 0 || $code >= 500 || $code === 401 || $code === 403 || $code === 429) {
            $err = true;
            self::log('MetaTube 접속 실패 ' . preg_replace('~[^A-Za-z0-9/_\-.]~', '', substr($path, 0, 60)) . ' HTTP ' . $code . ' curl ' . $cerr);
            return null;
        }
        if ($code !== 200) return null;
        $j = json_decode((string)$body, true);
        return is_array($j) && array_key_exists('data', $j) ? $j['data'] : null;
    }

    /** 품번으로 찾고 → 자세히. 결과: ['ok'=>bool, 'err'=>bool, 'd'=>[...]] */
    private static function fetchMt(string $num): array {
        $err = false;
        $res = self::mtGet('/v1/movies/search', ['q' => $num], $err, 45);   // 여러 정보처를 한꺼번에 찾아 느릴 수 있음(MetaTube 기본 한도 1분) — 상세 요청 한도 120초 안
        if ($err) return ['ok' => false, 'err' => true];
        if (!is_array($res)) return ['ok' => false];
        $want = self::numKey($num);
        $hit = null;
        foreach ($res as $r) {   // 품번이 같은 것만(MetaTube 가 정한 순서 — 첫 것)
            if (is_array($r) && self::numKey((string)($r['number'] ?? '')) === $want && (string)($r['provider'] ?? '') !== '' && (string)($r['id'] ?? '') !== '') { $hit = $r; break; }
        }
        if (!$hit) { self::log('MetaTube 품번 안 맞음 ' . $num . ' (결과 ' . count($res) . '개)'); return ['ok' => false]; }
        $prov = (string)$hit['provider'];
        $id = (string)$hit['id'];
        if (!preg_match('/^[A-Za-z0-9._\-]{1,40}$/', $prov) || strlen($id) > 200) return ['ok' => false];
        $info = self::mtGet('/v1/movies/' . rawurlencode($prov) . '/' . rawurlencode($id), [], $err, 30);
        if ($err) return ['ok' => false, 'err' => true];
        if (!is_array($info)) return ['ok' => false];
        $d = ['provider' => $prov, 'id' => $id];
        $number = self::cut($info['number'] ?? $hit['number'] ?? $num, 40);
        $d['num'] = $number;
        $title = self::cut($info['title'] ?? '', 300);
        if ($title !== '' && stripos($title, $number) !== 0) $title = $number . ' ' . $title;   // 목록에서 품번이 보이게(MetaTube 젤리핀 플러그인과 같음)
        $d['title'] = $title !== '' ? $title : $number;
        $sum = self::cut($info['summary'] ?? '', 4000);
        if ($sum !== '') $d['plot'] = $sum;
        $dir = self::cut($info['director'] ?? '', 80);
        if ($dir !== '') $d['directors'] = [$dir];
        foreach (['actors' => 20, 'genres' => 12] as $k => $max) {
            $a = [];
            foreach ((array)($info[$k] ?? []) as $x) { $x = self::cut($x, 80); if ($x !== '' && !in_array($x, $a, true)) $a[] = $x; if (count($a) >= $max) break; }
            if ($a) $d[$k] = $a;
        }
        foreach (['maker' => 'studio', 'label' => 'label', 'series' => 'set'] as $from => $to) { $v = self::cut($info[$from] ?? '', 120); if ($v !== '') $d[$to] = $v; }
        if (!empty($d['label']) && !empty($d['studio']) && $d['label'] === $d['studio']) unset($d['label']);
        if (preg_match('/^((?:19|20)\d{2})-(\d{2})-(\d{2})/', (string)($info['release_date'] ?? ''), $m) && $m[1] . $m[2] . $m[3] !== '00010101') { $d['release'] = $m[1] . '-' . $m[2] . '-' . $m[3]; $d['year'] = (int)$m[1]; }
        $rt = (int)($info['runtime'] ?? 0);
        if ($rt > 0 && $rt < 1000) $d['runtime'] = $rt;
        $sc = (float)($info['score'] ?? 0);
        if ($sc > 0) $d['rating'] = number_format(min(10, $sc * 2), 1, '.', '');   // MetaTube 점수는 5점 만점
        $st = [];
        foreach ((array)($info['preview_images'] ?? []) as $u) { $u = (string)$u; if (preg_match('#^https?://#i', $u) && strlen($u) <= 1000) $st[] = $u; if (count($st) >= 30) break; }
        if ($st) $d['stills'] = $st;
        return ['ok' => true, 'd' => $d];
    }

    /** [연결 시험] — 정보처 수(공개 경로)와 토큰(잠긴 경로)을 따로 확인. 결과: ['ok'=>bool, 'n'=>정보처 수, 'error'=>까닭] */
    public static function mtTest(): array {
        if (!function_exists('curl_init')) return ['ok' => false, 'error' => 'curl'];
        if (self::mtUrl() === '') return ['ok' => false, 'error' => __('media_net_mt_nourl', 'MetaTube 주소를 먼저 저장해 주세요.')];
        $err = false;
        $code = 0;
        $pv = self::mtGet('/v1/providers', [], $err, 8, $code);
        if ($err || !is_array($pv)) return ['ok' => false, 'error' => __('media_net_mt_noconn', 'MetaTube 에 연결하지 못했습니다.') . ' (HTTP ' . $code . ')'];
        $n = count((array)($pv['movie_providers'] ?? []));
        $err = false;
        self::mtGet('/v1/db/version', [], $err, 8, $code);
        if ($code === 401 || $code === 403) return ['ok' => false, 'error' => __('media_net_mt_token', 'MetaTube 토큰이 맞지 않습니다.')];
        if ($err) return ['ok' => false, 'error' => __('media_net_mt_noconn', 'MetaTube 에 연결하지 못했습니다.') . ' (HTTP ' . $code . ')'];
        return ['ok' => true, 'n' => $n];
    }

    /**
     * ★ (2026-12-08 23:55, 486차 펜닐 요청 '[연결 시험] 성공 시 못 찾음 기록 지우기')
     *   [연결 시험]이 성공하면 받아 둔 기록 가운데 '못 찾음'·'접속 실패'만 지움 → 다음에 상세를 열 때 바로 다시 찾음(받아 둔 정보는 그대로).
     *   프록시·WARP·키를 바꾼 뒤 하루(못 찾음) 기다리지 않게. $files 는 라이브러리별 기록 파일들(각 파일의 .lock 으로 잠금 — 쓰는 쪽과 같음). 지운 개수를 돌려줌
     */
    public static function pruneMisses(array $files): int {
        $n = 0;
        foreach ($files as $f) {
            if (!is_file($f)) continue;
            $lh = @fopen($f . '.lock', 'c');
            if (!$lh) continue;
            if (!flock($lh, LOCK_EX)) { fclose($lh); continue; }
            $c = json_decode((string)@file_get_contents($f), true);
            if (is_array($c)) {
                $before = count($c);
                $c = array_filter($c, function ($r) { return is_array($r) && !empty($r['ok']); });
                $cut = $before - count($c);
                if ($cut > 0) {
                    $tmp = $f . '.tmp' . getmypid();
                    if (@file_put_contents($tmp, json_encode($c, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)) !== false && @rename($tmp, $f)) { $n += $cut; unset(self::$idxMemo[$f]); }   // ★ (2026-12-09 09:03, 505차 재점검 재현) 500차 '1초 안엔 다시 보지 않음' 기억 때문에 같은 요청 안에서 지운 못 찾음이 1초 동안 그대로 읽혔음(지금 이 뒤에 읽는 곳은 없음) — 쓴 조각은 기억도 버림
                    else @unlink($tmp);
                }
            }
            flock($lh, LOCK_UN);
            fclose($lh);
        }
        return $n;
    }
    /** ★ (2026-12-08 23:55, 486차 펜닐 요청 '[연결 시험] 성공 시 못 찾음 기록 지우기') 그림 실패 표시(.err·.miss) 지우기 — 다음에 볼 때 다시 받음. 지운 개수 */
    public static function pruneMarks(string $dir): int {
        $n = 0;
        foreach (array_merge(glob($dir . '/*.err') ?: [], glob($dir . '/*.miss') ?: [], glob($dir . '/*/*.err') ?: [], glob($dir . '/*/*.miss') ?: []) as $f) if (@unlink($f)) $n++;   // ★ (2026-12-09 07:27, 500차 펜닐 요청 '파일이 수백만 개여도 문제없게') 나눈 폴더 안도
        return $n;
    }
    /** ★ (2026-12-08 23:55, 486차 펜닐 요청 '[연결 시험] 성공 시 못 찾음 기록 지우기') TMDB('tmdb')·MetaTube('mt') 못 찾음 기록 지우기 */
    public static function clearMisses(string $kind): int {
        $dir = self::dataDir() . '/media_meta';
        if ($kind === 'tmdb') return self::pruneMisses(self::storeFiles('tmdb_'));   // ★ (2026-12-09 07:25, 500차 펜닐 요청 '파일이 수백만 개여도 문제없게') 옛 한 파일 + 조각
        if ($kind === 'mt') return self::pruneMisses(self::storeFiles('mt_')) + self::pruneMarks(self::mtImgDir());
        return 0;
    }

    /**
     * ★ (2026-12-08 23:21, 485차 펜닐 요청 '사용자 환경에 맞게 설정할수 있는것 라이브러리 관리에 표시') 설정 도우미가 쓸 이 서버 정보 — 관리자에게만.
     *   os(win·linux·mac) · FileStation 이 도커 안에서 도는지 · OnlyOffice 사용 중 · 8080~8089 중 이 서버에서 이미 쓰는 포트(MetaTube 가 대답하면 'mt')와 MetaTube 에 권할 포트 ·
     *   PHP 인증서 파일(curl.cainfo) 지정 여부와 php.ini 위치·권하는 cacert.pem 자리(윈도만 필요 — 리눅스는 시스템 인증서를 씀)
     */
    public static function envInfo(array $siteSettings): array {
        $os = PHP_OS_FAMILY === 'Windows' ? 'win' : (PHP_OS_FAMILY === 'Darwin' ? 'mac' : 'linux');
        $oo = !empty($siteSettings['onlyoffice']['enabled']) && trim((string)($siteSettings['onlyoffice']['server'] ?? '')) !== '';
        $ports = [];
        $mtPort = 0;
        $saved = self::mtUrl();
        $savedPort = ($saved !== '' && preg_match('~^https?://(?:127\.0\.0\.1|localhost)(?::(\d+))?~i', $saved, $m)) ? (int)($m[1] ?? 80) : 0;
        for ($pt = 8080; $pt <= 8089; $pt++) {
            $fp = @fsockopen('127.0.0.1', $pt, $en, $es, 0.25);
            if (!$fp) continue;
            $st = 'used';
            @stream_set_timeout($fp, 1);
            @fwrite($fp, "GET /v1/providers HTTP/1.0\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n");
            $head = '';
            while (!feof($fp) && strlen($head) < 4096) { $piece = @fread($fp, 4096); if ($piece === false || $piece === '') break; $head .= $piece; }
            @fclose($fp);
            if (preg_match('~^HTTP/\S+ 200~', $head) && stripos($head, 'movie_providers') !== false) { $st = 'mt'; if (!$mtPort) $mtPort = $pt; }
            $ports[$pt] = $st;
        }
        $suggest = $savedPort ?: $mtPort;
        if (!$suggest) for ($pt = 8080; $pt <= 8089; $pt++) if (!isset($ports[$pt])) { $suggest = $pt; break; }
        $ca = (string)ini_get('curl.cainfo');
        $ini = (string)php_ini_loaded_file();
        return [
            'os' => $os,
            'in_docker' => is_file('/.dockerenv'),
            'oo' => $oo,
            'ports' => $ports,
            'port' => $suggest ?: 8090,
            'mt_running' => $mtPort,
            'ca_ok' => $os !== 'win' || ($ca !== '' && is_file($ca)),
            'ca_set' => $ca !== '',
            'php_ini' => $ini,
            'pem' => $os === 'win' ? (($ini !== '' ? dirname($ini) : 'C:\\php') . '\\extras\\ssl\\cacert.pem') : '',
        ];
    }

    /**
     * ★ (2026-12-08 22:38, 481차 펜닐 요청 'tmdb 키를 넣었는데 정상인지 아닌지') TMDB [연결 시험] — 저장된 키로 /configuration 을 한 번 물음.
     *   키가 틀림(401)·인증서 확인 실패(윈도 PHP 의 curl.cainfo 없음)·주소 못 찾음(DNS)·접속 안 됨·시간 초과를 나눠 알려 줌. 결과: ['ok'=>bool, 'error'=>까닭]
     */
    public static function tmdbTest(): array {
        if (!function_exists('curl_init')) return ['ok' => false, 'error' => 'curl'];
        $k = self::tmdbKey();
        if ($k === '') return ['ok' => false, 'error' => __('media_net_tmdb_nokey', 'TMDB 키를 먼저 저장해 주세요.')];
        $hdr = ['Accept: application/json'];
        $q = [];
        if (strncmp($k, 'eyJ', 3) === 0) $hdr[] = 'Authorization: Bearer ' . $k; else $q['api_key'] = $k;   // tmdbGet 과 같은 방식
        $ch = curl_init(self::base() . '/configuration' . ($q ? '?' . http_build_query($q, '', '&', PHP_QUERY_RFC3986) : ''));
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $hdr, CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_MAXFILESIZE => 1048576,
            CURLOPT_USERAGENT => 'FileStation/' . (defined('APP_VERSION') ? APP_VERSION : '5'),
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
        ]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $cerr = curl_errno($ch);
        curl_close($ch);
        $tail = ' (HTTP ' . $code . ($cerr ? ' · curl ' . $cerr : '') . ')';
        if ($cerr) {
            self::log('TMDB 연결 시험 실패 HTTP ' . $code . ' curl ' . $cerr);
            if (in_array($cerr, [35, 51, 53, 58, 60, 77, 83], true)) return ['ok' => false, 'error' => __('media_net_tmdb_ssl', 'TMDB 보안 연결(인증서) 확인에 실패했습니다. 서버 php.ini 의 curl.cainfo(cacert.pem)를 확인해 주세요.') . $tail];
            if ($cerr === 6) return ['ok' => false, 'error' => __('media_net_tmdb_dns', 'TMDB 주소를 찾지 못했습니다(DNS). 서버의 인터넷·DNS 설정을 확인해 주세요.') . $tail];
            if ($cerr === 28) return ['ok' => false, 'error' => __('media_net_tmdb_timeout', 'TMDB 응답이 없습니다(시간 초과). 서버의 인터넷·방화벽을 확인해 주세요.') . $tail];
            return ['ok' => false, 'error' => __('media_net_tmdb_noconn', 'TMDB 에 접속하지 못했습니다. 서버의 인터넷·방화벽을 확인해 주세요.') . $tail];
        }
        if ($code === 401) return ['ok' => false, 'error' => __('media_net_tmdb_badkey', 'TMDB 키가 맞지 않습니다. themoviedb.org 설정 → API 에서 키를 다시 복사해 주세요.') . $tail];
        $j = ($code === 200) ? json_decode((string)$body, true) : null;
        if (!is_array($j) || !isset($j['images'])) {
            self::log('TMDB 연결 시험 응답 이상 HTTP ' . $code);
            return ['ok' => false, 'error' => __('media_net_tmdb_noconn', 'TMDB 에 접속하지 못했습니다. 서버의 인터넷·방화벽을 확인해 주세요.') . $tail];
        }
        return ['ok' => true];
    }

    /**
     * 그림 보내기(권한은 부르는 쪽이 확인) — 받아 둔 것이 있으면 그것, 없으면 MetaTube 에서 받아 저장 후. 못 보내면 false.
     *   실패는 10분 동안 다시 묻지 않음(.err 표시). 500차: 그림은 폴더 256개에 나눠 두고 180일 동안 안 본 것만 지움(종전 4000장 넘으면 1000장).
     */
    public static function serveImg(int $libId, string $key, string $k, int $i): bool {
        $r = self::fullRec('mt', $libId, $key, self::mtRec($libId, $key));   // ★ (2026-12-09 07:25, 500차 한 조각만) · (2026-12-09 01:50, 499차 펜닐 요청 '파일이 수만 개인데 언제 될지 모르겠네 — 개선 필요')
        if (!is_array($r) || empty($r['ok']) || !is_array($r['d'] ?? null)) return false;
        $d = $r['d'];
        $prov = (string)($d['provider'] ?? '');
        $id = (string)($d['id'] ?? '');
        if ($prov === '' || $id === '') return false;
        if ($k === 'a') return self::serveActor($d, $i);   // ★ (2026-12-08 23:12, 484차 펜닐 요청)
        $q = [];
        if ($k === 'p') $path = '/v1/images/primary/';
        elseif ($k === 'b') $path = '/v1/images/backdrop/';
        elseif ($k === 's' && isset($d['stills'][$i])) { $path = '/v1/images/backdrop/'; $q['url'] = (string)$d['stills'][$i]; }
        else return false;
        $path .= rawurlencode($prov) . '/' . rawurlencode($id);
        $dir = self::mtImgDir();
        $f = self::cachePath($dir, sha1($prov . '|' . $id . '|' . $k . '|' . ($q['url'] ?? '')) . '.jpg');   // ★ (2026-12-09 07:27, 500차 펜닐 요청 '파일이 수백만 개여도 문제없게') 폴더 256개
        if (!is_file($f)) {
            if (is_file($f . '.err') && time() - (int)@filemtime($f . '.err') < self::ERR_TTL) return false;
            if (!self::mtOn()) return false;
            if (!self::cacheDir($f)) return false;
            $url = self::mtUrl() . $path . ($q ? '?' . http_build_query($q, '', '&', PHP_QUERY_RFC3986) : '');
            $hdr = [];
            $tok = (string)(self::settings()['mt_token'] ?? '');
            if ($tok !== '') $hdr[] = 'Authorization: Bearer ' . $tok;
            $ch = curl_init($url);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $hdr, CURLOPT_TIMEOUT => 30, CURLOPT_CONNECTTIMEOUT => 4,
                CURLOPT_FOLLOWLOCATION => false, CURLOPT_MAXFILESIZE => 15728640, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
                CURLOPT_USERAGENT => 'FileStation/' . (defined('APP_VERSION') ? APP_VERSION : '5')]);
            $body = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            $isImg = is_string($body) && strlen($body) > 100 && strlen($body) <= 15728640 && (strncmp($body, "\xFF\xD8\xFF", 3) === 0);   // MetaTube 는 늘 JPEG 로 줌
            if ($code !== 200 || !$isImg) {
                @touch($f . '.err');
                self::log('MetaTube 그림 실패 ' . $k . ' ' . preg_replace('~[^A-Za-z0-9_\-]~', '', $prov) . ' HTTP ' . $code);
                return false;
            }
            $tmp = $f . '.tmp' . getmypid();
            if (@file_put_contents($tmp, $body) === false || !@rename($tmp, $f)) { @unlink($tmp); return false; }
            @unlink($f . '.err');
            if (mt_rand(1, 50) === 1) self::cacheSweep($dir);   // ★ (2026-12-09 07:27, 500차 펜닐 요청 '파일이 수백만 개여도 문제없게') 4000장 한도(오래 받은 것부터 1000장) 대신 180일 안 본 것만
        } else self::cacheTouch($f);
        while (ob_get_level()) ob_end_clean();
        header_remove('Pragma');
        header_remove('Expires');
        header('Content-Type: image/jpeg');
        header('Content-Length: ' . (int)filesize($f));
        header('Cache-Control: private, max-age=2592000');
        header('X-Content-Type-Options: nosniff');
        readfile($f);
        return true;
    }

    /**
     * ★ (2026-12-08 23:12, 484차 펜닐 요청) MetaTube 출연 사진 — 배우 이름으로 /v1/actors/search(토큰) → 사진이 있는 첫 결과(이름이 같은 것 먼저) →
     *   /v1/images/primary/{정보처}/{번호}. 같은 이름은 한 장만 받아 둠(mtimg/actor_…). 없는 배우는 하루, 접속 실패는 10분 쉼
     */
    private static function serveActor(array $d, int $i): bool {
        $name = trim((string)(((array)($d['actors'] ?? []))[$i] ?? ''));
        if ($name === '') return false;
        $dir = self::mtImgDir();
        $f = self::cachePath($dir, 'actor_' . sha1(mb_strtolower($name, 'UTF-8')) . '.jpg');   // ★ (2026-12-09 07:27, 500차 펜닐 요청 '파일이 수백만 개여도 문제없게') 폴더 256개
        if (!is_file($f)) {
            if (is_file($f . '.miss') && time() - (int)@filemtime($f . '.miss') < self::MISS_TTL) return false;
            if (is_file($f . '.err') && time() - (int)@filemtime($f . '.err') < self::ERR_TTL) return false;
            if (!self::mtOn()) return false;
            if (!self::cacheDir($f)) return false;
            $err = false;
            $res = self::mtGet('/v1/actors/search', ['q' => $name], $err, 25);
            if ($err) { @touch($f . '.err'); return false; }
            $hit = null;
            foreach ((array)$res as $r) {
                if (!is_array($r) || empty($r['images']) || (string)($r['provider'] ?? '') === '' || (string)($r['id'] ?? '') === '') continue;
                if (mb_strtolower((string)($r['name'] ?? ''), 'UTF-8') === mb_strtolower($name, 'UTF-8')) { $hit = $r; break; }
                if (!$hit) $hit = $r;
            }
            $prov = $hit ? (string)$hit['provider'] : '';
            $aid = $hit ? (string)$hit['id'] : '';
            if (!$hit || !preg_match('/^[A-Za-z0-9._\-]{1,40}$/', $prov) || strlen($aid) > 200) { @touch($f . '.miss'); self::log('MetaTube 배우 사진 없음 (결과 ' . count((array)$res) . '개)'); return false; }
            $hdr = [];
            $tok = (string)(self::settings()['mt_token'] ?? '');
            if ($tok !== '') $hdr[] = 'Authorization: Bearer ' . $tok;
            $ch = curl_init(self::mtUrl() . '/v1/images/primary/' . rawurlencode($prov) . '/' . rawurlencode($aid));
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $hdr, CURLOPT_TIMEOUT => 30, CURLOPT_CONNECTTIMEOUT => 4,
                CURLOPT_FOLLOWLOCATION => false, CURLOPT_MAXFILESIZE => 15728640, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
                CURLOPT_USERAGENT => 'FileStation/' . (defined('APP_VERSION') ? APP_VERSION : '5')]);
            $body = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($code !== 200 || !is_string($body) || strlen($body) <= 100 || strncmp($body, "\xFF\xD8\xFF", 3) !== 0) {
                @touch($f . ($code === 404 ? '.miss' : '.err'));
                self::log('MetaTube 배우 사진 실패 ' . preg_replace('~[^A-Za-z0-9_\-]~', '', $prov) . ' HTTP ' . $code);
                return false;
            }
            $tmp = $f . '.tmp' . getmypid();
            if (@file_put_contents($tmp, $body) === false || !@rename($tmp, $f)) { @unlink($tmp); return false; }
            @unlink($f . '.err'); @unlink($f . '.miss');
            if (mt_rand(1, 50) === 1) self::cacheSweep($dir);   // ★ (2026-12-09 07:27, 500차 펜닐 요청 '파일이 수백만 개여도 문제없게')
        } else self::cacheTouch($f);
        while (ob_get_level()) ob_end_clean();
        header_remove('Pragma');
        header_remove('Expires');
        header('Content-Type: image/jpeg');
        header('Content-Length: ' . (int)filesize($f));
        header('Cache-Control: private, max-age=2592000');
        header('X-Content-Type-Options: nosniff');
        readfile($f);
        return true;
    }
}

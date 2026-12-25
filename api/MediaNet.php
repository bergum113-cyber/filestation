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
    // ★ (2026-12-11 09:54, 518차 펜닐 요청 '인터넷 정보 전체 받기는 처음부터 다시 받는 건가 — 이미 받았다면 더 받을 필요가 없게 개선' · '신규 파일이 갱신되면 메타정보도 자동으로 같이 갱신')
    //   못 찾음은 거듭될수록 늦게: 1번째 하루 · 2번째 7일 · 3번째부터 30일. 영화 이름이 아님(junk)·품번 없음(nonum)은 처음부터 30일 — 종전엔 날마다 다시 물어
    //   일반 동영상이 많은 라이브러리는 날마다 수천 편이 '받는 중 · 남은 N편'에 다시 잡혔음. 받은 것 30일·접속 실패 10분은 그대로
    const JUNK_V = 2;   // ★ (2026-12-12 14:48, 555차 재검토 재현 — 554차가 TV '24'·애니 '86' 에 남긴 '못 쓰는 이름' 기록은 30일 동안 다시 묻지 않아 555차로 바꿔도 그대로) '못 쓰는 이름' 판정 판 — 규칙을 바꾸면 올림
    private static function ttlOf($rec): int {
        if (!empty($rec['ok'])) return self::OK_TTL;
        if (!empty($rec['err'])) return self::ERR_TTL;
        if (!empty($rec['junk']) && (int)($rec['jv'] ?? 0) < self::JUNK_V) return -1;   // ★ (2026-12-12 14:48, 555차 재검토 재현 — 554차가 TV '24'·애니 '86' 에 남긴 '못 쓰는 이름' 기록은 30일 동안 다시 묻지 않아 555차로 바꿔도 그대로) 판(jv)이 없는 옛 '못 쓰는 이름' 기록은 한 번 다시 판정(여전히 못 쓰는 이름이면 바깥에 묻지 않고 그 자리에서)
        if (!empty($rec['junk']) || !empty($rec['nonum'])) return self::OK_TTL;
        $n = (int)($rec['mn'] ?? 1);
        return $n <= 1 ? self::MISS_TTL : ($n === 2 ? 7 * 86400 : self::OK_TTL);
    }
    /** 새 기록이 못 찾음이면 몇 번째인지 적음(바로 앞도 못 찾음이면 +1) */
    private static function markMiss(array $rec, $prev): array {
        if (!empty($rec['ok']) || !empty($rec['err'])) return $rec;
        $rec['mn'] = (is_array($prev) && empty($prev['ok']) && empty($prev['err'])) ? min(9, (int)($prev['mn'] ?? 1) + 1) : 1;
        return $rec;
    }
    // ★ (2026-12-09 01:13, 495차 펜닐 제보 'TMDB 정보 갱신에서 존윅4 는 되고 나머지는 안 됨 — 파일명 개선')
    //   TMDB 검색어 만드는 방식(tmdbQueries)의 판 — 바꾸면 올림. 못 찾음 기록이 이보다 옛 판이면 하루를 기다리지 않고 한 번 다시 찾음
    //   (재현: 옛 방식으로 못 찾은 6편은 검색어를 고친 뒤에도 하루 동안 다시 묻지 않아 그대로 '못 찾음' — 489·490·493차 개선이 바로 안 보였음)
    const SEL_V = 2;   // ★ (2026-12-12 15:32, 557차) 2: 숫자 이름 회차는 폴더 이름과 제목이 같을 때만(옛 기록도 바깥 접속 없이 다시 맞춰 봄)   // ★ (2026-12-12 15:14, 556차 펜닐 제보·화면 '실제 파일은 숫자.mp4(…/초코커플/영상/9.mp4)인데 TMDB TV 영상연에는 손대지 마!(2020)로 연결') 고르기 규칙 판 — 받은(ok) 기록만 바깥 접속 없이 새 규칙으로 다시 맞춰 봄(requalify). 못 찾음 기록은 다시 묻지 않음(규칙이 더 엄해질 때만 올림)
    const TMDB_QV = 5;   // ★ (2026-12-11 07:47, 515차 펜닐 요청 'MeganD - BL.mov 는 TMDB/MetaTube 둘 다 없는 일반 동영상 파일 이름 — 연결 규칙을 구글링·깃허브 등 확인해서 개선·교정') 5 — 영문 이름은 단어 단위로 고르고 카메라·화면 녹화 이름은 묻지 않음(이미 잘못 붙은 것도 한 번 다시 찾아 바로잡음, 직접 고른 작품은 그대로)
    //                       ★ 4: ★ (2026-12-10 23:07, 512차 펜닐 제보 '파일 이름과 매칭이 잘못된 것들이 많음 — AndreaV - ILuvHJ 1·MeganD - BL → Come See Me in the Good Light, 1 3 → 1 더하기 3, 1 10 → 1:10' · 'like 도 해야 해소된 것도 있어서') 4 — 결과 고르기(bestHit)를 바꿔, 이미 잘못 붙어 저장된 것도 한 번 다시 찾음(직접 고른 작품(pin)은 그대로)
    //                       ★ (2026-12-09 01:22, 497차 펜닐 제보 '노바디 Nobody,2020 을 노바디 웍스(Nobody Walks)로 잘못 연결') 3 — 고르는 방식이 바뀌어 받은 기록(ok)도 옛 판이면 한 번 다시 찾음(잘못 붙은 작품 바로잡기)
    const IMG_RE = '~^/[A-Za-z0-9_\-]{1,80}\.(?:jpg|jpeg|png)$~';

    private static function dataDir(): string { return defined('DATA_PATH') ? DATA_PATH : (__DIR__ . '/../data'); }
    private static function settingsFile(): string { return self::dataDir() . '/media_net.json'; }

    public static function settings(): array {
        $f = self::settingsFile();
        $s = is_file($f) ? json_decode((string)@file_get_contents($f), true) : null;
        return is_array($s) ? $s : [];
    }

    /** ★ (2026-12-15 14:51, 609차 펜닐 요청 '인터넷 전체 받기를 수동으로 눌러 주고 있는데 자동으로 안 되나' · 펜닐 결정: 하루 한 번 자동) 전체 받기 하루 한 번 자동 — 기본 켬 */
    public static function bgAutoOn(string $sec = 'video'): bool { $s = self::settings(); $k = $sec === 'music' ? 'mu_bg_auto' : 'bg_auto'; return !array_key_exists($k, $s) || !empty($s[$k]); }   // ★ (2026-12-15 16:31, 613차 펜닐 요청 '음악 라이브러리 관리에 인터넷 정보가 미디어처럼 뭔가 없음 — 개선') 음악은 mu_bg_auto(따로)

    /** 화면(관리자)에 주는 모양 — 키 자체는 보내지 않음 */
    public static function publicSettings(): array {
        $s = self::settings();
        $k = (string)($s['tmdb_key'] ?? '');
        // ★ (2026-12-08 12:41, 464차 펜닐 요청) MetaTube 주소는 관리자 화면에만 그대로(이 함수는 관리자 응답에만 쓰임), 토큰은 '있음'만
        return ['tmdb_set' => $k !== '', 'tmdb_tail' => $k !== '' ? substr($k, -4) : '',
                'mt_url' => (string)($s['mt_url'] ?? ''), 'mt_token_set' => (string)($s['mt_token'] ?? '') !== '',
                'mu_on' => !empty($s['mu_on']), 'mu_dz' => !array_key_exists('mu_dz', $s) || !empty($s['mu_dz']), 'r18_on' => !array_key_exists('r18_on', $s) || !empty($s['r18_on']),   // ★ (2026-12-14 13:51, 585차 펜닐 요청 'MetaTube 가 일본 지역 제한으로 못 가져오는 JAV 정보를 보완' · 결정: R18.dev 공개 JSON 을 직접(다른 프로젝트 코드는 안 씀)
                'sk_url' => (string)($s['sk_url'] ?? ''), 'sk_key_set' => (string)($s['sk_key'] ?? '') !== '',   // ★ (2026-12-12 10:34, 547차 펜닐 요청 '섞는 방식에 Shoko 도 쓸 수 있게') Shoko 주소(관리자 화면)·키는 '있음'만   // ★ (2026-12-08 14:03, 470차 펜닐 요청) 음악 인터넷 정보(MusicBrainz·LRCLIB) 켬
                'fa_set' => (string)($s['fa_key'] ?? '') !== '', 'fa_tail' => (string)($s['fa_key'] ?? '') !== '' ? substr((string)$s['fa_key'], -4) : ''];   // ★ (2026-12-16 17:49, 631차 펜닐 요청 '연동 추가할 만한 것 — 메인과 서브 문제없이 정하고 추가(유료 제외)') Fanart.tv 키는 '있음'·끝 4자리만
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
        // ★ (2026-12-12 10:34, 547차 펜닐 요청 '섞는 방식에 Shoko 도 쓸 수 있게') Shoko — sk_url 이 오면(빈 값이면 주소·키 지움), sk_user·sk_pass 가 오면 그 주소로 로그인해 받은 API 키만 저장(비밀번호는 저장하지 않음)
        if (array_key_exists('sk_url', $in)) {
            $su = trim((string)$in['sk_url']);
            if ($su === '') { unset($s['sk_url'], $s['sk_key']); }
            else {
                $sc = self::cleanMtUrl($su);
                if ($sc === null) return ['success' => false, 'error' => __('media_net_bad_skurl', 'Shoko 주소 모양이 아닙니다(예: http://127.0.0.1:8111).')];
                if (($s['sk_url'] ?? '') !== $sc) unset($s['sk_key']);   // 주소가 바뀌면 예전 키는 버림
                $s['sk_url'] = $sc;
            }
        }
        if (trim((string)($in['sk_user'] ?? '')) !== '') {
            if (empty($s['sk_url'])) return ['success' => false, 'error' => __('media_net_sk_nourl', 'Shoko 주소를 먼저 적어 주세요.')];
            $sk = self::skLogin((string)$s['sk_url'], trim((string)$in['sk_user']), (string)($in['sk_pass'] ?? ''));
            if ($sk === '') return ['success' => false, 'error' => __('media_net_sk_login', 'Shoko 에 로그인하지 못했습니다(주소·아이디·비밀번호 확인).')];
            $s['sk_key'] = $sk;
        }
        // ★ (2026-12-16 17:49, 631차 펜닐 요청 '연동 추가할 만한 것 — 메인과 서브 문제없이 정하고 추가(유료 제외)') Fanart.tv 프로젝트 키 — 32자리 16진수만(주소에 그대로 들어가므로). fa_clear=1 이면 지움
        if (!empty($in['fa_clear'])) unset($s['fa_key']);
        elseif (isset($in['fa_key']) && trim((string)$in['fa_key']) !== '') {
            $fk = trim((string)$in['fa_key']);
            if (!preg_match('/^[0-9a-f]{32}$/i', $fk)) return ['success' => false, 'error' => __('media_net_bad_fakey', 'Fanart.tv 키 모양이 아닙니다(32자리).')];
            $s['fa_key'] = strtolower($fk);
        }
        if (array_key_exists('mu_on', $in)) $s['mu_on'] = !empty($in['mu_on']);
        if (array_key_exists('mu_bg_auto', $in)) $s['mu_bg_auto'] = !empty($in['mu_bg_auto']);
        if (array_key_exists('mu_dz', $in)) $s['mu_dz'] = !empty($in['mu_dz']);   // ★ (2026-12-15 17:31, 614차 펜닐 요청 '음악 인터넷 정보 개선 — 가수 사진') 가수 사진(Deezer) 켬·끔   // ★ (2026-12-15 16:31, 613차 펜닐 요청 '음악 라이브러리 관리에 인터넷 정보가 미디어처럼 뭔가 없음 — 개선') 음악 하루 한 번 자동
        if (array_key_exists('bg_auto', $in)) $s['bg_auto'] = !empty($in['bg_auto']);   // ★ (2026-12-15 14:51, 609차 펜닐 요청 '인터넷 전체 받기를 수동으로 눌러 주고 있는데 자동으로 안 되나' · 펜닐 결정: 하루 한 번 자동)
        if (array_key_exists('r18_on', $in)) $s['r18_on'] = !empty($in['r18_on']);   // ★ (2026-12-14 13:51, 585차 펜닐 요청 'MetaTube 가 일본 지역 제한으로 못 가져오는 JAV 정보를 보완' · 결정: R18.dev 공개 JSON 을 직접(다른 프로젝트 코드는 안 씀)   // ★ (2026-12-08 14:03, 470차 펜닐 요청) 음악 인터넷 정보 켬·끔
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
    const LITE = ['tmdb' => ['title', 'tposter', 'tbackdrop', 'img_v', 'year', 'genres'], 'mt' => ['title', 'year', 'genres'], 'an' => ['title', 'hb', 'hp', 'tbackdrop', 'st', 'year', 'genres']];   // ★ (2026-12-19 13:44, 680차 펜닐 제보·화면 '목록에 연도·장르가 되는 것도 있고 안 되는 것도 — 상세에는 나옴') year·genres: 목록 연도·장르(종전엔 상세를 열 때만 읽는 작품 파일에만 있었음)   // ★ (2026-12-12 10:04, 546차 펜닐 요청 '애니도 처리 — AniList + TMDB 한국어 보충') an: 애니(AniList) — hb 배경 그림 있음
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
        if (!is_array($rec) || !preg_match('/^(tmdb|mt|an)_(\d+)$/', $name, $m)) return $rec;   // ★ (2026-12-12 10:04, 546차 펜닐 요청 '애니도 처리 — AniList + TMDB 한국어 보충')
        return self::heavy($m[1], $rec) ? self::lighten($m[1], (int)$m[2], $key, $rec) : $rec;
    }
    /** 조각 하나가 한도를 넘으면 오래된 것부터 줄임(영상은 지운 기록의 자세한 정보 파일도) */
    private static function capBucket(string $name, array &$c): void {
        if (count($c) <= self::BUCKET_MAX) return;
        uasort($c, function ($a, $b) { return (int)($a['t'] ?? 0) - (int)($b['t'] ?? 0); });
        $det = preg_match('/^(tmdb|mt|an)_(\d+)$/', $name, $m);   // ★ (2026-12-12 10:04, 546차 펜닐 요청 '애니도 처리 — AniList + TMDB 한국어 보충')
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
    /** ★ (2026-12-15 15:54, 612차 펜닐 요청 '기존 것 연결 초기화 후 전체 다시 받기·신규 받기·잘못된 연결 다시 받기 같은 것 — 맞는 것 설명 추가와 단추 기능 개선, Plex·젤리핀 등 확인')
     *  전체 다시 찾기 — 받아 둔 기록은 지우지 않고 받은 시각만 아주 옛날로(1) → 30일이 지난 것과 똑같이 '다시 받을 때'가 되어
     *  제목으로 처음부터 다시 찾음(연결이 바뀔 수 있음 — Plex·Jellyfin '모든 정보 새로 고침'은 맞춘 작품을 유지해 다름). 다시 받을 때까지 보던 정보는 그대로,
     *  직접 고른 연결(pin)·정보 고치기·인터넷 정보 안 씀은 다른 곳에 있어 그대로(받을 때 고른 작품으로 다시 받음). 돌린 기록 수 */
    public static function storeAge(string $name): int {
        self::storeMigrate($name);
        $dir = self::storeDir($name);
        if (!is_dir($dir)) return 0;
        $n = 0;
        for ($i = 0; $i < 256; $i++) {
            $f = $dir . '/' . sprintf('%02x', $i) . '.json';
            if (!is_file($f)) continue;
            $lh = @fopen($f . '.lock', 'c');
            if (!$lh) continue;
            if (!flock($lh, LOCK_EX)) { fclose($lh); continue; }
            unset(self::$idxMemo[$f]);
            $c = self::loadIdx($f);
            $ch = false;
            foreach ($c as $k => $r) { if (is_array($r) && (int)($r['t'] ?? 0) > 1) { $c[$k]['t'] = 1; $ch = true; $n++; } }
            if ($ch) self::writeBucket($f, $c);
            unset(self::$idxMemo[$f]);
            flock($lh, LOCK_UN);
            fclose($lh);
        }
        return $n;
    }
    public static function refetchAll($ml, string $sec = 'video'): int {
        $n = 0;
        foreach ($ml->allLibs() as $l) {
            if ($sec === 'music') {   // ★ (2026-12-15 16:31, 613차 펜닐 요청 '음악 라이브러리 관리에 인터넷 정보가 미디어처럼 뭔가 없음 — 개선') 음악 — 앨범·가수·곡 기록(mb_)
                if ((string)($l['type'] ?? '') !== 'music' || !class_exists('MusicNet') || !MusicNet::on()) continue;
                $n += self::storeAge('mb_' . (int)$l['id']);
                foreach (glob(self::dataDir() . '/media_meta/left_' . (int)$l['id'] . '_*.json') ?: [] as $x) @unlink($x);
                continue;
            }
            if (!in_array((string)($l['type'] ?? ''), ['movie', 'tv', 'home'], true) || !self::canFill($l)) continue;
            foreach (['tmdb_', 'mt_', 'an_'] as $pf) $n += self::storeAge($pf . (int)$l['id']);
            foreach (glob(self::dataDir() . '/media_meta/left_' . (int)$l['id'] . '_*.json') ?: [] as $x) @unlink($x);   // 남은 편수를 바로 다시 셈
        }
        return $n;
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

    private static function detDir(string $kind, int $libId): string { return self::dataDir() . '/media_meta/' . ($kind === 'mt' ? 'mt' : ($kind === 'an' ? 'an' : 'tmdb')) . '_' . $libId; }   // ★ (2026-12-12 10:04, 546차 펜닐 요청 '애니도 처리 — AniList + TMDB 한국어 보충')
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
        $full = $rec['d'];
        $rec['d'] = array_intersect_key($rec['d'], array_flip(self::LITE[$kind]));
        if ($kind === 'an') { $st = self::anShowTitle($full); if ($st !== (string)($full['title'] ?? '')) $rec['d']['st'] = $st; $rec['stv'] = 1; }   // ★ (2026-12-13 10:45, 572차) 목록에 보일 제목(성인 애니 일본어 원제) — 가벼운 색인에도
        $rec['lite'] = 1;
        $rec['ygv'] = 1;   // ★ (2026-12-19 13:44, 680차 펜닐 제보·화면 '목록에 연도·장르가 되는 것도 있고 안 되는 것도 — 상세에는 나옴') 가벼운 기록에 연도·장르 있음(옛 기록은 stampYG 가 한 번 붙임)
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
        self::storePut(($kind === 'mt' ? 'mt_' : ($kind === 'an' ? 'an_' : 'tmdb_')) . $libId, $key, $rec);   // ★ (2026-12-12 10:04, 546차 펜닐 요청 '애니도 처리 — AniList + TMDB 한국어 보충')
    }
    /** 옛 한 파일 기록이 남아 있으면 조각으로 옮김(미리 받기·전체 받기를 시작할 때) */
    public static function compact(int $libId): void {
        self::storeMigrate('tmdb_' . $libId);
        self::storeMigrate('mt_' . $libId);
        self::anStampSt($libId);   // ★ (2026-12-13 10:45, 572차)
        // ★ (2026-12-19 15:19, 682차 680 재점검 재현 — 5만 기록 라이브러리에서 정보 받기 한 번에 8ms → 110ms, 화면이 받는 동안 0.4초마다 부르고 다 붙인 뒤에도 매번 전체를 읽었음)
        //   붙일 것이 없던 정보처는 표시 파일에 적고 하루 동안 다시 읽지 않음(하루 뒤 한 번 다시 — 옛 통짜 기록이 뒤늦게 옮겨진 경우)
        $ygF = (defined('DATA_PATH') ? DATA_PATH : (__DIR__ . '/../data')) . '/media_meta/ygstamp_' . $libId . '.json';   // media_meta(다른 기록과 같은 곳)
        $ygS = is_file($ygF) ? json_decode((string)@file_get_contents($ygF), true) : null;
        if (!is_array($ygS)) $ygS = [];
        $ygCh = false;
        foreach (['tmdb', 'mt', 'an'] as $yk0) {
            if (!empty($ygS[$yk0]) && time() - (int)$ygS[$yk0] < 86400) continue;
            $ygLeft = self::stampYG($yk0, $libId);
            if ($ygLeft === 0) { $ygS[$yk0] = time(); $ygCh = true; } elseif (isset($ygS[$yk0])) { unset($ygS[$yk0]); $ygCh = true; }
        }
        if ($ygCh) @file_put_contents($ygF, json_encode($ygS), LOCK_EX);   // ★ (2026-12-19 13:44, 680차 펜닐 제보·화면 '목록에 연도·장르가 되는 것도 있고 안 되는 것도 — 상세에는 나옴')
    }
    /** ★ (2026-12-19 13:44, 680차 펜닐 제보·화면 '목록에 연도·장르가 되는 것도 있고 안 되는 것도 — 상세에는 나옴') 680차 전에 가볍게 저장된 기록에 연도·장르 한 번 붙이기 — 작품 파일을 읽어서, 정보처마다 한 번에 1500개까지(다음 받기 때 이어서), 붙인 것은 ygv 표시 */
    private static function stampYG(string $kind, int $libId): int {   // 682차: 이번에 붙인 개수(0 이면 붙일 것 없음)
        $sk = ($kind === 'mt' ? 'mt_' : ($kind === 'an' ? 'an_' : 'tmdb_')) . $libId;
        $all = self::storeAll($sk);
        if (!$all) return 0;
        $n = 0;
        foreach ($all as $k => $r) {
            if (!is_array($r) || empty($r['ok']) || empty($r['lite']) || !empty($r['ygv']) || !is_array($r['d'] ?? null)) continue;
            if (++$n > 1500) break;
            $f = self::fullRec($kind, $libId, (string)$k, $r);
            $r['ygv'] = 1;
            if (is_array($f) && empty($f['lite']) && is_array($f['d'] ?? null)) { foreach (['year', 'genres'] as $yk) if (isset($f['d'][$yk]) && $f['d'][$yk] !== '' && $f['d'][$yk] !== []) $r['d'][$yk] = $f['d'][$yk]; }
            self::storePut($sk, (string)$k, $r);
        }
        return $n;
    }
    /** ★ (2026-12-13 10:45, 572차) 572차 전에 가볍게 저장된 AniList 기록에 '보일 제목'(st) 한 번 붙이기 — 작품 파일을 읽어 판단, 한 번에 1500개까지(다음 받기 때 이어서), 붙인 것은 stv 표시 */
    private static function anStampSt(int $libId): void {
        $ac = self::storeAll('an_' . $libId);
        if (!$ac) return;
        $n = 0;
        foreach ($ac as $k => $r) {
            if (!is_array($r) || empty($r['ok']) || empty($r['lite']) || !empty($r['stv']) || !is_array($r['d'] ?? null)) continue;
            if (++$n > 1500) break;
            $f = self::fullRec('an', $libId, (string)$k, $r);
            $r['stv'] = 1;
            if (is_array($f) && empty($f['lite']) && is_array($f['d'] ?? null)) { $st = self::anShowTitle($f['d']); if ($st !== (string)($f['d']['title'] ?? '')) $r['d']['st'] = $st; }
            self::storePut('an_' . $libId, (string)$k, $r);
        }
    }

    /** 한 항목 결과를 캐시에 넣음(잠금 — 상세 요청이 겹쳐도 다른 항목 결과를 덮지 않게) */
    private static function putCache(int $libId, string $key, array $rec): void { self::putRec('tmdb', $libId, $key, $rec); }   // ★ (2026-12-09 01:50, 499차 펜닐 요청 '파일이 수만 개인데 언제 될지 모르겠네 — 개선 필요')

    /** 목록 화면용 — 이미 받아 둔 것만(바깥 접속 없음): 포스터·제목 */
    public static function applyCached($lib, array $items): array {
        // ★ (2026-12-16 17:49, 631차) Fanart.tv(보조) — 받아 둔 것이 있는 라이브러리만, 다른 정보를 다 입힌 뒤 빈 곳에만(faAdd). 바깥 접속 없음
        static $faIn = false;
        if (!$faIn && is_array($lib) && isset($lib['id']) && is_dir(self::storeDir('fa_' . (int)$lib['id']))) { $faIn = true; try { $items = self::applyCached($lib, $items); } finally { $faIn = false; } return self::faAdd($lib, $items); }
        // ★ (2026-12-10 23:09, 512차 펜닐 요청 '잘못 매칭된 것들은 정보 고치기에서 초기화한다든가 뭔가 있어야')
        //   '인터넷 정보 안 씀' 작품은 빼고 입히고, 'TMDB 작품을 직접 고름'(TMDB+MetaTube 라이브러리) 작품은 TMDB 것만 입힘. 순서는 그대로
        static $inner = false;
        if (!$inner && !self::$anSkip && is_array($lib) && self::anLib($lib)) return self::anApplyCached($lib, $items);   // ★ (2026-12-12 10:04, 546차 펜닐 요청 '애니도 처리 — AniList + TMDB 한국어 보충') 애니를 켠 라이브러리는 순서(애니 먼저·TMDB 먼저)대로 — 끈 라이브러리는 아래 종전 그대로
        if (!$inner) {
            $fl = MediaLibrary::netFlags(is_array($lib) ? (int)$lib['id'] : (int)$lib);
            $pinBoth = $fl['pin'] && is_array($lib) && self::srcOf($lib) === 'both';
            if ($fl['off'] || $pinBoth) {
                $hold = []; $pinned = [];
                foreach ($items as $i => $it) {
                    $k = (string)($it['key'] ?? '');
                    if (isset($fl['off'][$k])) { $hold[$i] = $it; unset($items[$i]); }
                    elseif ($pinBoth && isset($fl['pin'][$k])) { $pinned[$i] = $it; unset($items[$i]); }
                }
                if ($hold || $pinned) {
                    $inner = true;
                    try {
                        $items = self::applyCached($lib, $items);
                        if ($pinned) $pinned = self::applyCached((int)$lib['id'], $pinned);   // 번호만 주면 TMDB 받아 둔 것만
                    } finally { $inner = false; }
                    $all = $items + $hold + $pinned;
                    ksort($all);
                    return array_values($all);
                }
            }
        }
        $mtKeys = [];
        // ★ (2026-12-08 12:41, 464차 펜닐 요청) 라이브러리(배열)를 받으면 그 라이브러리의 인터넷 정보 종류대로(종전처럼 번호만 오면 TMDB)
        if (is_array($lib)) {
            $src = self::srcOf($lib);
            if ($src === 'mt') return self::applyCachedMt((int)$lib['id'], $items);
            if ($src === 'both') { $items = self::applyCachedMt((int)$lib['id'], $items); $mtC = self::mtLoad((int)$lib['id']); foreach ($items as $x) { $mk = (string)($x['key'] ?? ''); $mr = $mtC[$mk] ?? null; if (is_array($mr) && !empty($mr['ok']) && is_array($mr['d'] ?? null) && !self::mtStale($x, $mr)) $mtKeys[$mk] = true; } }   // ★ (2026-12-09 00:27, 490차 펜닐 요청 '인터넷 정보가 하나씩만 선택 — 복수로도') MetaTube 로 받은 것 먼저, 나머지는 아래 TMDB   // ★ (2026-12-12 01:36, 545차 재현 — 품번이 바뀐 옛 MetaTube 기록(애니 BS-011)이 남아 있으면 상세는 TMDB 정보인데 목록은 TMDB 를 건너뛰어 파일 이름) 쓰지 않는 옛 기록은 빼고 셈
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
            if (empty($it['year']) && !empty($d['year'])) { $it['year'] = $d['year']; $it['nyr'] = 1; }   // ★ (2026-12-19 13:44, 680차 펜닐 제보·화면 '목록에 연도·장르가 되는 것도 있고 안 되는 것도 — 상세에는 나옴')
            if (empty($it['genres']) && !empty($d['genres']) && is_array($d['genres'])) { $it['genres'] = array_values($d['genres']); $it['ngn'] = 1; }
        }
        unset($it);
        return $items;
    }

    // ★ (2026-12-09 00:10, 488차 펜닐 요청 '동영상 파일을 클릭해야 tmdb/MetaTube 정보를 불러오는데 미리 불러오게') 목록에서 미리 받기(api.php media_net_fill)가 쓰는 판정 — 상세를 열 때(enrich·enrichMt)와 같은 기준
    /** 이 라이브러리에 인터넷 정보를 받을 수 있는지(종류·켜짐) */
    public static function canFill(array $lib): bool {
        if (!self::$anSkip && self::anLib($lib)) return true;   // ★ (2026-12-12 10:04, 546차 펜닐 요청 '애니도 처리 — AniList + TMDB 한국어 보충') 애니를 켠 라이브러리는 순서(애니 먼저·TMDB 먼저)대로 — 끈 라이브러리는 아래 종전 그대로
        $src = self::srcOf($lib);
        if ($src === 'mt') return self::mtOn();
        if ($src === 'off') return false;
        if ($src === 'both') return self::mtOn() || self::tmdbOn();   // ★ (2026-12-09 00:27, 490차 펜닐 요청 '인터넷 정보가 하나씩만 선택 — 복수로도')
        return in_array((string)($lib['type'] ?? ''), ['movie', 'tv'], true) && self::tmdbOn();
    }
    /** 이 항목을 지금 물어야 하는지 — 기록이 없거나, 다시 물을 때가 됐거나(받음 30일·못 찾음 하루·실패 10분), TMDB 는 스틸컷 없이 받아 둔 것 */
    public static function needFetch(array $lib, array $it): bool {
        if (!self::$anSkip && self::anLib($lib)) return self::anNeedFetch($lib, $it);   // ★ (2026-12-12 10:04, 546차 펜닐 요청 '애니도 처리 — AniList + TMDB 한국어 보충') 애니를 켠 라이브러리는 순서(애니 먼저·TMDB 먼저)대로 — 끈 라이브러리는 아래 종전 그대로
        $key = (string)($it['key'] ?? '');
        if ($key === '' || !self::canFill($lib)) return false;
        if (MediaLibrary::netOff((int)$lib['id'], $key)) return false;   // ★ (2026-12-10 23:09, 512차 펜닐 요청 '잘못 매칭된 것들은 정보 고치기에서 초기화한다든가 뭔가 있어야') 이 작품은 인터넷 정보 안 씀
        $src = self::srcOf($lib);
        $pm = ($src === 'mt' || $src === 'both') ? MediaLibrary::netPinMt((int)$lib['id'], $key) : '';   // ★ (2026-12-12 23:18, 562차 펜닐 요청 '정보 고치기에서 다른 것(MetaTube·AniList)도 직접 바꾸게') 직접 고른 MetaTube — 그 기록만 봄(enrichMt 와 같은 판정)
        if ($pm !== '') { if (!self::mtOn()) return false; $mr = self::mtRec((int)$lib['id'], $key); return !is_array($mr) || (string)($mr['pk'] ?? '') !== $pm || time() - (int)($mr['t'] ?? 0) > self::ttlOf($mr); }
        if ($src === 'both' && MediaLibrary::netPin((int)$lib['id'], $key) > 0) $src = 'tmdb';   // ★ (2026-12-10 23:09, 512차 펜닐 요청 '잘못 매칭된 것들은 정보 고치기에서 초기화한다든가 뭔가 있어야') TMDB 작품을 직접 고름 — MetaTube 는 묻지 않음
        $mv = (string)($lib['type'] ?? '') === 'movie' && empty($it['is_series']) && !self::epFile($it);   // ★ (2026-12-12 12:43, 550차) 회차 파일은 영화 검사(길이·연도·컬렉션) 안 함   // ★ (2026-12-11 15:10, 530차) 영화(컬렉션·길이 확인 대상)
        $due = function ($rec, bool $tm) use ($mv): bool {
            if (!is_array($rec)) return true;
            $age = time() - (int)($rec['t'] ?? 0);
            if ($age > self::ttlOf($rec)) return true;   // ★ (2026-12-11 09:54, 518차 펜닐 요청 '인터넷 정보 전체 받기는 처음부터 다시 받는 건가 — 이미 받았다면 더 받을 필요가 없게 개선' · '신규 파일이 갱신되면 메타정보도 자동으로 같이 갱신') 못 찾음은 횟수에 따라(종전 늘 하루)
            if ($tm && $mv && !empty($rec['ok']) && empty($rec['err']) && (empty($rec['rk']) || (empty($rec['cv']) && time() - (int)($rec['cvt'] ?? 0) > self::ERR_TTL))) return true;   // ★ (2026-12-11 15:10, 530차 펜닐 요청 '잘못 매칭된 표지·제목·배우·출연 작품·시리즈 등이 자동으로 갱신되었으면 — 아직도 클릭해야 갱신되는 경우가 있음 · 전체 받기를 다시 눌러야 하나') 영화 받은 기록 — 길이 확인·컬렉션이 없으면(옛 기록) 받기에서 채움
            if ($tm && $mv && !empty($rec['ok']) && empty($rec['err']) && empty($rec['yk']) && time() - (int)($rec['ykt'] ?? 0) > self::ERR_TTL) return true;   // ★ (2026-12-11 23:18, 538차 펜닐 제보 'Remember.2022.KOREAN… 이 같은 이름의 다른 영화(2015)로 연결') 연도 확인 안 한 옛 기록 — 받기(전체 받기·새 파일 자동 받기)에서 확인(대부분 바깥 접속 없이 표시만)
            if ($tm && empty($rec['err']) && (int)($rec['qv'] ?? 0) < self::TMDB_QV) return true;
            if ($tm && !empty($rec['ok']) && empty($rec['err']) && (int)($rec['sv'] ?? 0) < self::SEL_V) return true;   // ★ (2026-12-12 15:14, 556차 펜닐 제보·화면 '실제 파일은 숫자.mp4(…/초코커플/영상/9.mp4)인데 TMDB TV 영상연에는 손대지 마!(2020)로 연결') 새 고르기 규칙으로 안 맞는 받은 기록   // 497차: 받은 기록(ok)도   // ★ (2026-12-09 01:13, 495차 펜닐 제보 'TMDB 정보 갱신에서 존윅4 는 되고 나머지는 안 됨 — 파일명 개선') 옛 검색 방식의 못 찾음
            return $tm && !empty($rec['ok']) && empty($rec['d']['img_v']) && $age > self::ERR_TTL;
        };
        if ($src === 'both') {   // ★ (2026-12-09 00:27, 490차 펜닐 요청 '인터넷 정보가 하나씩만 선택 — 복수로도') 품번이 있으면 MetaTube 기록부터 — 받았으면 끝, 못 찾았으면 TMDB 기록을 봄
            if (self::mtOn() && empty($it['is_series']) && self::mtNum($it) !== '') {
                $mrec = self::mtRec((int)$lib['id'], $key);   // ★ (2026-12-09 07:25, 500차 펜닐 요청 '파일이 수백만 개여도 문제없게') 한 항목은 그 조각만
                if ($due($mrec, false) || self::mtStale($it, $mrec) || self::r18Miss($it, $mrec)) return true;   // ★ (2026-12-14 13:51, 585차 펜닐 요청 'MetaTube 가 일본 지역 제한으로 못 가져오는 JAV 정보를 보완' · 결정: R18.dev 공개 JSON 을 직접(다른 프로젝트 코드는 안 씀)   // ★ (2026-12-12 00:19, 541차 펜닐 제보·화면 'DVMM-228 폴더에 18+游戏大全(996gg.cc)-七龍珠H版….mp4(광고 2MB)·hhd800.com@DVMM-228.mp4(진짜) — MetaTube 가 엉뚱한 파일(광고)에 품번 정보를 붙임, 이런 게 엄청 많을 것') 품번이 바뀐 옛 기록도
                if (!empty($mrec['ok'])) return false;
            }
            if (!empty($it['nofold']) && empty($it['is_series'])) {   // ★ (2026-12-12 00:19, 541차 펜닐 제보·화면 'DVMM-228 폴더에 18+游戏大全(996gg.cc)-七龍珠H版….mp4(광고 2MB)·hhd800.com@DVMM-228.mp4(진짜) — MetaTube 가 엉뚱한 파일(광고)에 품번 정보를 붙임, 이런 게 엄청 많을 것') 품번 폴더 안 품번 없는 파일(광고·샘플) — 인터넷 정보 없음. 옛 규칙으로 받아 둔 MetaTube 기록이 있으면 지우러 한 번
                $mrec = self::mtOn() ? self::mtRec((int)$lib['id'], $key) : null;
                return is_array($mrec) && !empty($mrec['ok']) && self::mtStale($it, $mrec);
            }
            $tr = self::tmRec((int)$lib['id'], $key);
            if (self::tmdbOn() && self::epWrong($lib, $it, $tr)) return true;   // ★ (2026-12-12 12:43, 550차) 회차 파일에 영화가 붙은 옛 기록
            if (self::tmdbOn() && self::studioMiss($it, $tr)) return true;   // ★ (2026-12-12 21:51, 559차)
            if (self::tmdbOn() && self::spaceMiss($lib, $it, $tr)) return true;   // 734차 붙여 쓴 한글 제목의 옛 못 찾음 — 한 번
            if (self::tmdbOn() && self::dirMiss($lib, $it, $tr)) return true;   // ★ (2026-12-13 12:59, 577차 펜닐 제보·화면 '상세·목록 제목 표시가 아직도 개선 필요')
            if (self::tmdbOn() && self::requalify($lib, $it, $tr)) { $tr['qv'] = self::TMDB_QV; $tr['sv'] = self::SEL_V; }   // ★ (2026-12-11 09:54, 518차 펜닐 요청 '인터넷 정보 전체 받기는 처음부터 다시 받는 건가 — 이미 받았다면 더 받을 필요가 없게 개선' · '신규 파일이 갱신되면 메타정보도 자동으로 같이 갱신') 받아 둔 것이 새 규칙에도 맞으면 다시 묻지 않음
            return self::tmdbOn() && $due($tr, true);   // ★ (2026-12-09 07:25, 500차 펜닐 요청 '파일이 수백만 개여도 문제없게') 한 항목은 그 조각만
        }
        $mt = $src === 'mt';
        if ($mt && !empty($it['is_series'])) return false;
        $tr = $mt ? self::mtRec((int)$lib['id'], $key) : self::tmRec((int)$lib['id'], $key);
        if ($mt && (self::mtStale($it, $tr) || self::r18Miss($it, $tr))) return true;   // ★ (2026-12-14 13:51, 585차 펜닐 요청 'MetaTube 가 일본 지역 제한으로 못 가져오는 JAV 정보를 보완' · 결정: R18.dev 공개 JSON 을 직접(다른 프로젝트 코드는 안 씀) r18Miss   // ★ (2026-12-12 00:19, 541차 펜닐 제보·화면 'DVMM-228 폴더에 18+游戏大全(996gg.cc)-七龍珠H版….mp4(광고 2MB)·hhd800.com@DVMM-228.mp4(진짜) — MetaTube 가 엉뚱한 파일(광고)에 품번 정보를 붙임, 이런 게 엄청 많을 것') 품번이 바뀐 옛 기록
        if (!$mt && self::tmdbOn() && self::epWrong($lib, $it, $tr)) return true;   // ★ (2026-12-12 12:43, 550차) 회차 파일에 영화가 붙은 옛 기록
        if (!$mt && self::tmdbOn() && self::spaceMiss($lib, $it, $tr)) return true;   // 734차 붙여 쓴 한글 제목의 옛 못 찾음 — 한 번
        if (!$mt && self::tmdbOn() && self::studioMiss($it, $tr)) return true;   // ★ (2026-12-12 21:51, 559차) 제작사 이름이 앞에 붙은 이름의 옛 못 찾음
        if (!$mt && self::tmdbOn() && self::dirMiss($lib, $it, $tr)) return true;   // ★ (2026-12-13 12:59, 577차 펜닐 제보·화면 '상세·목록 제목 표시가 아직도 개선 필요')
        if (!$mt && self::requalify($lib, $it, $tr)) { $tr['qv'] = self::TMDB_QV; $tr['sv'] = self::SEL_V; }   // ★ (2026-12-11 09:54, 518차 펜닐 요청 '인터넷 정보 전체 받기는 처음부터 다시 받는 건가 — 이미 받았다면 더 받을 필요가 없게 개선' · '신규 파일이 갱신되면 메타정보도 자동으로 같이 갱신') 받아 둔 것이 새 규칙에도 맞으면 다시 묻지 않음
        return $due($tr, !$mt);   // ★ (2026-12-09 07:25, 500차 펜닐 요청 '파일이 수백만 개여도 문제없게') 한 항목은 그 조각만
    }
    // ===================================================================================
    // ★ (2026-12-09 01:53, 499차 펜닐 요청 '파일이 수만 개 — 개선 필요' · 펜닐 결정: 창 닫아도 서버가 끝까지 · TMDB 4편 동시 · MetaTube 한 편씩+1초)
    //   전체 받기 — 관리자가 [시작]하면 창을 닫아도 서버가 끝까지 받음. 4갈래(shard)가 따로 돌며 TMDB 작품을 열쇠로 나눠 받음(4편 동시 —
    //   TMDB 한도 키 하나에 초당 약 40번 안). MetaTube(또는 TMDB+MetaTube) 라이브러리는 0번 갈래 하나만, 작품 사이 1초 쉼(정보처 차단 피하기).
    //   상태: media_meta/bgfill.json {run, gen} · 갈래마다 bgfill_s<i>.json {t(살아 있음 표시), done, got, lib, fin}. 서버를 다시 켜면 갈래가 멈추고
    //   (살아 있음 표시가 90초 넘게 그대로) 관리자가 미디어 화면을 열면 이어서 시작. 접속 실패가 나면 10초 쉬고 다음 작품
    // ===================================================================================
    const BG_SHARDS = 4;
    // ★ (2026-12-15 16:31, 613차 펜닐 요청 '음악 라이브러리 관리에 인터넷 정보가 미디어처럼 뭔가 없음 — 개선')
    //   음악 전체 받기는 따로(상태 bgfill_mu.json · 갈래 하나 bgfill_mu_s0.json — MusicBrainz 1초 1번이라 갈래를 늘려도 빨라지지 않음). 영상 쪽은 종전 그대로
    private static function bgFile(string $sec = 'video'): string { return self::dataDir() . '/media_meta/bgfill' . ($sec === 'music' ? '_mu' : '') . '.json'; }
    private static function bgShardFile(int $i, string $sec = 'video'): string { return self::dataDir() . '/media_meta/bgfill' . ($sec === 'music' ? '_mu' : '') . '_s' . $i . '.json'; }
    public static function bgShardsOf(string $sec = 'video'): int { return $sec === 'music' ? 1 : self::BG_SHARDS; }
    private static function jsonRead(string $f): array { $c = is_file($f) ? json_decode((string)@file_get_contents($f), true) : null; return is_array($c) ? $c : []; }
    private static function jsonWrite(string $f, array $c): void {
        $dir = dirname($f);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) return;
        $tmp = $f . '.tmp' . getmypid();
        if (@file_put_contents($tmp, json_encode($c, JSON_UNESCAPED_UNICODE)) === false || !@rename($tmp, $f)) { @unlink($f); if (!@rename($tmp, $f)) @unlink($tmp); }
    }
    public static function bgState(string $sec = 'video'): array { $s = self::jsonRead(self::bgFile($sec)); return ['run' => !empty($s['run']), 'gen' => (int)($s['gen'] ?? 0), 'started' => (int)($s['started'] ?? 0)]; }
    public static function bgShards(string $sec = 'video'): array { $o = []; for ($i = 0; $i < self::bgShardsOf($sec); $i++) $o[$i] = self::jsonRead(self::bgShardFile($i, $sec)); return $o; }
    /** 지금 돌고 있는 갈래 수(살아 있음 표시가 90초 안) */
    public static function bgAlive(string $sec = 'video'): int {
        $st = self::bgState($sec);
        if (!$st['run']) return 0;
        $n = 0;
        foreach (self::bgShards($sec) as $s) if ((int)($s['gen'] ?? -1) === $st['gen'] && empty($s['fin']) && time() - (int)($s['t'] ?? 0) < 90) $n++;
        return $n;
    }
    /** 시작(이미 돌고 있으면 그대로) — 새 차례 번호를 돌려줌 */
    public static function bgStart(string $sec = 'video'): array {
        $st = self::bgState($sec);
        if (self::bgAlive($sec) > 0) return $st + ['already' => true];
        $st = ['run' => true, 'gen' => $st['gen'] + 1, 'started' => time()];
        self::jsonWrite(self::bgFile($sec), $st);
        for ($i = 0; $i < self::bgShardsOf($sec); $i++) @unlink(self::bgShardFile($i, $sec));
        return $st;
    }
    public static function bgStop(string $sec = 'video'): void { $st = self::bgState($sec); $st['run'] = false; self::jsonWrite(self::bgFile($sec), $st); }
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
        if ((string)($lib['type'] ?? '') === 'music') {   // ★ (2026-12-15 16:31, 613차 펜닐 요청 '음악 라이브러리 관리에 인터넷 정보가 미디어처럼 뭔가 없음 — 개선') 음악 — 물을 때가 된 앨범(볼 수 있는 것만)
            if (!class_exists('MusicNet') || !MusicNet::on()) return [];
            $out = [];
            foreach ($ml->userItems($lib)['items'] as $it) { $k = (string)($it['key'] ?? ''); if ($k !== '' && MusicNet::albumDue($lib, $it)) $out[] = $k; }
            return $out;
        }
        if (!in_array((string)($lib['type'] ?? ''), ['movie', 'tv', 'home'], true) || !self::canFill($lib)) return [];
        $nfo = [];
        foreach (($ml->scanned($lib)['items'] ?? []) as $x) if (!empty($x['nfo'])) $nfo[(string)($x['key'] ?? '')] = true;
        $out = [];
        foreach ($ml->userItems($lib)['items'] as $it) { $k = (string)($it['key'] ?? ''); if ($k !== '' && !isset($nfo[$k]) && self::needFetch($lib, $it)) $out[] = $k; }
        return $out;
    }
    /** 마지막으로 쓴 기록이 접속 실패인지(쉬어 가기) */
    private static function lastErr(array $lib, string $key): bool {
        if (!self::$anSkip && self::anLib($lib)) { $ar = self::anRec((int)$lib['id'], $key); if (is_array($ar) && !empty($ar['err']) && empty($ar['ok'])) return true; }   // ★ (2026-12-12 10:04, 546차 펜닐 요청 '애니도 처리 — AniList + TMDB 한국어 보충') 애니를 켠 라이브러리는 순서(애니 먼저·TMDB 먼저)대로 — 끈 라이브러리는 아래 종전 그대로
        $src = self::srcOf($lib);
        $id = (int)$lib['id'];
        if ($src === 'mt' || $src === 'both') { $r = self::mtRec($id, $key); if (is_array($r) && !empty($r['err'])) return true; if ($src === 'mt') return false; }
        $r = self::tmRec($id, $key);   // ★ (2026-12-09 07:25, 500차 펜닐 요청 '파일이 수백만 개여도 문제없게') 한 항목은 그 조각만
        return is_array($r) && !empty($r['err']) && empty($r['ok']);
    }
    /** 한 갈래 돌리기(오래 걸림 — 응답을 먼저 보낸 뒤 부름) */
    public static function bgRun($ml, int $shard, int $gen, string $sec = 'video'): void {
        if ($shard < 0 || $shard >= self::bgShardsOf($sec)) return;
        $mu = $sec === 'music';   // ★ (2026-12-15 16:31, 613차 펜닐 요청 '음악 라이브러리 관리에 인터넷 정보가 미디어처럼 뭔가 없음 — 개선') 음악 라이브러리만(앨범 — MusicNet::album, 화면을 열 때와 같음)
        $lh = @fopen(self::bgShardFile($shard, $sec) . '.lock', 'c');
        if (!$lh || !flock($lh, LOCK_EX | LOCK_NB)) { if ($lh) fclose($lh); return; }   // 같은 갈래가 이미 돌고 있음
        $done = 0; $got = 0; $lastHb = 0;
        $hb = function (int $lib, bool $fin = false) use ($shard, $gen, $sec, &$done, &$got, &$lastHb) {
            if (!$fin && time() - $lastHb < 3) return;
            $lastHb = time();
            self::jsonWrite(self::bgShardFile($shard, $sec), ['t' => time(), 'gen' => $gen, 'done' => $done, 'got' => $got, 'lib' => $lib, 'fin' => $fin]);
        };
        $on = function () use ($gen, $sec): bool { $st = self::bgState($sec); return $st['run'] && $st['gen'] === $gen; };
        // ★ (2026-12-22 22:27, 720차 펜닐 요청 'OPcache 비활성화 원인 보고 개선') 이어 받은 갈래면 센 수를 이어 감 / 리셋이 이 요청을 기다리면 새 요청으로 넘김(받을 작품은 남은 것만 다시 고르므로 겹치지 않음)
        $hs0 = self::jsonRead(self::bgShardFile($shard, $sec));
        if (!empty($hs0['hand']) && (int)($hs0['gen'] ?? -1) === $gen) { $done = (int)($hs0['done'] ?? 0); $got = (int)($hs0['got'] ?? 0); }
        $handTry = 0; $handT = 0;
        $hand = function (int $lib) use ($shard, $gen, $sec, &$done, &$got, &$handTry, &$handT, &$lh): bool {
            if ($handTry >= 3 || time() - $handT < 5) return false;   // 5초마다 한 번 봄 · 새 요청이 닿지 않는 서버면 세 번만 해 보고 종전처럼 끝까지
            $handT = time();
            if (!MediaAuto::opcWaiting()) return false;
            $handTry++;
            self::jsonWrite(self::bgShardFile($shard, $sec), ['t' => time(), 'gen' => $gen, 'done' => $done, 'got' => $got, 'lib' => $lib, 'fin' => false, 'hand' => 1]);
            flock($lh, LOCK_UN);
            if (MediaAuto::fireShard($sec, $shard, $gen)) return true;
            return !flock($lh, LOCK_EX | LOCK_NB);   // 닿지 않음 — 잠금을 다시 잡고 계속(그사이 다른 요청이 잡았으면 그쪽에 맡김)
        };
        $hb(0, false);
        for ($pass = 0; $pass < 50 && $on(); $pass++) {
            $did = 0;
            // ★ (2026-12-10 22:51, 511차 펜닐 제보 '받는 중 · 남은 11편이 계속' · 로그 media_2026-12-10.log)
            //   남은 편이 적은 라이브러리부터 — 종전엔 만든 순서대로라, MetaTube 라이브러리(0번 갈래 하나가 한 편씩+1초)는 앞의 큰 라이브러리(9,694편)를 다 받을 때까지
            //   뒤의 작은 라이브러리(64편 중 11편)가 몇 시간 '남은 11편'으로 기다렸음(재현: 큰 24편·작은 3편 — 작은 것의 첫 요청이 25번째). 이 갈래 몫만 센 수로 고름
            $plan = [];
            foreach ($ml->allLibs() as $lib) {
                if (!$on()) break 2;
                if ($mu !== ((string)($lib['type'] ?? '') === 'music')) continue;   // ★ (2026-12-15 16:31, 613차 펜닐 요청 '음악 라이브러리 관리에 인터넷 정보가 미디어처럼 뭔가 없음 — 개선') 영상 갈래는 음악을, 음악 갈래는 영상을 건너뜀(종전 영상은 fillKeys 가 음악을 빈 목록으로 — 같은 결과)
                if ($mu) { $keys = self::fillKeys($ml, $lib); if ($keys) $plan[] = [$lib, true, $keys]; continue; }
                $src = self::srcOf($lib);
                $slow = $src === 'mt' || $src === 'both' || self::anLib($lib);   // ★ (2026-12-12 10:04, 546차) 애니(AniList 분당 30번)도 한 갈래로
                if ($slow && $shard !== 0) continue;
                self::compact((int)$lib['id']);
                $keys = [];
                foreach (self::fillKeys($ml, $lib) as $key) if ($slow || (crc32($key) % self::BG_SHARDS) === $shard) $keys[] = $key;
                if ($keys) $plan[] = [$lib, $slow, $keys];
            }
            usort($plan, function ($x, $y) { return count($x[2]) <=> count($y[2]); });
            foreach ($plan as [$lib, $slow, $keys]) {
                foreach ($keys as $key) {
                    if (!$on()) break 3;
                    if ($hand((int)$lib['id'])) { fclose($lh); return; }   // 720차: 새 요청이 이어 받음
                    $d = $ml->detail($lib, $key);
                    if ($mu && class_exists('MusicNet') && MusicNet::mbHeld()) break 3;   // ★ (2026-12-20 11:27, 695차 펜닐 요청 '알아서 안전하게' · 서버 기록 media_2026-12-20.log·bgfill_mu_s0.json) MusicBrainz 쉬는 중 — 이번 받기는 여기서 끝(쉬는 끝 뒤 자동 확인이 다시 시작). 종전: 거절을 받아도 앨범마다 10초 쉬며 끝까지
                    if ($mu) {   // ★ (2026-12-15 16:31, 613차 펜닐 요청 '음악 라이브러리 관리에 인터넷 정보가 미디어처럼 뭔가 없음 — 개선') 앨범 하나 — MusicBrainz 1초 1번은 MusicNet 이 줄 세움(화면·새 파일 자동 받기와 함께)
                        if ($d === null || !MusicNet::albumDue($lib, $d)) continue;
                        MusicNet::album($lib, $d);
                        if (empty($d['various']) && trim((string)($d['artist'] ?? '')) !== '') MusicNet::artistPic($lib, (string)$d['artist']);   // ★ (2026-12-15 17:31, 614차 펜닐 요청 '음악 인터넷 정보 개선 — 가수 사진') 그 앨범 가수의 사진(받을 때가 됐을 때만 Deezer 에 물음)
                        $did++; $done++;
                        if (MusicNet::albumHas((int)$lib['id'], $key)) $got++;
                        $hb((int)$lib['id']);
                        if (MusicNet::albumErr((int)$lib['id'], $key)) sleep(10);
                        continue;
                    }
                    if ($d === null || !empty($d['has_nfo'])) continue;
                    if (!self::needFetch($lib, $d)) continue;
                    $mtCalls0 = self::$mtCalls;   // ★ (2026-12-10 22:51, 511차 펜닐 제보 '받는 중 · 남은 11편이 계속' · 로그 media_2026-12-10.log) 바퀴 처음에 고른 뒤 그사이 받아진 것(상세를 열었거나 같은 품번)은 건너뜀 — 1초 쉬기를 쓰지 않게
                    self::enrich($lib, $d);
                    if (!self::hasInfo($lib, $key)) self::adoptOne($lib, $d);   // 734차: 직접 묶음 회차는 묶음의 작품을 따라감
                    $did++; $done++;
                    if (self::hasInfo($lib, $key)) $got++;
                    $hb((int)$lib['id']);
                    if (self::lastErr($lib, $key)) sleep(10);
                    elseif ($slow && self::$mtCalls > $mtCalls0) usleep(1000000);   // ★ (2026-12-10 22:51, 511차) 실제로 MetaTube 에 물었을 때만 쉼(같은 품번을 기억으로 답했으면 쉬지 않음)
                }
            }
            if ($did === 0) break;   // 한 바퀴 돌았는데 받을 것이 없음 — 끝
        }
        $hb(0, true);
        // 이 차례에 아직 돌고 있는 갈래가 없으면 '돌리는 중'을 내림(서버가 다시 켜져 멈춘 것과 구별 — 그때는 이어서 시작).
        //   시작 못 한 갈래(요청이 닿지 않음)는 없는 것으로 봄 — 재현: 시험 서버에서 4갈래 중 1갈래 요청이 닿지 않아 끝나도 '돌리는 중'이 남음
        $all = true;
        foreach (self::bgShards($sec) as $i => $s) if ($i !== $shard && (int)($s['gen'] ?? -1) === $gen && empty($s['fin']) && time() - (int)($s['t'] ?? 0) < 90) $all = false;
        // ★ (2026-12-10 22:51, 511차 펜닐 제보 '받는 중 · 남은 11편이 계속' · 로그 media_2026-12-10.log) 시작 뒤 30초 안에는 아직 첫 표시를 남기지 않은 갈래도 도는 것으로 봄 — 종전엔 할 일이 없어 곧바로 끝난 갈래(MetaTube 라이브러리만 남으면 1~3번)가
        //   아직 시작 전인 0번 갈래를 없는 것으로 보고 전체 받기를 내려, 0번이 와서는 '멈춤'을 보고 그냥 끝남(재현: 요청 0번으로 끝). 30초가 지나면 종전대로(닿지 않은 갈래는 없는 것으로)
        $bgSt0 = self::bgState($sec);
        if (time() - (int)$bgSt0['started'] < 30) { foreach (self::bgShards($sec) as $i => $s) if ($i !== $shard && (int)($s['gen'] ?? -1) !== $gen) $all = false; }
        if ($all && $on()) self::bgStop($sec);
        foreach (glob(self::dataDir() . '/media_meta/left_*.json') ?: [] as $x) @unlink($x);   // ★ (2026-12-09 07:43, 500차) 남은 편수 기억(30초)을 버려 끝난 뒤 바로 새로 셈
        flock($lh, LOCK_UN);
        fclose($lh);
    }

    /** ★ (2026-12-11 09:54, 518차 펜닐 요청 '인터넷 정보 전체 받기는 처음부터 다시 받는 건가 — 이미 받았다면 더 받을 필요가 없게 개선' · '신규 파일이 갱신되면 메타정보도 자동으로 같이 갱신')
     *  검색 판(TMDB_QV)이 바뀐 '받은' 기록이 새 고르기 규칙으로도 맞는지 — 바깥 접속 없이 받아 둔 제목·원제·연도를 검색 결과 하나로 보고 같은 검색어 순서로 맞춰 봄.
     *  맞으면(또는 직접 고른 작품이면) 판만 올려 저장 → 다시 검색하지 않음. 안 맞으면(잘못 붙었던 것) 종전처럼 다시 검색.
     *  종전엔 판이 바뀌면 받아 둔 작품 모두를 TMDB 에 다시 물어 '전체 받기 남은 7,895편'처럼 보였음 */
    private static function requalify(array $lib, array $it, $rec): bool {
        if (!is_array($rec) || empty($rec['ok']) || !empty($rec['err']) || ((int)($rec['qv'] ?? 0) >= self::TMDB_QV && (int)($rec['sv'] ?? 0) >= self::SEL_V)) return false;   // ★ (2026-12-12 15:14, 556차 펜닐 제보·화면 '실제 파일은 숫자.mp4(…/초코커플/영상/9.mp4)인데 TMDB TV 영상연에는 손대지 마!(2020)로 연결') 고르기 판(sv)이 낮아도
        $libId = (int)$lib['id'];
        $key = (string)($it['key'] ?? '');
        if ($key === '') return false;
        $ok = MediaLibrary::netPin($libId, $key) > 0;   // 직접 고른 작품은 검색하지 않음
        if (!$ok) {
            $full = self::fullRec('tmdb', $libId, $key, $rec);
            $d = is_array($full['d'] ?? null) ? $full['d'] : [];
            $tv = ($d['tmdb_type'] ?? '') === 'tv';
            $title = trim((string)((string)($lib['type'] ?? '') === 'movie' && self::epFile($it) ? self::epTitle($it) : ($it['title'] ?? '')));   // ★ (2026-12-12 15:14, 556차 펜닐 제보·화면 '실제 파일은 숫자.mp4(…/초코커플/영상/9.mp4)인데 TMDB TV 영상연에는 손대지 마!(2020)로 연결') 실제 찾기와 같은 검색어(회차 파일은 회차 제목·폴더 이름) — 종전엔 파일 제목('9')
            $year = (string)($it['year'] ?? '');
            if (!preg_match('/^\d{4}$/', $year)) $year = '';
            // ★ (2026-12-12 15:14, 556차) 검색 판은 그대로이고 고르기 판(sv)만 낮으면 — 이번에 바뀐 것(3글자 이하 한글·한자·가나 검색어, 일반 낱말 이름)에 해당할 때만 맞춰 봄.
            //   시험 재현: 영어 파일 이름(Parasite·Remember·One Piece …)에 한국어 제목으로 받아 둔 기록은 바깥 접속 없이 맞춰 볼 수 없어 한 번씩 다시 물었음
            if (!empty($it['epn'])) {   // ★ (2026-12-12 15:32, 557차) 숫자 이름 회차 — 폴더 이름과 받아 둔 제목·원제가 같을 때만(fetchTmdb 와 같은 규칙)
                if ($title !== '' && !self::junkName($title) && !empty($d['tmdb_id'])) $ok = self::sameName(['name' => (string)($d['title'] ?? ''), 'original_name' => (string)($d['original_title'] ?? ''), 'title' => (string)($d['title'] ?? ''), 'original_title' => (string)($d['original_title'] ?? '')], $title, $tv);
            } elseif ((int)($rec['qv'] ?? 0) >= self::TMDB_QV && $title !== '' && !self::junkName($title)) {
                $hit = false;
                foreach (self::tmdbQueries($title)[0] as $qq) { if (preg_match('/[\p{Hangul}\p{Han}\p{Hiragana}\p{Katakana}]/u', $qq) && mb_strlen((string)preg_replace('/[^\p{L}\p{N}]+/u', '', $qq), 'UTF-8') < 4) { $hit = true; break; } }
                if (!$hit) $ok = true;
            }
            if (!$ok && empty($it['epn']) && $title !== '' && !self::junkName($title) && !empty($d['tmdb_id']) && (string)($d['title'] ?? '') !== '') {
                $x = ['id' => (int)$d['tmdb_id'], ($tv ? 'name' : 'title') => (string)$d['title'], ($tv ? 'original_name' : 'original_title') => (string)($d['original_title'] ?? $d['title']),
                      ($tv ? 'first_air_date' : 'release_date') => !empty($d['year']) ? $d['year'] . '-01-01' : ''];
                [$qs, $nFull] = self::tmdbQueries($title);
                $tries = [];
                if ($year !== '') foreach ($qs as $qq) $tries[] = [$qq, true];
                foreach (array_slice($qs, 0, $nFull) as $qq) $tries[] = [$qq, false];
                foreach (array_slice($tries, 0, 10) as [$qq, $wy]) { if (self::bestHit([$x], $qq, $tv, $wy ? $year : '') !== null) { $ok = true; break; } }
            }
        }
        if (!$ok) return false;
        $rec['qv'] = self::TMDB_QV;
        $rec['sv'] = self::SEL_V;
        self::storePut('tmdb_' . $libId, $key, $rec);
        return true;
    }

    /** ★ (2026-12-11 09:54, 518차 펜닐 요청 '인터넷 정보 전체 받기는 처음부터 다시 받는 건가 — 이미 받았다면 더 받을 필요가 없게 개선' · '신규 파일이 갱신되면 메타정보도 자동으로 같이 갱신')
     *  새 파일 자동 받기 — 파일 다시 읽기(media_refresh)에서 새로 생긴 작품(영화·TV·홈 비디오)·앨범(음악)을 줄(autoq_<라이브러리>.json)에 넣고, 그 요청이 응답을 먼저 보낸 뒤
     *  서버가 받음(화면을 닫아도). 한 번에 10분·300편까지, 남으면 다음 다시 읽기 때 이어서. 같은 라이브러리는 하나만(잠금). 전체 받기가 도는 중이면 영상은 그쪽이 받음.
     *  영상은 받을 때가 된 것만(needFetch — 이미 받은 것은 건너뜀), 음악은 앨범 정보(MusicNet::album — 받아 둔 것이 있으면 그대로, 1초에 1번)
     */
    private static function autoqFile(int $libId): string { return self::dataDir() . '/media_meta/autoq_' . $libId . '.json'; }
    public static function autoWants(array $lib): bool {
        $type = (string)($lib['type'] ?? '');
        if ($type === 'music') return class_exists('MusicNet') && MusicNet::on() && self::bgAlive('music') === 0;   // ★ (2026-12-15 16:31, 613차 펜닐 요청 '음악 라이브러리 관리에 인터넷 정보가 미디어처럼 뭔가 없음 — 개선') 음악 전체 받기가 도는 중이면 그쪽이 받음(영상과 같게)
        return in_array($type, ['movie', 'tv', 'home'], true) && self::canFill($lib) && self::bgAlive() === 0;
    }
    /** 줄에 넣음(겹치면 한 번) — 줄에 남은 것이 있으면 true */
    public static function autoQueue(int $libId, array $keys): bool {
        $f = self::autoqFile($libId);
        $dir = dirname($f);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) return false;
        $lh = @fopen($f . '.lock', 'c');
        if (!$lh || !flock($lh, LOCK_EX)) { if ($lh) fclose($lh); return false; }
        $q = self::jsonRead($f);
        foreach ($keys as $k) { $k = (string)$k; if (preg_match('/^[0-9a-f]{16}$/', $k)) $q[$k] = 1; }
        if (count($q) > 20000) $q = array_slice($q, -20000, null, true);
        if ($keys) self::jsonWrite($f, $q);
        flock($lh, LOCK_UN);
        fclose($lh);
        return (bool)$q;
    }
    private static function autoTake(int $libId, int $n): array {
        $f = self::autoqFile($libId);
        $lh = @fopen($f . '.lock', 'c');
        if (!$lh || !flock($lh, LOCK_EX)) { if ($lh) fclose($lh); return []; }
        $q = self::jsonRead($f);
        $take = array_slice(array_keys($q), 0, $n);
        foreach ($take as $k) unset($q[$k]);
        if ($q) self::jsonWrite($f, $q); else @unlink($f);
        flock($lh, LOCK_UN);
        fclose($lh);
        return array_map('strval', $take);
    }
    public static function autoFill($ml, array $lib): array {
        $libId = (int)$lib['id'];
        $music = (string)($lib['type'] ?? '') === 'music';
        $n = 0; $got = 0;
        $lh = @fopen(self::dataDir() . '/media_meta/autofill_' . $libId . '.lock', 'c');
        if (!$lh || !flock($lh, LOCK_EX | LOCK_NB)) { if ($lh) fclose($lh); return ['n' => 0, 'got' => 0, 'busy' => true]; }
        $t0 = time();
        $slow = !$music && (in_array(self::srcOf($lib), ['mt', 'both'], true) || self::anLib($lib));   // ★ (2026-12-12 10:04, 546차) 애니도
        $stop = false;
        while (!$stop && $n < 300 && time() - $t0 < 600 && self::autoWants($lib)) {
            $keys = self::autoTake($libId, 20);
            if (!$keys) break;
            foreach ($keys as $i => $key) {
                if (time() - $t0 >= 600) { self::autoQueue($libId, array_slice($keys, $i)); $stop = true; break; }
                $d = $ml->detail($lib, $key);
                if ($d === null) continue;
                if ($music) {
                    if (($d['kind'] ?? '') !== 'album') continue;
                    $r = MusicNet::album($lib, $d);
                    if (!(is_array($r) && !empty($r['err'])) && empty($d['various']) && trim((string)($d['artist'] ?? '')) !== '') MusicNet::artistPic($lib, (string)$d['artist']);   // ★ (2026-12-15 17:31, 614차 펜닐 요청 '음악 인터넷 정보 개선 — 가수 사진') 새 앨범 가수의 사진도
                    $n++;
                    if (is_array($r) && !empty($r['ok'])) $got++;
                    if (is_array($r) && !empty($r['err'])) { self::autoQueue($libId, array_slice($keys, $i + 1)); $stop = true; break; }   // 접속이 안 되면 그만(다음 다시 읽기 때)
                    continue;
                }
                if (!empty($d['has_nfo']) || !self::needFetch($lib, $d)) continue;   // 이미 받은 것·NFO·안 씀은 건너뜀
                $mt0 = self::$mtCalls;
                self::enrich($lib, $d);
                if (!self::hasInfo($lib, $key)) self::adoptOne($lib, $d);   // 734차
                $n++;
                if (self::hasInfo($lib, $key)) $got++;
                if (self::lastErr($lib, $key)) { self::autoQueue($libId, array_slice($keys, $i + 1)); $stop = true; break; }
                if ($slow && self::$mtCalls > $mt0) usleep(1000000);   // MetaTube 는 실제로 물었을 때 1초 쉼(전체 받기와 같음)
            }
        }
        flock($lh, LOCK_UN);
        fclose($lh);
        if ($n) {
            foreach (glob(self::dataDir() . '/media_meta/left_' . $libId . '_*.json') ?: [] as $x) @unlink($x);
            self::log('새 파일 자동 받기 — ' . self::cut($lib['name'] ?? '', 40) . ' ' . $n . '편 물음, ' . $got . '편 받음');
        }
        return ['n' => $n, 'got' => $got];
    }

    // ===================================================================================
    // ★ (2026-12-16 17:49, 631차 펜닐 요청 '연동 추가할 만한 것 — 메인과 서브 문제없이 정하고 추가(유료 제외)')
    //   정보처 역할(메인·보조) — 메인: 내 파일(포스터·배경·NFO) → 라이브러리가 고른 정보처(TMDB / MetaTube·R18.dev / AniList·Shoko) → 정보 고치기(직접 고친 칸이 맨 위).
    //   보조는 메인을 덮지 않고 빈 곳만: Fanart.tv — ① 제목 로고(덧붙임 — 제목을 직접 고쳤으면 화면이 글 제목을 씀) ② 배경이 하나도 없을 때 배경 ③ 포스터가 하나도 없을 때 포스터.
    //   TMDB 로 연결된 영화·TV 만(작품 번호로 물음 — 제목으로 찾지 않아 잘못 붙을 일이 없음). TV 는 TMDB 의 TVDB 번호로. 상세를 열 때만 바깥에 묻고 30일(못 찾음 7일·접속 실패 10분) 보관.
    //   기록: media_meta/fa_<라이브러리>_i (열쇠 → {ok, t, id:'m603'|'t81189', tp:그때 TMDB 포스터, d:{logo, bg, poster}}). 그림은 assets.fanart.tv 주소 그대로(화면이 바로 받음 — TMDB 그림과 같은 방식)
    //   키: 무료 프로젝트 키(fanart.tv → Get an API key). 유료 없음. 스크래핑 없음(공식 API v3)
    const FA_OK_TTL = 2592000, FA_MISS_TTL = 604800;
    private static function faKey(): string { return (string)(self::settings()['fa_key'] ?? ''); }
    public static function faOn(): bool { return self::faKey() !== '' && function_exists('curl_init'); }
    private static function faBase(): string { return defined('MEDIA_NET_FA_BASE') ? rtrim((string)MEDIA_NET_FA_BASE, '/') : 'https://webservice.fanart.tv/v3'; }
    /** Fanart.tv 그림 주소 확인 — https://assets.fanart.tv/fanart/… 의 jpg·png 만(http 는 https 로). 아니면 '' */
    public static function faUrl($u): string {
        $u = (string)$u;
        if (strncmp($u, 'http://assets.fanart.tv/', 24) === 0) $u = 'https://' . substr($u, 7);
        return (strlen($u) <= 300 && preg_match('~^https://assets\.fanart\.tv/fanart/[A-Za-z0-9._\-/]+\.(?:jpg|jpeg|png)$~i', $u) && strpos($u, '..') === false) ? $u : '';
    }
    /** GET — 접속 실패·한도·키 틀림이면 $err, 못 찾음(404)이면 null */
    private static function faGet(string $path, bool &$err, ?int &$code = null): ?array {
        $ch = curl_init(self::faBase() . $path . '?' . http_build_query(['api_key' => self::faKey()], '', '&', PHP_QUERY_RFC3986));
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Accept: application/json'], CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_MAXFILESIZE => 2097152,
            CURLOPT_USERAGENT => 'FileStation/' . (defined('APP_VERSION') ? APP_VERSION : '5'), CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
        ]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $cerr = curl_errno($ch);
        self::sslSeen($cerr);   // ★ (2026-12-18 10:40, 653차 펜닐 요청 'cacert.pem — 서버 환경에 따라 자동으로 알려 주기') 인증서 확인 실패면 관리 창에 경고
        curl_close($ch);
        if ($cerr || $body === false || $code === 0 || $code >= 500 || $code === 429 || $code === 401 || $code === 403) { $err = true; self::log('Fanart.tv 접속 실패 HTTP ' . $code . ' curl ' . $cerr); return null; }
        if ($code !== 200) return null;
        $j = json_decode((string)$body, true);
        return is_array($j) ? $j : null;
    }
    /** 여러 칸의 그림 중 하나 — 말(lang) 차례($langs, 없으면 아무 말) → 추천(likes) 많은 것 */
    private static function faPick(array $j, array $keys, array $langs): string {
        $c = [];
        foreach ($keys as $ki => $k) foreach ((array)($j[$k] ?? []) as $x) {
            if (!is_array($x)) continue;
            $u = self::faUrl($x['url'] ?? '');
            if ($u === '') continue;
            $l = strtolower((string)($x['lang'] ?? ''));
            $li = array_search($l, $langs, true);
            $c[] = [$li === false ? 99 : $li, $ki, -(int)($x['likes'] ?? 0), $u];
        }
        if (!$c) return '';
        usort($c, function ($a, $b) { return [$a[0], $a[1], $a[2]] <=> [$b[0], $b[1], $b[2]]; });
        return $c[0][3];
    }
    /** 작품 번호로 물음 — ['ok','err','d'=>[logo,bg,poster]] */
    private static function faFetch(bool $tv, int $tmdbId): array {
        $err = false;
        if ($tv) {
            $x = self::tmdbOn() ? self::tmdbGet('/tv/' . $tmdbId . '/external_ids', [], $err) : null;
            $tvdb = (int)($x['tvdb_id'] ?? 0);
            if ($tvdb <= 0) return ['ok' => false, 'err' => $err];
            $j = self::faGet('/tv/' . $tvdb, $err);
            $keys = [['hdtvlogo', 'clearlogo'], ['showbackground'], ['tvposter']];
        } else {
            $j = self::faGet('/movies/' . $tmdbId, $err);
            $keys = [['hdmovielogo', 'movielogo'], ['moviebackground'], ['movieposter']];
        }
        if (!is_array($j)) return ['ok' => false, 'err' => $err];
        $d = ['logo' => self::faPick($j, $keys[0], ['ko', 'en', '', '00']), 'bg' => self::faPick($j, $keys[1], ['', '00', 'ko', 'en']), 'poster' => self::faPick($j, $keys[2], ['ko', 'en', '', '00'])];
        $d = array_filter($d, function ($v) { return $v !== ''; });
        return $d ? ['ok' => true, 'err' => false, 'd' => $d] : ['ok' => false, 'err' => false];
    }
    /** 이 작품의 Fanart.tv 기록 — 받아 둔 것이 새것이고 같은 작품 번호면 그것, 아니면($net 이고 켜져 있으면) 물어 저장. 없으면 null */
    private static function faEnsure(array $lib, string $key, array $d, bool $net): ?array {
        $tid = (int)($d['tmdb_id'] ?? 0);
        if ($key === '' || $tid <= 0) return null;
        $tv = ($d['tmdb_type'] ?? '') === 'tv';
        $id = ($tv ? 't' : 'm') . $tid;
        $name = 'fa_' . (int)$lib['id'];
        $rec = self::storeGet($name, $key);
        $now = time();
        $fresh = is_array($rec) && ($rec['id'] ?? '') === $id && ($now - (int)($rec['t'] ?? 0)) < (!empty($rec['ok']) ? self::FA_OK_TTL : (!empty($rec['err']) ? self::ERR_TTL : self::FA_MISS_TTL));
        if (!$fresh && $net && self::faOn()) {
            $nr = self::faFetch($tv, $tid);
            if (!empty($nr['err']) && is_array($rec) && !empty($rec['ok']) && ($rec['id'] ?? '') === $id) { $rec['t'] = $now - self::FA_OK_TTL + self::ERR_TTL; }   // 접속이 잠깐 안 되면 받아 둔 것 그대로(10분 뒤 다시)
            else $rec = ['ok' => !empty($nr['ok']), 'err' => !empty($nr['err']), 't' => $now, 'id' => $id, 'tp' => (string)($d['tposter'] ?? '')] + (!empty($nr['ok']) ? ['d' => $nr['d']] : []);
            self::storePut($name, $key, $rec);
        }
        return (is_array($rec) && !empty($rec['ok']) && ($rec['id'] ?? '') === $id) ? $rec : null;
    }
    /** 빈 곳만 채움(메인을 덮지 않음) — flogo(제목 로고)·fbackdrop(배경이 하나도 없을 때)·fposter(포스터가 하나도 없을 때) */
    private static function faFill(array $it, ?array $rec): array {
        if (!is_array($rec) || !is_array($rec['d'] ?? null)) return $it;
        $fd = $rec['d'];
        if (($u = self::faUrl($fd['logo'] ?? '')) !== '') $it['flogo'] = $u;
        if (empty($it['fanart']) && empty($it['landscape']) && empty($it['tbackdrop']) && empty($it['mbackdrop']) && ($u = self::faUrl($fd['bg'] ?? '')) !== '') $it['fbackdrop'] = $u;
        if (empty($it['poster']) && empty($it['tposter']) && empty($it['mposter']) && ($u = self::faUrl($fd['poster'] ?? '')) !== '') $it['fposter'] = $u;
        return $it;
    }
    /** 목록·홈 — 받아 둔 Fanart.tv 를 빈 곳에만(바깥 접속 없음). 인터넷 정보 안 씀·NFO 작품은 빼고, TMDB 포스터가 그때와 다르면(다른 작품으로 다시 연결됨) 뺌 */
    private static function faAdd(array $lib, array $items): array {
        $libId = (int)$lib['id'];
        $all = self::storeAll('fa_' . $libId);
        if (!$all) return $items;
        $fl = MediaLibrary::netFlags($libId);
        foreach ($items as &$it) {
            if (!is_array($it)) continue;
            $k = (string)($it['key'] ?? '');
            $r = $all[$k] ?? null;
            if (!is_array($r) || empty($r['ok']) || !empty($it['has_nfo']) || isset($fl['off'][$k])) continue;
            if (isset($it['tposter']) && (string)($r['tp'] ?? '') !== '' && (string)$it['tposter'] !== (string)$r['tp']) continue;
            if (!isset($it['file_title']) && empty($it['tposter']) && empty($it['tbackdrop'])) continue;   // 지금 TMDB 정보로 보이는 작품만
            $it = self::faFill($it, $r);
        }
        unset($it);
        return $items;
    }
    /** [연결 시험] — 저장된 키로 영화 하나(매트릭스, TMDB 603)를 물음 */
    public static function faTest(): array {
        if (!function_exists('curl_init')) return ['ok' => false, 'error' => 'curl'];
        if (self::faKey() === '') return ['ok' => false, 'error' => __('media_net_fa_nokey', 'Fanart.tv 키를 먼저 저장해 주세요.')];
        $err = false; $code = 0;
        $j = self::faGet('/movies/603', $err, $code);
        if ($code === 401 || $code === 403) return ['ok' => false, 'error' => __('media_net_fa_badkey', 'Fanart.tv 키가 맞지 않습니다. fanart.tv 에서 받은 프로젝트 키를 다시 확인해 주세요.') . ' (HTTP ' . $code . ')'];
        if ($err || !is_array($j)) return ['ok' => false, 'error' => __('media_net_fa_noconn', 'Fanart.tv 에 접속하지 못했습니다. 서버의 인터넷·방화벽을 확인해 주세요.') . ' (HTTP ' . $code . ')'];
        return ['ok' => true];
    }

    // ===================================================================================
    // ★ (2026-12-11 10:25, 519차 펜닐 요청 '미디어 상세정보에서 주연 배우의 다른 작품 연동·시리즈 연동이 자동으로 · 정보 고치기 시리즈 검색 · 다른 작품 항목' · 펜닐 결정: 배우 화면으로 이동·같은 시리즈/배우/제작사·레이블·같은 라이브러리만·TMDB 컬렉션은 상세를 열 때 하나씩)
    //   작품 사이 연결 — 배우(a)·시리즈(s)·제작사(st)·레이블(lb). 같은 라이브러리 안에서만, 그 사용자가 볼 수 있는 작품만.
    //   색인(media_meta/rel_<라이브러리>.json): 작품마다 NFO(n)·TMDB(t)·MetaTube(m) 에서 뽑은 것을 따로 둠(받은 시각·NFO 고친 시각이 그대로면 다시 읽지 않음 —
    //   자세한 정보 파일·NFO 는 바뀐 작품만 읽음). 쓸 때는 화면과 같은 차례로 하나를 고름: NFO → (인터넷 정보 안 씀이 아니면) MetaTube(직접 고른 TMDB 가 아니면) → TMDB,
    //   그 위에 정보 고치기(시리즈·제작사·레이블 칸, 출연 직접 고침)를 덮음
    const REL_V = 2;   // ★ (2026-12-11 13:47, 523차) 1 → 2: TMDB 부분에 작품 번호(id)를 넣음 — 옛 색인은 한 번 다시 만듦(collFill)
    public static function relNorm(string $s): string { return mb_strtolower(trim((string)preg_replace('/\s+/u', ' ', $s)), 'UTF-8'); }
    private static function relPart(array $d, string $kind): array {
        $o = [];
        $a = []; $ai = [];
        if ($kind === 'tmdb') {
            foreach ((array)($d['cast'] ?? []) as $c) { if (!is_array($c)) continue; $n = trim((string)($c['name'] ?? '')); if ($n === '') continue; $a[] = $n; $ai[] = (string)($c['img'] ?? ''); if (count($a) >= 12) break; }
        } else {
            foreach (array_values((array)($d['actors'] ?? [])) as $i => $n) { $n = trim((string)$n); if ($n === '') continue; $a[] = $n; $ai[] = $kind === 'mt' ? 'mt:' . $i : ''; if (count($a) >= 12) break; }
        }
        if ($a) { $o['a'] = $a; $o['ai'] = $ai; }
        if ($kind === 'tmdb' && (int)($d['tmdb_id'] ?? 0) > 0 && ($d['tmdb_type'] ?? '') !== 'tv') $o['id'] = (int)$d['tmdb_id'];   // ★ (2026-12-11 13:47, 523차) 영화 번호 — collFill 이 컬렉션 작품을 이 라이브러리 작품으로 찾을 때
        foreach (['set' => 's', 'studio' => 'st', 'label' => 'lb'] as $f => $k) { $v = trim((string)($d[$f] ?? '')); if ($v !== '') $o[$k] = mb_substr($v, 0, 200, 'UTF-8'); }
        return $o;
    }
    public static function relIndex($ml, array $lib): array {
        $libId = (int)$lib['id'];
        $f = self::dataDir() . '/media_meta/rel_' . $libId . '.json';
        $old = self::jsonRead($f);
        $oe = ((int)($old['v'] ?? 0) === self::REL_V && is_array($old['e'] ?? null)) ? $old['e'] : [];
        $tm = self::storeAll('tmdb_' . $libId);
        $mt = self::storeAll('mt_' . $libId);
        $e = []; $chg = false;
        foreach ((array)($ml->scanned($lib)['items'] ?? []) as $it) {
            $key = (string)($it['key'] ?? '');
            if ($key === '') continue;
            $tr = $tm[$key] ?? null; $mr = $mt[$key] ?? null;
            if (is_array($mr) && !empty($mr['ok']) && self::mtStale($it, $mr)) $mr = null;   // ★ (2026-12-12 00:19, 541차 펜닐 제보·화면 'DVMM-228 폴더에 18+游戏大全(996gg.cc)-七龍珠H版….mp4(광고 2MB)·hhd800.com@DVMM-228.mp4(진짜) — MetaTube 가 엉뚱한 파일(광고)에 품번 정보를 붙임, 이런 게 엄청 많을 것') 품번이 바뀐 옛 기록은 같은 배우·레이블 줄에도 안 씀
            $nfo = (string)($it['nfo'] ?? '');
            $z = ((is_array($tr) && !empty($tr['ok'])) ? (int)($tr['t'] ?? 0) . (empty($tr['cv']) ? '' : 'c') : 0) . '|'   // ★ (2026-12-11 10:30, 519차 시험 재현) 받은 시각만 보면 상세를 열어 컬렉션만 받은 것이 색인에 안 들어감(재현: 시리즈 화면 2편 그대로)
                . ((is_array($mr) && !empty($mr['ok'])) ? (int)($mr['t'] ?? 0) : 0) . '|' . ($nfo !== '' ? $ml->nfoMtime($lib, $nfo) : 0);
            if (isset($oe[$key]) && is_array($oe[$key]) && ($oe[$key]['z'] ?? '') === $z) { $e[$key] = $oe[$key]; continue; }
            $chg = true;
            $x = ['z' => $z];
            if ($nfo !== '') { $p = self::relPart($ml->relNfo($lib, $nfo), 'nfo'); if ($p) $x['n'] = $p; }
            if (is_array($tr) && !empty($tr['ok'])) { $fr = self::fullRec('tmdb', $libId, $key, $tr); $p = self::relPart(is_array($fr['d'] ?? null) ? $fr['d'] : [], 'tmdb'); if ($p) $x['t'] = $p; }
            if (is_array($mr) && !empty($mr['ok'])) { $fr = self::fullRec('mt', $libId, $key, $mr); $p = self::relPart(is_array($fr['d'] ?? null) ? $fr['d'] : [], 'mt'); if ($p) { $p['mt_t'] = (int)($mr['t'] ?? 0); $x['m'] = $p; } }
            $e[$key] = $x;
        }
        if ($chg || count($e) !== count($oe)) self::jsonWrite($f, ['v' => self::REL_V, 'e' => $e]);
        return $e;
    }
    /** 한 작품의 쓸 연결(화면과 같은 차례 + 정보 고치기) — ['a'=>[이름], 'ai'=>[그림], 's','st','lb'] */
    private static function relOf(array $lib, string $key, array $x, array $fl, array $ed): array {
        $b = [];
        if (isset($x['n'])) $b = $x['n'];
        elseif (!isset($fl['off'][$key])) {
            $src = self::srcOf($lib);
            $pin = isset($fl['pin'][$key]);
            if (($src === 'mt' || $src === 'both') && !$pin && isset($x['m'])) $b = $x['m'];
            elseif (($src === 'tmdb' || $src === 'both') && isset($x['t'])) $b = $x['t'];
        }
        $r = $ed[$key] ?? null;
        if (is_array($r)) {
            $f = (array)($r['f'] ?? []);
            foreach (['set' => 's', 'studio' => 'st', 'label' => 'lb'] as $ff => $k) { $v = trim((string)($f[$ff] ?? '')); if ($v !== '') $b[$k] = $v; }
            if (!empty($r['noset'])) unset($b['s']);   // ★ (2026-12-11 14:41, 527차) 정보 고치기 '시리즈 없음'
            if (isset($r['cast']) && is_array($r['cast'])) { $b['a'] = []; $b['ai'] = []; foreach ($r['cast'] as $p) { $n = trim((string)(is_array($p) ? ($p['n'] ?? '') : '')); if ($n !== '') { $b['a'][] = $n; $b['ai'][] = ''; } } }
        }
        return $b;
    }
    private static function relImg(int $libId, string $key, array $b, int $i): string {
        $v = (string)($b['ai'][$i] ?? '');
        if ($v === '') return '';
        if (strpos($v, 'mt:') === 0) return self::imgUrl($libId, $key, 'a', (int)($b['mt_t'] ?? 0), (int)substr($v, 3));
        return preg_match(self::IMG_RE, $v) ? 'tmdb:' . $v : '';
    }
    private static function relAll($ml, array $lib, array $visible): array {
        $libId = (int)$lib['id'];
        $idx = self::relIndex($ml, $lib);
        $fl = MediaLibrary::netFlags($libId);
        $ed = MediaLibrary::editIndex($libId);
        $o = [];
        foreach ($visible as $k => $_) { $k = (string)$k; if (isset($idx[$k])) $o[$k] = self::relOf($lib, $k, $idx[$k], $fl, $ed); }
        return $o;
    }
    // ★ (2026-12-11 13:47, 523차 펜닐 제보 '시리즈 쪽이 자동으로 갱신되는 게 아니고 주연 배우의 다른 작품을 클릭하니 시리즈 쪽에 갱신이 되네')
    //   재현: 519차 전에 받은 영화 기록에는 컬렉션이 없어 상세를 연 작품만 하나씩 받음 → 존 윅 1편 상세의 시리즈 줄이 1편뿐, 2편을 열어야 2편이 늘고 3편은 열기 전까지 안 나옴.
    //   고침: 상세를 연 작품의 컬렉션 번호(set_id)로 TMDB 컬렉션(작품 목록)을 한 번 물어, 이 라이브러리에서 아직 컬렉션을 안 받은 같은 컬렉션 영화들에
    //   시리즈 이름을 한꺼번에 넣음(작품마다 따로 묻지 않음 — 요청 1번). 컬렉션마다 7일에 한 번만(coll_<라이브러리>.json), 접속 실패면 10분 뒤.
    //   묻는 것은 컬렉션 안 받은 영화가 이 라이브러리에 있을 때만. media_related(상세 아래 줄)가 줄을 만들기 바로 전에 부름
    public static function collFill($ml, array $lib, string $key, array $fill = []): void {   // ★ (2026-12-11 13:59, 524차 펜닐 결정 '모든 라이브러리') $fill: 같이 채울 라이브러리들(없으면 이 라이브러리만)
        if (!self::tmdbOn() || (string)($lib['type'] ?? '') !== 'movie') return;
        $src = self::srcOf($lib);
        if ($src !== 'tmdb' && $src !== 'both') return;
        $libId = (int)$lib['id'];
        $rec = self::tmRec($libId, $key);
        if (!is_array($rec) || empty($rec['ok'])) return;
        $fr = self::fullRec('tmdb', $libId, $key, $rec);
        $d = is_array($fr['d'] ?? null) ? $fr['d'] : [];
        $sid = (int)($d['set_id'] ?? 0);
        $sn = (string)($d['set'] ?? '');
        if ($sid <= 0 || $sn === '') return;
        $mf = self::dataDir() . '/media_meta/coll_' . $libId . '.json';
        $mk = self::jsonRead($mf);
        $now = time();
        if (isset($mk[$sid]) && $now - (int)$mk[$sid] < 7 * 86400) return;
        $want = []; $tms = [];   // 영화 번호 → [라이브러리번호, 열쇠]들(컬렉션을 아직 안 받은 것만)
        foreach ($fill ?: [$lib] as $fl) {
            if ((string)($fl['type'] ?? '') !== 'movie' || !in_array(self::srcOf($fl), ['tmdb', 'both'], true)) continue;
            $fid = (int)$fl['id'];
            $tm = $tms[$fid] = self::storeAll('tmdb_' . $fid);
            foreach (self::relIndex($ml, $fl) as $k => $x) {
                $k = (string)$k;
                if (($fid === $libId && $k === $key) || !is_array($x)) continue;
                $tid = (int)($x['t']['id'] ?? 0);
                $r = $tm[$k] ?? null;
                if ($tid > 0 && is_array($r) && !empty($r['ok']) && empty($r['cv'])) $want[$tid][] = [$fid, $k];
            }
        }
        if ($want) {
            $err = false;
            $c = self::tmdbGet('/collection/' . $sid, ['language' => 'ko-KR'], $err);
            if ($err) { $mk[$sid] = $now - 7 * 86400 + self::ERR_TTL; self::jsonWrite($mf, $mk); return; }
            foreach ((array)($c['parts'] ?? []) as $p) {
                foreach ($want[(int)(is_array($p) ? ($p['id'] ?? 0) : 0)] ?? [] as [$fid, $k]) {
                    $r = self::fullRec('tmdb', $fid, $k, $tms[$fid][$k]);
                    if (!empty($r['lite']) || !is_array($r['d'] ?? null) || !empty($r['d']['coll_v'])) continue;   // 자세한 정보 파일이 없으면 건너뜀(가벼운 것을 덮지 않음)
                    $r['d']['set'] = $sn; $r['d']['set_id'] = $sid; $r['d']['coll_v'] = 1; $r['cv'] = 1;   // 받은 시각·판(t·qv)은 그대로
                    self::putCache($fid, $k, $r);
                }
            }
        }
        if (count($mk) > 5000) { asort($mk); $mk = array_slice($mk, -4000, null, true); }
        $mk[$sid] = $now;
        self::jsonWrite($mf, $mk);
    }
    // ★ (2026-12-11 13:59, 524차 펜닐 요청 '시리즈·출연 작품·제작사·레이블 리스트업이 그 라이브러리에서만인가 · 클릭해서 다른 라이브러리로 못 넘어가나' · 펜닐 결정: 모든 라이브러리(볼 수 있는 것))
    //   여러 라이브러리를 한꺼번에 — $sets: [[라이브러리, 그 사용자가 볼 수 있는 작품(열쇠 → 작품)], …](처음 것이 지금 보는 라이브러리). 열쇠는 '라이브러리번호:열쇠'
    private static function relMany($ml, array $sets): array {
        $o = [];
        foreach ($sets as $st) { $lid = (int)$st[0]['id']; foreach (self::relAll($ml, $st[0], $st[1]) as $k => $b) $o[$lid . ':' . $k] = $b; }
        return $o;
    }
    /** 상세 아래 줄 — 같은 시리즈 · 출연 배우(앞쪽 5명 중 다른 작품이 있는 3명까지) · 같은 제작사 · 같은 레이블. 열쇠 목록(이 작품 빼고) */
    public static function related($ml, array $sets, int $libId, string $key): array {   // ★ (2026-12-11 13:59, 524차) 모든 라이브러리 — relMany 주석(열쇠는 '라이브러리번호:열쇠')
        $all = self::relMany($ml, $sets);
        $lib = ['id' => $libId];
        $key = $libId . ':' . $key;
        $me = $all[$key] ?? [];
        $out = [];
        $hit = function (string $kind, string $val) use ($all, $key): array {
            $nv = self::relNorm($val); $ks = [];
            if ($nv === '') return [];
            foreach ($all as $k => $b) { if ($k === $key) continue;
                if ($kind === 'a') { foreach ((array)($b['a'] ?? []) as $n) if (self::relNorm((string)$n) === $nv) { $ks[] = $k; break; } }
                elseif (self::relNorm((string)($b[$kind] ?? '')) === $nv) $ks[] = $k; }
            return $ks;
        };
        // ★ (2026-12-11 13:07, 522차 펜닐 요청 '시리즈도 주연 배우 나오는 것처럼') 시리즈 줄은 이 작품도 넣고 늘 보임 — 종전엔 같은 시리즈의 다른 작품이 없으면 줄이 없고 정보 줄 글자 링크로만 있었음
        if (!empty($me['s'])) { $ks = $hit('s', $me['s']); $out['s'] = ['name' => $me['s'], 'keys' => array_merge([$key], $ks)]; }
        $out['a'] = [];
        foreach (array_slice((array)($me['a'] ?? []), 0, 5) as $i => $n) {
            $ks = $hit('a', (string)$n);
            if ($ks) $out['a'][] = ['name' => (string)$n, 'img' => self::relImg((int)$lib['id'], substr($key, strlen($libId . ':')), $me, $i), 'keys' => $ks];
            if (count($out['a']) >= 3) break;
        }
        foreach (['st', 'lb'] as $kd) if (!empty($me[$kd]) && !($kd === 'lb' && self::relNorm($me['lb']) === self::relNorm((string)($me['st'] ?? '')))) { $ks = $hit($kd, $me[$kd]); if ($ks) $out[$kd] = ['name' => $me[$kd], 'keys' => $ks]; }
        return $out;
    }
    /** 모아 보기 화면 — 그 배우·시리즈·제작사·레이블의 작품 모두. 배우면 사진 하나(처음 찾은 것) */
    public static function relList($ml, array $sets, string $kind, string $name): array {   // ★ (2026-12-11 13:59, 524차) 모든 라이브러리 — relMany 주석
        $all = self::relMany($ml, $sets);
        $nv = self::relNorm($name);
        $ks = []; $img = ''; $shown = $name;
        foreach ($all as $k => $b) {
            if ($kind === 'a') {
                foreach ((array)($b['a'] ?? []) as $i => $n) if (self::relNorm((string)$n) === $nv) { $ks[] = $k; if ($img === '') { [$lid, $kk] = explode(':', (string)$k, 2); $img = self::relImg((int)$lid, $kk, $b, $i); } $shown = (string)$n; break; }
            } elseif (self::relNorm((string)($b[$kind] ?? '')) === $nv) { $ks[] = $k; $shown = (string)$b[$kind]; }
        }
        return ['name' => $shown, 'img' => $img, 'keys' => $ks];
    }
    /** ★ (2026-12-16 15:33, 628차 펜닐 요청 '검색을 라이브러리 전체 통합으로 · 배우도 검색 · 포스터를 작품별처럼 배우별로도')
     *  배우 모으기 — $sets(relMany 와 같은 모양: [[라이브러리, 볼 수 있는 작품(열쇠 → 작품)], …])에서 배우마다 작품 수·사진 하나.
     *  작품 수는 같은 시리즈 회차(작품의 es — markEp)를 한 편으로 셈(모아 보기 화면이 회차를 한 장으로 묶는 것과 같게). $q 가 있으면 이름에 그 글이 든 배우만.
     *  차례: 작품 많은 순 → 이름순. 쓰는 곳: api.php media_people(배우별 보기)·media_find(통합 찾기) */
    // ★ (2026-12-21 12:21, 713차 펜닐 요청 '상세 말고 배우 클릭했을 때는?' — 시험 재현)
    //   배우 보기 카드의 'N편'이 시리즈 이름(es)만 같으면 한 편으로 셌음 → [묶음에서 빼기](grp '-')·수동 묶음·폴더·인터넷 정보 제목 묶음을 몰라 모아 보기(카드를 누르면 가는 곳)와 달랐음
    //   (재현: 배우 출연 10파일 = SerX 6화·SerY 3화·단편A — SerX 5·6화를 뺀 뒤 배우 카드 3편 그대로 · 누르면 모아 보기 5편).
    //   → 화면(fs-media.js grpKey0·grpMark·relGroups)과 같은 규칙으로, 모아 보기처럼 배우마다 그 배우 출연 파일끼리·라이브러리마다 묶어 셈(grpKey0·grpCount)
    /** 화면 grpKey0 과 같은 묶음 열쇠 — '' 이면 묶지 않음(뺀 회차·회차 표시 없는 작품) */
    public static function grpKey0(array $it): string {
        $g = (string)($it['grp'] ?? '');
        if ($g === '-') return '';
        if (preg_match('/^k:[0-9a-f]{16}$/', $g)) return 'm|' . substr($g, 2);
        if (!isset($it['eg']) || !is_array($it['eg'])) return '';
        $gp = self::jsOr($it['gp'] ?? null, $it['tposter'] ?? null);
        $dir = self::grpDir($it);
        return array_key_exists('file_title', $it) ? 't|' . self::jsOr($it['gt'] ?? null, $it['title'] ?? null) . '|' . (strncmp($gp, '/', 1) === 0 ? $gp : $dir)
                                                   : 'f|' . self::jsOr($it['es'] ?? null, $it['title'] ?? null) . '|' . $dir;
    }
    /** 화면 grpMark + relGroups 와 같은 셈 — 한 라이브러리 작품들의 편수(같은 폴더·같은 붙은 제목 / 같은 폴더·같은 시리즈 이름으로 이어지는 회차는 한 편, 수동 묶음은 그 묶음끼리) */
    public static function grpCount(array $items): int {
        $par = [];
        $find = function (string $x) use (&$par): string { $r = $x; while ($par[$r] !== $r) $r = $par[$r]; while ($par[$x] !== $r) { $nx = $par[$x]; $par[$x] = $r; $x = $nx; } return $r; };
        $add = function (string $x) use (&$par): void { if (!isset($par[$x])) $par[$x] = $x; };
        $uni = function (string $a, string $b) use (&$par, $find, $add): void { $add($a); $add($b); $ra = $find($a); $rb = $find($b); if ($ra !== $rb) $par[$rb] = $ra; };
        $n = 0; $ks = [];
        foreach ($items as $it) {
            if (!is_array($it)) { $n++; continue; }
            $k = self::grpKey0($it);
            if ($k === '') { $n++; continue; }
            $add($k); $ks[] = $k;
            if (strncmp($k, 'm|', 2) === 0) continue;
            $dir = self::grpDir($it);
            if ($dir === '') continue;
            if (array_key_exists('file_title', $it)) { $t = self::jsOr($it['gt'] ?? null, $it['title'] ?? null); if ($t !== '') $uni($k, 'tf|' . $t . '|' . $dir); }
            $es = trim((string)($it['es'] ?? ''));
            $es = (string)preg_replace('/\s+/u', '', $es);   // 739차 띄어쓰기만 다른 이름도 같은 시리즈(화면 grpMark 와 같게)
            if (mb_strlen($es, 'UTF-8') >= 2) $uni($k, 'ef|' . $es . '|' . $dir);
        }
        $roots = [];
        foreach ($ks as $k) $roots[strncmp($k, 'm|', 2) === 0 ? $k : $find($k)] = 1;
        return $n + count($roots);
    }
    /** ★ (2026-12-25 13:24, 733차 펜닐 제보 '라이브러리 목록에서는 묶인 게 표시되는데 검색하면 표시가 안 됨')
     *  작품마다 그 작품이 든 묶음의 편수(열쇠 → N, 2편 이상만) — 화면 grpMark·위 grpCount 와 같은 규칙. 찾기 결과는 일부만 화면에 가므로 라이브러리 전체로 셈 */
    public static function grpSizes(array $items): array {
        $par = [];
        $find = function (string $x) use (&$par): string { $r = $x; while ($par[$r] !== $r) $r = $par[$r]; while ($par[$x] !== $r) { $nx = $par[$x]; $par[$x] = $r; $x = $nx; } return $r; };
        $uni = function (string $a, string $b) use (&$par, $find): void { if (!isset($par[$b])) $par[$b] = $b; $ra = $find($a); $rb = $find($b); if ($ra !== $rb) $par[$rb] = $ra; };
        $ks = [];
        foreach ($items as $it) {
            if (!is_array($it) || ($k = self::grpKey0($it)) === '') continue;
            if (!isset($par[$k])) $par[$k] = $k;
            $ks[(string)($it['key'] ?? '')] = $k;
            if (strncmp($k, 'm|', 2) === 0 || ($dir = self::grpDir($it)) === '') continue;
            if (array_key_exists('file_title', $it)) { $t = self::jsOr($it['gt'] ?? null, $it['title'] ?? null); if ($t !== '') $uni($k, 'tf|' . $t . '|' . $dir); }
            $es = trim((string)($it['es'] ?? ''));
            $es = (string)preg_replace('/\s+/u', '', $es);   // 739차 띄어쓰기만 다른 이름도 같은 시리즈(화면 grpMark 와 같게)
            if (mb_strlen($es, 'UTF-8') >= 2) $uni($k, 'ef|' . $es . '|' . $dir);
        }
        $n = [];
        foreach ($ks as $i => $k) { $ks[$i] = $find($k); $n[$ks[$i]] = ($n[$ks[$i]] ?? 0) + 1; }
        $o = [];
        foreach ($ks as $i => $k) if ($n[$k] > 1) $o[$i] = $n[$k];
        return $o;
    }
    /** 화면 parentOf(path) — 마지막 '/' 앞 */
    private static function grpDir(array $it): string { $p = (string)($it['path'] ?? ''); $i = strrpos($p, '/'); return $i === false ? '' : substr($p, 0, $i); }
    /** 화면의 a || b || '' — null·빈 글만 건너뜀 */
    private static function jsOr(...$v): string { foreach ($v as $x) { if ($x === null || $x === false || $x === '') continue; return (string)$x; } return ''; }

    public static function relPeople($ml, array $sets, string $q = '', int $max = 3000): array {
        $nq = self::relNorm($q);
        $by = [];
        foreach ($sets as $st) {
            $lid = (int)$st[0]['id'];
            foreach (self::relAll($ml, $st[0], $st[1]) as $k => $b) {
                $k = (string)$k; $it = $st[1][$k] ?? null;
                // 713차: 종전 $g = $lid . '|' . ((is_array($it) && !empty($it['es'])) ? 's:' . self::relNorm((string)$it['es']) : 'k:' . $k); — 배우마다 작품을 모아 아래에서 화면과 같은 규칙으로 셈
                foreach ((array)($b['a'] ?? []) as $i => $n) {
                    $n = (string)$n; $nv = self::relNorm($n);
                    if ($nv === '' || ($nq !== '' && mb_strpos($nv, $nq, 0, 'UTF-8') === false)) continue;
                    if (!isset($by[$nv])) $by[$nv] = ['name' => $n, 'img' => '', 'g' => []];
                    $by[$nv]['g'][$lid][$k] = $it;   // 713차: 종전 $by[$nv]['g'][$g] = 1;
                    if ($by[$nv]['img'] === '') $by[$nv]['img'] = self::relImg($lid, $k, $b, (int)$i);
                }
            }
        }
        $o = [];
        foreach ($by as $nv => $x) { $cnt = 0; foreach ($x['g'] as $its) $cnt += self::grpCount(array_values($its)); $o[] = ['name' => $x['name'], 'img' => $x['img'], 'n' => $cnt, '_s' => (string)$nv]; }   // 713차: 종전 'n' => count($x['g'])
        usort($o, function ($a, $b) { return ($b['n'] <=> $a['n']) ?: strcmp($a['_s'], $b['_s']); });
        $tot = count($o);
        $o = array_slice($o, 0, max(0, $max));
        foreach ($o as &$x) unset($x['_s']);
        unset($x);
        return ['total' => $tot, 'people' => $o];
    }
    /** 정보 고치기의 고르기 목록 — 이 라이브러리에 있는 시리즈·제작사·레이블·배우 이름(많이 쓴 순, 2000개까지) */
    public static function relNames($ml, array $sets): array {   // ★ (2026-12-11 14:41, 527차 펜닐 요청 '정보 고치기 자세히 시리즈 고르기 방식 개선 — 스틸컷처럼 · 자동·직접 입력·목록 모두 만족') 모든 라이브러리($sets — relMany 주석) · 시리즈는 편수(sc)도
        $cnt = ['s' => [], 'st' => [], 'lb' => [], 'a' => []];
        foreach (self::relMany($ml, $sets) as $b) {
            foreach (['s', 'st', 'lb'] as $kd) if (!empty($b[$kd])) $cnt[$kd][(string)$b[$kd]] = ($cnt[$kd][(string)$b[$kd]] ?? 0) + 1;
            foreach ((array)($b['a'] ?? []) as $n) $cnt['a'][(string)$n] = ($cnt['a'][(string)$n] ?? 0) + 1;
        }
        $o = [];
        foreach ($cnt as $kd => $m) { arsort($m); $o[$kd] = array_map('strval', array_slice(array_keys($m), 0, 2000)); }
        $sc = $cnt['s']; arsort($sc); $o['sc'] = (object)array_slice($sc, 0, 2000, true);   // ★ (2026-12-11 14:41, 527차) 시리즈 이름 → 편수(고르기 목록에 'N편')
        return $o;
    }

    /** 받아 둔 정보가 있는지(ok) */
    /** ★ (2026-12-12 12:43, 550차 펜닐 제보·화면 '파일이랑 연결이랑 안 맞아 — 25살의 여고생 ( BD.ver ) 12화.ts 가 TMDB 영화 여배우 노출 오디션: 삼순위(2021)로')
     *  영화 라이브러리의 회차 파일(이름에 12화·S01E05·E05·'[그룹] 제목 - 04' 같은 회차 표시 — TV 라이브러리가 회차로 읽는 것과 같은 판정)인지.
     *  재현(코드): 검색어 '25살의 여고생 12화' 가 앞부분만 겹쳐도 닮음 60% 를 넘어(9쌍 중 6쌍) TMDB 원제가 그 이름인 **영화**가 붙을 수 있음 — 회차 파일은 영화가 아니라 TV 로 찾음 */
    public static function epFile(array $it): bool {
        if (!empty($it['is_series'])) return false;
        $b = (string)preg_replace('/\.[A-Za-z0-9]{1,5}$/', '', basename(str_replace('\\', '/', (string)($it['path'] ?? ''))));
        if (!empty($it['epn'])) return true;   // ★ (2026-12-12 14:05, 552차 펜닐 제보·화면 '파일명이 06.ts 인데 연결이 잘못되어 있네 — TMDB 영화 06(1994)') 숫자 이름 회차(목록이 표시 — MediaLibrary::markEpNum)
        if (!empty($it['ept'])) return true;   // ★ (2026-12-12 22:42, 561차) 같은 폴더에서 숫자 하나만 다른 이름(목록이 표시 — MediaLibrary::markTplEp)
        if (!empty($it['epp'])) return true;   // ★ (2026-12-12 21:51, 559차 펜닐 제보·화면 'Band.of.Brothers.2001.Part.1.Currahee… 가 Ringo Starr 영화로') 'Part N' 미니시리즈 회차(목록이 표시 — MediaLibrary::markPartEp)
        return $b !== '' && MediaLibrary::parseEpisode($b)[1] > 0;
    }
    /** ★ (2026-12-12 21:51, 559차 펜닐 제보·화면 '드라마·애니·시리즈물은 포스터 보기에서 같은 포스터가 회차 수만큼(사이버펑크 10장·에반게리온 26장) — 구분이 안 됨' · 펜닐 결정: 시리즈 하나로 묶기)
     *  영화·홈 비디오 목록의 회차 파일에 [시즌, 회차](eg)·시리즈 이름(es)을 붙임 — 화면이 같은 시리즈를 한 장으로 묶을 때 씀(목록·연결은 그대로). 목록 기록에는 넣지 않고 보낼 때만 */
    public static function markEp(array $items): array {
        foreach ($items as &$it) {
            if (!is_array($it) || !empty($it['is_series']) || !isset($it['path'])) continue;
            $b = (string)preg_replace('/\.[A-Za-z0-9]{1,5}$/', '', basename(str_replace('\\', '/', (string)$it['path'])));
            if (!empty($it['epp'])) $se = [0, (int)$it['epp']];
            elseif (!empty($it['epn'])) $se = [0, (int)trim($b)];
            elseif ($b === '' || ($se = MediaLibrary::parseEpisode($b))[1] <= 0) { if (empty($it['ept'])) continue; $se = [0, (int)$it['ept']]; }   // ★ (2026-12-12 22:42, 561차) 회차 표기가 없으면 형제 파일로 찾은 번호   // ★ (2026-12-12 22:09, 560차 재검토 — 5만 개 목록에서 326ms) epFile 과 같은 판정을 회차 읽기 한 번으로(종전 두 번)
            $it['eg'] = [(int)$se[0], (int)$se[1]];
            $it['es'] = self::epTitle($it);
        }
        unset($it);
        return $items;
    }
    /** ★ (2026-12-25 14:16, 734차 펜닐 제보·화면 '천원짜리 변호사.E01 은 찾는데 천원짜리변호사.E03 은 못 찾음 — 차이가 뭔가')
     *  재현: TMDB 검색은 띄어쓰기까지 맞아야 찾음 — '천원짜리 변호사' 1개 · '천원짜리변호사' 0개. 찾은 뒤 고르기(sameName·bestHit)는 원래 띄어쓰기를 빼고 비교하지만 결과가 없어 쓸 일이 없었음.
     *  붙여 쓴 한글 제목(4~14글자, 빈칸 없음)을 못 찾았을 때만 한 칸을 띄운 검색어들('천원 짜리변호사'·'천원짜리 변호사' …)로 더 물음 — 띄어쓰기를 빼면 글자가 똑같은 작품만 붙이므로 다른 작품이 붙지 않음.
     *  두 칸 이상 띄는 제목('이상한 변호사 우영우')은 못 찾을 수 있음(경우의 수가 많아 묻지 않음) */
    /*  ★ (2026-12-25 15:54, 736차 펜닐 요청 '이제 작품 검색에 문제 없는 거지? 띄어쓰기 같은 걸로 못 찾았으니')
     *  734차는 '다 붙여 쓴 제목에 한 칸'만 — 남은 경우(재현: 가짜 TMDB): ① 두 칸 띄는 제목을 붙여 씀('이상한변호사우영우') ② 일부만 띔('이상한 변호사우영우') ③ 파일이 더 띔('택시 운전사' ↔ '택시운전사').
     *  → 띄어 쓴 제목도: 다 붙인 것 → 지금에서 한 칸 더하거나 뺀 것. 다 붙여 쓴 제목: 한 칸 → ($deep) 두 칸(10글자까지 — 최대 36번). 글자가 똑같은 작품만 붙이는 규칙은 그대로.
     *  $deep 은 뒤에서 받을 때와 손으로 [찾기]만 — 상세를 열 때는 기다리지 않게 뺌 */
    public static function spaceSplits(string $t, bool $deep = false): array {
        $t = trim((string)preg_replace('/[^\p{L}\p{N}]+/u', ' ', $t));
        $w = $t === '' ? [] : explode(' ', $t); $j = implode('', $w);
        if (!preg_match('/^[\x{AC00}-\x{D7A3}0-9]{4,14}$/u', $j) || !preg_match('/[\x{AC00}-\x{D7A3}]{3}/u', $j)) return [];
        $n = mb_strlen($j, 'UTF-8');
        $cut = function (array $at) use ($j, $n): string { sort($at); $o = []; $p = 0; foreach (array_merge($at, [$n]) as $i) { $o[] = mb_substr($j, $p, $i - $p, 'UTF-8'); $p = $i; } return implode(' ', $o); };
        $has = []; $p = 0; foreach (array_slice($w, 0, -1) as $x) { $p += mb_strlen($x, 'UTF-8'); $has[] = $p; }
        $all = array_merge(range(2, $n - 1), [1]); $o = [];
        if ($has) $o[] = $j;
        foreach ($has as $i) $o[] = $cut(array_diff($has, [$i]));
        foreach ($all as $i) if (!in_array($i, $has, true)) $o[] = $cut(array_merge($has, [$i]));
        if ($deep && !$has && $n <= 10) for ($a = 1; $a < $n - 1; $a++) for ($b = $a + 1; $b < $n; $b++) $o[] = $cut([$a, $b]);
        return array_values(array_unique(array_filter($o, function ($q) use ($t) { return $q !== $t; })));
    }
    /** 띄어쓰기를 바꿔 묻기 전(734차 전)의 '못 찾음' 기록 — 한 번만 바로 다시 물음(ws 표시 — 736차: 1 상세를 열 때 짧게 · 2 뒤에서 두 칸까지. 뒤에서 받을 때는 2 가 될 때까지) */
    private static function spaceMiss(array $lib, array $it, $rec, bool $open = false): bool {
        if (!is_array($rec) || !empty($rec['ok']) || !empty($rec['err']) || !empty($rec['junk']) || (int)($rec['ws'] ?? 0) >= ($open ? 1 : 2)) return false;
        return (bool)self::spaceSplits((string)($lib['type'] ?? '') === 'movie' && self::epFile($it) ? self::epTitle($it) : (string)($it['title'] ?? ''));
    }
    /** 띄어쓰기만 다른 작품 찾기 — 결과 줄 하나(없으면 null). 회차마다 같은 제목이라 답을 하루 기억. 연도를 알면 1년 안의 것만 */
    private static bool $spOpen = false;   // 736차: 상세를 여는 중(짧게만 물음)
    private static function spaceHit(bool $tv, string $title, string $year, bool &$err): ?array {
        $deep = !self::$spOpen;
        $sp = self::spaceSplits($title, $deep);
        if (!$sp) return null;
        $mk = md5('ws|' . $title . '|' . (int)$tv . '|' . $year);
        $mm = self::storeGet('anq_0', $mk);
        if (is_array($mm) && array_key_exists('x', $mm) && time() - (int)($mm['t'] ?? 0) < self::MISS_TTL && (is_array($mm['x']) || !$deep || !empty($mm['dp']))) return is_array($mm['x']) ? $mm['x'] : null;
        $hit = null;
        foreach ($sp as $q) {
            $r = self::tmdbGet('/search/' . ($tv ? 'tv' : 'movie'), ['query' => $q, 'language' => 'ko-KR', 'include_adult' => 'false'], $err);
            if ($err) return null;
            $same = array_values(array_filter((array)($r['results'] ?? []), function ($x) use ($title, $tv, $year) { return is_array($x) && is_numeric($x['id'] ?? null) && self::sameName($x, $title, $tv) && (!preg_match('/^\d{4}$/', $year) || self::yearDist($x, $tv, $year) <= 1); }));
            if ($same) { $hit = self::bestHit($same, $title, $tv, preg_match('/^\d{4}$/', $year) ? $year : ''); break; }
        }
        self::storePut('anq_0', $mk, ['t' => time(), 'x' => is_array($hit) ? $hit : 0, 'dp' => $deep ? 1 : 0]);
        return is_array($hit) ? $hit : null;
    }
    const STUDIO_RE = "/^(?:marvel[ ]+studios(?:'?s)?|marvel'?s|walt[ ]+disney(?:[ ]+pictures)?(?:'?s)?|disney[ ]+pixar(?:'?s)?|disney'?s|pixar'?s|dreamworks(?:[ ]+animation)?(?:'?s)?|lucasfilm(?:'?s)?)[ ]+(\\S+[ ]+\\S.*)$/iu";   // ★ (2026-12-12 21:51, 559차) 앞에 붙은 제작사 이름(tmdbQueries 가 뗀 검색어를 더함)
    /** ★ (2026-12-12 21:51, 559차 펜닐 제보·화면 'Marvel.Studios.Guardians.of.the.Galaxy.2014… — 인터넷 정보 없음') 제작사 이름이 앞에 붙은 이름의 옛 '못 찾음' 기록 — 한 번만 바로 다시 물음(sp 표시, 하루를 기다리지 않음) */
    private static function studioMiss(array $it, $rec): bool {
        return is_array($rec) && empty($rec['ok']) && empty($rec['err']) && empty($rec['sp']) && empty($it['is_series']) && (bool)preg_match(self::STUDIO_RE, (string)($it['title'] ?? ''));
    }
    /** ★ (2026-12-13 12:59, 577차 펜닐 제보·화면 '상세·목록 제목 표시가 아직도 개선 필요') 날짜·달 폴더('7月'·'2006')에 파일 하나라 제목이 폴더 이름이던 작품(MediaLibrary 가 ndt 표시)의 옛 TMDB 기록 — 새 제목으로 한 번 다시 물음(nd 표시). 직접 고른 작품은 그대로 */
    private static function dirMiss(array $lib, array $it, $rec): bool {
        if (!empty($it['njt']) && is_array($rec) && !empty($rec['ok']) && empty($rec['err']) && empty($rec['pin']) && MediaLibrary::netPin((int)$lib['id'], (string)($it['key'] ?? '')) <= 0) return true;   // ★ (2026-12-13 13:18, 578차 펜닐 요청 '줄인 제목으로 연결도 되는 문제') 제목 같지 않아 파일 이름 그대로 보이는 항목(njt)에 붙어 있던 옛 연결 — 한 번 다시(검색 없이 '못 쓰는 이름'으로 끝남)
        return !empty($it['ndt']) && is_array($rec) && empty($rec['nd']) && empty($rec['err']) && empty($rec['pin']) && MediaLibrary::netPin((int)$lib['id'], (string)($it['key'] ?? '')) <= 0;
    }
    /** ★ (2026-12-12 14:05, 552차 펜닐 제보·화면 '파일명이 06.ts 인데 연결이 잘못되어 있네 — TMDB 영화 06(1994)') 숫자 이름 회차의 작품 이름 — 그 폴더 이름(앞의 '(노모)'·'[완결]' 같은 짧은 표시는 뗌) */
    public static function epnDir(array $it): string {
        if (empty($it['epn'])) return '';
        $p = str_replace('\\', '/', (string)($it['path'] ?? ''));
        $i = strrpos($p, '/');
        if ($i === false) return '';
        $b = basename(substr($p, 0, $i));
        $b2 = trim((string)preg_replace('/^(?:\s*[\(\[【][^\)\]】]{1,12}[\)\]】])+\s*/u', '', $b));
        return $b2 !== '' ? $b2 : $b;
    }
    /** 회차 파일의 시리즈 이름(TV 라이브러리가 라이브러리 맨 위 파일을 묶는 방식과 같게 — 회차 표시부터 뒤를 뗌) */
    public static function epTitle(array $it): string {
        $b = (string)preg_replace('/\.[A-Za-z0-9]{1,5}$/', '', basename(str_replace('\\', '/', (string)($it['path'] ?? ''))));
        if (!empty($it['epn'])) $b = self::epnDir($it);   // ★ (2026-12-12 14:05, 552차 펜닐 제보·화면 '파일명이 06.ts 인데 연결이 잘못되어 있네 — TMDB 영화 06(1994)')
        if (!empty($it['epp'])) $b = (string)preg_replace('/[ ._-]+part[ ._-]?\d{1,2}(?![0-9]).*$/i', '', $b);
        elseif (!empty($it['ept']) && empty($it['epn']) && MediaLibrary::parseEpisode($b)[1] <= 0 && (int)($it['epo'] ?? 0) > 0) $b = rtrim(substr($b, 0, (int)$it['epo']), " \t._-~");   // ★ (2026-12-12 22:42, 561차) 형제 파일로 찾은 회차 — 숫자 앞까지('…주웠다.-1 UC화' → '…주웠다')   // ★ (2026-12-12 21:51, 559차) 'Band.of.Brothers.2001.Part.1.Currahee…' → 'Band.of.Brothers.2001'
        if (preg_match('/^\s*\[[^\]]+\]/u', $b)) $b = (string)preg_replace('/\s-\s\d{1,4}(?:v\d)?(?=$|[\s\[\(]).*$/u', '', $b);
        $b = (string)preg_replace('/[ ._-]*(s\d{1,2}[ ._-]?x?[ ._-]?e\d{1,4}|\d{1,2}[x×]\d{1,3}|(?<![A-Za-z])e\d{1,4}|(?<![a-z])ep\.?[ ._-]?\d{1,4}(?![0-9])|[#＃]\s?\d{1,3}(?![0-9])|(?:前|中|後)編|제?\s*(?<![0-9])\d{1,4}\s*(?:[Ss][Pp]\s*)?[화회]|(?:[ée]pisode|episodio|epis[oó]dio|folge|cap[ií]tulo|aflevering|episodul|b[oö]l[uü]m)[ ._-]?\d|第\s*\d+\s*[話话集]).*$/iu', '', $b);   // ★ (2026-12-12 14:30, 554차 펜닐 요청 '연결이 파일 이름·폴더 이름·광고 파일·의미 없는 파일(단순 숫자 등)·한/영/일 이름 — 연결이 되게 또는 안 되게 잘 돼야') 4자리 회차   // ★ (2026-12-13 01:59, 568차 'Euphoria Ep.1'·'#1'·'前編' — 시리즈 이름에 회차가 남아 묶이지 않던 것)   // ★ (2026-12-19 10:25, 674차 펜닐 제보·화면 '아마기 브릴리언트 파크 BD-14SP화') '14SP화' 도 회차 꼬리로 뗌(SP = 특별편)   // ★ (2026-12-19 11:29, 676차 펜닐 화면 '기동전사 건담 유니콘 RE:0096 — 자동 연결 안 됨') 'RE0096' 의 'E0096' 을 회차 표기로 떼어 시리즈 이름이 'Mobile Suit Gundam Unicorn R'(검색어도) — 앞이 알파벳이면 회차 표기 아님
        $t = trim((string)MediaLibrary::parseName($b)[0], " \t-_.([");
        $t = trim((string)preg_replace('/\s*[\(\[]\s*(?:bd|bluray|web|dvd|tv|uncut|uncensored|ver|version|\d{3,4}p|[\s.]|무삭제판?|감독판|확장판)+\s*(?:[\)\]]|$)/iu', ' ', $t));   // '( BD.ver )' 같은 판 표시 괄호
        $t2 = trim((string)preg_replace('/[\s._-]+(?:\d{1,2}\s*기|시즌\s*\d{1,2}|season\s*\d{1,2}|s\d{1,2}|\d{1,2}(?:st|nd|rd|th)\s+season)$/iu', '', $t));   // TMDB 는 시즌이 한 작품 안 — '진격의 거인 3기' → '진격의 거인'
        if ($t2 !== '') $t = $t2;
        // ★ (2026-12-25 23:54, 739차 펜닐 요청 '제목 표시·묶음·상세·정보 고치기 연결 — 더 수정할 만한 게 있는가') 회차 표시 앞에 방송 날짜가 있는 이름('무한도전 20050423 제1회') — 날짜가 시리즈 이름에 남아 회차마다 다른 시리즈(안 묶임)이고 TMDB 도 못 찾았음(재현). 끝의 여덟·여섯 자리 날짜만 뗌
        $t2 = trim((string)preg_replace('/[\s._-]+(?:(?:19|20)\d{2}|\d{2})(?:0[1-9]|1[0-2])(?:0[1-9]|[12]\d|3[01])$/u', '', $t));
        if ($t2 !== '') $t = $t2;
        return $t !== '' ? $t : (string)($it['title'] ?? '');
    }
    /** 회차 파일인데 받아 둔 TMDB 가 영화면(550차 전 규칙) — 다시 찾을 것. 직접 고른 작품은 그대로 */
    private static function epWrong(array $lib, array $it, $rec): bool {
        if (!empty($it['epn']) && is_array($rec) && empty($rec['err']) && empty($rec['en']) && (string)($lib['type'] ?? '') === 'movie' && MediaLibrary::netPin((int)$lib['id'], (string)($it['key'] ?? '')) <= 0) return true;   // ★ (2026-12-12 14:05, 552차 펜닐 제보·화면 '파일명이 06.ts 인데 연결이 잘못되어 있네') 숫자 이름 회차의 옛 기록(숫자로 찾음 — 받은 것·못 찾은 것 모두)은 폴더 이름으로 한 번 다시
        if (!is_array($rec) || empty($rec['ok']) || !empty($rec['err']) || (string)($lib['type'] ?? '') !== 'movie' || !self::epFile($it)) return false;
        if (MediaLibrary::netPin((int)$lib['id'], (string)($it['key'] ?? '')) > 0) return false;
        $full = self::fullRec('tmdb', (int)$lib['id'], (string)($it['key'] ?? ''), $rec);
        return (string)($full['d']['tmdb_type'] ?? 'movie') !== 'tv';
    }
    public static function hasInfo(array $lib, string $key): bool {
        if (!self::$anSkip && self::anLib($lib)) { $ar = self::anRec((int)$lib['id'], $key); if (is_array($ar) && !empty($ar['ok'])) return true; }   // ★ (2026-12-12 10:04, 546차 펜닐 요청 '애니도 처리 — AniList + TMDB 한국어 보충') 애니를 켠 라이브러리는 순서(애니 먼저·TMDB 먼저)대로 — 끈 라이브러리는 아래 종전 그대로
        $src = self::srcOf($lib);
        if ($src === 'mt' || $src === 'both') { $rec = self::mtRec((int)$lib['id'], $key); if (is_array($rec) && !empty($rec['ok'])) return true; if ($src === 'mt') return false; }   // ★ (2026-12-09 00:27, 490차 펜닐 요청 '인터넷 정보가 하나씩만 선택 — 복수로도')
        $rec = self::tmRec((int)$lib['id'], $key);   // ★ (2026-12-09 07:25, 500차 펜닐 요청 '파일이 수백만 개여도 문제없게') 한 항목은 그 조각만
        return is_array($rec) && !empty($rec['ok']);
    }

    /**
     * 상세 항목에 TMDB 정보 채우기 — nfo 가 있거나, 영화·TV 가 아니거나, 키가 없으면 그대로.
     * 파일 정보(포스터·팬아트)가 있으면 그것이 우선, 인터넷 그림은 없을 때만.
     */
    public static function enrich(array $lib, array $it, bool $open = false): array {   // ★ (2026-12-11 10:25, 519차 펜닐 요청 '미디어 상세정보에서 주연 배우의 다른 작품 연동·시리즈 연동이 자동으로 · 정보 고치기 시리즈 검색 · 다른 작품 항목' · 펜닐 결정: 배우 화면으로 이동·같은 시리즈/배우/제작사·레이블·같은 라이브러리만·TMDB 컬렉션은 상세를 열 때 하나씩) $open: 상세 화면이 부름(컬렉션 없는 옛 기록을 이때 한 번 다시 받음)
        if (!self::$anSkip && self::anLib($lib)) return self::anEnrich($lib, $it, $open);   // ★ (2026-12-12 10:04, 546차 펜닐 요청 '애니도 처리 — AniList + TMDB 한국어 보충') 애니를 켠 라이브러리는 순서(애니 먼저·TMDB 먼저)대로 — 끈 라이브러리는 아래 종전 그대로
        $type = (string)($lib['type'] ?? '');
        // ★ (2026-12-08 12:41, 464차 펜닐 요청) 라이브러리마다 인터넷 정보 종류 — MetaTube 면 그쪽, 끔이면 그대로
        $src = self::srcOf($lib);
        if (!empty($it['has_nfo']) || $src === 'off') return $it;
        $pin = 0;
        if ((string)($it['key'] ?? '') !== '') {   // ★ (2026-12-10 23:09, 512차 펜닐 요청 '잘못 매칭된 것들은 정보 고치기에서 초기화한다든가 뭔가 있어야')
            if (MediaLibrary::netOff((int)$lib['id'], (string)$it['key'])) return $it;   // 이 작품은 인터넷 정보 안 씀
            $pin = MediaLibrary::netPin((int)$lib['id'], (string)$it['key']);
            if ($pin > 0 && $src === 'both') $src = 'tmdb';   // TMDB 작품을 직접 고름 — MetaTube 는 건너뜀
            if (($src === 'mt' || $src === 'both') && MediaLibrary::netPinMt((int)$lib['id'], (string)$it['key']) !== '') return self::enrichMt($lib, $it);   // ★ (2026-12-12 23:18, 562차 펜닐 요청 '정보 고치기에서 다른 것(MetaTube·AniList)도 직접 바꾸게')
        }
        if ($src === 'mt') return self::enrichMt($lib, $it);
        if ($src === 'both') {   // ★ (2026-12-09 00:27, 490차 펜닐 요청 '인터넷 정보가 하나씩만 선택 — 복수로도') 품번이 있으면 MetaTube 먼저, 못 찾았거나 품번이 없으면 TMDB
            if (self::mtOn() && self::mtNum($it) !== '') { $m = self::enrichMt($lib, $it); if (!empty($m['from_mt'])) return $m; }
            if (!empty($it['nofold']) && empty($it['is_series'])) { if (self::mtOn()) self::enrichMt($lib, $it); return $it; }   // ★ (2026-12-12 00:19, 541차 펜닐 제보·화면 'DVMM-228 폴더에 18+游戏大全(996gg.cc)-七龍珠H版….mp4(광고 2MB)·hhd800.com@DVMM-228.mp4(진짜) — MetaTube 가 엉뚱한 파일(광고)에 품번 정보를 붙임, 이런 게 엄청 많을 것') 품번 폴더 안 품번 없는 파일 — TMDB 도 묻지 않음(옛 MetaTube 기록은 enrichMt 가 '품번 없음'으로 바꿈)
            if (!self::tmdbOn()) return $it;
        }
        if (!in_array($type, ['movie', 'tv'], true)) return $it;
        $libId = (int)$lib['id'];
        $key = (string)($it['key'] ?? '');
        if ($key === '') return $it;
        $c = [$key => self::tmRec($libId, $key)];   // ★ (2026-12-09 07:25, 500차 펜닐 요청 '파일이 수백만 개여도 문제없게') 한 항목은 그 조각만
        $rec = $c[$key] ?? null;
        if (self::tmdbOn() && self::requalify($lib, $it, $rec)) { $rec['qv'] = self::TMDB_QV; $rec['sv'] = self::SEL_V; $c[$key] = $rec; }   // ★ (2026-12-11 09:54, 518차 펜닐 요청 '인터넷 정보 전체 받기는 처음부터 다시 받는 건가 — 이미 받았다면 더 받을 필요가 없게 개선' · '신규 파일이 갱신되면 메타정보도 자동으로 같이 갱신') 받아 둔 것이 새 규칙에도 맞으면 다시 검색하지 않음
        $now = time();
        // 키를 지웠으면 새로 묻지 않고 받아 둔 것만 씀 — 목록(applyCached)과 같게(재현: 키 지운 뒤 목록은 '롱 무비', 상세는 'Long Movie')
        if (!self::tmdbOn()) $rec = (is_array($rec) && !empty($rec['ok'])) ? $rec : null;
        elseif (!is_array($rec) || ($now - (int)($rec['t'] ?? 0)) > self::ttlOf($rec)   // ★ (2026-12-11 09:54, 518차 펜닐 요청 '인터넷 정보 전체 받기는 처음부터 다시 받는 건가 — 이미 받았다면 더 받을 필요가 없게 개선' · '신규 파일이 갱신되면 메타정보도 자동으로 같이 갱신') 못 찾음은 횟수에 따라
            || (!empty($rec['ok']) && empty($rec['d']['img_v']) && ($now - (int)($rec['t'] ?? 0)) > self::ERR_TTL)
            || (empty($rec['err']) && (int)($rec['qv'] ?? 0) < self::TMDB_QV)
            || (!empty($rec['ok']) && empty($rec['err']) && (int)($rec['sv'] ?? 0) < self::SEL_V)   // ★ (2026-12-12 15:14, 556차 펜닐 제보·화면 '실제 파일은 숫자.mp4(…/초코커플/영상/9.mp4)인데 TMDB TV 영상연에는 손대지 마!(2020)로 연결')
            || self::spaceMiss($lib, $it, $rec, $open)   // 734차 붙여 쓴 한글 제목의 옛 못 찾음 — 한 번
            || self::studioMiss($it, $rec)   // ★ (2026-12-12 21:51, 559차) 제작사 이름이 앞에 붙은 이름의 옛 못 찾음 — 한 번
            || self::dirMiss($lib, $it, $rec)   // ★ (2026-12-13 12:59, 577차 펜닐 제보·화면 '상세·목록 제목 표시가 아직도 개선 필요') 날짜 폴더 이름으로 찾았던 옛 기록 — 한 번
            || self::epWrong($lib, $it, $rec)) {   // ★ (2026-12-12 12:43, 550차 펜닐 제보·화면 '파일이랑 연결이랑 안 맞아 — 25살의 여고생 ( BD.ver ) 12화.ts 가 TMDB 영화 여배우 노출 오디션: 삼순위(2021)로') 회차 파일에 영화가 붙은 옛 기록   // ★ (2026-12-09 01:22, 497차 펜닐 제보 '노바디 Nobody,2020 을 노바디 웍스(Nobody Walks)로 잘못 연결') 받은 기록도 옛 판이면   // ★ (2026-12-08 23:12, 484차 펜닐 요청) 스틸컷 없이 받아 둔 것은 한 번 다시(실패하면 10분 뒤)
            $ep = $type === 'movie' && self::epFile($it);   // ★ (2026-12-12 12:43, 550차 펜닐 제보·화면 '파일이랑 연결이랑 안 맞아 — 25살의 여고생 ( BD.ver ) 12화.ts 가 TMDB 영화 여배우 노출 오디션: 삼순위(2021)로') 회차 파일은 TV 로, 검색어는 회차 앞까지
            $isTv = !empty($it['is_series']) || $type === 'tv' || $ep;
            self::$spOpen = $open;   // 736차
            $rec = $pin > 0 ? self::tmdbDetail(self::pinTv($libId, $key, $c[$key] ?? null, $pin, $isTv), $pin) : self::fetchTmdb($isTv, $ep ? self::epTitle($it) : (string)($it['title'] ?? ''), (string)($it['year'] ?? ''), $lib, $it);   // ★ (2026-12-10 23:09, 512차 펜닐 요청 '잘못 매칭된 것들은 정보 고치기에서 초기화한다든가 뭔가 있어야') 직접 고른 작품은 검색하지 않고 그 번호로
            $rec['t'] = $now;
            $rec = self::markMiss($rec, $c[$key] ?? null);   // ★ (2026-12-11 09:54, 518차 펜닐 요청 '인터넷 정보 전체 받기는 처음부터 다시 받는 건가 — 이미 받았다면 더 받을 필요가 없게 개선' · '신규 파일이 갱신되면 메타정보도 자동으로 같이 갱신')
            if (empty($rec['err'])) { $rec['qv'] = self::TMDB_QV; $rec['sv'] = self::SEL_V; }   // 497차: 받은 것에도 판을 적음   // ★ (2026-12-09 01:13, 495차 펜닐 제보 'TMDB 정보 갱신에서 존윅4 는 되고 나머지는 안 됨 — 파일명 개선')
            if (!empty($it['epn']) && empty($rec['err'])) $rec['en'] = 1;   // ★ (2026-12-12 14:05, 552차 펜닐 제보·화면 '파일명이 06.ts 인데 연결이 잘못되어 있네') 폴더 이름으로 찾은 기록
            if (!empty($it['ndt']) && empty($rec['err'])) $rec['nd'] = 1;   // ★ (2026-12-13 12:59, 577차 펜닐 제보·화면 '상세·목록 제목 표시가 아직도 개선 필요') 새 제목으로 물었음
            if (empty($rec['ok']) && empty($rec['err']) && preg_match(self::STUDIO_RE, (string)($it['title'] ?? ''))) $rec['sp'] = 1;   // ★ (2026-12-12 21:51, 559차) 새 검색어로 물었음 — 또 못 찾으면 종전처럼 횟수대로
            if (empty($rec['ok']) && empty($rec['err']) && self::spaceSplits($ep ? self::epTitle($it) : (string)($it['title'] ?? ''))) $rec['ws'] = $open ? 1 : 2;   // 736차(종전 1) · 734차: 띄어쓰기를 바꿔서도 물었음 — 또 못 찾으면 종전처럼 횟수대로
            if (!empty($rec['ok'])) $rec['yk'] = 1;   // ★ (2026-12-11 23:18, 538차 펜닐 제보 'Remember.2022.KOREAN… 이 같은 이름의 다른 영화(2015)로 연결') 새 규칙(같은 제목이면 파일 연도에 가까운 것)으로 찾았음 — 아래 연도 확인을 다시 하지 않음
            // ★ (2026-12-25 15:09, 735차 재검토 재현) 여기서 찾는 동안(느리면 몇 초~십여 초) 사람이 [이것으로]로 연결했으면 그 기록을 씀 — 종전엔 늦게 끝난 '못 찾음'·다른 작품이 방금 한 연결을 덮어 목록이 파일 이름으로 돌아갔음
            $pinN = MediaLibrary::netPin($libId, $key);
            if ($pinN > 0 && $pinN !== $pin) {
                unset(self::$idxMemo[self::storeFile('tmdb_' . $libId, $key)]);
                $now2 = self::tmRec($libId, $key);
                $rec = is_array($now2) && !empty($now2['ok']) ? $now2 : $rec;
            } elseif (!empty($rec['err']) && is_array($c[$key] ?? null) && !empty($c[$key]['ok'])) {
                $rec = $c[$key];   // 접속이 잠깐 안 될 때는 예전에 받은 것을 그대로 씀 — 10분 뒤 다시 묻게 시각만 당김(종전 모양이면 여는 때마다 다시 접속)
                $rec['t'] = $now - self::OK_TTL + self::ERR_TTL;
                self::putCache($libId, $key, $rec);
            } else {
                self::putCache($libId, $key, $rec);
            }
        }
        // ★ (2026-12-11 14:28, 526차 펜닐 요청 '문제없이 매칭되게 개선') 이미 받아 둔 영화도 상세를 열 때 한 번 — 상영 시간이 파일 길이와 안 맞으면(runtimeBad) 다시 찾음.
        //   더 맞는 작품을 못 찾으면 그대로 두고 rtx 표시(열 때마다 다시 찾지 않음 — 30일 뒤 다시 받을 때 또 봄). 직접 고른 작품(연결)은 건드리지 않음
        //   ★ (2026-12-11 15:10, 530차 펜닐 요청 '잘못 매칭된 표지·제목·배우·출연 작품·시리즈 등이 자동으로 갱신되었으면 — 아직도 클릭해야 갱신되는 경우가 있음 · 전체 받기를 다시 눌러야 하나')
        //   재현: 시리즈(컬렉션)·길이 확인은 상세를 열 때만 해서, [전체 받기]를 돌려도 옛 기록(519차 전 · 526차 전)은 그대로 — 남은 0 인데 시리즈 화면 1편·잘못 붙은 메이킹 영상 그대로.
        //   고침: 상세를 열 때만이 아니라 받기(전체 받기·새 파일 자동 받기)에서도 — 영화 받은 기록에 rk(길이 확인함)·cv(컬렉션 받음)가 없으면 needFetch 가 '받을 것'으로 셈
        if (self::tmdbOn() && $pin <= 0 && is_array($rec) && !empty($rec['ok']) && empty($rec['err']) && empty($rec['rtx']) && empty($rec['rtc']) && empty($rec['rk']) && $type === 'movie' && empty($it['is_series']) && !self::epFile($it)) {   // ★ (2026-12-11 15:10, 530차 펜닐 요청 '잘못 매칭된 표지·제목·배우·출연 작품·시리즈 등이 자동으로 갱신되었으면 — 아직도 클릭해야 갱신되는 경우가 있음 · 전체 받기를 다시 눌러야 하나') $open 만 → rk 없으면 늘   // ★ (2026-12-11 14:55, 528차 재점검 재현 — 진짜 짧은 영상(5분 메이킹 영상 파일)은 상세를 열 때마다 파일 길이를 다시 읽었음(ffprobe 3번 열면 3번)) rtc 면 건너뜀
            $fr0 = self::fullRec('tmdb', $libId, $key, $rec);
            $d0 = is_array($fr0['d'] ?? null) ? $fr0['d'] : [];
            if ($d0 && self::runtimeBad($lib, $it, $d0)) {
                $nr = self::fetchTmdb(false, (string)($it['title'] ?? ''), (string)($it['year'] ?? ''), $lib, $it);
                if (!empty($nr['ok']) && (int)($nr['d']['tmdb_id'] ?? 0) !== (int)($d0['tmdb_id'] ?? 0)) {
                    $nr['t'] = $now; $nr['qv'] = self::TMDB_QV; $nr['sv'] = self::SEL_V;
                    self::putCache($libId, $key, $nr);
                    self::log('상영 시간이 안 맞던 연결을 바로잡음 — ' . self::cut((string)($it['title'] ?? ''), 60) . ': ' . self::cut((string)($d0['title'] ?? ''), 60) . ' → ' . self::cut((string)($nr['d']['title'] ?? ''), 60));
                    $rec = $nr;
                } elseif (empty($nr['err'])) {
                    $rec['rtx'] = 1;
                    self::putCache($libId, $key, $rec);
                }
            } elseif ($d0 && (int)($d0['runtime'] ?? 0) > 0 && (int)$d0['runtime'] <= 60) {   // ★ (2026-12-11 14:55, 528차 재점검 재현 — 진짜 짧은 영상(5분 메이킹 영상 파일)은 상세를 열 때마다 파일 길이를 다시 읽었음(ffprobe 3번 열면 3번)) 맞음 — 다음부터 안 읽음(30일 뒤 다시 받을 때 또 봄)
                $rec['rtc'] = 1;
                self::putCache($libId, $key, $rec);
            }
        }
        if (self::tmdbOn() && is_array($rec) && !empty($rec['ok']) && empty($rec['err']) && empty($rec['rk']) && $type === 'movie' && empty($it['is_series'])) { $rec['rk'] = 1; self::putCache($libId, $key, $rec); }   // ★ (2026-12-11 15:10, 530차 펜닐 요청 '잘못 매칭된 표지·제목·배우·출연 작품·시리즈 등이 자동으로 갱신되었으면 — 아직도 클릭해야 갱신되는 경우가 있음 · 전체 받기를 다시 눌러야 하나') 길이 확인함(직접 고른 작품도 — 안 그러면 늘 '받을 것'으로 셈)
        // ★ (2026-12-11 23:18, 538차 펜닐 제보 'Remember.2022.KOREAN… 이 같은 이름의 다른 영화(2015)로 연결')
        //   이미 받아 둔 영화 — 파일 이름의 연도와 붙은 작품의 개봉 연도가 2년 넘게 다르면 한 번 다시 찾음(새 규칙: 같은 제목이면 파일 연도에 가까운 것).
        //   다른 작품을 찾으면 바꾸고, 같으면 그대로 두고 yk(연도 확인함) 표시 — 다시 찾지 않음. 직접 고른 작품·파일 연도 없음·TV 는 표시만. 접속 실패면 10분 뒤(ykt)
        if (self::tmdbOn() && is_array($rec) && !empty($rec['ok']) && empty($rec['err']) && empty($rec['yk']) && $type === 'movie' && empty($it['is_series']) && !self::epFile($it)) {
            $fy = (string)($it['year'] ?? '');
            $fr1 = self::fullRec('tmdb', $libId, $key, $rec);
            $d1 = is_array($fr1['d'] ?? null) ? $fr1['d'] : [];
            $ty = (int)($d1['year'] ?? 0);
            if ($pin <= 0 && preg_match('/^\d{4}$/', $fy) && $ty > 0 && abs($ty - (int)$fy) >= 2 && (string)($it['title'] ?? '') !== '') {
                if ($now - (int)($rec['ykt'] ?? 0) > self::ERR_TTL) {
                    $nr = self::fetchTmdb(false, (string)$it['title'], $fy, $lib, $it);
                    if (!empty($nr['ok']) && (int)($nr['d']['tmdb_id'] ?? 0) !== (int)($d1['tmdb_id'] ?? 0)) {
                        $nr['t'] = $now; $nr['qv'] = self::TMDB_QV; $nr['sv'] = self::SEL_V; $nr['rk'] = 1; $nr['yk'] = 1;
                        self::putCache($libId, $key, $nr);
                        self::log('개봉 연도가 파일 연도와 안 맞던 연결을 바로잡음 — ' . self::cut((string)$it['title'], 60) . ' (' . $fy . '): ' . self::cut((string)($d1['title'] ?? ''), 60) . ' (' . $ty . ') → ' . self::cut((string)($nr['d']['title'] ?? ''), 60) . ' (' . (int)($nr['d']['year'] ?? 0) . ')');
                        $rec = $nr;
                    } elseif (!empty($nr['err'])) { $rec['ykt'] = $now; self::putCache($libId, $key, $rec); }
                    else { $rec['yk'] = 1; self::putCache($libId, $key, $rec); }
                }
            } else { $rec['yk'] = 1; self::putCache($libId, $key, $rec); }
        }
        if (($open || ($type === 'movie' && empty($it['is_series']))) && self::tmdbOn() && is_array($rec) && !empty($rec['ok']) && empty($rec['err'])) {   // ★ (2026-12-11 15:10, 530차 펜닐 요청 '잘못 매칭된 표지·제목·배우·출연 작품·시리즈 등이 자동으로 갱신되었으면 — 아직도 클릭해야 갱신되는 경우가 있음 · 전체 받기를 다시 눌러야 하나') 영화는 받기에서도(TV 는 컬렉션이 없어 종전처럼 열 때만)   // ★ (2026-12-11 10:25, 519차 펜닐 요청 '미디어 상세정보에서 주연 배우의 다른 작품 연동·시리즈 연동이 자동으로 · 정보 고치기 시리즈 검색 · 다른 작품 항목' · 펜닐 결정: 배우 화면으로 이동·같은 시리즈/배우/제작사·레이블·같은 라이브러리만·TMDB 컬렉션은 상세를 열 때 하나씩)
            $fr = self::fullRec('tmdb', $libId, $key, $rec);
            $fd = is_array($fr['d'] ?? null) ? $fr['d'] : [];
            if ((empty($fd['coll_v']) || (!empty($fd['set']) && empty($fd['set_id']))) && (int)($fd['tmdb_id'] ?? 0) > 0) {   // ★ (2026-12-11 13:47, 523차) 519~522차에 받아 컬렉션 이름만 있고 번호가 없는 것도 한 번 — collFill 주석
                $nr = self::tmdbDetail(($fd['tmdb_type'] ?? '') === 'tv', (int)$fd['tmdb_id']);
                if (!empty($nr['ok'])) { $nr['t'] = (int)($rec['t'] ?? $now); $nr['qv'] = (int)($rec['qv'] ?? self::TMDB_QV); if (isset($rec['sv'])) $nr['sv'] = (int)$rec['sv']; if (!empty($rec['rtx'])) $nr['rtx'] = 1; if (!empty($rec['rtc'])) $nr['rtc'] = 1; if (!empty($rec['rk'])) $nr['rk'] = 1; /* ★ (2026-12-11 14:28, 526차 시험 재현) 길이 확인 표시도 이어감 — 없으면 다음 열기에 또 찾음 */ if (!empty($rec['yk'])) $nr['yk'] = 1; /* ★ (2026-12-11 23:18, 538차) 연도 확인 표시도 이어감 */ self::putCache($libId, $key, $nr); $rec = $nr; }   // 다시 받을 때(30일)는 그대로
                elseif (empty($rec['cv'])) { $rec['cvt'] = $now; if (empty($nr['err'])) $rec['cv'] = 1; self::putCache($libId, $key, $rec); }   // ★ (2026-12-11 15:10, 530차 펜닐 요청 '잘못 매칭된 표지·제목·배우·출연 작품·시리즈 등이 자동으로 갱신되었으면 — 아직도 클릭해야 갱신되는 경우가 있음 · 전체 받기를 다시 눌러야 하나') 못 받음 — 접속 실패면 10분 뒤 다시(cvt), TMDB 에 없어졌으면 그만(cv) · 받기가 같은 작품을 끝없이 되풀이하지 않게
            } elseif (empty($rec['cv']) && (int)($fd['tmdb_id'] ?? 0) <= 0) { $rec['cv'] = 1; self::putCache($libId, $key, $rec); }   // 작품 번호를 모름(자세한 정보 파일 없음 등) — 컬렉션을 물을 수 없으니 그만
            elseif (empty($rec['cv']) && !empty($fd['coll_v'])) { $rec['cv'] = 1; self::putCache($libId, $key, $rec); }   // 컬렉션은 받아 뒀는데 색인 표시만 없음
        }
        $rec = self::fullRec('tmdb', $libId, $key, $rec);   // ★ (2026-12-09 01:50, 499차 펜닐 요청 '파일이 수만 개인데 언제 될지 모르겠네 — 개선 필요') 자세한 정보는 작품 파일
        if (empty($rec['ok']) || !is_array($rec['d'] ?? null)) return $it;
        $d = $rec['d'];
        $it['file_title'] = (string)($it['title'] ?? '');
        foreach (['title', 'original_title', 'plot', 'genres', 'runtime', 'rating', 'directors', 'cast', 'tmdb_id', 'tmdb_type'] as $k) {
            if (isset($d[$k]) && $d[$k] !== '' && $d[$k] !== []) $it[$k] = $d[$k];
        }
        if (empty($it['year']) && !empty($d['year'])) $it['year'] = $d['year'];
        if (empty($it['set']) && !empty($d['set'])) $it['set'] = (string)$d['set'];   // ★ (2026-12-11 10:25, 519차 펜닐 요청 '미디어 상세정보에서 주연 배우의 다른 작품 연동·시리즈 연동이 자동으로 · 정보 고치기 시리즈 검색 · 다른 작품 항목' · 펜닐 결정: 배우 화면으로 이동·같은 시리즈/배우/제작사·레이블·같은 라이브러리만·TMDB 컬렉션은 상세를 열 때 하나씩) TMDB 컬렉션
        if (!empty($d['cast'])) $it['actors'] = array_column($d['cast'], 'name');
        if (empty($it['poster']) && !empty($d['tposter'])) $it['tposter'] = $d['tposter'];
        if (empty($it['fanart']) && !empty($d['tbackdrop'])) $it['tbackdrop'] = $d['tbackdrop'];
        if (empty($it['stills']) && !empty($d['tstills'])) $it['tstills'] = $d['tstills'];   // ★ (2026-12-08 23:12, 484차 펜닐 요청) 내 폴더 스틸컷이 있으면 그것이 먼저
        $it = self::faFill($it, self::faEnsure($lib, $key, $d, $open));   // ★ (2026-12-16 17:49, 631차) Fanart.tv(보조) — 제목 로고 + 빈 배경·포스터만 채움(상세를 열 때만 바깥에 물음)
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
        self::sslSeen($cerr);   // ★ (2026-12-18 10:40, 653차 펜닐 요청 'cacert.pem — 서버 환경에 따라 자동으로 알려 주기') 인증서 확인 실패면 관리 창에 경고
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
    /** ★ (2026-12-12 15:32, 557차 펜닐 요청 '알아서 문제없이 안전하게 개선' — 553·556차 숫자 이름 회차 재현(폴더 이름 '영상' → 영상연에는 손대지 마!)의 같은 종류 막기) 결과의 제목·원제가 검색어와 같은지(띄어쓰기·기호·대소문자 빼고) */
    private static function sameName(array $x, string $q, bool $tv): bool {
        $n = function ($s) { return (string)preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower((string)$s, 'UTF-8')); };
        $nq = $n($q);
        return $nq !== '' && ($n($x[$tv ? 'name' : 'title'] ?? '') === $nq || $n($x[$tv ? 'original_name' : 'original_title'] ?? '') === $nq);
    }
    private static function bestHit(array $res, string $q, bool $tv, string $year = '') {
        $n = function ($s) { return (string)preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower((string)$s, 'UTF-8')); };
        $nq = $n($q);
        // ★ (2026-12-10 23:07, 512차 펜닐 제보 '파일 이름과 매칭이 잘못된 것들이 많음 — AndreaV - ILuvHJ 1·MeganD - BL → Come See Me in the Good Light, 1 3 → 1 더하기 3, 1 10 → 1:10' · 'like 도 해야 해소된 것도 있어서')
        //   이름이 숫자뿐이면('1 3'·'1 10') 기호까지 같은 제목만 — 종전엔 기호를 빼고 비교해 '1 10' = '1:10'(110), 같은 것이 없으면 첫 결과('1 더하기 3')를 그대로 씀.
        //   '1917'·'300' 같은 숫자 제목은 그대로 찾음(띄어쓰기만 빼고 같음)
        $raw = function ($s) { return (string)preg_replace('/\s+/u', '', mb_strtolower((string)$s, 'UTF-8')); };
        $digits = $nq !== '' && preg_match('/^\d+$/', $nq);
        // ★ (2026-12-11 23:18, 538차 펜닐 제보·화면 'Remember.2022.KOREAN.1080p.WEBRip… 은 한국 영화 리멤버(2022)인데 같은 이름의 살인자의 기억: 복수(Remember, 2015)로 연결 — 같은 이름이 많으니 연결을 골라 바꾸는 기능 등 개선')
        //   재현: TMDB 는 연도로 찾아도 '그해 어느 나라에서든 개봉한' 작품을 다 줌 — 'Remember' + 2022 → 에고이안 Remember(2015, 한국 재개봉 2022)가 먼저, 한국 리멤버(2022)가 다음.
        //   제목이 같은 첫 결과를 바로 써서 2015년 작품이 붙음. 고침: 연도로 찾았으면 제목이 같은 결과들 가운데 **개봉 연도가 파일 연도에 가장 가까운 것**(같으면 TMDB 순서).
        //   연도가 없거나 제목이 같은 것이 하나면 종전과 같음
        $same = [];
        foreach (array_slice($res, 0, 20) as $x) {
            if (!is_array($x) || !isset($x['id'])) continue;
            foreach ([$tv ? 'name' : 'title', $tv ? 'original_name' : 'original_title'] as $f) {
                if ($digits ? $raw($x[$f] ?? '') === $raw($q) : ($nq !== '' && $n($x[$f] ?? '') === $nq)) { if ($year === '') return $x; $same[] = $x; break; }
            }
        }
        if ($same) {
            $best = null; $bd = PHP_INT_MAX;
            foreach ($same as $x) {
                $d = (string)($x[$tv ? 'first_air_date' : 'release_date'] ?? '');
                $dist = preg_match('/^(\d{4})/', $d, $m) ? abs((int)$m[1] - (int)$year) : 9999;
                if ($dist < $bd) { $bd = $dist; $best = $x; }
            }
            return $best;
        }
        if ($digits || mb_strlen($nq, 'UTF-8') < 2) return null;
        // 같은 제목이 없으면(like) 위 5개 가운데 검색어와 닮은 첫 결과만 — 종전엔 첫 결과를 그대로 써서 'AndreaV - ILuvHJ 1' 처럼 제목이 아닌 이름에
        //   TMDB 가 비슷한 글자로 준 엉뚱한 작품이 붙음. 닮음 = 검색어 글자(두 글자씩)의 60% 이상이 제목에 있거나 두 제목이 절반 이상 같음(연도로 찾았으면 40%·34%)
        //   ★ (2026-12-09 01:22, 497차 펜닐 제보 '노바디 Nobody,2020 을 노바디 웍스(Nobody Walks)로 잘못 연결') 연도로 찾은 것이면 개봉 연도가 파일 연도와 1년 안인 것만(종전 첫 결과에만 하던 검사를 같이)
        //   ★ (2026-12-11 07:47, 515차 펜닐 요청 'MeganD - BL.mov 는 TMDB/MetaTube 둘 다 없는 일반 동영상 파일 이름 — 연결 규칙을 구글링·깃허브 등 확인해서 개선·교정')
        //   영문 이름(한글·한자·가나 없음)은 글자 닮음 대신 단어 단위 — 글자 닮음은 'MeganD'→'Megan Leavey'·'AndreaV'→'Andrea'·'video'→'Videodrome' 처럼 이름 한 글자 차이를 통과시켰음.
        //   젤리핀(TmdbUtils.FindBestMatch)처럼 같은 단어(맨 앞 The·A·An 은 뺌) 또는 단어 단위 앞부분('Harry Potter' → 'Harry Potter and the …')만, 연도가 없으면 앞부분은 2단어 이상.
        //   끝 번호('John Wick 4')는 그 번호가 제목에 있는 작품(4·IV)으로 — 1 이나 번호 없음은 첫 편. 연도로 찾았으면 검색어 단어가 모두 제목에 있는 것
        $latin = !preg_match('/[\p{Hangul}\p{Han}\p{Hiragana}\p{Katakana}]/u', $q) && preg_match('/[A-Za-z]/', $q);
        $qw = self::titleWords($q);
        $idx = (count($qw) >= 2 && preg_match('/^\d{1,2}$/', (string)end($qw))) ? (string)(int)end($qw) : '';
        $core = $idx !== '' ? array_slice($qw, 0, -1) : $qw;
        $roman = ['2' => 'ii', '3' => 'iii', '4' => 'iv', '5' => 'v', '6' => 'vi', '7' => 'vii', '8' => 'viii', '9' => 'ix', '10' => 'x'];
        foreach (array_slice($res, 0, 5) as $x) {
            if (!is_array($x) || !isset($x['id'])) continue;
            if ($year !== '') {
                $d = (string)($x[$tv ? 'first_air_date' : 'release_date'] ?? '');
                if (!preg_match('/^(\d{4})/', $d, $m) || abs((int)$m[1] - (int)$year) > 1) continue;
            }
            $ok = false;
            foreach ([$tv ? 'name' : 'title', $tv ? 'original_name' : 'original_title'] as $f) {
                if ($latin) {
                    $tw = self::titleWords((string)($x[$f] ?? ''));
                    if (!$tw || !$core) continue;
                    $numOk = $idx === '' || $idx === '1' || in_array($idx, $tw, true) || (isset($roman[$idx]) && in_array($roman[$idx], $tw, true));
                    if ($tw === $qw || ($tw === $core && ($idx === '' || $idx === '1')) || ($idx !== '' && isset($roman[$idx]) && $tw === array_merge($core, [$roman[$idx]]))) $ok = true;   // 같은 단어(끝 번호는 로마 숫자도 — ★ (2026-12-11 08:17, 516차 재점검 재현) 'Saw 3' = 'Saw III', 515차엔 앞 단어가 하나라 못 찾음)
                    elseif ($year !== '') $ok = !array_diff($core, $tw);   // 연도로 찾음 — 검색어 단어가 모두 제목에
                    else $ok = count($core) >= 2 && array_slice($tw, 0, count($core)) === $core && $numOk;   // 연도 없음 — 단어 단위 앞부분(2단어 이상)
                } else {
                    [$cov, $dice] = self::titleSim($q, (string)($x[$f] ?? ''));
                    $ok = (mb_strlen($nq, 'UTF-8') >= 4 && $cov >= ($year !== '' ? 0.4 : 0.6)) || $dice >= ($year !== '' ? 0.34 : 0.5);   // ★ (2026-12-12 15:14, 556차 펜닐 제보·화면 '실제 파일은 숫자.mp4(…/초코커플/영상/9.mp4)인데 TMDB TV 영상연에는 손대지 마!(2020)로 연결') 재현: 검색어 '영상'(두 글자씩 1쌍)이 '영상연에는 손대지 마!' 앞부분과 겹쳐 100% — 3글자 이하는 두 제목이 충분히 같을 때만(영문 '2단어 이상'과 같은 뜻)
                }
                if ($ok) break;
            }
            if ($ok) return $x;
        }
        return null;
    }
    /** ★ (2026-12-11 23:43, 539차 시험 재현 — 'Remember' 가 든 다른 작품이 첫 쪽 20개를 다 채우면(실제 TMDB [연결] 화면처럼) 맞는 작품이 둘째 쪽에 있어 못 보고 'Remember Me, Mommy?'·연결 없음이 됨)
     *  제목이 검색어와 같은 결과(bestHit 첫 단계와 같은 비교) 가운데 연도가 가장 가까운 것 — 없으면 null */
    private static function exactBest(array $res, string $q, bool $tv, string $year) {
        $n = function ($s) { return (string)preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower((string)$s, 'UTF-8')); };
        $raw = function ($s) { return (string)preg_replace('/\s+/u', '', mb_strtolower((string)$s, 'UTF-8')); };
        $nq = $n($q);
        $digits = $nq !== '' && preg_match('/^\d+$/', $nq);
        $best = null; $bd = PHP_INT_MAX;
        foreach ($res as $x) {
            if (!is_array($x) || !isset($x['id'])) continue;
            foreach ([$tv ? 'name' : 'title', $tv ? 'original_name' : 'original_title'] as $f) {
                if ($digits ? $raw($x[$f] ?? '') === $raw($q) : ($nq !== '' && $n($x[$f] ?? '') === $nq)) {
                    if ($year === '') return $x;
                    $dist = self::yearDist($x, $tv, $year);
                    if ($dist < $bd) { $bd = $dist; $best = $x; }
                    break;
                }
            }
        }
        return $best;
    }
    private static function yearDist(array $x, bool $tv, string $year): int {
        return preg_match('/^(\d{4})/', (string)($x[$tv ? 'first_air_date' : 'release_date'] ?? ''), $m) ? abs((int)$m[1] - (int)$year) : 9999;
    }
    /** ★ (2026-12-11 07:47, 515차 펜닐 요청 'MeganD - BL.mov 는 TMDB/MetaTube 둘 다 없는 일반 동영상 파일 이름 — 연결 규칙을 구글링·깃허브 등 확인해서 개선·교정') 제목 단어(소문자, 따옴표 뺌, 맨 앞 The·A·An 뺌) */
    public static function titleWords(string $s): array {
        $s = mb_strtolower(str_replace(["'", '’', '`'], '', $s), 'UTF-8');
        //   악센트는 뺌('Amélie' = 'Amelie' — 파일 이름엔 보통 악센트가 없음)
        if (class_exists('Normalizer')) { $nf = \Normalizer::normalize($s, \Normalizer::FORM_D); if (is_string($nf)) $s = (string)preg_replace('/\p{Mn}+/u', '', $nf); }
        else $s = strtr($s, ['à' => 'a', 'á' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'å' => 'a', 'ç' => 'c', 'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e', 'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i',
                             'ñ' => 'n', 'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o', 'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'u', 'ý' => 'y', 'ÿ' => 'y']);
        $w = preg_split('/[^\p{L}\p{N}]+/u', $s, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (count($w) > 1 && in_array($w[0], ['the', 'a', 'an'], true)) array_shift($w);
        return array_values($w);
    }
    /** ★ (2026-12-11 07:47, 515차 펜닐 요청 'MeganD - BL.mov 는 TMDB/MetaTube 둘 다 없는 일반 동영상 파일 이름 — 연결 규칙을 구글링·깃허브 등 확인해서 개선·교정')
     *  카메라·휴대폰·화면 녹화 프로그램이 붙이는 이름(영화 제목이 아님) — TMDB 에 묻지 않음. FileBot 엄격 모드처럼 '맞는 작품을 장담할 수 없는 이름은 건너뜀' */
    public static function junkName(string $t): bool {
        $s = trim((string)preg_replace('/[\s._-]+/u', ' ', mb_strtolower($t, 'UTF-8')));
        if ($s === '') return true;
        if (preg_match('/^(?:img|vid|mov|mvi|dsc[fn]?|gopr|g[hx]\d{2}|dji|pxl|cimg|rpreplay|kakaotalk(?: video)?|whatsapp video|video|녹화|동영상|영상|비디오)\s?\d/u', $s)) return true;   // ★ (2026-12-12 14:30, 554차) '영상1'·'비디오2' 도(재현: TMDB·AniList 에 '영상1' 을 물음)   // IMG_1234·VID_20231201·GOPR0001·KakaoTalk_2023…
        if (preg_match('/^(?:screen ?recording|screencast|화면 ?녹화(?: 중)?|녹화(?: 중)?|새 ?동영상|동영상|video|untitled|제목 ?없음)$/u', $s)) return true;   // 'Screen Recording 2023-12-01 at …' 은 제목 'Screen Recording'·연도 2023 이 됨
        if (preg_match('/^(?:무제|test|intro|clip|final|새 ?폴더|new folder|untitled folder)(?: ?\(?\d{1,3}\)?)?$/u', $s)) return true;
        if (preg_match('/^(?:영상|비디오|영화|다운로드|videos|movies?|downloads?)$/u', $s)) return true;   // ★ (2026-12-12 15:14, 556차 펜닐 제보·화면 '실제 파일은 숫자.mp4(…/초코커플/영상/9.mp4)인데 TMDB TV 영상연에는 손대지 마!(2020)로 연결') 일반 낱말 폴더 이름(숫자 이름 회차는 폴더 이름으로 찾음)   // ★ (2026-12-12 14:30, 554차 펜닐 요청 '연결이 파일 이름·폴더 이름·광고 파일·의미 없는 파일(단순 숫자 등)·한/영/일 이름 — 연결이 되게 또는 안 되게 잘 돼야') 재현: 무제·test·intro·clip·final 파일, 파일 하나뿐인 '새 폴더 (2)'(폴더 이름)가 같은 이름의 TMDB 작품에 붙음
        if (preg_match('/^(?:screen ?recording|screencast|화면 ?녹화|녹화)(?: (?:\d+|at|오전|오후))+$/u', $s)) return true;   // ★ (2026-12-12 14:30, 554차) 날짜·시각이 붙은 화면 녹화 이름(재현: AniList 에 'Screen Recording 2023-12-01 at 10.00.00' 을 물음)
        if (preg_match('/^www [a-z0-9-]+ (?:com|net|org|cc|la|xyz|top|club|info|vip|cn|io|kr|jp)$/u', $s)) return true;   // ★ (2026-12-12 14:30, 554차) 사이트 주소만인 이름(재현: 광고 파일 '[광고] www.xxx.com' 을 TMDB·AniList 에 물음)
        // ★ (2026-12-13 13:18, 578차 펜닐 요청·화면 '딱 봐서 제목 같은 것만 줄이고, 아니면 확장자만 빼고 전부 표시 — 줄인 제목으로 연결도 되는 문제')
        //   재현: '2017-12-25 20_50_01_1_En086RgCu5uj_WBD' → 제목 '20 50 01 1 En086RgCu5uj WBD'(앞 날짜 뗌·밑줄 띄움)로 보이고 그 이름으로 TMDB·AniList 에 물음.
        //   제목이 아닌 이름: 대소문자·숫자가 섞인 10글자 넘는 무작위 낱말(영상 ID·해시 'En086RgCu5uj') · 16글자 넘는 16진수 · 글자 없이 숫자 낱말만 3개 넘음('20 50 01')
        if (preg_match('/(?<![a-z0-9])[0-9a-f]{16,}(?![a-z0-9])/', $s)) return true;
        if (preg_match_all('/(?<![A-Za-z0-9])(?=[A-Za-z0-9]*[a-z])(?=[A-Za-z0-9]*[A-Z])(?=[A-Za-z0-9]*\d)[A-Za-z0-9]{10,}(?![A-Za-z0-9])/', (string)preg_replace('/[\s._-]+/u', ' ', $t), $rw)) {
            foreach ($rw[0] as $w) if (preg_match_all('/(?<=[A-Za-z])(?=\d)|(?<=\d)(?=[A-Za-z])/', $w) >= 3) return true;   // 글자·숫자가 3번 넘게 바뀜('En086RgCu5uj') — 'CuerpoDeElite720p'·'4MovieRulz' 같은 붙여 쓴 이름은 아님
        }
        $tk = preg_split('/\s+/u', $s, -1, PREG_SPLIT_NO_EMPTY); $nd = count(array_filter($tk, function ($w) { return (bool)preg_match('/^\d+$/', $w); }));
        if ($nd >= 3 && $nd * 2 > count($tk) && !preg_match('/\p{L}{2}/u', $s)) return true;   // 글자 낱말이 없는 숫자 이름('20 50 01')만 — '08.03.09.The.Doors' 는 제목 있음
        return (bool)(preg_match('/^[\d ]+$/', $s) && preg_match('/\d{6}/', $s));   // 날짜·시각 숫자만('20231201 123456') — '1917'·'300' 같은 숫자 제목은 그대로
    }
    /** ★ (2026-12-10 23:07, 512차 펜닐 제보 '파일 이름과 매칭이 잘못된 것들이 많음 — AndreaV - ILuvHJ 1·MeganD - BL → Come See Me in the Good Light, 1 3 → 1 더하기 3, 1 10 → 1:10' · 'like 도 해야 해소된 것도 있어서') 제목 닮음 — [검색어 글자(두 글자씩)가 제목에 있는 비율, 두 제목이 같은 비율(Dice)]. 띄어쓰기·기호·대소문자는 빼고 */
    public static function titleSim(string $a, string $b): array {
        $n = function ($s) { return (string)preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower((string)$s, 'UTF-8')); };
        $x = $n($a); $y = $n($b);
        if ($x === '' || $y === '') return [0.0, 0.0];
        if ($x === $y) return [1.0, 1.0];
        $bg = function (string $s): array { $o = []; $l = mb_strlen($s, 'UTF-8'); for ($i = 0; $i < $l - 1; $i++) { $g = mb_substr($s, $i, 2, 'UTF-8'); $o[$g] = ($o[$g] ?? 0) + 1; } return $o; };
        $p = $bg($x); $q = $bg($y);
        $tp = array_sum($p); $tq = array_sum($q);
        if (!$tp || !$tq) return [0.0, 0.0];
        $c = 0;
        foreach ($p as $g => $k) if (isset($q[$g])) $c += min($k, $q[$g]);
        return [$c / $tp, 2 * $c / ($tp + $tq)];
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
        $c = (string)preg_replace("/(?<![\\p{L}\\p{N}])(eng(?:lish)?[ ._-]*subs?|kor(?:ean)?[ ._-]*subs?|subs?|subbed|dubbed|dub|extended|uncut|unrated|remastered|director'?s[ ._-]*cut|imax|fhdrip|hdrip|정식[ ]*자막|한글[ ]*자막|자막|더빙|무삭제|감독판|확장판|repack|limited|proper|internal|readnfo|nfofix|stv|director'?s?[ ._-]*cut|collector'?s?[ ._-]*edition|edition[ ._-]*collector|special[ ._-]*edition|theatrical|hfr|48fps)(?![\\p{L}\\p{N}])/iu", ' ', $c);   // ★ (2026-12-12 16:17, 558차 — guessit 영화 시험 자료로 잰 실패 유형) 판·포장 낱말(예비 검색어만 — 첫 검색은 이름 그대로 · 언어 낱말 French 등은 제목일 때가 있어 뺌)
        $c = trim((string)preg_replace('/\s+/u', ' ', str_replace(',', ' ', $c)));
        $add($c);
        $c2 = preg_match('/^(.+?)\s+-\s+/u', $c, $m) ? $m[1] : $c;
        $add($c2);
        // ★ (2026-12-09 01:01, 493차 재현) '한글 - 영어'(예: '쇼생크의 탈출 - The Shawshank Redemption')는 대시 앞 한글만 찾고 뒤 영어 제목은 묻지 않았음
        //   (대시 없이 '한글 영어'면 영어도 찾음 — 같은 이름이 대시 하나로 못 찾음). 앞이 한글·뒤가 영어(한글 없음)일 때만 뒤도 넣음 — 영어끼리('Mission Impossible - Fallout')는 종전 그대로
        if ($c2 !== $c && preg_match('/^.+?\s+-\s+(.+)$/u', $c, $m) && preg_match('/[\x{AC00}-\x{D7A3}\x{1100}-\x{11FF}\x{3130}-\x{318F}]/u', $c2) && preg_match('/[A-Za-z]/', $m[1]) && !preg_match('/[\x{AC00}-\x{D7A3}\x{1100}-\x{11FF}\x{3130}-\x{318F}]/u', $m[1])) $add($m[1]);   // ★ (2026-12-13 10:16, 570차 569차 '결정 필요'·재현) 한글 판정은 한글 글자 범위로 — \p{Hangul} 은 '・'·'。'·'「」'·'『』'·'【】'·'〜' 도 한글로 봄
        $c3 = preg_match('/^(?:0\d|\d)\s+(\S.*)$/u', $c2, $m) ? $m[1] : $c2;
        $add($c3);
        // ★ (2026-12-12 21:51, 559차 펜닐 제보·화면 'Marvel.Studios.Guardians.of.the.Galaxy.2014.IMAX… — 인터넷 정보 없음, 정보 고치기 [찾기]로는 가디언즈 오브 갤럭시가 나옴')
        //   앞에 붙은 제작사 이름('Marvel Studios'·'Disney Pixar'·'DreamWorks' …)을 뗀 검색어 — TMDB 제목엔 없음. 뒤에 2단어 이상 남을 때만, 첫 검색은 이름 그대로
        if (preg_match(self::STUDIO_RE, $c3, $m)) { $c3 = $m[1]; $add($c3); }
        $tok = preg_split('/\s+/u', $c3) ?: [];
        $first = -1;
        foreach ($tok as $i => $w) if (preg_match('/[A-Za-z]/', $w)) { $first = $i; break; }
        $main = $c3;
        if ($first > 0 && preg_match('/[\x{AC00}-\x{D7A3}\x{1100}-\x{11FF}\x{3130}-\x{318F}\x{3040}-\x{30FF}\x{31F0}-\x{31FF}\x{3400}-\x{4DBF}\x{4E00}-\x{9FFF}]/u', implode(' ', array_slice($tok, 0, $first)))) {   // ★ (2026-12-13 10:19, 570차 569차 '결정 필요'·재현) 앞 한중일 제목 + 뒤 영어 제목 — 한글·가나·한자 글자 범위로(\p{Hangul} 은 '・'·'。'·'「」' 같은 문장부호도 한글로 봐서, 일본어 제목은 문장부호가 있을 때만 우연히 나눠졌음 — 재현 '劇場版 ペンギン・ハイウェイ Penguin Highway The Movie')
            $j = $first;
            while ($j > 0 && preg_match('/^\d+$/', $tok[$j - 1]) && $j - 1 > 0 && preg_match('/[\x{AC00}-\x{D7A3}\x{1100}-\x{11FF}\x{3130}-\x{318F}\x{3040}-\x{30FF}\x{31F0}-\x{31FF}\x{3400}-\x{4DBF}\x{4E00}-\x{9FFF}]/u', implode(' ', array_slice($tok, 0, $j - 1)))) $j--;   // ★ (2026-12-13 10:19, 570차) 한중일 글자 범위로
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
        if (preg_match('/[A-Za-z]/', $main)) for ($k = count($w) - 1, $n = 0; $k >= 2 && $n < 3; $k--, $n++) { if (preg_match('/^(?:of|the|and|a|an|to|in|on|at|for|with|from|or|vs|&)$/i', (string)$w[$k - 1])) continue; $add(implode(' ', array_slice($w, 0, $k))); }   // 영문 제목만, 3단어까지(한글 제목을 줄이면 같은 해 다른 작품이 붙기 쉬움)   // ★ (2026-12-12 21:51, 559차 펜닐 제보·화면 'Band of Brothers(2001) → The Best of Ringo Starr & His All-Starr Band So Far…') 'of'·'the' 같은 낱말로 끝나게 줄인 검색어('Band of')는 묻지 않음 — 단어 두 개가 다 든 엉뚱한 작품이 붙었음
        return [array_slice($out, 0, 9), min($nFull, 9)];
    }

    /** 찾고 → 자세히(출연·감독 함께). 결과: ['ok'=>bool, 'err'=>bool, 'd'=>[...]] */
    private static function fetchTmdb(bool $tv, string $title, string $year, ?array $lib = null, ?array $it = null): array {   // ★ (2026-12-11 14:28, 526차) $lib·$it: 영화면 고른 작품의 상영 시간을 실제 파일 길이와 맞춰 봄(runtimeBad 주석)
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
        if (self::junkName($title) || ($it !== null && !empty($it['njt'])) /* ★ (2026-12-13 13:18, 578차 펜닐 요청 '줄인 제목으로 연결도 되는 문제') */ || (!$tv && !$hasYear && preg_match('/^\s*(?:\d{1,3}|0\d{3})\s*$/', $title))) return ['ok' => false, 'junk' => true, 'jv' => self::JUNK_V];   // ★ (2026-12-12 14:48, 555차 재검토 재현 — 554차 숫자 규칙이 TV·시리즈·회차 검색까지 막아 TV '24'·애니 '86' 을 못 찾음(553차는 찾음)) 영화 검색(파일 이름)만   // ★ (2026-12-12 14:30, 554차 펜닐 요청 '연결이 파일 이름·폴더 이름·광고 파일·의미 없는 파일(단순 숫자 등)·한/영/일 이름 — 연결이 되게 또는 안 되게 잘 돼야') 연도 없는 숫자만의 이름(06·12·300)은 순서 번호 — 묻지 않음(연도가 있으면 '1917.2019' 처럼 찾음)   // ★ (2026-12-11 07:47, 515차 펜닐 요청 'MeganD - BL.mov 는 TMDB/MetaTube 둘 다 없는 일반 동영상 파일 이름 — 연결 규칙을 구글링·깃허브 등 확인해서 개선·교정') 카메라·휴대폰·화면 녹화가 붙인 이름은 영화가 아님 — 묻지 않음(못 찾음)   // ★ (2026-12-11 09:54, 518차 펜닐 요청 '인터넷 정보 전체 받기는 처음부터 다시 받는 건가 — 이미 받았다면 더 받을 필요가 없게 개선' · '신규 파일이 갱신되면 메타정보도 자동으로 같이 갱신') 표시 — 30일 뒤에 다시(이름이 바뀌면 열쇠가 바뀌어 바로)
        [$qs, $nFull] = self::tmdbQueries($title);
        $tries = [];
        if ($hasYear) foreach ($qs as $qq) $tries[] = [$qq, true];
        foreach (array_slice($qs, 0, $nFull) as $qq) $tries[] = [$qq, false];
        $bad = [];   // ★ (2026-12-11 14:28, 526차) 상영 시간이 파일 길이와 안 맞아 버린 TMDB 번호
        $tries = array_slice($tries, 0, 10);
        // ★ (2026-12-13 01:18, 566차 펜닐 요청 '파일 이름이 한글·영어·일본어여도 문제없이 — 구글처럼 다른 언어로도') TMDB 는 어느 언어 제목으로 찾아도 작품을 주지만(원제·번역 제목·다른 이름),
        //   결과 제목은 요청한 언어(한국어)·원제로만 와서 비교가 안 맞았음 — 예: 'アナと雪の女王'(겨울왕국의 일본 제목)·'冰雪奇缘'(중국 제목)은 결과가 '겨울왕국'·'Frozen' 이라 못 붙임.
        //   위에서 못 찾았으면 처음 검색어를 그 글자의 언어(가나 → 일본어 · 한자만 → 중국어 다음 일본어)로 한 번 더 찾아 그 언어 제목과 비교(자세히는 종전대로 한국어). 못 찾은 것만 1~2번 더 물음
        //   글자 판정은 유니코드 범위로 — PHP 8.3(PCRE2 10.4x)의 \p{Hangul} 은 '。'·'、'·'「' 같은 동아시아 공통 문장부호도 한글로 봄(시험 재현 '君の名は。')
        $xls = preg_match('/[\x{3040}-\x{30FF}\x{31F0}-\x{31FF}]/u', $title) ? ['ja-JP'] : (preg_match('/[\x{3400}-\x{4DBF}\x{4E00}-\x{9FFF}]/u', $title) && !preg_match('/[\x{AC00}-\x{D7A3}\x{1100}-\x{11FF}\x{3130}-\x{318F}]/u', $title) ? ['zh-CN', 'ja-JP'] : []);
        if ($qs) foreach ($xls as $xl) $tries[] = [$qs[0], $hasYear, $xl];
        foreach ($tries as $tr0) {
            [$qq, $withYear] = $tr0; $tl = (string)($tr0[2] ?? '');
            //   ★ (2026-12-11 08:17, 516차 재점검 재현) 영문 검색어는 영어로 찾음 — 한국어(ko-KR)로 찾으면 결과 제목이 '기생충'·원제가 '千と千尋の神隠し' 라 'Parasite'·'Spirited Away' 가 같은 제목·단어와 맞지 않아
            //   512차부터 못 찾았음(511차까지는 첫 결과를 그대로 써서 찾았음). 고른 뒤 자세히(tmdbDetail)는 종전대로 한국어
            $q = ['query' => $qq, 'language' => $tl !== '' ? $tl : ((!preg_match('/[\p{Hangul}\p{Han}\p{Hiragana}\p{Katakana}]/u', $qq) && preg_match('/[A-Za-z]/', $qq)) ? 'en-US' : $lang), 'include_adult' => 'false'];   // ★ (2026-12-13 01:18, 566차) $tl: 위 다른 언어로 한 번 더
            $r = self::tmdbGet('/search/' . $kind, $withYear ? $q + [$yq => $year] : $q, $err);
            if ($err) return ['ok' => false, 'err' => true];
            $res = (array)($r['results'] ?? []);
            if ($bad) $res = array_values(array_filter($res, function ($x) use ($bad) { return !(is_array($x) && isset($bad[(int)($x['id'] ?? 0)])); }));   // ★ (2026-12-11 14:28, 526차) 길이가 안 맞아 버린 작품은 빼고
            // ★ (2026-12-11 23:43, 539차 시험 재현 — 'Remember' 가 든 다른 작품이 첫 쪽 20개를 다 채우면(실제 TMDB [연결] 화면처럼) 맞는 작품이 둘째 쪽에 있어 못 보고 'Remember Me, Mommy?'·연결 없음이 됨)
            //   첫 쪽에 제목이 같은 작품이 없거나(연도로 찾았으면) 연도가 2년 넘게 다른 것뿐이고 쪽이 더 있으면 3쪽까지 더 보고, 제목이 같은 작품을 찾으면 맨 앞에 넣음(고르기 규칙은 bestHit 그대로).
            //   더 보는 쪽에서 접속이 안 되면 첫 쪽만으로(종전과 같음)
            if ((int)($r['total_pages'] ?? 1) > 1) {
                $ex = self::exactBest($res, $qq, $tv, $withYear ? $year : '');
                if ($ex === null || ($withYear && self::yearDist($ex, $tv, $year) > 1)) {
                    $more = [];
                    for ($pg = 2; $pg <= min(3, (int)$r['total_pages']); $pg++) {
                        $e2 = false;
                        $rp = self::tmdbGet('/search/' . $kind, ($withYear ? $q + [$yq => $year] : $q) + ['page' => $pg], $e2);
                        if ($e2) break;
                        foreach ((array)($rp['results'] ?? []) as $x) if (is_array($x) && !isset($bad[(int)($x['id'] ?? 0)])) $more[] = $x;
                        $ex2 = self::exactBest($more, $qq, $tv, $withYear ? $year : '');
                        if ($ex2 !== null && (!$withYear || self::yearDist($ex2, $tv, $year) <= 1)) break;
                    }
                    $ex2 = $more ? self::exactBest(array_merge($ex !== null ? [$ex] : [], $more), $qq, $tv, $withYear ? $year : '') : null;
                    if ($ex2 !== null && ($ex === null || (int)$ex2['id'] !== (int)$ex['id'])) array_unshift($res, $ex2);
                }
            }
            $hit = self::bestHit($res, $qq, $tv, $withYear ? $year : '');   // ★ (2026-12-09 01:22, 497차 펜닐 제보 '노바디 Nobody,2020 을 노바디 웍스(Nobody Walks)로 잘못 연결')
            // ★ (2026-12-12 15:32, 557차 펜닐 요청 '알아서 문제없이 안전하게 개선' — 553·556차 숫자 이름 회차 재현(폴더 이름 '영상' → 영상연에는 손대지 마!)의 같은 종류 막기)
            //   숫자 이름 회차(01.ts·9.mp4 — 폴더 이름으로 찾음)는 폴더 이름이 작품 이름과 같을 때만(앞부분·비슷함으로는 안 붙임 — 폴더 이름은 작품 이름이 아닐 때가 많음)
            if (is_array($hit) && $it !== null && !empty($it['epn']) && !self::sameName($hit, $qq, $tv)) $hit = null;
            // ★ (2026-12-11 14:28, 526차 펜닐 요청 '파일 이름을 고치라는 건가 — 문제없이 매칭되게 개선') 영화는 자세히를 받아 상영 시간을 파일 길이와 맞춰 봄 —
            //   안 맞으면(5분짜리 메이킹 영상인데 파일은 2시간) 그 작품을 버리고 같은 결과의 다음 후보 → 다음 검색어('John Wick Chapter 2 Wick Vizzed' → … → 'John Wick Chapter 2')
            while (is_array($hit) && isset($hit['id']) && is_numeric($hit['id']) && !$tv && $lib !== null && $it !== null) {
                $det = self::tmdbDetail(false, (int)$hit['id']);
                if (empty($det['ok'])) return $det;
                if (!self::runtimeBad($lib, $it, (array)($det['d'] ?? []))) { $rt0 = (int)($det['d']['runtime'] ?? 0); if ($rt0 > 0 && $rt0 <= 60) $det['rtc'] = 1; return $det; }   // ★ (2026-12-11 14:55, 528차 재점검 재현 — 진짜 짧은 영상(5분 메이킹 영상 파일)은 상세를 열 때마다 파일 길이를 다시 읽었음(ffprobe 3번 열면 3번)) rtc: 길이를 맞춰 봤음
                $bad[(int)$hit['id']] = 1;
                self::log('상영 시간이 파일 길이와 안 맞아 다음 후보 — ' . self::cut((string)($it['title'] ?? ''), 60) . ' ≠ ' . self::cut((string)($det['d']['title'] ?? ''), 60) . ' (' . (int)($det['d']['runtime'] ?? 0) . '분)');
                $res = array_values(array_filter($res, function ($x) use ($bad) { return !(is_array($x) && isset($bad[(int)($x['id'] ?? 0)])); }));
                $hit = self::bestHit($res, $qq, $tv, $withYear ? $year : '');
            }
            if (is_array($hit)) break;
        }
        if (!is_array($hit)) {   // 734차: 붙여 쓴 한글 제목 — 띄어쓰기를 바꿔 한 번 더(spaceSplits 주석)
            $e4 = false;
            $hit = self::spaceHit($tv, $title, $hasYear ? $year : '', $e4);
            if ($e4) return ['ok' => false, 'err' => true];
            if (is_array($hit) && isset($bad[(int)$hit['id']])) $hit = null;
            if (is_array($hit) && !$tv && $lib !== null && $it !== null) { $det = self::tmdbDetail(false, (int)$hit['id']); return empty($det['ok']) || !self::runtimeBad($lib, $it, (array)($det['d'] ?? [])) ? $det : ['ok' => false]; }
        }
        if (!is_array($hit) || !isset($hit['id']) || !is_numeric($hit['id'])) return ['ok' => false];
        return self::tmdbDetail($tv, (int)$hit['id']);
    }
    /**
     * ★ (2026-12-11 14:28, 526차 펜닐 제보·화면 '02 John Wick Chapter 2 Wick Vizzed - Keanu Reeves 2017 Eng Subs 1080p [H264-mp4].mp4 — 이게 파일 이름인데 이걸 수정하라는 건가? 문제없이 매칭되게 개선')
     *   이름이 메이킹 영상 제목(TMDB 'John Wick Chapter 2: Wick-vizzed', 5분)인데 실제로는 본편(4.0GB·2.40:1·음성 2개)인 파일 — 이름만 보면 메이킹 영상이 맞아 붙음.
     *   TMDB 상영 시간이 짧은(60분 이하) 영화만 실제 파일 길이와 맞춰 봄: 파일이 상영 시간의 2배 이상이고 30분 넘게 길면 '안 맞음'.
     *   파일 길이를 모르면(ffprobe 없음·원격) 크기로 — 그 상영 시간이면 초당 100Mbps 를 넘는 크기(블루레이 최고도 못 미침)면 '안 맞음'.
     *   긴 작품(60분 넘음)·TV·상영 시간 모름은 보지 않음(대부분 작품은 파일을 열지 않음). 진짜 짧은 파일(메이킹 영상 파일)은 그대로 맞음
     */
    private static function runtimeBad(array $lib, array $it, array $d): bool {
        $rt = (int)($d['runtime'] ?? 0);
        if ($rt <= 0 || $rt > 60 || ($d['tmdb_type'] ?? 'movie') === 'tv' || !empty($it['is_series'])) return false;
        $sec = self::fileSecs($lib, $it);
        if ($sec > 0) { $fm = $sec / 60; return $fm >= $rt * 2 && $fm - $rt >= 30; }
        $size = (float)($it['size'] ?? 0);
        return $size > 0 && $size * 8 / ($rt * 60) > 100000000;
    }
    /** 라이브러리 작품 파일 길이(초) — 모르면 0. 한 요청 안에서는 한 번만 읽음 */
    private static function fileSecs(array $lib, array $it): int {
        static $memo = [];
        $sid = (int)($lib['storage_id'] ?? 0); $path = (string)($it['path'] ?? '');
        if ($sid <= 0 || $path === '' || !empty($it['is_series'])) return 0;
        $k = $sid . '|' . $path;
        if (!isset($memo[$k])) {
            if (count($memo) > 500) $memo = [];
            try { $memo[$k] = class_exists('FileManager') ? (new FileManager())->mediaDurationSec($sid, $path) : 0; } catch (\Throwable $e) { $memo[$k] = 0; }
        }
        return $memo[$k];
    }
    /** ★ (2026-12-10 23:09, 512차 펜닐 요청 '잘못 매칭된 것들은 정보 고치기에서 초기화한다든가 뭔가 있어야') 직접 고르기용 검색 — 위 12개(번호·제목·원제·연도·포스터). 결과: ['err'=>bool, 'list'=>[...]] */
    public static function tmdbSearchList(bool $tv, string $q, string $year): array {
        $q = trim($q);
        if ($q === '' || !self::tmdbOn()) return ['err' => false, 'list' => []];
        $err = false;
        $kind = $tv ? 'tv' : 'movie';
        $qq = ['query' => mb_substr($q, 0, 200, 'UTF-8'), 'language' => 'ko-KR', 'include_adult' => 'false'];
        $hasY = (bool)preg_match('/^\d{4}$/', $year);
        if ($hasY) $qq[$tv ? 'first_air_date_year' : 'year'] = $year;
        $r = self::tmdbGet('/search/' . $kind, $qq, $err);
        if ($err) return ['err' => true, 'list' => []];
        // ★ (2026-12-11 23:39, 539차 펜닐 제보·화면 '[연결]에서 Remember·2022 로 찾으니 Remember Me, Mommy?·Remember Yesterday·A Wedding to Remember … 만 나오고 맞는 작품이 안 보임 — TMDB 검색이 안 되는 줄 알았음, 헷갈리지 않게 개선')
        //   TMDB 는 단어가 든 작품을 인기 순으로 줘 '리멤버'(한국어 제목이라 영어 검색어와 글자가 다름)·'살인자의 기억: 복수'가 12개 밖으로 밀렸음.
        //   고침: 영문 검색어면 영어로도 한 번 더 찾아(영어 제목 'Remember' 를 알게 됨) 둘을 합치고, **제목이 검색어와 같은 작품을 맨 앞**(한국어·원제·영어 제목 가운데 하나라도),
        //   그다음 연도가 가까운 것, 그다음 TMDB 순서 · 20개까지(종전 12). 연도로 찾았는데 제목이 같은 작품이 없으면 연도 없이 한 번 더 찾아 같은 제목만 붙임(파일 연도가 틀린 경우)
        $n = function ($s) { return (string)preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower((string)$s, 'UTF-8')); };
        $nq = $n($q);
        $tk = $tv ? 'name' : 'title'; $ok_ = $tv ? 'original_name' : 'original_title'; $dk = $tv ? 'first_air_date' : 'release_date';
        $all = []; $en = []; $ord = 0;
        $take = function ($res, bool $exactOnly) use (&$all, &$ord, $n, $nq, $tk, $ok_, &$en) {
            foreach ((array)$res as $x) {
                if (!is_array($x) || !isset($x['id']) || !is_numeric($x['id'])) continue;
                $id = (int)$x['id'];
                if (isset($all[$id])) continue;
                if ($exactOnly && $n($x[$tk] ?? '') !== $nq && $n($x[$ok_] ?? '') !== $nq && $n($en[$id] ?? '') !== $nq) continue;
                $all[$id] = [$x, $ord++];
            }
        };
        $isSame = function ($x) use ($n, $nq, $tk, $ok_, &$en) { $id = (int)$x['id']; return $nq !== '' && ($n($x[$tk] ?? '') === $nq || $n($x[$ok_] ?? '') === $nq || $n($en[$id] ?? '') === $nq); };
        $hasSame = function () use (&$all, $isSame) { foreach ($all as [$x, $o]) if ($isSame($x)) return true; return false; };
        $latin = preg_match('/[A-Za-z]/', $q) && !preg_match('/[\p{Hangul}\p{Han}\p{Hiragana}\p{Katakana}]/u', $q);
        //   한 쪽(20개)씩: 한국어 결과 + (영문 검색어면) 같은 쪽의 영어 결과(영어 제목을 알게 됨). 같은 제목이 보이면 그 쪽까지, 안 보이면 3쪽까지
        //   (단어가 든 다른 작품이 많으면 맞는 작품이 뒤 쪽에 있음). 영어로만 나온 작품은 한국어 제목을 모름 — 영어 제목으로 보임
        $pages = function (array $params, bool $exactOnly, $first = null) use (&$take, &$en, $hasSame, $kind, $latin, $tk) {
            for ($pg = 1; $pg <= 3; $pg++) {
                $e2 = false;
                $rp = ($pg === 1 && $first !== null) ? $first : self::tmdbGet('/search/' . $kind, $params + ['page' => $pg], $e2);
                if ($e2) return false;
                if ($latin) {
                    $e3 = false;
                    $re = self::tmdbGet('/search/' . $kind, ['language' => 'en-US'] + $params + ['page' => $pg], $e3);
                    if (!$e3) foreach ((array)($re['results'] ?? []) as $x) if (is_array($x) && isset($x['id'])) $en[(int)$x['id']] = (string)($x[$tk] ?? '');
                }
                $take($rp['results'] ?? [], $exactOnly);
                if ($latin && isset($re) && !$e3) $take($re['results'] ?? [], $exactOnly);
                if ($hasSame() || $pg >= (int)($rp['total_pages'] ?? 1)) break;
            }
            return true;
        };
        $pages($qq, false, $r);
        if ($hasY && !$hasSame()) {   // 연도로 찾았는데 같은 제목이 없음(파일 연도가 틀린 경우) — 연도 없이 같은 제목만 붙임
            $q3 = $qq; unset($q3[$tv ? 'first_air_date_year' : 'year']);
            $pages($q3, true);
        }
        if (!$all) {   // 734차: 붙여 쓴 한글 제목 — 띄어쓰기만 다른 작품(spaceSplits 주석). 못 찾았을 때만
            $e5 = false;
            $sx = self::spaceHit($tv, $q, $hasY ? $year : '', $e5) ?? ($hasY && !$e5 ? self::spaceHit($tv, $q, '', $e5) : null);
            if ($sx) $take([$sx], true);
        }
        $rows = array_values($all);
        usort($rows, function ($a, $b) use ($isSame, $hasY, $year, $dk) {
            $sa = $isSame($a[0]) ? 0 : 1; $sb = $isSame($b[0]) ? 0 : 1;
            if ($sa !== $sb) return $sa - $sb;
            if ($hasY) {
                $ya = preg_match('/^(\d{4})/', (string)($a[0][$dk] ?? ''), $m) ? abs((int)$m[1] - (int)$year) : 9999;
                $yb = preg_match('/^(\d{4})/', (string)($b[0][$dk] ?? ''), $m) ? abs((int)$m[1] - (int)$year) : 9999;
                if ($ya !== $yb) return $ya - $yb;
            }
            return $a[1] - $b[1];
        });
        $out = [];
        foreach (array_slice($rows, 0, 20) as [$x, $o]) {
            $d = (string)($x[$dk] ?? '');
            $id = (int)$x['id'];
            $ttl = self::cut($x[$tk] ?? '', 200);
            $out[] = ['id' => $id, 'title' => $ttl, 'original_title' => self::cut($x[$ok_] ?? '', 200),
                      'year' => preg_match('/^(\d{4})/', $d, $m) ? $m[1] : '', 'poster' => self::img($x['poster_path'] ?? ''),
                      // ★ (2026-12-11 23:18, 538차 펜닐 제보·화면 'Remember.2022.KOREAN.1080p.WEBRip… 은 한국 영화 리멤버(2022)인데 같은 이름의 살인자의 기억: 복수(Remember, 2015)로 연결 — 같은 이름이 많으니 연결을 골라 바꾸는 기능 등 개선') 같은 이름끼리 가르려고 — 원래 언어(ko·en…)·줄거리 앞부분
                      'lang' => preg_match('/^[a-z]{2,3}$/', (string)($x['original_language'] ?? '')) ? (string)$x['original_language'] : '',
                      'ov' => mb_substr(trim((string)preg_replace('/\s+/u', ' ', self::cut($x['overview'] ?? '', 400))), 0, 90, 'UTF-8'),
                      'en' => (isset($en[$id]) && $n($en[$id]) !== $n($ttl) && $n($en[$id]) !== $n($x[$ok_] ?? '')) ? self::cut($en[$id], 200) : '',   // ★ (2026-12-11 23:39, 539차) 영어 제목(한국어·원제와 다를 때만)
                      'same' => $isSame($x) ? 1 : 0];   // ★ (2026-12-11 23:39, 539차) 제목이 검색어와 같음
        }
        return ['err' => false, 'list' => $out];
    }
    /** ★ (2026-12-10 23:09, 512차 펜닐 요청 '잘못 매칭된 것들은 정보 고치기에서 초기화한다든가 뭔가 있어야') 이 작품의 받아 둔 인터넷 정보(TMDB·MetaTube)를 지움 — 다음에 열거나 미리 받을 때 처음부터 다시 찾음 */
    public static function forgetRec(int $libId, string $key): void {
        if ($key === '') return;
        foreach (['tmdb', 'mt', 'an'] as $kind) { self::storePut(($kind === 'mt' ? 'mt_' : ($kind === 'an' ? 'an_' : 'tmdb_')) . $libId, $key, null); @unlink(self::detFile($kind, $libId, $key)); }   // ★ (2026-12-12 10:04, 546차) 애니 기록도
        foreach (glob(self::dataDir() . '/media_meta/left_' . $libId . '_*.json') ?: [] as $x) @unlink($x);   // 남은 편 수 기억(30초)도 버림
    }
    /** ★ (2026-12-11 07:50, 515차 펜닐 요청 '잘못 연결이 많아 건건이 정보 고치기에서 인터넷 정보 안 씀을 해야 함 — 체크·선택해서 목록에서 일괄로 처리') 여러 작품의 받아 둔 인터넷 정보를 지움(forgetRec 을 여럿에 — 남은 편 수 기억은 한 번만 버림) */
    public static function forgetMany(int $libId, array $keys): void {
        foreach ($keys as $key) {
            $key = (string)$key;
            if ($key === '') continue;
            foreach (['tmdb', 'mt', 'an'] as $kind) { self::storePut(($kind === 'mt' ? 'mt_' : ($kind === 'an' ? 'an_' : 'tmdb_')) . $libId, $key, null); @unlink(self::detFile($kind, $libId, $key)); }   // ★ (2026-12-12 10:04, 546차) 애니 기록도
        }
        foreach (glob(self::dataDir() . '/media_meta/left_' . $libId . '_*.json') ?: [] as $x) @unlink($x);
    }
    /** ★ (2026-12-25 23:54, 739차 펜닐 요청 '제목 표시·묶음·상세·정보 고치기 연결 — 더 수정할 만한 게 있는가') 고정한 작품을 다시 받을 때 영화인지 TV 인지 —
     *  재현: 묶음 회차 모두를 드라마로 연결하면 회차 번호 없는 파일('… 스페셜 메이킹')에도 드라마 번호가 고정되는데, 다시 받을 때(30일 뒤·전체 다시 받기) 파일 이름만 보고 영화로 물어
     *  같은 번호의 전혀 다른 영화로 바뀌었음(TMDB 는 영화와 TV 번호가 따로). → 받아 둔 기록이 그 번호면 그때의 종류로 */
    private static function pinTv(int $libId, string $key, $rec, int $pin, bool $isTv): bool {
        $d = is_array($rec) && !empty($rec['ok']) ? (self::fullRec('tmdb', $libId, $key, $rec)['d'] ?? null) : null;
        return is_array($d) && (int)($d['tmdb_id'] ?? 0) === $pin && in_array($d['tmdb_type'] ?? '', ['tv', 'movie'], true) ? $d['tmdb_type'] === 'tv' : $isTv;
    }
    /** ★ (2026-12-25 23:54, 739차 펜닐 요청 '제목 표시·묶음·상세·정보 고치기 연결 — 더 수정할 만한 게 있는가') MetaTube·AniList 도 735차(TMDB)와 같게 — 뒤에서 찾는 동안(몇 초~수십 초) 사람이 [이것으로]로 연결했으면 늦게 끝난 결과로 덮지 않음.
     *  재현: 찾는 4초 사이에 연결 → 끝나면 목록이 파일 이름으로 돌아감(상세를 열어야 다시 보임). $pin0: 찾기 시작할 때의 고정. 결과: 쓸 기록 */
    private static function putLate(string $kind, int $libId, string $key, array $rec, $pin0): array {
        $pn = $kind === 'an' ? MediaLibrary::netPinAn($libId, $key) : MediaLibrary::netPinMt($libId, $key);
        if ($pn && $pn !== $pin0) {
            unset(self::$idxMemo[self::storeFile($kind . '_' . $libId, $key)]);
            $now = self::storeGet($kind . '_' . $libId, $key);
            if (is_array($now) && !empty($now['ok'])) return $now;
        }
        self::putRec($kind, $libId, $key, $rec);
        return $rec;
    }
    /** 이 작품을 TMDB 작품 번호로 받아 저장(직접 고름) — 결과: ['ok'=>bool,'err'=>bool] */
    public static function pinTmdb(array $lib, string $key, bool $tv, int $id): array {
        $rec = self::tmdbDetail($tv, $id);
        if (empty($rec['ok'])) return $rec;
        $rec['t'] = time();
        $rec['qv'] = self::TMDB_QV;
        $rec['sv'] = self::SEL_V;
        self::putCache((int)$lib['id'], $key, $rec);
        foreach (glob(self::dataDir() . '/media_meta/left_' . (int)$lib['id'] . '_*.json') ?: [] as $x) @unlink($x);
        return $rec;
    }
    /** ★ (2026-12-10 23:09, 512차 펜닐 요청 '잘못 매칭된 것들은 정보 고치기에서 초기화한다든가 뭔가 있어야') 작품 번호로 자세히(출연·감독·스틸컷) — fetchTmdb 의 뒷부분을 그대로 떼어 냄(직접 고른 작품도 같은 모양으로) */
    public static function tmdbDetail(bool $tv, int $id): array {
        if ($id <= 0) return ['ok' => false];
        $err = false;
        $lang = 'ko-KR';
        $kind = $tv ? 'tv' : 'movie';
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
        //   ★ (2026-12-11 10:25, 519차 펜닐 요청 '미디어 상세정보에서 주연 배우의 다른 작품 연동·시리즈 연동이 자동으로 · 정보 고치기 시리즈 검색 · 다른 작품 항목' · 펜닐 결정: 배우 화면으로 이동·같은 시리즈/배우/제작사·레이블·같은 라이브러리만·TMDB 컬렉션은 상세를 열 때 하나씩) 영화 컬렉션('존 윅 시리즈')을 시리즈(set)로 — coll_v 가 없는 옛 기록은 상세를 열 때 한 번 다시 받음(enrich $open)
        if (!$tv && is_array($det['belongs_to_collection'] ?? null)) { $cn = self::cut($det['belongs_to_collection']['name'] ?? '', 120); if ($cn !== '') $d['set'] = $cn; $ci = (int)($det['belongs_to_collection']['id'] ?? 0); if ($cn !== '' && $ci > 0) $d['set_id'] = $ci; }   // ★ (2026-12-11 13:47, 523차) set_id: 컬렉션 번호 — collFill 이 같은 컬렉션 작품을 한 번에 채울 때 씀
        $d['coll_v'] = 1;
        return ['ok' => true, 'd' => $d, 'cv' => 1];   // ★ (2026-12-11 10:30, 519차 시험 재현) cv: 컬렉션까지 받은 기록(색인용 — 받은 시각을 그대로 두고 컬렉션만 받은 것도 '바뀜'으로 보이게)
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
        self::storeDrop('an_' . $libId);   // ★ (2026-12-12 10:04, 546차) 애니 기록도
        self::storeDrop('fa_' . $libId);   // ★ (2026-12-16 17:49, 631차) Fanart.tv 기록도
        self::reviewDrop($libId);   // ★ (2026-12-12 15:32, 557차) 연결 점검 '확인함' 표시도
        foreach (['tmdb', 'mt', 'an'] as $kind) {   // ★ (2026-12-09 01:50, 499차 펜닐 요청 '파일이 수만 개인데 언제 될지 모르겠네 — 개선 필요') 작품별 자세한 정보 폴더도
            $dd = self::detDir($kind, $libId);
            foreach (glob($dd . '/*', GLOB_ONLYDIR) ?: [] as $sub) { foreach (glob($sub . '/*') ?: [] as $x) @unlink($x); @rmdir($sub); }
            @rmdir($dd);
        }
        @unlink(self::dataDir() . '/media_meta/fill_' . $libId . '.lock');   // ★ (2026-12-09 00:17, 488차) 미리 받기 잠금 파일도
        foreach (glob(self::dataDir() . '/media_meta/left_' . $libId . '_*.json') ?: [] as $x) @unlink($x);   // ★ (2026-12-09 07:36, 500차 펜닐 요청 '파일이 수백만 개여도 문제없게') 남은 편수 기억도
        foreach (['rel_' . $libId . '.json', 'autoq_' . $libId . '.json', 'autoq_' . $libId . '.json.lock', 'autofill_' . $libId . '.lock'] as $x) @unlink(self::dataDir() . '/media_meta/' . $x);   // ★ (2026-12-11 10:40, 520차 재점검 재현) 518차 자동 받기 줄·519차 연결 색인(배우·시리즈 이름)도 — 종전엔 라이브러리를 지워도 남았음
        @unlink(self::dataDir() . '/media_meta/coll_' . $libId . '.json');   // ★ (2026-12-11 13:47, 523차) 컬렉션 채움 기억도
    }

    /**
     * 파일·폴더 이름에서 품번 뽑기 — 못 찾으면 ''.
     *   ABP-200 · abp200 · abp00200(DMM 번호, 앞 0 은 세 자리까지 뗌) · 300MIUM-123 · FC2-PPV-1234567 · FC2PPV 1234567 · HEYZO-1234 · 123456_789 · 123456-789
     *   화질·코덱·디스크 같은 말(HD1080 · FLAC24 · CD01 · PART02 …)은 품번으로 보지 않음
     */
    public static function avNumber(string $s, bool $legacy = false): string {
        $s = str_replace(['＿', '－', '　'], ['_', '-', ' '], $s);
        // ★ (2026-12-12 00:19, 541차 펜닐 제보·화면 'DVMM-228 폴더에 18+游戏大全(996gg.cc)-七龍珠H版….mp4(광고 2MB)·hhd800.com@DVMM-228.mp4(진짜) — MetaTube 가 엉뚱한 파일(광고)에 품번 정보를 붙임, 이런 게 엄청 많을 것')
        //   재현: 'hhd800.com@DVMM-228' → 사이트 주소의 'hhd800' 을 품번 HHD-800 으로 읽어 못 찾음(511차 로그 'HHD-800 품번 안 맞음 12번'과 같음) → 진짜 파일은 정보 없음.
        //   고침: 품번을 찾기 전에 사이트 주소(글자.com·.cc·.la …)를 지움 — 'hhd800.com@DVMM-228' → DVMM-228, '(996gg.cc)' 도. $legacy=true 는 540차까지 규칙(바뀌었는지 가를 때만)
        //   ★ (2026-12-12 00:37, 543차 재검토 재현 — 'ABC-123.me'·'SSIS-001.live'·'ABP-454.tv' 처럼 품번 뒤에 주소꼴 글자가 붙으면 품번째로 지워져 못 찾았음) 지울 덩어리에 품번 모양(글자-숫자·글자_숫자)이 있으면 남김
        if (!$legacy) $s = (string)preg_replace_callback('/(?<![A-Za-z0-9])(?:[A-Za-z0-9-]+\.)+(?:com|net|org|cc|la|me|tv|xyz|top|club|today|info|vip|cn|io|co|tw|hk|jp|kr|us|to|ws|live|site|online|link|pw|biz|one|fun|icu|work|app|cloud|world|cyou|lol|mov)(?![A-Za-z0-9])/i',
            function ($m) { return preg_match('/[A-Za-z]{2,6}[-_]\d{2,5}/', $m[0]) ? $m[0] : ' '; }, $s);
        // ★ (2026-12-12 01:12, 544차 펜닐 제보·화면 '[Ohys-Raws] Ayakashi Triangle - 04 (BS11 1280x720 x264 AAC).mp4 — 애니메이션인데 BS-011(엉뚱한 작품)로 연결')
        //   재현: 괄호 속 방송국 이름 'BS11' 을 품번 BS-011 로 읽음. 고침: 괄호·대괄호 안에 화질·코덱 표시(1280x720·1080p·x264·AAC·HEVC …)가 있고 품번 모양(글자-숫자)이 없으면 그 괄호째 뺌,
        //   애니 파일 끝의 8자리 확인 값([5E2A1B3C])도 뺌. '[ABC-123] (1080p)'·'IPX-123 (H264 AAC)' 처럼 품번이 괄호 밖이나 '글자-숫자'면 그대로
        //   ★ (2026-12-12 01:36, 545차 펜닐 제보 '애니메이션 BS-011 도 상세 새로고침해도 그대로') 재현: 파일 이름으로는 품번 없음이 맞았지만 마지막 차례인 '제목'(parseName 이 만든
        //   'Ayakashi Triangle - 04 (BS11 1280x720' — 닫는 괄호가 잘림)에서 다시 BS-011 로 읽음. 고침: 끝까지 닫히지 않은 괄호도 같은 규칙으로 봄
        // ★ (2026-12-12 14:30, 554차 펜닐 요청 '연결이 파일 이름·폴더 이름·광고 파일·의미 없는 파일(단순 숫자 등)·한/영/일 이름 — 연결이 되게 또는 안 되게 잘 돼야') 재현: 카메라·녹화 프로그램 이름(IMG_1234·video_001·Screen Recording … at 10.00.00)을 품번 IMG-1234·VIDEO-001·AT-010 으로 읽어 MetaTube 에 물음.
        //   고침: 밑줄·붙여 쓴 카메라 이름과 화면 녹화 이름은 품번 없음 — 하이픈 품번('VID-123')은 그대로
        if (!$legacy && preg_match('/^\s*(?:(?:img|vid|mov|mvi|dsc[fn]?|gopr|dji|pxl|cimg|video)(?:_|\s?)\d|screen[\s_-]?recording|screencast|화면[\s_-]?녹화|녹화)/iu', $s)) return '';
        if (!$legacy) {
            $s = (string)preg_replace_callback('/[\(\[\{]([^\(\)\[\]\{\}]*)(?:[\)\]\}]|$)/', function ($m) {
                if (preg_match('/[A-Za-z]{2,6}[-_]\d{2,5}/', $m[1])) return $m[0];
                return preg_match('/\d{3,4}x\d{3,4}|(?<![A-Za-z0-9])(?:x26[45]|h\.?26[45]|hevc|avc|aac[0-9.]*|flac|opus|ac3|e?ac-?3|dts|\d{3,4}p|bd(?:rip)?|web-?(?:dl|rip)|10bit|8bit|hdr)(?![A-Za-z0-9])/i', $m[1]) ? ' ' : $m[0];
            }, $s);
            $s = (string)preg_replace('/\[[0-9A-Fa-f]{8}\]/', ' ', $s);
            // ★ (2026-12-12 13:29, 551차 펜닐 제보·화면 'Cyberpunk - Edgerunners - S01E01 - DUAL 1080p WEB H.264 -NanDesuKa (NF).mkv 도 잘못 찾음') 재현: 'DUAL 1080p' 를 품번 DUAL-1080 으로 읽어
            //   TMDB+MetaTube 라이브러리에서 MetaTube 에 엉뚱한 품번을 물음('MULTI 1080i'·'DUAL 720p' 도). 고침: 화질 표시(360·480·540·576·720·1080·1440·2160·4320 + p·i)는 품번을 찾기 전에 뺌
            //   — 앞이 붙어 있으면('ABC-1080p') 그대로
            $s = (string)preg_replace('/(?<![A-Za-z0-9_-])(?:360|480|540|576|720|1080|1440|2160|4320)[pPiI](?![A-Za-z0-9])/', ' ', $s);
        }
        if (preg_match('/FC2[-_ ]?(?:PPV[-_ ]?)?(\d{5,8})(?!\d)/i', $s, $m)) return 'FC2-PPV-' . $m[1];
        if (preg_match('/HEYZO[-_ ]?(\d{3,5})(?!\d)/i', $s, $m)) return 'HEYZO-' . $m[1];
        if (preg_match('/(?<![0-9A-Za-z])(\d{6})([-_])(\d{2,3})(?![0-9])/', $s, $m)) return $m[1] . $m[2] . $m[3];
        static $bad = ['HD', 'FHD', 'UHD', 'QHD', 'SD', 'CD', 'DVD', 'BD', 'DISC', 'DISK', 'PART', 'PT', 'VOL', 'EP', 'CH', 'AV', 'AVC', 'HEVC',
                       'DTS', 'AAC', 'AC', 'DDP', 'DD', 'FLAC', 'MP', 'MKV', 'WEB', 'WEBRIP', 'BLURAY', 'REMUX', 'HDR', 'BIT', 'FPS', 'KBPS', 'MBPS',
                       'SEASON', 'EPISODE', 'CAM', 'VR', 'TS', 'TC', 'NO', 'NUM', 'PAGE', 'SAMPLE', 'TRAILER', 'COPY', 'WWW'];   // ★ (2026-12-12 14:30, 554차) WWW: 광고 파일 'www.98t.la 最新' 의 제목(점이 띄어쓰기로 바뀜)을 WWW-098 로 읽음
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
    public static function mtNum(array $it, bool $legacy = false): string {
        $p = (string)($it['path'] ?? '');
        $num = self::avNumber(pathinfo(basename($p), PATHINFO_FILENAME), $legacy);
        // ★ (2026-12-12 00:19, 541차 펜닐 제보·화면 'DVMM-228 폴더에 18+游戏大全(996gg.cc)-七龍珠H版….mp4(광고 2MB)·hhd800.com@DVMM-228.mp4(진짜) — MetaTube 가 엉뚱한 파일(광고)에 품번 정보를 붙임, 이런 게 엄청 많을 것')
        //   폴더 이름의 품번은 같은 폴더의 다른 영상이 제 이름에 품번을 가졌으면(nofold — MediaLibrary 가 목록을 읽을 때 표시) 쓰지 않음 — 그 폴더의 진짜 영상은 그 파일이고
        //   품번 없는 파일은 광고·샘플. 폴더에 품번 없는 영상만 있으면(CD1·CD2 …) 종전처럼 폴더 품번
        if ($num === '' && ($legacy || empty($it['nofold']))) { $dn = basename(str_replace('\\', '/', dirname($p))); if ($dn !== '.' && $dn !== '') $num = self::avNumber($dn, $legacy); }
        if ($num === '') $num = self::avNumber((string)($it['title'] ?? ''), $legacy);
        return $num;
    }
    /** ★ (2026-12-12 00:19, 541차 펜닐 제보·화면 'DVMM-228 폴더에 18+游戏大全(996gg.cc)-七龍珠H版….mp4(광고 2MB)·hhd800.com@DVMM-228.mp4(진짜) — MetaTube 가 엉뚱한 파일(광고)에 품번 정보를 붙임, 이런 게 엄청 많을 것')
     *  540차까지 규칙으로 받아 둔 MetaTube 기록이 이 항목의 지금 품번과 다르게 받은 것인지(사이트 주소를 품번으로 읽음·광고 파일에 폴더 품번) — 다르면 그 기록은 쓰지 않고 다시 받음.
     *  다시 받은 기록에는 nk(그때 품번)를 적어 다시 묻지 않음. 품번이 종전과 같으면 늘 false(대부분 — 바깥 접속·파일 읽기 없음) */
    public static function mtStale(array $it, $rec): bool {
        if (!is_array($rec)) return false;
        if (!empty($rec['pin'])) return false;   // ★ (2026-12-12 23:18, 562차 펜닐 요청 '정보 고치기에서 다른 것(MetaTube·AniList)도 직접 바꾸게') 직접 고른 작품은 파일 품번과 달라도 맞음
        $now = self::mtNum($it);
        if (isset($rec['nk']) && $rec['nk'] !== self::numKey($now)) return true;   // ★ (2026-12-12 00:37, 543차 재검토) 받을 때 적은 품번(nk)과 지금 품번이 다름 — 541차가 'ABC-123.me' 같은 이름을 '품번 없음'으로 받아 둔 것도 다시 받음
        if ($now === self::mtNum($it, true)) return false;
        return ($rec['nk'] ?? null) !== self::numKey($now);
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
            if (self::mtStale($it, $r)) continue;   // ★ (2026-12-12 00:19, 541차 펜닐 제보·화면 'DVMM-228 폴더에 18+游戏大全(996gg.cc)-七龍珠H版….mp4(광고 2MB)·hhd800.com@DVMM-228.mp4(진짜) — MetaTube 가 엉뚱한 파일(광고)에 품번 정보를 붙임, 이런 게 엄청 많을 것') 품번이 바뀐 옛 기록(광고 파일에 붙은 폴더 품번 등)은 목록에 안 입힘
            $d = $r['d'];
            if (empty($it['poster'])) $it['mposter'] = self::imgUrl($libId, $key, 'p', (int)($r['t'] ?? 0));
            if (empty($it['fanart'])) $it['mbackdrop'] = self::imgUrl($libId, $key, 'b', (int)($r['t'] ?? 0));   // ★ (2026-12-09 01:25, 498차 펜닐 제보 '홈에서 이어보기/골라보기/새로추가 등등 갱신이 안되네') 홈 이어 보기·큰 배경
            if (!empty($d['title'])) { $it['file_title'] = (string)($it['title'] ?? ''); $it['title'] = $d['title']; }
            if (empty($it['year']) && !empty($d['year'])) { $it['year'] = $d['year']; $it['nyr'] = 1; }   // ★ (2026-12-19 13:44, 680차 펜닐 제보·화면 '목록에 연도·장르가 되는 것도 있고 안 되는 것도 — 상세에는 나옴')
            if (empty($it['genres']) && !empty($d['genres']) && is_array($d['genres'])) { $it['genres'] = array_values($d['genres']); $it['ngn'] = 1; }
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
        $pm = MediaLibrary::netPinMt($libId, $key);   // ★ (2026-12-12 23:18, 562차 펜닐 요청 '정보 고치기에서 다른 것(MetaTube·AniList)도 직접 바꾸게') 직접 고른 작품 — 검색 없이 그 번호로(30일마다·고른 것이 바뀌면 다시 받음)
        if (!self::mtOn()) $rec = (is_array($rec) && !empty($rec['ok'])) ? $rec : null;
        elseif ($pm !== '') {
            if (!is_array($rec) || (string)($rec['pk'] ?? '') !== $pm || ($now - (int)($rec['t'] ?? 0)) > self::ttlOf($rec)) {
                [$pv, $pid] = explode('/', $pm, 2);
                $nr = self::mtDetail($pv, $pid, '', '');
                if (!empty($nr['ok'])) { $nr['t'] = $now; $nr['pin'] = 1; $nr['pk'] = $pm; $rec = $nr; self::mtPut($libId, $key, $rec); }
                elseif (is_array($rec) && !empty($rec['ok']) && (string)($rec['pk'] ?? '') === $pm) { $rec['t'] = $now - self::OK_TTL + self::ERR_TTL; self::mtPut($libId, $key, $rec); }
                else { $rec = ['ok' => false, 'err' => !empty($nr['err']), 't' => $now, 'pin' => 1, 'pk' => $pm]; self::mtPut($libId, $key, $rec); }
            }
        }
        elseif (is_array($rec) && empty($rec['pin']) && ($now - (int)($rec['t'] ?? 0)) <= self::ttlOf($rec) && !self::mtStale($it, $rec) && self::r18Miss($it, $rec)) {   // ★ (2026-12-14 14:40, 586차 585차 재점검 재현)
            //   585차는 옛 '못 찾음' 기록을 R18.dev 로 다시 물을 때 MetaTube 검색(느림)까지 다시 했음(3편 → MetaTube 3번)·못 찾음 횟수(mn)·시각도 새로 → R18.dev 만 묻고,
            //   찾으면 그 기록으로, 못 찾으면 옛 기록에 r1 만 더함(시각·횟수 그대로), 쉬는 중·실패면 그대로 둠
            $num = self::mtNum($it);
            $nr = self::r18Fill($num);
            if (!empty($nr['ok'])) { $nr['t'] = $now; $nr['nk'] = self::numKey($num); $rec = self::putLate('mt', $libId, $key, $nr, $pm); }   // 739차
            elseif (!empty($nr['r1'])) { $rec['r1'] = 1; $rec = self::putLate('mt', $libId, $key, $rec, $pm); }   // 739차
        }
        elseif (!is_array($rec) || !empty($rec['pin']) || ($now - (int)($rec['t'] ?? 0)) > self::ttlOf($rec) || self::mtStale($it, $rec)) {   // ★ (2026-12-11 09:54, 518차 펜닐 요청 '인터넷 정보 전체 받기는 처음부터 다시 받는 건가 — 이미 받았다면 더 받을 필요가 없게 개선' · '신규 파일이 갱신되면 메타정보도 자동으로 같이 갱신') 못 찾음은 횟수에 따라·품번 없음은 30일   // ★ (2026-12-12 00:19, 541차 펜닐 제보·화면 'DVMM-228 폴더에 18+游戏大全(996gg.cc)-七龍珠H版….mp4(광고 2MB)·hhd800.com@DVMM-228.mp4(진짜) — MetaTube 가 엉뚱한 파일(광고)에 품번 정보를 붙임, 이런 게 엄청 많을 것') 품번이 바뀐 옛 기록도
            $stale = self::mtStale($it, $rec);
            if ($stale) $c[$key] = null;   // 잘못 받은 옛 기록은 접속 실패 때도 다시 쓰지 않음
            $num = self::mtNum($it);
            $rec = $num === '' ? ['ok' => false, 'nonum' => true] : self::fetchMt($num);
            $rec['t'] = $now;
            if (empty($rec['err'])) $rec['nk'] = self::numKey($num);   // ★ (2026-12-12 00:19, 541차 펜닐 제보·화면 'DVMM-228 폴더에 18+游戏大全(996gg.cc)-七龍珠H版….mp4(광고 2MB)·hhd800.com@DVMM-228.mp4(진짜) — MetaTube 가 엉뚱한 파일(광고)에 품번 정보를 붙임, 이런 게 엄청 많을 것') 이 품번으로 다시 받았음 (새로 받은 기록 모두 — 541차 시험 재현: 처음 받은 기록에 안 적으면 목록이 '바뀐 옛 기록'으로 보고 제목을 안 입혔음)
            $rec = self::markMiss($rec, $c[$key] ?? null);   // ★ (2026-12-11 09:54, 518차 펜닐 요청 '인터넷 정보 전체 받기는 처음부터 다시 받는 건가 — 이미 받았다면 더 받을 필요가 없게 개선' · '신규 파일이 갱신되면 메타정보도 자동으로 같이 갱신')
            if (!empty($rec['err']) && is_array($c[$key] ?? null) && !empty($c[$key]['ok'])) {
                $rec = $c[$key];   // 잠깐 안 될 때는 예전 것을 쓰고 10분 뒤 다시(TMDB 와 같음)
                $rec['t'] = $now - self::OK_TTL + self::ERR_TTL;
            }
            $rec = self::putLate('mt', $libId, $key, $rec, $pm);   // 739차 — 종전 self::mtPut($libId, $key, $rec);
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
    // ★ (2026-12-10 22:51, 511차 펜닐 제보 '받는 중 · 남은 11편이 계속' · 로그 media_2026-12-10.log) 같은 품번 결과(찾음·못 찾음)를 10분 동안 다시 씀 — 한 폴더 안 여러 파일이 폴더 이름의 같은 품번이면 파일마다 같은 것을 물었음
    //   (로그: ZOTTO-032 13번·HHD-800 12번·WI-092 10번을 2초 간격으로 — 모두 같은 '품번 안 맞음'). 한 요청(전체 받기 갈래·화면의 8초 받기) 안에서만. 실패(err)는 기억하지 않고 다시 물음
    private static $mtMemo = [];
    private static function fetchMt(string $num): array {
        $mk = self::numKey($num);
        if ($mk !== '' && isset(self::$mtMemo[$mk]) && time() - self::$mtMemo[$mk][0] < 600) return self::$mtMemo[$mk][1];
        $r = self::fetchMtNow($num);
        if ($mk !== '' && empty($r['err'])) { if (count(self::$mtMemo) > 2000) self::$mtMemo = []; self::$mtMemo[$mk] = [time(), $r]; }
        return $r;
    }
    private static $mtCalls = 0;   // ★ (2026-12-10 22:51, 511차) 이 요청에서 MetaTube 에 실제로 물은 수(전체 받기가 쉴지 정함)
    private static function fetchMtNow(string $num): array {
        self::$mtCalls++;
        $err = false;
        $res = self::mtGet('/v1/movies/search', ['q' => $num], $err, 45);   // 여러 정보처를 한꺼번에 찾아 느릴 수 있음(MetaTube 기본 한도 1분) — 상세 요청 한도 120초 안
        if ($err) return ['ok' => false, 'err' => true];
        if (!is_array($res)) return self::r18Fill($num);   // ★ @C@ MetaTube 가 못 찾으면 R18.dev 로
        $want = self::numKey($num);
        $hit = null;
        foreach ($res as $r) {   // 품번이 같은 것만(MetaTube 가 정한 순서 — 첫 것)
            if (is_array($r) && self::numKey((string)($r['number'] ?? '')) === $want && (string)($r['provider'] ?? '') !== '' && (string)($r['id'] ?? '') !== '') { $hit = $r; break; }
        }
        if (!$hit) { self::log('MetaTube 품번 안 맞음 ' . $num . ' (결과 ' . count($res) . '개)'); return self::r18Fill($num); }   // ★ @C@
        $prov = (string)$hit['provider'];
        $id = (string)$hit['id'];
        if (!preg_match('/^[A-Za-z0-9._\-]{1,40}$/', $prov) || strlen($id) > 200) return ['ok' => false];
        return self::mtDetail($prov, $id, (string)($hit['number'] ?? ''), $num);   // ★ (2026-12-12 23:18, 562차 펜닐 요청 '정보 고치기에서 TMDB 말고 다른 것도 직접 찾아 바꾸게') 자세히 받기를 떼어 냄(직접 고른 작품도 같은 모양으로 — 내용은 종전 그대로)
    }
    /** ★ (2026-12-12 23:18, 562차) 정보처·작품 번호로 자세히 — fetchMtNow 의 뒷부분을 그대로 떼어 냄. $hitNum: 검색 결과의 품번, $num: 파일 품번(둘 다 없으면 자세히의 품번) */
    private static function mtDetail(string $prov, string $id, string $hitNum, string $num): array {
        if (!preg_match('/^[A-Za-z0-9._\-]{1,40}$/', $prov) || $id === '' || strlen($id) > 200 || trim($prov, '.') === '' || trim($id, '.') === '') return ['ok' => false];   // ★ (2026-12-12 23:25, 562차) '.'·'..' 은 주소 경로를 바꿈 — 받지 않음
        $err = false;
        $info = self::mtGet('/v1/movies/' . rawurlencode($prov) . '/' . rawurlencode($id), [], $err, 30);
        if ($err) return ['ok' => false, 'err' => true];
        if (!is_array($info)) return ['ok' => false];
        $d = ['provider' => $prov, 'id' => $id];
        $number = self::cut($info['number'] ?? ($hitNum !== '' ? $hitNum : $num), 40);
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

    // ===== R18.dev 보완 =====
    // ★ (2026-12-14 13:51, 585차 펜닐 요청 'MetaTube 가 일본 지역 제한으로 못 가져오는 JAV 정보를 보완' · 결정: R18.dev 공개 JSON 을 직접(다른 프로젝트 코드는 안 씀)
    //   DMM/FANZA 가 일본 밖 접속을 막아 MetaTube(서버가 한국에 있음)의 FANZA 정보처가 못 찾는 품번이 많음. R18.dev 는 DMM 작품 정보를 공개 JSON 으로 주며
    //   일본 밖에서도 열림(2026-12-14 확인: SSIS-001). MetaTube 가 품번을 못 찾았을 때만 묻고(MetaTube 가 찾으면 묻지 않음), 받은 것은 MetaTube 기록과 같은 모양으로
    //   저장(정보처 이름 'R18.dev') — 목록·상세·출연·스틸컷·[정보 고치기] 가 그대로 씀.
    //   묻는 차례: ① /dvd_id=품번/json → content_id ② /combined=content_id/json(제목·배우·감독·제작사·레이블·시리즈·장르·발매일·길이·표지·스틸컷) — 품번이 다르면 안 씀.
    //   FC2·HEYZO·'123456-789'(무수정)은 DMM 에 없어 묻지 않음. 접속 실패·429 면 10분 동안 R18.dev 는 쉬고(MetaTube 못 찾음만 적음) 다음에 다시.
    //   그림은 dmm.co.jp·dmm.com(https)만 FileStation 이 대신 받아 저장(넘겨주기 따라가지 않음 — 'now printing' 바꿔치기 그림은 실패로). 표지는 가로 그림(pl)의 오른쪽을 잘라 포스터로(GD 없으면 통째)
    //   설정: [공통 설정] MetaTube 아래 'R18.dev 로 보완'(기본 켬, MetaTube 주소가 있을 때만)
    private static function r18Base(): string { return defined('MEDIA_NET_R18_BASE') ? (string)MEDIA_NET_R18_BASE : 'https://r18.dev'; }
    public static function r18On(): bool { $s = self::settings(); return self::mtOn() && (!array_key_exists('r18_on', $s) || !empty($s['r18_on'])); }
    private static function r18WaitFile(): string { return self::dataDir() . '/media_meta/r18_wait'; }
    private static function r18Waiting(): bool { $f = self::r18WaitFile(); return is_file($f) && time() - (int)@filemtime($f) < self::ERR_TTL; }
    /** R18.dev 에 물을 만한 품번인지(DMM 품번 모양 — 글자 2~6 + 숫자, 앞 숫자 3자리 허용) */
    private static function r18Num(string $num): bool {
        return (bool)preg_match('/^(?:\d{3})?[A-Z]{2,6}-\d{2,5}$/', strtoupper($num)) && !preg_match('/^(?:FC2|HEYZO)/i', $num);
    }
    /** JSON GET — 배열 또는 null. $err: 접속 실패·서버 오류·429·403(쉬어야 함) */
    private static function r18Get(string $url, bool &$err) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Accept: application/json'], CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_MAXFILESIZE => 4194304, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
            CURLOPT_USERAGENT => 'FileStation/' . (defined('APP_VERSION') ? APP_VERSION : '5')]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $cerr = curl_errno($ch);
        self::sslSeen($cerr);   // ★ (2026-12-18 10:40, 653차 펜닐 요청 'cacert.pem — 서버 환경에 따라 자동으로 알려 주기') 인증서 확인 실패면 관리 창에 경고
        curl_close($ch);
        if ($cerr || $body === false || $code === 0 || $code >= 500 || $code === 429 || $code === 403) {
            $err = true;
            self::log('R18.dev 접속 실패 HTTP ' . $code . ' curl ' . $cerr);
            return null;
        }
        if ($code !== 200 || strlen((string)$body) > 4194304) return null;
        $j = json_decode((string)$body, true);
        return is_array($j) ? $j : null;
    }
    /** MetaTube 가 못 찾은 품번 — R18.dev 로 채움. 결과는 MetaTube 와 같은 모양(r1: R18.dev 에도 물어봄) */
    private static function r18Fill(string $num): array {
        if (!self::r18On() || !self::r18Num($num)) return ['ok' => false];
        if (self::r18Waiting()) return ['ok' => false];   // 쉬는 중 — r1 없이(쉬기가 끝난 뒤 r18Miss 가 한 번 다시)
        $r = self::fetchR18($num);
        if (!empty($r['err'])) { if (self::cacheDir(self::r18WaitFile())) @touch(self::r18WaitFile()); return ['ok' => false]; }
        $r['r1'] = 1;
        return $r;
    }
    private static function fetchR18(string $num): array {
        self::$mtCalls++;   // ★ (2026-12-14 14:40, 586차 585차 재점검 재현) 전체 받기가 R18.dev 만 물었을 때도 1초 쉬게(MetaTube 와 같은 셈)
        $num = strtoupper($num);
        $err = false;
        $j = self::r18Get(self::r18Base() . '/videos/vod/movies/detail/-/dvd_id=' . rawurlencode($num) . '/json', $err);
        if ($err) return ['ok' => false, 'err' => true];
        $cid = is_array($j) ? (string)($j['content_id'] ?? '') : '';
        if (!preg_match('/^[a-z0-9_]{3,40}$/', $cid)) { self::log('R18.dev 품번 없음 ' . $num); return ['ok' => false]; }
        $c = self::r18Get(self::r18Base() . '/videos/vod/movies/detail/-/combined=' . $cid . '/json', $err);
        if ($err) return ['ok' => false, 'err' => true];
        if (!is_array($c)) return ['ok' => false];
        $dv = self::cut($c['dvd_id'] ?? '', 40);
        if ($dv === '' || self::numKey($dv) !== self::numKey($num)) { self::log('R18.dev 품번 안 맞음 ' . $num . ' → ' . preg_replace('/[^A-Za-z0-9\-]/', '', $dv)); return ['ok' => false]; }
        $d = ['provider' => 'R18.dev', 'id' => $cid, 'num' => $dv];
        $title = self::cut($c['title_ja'] ?? '', 300);
        if ($title === '') $title = self::cut($c['title_en'] ?? '', 300);
        $d['title'] = $title !== '' ? (stripos($title, $dv) === 0 ? $title : $dv . ' ' . $title) : $dv;
        $te = self::cut($c['title_en'] ?? '', 300);
        if ($te !== '' && $te !== $title && empty($c['title_en_is_machine_translation'])) $d['original_title'] = $te;
        $pe = self::cut($c['comment_en'] ?? '', 4000);
        if ($pe !== '') $d['plot'] = $pe;
        $nm = function ($o) { return is_array($o) ? self::cut(($o['name_kanji'] ?? '') !== '' ? $o['name_kanji'] : ($o['name_romaji'] ?? ''), 80) : ''; };
        $ds = [];
        foreach ((array)($c['directors'] ?? []) as $o) { $x = $nm($o); if ($x !== '' && !in_array($x, $ds, true)) $ds[] = $x; if (count($ds) >= 5) break; }
        if ($ds) $d['directors'] = $ds;
        $ac = []; $ai = [];
        foreach ((array)($c['actresses'] ?? []) as $o) {
            $x = $nm($o);
            if ($x === '' || in_array($x, $ac, true)) continue;
            $ac[] = $x;
            $u = is_array($o) ? (string)($o['image_url'] ?? '') : '';
            $ai[] = self::r18ImgOk($u) ? $u : '';
            if (count($ac) >= 20) break;
        }
        if ($ac) { $d['actors'] = $ac; $d['aimg'] = $ai; }
        $gs = [];
        foreach ((array)($c['categories'] ?? []) as $o) { $x = is_array($o) ? self::cut(($o['name_ja'] ?? '') !== '' ? $o['name_ja'] : ($o['name_en'] ?? ''), 80) : ''; if ($x !== '' && !in_array($x, $gs, true)) $gs[] = $x; if (count($gs) >= 12) break; }
        if ($gs) $d['genres'] = $gs;
        foreach (['maker_name' => 'studio', 'label_name' => 'label', 'series_name' => 'set'] as $from => $to) {
            $v = self::cut(($c[$from . '_ja'] ?? '') !== '' ? $c[$from . '_ja'] : ($c[$from . '_en'] ?? ''), 120);
            if ($v !== '') $d[$to] = $v;
        }
        if (!empty($d['label']) && !empty($d['studio']) && $d['label'] === $d['studio']) unset($d['label']);
        if (preg_match('/^((?:19|20)\d{2})-(\d{2})-(\d{2})/', (string)($c['release_date'] ?? ''), $m)) { $d['release'] = $m[1] . '-' . $m[2] . '-' . $m[3]; $d['year'] = (int)$m[1]; }
        $rt = (int)($c['runtime_mins'] ?? 0);
        if ($rt > 0 && $rt < 1000) $d['runtime'] = $rt;
        $jk = (string)($c['jacket_full_url'] ?? '');
        if (self::r18ImgOk($jk)) $d['jacket'] = $jk;
        $st = [];
        foreach ((array)($c['gallery'] ?? []) as $g) { $u = is_array($g) ? (string)($g['image_full'] ?? '') : ''; if (self::r18ImgOk($u)) $st[] = $u; if (count($st) >= 30) break; }
        if ($st) $d['stills'] = $st;
        self::log('R18.dev 찾음 ' . $num);
        return ['ok' => true, 'd' => $d];
    }
    /** R18.dev 가 준 그림 주소 — https 의 dmm.co.jp·dmm.com 만(시험 서버는 MEDIA_NET_R18_IMG_ANY) */
    private static function r18ImgOk(string $u): bool {
        if ($u === '' || strlen($u) > 1000 || preg_match('/[\s\x00-\x1f"<>\\\\]/', $u)) return false;
        $p = parse_url($u);
        if (!is_array($p) || isset($p['user']) || isset($p['pass']) || isset($p['port'])) return defined('MEDIA_NET_R18_IMG_ANY') && is_array($p) && preg_match('#^http://127\.0\.0\.1:\d+/#', $u);
        if (defined('MEDIA_NET_R18_IMG_ANY') && preg_match('#^http://127\.0\.0\.1/#', $u)) return true;
        return strtolower((string)($p['scheme'] ?? '')) === 'https' && (bool)preg_match('/(?:^|\.)dmm\.(?:co\.jp|com)$/i', (string)($p['host'] ?? ''));
    }
    /** MetaTube 못 찾음 기록 가운데 R18.dev 에 아직 안 물어본 것(r1 없음) — R18.dev 를 켠 뒤 한 번 다시(쉬는 중이면 기다림) */
    private static function r18Miss(array $it, $rec): bool {
        if (!is_array($rec) || !empty($rec['ok']) || !empty($rec['err']) || !empty($rec['nonum']) || !empty($rec['pin']) || !empty($rec['r1'])) return false;
        if (!self::r18On() || self::r18Waiting()) return false;
        return self::r18Num(self::mtNum($it));
    }
    /** 그림 보내기(serveImg 에서) — p 포스터(표지 오른쪽) · b 배경(표지 통째) · s 스틸컷 · a 배우 사진 */
    private static function serveR18Img(array $d, string $k, int $i): bool {
        if ($k === 'p' || $k === 'b') $u = (string)($d['jacket'] ?? '');
        elseif ($k === 's') $u = (string)(((array)($d['stills'] ?? []))[$i] ?? '');
        elseif ($k === 'a') $u = (string)(((array)($d['aimg'] ?? []))[$i] ?? '');
        else return false;
        if (!self::r18ImgOk($u)) return false;
        $dir = self::mtImgDir();
        $f = self::cachePath($dir, sha1('r18|' . $u . '|' . ($k === 'p' ? 'p' : '')) . '.jpg');
        if (!is_file($f)) {
            if (is_file($f . '.err') && time() - (int)@filemtime($f . '.err') < self::ERR_TTL) return false;
            if (is_file($f . '.miss') && time() - (int)@filemtime($f . '.miss') < self::MISS_TTL) return false;
            if (!self::cacheDir($f)) return false;
            $ch = curl_init($u);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_CONNECTTIMEOUT => 6, CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_MAXFILESIZE => 15728640, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP, CURLOPT_USERAGENT => 'FileStation/' . (defined('APP_VERSION') ? APP_VERSION : '5')]);
            $body = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $cerr = curl_errno($ch);
            self::sslSeen($cerr);   // ★ (2026-12-18 10:40, 653차 펜닐 요청 'cacert.pem — 서버 환경에 따라 자동으로 알려 주기') 인증서 확인 실패면 관리 창에 경고
            curl_close($ch);
            if ($code !== 200 || !is_string($body) || strlen($body) <= 100 || strncmp($body, "\xFF\xD8\xFF", 3) !== 0) {
                @touch($f . (($code >= 300 && $code < 500) ? '.miss' : '.err'));   // 넘겨주기('now printing')·없음은 하루, 접속 실패는 10분
                self::log('R18.dev 그림 실패 ' . $k . ' HTTP ' . $code . ($cerr ? ' curl ' . $cerr : ''));
                return false;
            }
            if ($k === 'p' && function_exists('imagecreatefromstring')) {   // 가로 표지(앞·뒤 펼침)의 오른쪽(앞표지)만 — 세로 그림이면 그대로
                $im = @imagecreatefromstring($body);
                if ($im) {
                    $w = imagesx($im); $h = imagesy($im);
                    if ($w > $h * 1.2) {
                        $x = (int)round($w * 0.5275); $cw = $w - $x;
                        $out = imagecreatetruecolor($cw, $h);
                        if ($out && imagecopy($out, $im, 0, 0, $x, 0, $cw, $h)) { ob_start(); imagejpeg($out, null, 90); $cb = (string)ob_get_clean(); if (strlen($cb) > 100) $body = $cb; }
                        if ($out) imagedestroy($out);
                    }
                    imagedestroy($im);
                }
            }
            $tmp = $f . '.tmp' . getmypid();
            if (@file_put_contents($tmp, $body) === false || !@rename($tmp, $f)) { @unlink($tmp); return false; }
            @unlink($f . '.err'); @unlink($f . '.miss');
            if (mt_rand(1, 50) === 1) self::cacheSweep($dir);
        } else self::cacheTouch($f);
        if (self::$imgOnly) return true;   // 723차: 미리 받기 — 저장만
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
    /** [연결 시험] 때 R18.dev 도 — 'ok'·'fail'·'off' */
    public static function r18Test(): string {
        if (!self::r18On()) return 'off';
        $err = false;
        $j = self::r18Get(self::r18Base() . '/videos/vod/movies/detail/-/dvd_id=SSIS-001/json', $err);
        if (!$err && is_array($j) && (string)($j['content_id'] ?? '') !== '') { @unlink(self::r18WaitFile()); return 'ok'; }
        return 'fail';
    }

    // ★ (2026-12-12 23:18, 562차 펜닐 요청 '정보 고치기에 TMDB 검색만 내가 검색해서 변경 가능 — 다른 것들(MetaTube·AniList)도 가능했으면(계속 이야기했는데 적용 안 됨)')
    /** MetaTube 직접 고르기용 검색 — 위 20개(정보처·번호·품번·제목·날짜). 결과: ['err'=>bool, 'list'=>[...]] */
    public static function mtSearchList(string $q): array {
        $q = trim($q);
        if ($q === '' || !self::mtOn()) return ['err' => false, 'list' => []];
        $err = false;
        $res = self::mtGet('/v1/movies/search', ['q' => mb_substr($q, 0, 120, 'UTF-8')], $err, 45);
        if ($err) return ['err' => true, 'list' => []];
        $out = [];
        foreach (is_array($res) ? $res : [] as $r) {
            if (!is_array($r)) continue;
            $pv = (string)($r['provider'] ?? ''); $id = (string)($r['id'] ?? '');
            if (!preg_match('/^[A-Za-z0-9._\-]{1,40}$/', $pv) || $id === '' || strlen($id) > 200) continue;
            $out[] = ['prov' => $pv, 'id' => $id, 'num' => self::cut($r['number'] ?? '', 40), 'title' => self::cut($r['title'] ?? '', 200),
                      'year' => preg_match('/^((?:19|20)\d{2})/', (string)($r['release_date'] ?? ''), $m) ? $m[1] : ''];
            if (count($out) >= 20) break;
        }
        return ['err' => false, 'list' => $out];
    }
    /** 이 작품을 MetaTube 작품(정보처·번호)으로 받아 저장(직접 고름 — pin 표시: 품번이 달라도 '옛 기록'으로 보지 않고, 다시 받을 때도 검색 없이 그 번호로) */
    /** ★ (2026-12-13 00:19, 563차 펜닐 요청 '묶음 일괄 연결') 직접 고른 기록(pinTmdb·pinMt·pinAn 결과 — 작품 단위라 회차마다 같음)을 다른 회차에도 그대로 저장(다시 묻지 않음) */
    public static function copyPin(string $kind, int $libId, string $key, array $rec): void {
        if (!in_array($kind, ['tmdb', 'mt', 'an'], true) || empty($rec['ok'])) return;
        self::putRec($kind, $libId, $key, $rec);
    }
    public static function pinMt(array $lib, string $key, string $prov, string $id): array {
        $rec = self::mtDetail($prov, $id, '', '');
        if (empty($rec['ok'])) return $rec;
        $rec['t'] = time(); $rec['pin'] = 1; $rec['pk'] = $prov . '/' . $id;
        self::mtPut((int)$lib['id'], $key, $rec);
        foreach (glob(self::dataDir() . '/media_meta/left_' . (int)$lib['id'] . '_*.json') ?: [] as $x) @unlink($x);
        return $rec;
    }
    /** AniList 직접 고르기용 검색 — 위 15개(번호·영어·로마자·일본어 제목·형식·연도·편수) */
    /** ★ (2026-12-13 01:18, 566차) 한국어 제목 → TMDB 원제·영어 제목들(AniList 로 다시 찾을 검색어) — 접속 실패면 null, 못 찾으면 [] */
    private static function tmdbOrigOf(string $q, string $year, bool $tv): ?array {
        // ★ (2026-12-13 02:10, 569차 재검토 재현 — 한글 이름 회차마다(장송의 프리렌 01·02 …) TMDB 를 다시 물었음) 하루 기억(같은 검색어·종류·연도)
        $mk = md5('ko|' . mb_strtolower(trim($q), 'UTF-8') . '|' . (int)$tv . '|' . $year);
        $mm = self::storeGet('anq_0', $mk);
        if (is_array($mm) && is_array($mm['o'] ?? null) && time() - (int)($mm['t'] ?? 0) < self::MISS_TTL) return $mm['o'];
        $out = [];
        foreach ($tv ? [true, false] : [false, true] as $kt) {
            $e = false;
            $r = self::tmdbGet('/search/' . ($kt ? 'tv' : 'movie'), ['query' => self::cut($q, 120), 'language' => 'ko-KR', 'include_adult' => 'false'], $e);
            if ($e) return null;
            $hit = self::bestHit((array)($r['results'] ?? []), $q, $kt, preg_match('/^\d{4}$/', $year) ? $year : '');
            if (!is_array($hit)) continue;
            foreach ([$kt ? 'original_name' : 'original_title'] as $f) { $v = trim((string)($hit[$f] ?? '')); if ($v !== '' && !preg_match('/[\x{AC00}-\x{D7A3}\x{1100}-\x{11FF}\x{3130}-\x{318F}]/u', $v)) $out[] = $v; }   // 한글 낱자 범위만(\p{Hangul} 은 '。' 도 한글로 봄)
            if ($out) break;
        }
        $out = array_values(array_unique($out));
        self::storePut('anq_0', $mk, ['t' => time(), 'o' => $out]);
        return $out;
    }
    public static function anSearchList(string $q, bool $viaKo = true): array {
        $q = trim($q);
        if ($q === '') return ['err' => false, 'list' => []];
        if ($viaKo && preg_match('/[\x{AC00}-\x{D7A3}\x{1100}-\x{11FF}\x{3130}-\x{318F}]/u', $q) && self::tmdbOn()) {   // ★ (2026-12-13 01:18, 566차) 한글로 찾으면 TMDB 원제로도 — 결과를 합쳐 보여 줌
            $r0 = self::anSearchList($q, false);
            if ($r0['err'] || $r0['list']) return $r0;
            $alt = self::tmdbOrigOf($q, '', true);
            foreach ((array)$alt as $aq) { $r1 = self::anSearchList($aq, false); if ($r1['err'] || $r1['list']) return $r1; }
            return $r0;
        }
        $gql = 'query ($q: String) { Page(perPage: 15) { media(search: $q, type: ANIME, sort: SEARCH_MATCH) { id format episodes seasonYear startDate { year } title { romaji english native } } } }';
        $err = false;
        $res = self::anPost($gql, ['q' => self::cut($q, 120)], $err);
        if ($err) return ['err' => true, 'list' => []];
        $out = [];
        foreach ((array)($res['Page']['media'] ?? []) as $m) {
            if (!is_array($m) || (int)($m['id'] ?? 0) <= 0) continue;
            $y = (int)($m['seasonYear'] ?? ($m['startDate']['year'] ?? 0));
            $out[] = ['id' => (int)$m['id'], 'title' => self::cut($m['title']['english'] ?? '', 200) ?: self::cut($m['title']['romaji'] ?? '', 200), 'romaji' => self::cut($m['title']['romaji'] ?? '', 200),
                      'native' => self::cut($m['title']['native'] ?? '', 200), 'format' => self::cut($m['format'] ?? '', 20), 'year' => $y > 1900 ? (string)$y : '', 'eps' => (int)($m['episodes'] ?? 0)];
        }
        return ['err' => false, 'list' => $out];
    }
    /** ★ (2026-12-12 23:18, 562차 펜닐 제보 '지금 연결된 정보에 다른 것들은 다 안 뜸 — 알아서 정해서 한다는 건가?') 이 작품의 정보처마다 받아 둔 연결 —
     *  이 라이브러리가 쓰는 정보처만, 차례는 화면이 쓰는 순서와 관계없이 TMDB·MetaTube·AniList. st: ok(받음)·miss(못 찾음)·none(아직)·err(접속 실패)·nonum(품번 없음). 바깥 접속 없음 */
    public static function linkInfo(array $lib, array $it): array {
        $libId = (int)$lib['id']; $key = (string)($it['key'] ?? ''); $src = self::srcOf($lib);
        $one = function (string $kind, $rec) use ($libId, $key): array {
            if (!is_array($rec)) return ['st' => 'none'];
            if (empty($rec['ok'])) return ['st' => !empty($rec['err']) ? 'err' : (!empty($rec['nonum']) ? 'nonum' : 'miss')];
            $f = self::fullRec($kind, $libId, $key, $rec);
            $d = is_array($f['d'] ?? null) ? $f['d'] : [];
            $o = ['st' => 'ok', 'title' => self::cut($d['title'] ?? '', 200), 'year' => (string)($d['year'] ?? '')];
            if ($kind === 'tmdb') { $o['id'] = (int)($d['tmdb_id'] ?? 0); $o['tv'] = ($d['tmdb_type'] ?? '') === 'tv' ? 1 : 0; }
            if ($kind === 'mt') { $o['pv'] = (string)($d['provider'] ?? ''); $o['id'] = (string)($d['id'] ?? ''); $o['num'] = (string)($d['num'] ?? ''); }
            if ($kind === 'an') $o['id'] = (int)($d['an_id'] ?? 0);
            return $o;
        };
        $out = [];
        // ★ (2026-12-15 14:52, 609차 펜닐 요청 '연결 지원되는 것 모두와 지금 연결되는 것을 다 표기')
        //   이 라이브러리 종류가 쓸 수 있는 정보처를 모두(use 0 = 이 라이브러리는 안 씀 — 받은 기록은 보지 않음) + 돕는 곳(aux — R18.dev: MetaTube 보완, Shoko: AniList 찾기 도움)
        $mv = in_array((string)($lib['type'] ?? ''), ['movie', 'tv'], true);
        if ($mv) $out[] = in_array($src, ['tmdb', 'both'], true) ? ['p' => 'tmdb', 'use' => 1, 'on' => self::tmdbOn() ? 1 : 0] + $one('tmdb', self::tmRec($libId, $key)) : ['p' => 'tmdb', 'use' => 0, 'on' => self::tmdbOn() ? 1 : 0, 'st' => 'unused'];
        if ($mv) $out[] = ['p' => 'fa', 'aux' => 1, 'use' => in_array($src, ['tmdb', 'both'], true) ? 1 : 0, 'on' => self::faOn() ? 1 : 0];   // ★ (2026-12-16 19:15, 634차 펜닐 요청 '라이브러리 관리·연결 탭 — 주/보조 안 된 것 추가, 보조는 새 줄이 (주와) 안 맞게 — 보조니까') Fanart.tv — TMDB 보조(631차)
        if (empty($it['is_series'])) {
            $mtUse = in_array($src, ['mt', 'both'], true);
            $out[] = $mtUse ? ['p' => 'mt', 'use' => 1, 'on' => self::mtOn() ? 1 : 0] + $one('mt', self::mtRec($libId, $key)) : ['p' => 'mt', 'use' => 0, 'on' => self::mtOn() ? 1 : 0, 'st' => 'unused'];
            $out[] = ['p' => 'r18', 'aux' => 1, 'use' => $mtUse ? 1 : 0, 'on' => self::r18On() ? 1 : 0];
        }
        if ($mv) {
            $anUse = self::anLib($lib);
            $out[] = $anUse ? ['p' => 'an', 'use' => 1, 'on' => 1] + $one('an', self::anRec($libId, $key)) : ['p' => 'an', 'use' => 0, 'on' => function_exists('curl_init') ? 1 : 0, 'st' => 'unused'];
            $out[] = ['p' => 'sk', 'aux' => 1, 'use' => $anUse ? 1 : 0, 'on' => self::skOn() ? 1 : 0];
        }
        return $out;
    }
    /** ★ (2026-12-25 14:16, 734차 펜닐 요청 '한번 연결되면 연결을 취소했다가 다시 연결할 수 없음 · 작품 연결 검색에 연결 상태인지도 표시')
     *  이 작품에 지금 보이는 연결 — ['p' => tmdb·mt·an, 'id' => 번호(mt 는 정보처/번호), 'tv' => 0·1] · 없으면 []. 고르는 차례는 목록(applyCached·anApplyCached)과 같음. 바깥 접속 없음 */
    public static function linkOf(array $lib, string $key, ?array $fl = null): array {
        $libId = (int)$lib['id'];
        $fl = $fl ?? MediaLibrary::netFlags($libId);
        if ($key === '' || isset($fl['off'][$key])) return [];
        $src = self::srcOf($lib);
        $ok = function ($r) { return is_array($r) && !empty($r['ok']); };
        $mr = in_array($src, ['mt', 'both'], true) && !isset($fl['pin'][$key]) && !isset($fl['pan'][$key]) /* 739차 */ ? self::mtRec($libId, $key) : null;
        $tr = in_array($src, ['tmdb', 'both'], true) && !$ok($mr) ? self::tmRec($libId, $key) : null;
        $ar = self::anLib($lib) && !isset($fl['pin'][$key]) && !$ok($mr) && (!$ok($tr) || self::anFirst($lib) || isset($fl['pan'][$key])) ? self::anRec($libId, $key) : null;
        if ($ok($ar)) { $d = (array)(self::fullRec('an', $libId, $key, $ar)['d'] ?? []); return (int)($d['an_id'] ?? 0) > 0 ? ['p' => 'an', 'id' => (int)$d['an_id'], 'tv' => 1] : []; }
        if ($ok($mr)) { $d = (array)(self::fullRec('mt', $libId, $key, $mr)['d'] ?? []); return ['p' => 'mt', 'id' => (string)($d['provider'] ?? '') . '/' . (string)($d['id'] ?? ''), 'tv' => 0]; }
        if ($ok($tr)) { $d = (array)(self::fullRec('tmdb', $libId, $key, $tr)['d'] ?? []); return (int)($d['tmdb_id'] ?? 0) > 0 ? ['p' => 'tmdb', 'id' => (int)$d['tmdb_id'], 'tv' => ($d['tmdb_type'] ?? '') === 'tv' ? 1 : 0] : []; }
        return [];
    }
    /** 이 작품들이 정보처 $p 의 어느 작품에 연결돼 있는지 — [번호 => 편수] */
    public static function linkCount(array $lib, array $keys, string $p): array {
        $fl = MediaLibrary::netFlags((int)$lib['id']); $o = [];
        foreach ($keys as $k) { $L = self::linkOf($lib, (string)$k, $fl); if ($L && $L['p'] === $p) $o[(string)$L['id']] = ($o[(string)$L['id']] ?? 0) + 1; }
        return $o;
    }
    /** ★ (2026-12-25 14:16, 734차 펜닐 제보·화면 '직접 묶음인데 3화가 연결이 안 되고 제목도 다르게 표시됨')
     *  직접 묶음의 회차가 스스로는 못 찾았으면 같은 묶음 다른 회차의 연결을 따라감(파일 이름이 달라도 직접 묶었으니 같은 작품).
     *  - 회차 파일끼리만(TV·애니 작품) — 영화 여러 편을 한 묶음으로 둔 것은 작품이 서로 달라 건드리지 않음
     *  - 묶음의 연결된 회차가 모두 한 작품일 때만(둘 이상이면 어느 것인지 모르니 그대로) · 인터넷 정보 안 씀·직접 고름·NFO 는 그대로
     *  - 직접 고른 것과 같게 적어(다시 받을 때 또 못 찾지 않게) pg 표시 → 묶음에서 빼거나 자동 묶음으로 돌리면 함께 풀림(dropAdopt) */
    public static function adoptOne(array $lib, array $it, ?array &$ctx = null): bool {   // 735차 $ctx: adoptAll 이 한 번 만들어 함께 쓰는 것(묶음 → 회차 열쇠, 연결 표시)
        $libId = (int)$lib['id']; $key = (string)($it['key'] ?? '');
        if ($key === '' || (string)($lib['type'] ?? '') !== 'movie' || !empty($it['has_nfo']) || !self::epFile($it)) return false;
        $c = MediaLibrary::editIndex($libId);
        $r = $c[$key] ?? null; $g = is_array($r) ? (string)($r['grp'] ?? '') : '';
        if (strncmp($g, 'k:', 2) !== 0 || isset($r['net']) || (empty($r['pg']) && (!empty($r['pin']) || !empty($r['pin_an']) || !empty($r['pin_mt'])))) return false;   // pg 인데 연결이 없으면(뒤에서 찾던 작업이 늦게 끝나 '못 찾음'으로 덮은 때 — 시험 재현) 다시 붙임
        $fl = $ctx['fl'] ?? MediaLibrary::netFlags($libId);
        if (self::linkOf($lib, $key, $fl)) return false;
        $hit = null; $hk = '';
        foreach ($ctx['m'][$g] ?? array_keys($c) as $k) {   // 735차 — 종전: 회차마다 고친 기록 전체($c)를 훑음
            $x = $c[$k] ?? null;
            if ((string)$k === $key || !is_array($x) || (string)($x['grp'] ?? '') !== $g) continue;
            $L = self::linkOf($lib, (string)$k, $fl);
            if (!$L || !$L['tv']) continue;
            if ($hit !== null && ($hit['p'] !== $L['p'] || $hit['id'] !== $L['id'])) return false;
            $hit = $L; $hk = (string)$k;
        }
        if ($hit === null) return false;
        $rec = self::fullRec($hit['p'], $libId, $hk, $hit['p'] === 'an' ? self::anRec($libId, $hk) : self::tmRec($libId, $hk));
        if (empty($rec['ok']) || !empty($rec['lite'])) return false;
        if ($hit['p'] === 'an') { $rec['pin'] = 1; $rec['pa'] = $hit['id']; unset($r['pin']); $r['pin_an'] = $hit['id']; } else { unset($r['pin_an']); $r['pin'] = $hit['id']; }
        $r['pg'] = 1; $r['t'] = time();
        if (!MediaLibrary::putEdit($libId, $key, $r, false)) return false;
        self::copyPin($hit['p'], $libId, $key, $rec);
        if ($ctx !== null) $ctx['fl'][$hit['p'] === 'an' ? 'pan' : 'pin'][$key] = $hit['id'];
        return true;
    }
    /** ★ (2026-12-25 15:54, 736차 펜닐 제보 '자동은 해당 회차를 눌러야 연결이 늘어나고 다른 회차를 누르면 로딩 — 자동이 아닌 것은 모든 회차가 연결되어 로딩이 없음')
     *  재현: [자동으로 다시 찾기]는 누른 회차만 다시 찾고 나머지는 받아 둔 기록을 지우기만 함 → 4편 중 1편 연결, 회차를 누를 때마다 TMDB 에 2번씩 물음(직접 고름은 0번 — 받은 기록을 모든 회차에 옮겨 적음).
     *  → 자동도 한 회차를 찾으면 작품 이름이 같은(띄어쓰기·기호 빼고) 회차에 그 기록을 옮겨 적음(고정은 아님 — 자동 그대로). 이름이 다른 회차는 따로 찾고, 그래도 못 찾은 직접 묶음 회차는 묶음을 따라감(adoptOne).
     *  8초까지(남은 것은 라이브러리·상세를 열 때 이어서). 이미 받은 회차는 묻지 않음. 결과: 새로 연결된 편수 */
    public static function spreadAuto(array $lib, $ml, array $keys): int {
        $libId = (int)$lib['id']; $t0 = microtime(true); $n = 0; $src = []; $late = [];
        $nm = function (array $d) { return (string)preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower(self::epTitle($d), 'UTF-8')); };
        $its = [];
        foreach ($keys as $k) {   // 이미 연결된 회차를 먼저 — 그 기록을 옮기면 물을 일이 없음
            $d = $ml->detail($lib, (string)$k);
            if ($d === null || !empty($d['has_nfo'])) continue;
            $its[(string)$k] = $d;
            if (!self::epFile($d) || self::needFetch($lib, $d)) continue;
            $L = self::linkOf($lib, (string)$k);
            if ($L && $L['tv'] && !isset($src[$nm($d)]) && MediaLibrary::netPin($libId, (string)$k) <= 0 && MediaLibrary::netPinAn($libId, (string)$k) <= 0) $src[$nm($d)] = (string)$k;
        }
        foreach ($its as $k => $d) {
            $k = (string)$k;
            if (!self::needFetch($lib, $d)) { if (!self::linkOf($lib, $k)) $late[$k] = $d; continue; }
            $ep = self::epFile($d); $s = $ep ? ($src[$nm($d)] ?? '') : '';
            if ($s !== '' && !(in_array(self::srcOf($lib), ['mt', 'both'], true) && self::mtNum($d) !== '')) {
                foreach (['tmdb' => self::tmRec($libId, $s), 'an' => self::anRec($libId, $s)] as $kd => $r) { $r = self::fullRec($kd, $libId, $s, $r); if (is_array($r) && empty($r['lite']) && empty($r['pin'])) self::putRec($kd, $libId, $k, $r); }
                if (self::linkOf($lib, $k)) { $n++; continue; }
            }
            if (microtime(true) - $t0 > 8) continue;
            self::enrich($lib, $d);
            $L = self::linkOf($lib, $k);
            if (!$L) { $late[$k] = $d; continue; }
            $n++;
            if ($ep && $L['tv'] && !isset($src[$nm($d)])) $src[$nm($d)] = $k;
        }
        foreach ($late as $d) if (self::adoptOne($lib, $d)) $n++;
        if ($n) foreach (glob(self::dataDir() . '/media_meta/left_' . $libId . '_*.json') ?: [] as $x) @unlink($x);
        return $n;
    }
    /** 라이브러리의 직접 묶음 회차 모두에 adoptOne — 따라간 편수. $nfo: NFO 가 있는 열쇠, $only: 이 열쇠들만 */
    public static function adoptAll(array $lib, array $items, array $nfo = [], ?array $only = null): int {
        $c = MediaLibrary::editIndex((int)$lib['id']); $n = 0;
        // ★ (2026-12-25 15:09, 735차 재검토 재현) 작품 2만·연결 안 된 직접 묶음 3,000편에서 6.8초 — 회차마다 고친 기록 2만 개를 두 번 훑었음 → 묶음별 열쇠와 연결 표시를 한 번만 만들어 씀
        $ctx = ['m' => [], 'fl' => null];
        foreach ($c as $k => $x) { $g = is_array($x) ? (string)($x['grp'] ?? '') : ''; if (strncmp($g, 'k:', 2) === 0) $ctx['m'][$g][] = $k; }
        if (!$ctx['m']) return 0;
        $ctx['fl'] = MediaLibrary::netFlags((int)$lib['id']);
        foreach ($items as $it) {
            $k = (string)($it['key'] ?? '');
            if (!isset($c[$k]) || !is_array($c[$k]) || strncmp((string)($c[$k]['grp'] ?? ''), 'k:', 2) !== 0 || isset($nfo[$k]) || ($only !== null && !isset($only[$k]))) continue;
            if (self::adoptOne($lib, $it, $ctx)) $n++;
        }
        return $n;
    }
    /** 묶음에서 빼거나 묶음을 바꿀 때 — 묶음을 따라 붙었던 연결(pg)만 풂. 직접 고른 연결은 그대로 */
    public static function dropAdopt(int $libId, array $keys): void {
        foreach ($keys as $k) {
            $r = MediaLibrary::editRecord($libId, (string)$k);
            if (!is_array($r) || empty($r['pg'])) continue;
            unset($r['pg'], $r['pin'], $r['pin_an'], $r['pin_mt']);
            if (MediaLibrary::putEdit($libId, (string)$k, array_diff_key($r, ['t' => 1]) ? $r : null, false)) self::forgetRec($libId, (string)$k);
        }
    }
    /** ★ (2026-12-26 01:18, 740차 펜닐 승인 '개선이 필요한 것들은 알아서 안전하게') 이름 바꾸기·이동 따라가기(MediaLibrary::moveKeys) — 직접 연결한 작품의 받아 둔 기록. 옮기지 않으면 새 이름에서 다시 물어야 하고, 회차 번호 없는 파일은 드라마 번호를 영화로 물음(739차 pinTv) */
    public static function takePins(int $libId, array $edits): array {
        $o = [];
        foreach ($edits as $k => $r) {
            if (!is_array($r)) continue;
            $kd = !empty($r['pin']) ? 'tmdb' : (!empty($r['pin_an']) ? 'an' : (!empty($r['pin_mt']) ? 'mt' : ''));
            if ($kd === '') continue;
            $rec = self::fullRec($kd, $libId, (string)$k, self::storeGet($kd . '_' . $libId, (string)$k));
            if (is_array($rec) && !empty($rec['ok']) && empty($rec['lite'])) $o[(string)$k] = [$kd, $rec];
        }
        return $o;
    }
    public static function putPins(int $a, int $b, array $m, array $net, bool $keep = false): void {   // 741차 $keep: 옛 자리의 것도 남김
        if (!$keep) self::forgetMany($a, array_keys($net));
        foreach ($net as $k0 => [$kd, $rec]) self::putRec($kd, $b, (string)$m[$k0], $rec);
        foreach (glob(self::dataDir() . '/media_meta/left_' . $b . '_*.json') ?: [] as $x) @unlink($x);
    }
    /** AniList 작품 번호로 자세히(anPick 과 같은 모양) */
    private static function anById(int $id): array {
        if ($id <= 0) return ['ok' => false];
        $gql = 'query ($id: Int) { Media(id: $id, type: ANIME) { id idMal format episodes duration seasonYear startDate { year } '
             . 'title { romaji english native } synonyms coverImage { extraLarge large } bannerImage description(asHtml: false) genres averageScore studios(isMain: true) { nodes { name } } } }';
        $err = false;
        $res = self::anPost($gql, ['id' => $id], $err);
        if ($err) return ['ok' => false, 'err' => true];
        return is_array($res['Media'] ?? null) && (int)($res['Media']['id'] ?? 0) === $id ? self::anBuild($res['Media']) : ['ok' => false];
    }
    /** 이 작품을 AniList 작품 번호로 받아 저장(직접 고름 — pin 표시: 다시 받을 때도 검색 없이 그 번호로) */
    public static function pinAn(array $lib, string $key, int $id): array {
        $rec = self::anById($id);
        if (empty($rec['ok'])) return $rec;
        $rec['t'] = time(); $rec['qv'] = self::AN_QV; $rec['skv'] = 1; $rec['pin'] = 1; $rec['pa'] = $id; $rec['kv'] = self::AN_KV;
        self::anPut((int)$lib['id'], $key, $rec);
        foreach (glob(self::dataDir() . '/media_meta/left_' . (int)$lib['id'] . '_*.json') ?: [] as $x) @unlink($x);
        return $rec;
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
        return ['ok' => true, 'n' => $n, 'r18' => self::r18Test()];   // ★ (2026-12-14 13:51, 585차 펜닐 요청 'MetaTube 가 일본 지역 제한으로 못 가져오는 JAV 정보를 보완' · 결정: R18.dev 공개 JSON 을 직접(다른 프로젝트 코드는 안 씀)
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
        if ($kind === 'an') return self::pruneMisses(self::storeFiles('an_')) + self::pruneMarks(self::anImgDir());   // ★ (2026-12-12 10:34, 547차 펜닐 요청 '섞는 방식에 Shoko 도 쓸 수 있게') Shoko 연결 시험이 되면 애니 못 찾음 기록도
        return 0;
    }

    /**
     * ★ (2026-12-18 10:40, 653차 펜닐 요청 '연결을 하려면 cacert.pem 이 있어야 — 설정 방법·생성, 서버 환경에 따라 자동으로 알려 주기' · 펜닐 결정: 관리 창에 경고 줄 · 복사용 명령 한 줄)
     *   인터넷 정보 접속(TMDB·Fanart·R18·AniList·음악)에서 인증서 확인 실패(curl 35·51·53·58·60·77·83)가 나면 data/media_ssl.flag 를 남김(1분에 한 번만 씀) → 관리 창에 경고.
     *   지우기: 보안 연결 시험(tlsProbe — 설정 도우미를 열 때·서버 자동 확인 때 표시가 있으면)·[연결 시험]이 되면. php.ini·서버 파일은 손대지 않음
     */
    const SSL_ERRS = [51, 60, 77, 83];   // ★ (2026-12-18 11:11, 655차 점검 재현 — 인증서는 정상인데 핸드셰이크 중 끊긴 곳(curl 35 — 막힘·프록시)을 '인증서 문제'로 경고했음) 인증서 확인 실패만: 51 상대 인증서·60 발급자(cacert.pem 없음)·77 인증서 파일 못 읽음·83 발급자 확인. 35·53·58(연결 끊김·엔진·내 인증서)은 뺌
    private static function sslFlag(): string { return self::dataDir() . '/media_ssl.flag'; }
    public static function sslSeen(int $cerr): void {
        if (!$cerr || !in_array($cerr, self::SSL_ERRS, true)) return;
        $f = self::sslFlag();
        clearstatcache(true, $f);
        if (!is_file($f) || time() - (int)@filemtime($f) > 60) @touch($f);
    }
    public static function sslWarn(): bool { return is_file(self::sslFlag()); }
    public static function sslClear(): void { $f = self::sslFlag(); if (is_file($f)) @unlink($f); }
    /** ★ (2026-12-18 10:57, 654차) php_uname('v') 에서 윈도 빌드 번호('build 17763 (Windows Server 2019 …)' → 17763) — 못 읽으면 0 */
    public static function winBuild(string $v): int { return preg_match('~\bbuild\s+(\d{4,6})~i', $v, $m) ? (int)$m[1] : 0; }
    /** ★ (2026-12-18 10:57, 654차) /etc/os-release 의 ID·ID_LIKE 로 꾸러미 관리자 — 모르면 '' */
    public static function pkgOf(string $rel): string {
        $ids = [];
        foreach (['ID', 'ID_LIKE'] as $k) if (preg_match('~^' . $k . '=["\']?([^"\'\r\n]*)~m', $rel, $m)) foreach (preg_split('~\s+~', strtolower(trim($m[1]))) as $x) if ($x !== '') $ids[] = $x;
        $map = ['alpine' => 'apk', 'debian' => 'apt', 'ubuntu' => 'apt', 'fedora' => 'dnf', 'rhel' => 'dnf', 'centos' => 'dnf', 'rocky' => 'dnf', 'almalinux' => 'dnf', 'amzn' => 'yum', 'suse' => 'zypper', 'opensuse' => 'zypper', 'sles' => 'zypper', 'arch' => 'pacman', 'manjaro' => 'pacman'];
        foreach ($ids as $x) {
            if (isset($map[$x])) return $map[$x];
            if (strpos($x, 'opensuse') === 0) return 'zypper';
        }
        return '';
    }
    /** 보안 연결 시험 — 'ok'(인증서 확인됨) · 'ssl'(인증서 확인 실패) · 'net'(인터넷 자체가 안 됨 — 인증서는 판단 못 함). 키 없이 TMDB 주소에 머리만 물음 */
    public static function tlsProbe(): string {
        if (!function_exists('curl_init')) return 'net';
        $ch = curl_init(defined('MEDIA_NET_TLS_PROBE') ? (string)MEDIA_NET_TLS_PROBE : 'https://api.themoviedb.org/3/configuration');   // 시험에서만 다른 주소
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_NOBODY => true, CURLOPT_TIMEOUT => 6, CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_USERAGENT => 'FileStation/' . (defined('APP_VERSION') ? APP_VERSION : '5'),
        ]);
        curl_exec($ch);
        $cerr = curl_errno($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if (in_array($cerr, self::SSL_ERRS, true)) { self::sslSeen($cerr); return 'ssl'; }
        if ($cerr || $code === 0) return 'net';
        self::sslClear();
        return 'ok';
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
        // ★ (2026-12-12 11:50, 548차 펜닐 요청 'Shoko 연결 시험·설정 방법 등 추가') 이 서버의 Shoko 기본 자리(127.0.0.1:8111)에 Shoko 가 대답하는지(누구나 보는 판 정보만 — 키 없음)
        $skRun = '';
        $fp = @fsockopen('127.0.0.1', 8111, $en, $es, 0.25);
        if ($fp) {
            @stream_set_timeout($fp, 1);
            @fwrite($fp, "GET /api/v3/Init/Version HTTP/1.0\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n");
            $raw = '';
            while (!feof($fp) && strlen($raw) < 8192) { $piece = @fread($fp, 4096); if ($piece === false || $piece === '') break; $raw .= $piece; }
            @fclose($fp);
            if (preg_match('~^HTTP/\S+ 200~', $raw) && preg_match('~"Server"\s*:\s*\{[^}]*"Version"\s*:\s*"([^"]{1,30})"~', $raw, $vm)) $skRun = $vm[1];
        }
        // ★ (2026-12-18 10:57, 654차 펜닐 요청 '서버의 환경에 맞게 보여 주는 거지? → 알아서 개선') 윈도 빌드(curl.exe 는 빌드 17063 부터 기본 — 그 전은 PowerShell 로 받기) · 리눅스 배포판의 꾸러미 관리자(apt·dnf·yum·apk·zypper·pacman)
        $winBuild = $os === 'win' && function_exists('php_uname') ? self::winBuild((string)php_uname('v')) : 0;   // ★ (2026-12-18 11:11, 655차 점검 재현 — php.ini disable_functions 에 php_uname 이 있으면 도우미 전체가 오류) 막혀 있으면 '모름'
        $pkg = $os === 'linux' ? self::pkgOf((string)@file_get_contents('/etc/os-release', false, null, 0, 8192)) : '';
        $tls = self::tlsProbe();   // ★ (2026-12-18 10:40, 653차 펜닐 요청 'cacert.pem — 서버 환경에 따라 자동으로 알려 주기') 실제 보안 연결 시험 — 파일이 있어도 오래돼 안 되면·리눅스에 인증서 묶음이 없으면도 알아냄
        return [
            'win_build' => $winBuild,   // 654차: 0 = 모름(윈도가 아니거나 못 읽음)
            'pkg' => $pkg,              // 654차: '' = 모름(리눅스가 아니거나 못 읽음)
            'tls' => $tls,
            'ca_why' => $ca === '' ? 'unset' : (is_file($ca) ? 'bad' : 'missing'),   // 653차: 안 될 때 까닭(지정 안 됨·지정한 파일 없음·파일로 확인 실패)
            'sk_running' => $skRun,
            'os' => $os,
            'in_docker' => is_file('/.dockerenv'),
            'oo' => $oo,
            'ports' => $ports,
            'port' => $suggest ?: 8090,
            'mt_running' => $mtPort,
            'ca_ok' => $tls === 'ok' || ($tls !== 'ssl' && ($os !== 'win' || ($ca !== '' && is_file($ca)))),   // 653차: 시험이 되면 됨·인증서로 안 되면 안 됨·인터넷이 안 되면 종전처럼 파일로 판단
            'ca_set' => $ca !== '',
            'php_ini' => $ini,
            'pem' => $os === 'win' ? ($ca !== '' ? $ca : (($ini !== '' ? dirname($ini) : 'C:\\php') . '\\extras\\ssl\\cacert.pem')) : '',   // 653차: 이미 지정된 자리가 있으면 그 자리에 다시 받음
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
        self::sslSeen($cerr);   // ★ (2026-12-18 10:40, 653차 펜닐 요청 'cacert.pem — 서버 환경에 따라 자동으로 알려 주기') 인증서 확인 실패면 관리 창에 경고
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
        self::sslClear();   // ★ (2026-12-18 10:40, 653차) 보안 연결이 됨 — 인증서 경고 지움
        return ['ok' => true];
    }

    private static bool $imgOnly = false;   // 723차: 켜져 있으면 위아래 그림 보내기 함수들이 받아서 저장만 하고 보내지 않음
    /** ★ (2026-12-23 08:22, 723차 펜닐 제보 '스크롤하면 이미지 없는 표시로 있다가 로딩·생성하네 — 원래 백그라운드로 자동으로 되라고 한 거 아니었나') 표지 하나 미리 받아 두기(MediaAuto::thumbRun) — $k: p(MetaTube·R18.dev) · ap(애니) */
    public static function warmImg(int $libId, string $key, string $k, int $i = 0): bool {   // 724차: 배경(b·ab)·배우 사진(a)도
        self::$imgOnly = true;
        try { return ($k === 'ap' || $k === 'ab') ? self::serveAnImg($libId, $key, $k) : self::serveImg($libId, $key, $k, $i); }
        catch (\Throwable $e) { return false; }
        finally { self::$imgOnly = false; }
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
        if ($prov === 'R18.dev') return self::serveR18Img($d, $k, $i);   // ★ (2026-12-14 13:51, 585차 펜닐 요청 'MetaTube 가 일본 지역 제한으로 못 가져오는 JAV 정보를 보완' · 결정: R18.dev 공개 JSON 을 직접(다른 프로젝트 코드는 안 씀) R18.dev 기록은 그 그림 주소로(MetaTube 에 묻지 않음)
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
        if (self::$imgOnly) return true;   // 723차: 미리 받기 — 저장만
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
        if (self::$imgOnly) return true;   // 723차: 미리 받기 — 저장만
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
    // ===================================================================================
    // ★ (2026-12-12 10:04, 546차 펜닐 요청 '애니도 처리 — 섞는 방식(AniList + TMDB 한국어 보충), Shoko 도 쓸 수 있게' · 펜닐 결정: 정보처는 체크 + 순서)
    //   라이브러리 설정 an=1(애니 켬) · an_first=1(애니 먼저 — 0 이면 TMDB 먼저). 영화·TV 방식 라이브러리만. MetaTube 는 품번이 있는 파일만이라 늘 맨 앞.
    //   찾기: 파일 이름(시리즈는 시리즈 이름)에서 애니식 표시([그룹]·화질·코덱·CRC·' - 04' 회차)를 뺀 제목으로 AniList 검색 → 제목(로마자·영어·일본어·다른 이름)이
    //   거의 같은 작품만 고름(못 고르면 '못 찾음' — 엉뚱한 연결보다 없음). 고른 작품의 영어·로마자 제목으로 TMDB 를 한 번 더 찾아 한국어 제목·줄거리가 있으면 덧씌움.
    //   AniList 는 키가 없고 분당 30번(장애 중 한도) — 서버 전체에서 2.1초에 한 번, 같은 검색어는 하루 동안 기억(한 시리즈 여러 화는 한 번만 물음).
    //   기록: an_<라이브러리>(조각) · 자세한 정보는 작품 파일(an_<라이브러리>/) · 그림은 FileStation 이 대신 받아 둠(media_meta/animg, AniList 그림 서버만)
    //   (2026-12-12 10:04 확인: AniList 비상업 무료·보관/대량 수집 금지 — 작품마다 받는 이 방식은 괜찮음, 한도 문서 https://docs.anilist.co/guide/rate-limiting)
    // ===================================================================================
    const AN_QV = 1;
    const AN_KV = 2;   // ★ (2026-12-18 09:54, 652차 펜닐 요청 'AniList 도 배경이 멀쩡한 것도 있는데 없는 것도 많음 — TMDB·MetaTube 기준으로' · 펜닐 결정: 일본어 원제로도·TV/영화 둘 다·성인 작품도) TMDB 보충 찾는 방법 판 — 배경이 없는 AniList 기록은 이 판보다 낮으면 다시 물음
    const AN_GAP = 2.1;
    private static $anSkip = false;
    private static $anCalls = 0;
    /** 이 라이브러리가 애니 정보를 쓰는지 */
    public static function anLib(array $lib): bool {
        return !empty($lib['an']) && in_array((string)($lib['type'] ?? ''), ['movie', 'tv'], true) && function_exists('curl_init');
    }
    private static function anFirst(array $lib): bool { return !empty($lib['an_first']); }
    /**
     * ★ (2026-12-13 10:43, 572차 펜닐 제보 'h-ani 인데 일본어 제목이 제대로 안 나옴' · 571차 '결정 필요' → 알아서 안전하게) 보일 제목 —
     *   성인 애니(AniList 장르 Hentai — Shoko 기록은 장르가 없어 종전 그대로)는 영어·로마자('Kangoku: Injoku no Jikkentou')보다 일본어 원제('姦獄 〜淫辱の実験棟〜')가 알아보기 쉬움.
     *   TMDB 한국어 제목이 있으면(ko) 종전처럼 한국어, 원제가 없으면 종전처럼. 일반 애니는 그대로(영어·로마자). 받아 둔 기록에도 바로(다시 받지 않음)
     */
    private static function anShowTitle(array $d): string {
        $t = (string)($d['title'] ?? '');
        if (!empty($d['ko'])) return $t;
        $na = trim((string)($d['original_title'] ?? ''));
        if ($na === '' || !in_array(self::AN_GENRE['Hentai'], (array)($d['genres'] ?? []), true)) return $t;
        return $na;
    }
    private static function anRec(int $libId, string $key) { return self::storeGet('an_' . $libId, $key); }
    private static function anPut(int $libId, string $key, array $rec): void { self::putRec('an', $libId, $key, $rec); }
    private static function anUrl(): string { return defined('MEDIA_NET_ANILIST_URL') ? (string)MEDIA_NET_ANILIST_URL : 'https://graphql.anilist.co'; }
    private static function anImgDir(): string { return self::dataDir() . '/media_meta/animg'; }
    private static function anDue($rec, array $it = []): bool {
        if (!is_array($rec)) return true;
        if (!empty($it['njt']) && !empty($rec['ok']) && empty($rec['pin']) && empty($rec['pa'])) return true;   // ★ (2026-12-13 13:18, 578차 펜닐 요청 '줄인 제목으로 연결도 되는 문제') 파일 이름 그대로 보이는 항목의 옛 AniList 연결 — 한 번 다시(검색 없이 끝남)
        if (!empty($it['epn']) && empty($rec['err']) && empty($rec['en'])) return true;   // ★ (2026-12-12 14:05, 552차 펜닐 제보·화면 '파일명이 06.ts 인데 연결이 잘못되어 있네') 숫자 이름 회차의 옛 기록은 폴더 이름으로 한 번 다시
        if (time() - (int)($rec['t'] ?? 0) > self::ttlOf($rec)) return true;
        if (empty($rec['err']) && empty($rec['skv']) && self::skOn()) return true;   // ★ (2026-12-12 10:34, 547차 펜닐 요청 '섞는 방식에 Shoko 도 쓸 수 있게') Shoko 를 켠 뒤 아직 Shoko 에 묻지 않은 기록 — 한 번
        if (self::anKvDue($rec)) return true;   // ★ (2026-12-18 09:54, 652차 펜닐 요청 'AniList 도 배경이 멀쩡한 것도 있는데 없는 것도 많음 — TMDB·MetaTube 기준으로' · 펜닐 결정: 일본어 원제로도·TV/영화 둘 다·성인 작품도)
        return empty($rec['err']) && (int)($rec['qv'] ?? 0) < self::AN_QV;
    }
    /** ★ (2026-12-18 09:54, 652차 펜닐 요청 'AniList 도 배경이 멀쩡한 것도 있는데 없는 것도 많음 — TMDB·MetaTube 기준으로' · 펜닐 결정: 일본어 원제로도·TV/영화 둘 다·성인 작품도) 받은 기록인데 배경(AniList 배너·TMDB 배경)이 없고 TMDB 보충을 새 방법으로 아직 안 물어본 것(TMDB 키가 있을 때만) */
    private static function anKvDue($rec): bool {
        return is_array($rec) && !empty($rec['ok']) && empty($rec['err']) && (int)($rec['kv'] ?? 0) < self::AN_KV && is_array($rec['d'] ?? null) && empty($rec['d']['hb']) && empty($rec['d']['tbackdrop']) && self::tmdbOn();
    }
    /** 종전 함수(애니 없이)를 부름 */
    private static function anBase(callable $f) { self::$anSkip = true; try { return $f(); } finally { self::$anSkip = false; } }
    /** 품번이 있어 MetaTube 를 먼저 물을 항목인지 */
    private static function anMtFirst(array $lib, array $it): bool {
        return in_array(self::srcOf($lib), ['mt', 'both'], true) && self::mtOn() && empty($it['is_series']) && self::mtNum($it) !== '';
    }

    /** 애니식 이름에서 검색어와 연도 — ['제목', 연도 또는 ''] */
    public static function anTitle(array $it): array {
        $series = !empty($it['is_series']);
        $p = (string)($it['path'] ?? '');
        $src = $series ? (string)($it['title'] ?? '') : (string)preg_replace('/\.[A-Za-z0-9]{1,5}$/', '', basename(str_replace('\\', '/', $p)));
        if (!$series && !empty($it['epn'])) $src = self::epnDir($it);
        elseif (!$series && (!empty($it['epp']) || !empty($it['ept'])) && MediaLibrary::parseEpisode($src)[1] <= 0) $src = self::epTitle($it);   // ★ (2026-12-12 22:42, 561차) 'Part N'·형제 파일 회차 — 회차 앞까지가 작품 이름   // ★ (2026-12-12 14:05, 552차 펜닐 제보·화면 '파일명이 06.ts 인데 연결이 잘못되어 있네 — TMDB 영화 06(1994)') 숫자 이름 회차는 폴더 이름으로
        if ($src === '') $src = (string)($it['title'] ?? '');
        $src = str_replace('＃', '#', trim(MediaLibrary::dropTags(MediaLibrary::dropVidExt($src))));   // ★ (2026-12-13 12:59, 577차 펜닐 제보·화면 '상세·목록 제목 표시가 아직도 개선 필요') 겹친 확장자('….mp4.mp4')   // ★ (2026-12-13 01:59, 568차) '(18禁アニメ)'·'Uncensored' 같은 꼬리표 빼고 · 전각 '＃' 는 '#' 로
        // ★ (2026-12-13 10:33, 571차 펜닐 제보 'h-ani 일본어 제목') 일본어 제목 뒤의 회차 꼬리('LEVEL-1'·'STAGE.03'·'#01'·'第1話'·'前編'·'上巻'·'其の二'·'Vol.2' …)는 검색어가 아님 — 회차 파일이 한 폴더에 하나뿐이면(날짜별 폴더) 형제 규칙으로도 못 뗐음.
        //   가나·한자가 있는 이름만(영어 제목 'Level 16' 같은 것은 그대로), 떼고 남는 게 있을 때만
        if (preg_match('/[\x{3040}-\x{30FF}\x{3400}-\x{4DBF}\x{4E00}-\x{9FFF}]/u', $src)) {
            $cut = trim((string)preg_replace('/[\s._\-]+(?:(?:level|stage|file|act|round|vol(?:ume)?|part|chapter|episode|ep|scene|mission|lesson|case|night)[\s._\-]*\d{1,3}|#\s?\d{1,3}|第[0-9０-９一二三四五六七八九十]+[話话巻章幕夜回]|[前中後]編|[上中下]巻|其の[0-9一二三四五六七八九十]+)(?=[\s(\[（【]|$).*$/iu', '', $src));
            if ($cut !== '' && preg_match('/[\p{L}\p{N}]/u', $cut)) $src = $cut;
        }
        $s = $src;
        $year = '';
        // ★ (2026-12-12 16:17, 558차 펜닐 요청 '연동 룰 — plex·젤리핀·깃허브 등 규칙을 최대한 만들어 적용' · anitopy 시험 자료 135개로 잰 실패 유형, 코드는 가져오지 않고 규칙만 다시 씀)
        //   ① 대괄호 뒤 끝의 릴리스 그룹('…[1080p,BluRay]_-_THORA v2') ② 밑줄 구분('[Grp]_Toradora!_-_01') ③ 대괄호에만 제목('[52wy][SlamDunk][001]') ④ 회차 표기 더('#01'·'Vol.1'·'SP01'·'1x03'·'(9)'·'Ep05v2'·'S01E06v2'·'Episode 14 …'·'‒ 100')
        //   ⑤ 뒤 군더더기(vostfr·Dual Audio·dvd·v3 — OVA 는 제목일 때가 있어 남김) ⑥ 다른 회차 표시가 없고 [..] 가 있는 이름의 끝 번호('Bleach 225'·'No.6 01' — Movie·Part·Vol·No 뒤·00·연도는 그대로). 시즌 표시(S2·2nd Season)는 남김 — AniList 는 시즌마다 다른 작품
        $brk = (bool)preg_match('/[\[【]/u', $s);
        $s = (string)preg_replace('/[\]】)]\s*[-_]+\s*[A-Za-z0-9.&]{2,20}(?:[\s_]*v\d)?$/u', ']', $s);   // ①
        $bl = preg_match_all('/[\[【]([^\]】]*)[\]】]/u', $s, $bm) ? $bm[1] : [];
        while (preg_match('/^\s*[\[【]([^\]】]*)[\]】]\s*/u', $s, $m)) $s = substr($s, strlen($m[0]));   // 앞 [그룹]
        if (preg_match('/[\(\[]((?:19|20)\d{2})[\)\]]/', $s, $m)) $year = $m[1];
        $s = (string)preg_replace('/\[[^\]]*\]/u', ' ', $s);   // 나머지 [..] 표시(화질·CRC·자막)
        if (trim((string)preg_replace('/[\s._-]+/u', '', (string)preg_replace_callback('/\(([^()]*)\)/u', function ($m) { return preg_match('/\d{3,4}\s?x\s?\d{3,4}/i', $m[1]) || preg_match(MediaLibrary::TECH_PAREN_RE, $m[1]) ? '' : $m[0]; }, $s))) === '' && count($bl) > 1) {   // ★ (2026-12-12 16:17, 558차 펜닐 요청 '연동 룰 — plex·젤리핀·깃허브 등 규칙을 최대한 만들어 적용' · anitopy 시험 자료 135개로 잰 실패 유형, 코드는 가져오지 않고 규칙만 다시 씀) ③ 대괄호에만 제목 — 그룹(첫째) 다음의 숫자·연도·화질·코덱·자막 표시가 아닌 것(영문이 든 것 먼저)
            $cand = [];
            foreach (array_slice($bl, 1) as $b) { $b = trim(str_replace('_', ' ', (string)$b)); if ($b === '' || preg_match('/^[0-9a-f]{8}$/i', $b) /* ★ (2026-12-13 12:59, 577차 펜닐 제보·화면 '상세·목록 제목 표시가 아직도 개선 필요') CRC('0198C5BB')·기호+번호('RV_10') */ || preg_match('/^[a-z]{1,5}\s?\d{1,4}$/i', $b) || preg_match('/^[\d\s.v-]+$/i', $b) || preg_match('/\d{3,4}[px]|x26[45]|h\.?26[45]|hevc|avc|aac|ac3|flac|dts|bd ?rip|dvd ?rip|web|bluray|10bit|8bit|^(?:gb|big5|chs|cht|jpn?|eng?|sub|raw|tv|bd|dvd)(?:[_ &+](?:chs|cht|jpn?|eng?|sub|gb|big5))*$/i', $b) || mb_strlen($b, 'UTF-8') < 2) continue; $cand[] = $b; }
            if (!$cand && ($p0 = MediaLibrary::brkPick([(string)$bl[0]])) !== '') $cand[] = $p0;   // ★ (2026-12-13 12:59, 577차 펜닐 제보·화면 '상세·목록 제목 표시가 아직도 개선 필요') 뒤 칸이 모두 화질·CRC 면 첫 칸이 제목('[HHH トリプルエッチ 3rd.みゆき編][720X480][X264_AAC][0198C5BB]' — 종전 검색어 '0198C5BB')
            $lat = array_values(array_filter($cand, function ($b) { return (bool)preg_match('/[A-Za-z]{2}/', $b); }));
            if ($lat || $cand) $s = $lat ? $lat[0] : $cand[0];
        }
        if (strpos($s, '_') !== false) $s = str_replace('_', ' ', $s);   // ★ (2026-12-12 16:17, 558차 펜닐 요청 '연동 룰 — plex·젤리핀·깃허브 등 규칙을 최대한 만들어 적용' · anitopy 시험 자료 135개로 잰 실패 유형, 코드는 가져오지 않고 규칙만 다시 씀) ② 밑줄 구분
        $s = (string)preg_replace_callback('/\(([^()]*)(?:\)|$)/u', function ($m) {   // (화질·코덱·방송국…) — 연도만 있는 괄호도 뺌
            return preg_match('/\d{3,4}x\d{3,4}|\d{3,4}p|x26[45]|h\.?26[45]|hevc|avc|aac|flac|opus|ac3|dts|bd|web|dvd|tv|raw|10bit|8bit|hdr|^\s*(?:19|20)\d{2}\s*$/i', $m[1]) ? ' ' : $m[0];
        }, $s);
        if (!preg_match('/\s/', trim($s)) && preg_match('/[._]/', $s)) {   // 점·밑줄 이름(Kimi.no.Na.wa.2016.1080p…) — 영화 이름 읽기에 맡김
            $pn = MediaLibrary::parseName($s);
            $s = (string)$pn[0];
            if ($year === '' && !empty($pn[1])) $year = (string)$pn[1];
        }
        $s0 = $s;   // ★ (2026-12-12 16:17, 558차 펜닐 요청 '연동 룰 — plex·젤리핀·깃허브 등 규칙을 최대한 만들어 적용' · anitopy 시험 자료 135개로 잰 실패 유형, 코드는 가져오지 않고 규칙만 다시 씀) ④ 회차 표기를 뗐는지(⑥ 끝 번호는 뗀 것이 없을 때만)
        $s = (string)preg_replace('/^\s*(?:episode|ep|epis[oó]dio)\.?\s*\d{1,4}\s+/iu', '', $s);   // ④ 앞쪽 'Episode 14 …'
        $s = (string)preg_replace('/\s+-\s+\d{1,4}(?:v\d)?(?:\s.*)?$/u', '', $s);   // ' - 04 …' 회차
        $s = (string)preg_replace('/\s+[-‒–—]\s+\d{1,4}(?:v\d)?(?:[\s._(\[].*)?$/u', '', $s);   // ④ '- 01.DVD'·'‒ 100'
        $s = (string)preg_replace('/[\s._-]+(?:s\d{1,2}e\d{1,4}|e(?:p|pisode)?[\s._-]?\d{1,4}|第\s*\d+\s*[話话集]|제?\s*\d{1,4}\s*(?:sp\s*)?[화회])(?:[\s._-].*)?$/iu', '', $s);   // ★ (2026-12-19 10:25, 674차 펜닐 제보·화면 '아마기 브릴리언트 파크 BD-14SP화') '14SP화' 도 회차 꼬리로 뗌(SP = 특별편)
        $s = (string)preg_replace('/[\s._-]+(?:s\d{1,2}e\d{1,4}|e(?:p|pisode)?[\s._-]?\d{1,4}|epis[oó]dio\s*\d{1,4})v\d(?:[\s._-].*)?$/iu', '', $s);   // ④ 'Ep05v2'·'S01E06v2'·'Episódio 1'
        $s = (string)preg_replace('/\s+epis[oó]dio\s*\d{1,4}(?:\s.*)?$/iu', '', $s);
        $s = (string)preg_replace('/\s+#\d{1,4}(?:v\d)?(?:\s.*)?$/u', '', $s);   // ④ '#01'
        $s = (string)preg_replace('/[\s-]+(?:sp|ova|oad|ona)\s?\d{1,3}(?:v\d)?(?:\s.*)?$/iu', '', $s);   // ④ 'SP01'·'OVA 01'
        $s = (string)preg_replace('/[\s-]+vol\.?\s?\d.*$/iu', '', $s);   // ④ 'Vol.1'
        $s = (string)preg_replace('/[\s-]+\d{1,2}x\d{1,3}(?:\s.*)?$/u', '', $s);   // ④ '1x03'
        $s = (string)preg_replace('/\s*\(\d{1,3}\)\s*$/u', '', $s);   // ④ '(9)'
        $cut = $s !== $s0;
        $s = (string)preg_replace('/[\s._-]+(?:1080p|720p|2160p|480p|bluray|bdrip|web-?dl|webrip|x26[45]|hevc).*$/i', '', $s);
        $s = trim((string)preg_replace('/\s+/u', ' ', $s), " \t-_.([");
        $s = trim((string)preg_replace('/(?:\s+(?:vostfr|vosta|multi|dual audio|hd|sd|dvd|dvdrip|raw|eng|subs?|dubbed|v\d))+$/iu', '', $s));   // ★ (2026-12-12 16:17, 558차 펜닐 요청 '연동 룰 — plex·젤리핀·깃허브 등 규칙을 최대한 만들어 적용' · anitopy 시험 자료 135개로 잰 실패 유형, 코드는 가져오지 않고 규칙만 다시 씀) ⑤
        if (!$cut && $brk && preg_match('/^(.*\S)\s+(\d{1,4})(?:\s?v\d)?$/iu', $s, $m) && $m[2] !== '00' && !preg_match('/^(?:19|20)\d{2}$/', $m[2]) && !preg_match('/(?:^|\s)(?:movie|part|vol\.?|no\.?|chapter|season)$/iu', $m[1]) && preg_match('/\p{L}/u', $m[1])) $s = $m[1];   // ★ (2026-12-12 16:17, 558차 펜닐 요청 '연동 룰 — plex·젤리핀·깃허브 등 규칙을 최대한 만들어 적용' · anitopy 시험 자료 135개로 잰 실패 유형, 코드는 가져오지 않고 규칙만 다시 씀) ⑥
        $s = trim($s, " \t-_.([");
        if ($year === '' && !empty($it['year'])) $year = (string)$it['year'];
        return [$s, preg_match('/^\d{4}$/', $year) ? $year : ''];
    }

    /** AniList 요청 — 서버 전체에서 AN_GAP 초에 한 번(차례가 30초보다 멀면 기다리지 않고 '접속 실패'로). 429 면 1분 쉼 */
    private static function anPost(string $query, array $vars, bool &$err, ?callable $again = null) {
        $dir = self::dataDir() . '/media_meta';
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        $lh = @fopen($dir . '/anilist_rate.lock', 'c+');
        $slot = microtime(true);
        if ($lh && flock($lh, LOCK_EX)) {
            $now = microtime(true);
            $slot = max($now, (float)stream_get_contents($lh) + self::AN_GAP);
            if ($slot > $now + 120) $slot = $now;   // 기록이 이상하면 무시
            if ($slot - $now > 30) { flock($lh, LOCK_UN); fclose($lh); $err = true; self::log('AniList 차례가 밀려 다음으로 미룸'); return null; }
            ftruncate($lh, 0); rewind($lh); fwrite($lh, sprintf('%.4f', $slot)); fflush($lh);
            flock($lh, LOCK_UN);
        }
        if ($lh) fclose($lh);
        $wait = $slot - microtime(true);
        if ($wait > 0) usleep((int)($wait * 1000000));
        if ($again && ($x = $again()) !== null) return ['again' => $x];   // 기다리는 사이 다른 요청(자동 받기 등)이 같은 것을 받아 두었으면 묻지 않음
        self::$anCalls++;
        $ch = curl_init(self::anUrl());
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode(['query' => $query, 'variables' => $vars], JSON_UNESCAPED_UNICODE),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'], CURLOPT_TIMEOUT => 15, CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_MAXFILESIZE => 4194304, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
            CURLOPT_USERAGENT => 'FileStation/' . (defined('APP_VERSION') ? APP_VERSION : '5'),
        ]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $cerr = curl_errno($ch);
        self::sslSeen($cerr);   // ★ (2026-12-18 10:40, 653차 펜닐 요청 'cacert.pem — 서버 환경에 따라 자동으로 알려 주기') 인증서 확인 실패면 관리 창에 경고
        curl_close($ch);
        if ($code === 429) {   // 한도 — 다음 차례를 1분 뒤로
            $lh = @fopen($dir . '/anilist_rate.lock', 'c+');
            if ($lh && flock($lh, LOCK_EX)) { ftruncate($lh, 0); rewind($lh); fwrite($lh, sprintf('%.4f', microtime(true) + 60 - self::AN_GAP)); fflush($lh); flock($lh, LOCK_UN); }
            if ($lh) fclose($lh);
        }
        if ($cerr || $body === false || $code === 0 || $code >= 500 || $code === 429 || $code === 403) {
            $err = true;
            self::log('AniList 접속 실패 HTTP ' . $code . ' curl ' . $cerr);
            return null;
        }
        $j = json_decode((string)$body, true);
        if (!is_array($j)) { $err = true; return null; }
        if ($code !== 200) return null;   // 400·404 — 검색어 문제(못 찾음)
        return is_array($j['data'] ?? null) ? $j['data'] : null;
    }

    const AN_GENRE = ['Action' => '액션', 'Adventure' => '모험', 'Comedy' => '코미디', 'Drama' => '드라마', 'Ecchi' => '에치', 'Fantasy' => '판타지', 'Horror' => '공포',
        'Mahou Shoujo' => '마법소녀', 'Mecha' => '메카', 'Music' => '음악', 'Mystery' => '미스터리', 'Psychological' => '심리', 'Romance' => '로맨스', 'Sci-Fi' => 'SF',
        'Slice of Life' => '일상', 'Sports' => '스포츠', 'Supernatural' => '초자연', 'Thriller' => '스릴러', 'Hentai' => '성인'];

    /** 제목 후보 중 검색어와 가장 닮은 정도(두 제목이 같은 비율) */
    private static function anSim(string $q, array $m): float {
        $best = 0.0;
        $names = array_merge([(string)($m['title']['romaji'] ?? ''), (string)($m['title']['english'] ?? ''), (string)($m['title']['native'] ?? '')], array_map('strval', (array)($m['synonyms'] ?? [])));
        foreach ($names as $n) { if ($n === '') continue; $best = max($best, self::titleSim($q, $n)[1]); }
        return $best;
    }

    /** AniList 에서 찾아 고름 → ['ok'=>bool,'err'=>bool,'d'=>[...]] — 검색 결과 목록은 같은 검색어면 하루 기억(영화·TV 라이브러리·여러 화가 함께 씀), 고르기는 그때마다 */
    private static function anFetch(string $q, string $year, bool $wantTv, bool $viaKo = true): array {
        // ★ (2026-12-13 01:18, 566차 펜닐 요청 '한글·영어·일본어 이름 모두 — 번역 같은 것') AniList 에는 한국어 제목이 없어 한글 이름은 못 찾았음 — 못 찾으면 TMDB(키가 있을 때)에서 한국어 제목으로
        //   그 작품을 찾아 원제(일본어 등)로 AniList 를 한 번 더 찾음(한국어 정보 보충과 같은 TMDB 사용). 한글 이름이 아니거나 이미 찾았으면 종전과 같음
        if ($viaKo && preg_match('/[\x{AC00}-\x{D7A3}\x{1100}-\x{11FF}\x{3130}-\x{318F}]/u', $q) && self::tmdbOn()) {
            $r0 = self::anFetch($q, $year, $wantTv, false);
            if (!empty($r0['ok']) || !empty($r0['err'])) return $r0;
            $alt = self::tmdbOrigOf($q, $year, $wantTv);
            if ($alt === null) return ['ok' => false, 'err' => true];
            foreach ($alt as $aq) { $r1 = self::anFetch($aq, $year, $wantTv, false); if (!empty($r1['ok']) || !empty($r1['err'])) return $r1; }
            return $r0;
        }
        $mk = md5(mb_strtolower(trim($q), 'UTF-8'));
        $memoOf = function () use ($mk) { $mm = self::storeGet('anq_0', $mk); return is_array($mm) && is_array($mm['l'] ?? null) && time() - (int)($mm['t'] ?? 0) < self::MISS_TTL && (int)($mm['qv'] ?? 0) >= self::AN_QV ? $mm['l'] : null; };
        $list = $memoOf();
        if ($list === null) {
            $gql = 'query ($q: String) { Page(perPage: 10) { media(search: $q, type: ANIME, sort: SEARCH_MATCH) { id idMal format episodes duration seasonYear startDate { year } '
                 . 'title { romaji english native } synonyms coverImage { extraLarge large } bannerImage description(asHtml: false) genres averageScore studios(isMain: true) { nodes { name } } } } }';
            $err = false;
            $res = self::anPost($gql, ['q' => self::cut($q, 120)], $err, $memoOf);
            if ($err) return ['ok' => false, 'err' => true];
            if (is_array($res) && array_key_exists('again', $res)) return self::anPick($q, $year, $wantTv, (array)$res['again']);
            $list = [];
            foreach (array_slice(is_array($res['Page']['media'] ?? null) ? $res['Page']['media'] : [], 0, 10) as $m) {
                if (!is_array($m)) continue;
                if (isset($m['description'])) $m['description'] = mb_substr((string)$m['description'], 0, 3000, 'UTF-8');
                $list[] = $m;
            }
            self::storePut('anq_0', $mk, ['t' => time(), 'qv' => self::AN_QV, 'l' => $list]);
        }
        return self::anPick($q, $year, $wantTv, $list);
    }
    private static function anPick(string $q, string $year, bool $wantTv, array $list): array {
        $best = null; $bs = 0.0;
        foreach ($list as $m) {
            if (!is_array($m) || (int)($m['id'] ?? 0) <= 0) continue;
            $sc = self::anSim($q, $m);
            if ($sc < 0.75) continue;   // 거의 같은 제목만
            $fmt = (string)($m['format'] ?? '');
            $isTv = in_array($fmt, ['TV', 'TV_SHORT', 'ONA', 'OVA', 'SPECIAL'], true);
            if ($isTv === $wantTv) $sc += 0.05;
            $my = (int)($m['seasonYear'] ?? ($m['startDate']['year'] ?? 0));
            if ($year !== '' && $my > 0) $sc -= abs($my - (int)$year) <= 1 ? 0 : 0.3;
            if ($sc > $bs) { $bs = $sc; $best = $m; }
        }
        if (!$best || $bs < 0.75) { self::log('AniList 못 찾음 ' . self::cut($q, 60) . ' (결과 ' . count($list) . '개)'); return ['ok' => false]; }
        return self::anBuild($best);   // ★ (2026-12-12 23:18, 562차) 고른 작품으로 기록 만들기를 떼어 냄(직접 고른 번호 anById 도 씀 — 내용은 종전 그대로)
    }
    private static function anBuild(array $m): array {
        $en = self::cut($m['title']['english'] ?? '', 300);
        $ro = self::cut($m['title']['romaji'] ?? '', 300);
        $na = self::cut($m['title']['native'] ?? '', 300);
        $d = ['an_id' => (int)$m['id'], 'title' => $en !== '' ? $en : ($ro !== '' ? $ro : $na), 'romaji' => $ro, 'format' => self::cut($m['format'] ?? '', 20)];
        if ($na !== '') $d['original_title'] = $na;
        if ((int)($m['idMal'] ?? 0) > 0) $d['mal_id'] = (int)$m['idMal'];
        $y = (int)($m['seasonYear'] ?? ($m['startDate']['year'] ?? 0));
        if ($y > 1900) $d['year'] = $y;
        $desc = trim((string)preg_replace(['~<br\s*/?>~i', '~<[^>]+>~', '~\(Source:[^)]*\)~i'], ["\n", '', ''], (string)($m['description'] ?? '')));
        if ($desc !== '') $d['plot'] = mb_substr(html_entity_decode($desc, ENT_QUOTES | ENT_HTML5, 'UTF-8'), 0, 4000, 'UTF-8');
        $g = [];
        foreach ((array)($m['genres'] ?? []) as $x) { $x = (string)$x; $g[] = self::AN_GENRE[$x] ?? self::cut($x, 40); if (count($g) >= 12) break; }
        if ($g) $d['genres'] = $g;
        if ((int)($m['averageScore'] ?? 0) > 0) $d['rating'] = number_format(min(100, (int)$m['averageScore']) / 10, 1, '.', '');
        if ((int)($m['episodes'] ?? 0) > 0) $d['ep_total'] = (int)$m['episodes'];
        if ((int)($m['duration'] ?? 0) > 0 && ($m['format'] ?? '') === 'MOVIE') $d['runtime'] = (int)$m['duration'];
        $st = (string)($m['studios']['nodes'][0]['name'] ?? '');
        if ($st !== '') $d['studio'] = self::cut($st, 120);
        $cv = (string)($m['coverImage']['extraLarge'] ?? ($m['coverImage']['large'] ?? ''));
        if (self::anImgOk($cv)) { $d['au_p'] = $cv; $d['hp'] = 1; }
        $bn = (string)($m['bannerImage'] ?? '');
        if (self::anImgOk($bn)) { $d['au_b'] = $bn; $d['hb'] = 1; }
        self::anKoFill($d, 'ko' . (int)$m['id'], [$en, $ro], $na);   // 547차: 떼어 냄(Shoko 도 씀)
        return ['ok' => true, 'd' => $d];
    }
    /** ★ (2026-12-12 10:34, 547차) TMDB 한국어 보충 — 546차 anPick 에 있던 것을 그대로 떼어 냄(Shoko 작품에 TMDB 번호가 없을 때도 씀). $qs: 영어·로마자 제목, $na: 일본어 원제 */
    private static function anKoFill(array &$d, string $km, array $qs, string $na): void {
        // TMDB 한국어 보충 — 영어·로마자 제목으로 찾아 일본어 원제가 같거나(또는 제목이 거의 같고) 연도가 1년 안이면 한국어 제목·줄거리
        $kmo = self::tmdbOn() ? self::storeGet('anq_0', $km) : null;
        if (is_array($kmo) && is_array($kmo['k'] ?? null) && time() - (int)($kmo['t'] ?? 0) < self::MISS_TTL && (int)($kmo['v'] ?? 0) >= self::AN_KV) {   // ★ (2026-12-18 09:54, 652차 펜닐 요청 'AniList 도 배경이 멀쩡한 것도 있는데 없는 것도 많음 — TMDB·MetaTube 기준으로' · 펜닐 결정: 일본어 원제로도·TV/영화 둘 다·성인 작품도) 찾는 방법이 바뀐 판(v) 전 기억은 쓰지 않음
            foreach ($kmo['k'] as $kk => $kv) { if ($kk === 'tbackdrop' && !empty($d['hb'])) continue; $d[$kk] = $kv; }
        } elseif (self::tmdbOn()) {
            // ★ (2026-12-18 09:54, 652차 펜닐 요청 'AniList 도 배경이 멀쩡한 것도 있는데 없는 것도 많음 — TMDB·MetaTube 기준으로' · 펜닐 결정: 일본어 원제로도·TV/영화 둘 다·성인 작품도)
            //   종전: 영어·로마자 제목으로만, 형식대로 한 종류(MOVIE 면 영화, 나머지는 TV)만, 성인 제외 → AniList 배너가 없는 작품의 TMDB 배경을 많이 놓침.
            //   이제: 영어·로마자 → 일본어 원제 순으로 묻고, 그 종류에서 못 찾으면 다른 종류(TV↔영화 — OVA·ONA·스페셜이 영화로 올라간 것 등)에서도. 성인 애니(장르 Hentai — 572차와 같은 판정)만 성인 포함.
            //   맞는지 보는 규칙(원제 95%·제목 90%·연도 ±1)은 그대로
            $tv0 = $d['format'] !== 'MOVIE';
            $adult = in_array(self::AN_GENRE['Hentai'], (array)($d['genres'] ?? []), true);
            $d0 = $d;
            $tErr = false;
            foreach ([$tv0, !$tv0] as $tv) {
            foreach (array_values(array_unique(array_filter(array_merge($qs, [$na])))) as $tq) {
                $te = false;
                $tr = self::tmdbGet($tv ? '/search/tv' : '/search/movie', ['query' => $tq, 'language' => 'ko-KR', 'include_adult' => $adult ? 'true' : 'false'], $te);
                if ($te) { $tErr = true; break 2; }
                $hit = null;
                foreach (array_slice((array)($tr['results'] ?? []), 0, 10) as $x) {
                    if (!is_array($x) || (int)($x['id'] ?? 0) <= 0) continue;
                    $xo = (string)($x[$tv ? 'original_name' : 'original_title'] ?? '');
                    $xn = (string)($x[$tv ? 'name' : 'title'] ?? '');
                    $xy = (int)substr((string)($x[$tv ? 'first_air_date' : 'release_date'] ?? ''), 0, 4);
                    $same = ($na !== '' && self::titleSim($xo, $na)[1] >= 0.95) || self::titleSim($xo, $tq)[1] >= 0.9 || self::titleSim($xn, $tq)[1] >= 0.9;
                    if (!$same || (!empty($d['year']) && $xy > 0 && abs($xy - (int)$d['year']) > 1)) continue;
                    $hit = $x; break;
                }
                if (!$hit) continue;
                $d['tmdb_id'] = (int)$hit['id'];
                $d['tmdb_type'] = $tv ? 'tv' : 'movie';
                $kn = self::cut($hit[$tv ? 'name' : 'title'] ?? '', 300);
                if (preg_match('/[\x{AC00}-\x{D7A3}\x{1100}-\x{11FF}\x{3130}-\x{318F}]/u', $kn)) { $d['title'] = $kn; $d['ko'] = 1; }   // ★ (2026-12-13 10:16, 570차 569차 '결정 필요'·재현) 한글 판정은 한글 글자 범위로 — \p{Hangul} 은 '・'·'。'·'「」'·'『』'·'【】'·'〜' 도 한글로 봄
                $ko = trim((string)($hit['overview'] ?? ''));
                if ($ko !== '' && preg_match('/[\x{AC00}-\x{D7A3}\x{1100}-\x{11FF}\x{3130}-\x{318F}]/u', $ko)) { $d['plot'] = mb_substr($ko, 0, 4000, 'UTF-8'); $d['ko'] = 1; }   // ★ (2026-12-13 10:16, 570차) 한글 글자 범위로
                if (empty($d['hb']) && self::img($hit['backdrop_path'] ?? '') !== '') $d['tbackdrop'] = self::img($hit['backdrop_path']);
                break 2;
            }
            }
            if (!$tErr) { $kd = []; foreach (['tmdb_id', 'tmdb_type', 'title', 'plot', 'ko', 'tbackdrop'] as $kk) if (isset($d[$kk]) && ($d[$kk] !== ($d0[$kk] ?? null))) $kd[$kk] = $d[$kk]; self::storePut('anq_0', $km, ['t' => time(), 'k' => $kd, 'v' => self::AN_KV]); }
        }
    }
    /** AniList 그림 주소인지(그 그림 서버만 — 다른 곳은 받지 않음) */
    private static function anImgOk(string $u): bool {
        return strlen($u) <= 400 && (bool)preg_match('~^https://(?:s4\.anilist\.co|img\.anili\.st)/[A-Za-z0-9_\-./]+\.(?:jpe?g|png|gif|webp)$~i', $u) && strpos($u, '..') === false;
    }

    /** 상세 — 애니 정보만(받아 둔 것이 새것이면 그대로) */
    private static function anOne(array $lib, array $it): array {
        $libId = (int)$lib['id'];
        $key = (string)($it['key'] ?? '');
        if ($key === '') return $it;
        $old = self::anRec($libId, $key);
        $rec = $old;
        $pa = MediaLibrary::netPinAn($libId, $key);   // ★ (2026-12-12 23:18, 562차 펜닐 요청 '정보 고치기에서 다른 것(MetaTube·AniList)도 직접 바꾸게') 직접 고른 AniList — 검색 없이 그 번호로(30일마다·고른 것이 바뀌면 다시 받음)
        if ($pa > 0) {
            if (!is_array($rec) || (int)($rec['pa'] ?? 0) !== $pa || time() - (int)($rec['t'] ?? 0) > self::ttlOf($rec) || self::anKvDue($rec)) {   // ★ (2026-12-18 09:54, 652차 펜닐 요청 'AniList 도 배경이 멀쩡한 것도 있는데 없는 것도 많음 — TMDB·MetaTube 기준으로' · 펜닐 결정: 일본어 원제로도·TV/영화 둘 다·성인 작품도) 배경 없는 것은 새 방법으로 한 번 더
                $nr = self::anById($pa);
                if (!empty($nr['ok'])) { $nr['t'] = time(); $nr['qv'] = self::AN_QV; $nr['skv'] = 1; $nr['pin'] = 1; $nr['pa'] = $pa; $nr['kv'] = self::AN_KV; $rec = $nr; }
                elseif (is_array($rec) && !empty($rec['ok']) && (int)($rec['pa'] ?? 0) === $pa) $rec['t'] = time() - self::OK_TTL + self::ERR_TTL;
                else $rec = ['ok' => false, 'err' => !empty($nr['err']), 't' => time(), 'pin' => 1, 'pa' => $pa];
                self::anPut($libId, $key, $rec);
            }
        } elseif (self::anDue($rec, $it) || (is_array($rec) && !empty($rec['pin']))) {
            [$q, $y] = self::anTitle($it);
            $wantTv = !empty($it['is_series']) || (string)($lib['type'] ?? '') === 'tv' || !empty($it['epn']) || !empty($it['epp']) || !empty($it['ept']) /* ★ (2026-12-12 22:42, 561차) */ || MediaLibrary::parseEpisode((string)preg_replace('/\.[A-Za-z0-9]{1,5}$/', '', basename((string)($it['path'] ?? ''))))[1] > 0;
            $sk = self::skOn() ? self::skFetch($it) : null;   // ★ (2026-12-12 10:34, 547차 펜닐 요청 '섞는 방식에 Shoko 도 쓸 수 있게') Shoko 가 켜져 있으면 먼저(파일 경로로) — 못 찾았거나 안 되면 AniList
            if (is_array($sk) && !empty($sk['ok'])) $rec = $sk;
            else $rec = ($q === '' || self::junkName($q) || !empty($it['njt']) /* ★ (2026-12-13 13:18, 578차 펜닐 요청 '줄인 제목으로 연결도 되는 문제') */ || (!$wantTv && $y === '' && preg_match('/^\s*(?:\d{1,3}|0\d{3})\s*$/', $q))) ? ['ok' => false, 'junk' => true, 'jv' => self::JUNK_V] : self::anFetch($q, $y, $wantTv);   // ★ (2026-12-12 14:48, 555차 재검토 재현 — 554차 숫자 규칙이 TV·시리즈·회차 검색까지 막아 TV '24'·애니 '86' 을 못 찾음(553차는 찾음)) 영화 검색(파일 이름)만   // ★ (2026-12-12 14:30, 554차 펜닐 요청 '연결이 파일 이름·폴더 이름·광고 파일·의미 없는 파일(단순 숫자 등)·한/영/일 이름 — 연결이 되게 또는 안 되게 잘 돼야') 연도 없는 숫자만은 묻지 않음
            if (is_array($sk) && empty($sk['err'])) $rec['skv'] = 1;   // Shoko 에 물어봄(찾음·못 찾음)
            $rec['t'] = time();
            if (is_array($sk) && !empty($sk['err']) && !empty($rec['ok'])) $rec['t'] = time() - self::OK_TTL + 3600;   // Shoko 가 안 될 때 받은 AniList 정보는 1시간 뒤 다시(Shoko 를 다시 봄)
            if (empty($rec['err'])) { $rec['qv'] = self::AN_QV; $rec['kv'] = self::AN_KV; }   // ★ (2026-12-18 09:54, 652차 펜닐 요청 'AniList 도 배경이 멀쩡한 것도 있는데 없는 것도 많음 — TMDB·MetaTube 기준으로' · 펜닐 결정: 일본어 원제로도·TV/영화 둘 다·성인 작품도) 판
            if (!empty($it['epn']) && empty($rec['err'])) $rec['en'] = 1;   // ★ (2026-12-12 14:05, 552차 펜닐 제보·화면 '파일명이 06.ts 인데 연결이 잘못되어 있네')
            $rec = self::markMiss($rec, $old);
            if (!empty($rec['err']) && is_array($old) && !empty($old['ok'])) { $rec = $old; $rec['t'] = time() - self::OK_TTL + self::ERR_TTL; }
            $rec = self::putLate('an', $libId, $key, $rec, $pa);   // 739차 — 종전 self::anPut($libId, $key, $rec);
        }
        $rec = self::fullRec('an', $libId, $key, $rec);
        if (!is_array($rec) || empty($rec['ok']) || !is_array($rec['d'] ?? null)) return $it;
        $d = $rec['d'];
        $t = (int)($rec['t'] ?? 0);
        $it['file_title'] = (string)($it['title'] ?? '');
        foreach (['title', 'original_title', 'plot', 'genres', 'runtime', 'rating', 'studio'] as $k) if (isset($d[$k]) && $d[$k] !== '' && $d[$k] !== []) $it[$k] = $d[$k];
        if (!empty($d['title'])) $it['title'] = self::anShowTitle($d);   // ★ (2026-12-13 10:43, 572차) 성인 애니는 일본어 원제
        if (empty($it['year']) && !empty($d['year'])) $it['year'] = $d['year'];
        if (empty($it['poster']) && (!empty($d['au_p']) || !empty($d['sk_p']))) $it['mposter'] = self::imgUrl($libId, $key, 'ap', $t);   // ★ (2026-12-12 10:34, 547차 시험 재현 — Shoko 작품은 상세에 그림이 빠졌음) Shoko 그림도
        if (empty($it['fanart']) && empty($it['landscape'])) { if (!empty($d['au_b']) || !empty($d['sk_b'])) $it['mbackdrop'] = self::imgUrl($libId, $key, 'ab', $t); elseif (!empty($d['tbackdrop'])) $it['tbackdrop'] = $d['tbackdrop']; }
        $it['from_an'] = (!empty($d['via']) ? 'Shoko' : 'AniList') . (!empty($d['ko']) ? ' · TMDB 한국어' : '');   // ★ (2026-12-12 10:34, 547차 펜닐 요청 '섞는 방식에 Shoko 도 쓸 수 있게')
        $it['an_id'] = (int)($d['an_id'] ?? 0);
        if (!empty($d['ep_total'])) $it['ep_total'] = (int)$d['ep_total'];
        return $it;
    }

    /** 상세 채우기 — 순서: (품번 있으면 MetaTube) → 애니 먼저면 애니 → 종전(TMDB) / TMDB 먼저면 종전 → 못 찾았으면 애니 */
    private static function anEnrich(array $lib, array $it, bool $open): array {
        $base = function (array $x) use ($lib, $open) { return self::anBase(function () use ($lib, $x, $open) { return self::enrich($lib, $x, $open); }); };
        $key = (string)($it['key'] ?? '');
        if (!empty($it['has_nfo']) || $key === '') return $base($it);
        if (MediaLibrary::netOff((int)$lib['id'], $key)) return $it;
        if (MediaLibrary::netPinAn((int)$lib['id'], $key) > 0) return self::anOne($lib, $it);   // ★ (2026-12-12 23:18, 562차 펜닐 요청 '정보 고치기에서 다른 것(MetaTube·AniList)도 직접 바꾸게') 직접 고른 AniList
        if (MediaLibrary::netPinMt((int)$lib['id'], $key) !== '') return $base($it);   // ★ (2026-12-12 23:18, 562차 펜닐 요청 '정보 고치기에서 다른 것(MetaTube·AniList)도 직접 바꾸게') 직접 고른 MetaTube(종전 함수가 그쪽으로)
        if (MediaLibrary::netPin((int)$lib['id'], $key) > 0 || !empty($it['nofold'])) return $base($it);   // TMDB 작품을 직접 고름·품번 폴더 안 광고 파일 — 종전 그대로
        $src = self::srcOf($lib);
        if (self::anFirst($lib)) {
            if (self::anMtFirst($lib, $it)) { $m = self::enrichMt($lib, $it); if (!empty($m['from_mt'])) return $m; }
            $a = self::anOne($lib, $it);
            if (!empty($a['from_an'])) return $a;
            return $src === 'off' ? $it : $base($it);
        }
        $r = $src === 'off' ? $it : $base($it);
        if (!empty($r['from_tmdb']) || !empty($r['from_mt'])) return $r;
        $a = self::anOne($lib, $it);
        return !empty($a['from_an']) ? $a : $r;
    }

    /** 받을 때가 됐는지 — anEnrich 와 같은 순서 */
    private static function anNeedFetch(array $lib, array $it): bool {
        $key = (string)($it['key'] ?? '');
        if ($key === '' || MediaLibrary::netOff((int)$lib['id'], $key)) return false;
        $base = function () use ($lib, $it) { return self::anBase(function () use ($lib, $it) { return self::needFetch($lib, $it); }); };
        $pa = MediaLibrary::netPinAn((int)$lib['id'], $key);   // ★ (2026-12-12 23:18, 562차 펜닐 요청 '정보 고치기에서 다른 것(MetaTube·AniList)도 직접 바꾸게') 직접 고른 AniList — anOne 과 같은 판정
        if ($pa > 0) { $ar = self::anRec((int)$lib['id'], $key); return !is_array($ar) || (int)($ar['pa'] ?? 0) !== $pa || time() - (int)($ar['t'] ?? 0) > self::ttlOf($ar); }
        if (MediaLibrary::netPinMt((int)$lib['id'], $key) !== '') return $base();
        if (MediaLibrary::netPin((int)$lib['id'], $key) > 0 || !empty($it['nofold'])) return $base();
        $src = self::srcOf($lib);
        $ar = self::anRec((int)$lib['id'], $key);
        if (self::anFirst($lib)) {
            if (self::anMtFirst($lib, $it)) {
                $mr = self::mtRec((int)$lib['id'], $key);
                if (!is_array($mr) || time() - (int)($mr['t'] ?? 0) > self::ttlOf($mr) || self::mtStale($it, $mr)) return true;
                if (!empty($mr['ok'])) return false;
            }
            if (self::anDue($ar, $it)) return true;
            if (!empty($ar['ok'])) return false;
            return $src !== 'off' && $base();
        }
        if ($src !== 'off') {
            if ($base()) return true;
            if (self::anBase(function () use ($lib, $key) { return self::hasInfo($lib, $key); })) return false;
        }
        return self::anDue($ar, $it);
    }

    /** 목록 — 종전대로 입힌 뒤 애니 기록을 순서대로(애니 먼저면 TMDB 를 덮고, TMDB 먼저면 아무것도 못 받은 항목에만). MetaTube 로 받은 것은 그대로 */
    private static function anApplyCached(array $lib, array $items): array {
        $out = self::anBase(function () use ($lib, $items) { return self::applyCached($lib, $items); });
        $libId = (int)$lib['id'];
        $ac = self::storeAll('an_' . $libId);
        if (!$ac) return $out;
        $fl = MediaLibrary::netFlags($libId);
        $mtC = in_array(self::srcOf($lib), ['mt', 'both'], true) ? self::mtLoad($libId) : [];
        $first = self::anFirst($lib);
        foreach ($out as &$it) {
            $k = (string)($it['key'] ?? '');
            $r = $ac[$k] ?? null;
            if (!is_array($r) || empty($r['ok']) || !is_array($r['d'] ?? null) || isset($fl['off'][$k]) || isset($fl['pin'][$k]) || !empty($it['nofold'])) continue;
            $mr = $mtC[$k] ?? null;
            if (is_array($mr) && !empty($mr['ok']) && !self::mtStale($it, $mr) && !isset($fl['pan'][$k])) continue;   // ★ (2026-12-25 23:54, 739차 펜닐 요청 '제목 표시·묶음·상세·정보 고치기 연결 — 더 수정할 만한 게 있는가') 직접 고른 AniList 는 MetaTube 를 받아 둔 작품(품번 있는 파일)에도 — 종전엔 상세만 AniList, 목록은 MetaTube(재현)
            $got = isset($it['file_title']) || isset($it['tposter']) || isset($it['mposter']);
            if ($got && !$first && !isset($fl['pan'][$k])) continue;   // ★ (2026-12-12 23:18, 562차 펜닐 요청 '정보 고치기에서 다른 것(MetaTube·AniList)도 직접 바꾸게') 직접 고른 AniList 는 늘 입힘
            if (isset($it['file_title'])) $it['title'] = $it['file_title'];
            unset($it['tposter'], $it['tbackdrop'], $it['mposter'], $it['mbackdrop']);
            if (!empty($it['nyr'])) unset($it['year'], $it['nyr']);   // 680차: 앞 정보처(TMDB·MetaTube)가 채운 연도·장르도 제목처럼 되돌린 뒤 AniList 것으로
            if (!empty($it['ngn'])) unset($it['genres'], $it['ngn']);
            $d = $r['d'];
            $t = (int)($r['t'] ?? 0);
            if (empty($it['poster']) && (!empty($d['hp']) || !isset($d['hp']))) $it['mposter'] = self::imgUrl($libId, $k, 'ap', $t);   // ★ (2026-12-12 10:34, 547차) hp: 포스터 있음(546차 기록은 표시가 없어 종전대로)
            if (empty($it['fanart'])) { if (!empty($d['hb'])) $it['mbackdrop'] = self::imgUrl($libId, $k, 'ab', $t); elseif (!empty($d['tbackdrop'])) $it['tbackdrop'] = $d['tbackdrop']; }
            if (!empty($d['title'])) { $it['file_title'] = (string)($it['title'] ?? ''); $it['title'] = isset($d['st']) && is_string($d['st']) && $d['st'] !== '' ? $d['st'] : self::anShowTitle($d); }   /* ★ (2026-12-13 10:43, 572차) 성인 애니는 일본어 원제 — 가벼운 색인은 st */
            if (empty($it['year']) && !empty($d['year'])) { $it['year'] = $d['year']; $it['nyr'] = 1; }   // ★ (2026-12-19 13:44, 680차 펜닐 제보·화면 '목록에 연도·장르가 되는 것도 있고 안 되는 것도 — 상세에는 나옴') 상세(anOne)처럼 — 연도는 비었을 때만, 장르는 AniList 값(파일·NFO 장르가 있으면 그대로)
            if (!empty($d['genres']) && is_array($d['genres']) && (empty($it['genres']) || !empty($it['ngn']))) { $it['genres'] = array_values($d['genres']); $it['ngn'] = 1; }
        }
        unset($it);
        return $out;
    }

    /** 애니 그림 — k: ap 포스터 · ab 배경. FileStation 이 AniList 그림 서버에서 받아 두고 보냄 */
    public static function serveAnImg(int $libId, string $key, string $k): bool {
        $r = self::fullRec('an', $libId, $key, self::anRec($libId, $key));
        if (!is_array($r) || empty($r['ok']) || !is_array($r['d'] ?? null)) return false;
        $skRef = (string)($r['d'][$k === 'ap' ? 'sk_p' : ($k === 'ab' ? 'sk_b' : '-')] ?? '');
        if ($skRef !== '' && self::$imgOnly) return true;   // 723차: Shoko 는 같은 집 안 서버라 미리 받지 않음
        if ($skRef !== '') return self::serveSkImg($skRef);   // ★ (2026-12-12 10:34, 547차 펜닐 요청 '섞는 방식에 Shoko 도 쓸 수 있게') Shoko 에서 받은 작품 — 그림도 Shoko 에서
        $u = (string)($r['d'][$k === 'ap' ? 'au_p' : ($k === 'ab' ? 'au_b' : '-')] ?? '');
        if (!self::anImgOk($u)) return false;
        $dir = self::anImgDir();
        $f = self::cachePath($dir, sha1($u) . '.img');
        if (!is_file($f)) {
            if (is_file($f . '.err') && time() - (int)@filemtime($f . '.err') < self::ERR_TTL) return false;
            if (!function_exists('curl_init') || !self::cacheDir($f)) return false;
            $test = defined('MEDIA_NET_ANIMG_BASE');   // 시험 서버(MEDIA_NET_TMDB_BASE 와 같은 방식) — 그림 서버 주소의 길만 그대로
            $ch = curl_init($test ? rtrim((string)MEDIA_NET_ANIMG_BASE, '/') . (string)parse_url($u, PHP_URL_PATH) : $u);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_MAXFILESIZE => 15728640, CURLOPT_PROTOCOLS => $test ? (CURLPROTO_HTTPS | CURLPROTO_HTTP) : CURLPROTO_HTTPS, CURLOPT_USERAGENT => 'FileStation/' . (defined('APP_VERSION') ? APP_VERSION : '5')]);
            $body = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($code !== 200 || !is_string($body) || strlen($body) <= 100 || self::imgType($body) === '') {
                @touch($f . '.err');
                self::log('AniList 그림 실패 ' . $k . ' HTTP ' . $code);
                return false;
            }
            $tmp = $f . '.tmp' . getmypid();
            if (@file_put_contents($tmp, $body) === false || !@rename($tmp, $f)) { @unlink($tmp); return false; }
            @unlink($f . '.err');
            if (mt_rand(1, 50) === 1) self::cacheSweep($dir);
        } else self::cacheTouch($f);
        if (self::$imgOnly) return true;   // 723차: 미리 받기 — 저장만
        $head = (string)@file_get_contents($f, false, null, 0, 16);
        $ct = self::imgType($head);
        if ($ct === '') return false;
        while (ob_get_level()) ob_end_clean();
        header_remove('Pragma');
        header_remove('Expires');
        header('Content-Type: ' . $ct);
        header('Content-Length: ' . (int)filesize($f));
        header('Cache-Control: private, max-age=2592000');
        header('X-Content-Type-Options: nosniff');
        readfile($f);
        return true;
    }
    private static function imgType(string $b): string {
        if (strncmp($b, "\xFF\xD8\xFF", 3) === 0) return 'image/jpeg';
        if (strncmp($b, "\x89PNG", 4) === 0) return 'image/png';
        if (strncmp($b, 'GIF8', 4) === 0) return 'image/gif';
        if (strncmp($b, 'RIFF', 4) === 0 && substr($b, 8, 4) === 'WEBP') return 'image/webp';
        return '';
    }
    // ===================================================================================
    // ★ (2026-12-12 10:34, 547차 펜닐 요청 '섞는 방식(AniList + TMDB 한국어 보충)에 Shoko 도 쓸 수 있게' · 펜닐 결정: 웹하드에 문제없는 방식 — Shoko 는 선택)
    //   공통 설정에 Shoko 주소 + 아이디·비밀번호(저장 때 한 번 로그인해 받은 API 키만 저장)를 넣으면 켜짐 — 애니를 켠 라이브러리에서 AniList 보다 먼저 물음.
    //   Shoko 는 파일 내용(ED2K)으로 AniDB 와 맞춰 두므로 이름을 보지 않음: 파일 경로 끝('/폴더/파일.mkv', 대소문자 무시)으로 Shoko 의 파일을 찾고 →
    //   그 파일이 붙은 시리즈 → 시리즈 정보(AniDB 제목·줄거리·평점·방영일) · TMDB 번호가 붙어 있으면 TMDB 한국어 제목·줄거리 · 그림은 Shoko 에서.
    //   Shoko 에 없는 파일(같은 폴더를 Shoko 에 넣지 않았거나 아직 못 맞춤)·Shoko 가 꺼짐이면 AniList(이름)로.
    //   (2026-12-12 10:34 확인 — Shokofin 소스 3261aff·ShokoServer 소스 4337614: POST /api/auth {user,pass,device} → {apikey} · 머리글 apikey ·
    //    GET /api/v3/File/PathEndsWith?path=&include=XRefs · /api/v3/Series/{id}?includeDataFrom=AniDB · /api/v3/Series/{id}/Images ·
    //    그림 /api/v3/Image/{UID} (새 판) 또는 /api/v3/Image/{Source}/{Type}/{ID})
    // ===================================================================================
    private static function skUrl(): string { $u = (string)(self::settings()['sk_url'] ?? ''); return self::cleanMtUrl($u) ?? ''; }
    private static function skKey(): string { return (string)(self::settings()['sk_key'] ?? ''); }
    public static function skOn(): bool { return self::skUrl() !== '' && self::skKey() !== '' && function_exists('curl_init'); }

    /** Shoko 로그인 — API 키(못 받으면 '') */
    private static function skLogin(string $url, string $user, string $pass): string {
        if (!function_exists('curl_init')) return '';
        $ch = curl_init(rtrim($url, '/') . '/api/auth');
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode(['user' => $user, 'pass' => $pass, 'device' => 'FileStation']),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'], CURLOPT_TIMEOUT => 15, CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_MAXFILESIZE => 65536, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $j = $code === 200 ? json_decode((string)$body, true) : null;
        $k = is_array($j) ? (string)($j['apikey'] ?? '') : '';
        if ($k === '' || strlen($k) > 256 || !preg_match('/^[A-Za-z0-9._~+\/=\-]+$/', $k)) { self::log('Shoko 로그인 실패 HTTP ' . $code); return ''; }
        return $k;
    }
    /** Shoko GET — JSON(실패면 null). $err: 접속 실패·서버 오류·키 틀림 */
    private static function skGet(string $path, array $q, bool &$err) {
        $ch = curl_init(self::skUrl() . $path . ($q ? '?' . http_build_query($q, '', '&', PHP_QUERY_RFC3986) : ''));
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Accept: application/json', 'apikey: ' . self::skKey()], CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_MAXFILESIZE => 8388608, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
            CURLOPT_USERAGENT => 'FileStation/' . (defined('APP_VERSION') ? APP_VERSION : '5')]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $cerr = curl_errno($ch);
        curl_close($ch);
        if ($cerr || $body === false || $code === 0 || $code >= 500 || $code === 401 || $code === 403) {
            $err = true;
            self::log('Shoko 접속 실패 ' . preg_replace('~[^A-Za-z0-9/_\-.]~', '', substr($path, 0, 40)) . ' HTTP ' . $code . ' curl ' . $cerr);
            return null;
        }
        if ($code !== 200) return null;
        return json_decode((string)$body, true);
    }
    /** ★ (2026-12-12 11:50, 548차 펜닐 요청 'Shoko 연결 시험·설정 방법 등 추가') 저장하지 않은 주소·키로 GET(연결 시험용) */
    private static function skGetAt(string $url, string $key, string $path, bool &$err, array $q = []) {
        $hdr = ['Accept: application/json'];
        if ($key !== '') $hdr[] = 'apikey: ' . $key;
        $ch = curl_init(rtrim($url, '/') . $path . ($q ? '?' . http_build_query($q, '', '&', PHP_QUERY_RFC3986) : ''));
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $hdr, CURLOPT_TIMEOUT => 15, CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_MAXFILESIZE => 1048576, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $cerr = curl_errno($ch);
        curl_close($ch);
        if ($cerr || $body === false || $code === 0 || $code >= 500 || $code === 401 || $code === 403) { $err = true; return null; }
        return $code === 200 ? json_decode((string)$body, true) : null;
    }
    /** Shoko 그림 참조(UID 또는 출처/종류/번호) — 그림 목록에서 고른 것(Preferred 먼저) */
    private static function skImgRef($list): string {
        $pick = null;
        foreach ((array)$list as $x) { if (!is_array($x) || !empty($x['Disabled'])) continue; if (!$pick || !empty($x['Preferred'])) $pick = $x; if (!empty($x['Preferred'])) break; }
        if (!$pick) return '';
        $uid = (string)($pick['UID'] ?? '');
        if (preg_match('/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/', $uid)) return $uid;
        $src = (string)($pick['Source'] ?? ''); $typ = (string)($pick['Type'] ?? ''); $id = (int)($pick['ID'] ?? 0);
        return preg_match('/^[A-Za-z]{1,20}$/', $src) && preg_match('/^[A-Za-z]{1,20}$/', $typ) && $id > 0 ? $src . '/' . $typ . '/' . $id : '';
    }
    /** 이 항목 파일로 Shoko 에 묻기 → ['ok','err','d'] (못 찾음은 ok=false) */
    private static function skFetch(array $it): array {
        $p = (string)($it['path'] ?? '');
        if (!empty($it['is_series'])) $p = (string)(((array)($it['eps'] ?? []))[0]['path'] ?? '');   // 시리즈는 첫 화 파일로
        $p = trim(str_replace('\\', '/', $p), '/');
        if ($p === '' || !preg_match('/\.[A-Za-z0-9]{1,5}$/', $p)) return ['ok' => false];
        $seg = explode('/', $p);
        $name = (string)array_pop($seg);
        $err = false;
        $tries = $seg ? ['/' . end($seg) . '/' . $name, '/' . $name] : ['/' . $name];
        $file = null;
        foreach ($tries as $n => $q) {
            $res = self::skGet('/api/v3/File/PathEndsWith', ['path' => $q, 'include' => 'XRefs', 'limit' => 5], $err);
            if ($err) return ['ok' => false, 'err' => true];
            $res = array_values(array_filter((array)$res, 'is_array'));
            if (count($res) === 1 || ($n === 0 && $res)) { $file = $res[0]; break; }   // 이름만으로 찾을 때는 하나뿐일 때만(다른 폴더의 같은 이름 파일)
        }
        if (!$file) return ['ok' => false];
        $sid = 0;
        foreach ((array)($file['SeriesIDs'] ?? []) as $x) { $sid = (int)($x['SeriesID']['ID'] ?? 0); if ($sid > 0) break; }
        if ($sid <= 0) { self::log('Shoko 파일은 있지만 아직 작품에 안 붙음 ' . self::cut($name, 60)); return ['ok' => false]; }
        $mk = 'sk' . $sid;
        $memo = self::storeGet('anq_0', $mk);
        if (is_array($memo) && is_array($memo['d'] ?? null) && time() - (int)($memo['t'] ?? 0) < self::MISS_TTL) return ['ok' => true, 'd' => $memo['d']];
        $se = self::skGet('/api/v3/Series/' . $sid, ['includeDataFrom' => 'AniDB'], $err);
        if ($err) return ['ok' => false, 'err' => true];
        if (!is_array($se)) return ['ok' => false];
        $ad = is_array($se['AniDB'] ?? null) ? $se['AniDB'] : [];
        $d = ['via' => 'shoko', 'sk_sid' => $sid];
        $titles = (array)($ad['Titles'] ?? []);
        $tOf = function (array $langs, array $types = []) use ($titles) {
            foreach ($titles as $t) { if (!is_array($t)) continue; $l = strtolower((string)($t['Language'] ?? '')); $ty = strtolower((string)($t['Type'] ?? '')); $v = (string)($t['Name'] ?? ($t['Value'] ?? ''));
                if ($v !== '' && in_array($l, $langs, true) && (!$types || in_array($ty, $types, true))) return $v; }
            return '';
        };
        $d['title'] = self::cut((string)($se['Name'] ?? '') !== '' ? $se['Name'] : ($ad['Title'] ?? ''), 300);
        $ja = $tOf(['ja', 'jp'], ['official', 'main']);
        if ($ja !== '') $d['original_title'] = self::cut($ja, 300);
        $ko = $tOf(['ko'], ['official', 'main', 'synonym']);
        if ($ko !== '') { $d['title'] = self::cut($ko, 300); $d['ko_anidb'] = 1; }
        $desc = (string)($se['Description'] ?? '') !== '' ? (string)$se['Description'] : (string)($ad['Description'] ?? '');
        $desc = trim((string)preg_replace(['~https?://anidb\.net/\S+\s*\[([^\]]*)\]~', '~\[/?[a-z]+\]~i', '~\r~'], ['$1', '', ''], $desc));
        if ($desc !== '') $d['plot'] = mb_substr($desc, 0, 4000, 'UTF-8');
        $rt = $ad['Rating'] ?? null;
        if (is_array($rt) && (float)($rt['MaxValue'] ?? 0) > 0 && (float)($rt['Value'] ?? 0) > 0) $d['rating'] = number_format((float)$rt['Value'] * 10 / (float)$rt['MaxValue'], 1, '.', '');
        if (preg_match('/^((?:19|20)\d{2})/', (string)($ad['AirDate'] ?? ''), $m)) $d['year'] = (int)$m[1];
        if ((int)($ad['EpisodeCount'] ?? 0) > 0) $d['ep_total'] = (int)$ad['EpisodeCount'];
        $isMovie = strtolower((string)($ad['Type'] ?? '')) === 'movie';
        $d['format'] = $isMovie ? 'MOVIE' : 'TV';
        if ((int)($se['IDs']['AniDB'] ?? ($ad['ID'] ?? 0)) > 0) $d['anidb_id'] = (int)($se['IDs']['AniDB'] ?? $ad['ID']);
        $imgs = is_array($se['Images'] ?? null) ? $se['Images'] : self::skGet('/api/v3/Series/' . $sid . '/Images', [], $err);
        if (is_array($imgs)) {
            $pr = self::skImgRef($imgs['Posters'] ?? []);
            if ($pr === '' && is_array($ad['Poster'] ?? null)) $pr = self::skImgRef([$ad['Poster']]);
            if ($pr !== '') { $d['sk_p'] = $pr; $d['hp'] = 1; }
            $br = self::skImgRef($imgs['Backdrops'] ?? []);
            if ($br !== '') { $d['sk_b'] = $br; $d['hb'] = 1; }
        }
        // TMDB 번호가 붙어 있으면 그 작품의 한국어 제목·줄거리(검색 없이)
        $tid = (int)(((array)($se['IDs']['TMDB'][$isMovie ? 'Movie' : 'Show'] ?? []))[0] ?? 0);
        if ($tid > 0 && self::tmdbOn()) {
            $te = false;
            $tr = self::tmdbGet(($isMovie ? '/movie/' : '/tv/') . $tid, ['language' => 'ko-KR'], $te);
            if (is_array($tr)) {
                $d['tmdb_id'] = $tid; $d['tmdb_type'] = $isMovie ? 'movie' : 'tv';
                $kn = self::cut($tr[$isMovie ? 'title' : 'name'] ?? '', 300);
                if (preg_match('/[\x{AC00}-\x{D7A3}\x{1100}-\x{11FF}\x{3130}-\x{318F}]/u', $kn)) { $d['title'] = $kn; $d['ko'] = 1; }   // ★ (2026-12-13 10:16, 570차 569차 '결정 필요'·재현) 한글 판정은 한글 글자 범위로 — \p{Hangul} 은 '・'·'。'·'「」'·'『』'·'【】'·'〜' 도 한글로 봄
                $ov = trim((string)($tr['overview'] ?? ''));
                if ($ov !== '' && preg_match('/[\x{AC00}-\x{D7A3}\x{1100}-\x{11FF}\x{3130}-\x{318F}]/u', $ov)) { $d['plot'] = mb_substr($ov, 0, 4000, 'UTF-8'); $d['ko'] = 1; }   // ★ (2026-12-13 10:16, 570차) 한글 글자 범위로
                if (empty($d['hb']) && self::img($tr['backdrop_path'] ?? '') !== '') $d['tbackdrop'] = self::img($tr['backdrop_path']);
            }
        }
        if (empty($d['ko']) && self::tmdbOn()) { $sd = $d; self::anKoFill($d, 'sko' . $sid, [(string)($se['Name'] ?? ''), (string)($ad['Title'] ?? '')], $ja); if (!empty($sd['ko_anidb'])) $d['title'] = $sd['title']; }   // TMDB 번호가 없으면 이름으로 찾아 보충(AniDB 한국어 제목이 있으면 그 제목은 그대로)
        if ($d['title'] === '') return ['ok' => false];
        self::storePut('anq_0', $mk, ['t' => time(), 'd' => $d]);
        return ['ok' => true, 'd' => $d];
    }
    /** Shoko 그림 — 받아 두고 보냄 */
    private static function serveSkImg(string $ref): bool {
        if (!preg_match('~^(?:[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}|[A-Za-z]{1,20}/[A-Za-z]{1,20}/\d{1,10})$~', $ref)) return false;
        $dir = self::anImgDir();
        $f = self::cachePath($dir, sha1('sk|' . self::skUrl() . '|' . $ref) . '.img');
        if (!is_file($f)) {
            if (is_file($f . '.err') && time() - (int)@filemtime($f . '.err') < self::ERR_TTL) return false;
            if (!self::skOn() || !self::cacheDir($f)) return false;
            $ch = curl_init(self::skUrl() . '/api/v3/Image/' . $ref);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['apikey: ' . self::skKey()], CURLOPT_TIMEOUT => 30, CURLOPT_CONNECTTIMEOUT => 4,
                CURLOPT_FOLLOWLOCATION => false, CURLOPT_MAXFILESIZE => 15728640, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP]);
            $body = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($code !== 200 || !is_string($body) || strlen($body) <= 100 || self::imgType($body) === '') { @touch($f . '.err'); self::log('Shoko 그림 실패 HTTP ' . $code); return false; }
            $tmp = $f . '.tmp' . getmypid();
            if (@file_put_contents($tmp, $body) === false || !@rename($tmp, $f)) { @unlink($tmp); return false; }
            @unlink($f . '.err');
            if (mt_rand(1, 50) === 1) self::cacheSweep($dir);
        } else self::cacheTouch($f);
        $ct = self::imgType((string)@file_get_contents($f, false, null, 0, 16));
        if ($ct === '') return false;
        while (ob_get_level()) ob_end_clean();
        header_remove('Pragma');
        header_remove('Expires');
        header('Content-Type: ' . $ct);
        header('Content-Length: ' . (int)filesize($f));
        header('Cache-Control: private, max-age=2592000');
        header('X-Content-Type-Options: nosniff');
        readfile($f);
        return true;
    }
    /** [연결 시험] — 저장된 주소·키로: 버전(누구나) + 작품 수(키 필요) */
    public static function skTest(array $in = []): array {
        // ★ (2026-12-12 11:50, 548차 펜닐 요청 'Shoko 연결 시험·설정 방법 등 추가') 화면에 적은 주소(·아이디·비밀번호)가 오면 저장하지 않고 그 값으로 시험 — 로그인으로 받은 키는 이 시험에만 씀
        $tmp = null;
        if (trim((string)($in['sk_url'] ?? '')) !== '') {
            $u = self::cleanMtUrl((string)$in['sk_url']);
            if ($u === null) return ['ok' => false, 'error' => __('media_net_bad_skurl', 'Shoko 주소 모양이 아닙니다(예: http://127.0.0.1:8111).')];
            $k = '';
            if (trim((string)($in['sk_user'] ?? '')) !== '') {
                $k = self::skLogin($u, trim((string)$in['sk_user']), (string)($in['sk_pass'] ?? ''));
                if ($k === '') {
                    $e0 = false; $v0 = self::skGetAt($u, '', '/api/v3/Init/Version', $e0);
                    return ['ok' => false, 'error' => is_array($v0) ? __('media_net_sk_login', 'Shoko 에 로그인하지 못했습니다(주소·아이디·비밀번호 확인).') : __('media_net_sk_fail', 'Shoko 에 접속하지 못했습니다.')];
                }
            } elseif ($u === self::skUrl()) $k = self::skKey();
            $tmp = [$u, $k];
        }
        if (!$tmp && !self::skOn()) return ['ok' => false, 'error' => __('media_net_sk_off', 'Shoko 주소·로그인을 먼저 저장해 주세요.')];
        if ($tmp) {
            $err = false;
            $v = self::skGetAt($tmp[0], $tmp[1], '/api/v3/Init/Version', $err);
            if ($err || !is_array($v)) return ['ok' => false, 'error' => __('media_net_sk_fail', 'Shoko 에 접속하지 못했습니다.')];
            $ver = self::cut((string)($v['Server']['Version'] ?? ''), 30);
            if ($tmp[1] === '') return ['ok' => true, 'n' => -1, 'ver' => $ver];   // 주소만 — Shoko 는 대답함(로그인은 아직)
            $l = self::skGetAt($tmp[0], $tmp[1], '/api/v3/Series', $err, ['pageSize' => 1]);
            if ($err || !is_array($l)) return ['ok' => false, 'error' => __('media_net_sk_key', 'Shoko 키가 맞지 않습니다 — 아이디·비밀번호로 다시 저장해 주세요.')];
            return ['ok' => true, 'n' => (int)($l['Total'] ?? 0), 'ver' => $ver];
        }
        $err = false;
        $v = self::skGet('/api/v3/Init/Version', [], $err);
        if ($err || !is_array($v)) return ['ok' => false, 'error' => __('media_net_sk_fail', 'Shoko 에 접속하지 못했습니다.')];
        $l = self::skGet('/api/v3/Series', ['pageSize' => 1], $err);
        if ($err || !is_array($l)) return ['ok' => false, 'error' => __('media_net_sk_key', 'Shoko 키가 맞지 않습니다 — 아이디·비밀번호로 다시 저장해 주세요.')];
        $ver = '';
        foreach ($v as $x) { if (is_array($x) && strcasecmp((string)($x['Name'] ?? ''), 'Server') === 0) { $ver = (string)($x['Version'] ?? ''); break; } }
        if ($ver === '' && isset($v['Server']['Version'])) $ver = (string)$v['Server']['Version'];
        return ['ok' => true, 'n' => (int)($l['Total'] ?? 0), 'ver' => self::cut($ver, 30)];
    }
    // ===================================================================================
    // ★ (2026-12-12 15:32, 557차 펜닐 요청 '내가 계속 수정하고 있으니 연결 룰이 점점 개선되는 거지 · 언제까지 수정해야 하는지 모르겠네' → '알아서 문제없이 안전하게 자세히 개선')
    //   연결 점검 — 잘못 붙은 연결을 상세를 하나씩 열어 찾지 않게, 애매하게 붙은 것만 한곳에 모음. 받아 둔 기록만 봄(바깥 접속 없음 · 연결 규칙은 바꾸지 않음).
    //   점검 대상: ① 붙은 제목·원제가 검색어(파일 이름·회차 제목·폴더 이름)와 다름(앞부분·비슷함으로 붙음) ② 같지만 짧은 이름(영문 한 단어·한글 두 글자 이하)에 연도 없음
    //   ③ AniList 제목 닮음이 낮음(0.9 미만). 품번(MetaTube)·Shoko(파일 내용)·직접 고른 작품·인터넷 정보 안 씀·NFO·광고 표시 파일은 빼고,
    //   검색어가 영문인데 받아 둔 제목·원제가 모두 한글·한자·가나면(Parasite → 기생충) 받아 둔 기록으로는 가를 수 없어 뺌.
    //   [맞음] 은 그 연결(정보처+번호)을 '확인함'으로 적어 목록에서 뺌(연결은 그대로 · 다른 작품으로 다시 붙으면 다시 나옴) · [아님] 은 정보 고치기의 '인터넷 정보 안 씀'과 같음
    // ===================================================================================
    private static function reviewFile(int $libId): string { return self::dataDir() . '/media_meta/review_' . $libId . '.json'; }
    // ★ (2026-12-21 12:48, 714차 펜닐 요청 '연결 점검 — 필요 없는 거 아닌가? 제거해줘 · 연결에서 자동·수동 변경·파일 이름으로 제목 다 되잖아') 연결 점검(557차) 제거 — 옛 코드는 아래 주석('[714차 제거]') — 점검 판단·[맞음] 기록 함수. reviewFile·reviewDrop 은 남김(전체 다시 찾기·라이브러리 지울 때 남아 있던 review_*.json 정리)
    // [714차 제거] private static function reviewMarks(int $libId): array {
        // [714차 제거] $f = self::reviewFile($libId);
        // [714차 제거] $c = is_file($f) ? json_decode((string)@file_get_contents($f), true) : null;
        // [714차 제거] return is_array($c) ? $c : [];
    // [714차 제거] }
    // [714차 제거] private static function normName(string $s): string { return (string)preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($s, 'UTF-8')); }
    // [714차 제거] private static function cjk(string $s): bool { return (bool)preg_match('/[\p{Hangul}\p{Han}\p{Hiragana}\p{Katakana}]/u', $s); }

    // [714차 제거] /** 한 항목 판정 — null(점검 대상 아님) 또는 ['sig','src','title','year','why','from'] */
    // [714차 제거] private static function reviewOne(array $lib, array $it, array $flags) {
        // [714차 제거] $libId = (int)$lib['id'];
        // [714차 제거] $key = (string)($it['key'] ?? '');
        // [714차 제거] if ($key === '' || !empty($it['nfo']) || !empty($it['nofold']) || isset($flags['off'][$key]) || isset($flags['pin'][$key])) return null;
        // [714차 제거] $src = self::srcOf($lib);
        // [714차 제거] if (in_array($src, ['mt', 'both'], true) && self::mtOn() && empty($it['is_series'])) {
            // [714차 제거] $mr = self::mtRec($libId, $key);
            // [714차 제거] if (is_array($mr) && !empty($mr['ok']) && !self::mtStale($it, $mr)) return null;   // 품번으로 붙음
        // [714차 제거] }
        // [714차 제거] $tr = in_array($src, ['tmdb', 'both'], true) ? self::tmRec($libId, $key) : null;
        // [714차 제거] $tOk = is_array($tr) && !empty($tr['ok']) && empty($tr['err']);
        // [714차 제거] $ar = self::anLib($lib) ? self::anRec($libId, $key) : null;
        // [714차 제거] $aOk = is_array($ar) && !empty($ar['ok']) && empty($ar['err']);
        // [714차 제거] $movie = (string)($lib['type'] ?? '') === 'movie' && empty($it['is_series']);
        // [714차 제거] $from = !empty($it['epn']) ? 'folder' : 'file';
        // [714차 제거] if ($movie && empty($it['epn'])) {   // 폴더 하나에 영화 하나면 폴더 이름을 씀(MediaLibrary::buildMovies)
            // [714차 제거] $base = (string)preg_replace('/\.[A-Za-z0-9]{1,5}$/', '', basename(str_replace('\\', '/', (string)($it['path'] ?? ''))));
            // [714차 제거] if (self::normName((string)MediaLibrary::parseName($base)[0]) !== self::normName((string)($it['title'] ?? ''))) $from = 'folder';
        // [714차 제거] }
        // [714차 제거] if ($aOk && (self::anFirst($lib) || !$tOk)) {
            // [714차 제거] $a = self::fullRec('an', $libId, $key, $ar);
            // [714차 제거] $d = is_array($a['d'] ?? null) ? $a['d'] : [];
            // [714차 제거] if (!empty($d['via'])) return null;   // Shoko — 파일 내용으로 맞춤
            // [714차 제거] $q = (string)self::anTitle($it)[0];
            // [714차 제거] $best = 0.0;
            // [714차 제거] foreach ([(string)($d['romaji'] ?? ''), (string)($d['original_title'] ?? ''), (string)($d['title'] ?? '')] as $nm) if ($nm !== '' && $q !== '') $best = max($best, self::titleSim($q, $nm)[1]);
            // [714차 제거] if ($best >= 0.9) return null;
            // [714차 제거] return ['sig' => 'A' . (int)($d['an_id'] ?? 0), 'src' => 'AniList', 'title' => (string)($d['title'] ?? ''), 'year' => (string)($d['year'] ?? ''), 'why' => 'diff', 'from' => $from, 'q' => $q];
        // [714차 제거] }
        // [714차 제거] if (!$tOk) return null;
        // [714차 제거] $q = trim((string)((string)($lib['type'] ?? '') === 'movie' && self::epFile($it) ? self::epTitle($it) : ($it['title'] ?? '')));
        // [714차 제거] if ($q === '') return null;
        // [714차 제거] $qs = array_values(array_unique(array_merge([$q], self::tmdbQueries($q)[0])));
        // [714차 제거] $nqs = array_map([self::class, 'normName'], $qs);
        // [714차 제거] $hasYear = (bool)preg_match('/^\d{4}$/', (string)($it['year'] ?? ''));
        // [714차 제거] $lt = (string)($tr['d']['title'] ?? '');
        // [714차 제거] $same = $lt !== '' && in_array(self::normName($lt), $nqs, true);
        // [714차 제거] $full = null;
        // [714차 제거] if (!$same) {
            // [714차 제거] $full = self::fullRec('tmdb', $libId, $key, $tr);
            // [714차 제거] $ot = (string)($full['d']['original_title'] ?? '');
            // [714차 제거] $same = $ot !== '' && in_array(self::normName($ot), $nqs, true);
            // [714차 제거] if (!$same) foreach ($qs as $qq) {   // 영문은 단어 단위(맨 앞 The·A·An 은 뺌 — 고르기 규칙 bestHit 과 같게): 'Matrix' = 'The Matrix'
                // [714차 제거] $qw = self::titleWords($qq);
                // [714차 제거] if ($qw && ($qw === self::titleWords($lt) || ($ot !== '' && $qw === self::titleWords($ot)))) { $same = true; break; }
            // [714차 제거] }
            // [714차 제거] if (!$same && !self::cjk($q) && preg_match('/[A-Za-z]/', $q) && self::cjk($lt) && ($ot === '' || self::cjk($ot))) return null;   // 영문 검색어 · 한글·한자·가나 제목 — 가를 수 없음
            // [714차 제거] $dy = (int)($full['d']['year'] ?? 0);
            // [714차 제거] if (!$same && $hasYear && $dy > 0 && abs($dy - (int)$it['year']) <= 1) return null;   // 파일 연도로 확인된 연결(연도로 찾아 1년 안)
        // [714차 제거] }
        // [714차 제거] $why = '';
        // [714차 제거] if (!$same) $why = 'diff';
        // [714차 제거] elseif (!$hasYear) {
            // [714차 제거] $short = self::cjk($q) ? mb_strlen(self::normName($q), 'UTF-8') <= 2 : count(self::titleWords($q)) <= 1;
            // [714차 제거] if ($short) $why = 'short';
        // [714차 제거] }
        // [714차 제거] if ($why === '') return null;
        // [714차 제거] if ($full === null) $full = self::fullRec('tmdb', $libId, $key, $tr);
        // [714차 제거] $d = is_array($full['d'] ?? null) ? $full['d'] : [];
        // [714차 제거] $tv = ($d['tmdb_type'] ?? '') === 'tv';
        // [714차 제거] return ['sig' => ($tv ? 'V' : 'T') . (int)($d['tmdb_id'] ?? 0), 'src' => $tv ? 'TMDB TV' : 'TMDB', 'title' => (string)($d['title'] ?? $lt), 'year' => (string)($d['year'] ?? ''), 'why' => $why, 'from' => $from, 'q' => $q];
    // [714차 제거] }

    // [714차 제거] /** 라이브러리 항목들 가운데 점검할 연결 — [줄들, 모두 몇 개]. 확인함([맞음])으로 적은 같은 연결은 뺌 */
    // [714차 제거] public static function reviewRows(array $lib, array $items, int $max = 300): array {
        // [714차 제거] $libId = (int)$lib['id'];
        // [714차 제거] if (!in_array((string)($lib['type'] ?? ''), ['movie', 'tv'], true)) return [[], 0];
        // [714차 제거] $flags = MediaLibrary::netFlags($libId);
        // [714차 제거] $marks = self::reviewMarks($libId);
        // [714차 제거] $rows = []; $n = 0;
        // [714차 제거] foreach ($items as $it) {
            // [714차 제거] if (!is_array($it)) continue;
            // [714차 제거] $r = self::reviewOne($lib, $it, $flags);
            // [714차 제거] if ($r === null) continue;
            // [714차 제거] $key = (string)$it['key'];
            // [714차 제거] if (isset($marks[$key]) && $marks[$key] === $r['sig']) continue;
            // [714차 제거] $n++;
            // [714차 제거] if (count($rows) >= $max) continue;
            // [714차 제거] $pth = str_replace('\\', '/', (string)($it['path'] ?? ''));
            // [714차 제거] foreach (MediaLibrary::libFolders($lib) as $fp) { $fp = trim((string)$fp, '/'); if ($fp !== '' && strpos($pth, $fp . '/') === 0) { $pth = substr($pth, strlen($fp) + 1); break; } }   // 라이브러리 안 경로로
            // [714차 제거] $seg = explode('/', $pth);
            // [714차 제거] $file = implode('/', array_slice($seg, -2));
            // [714차 제거] if (!empty($it['is_series'])) $file = (string)end($seg);
            // [714차 제거] $rows[] = ['lib' => $libId, 'lib_name' => (string)($lib['name'] ?? ''), 'key' => $key, 'file' => self::cut($file, 160), 'title' => self::cut($r['title'], 160),
                       // [714차 제거] 'year' => preg_match('/^\d{4}$/', $r['year']) ? $r['year'] : '', 'src' => $r['src'], 'why' => $r['why'], 'from' => $r['from'], 'q' => self::cut($r['q'], 120)];
        // [714차 제거] }
        // [714차 제거] return [$rows, $n];
    // [714차 제거] }

    // [714차 제거] /** [맞음] — 지금 연결을 확인함으로 적음(연결은 그대로). 지금 점검 대상이 아니면 false */
    // [714차 제거] public static function reviewMark(array $lib, array $it): bool {
        // [714차 제거] $libId = (int)$lib['id'];
        // [714차 제거] $r = self::reviewOne($lib, $it, MediaLibrary::netFlags($libId));
        // [714차 제거] if ($r === null) return false;
        // [714차 제거] $f = self::reviewFile($libId);
        // [714차 제거] $dir = dirname($f);
        // [714차 제거] if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) return false;
        // [714차 제거] $lh = @fopen($f . '.lock', 'c');
        // [714차 제거] if (!$lh || !flock($lh, LOCK_EX)) { if ($lh) fclose($lh); return false; }
        // [714차 제거] $c = self::reviewMarks($libId);
        // [714차 제거] $c[(string)$it['key']] = $r['sig'];
        // [714차 제거] if (count($c) > 50000) $c = array_slice($c, -50000, null, true);
        // [714차 제거] $tmp = $f . '.tmp' . getmypid();
        // [714차 제거] $ok = @file_put_contents($tmp, json_encode($c, JSON_UNESCAPED_UNICODE)) !== false && @rename($tmp, $f);
        // [714차 제거] if (!$ok) @unlink($tmp);
        // [714차 제거] flock($lh, LOCK_UN); fclose($lh);
        // [714차 제거] return $ok;
    // [714차 제거] }
    /** 라이브러리를 지울 때 */
    public static function reviewDrop(int $libId): void { @unlink(self::reviewFile($libId)); @unlink(self::reviewFile($libId) . '.lock'); }
}

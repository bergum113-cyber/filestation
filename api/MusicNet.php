<?php
/**
 * ★ (2026-12-08 14:03, 470차 펜닐 요청) 음악 인터넷 정보 — 앨범·아티스트(MusicBrainz), 앨범 그림(Cover Art Archive), 가사(LRCLIB)
 *
 * 원칙
 *   - 켜는 법: 관리자가 음악 [라이브러리 관리] → [공통 설정] → '인터넷 정보'를 켬(기본 꺼짐). 끔 = 새로 받지 않음(바깥 접속 없음), 받아 둔 것은 계속 보임(472차 펜닐 결정 — 미디어와 같게). 설정은 data/media_net.json 의 mu_on.
 *   - 내 파일이 우선: 곡 태그·곡 안 그림·폴더 그림·고른 그림·내 가사(LRC·곡 안 가사·TXT)가 있으면 그것. 인터넷 정보는 빈 곳만 채움.
 *   - 받는 때: 앨범·아티스트 화면을 연 '뒤' 따로(화면은 먼저 뜸), 가사는 내 가사가 없을 때만 그 곡 하나.
 *     받은 것은 data/media_meta/mb_<라이브러리>_i/(256조각, 500차 — 앨범·아티스트)·lrc/(가사) 에 두고 30일 다시 묻지 않음(못 찾음 하루, 접속 실패 10분 — TMDB 와 같은 규칙).
 *   - MusicBrainz 규칙: 1초에 1번 이하(서버 전체 — 파일 잠금으로 줄 세움)·이름표(User-Agent) 필수. 데이터는 CC0.
 *   - 앨범 그림은 Cover Art Archive(MusicBrainz 와 이어짐) — 브라우저에 바깥 주소를 주지 않고 FileStation 이 대신 받아(권한 확인 후) data/media_meta/mbimg 에 두고 보냄.
 *   - 고르기: 검색 점수 90 이상이고 제목(·가수)이 같은 것만(엉뚱한 앨범 방지 — 다르면 못 찾음으로).
 *   - 시험용: MUSIC_NET_MB_BASE · MUSIC_NET_CAA_BASE · MUSIC_NET_LRC_BASE 를 정의하면 그 주소로(이 작업 환경은 바깥 접속이 막혀 가짜 서버로 시험). 실제 서버는 정의하지 않음.
 */
class MusicNet {
    const OK_TTL = 2592000;    // 30일
    const MISS_TTL = 86400;    // 못 찾음 하루
    const ERR_TTL = 600;       // 접속 실패 10분

    /** MusicBrainz 이름표 규칙(앱 이름/판 ( 연락처 )) — 개인 서버라 주소는 넣지 않고 앱 이름·판만 */
    private static function ua(): string { return 'FileStation/' . (defined('APP_VERSION') ? APP_VERSION : '5') . ' ( self-hosted web NAS )'; }
    private static function dataDir(): string { return defined('DATA_PATH') ? DATA_PATH : (__DIR__ . '/../data'); }
    private static function metaDir(): string { return self::dataDir() . '/media_meta'; }
    private static function mbBase(): string { return defined('MUSIC_NET_MB_BASE') ? rtrim((string)MUSIC_NET_MB_BASE, '/') : 'https://musicbrainz.org/ws/2'; }
    private static function caaBase(): string { return defined('MUSIC_NET_CAA_BASE') ? rtrim((string)MUSIC_NET_CAA_BASE, '/') : 'https://coverartarchive.org'; }
    private static function dzBase(): string { return defined('MUSIC_NET_DZ_BASE') ? rtrim((string)MUSIC_NET_DZ_BASE, '/') : 'https://api.deezer.com'; }   // ★ (2026-12-15 17:31, 614차 펜닐 요청 '음악 인터넷 정보 개선 — 가수 사진(Deezer·Fanart.tv) 등' · 알아서 진행: 키가 필요 없는 Deezer)
    private static function lrcBase(): string { return defined('MUSIC_NET_LRC_BASE') ? rtrim((string)MUSIC_NET_LRC_BASE, '/') : 'https://lrclib.net/api'; }

    public static function on(): bool { return !empty(MediaNet::settings()['mu_on']) && function_exists('curl_init'); }

    /** 진단 기록 — data/debug_logs 가 있을 때만(미디어 기록과 같은 파일) */
    private static function log(string $msg): void {
        $d = self::dataDir() . '/debug_logs';
        if (!is_dir($d)) return;
        $f = $d . '/media_' . date('Y-m-d') . '.log';
        if (is_file($f) && (int)@filesize($f) > 5242880) return;
        @file_put_contents($f, date('H:i:s') . ' [music-net] ' . $msg . "\n", FILE_APPEND | LOCK_EX);
    }

    private static function cut($v, int $n): string {
        $s = trim(preg_replace('/\s+/u', ' ', (string)$v) ?? '');
        return mb_substr($s, 0, $n, 'UTF-8');
    }

    /** 비교용 — 소문자·괄호 꼬리((Deluxe)·[Remaster] 등)·구두점·띄어쓰기 뺌 */
    public static function norm(string $s, bool $loose = true): string {
        $s = mb_strtolower(trim($s), 'UTF-8');
        // 앨범 이름은 괄호 꼬리((Deluxe)·[Remaster])를 떼고 비교. 곡 이름은 떼지 않음($loose=false) — '곡 (Remix)'·'곡 (Live)'는 다른 곡(가사가 다름)
        if ($loose) $s = preg_replace('/\s*[\(\[【（][^\)\]】）]*[\)\]】）]\s*$/u', '', $s) ?? $s;
        if (class_exists('Normalizer')) $s = (string)\Normalizer::normalize($s, \Normalizer::FORM_KC);
        return (string)preg_replace('/[\s\p{P}\p{S}]+/u', '', $s);
    }

    // ===== 받아 둔 것 =====
    private static function cacheFile(int $libId): string { return self::metaDir() . '/mb_' . $libId . '.json'; }
    private static function load(int $libId): array {
        $f = self::cacheFile($libId);
        $c = is_file($f) ? json_decode((string)@file_get_contents($f), true) : null;
        return is_array($c) ? $c : [];
    }
    // ★ (2026-12-09 07:27, 500차 펜닐 요청 '파일이 수백만 개여도 문제없게') 받은 기록을 한 파일(2만 개 넘으면 1만5천 개로 줄임 — 재현: 2만1개째에 5001개, 6만 개면 4만5천 개가 지워져 다시 받음)에서
    //   영상 기록과 같은 256조각(media_meta/mb_<라이브러리>_i/<00~ff>.json, 조각마다 2만 — 라이브러리 하나 512만 개)으로. 옛 파일은 처음 읽을 때 한 번 옮김
    private static function get(int $libId, string $key) { return MediaNet::storeGet('mb_' . $libId, $key); }
    private static function put(int $libId, string $key, array $rec): void { MediaNet::storePut('mb_' . $libId, $key, $rec); }
    private static function fresh(?array $rec): bool {
        if (!is_array($rec)) return false;
        $age = time() - (int)($rec['t'] ?? 0);
        return $age <= (!empty($rec['ok']) ? self::OK_TTL : (!empty($rec['err']) ? self::ERR_TTL : self::MISS_TTL));
    }
    /** 라이브러리를 지울 때 */
    public static function dropLib(int $libId): void { MediaNet::storeDrop('mb_' . $libId); MediaNet::storeDrop('mbpin_' . $libId); }   // ★ (2026-12-15 18:46, 616차 펜닐 요청 '음악 앨범 연결 고치기' · 알아서 진행) 직접 고른 앨범 기록(mbpin_)도   // ★ (2026-12-09 07:27, 500차 펜닐 요청 '파일이 수백만 개여도 문제없게') 옛 한 파일과 조각 모두
    // ===== 가수 사진 고치기 — ★ (2026-12-15 21:18, 618차 펜닐 요청 '알아서 진행' — 가수 사진 고치기) =====
    //   앨범 연결 고치기(616차)와 같은 모양: 자동(이름으로 Deezer — 종전) · 직접 고름(Deezer 가수 번호의 사진에 고정 — 다시 받을 때도 묻지 않음) · 안 씀(사진 없음 — 앨범 그림).
    //   고정 기록은 앨범과 같은 따로 저장소(mbpin_<라이브러리>, 열쇠 'ar:<가수>') — [연결 시험]의 못 찾음 지우기·전체 다시 찾기가 건드리지 않음
    private static function ppinGet(int $libId, string $name) { $n = self::norm(trim($name)); $r = $n === '' ? null : MediaNet::storeGet('mbpin_' . $libId, 'ar:' . $n); return is_array($r) ? $r : null; }
    public static function picState(int $libId, string $name): string { $p = self::ppinGet($libId, $name); return !$p ? 'auto' : (!empty($p['off']) ? 'off' : 'pin'); }
    /** 바꾸기 — mode: id(Deezer 가수 번호 — 서버가 Deezer 에서 그 가수의 사진 주소를 다시 받아 고정) · off · auto. 결과 ['ok'] 또는 ['ok'=>false,'error'] */
    public static function picLink(array $lib, string $name, string $mode, int $id = 0): array {
        $libId = (int)$lib['id'];
        $name = trim($name);
        $n = self::norm($name);
        if ($n === '') return ['ok' => false, 'error' => 'name'];
        if ($mode === 'id') {
            if ($id <= 0 || $id > 99999999999) return ['ok' => false, 'error' => 'id'];
            if (!function_exists('curl_init')) return ['ok' => false, 'error' => 'net'];
            $err = false;
            self::dzWait();
            $j = self::getJson(self::dzBase() . '/artist/' . $id, $err);
            if ($err || (is_array($j) && isset($j['error']) && (int)($j['error']['code'] ?? 0) !== 800)) return ['ok' => false, 'error' => 'net'];
            $pic = is_array($j) && (int)($j['id'] ?? 0) === $id ? (string)($j['picture_big'] ?? '') : '';
            if (!self::picOk($pic)) return ['ok' => false, 'error' => 'nf'];
            MediaNet::storePut('mbpin_' . $libId, 'ar:' . $n, ['pic' => $pic, 'id' => $id, 't' => time()]);
            self::put($libId, 'dz:' . $n, ['ok' => true, 'd' => ['pic' => $pic, 'id' => $id], 't' => time()]);
            self::log('가수 사진 직접 고름 ' . self::cut($name, 40) . ' → Deezer ' . $id);
            return ['ok' => true];
        }
        if ($mode === 'off') {
            MediaNet::storePut('mbpin_' . $libId, 'ar:' . $n, ['off' => 1, 't' => time()]);
            self::put($libId, 'dz:' . $n, ['ok' => false, 'off' => true, 't' => time()]);
            return ['ok' => true];
        }
        if ($mode === 'auto') {
            MediaNet::storePut('mbpin_' . $libId, 'ar:' . $n, null);
            self::put($libId, 'dz:' . $n, ['ok' => false, 't' => 0]);   // 다음에 물을 때 이름으로 처음부터
            if (self::dzOn()) self::artistPic($lib, $name);
            return ['ok' => true];
        }
        return ['ok' => false, 'error' => 'mode'];
    }
    /** 고르기 목록 — Deezer 가수 찾기(이름 그대로, 사진 있는 것만, 최대 12). 결과: [id, name, fans, albums, pic] · 접속 실패면 null */
    public static function findPics(string $q): ?array {
        $q = trim($q);
        if ($q === '') return [];
        $err = false;
        self::dzWait();
        $j = self::getJson(self::dzBase() . '/search/artist?' . http_build_query(['q' => $q, 'limit' => 25], '', '&', PHP_QUERY_RFC3986), $err);
        if ($err || (is_array($j) && isset($j['error']) && (int)($j['error']['code'] ?? 0) !== 800)) return null;
        $out = [];
        foreach ((array)($j['data'] ?? []) as $a) {
            if (!is_array($a)) continue;
            $pic = (string)($a['picture_big'] ?? '');
            if (!self::picOk($pic) || (int)($a['id'] ?? 0) <= 0) continue;
            $out[] = ['id' => (int)$a['id'], 'name' => self::cut($a['name'] ?? '', 120), 'fans' => (int)($a['nb_fan'] ?? 0), 'albums' => (int)($a['nb_album'] ?? 0), 'pic' => $pic];
            if (count($out) >= 12) break;
        }
        return $out;
    }

    // ===== 앨범 연결 고치기 — ★ (2026-12-15 18:46, 616차 펜닐 요청 '음악 앨범 연결 고치기' · 알아서 진행) =====
    //   Plex '연결 고치기(Fix Match)'·Jellyfin '확인(Identify)'처럼 앨범마다: 자동(제목·가수로 찾음 — 종전) · 직접 고름(MusicBrainz 앨범 번호에 고정 — 30일마다 다시 받을 때도 검색 없이 그 번호로) · 안 씀(받지 않음).
    //   고정 기록은 따로 둠(media_meta/mbpin_<라이브러리>_i — [연결 시험]의 못 찾음 지우기·전체 다시 찾기가 건드리지 않게). 열쇠 'al:<앨범 열쇠>' → {rg} 또는 {off}
    private static function pinGet(int $libId, string $alKey) { $r = $alKey === '' ? null : MediaNet::storeGet('mbpin_' . $libId, 'al:' . $alKey); return is_array($r) ? $r : null; }
    /** 지금 상태 — auto · pin · off */
    public static function albumState(int $libId, string $alKey): string { $p = self::pinGet($libId, $alKey); return !$p ? 'auto' : (!empty($p['off']) ? 'off' : 'pin'); }
    /** 바꾸기 — mode: rg(그 번호로 고정 — 먼저 받아 봐서 없으면 안 바꿈) · off(안 씀) · auto(고정·안 씀을 풀고 제목으로 다시). 결과 ['ok'] 또는 ['ok'=>false,'error'=>까닭] */
    public static function albumLink(array $lib, array $al, string $mode, string $rg = ''): array {
        $libId = (int)$lib['id'];
        $ak = (string)($al['key'] ?? '');
        if (!preg_match('/^[0-9a-f]{16}$/', $ak)) return ['ok' => false, 'error' => 'key'];
        $sig = self::albumSig($al);
        if ($mode === 'rg') {
            $rg = strtolower(trim($rg));
            if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $rg)) return ['ok' => false, 'error' => 'id'];
            if (!function_exists('curl_init')) return ['ok' => false, 'error' => 'net'];
            $new = self::fetchAlbumById($rg);
            if (!empty($new['err'])) return ['ok' => false, 'error' => 'net'];
            if (empty($new['ok'])) return ['ok' => false, 'error' => 'nf'];
            MediaNet::storePut('mbpin_' . $libId, 'al:' . $ak, ['rg' => $rg, 't' => time()]);
            self::put($libId, 'al:' . $ak, $new + ['t' => time(), 'sig' => $sig]);
            self::log('앨범 직접 고름 ' . self::cut($al['title'] ?? '', 40) . ' → ' . $rg);
            return ['ok' => true];
        }
        if ($mode === 'off') {
            MediaNet::storePut('mbpin_' . $libId, 'al:' . $ak, ['off' => 1, 't' => time()]);
            self::put($libId, 'al:' . $ak, ['ok' => false, 'off' => true, 't' => time(), 'sig' => $sig]);   // 받아 둔 정보·그림도 안 보이게(목록 카드·상세)
            return ['ok' => true];
        }
        if ($mode === 'auto') {
            MediaNet::storePut('mbpin_' . $libId, 'al:' . $ak, null);
            self::put($libId, 'al:' . $ak, ['ok' => false, 't' => 0, 'sig' => $sig]);   // 다음에 물을 때 제목·가수로 처음부터(받은 시각 0 = 다시 받을 때)
            if (self::on()) self::album($lib, $al);
            return ['ok' => true];
        }
        return ['ok' => false, 'error' => 'mode'];
    }
    /** MusicBrainz 앨범(release group) 번호로 받기 — 고른 앨범(제목이 달라도 그대로 씀). d 는 fetchAlbum 과 같은 모양 + title(MusicBrainz 이름) */
    private static function fetchAlbumById(string $rg): array {
        $err = false;
        $hit = self::getJson(self::mbBase() . '/release-group/' . rawurlencode($rg) . '?inc=releases+tags&fmt=json', $err, true);
        if ($err) return ['ok' => false, 'err' => true];
        if (!is_array($hit) || strtolower((string)($hit['id'] ?? '')) !== $rg) { self::log('앨범 번호 못 찾음 ' . $rg); return ['ok' => false]; }
        $d = ['rgid' => $rg, 'title' => self::cut($hit['title'] ?? '', 200)];
        $date = (string)($hit['first-release-date'] ?? '');
        if (preg_match('/^(\d{4})(?:-(\d{2}))?(?:-(\d{2}))?$/', $date, $m)) $d['date'] = $m[0];
        $type = self::cut($hit['primary-type'] ?? '', 30);
        $sec = array_values(array_filter(array_map(function ($x) { return self::cut($x, 30); }, (array)($hit['secondary-types'] ?? []))));
        if ($type !== '' || $sec) $d['type'] = trim($type . ($sec ? ' · ' . implode(' · ', $sec) : ''), ' ·');
        $tags = [];
        $tl = (array)($hit['tags'] ?? []);
        usort($tl, function ($a, $b) { return (int)($b['count'] ?? 0) - (int)($a['count'] ?? 0); });
        foreach ($tl as $tg) { $n = self::cut(is_array($tg) ? ($tg['name'] ?? '') : '', 30); if ($n !== '' && !in_array($n, $tags, true)) $tags[] = $n; if (count($tags) >= 6) break; }
        if ($tags) $d['genres'] = $tags;
        $rel = null;
        foreach ((array)($hit['releases'] ?? []) as $r) { if (is_array($r) && preg_match('/^[0-9a-f\-]{36}$/', (string)($r['id'] ?? ''))) { if (!$rel || (($r['status'] ?? '') === 'Official' && ($rel['status'] ?? '') !== 'Official')) $rel = $r; } }
        if ($rel) {
            $rj = self::getJson(self::mbBase() . '/release/' . $rel['id'] . '?inc=labels&fmt=json', $err, true);
            if ($err) return ['ok' => false, 'err' => true];
            if (is_array($rj)) {
                foreach ((array)($rj['label-info'] ?? []) as $li) {
                    if (!is_array($li)) continue;
                    $ln = self::cut($li['label']['name'] ?? '', 80);
                    if ($ln !== '' && empty($d['label'])) $d['label'] = $ln;
                    $cn = self::cut($li['catalog-number'] ?? '', 40);
                    if ($cn !== '' && empty($d['catno'])) $d['catno'] = $cn;
                }
                $co = self::cut($rj['country'] ?? '', 4);
                if (preg_match('/^[A-Z]{2}$/', $co)) $d['country'] = $co;
            }
        }
        return ['ok' => true, 'd' => $d];
    }
    /** 고르기 목록 — 제목(+가수)으로 MusicBrainz 앨범 찾기. 주소·번호를 붙여 넣으면 그 앨범 하나. 결과: [id, title, artist, date, type, score] 최대 10개 · 접속 실패면 null */
    public static function findAlbums(string $q, string $artist): ?array {
        $q = trim($q); $artist = trim($artist);
        if (preg_match('/([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})/i', $q, $m)) {
            $err = false;
            $hit = self::getJson(self::mbBase() . '/release-group/' . strtolower($m[1]) . '?inc=artist-credits&fmt=json', $err, true);
            if ($err) return null;
            return is_array($hit) && !empty($hit['id']) ? [self::findRow($hit)] : [];
        }
        if ($q === '') return [];
        $out = [];
        foreach ([true, false] as $strict) {   // 먼저 제목(·가수) 그대로, 없으면 낱말로 넓게
            $qq = $strict ? 'releasegroup:' . self::lq($q) . ($artist !== '' ? ' AND artist:' . self::lq($artist) : '') : trim($q . ' ' . $artist);
            $err = false;
            $j = self::getJson(self::mbBase() . '/release-group/?' . http_build_query(['query' => $qq, 'fmt' => 'json', 'limit' => 10], '', '&', PHP_QUERY_RFC3986), $err, true);
            if ($err) return null;
            foreach ((array)($j['release-groups'] ?? []) as $g) if (is_array($g) && preg_match('/^[0-9a-f\-]{36}$/', (string)($g['id'] ?? ''))) $out[] = self::findRow($g);
            if ($out) break;
        }
        return array_slice($out, 0, 10);
    }
    private static function findRow(array $g): array {
        $credit = '';
        foreach ((array)($g['artist-credit'] ?? []) as $ac) $credit .= is_array($ac) ? (string)($ac['name'] ?? '') . (string)($ac['joinphrase'] ?? '') : '';
        $sec = array_values(array_filter(array_map(function ($x) { return self::cut($x, 30); }, (array)($g['secondary-types'] ?? []))));
        $type = trim(self::cut($g['primary-type'] ?? '', 30) . ($sec ? ' · ' . implode(' · ', $sec) : ''), ' ·');
        return ['id' => strtolower((string)$g['id']), 'title' => self::cut($g['title'] ?? '', 200), 'artist' => self::cut($credit, 200), 'date' => self::cut($g['first-release-date'] ?? '', 10), 'type' => $type, 'score' => (int)($g['score'] ?? 0)];
    }

    // ===== 가수 사진(Deezer) — ★ (2026-12-15 17:31, 614차 펜닐 요청 '음악 인터넷 정보 개선 — 가수 사진(Deezer·Fanart.tv) 등' · 알아서 진행: 키가 필요 없는 Deezer) =====
    //   Deezer 공개 API(키 없음 — 5초에 50번 한도, 여기서는 0.25초에 1번)로 가수를 찾아 사진 주소만 남김. 고르기: 이름이 같은 것(대소문자만 무시)만 — 글자까지 같은 것 먼저, 그다음 팬이 많은 쪽(Navidrome 방식 참고, 코드는 따로 씀).
    //   태그 이름으로 못 찾으면 MusicBrainz 이름(아이유 → IU)으로 한 번 더. 빈 사진(회색 그림 — 주소의 그림 번호가 비었거나 빈 값 md5)은 버림.
    //   사진은 브라우저에 바깥 주소를 주지 않고 FileStation 이 대신 받아(권한 확인 후) data/media_meta/dzimg 에 두고 보냄(앨범 그림과 같음). 기록은 dz:<가수> (받음 30일·못 찾음 하루·실패 10분)
    //   켬: 음악 인터넷 정보가 켜져 있고 '가수 사진(Deezer)'이 켜져 있을 때(기본 켬). 끔 = 새로 받지 않음, 받아 둔 것은 보임(다른 인터넷 정보와 같음)
    public static function dzOn(): bool { if (!self::on()) return false; $s = MediaNet::settings(); return !array_key_exists('mu_dz', $s) || !empty($s['mu_dz']); }
    /** Deezer 그림 주소인지 — https · *.dzcdn.net · /images/artist/<그림 번호 32자>/ · 빈 그림 아님(시험용 MUSIC_NET_DZ_BASE 를 정의하면 127.0.0.1 http 도) */
    public static function picOk(string $u): bool {
        if (strlen($u) > 300) return false;
        $re = defined('MUSIC_NET_DZ_BASE') ? '~^(?:https://[a-z0-9-]+(?:\.[a-z0-9-]+)*\.dzcdn\.net|http://127\.0\.0\.1:\d+)/images/artist/([0-9a-f]{32})/[0-9a-z\-]+\.(?:jpg|jpeg|png)$~i'
                                           : '~^https://[a-z0-9-]+(?:\.[a-z0-9-]+)*\.dzcdn\.net/images/artist/([0-9a-f]{32})/[0-9a-z\-]+\.(?:jpg|jpeg|png)$~i';
        return (bool)preg_match($re, $u, $m) && strtolower($m[1]) !== 'd41d8cd98f00b204e9800998ecf8427e';
    }
    private static function picDue(array $lib, string $name): bool {
        if (!self::dzOn() || trim($name) === '') return false;
        if (self::ppinGet((int)$lib['id'], $name)) return false;   // ★ (2026-12-15 21:18, 618차 펜닐 요청 '알아서 진행' — 가수 사진 고치기) 직접 고름·안 씀은 받을 것 아님
        return !self::fresh(self::get((int)$lib['id'], 'dz:' . self::norm($name)));
    }
    private static function dzWait(): void {
        $lh = @fopen(self::metaDir() . '/dz_rate.lock', 'c+');
        if (!$lh) { usleep(300000); return; }
        if (flock($lh, LOCK_EX)) {
            $w = (float)stream_get_contents($lh) + 0.25 - microtime(true);
            if ($w > 0 && $w < 2) usleep((int)($w * 1000000));
            ftruncate($lh, 0); rewind($lh); fwrite($lh, (string)microtime(true)); fflush($lh);
            flock($lh, LOCK_UN);
        }
        fclose($lh);
    }
    /** 가수 사진 기록(받을 때가 됐으면 Deezer 에 물음) — d: pic(그림 주소), id(Deezer 가수 번호) */
    public static function artistPic(array $lib, string $name): ?array {
        $name = trim($name);
        if ($name === '') return null;
        $libId = (int)$lib['id'];
        $key = 'dz:' . self::norm($name);
        $rec = self::get($libId, $key);
        $pin = self::ppinGet($libId, $name);   // ★ (2026-12-15 21:18, 618차 펜닐 요청 '알아서 진행' — 가수 사진 고치기) 직접 고른 사진(그대로 씀 — Deezer 에 묻지 않음)·안 씀(사진 없음)
        if ($pin && !empty($pin['off'])) return null;
        if ($pin && self::picOk((string)($pin['pic'] ?? ''))) {
            if (!is_array($rec) || empty($rec['ok']) || (string)($rec['d']['pic'] ?? '') !== (string)$pin['pic']) { $rec = ['ok' => true, 'd' => ['pic' => (string)$pin['pic'], 'id' => (int)($pin['id'] ?? 0)], 't' => time()]; self::put($libId, $key, $rec); }
            return $rec;
        }
        if (!self::dzOn()) return (is_array($rec) && !empty($rec['ok'])) ? $rec : null;
        if (!self::fresh($rec)) {
            $names = [$name];
            $ar = self::get($libId, 'ar:' . self::norm($name));
            $mbn = is_array($ar) && !empty($ar['ok']) ? trim((string)($ar['d']['mbname'] ?? '')) : '';
            if ($mbn !== '') $names[] = $mbn;
            $new = self::fetchPic($names);
            $new['t'] = time();
            if (!empty($new['err']) && is_array($rec) && !empty($rec['ok'])) { $new = $rec; $new['t'] = time() - self::OK_TTL + self::ERR_TTL; }
            self::put($libId, $key, $new);
            $rec = $new;
        }
        return $rec;
    }
    private static function fetchPic(array $names): array {
        foreach ($names as $nm) {
            $err = false;
            self::dzWait();
            $j = self::getJson(self::dzBase() . '/search/artist?' . http_build_query(['q' => $nm, 'limit' => 25], '', '&', PHP_QUERY_RFC3986), $err);
            if ($err || (is_array($j) && isset($j['error']))) return ['ok' => false, 'err' => true];   // 한도·접속 실패 — 10분 뒤 다시
            $low = mb_strtolower(trim($nm), 'UTF-8');
            $best = null;
            foreach ((array)($j['data'] ?? []) as $a) {
                $an = trim((string)(is_array($a) ? ($a['name'] ?? '') : ''));
                if ($an === '' || mb_strtolower($an, 'UTF-8') !== $low) continue;
                $pic = (string)($a['picture_big'] ?? '');
                if (!self::picOk($pic)) continue;
                $sc = [$an === trim($nm) ? 1 : 0, (int)($a['nb_fan'] ?? 0)];   // 글자까지 같은 이름 먼저, 그다음 팬이 많은 쪽
                if (!$best || $sc > $best['_sc']) $best = $a + ['_pic' => $pic, '_sc' => $sc];
            }
            if ($best) return ['ok' => true, 'd' => ['pic' => $best['_pic'], 'id' => (int)($best['id'] ?? 0)]];
        }
        self::log('가수 사진 못 찾음 ' . self::cut($names[0] ?? '', 40));
        return ['ok' => false];
    }
    /** 가수 사진 보내기(받아 둔 그림 — 없으면 켜져 있을 때 한 번 받아 둠). 보냈으면 true */
    public static function serveArtist(int $libId, string $name): bool {
        $r = self::get($libId, 'dz:' . self::norm(trim($name)));
        $pic = is_array($r) && !empty($r['ok']) ? (string)($r['d']['pic'] ?? '') : '';
        return self::servePic($pic);
    }
    /** ★ (2026-12-15 21:18, 618차 펜닐 요청 '알아서 진행' — 가수 사진 고치기) Deezer 그림 주소 하나를 보냄(받아 둔 것 — 없으면 켜져 있을 때 한 번 받아 둠). 가수 사진·고르기 창 후보 그림이 같이 씀(종전 serveArtist 의 뒷부분 그대로) */
    public static function servePic(string $pic): bool {
        if (!self::picOk($pic)) return false;
        $dir = self::metaDir() . '/dzimg';
        $f = MediaNet::cachePath($dir, sha1($pic) . '.jpg');
        if (!is_file($f)) {
            if (is_file($f . '.err') && time() - (int)@filemtime($f . '.err') < self::MISS_TTL) return false;
            if (!self::dzOn() || !MediaNet::cacheDir($f)) return false;
            $ch = curl_init($pic);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3,
                CURLOPT_MAXFILESIZE => 10485760, CURLOPT_USERAGENT => self::ua(), CURLOPT_PROTOCOLS => defined('MUSIC_NET_DZ_BASE') ? (CURLPROTO_HTTPS | CURLPROTO_HTTP) : CURLPROTO_HTTPS,
                CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS]);
            $body = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $eff = (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
            curl_close($ch);
            $eh = strtolower((string)parse_url($eff, PHP_URL_HOST));
            if ($eff !== $pic && !preg_match('~(^|\.)dzcdn\.net$~', $eh)) $code = 0;   // 넘긴 곳도 Deezer 그림 서버만
            $isImg = is_string($body) && strlen($body) > 100 && (strncmp($body, "\xFF\xD8\xFF", 3) === 0 || strncmp($body, "\x89PNG", 4) === 0);
            if ($code !== 200 || !$isImg) { @touch($f . '.err'); self::log('가수 사진 받기 실패 HTTP ' . $code); return false; }
            $tmp = $f . '.tmp' . getmypid();
            if (@file_put_contents($tmp, $body) === false || !@rename($tmp, $f)) { @unlink($tmp); return false; }
            @unlink($f . '.err');
            if (mt_rand(1, 50) === 1) MediaNet::cacheSweep($dir);
        } else MediaNet::cacheTouch($f);
        if (self::$imgOnly) return true;   // 724차: 미리 받기 — 저장만
        $head = (string)@file_get_contents($f, false, null, 0, 4);
        while (ob_get_level()) ob_end_clean();
        header_remove('Pragma');
        header_remove('Expires');
        header('Content-Type: ' . (strncmp($head, "\x89PNG", 4) === 0 ? 'image/png' : 'image/jpeg'));
        header('Content-Length: ' . (int)filesize($f));
        header('Cache-Control: private, max-age=2592000');
        header('X-Content-Type-Options: nosniff');
        readfile($f);
        return true;
    }
    // ★ (2026-12-15 16:31, 613차 펜닐 요청 '음악 라이브러리 관리에 인터넷 정보가 미디어처럼 뭔가 없음 — 개선') 미리 받기(전체 받기)·목록 그림이 쓰는 판정 — 앨범 화면을 열 때(album)와 같은 기준
    /** 앨범의 서명(태그를 고치면 다시 찾게 — album 과 같음) */
    private static function albumSig(array $al): string {
        $artist = !empty($al['various']) ? '' : trim((string)($al['artist'] ?? ''));
        return self::norm(trim((string)($al['title'] ?? ''))) . '|' . self::norm($artist);
    }
    /** 이 앨범을 지금 물어야 하는지(켜짐 · 제목·가수가 있음 · 기록이 없거나 다시 물을 때 — 받음 30일·못 찾음 하루·실패 10분 · 태그가 바뀜) */
    public static function albumDue(array $lib, array $al): bool {
        if (!self::on() || ($al['kind'] ?? 'album') !== 'album') return false;
        $title = trim((string)($al['title'] ?? ''));
        $artist = !empty($al['various']) ? '' : trim((string)($al['artist'] ?? ''));
        $k = (string)($al['key'] ?? '');
        if ($k === '' || $title === '' || ($artist === '' && empty($al['various']))) return false;   // 찾을 수 없는 앨범(제목·가수 없음) — 세지 않음
        $pin = self::pinGet((int)$lib['id'], $k);   // ★ (2026-12-15 18:46, 616차 펜닐 요청 '음악 앨범 연결 고치기' · 알아서 진행) 안 씀이면 받을 것 아님 · 고른 앨범과 다른 기록이면 받을 것
        if ($pin && !empty($pin['off'])) return false;
        if ($artist !== '' && self::picDue($lib, $artist)) return true;   // ★ (2026-12-15 17:31, 614차 펜닐 요청 '음악 인터넷 정보 개선 — 가수 사진(Deezer·Fanart.tv) 등' · 알아서 진행: 키가 필요 없는 Deezer) 가수 사진을 물을 때가 된 가수의 앨범도(전체 받기가 앨범 단위로 받으며 사진도)
        $rec = self::get((int)$lib['id'], 'al:' . $k);
        if (is_array($rec) && ($rec['sig'] ?? '') !== self::albumSig($al)) return true;
        if ($pin && (string)($pin['rg'] ?? '') !== '' && is_array($rec) && !empty($rec['ok']) && (string)($rec['d']['rgid'] ?? '') !== (string)$pin['rg']) return true;
        return !self::fresh($rec);
    }
    /** 마지막으로 쓴 기록이 접속 실패인지(전체 받기가 쉬어 가기) · 받아 둔 정보가 있는지 */
    public static function albumErr(int $libId, string $key): bool { $r = self::get($libId, 'al:' . $key); return is_array($r) && !empty($r['err']); }
    public static function albumHas(int $libId, string $key): bool { $r = self::get($libId, 'al:' . $key); return is_array($r) && !empty($r['ok']); }
    /** 목록 카드 — 받아 둔 앨범 그림(Cover Art Archive) 주소를 wcov 로(내가 고른 그림 파일이 있는 앨범은 빼고 · 태그가 바뀐 기록은 안 씀 · 바깥 접속 없음).
     *  화면은 내 그림(곡 안 그림 → 폴더 그림)이 없거나 못 읽을 때만 씀. 그림은 처음 볼 때 서버가 받아 둠(mu_net_cover — 끔이면 받아 둔 것만) */
    public static function applyCached(array $lib, array $items): array {
        $libId = (int)$lib['id'];
        foreach ($items as &$it) {
            if (!is_array($it) || ($it['kind'] ?? 'album') !== 'album' || !empty($it['art_i'])) continue;
            $k = (string)($it['key'] ?? '');
            if (!preg_match('/^[0-9a-f]{16}$/', $k)) continue;
            $r = self::get($libId, 'al:' . $k);
            if (!is_array($r) || empty($r['ok']) || ($r['sig'] ?? '') !== self::albumSig($it)) continue;
            $rg = (string)($r['d']['rgid'] ?? '');
            if (!preg_match('/^[0-9a-f\-]{36}$/', $rg)) continue;
            $it['wcov'] = 'api.php?action=mu_net_cover&lib=' . $libId . '&key=' . $k . '&v=' . substr($rg, 0, 8);
        }
        unset($it);
        // ★ (2026-12-15 17:31, 614차 펜닐 요청 '음악 인터넷 정보 개선 — 가수 사진(Deezer·Fanart.tv) 등' · 알아서 진행: 키가 필요 없는 Deezer) 가수 카드·가수 화면 — 받아 둔 가수 사진 주소(wart, 바깥 접속 없음). 같은 가수는 한 번만 봄
        $seen = [];
        foreach ($items as &$it) {
            if (!is_array($it) || ($it['kind'] ?? 'album') !== 'album' || !empty($it['various'])) continue;
            $an = trim((string)($it['artist'] ?? ''));
            if ($an === '') continue;
            $nk = self::norm($an);
            if (!array_key_exists($nk, $seen)) { $r = self::get($libId, 'dz:' . $nk); $seen[$nk] = (is_array($r) && !empty($r['ok']) && self::picOk((string)($r['d']['pic'] ?? ''))) ? 'api.php?action=mu_net_artimg&lib=' . $libId . '&name=' . rawurlencode($an) . '&v=' . substr(sha1((string)$r['d']['pic']), 0, 8) : ''; }
            if ($seen[$nk] !== '') $it['wart'] = $seen[$nk];
        }
        unset($it);
        return $items;
    }

    // ===== 바깥 요청 =====
    /** MusicBrainz 1초 1번 — 서버 전체 줄 세우기(파일 잠금 + 마지막 시각) */
    private static function mbWait(): void {
        $dir = self::metaDir();
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        $lh = @fopen($dir . '/mb_rate.lock', 'c+');
        if (!$lh) { usleep(1100000); return; }
        if (flock($lh, LOCK_EX)) {
            $last = (float)stream_get_contents($lh);
            $wait = $last + 1.1 - microtime(true);
            if ($wait > 0 && $wait < 5) usleep((int)($wait * 1000000));
            ftruncate($lh, 0); rewind($lh); fwrite($lh, (string)microtime(true)); fflush($lh);
            flock($lh, LOCK_UN);
        }
        fclose($lh);
    }
    // ★ (2026-12-20 11:27, 695차 펜닐 요청 '알아서 안전하게' · 서버 기록 media_2026-12-20.log·bgfill_mu_s0.json)
    //   기록: MusicBrainz 가 거의 모든 요청에 503(요청이 많음 — 잠깐 뒤에)을 줌 → 접속 실패는 10분 뒤 다시 묻는 규칙(ERR_TTL)이라 자동 확인이 10분마다 음악 받기를
    //   새로 시작(56번째 회차 · 16개 물어 0개 받음)하며 같은 거절을 되풀이. → MusicBrainz 가 503·429 를 연달아 3번 주면 '쉬어 가기' — 그동안 MusicBrainz 에는 묻지 않고
    //   (접속 실패로 바로 돌려줌), 쉬는 시간은 30분 → 1시간 → 2시간 → 6시간(그 뒤로 6시간). 한 번이라도 200 을 받으면 셈·단계를 처음으로.
    //   상태: media_meta/mb_hold.json {n: 연달은 거절 수, step: 다음 쉬는 단계, until: 쉬는 끝 시각}. Deezer·LRCLIB 는 상관없음
    const MB_HOLD = [1800, 3600, 7200, 21600];
    private static function mbHoldFile(): string { return self::metaDir() . '/mb_hold.json'; }
    private static function mbHoldRead(): array { $f = self::mbHoldFile(); $j = is_file($f) ? json_decode((string)@file_get_contents($f), true) : null; return is_array($j) ? $j : []; }
    /** 쉬는 중이면 끝나는 시각(유닉스 초), 아니면 0 */
    public static function mbHeld(): int { $h = self::mbHoldRead(); $u = (int)($h['until'] ?? 0); return $u > time() ? $u : 0; }
    private static function mbHoldNote(bool $ok): void {
        $dir = self::metaDir();
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        $lh = @fopen($dir . '/mb_hold.lock', 'c');
        if (!$lh || !flock($lh, LOCK_EX)) { if ($lh) fclose($lh); return; }
        $h = self::mbHoldRead();
        if ($ok) {
            if (!empty($h['n']) || !empty($h['step']) || !empty($h['until'])) @file_put_contents(self::mbHoldFile(), json_encode(['n' => 0, 'step' => 0, 'until' => 0]), LOCK_EX);   // 처음으로(바뀔 때만 씀)
        } else {
            $n = (int)($h['n'] ?? 0) + 1;
            $step = (int)($h['step'] ?? 0);
            $until = (int)($h['until'] ?? 0);
            if ($n >= 3 && $until <= time()) {
                $sec = self::MB_HOLD[min($step, count(self::MB_HOLD) - 1)];
                $until = time() + $sec;
                $step = min($step + 1, count(self::MB_HOLD) - 1);
                $n = 0;
                self::log('MusicBrainz 가 요청을 거절함(연달아 3번) — ' . intdiv($sec, 60) . '분 쉬고 ' . date('H:i', $until) . ' 에 다시');
            }
            @file_put_contents(self::mbHoldFile(), json_encode(['n' => $n, 'step' => $step, 'until' => $until]), LOCK_EX);
        }
        flock($lh, LOCK_UN);
        fclose($lh);
    }
    /** GET JSON — 실패면 null, $err 에 접속 실패·서버 오류·요청 한도 여부 */
    private static function getJson(string $url, bool &$err, bool $mb = false): ?array {
        if ($mb && self::mbHeld()) { $err = true; return null; }   // ★ (2026-12-20 11:27, 695차 펜닐 요청 '알아서 안전하게' · 서버 기록 media_2026-12-20.log·bgfill_mu_s0.json) 쉬는 중 — 묻지 않음(접속 실패로 — 기록은 쉬는 끝 뒤에 다시 물을 수 있게 됨)
        if ($mb) self::mbWait();
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Accept: application/json'], CURLOPT_TIMEOUT => 12, CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_MAXFILESIZE => 4194304, CURLOPT_USERAGENT => self::ua(),
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
        ]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $cerr = curl_errno($ch);
        if (class_exists('MediaNet')) MediaNet::sslSeen($cerr);   // ★ (2026-12-18 10:40, 653차 펜닐 요청 'cacert.pem — 서버 환경에 따라 자동으로 알려 주기') 인증서 확인 실패면 관리 창에 경고
        curl_close($ch);
        if ($mb && ($code === 503 || $code === 429)) self::mbHoldNote(false);   // ★ (2026-12-20 11:27, 695차 펜닐 요청 '알아서 안전하게' · 서버 기록 media_2026-12-20.log·bgfill_mu_s0.json) 거절 셈
        elseif ($mb && $code === 200) self::mbHoldNote(true);
        if ($cerr || $body === false || $code === 0 || $code >= 500 || $code === 429 || $code === 503 || $code === 403) {
            $err = true;
            self::log('접속 실패 ' . preg_replace('~^https?://([^/]+).*$~', '$1', $url) . ' HTTP ' . $code . ' curl ' . $cerr);
            return null;
        }
        if ($code !== 200) return null;
        $j = json_decode((string)$body, true);
        return is_array($j) ? $j : null;
    }
    private static function lq(string $s): string { return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $s) . '"'; }   // Lucene 따옴표 안

    // ===== 앨범 =====
    /**
     * 앨범 정보 — ['ok'=>bool, 'd'=>[...]] 또는 꺼짐이면 null. $al 은 상세 항목(제목·가수·여러 아티스트 여부).
     *   d: rgid, date(발매일), type(정규·싱글·EP…), label, catno, country, genres[], cover(그림 있음 여부)
     */
    public static function album(array $lib, array $al): ?array {
        $libId = (int)$lib['id'];
        $key = 'al:' . (string)($al['key'] ?? '');
        $pin = self::pinGet($libId, (string)($al['key'] ?? ''));   // ★ (2026-12-15 18:46, 616차 펜닐 요청 '음악 앨범 연결 고치기' · 알아서 진행) 직접 고른 앨범(그 번호로 받음)·안 씀(받지 않음)
        if ($pin && !empty($pin['off'])) return null;
        $pinRg = $pin ? (string)($pin['rg'] ?? '') : '';
        $rec = self::get($libId, $key);   // ★ (2026-12-09 07:27, 500차 펜닐 요청 '파일이 수백만 개여도 문제없게') 그 조각만
        $title = trim((string)($al['title'] ?? ''));
        $artist = !empty($al['various']) ? '' : trim((string)($al['artist'] ?? ''));
        $sig = self::norm($title) . '|' . self::norm($artist);   // 태그를 고치면 다시 찾게
        if (is_array($rec) && ($rec['sig'] ?? '') !== $sig) $rec = null;
        if ($pinRg !== '' && is_array($rec) && !empty($rec['ok']) && (string)($rec['d']['rgid'] ?? '') !== $pinRg) $rec = null;   // ★ (2026-12-15 18:46, 616차 펜닐 요청 '음악 앨범 연결 고치기' · 알아서 진행) 고른 앨범과 다른 받은 기록 — 다시
        if (!self::on()) return (is_array($rec) && !empty($rec['ok'])) ? $rec : null;   // ★ (2026-12-08 14:28, 472차 펜닐 요청) 끔 = 새로 받지 않음, 받아 둔 것은 계속(펜닐 결정 — 미디어 TMDB·MetaTube 와 같게. 471차까지는 안 보였음)
        if (!self::fresh($rec)) {
            $new = $pinRg !== '' ? self::fetchAlbumById($pinRg) : (($title === '' || ($artist === '' && empty($al['various']))) ? ['ok' => false, 'noq' => true] : self::fetchAlbum($title, $artist, !empty($al['various']), $artist !== '' ? self::artistId($lib, $artist) : ''));
            $new['t'] = time();
            $new['sig'] = $sig;
            if (!empty($new['err']) && is_array($rec) && !empty($rec['ok'])) { $new = $rec; $new['t'] = time() - self::OK_TTL + self::ERR_TTL; }
            self::put($libId, $key, $new);
            $rec = $new;
        }
        return $rec;
    }
    /** ★ (2026-12-08 14:28, 472차 펜닐 요청) 가수 번호(MusicBrainz) — 아티스트 정보(받아 둔 것·새로 찾기)에서. 못 찾으면 '' */
    private static function artistId(array $lib, string $name): string {
        $r = self::artist($lib, $name);
        return (is_array($r) && !empty($r['ok'])) ? (string)($r['d']['id'] ?? '') : '';
    }
    /** 결과의 가수가 맞는지 — 가수 번호가 같거나, 이름(표시 이름·가수 이름·정렬 이름)이 같으면 */
    private static function creditOk(array $acs, string $artist, string $arid): bool {
        $na = self::norm($artist);
        $joined = '';
        foreach ($acs as $ac) {
            if (!is_array($ac)) continue;
            $joined .= (string)($ac['name'] ?? '') . (string)($ac['joinphrase'] ?? '');
            if ($arid !== '' && (string)($ac['artist']['id'] ?? '') === $arid) return true;
            foreach ([(string)($ac['name'] ?? ''), (string)($ac['artist']['name'] ?? ''), (string)($ac['artist']['sort-name'] ?? '')] as $x) if ($x !== '' && self::norm($x) === $na) return true;
        }
        return $joined !== '' && (self::norm($joined) === $na || strpos(self::norm($joined), $na) !== false);
    }
    private static function fetchAlbum(string $title, string $artist, bool $various, string $arid = ''): array {
        $err = false;
        $q = 'releasegroup:' . self::lq($title) . ($arid !== '' ? ' AND arid:' . $arid : ($artist !== '' ? ' AND artist:' . self::lq($artist) : ''));
        $j = self::getJson(self::mbBase() . '/release-group/?' . http_build_query(['query' => $q, 'fmt' => 'json', 'limit' => 8], '', '&', PHP_QUERY_RFC3986), $err, true);
        if ($err) return ['ok' => false, 'err' => true];
        $hit = null;
        $nt = self::norm($title);
        $na = self::norm($artist);
        foreach ((array)($j['release-groups'] ?? []) as $g) {
            if (!is_array($g) || (int)($g['score'] ?? 0) < 90 || self::norm((string)($g['title'] ?? '')) !== $nt) continue;
            $credit = '';
            foreach ((array)($g['artist-credit'] ?? []) as $ac) $credit .= is_array($ac) ? (string)($ac['name'] ?? '') . (string)($ac['joinphrase'] ?? '') : '';
            if ($artist !== '' && !self::creditOk((array)($g['artist-credit'] ?? []), $artist, $arid)) continue;   // ★ (2026-12-08 14:28, 472차 펜닐 요청) 가수 번호로도
            if ($various && $artist === '' && self::norm($credit) !== self::norm('Various Artists')) continue;
            if (!preg_match('/^[0-9a-f\-]{36}$/', (string)($g['id'] ?? ''))) continue;
            $hit = $g;
            break;
        }
        if (!$hit) { self::log('앨범 못 찾음 ' . self::cut($title, 40)); return ['ok' => false]; }
        $d = ['rgid' => (string)$hit['id']];
        $date = (string)($hit['first-release-date'] ?? '');
        if (preg_match('/^(\d{4})(?:-(\d{2}))?(?:-(\d{2}))?$/', $date, $m)) $d['date'] = $m[0];
        $type = self::cut($hit['primary-type'] ?? '', 30);
        $sec = array_values(array_filter(array_map(function ($x) { return self::cut($x, 30); }, (array)($hit['secondary-types'] ?? []))));
        if ($type !== '' || $sec) $d['type'] = trim($type . ($sec ? ' · ' . implode(' · ', $sec) : ''), ' ·');
        $tags = [];
        $tl = (array)($hit['tags'] ?? []);
        usort($tl, function ($a, $b) { return (int)($b['count'] ?? 0) - (int)($a['count'] ?? 0); });
        foreach ($tl as $tg) { $n = self::cut(is_array($tg) ? ($tg['name'] ?? '') : '', 30); if ($n !== '' && !in_array($n, $tags, true)) $tags[] = $n; if (count($tags) >= 6) break; }
        if ($tags) $d['genres'] = $tags;
        // 레이블·카탈로그 번호·국가 — 대표 음반 하나(공식 우선)
        $rel = null;
        foreach ((array)($hit['releases'] ?? []) as $r) { if (is_array($r) && preg_match('/^[0-9a-f\-]{36}$/', (string)($r['id'] ?? ''))) { if (!$rel || (($r['status'] ?? '') === 'Official' && ($rel['status'] ?? '') !== 'Official')) $rel = $r; } }
        if ($rel) {
            $rj = self::getJson(self::mbBase() . '/release/' . $rel['id'] . '?' . http_build_query(['inc' => 'labels', 'fmt' => 'json'], '', '&', PHP_QUERY_RFC3986), $err, true);
            if ($err) return ['ok' => false, 'err' => true];
            if (is_array($rj)) {
                foreach ((array)($rj['label-info'] ?? []) as $li) {
                    if (!is_array($li)) continue;
                    $ln = self::cut($li['label']['name'] ?? '', 80);
                    if ($ln !== '' && empty($d['label'])) $d['label'] = $ln;
                    $cn = self::cut($li['catalog-number'] ?? '', 40);
                    if ($cn !== '' && empty($d['catno'])) $d['catno'] = $cn;
                }
                $co = self::cut($rj['country'] ?? '', 4);
                if (preg_match('/^[A-Z]{2}$/', $co)) $d['country'] = $co;
            }
        }
        return ['ok' => true, 'd' => $d];
    }

    // ===== 아티스트 =====
    /** 아티스트 정보 — d: type(사람·그룹…), country, area, begin, end, ended, disambig, genres[] */
    public static function artist(array $lib, string $name): ?array {
        $libId = (int)$lib['id'];
        $name = trim($name);
        if ($name === '') return null;
        $key = 'ar:' . self::norm($name);
        $rec = self::get($libId, $key);   // ★ (2026-12-09 07:27, 500차 펜닐 요청 '파일이 수백만 개여도 문제없게') 그 조각만
        if (!self::on()) return (is_array($rec) && !empty($rec['ok'])) ? $rec : null;   // ★ (2026-12-08 14:28, 472차 펜닐 요청) 끔 = 받아 둔 것만
        if (is_array($rec) && !empty($rec['ok']) && !isset($rec['d']['id'])) $rec['t'] = 0;   // ★ (2026-12-08 14:28, 472차 펜닐 요청) 470차에 받은 것(가수 번호 없음) — 한 번 새로 받아 번호를 남김
        if (!self::fresh($rec)) {
            $new = self::fetchArtist($name);
            $new['t'] = time();
            if (!empty($new['err']) && is_array($rec) && !empty($rec['ok'])) { $new = $rec; $new['t'] = time() - self::OK_TTL + self::ERR_TTL; }
            self::put($libId, $key, $new);
            $rec = $new;
        }
        return $rec;
    }
    private static function fetchArtist(string $name): array {
        $err = false;
        $j = self::getJson(self::mbBase() . '/artist/?' . http_build_query(['query' => 'artist:' . self::lq($name), 'fmt' => 'json', 'limit' => 5], '', '&', PHP_QUERY_RFC3986), $err, true);
        if ($err) return ['ok' => false, 'err' => true];
        $nn = self::norm($name);
        $hit = null;
        foreach ((array)($j['artists'] ?? []) as $a) {
            if (!is_array($a) || (int)($a['score'] ?? 0) < 90) continue;
            $names = [(string)($a['name'] ?? ''), (string)($a['sort-name'] ?? '')];
            foreach ((array)($a['aliases'] ?? []) as $al) if (is_array($al)) $names[] = (string)($al['name'] ?? '');
            $ok = false;
            foreach ($names as $x) if ($x !== '' && self::norm($x) === $nn) { $ok = true; break; }
            if ($ok) { $hit = $a; break; }
        }
        if (!$hit) { self::log('아티스트 못 찾음 ' . self::cut($name, 40)); return ['ok' => false]; }
        $d = [];
        if (preg_match('/^[0-9a-f\-]{36}$/', (string)($hit['id'] ?? ''))) $d['id'] = (string)$hit['id'];   // ★ (2026-12-08 14:28, 472차 펜닐 요청) 가수 번호 — 곡·앨범을 이 번호로 찾음(태그 '뉴진스' ↔ MB 'NewJeans')
        $mbn = self::cut($hit['name'] ?? '', 120);
        if ($mbn !== '' && self::norm($mbn) !== $nn) $d['mbname'] = $mbn;   // ★ (2026-12-15 17:31, 614차 펜닐 요청 '음악 인터넷 정보 개선 — 가수 사진(Deezer·Fanart.tv) 등' · 알아서 진행: 키가 필요 없는 Deezer) MusicBrainz 이름(태그 '아이유' ↔ 'IU') — 가수 사진을 이 이름으로도 찾음
        foreach (['type' => 20, 'disambiguation' => 120] as $k => $n) { $v = self::cut($hit[$k] ?? '', $n); if ($v !== '') $d[$k === 'disambiguation' ? 'disambig' : $k] = $v; }
        $co = self::cut($hit['country'] ?? '', 4);
        if (preg_match('/^[A-Z]{2}$/', $co)) $d['country'] = $co;
        $ar = self::cut($hit['area']['name'] ?? '', 60);
        if ($ar !== '') $d['area'] = $ar;
        foreach (['begin', 'end'] as $k) { $v = (string)($hit['life-span'][$k] ?? ''); if (preg_match('/^\d{4}(-\d{2}){0,2}$/', $v)) $d[$k] = $v; }
        if (!empty($hit['life-span']['ended'])) $d['ended'] = true;
        $tags = [];
        $tl = (array)($hit['tags'] ?? []);
        usort($tl, function ($a, $b) { return (int)($b['count'] ?? 0) - (int)($a['count'] ?? 0); });
        foreach ($tl as $tg) { $n = self::cut(is_array($tg) ? ($tg['name'] ?? '') : '', 30); if ($n !== '' && !in_array($n, $tags, true)) $tags[] = $n; if (count($tags) >= 6) break; }
        if ($tags) $d['genres'] = $tags;
        return ['ok' => true, 'd' => $d];
    }

    // ===== 곡(녹음) — ★ (2026-12-08 14:28, 472차 펜닐 요청) 재생 중인 곡 정보: 가수+곡 이름으로 원래 앨범·발매일·종류·장르(모음 폴더에서도 곡마다) =====
    /** d: album(원래 앨범 이름), date, type, rgid(그림), genres[] */
    public static function recording(array $lib, string $artist, string $title): ?array {
        $artist = trim($artist); $title = trim($title);
        if ($artist === '' || $title === '') return null;
        $libId = (int)$lib['id'];
        $key = self::recKey($artist, $title);
        $rec = self::get($libId, $key);   // ★ (2026-12-09 07:27, 500차 펜닐 요청 '파일이 수백만 개여도 문제없게') 그 조각만
        if (!self::on()) return (is_array($rec) && !empty($rec['ok'])) ? $rec : null;   // 끔 = 받아 둔 것만
        if (!self::fresh($rec)) {
            $new = self::fetchRecording($artist, $title, self::artistId($lib, $artist));
            $new['t'] = time();
            if (!empty($new['err']) && is_array($rec) && !empty($rec['ok'])) { $new = $rec; $new['t'] = time() - self::OK_TTL + self::ERR_TTL; }
            self::put($libId, $key, $new);
            $rec = $new;
        }
        return $rec;
    }
    public static function recKey(string $artist, string $title): string { return 'rec:' . sha1(self::norm($artist) . '|' . self::norm($title, false)); }
    private static function fetchRecording(string $artist, string $title, string $arid = ''): array {
        $err = false;
        $q = 'recording:' . self::lq($title) . ($arid !== '' ? ' AND arid:' . $arid : ' AND artist:' . self::lq($artist));
        $j = self::getJson(self::mbBase() . '/recording/?' . http_build_query(['query' => $q, 'fmt' => 'json', 'limit' => 10], '', '&', PHP_QUERY_RFC3986), $err, true);
        if ($err) return ['ok' => false, 'err' => true];
        $nt = self::norm($title, false);
        $na = self::norm($artist);
        $best = null; $bestScore = -1;
        foreach ((array)($j['recordings'] ?? []) as $r) {
            if (!is_array($r) || (int)($r['score'] ?? 0) < 90 || self::norm((string)($r['title'] ?? ''), false) !== $nt) continue;
            if (!self::creditOk((array)($r['artist-credit'] ?? []), $artist, $arid)) continue;
            // 그 녹음이 실린 음반 가운데 원래 앨범을 고름 — 공식 · 모음집(Compilation)이 아닌 것 · 가장 이른 발매일
            foreach ((array)($r['releases'] ?? []) as $rel) {
                if (!is_array($rel)) continue;
                $rg = is_array($rel['release-group'] ?? null) ? $rel['release-group'] : [];
                if (!preg_match('/^[0-9a-f\-]{36}$/', (string)($rg['id'] ?? ''))) continue;
                $sec = array_map('strval', (array)($rg['secondary-types'] ?? []));
                $date = (string)($rel['date'] ?? '');
                $sc = (($rel['status'] ?? '') === 'Official' ? 4 : 0) + (in_array('Compilation', $sec, true) ? 0 : 2) + (in_array((string)($rg['primary-type'] ?? ''), ['Album', 'Single', 'EP'], true) ? 1 : 0);
                $better = $sc > $bestScore || ($sc === $bestScore && $date !== '' && ($best === null || $best['date'] === '' || strcmp($date, $best['date']) < 0));
                if ($better) { $bestScore = $sc; $best = ['rel' => $rel, 'rg' => $rg, 'date' => $date, 'r' => $r]; }
            }
        }
        if (!$best) { self::log('곡 못 찾음 ' . self::cut($title, 40)); return ['ok' => false]; }
        $d = ['rgid' => (string)$best['rg']['id']];
        $al = self::cut($best['rg']['title'] ?? ($best['rel']['title'] ?? ''), 200);
        if ($al !== '') $d['album'] = $al;
        $date = (string)($best['rg']['first-release-date'] ?? $best['date']);
        if (preg_match('/^\d{4}(-\d{2}){0,2}$/', $date)) $d['date'] = $date;
        $type = self::cut($best['rg']['primary-type'] ?? '', 30);
        $sec = array_values(array_filter(array_map(function ($x) { return self::cut($x, 30); }, (array)($best['rg']['secondary-types'] ?? []))));
        if ($type !== '' || $sec) $d['type'] = trim($type . ($sec ? ' · ' . implode(' · ', $sec) : ''), ' ·');
        $tags = [];
        $tl = (array)($best['r']['tags'] ?? []);
        usort($tl, function ($a, $b) { return (int)($b['count'] ?? 0) - (int)($a['count'] ?? 0); });
        foreach ($tl as $tg) { $n = self::cut(is_array($tg) ? ($tg['name'] ?? '') : '', 30); if ($n !== '' && !in_array($n, $tags, true)) $tags[] = $n; if (count($tags) >= 6) break; }
        if ($tags) $d['genres'] = $tags;
        return ['ok' => true, 'd' => $d];
    }

    // ===== 앨범 그림(Cover Art Archive) =====
    /**
     * 그림 보내기(권한은 부르는 쪽이 확인) — 받아 둔 앨범 정보의 rgid 로 front-500. 받아 둔 것이 있으면 그것, 없으면 받아 저장.
     *   Cover Art Archive 는 archive.org 로 넘겨 주므로 https 넘김만 3번까지 따라감. 실패는 하루 쉼(그림이 없는 앨범이 많음).
     */
    /**
     * ★ (2026-12-08 22:59, 483차 펜닐 요청 '음악쪽은 메타 정보를 재대로 가져오는지를 모르겟네') [연결 시험] — 세 곳에 한 번씩 물음.
     *   MusicBrainz(앨범·아티스트 — 1초 1번 줄 세움 그대로) · Cover Art Archive(앨범 그림 — 없는 번호로 물어 대답만 오면 접속됨) · LRCLIB(가사).
     *   결과: ['ok'=>모두 정상, 'parts'=>[[이름, 정상?, 까닭]]]. 켬·끔과 상관없이 관리자가 누를 때만(바깥 접속 1번씩)
     */
    public static function test(): array {
        if (!function_exists('curl_init')) return ['ok' => false, 'parts' => [['curl', false, 'curl']]];
        $probe = function (string $url, bool $mb, callable $good): array {
            if ($mb) self::mbWait();
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Accept: application/json'], CURLOPT_TIMEOUT => 12, CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_FOLLOWLOCATION => false, CURLOPT_MAXFILESIZE => 4194304, CURLOPT_USERAGENT => self::ua(),
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
            ]);
            $body = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $cerr = curl_errno($ch);
            if (class_exists('MediaNet')) MediaNet::sslSeen($cerr);   // ★ (2026-12-18 10:40, 653차 펜닐 요청 'cacert.pem — 서버 환경에 따라 자동으로 알려 주기') 인증서 확인 실패면 관리 창에 경고
            curl_close($ch);
            if ($cerr) {
                self::log('연결 시험 실패 ' . preg_replace('~^https?://([^/]+).*$~', '$1', $url) . ' HTTP ' . $code . ' curl ' . $cerr);
                if (in_array($cerr, [35, 51, 53, 58, 60, 77, 83], true)) return [false, __('mu_net_t_ssl', '인증서 확인 실패 — php.ini 의 curl.cainfo') . ' (curl ' . $cerr . ')'];
                if ($cerr === 6) return [false, __('mu_net_t_dns', '주소 못 찾음(DNS)') . ' (curl 6)'];
                if ($cerr === 28) return [false, __('mu_net_t_timeout', '응답 없음(시간 초과)') . ' (curl 28)'];
                return [false, __('mu_net_t_conn', '접속 안 됨') . ' (curl ' . $cerr . ')'];
            }
            if (!$good($code, (string)$body)) {
                self::log('연결 시험 응답 이상 ' . preg_replace('~^https?://([^/]+).*$~', '$1', $url) . ' HTTP ' . $code);
                return [false, __('mu_net_t_http', '응답 이상') . ' (HTTP ' . $code . ')'];
            }
            if (class_exists('MediaNet')) MediaNet::sslClear();   // ★ (2026-12-18 10:40, 653차) 보안 연결이 됨 — 인증서 경고 지움
            return [true, ''];
        };
        $json = function (int $code, string $body, string $need): bool { if ($code !== 200) return false; $j = json_decode($body, true); return is_array($j) && ($need === '' || isset($j[$need])); };
        $parts = [];
        $r = $probe(self::mbBase() . '/artist?' . http_build_query(['query' => 'artist:"Radiohead"', 'limit' => 1, 'fmt' => 'json'], '', '&', PHP_QUERY_RFC3986), true,
            function ($c, $b) use ($json) { return $json($c, $b, 'artists'); });
        $parts[] = ['MusicBrainz', $r[0], $r[1]];
        $r = $probe(self::caaBase() . '/release-group/00000000-0000-0000-0000-000000000000', false,
            function ($c, $b) { return $c >= 200 && $c < 500 && $c !== 403 && $c !== 429; });   // 없는 번호 — 400·404 면 서버까지 닿은 것
        $parts[] = ['Cover Art Archive', $r[0], $r[1]];
        $r = $probe(self::lrcBase() . '/search?' . http_build_query(['q' => 'Radiohead Creep'], '', '&', PHP_QUERY_RFC3986), false,
            function ($c, $b) { if ($c !== 200) return false; $j = json_decode($b, true); return is_array($j); });
        $parts[] = ['LRCLIB', $r[0], $r[1]];
        $ok = true;
        foreach ($parts as $x) if (!$x[1]) $ok = false;
        $s = MediaNet::settings();
        if (!array_key_exists('mu_dz', $s) || !empty($s['mu_dz'])) {   // ★ (2026-12-15 17:31, 614차 펜닐 요청 '음악 인터넷 정보 개선 — 가수 사진(Deezer·Fanart.tv) 등' · 알아서 진행: 키가 필요 없는 Deezer) 가수 사진(Deezer) — 결과에 보이기만(못 찾음 기록 지우기 판단은 종전 세 곳)
            $r = $probe(self::dzBase() . '/search/artist?' . http_build_query(['q' => 'Radiohead', 'limit' => 1], '', '&', PHP_QUERY_RFC3986), false,
                function ($c, $b) use ($json) { return $json($c, $b, 'data'); });
            $parts[] = ['Deezer', $r[0], $r[1]];
        }
        return ['ok' => $ok, 'parts' => $parts];
    }

    /** ★ (2026-12-08 23:55, 486차 펜닐 요청 '[연결 시험] 성공 시 못 찾음 기록 지우기') 음악 — 앨범·아티스트·곡 기록(mb_*.json)의 못 찾음·접속 실패, 앨범 그림 실패 표시, 가사 못 찾음 파일을 지움(5초까지). 지운 개수 */
    public static function clearMisses(): int {
        $dir = self::metaDir();
        $n = MediaNet::pruneMisses(MediaNet::storeFiles('mb_')) + MediaNet::pruneMarks($dir . '/mbimg') + MediaNet::pruneMarks($dir . '/dzimg');   // ★ (2026-12-09 07:27, 500차 펜닐 요청 '파일이 수백만 개여도 문제없게') 옛 한 파일 + 조각
        $t0 = microtime(true);
        foreach (array_merge(glob($dir . '/lrc/*.json') ?: [], glob($dir . '/lrc/*/*.json') ?: []) as $f) {   // ★ (2026-12-09 07:27, 500차 펜닐 요청 '파일이 수백만 개여도 문제없게') 나눈 폴더 안도
            if (microtime(true) - $t0 > 5) break;
            $r = json_decode((string)@file_get_contents($f), true);
            if (!is_array($r) || empty($r['ok'])) { if (@unlink($f)) $n++; }
        }
        return $n;
    }

    private static bool $imgOnly = false;   // 724차: 켜져 있으면 그림을 받아서 저장만 하고 보내지 않음(MediaNet::$imgOnly 와 같은 방식)
    /** ★ (2026-12-23 09:00, 724차 펜닐 요청 '홈/라이브러리 다 백그라운드에서 미리미리 되게 해줘') 앨범 그림·가수 사진 미리 받기(MediaAuto::thumbRun) — 가수 사진이면 $name */
    public static function warmPic(int $libId, string $alKey, string $name = ''): bool {
        self::$imgOnly = true;
        try { return $name !== '' ? self::serveArtist($libId, $name) : self::serveCover($libId, 'al:' . $alKey); }
        catch (\Throwable $e) { return false; }
        finally { self::$imgOnly = false; }
    }
    public static function serveCover(int $libId, string $alKey): bool {
        $r = self::get($libId, $alKey);   // ★ (2026-12-09 07:27, 500차 펜닐 요청 '파일이 수백만 개여도 문제없게') · ★ (2026-12-08 14:28, 472차 펜닐 요청) 앨범('al:열쇠')·곡('rec:…') 받아 둔 것 모두
        $rg = is_array($r) && !empty($r['ok']) ? (string)($r['d']['rgid'] ?? '') : '';
        if (!preg_match('/^[0-9a-f\-]{36}$/', $rg)) return false;
        $dir = self::metaDir() . '/mbimg';
        $f = MediaNet::cachePath($dir, $rg . '.jpg');   // ★ (2026-12-09 07:27, 500차 펜닐 요청 '파일이 수백만 개여도 문제없게') 폴더 256개
        if (!is_file($f)) {   // 받아 둔 그림은 꺼져 있어도 보냄(끔 = 새로 받지 않음)
            if (is_file($f . '.err') && time() - (int)@filemtime($f . '.err') < self::MISS_TTL) return false;
            if (!self::on()) return false;
            if (!MediaNet::cacheDir($f)) return false;
            $ch = curl_init(self::caaBase() . '/release-group/' . $rg . '/front-500');
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3,
                CURLOPT_MAXFILESIZE => 10485760, CURLOPT_USERAGENT => self::ua(),
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP, CURLOPT_REDIR_PROTOCOLS => defined('MUSIC_NET_CAA_BASE') ? (CURLPROTO_HTTPS | CURLPROTO_HTTP) : CURLPROTO_HTTPS]);
            $body = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            $isImg = is_string($body) && strlen($body) > 100 && (strncmp($body, "\xFF\xD8\xFF", 3) === 0 || strncmp($body, "\x89PNG", 4) === 0);
            if ($code !== 200 || !$isImg) {
                @touch($f . '.err');
                self::log('앨범 그림 없음·실패 HTTP ' . $code);
                return false;
            }
            $tmp = $f . '.tmp' . getmypid();
            if (@file_put_contents($tmp, $body) === false || !@rename($tmp, $f)) { @unlink($tmp); return false; }
            @unlink($f . '.err');
            if (mt_rand(1, 50) === 1) MediaNet::cacheSweep($dir);   // ★ (2026-12-09 07:27, 500차 펜닐 요청 '파일이 수백만 개여도 문제없게') 4000장 한도 대신 180일 안 본 것만(하루 지난 실패 표시도)
        } else MediaNet::cacheTouch($f);
        if (self::$imgOnly) return true;   // 724차: 미리 받기 — 저장만
        $head = (string)@file_get_contents($f, false, null, 0, 4);
        while (ob_get_level()) ob_end_clean();
        header_remove('Pragma');
        header_remove('Expires');
        header('Content-Type: ' . (strncmp($head, "\x89PNG", 4) === 0 ? 'image/png' : 'image/jpeg'));
        header('Content-Length: ' . (int)filesize($f));
        header('Cache-Control: private, max-age=2592000');
        header('X-Content-Type-Options: nosniff');
        readfile($f);
        return true;
    }

    // ===== 가사(LRCLIB) =====
    /**
     * 내 가사가 없는 곡의 가사 — ['text'=>…, 'synced'=>bool] 또는 null.
     *   곡 태그(가수·제목·앨범)와 재생 시간(초, 화면이 앎 — 없으면 검색)으로. 받은 것은 data/media_meta/lrc/<해시>.json
     */
    public static function lyrics(string $artist, string $title, string $album, int $dur): ?array {
        $artist = trim($artist); $title = trim($title);
        if ($artist === '' || $title === '') return null;
        $dir = self::metaDir() . '/lrc';
        $f = MediaNet::cachePath($dir, sha1(self::norm($artist) . '|' . self::norm($title, false) . '|' . self::norm($album)) . '.json');   // ★ (2026-12-09 07:27, 500차 펜닐 요청 '파일이 수백만 개여도 문제없게') 폴더 256개
        $rec = is_file($f) ? json_decode((string)@file_get_contents($f), true) : null;
        if (is_array($rec)) MediaNet::cacheTouch($f);   // 본 가사는 남김(180일 안 본 것만 정리)
        if (!is_array($rec)) $rec = null;
        if (!self::on()) $rec = ($rec && !empty($rec['ok'])) ? $rec : null;   // ★ (2026-12-08 14:28, 472차 펜닐 요청) 끔 = 받아 둔 것만
        elseif (!self::fresh($rec)) {
            $new = self::fetchLyrics($artist, $title, $album, $dur);
            $new['t'] = time();
            if (!empty($new['err']) && $rec && !empty($rec['ok'])) { $new = $rec; $new['t'] = time() - self::OK_TTL + self::ERR_TTL; }
            if (MediaNet::cacheDir($f)) {
                $tmp = $f . '.tmp' . getmypid();
                if (@file_put_contents($tmp, json_encode($new, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)) !== false) { if (!@rename($tmp, $f)) @unlink($tmp); }
                if (mt_rand(1, 100) === 1) MediaNet::cacheSweep($dir);   // ★ (2026-12-09 07:27, 500차 펜닐 요청 '파일이 수백만 개여도 문제없게') 2만 개 한도(오래된 것부터 5천 개) 대신 180일 안 본 것만
            }
            $rec = $new;
        }
        if (!$rec || empty($rec['ok'])) return null;
        return ['text' => (string)$rec['text'], 'synced' => !empty($rec['synced'])];
    }
    private static function fetchLyrics(string $artist, string $title, string $album, int $dur): array {
        $err = false;
        $pick = null;
        if ($dur > 0) {
            $q = ['artist_name' => $artist, 'track_name' => $title, 'duration' => $dur];
            if ($album !== '') $q['album_name'] = $album;
            $j = self::getJson(self::lrcBase() . '/get?' . http_build_query($q, '', '&', PHP_QUERY_RFC3986), $err);
            if ($err) return ['ok' => false, 'err' => true];
            if (is_array($j) && isset($j['id'])) $pick = $j;
        }
        if (!$pick) {   // 재생 시간을 모르거나 정확히 맞는 것이 없으면 찾기 — 제목·가수가 같고(재생 시간을 알면 3초 안) 가사가 있는 첫 것
            $j = self::getJson(self::lrcBase() . '/search?' . http_build_query(['artist_name' => $artist, 'track_name' => $title], '', '&', PHP_QUERY_RFC3986), $err);
            if ($err) return ['ok' => false, 'err' => true];
            foreach ((array)$j as $r) {
                if (!is_array($r) || self::norm((string)($r['trackName'] ?? ''), false) !== self::norm($title, false) || self::norm((string)($r['artistName'] ?? '')) !== self::norm($artist)) continue;   // 곡 이름은 괄호까지 같아야(재현: '곡2' 를 찾는데 '곡 2 (다른 곡)' 가사를 가져왔음)
                if ($dur > 0 && abs((float)($r['duration'] ?? 0) - $dur) > 3) continue;
                if (trim((string)($r['syncedLyrics'] ?? '')) === '' && trim((string)($r['plainLyrics'] ?? '')) === '') continue;
                $pick = $r;
                break;
            }
        }
        if (!$pick || !empty($pick['instrumental'])) return ['ok' => false];
        $sy = trim((string)($pick['syncedLyrics'] ?? ''));
        $pl = trim((string)($pick['plainLyrics'] ?? ''));
        $text = $sy !== '' ? $sy : $pl;
        if ($text === '' || strlen($text) > 200000) return ['ok' => false];
        return ['ok' => true, 'text' => $text, 'synced' => $sy !== ''];
    }
}

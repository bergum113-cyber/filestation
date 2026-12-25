<?php
/**
 * ★ (2026-12-06 11:31, 401차 펜닐 요청) 미디어 보기 1단계 — 동영상 라이브러리(젤리핀·플렉스식 화면 media.php 의 서버 쪽)
 *
 * 하는 일
 *   - 관리자가 정한 '라이브러리'(스토리지 + 폴더 + 종류: 영화 movie · TV tv · 홈 비디오 home)를 읽어 동영상 목록을 만든다.
 *   - 정보는 내 파일에서만 읽는다(외부 접속 없음): 파일·폴더 이름, poster.jpg·folder.jpg 같은 그림, .nfo(Kodi·젤리핀 형식).
 *   - 읽은 결과는 data/media_cache/lib_<번호>.json 에 30분 둔다(관리자가 '다시 읽기'로 바로 새로).
 *
 * 권한(웹하드 목록과 같은 기준 — 라이브러리는 보는 방법만 바꿀 뿐, 볼 수 있는 파일은 늘지 않음)
 *   - 스토리지: checkPermission can_visible·can_read
 *   - 항목이 든 폴더: checkFolderPermission can_visible·can_read (가까운 규칙이 이김 — 탐색기와 같음)
 *   - 숨김 항목(시스템 이름·'.' 로 시작·사용자가 숨긴 것)과 보관함(.vault.json 이 있는 폴더)은 빼고 읽음
 *   - 화면은 라이브러리 번호와 항목 열쇠(key)만 보냄 — 경로는 서버가 저장해 둔 목록에서 찾음
 *
 * 저장(JsonDB 'media_libraries'): [{id, name, type, storage_id, path, created_at}]
 */
class MediaLibrary {
    const TYPES = ['movie', 'tv', 'home', 'music', 'photo'];   // ★ (2026-12-06 17:10, 413차 펜닐 요청) 음악 추가 · ★ (2026-12-07 09:23, 429차 펜닐 요청) 사진(갤러리 화면 gallery.php)
    const PHOTO_EXT = ['jpg', 'jpeg', 'png', 'webp', 'gif'];   // ★ (2026-12-07 09:23, 429차 펜닐 요청) 사진 라이브러리에 넣는 형식(브라우저가 바로 그리는 것만 — HEIC 등은 웹하드에서)
    const AUDIO_EXT = ['mp3', 'm4a', 'm4b', 'aac', 'ogg', 'oga', 'opus', 'flac', 'wav', 'weba'];   // 탐색기 음악 플레이어가 여는 형식(FileManager getAudioDurations 와 같음)
    const MUSIC_SIDE_EXT = ['lrc', 'txt', 'pdf', 'cue', 'log', 'm3u', 'm3u8', 'nfo'];   // 앨범 폴더 안 '다른 파일'로 보여 줄 것(그림은 IMG_EXT)
    const TAG_SECONDS = 15;   // 한 번 읽을 때 태그를 읽는 시간 상한 — 넘으면 나머지는 폴더·파일 이름으로 두고 다음 읽기 때 이어서
    const VIDEO_EXT = ['mp4', 'webm', 'mkv', 'avi', 'mov', 'ts', 'mts', 'm2ts', 'wmv', 'flv', 'asf', 'mpg', 'mpeg', 'vob', 'ogv', 'm4v', '3gp', '3g2', 'divx', 'xvid', 'rm', 'rmvb', 'f4v', 'tp', 'trp'];   // 탐색기 미리보기 동영상 목록(app.js previewExtensions.video)에서 swf 만 뺌
    const IMG_EXT = ['jpg', 'jpeg', 'png', 'webp'];
    const SUB_EXT = ['smi', 'srt', 'ass', 'ssa', 'vtt', 'sub'];
    const EXTRA_DIRS = ['extras', 'extra', 'featurettes', 'behind the scenes', 'deleted scenes', 'interviews', 'scenes', 'shorts', 'trailers', 'trailer', 'samples', 'sample', '부가영상', '예고편'];
    const CACHE_TTL = 1800;       // 30분(라이브러리에 주기를 정하지 않았을 때 — 종전 값)
    const REFRESH_CHOICES = [0, 10, 30, 60, 360, 1440];   // ★ (2026-12-07 23:42, 444차 펜닐 요청) 자동 다시 읽기 주기(분) — 0 은 끔(웹하드 변경·[다시 읽기] 때만)
    // ★ (2026-12-07 17:57, 430차 펜닐 요청) 큰 라이브러리 — 종전엔 한 번에 4만 개·25초까지만 읽고 나머지를 버렸음(재현: 4만 5천 곡 → 앨범 450개 중 396개).
    //   이제 한 번에 WALK_SECONDS 씩 읽고, 다 못 읽으면 읽던 자리(data/media_cache/walk_<번호>.json)를 남겨 다음 요청(화면의 뒤 다시 읽기)이 이어 읽음.
    //   그 사이 화면은 예전 목록을 씀. MAX_FILES 는 끝없이 읽지 않게 막는 안전 상한
    const MAX_FILES = 400000;     // 한 라이브러리에서 살펴보는 파일·폴더 수 상한(안전용)
    const MAX_DEPTH = 16;
    const MAX_SECONDS = 25;       // (예전 이름 — 지금은 WALK_SECONDS)
    const WALK_SECONDS = 20;      // 한 번에 폴더를 훑는 시간
    const MAX_FOLDERS = 20;       // ★ (2026-12-07 17:57, 430차 펜닐 요청) 라이브러리 하나에 연결하는 폴더 수 상한

    private $db;
    private $storage;
    private $auth;
    private $dirPermMemo = [];
    private $hiddenMaps = [];

    public function __construct($db, $storage, $auth) {
        $this->db = $db;
        $this->storage = $storage;
        $this->auth = $auth;
    }

    // ===== 라이브러리 설정 =====

    // ===== 화면(미디어·음악·사진)마다 공통 설정 — ★ (2026-12-08 07:56, 458차 펜닐 요청 '공통 부분은 라이브러리 밖으로') =====
    //   자동 다시 읽기 주기(444차)·앨범 묶기(448차, 음악)를 라이브러리마다 두던 것을 화면 하나에 하나로(data/media_sections.json).
    //   파일에 값이 없으면(458차 전 설치) 그 화면 라이브러리들에 저장돼 있던 값 중 가장 많은 것(같으면 기본값 쪽) — 기본 30분·auto.
    //   라이브러리 행의 refresh·group 은 지우지 않고 남겨 둠(읽지 않음)
    const SECTIONS = ['video', 'music', 'photo'];
    private static $secCache = null;
    public static function secOf(string $type): string { return $type === 'music' ? 'music' : ($type === 'photo' ? 'photo' : 'video'); }
    private static function secFile(): string { return (defined('DATA_PATH') ? DATA_PATH : (__DIR__ . '/../data')) . '/media_sections.json'; }
    private static function secRaw(): array {
        if (self::$secCache !== null) return self::$secCache;
        $d = is_file(self::secFile()) ? json_decode((string)@file_get_contents(self::secFile()), true) : null;
        return self::$secCache = is_array($d) ? $d : [];
    }
    /** 이 화면의 공통 설정 — ['refresh' => 분, 'group' => auto|tag(음악만)] */
    public function sectionSettings(string $sec): array {
        if (!in_array($sec, self::SECTIONS, true)) $sec = 'video';
        if (isset($this->secMemo[$sec])) return $this->secMemo[$sec];
        $raw = self::secRaw()[$sec] ?? [];
        $out = [];
        $libs = null;   // 파일에 값이 없을 때만 라이브러리 목록을 읽음
        $pick = function (string $k, $def, array $ok) use ($raw, &$libs, $sec) {
            if (isset($raw[$k]) && in_array($raw[$k], $ok, true)) return $raw[$k];
            if ($libs === null) $libs = array_filter($this->allLibs(), function ($l) use ($sec) { return self::secOf((string)($l['type'] ?? '')) === $sec; });
            $cnt = [];
            foreach ($libs as $l) { if (!array_key_exists($k, $l)) continue; $v = is_int($def) ? (int)$l[$k] : (string)$l[$k]; if (in_array($v, $ok, true)) $cnt[(string)$v] = ($cnt[(string)$v] ?? 0) + 1; }
            if (!$cnt) return $def;
            $best = $def; $bn = $cnt[(string)$def] ?? 0;
            foreach ($cnt as $v => $n) if ($n > $bn) { $best = is_int($def) ? (int)$v : (string)$v; $bn = $n; }
            return $best;
        };
        $out['refresh'] = $pick('refresh', 30, self::REFRESH_CHOICES);
        if ($sec === 'music') $out['group'] = $pick('group', 'auto', ['auto', 'tag']);
        if ($sec !== 'photo') $out['bg'] = in_array($raw['bg'] ?? '', ['top', 'full', 'fill'], true) ? (string)$raw['bg'] : 'top';
        if ($sec === 'video') foreach (self::BG_ADJ as $bk => [$bmin, $bmax]) $out[$bk] = (is_int($raw[$bk] ?? null) && $raw[$bk] >= $bmin && $raw[$bk] <= $bmax && $raw[$bk] % 5 === 0) ? $raw[$bk] : null;   // ★ (2026-12-18 00:27, 649차 펜닐 요청 '미디어 상세 배경 — 연결 배경이 없으면 표지로 만든 배경이 흐릿한 블러 · 밝기·선명도·흐림을 % 로 조정' · 펜닐 결정: 공통 설정 안 [상세 배경 ›] · 흐림은 모든 배경 · 밝기 하나 · 미디어만) bg_op 밝기 % · bg_bl 흐림 % — null = 기본(종전 모양 그대로)
        if ($sec !== 'photo') foreach (self::homeChoices($sec) as $hk => [$hdef, $hok]) $out[$hk] = in_array($raw[$hk] ?? null, $hok, true) ? $raw[$hk] : $hdef;   // ★ (2026-12-15 01:55, 599차 펜닐 요청 '미디어 이어보기/새로추가/골라보기 · 음악 최근 들은 앨범/새로추가/오늘의 앨범 — 기준 날짜·개수를 라이브러리 공통 설정에서 조정' · 펜닐 결정: 공통 설정 안 [홈 화면 ›], 날짜 기준은 둘 다 고르게·기본 '들어온 날') 홈 줄 개수·새로 추가 날짜 기준   // ★ (2026-12-14 07:09, 584차 펜닐 요청 '미디어·음악 상세 배경이 위쪽만 있는데, 지금 상태와 전체로 바꿀 수 있는 설정 추가') 상세 배경 — top: 위쪽만(종전) · full: 화면 전체
        return $this->secMemo[$sec] = $out;
    }
    private $secMemo = [];
    /** ★ (2026-12-18 00:27, 649차 펜닐 요청 '미디어 상세 배경 — 연결 배경이 없으면 표지로 만든 배경이 흐릿한 블러 · 밝기·선명도·흐림을 % 로 조정' · 펜닐 결정: 공통 설정 안 [상세 배경 ›] · 흐림은 모든 배경 · 밝기 하나 · 미디어만)
     *   미디어 상세 배경 조정 — [최소, 최대] (5 단위). bg_op: 밝기(그림 불투명도 %) · bg_bl: 흐림(100% = 종전 표지 배경 흐림 24px). 값이 없으면(null) 기본 = 종전 그대로(진짜 배경 35%·선명, 표지로 만든 배경 40%·24px) */
    const BG_ADJ = ['bg_op' => [10, 100], 'bg_bl' => [0, 100], 'bg_dk' => [0, 100]];   // ★ (2026-12-18 23:50, 664차 펜닐 요청 '이어 붙이기·꽉 채움은 상세 배경 조정에서 가장 밝고 쨍함 ~ 어두운 막(위 15%→가운데 55%→아래 80%)까지 간단하면서 조정 가능하게 · 위쪽만은 제외') bg_dk: 어두운 막(이어 붙이기·꽉 채움 — 0% 없음 · 100% 종전 꽉 채움 막). 없으면(null) 종전(이어 붙이기 없음 · 꽉 채움 100%)
    /** ★ (2026-12-15 01:55, 599차 펜닐 요청 '미디어 이어보기/새로추가/골라보기 · 음악 최근 들은 앨범/새로추가/오늘의 앨범 — 기준 날짜·개수를 라이브러리 공통 설정에서 조정' · 펜닐 결정: 공통 설정 안 [홈 화면 ›], 날짜 기준은 둘 다 고르게·기본 '들어온 날')
     *   홈 화면 설정 — [기본값, 고를 수 있는 값]. h_cont: 이어 보기(미디어) · h_recent: 최근 들은 앨범(음악) · h_new: 새로 추가 · h_pick: 골라 보기·오늘의 앨범(줄마다 개수)
     *   new_by: 새로 추가 날짜 기준 — added: 들어온 날(수정한 날짜·만든 날짜 중 늦은 쪽) · mtime: 수정한 날짜(598차까지). 라이브러리 목록의 '추가한 날짜' 정렬·표시도 같이 */
    public static function homeChoices(string $sec): array {
        $o = [];
        if ($sec === 'music') $o['h_recent'] = [20, [10, 20, 30]]; else $o['h_cont'] = [12, [6, 12, 20, 30]];
        $o['h_new'] = [16, [8, 16, 24, 32]];
        $o['h_pick'] = [16, [8, 16, 24, 32]];
        $o['new_by'] = ['added', ['added', 'mtime']];
        return $o;
    }
    /** 라이브러리 하나에 쓰이는 공통 설정 값 */
    private function libSetting(array $lib, string $k) {
        $s = $this->sectionSettings(self::secOf((string)($lib['type'] ?? '')));
        return $s[$k] ?? null;
    }
    /** 관리자 저장 — 앨범 묶기가 바뀌면 그 화면 음악 라이브러리 목록을 다시 묶음(태그 캐시는 그대로라 빠름) */
    public function saveSection(string $sec, array $in): array {
        if (!in_array($sec, self::SECTIONS, true)) return ['success' => false, 'error' => 'section'];
        $cur = $this->sectionSettings($sec);
        $new = $cur;
        if (array_key_exists('refresh', $in)) {
            $r = (int)$in['refresh'];
            if (!in_array($r, self::REFRESH_CHOICES, true)) return ['success' => false, 'error' => __('media_err_refresh', '자동 다시 읽기 주기가 올바르지 않습니다.')];
            $new['refresh'] = $r;
        }
        if ($sec === 'music' && array_key_exists('group', $in)) {
            $g = (string)$in['group'];
            if (!in_array($g, ['auto', 'tag'], true)) return ['success' => false, 'error' => __('media_err_group', '앨범 묶기 방식이 올바르지 않습니다.')];
            $new['group'] = $g;
        }
        if ($sec !== 'photo' && array_key_exists('bg', $in)) {   // ★ (2026-12-14 07:09, 584차 펜닐 요청 '미디어·음악 상세 배경이 위쪽만 있는데, 지금 상태와 전체로 바꿀 수 있는 설정 추가')
            // ★ (2026-12-14 22:10, 589차 펜닐 요청 '전체를 2가지로 — 현재 상태(588차 이어 붙이기)·화면 전체(584차 화면 고정)') full = 넓이에 맞춰 이어 붙이고 같이 스크롤(588차) · fill = 화면에 고정해 꽉 채움(584차)
            $b = (string)$in['bg'];
            if (!in_array($b, ['top', 'full', 'fill'], true)) return ['success' => false, 'error' => __('media_err_bg', '상세 배경 값이 올바르지 않습니다.')];
            $new['bg'] = $b;
        }
        if ($sec === 'video') foreach (self::BG_ADJ as $bk => [$bmin, $bmax]) {   // ★ (2026-12-18 00:27, 649차 펜닐 요청 '미디어 상세 배경 — 연결 배경이 없으면 표지로 만든 배경이 흐릿한 블러 · 밝기·선명도·흐림을 % 로 조정' · 펜닐 결정: 공통 설정 안 [상세 배경 ›] · 흐림은 모든 배경 · 밝기 하나 · 미디어만)
            if (!array_key_exists($bk, $in)) continue;
            $bv = $in[$bk];
            if ($bv === null || $bv === '') { $new[$bk] = null; continue; }   // 기본값으로
            if (!is_numeric($bv) || (int)$bv != $bv || (int)$bv < $bmin || (int)$bv > $bmax || (int)$bv % 5 !== 0) return ['success' => false, 'error' => __('media_err_bgadj', '상세 배경 밝기·흐림 값이 올바르지 않습니다.')];
            $new[$bk] = (int)$bv;
        }
        if ($sec !== 'photo') foreach (self::homeChoices($sec) as $hk => [$hdef, $hok]) {   // ★ (2026-12-15 01:55, 599차 펜닐 요청 '미디어 이어보기/새로추가/골라보기 · 음악 최근 들은 앨범/새로추가/오늘의 앨범 — 기준 날짜·개수를 라이브러리 공통 설정에서 조정' · 펜닐 결정: 공통 설정 안 [홈 화면 ›], 날짜 기준은 둘 다 고르게·기본 '들어온 날') 홈 화면 설정 — 고를 수 있는 값만
            if (!array_key_exists($hk, $in)) continue;
            $hv = is_int($hdef) ? (is_numeric($in[$hk]) ? (int)$in[$hk] : null) : (is_string($in[$hk]) ? $in[$hk] : null);
            if (!in_array($hv, $hok, true)) return ['success' => false, 'error' => __('media_err_home', '홈 화면 설정 값이 올바르지 않습니다.')];
            $new[$hk] = $hv;
        }
        $f = self::secFile();
        $lh = @fopen($f . '.lock', 'c');
        if ($lh) flock($lh, LOCK_EX);
        self::$secCache = null;
        $all = self::secRaw();
        $all[$sec] = $new;
        $tmp = $f . '.tmp' . getmypid();
        $ok = @file_put_contents($tmp, json_encode($all, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX) !== false && @rename($tmp, $f);
        if (!$ok) @unlink($tmp);
        self::$secCache = null;
        $this->secMemo = [];
        if ($lh) { flock($lh, LOCK_UN); fclose($lh); }
        if (!$ok) return ['success' => false, 'error' => __('media_net_save_fail', '저장하지 못했습니다.')];
        if ($sec === 'music' && ($cur['group'] ?? 'auto') !== ($new['group'] ?? 'auto')) {
            foreach ($this->allLibs() as $l) if (self::secOf((string)($l['type'] ?? '')) === 'music') $this->dropCache((int)$l['id']);
        }
        return ['success' => true, 'sec' => $this->sectionSettings($sec)];
    }

    public function allLibs(): array {
        $rows = $this->db->load('media_libraries');
        $out = [];
        foreach ($rows as $r) {
            if (!is_array($r) || empty($r['id'])) continue;
            $out[] = $r;
        }
        usort($out, function ($a, $b) { return (int)$a['id'] - (int)$b['id']; });
        return $out;
    }

    public function getLib(int $id): ?array {
        foreach ($this->allLibs() as $r) if ((int)$r['id'] === $id) return $r;
        return null;
    }

    /** 경로 정리 — 역슬래시 → '/', 빈 조각·'.' 제거. '..' 나 점·공백뿐인 조각이 있으면 null */
    public static function cleanRel(string $path): ?string {
        $path = str_replace('\\', '/', $path);
        $out = [];
        foreach (explode('/', $path) as $seg) {
            if ($seg === '' || $seg === '.') continue;
            if (preg_match('/^[. ]*\.\.[. ]*$/', $seg)) return null;
            if (strpos($seg, "\0") !== false) return null;
            $out[] = $seg;
        }
        return implode('/', $out);
    }

    /** 이 스토리지를 라이브러리로 쓸 수 있는지(이 서버의 폴더로 바로 읽을 수 있는 종류만) — 실제 폴더 경로 또는 null */
    /** ★ (2026-12-07 17:57, 430차 펜닐 요청) 라이브러리에 연결된 폴더들(스토리지 안 상대 경로) — 첫 폴더는 종전 'path', 나머지는 'more_paths' */
    public static function libFolders(array $lib): array {
        $out = [(string)($lib['path'] ?? '')];
        foreach ((is_array($lib['more_paths'] ?? null) ? $lib['more_paths'] : []) as $p) {
            if (is_string($p) && !in_array($p, $out, true)) $out[] = $p;
        }
        return $out;
    }

    /** ★ (2026-12-07 17:57, 430차 펜닐 요청) 캐시 표시 — 폴더가 하나면 종전과 같은 값(업데이트 뒤 기존 캐시를 그대로 씀) */
    private static function libSig(array $lib): string {
        $f = self::libFolders($lib);
        return count($f) > 1 ? md5(json_encode([$lib['type'], (int)$lib['storage_id'], $f])) : md5(json_encode([$lib['type'], (int)$lib['storage_id'], (string)$lib['path']]));
    }

    /** ★ (2026-12-11 10:25, 519차 펜닐 요청 '미디어 상세정보에서 주연 배우의 다른 작품 연동·시리즈 연동이 자동으로 · 정보 고치기 시리즈 검색 · 다른 작품 항목' · 펜닐 결정: 배우 화면으로 이동·같은 시리즈/배우/제작사·레이블·같은 라이브러리만·TMDB 컬렉션은 상세를 열 때 하나씩) 연결 색인용 — 작품 NFO 의 배우·시리즈·제작사·레이블(목록 캐시엔 NFO 내용이 없음). mtime 은 바뀌었는지 보기용 */
    public function relNfo(array $lib, string $rel): array {
        $root = $this->storageRoot((int)$lib['storage_id']);
        if ($root === null || $rel === '') return [];
        $m = self::readNfo(self::absOf(realpath($root) ?: $root, $rel));
        return array_intersect_key($m, array_flip(['actors', 'set', 'studio', 'label']));
    }
    public function nfoMtime(array $lib, string $rel): int {
        $root = $this->storageRoot((int)$lib['storage_id']);
        return ($root === null || $rel === '') ? 0 : (int)@filemtime(self::absOf(realpath($root) ?: $root, $rel));
    }
    public function storageRoot(int $sid): ?string {
        $s = $this->storage->getStorageById($sid);
        if (!$s) return null;
        $type = $s['storage_type'] ?? 'local';
        if (!in_array($type, ['local', 'shared', 'smb'], true)) return null;   // 내 파일(home)은 주인만 보는 곳이라 제외, FTP·SFTP·WebDAV 등 원격은 1단계 제외
        $root = $this->storage->getRealPath($sid);
        if (!$root || !@is_dir($root)) return null;
        return rtrim($root, '/\\');
    }

    public function saveLib(array $in): array {
        $name = trim((string)($in['name'] ?? ''));
        $type = (string)($in['type'] ?? '');
        $sid = (int)($in['storage_id'] ?? 0);
        $path = self::cleanRel((string)($in['path'] ?? ''));
        // ★ (2026-12-07 17:57, 430차 펜닐 요청) 폴더 여러 개 — paths 가 오면 그것(첫 것이 대표 폴더), 없으면 종전처럼 path 하나
        $paths = [];
        if (is_array($in['paths'] ?? null)) {
            foreach ($in['paths'] as $pp) {
                if (!is_string($pp)) return ['success' => false, 'error' => __('media_err_path', '폴더 경로가 올바르지 않습니다.')];
                $c = self::cleanRel($pp);
                if ($c === null) return ['success' => false, 'error' => __('media_err_path', '폴더 경로가 올바르지 않습니다.')];
                if (!in_array($c, $paths, true)) $paths[] = $c;
            }
            if (!$paths) return ['success' => false, 'error' => __('media_err_nopaths', '폴더를 하나 이상 골라 주세요.')];
            if (count($paths) > self::MAX_FOLDERS) return ['success' => false, 'error' => __('media_err_manypaths', '폴더는 20개까지 넣을 수 있습니다.')];
            // 한 폴더가 다른 폴더 안에 있으면 같은 파일을 두 번 읽음 — 막음
            foreach ($paths as $a) foreach ($paths as $b) {
                if ($a !== $b && ($a === '' || strpos($b . '/', $a . '/') === 0)) return ['success' => false, 'error' => str_replace(['{a}', '{b}'], ['/' . $a, '/' . $b], __('media_err_nested', '한 폴더가 다른 폴더 안에 있습니다: {a} · {b}'))];
            }
            $path = $paths[0];
        } elseif ($path !== null) {
            $paths = [$path];
        }
        $id = (int)($in['id'] ?? 0);
        if ($name === '' || mb_strlen($name) > 60) return ['success' => false, 'error' => __('media_err_name', '이름을 1~60자로 적어 주세요.')];
        if (!in_array($type, self::TYPES, true)) return ['success' => false, 'error' => __('media_err_type', '종류를 골라 주세요.')];
        // ★ (2026-12-06 23:11, 424차 펜닐 요청) 종류 '기타' — 관리자가 적은 이름(label, 20자까지)을 종류 이름으로 보이고, 묶어 보이는 방식은 type(영화식·TV식·홈 비디오식·앨범식) 그대로.
        //   label 이 비면 보통 종류(영화·TV·홈 비디오·음악)
        $label = trim(str_replace(["\r", "\n", "\t"], ' ', function_exists('fsStripBidi') ? fsStripBidi((string)($in['label'] ?? '')) : (string)($in['label'] ?? '')));
        if (mb_strlen($label) > 20) return ['success' => false, 'error' => __('media_err_label', '기타 이름은 20자까지 적어 주세요.')];
        if ($path === null) return ['success' => false, 'error' => __('media_err_path', '폴더 경로가 올바르지 않습니다.')];
        $root = $this->storageRoot($sid);
        if ($root === null) return ['success' => false, 'error' => __('media_err_storage', '이 스토리지는 라이브러리로 쓸 수 없습니다. (로컬·공유 폴더·SMB 스토리지만)')];
        $realRoot = realpath($root);
        foreach ($paths as $pp) {   // ★ (2026-12-07 17:57, 430차 펜닐 요청) 폴더마다 확인
            $full = $root . ($pp === '' ? '' : DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $pp));
            $realFull = realpath($full);
            if ($realFull === false || !is_dir($realFull) || $realRoot === false
                || ($realFull !== $realRoot && strpos($realFull . DIRECTORY_SEPARATOR, rtrim($realRoot, '/\\') . DIRECTORY_SEPARATOR) !== 0)) {
                return ['success' => false, 'error' => __('media_err_nofolder', '폴더를 찾을 수 없습니다.') . ($pp !== $path ? ' (/' . $pp . ')' : '')];
            }
        }
        $oldLib = $id > 0 ? $this->getLib($id) : null;
        if ($id > 0 && !$oldLib) return ['success' => false, 'error' => __('media_err_nolib', '라이브러리를 찾을 수 없습니다.')];
        // ★ (2026-12-07 23:42, 444차 펜닐 요청) 자동 다시 읽기 주기 — 보내지 않으면 지금 값(없으면 30분)
        $refresh = array_key_exists('refresh', $in) ? (int)$in['refresh'] : (int)($oldLib['refresh'] ?? 30);
        if (!in_array($refresh, self::REFRESH_CHOICES, true)) return ['success' => false, 'error' => __('media_err_refresh', '자동 다시 읽기 주기가 올바르지 않습니다.')];
        // ★ (2026-12-08 00:04, 448차 펜닐 요청) 음악 앨범 묶기 — auto: 앨범 태그가 3가지 이상 섞인 폴더는 폴더 하나로(439차, 기본) · tag: 곡 태그의 앨범 이름별(439차 전). 보내지 않으면 지금 값
        $group = array_key_exists('group', $in) ? (string)$in['group'] : (string)($oldLib['group'] ?? 'auto');
        if (!in_array($group, ['auto', 'tag'], true)) return ['success' => false, 'error' => __('media_err_group', '앨범 묶기 방식이 올바르지 않습니다.')];
        // ★ (2026-12-08 12:41, 464차 펜닐 요청) 인터넷 정보 — tmdb(기본·종전: 영화·TV) · metatube(품번, 영화·홈 비디오만) · off. 보내지 않으면 지금 값. 목록을 다시 읽지 않음(정보는 상세 때)
        $net = array_key_exists('net', $in) ? (string)$in['net'] : (string)($oldLib['net'] ?? 'tmdb');
        if (!in_array($net, ['tmdb', 'metatube', 'both', 'off'], true)) return ['success' => false, 'error' => __('media_err_net', '인터넷 정보 종류가 올바르지 않습니다.')];   // ★ (2026-12-09 00:27, 490차) both = TMDB+MetaTube
        if (($net === 'metatube' || $net === 'both') && !in_array($type, ['movie', 'home'], true)) return ['success' => false, 'error' => __('media_err_net_mt', 'MetaTube 는 영화·홈 비디오 방식 라이브러리에서만 쓸 수 있습니다.')];
        // ★ (2026-12-12 10:04, 546차 펜닐 요청 '애니도 처리 — AniList + TMDB 한국어 보충' · 정보처는 체크 + 순서) an: 애니(AniList) 켬 · an_first: 애니를 TMDB 보다 먼저. 보내지 않으면 지금 값. 영화·TV 방식만
        $an = array_key_exists('an', $in) ? (!empty($in['an']) ? 1 : 0) : (int)!empty($oldLib['an']);
        $anFirst = array_key_exists('an_first', $in) ? (!empty($in['an_first']) ? 1 : 0) : (int)!empty($oldLib['an_first']);
        if ($an && !in_array($type, ['movie', 'tv'], true)) return ['success' => false, 'error' => __('media_err_net_an', '애니(AniList)는 영화·TV 방식 라이브러리에서만 쓸 수 있습니다.')];
        $row = ['name' => $name, 'type' => $type, 'label' => $label, 'storage_id' => $sid, 'path' => $path, 'more_paths' => array_values(array_slice($paths, 1)), 'refresh' => $refresh, 'group' => $group, 'net' => $net, 'an' => $an, 'an_first' => $anFirst];   // ★ (2026-12-07 17:57, 430차 펜닐 요청)
        if ($id > 0) {
            $this->db->update('media_libraries', ['id' => $id], $row);
            // ★ (2026-12-07 23:42, 444차 펜닐 요청) 주기만 바꿨으면 목록을 버리지 않음(종전엔 저장마다 처음부터 다시 읽었음) — 이름·종류·스토리지·폴더가 바뀌면 종전대로
            $same = true;
            foreach (['name', 'type', 'label', 'storage_id', 'path'] as $k) if ((string)($oldLib[$k] ?? '') !== (string)$row[$k]) $same = false;
            if ((string)($oldLib['group'] ?? 'auto') !== $group) $same = false;   // ★ (2026-12-08 00:04, 448차 펜닐 요청) 묶기 방식이 바뀌면 다시 읽음(태그 캐시는 그대로라 빠름)
            if (array_values((array)($oldLib['more_paths'] ?? [])) !== $row['more_paths']) $same = false;
            if (!$same) $this->dropCache($id);
        } else {
            $row['created_at'] = date('Y-m-d H:i:s');
            $id = $this->db->insert('media_libraries', $row);
        }
        return ['success' => true, 'id' => $id];
    }

    public function deleteLib(int $id): array {
        if (!$this->getLib($id)) return ['success' => false, 'error' => __('media_err_nolib', '라이브러리를 찾을 수 없습니다.')];
        $this->db->delete('media_libraries', ['id' => $id]);
        $this->dropCache($id);
        @unlink($this->walkFile($id));   // ★ (2026-12-07 17:57, 430차 펜닐 요청) 이어 읽던 자리도
        @unlink($this->chgFile($id));   // ★ (2026-12-07 23:34, 442차 펜닐 요청) '바뀜' 표시도
        @unlink($this->artFile($id));   // ★ (2026-12-08 08:36, 460차) 고른 앨범 그림도
        if (class_exists('MediaNet')) MediaNet::dropLib($id);
        self::dropEdits($id);   // ★ (2026-12-10 12:59, 508차) 고친 정보·그림도
        self::dropFrames($id);   // ★ (2026-12-09 00:40, 491차 펜닐 요청 '재생중에 원하는 위치를 썸네일로 — 목록·상세 2곳') 정한 장면 그림도
        if (class_exists('MusicNet')) MusicNet::dropLib($id);   // ★ (2026-12-08 14:03, 470차 펜닐 요청) 음악 인터넷 정보도   // ★ (2026-12-08 12:41, 464차 펜닐 요청) 받아 둔 인터넷 정보(TMDB·MetaTube)도 — 종전엔 TMDB 받은 것이 남았음
        $tf = $this->tagCacheFile($id);   // ★ (2026-12-06 17:10, 413차 펜닐 요청) 음악 태그 캐시도
        if (is_file($tf)) @unlink($tf);
        @unlink(dirname($tf) . '/lib_' . $id . '.lock');   // ★ (2026-12-06 21:32, 420차) 다시 읽기 잠금 파일도
        return ['success' => true];
    }

    // ===== 권한 =====

    /** 지금 사용자가 이 라이브러리를 볼 수 있는지(스토리지 + 라이브러리 최상위 폴더) */
    public function canSeeLib(array $lib): bool {
        $sid = (int)$lib['storage_id'];
        if ($this->storageRoot($sid) === null) return false;
        if (!$this->storage->checkPermission($sid, 'can_visible') || !$this->storage->checkPermission($sid, 'can_read')) return false;
        // ★ (2026-12-07 17:57, 430차 펜닐 요청) 폴더가 여럿이면 그중 하나라도 볼 수 있으면 보임(못 보는 폴더의 항목은 userItems 가 거름)
        foreach (self::libFolders($lib) as $p) {
            if ($p === '' || ($this->dirAllowed($sid, $p) && !$this->isHidden($sid, $p))) return true;
        }
        return false;
    }

    public function visibleLibs(): array {
        $out = [];
        foreach ($this->allLibs() as $lib) if ($this->canSeeLib($lib)) $out[] = $lib;
        return $out;
    }

    private function dirAllowed(int $sid, string $dir): bool {
        $k = $sid . '|' . $dir;
        if (isset($this->dirPermMemo[$k])) return $this->dirPermMemo[$k];
        $ok = ($dir === '') || ($this->storage->checkFolderPermission($sid, $dir, 'can_visible') && $this->storage->checkFolderPermission($sid, $dir, 'can_read'));
        if (count($this->dirPermMemo) > 20000) $this->dirPermMemo = [];
        return $this->dirPermMemo[$k] = $ok;
    }

    private function isHidden(int $sid, string $path): bool {
        if (!class_exists('HiddenItems')) return false;
        if (!isset($this->hiddenMaps[$sid])) $this->hiddenMaps[$sid] = HiddenItems::mapFor($sid);
        return HiddenItems::isHiddenPath($sid, $path, $this->hiddenMaps[$sid]);
    }

    /** 항목(파일 하나 또는 TV 시리즈 폴더)을 지금 사용자가 볼 수 있는지 */
    private function itemAllowed(int $sid, string $path, bool $isDir): bool {
        if ($this->isHidden($sid, $path)) return false;
        $dir = $isDir ? $path : self::parentOf($path);
        return $this->dirAllowed($sid, $dir);
    }

    // ===== 읽기(캐시) =====

    private function cacheFile(int $id): string {
        return (defined('DATA_PATH') ? DATA_PATH : (__DIR__ . '/../data')) . '/media_cache/lib_' . $id . '.json';
    }

    public function dropCache(int $id): void {
        $f = $this->cacheFile($id);
        if (is_file($f)) @unlink($f);
        $w = $this->walkFile($id);   // ★ (2026-12-07 17:57, 430차 펜닐 요청) 폴더가 바뀌면 이어 읽던 자리도 버림
        if (is_file($w)) @unlink($w);
    }

    // ★ (2026-12-07 23:03, 436차 펜닐 요청) 라이브러리 읽기 기록 — data/debug_logs 폴더가 있을 때만(웹하드 진단 로그와 같은 스위치, 없으면 아무것도 안 함).
    //   data/debug_logs/media_날짜.log, 5MB 넘으면 더 쓰지 않음. 경로는 라이브러리 안 상대 경로만
    private static $logOn = null;
    private $dbg = ['dirs' => 0, 'slow' => [0.0, ''], 'tagSec' => 0.0, 'skip' => []];
    private static function mlog(string $msg): void {
        $d = (defined('DATA_PATH') ? DATA_PATH : (__DIR__ . '/../data')) . '/debug_logs';
        if (self::$logOn === null) self::$logOn = is_dir($d);
        if (!self::$logOn) return;
        $f = $d . '/media_' . date('Y-m-d') . '.log';
        clearstatcache(true, $f);
        if (is_file($f) && (int)@filesize($f) > 5242880) return;
        $act = preg_replace('/[^a-z_]/', '', (string)($_GET['action'] ?? ''));
        @file_put_contents($f, date('H:i:s') . substr(sprintf('%.3f', fmod(microtime(true), 1)), 1) . ' [' . $act . '] ' . $msg . "\n", FILE_APPEND | LOCK_EX);
    }
    private static function sec(float $t0): string { return sprintf('%.2fs', microtime(true) - $t0); }
    // ★ (2026-12-07 23:17, 438차 펜닐 요청) 기록을 켰는지 · 빠진 것 모으기(종류별 개수 + 예시 3개) — 기록이 꺼져 있으면 아무것도 안 모음
    private static function logOn(): bool {
        if (self::$logOn === null) self::$logOn = is_dir((defined('DATA_PATH') ? DATA_PATH : (__DIR__ . '/../data')) . '/debug_logs');
        return self::$logOn;
    }
    private function skip(string $why, string $sample): void {
        if (!self::logOn()) return;
        if (!isset($this->dbg['skip'][$why])) $this->dbg['skip'][$why] = [0, []];
        $this->dbg['skip'][$why][0]++;
        if (count($this->dbg['skip'][$why][1]) < 3) $this->dbg['skip'][$why][1][] = mb_substr($sample, -120, null, 'UTF-8');
    }

    // ★ (2026-12-07 23:34, 442차 펜닐 요청) 웹하드에서 파일이 바뀌면(업로드·삭제·폴더 만들기·이름 바꾸기·이동·복사·압축 풀기·복원, WebDAV 포함) 그 경로와 겹치는 라이브러리에
    //   '바뀜' 표시(data/media_cache/chg_<번호> 파일 시각)만 남김 — 폴더는 읽지 않음(업로드 속도 그대로). cacheState 가 마지막 읽기 시작 뒤에 표시가 있으면 낡은 것으로 봐
    //   화면이 예전 목록을 먼저 보여 주고 뒤에서 다시 읽음(종전엔 30분 지나야 다시 읽었음). 웹하드를 거치지 않은 변경(윈도 탐색기·SMB)은 종전대로 30분
    private static $chgLibs = null;
    private static $chgLibsAt = 0.0;
    private static $chgDone = [];
    public static function changed(int $sid, string $path): void {
        try {
            if ($sid <= 0 || !class_exists('JsonDB')) return;
            $p = trim(str_replace('\\', '/', $path), '/');
            if (self::$chgLibs === null || microtime(true) - self::$chgLibsAt > 10) {   // 한 요청 안에서는 10초에 한 번만 목록을 읽음(만 개 지우기 같은 작업)
                $rows = JsonDB::getInstance()->load('media_libraries');
                self::$chgLibs = is_array($rows) ? $rows : [];
                self::$chgLibsAt = microtime(true);
            }
            foreach (self::$chgLibs as $l) {
                if ((int)($l['storage_id'] ?? 0) !== $sid) continue;
                $id = (int)($l['id'] ?? 0);
                if ($id <= 0) continue;
                foreach (self::libFolders($l) as $f) {
                    $f = trim((string)$f, '/');
                    if ($f === '' || $p === '' || strpos($p . '/', $f . '/') === 0 || strpos($f . '/', $p . '/') === 0) {   // 라이브러리 안의 변경 · 라이브러리를 품은 폴더의 변경
                        if (isset(self::$chgDone[$id]) && microtime(true) - self::$chgDone[$id] < 5) break;   // 같은 라이브러리는 5초에 한 번만 표시
                        $dir = (defined('DATA_PATH') ? DATA_PATH : (__DIR__ . '/../data')) . '/media_cache';
                        if (!is_dir($dir)) @mkdir($dir, 0755, true);
                        @file_put_contents($dir . '/chg_' . $id, sprintf('%.6f', microtime(true)), LOCK_EX);   // 바뀐 때(소수점까지 — 같은 초 안의 읽기와 구분)
                        self::$chgDone[$id] = microtime(true);
                        if (self::logOn()) self::mlog('lib' . $id . ' 웹하드에서 바뀜 → 다음 화면에서 다시 읽음: ' . ($p === '' ? '/' : $p));
                        break;
                    }
                }
            }
        } catch (\Throwable $e) {}
    }
    private function chgFile(int $id): string {
        return (defined('DATA_PATH') ? DATA_PATH : (__DIR__ . '/../data')) . '/media_cache/chg_' . $id;
    }

    /** ★ (2026-12-07 17:57, 430차 펜닐 요청) 이어 읽던 자리 */
    private function walkFile(int $id): string {
        return (defined('DATA_PATH') ? DATA_PATH : (__DIR__ . '/../data')) . '/media_cache/walk_' . $id . '.json';
    }

    // ===== 음악 앨범 그림 고르기 — ★ (2026-12-08 08:36, 460차 펜닐 요청 '폴더 방식 앨범은 첫 곡 그림이 앨범 그림 — 다른 걸로 고르게') =====
    //   관리자가 앨범마다 '곡 하나의 곡 안 그림' 또는 '앨범 폴더의 그림 파일'을 고름. 모두에게 같게(data/media_meta/mu_art_<라이브러리>.json, 열쇠 = 앨범 열쇠).
    //   고른 곡이 없어지거나 볼 수 없으면 종전대로(첫 곡 → 폴더 그림). 목록 캐시는 건드리지 않고 보낼 때 덧붙임(art_t = 곡 경로 · art_i = 그림 경로)
    private $artMemo = [];
    private function artFile(int $id): string { return (defined('DATA_PATH') ? DATA_PATH : (__DIR__ . '/../data')) . '/media_meta/mu_art_' . $id . '.json'; }
    private function artMap(int $id): array {
        if (isset($this->artMemo[$id])) return $this->artMemo[$id];
        $f = $this->artFile($id);
        $d = is_file($f) ? json_decode((string)@file_get_contents($f), true) : null;
        return $this->artMemo[$id] = is_array($d) ? $d : [];
    }
    /** 앨범 한 개에 고른 그림을 덧붙임 — $trs 는 지금 사용자가 볼 수 있는 곡 */
    private function applyArt(int $libId, int $sid, array &$it, array $trs): void {
        $a = $this->artMap($libId)[(string)($it['key'] ?? '')] ?? null;
        if (!is_array($a)) return;
        if (isset($a['t']) && in_array((string)$a['t'], array_column($trs, 'path'), true)) $it['art_t'] = (string)$a['t'];
        elseif (isset($a['i']) && in_array(self::extOf((string)$a['i']), self::IMG_EXT, true) && $this->itemAllowed($sid, (string)$a['i'], false)) $it['art_i'] = (string)$a['i'];
    }
    /** 고를 수 있는 것: 곡(곡 안 그림 후보) + 앨범 폴더(·디스크 폴더)의 그림 파일 */
    public function albumArtChoices(array $lib, string $key): ?array {
        if (($lib['type'] ?? '') !== 'music') return null;
        $al = $this->detail($lib, $key);
        if ($al === null || ($al['kind'] ?? '') !== 'album') return null;
        $sid = (int)$lib['storage_id'];
        $root = $this->storageRoot($sid);
        $realRoot = realpath((string)$root) ?: (string)$root;
        $dirs = [(string)$al['path']];
        foreach ($al['tracks'] as $t) { $d = self::parentOf((string)$t['path']); if (!in_array($d, $dirs, true)) $dirs[] = $d; if (count($dirs) >= 10) break; }
        $imgs = [];
        foreach ($dirs as $d) {
            $h = @opendir($d === '' ? $realRoot : self::absOf($realRoot, $d));
            if (!$h) continue;
            while (($n = readdir($h)) !== false) {
                if ($n === '.' || $n === '..' || $n[0] === '.' || !in_array(self::extOf($n), self::IMG_EXT, true)) continue;
                $rel = self::join($d, $n);
                if ($this->itemAllowed($sid, $rel, false)) $imgs[] = $rel;
                if (count($imgs) >= 60) break 2;
            }
            closedir($h);
        }
        sort($imgs, SORT_NATURAL | SORT_FLAG_CASE);
        $tracks = [];
        foreach ($al['tracks'] as $t) { $tracks[] = ['path' => (string)$t['path'], 'title' => (string)($t['title'] ?? basename((string)$t['path']))]; if (count($tracks) >= 300) break; }
        $cur = $this->artMap((int)$lib['id'])[$key] ?? null;
        return ['tracks' => $tracks, 'images' => $imgs, 'cur' => is_array($cur) ? $cur : null, 'cover' => (string)($al['cover'] ?? ''), 'storage_id' => $sid];
    }
    /** 저장 — kind: track(곡 안 그림) · image(그림 파일) · auto(고른 것 지움) */
    public function saveAlbumArt(array $lib, string $key, string $kind, string $path): array {
        $ch = $this->albumArtChoices($lib, $key);
        if ($ch === null) return ['success' => false, 'error' => __('media_err_noitem', '항목을 찾을 수 없습니다.')];
        if ($kind === 'track' && !in_array($path, array_column($ch['tracks'], 'path'), true)) $kind = '';
        if ($kind === 'image' && !in_array($path, $ch['images'], true)) $kind = '';
        if (!in_array($kind, ['track', 'image', 'auto'], true)) return ['success' => false, 'error' => __('mu_art_bad', '고를 수 없는 그림입니다.')];
        $id = (int)$lib['id'];
        $f = $this->artFile($id);
        $dir = dirname($f);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) return ['success' => false, 'error' => __('media_net_save_fail', '저장하지 못했습니다.')];
        $lh = @fopen($f . '.lock', 'c');
        if ($lh) flock($lh, LOCK_EX);
        unset($this->artMemo[$id]);
        $m = $this->artMap($id);
        if ($kind === 'auto') unset($m[$key]); else $m[$key] = $kind === 'track' ? ['t' => $path] : ['i' => $path];
        $tmp = $f . '.tmp' . getmypid();
        $ok = @file_put_contents($tmp, json_encode($m, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) !== false && @rename($tmp, $f);
        if (!$ok) @unlink($tmp);
        unset($this->artMemo[$id]);
        if ($lh) { flock($lh, LOCK_UN); fclose($lh); }
        if (!$ok) return ['success' => false, 'error' => __('media_net_save_fail', '저장하지 못했습니다.')];
        return ['success' => true, 'cur' => $m[$key] ?? null];
    }

    private function tagCacheFile(int $id): string {
        return (defined('DATA_PATH') ? DATA_PATH : (__DIR__ . '/../data')) . '/media_cache/tags_' . $id . '.json';
    }

    /**
     * ★ (2026-12-06 21:32, 420차 펜닐 요청) 첫 접속 지연 — 캐시가 30분을 넘으면 그 요청이 라이브러리 전체를 다시 읽느라(느린 RAID·SMB 에선 수 초~수십 초) 화면이 늦게 떴음(재현: 시험 사본
     *   폴더마다 2ms 늦춤 — 30분 지난 첫 접속 3.2초). 화면 요청(api.php media_home·media_items·media_item·media_play)은 $allowStale 을 켜서 옛 캐시를 바로 쓰고
     *   (그 라이브러리 번호를 $staleIds 에 남김), 화면이 뒤이어 media_refresh 로 따로 다시 읽음. 캐시가 아예 없으면(라이브러리를 처음 만든 뒤) $allowEmpty 일 때
     *   빈 목록 + $staleIds(읽는 중)로 바로 돌려줌. 다시 읽기는 라이브러리마다 잠금 파일로 하나씩(두 탭·두 사용자가 같이 읽지 않게)
     */
    public $allowStale = false;
    public $allowEmpty = false;
    public $staleIds = [];
    public $emptyIds = [];

    /** 캐시가 없거나 낡았는지(다시 읽을 때인지) — 0: 새것, 1: 낡음(30분 넘음·태그 남음), 2: 없음 */
    private function cacheState(array $lib, string $sig, ?array &$c, bool $refresh): int {
        $f = $this->cacheFile((int)$lib['id']);
        $c = null;
        if (!is_file($f)) return 2;
        $d = json_decode((string)@file_get_contents($f), true);
        if (!is_array($d) || ($d['sig'] ?? '') !== $sig || !isset($d['items']) || !is_array($d['items'])) return 2;
        $c = $d;
        if (($lib['type'] ?? '') === 'music' && (int)($d['mtv'] ?? 0) < 3) return 1;   // ★ (2026-12-08 14:48, 476차 재검토) 3 판   // ★ (2026-12-08 14:28, 472차 펜닐 요청) 옛 음악 목록(곡마다 태그 없음) — 지금 것을 바로 쓰고 뒤에서 한 번 다시 읽음(곡 태그는 태그 캐시에 있어 빠름)
        if (in_array(($lib['type'] ?? ''), ['movie', 'home'], true) && (int)($d['mvv'] ?? 0) < 12) return 1;   /* ★ (2026-12-19 10:40, 675차) 판 12 */   // ★ (2026-12-19 10:28, 674차) 판 11: 0으로 시작하는 번호 시리즈의 10화 이후도 회차(markTplEp) — 옛 목록은 다시 읽음
        if (($lib['type'] ?? '') !== 'photo' && empty($d['adv'])) return 1;   // ★ (2026-12-15 01:55, 599차 펜닐 요청 '미디어 이어보기/새로추가/골라보기 · 음악 최근 들은 앨범/새로추가/오늘의 앨범 — 기준 날짜·개수를 라이브러리 공통 설정에서 조정' · 펜닐 결정: 공통 설정 안 [홈 화면 ›], 날짜 기준은 둘 다 고르게·기본 '들어온 날') '들어온 날'(added)을 넣기 전에 읽은 목록은 한 번 다시 읽음(그동안은 옛 목록 — 수정한 날짜로)   // ★ (2026-12-13 13:29, 579차 577·578차 재점검 재현 — 업그레이드 뒤 이미 읽어 둔 목록(판 9)은 다시 읽기 주기(30분·끔이면 계속)까지 옛 제목('IMG 1234'·'20 50 01 1 …')을 그대로 보여 줌) 판 10 전 목록은 한 번 다시 읽음(그동안은 옛 목록을 보여 주고 뒤에서 읽음 — 음악 mtv 와 같은 방식)
        $age = time() - (int)@filemtime($f);
        $ttl = (int)$this->libSetting($lib, 'refresh') * 60;   // ★ (2026-12-07 23:42, 444차 펜닐 요청) 주기(0 = 끔) — ★ (2026-12-08 07:56, 458차) 라이브러리마다 → 화면 공통 설정
        if ($ttl > 0 && $age >= $ttl) return 1;
        $cg = $this->chgFile((int)$lib['id']);   // ★ (2026-12-07 23:34, 442차 펜닐 요청) 마지막 읽기 시작 뒤 웹하드에서 바뀜
        clearstatcache(true, $cg);
        if (is_file($cg)) {
            $cgT = (float)@file_get_contents($cg);
            if ($cgT <= 0) $cgT = (float)@filemtime($cg);
            if ($cgT >= (float)($d['scan_t0'] ?? @filemtime($f))) return 1;
        }
        // ★ (2026-12-06 17:10, 413차 펜닐 요청) 음악 태그를 다 못 읽은 목록은 15초만 쓰고 다시 읽음(읽은 태그는 태그 캐시에 남아 이어서 읽음) — 420차: media_refresh 는 바로 이어서
        if (!empty($d['stat']['tags_pending']) && ($refresh || $age >= 15)) return 1;
        if (!empty($d['stat']['walk_pending']) && ($refresh || $age >= 15)) return 1;   // ★ (2026-12-07 17:57, 430차 펜닐 요청) 폴더를 다 못 훑음 — 이어 읽기
        return 0;
    }

    /** 라이브러리 전체 목록(권한 거르기 전) — 캐시가 30분 안이면 그대로, 아니면 다시 읽음($allowStale·$allowEmpty 는 위 설명) */
    public function scanned(array $lib, bool $force = false, bool $refresh = false): array {
        $f = $this->cacheFile((int)$lib['id']);
        $sig = self::libSig($lib);   // ★ (2026-12-07 17:57, 430차 펜닐 요청) 폴더 여러 개
        if ($force) @unlink($this->walkFile((int)$lib['id']));   // [다시 읽기] 는 처음부터
        if (!$force) {
            $st = $this->cacheState($lib, $sig, $c, $refresh);
            // ★ (2026-12-07 17:57, 430차 펜닐 요청) 아직 다 못 훑은 라이브러리 — 화면이 뒤에서 이어 읽게(목록이 비었으면 '읽는 중')
            if ($c !== null && !empty($c['stat']['walk_pending']) && !$refresh && ($st === 0 || $this->allowStale)) {
                $this->staleIds[(int)$lib['id']] = true;
                if (!$c['items']) $this->emptyIds[(int)$lib['id']] = true;
                return $this->withVer($lib, $c);   // ★ (2026-12-12 01:12, 544차 펜닐 제보·화면 '제대로 안 됨 — 상세를 새로고침해도 광고 파일(18+游戏大全…)을 바라봄')
            }
            if ($st === 0) return $this->withVer($lib, $c);
            if ($st === 1 && $this->allowStale && !$refresh) { $this->staleIds[(int)$lib['id']] = true; return $this->withVer($lib, $c); }
            if ($st === 2 && $this->allowEmpty && !$refresh) { $this->staleIds[(int)$lib['id']] = true; $this->emptyIds[(int)$lib['id']] = true; return ['items' => [], 'stat' => [], 'scanned_at' => 0]; }
        }
        // 다시 읽기 — 라이브러리마다 하나씩. 잠금을 기다린 뒤 다른 요청이 막 읽어 두었으면 그것을 씀
        $dir = dirname($f);
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        clearstatcache(true, $f);
        $m0 = is_file($f) ? (int)@filemtime($f) : 0;
        $lk = @fopen($dir . '/lib_' . (int)$lib['id'] . '.lock', 'c');
        $tLk = microtime(true);   // ★ (2026-12-07 23:03, 436차 펜닐 요청) 잠금 기다린 시간
        if ($lk) @flock($lk, LOCK_EX);
        try {
            clearstatcache(true, $f);
            if (!$force && is_file($f) && (int)@filemtime($f) !== $m0 && $this->cacheState($lib, $sig, $c2, false) === 0) { self::mlog('lib' . (int)$lib['id'] . ' 잠금 ' . self::sec($tLk) . ' 기다림 → 다른 요청이 막 읽은 목록 사용'); return $this->withVer($lib, $c2); }   // 기다리는 동안 다른 요청이 새로 읽음
            self::mlog('lib' . (int)$lib['id'] . ' 읽기 시작' . ($force ? '(다시 읽기)' : ($refresh ? '(이어 읽기)' : '')) . ' — 잠금 ' . self::sec($tLk) . ' 기다림');
            return $this->scanWrite($lib, $f, $sig);
        } finally {
            if ($lk) { @flock($lk, LOCK_UN); @fclose($lk); }
        }
    }

    private function scanWrite(array $lib, string $f, string $sig): array {
        $tAll = microtime(true);   // ★ (2026-12-07 23:03, 436차 펜닐 요청)
        $c = $this->scan($lib);
        $c['scan_t0'] = min((float)$tAll, (float)($c['stat']['walk_started'] ?? $tAll));   // ★ (2026-12-07 23:34, 442차 펜닐 요청) 이 목록을 읽기 시작한 때(여러 번에 나눠 읽었으면 처음 시작한 때) — 그 뒤 '바뀜' 표시면 다시 읽음
        $tW = microtime(true);
        $c['sig'] = $sig;
        if (($lib['type'] ?? '') === 'music') $c['mtv'] = 3;   // ★ (2026-12-08 14:48, 476차 재검토) 3: 곡 태그는 앨범과 다를 때만   // ★ (2026-12-08 14:28, 472차 펜닐 요청) 음악 목록 판 — 2: 곡마다 태그(al·yr·gn) 있음
        if (in_array(($lib['type'] ?? ''), ['movie', 'home'], true)) $c['mvv'] = 12;   /* ★ (2026-12-19 10:40, 675차) 11 → 12 */   // ★ (2026-12-19 10:28, 674차) 10 → 11
        if (($lib['type'] ?? '') !== 'photo') $c['adv'] = 1;   // ★ (2026-12-15 01:55, 599차 펜닐 요청 '미디어 이어보기/새로추가/골라보기 · 음악 최근 들은 앨범/새로추가/오늘의 앨범 — 기준 날짜·개수를 라이브러리 공통 설정에서 조정' · 펜닐 결정: 공통 설정 안 [홈 화면 ›], 날짜 기준은 둘 다 고르게·기본 '들어온 날')   // ★ (2026-12-13 13:29, 579차 577·578차 재점검 재현 — 업그레이드 뒤 이미 읽어 둔 목록(판 9)은 다시 읽기 주기(30분·끔이면 계속)까지 옛 제목('IMG 1234'·'20 50 01 1 …')을 그대로 보여 줌) 10: 577·578차 제목(괄호 이름·날짜 폴더·파일 이름 그대로 njt)   // ★ (2026-12-13 10:33, 571차) 9: 앞 꼬리표 여러 개·빈 괄호·'(DVD)' — 568~570차 목록은 읽을 때 제목 다듬음   // ★ (2026-12-13 02:01, 568차) 8: '#1'·'＃2'·前編/後編 형제 회차 — 567차 목록(판 7)은 읽을 때 다시 표시   // ★ (2026-12-12 23:31, 562차 시험 재현) 7: 품번 꼴(ABC-001)은 형제 회차 아님 — 561차 목록(판 6)은 읽을 때 다시 표시   // ★ (2026-12-12 22:42, 561차 펜닐 제보·화면 '애니 쪽은 안 묶임') 6: 같은 폴더 형제 파일 회차 표시(ept·epo)   // ★ (2026-12-12 21:51, 559차 펜닐 제보·화면 'Band.of.Brothers.2001.Part.1.Currahee… 가 The Best of Ringo Starr & His All-Starr Band So Far… 로') 5: 'Part N' 회차 표시(epp)   // ★ (2026-12-12 14:05, 552차 펜닐 제보·화면 '파일명이 06.ts 인데 연결이 잘못되어 있네 — TMDB 영화 06(1994)') 4: 숫자 이름 회차 표시(epn)   // ★ (2026-12-12 12:22, 549차 펜닐 제보·화면 '목록은 맞게 되었는데 상세가 제대로 안 바뀜 — 앤트맨과 와스프 퀀텀매니아 · 이런 것들이 많은 듯') 3: 광고 파일 표시는 품번 폴더에만   // ★ (2026-12-12 00:19, 541차) 영화 목록 판 — 1: 품번 폴더 안 광고 파일 표시(nofold) · ★ (2026-12-12 01:12, 544차 펜닐 제보·화면 '제대로 안 됨 — 상세를 새로고침해도 광고 파일(18+游戏大全…)을 바라봄') 2: 544차 품번 읽기(괄호 속 방송·화질 표시 뺌)로 표시 — 낮으면 읽을 때 다시 붙임
        $dir = dirname($f);
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        // ★ (2026-12-06 12:26, 402차 재검토) 깨진 UTF-8(nfo 글 등)이 하나라도 있으면 json_encode 가 false → 빈 캐시가 써져 요청마다 다시 읽었음(재현) → 대체 문자로, 그래도 실패하면 쓰지 않음
        $tmp = $f . '.tmp' . getmypid();
        $json = json_encode($c, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json !== false && @file_put_contents($tmp, $json, LOCK_EX) !== false) {
            if (!@rename($tmp, $f)) { @unlink($f); @rename($tmp, $f); }
        }
        @unlink($tmp);
        self::mlog('lib' . (int)$lib['id'] . ' 목록 저장 ' . ($json !== false ? round(strlen($json) / 1024) . 'KB ' : '실패 ') . self::sec($tW) . ' · 항목 ' . count($c['items'] ?? []) . '개 · 이번 요청 전체 ' . self::sec($tAll) . ' · 메모리 최대 ' . round(memory_get_peak_usage(true) / 1048576) . 'MB');   // ★ (2026-12-07 23:03, 436차 펜닐 요청)
        return $c;
    }

    private static function parentOf(string $p): string {
        $i = strrpos($p, '/');
        return $i === false ? '' : substr($p, 0, $i);
    }

    private static function extOf(string $name): string {
        $i = strrpos($name, '.');
        return $i === false ? '' : strtolower(substr($name, $i + 1));
    }

    private static function baseOf(string $name): string {
        $i = strrpos($name, '.');
        return $i === false ? $name : substr($name, 0, $i);
    }

    private static function lower(string $s): string {
        return function_exists('mb_strtolower') ? mb_strtolower($s, 'UTF-8') : strtolower($s);
    }

    /**
     * 폴더를 훑어 폴더별 파일 이름을 모음 — [상대 폴더 => ['files' => [이름 => [size, mtime]], 'dirs' => [이름...]]]
     * 숨김 이름·'.' 로 시작·보관함 폴더·바로가기(링크) 폴더는 들어가지 않음
     */
    /**
     * 폴더를 훑어 폴더별 파일 이름을 모음 — [상대 폴더 => ['files' => [이름 => [size, mtime]], 'dirs' => [이름...]]]
     * 숨김 이름·'.' 로 시작·보관함 폴더·바로가기(링크) 폴더는 들어가지 않음
     * ★ (2026-12-07 17:57, 430차 펜닐 요청) 이어 읽기 — $ws(stack·tree·count)를 이어 받아 $until 까지 훑음. 다 훑으면 true.
     *   폴더 하나는 끝까지 읽고 시간을 봄(한 폴더를 반만 읽어 두지 않게). 안전 상한(MAX_FILES)에 닿으면 truncated 로 끝냄
     */
    private function walkStep(string $realRoot, array &$ws, float $until, bool $music = false, bool $photo = false): bool {
        while ($ws['stack']) {
            if (microtime(true) >= $until) return false;
            [$rel, $depth] = array_pop($ws['stack']);
            $tD = microtime(true);   // ★ (2026-12-07 23:03, 436차 펜닐 요청) 폴더 하나 읽는 시간(기록용)
            $abs = $realRoot . ($rel === '' ? '' : DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel));
            if (is_file($abs . DIRECTORY_SEPARATOR . '.vault.json')) { $this->skip('보관함 폴더', $rel); continue; }   // 보관함(암호 폴더)은 통째로 뺌 · ★ (2026-12-07 23:17, 438차 펜닐 요청) 기록
            $h = @opendir($abs);
            if (!$h) { $this->skip('열지 못한 폴더', $rel); continue; }
            $node = ['files' => [], 'dirs' => []];
            $stop = false;
            while (($n = readdir($h)) !== false) {
                if ($n === '.' || $n === '..') continue;
                if ($n[0] === '.') { $this->skip('이름이 . 으로 시작', $rel . '/' . $n); continue; }   // ★ (2026-12-07 23:17, 438차 펜닐 요청) 기록(동작 같음)
                if (!mb_check_encoding($n, 'UTF-8')) { $this->skip('UTF-8 아닌 이름', $rel . '/(' . strlen($n) . '바이트 이름)'); continue; }   // ★ (2026-12-06 12:26, 402차) 이름이 UTF-8 이 아니면(리눅스·SMB 의 옛 CP949 이름) 경로가 깨져 재생·그림이 안 되므로 뺌(재현: 캐시가 비고 항목 경로가 '�')
                if (class_exists('HiddenItems') && HiddenItems::isSystemName($n)) { $this->skip('시스템 이름', $rel . '/' . $n); continue; }
                if (++$ws['count'] > self::MAX_FILES) { $ws['truncated'] = true; $stop = true; break; }
                $full = $abs . DIRECTORY_SEPARATOR . $n;
                $childRel = $rel === '' ? $n : $rel . '/' . $n;
                if (@is_dir($full)) {
                    if (@is_link($full)) { $this->skip('바로가기(링크) 폴더', $childRel); continue; }
                    $node['dirs'][] = $n;
                    if ($depth + 1 <= self::MAX_DEPTH) $ws['stack'][] = [$childRel, $depth + 1];
                    else $this->skip('깊이 상한(' . self::MAX_DEPTH . '단계) 넘는 폴더', $childRel);
                } else {
                    $ext = self::extOf($n);
                    if ($photo ? in_array($ext, self::PHOTO_EXT, true)   // ★ (2026-12-07 09:23, 429차 펜닐 요청) 사진 라이브러리
                        : ($music ? (in_array($ext, self::AUDIO_EXT, true) || in_array($ext, self::IMG_EXT, true) || in_array($ext, self::MUSIC_SIDE_EXT, true))   // ★ (2026-12-06 17:10, 413차 펜닐 요청) 음악 라이브러리
                        : (in_array($ext, self::VIDEO_EXT, true) || in_array($ext, self::IMG_EXT, true) || in_array($ext, self::SUB_EXT, true) || $ext === 'nfo'))) {
                        $node['files'][$n] = [(int)@filesize($full), (int)@filemtime($full), (int)@filectime($full)];   // ★ (2026-12-15 01:55, 599차 펜닐 요청 '미디어 이어보기/새로추가/골라보기 · 음악 최근 들은 앨범/새로추가/오늘의 앨범 — 기준 날짜·개수를 라이브러리 공통 설정에서 조정' · 펜닐 결정: 공통 설정 안 [홈 화면 ›], 날짜 기준은 둘 다 고르게·기본 '들어온 날') 셋째 = 만든 시각(Windows)·바뀐 시각(리눅스) — '들어온 날'(둘 중 늦은 쪽, Kodi dateadded 2번 방식). 같은 stat 이라 더 읽지 않음
                    } else $this->skip('형식이 달라 뺀 파일 .' . ($ext === '' ? '(확장자 없음)' : $ext), $childRel);
                }
            }
            closedir($h);
            $dT = microtime(true) - $tD;   // ★ (2026-12-07 23:03, 436차 펜닐 요청)
            $this->dbg['dirs']++;
            if ($dT > $this->dbg['slow'][0]) $this->dbg['slow'] = [$dT, $rel . ' (' . (count($node['files']) + count($node['dirs'])) . '개)'];
            $ws['tree'][$rel] = $node;
            if ($stop) { $ws['stack'] = []; return true; }
        }
        return true;
    }

    private function scan(array $lib): array {
        @set_time_limit(90);
        $sid = (int)$lib['storage_id'];
        $root = $this->storageRoot($sid);
        $stat = ['truncated' => false, 'visited' => 0];
        if ($root === null) return ['scanned_at' => time(), 'items' => [], 'stat' => $stat];
        $realRoot = realpath($root) ?: $root;
        $type = (string)$lib['type'];
        $id = (int)$lib['id'];
        // ★ (2026-12-07 17:57, 430차 펜닐 요청) 폴더 여러 개 + 이어 읽기 — 폴더를 차례로 훑고(한 번에 WALK_SECONDS), 다 못 훑으면 자리를 남기고 예전 목록을 돌려줌
        $folders = self::libFolders($lib);
        $sig = self::libSig($lib);
        $wf = $this->walkFile($id);
        $tS = microtime(true);   // ★ (2026-12-07 23:03, 436차 펜닐 요청) 단계별 시간
        $this->dbg = ['dirs' => 0, 'slow' => [0.0, ''], 'tagSec' => 0.0, 'skip' => []];
        $wsKB = is_file($wf) ? round((int)@filesize($wf) / 1024) : 0;
        $ws = is_file($wf) ? json_decode((string)@file_get_contents($wf), true) : null;
        $wsLoad = self::sec($tS);
        if (!is_array($ws) || ($ws['sig'] ?? '') !== $sig || !isset($ws['fi'], $ws['stack'], $ws['tree'], $ws['trees'], $ws['count'])) {
            $ws = ['sig' => $sig, 'fi' => 0, 'trees' => [], 'stack' => [[$folders[0], 0]], 'tree' => [], 'count' => 0, 'truncated' => false, 'started' => microtime(true)];   // ★ (2026-12-07 23:34, 442차) 소수점까지(바뀜 표시와 비교)
        }
        $cnt0 = (int)$ws['count'];   // ★ (2026-12-07 23:03, 436차 펜닐 요청)
        $tWk = microtime(true);
        $until = microtime(true) + self::WALK_SECONDS;
        while ($ws['fi'] < count($folders)) {
            if (!$this->walkStep($realRoot, $ws, $until, $type === 'music', $type === 'photo')) break;
            $ws['trees'][$ws['fi']] = $ws['tree'];
            $ws['fi']++;
            $ws['tree'] = [];
            $ws['stack'] = $ws['fi'] < count($folders) ? [[$folders[$ws['fi']], 0]] : [];
            if (!empty($ws['truncated'])) break;   // 안전 상한 — 남은 폴더는 읽지 않음
        }
        $stat['visited'] = (int)$ws['count'];
        $stat['truncated'] = !empty($ws['truncated']);
        self::mlog('lib' . $id . ' \'' . (string)$lib['name'] . '\' ' . $type . ' 폴더 훑기 ' . self::sec($tWk) . ' — 이번 폴더 ' . $this->dbg['dirs'] . '개·항목 ' . ((int)$ws['count'] - $cnt0) . '개, 누적 항목 ' . (int)$ws['count']
            . ', 연결 폴더 ' . min((int)$ws['fi'] + 1, count($folders)) . '/' . count($folders) . ', 남은 폴더 ' . count($ws['stack']) . '개' . ($this->dbg['slow'][1] !== '' ? ', 가장 느린 폴더 ' . round($this->dbg['slow'][0] * 1000) . 'ms ' . $this->dbg['slow'][1] : '')
            . ($wsKB ? ', 자리 파일 ' . $wsKB . 'KB 읽기 ' . $wsLoad : '') . (!empty($ws['truncated']) ? ', 안전 상한에 닿음' : ''));
        if (self::logOn()) {   // ★ (2026-12-07 23:17, 438차 펜닐 요청) 이번 요청에서 빠진 것 — 종류별 개수와 예시
            ksort($this->dbg['skip']);
            foreach ($this->dbg['skip'] as $why => [$n, $ex]) self::mlog('lib' . $id . '   빠짐: ' . $why . ' ' . $n . '개 — 예) ' . implode(' | ', $ex));
        }   // ★ (2026-12-07 23:03, 436차 펜닐 요청)
        if ($ws['fi'] < count($folders) && empty($ws['truncated'])) {
            // 아직 — 자리를 남기고, 예전 목록(있으면)을 그대로 돌려줌
            $dirC = dirname($wf);
            if (!is_dir($dirC)) @mkdir($dirC, 0755, true);
            $tJ = microtime(true);   // ★ (2026-12-07 23:03, 436차 펜닐 요청)
            $json = json_encode($ws, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            if ($json !== false) { $tmp = $wf . '.tmp' . getmypid(); if (@file_put_contents($tmp, $json, LOCK_EX) !== false && !@rename($tmp, $wf)) { @unlink($wf); @rename($tmp, $wf); } @unlink($tmp); }
            self::mlog('lib' . $id . ' 아직 다 못 훑음 → 자리 저장 ' . ($json !== false ? round(strlen($json) / 1024) . 'KB ' : '실패 ') . self::sec($tJ) . ', 다음 요청이 이어 읽음');
            $old = null;
            $cf = $this->cacheFile($id);
            if (is_file($cf)) { $old = json_decode((string)@file_get_contents($cf), true); if (!is_array($old) || ($old['sig'] ?? '') !== $sig || !is_array($old['items'] ?? null)) $old = null; }
            $stat['walk_pending'] = 1;
            if ($old) { $stat = array_merge(is_array($old['stat'] ?? null) ? $old['stat'] : [], $stat); unset($stat['tags_pending']); }
            return ['scanned_at' => $old ? (int)($old['scanned_at'] ?? 0) : 0, 'items' => $old ? $old['items'] : [], 'stat' => $stat];
        }
        $stat['walk_started'] = (float)($ws['started'] ?? microtime(true));   // ★ (2026-12-07 23:34, 442차 펜닐 요청)
        @unlink($wf);
        // 다 훑음 — 폴더마다 그 폴더를 뿌리로 묶음(TV 시리즈·음악 앨범 판단은 폴더 기준), 태그 캐시는 폴더들이 함께 씀
        $tB = microtime(true);   // ★ (2026-12-07 23:03, 436차 펜닐 요청)
        $this->tagBegin($id);
        $items = [];
        foreach ($folders as $i => $fp) {
            $sub = $lib;
            $sub['path'] = $fp;
            $tree = $ws['trees'][$i] ?? [];
            if ($type === 'photo') $part = $this->buildPhotos($sub, $realRoot, $tree, $stat);   // ★ (2026-12-07 09:23, 429차 펜닐 요청)
            elseif ($type === 'music') $part = $this->buildMusic($sub, $realRoot, $tree, $stat);   // ★ (2026-12-06 17:10, 413차 펜닐 요청)
            else $part = $type === 'tv' ? $this->buildTv($sub, $realRoot, $tree) : $this->buildMovies($sub, $realRoot, $tree, $type === 'home');
            foreach ($part as $it) $items[] = $it;
        }
        $this->tagEnd($id, $stat);
        self::mlog('lib' . $id . ' 다 훑음 → 묶기 ' . self::sec($tB) . ' (태그·사진 정보 읽기 ' . sprintf('%.2fs', $this->dbg['tagSec']) . ', 읽은 파일 ' . (int)($stat['tags_read'] ?? 0) . '개, 남은 파일 ' . (int)($stat['tags_pending'] ?? 0) . '개)');   // ★ (2026-12-07 23:03, 436차 펜닐 요청)
        return ['scanned_at' => time(), 'items' => $items, 'stat' => $stat];
    }

    // ★ (2026-12-07 17:57, 430차 펜닐 요청) 태그 캐시(음악 태그·사진 찍은 날)를 폴더 여러 개가 함께 씀 — 한 번 읽어 두고, 다 묶은 뒤 한 번 씀(종전엔 묶을 때마다 읽고 씀)
    private $tagIn = [];
    private $tagNew = [];
    private $tagT0 = 0.0;
    private $tagReadN = 0;
    private $tagPendN = 0;
    private function tagBegin(int $id): void {
        $tf = $this->tagCacheFile($id);
        $c = is_file($tf) ? json_decode((string)@file_get_contents($tf), true) : [];
        $this->tagIn = is_array($c) ? $c : [];
        $this->tagNew = [];
        $this->tagT0 = microtime(true);
        $this->tagReadN = 0;
        $this->tagPendN = 0;
    }
    private function tagEnd(int $id, array &$stat): void {
        $tf = $this->tagCacheFile($id);
        // 태그 캐시 — 지금 있는 파일 것만 남김(지운 파일은 빠짐), 다 못 읽었으면 다음에 이어서. 음악·사진이 아니면(동영상) 건드리지 않음
        if ($this->tagUsed && ($this->tagReadN > 0 || count($this->tagNew) !== count($this->tagIn))) {   // 종전 조건과 같음(읽은 게 있거나 파일 수가 바뀜)
            $dirC = dirname($tf);
            if (!is_dir($dirC)) @mkdir($dirC, 0755, true);
            $json = json_encode($this->tagNew, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            if ($json !== false) { $tmp = $tf . '.tmp' . getmypid(); if (@file_put_contents($tmp, $json, LOCK_EX) !== false && !@rename($tmp, $tf)) { @unlink($tf); @rename($tmp, $tf); } @unlink($tmp); }
        }
        if ($this->tagUsed) { $stat['tags_pending'] = $this->tagPendN; $stat['tags_read'] = $this->tagReadN; }
        $this->tagIn = []; $this->tagNew = []; $this->tagUsed = false;
    }
    private $tagUsed = false;

    private static function isExtraDir(string $name): bool {
        return in_array(self::lower($name), self::EXTRA_DIRS, true);
    }

    private static function isExtraFile(string $base): bool {
        // 젤리핀 규칙처럼 '-trailer' · '.sample' · '_teaser' 꼴만(띄어쓰기 뒤 낱말은 아님 — 'The Last Scene' 같은 제목을 부가 영상으로 잘못 보지 않게)
        return (bool)preg_match('/(^|[-_.])(trailer|sample|featurette|behindthescenes|deleted|interview|scene|short|extra|teaser)(\d*)$/i', $base);
    }

    /** 파일 이름에서 제목·연도·화질 뽑기 — 'The.Night.Garden.2021.1080p.BluRay.x264' → ['The Night Garden', 2021, '1080p'] */
    /** ★ (2026-12-13 01:59, 568차) 앞 분류 꼬리표·검열 표시 낱말 빼기(parseName·MediaNet::anTitle 이 같이 씀) */
    public static function dropTags(string $s): string {
        // ★ (2026-12-13 10:33, 571차 펜닐 제보·화면 'h-ani 인데 일본어 제목이 제대로 안 나오고 잘림 — 이런 게 많음') 재현: '(18禁アニメ) (無修正) 姦獄 ～淫辱の実験棟～ LEVEL-1' → 제목 '( ) 姦獄 …'·검색어 ') 姦獄 …'
        //   앞 꼬리표가 둘 이상('(18禁アニメ) (無修正)'·'(18禁アニメ)(無修正)'·'(18禁アニメ) [無修正]')이면 첫째만 떼고, 둘째 안의 '無修正' 만 지워 빈 괄호가 남았음 → 앞 꼬리표는 모두 떼고 빈 괄호도 지움
        $s = (string)preg_replace('/^(?:\s*[\(（\[【](?:18禁|R-?18|成年|成人|一般|エロ|アダルト|H-?anime|hentai|성인|19금|無修正|uncensored|uncen|무삭제)[^\)）\]】]{0,12}[\)）\]】])+\s*/iu', '', $s);
        $s = (string)preg_replace('/(?<![\p{L}\p{N}])(?:uncensored|uncen|decensored|無修正|무삭제판?)(?![\p{L}\p{N}])/iu', ' ', $s);
        return (string)preg_replace('/[\(（\[【]\s*[\)）\]】]/u', ' ', $s);
    }
    /** ★ (2026-12-13 10:33, 571차) 괄호째 뗄 기술 낱말 — 558차 목록 + 'DVD'·'WMV9'·'XviD'·'DivX'·'RMVB'·'MPEG' (재현: '(DVD)'·'(DVD WMV9)' 가 제목에 남음) */
    const TECH_PAREN_RE = '/(?<![a-z0-9])(?:\d{3,4}p|x26[45]|h\.?26[45]|hevc|avc|aac|flac|ac3|dts|10bit|8bit|bd|bluray|web-?dl|webrip|dvdrip|hdr|dvd|wmv\d?|xvid|divx|rmvb|mpeg-?\d?)(?![a-z0-9])/i';
    /** ★ (2026-12-13 10:33, 571차) 저장된 목록 제목 다듬기 — 앞 꼬리표·검열 낱말·기술 괄호·빈 괄호(목록 판 9 로 올릴 때 한 번) */
    public static function tidyTitle(string $t): string {
        $x = self::dropTags($t);
        $x = (string)preg_replace('/^\s*(?:19|20)\d{2}[-.\/](?:0[1-9]|1[0-2])[-.\/](?:0[1-9]|[12]\d|3[01])[\s_]+(?=\S)/u', '', $x);   // 앞 날짜(parseName 과 같음)
        $x = (string)preg_replace_callback('/\(([^()]*)\)/u', function ($m) { return preg_match(self::TECH_PAREN_RE, $m[1]) && !preg_match('/^\s*(?:19|20)\d{2}\s*$/', $m[1]) ? ' ' : $m[0]; }, $x);
        $x = trim((string)preg_replace('/\s+/u', ' ', $x), " -_\t");
        return $x !== '' ? $x : $t;
    }
    /** ★ (2026-12-13 12:59, 577차 펜닐 제보·화면 '상세·목록 제목 표시가 아직도 개선 필요') 겹친 동영상 확장자('….mp4.mp4' 의 앞 '.mp4') — 재현: 제목 '… 恵末ちゃんてさ mp4'·TMDB 검색어 'mp4' 만으로도 물음 */
    public static function dropVidExt(string $s): string {
        return (string)preg_replace('/\.(?:mp4|mkv|avi|wmv|rmvb|m4v|mov|flv|webm|mpe?g|m2ts)$/i', '', $s);
    }
    /** ★ (2026-12-13 12:59, 577차 펜닐 제보·화면 '상세·목록 제목 표시가 아직도 개선 필요') 이름이 모두 괄호 안일 때 제목 고르기 — 재현: '[HHH トリプルエッチ 3rd.みゆき編][720X480][X264_AAC][0198C5BB]' → 제목이 이름 통째, '[Pink Pineapple_豚姫様] [RV_10] (848X480)' → '( )'.
     *  화질·코덱·CRC(8자리 16진수)·숫자·'RV_10' 같은 기호+번호·확장자·달·연도 칸은 빼고 가장 긴 칸. '제작사_제목'(영문 앞·뒤에 가나/한자/한글) 은 뒤만 */
    public static function brkPick(array $segs): string {
        $best = '';
        foreach ($segs as $b) {
            $b = trim((string)$b);
            if ($b === '' || preg_match('/^[0-9a-f]{8}$/i', $b) || preg_match('/^[\d\s.,x×p+-]+$/iu', $b) || preg_match(self::TECH_PAREN_RE, $b) || preg_match('/^[a-z]{1,5}[\s_-]?\d{1,4}$/i', $b)
                || preg_match('/^(?:mp4|mkv|avi|wmv|rmvb|ts|aac|mp3|flac)$/i', $b) || preg_match('/^(?:gb|big5|chs|cht|jpn?|eng?|sub|raw|tv|bd|dvd|繁体|简体|繁體|簡體)(?:[_ &+](?:chs|cht|jpn?|eng?|sub|gb|big5))*$/iu', $b) || preg_match('/^(?:\d{1,2}\s*[月월]|(?:19|20)\d{2}(?:\d{2})?\s*[年년]?)$/u', $b)) continue;
            if (preg_match('/^[A-Za-z0-9 .&\'!+-]{2,30}_(.*[\x{3040}-\x{30FF}\x{3400}-\x{9FFF}\x{AC00}-\x{D7A3}].*)$/u', $b, $m)) $b = trim($m[1]);
            if (mb_strlen($b, 'UTF-8') > mb_strlen($best, 'UTF-8')) $best = $b;
        }
        return $best;
    }
    /** ★ (2026-12-13 12:59, 577차 펜닐 제보·화면 '상세·목록 제목 표시가 아직도 개선 필요') 날짜·달·'第N部分' 같은 정리용 폴더 이름(작품 이름이 아님) — 재현: 'h-ani/2007/7月/[…]OVA義姉は….mp4' 처럼 폴더에 파일 하나면 제목이 '7月'·'2006' */
    public static function dirNotTitle(string $t): bool {
        $t = trim($t);
        return (bool)(preg_match('/^\d{1,2}\s*[月월]$/u', $t) || preg_match('/^(?:19|20)\d{2}\s*[年년]?$/u', $t)
            || preg_match('/^(?:19|20)\d{2}\s*(?:[年년]|[-._ ])?\s*(?:0?[1-9]|1[0-2])\s*[月월]?$/u', $t)
            || preg_match('/^(?:(?:19|20)\d{2}\s*[年년]?)?\s*第[一二三四五六七八九十百\d]+(?:部分|部|弾|弹)$/u', $t));
    }
    /** ★ (2026-12-13 13:18, 578차 펜닐 요청·화면 '딱 봐서 제목 같은 것만 줄이고, 아니면 확장자만 빼고 전부 표시 — 줄인 제목으로 연결도 되는 문제')
     *  줄인 제목이 제목 같지 않으면(MediaNet::junkName — 'IMG 1234'·무작위 낱말·숫자뿐 …) 파일 이름 그대로(확장자만 뺌). 그 이름은 인터넷 정보도 찾지 않음(같은 판정) */
    public static function showTitle(string $title, string $base): string {
        if (!class_exists('MediaNet') || !\MediaNet::junkName($title)) return $title;
        $b = trim(self::dropVidExt($base));
        return $b !== '' ? $b : $title;
    }
    /** ★ (2026-12-16 21:44, 638차) 디스크 표시 — 제목 떼기(parseName)·같은 작품 조각 판단(영화 폴더)이 같이 씀. 앞이 영어 글자면 제목의 일부로 봄(한글·한자·숫자·구분자 뒤는 디스크), 뒤에 (연도)만 있어도 됨 */
    const DISC_RE = '/[\s._-]*(?<![a-z])(?:cd|dis[ck]|dvd)[\s._-]?\d{1,2}(?:\s?of\s?\d{1,2})?(?=\s*(?:[\(\[]\s*(?:19|20)\d{2}\s*[\)\]])?\s*$)/iu';
    public static function parseName(string $base): array {
        $base = self::dropVidExt($base);   // ★ (2026-12-13 12:59, 577차 펜닐 제보·화면 '상세·목록 제목 표시가 아직도 개선 필요')
        $res = '';
        if (preg_match('/(?<![0-9])(2160p|4k|uhd|1440p|1080[pi]|720p|576p|480p)(?![0-9a-z])/i', $base, $m)) {
            $r = strtolower($m[1]);
            $res = ($r === '4k' || $r === 'uhd') ? '2160p' : ($r === '1080i' ? '1080p' : $r);
        }
        $dy = 0;   // ★ (2026-12-13 10:36, 571차 펜닐 화면 폴더 '2006-03-25 姦獄～淫辱の実験棟～') 앞의 날짜(YYYY-MM-DD·YYYY.MM.DD)는 제목이 아님 — 떼고, 다른 연도가 없으면 그 해를 연도로
        if (preg_match('/^\s*((?:19|20)\d{2})[-.\/](?:0[1-9]|1[0-2])[-.\/](?:0[1-9]|[12]\d|3[01])[\s_]+(?=\S)/u', $base, $dm)) { $dy = (int)$dm[1]; $base = substr($base, strlen($dm[0])); }
        $base0 = $base;   // ★ (2026-12-12 16:17, 558차) 아래에서 다 떼어 비면 원래 이름으로(재현: 'CD1' 만인 이름이 빈 제목)
        // ★ (2026-12-12 16:17, 558차 펜닐 요청 '연동 룰 — plex·젤리핀·깃허브 등 규칙을 최대한 적용' · guessit·Jellyfin 시험 자료로 잰 실패 유형, 코드는 가져오지 않음) 앞쪽 사이트 주소('www.4MovieRulz.be - 제목 (2020)')·여러 파일 영화의 CD·디스크 표시('Movie CD1'·'cd1of2'·'Disc 2' — 'Part 2' 는 제목일 때가 많아 남김)·'1920×1080'
        $base = (string)preg_replace('/^\s*(?:www\.)?[a-z0-9-]+\.(?:com|net|org|be|me|cc|la|tv|to|xyz|top|club|info|in|io|co|kr|ws)\s*[-–@]\s*(?=\S)/iu', '', $base);
        $base = (string)preg_replace('/^\s*www\.[a-z0-9-]+\.[a-z]{2,8}\s*[-–@]\s*(?=\S)/iu', '', $base);   // ★ (2026-12-12 16:17, 558차 — guessit 영화 시험 자료로 잰 실패 유형) 'www.' 로 시작하면 도메인 종류와 관계없이(.party·.vip·.show·.pics …)
        $base = (string)preg_replace('/(?<![a-z0-9])(?:bt|rec)[ ._-]?(?:2020|709)(?![0-9])/iu', ' ', $base);   // ★ (2026-12-12 16:17, 558차 — guessit 영화 시험 자료로 잰 실패 유형) 색 공간 'BT.2020' 은 연도 아님
        // ★ (2026-12-13 01:59, 568차 펜닐 요청 '성인 애니도 — 알아서 문제없이 안전하게 개선') 앞에 붙는 분류 꼬리표('(18禁アニメ)'·'(成年コミック・アニメ)'·'(一般アニメ)'·'(H-Anime)'·'(성인)' …)와
        //   검열 표시 낱말('Uncensored'·'Uncen'·'Decensored'·'無修正'·'무삭제(판)')은 제목이 아님('노모'·'Censored' 는 실제 제목 낱말일 수 있어 그대로) — 재현: '(18禁アニメ) [ピンクパイナップル] 夏ノ鎖…' → 검색어 '18禁アニメ) 夏ノ鎖…', 'Overflow (2020) Uncensored' → 'Overflow Uncensored'
        $base = self::dropTags($base);
        $base = (string)preg_replace('/(?<![0-9a-z])\d{3,4}\s?x\s?\d{3,4}(?![0-9])/iu', ' ', $base);   // ★ (2026-12-12 16:17, 558차 — guessit 영화 시험 자료로 잰 실패 유형) 해상도 '1444x866'
        $base = (string)preg_replace('/[\(（\[【]\s*[\)）\]】]/u', ' ', $base);   // ★ (2026-12-13 12:59, 577차 펜닐 제보·화면 '상세·목록 제목 표시가 아직도 개선 필요') 해상도를 떼고 남은 빈 괄호('(848X480)' → '( )')
        $base = (string)preg_replace_callback('/\(([^()]*)\)/u', function ($m) { return preg_match(self::TECH_PAREN_RE /* ★ (2026-12-13 10:33, 571차) 'DVD'·'WMV9' 등 더함 */, $m[1]) && !preg_match('/^\s*(?:19|20)\d{2}\s*$/', $m[1]) ? ' ' : $m[0]; }, $base);   // ★ (2026-12-12 16:17, 558차 — guessit 영화 시험 자료로 잰 실패 유형) '(BD 1080p H264 10bit FLAC)' 괄호째
        // ★ (2026-12-16 21:44, 638차 펜닐 요청 '제목인지 디스크인지 잘 판단') 디스크 표시(CD1·Disc 2·DVD1) 떼기 — 바로 앞이 영어 글자면 제목의 일부(ABCD1·MyDVD1·Superdisc3 가 AB·My·Super 로 잘리던 것),
        //   띄어쓰기·점·밑줄·하이픈·숫자·한글·한자 뒤면 디스크 표시. 뒤에 (연도)만 남아도 디스크 표시('Avengers CD1 (2012)'). 같은 작품 조각 판단(아래 $partStem — DISC_RE)과 같은 규칙
        $base = (string)preg_replace(self::DISC_RE, '', $base);
        $base = (string)preg_replace('/(?<![0-9])\d{3,4}\s?[×]\s?\d{3,4}(?![0-9])/u', ' ', $base);
        $s = preg_replace('/\[[^\]]*\]/u', ' ', $base);
        $sy = preg_replace('/\[(?!(?:19|20)\d{2}\])[^\]]*\]/u', ' ', $base);   // ★ (2026-12-09 00:05, 487차) '[1994]'처럼 대괄호 안 연도는 남김 — 종전엔 대괄호를 통째로 지워 연도를 잃었음(재현: 'The Shawshank Redemption [1994] [FHD]' → 연도 없음, '블레이드 러너 2049 [2017]' → '블레이드 러너' 2049)
        $year = 0;
        $title = null;
        // 괄호 안 연도가 있으면 그것('블레이드 러너 2049 (2017)'), 없으면 제목 뒤에 오는 마지막 연도('Blade.Runner.2049.2017.1080p' → 2017). 앞에 제목이 없는 '[2019] 앨범' 은 종전대로
        if (preg_match('/^(.*?)[\s._-]*[(\[]((?:19|20)\d{2})[)\]]/u', $sy, $m) && trim($m[1], " ._-\t") !== '') {
            $title = $m[1];
            $year = (int)$m[2];
        } elseif (preg_match_all('/(?<=[\s._(\[,-])((?:19|20)\d{2})(?=[\s._)\],-]|$)/u', $s, $mm, PREG_OFFSET_CAPTURE)) {   // ★ (2026-12-09 00:20, 489차 펜닐 제보 'tmdb 에서 왜 못가져 올까') 쉼표도 구분 글자로('No Time To Die,2021.1080p' — 종전엔 연도를 못 읽어 ',2021' 까지 제목)
            for ($i = count($mm[1]) - 1; $i >= 0; $i--) {
                $before = substr($s, 0, $mm[1][$i][1]);
                if (trim($before, " ._-([,\t") !== '') { $title = rtrim($before, " ._-([,\t"); $year = (int)$mm[1][$i][0]; break; }
            }
        }
        if ($title === null) {
            $title = preg_replace('/[\s._-]+(2160p|4k|uhd|1440p|1080[pi]|720p|576p|480p|bluray|blu-ray|bdrip|brrip|web-?dl|webrip|hdtv|dvdrip|x264|x265|h\.?264|h\.?265|hevc|aac|ac3|dts|remux|hdr|10bit).*$/iu', '', $s);
        }
        $title = trim(preg_replace('/[\s._]+/u', ' ', (string)$title), " -_\t");
        if ($title === '' && (($bt = preg_match_all('/[\[【]([^\]】]*)[\]】]/u', $base, $bm) ? self::brkPick($bm[1]) : '') !== '' || ($bt = preg_match_all('/[\(（]([^\(（\)）]*)[\)）]/u', (string)preg_replace('/[\[【][^\]】]*[\]】]/u', ' ', $base), $bm) ? self::brkPick($bm[1]) : '') !== '')) $title = trim((string)preg_replace('/[\s_]+/u', ' ', $bt), " -_\t");   // ★ (2026-12-13 12:59, 577차 펜닐 제보·화면 '상세·목록 제목 표시가 아직도 개선 필요') 모두 괄호 안이면 제목 칸을 골라
        if ($title === '') $title = trim($base) !== '' ? trim($base) : $base0;
        if (!$year && $dy) $year = $dy;   // ★ (2026-12-13 10:36, 571차)
        return [$title, $year, $res];
    }

    /** .nfo 읽기(Kodi·젤리핀 XML) — 외부 개체·네트워크를 쓰지 않음, 512KB 까지 */
    public static function readNfo(string $absFile): array {
        if (!is_file($absFile) || (int)@filesize($absFile) > 524288) return [];
        $xml = (string)@file_get_contents($absFile);
        if ($xml === '' || stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) return [];
        $p = strpos($xml, '<');
        if ($p === false) return [];
        $xml = substr($xml, $p);
        // 끝에 IMDb 주소 한 줄이 붙은 nfo(흔함)도 읽게 — 마지막 닫는 태그까지만
        $q = strrpos($xml, '>');
        if ($q !== false) $xml = substr($xml, 0, $q + 1);
        $prev = libxml_use_internal_errors(true);
        $x = @simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOCDATA);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if ($x === false) return [];
        $t = function ($v, $max = 400) { $s = trim((string)$v); return mb_substr($s, 0, $max); };
        $out = [];
        if ($t($x->title) !== '') $out['title'] = $t($x->title, 200);
        if ($t($x->originaltitle) !== '') $out['original_title'] = $t($x->originaltitle, 200);
        if ((int)$x->year > 1800) $out['year'] = (int)$x->year;
        elseif (preg_match('/^((?:19|20)\d{2})/', $t($x->premiered), $m)) $out['year'] = (int)$m[1];
        if ($t($x->plot) !== '') $out['plot'] = $t($x->plot, 4000);
        elseif ($t($x->outline) !== '') $out['plot'] = $t($x->outline, 4000);
        if ((int)$x->runtime > 0) $out['runtime'] = (int)$x->runtime;
        $rating = (float)str_replace(',', '.', $t($x->rating));
        if ($rating <= 0 && isset($x->ratings->rating[0]->value)) $rating = (float)$x->ratings->rating[0]->value;
        if ($rating > 0 && $rating <= 10) $out['rating'] = round($rating, 1);
        if ($t($x->mpaa) !== '') $out['mpaa'] = $t($x->mpaa, 30);
        $g = [];
        foreach ($x->genre as $v) { $v = $t($v, 40); if ($v !== '') $g[] = $v; if (count($g) >= 6) break; }
        if ($g) $out['genres'] = $g;
        $d = [];
        foreach ($x->director as $v) { $v = $t($v, 80); if ($v !== '') $d[] = $v; if (count($d) >= 4) break; }
        if ($d) $out['directors'] = $d;
        $a = [];
        foreach ($x->actor as $v) { $n = $t($v->name, 80); if ($n !== '') $a[] = $n; if (count($a) >= 12) break; }
        if ($a) $out['actors'] = $a;
        // ★ (2026-12-08 11:45, 463차 펜닐 요청) MDCz·Javinizer·Kodi 가 쓰는 나머지 칸 — 품번·출시일·제작사·레이블·시리즈·태그·한 줄 소개·배우 사진/배역
        $id = $t($x->num, 40);
        if ($id === '') $id = $t($x->id, 40);
        if ($id !== '' && !preg_match('/^(tt\d+|\d+)$/i', $id)) $out['num'] = $id;   // Kodi 영화 nfo 의 <id> 는 IMDb(tt…)·숫자 번호라 품번이 아님
        foreach (['premiered', 'releasedate', 'release', 'aired'] as $k) {
            if (preg_match('/^((?:19|20)\d{2})[-.\/](\d{1,2})[-.\/](\d{1,2})/', $t($x->$k, 20), $m)) { $out['release'] = sprintf('%04d-%02d-%02d', $m[1], $m[2], $m[3]); break; }
        }
        $st = $t($x->studio, 80);
        if ($st === '') $st = $t($x->maker, 80);
        if ($st !== '') $out['studio'] = $st;
        $lb = $t($x->label, 80);
        if ($lb === '') $lb = $t($x->publisher, 80);
        if ($lb !== '' && $lb !== $st) $out['label'] = $lb;
        $set = isset($x->set->name) ? $t($x->set->name, 120) : $t($x->set, 120);
        if ($set !== '') $out['set'] = $set;
        $tg = [];
        foreach ($x->tag as $v) { $v = $t($v, 40); if ($v !== '' && $v !== $set && !in_array($v, $g, true) && !in_array($v, $tg, true)) $tg[] = $v; if (count($tg) >= 12) break; }
        if ($tg) $out['tags'] = $tg;
        if ($t($x->tagline) !== '') $out['tagline'] = $t($x->tagline, 200);
        $ai = [];
        foreach ($x->actor as $v) {
            $n = $t($v->name, 80);
            if ($n === '') continue;
            $th = $t($v->thumb, 500);
            $ai[] = ['name' => $n, 'role' => $t($v->role, 80), 'url' => preg_match('#^https?://#i', $th) ? $th : ''];   // 사진은 인터넷 주소만(내 PC 경로는 못 씀)
            if (count($ai) >= 12) break;
        }
        if ($ai) $out['actor_info'] = $ai;
        if ((int)$x->season > 0) $out['season'] = (int)$x->season;
        if ((int)$x->episode > 0) $out['episode'] = (int)$x->episode;
        return $out;
    }

    /** 폴더 안 그림 중 이름이 맞는 첫 것 — $names 는 확장자 뺀 소문자 이름 */
    private static function findImg(array $files, array $names): string {
        $map = [];
        foreach ($files as $n => $_) {
            if (!in_array(self::extOf($n), self::IMG_EXT, true)) continue;
            $map[self::lower(self::baseOf($n))] = $n;
        }
        foreach ($names as $want) if (isset($map[$want])) return $map[$want];
        return '';
    }

    private static function join(string $dir, string $name): string {
        return $dir === '' ? $name : $dir . '/' . $name;
    }

    private static function absOf(string $realRoot, string $rel): string {
        return $realRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
    }

    private static function keyOf(string $rel): string {
        return substr(sha1($rel), 0, 16);
    }

    /** 영화·홈 비디오 — 동영상 파일 하나가 항목 하나. 같은 폴더의 예고편·부가 영상 폴더는 그 영화에 붙임 */
    private function buildMovies(array $lib, string $realRoot, array $tree, bool $home): array {
        $items = [];
        foreach ($tree as $dir => $node) {
            $segs = $dir === '' ? [] : explode('/', $dir);
            $inExtra = false;
            foreach ($segs as $sg) if (self::isExtraDir($sg)) { $inExtra = true; break; }
            if ($inExtra && !$home) continue;
            $videos = [];
            foreach ($node['files'] as $n => $st) if (in_array(self::extOf($n), self::VIDEO_EXT, true)) $videos[$n] = $st;
            if (!$videos) continue;
            $mains = [];
            $extras = [];
            foreach ($videos as $n => $st) {
                if (!$home && self::isExtraFile(self::baseOf($n)) && count($videos) > 1) $extras[] = self::join($dir, $n);
                else $mains[$n] = $st;
            }
            // 폴더 안 부가 영상 폴더(extras·trailers …)
            if (!$home) {
                foreach ($node['dirs'] as $dn) {
                    if (!self::isExtraDir($dn)) continue;
                    $sub = self::join($dir, $dn);
                    foreach (($tree[$sub]['files'] ?? []) as $n => $_) if (in_array(self::extOf($n), self::VIDEO_EXT, true)) $extras[] = self::join($sub, $n);
                }
            }
            $single = count($mains) === 1;
            // ★ (2026-12-16 18:33, 632차 펜닐 요청 '두 장짜리(CD1·CD2) 작품도 공통 NFO·포스터를 읽게')
            //   재현: JavSP 등 정리 도구의 기본 출력([품번] 제목/품번-CD1.mp4·품번-CD2.mp4 + movie.nfo·poster.jpg·fanart.jpg)에서 영상이 둘이라 '한 편 폴더'가 아니어서
            //   공통 이름(movie.nfo·poster·fanart)을 안 써 포스터·배경·NFO 가 없었음 → 폴더 안 영상이 모두 같은 이름 + 디스크 표시(CD1·Disc 2·DVD1 — 제목에서 떼는 규칙과 같음)뿐이면
            //   같은 작품의 조각으로 보고 한 편 폴더처럼(공통 그림·NFO·폴더 이름 제목). 'Part 1' 은 미니시리즈 회차로 읽으므로 넣지 않음. 서로 다른 작품이 섞이면 종전대로
            $partStem = '';   // 같은 작품 디스크 조각이면 디스크 표시를 뗀 이름(품번) — '품번.nfo'·'품번-poster' 도 찾음
            if (!$single && count($mains) <= 9) {
                $stems = [];
                foreach ($mains as $n => $_) {
                    $b0 = self::lower(self::baseOf($n));
                    $b1 = (string)preg_replace(self::DISC_RE, '', $b0);   // ★ (2026-12-16 18:46, 633차 펜닐 요청 '파일명을 잘 보고 판단 — CD1·CD2 는 같은 편, part 는 시리즈일 수 있음') 디스크 표시 바로 앞이 글자면 조각이 아님(재현: 'ABCD1'·'ABCD2' 를 'AB' 의 CD1·CD2 로 봐 서로 다른 작품이 포스터를 같이 씀) — 구분자·숫자 뒤만('XYZ-555cd1'·'Movie.CD1'·'Film Disc 1')
                    if ($b1 === $b0 || trim($b1, ' ._-') === '') { $stems = null; break; }
                    $stems[$b1] = 1;
                }
                if ($stems && count($stems) === 1) { $single = true; $partStem = (string)array_key_first($stems); }
            }
            $folderName = $segs ? end($segs) : '';
            // ★ (2026-12-12 00:19, 541차) 품번 폴더 안 광고 파일 표시(nofold)는 ★ (2026-12-12 01:12, 544차 펜닐 제보·화면 '제대로 안 됨 — 상세를 새로고침해도 광고 파일(18+游戏大全…)을 바라봄') 목록을 다 만든 뒤 markNoFold 로(옛 목록을 읽을 때도 같은 규칙)
            foreach ($mains as $n => $st) {
                $base = self::baseOf($n);
                $lb = self::lower($base);
                $rel = self::join($dir, $n);
                [$title, $year, $res] = self::parseName($base);
                $t0 = $title; $title = self::showTitle($title, $base);   // ★ (2026-12-13 13:18, 578차 펜닐 요청·화면 '딱 봐서 제목 같은 것만 줄이고, 아니면 확장자만 빼고 전부 표시 — 줄인 제목으로 연결도 되는 문제')
                // 폴더 하나에 영화 하나면 폴더 이름('밤의 정원 (2021)')이 보통 더 깔끔함
                if (!$home && $single && $folderName !== '' && $dir !== (string)$lib['path']) {
                    [$ft, $fy] = self::parseName($folderName);
                    if (($fy > 0 || $year === 0) && self::dirNotTitle($ft) && preg_match('/\p{L}.*\p{L}/u', (string)$title)) $ndt = 1;   // ★ (2026-12-13 12:59, 577차 펜닐 제보·화면 '상세·목록 제목 표시가 아직도 개선 필요') 날짜·달 폴더 이름('7月'·'2006')은 제목이 아님 — 파일 이름에 글자 제목이 있으면 그것(ndt: 옛 TMDB 기록 한 번 다시)
                    elseif ($fy > 0 || $year === 0) { $title = $ft; if ($fy > 0) $year = $fy; }
                }
                $it = ['key' => self::keyOf($rel), 'path' => $rel, 'title' => $title, 'year' => $year, 'res' => $res,
                       'size' => $st[0], 'mtime' => $st[1], 'ext' => self::extOf($n)];
                if ((int)($st[2] ?? 0) > (int)$st[1]) $it['added'] = (int)$st[2];   // ★ (2026-12-15 01:55, 599차 펜닐 요청 '미디어 이어보기/새로추가/골라보기 · 음악 최근 들은 앨범/새로추가/오늘의 앨범 — 기준 날짜·개수를 라이브러리 공통 설정에서 조정' · 펜닐 결정: 공통 설정 안 [홈 화면 ›], 날짜 기준은 둘 다 고르게·기본 '들어온 날') 들어온 날(수정한 날짜보다 늦을 때만 — 없으면 화면이 수정한 날짜로)
                if (!empty($ndt)) { $it['ndt'] = 1; $ndt = 0; }   // ★ (2026-12-13 12:59, 577차 펜닐 제보·화면 '상세·목록 제목 표시가 아직도 개선 필요')
                if ($title !== $t0 && $title === trim(self::dropVidExt($base))) $it['njt'] = 1;   // ★ (2026-12-13 13:18, 578차) 파일 이름 그대로 — 그 이름으로 TMDB·AniList 를 찾지 않음(MediaNet)
                // 그림: '<이름>-poster' · '<이름>' · (폴더에 영화 하나면) poster·folder·cover·movie
                $pNames = [$lb . '-poster', $lb];
                if ($partStem !== '') $pNames = array_merge($pNames, [$partStem . '-poster', $partStem]);   // ★ (2026-12-16 18:33, 632차) 디스크 조각 공통 이름
                if ($single) $pNames = array_merge($pNames, ['poster', 'folder', 'cover', 'movie']);
                $poster = self::findImg($node['files'], $pNames);
                if ($poster !== '') $it['poster'] = self::join($dir, $poster);
                $fNames = [$lb . '-fanart', $lb . '-backdrop'];
                if ($partStem !== '') $fNames = array_merge($fNames, [$partStem . '-fanart', $partStem . '-backdrop']);   // ★ (2026-12-16 18:33, 632차)
                if ($single) $fNames = array_merge($fNames, ['fanart', 'backdrop', 'background']);
                $fan = self::findImg($node['files'], $fNames);
                if ($fan !== '') $it['fanart'] = self::join($dir, $fan);
                // nfo: '<이름>.nfo' 또는(영화 하나 폴더) movie.nfo
                $nfo = '';
                foreach ($node['files'] as $fn => $_) {
                    if (self::extOf($fn) !== 'nfo') continue;
                    $fb = self::lower(self::baseOf($fn));
                    if ($fb === $lb || ($partStem !== '' && $fb === $partStem) || ($single && $fb === 'movie')) { $nfo = $fn; if ($fb === $lb) break; }   // ★ (2026-12-16 18:33, 632차) 디스크 조각은 '품번.nfo' 도
                }
                if ($nfo !== '') {
                    $meta = self::readNfo(self::absOf($realRoot, self::join($dir, $nfo)));
                    if (!empty($meta['title'])) { $it['title'] = $meta['title']; unset($it['njt']); }   // ★ (2026-12-13 13:18, 578차) nfo 제목이 있으면 그것(njt 없음)
                    if (!empty($meta['year'])) $it['year'] = $meta['year'];
                    foreach (['genres', 'runtime', 'rating', 'mpaa'] as $k) if (isset($meta[$k])) $it[$k] = $meta[$k];
                    $it['nfo'] = self::join($dir, $nfo);
                }
                if ($single && $extras) $it['extras'] = array_slice($extras, 0, 30);
                $items[] = $it;
            }
        }
        self::markEpNum($items, [(string)$lib['path']]);   // ★ (2026-12-12 14:05, 552차 펜닐 제보·화면 '파일명이 06.ts 인데 연결이 잘못되어 있네 — TMDB 영화 06(1994)')
        self::markNoFold($items);   // ★ (2026-12-12 01:12, 544차 펜닐 제보·화면 '제대로 안 됨 — 상세를 새로고침해도 광고 파일(18+游戏大全…)을 바라봄')
        return $items;
    }
    /** ★ (2026-12-12 00:19, 541차 펜닐 제보·화면 'DVMM-228 폴더의 광고 파일(18+游戏大全(996gg.cc)….mp4)에 MetaTube 품번 정보가 붙고 진짜 파일(hhd800.com@DVMM-228.mp4)은 안 붙음')
     *  같은 폴더의 작품(영상) 가운데 제 이름에 품번이 있는 것이 있으면, 이름에 품번이 없는 작품은 폴더 이름의 품번을 쓰지 않게 표시(nofold — MediaNet::mtNum).
     *  폴더에 품번 없는 영상만 있으면(CD1·CD2) 표시 없음 = 종전처럼 폴더 품번. 표시만 하고 목록·제목·그림은 그대로
     *  ★ (2026-12-12 01:12, 544차 펜닐 제보·화면 '제대로 안 됨 — 상세를 새로고침해도 광고 파일(18+游戏大全…)을 바라봄')
     *  재현: 541·543차는 목록을 '다시 읽을 때'만 표시를 붙여, 상세 주소를 바로 열고 새로고침하거나 [전체 받기]만 누르면 옛 목록(표시 없음)을 그대로 써서 광고 파일에 품번 정보가 남았음.
     *  고침: 같은 규칙을 함수로 떼어 옛 목록을 읽을 때도 그 자리에서 붙임(다시 읽기·파일 접근 없음 — 목록 안의 경로만 봄) */
    // ★ (2026-12-12 12:22, 549차 펜닐 제보·화면 '목록은 맞게 되었는데 상세가 제대로 안 바뀜 — 앤트맨과 와스프 퀀텀매니아 · 이런 것들이 많은 듯')
    //   재현: 품번 없는 폴더(라이브러리 맨 위 등)에 품번 있는 파일(ABP-200.mp4)과 일반 영화(앤트맨….mp4)가 함께 있으면 일반 영화에도 nofold 가 붙어
    //   TMDB+MetaTube 라이브러리 상세가 TMDB 를 건너뜀(파일 이름) — 목록은 예전에 받아 둔 TMDB 를 그대로 입혀 목록·상세가 달랐음(TMDB 요청 0번).
    //   고침: 폴더 이름 자체에 품번이 있을 때만(그 폴더 품번을 쓸 수 있는 곳 — 541차 뜻 그대로). 붙이기 전에 옛 표시를 모두 지움(잘못 붙은 것도 이 자리에서 바로잡힘)
    private static function markNoFold(array &$items): void {
        if (!class_exists('MediaNet')) return;
        $byDir = [];
        foreach ($items as $i => $it) if (is_array($it) && empty($it['is_series']) && isset($it['path'])) { unset($items[$i]['nofold']); $byDir[self::parentOf((string)$it['path'])][] = $i; }
        foreach ($byDir as $dir => $idx) {
            if (count($idx) < 2) continue;
            if ((string)$dir === '' || \MediaNet::avNumber(basename(str_replace('\\', '/', (string)$dir))) === '') continue;   // ★ 549차: 폴더 이름에 품번이 없으면 표시 없음
            $own = [];
            foreach ($idx as $i) $own[$i] = \MediaNet::avNumber(self::baseOf(basename((string)$items[$i]['path']))) !== '';
            if (!in_array(true, $own, true)) continue;
            foreach ($own as $i => $has) { if ($has) unset($items[$i]['nofold']); else $items[$i]['nofold'] = 1; }
        }
    }
    /** ★ (2026-12-12 14:05, 552차 펜닐 제보·화면 '파일명이 06.ts 인데 연결이 잘못되어 있네 — TMDB 영화 06(1994)')
     *  폴더 안 영상이 모두 숫자 이름(01.ts·06.ts …)이고 2개 이상이면 그 폴더 작품의 회차 — 'epn' 표시(MediaNet 이 폴더 이름으로 TV 를 찾음).
     *  라이브러리 맨 위 폴더는 빼고, 숫자 이름 영화(300.mkv·21.mkv)와 섞인 폴더도 빼고(모두 숫자일 때만), 4자리(1917)는 회차로 안 봄 */
    private static function markEpNum(array &$items, array $roots): void {
        $byDir = [];
        foreach ($items as $i => $it) if (is_array($it) && empty($it['is_series']) && isset($it['path'])) { unset($items[$i]['epn'], $items[$i]['epp'], $items[$i]['ept'], $items[$i]['epo']); $byDir[self::parentOf((string)$it['path'])][] = $i; }
        foreach ($byDir as $dir => $idx) {
            if (count($idx) >= 3) self::markPartEp($items, $idx);   // ★ (2026-12-12 21:51, 559차) 라이브러리 맨 위 폴더도(같은 이름 + Part 1·2·3 … 은 회차)
            if (count($idx) >= 2) self::markTplEp($items, $idx);   // ★ (2026-12-12 22:42, 561차) 같은 폴더에서 숫자 하나만 다른 이름들
            if (count($idx) < 2 || (string)$dir === '' || in_array((string)$dir, $roots, true)) continue;
            $all = true;
            foreach ($idx as $i) if (!preg_match('/^\d{1,3}$/', trim(self::baseOf(basename((string)$items[$i]['path']))))) { $all = false; break; }
            if ($all) foreach ($idx as $i) $items[$i]['epn'] = 1;
        }
    }
    /** ★ (2026-12-12 21:51, 559차 펜닐 제보·화면 'Band.of.Brothers.2001.Part.1.Currahee.1080p… 가 TMDB 영화 The Best of Ringo Starr & His All-Starr Band So Far…(2001)로 연결')
     *  한 폴더의 영상 3개 이상이 모두 '같은 이름 + Part N(번호가 모두 다름)'이면 미니시리즈 회차 — epp(회차 번호) 표시(MediaNet 이 TV 로 찾음).
     *  'Dune Part One'·'해리 포터 … Part 1' 처럼 한두 편은 영화로 그대로(3개 미만), 이름이 다르거나 번호가 겹치면 표시 없음 */
    private static function partEpOf(string $base): ?array {
        if (!preg_match('/^(.*?)[ ._-]+part[ ._-]?(\d{1,2})(?![0-9])/i', $base, $m) || trim($m[1], ' ._-') === '') return null;
        return [self::lower((string)preg_replace('/[^\p{L}\p{N}]+/u', '', $m[1])), (int)$m[2]];
    }
    private static function markPartEp(array &$items, array $idx): void {
        $pre = null; $nums = [];
        foreach ($idx as $i) {
            $p = self::partEpOf(self::baseOf(basename((string)$items[$i]['path'])));
            if ($p === null || $p[1] <= 0 || ($pre !== null && $p[0] !== $pre) || isset($nums[$p[1]])) return;
            $pre = $p[0]; $nums[$p[1]] = $i;
        }
        foreach ($nums as $n => $i) $items[$i]['epp'] = $n;
    }
    /** ★ (2026-12-12 22:42, 561차 펜닐 제보·화면 '영화는 묶이는데 애니 쪽은 안 됨 — 묶는 룰을 알아서 개선(계속 찍어 줄 수 없음)' — '개가 되었더니 좋아하는 사람이 날 주웠다.-1 UC화-자막 Linkkf' ·
     *  '시크릿 미션 잠입수사관은 절대 지지 않아! 😝 1 - 방영중 - Linkkf …' 처럼 회차 표기(S01E01·Episode·- 01·N화)가 없는 이름)
     *  같은 폴더의 영상 2개 이상이 숫자 하나만 다르고 나머지가 같으면 그 숫자가 회차 — ept(회차 번호)·epo(이름에서 숫자 앞까지 길이, 시리즈 이름에 씀).
     *  숫자는 회차처럼 보일 때만: 0 으로 시작하는 2자리 이상('01')이거나, 바로 앞이 '-'('.-1')이거나, 바로 뒤가 '-'('1 - 방영중')·'화·회·話·集'('1화'·'1 UC화').
     *  그래서 '해리포터 1·2·3'·'존 윅 2·3·4' 같은 영화 이어 보기 이름은 그대로(영화), 연도(1900~2099)·5자리 이상·숫자 앞에 글자가 없는 이름도 빼고, 번호가 겹치면 표시 없음 */
    private static function markTplEp(array &$items, array $idx): void {
        $tpl = []; $loose = []; $pad = []; $brk = [];   // ★ (2026-12-19 10:25, 674차) $loose: 회차처럼 안 보이는 2~3자리 번호 · $pad: 0으로 시작하는 번호의 자릿수
        foreach ($idx as $i) {
            $b = self::baseOf(basename((string)$items[$i]['path']));
            if (!preg_match_all('/\d+/', $b, $mm, PREG_OFFSET_CAPTURE)) continue;
            foreach ($mm[0] as [$num, $off]) {
                $len = strlen($num);
                $n = (int)$num;
                if ($len > 4 || $n <= 0 || ($len === 4 && $n >= 1900 && $n <= 2099)) continue;
                $pre = substr($b, 0, $off); $post = substr($b, $off + $len);
                if (!preg_match('/\p{L}/u', $pre)) continue;
                if ($len >= 3 && preg_match('/^\s*(?:\d{3})?[A-Z]{2,6}-$/', $pre)) continue;   // ★ (2026-12-12 23:33, 562차 시험 재현 — AV 라이브러리의 ABC-001 … ABC-018 이 'ABC 1화…18화' 한 묶음이 됨) 품번 꼴(대문자 2~6자-숫자 3자리 이상)은 회차가 아님
                $postK = (string)preg_replace('/^\s*(?:end|fin|final|完結|完|終|최종[화회])(?=$|[\s._\-\[\(])/iu', '', $post);   // ★ (2026-12-19 10:40, 675차) 마지막 화 꼬리('Title 12 END'·'… 完'·'… 최종화') — 같은 꼴 비교에서만 뗌(재현: 12화만 따로)
                $tk = self::lower($pre) . "\0#\0" . self::lower($postK);
                if ($len <= 3 && $num[0] !== '0' && preg_match('/^\s*[\[【]/u', $b)) $brk[$tk][$i] = [$n, $off];   // ★ (2026-12-19 10:40, 675차) '[그룹] 제목 1 (BDRip …)' — 0 없는 번호(아래에서 3개 이상 촘촘할 때만)
                if (!(($len >= 2 && $num[0] === '0') || preg_match('/-\s*$/u', $pre) || preg_match('/(?:^|\s)[#＃]\s*$/u', $pre) /* ★ (2026-12-13 01:59, 568차) '#1'·'＃2' */ || preg_match('/^\s*-/u', $post) || preg_match('/^\s*(?:uc\s*)?[화회話集]/iu', $post))) {
                    if ($len === 2 || $len === 3) $loose[$tk][$i] = [$n, $off, $len];   // ★ (2026-12-19 10:25, 674차 펜닐 제보·화면 '종말의 하렘 1~9화만 묶이고 10화부터 따로') 0 없는 같은 자릿수 번호('10'·'11') — 아래에서 같은 꼴의 0으로 시작하는 번호('01'~'09')가 둘 이상일 때만 회차로
                    continue;
                }
                if ($len >= 2 && $num[0] === '0') $pad[$tk][$i] = $len;
                $tpl[$tk][$i] = [$n, $off];
            }
        }
        // ★ (2026-12-19 10:25, 674차 펜닐 제보·화면 '[ReinForce] Shuumatsu no Harem 01 (BDRip …) — 01~09 만 묶이고 10·11·12 는 따로') 재현: '01'~'09' 는 0으로 시작해 회차, '10'~'12' 는
        //   앞뒤가 빈칸이라 회차 아님 → 1~9화만 한 묶음. 같은 꼴(앞뒤 글자 같음)에 0으로 시작하는 번호가 둘 이상이면, 그 자릿수와 같은 0 없는 번호도 같은 시리즈 회차.
        //   '해리포터 1·2·3'·'존 윅 2·3·4' 처럼 0으로 시작하는 번호가 없는 이름은 종전대로(영화)
        foreach ($loose as $tk => $m) {
            if (!isset($pad[$tk]) || count($pad[$tk]) < 2) continue;
            $pl = array_unique(array_values($pad[$tk]));
            if (count($pl) !== 1) continue;
            foreach ($m as $i => [$n, $off, $len]) if ($len === $pl[0] && !isset($tpl[$tk][$i])) $tpl[$tk][$i] = [$n, $off];
        }
        // ★ (2026-12-19 10:40, 675차 펜닐 요청 '이미지 말고도 다른 파일들도 그럴 수 있을 것 같아 — 다 개선') 재현: '[ReinForce] Title 1 (BDRip …)'~'12' 처럼 0 없는 번호만 있는 애니 릴리스 이름은 12화가 모두 따로.
        //   '[그룹]'으로 시작하는 이름(애니 릴리스 꼴 — '해리포터 1·2·3'·'존 윅 2·3·4' 같은 영화 이름에는 보통 없음)이고 같은 꼴에 번호가 3개 이상·겹치지 않고·촘촘할 때(번호 범위 ≤ 개수×2)만 회차
        foreach ($brk as $tk => $m) {
            $ns = array_column($m, 0);
            if (count($m) < 3 || count(array_unique($ns)) !== count($m) || (max($ns) - min($ns) + 1) > count($m) * 2) continue;
            foreach ($m as $i => [$n, $off]) if (!isset($tpl[$tk][$i])) $tpl[$tk][$i] = [$n, $off];
        }
        // ★ (2026-12-13 01:59, 568차 성인 애니 OVA 흔한 이름 '… 前編'·'… 後編'(중편 '中編') — 같은 폴더에 같은 이름의 前編·後編이 둘 다 있을 때만 회차 1·2(중편이 있으면 1·2·3). 한 편만 있으면(실사 영화 '… 前編' 등) 그대로
        foreach ($idx as $i) {
            $b = self::baseOf(basename((string)$items[$i]['path']));
            if (!preg_match('/(前|中|後)編/u', $b, $mm, PREG_OFFSET_CAPTURE)) continue;
            $pre = substr($b, 0, $mm[0][1]); $post = substr($b, $mm[0][1] + strlen($mm[0][0]));
            if (!preg_match('/\p{L}/u', $pre)) continue;
            $tpl['編' . self::lower($pre) . "\0#\0" . self::lower($post)][$i] = [$mm[1][0], $mm[0][1]];
        }
        foreach ($tpl as $tk => $m) {
            if (strncmp((string)$tk, '編', 3) === 0) {
                $ks = array_column($m, 0);
                if (count($m) < 2 || count(array_unique($ks)) !== count($m) || !in_array('前', $ks, true) || !in_array('後', $ks, true)) continue;
                $hasMid = in_array('中', $ks, true);
                foreach ($m as $i => [$w, $off]) if (!isset($items[$i]['ept'])) { $items[$i]['ept'] = $w === '前' ? 1 : ($w === '中' ? 2 : ($hasMid ? 3 : 2)); $items[$i]['epo'] = $off; }
                continue;
            }
            if (count($m) < 2 || count(array_unique(array_column($m, 0))) !== count($m)) continue;
            foreach ($m as $i => [$n, $off]) if (!isset($items[$i]['ept'])) { $items[$i]['ept'] = $n; $items[$i]['epo'] = $off; }
        }
    }
    /** ★ (2026-12-12 01:12, 544차 펜닐 제보·화면 '제대로 안 됨 — 상세를 새로고침해도 광고 파일(18+游戏大全…)을 바라봄') 옛 영화 목록(판 mvv 가 없거나 낮음)을 쓸 때 그 자리에서 표시를 붙임 */
    private function withVer(array $lib, array $c): array {
        if (in_array((string)($lib['type'] ?? ''), ['movie', 'home'], true) && (int)($c['mvv'] ?? 0) < 3 && isset($c['items']) && is_array($c['items'])) self::markNoFold($c['items']);   // ★ (2026-12-12 12:22, 549차 펜닐 제보·화면 '목록은 맞게 되었는데 상세가 제대로 안 바뀜 — 앤트맨과 와스프 퀀텀매니아 · 이런 것들이 많은 듯') 판 2(549차 전) 목록도 그 자리에서 다시 판정
        if (in_array((string)($lib['type'] ?? ''), ['movie', 'home'], true) && (int)($c['mvv'] ?? 0) < 9 && isset($c['items']) && is_array($c['items'])) { if ((int)($c['mvv'] ?? 0) < 9) foreach ($c['items'] as &$tdy) if (isset($tdy['title']) && is_string($tdy['title']) && empty($tdy['is_series'])) $tdy['title'] = self::tidyTitle($tdy['title']); unset($tdy); self::markEpNum($c['items'], self::libFolders($lib)); }   /* ★ (2026-12-13 10:33, 571차) 판 9: 옛 목록 제목도 한 번 다듬음('( ) 姦獄 …' → '姦獄 …') */   // ★ (2026-12-12 14:05, 552차 펜닐 제보·화면 '파일명이 06.ts 인데 연결이 잘못되어 있네 — TMDB 영화 06(1994)') 옛 목록(판 3 이하)도 그 자리에서
        if (in_array((string)($lib['type'] ?? ''), ['movie', 'home'], true) && (int)($c['mvv'] ?? 0) >= 9 && (int)($c['mvv'] ?? 0) < 12 /* ★ (2026-12-19 10:40, 675차) 판 11 도 */ && isset($c['items']) && is_array($c['items'])) self::markEpNum($c['items'], self::libFolders($lib));   // ★ (2026-12-19 10:28, 674차) 판 9·10 옛 목록도 다시 읽는 동안 그 자리에서 회차 판정(10화 이후)
        return $c;
    }

    // ===== ★ (2026-12-06 17:10, 413차 펜닐 요청) 음악 — 앨범 단위 =====
    /** 'CD1' · 'Disc 2' · '디스크 3' 같은 폴더 이름이면 디스크 번호, 아니면 0 */
    private static function discDir(string $name): int {
        return preg_match('/^(?:cd|disc|disk|디스크)\s*[-_.]?\s*(\d{1,2})$/iu', trim($name), $m) ? (int)$m[1] : 0;
    }

    /** 파일 이름에서 곡 제목 — 앞의 '01 - ' · '01. ' · '1-02 ' 같은 번호를 뗌 */
    private static function trackTitle(string $base): array {
        if (preg_match('/^\s*(?:(\d{1,2})[-.](\d{1,3})|(\d{1,3}))\s*(?:[-._)]\s*|\s+)(.+)$/u', $base, $m) && trim($m[4]) !== '') {
            return [trim($m[4]), $m[3] !== '' ? (int)$m[3] : (int)$m[2], $m[1] !== '' ? (int)$m[1] : 0];
        }
        return [$base, 0, 0];
    }

    private static function most(array $vals): string {
        $c = [];
        foreach ($vals as $v) { $v = (string)$v; if ($v !== '') $c[$v] = ($c[$v] ?? 0) + 1; }
        if (!$c) return '';
        arsort($c);
        return (string)array_key_first($c);
    }

    /**
     * 음악 — 폴더 하나(그 안의 CD1·CD2 폴더 포함)의 같은 앨범 태그끼리가 앨범 하나.
     *   정보: 태그(AudioTags) 먼저, 없으면 폴더(가수/앨범/곡)·파일 이름. 표지: cover·folder·front·albumart 그림(없으면 화면이 MP3 안 그림·자리표시)
     *   태그는 data/media_cache/tags_<번호>.json 에 [크기, 수정 시각, 태그]로 남겨 바뀐 파일만 다시 읽음, 한 번에 TAG_SECONDS 까지
     */
    private function buildMusic(array $lib, string $realRoot, array $tree, array &$stat): array {
        $libRoot = (string)$lib['path'];
        $this->tagUsed = true;   // ★ (2026-12-07 17:57, 430차 펜닐 요청) 태그 캐시는 scan() 이 한 번 읽고 한 번 씀(폴더 여러 개)
        $cache = $this->tagIn;
        $newCache = [];
        $t0 = $this->tagT0 ?: microtime(true);
        $pending = 0;
        $read = 0;
        $groups = [];   // 앨범 폴더 => [앨범 열쇠 => [트랙…]]
        $pendBy = []; $gkBy = [];   // ★ (2026-12-06 18:41, 417차 재검토) 앨범 폴더별 — 태그 못 읽은 곡 · 읽은 곡의 앨범 열쇠
        foreach ($tree as $dir => $node) {
            $audio = [];
            foreach ($node['files'] as $n => $st) if (in_array(self::extOf($n), self::AUDIO_EXT, true)) $audio[$n] = $st;
            if (!$audio) continue;
            $segs = $dir === '' ? [] : explode('/', $dir);
            $leaf = $segs ? end($segs) : '';
            $discFromDir = ($dir !== $libRoot && $leaf !== '') ? self::discDir($leaf) : 0;
            $albumDir = $discFromDir > 0 ? self::parentOf($dir) : $dir;
            if ($discFromDir > 0 && strlen($albumDir) < strlen($libRoot)) { $albumDir = $dir; $discFromDir = 0; }
            $lrcs = [];
            foreach ($node['files'] as $n => $_) if (in_array(self::extOf($n), ['lrc', 'txt'], true)) $lrcs[self::lower(self::baseOf($n))] = 1;   // ★ (2026-12-07 22:19, 431차 펜닐 제보) 같은 이름 .txt 도 가사(재생 화면 getAudioLyrics 와 같게)
            foreach ($audio as $n => $st) {
                $rel = self::join($dir, $n);
                $isPend = false;
                $c = $cache[$rel] ?? null;
                // ★ (2026-12-07 22:19, 431차 펜닐 제보) 넷째 칸 1 = 가사 있음('lyr')까지 본 태그. 그 전 캐시는 옛 태그를 그대로 보여 주면서 남는 시간에 다시 읽음(다 읽을 때까지 뒤에서 이어 읽기)
                $cOk = is_array($c) && (int)($c[0] ?? -1) === (int)$st[0] && (int)($c[1] ?? -1) === (int)$st[1] && is_array($c[2] ?? null);
                if ($cOk && (!empty($c[3]) || (microtime(true) - $t0) >= self::TAG_SECONDS)) {
                    $tags = $c[2];
                    $newCache[$rel] = $c;
                    if (empty($c[3])) $pending++;
                } elseif ((microtime(true) - $t0) < self::TAG_SECONDS) {
                    $tR = microtime(true);   // ★ (2026-12-07 23:03, 436차 펜닐 요청)
                    $tags = class_exists('AudioTags') ? AudioTags::read(self::absOf($realRoot, $rel), self::extOf($n)) : [];
                    $this->dbg['tagSec'] += microtime(true) - $tR;
                    $newCache[$rel] = [(int)$st[0], (int)$st[1], $tags, 1];
                    $read++;
                } else {
                    $tags = [];
                    $pending++;
                    $isPend = true;
                }
                if (self::logOn()) { $fe = self::extOf($n); $this->dbg['mf'][$albumDir]['ext'][$fe] = ($this->dbg['mf'][$albumDir]['ext'][$fe] ?? 0) + 1; if ($isPend) $this->dbg['mf'][$albumDir]['pend'] = ($this->dbg['mf'][$albumDir]['pend'] ?? 0) + 1; elseif (!$tags) $this->dbg['mf'][$albumDir]['notag'] = ($this->dbg['mf'][$albumDir]['notag'] ?? 0) + 1; }   // ★ (2026-12-07 23:17, 438차 펜닐 요청) 앨범 폴더별 기록
                [$ft, $fno, $fdisc] = self::trackTitle(self::baseOf($n));
                $tr = ['path' => $rel, 'title' => (string)($tags['title'] ?? '') !== '' ? (string)$tags['title'] : $ft,
                       'artist' => (string)($tags['artist'] ?? ''), 'no' => (int)($tags['track'] ?? $fno), 'disc' => (int)($tags['disc'] ?? ($discFromDir ?: $fdisc)),
                       'size' => (int)$st[0], 'mtime' => (int)$st[1], 'ext' => self::extOf($n), '_ad' => max((int)$st[1], (int)($st[2] ?? 0))];   // ★ (2026-12-15 01:55, 599차 펜닐 요청 '미디어 이어보기/새로추가/골라보기 · 음악 최근 들은 앨범/새로추가/오늘의 앨범 — 기준 날짜·개수를 라이브러리 공통 설정에서 조정' · 펜닐 결정: 공통 설정 안 [홈 화면 ›], 날짜 기준은 둘 다 고르게·기본 '들어온 날') _ad: 앨범 '들어온 날' 셈용(저장 안 함)
                if (isset($lrcs[self::lower(self::baseOf($n))]) || !empty($tags['lyr'])) $tr['lrc'] = 1;   // ★ (2026-12-07 22:19, 431차 펜닐 제보) 파일 안 가사도
                $tr['_album'] = (string)($tags['album'] ?? '');
                $tr['_aa'] = (string)($tags['albumartist'] ?? '');
                $tr['_year'] = (int)($tags['year'] ?? 0);
                $tr['_genre'] = (string)($tags['genre'] ?? '');
                $gk = self::lower($tr['_album']);
                if ($isPend) { $pendBy[$albumDir][] = $tr; continue; }   // ★ (2026-12-06 18:41, 417차 재검토) 태그를 아직 못 읽은 곡은 아래에서
                $gkBy[$albumDir][] = $gk;
                $groups[$albumDir][$gk][] = $tr;
            }
        }
        // ★ (2026-12-06 18:41, 417차 재검토) 태그를 나눠 읽는 동안(큰 라이브러리 처음 몇 분) 한 앨범 폴더의 곡이 '읽은 곡 = 태그 앨범'·'아직 = 폴더 이름 앨범' 둘로 갈라져 보였음
        //   (재현: 일부 곡만 태그를 읽은 상태 — '도시의 밤' 1곡 + 3곡, '봄비 일기' 1곡 + 1곡, '여름 모음' 2곡 + '모음집' 1곡). 못 읽은 곡은 그 앨범 폴더(CD1·CD2 포함)에서
        //   이미 읽은 곡들의 앨범으로 — 다 읽은 뒤 결과는 종전과 같음
        foreach ($pendBy as $albumDir => $trs) { $pg = self::most($gkBy[$albumDir] ?? []); foreach ($trs as $tr) $groups[$albumDir][$pg][] = $tr; }
        // 태그 캐시 — 지금 있는 파일 것만 남김(지운 파일은 빠짐), 다 못 읽었으면 다음에 이어서
        foreach ($newCache as $k => $v) $this->tagNew[$k] = $v;   // ★ (2026-12-07 17:57, 430차 펜닐 요청) 쓰기는 scan() 끝에서 한 번
        $this->tagReadN += $read;
        $this->tagPendN += $pending;
        $items = [];
        foreach ($groups as $albumDir => $byAlbum) {
            $node = $tree[$albumDir] ?? ['files' => [], 'dirs' => []];
            $segs = $albumDir === '' ? [] : explode('/', $albumDir);
            $folder = $segs ? end($segs) : '';
            $relDepth = $albumDir === $libRoot ? 0 : count($segs) - ($libRoot === '' ? 0 : count(explode('/', $libRoot)));
            $parentName = ($relDepth >= 2 && count($segs) >= 2) ? $segs[count($segs) - 2] : '';
            // 그림·다른 파일은 앨범 폴더 + 그 안 디스크 폴더에서
            $files = [];
            foreach ($node['files'] as $n => $st) $files[$n] = [$albumDir, $st];
            foreach ($node['dirs'] as $dn) if (self::discDir($dn) > 0) foreach (($tree[self::join($albumDir, $dn)]['files'] ?? []) as $n => $st) if (!isset($files[$n])) $files[$n] = [self::join($albumDir, $dn), $st];
            // ★ (2026-12-07 23:24, 439차 펜닐 결정) 모음 폴더 — 한 폴더 곡의 앨범 태그가 3가지 이상이면(TOP100·차트·모음집·낱곡) 폴더 하나를 앨범 하나로(이름은 폴더 이름, 순서·번호는 파일 이름).
            //   종전엔 태그마다 나눠 '500개 테스트' 곡 500개가 앨범 342개로 쪼개져 곡이 빠진 듯 보였음(펜닐 로그: 멜론·벅스 TOP100 곡 100 → 앨범 77~91). 태그 1~2가지인 앨범 폴더는 종전 그대로
            $folderAlbum = (string)$this->libSetting($lib, 'group') !== 'tag' && count($byAlbum) >= 3;   // ★ (2026-12-08 07:56, 458차) 라이브러리마다 → 음악 화면 공통 설정   // ★ (2026-12-08 00:04, 448차 펜닐 요청) '곡 태그의 앨범 이름별'을 고른 라이브러리는 종전(439차 전)대로
            if ($folderAlbum) {
                $all = [];
                foreach ($byAlbum as $trs) foreach ($trs as $t) { [, $fno] = self::trackTitle(self::baseOf(basename((string)$t['path']))); $t['no'] = (int)$fno; $t['disc'] = 0; $all[] = $t; }
                $byAlbum = ['' => $all];
            }
            $many = count($byAlbum) > 1;
            foreach ($byAlbum as $gk => $tracks) {
                if ($folderAlbum) usort($tracks, function ($a, $b) { return strnatcasecmp((string)$a['path'], (string)$b['path']); });   // ★ (2026-12-07 23:24, 439차 펜닐 결정) 파일 이름 순(순위 번호)
                else usort($tracks, function ($a, $b) { return [$a['disc'], $a['no'] ?: 9999, $a['path']] <=> [$b['disc'], $b['no'] ?: 9999, $b['path']]; });
                $albumTag = $folderAlbum ? '' : self::most(array_column($tracks, '_album'));   // ★ (2026-12-07 23:24, 439차 펜닐 결정) 모음 폴더는 태그 앨범 이름을 쓰지 않음
                [$ftitle, $fyear] = self::parseName($folder !== '' ? $folder : (string)$lib['name']);
                if ($fyear === 0 && preg_match('/[\[(]((?:19|20)\d\d)[\])]/', $folder, $ym)) $fyear = (int)$ym[1];   // 음악 폴더는 '앨범 [2019]' 도 흔함(동영상 규칙은 [ ] 를 버림)
                $title = $albumTag !== '' ? $albumTag : ($folder !== '' ? ($folderAlbum ? $folder : $ftitle) : (string)$lib['name']);   // ★ (2026-12-07 23:24, 439차 펜닐 결정) 모음 폴더는 폴더 이름 그대로
                $aa = self::most(array_column($tracks, '_aa'));
                if ($folderAlbum && count(array_unique(array_filter(array_column($tracks, '_aa'), 'strlen'))) > 1) $aa = '';   // ★ (2026-12-07 23:24, 439차 펜닐 결정) 앨범 가수가 여럿이면 곡 가수로 판단(여러 아티스트)
                $artists = array_values(array_unique(array_filter(array_column($tracks, 'artist'), 'strlen')));
                $various = false;
                if ($aa !== '') $artist = $aa;
                elseif (count($artists) === 1) $artist = $artists[0];
                elseif (count($artists) > 1) { $artist = self::most(array_column($tracks, 'artist')); $various = count($artists) > 2; }
                else $artist = $parentName;
                $years = array_filter(array_column($tracks, '_year'));
                $year = $years ? max($years) : $fyear;
                $genre = self::most(array_column($tracks, '_genre'));
                $size = 0; $mtime = 0; $added = 0;
                foreach ($tracks as &$tr) {
                    $size += $tr['size']; $mtime = max($mtime, $tr['mtime']); $added = max($added, (int)($tr['_ad'] ?? 0)); unset($tr['_ad']);   // ★ (2026-12-15 01:55, 599차 펜닐 요청 '미디어 이어보기/새로추가/골라보기 · 음악 최근 들은 앨범/새로추가/오늘의 앨범 — 기준 날짜·개수를 라이브러리 공통 설정에서 조정' · 펜닐 결정: 공통 설정 안 [홈 화면 ›], 날짜 기준은 둘 다 고르게·기본 '들어온 날')
                    if ($tr['artist'] === '') $tr['artist'] = $artist;
                    // ★ (2026-12-08 14:28, 472차 펜닐 요청) 곡마다 태그(앨범·연도·장르)를 남김 — 재생 중인 곡 정보(모음 폴더는 곡마다 다른 앨범). 비어 있으면 넣지 않음(캐시 크기)
                    //   ★ (2026-12-08 14:48, 476차 재검토) 앨범 값과 다를 때만 남김(없으면 화면이 앨범 값을 씀) — 472차는 늘 남겨 보통 앨범에서 같은 값이 곡마다 겹쳤음(재현: 태그 있는 라이브러리 캐시 +10%, 23곡 중 19곡이 앨범 이름과 같음)
                    if ($tr['_album'] !== $title) $tr['al'] = $tr['_album'];
                    if ((int)$tr['_year'] !== (int)$year) $tr['yr'] = (int)$tr['_year'];
                    if ($tr['_genre'] !== $genre) $tr['gn'] = $tr['_genre'];
                    unset($tr['_album'], $tr['_aa'], $tr['_year'], $tr['_genre']);
                }
                unset($tr);
                $it = ['key' => self::keyOf('music|' . $albumDir . '|' . $gk), 'kind' => 'album', 'path' => $albumDir, 'title' => $title, 'artist' => $artist,
                       'year' => (int)$year, 'genre' => $genre, 'size' => $size, 'mtime' => $mtime, 'tracks' => $tracks, 'first' => $tracks[0]['path']];
                if ($added > $mtime) $it['added'] = $added;   // ★ (2026-12-15 01:55, 599차 펜닐 요청 '미디어 이어보기/새로추가/골라보기 · 음악 최근 들은 앨범/새로추가/오늘의 앨범 — 기준 날짜·개수를 라이브러리 공통 설정에서 조정' · 펜닐 결정: 공통 설정 안 [홈 화면 ›], 날짜 기준은 둘 다 고르게·기본 '들어온 날') 앨범 들어온 날 = 곡 중 가장 늦은 것
                if ($various) $it['various'] = 1;
                if (self::logOn()) { $this->dbg['mf'][$albumDir]['al'][] = $title . '(' . count($tracks) . '곡)'; }   // ★ (2026-12-07 23:17, 438차 펜닐 요청)
                if ($albumTag !== '') $it['src_tag'] = 1;
                // 표지: 앨범 이름 그림 → cover·folder·front·albumart
                $imgs = [];
                foreach ($files as $n => [$d, $_]) if (in_array(self::extOf($n), self::IMG_EXT, true)) $imgs[$n] = $d;
                $cover = self::findImg(array_fill_keys(array_keys($imgs), 1), array_merge($many ? [self::lower($title)] : [], ['cover', 'folder', 'front', 'albumart', 'albumartlarge', 'album', 'albumartsmall', self::lower($title)]));
                if ($cover === '' && !$many && count($imgs) === 1) $cover = (string)array_key_first($imgs);
                if ($cover !== '') $it['cover'] = self::join($imgs[$cover], $cover);
                // ★ (2026-12-11 15:01, 529차 펜닐 요청 '음악에서도 상세에 미디어처럼 배경이 있었으면') 가로 배경 그림 — 앨범 폴더(디스크 폴더 포함)의 fanart·backdrop·background(Kodi 와 같은 이름),
                //   없으면 화면이 앨범 그림을 흐리게 깔음. afanart: 가수 폴더(앨범 폴더의 바로 위, 라이브러리 안쪽일 때만)의 같은 이름 — 가수 화면 배경·앨범에 배경이 없을 때
                $fan = self::findImg(array_fill_keys(array_keys($imgs), 1), ['fanart', 'backdrop', 'background']);
                if ($fan !== '') $it['fanart'] = self::join($imgs[$fan], $fan);
                if ($relDepth >= 2) {
                    $pDir = implode('/', array_slice($segs, 0, -1));
                    $af = self::findImg($tree[$pDir]['files'] ?? [], ['fanart', 'backdrop', 'background']);
                    if ($af !== '') $it['afanart'] = self::join($pDir, $af);
                }
                if (!$many) {
                    $ex = [];
                    foreach ($files as $n => [$d, $st]) {
                        $e = self::extOf($n);
                        if (in_array($e, self::AUDIO_EXT, true) || $e === 'lrc') continue;
                        $ex[] = ['path' => self::join($d, $n), 'size' => (int)$st[0]];
                        if (count($ex) >= 30) break;
                    }
                    if ($ex) $it['extras'] = $ex;
                }
                $items[] = $it;
            }
        }
        if (self::logOn() && !empty($this->dbg['mf'])) {   // ★ (2026-12-07 23:17, 438차 펜닐 요청) 앨범 폴더마다 한 줄(한 번에 3000줄까지): 곡 수(형식별) · 앨범으로 나뉜 수와 예 · 태그 없음·못 읽음 · 그림·가사 파일
            ksort($this->dbg['mf']);
            $ln = 0;
            foreach ($this->dbg['mf'] as $ad => $m) {
                if (++$ln > 3000) { self::mlog('lib' . (int)$lib['id'] . '   (앨범 폴더 기록은 3000줄까지 — 나머지 ' . (count($this->dbg['mf']) - 3000) . '개 생략)'); break; }
                $node = $tree[$ad] ?? ['files' => []];
                $img = 0; $lr = 0;
                foreach ($node['files'] as $fn => $_) { $e = self::extOf($fn); if (in_array($e, self::IMG_EXT, true)) $img++; elseif ($e === 'lrc' || $e === 'txt') $lr++; }
                $ext = $m['ext'] ?? []; arsort($ext);
                $al = $m['al'] ?? [];
                $tot = array_sum($ext);
                self::mlog('lib' . (int)$lib['id'] . '   앨범 폴더 ' . ($ad === '' ? '/' : $ad) . ': 곡 ' . $tot . '개(' . implode(' ', array_map(function ($k, $v) { return $k . ' ' . $v; }, array_keys($ext), $ext)) . ')'
                    . ' → 앨범 ' . count($al) . '개' . (count($al) > 1 ? ' 예) ' . implode(' | ', array_slice($al, 0, 3)) : '')
                    . (!empty($m['notag']) ? ', 태그 없음 ' . $m['notag'] . '곡' : '') . (!empty($m['pend']) ? ', 태그 아직 못 읽음 ' . $m['pend'] . '곡' : '')
                    . ', 그림 ' . $img . '·가사 ' . $lr);
            }
            $this->dbg['mf'] = [];
        }
        return $items;
    }

    /**
     * ★ (2026-12-07 09:23, 429차 펜닐 요청) 사진 — 그림 파일 하나가 항목 하나(앨범 = 그 파일이 있는 폴더, 화면에서 묶음).
     *   찍은 날(EXIF DateTimeOriginal, 없으면 화면이 수정 시각)과 가로·세로(돌림 정보 반영)를 읽어 data/media_cache/tags_<번호>.json 에
     *   [크기, 수정 시각, [찍은 날, 가로, 세로]]로 남김(음악 태그와 같은 칸·같은 방식) — 바뀐 파일만 다시 읽고, 한 번에 TAG_SECONDS 까지(남으면 다음 읽기 때 이어서)
     */
    private function buildPhotos(array $lib, string $realRoot, array $tree, array &$stat): array {
        $this->tagUsed = true;   // ★ (2026-12-07 17:57, 430차 펜닐 요청) 태그 캐시는 scan() 이 한 번 읽고 한 번 씀(폴더 여러 개)
        $cache = $this->tagIn;
        $newCache = [];
        $t0 = $this->tagT0 ?: microtime(true);
        $pending = 0;
        $read = 0;
        $items = [];
        foreach ($tree as $dir => $node) {
            foreach ($node['files'] as $n => $st) {
                $ext = self::extOf($n);
                if (!in_array($ext, self::PHOTO_EXT, true)) continue;
                $rel = self::join($dir, $n);
                $c = $cache[$rel] ?? null;
                $meta = null;
                if (is_array($c) && (int)($c[0] ?? -1) === (int)$st[0] && (int)($c[1] ?? -1) === (int)$st[1] && is_array($c[2] ?? null)) {
                    $meta = $c[2];
                    $newCache[$rel] = $c;
                } elseif ((microtime(true) - $t0) < self::TAG_SECONDS) {
                    $tR = microtime(true);   // ★ (2026-12-07 23:03, 436차 펜닐 요청)
                    $meta = self::photoMeta(self::absOf($realRoot, $rel), $ext);
                    $this->dbg['tagSec'] += microtime(true) - $tR;
                    $newCache[$rel] = [(int)$st[0], (int)$st[1], $meta];
                    $read++;
                } else {
                    $pending++;
                }
                $it = ['key' => self::keyOf('photo|' . $rel), 'kind' => 'photo', 'path' => $rel, 'size' => (int)$st[0], 'mtime' => (int)$st[1]];
                if ($meta) {
                    if (!empty($meta[0])) $it['t'] = (int)$meta[0];
                    if (!empty($meta[1]) && !empty($meta[2])) { $it['w'] = (int)$meta[1]; $it['h'] = (int)$meta[2]; }
                }
                $items[] = $it;
            }
        }
        foreach ($newCache as $k => $v) $this->tagNew[$k] = $v;   // ★ (2026-12-07 17:57, 430차 펜닐 요청) 쓰기는 scan() 끝에서 한 번
        $this->tagReadN += $read;
        $this->tagPendN += $pending;
        return $items;
    }

    /** ★ (2026-12-07 09:23, 429차 펜닐 요청) 사진 한 장의 [찍은 날(유닉스 시각, 모르면 0), 가로, 세로] — 그림 머리만 읽음(getimagesize·exif_read_data) */
    private static function photoMeta(string $abs, string $ext): array {
        $w = 0; $h = 0; $t = 0;
        $sz = @getimagesize($abs);
        if (is_array($sz)) { $w = (int)$sz[0]; $h = (int)$sz[1]; }
        if (($ext === 'jpg' || $ext === 'jpeg') && function_exists('exif_read_data')) {
            $ex = @exif_read_data($abs, 'ANY_TAG', false, false);
            if (is_array($ex)) {
                $dt = (string)($ex['DateTimeOriginal'] ?? ($ex['DateTimeDigitized'] ?? ''));
                if (preg_match('/^(\d{4}):(\d{2}):(\d{2})[ T](\d{2}):(\d{2}):(\d{2})/', $dt, $m) && (int)$m[1] >= 1900) {
                    $x = @mktime((int)$m[4], (int)$m[5], (int)$m[6], (int)$m[2], (int)$m[3], (int)$m[1]);
                    if ($x !== false && $x > 0) $t = (int)$x;
                }
                $o = (int)($ex['Orientation'] ?? 1);
                if ($o >= 5 && $o <= 8) { $tmp = $w; $w = $h; $h = $tmp; }   // 옆으로 찍은 사진 — 화면에 보이는 가로·세로로
            }
        }
        return [$t, $w, $h];
    }

    /** 'S01E02' · '1x02' · 'E02' · '제2화' · '02화' → [시즌, 회] (시즌 모르면 0) */
    public static function parseEpisode(string $base): array {
        if (preg_match('/s(\d{1,2})[ ._-]?x?[ ._-]?e(\d{1,4})(?![0-9])/i', $base, $m)) return [(int)$m[1], (int)$m[2]];   // ★ (2026-12-12 16:17, 558차 펜닐 요청 '연동 룰 — plex·젤리핀·깃허브 등 규칙을 최대한 적용' · guessit·Jellyfin 시험 자료로 잰 실패 유형, 코드는 가져오지 않음) 'S01xE02' 도   // ★ (2026-12-12 14:30, 554차 펜닐 요청 '연결이 파일 이름·폴더 이름·광고 파일·의미 없는 파일(단순 숫자 등)·한/영/일 이름 — 연결이 되게 또는 안 되게 잘 돼야') 재현: 4자리 회차(원피스 1071화·E1071)를 '071화'로 읽거나 못 읽음 — 1~4자리
        if (preg_match('/(?<![0-9])(\d{1,2})[x×](\d{2,3})(?![0-9])/iu', $base, $m) || preg_match('/\S[\s._-]+(\d{1,2})[x×](\d)(?![0-9])/iu', $base, $m)) return [(int)$m[1], (int)$m[2]];   // ★ (2026-12-12 16:17, 558차 펜닐 요청 '연동 룰 — plex·젤리핀·깃허브 등 규칙을 최대한 적용' · guessit·Jellyfin 시험 자료로 잰 실패 유형, 코드는 가져오지 않음) 한 자리 회차('5x9')·곱하기 기호('1×02')
        if (preg_match('/(?:^|[ ._\-\[])(?:ep?|episode)[ ._-]?(\d{1,4})(?![0-9])/i', $base, $m)) return [preg_match('/(?:season|saison|staffel|temporada|stagione|sezon)[ ._-]?(\d{1,2})(?![0-9])/iu', $base, $sm) ? (int)$sm[1] : 0, (int)$m[1]];   // ★ (2026-12-12 16:17, 558차 펜닐 요청 '연동 룰 — plex·젤리핀·깃허브 등 규칙을 최대한 적용' · guessit·Jellyfin 시험 자료로 잰 실패 유형, 코드는 가져오지 않음) 'Season 1 Episode 2' 의 시즌도
        if (preg_match('/(?:^|[ ._\-\[])(?:[ée]pisode|episodio|epis[oó]dio|folge|cap[ií]tulo|aflevering|episodul|b[oö]l[uü]m)[ ._-]?(\d{1,4})(?![0-9])/iu', $base, $m)) return [preg_match('/(?:season|saison|staffel|temporada|stagione|sezon)[ ._-]?(\d{1,2})(?![0-9])/iu', $base, $sm) ? (int)$sm[1] : 0, (int)$m[1]];   // ★ (2026-12-12 16:17, 558차 펜닐 요청 '연동 룰 — plex·젤리핀·깃허브 등 규칙을 최대한 적용' · guessit·Jellyfin 시험 자료로 잰 실패 유형, 코드는 가져오지 않음) 외국어 회차·시즌 낱말(Épisode·Folge·Capítulo·Aflevering·Bölüm / Saison·Staffel·Temporada·Sezon)
        if (preg_match('/第\s*(\d{1,4})\s*[話话集]/u', $base, $m)) return [0, (int)$m[1]];   // ★ (2026-12-12 16:17, 558차 펜닐 요청 '연동 룰 — plex·젤리핀·깃허브 등 규칙을 최대한 적용' · guessit·Jellyfin 시험 자료로 잰 실패 유형, 코드는 가져오지 않음) 第195話·第3集
        if (preg_match('/^\s*[\[【]/u', $base) && preg_match('/(?:^|[\s._\-\]\)])[#＃]\s?(\d{1,3})(?![0-9])/u', $base, $m)) return [0, (int)$m[1]];   // ★ (2026-12-13 01:59, 568차 성인 애니·OVA 흔한 '제목 #1'·'＃2')   // ★ (2026-12-13 02:10, 569차 재검토 재현 — 영화 'We're #1 (2010)'·'#1 Cheerleader Camp' 도 1화로 보아 TV 로 찾게 됨) 앞에 [그룹]이 있는 애니 이름만(그 밖은 같은 폴더 형제 규칙이 봄)
        if (preg_match('/제?\s*(?<![0-9])(\d{1,4})\s*(?:[Ss][Pp]\s*)?(?:화|회)/u', $base, $m)) return [0, (int)$m[1]];   // ★ (2026-12-19 10:25, 674차 펜닐 제보·화면 '아마기 브릴리언트 파크 BD-14SP화-자막 Linkkf 만 묶음에서 빠지고 인터넷 정보 못 찾음') '14SP화' — 숫자와 화 사이 SP(특별편) 도 회차
        if (preg_match('/^\s*\[[^\]]+\]\s*.+?\s-\s(\d{1,4})(?:v\d)?(?=$|[\s\[\(])/u', $base, $m)) return [0, (int)$m[1]];   // ★ (2026-12-12 10:04, 546차 펜닐 요청 '애니도 처리 — AniList + TMDB 한국어 보충' · 정보처는 체크 + 순서) 애니식 '[그룹] 제목 - 04 (…)' — 앞에 [그룹]이 있을 때만
        return [0, 0];
    }

    /** ★ (2026-12-12 16:17, 558차 펜닐 요청 '연동 룰 — plex·젤리핀·깃허브 등 규칙을 최대한 적용' · guessit·Jellyfin 시험 자료로 잰 실패 유형, 코드는 가져오지 않음) 시즌 폴더 안 파일 이름 앞 번호('16 Some Title'·'07 - 제목'·'03.제목') — 없으면 0 */
    public static function leadEpisode(string $base): int {
        return preg_match('/^\s*(\d{1,3})(?:\s*[-.]\s*|\s+)(?=\S)/u', $base, $m) ? (int)$m[1] : 0;
    }

    private static function seasonFromDir(string $name): int {
        if (preg_match('/^(?:season|series|s|시즌)\s*[ ._-]?\s*(\d{1,2})$/iu', trim($name), $m)) return (int)$m[1];
        if (preg_match('/(\d{1,2})\s*기$/u', trim($name), $m)) return (int)$m[1];
        if (preg_match('/^specials?$|^특별편$/iu', trim($name))) return 0;
        return -1;
    }

    /** TV — 라이브러리 바로 아래 폴더 하나가 시리즈 하나. 바로 아래에 놓인 파일은 이름으로 시리즈를 묶음 */
    private function buildTv(array $lib, string $realRoot, array $tree): array {
        $libPath = (string)$lib['path'];
        $series = [];
        foreach ($tree as $dir => $node) {
            $rest = $libPath === '' ? $dir : ($dir === $libPath ? '' : substr($dir, strlen($libPath) + 1));
            $segs = $rest === '' ? [] : explode('/', $rest);
            foreach ($segs as $sg) if (self::isExtraDir($sg)) continue 2;
            foreach ($node['files'] as $n => $st) {
                if (!in_array(self::extOf($n), self::VIDEO_EXT, true)) continue;
                $base = self::baseOf($n);
                if (self::isExtraFile($base)) continue;
                if ($segs) {
                    $sKey = self::join($libPath, $segs[0]);
                    $sName = $segs[0];
                } else {
                    [$t] = self::parseName(preg_replace('/[ ._-]*(s\d{1,2}[ ._-]?x?[ ._-]?e\d{1,4}|\d{1,2}[x×]\d{1,3}|(?<![A-Za-z])e\d{1,4}|제?\s*(?<![0-9])\d{1,4}\s*(?:[Ss][Pp]\s*)?[화회]|(?:[ée]pisode|episodio|epis[oó]dio|folge|cap[ií]tulo|aflevering|episodul|b[oö]l[uü]m)[ ._-]?\d|第\s*\d+\s*[話话集]).*$/iu', '', preg_match('/^\s*\[[^\]]+\]/u', $base) ? (string)preg_replace('/\s-\s\d{1,4}(?:v\d)?(?=$|[\s\[\(]).*$/u', '', $base) : $base));   // ★ (2026-12-12 10:04, 546차 펜닐 요청 '애니도 처리 — AniList + TMDB 한국어 보충' · 정보처는 체크 + 순서) 애니식 '[그룹] 제목 - 04 (…)' 은 회차 앞까지가 시리즈 이름   // ★ (2026-12-19 11:29, 676차 펜닐 화면 '기동전사 건담 유니콘 RE:0096 — 자동 연결 안 됨') 'RE0096' 의 'E0096' 을 회차 표기로 떼어 시리즈 이름이 'Mobile Suit Gundam Unicorn R'(검색어도) — 앞이 알파벳이면 회차 표기 아님
                    $sKey = self::join($libPath, '#' . self::lower($t));
                    $sName = $t;
                }
                [$se, $ep] = self::parseEpisode($base);
                // ★ (2026-12-16 13:51, 623차 펜닐 요청 '알아서 진행' — 622차 결정 필요 항목) 특별편: 파일 이름이 S00E01·0x01 이거나 폴더가 Specials·특별편·Season 0 이면 시즌 0(Plex·Jellyfin 과 같게).
                //   재현: 'Specials/쇼 S00E01.mp4' 가 아래 '시즌 0 이고 회차 있으면 1' 규칙에 걸려 시즌 1 로 들어감(화면 시즌 1 탭 맨 앞) → 이름·폴더로 시즌 0 이 분명할 때만 그 규칙을 건너뜀. 시즌 표기가 없는 이름(E05·제5화)은 종전대로 시즌 1
                $sp0 = $se === 0 && (preg_match('/s0{1,2}[ ._-]?x?[ ._-]?e\d{1,4}(?![0-9])/i', $base) || preg_match('/(?<![0-9])0{1,2}[x×]\d{2,3}(?![0-9])/iu', $base) || preg_match('/\S[\s._-]+0{1,2}[x×]\d(?![0-9])/iu', $base));   // 대소문자 무시(parseEpisode 와 같게 — 0X05)
                if ($se === 0 && !$sp0 && count($segs) >= 2) { $ds = self::seasonFromDir($segs[count($segs) - 1]); if ($ds >= 0) $se = $ds; if ($ds === 0) $sp0 = true; }
                if ($ep === 0 && count($segs) >= 2 && self::seasonFromDir($segs[count($segs) - 1]) >= 0) $ep = self::leadEpisode($base);   // ★ (2026-12-12 16:17, 558차 펜닐 요청 '연동 룰 — plex·젤리핀·깃허브 등 규칙을 최대한 적용' · guessit·Jellyfin 시험 자료로 잰 실패 유형, 코드는 가져오지 않음) 시즌 폴더 안 '16 Some Title'·'7 - 12 Angry Men' — 앞 번호가 회차(시즌 폴더 안에서만)
                if ($se === 0 && $ep > 0 && !$sp0) $se = 1;
                $rel = self::join($dir, $n);
                $e = ['key' => self::keyOf($rel), 'path' => $rel, 'season' => $se, 'episode' => $ep, 'title' => $base, 'size' => $st[0], 'mtime' => $st[1]];
                if ((int)($st[2] ?? 0) > (int)$st[1]) $e['added'] = (int)$st[2];   // ★ (2026-12-15 01:55, 599차 펜닐 요청 '미디어 이어보기/새로추가/골라보기 · 음악 최근 들은 앨범/새로추가/오늘의 앨범 — 기준 날짜·개수를 라이브러리 공통 설정에서 조정' · 펜닐 결정: 공통 설정 안 [홈 화면 ›], 날짜 기준은 둘 다 고르게·기본 '들어온 날')
                $lb = self::lower($base);
                $th = self::findImg($node['files'], [$lb . '-thumb', $lb]);
                if ($th !== '') $e['thumb'] = self::join($dir, $th);
                if (isset($node['files'][$base . '.nfo'])) {
                    $em = self::readNfo(self::absOf($realRoot, self::join($dir, $base . '.nfo')));
                    if (!empty($em['title'])) $e['title'] = $em['title'];
                    if (!empty($em['plot'])) $e['plot'] = mb_substr($em['plot'], 0, 600);
                }
                if (!isset($series[$sKey])) $series[$sKey] = ['name' => $sName, 'dir' => $segs ? $sKey : $dir, 'is_folder' => (bool)$segs, 'eps' => []];
                $series[$sKey]['eps'][] = $e;
            }
        }
        $items = [];
        foreach ($series as $sKey => $s) {
            [$title, $year] = self::parseName($s['name']);
            $eps = $s['eps'];
            usort($eps, function ($a, $b) { return [$a['season'] === 0, $a['season'], $a['episode'], $a['path']] <=> [$b['season'] === 0, $b['season'], $b['episode'], $b['path']]; });   // ★ (2026-12-16 13:51, 623차) 특별편(시즌 0)은 맨 뒤 — 첫 재생 화·다음 화·시리즈 첫 화 그림이 본편 1화부터(화면 시즌 탭도 특별편이 뒤)
            $size = 0; $mt = 0; $ad = 0; $seasons = [];
            foreach ($eps as $e) { $size += $e['size']; $mt = max($mt, $e['mtime']); $ad = max($ad, (int)($e['added'] ?? $e['mtime'])); $seasons[$e['season']] = 1; }
            $it = ['key' => self::keyOf($sKey), 'path' => $s['dir'], 'is_series' => true, 'series_folder' => $s['is_folder'], 'title' => $title, 'year' => $year,
                   'size' => $size, 'mtime' => $mt, 'episodes' => count($eps), 'seasons' => count($seasons)];
            if ($ad > $mt) $it['added'] = $ad;   // ★ (2026-12-15 01:55, 599차 펜닐 요청 '미디어 이어보기/새로추가/골라보기 · 음악 최근 들은 앨범/새로추가/오늘의 앨범 — 기준 날짜·개수를 라이브러리 공통 설정에서 조정' · 펜닐 결정: 공통 설정 안 [홈 화면 ›], 날짜 기준은 둘 다 고르게·기본 '들어온 날') 시리즈 들어온 날 = 회차 중 가장 늦은 것
            if ($s['is_folder']) {
                $sf = $tree[$s['dir']]['files'] ?? [];
                $p = self::findImg($sf, ['poster', 'folder', 'cover', 'show']);
                if ($p !== '') $it['poster'] = self::join($s['dir'], $p);
                $f = self::findImg($sf, ['fanart', 'backdrop', 'background']);
                if ($f !== '') $it['fanart'] = self::join($s['dir'], $f);
                if (isset($sf['tvshow.nfo'])) {
                    $meta = self::readNfo(self::absOf($realRoot, self::join($s['dir'], 'tvshow.nfo')));
                    if (!empty($meta['title'])) $it['title'] = $meta['title'];
                    if (!empty($meta['year'])) $it['year'] = $meta['year'];
                    foreach (['genres', 'rating', 'mpaa'] as $k) if (isset($meta[$k])) $it[$k] = $meta[$k];
                    $it['nfo'] = self::join($s['dir'], 'tvshow.nfo');
                }
            }
            $it['eps'] = $eps;
            $items[] = $it;
        }
        return $items;
    }

    // ===== 화면에 주는 모양 =====

    /** 이 사용자에게 보이는 항목만(목록용 — TV 회차 목록은 뺌, 볼 수 있는 회차 수로) */
    public function userItems(array $lib, bool $force = false): array {
        $sid = (int)$lib['storage_id'];
        $c = $this->scanned($lib, $force);
        $out = [];
        $lg = self::logOn() ? ['all' => count($c['items']), 'trAll' => 0, 'trOut' => 0, 'dropAl' => [], 'dropTr' => []] : null;   // ★ (2026-12-07 23:17, 438차 펜닐 요청) 화면에 보내는 목록 기록
        foreach ($c['items'] as $it) {
            if (!empty($it['is_series'])) {
                if (!$this->itemAllowed($sid, (string)$it['path'], true)) continue;
                $eps = array_values(array_filter($it['eps'] ?? [], function ($e) use ($sid) { return $this->itemAllowed($sid, (string)$e['path'], false); }));
                if (!$eps) continue;
                $it['episodes'] = count($eps);
                unset($it['eps']);
            } elseif (($it['kind'] ?? '') === 'album') {   // ★ (2026-12-06 17:10, 413차 펜닐 요청) 음악 앨범 — 볼 수 있는 곡 수만(곡 목록은 상세에서)
                if ($lg) $lg['trAll'] += count($it['tracks'] ?? []);   // ★ (2026-12-07 23:17, 438차 펜닐 요청)
                if (!$this->itemAllowed($sid, (string)$it['path'], true)) { if ($lg && count($lg['dropAl']) < 3) $lg['dropAl'][] = (string)$it['path']; continue; }
                $trs = $this->musicTracks($sid, $it['tracks'] ?? []);
                if ($lg) { $lg['trOut'] += count($trs); if (count($trs) < count($it['tracks'] ?? []) && count($lg['dropTr']) < 3) $lg['dropTr'][] = (string)$it['path'] . ' ' . count($trs) . '/' . count($it['tracks'] ?? []) . '곡'; }
                if (!$trs) continue;
                $it['tracks_n'] = count($trs);
                $it['first'] = $trs[0]['path'];
                $this->applyArt((int)$lib['id'], $sid, $it, $trs);   // ★ (2026-12-08 08:36, 460차) 고른 앨범 그림
                $it['lrc_n'] = count(array_filter($trs, function ($t) { return !empty($t['lrc']); }));
                unset($it['tracks'], $it['extras']);
            } else {
                if (!$this->itemAllowed($sid, (string)$it['path'], false)) continue;
                if (!empty($it['extras'])) $it['extras'] = count(array_filter($it['extras'], function ($p) use ($sid) { return $this->itemAllowed($sid, (string)$p, false); }));
            }
            unset($it['nfo']);
            $out[] = $it;
        }
        if ($lg) self::mlog('lib' . (int)$lib['id'] . ' 보내는 목록: 항목 ' . count($out) . '/' . $lg['all'] . ($lg['trAll'] ? ', 곡 ' . $lg['trOut'] . '/' . $lg['trAll'] : '')
            . ($lg['dropAl'] ? ', 권한·숨김으로 빠진 앨범 예) ' . implode(' | ', $lg['dropAl']) : '') . ($lg['dropTr'] ? ', 곡 일부 빠진 앨범 예) ' . implode(' | ', $lg['dropTr']) : '')
            . (empty($c['scanned_at']) ? ' (아직 처음 읽는 중)' : ''));   // ★ (2026-12-07 23:17, 438차 펜닐 요청)
        return ['items' => $out, 'scanned_at' => (int)($c['scanned_at'] ?? 0), 'truncated' => !empty($c['stat']['truncated'])];
    }

    /**
     * ★ (2026-12-15 09:57, 604차 펜닐 요청 '음악 화면에서 폴더·라이브러리 전체 곡 재생 기능 추가') 앨범 여러 개의 곡을 한 번에(라이브러리 화면 [재생]·[섞어 듣기]).
     *   keys 순서대로, 볼 수 있는 앨범·곡만(detail 과 같은 기준), 곡이 모두 $max 개가 되면 멈추고 truncated. 음악 라이브러리만.
     */
    public function albumTracks(array $lib, array $keys, int $max = 3000): array {
        if (($lib['type'] ?? '') !== 'music') return ['albums' => [], 'truncated' => false];
        $sid = (int)$lib['storage_id'];
        $c = $this->scanned($lib);
        $by = [];
        foreach ($c['items'] as $it) if (($it['kind'] ?? '') === 'album') $by[(string)($it['key'] ?? '')] = $it;
        $out = []; $n = 0; $cut = false; $seen = [];
        foreach ($keys as $k) {
            if (!is_string($k) || isset($seen[$k]) || !isset($by[$k])) continue;
            $seen[$k] = true;
            if ($n >= $max) { $cut = true; break; }
            $al = $by[$k];
            if (!$this->itemAllowed($sid, (string)$al['path'], true)) continue;
            $trs = $this->musicTracks($sid, $al['tracks'] ?? []);
            if (!$trs) continue;
            $al['first'] = $trs[0]['path'];
            $this->applyArt((int)$lib['id'], $sid, $al, $trs);
            if ($n + count($trs) > $max) { $trs = array_slice($trs, 0, $max - $n); $cut = true; }
            $n += count($trs);
            unset($al['extras'], $al['nfo']);
            $al['tracks'] = $trs;
            $out[] = $al;
        }
        return ['albums' => $out, 'truncated' => $cut];
    }

    /** ★ (2026-12-07 22:19, 431차 펜닐 제보) 곡 제목·곡 가수·파일 이름에 찾는 말이 든 곡이 있는 앨범 열쇠(최대 2000개) — 음악 라이브러리만, 볼 수 있는 곡만 */
    public function searchTracks(array $lib, string $q): array {
        $q = self::lower(trim($q));
        if (($lib['type'] ?? '') !== 'music' || mb_strlen($q, 'UTF-8') < 1) return [];
        $sid = (int)$lib['storage_id'];
        $c = $this->scanned($lib);
        $keys = [];
        foreach ($c['items'] as $it) {
            if (($it['kind'] ?? '') !== 'album') continue;
            $hit = false;
            foreach ($it['tracks'] ?? [] as $t) {
                if (strpos(self::lower((string)($t['title'] ?? '') . ' ' . ($t['artist'] ?? '') . ' ' . self::baseOf(basename((string)($t['path'] ?? '')))), $q) !== false) { $hit = true; break; }
            }
            if (!$hit || !$this->itemAllowed($sid, (string)$it['path'], true)) continue;
            foreach ($this->musicTracks($sid, $it['tracks'] ?? []) as $t) {
                if (strpos(self::lower((string)($t['title'] ?? '') . ' ' . ($t['artist'] ?? '') . ' ' . self::baseOf(basename((string)($t['path'] ?? '')))), $q) !== false) { $keys[] = (string)$it['key']; break; }
            }
            if (count($keys) >= 2000) break;
        }
        return $keys;
    }

    /** ★ (2026-12-06 17:10, 413차 펜닐 요청) 앨범 곡 중 지금 사용자가 볼 수 있는 것(숨긴 파일·권한 없는 디스크 폴더 빼고) */
    private function musicTracks(int $sid, array $tracks): array {
        return array_values(array_filter($tracks, function ($t) use ($sid) { return $this->itemAllowed($sid, (string)$t['path'], false); }));
    }

    /**
     * ★ (2026-12-20 01:04, 687차 펜닐 요청 '음악에서도 검색 시 그 라이브러리에서만 됨 — 전체 라이브러리에서 노래·앨범·아티스트 찾게')
     *   곡 제목·곡 가수·파일 이름에 찾는 말이 든 곡(볼 수 있는 곡만 — searchTracks 와 같은 기준) → [['key' => 앨범 열쇠, 't' => 곡], ...] 최대 $max 곡.
     *   $all 에는 찾은 곡 수 전체(자른 것 포함)를 더하고, $keys 에는 찾은 곡이 든 앨범 열쇠를 모두 넣음(앨범 찾기용 — 곡 수 제한과 무관)
     */
    public function findTracks(array $lib, string $q, int $max, int &$all, array &$keys): array {
        $q = self::lower(trim($q));
        if (($lib['type'] ?? '') !== 'music' || mb_strlen($q, 'UTF-8') < 1) return [];
        $sid = (int)$lib['storage_id'];
        $c = $this->scanned($lib);
        $out = [];
        $hay = function ($t) { return self::lower((string)($t['title'] ?? '') . ' ' . ($t['artist'] ?? '') . ' ' . self::baseOf(basename((string)($t['path'] ?? '')))); };
        foreach ($c['items'] as $it) {
            if (($it['kind'] ?? '') !== 'album') continue;
            $hit = false;
            foreach ($it['tracks'] ?? [] as $t) if (strpos($hay($t), $q) !== false) { $hit = true; break; }
            if (!$hit || !$this->itemAllowed($sid, (string)$it['path'], true)) continue;
            foreach ($this->musicTracks($sid, $it['tracks'] ?? []) as $t) {
                if (strpos($hay($t), $q) === false) continue;
                $all++;
                $keys[(string)$it['key']] = true;
                if (count($out) < $max) $out[] = ['key' => (string)$it['key'], 't' => $t];
            }
        }
        return $out;
    }

    /** 상세 — 항목 하나(영화·홈 비디오: 파일, TV: 시리즈와 회차) */
    /**
     * ★ (2026-12-08 11:45, 463차 펜닐 요청) nfo 배우 — 사진은 ① 영화 폴더의 .actors/이름.jpg(Kodi·젤리핀·Javinizer 규칙, 띄어쓰기는 _) ② nfo 의 <thumb> 인터넷 주소 순.
     *   .actors 는 점으로 시작해 목록 읽기에서 빠지므로 여기서 직접 본다. 이름에 경로 글자(/ \ ..)가 있으면 파일을 찾지 않는다.
     */
    private function nfoPeople(int $sid, string $realRoot, array $hit, array $ai): array {
        $dir = !empty($hit['is_series']) ? (string)$hit['path'] : self::parentOf((string)$hit['path']);   // TV 는 시리즈 폴더
        $actDir = self::join($dir, '.actors');
        $absAct = self::absOf($realRoot, $actDir);
        $have = [];
        if (is_dir($absAct) && !is_link($absAct)) {
            $h = @opendir($absAct);
            if ($h) {
                $n = 0;
                while (($f = readdir($h)) !== false && $n++ < 500) {
                    if ($f[0] === '.' || !in_array(self::extOf($f), self::IMG_EXT, true) || !mb_check_encoding($f, 'UTF-8')) continue;
                    $have[self::lower(self::baseOf($f))] = $f;
                }
                closedir($h);
            }
        }
        $out = [];
        foreach ($ai as $a) {
            $p = ['name' => (string)$a['name'], 'role' => (string)($a['role'] ?? '')];
            $nm = (string)$a['name'];
            if ($have && strpbrk($nm, '/\\') === false && strpos($nm, '..') === false) {
                foreach ([str_replace(' ', '_', $nm), $nm] as $cand) {
                    $k = self::lower($cand);
                    if (isset($have[$k]) && !$this->isHidden($sid, self::join($actDir, $have[$k]))) { $p['file'] = self::join($actDir, $have[$k]); break; }
                }
            }
            if (empty($p['file']) && !empty($a['url'])) $p['url'] = (string)$a['url'];
            $out[] = $p;
        }
        return $out;
    }

    /** ★ (2026-12-08 12:41, 464차 펜닐 요청) 이 항목(열쇠)을 지금 사용자가 볼 수 있는지 — 인터넷 정보 그림(media_net_img)을 보내기 전에 확인. 목록 캐시만 봄(가벼움) */
    /** ★ (2026-12-13 00:19, 563차 펜닐 요청 '묶음에서 [연결]로 고르면 한 회차씩만 됨 — 일괄로') 묶음의 다른 회차 열쇠 가운데 볼 수 있고 NFO 가 없는 것만(목록 한 번만 읽음) */
    public function visibleKeys(array $lib, array $keys): array {
        if (!$keys || !$this->canSeeLib($lib)) return [];
        $want = array_flip($keys); $out = [];
        foreach ($this->scanned($lib)['items'] ?? [] as $it) {
            $k = (string)($it['key'] ?? '');
            if (!isset($want[$k]) || !empty($it['nfo']) || !empty($it['is_series'])) continue;
            if ($this->itemAllowed((int)$lib['storage_id'], (string)$it['path'], false)) $out[] = $k;
        }
        return $out;
    }
    public function visibleItem(array $lib, string $key): bool {
        if ($key === '' || !$this->canSeeLib($lib)) return false;
        $c = $this->scanned($lib);
        foreach ($c['items'] ?? [] as $it) {
            if (($it['key'] ?? '') !== $key) continue;
            return $this->itemAllowed((int)$lib['storage_id'], (string)$it['path'], !empty($it['is_series']));
        }
        return false;
    }

    /** ★ (2026-12-08 11:45, 463차 펜닐 요청) 영화 폴더의 가로 표지('<이름>-thumb'·'-landscape', 영화 하나 폴더면 thumb·landscape)와 스틸컷(extrafanart·extrathumbs 폴더, 30장까지) */
    private function sideImages(int $sid, string $realRoot, array &$hit): void {
        $dir = self::parentOf((string)$hit['path']);
        $lb = self::lower(self::baseOf(basename((string)$hit['path'])));
        $absDir = $dir === '' ? $realRoot : self::absOf($realRoot, $dir);
        $files = [];
        $vids = 0;
        $sub = [];
        $h = @opendir($absDir);
        if (!$h) return;
        $n = 0;
        while (($f = readdir($h)) !== false && $n++ < 3000) {
            if ($f === '.' || $f === '..' || $f[0] === '.' || !mb_check_encoding($f, 'UTF-8')) continue;
            $ext = self::extOf($f);
            if (in_array($ext, self::IMG_EXT, true)) $files[$f] = 1;
            elseif (in_array($ext, self::VIDEO_EXT, true) && !self::isExtraFile(self::baseOf($f))) $vids++;
            elseif (in_array(self::lower($f), ['extrafanart', 'extrathumbs'], true) && @is_dir($absDir . DIRECTORY_SEPARATOR . $f) && !@is_link($absDir . DIRECTORY_SEPARATOR . $f)) $sub[] = $f;
        }
        closedir($h);
        $names = [$lb . '-thumb', $lb . '-landscape'];
        if ($vids <= 1) $names = array_merge($names, ['thumb', 'landscape']);
        $ls = self::findImg($files, $names);
        if ($ls !== '' && $this->itemAllowed($sid, self::join($dir, $ls), false)) $hit['landscape'] = self::join($dir, $ls);
        if ($vids > 1 || !$sub) return;   // 스틸컷 폴더는 영화 하나 폴더일 때만 그 영화 것
        sort($sub);
        $st = [];
        foreach ($sub as $sd) {
            $rel = self::join($dir, $sd);
            if (!$this->dirAllowed($sid, $rel)) continue;
            $h = @opendir($absDir . DIRECTORY_SEPARATOR . $sd);
            if (!$h) continue;
            $n = 0;
            while (($f = readdir($h)) !== false && $n++ < 500) {
                if ($f[0] === '.' || !in_array(self::extOf($f), self::IMG_EXT, true) || !mb_check_encoding($f, 'UTF-8')) continue;
                if (!$this->isHidden($sid, self::join($rel, $f))) $st[] = self::join($rel, $f);
            }
            closedir($h);
            if ($st) break;   // 첫 폴더에 있으면 그것만
        }
        if (!$st) return;
        usort($st, 'strnatcasecmp');
        $hit['stills'] = array_slice($st, 0, 30);
    }

    // ★ (2026-12-09 07:33, 500차 펜닐 요청 '파일이 수백만 개여도 문제없게') 한 요청(미리 받기·전체 받기 작업)이 상세를 여러 번 부르면 목록 파일이 그대로일 때 다시 풀지 않음 —
    //   재현(30만 편, 목록 54MB): 인터넷 정보를 한 편 받을 때마다 detail → scanned 가 54MB 를 다시 읽고 풀어 0.47초/편(미리 받기 8초에 17편).
    //   파일 시각·크기가 같을 때만 그대로 씀. 이 객체 안에서만(목록·홈 요청은 상세를 부르지 않아 메모리 그대로), 라이브러리 하나만 기억
    private $detList = null;
    public function detail(array $lib, string $key): ?array {
        $sid = (int)$lib['storage_id'];
        $dlF = $this->cacheFile((int)$lib['id']);
        clearstatcache(true, $dlF);
        $dlSt = @stat($dlF);
        $dlSig = $dlSt ? (int)$lib['id'] . ':' . $dlSt['mtime'] . ':' . $dlSt['size'] : '';
        if ($dlSig !== '' && $this->detList !== null && $this->detList[0] === $dlSig) $c = $this->detList[1];
        else {
            $this->detList = null;
            $c = $this->scanned($lib);
            clearstatcache(true, $dlF);
            $dlSt2 = @stat($dlF);
            if ($dlSig !== '' && $dlSt2 && (int)$lib['id'] . ':' . $dlSt2['mtime'] . ':' . $dlSt2['size'] === $dlSig) $this->detList = [$dlSig, $c];   // 읽는 사이 바뀌지 않았을 때만
        }
        $hit = null;
        foreach ($c['items'] as $it) if (($it['key'] ?? '') === $key) { $hit = $it; break; }
        if ($hit === null) return null;
        $root = $this->storageRoot($sid);
        if ($root === null) return null;
        $realRoot = realpath($root) ?: $root;
        if (($hit['kind'] ?? '') === 'photo') { $hit['storage_id'] = $sid; return $this->itemAllowed($sid, (string)$hit['path'], false) ? $hit : null; }   // ★ (2026-12-07 09:23, 429차 펜닐 요청) 사진 한 장
        if (($hit['kind'] ?? '') === 'album') {   // ★ (2026-12-06 17:10, 413차 펜닐 요청) 음악 앨범 — 볼 수 있는 곡·다른 파일만
            if (!$this->itemAllowed($sid, (string)$hit['path'], true)) return null;
            $trAll = count($hit['tracks'] ?? []);
            $hit['tracks'] = $this->musicTracks($sid, $hit['tracks'] ?? []);
            if (self::logOn()) self::mlog('lib' . (int)$lib['id'] . ' 앨범 열기: ' . (string)($hit['title'] ?? '') . ' (' . (string)($hit['path'] ?? '') . ') 곡 ' . count($hit['tracks']) . '/' . $trAll);   // ★ (2026-12-07 23:17, 438차 펜닐 요청)
            if (!$hit['tracks']) return null;
            $this->applyArt((int)$lib['id'], $sid, $hit, $hit['tracks']);   // ★ (2026-12-08 08:36, 460차) 고른 앨범 그림
            if (!empty($hit['extras'])) $hit['extras'] = array_values(array_filter($hit['extras'], function ($x) use ($sid) { return $this->itemAllowed($sid, (string)$x['path'], false); }));
            $hit['storage_id'] = $sid;
            return $hit;
        }
        if (!empty($hit['is_series'])) {
            if (!$this->itemAllowed($sid, (string)$hit['path'], true)) return null;
            $hit['eps'] = array_values(array_filter($hit['eps'] ?? [], function ($e) use ($sid) { return $this->itemAllowed($sid, (string)$e['path'], false); }));
            if (!$hit['eps']) return null;
            $hit['episodes'] = count($hit['eps']);
        } else {
            if (!$this->itemAllowed($sid, (string)$hit['path'], false)) return null;
            $dir = self::parentOf((string)$hit['path']);
            $base = self::lower(self::baseOf(basename((string)$hit['path'])));
            // 자막: 같은 폴더에서 이름이 같거나 '이름.ko' 처럼 이어지는 자막 파일
            $subs = [];
            $absDir = $dir === '' ? $realRoot : self::absOf($realRoot, $dir);
            $h = @opendir($absDir);
            if ($h) {
                while (($n = readdir($h)) !== false) {
                    if ($n === '.' || $n === '..' || $n[0] === '.') continue;
                    $ext = self::extOf($n);
                    if (!in_array($ext, self::SUB_EXT, true)) continue;
                    $sb = self::lower(self::baseOf($n));
                    if ($sb === $base || strpos($sb, $base . '.') === 0) $subs[] = ['name' => $n, 'ext' => $ext];
                    if (count($subs) >= 20) break;
                }
                closedir($h);
            }
            usort($subs, function ($a, $b) { return strcmp($a['name'], $b['name']); });
            $hit['subtitles'] = $subs;
            if (!empty($hit['extras'])) $hit['extras'] = array_values(array_filter($hit['extras'], function ($p) use ($sid) { return $this->itemAllowed($sid, (string)$p, false); }));
        }
        if (!empty($hit['nfo'])) {
            $meta = self::readNfo(self::absOf($realRoot, (string)$hit['nfo']));
            foreach (['plot', 'directors', 'actors', 'original_title', 'genres', 'runtime', 'rating', 'mpaa'] as $k) if (isset($meta[$k])) $hit[$k] = $meta[$k];
            foreach (['num', 'release', 'studio', 'label', 'set', 'tags', 'tagline'] as $k) if (isset($meta[$k])) $hit[$k] = $meta[$k];   // ★ (2026-12-08 11:45, 463차 펜닐 요청)
            if (!empty($meta['actor_info'])) $hit['people'] = $this->nfoPeople($sid, $realRoot, $hit, $meta['actor_info']);   // ★ (2026-12-08 11:45, 463차 펜닐 요청) 배우 사진
            $hit['has_nfo'] = true;
        }
        if (empty($hit['is_series'])) $this->sideImages($sid, $realRoot, $hit);   // ★ (2026-12-08 11:45, 463차 펜닐 요청) 가로 표지(-thumb·landscape)·스틸컷(extrafanart)
        unset($hit['nfo']);
        $hit['storage_id'] = $sid;
        return $hit;
    }

    /**
     * ★ (2026-12-06 13:06, 403차 펜닐 요청 — 미디어 화면 안 재생) 재생할 파일 하나의 자막 목록.
     *   파일은 그 항목의 것(영화 본편·부가 영상, TV 회차)이고 지금 사용자가 볼 수 있을 때만 — 아니면 null.
     *   자막은 같은 폴더에서 이름이 같거나 '이름.ko' 처럼 이어지는 것(상세 화면과 같은 규칙), 경로까지 돌려줌
     */
    // ===================================================================================
    // ★ (2026-12-09 00:40, 491차 펜닐 요청 '재생중에 원하는 위치를 썸네일로 — 목록·상세 2곳') 정한 장면 그림 — 관리자가 재생 중에 고른 장면을 목록·상세 그림으로(자동 장면 대신).
    //   저장은 FileStation 안(data/media_meta/frames/<라이브러리>_<열쇠>.jpg + frames_<라이브러리>.json 에 시각) — 영상 폴더는 건드리지 않음.
    //   보이는 순서: 내 포스터 파일 → TMDB·MetaTube 포스터 → 정한 장면 → 자동 장면(펜닐 결정)
    // ===================================================================================
    private static function metaDir(): string { return (defined('DATA_PATH') ? DATA_PATH : (__DIR__ . '/../data')) . '/media_meta'; }
    private static function frameIndexFile(int $libId): string { return self::metaDir() . '/frames_' . $libId . '.json'; }
    public static function frameFile(int $libId, string $key): string { return self::metaDir() . '/frames/' . $libId . '_' . $key . '.jpg'; }
    private static function frameIndex(int $libId): array {
        $f = self::frameIndexFile($libId);
        $c = is_file($f) ? json_decode((string)@file_get_contents($f), true) : null;
        return is_array($c) ? $c : [];
    }
    /** 정한 장면 기록 바꾸기 — $rec 가 null 이면 지움 */
    public static function putFrame(int $libId, string $key, ?array $rec): bool {
        $dir = self::metaDir();
        if (!is_dir($dir . '/frames') && !@mkdir($dir . '/frames', 0755, true) && !is_dir($dir . '/frames')) return false;
        $f = self::frameIndexFile($libId);
        $lh = @fopen($f . '.lock', 'c');
        if (!$lh || !flock($lh, LOCK_EX)) { if ($lh) fclose($lh); return false; }
        $c = self::frameIndex($libId);
        if ($rec === null) { unset($c[$key]); @unlink(self::frameFile($libId, $key)); } else $c[$key] = $rec;
        $tmp = $f . '.tmp' . getmypid();
        $ok = @file_put_contents($tmp, json_encode($c, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) !== false && @rename($tmp, $f);
        if (!$ok) @unlink($tmp);
        flock($lh, LOCK_UN);
        fclose($lh);
        return $ok;
    }
    /** 목록·상세 항목에 정한 장면 주소(cframe) 붙이기 — 그림 파일이 있는 것만 */
    public static function applyFrames(int $libId, array $items): array {
        $c = self::frameIndex($libId);
        if (!$c) return self::applyEdits($libId, $items);   // ★ (2026-12-10 12:59, 508차) 고친 정보도 여기서 같이(목록·홈·이어 보기·상세가 모두 이 함수를 거침)
        foreach ($items as &$it) {
            $k = (string)($it['key'] ?? '');
            if ($k !== '' && isset($c[$k]) && is_file(self::frameFile($libId, $k))) $it['cframe'] = 'api.php?action=media_frame&lib=' . $libId . '&key=' . rawurlencode($k) . '&v=' . (int)($c[$k]['t'] ?? 0);
        }
        unset($it);
        return self::applyEdits($libId, $items);   // ★ (2026-12-10 12:59, 508차)
    }
    public static function dropFrames(int $libId): void {
        foreach (glob(self::metaDir() . '/frames/' . $libId . '_*.jpg') ?: [] as $f) @unlink($f);
        @unlink(self::frameIndexFile($libId));
        @unlink(self::frameIndexFile($libId) . '.lock');
    }

    // ===================================================================================
    // ★ (2026-12-10 12:59, 508차 펜닐 요청 '정보 고치기 버튼을 눌러서 다 수동으로 추가할 수 있어야') 작품 정보 직접 고치기.
    //   저장은 FileStation 안(data/media_meta/edits_<라이브러리>.json + edits/<라이브러리>/<열쇠>/<그림번호>.jpg) — 영상 폴더는 건드리지 않음(491차와 같은 원칙).
    //   칸마다 따로: 고친 칸만 덮어쓰고 비운 칸은 원래 정보(내 파일 → NFO → TMDB·MetaTube)를 그대로 씀.
    //   그림은 기존 칸으로 넣어 화면 코드가 그대로 맨 앞에 쓰게 함 — 표지 → mposter(poster·tposter 비움), 배경 → mbackdrop(fanart·landscape·tbackdrop 비움),
    //   스틸컷 → mstills(stills·tstills 비움), 출연 → people(사진 주소 url)·actors(cast·mcast 비움). applyFrames 끝에서 같이 입혀 목록·홈·이어 보기·상세가 모두 같음
    // ===================================================================================
    const EDIT_TEXT = ['title', 'original_title', 'year', 'runtime', 'rating', 'tagline', 'plot', 'num', 'release', 'studio', 'label', 'set'];
    const EDIT_LIST = ['genres', 'tags', 'directors'];
    private static function editIndexFile(int $libId): string { return self::metaDir() . '/edits_' . $libId . '.json'; }
    public static function editDir(int $libId, string $key): string { return self::metaDir() . '/edits/' . $libId . '/' . $key; }
    public static function editImgFile(int $libId, string $key, string $id): string { return self::editDir($libId, $key) . '/' . $id . '.jpg'; }
    public static function editImgUrl(int $libId, string $key, string $id): string { return 'api.php?action=media_edit_img&lib=' . $libId . '&key=' . rawurlencode($key) . '&id=' . rawurlencode($id); }
    private static $editMemo = [];   // ★ (2026-12-10 23:09, 512차 펜닐 요청 '잘못 매칭된 것들은 정보 고치기에서 초기화한다든가 뭔가 있어야') 받기 판정(needFetch)이 항목마다 부르므로 한 요청 안에서는 파일이 그대로면 다시 읽지 않음
    public static function editIndex(int $libId): array {
        $f = self::editIndexFile($libId);
        clearstatcache(true, $f);
        $sig = is_file($f) ? ((int)@filemtime($f) . ':' . (int)@filesize($f)) : '-';
        if (isset(self::$editMemo[$libId]) && self::$editMemo[$libId][0] === $sig) return self::$editMemo[$libId][1];
        $c = is_file($f) ? json_decode((string)@file_get_contents($f), true) : null;
        $c = is_array($c) ? $c : [];
        self::$editMemo[$libId] = [$sig, $c];
        return $c;
    }
    /** ★ (2026-12-10 23:09, 512차 펜닐 요청 '잘못 매칭된 것들은 정보 고치기에서 초기화한다든가 뭔가 있어야') 인터넷 정보 연결 표시 — off: 이 작품은 인터넷 정보 안 씀, pin: TMDB 작품 번호를 직접 고름 */
    public static function netFlags(int $libId): array {
        $o = ['off' => [], 'pin' => [], 'pan' => [], 'pmt' => []];
        foreach (self::editIndex($libId) as $k => $r) {
            if (!is_array($r)) continue;
            if (($r['net'] ?? '') === 'off') $o['off'][(string)$k] = true;
            elseif (!empty($r['pin'])) $o['pin'][(string)$k] = (int)$r['pin'];
            elseif (!empty($r['pin_an'])) $o['pan'][(string)$k] = (int)$r['pin_an'];   // ★ (2026-12-12 23:18, 562차) 직접 고른 AniList
            elseif (!empty($r['pin_mt'])) $o['pmt'][(string)$k] = (string)$r['pin_mt'];   // ★ (2026-12-12 23:18, 562차) 직접 고른 MetaTube
        }
        return $o;
    }
    public static function netOff(int $libId, string $key): bool { $r = self::editRecord($libId, $key); return is_array($r) && ($r['net'] ?? '') === 'off'; }
    public static function netPin(int $libId, string $key): int { $r = self::editRecord($libId, $key); return is_array($r) && ($r['net'] ?? '') !== 'off' ? (int)($r['pin'] ?? 0) : 0; }
    // ★ (2026-12-12 23:18, 562차 펜닐 요청 '정보 고치기에서 TMDB 말고 다른 것(MetaTube·AniList)도 직접 찾아 바꾸게') 직접 고른 AniList 작품 번호 · MetaTube '정보처/번호' — 한 작품에 고른 것은 하나만(TMDB pin 과 같이 쓰지 않음)
    public static function netPinAn(int $libId, string $key): int { $r = self::editRecord($libId, $key); return is_array($r) && ($r['net'] ?? '') !== 'off' ? (int)($r['pin_an'] ?? 0) : 0; }
    public static function netPinMt(int $libId, string $key): string { $r = self::editRecord($libId, $key); return is_array($r) && ($r['net'] ?? '') !== 'off' && is_string($r['pin_mt'] ?? null) && preg_match('#^[A-Za-z0-9._\-]{1,40}/.{1,200}$#s', $r['pin_mt']) ? $r['pin_mt'] : ''; }
    public static function editRecord(int $libId, string $key): ?array {
        $c = self::editIndex($libId);
        return isset($c[$key]) && is_array($c[$key]) ? $c[$key] : null;
    }
    /** 고친 정보 바꾸기 — $rec 가 null 이면 지움(그림 폴더째). 다른 작업이 동시에 고쳐도 잃지 않게 잠금 */
    public static function putEdit(int $libId, string $key, ?array $rec, bool $sweep = true): bool {   // ★ (2026-12-10 23:22, 513차 재점검 재현) $sweep=false: [연결] 탭 — 기록이 비어도 저장 안 한 올린 그림을 지우지 않음(하루 지나면 sweepLibEdits 가 지움)
        $dir = self::metaDir();
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) return false;
        $f = self::editIndexFile($libId);
        $lh = @fopen($f . '.lock', 'c');
        if (!$lh || !flock($lh, LOCK_EX)) { if ($lh) fclose($lh); return false; }
        $c = self::editIndex($libId);
        $old = isset($c[$key]) && is_array($c[$key]) ? $c[$key] : null;
        if ($rec === null) unset($c[$key]); else $c[$key] = $rec;
        $tmp = $f . '.tmp' . getmypid();
        $ok = @file_put_contents($tmp, json_encode($c, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)) !== false && @rename($tmp, $f);
        if (!$ok) @unlink($tmp);
        flock($lh, LOCK_UN);
        fclose($lh);
        unset(self::$editMemo[$libId]);   // ★ (2026-12-10 23:09, 512차 펜닐 요청 '잘못 매칭된 것들은 정보 고치기에서 초기화한다든가 뭔가 있어야')
        if ($ok && $sweep) self::sweepEditImgs($libId, $key, $rec, $old);
        return $ok;
    }
    /** ★ (2026-12-26 01:18, 740차 펜닐 승인 '개선이 필요한 것들은 알아서 안전하게') 웹하드에서 파일·폴더의 이름을 바꾸거나 옮기면 미디어에서 직접 한 것(연결·묶음·고친 글과 그림·정한 장면)도 새 자리로.
     *  재현: 기록의 열쇠가 '경로'에서 나와, 이름 하나만 바꿔도 연결·묶음·고친 정보·올린 표지가 모두 풀림(기록은 옛 열쇠에 남아 있음). 폴더 이름을 바꾸면 그 안 전부.
     *  - Storage::moveFolderPermissions(즐겨찾기가 따라가는 자리 — 이름 바꾸기·이동·작업 큐·끌어 옮기기·받은 공유)와 WebDAV 파일 이동이 부름. $oldPath·$newPath 는 스토리지 안 경로, $dstRoot 는 옮겨진 스토리지의 실제 폴더
     *  - 직접 한 기록이 하나도 없으면 바로 끝(폴더를 읽지 않음). 자동으로 찾은 정보는 옮기지 않음 — 이름을 고쳐 제대로 찾게 하는 일이 있으므로 종전처럼 새 이름으로 다시 찾음
     *  - 라이브러리 밖으로 나가면 옛 자리에 그대로 둠(되돌려 놓으면 다시 보임). 다른 라이브러리로 가면 그 라이브러리로. 실패해도 이름 바꾸기 결과에는 영향 없음. 결과: 옮긴 작품 수 */
    public static function followPath(int $ss, string $oldPath, int $ds, string $newPath, ?string $dstRoot): int {
        $old = trim(str_replace('\\', '/', $oldPath), '/'); $new = trim(str_replace('\\', '/', $newPath), '/');
        if ($old === '' || $new === '' || !$dstRoot || ($ss === $ds && $old === $new)) return 0;
        $in = function (string $p, string $f): bool { return $f === '' || strpos($p . '/', $f . '/') === 0; };   // p 가 f 안(또는 f 자신)
        $libs = []; $src = [];
        foreach ((array)JsonDB::getInstance()->load('media_libraries') as $l) {
            if (!is_array($l) || (int)($l['id'] ?? 0) <= 0 || !in_array((string)($l['type'] ?? ''), ['movie', 'tv', 'home'], true)) continue;
            $l['_f'] = array_map(function ($f) { return trim((string)$f, '/'); }, self::libFolders($l));
            $libs[] = $l;
            if ((int)($l['storage_id'] ?? 0) !== $ss) continue;
            $hit = false;
            foreach ($l['_f'] as $f) if ($in($old, $f) || $in($f, $old)) { $hit = true; break; }
            if (!$hit) continue;
            $ks = self::editIndex((int)$l['id']) + self::frameIndex((int)$l['id']);
            if ($ks) $src[] = [$l, $ks];
        }
        if (!$src) return 0;
        // 옮겨진 것들(새 자리에서 읽음) — 파일이면 그것 하나, 폴더면 자신 + 안의 폴더(TV 시리즈의 열쇠)와 영상
        $abs = rtrim($dstRoot, '/\\') . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $new);
        $sub = [];
        if (is_file($abs)) { if (in_array(self::extOf($new), self::VIDEO_EXT, true)) $sub[] = ''; }
        elseif (is_dir($abs)) {
            $sub[] = '';
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($abs, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST, \RecursiveIteratorIterator::CATCH_GET_CHILD);
            $t0 = microtime(true); $n = 0;
            foreach ($it as $x) {
                if ((++$n & 1023) === 0 && microtime(true) - $t0 > 20) { self::mlog('이름 바꾸기 따라가기 — 폴더가 커서 20초에서 멈춤: ' . $new); break; }
                if (!$x->isDir() && !in_array(self::extOf($x->getFilename()), self::VIDEO_EXT, true)) continue;
                $sub[] = '/' . str_replace('\\', '/', $it->getSubPathname());
            }
        }
        $map = [];   // [옛 라이브러리][새 라이브러리][옛 열쇠] = 새 열쇠
        $root = [];  // 라이브러리로 정한 폴더 자체(또는 그 위)를 옮긴 라이브러리 — 아래 $keep
        foreach ($src as [$l, $ks]) foreach ($sub as $s) {
            $k0 = self::keyOf($old . $s);
            if (!isset($ks[$k0])) continue;
            $to = 0; $p1 = $new . $s;
            if ((int)$l['storage_id'] === $ds) foreach ($l['_f'] as $f) if ($in($p1, $f) || $in($f, $old)) { $to = (int)$l['id']; if (!$in($p1, $f)) $root[$to] = true; break; }   // 같은 라이브러리 안 · 라이브러리 폴더째 옮김(폴더 설정만 고치면 이어짐)
            if (!$to) foreach ($libs as $l2) if ((int)($l2['storage_id'] ?? 0) === $ds) foreach ($l2['_f'] as $f) if ($in($p1, $f)) { $to = (int)$l2['id']; break 2; }
            if ($to) $map[(int)$l['id']][$to][$k0] = self::keyOf($p1);
        }
        $done = 0;
        foreach ($map as $a => $tos) foreach ($tos as $b => $m) $done += self::moveKeys($a, $b, $m, $a === $b && isset($root[$a]));
        return $done;
    }
    /** 고친 기록 파일을 잠그고 바꿈 — $fn(array &$c) */
    private static function editTx(int $libId, callable $fn): bool {
        $f = self::editIndexFile($libId);
        if (!is_dir(self::metaDir()) && !@mkdir(self::metaDir(), 0755, true) && !is_dir(self::metaDir())) return false;
        $lh = @fopen($f . '.lock', 'c');
        if (!$lh || !flock($lh, LOCK_EX)) { if ($lh) fclose($lh); return false; }
        unset(self::$editMemo[$libId]);
        $c = self::editIndex($libId);
        $fn($c);
        $tmp = $f . '.tmp' . getmypid();
        $ok = @file_put_contents($tmp, json_encode($c, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)) !== false && @rename($tmp, $f);
        if (!$ok) @unlink($tmp);
        flock($lh, LOCK_UN);
        fclose($lh);
        unset(self::$editMemo[$libId]);
        return $ok;
    }
    /** followPath 의 뒷부분 — 열쇠들을 옮김. 새 자리에 먼저 쓴 뒤 옛 것을 지움(중간에 멈춰도 잃지 않게) */
    //   ★ (2026-12-26 02:25, 741차 737~740차 재검토 재현) $keep: 라이브러리로 정한 폴더 자체를 옮긴 때는 옛 자리의 기록·그림도 남겨 둠 — 740차는 옮기기만 해서, 폴더 이름을 바꿨다가 되돌리면(라이브러리 설정은 그대로) 정보가 안 보였음(그전에는 보였음)
    private static function moveKeys(int $a, int $b, array $m, bool $keep = false): int {
        $ea = array_intersect_key(self::editIndex($a), $m); $n = 0;
        if ($ea) {
            $net = class_exists('MediaNet') ? MediaNet::takePins($a, $ea) : [];
            $add = [];
            foreach ($ea as $k0 => $r) {
                if (!is_array($r)) continue;
                $k0 = (string)$k0;
                if (isset($r['cast']) && is_array($r['cast'])) foreach ($r['cast'] as &$p) if (is_array($p) && isset($p['u'])) $p['u'] = str_replace('&lib=' . $a . '&key=' . $k0, '&lib=' . $b . '&key=' . $m[$k0], (string)$p['u']);   // 출연 사진 주소에 든 열쇠
                unset($p);
                $add[$m[$k0]] = $r;
            }
            $heads = $a === $b ? $m : [];   // 묶음 머리 열쇠도 — 옛 이름에 다른 파일이 들어와 머리가 되면 두 묶음이 섞이지 않게
            $was = [];
            $ok = self::editTx($b, function (array &$c) use ($add, $a, $b, $m, $heads, $keep, &$was) {
                foreach ($add as $k => $r) { if (isset($c[$k])) $was[] = (string)$k; $c[$k] = $r; }
                if ($a !== $b || $keep) return;
                foreach (array_keys($m) as $k) if (!isset($add[$k])) unset($c[$k]);
                foreach ($c as &$r) if (is_array($r) && isset($r['grp']) && isset($heads[substr((string)$r['grp'], 2)])) $r['grp'] = 'k:' . $heads[substr((string)$r['grp'], 2)];
                unset($r);
            });
            if (!$ok) return 0;
            foreach ($add as $k1 => $r) {   // 올린 그림 폴더
                $k0 = (string)array_search((string)$k1, $m, true); $d0 = self::editDir($a, $k0); $d1 = self::editDir($b, (string)$k1);
                if (!is_dir($d0)) continue;
                if ($keep) { if (!is_dir($d1)) @mkdir($d1, 0755, true); foreach (glob($d0 . '/*.jpg') ?: [] as $f) @copy($f, $d1 . '/' . basename($f)); continue; }
                if (!is_dir(dirname($d1))) @mkdir(dirname($d1), 0755, true);
                if (is_dir($d1)) { foreach (glob($d0 . '/*.jpg') ?: [] as $f) @rename($f, $d1 . '/' . basename($f)); @rmdir($d0); self::sweepEditImgs($b, (string)$k1, $r, null); }   // 덮어쓴 자리에 옛 그림이 있으면 합침(안 쓰는 것은 하루 뒤 정리)
                else @rename($d0, $d1);
            }
            if ($net) MediaNet::putPins($a, $b, $m, $net, $keep);
            if ($a !== $b) self::editTx($a, function (array &$c) use ($m) { foreach (array_keys($m) as $k) unset($c[$k]); });
            $n = count($add);
        }
        foreach (array_intersect_key(self::frameIndex($a), $m) as $k0 => $r) {   // 정한 장면
            $f0 = self::frameFile($a, (string)$k0);
            if (!is_file($f0) || !is_array($r)) continue;
            if ($keep) { if (@copy($f0, self::frameFile($b, $m[$k0]))) self::putFrame($b, $m[$k0], $r); continue; }
            if (!@rename($f0, self::frameFile($b, $m[$k0]))) continue;
            self::putFrame($b, $m[$k0], $r); self::putFrame($a, (string)$k0, null);
            if (!isset($ea[$k0])) $n++;
        }
        return $n;
    }
    /** ★ (2026-12-11 07:50, 515차 펜닐 요청 '잘못 연결이 많아 건건이 정보 고치기에서 인터넷 정보 안 씀을 해야 함 — 체크·선택해서 목록에서 일괄로 처리')
     *  여러 작품의 연결 표시를 한 번에(파일을 한 번만 씀) — off: 인터넷 정보 안 씀, auto: 안 씀·직접 고름을 풂. 다른 고친 것(글·그림·출연)은 그대로, 그림 정리 안 함(513차 [연결]과 같음) */
    /**
     * ★ (2026-12-13 00:49, 565차 펜닐 요청 '수동으로 묶음을 추가할 수도, 묶음을 뺄 수도') 묶음 직접 정하기 — 정보 고치기 기록의 grp
     *   'k:<열쇠>': 그 열쇠를 머리로 하는 수동 묶음(같은 값끼리 한 장) · '-': 자동 묶음에서 뺌 · '': 지움(자동대로)
     */
    public static function putEditGrp(int $libId, array $keys, string $val): bool {
        if ($val !== '' && $val !== '-' && !preg_match('/^k:[0-9a-f]{16}$/', $val)) return false;
        $dir = self::metaDir();
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) return false;
        $f = self::editIndexFile($libId);
        $lh = @fopen($f . '.lock', 'c');
        if (!$lh || !flock($lh, LOCK_EX)) { if ($lh) fclose($lh); return false; }
        $c = self::editIndex($libId);
        $now = time();
        foreach ($keys as $k) {
            $k = (string)$k;
            $r = isset($c[$k]) && is_array($c[$k]) ? $c[$k] : [];
            unset($r['grp']);
            if ($val !== '') $r['grp'] = $val;
            if (array_diff_key($r, ['t' => 1])) { $r['t'] = $now; $c[$k] = $r; } else unset($c[$k]);
        }
        $tmp = $f . '.tmp' . getmypid();
        $ok = @file_put_contents($tmp, json_encode($c, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)) !== false && @rename($tmp, $f);
        if (!$ok) @unlink($tmp);
        flock($lh, LOCK_UN);
        fclose($lh);
        unset(self::$editMemo[$libId]);
        return $ok;
    }
    public static function putEditNet(int $libId, array $keys, string $mode): bool {
        if (!in_array($mode, ['off', 'auto'], true)) return false;
        $dir = self::metaDir();
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) return false;
        $f = self::editIndexFile($libId);
        $lh = @fopen($f . '.lock', 'c');
        if (!$lh || !flock($lh, LOCK_EX)) { if ($lh) fclose($lh); return false; }
        $c = self::editIndex($libId);
        $now = time();
        foreach ($keys as $k) {
            $k = (string)$k;
            $r = isset($c[$k]) && is_array($c[$k]) ? $c[$k] : [];
            unset($r['pg'] /* 734차: 묶음을 따라 붙은 연결 표시 */, $r['net'], $r['pin'], $r['pin_an'], $r['pin_mt']);   // ★ (2026-12-12 23:18, 562차) 직접 고른 AniList·MetaTube 도 풂
            if ($mode === 'off') $r['net'] = 'off';
            if (!empty($r['f']) || !empty($r['poster']) || !empty($r['backdrop']) || isset($r['stills']) || isset($r['cast']) || isset($r['net']) || isset($r['grp']) || !empty($r['ft']) /* 676차 */ /* ★ (2026-12-13 00:49, 565차) 수동 묶음도 남김 */ || !empty($r['noset']) /* ★ (2026-12-13 10:16, 570차 569차 '결정 필요'·재현 — 일괄 [자동으로 다시 찾기]가 '시리즈 없음'만 있는 기록을 지웠음) */) { $r['t'] = $now; $c[$k] = $r; }
            else unset($c[$k]);
        }
        $tmp = $f . '.tmp' . getmypid();
        $ok = @file_put_contents($tmp, json_encode($c, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)) !== false && @rename($tmp, $f);
        if (!$ok) @unlink($tmp);
        flock($lh, LOCK_UN);
        fclose($lh);
        unset(self::$editMemo[$libId]);
        return $ok;
    }
    /** 기록이 쓰는 그림 번호들 */
    public static function editImgIds(?array $rec): array {
        if (!$rec) return [];
        $ids = [];
        foreach (['poster', 'backdrop'] as $k) if (!empty($rec[$k])) $ids[] = (string)$rec[$k];
        foreach ((array)($rec['stills'] ?? []) as $s) if (is_string($s) && $s !== '') $ids[] = $s;
        foreach ((array)($rec['cast'] ?? []) as $p) if (is_array($p) && !empty($p['p'])) $ids[] = (string)$p['p'];
        return $ids;
    }
    /** 안 쓰게 된 그림 지우기 — 방금 빠진 것은 바로, 올리고 저장하지 않은 것은 하루 지난 것만(다른 창에서 올리는 중일 수 있음) */
    private static function sweepEditImgs(int $libId, string $key, ?array $rec, ?array $old): void {
        $d = self::editDir($libId, $key);
        if (!is_dir($d)) return;
        $keep = array_flip(self::editImgIds($rec));
        $was = array_flip(self::editImgIds($old));
        foreach (glob($d . '/*.jpg') ?: [] as $f) {
            $id = basename($f, '.jpg');
            if (isset($keep[$id])) continue;
            if (isset($was[$id]) || $rec === null || (time() - (int)@filemtime($f)) > 86400) @unlink($f);
        }
        if ($rec === null) @rmdir($d);
    }
    /** ★ (2026-12-10 13:57, 509차 재점검 재현) 이 라이브러리에서 저장하지 않은(기록이 쓰지 않는) 하루 지난 그림 지우기 — 그림을 올릴 때 부름. 빈 폴더도 지움 */
    public static function sweepLibEdits(int $libId): void {
        $base = self::metaDir() . '/edits/' . $libId;
        if (!is_dir($base)) return;
        $c = self::editIndex($libId);
        foreach (glob($base . '/*', GLOB_ONLYDIR) ?: [] as $kd) {
            $key = basename($kd);
            $keep = array_flip(self::editImgIds(isset($c[$key]) && is_array($c[$key]) ? $c[$key] : null));
            $left = 0;
            foreach (glob($kd . '/*') ?: [] as $f) {
                $id = basename($f, '.jpg');
                if (!isset($keep[$id]) && (time() - (int)@filemtime($f)) > 86400) @unlink($f); else $left++;
            }
            if ($left === 0) @rmdir($kd);
        }
    }
    /** ★ (2026-12-19 11:34, 676차 펜닐 요청 '세부 제목이 다른 작품을 연결하면 그 제목이 굵은 제목으로 — 개선') 파일 이름 제목 — 회차 파일(회차 표시·형제 번호·숫자 이름·Part)은 시리즈 이름, 아니면 인터넷 정보를 붙이기 전 제목 */
    public static function fileTitleOf(array $it): string {
        $ft = (string)($it['file_title'] ?? ($it['title'] ?? ''));
        if (!empty($it['is_series'])) return $ft;
        $b = self::baseOf(basename(str_replace('\\', '/', (string)($it['path'] ?? ''))));
        if (!empty($it['epn']) || !empty($it['epp']) || !empty($it['ept']) || ($b !== '' && self::parseEpisode($b)[1] > 0)) {
            $es = trim(self::tidyTitle(self::dropTags((string)\MediaNet::epTitle($it))));
            if ($es !== '' && preg_match('/[\p{L}\p{N}]/u', $es)) return $es;
        }
        return $ft;
    }
    /** 목록·상세 항목에 고친 정보 입히기 */
    public static function applyEdits(int $libId, array $items): array {
        $c = self::editIndex($libId);
        if (!$c) return $items;
        foreach ($items as &$it) {
            $k = (string)($it['key'] ?? '');
            if ($k === '' || !isset($c[$k]) || !is_array($c[$k])) continue;
            $r = $c[$k];
            $gt = (string)($it['title'] ?? ''); $gp = (string)($it['tposter'] ?? '');   // ★ (2026-12-13 00:36, 564차 시험 재현 — 묶음의 한 회차에 그림(또는 제목)만 고쳐도 그 회차가 묶음에서 빠짐) 고치기 전 제목·TMDB 포스터를 묶음 판단용으로 남김(gt·gp)
            foreach ((array)($r['f'] ?? []) as $fk => $fv) {
                if (in_array($fk, self::EDIT_TEXT, true) && is_string($fv) && $fv !== '') $it[$fk] = $fv;
                elseif (in_array($fk, self::EDIT_LIST, true) && is_array($fv) && $fv) $it[$fk] = array_values(array_filter($fv, 'is_string'));
            }
            if (!empty($r['ft']) && isset($it['file_title']) /* ★ (2026-12-19 12:27, 677차 676 재점검 재현 — ft 를 켠 뒤 '인터넷 정보 안 씀'이면 칸이 숨는데 회차 제목이 파일 제목('… - S01E01 - DUAL') 대신 시리즈 이름으로 바뀌어 끌 수도 없었음) 인터넷 정보가 제목을 바꾼 때만 */ && (string)(($r['f'] ?? [])['title'] ?? '') === '') { $ftT = self::fileTitleOf($it); if ($ftT !== '') { $it['title'] = $ftT; $it['ftk'] = 1; } }   // ★ (2026-12-19 11:34, 676차 펜닐 요청 '세부 제목이 다른 작품을 연결하면 그 제목이 굵은 제목으로 — 개선') '제목은 파일 이름으로' — 연결한 작품의 포스터·줄거리는 그대로, 굵은 제목만 파일 이름(회차면 시리즈 이름). 기본 탭에서 직접 고친 제목이 먼저
            if (isset($r['grp']) && is_string($r['grp'])) $it['grp'] = $r['grp'];   // ★ (2026-12-13 00:49, 565차) 수동 묶음·뺌
            if (($r['net'] ?? '') === 'off') $it['enoff'] = 1; elseif (!empty($r['pin']) || !empty($r['pin_an']) || !empty($r['pin_mt'])) $it['epin'] = 1;   // ★ (2026-12-13 11:12, 573차 펜닐 요청 '인터넷 정보를 쓰는 상태인지 안 쓰는 상태인지 나오게') 정보 고치기의 안 씀·직접 고름
            if (!empty($r['noset'])) unset($it['set']);   // ★ (2026-12-11 14:41, 527차 펜닐 요청 '정보 고치기 시리즈 고르기 개선') '시리즈 없음'
            if (!empty($r['poster'])) { unset($it['poster'], $it['tposter']); $it['mposter'] = self::editImgUrl($libId, $k, (string)$r['poster']); }
            if ($gt !== '' && (string)($it['title'] ?? '') !== $gt) $it['gt'] = $gt;
            if ($gp !== '' && !isset($it['tposter'])) $it['gp'] = $gp;
            if (!empty($r['backdrop'])) { unset($it['fanart'], $it['landscape'], $it['tbackdrop']); $it['mbackdrop'] = self::editImgUrl($libId, $k, (string)$r['backdrop']); }
            if (isset($r['stills']) && is_array($r['stills'])) {
                unset($it['stills'], $it['tstills']);
                $it['mstills'] = [];
                foreach ($r['stills'] as $s) if (is_string($s) && $s !== '') $it['mstills'][] = self::editImgUrl($libId, $k, $s);
            }
            if (isset($r['cast']) && is_array($r['cast'])) {
                unset($it['cast'], $it['mcast']);
                $it['people'] = [];
                $it['actors'] = [];
                foreach ($r['cast'] as $p) {
                    if (!is_array($p) || (string)($p['n'] ?? '') === '') continue;
                    $u = !empty($p['p']) ? self::editImgUrl($libId, $k, (string)$p['p']) : (string)($p['u'] ?? '');
                    $it['people'][] = ['name' => (string)$p['n'], 'role' => (string)($p['r'] ?? ''), 'url' => $u];
                    $it['actors'][] = (string)$p['n'];
                }
            }
            if (!empty($r['f']) || !empty($r['poster']) || !empty($r['backdrop']) || isset($r['stills']) || isset($r['cast']) || !empty($r['noset']) || !empty($r['ft']) /* 676차 */) $it['edited'] = true;   // ★ (2026-12-10 23:09, 512차 펜닐 요청 '잘못 매칭된 것들은 정보 고치기에서 초기화한다든가 뭔가 있어야') 연결 표시(net·pin)만 있으면 '직접 고침'이 아님
        }
        unset($it);
        return $items;
    }
    /** 고치기 창에 줄 기록 — 그림 번호에 주소를 붙여서 */
    public static function editForForm(int $libId, string $key): array {
        $r = self::editRecord($libId, $key) ?? [];
        $o = ['f' => (object)((array)($r['f'] ?? [])), 'poster' => null, 'backdrop' => null, 'stills' => null, 'cast' => null];
        $o['noset'] = !empty($r['noset']);
        $o['ft'] = !empty($r['ft']);   // ★ (2026-12-19 11:34, 676차 펜닐 요청 '세부 제목이 다른 작품을 연결하면 그 제목이 굵은 제목으로 — 개선')   // ★ (2026-12-11 14:41, 527차) 시리즈 없음
        $o['net'] = ($r['net'] ?? '') === 'off' ? 'off' : ((!empty($r['pin']) || !empty($r['pin_an']) || !empty($r['pin_mt'])) ? 'pin' : 'auto');   // ★ (2026-12-10 23:09, 512차 펜닐 요청 '잘못 매칭된 것들은 정보 고치기에서 초기화한다든가 뭔가 있어야')
        $o['pin_p'] = !empty($r['pin']) ? 'tmdb' : (!empty($r['pin_an']) ? 'an' : (!empty($r['pin_mt']) ? 'mt' : ''));   // ★ (2026-12-12 23:18, 562차) 직접 고른 정보처
        foreach (['poster', 'backdrop'] as $k) if (!empty($r[$k])) $o[$k] = ['id' => (string)$r[$k], 'url' => self::editImgUrl($libId, $key, (string)$r[$k])];
        if (isset($r['stills']) && is_array($r['stills'])) { $o['stills'] = []; foreach ($r['stills'] as $s) if (is_string($s) && $s !== '') $o['stills'][] = ['id' => $s, 'url' => self::editImgUrl($libId, $key, $s)]; }
        if (isset($r['cast']) && is_array($r['cast'])) {
            $o['cast'] = [];
            foreach ($r['cast'] as $p) if (is_array($p)) $o['cast'][] = ['n' => (string)($p['n'] ?? ''), 'r' => (string)($p['r'] ?? ''), 'p' => (string)($p['p'] ?? ''), 'u' => (string)($p['u'] ?? ''),
                'url' => !empty($p['p']) ? self::editImgUrl($libId, $key, (string)$p['p']) : (string)($p['u'] ?? '')];
        }
        return $o;
    }
    public static function dropEdits(int $libId): void {
        $d = self::metaDir() . '/edits/' . $libId;
        foreach (glob($d . '/*', GLOB_ONLYDIR) ?: [] as $kd) { foreach (glob($kd . '/*') ?: [] as $f) @unlink($f); @rmdir($kd); }
        @rmdir($d);
        @unlink(self::editIndexFile($libId));
        @unlink(self::editIndexFile($libId) . '.lock');
    }
    /** 장면을 뽑을 영상의 실제 경로 — 그 항목의 영상(영화·회차·부가 영상)이고 볼 수 있을 때만(playFile 과 같은 확인) */
    public function frameSource(array $lib, string $key, string $file): ?string {
        if ($this->playFile($lib, $key, $file) === null) return null;
        $root = $this->storageRoot((int)$lib['storage_id']);
        if ($root === null) return null;
        $abs = self::absOf(realpath($root) ?: $root, $file);
        return is_file($abs) ? $abs : null;
    }

    public function playFile(array $lib, string $key, string $file): ?array {
        $sid = (int)$lib['storage_id'];
        $c = $this->scanned($lib);
        $hit = null;
        foreach ($c['items'] as $it) if (($it['key'] ?? '') === $key) { $hit = $it; break; }
        if ($hit === null || $file === '') return null;
        $size = 0;
        $ok = false;
        if (!empty($hit['is_series'])) {
            foreach ($hit['eps'] ?? [] as $e) if ((string)$e['path'] === $file) { $ok = true; $size = (int)$e['size']; break; }
        } else {
            if ((string)$hit['path'] === $file) { $ok = true; $size = (int)$hit['size']; }
            elseif (in_array($file, $hit['extras'] ?? [], true)) $ok = true;
        }
        if (!$ok || !$this->itemAllowed($sid, $file, false)) return null;
        $root = $this->storageRoot($sid);
        if ($root === null) return null;
        $realRoot = realpath($root) ?: $root;
        $dir = self::parentOf($file);
        if ($size <= 0) $size = (int)@filesize(self::absOf($realRoot, $file));
        // ★ (2026-12-06 15:54, 409차 펜닐 요청) 자막 찾는 규칙을 탐색기 미리보기(app.js 자막 검색)와 같게 — 확장자 srt·smi·sami·vtt·ass·ssa,
        //   이름은 NFC 로 맞춰 비교, 같은 이름 / 앞부분이 같고 바로 뒤가 구분자(. - _ 공백 [ ()이거나 숫자가 이어지지 않는 것(예: '영화.ko.srt', '영화.1080p.mkv' 에 '영화.srt',
        //   'Episode 1' 에 'Episode 10.srt' 는 아님). 종전엔 '같은 이름'과 '이름.' 으로 시작하는 것만이었음. 고르는 순서는 화면(subOrder)이 탐색기와 같게 정함
        $nfc = function (string $x): string { return class_exists('Normalizer') ? (\Normalizer::normalize($x, \Normalizer::FORM_C) ?: $x) : $x; };
        $base = $nfc(self::lower(self::baseOf(basename($file))));
        $sepM = function (string $c): bool { return $c === '.' || $c === '-' || $c === '_' || $c === ' ' || $c === '[' || $c === '('; };
        $numCut = function (string $long, string $short): bool { return $short !== '' && ctype_digit(substr($short, -1)) && ctype_digit(substr($long, strlen($short), 1)); };
        $subs = [];
        $h = @opendir($dir === '' ? $realRoot : self::absOf($realRoot, $dir));
        if ($h) {
            while (($n = readdir($h)) !== false) {
                if ($n === '.' || $n === '..' || $n[0] === '.' || !mb_check_encoding($n, 'UTF-8')) continue;
                $ext = self::extOf($n);
                if (!in_array($ext, ['srt', 'smi', 'sami', 'vtt', 'ass', 'ssa'], true)) continue;   // .sub(그림 자막)는 글자로 못 읽음 — 탐색기와 같은 목록
                $sb = $nfc(self::lower(self::baseOf($n)));
                if ($sb !== '' && $base !== '' && ($sb === $base
                    || (strpos($sb, $base) === 0 && ($sepM(substr($sb, strlen($base), 1)) || !$numCut($sb, $base)))
                    || (strpos($base, $sb) === 0 && ($sepM(substr($base, strlen($sb), 1)) || !$numCut($base, $sb))))) {
                    $sp = self::join($dir, $n);
                    if (!$this->isHidden($sid, $sp)) $subs[] = ['name' => $n, 'ext' => $ext, 'path' => $sp];
                }
                if (count($subs) >= 20) break;
            }
            closedir($h);
        }
        usort($subs, function ($a, $b) { return strcmp($a['name'], $b['name']); });
        return ['path' => $file, 'size' => $size, 'storage_id' => $sid, 'subtitles' => $subs];
    }

    /** 이어보기 — video_progress 기록 중 이 사용자에게 보이는 라이브러리 항목(최근 순, 12개) */
    public function continueWatching(int $userId, array $libs, int $limit = 12): array {   // ★ (2026-12-15 01:55, 599차 펜닐 요청 '미디어 이어보기/새로추가/골라보기 · 음악 최근 들은 앨범/새로추가/오늘의 앨범 — 기준 날짜·개수를 라이브러리 공통 설정에서 조정' · 펜닐 결정: 공통 설정 안 [홈 화면 ›], 날짜 기준은 둘 다 고르게·기본 '들어온 날') 개수(홈 화면 설정 — 종전 12 고정)
        $rows = array_filter($this->db->load('video_progress'), function ($r) use ($userId) { return is_array($r) && (int)($r['user_id'] ?? 0) === $userId; });
        usort($rows, function ($a, $b) { return strcmp((string)($b['updated_at'] ?? ''), (string)($a['updated_at'] ?? '')); });
        $index = [];
        foreach ($libs as $lib) {
            $sid = (int)$lib['storage_id'];
            $c = $this->scanned($lib);
            foreach ($c['items'] as $it) {
                if (!empty($it['is_series'])) {
                    foreach ($it['eps'] ?? [] as $e) $index[$sid . '|' . $e['path']] = [$lib, $it, $e];
                } else {
                    $index[$sid . '|' . $it['path']] = [$lib, $it, null];
                }
            }
        }
        $out = [];
        $seenK = [];
        $hasNew = [];
        foreach ($rows as $r) { $rawP = (string)($r['path'] ?? ''); if ($rawP !== ltrim($rawP, '/')) $hasNew[(int)($r['storage_id'] ?? 0) . '|' . ltrim($rawP, '/')] = true; }
        foreach ($rows as $r) {
            // ★ (2026-12-06 16:15, 410차) 탐색기와 같은 모양('/' 로 시작 — 지금 두 플레이어가 쓰는 기록)으로 맞춰 찾고, 같은 파일에 그 모양이 있으면 종전 미디어 모양('/' 없음)은 건너뜀
            $rawP = (string)($r['path'] ?? '');
            $k = (int)($r['storage_id'] ?? 0) . '|' . ltrim($rawP, '/');
            if (!isset($index[$k]) || isset($seenK[$k]) || ($rawP === ltrim($rawP, '/') && isset($hasNew[$k]))) continue;
            $seenK[$k] = true;
            [$lib, $it, $e] = $index[$k];
            $sid = (int)$lib['storage_id'];
            $file = $e ? (string)$e['path'] : (string)$it['path'];
            if (!$this->itemAllowed($sid, $file, false)) continue;
            $o = ['lib' => (int)$lib['id'], 'key' => $it['key'], 'title' => $it['title'], 'path' => $file, 'storage_id' => $sid,
                  'pos' => (float)($r['pos'] ?? 0), 'dur' => (float)($r['dur'] ?? 0), 'lib_type' => $lib['type']];
            if ($e) { $o['ep_title'] = $e['title']; $o['season'] = $e['season']; $o['episode'] = $e['episode']; if (!empty($e['thumb'])) $o['thumb'] = $e['thumb']; }
            // ★ (2026-12-25 13:24, 733차 펜닐 제보 '묶음으로 되었을 때 이어보기 제목이 몇 화·파일명이 아니라 묶음 대표 제목으로만 나옴')
            //   영화·홈 비디오의 회차 파일도 몇 화인지(eg)·시리즈 이름(es)을 같이 보냄(목록과 같은 MediaNet::markEp). 회차 표식은 '제목은 파일 이름으로'(fileTitleOf)가 목록과 같게 읽도록
            if (!$e) { $m1 = \MediaNet::markEp([$it])[0]; foreach (['eg', 'es', 'epn', 'epp', 'ept', 'epo'] as $ek) if (isset($m1[$ek])) $o[$ek] = $m1[$ek]; }
            if (!empty($it['fanart'])) $o['fanart'] = $it['fanart'];
            if (!empty($it['poster'])) $o['poster'] = $it['poster'];
            $out[] = $o;
            if (count($out) >= max(1, $limit)) break;
        }
        return $out;
    }
}

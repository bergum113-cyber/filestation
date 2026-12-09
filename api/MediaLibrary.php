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
        return $this->secMemo[$sec] = $out;
    }
    private $secMemo = [];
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
        $row = ['name' => $name, 'type' => $type, 'label' => $label, 'storage_id' => $sid, 'path' => $path, 'more_paths' => array_values(array_slice($paths, 1)), 'refresh' => $refresh, 'group' => $group, 'net' => $net];   // ★ (2026-12-07 17:57, 430차 펜닐 요청)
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
                return $c;
            }
            if ($st === 0) return $c;
            if ($st === 1 && $this->allowStale && !$refresh) { $this->staleIds[(int)$lib['id']] = true; return $c; }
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
            if (!$force && is_file($f) && (int)@filemtime($f) !== $m0 && $this->cacheState($lib, $sig, $c2, false) === 0) { self::mlog('lib' . (int)$lib['id'] . ' 잠금 ' . self::sec($tLk) . ' 기다림 → 다른 요청이 막 읽은 목록 사용'); return $c2; }   // 기다리는 동안 다른 요청이 새로 읽음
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
                        $node['files'][$n] = [(int)@filesize($full), (int)@filemtime($full)];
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
    public static function parseName(string $base): array {
        $res = '';
        if (preg_match('/(?<![0-9])(2160p|4k|uhd|1440p|1080[pi]|720p|576p|480p)(?![0-9a-z])/i', $base, $m)) {
            $r = strtolower($m[1]);
            $res = ($r === '4k' || $r === 'uhd') ? '2160p' : ($r === '1080i' ? '1080p' : $r);
        }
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
        if ($title === '') $title = $base;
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
            $folderName = $segs ? end($segs) : '';
            foreach ($mains as $n => $st) {
                $base = self::baseOf($n);
                $lb = self::lower($base);
                $rel = self::join($dir, $n);
                [$title, $year, $res] = self::parseName($base);
                // 폴더 하나에 영화 하나면 폴더 이름('밤의 정원 (2021)')이 보통 더 깔끔함
                if (!$home && $single && $folderName !== '' && $dir !== (string)$lib['path']) {
                    [$ft, $fy] = self::parseName($folderName);
                    if ($fy > 0 || $year === 0) { $title = $ft; if ($fy > 0) $year = $fy; }
                }
                $it = ['key' => self::keyOf($rel), 'path' => $rel, 'title' => $title, 'year' => $year, 'res' => $res,
                       'size' => $st[0], 'mtime' => $st[1], 'ext' => self::extOf($n)];
                // 그림: '<이름>-poster' · '<이름>' · (폴더에 영화 하나면) poster·folder·cover·movie
                $pNames = [$lb . '-poster', $lb];
                if ($single) $pNames = array_merge($pNames, ['poster', 'folder', 'cover', 'movie']);
                $poster = self::findImg($node['files'], $pNames);
                if ($poster !== '') $it['poster'] = self::join($dir, $poster);
                $fNames = [$lb . '-fanart', $lb . '-backdrop'];
                if ($single) $fNames = array_merge($fNames, ['fanart', 'backdrop', 'background']);
                $fan = self::findImg($node['files'], $fNames);
                if ($fan !== '') $it['fanart'] = self::join($dir, $fan);
                // nfo: '<이름>.nfo' 또는(영화 하나 폴더) movie.nfo
                $nfo = '';
                foreach ($node['files'] as $fn => $_) {
                    if (self::extOf($fn) !== 'nfo') continue;
                    $fb = self::lower(self::baseOf($fn));
                    if ($fb === $lb || ($single && $fb === 'movie')) { $nfo = $fn; if ($fb === $lb) break; }
                }
                if ($nfo !== '') {
                    $meta = self::readNfo(self::absOf($realRoot, self::join($dir, $nfo)));
                    if (!empty($meta['title'])) $it['title'] = $meta['title'];
                    if (!empty($meta['year'])) $it['year'] = $meta['year'];
                    foreach (['genres', 'runtime', 'rating', 'mpaa'] as $k) if (isset($meta[$k])) $it[$k] = $meta[$k];
                    $it['nfo'] = self::join($dir, $nfo);
                }
                if ($single && $extras) $it['extras'] = array_slice($extras, 0, 30);
                $items[] = $it;
            }
        }
        return $items;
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
                       'size' => (int)$st[0], 'mtime' => (int)$st[1], 'ext' => self::extOf($n)];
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
                $size = 0; $mtime = 0;
                foreach ($tracks as &$tr) {
                    $size += $tr['size']; $mtime = max($mtime, $tr['mtime']);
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
                if ($various) $it['various'] = 1;
                if (self::logOn()) { $this->dbg['mf'][$albumDir]['al'][] = $title . '(' . count($tracks) . '곡)'; }   // ★ (2026-12-07 23:17, 438차 펜닐 요청)
                if ($albumTag !== '') $it['src_tag'] = 1;
                // 표지: 앨범 이름 그림 → cover·folder·front·albumart
                $imgs = [];
                foreach ($files as $n => [$d, $_]) if (in_array(self::extOf($n), self::IMG_EXT, true)) $imgs[$n] = $d;
                $cover = self::findImg(array_fill_keys(array_keys($imgs), 1), array_merge($many ? [self::lower($title)] : [], ['cover', 'folder', 'front', 'albumart', 'albumartlarge', 'album', 'albumartsmall', self::lower($title)]));
                if ($cover === '' && !$many && count($imgs) === 1) $cover = (string)array_key_first($imgs);
                if ($cover !== '') $it['cover'] = self::join($imgs[$cover], $cover);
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
        if (preg_match('/s(\d{1,2})[ ._-]?e(\d{1,3})/i', $base, $m)) return [(int)$m[1], (int)$m[2]];
        if (preg_match('/(?<![0-9])(\d{1,2})x(\d{2,3})(?![0-9])/i', $base, $m)) return [(int)$m[1], (int)$m[2]];
        if (preg_match('/(?:^|[ ._\-\[])(?:ep?|episode)[ ._-]?(\d{1,3})(?![0-9])/i', $base, $m)) return [0, (int)$m[1]];
        if (preg_match('/제?\s*(\d{1,3})\s*(?:화|회)/u', $base, $m)) return [0, (int)$m[1]];
        return [0, 0];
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
                    [$t] = self::parseName(preg_replace('/[ ._-]*(s\d{1,2}[ ._-]?e\d{1,3}|\d{1,2}x\d{2,3}|e\d{1,3}|제?\s*\d{1,3}\s*[화회]).*$/iu', '', $base));
                    $sKey = self::join($libPath, '#' . self::lower($t));
                    $sName = $t;
                }
                [$se, $ep] = self::parseEpisode($base);
                if ($se === 0 && count($segs) >= 2) { $ds = self::seasonFromDir($segs[count($segs) - 1]); if ($ds >= 0) $se = $ds; }
                if ($se === 0 && $ep > 0) $se = 1;
                $rel = self::join($dir, $n);
                $e = ['key' => self::keyOf($rel), 'path' => $rel, 'season' => $se, 'episode' => $ep, 'title' => $base, 'size' => $st[0], 'mtime' => $st[1]];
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
            usort($eps, function ($a, $b) { return [$a['season'], $a['episode'], $a['path']] <=> [$b['season'], $b['episode'], $b['path']]; });
            $size = 0; $mt = 0; $seasons = [];
            foreach ($eps as $e) { $size += $e['size']; $mt = max($mt, $e['mtime']); $seasons[$e['season']] = 1; }
            $it = ['key' => self::keyOf($sKey), 'path' => $s['dir'], 'is_series' => true, 'series_folder' => $s['is_folder'], 'title' => $title, 'year' => $year,
                   'size' => $size, 'mtime' => $mt, 'episodes' => count($eps), 'seasons' => count($seasons)];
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
        if (!$c) return $items;
        foreach ($items as &$it) {
            $k = (string)($it['key'] ?? '');
            if ($k !== '' && isset($c[$k]) && is_file(self::frameFile($libId, $k))) $it['cframe'] = 'api.php?action=media_frame&lib=' . $libId . '&key=' . rawurlencode($k) . '&v=' . (int)($c[$k]['t'] ?? 0);
        }
        unset($it);
        return $items;
    }
    public static function dropFrames(int $libId): void {
        foreach (glob(self::metaDir() . '/frames/' . $libId . '_*.jpg') ?: [] as $f) @unlink($f);
        @unlink(self::frameIndexFile($libId));
        @unlink(self::frameIndexFile($libId) . '.lock');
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
    public function continueWatching(int $userId, array $libs): array {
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
            if (!empty($it['fanart'])) $o['fanart'] = $it['fanart'];
            if (!empty($it['poster'])) $o['poster'] = $it['poster'];
            $out[] = $o;
            if (count($out) >= 12) break;
        }
        return $out;
    }
}

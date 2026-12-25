<?php
require_once __DIR__ . '/php_version_check.php';
/**
 * 공유 링크 접근 페이지
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lang.php';

// 세션 시작 (비밀번호 인증 유지용)
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// CSP nonce 생성
$cspNonce = base64_encode(random_bytes(16));

$currentLang = getLang();

// 보안 헤더 (다운로드/스트리밍 요청 시 최소화)
if (isset($_GET['download'])) {
    header('X-Frame-Options: SAMEORIGIN');
} else {
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('X-XSS-Protection: 1; mode=block');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header("Content-Security-Policy: default-src 'self'; script-src 'self' 'nonce-{$cspNonce}' blob: https://cdnjs.cloudflare.com; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; media-src 'self' blob:; frame-ancestors 'self';");
}

// ★ (2026-11-01 09:44, 38차 점검) ?t[]=x · password[]=x 처럼 배열로 오면 string 매개변수에서 TypeError(500) → 문자열일 때만 받음(아니면 빈 값/없음)
$token = is_string($_GET['t'] ?? null) ? $_GET['t'] : '';
$password = is_string($_POST['password'] ?? null) ? $_POST['password'] : null;
$download = isset($_GET['download']);

if (empty($token)) {
    http_response_code(400);
    exit(__('share_invalid_access'));
}

// 세션에서 이전 인증 여부 확인
if (!$password && !empty($_SESSION['share_authenticated'][$token])) {
    // 세션 인증 완료 — 비밀번호 불필요 (accessShare에서 세션 체크)
}

$shareManager = new ShareManager();
// ★ (2026-10-31 13:19, 34차 후속 개선) 비밀번호 공유면 커버·가사의 '없음(204)' 을 캐시하지 않고(권한 실패도 204 라 비밀번호를 다시 넣어도 7~30일 안 나오던 것), 성공 응답도 private 로
$__shRow = JsonDB::getInstance()->find('shares', ['token' => (string)$token]); $__shPw = !empty($__shRow['password']); $__shPrivPub = $__shPw ? 'private' : 'public';

// 공유 MP3 ID3 커버 요청 — 가벼운 응답이라 우선 처리 (HLS stop 패턴)
if (isset($_GET['cover']) && $_GET['cover'] === '1') {
    // ★ 세션 락 즉시 해제 — 병렬 트랙 변경 요청이 직렬로 처리되는 것 방지
    //   메인 audio_cover/audio_lyrics와 동일 패턴
    session_write_close();
    
    $coverPassword = $_POST['password'] ?? $_GET['password'] ?? null;
    if (!is_string($coverPassword)) $coverPassword = null;   // ★ (2026-11-01 09:44, 38차 점검) 배열이면 getShareCover(?string) TypeError(500) — 위 $token·$password 와 같게
    
    // 폴더 stream 공유: ?file=basename 으로 트랙별 커버 요청
    $coverSubFile = isset($_GET['file']) ? (string)$_GET['file'] : null;
    
    // PHP 자동 캐시 헤더 제거 (audioCover와 동일 패턴)
    while (ob_get_level()) ob_end_clean();
    header_remove('Cache-Control');
    header_remove('Expires');
    header_remove('Pragma');
    
    $cover = $shareManager->getShareCover($token, $coverPassword, $coverSubFile);
    if (!$cover) {
        // 커버 없음 또는 권한 실패 → 204 (콘솔 빨간 에러 방지)
        http_response_code(204);
        header($__shPw ? 'Cache-Control: no-store' : 'Cache-Control: public, max-age=604800');
        exit;
    }
    
    // 캐시 ETag (캐시 키에 mtime 포함이라 immutable)
    // ★ (2026-09-23) &sz=512 — 줄인 커버(탐색기 audio_cover 와 같은 함수·같은 규칙). 512 만 허용, 없으면 원본(종전).
    //   원본이 이미 작거나 줄이기에 실패하면 원본을 그대로 보낸다. 캐시 키는 파일 이름에 쓰므로 16진수 형식만 받는다.
    if ((int)($_GET['sz'] ?? 0) === 512 && preg_match('/^[a-f0-9]{32,40}$/', (string)($cover['cache_key'] ?? ''))) {
        require_once __DIR__ . '/api/FileManager.php';
        $rzDir = (defined('DATA_PATH') ? DATA_PATH : (__DIR__ . '/data')) . '/thumbcache/share_audio';
        if (!is_dir($rzDir)) @mkdir($rzDir, 0755, true);
        $rz = FileManager::resizedCover($cover['data'], $rzDir . '/' . $cover['cache_key'] . '.w512.jpg', 512);
        if ($rz) $cover = ['mime' => $rz['mime'], 'data' => $rz['data'], 'cache_key' => $cover['cache_key'] . '-w512'];
    }
    $etag = '"' . $cover['cache_key'] . '"';
    if (isset($_SERVER['HTTP_IF_NONE_MATCH']) && trim($_SERVER['HTTP_IF_NONE_MATCH']) === $etag) {
        http_response_code(304);
        header('ETag: ' . $etag);
        header('Cache-Control: ' . $__shPrivPub . ', max-age=2592000, immutable');
        exit;
    }
    
    header('Content-Type: ' . $cover['mime']);
    header('Content-Length: ' . strlen($cover['data']));
    header('ETag: ' . $etag, true);
    header('Cache-Control: ' . $__shPrivPub . ', max-age=2592000, immutable', true);
    echo $cover['data'];
    exit;
}

/*
// ★ 클라이언트 디버그 로그 수신 (펜닐님 진단용 — 임시) — 주석처리됨 (다음 디버깅 위해 보존)
if (isset($_GET['debug_log']) && $_GET['debug_log'] === '1') {
    while (ob_get_level()) ob_end_clean();
    
    $_dbgDir = __DIR__ . '/data/debug';
    if (!is_dir($_dbgDir)) @mkdir($_dbgDir, 0755, true);
    $_dbgFile = $_dbgDir . '/folder_stream_debug.log';
    
    $_msg = $_POST['msg'] ?? '';
    $_data = $_POST['data'] ?? '';
    @file_put_contents(
        $_dbgFile,
        '[' . date('Y-m-d H:i:s') . '] ' . $_msg . ($_data ? ' | ' . $_data : '') . "\n",
        FILE_APPEND
    );
    
    header('Content-Type: application/json');
    echo json_encode(['success' => true]);
    exit;
}
*/

// 공유 MP3 가사 요청 — 세션 인증 통과 (URL 비번 비포함, getShareCover와 동일 패턴)
if (isset($_GET['lyrics']) && $_GET['lyrics'] === '1') {
    // ★ 세션 락 즉시 해제 — 병렬 트랙 변경 요청이 직렬로 처리되는 것 방지
    //   메인 audio_lyrics와 동일 패턴 (api.php:5806)
    session_write_close();
    
    while (ob_get_level()) ob_end_clean();
    header_remove('Cache-Control');
    header_remove('Expires');
    header_remove('Pragma');
    
    // 폴더 stream 공유: ?file=basename 으로 트랙별 가사 요청
    $lyricsSubFile = isset($_GET['file']) ? (string)$_GET['file'] : null;
    
    $lyrics = $shareManager->getShareLyrics($token, null, $lyricsSubFile);
    
    // ★ v 파라미터 있을 때 (mtime 기반) immutable 적용 — 같은 URL은 영원히 동일 응답
    //   v 파라미터 없는 단일 파일 케이스는 짧은 캐시 유지 (호환성)
    $hasVersion = isset($_GET['v']) && $_GET['v'] !== '';
    
    // ★ (2026-11-02 10:28, 42차 점검) v 가 있어도 immutable 30일을 쓰지 않음 — v 는 음악 파일 시각인데 가사는 대부분 옆의 .lrc/.txt 에서 나와,
    //   짝 파일을 넣거나 고쳐도 주소가 같아 '가사 없음(204)'·옛 가사가 30일 동안 남았음. 탐색기 audio_lyrics 와 같게 204 는 300초, 가사는 3600초(v 없는 경우와 같음)
    if (!$lyrics) {
        // 가사 없음 → 204 (조용히 fallback)
        http_response_code(204);
        header($__shPw ? 'Cache-Control: no-store' : 'Cache-Control: public, max-age=300', true);
        exit;
    }
    
    // JSON 응답 (LRC 텍스트 + 메타)
    header('Content-Type: application/json; charset=utf-8', true);
    header('Cache-Control: ' . $__shPrivPub . ', max-age=3600', true);
    echo json_encode([
        'source' => $lyrics['source'],     // 'lrc' | 'uslt' | 'txt'
        'synced' => $lyrics['synced'],     // true = LRC 시간태그 있음, false = 정적
        'text' => $lyrics['text'],
        'language' => $lyrics['language'] ?? null,
    ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);   // ★ (2026-11-02 08:58, 41차 점검) 깨진 바이트(ID3 언어 3바이트 등) 하나면 false → 빈 본문 200 이 30일 immutable 로 캐시됐음. 대체 문자로
    exit;
}

// HLS stop 요청 — 인증 없이 즉시 처리 (탭 닫기 시 sendBeacon)
if ($download && isset($_GET['hls']) && ($_GET['hls_action'] ?? '') === 'stop') {
    $sessionId = preg_replace('/[^a-zA-Z0-9_-]/', '', $_GET['session'] ?? $_POST['session'] ?? '');
    if ($sessionId) {
        $dataDir = defined('DATA_PATH') ? DATA_PATH : (__DIR__ . '/data');
        $sessionDir = $dataDir . '/hls_sessions/' . $sessionId;
        // ★ (2026-11-01 17:18, 40차 점검) 토큰이 맞는지·세션이 이 공유의 것인지 안 보고 끄고 지워, 39차 hlsShareSessionOwned 확인이 화면 경로에선 안 쓰였고
        //   다른 공유·탐색기의 변환도 끌 수 있었음 → 있는 공유 토큰이고 meta.json 의 share_path 가 이 공유 경로(폴더면 그 아래)일 때만 처리(FileManager::hlsShareSessionOwned 와 같은 비교)
        $__stOwned = false;
        if (is_array($__shRow) && is_dir($sessionDir)) {
            for ($_w = 0; $_w < 10 && !is_file($sessionDir . '/meta.json'); $_w++) usleep(100000);
            $__stMeta = null;
            for ($_r = 0; $_r < 5; $_r++) { $__stMeta = @json_decode((string)@file_get_contents($sessionDir . '/meta.json'), true); if (is_array($__stMeta)) break; usleep(50000); }
            $__stBase = (new Storage())->getRealPath((int)($__shRow['storage_id'] ?? 0));
            if (is_array($__stMeta) && is_string($__stMeta['share_path'] ?? null) && $__stMeta['share_path'] !== '' && $__stBase) {
                $__stRoot0 = $__stBase . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, (string)($__shRow['file_path'] ?? ''));
                $__stSp = realpath($__stMeta['share_path']) ?: $__stMeta['share_path'];
                $__stRoot = realpath($__stRoot0) ?: $__stRoot0;
                if (DIRECTORY_SEPARATOR === '\\') { $__stSp = strtolower(str_replace('/', '\\', $__stSp)); $__stRoot = strtolower(str_replace('/', '\\', $__stRoot)); }
                $__stOwned = ($__stSp === $__stRoot) || (is_dir($__stRoot0) && strpos($__stSp, rtrim($__stRoot, '/\\') . DIRECTORY_SEPARATOR) === 0);
            }
        }

        if ($__stOwned) {
            $pidFile = $sessionDir . '/pid.txt';
            $pid = 0;
            if (file_exists($pidFile)) {
                $pid = (int)file_get_contents($pidFile);
                if ($pid > 0 && !FileManager::hlsPidIsOurs($pid, $sessionId)) $pid = 0;   // ★ (2026-11-01 01:29, 35차 전체 점검) 다른 프로세스가 받은 PID 면 죽이지 않음(탐색기 hlsCleanup 과 같게)
            } else {
                if (PHP_OS_FAMILY === 'Windows') {
                    $wmic = @shell_exec('wmic process where "name=\'ffmpeg.exe\'" get processid,commandline /format:csv 2>NUL');
                    if ($wmic) {
                        foreach (explode("\n", $wmic) as $line) {
                            if (strpos($line, $sessionId) !== false && preg_match('/,(\d+)\s*$/', trim($line), $pm)) {
                                $pid = (int)$pm[1]; break;
                            }
                        }
                    }
                    // ★ (2026-11-14 21:38, 135차 펜닐 결정 '문제가 없이 개선' — wmic 없는 Windows) wmic 이 없으면 위가 늘 비어 pid.txt 가 없는 공유 세션의 ffmpeg 를 끄지 못했음 →
                    //   탐색기 HLS(35·36차)와 같은 Get-CimInstance 명령으로 세션 ID 가 명령줄에 있는 ffmpeg 하나. 세션 ID 는 위에서 [a-zA-Z0-9_-] 만 남김
                    if ($pid <= 0 && $sessionId !== '' && !FileManager::winHasWmic()) {
                        $psOutS = @shell_exec('powershell -NoProfile -Command "Get-CimInstance Win32_Process -Filter \\"Name = \'ffmpeg.exe\'\\" | Where-Object { $_.CommandLine -like \'*' . $sessionId . '*\' } | Select-Object -First 1 -ExpandProperty ProcessId" 2>NUL');
                        if ($psOutS && preg_match('/^\d+$/', trim($psOutS))) $pid = (int)trim($psOutS);
                    }
                } else {
                    // ★ (2026-11-01 09:44, 38차 점검) pgrep -f 는 자기를 실행한 sh -c 의 명령줄(세션 ID 포함)도 잡아, ffmpeg 가 없어도 sh PID 를 확인 없이 kill 했음
                    //   → 결과 중 실행 파일 이름이 ffmpeg 이고 hlsPidIsOurs(35차) 를 통과한 PID 만 씀. /proc 가 없어 확인할 수 없으면 죽이지 않음(세션 폴더 정리는 그대로)
                    foreach (preg_split('/\s+/', trim((string)@shell_exec('pgrep -f "' . $sessionId . '" 2>/dev/null'))) as $_pgPid) {
                        $_pgPid = (int)$_pgPid;
                        if ($_pgPid <= 0 || $_pgPid === getmypid()) continue;
                        $_pgCl = @file_get_contents('/proc/' . $_pgPid . '/cmdline');
                        if ($_pgCl === false) continue;
                        if (stripos(basename((string)strtok($_pgCl, "\0")), 'ffmpeg') !== false && FileManager::hlsPidIsOurs($_pgPid, $sessionId)) { $pid = $_pgPid; break; }
                    }
                }
            }
            
            if ($pid > 0) {
                if (PHP_OS_FAMILY === 'Windows') {
                    @exec("taskkill /PID $pid /F /T 2>NUL");
                } else {
                    // posix_kill → exec → shell_exec → popen 순서로 fallback
                    if (function_exists('posix_kill')) {
                        @posix_kill($pid, 9);
                    } elseif (function_exists('exec') && !in_array('exec', array_map('trim', explode(',', @ini_get('disable_functions') ?: '')))) {
                        @exec("kill -9 $pid 2>/dev/null");
                    } elseif (function_exists('shell_exec') && !in_array('shell_exec', array_map('trim', explode(',', @ini_get('disable_functions') ?: '')))) {
                        @shell_exec("kill -9 $pid 2>/dev/null");
                    } else {
                        $ph = @popen("kill -9 $pid 2>/dev/null", 'r');
                        if (is_resource($ph)) @pclose($ph);
                    }
                }
                usleep(500000);
            }
            
            for ($retry = 0; $retry < 3; $retry++) {
                // ★ (2026-11-11 01:12, 70차) 같은 세션 stop 이 동시에 두 번 오면 먼저 온 요청이 폴더를 지운 뒤 늦은 요청의 DirectoryIterator 가 예외 → 500 이었음(정리는 정상) → 이미 없으면 그만
                if (!is_dir($sessionDir)) break;
                try {
                    foreach (new DirectoryIterator($sessionDir) as $f) {
                        if (!$f->isDot()) @unlink($f->getPathname());
                    }
                } catch (\Throwable $e) { if (!is_dir($sessionDir)) break; }
                if (@rmdir($sessionDir)) break;
                usleep(500000);
            }
        }
    }
    header('Content-Type: application/json');
    echo json_encode(['success' => true]);
    exit;
}

// 다운로드 요청
if ($download) {
    // 세션 락 해제 (트랜스코딩 장시간 실행 시 다른 요청 블로킹 방지)
    session_write_close();
    $shareManager->downloadShare($token, $password);
    exit;
}

// 공유 정보 확인
$result = $shareManager->accessShare($token, $password);
// ★ (2026-10-29 21:56, 24차 점검) 공유 링크 방문을 활동 기록('공유 접근')에 남김 — 종전엔 이 기록을 남기는 곳이 화면에서 부르지 않는 api.php share_access 뿐이라
//   관리자 활동 기록의 '공유 접근' 필터가 늘 비어 있었음. 페이지를 열 때만(내려받기·스트리밍 같은 하위 요청은 아님)
// ★ (2026-10-30 01:54, 26차 점검) 같은 공유를 같은 사람이 짧은 사이에 다시 열면(트랙 넘기기·새로고침·자동 다음 재생 등) 기록하지 않음 — 세션은 30분, 쿠키 없는 반복 요청은
//   주소(IP)+공유별 60초. 종전엔 열 때마다 한 줄씩 써서, 링크만 있으면 반복 접속으로 활동 기록(최대 1만 건)의 관리자 기록을 밀어낼 수 있었음
$_saSkip = false;
if (!empty($result['success'])) {
    $_saNow = time();
    if (!empty($_SESSION['share_visit_logged'][$token]) && $_saNow - (int)$_SESSION['share_visit_logged'][$token] < 1800) $_saSkip = true;
    $_saThr = (defined('DATA_PATH') ? DATA_PATH : (__DIR__ . '/data')) . '/rate_limits';
    // ★ (2026-11-01 09:44, 38차 점검) REMOTE_ADDR 기준이라 프록시·CF 뒤에선 모두 같은 주소 → 서로 다른 방문자의 첫 방문이 60초 안에 겹치면 한 건만 남았음. 공유 비밀번호 횟수(34차)와 같은 Auth::getCurrentIP 기준으로
    $_saThrFile = $_saThr . '/share_visit_' . md5((string)(new Auth())->getCurrentIP() . '|' . $token);
    if (!$_saSkip && is_file($_saThrFile) && $_saNow - (int)@filemtime($_saThrFile) < 60) $_saSkip = true;
    if (!$_saSkip) {
        $_SESSION['share_visit_logged'][$token] = $_saNow;
        if (is_dir($_saThr) || @mkdir($_saThr, 0755, true)) @touch($_saThrFile);
        if (mt_rand(1, 100) === 1) { foreach ((@glob($_saThr . '/share_visit_*') ?: []) as $_saOld) { if (@filemtime($_saOld) < $_saNow - 3600) @unlink($_saOld); } }   // ★ (2026-10-30 02:21, 26차 재검토) 오래된 억제 표시 정리
    }
}
if (!empty($result['success']) && !$_saSkip) {
    try {
        $_saRec = JsonDB::getInstance()->find('shares', ['token' => $token]);
        if ($_saRec) {
            // ★ (2026-10-29 22:39, 24차 점검) 사용자 정보를 직접 넘김(세션 검사·만료 처리를 타지 않게 — 만료 세션 정리가 공유 비밀번호 인증을 지웠음)
            $_saUid = (int)($_SESSION['user_id'] ?? 0);
            $_saUser = $_saUid > 0 ? (JsonDB::getInstance()->find('users', ['id' => $_saUid]) ?: null) : null;
            (new ActivityLog(JsonDB::getInstance(), new Auth()))->log(ActivityLog::TYPE_SHARE_ACCESS, [
                'user_id' => $_saUser ? $_saUid : 0,
                'username' => $_saUser ? (string)($_saUser['username'] ?? 'guest') : 'guest',
                'display_name' => $_saUser ? (string)($_saUser['display_name'] ?? ($_saUser['username'] ?? 'Guest')) : 'Guest',
                'storage_id' => (int)($_saRec['storage_id'] ?? 0),
                'path' => (string)($_saRec['file_path'] ?? ''),
                'filename' => basename(str_replace('\\', '/', (string)($_saRec['file_path'] ?? ''))),
                // ★ (2026-11-02 09:01, 41차 점검) 토큰 원문이 활동 기록에 남아 '로그인 기록' 권한 부관리자가 남의 공유 링크(비밀번호 없는 공유는 토큰만으로 열림)를 열 수 있었음 → 앞 6자 + '…' 만(어느 공유인지는 path 로 구분)
                'details' => 'Token: ' . substr((string)$token, 0, 6) . '…' . (isset($_GET['file']) ? ' / ' . basename((string)$_GET['file']) : '')
            ]);
        }
    } catch (\Throwable $e) {}
}
$needsPassword = ($result['error'] ?? '') === 'password_required';
// ★ (2026-11-03 08:06, 48차 점검) 비밀번호가 틀리면 다시 입력할 칸 없이 '접근 불가'·'홈으로'(로그인 화면)만 나왔음(재현) → 같은 입력 칸을 다시 보여 주고 위에 틀렸다는 안내
$sharePwWrong = ($password !== null && empty($result['success']) && ($result['error'] ?? '') === __('api_err_share_password_wrong', '비밀번호가 올바르지 않습니다.'));
if ($sharePwWrong) $needsPassword = true;
$error = (!$result['success'] && !$needsPassword) ? $result['error'] : null;
$share = $result['share'] ?? null;

// 비밀번호 인증 성공 시 세션에 인증 완료 플래그 저장 (비밀번호 원문 미저장)
// ★ (2026-10-29 18:46, 22차 점검) 표시는 accessShare 가 비밀번호 확인 때 '그 비밀번호에 묶인 값'으로 남김(종전 true — 비밀번호를 바꿔도 계속 통과)


// ★ 폴더 stream + sub-file: 단일 트랙 페이지로 처리 (트랜스코드/HLS 등 단일 영상 흐름 재사용)
$pageSubFile = null;          // 페이지 렌더링 시 sub-file (검증 통과 시만 설정)
$folderTrackNext = null;      // 자동 다음 영상 URL (페이지 종료 후 이동)
$folderTrackPrev = null;      // 이전 영상 URL (네비게이션용)
$folderTrackIndex = null;     // 현재 트랙 1-based 인덱스
$folderTrackTotal = null;     // 총 트랙 수
$folderAutoFirstTrack = false; // 자동 선택 여부 (URL에 ?file= 없이 첫 영상 자동 선택된 경우)

if ($share && !empty($share['is_dir']) && ($share['share_type'] ?? '') === 'stream') {
    // 영상 폴더의 sub-file 처리 (?file= 명시 또는 자동 첫 트랙)
    $_subFileBasename = null;
    $_validatedPath = null;
    $_videoTracks = null;

    if (isset($_GET['file']) && (string)$_GET['file'] !== '') {
        // 케이스 A: ?file= 명시 — 보안 검증 통과 + 영상 트랙 매칭
        $_subFileGet = (string)$_GET['file'];
        $_validatedPath = $shareManager->validateSharedFolderSubPath($token, null, $_subFileGet);
        if ($_validatedPath !== null) {
            $_subFileBasename = basename($_validatedPath);
            $_allTracks = $shareManager->getSharedFolderTracks($token, null) ?: [];
            $_videoTracks = array_values(array_filter($_allTracks, fn($t) => ($t['type'] ?? '') === 'video'));
            // 영상 트랙 매칭 안 되면 무효화 (음악 sub-file 등은 폴더 stream 흐름 유지)
            $_isVideoSubFile = false;
            foreach ($_videoTracks as $_t) {
                if ($_t['file'] === $_subFileBasename) { $_isVideoSubFile = true; break; }
            }
            if (!$_isVideoSubFile) {
                $_subFileBasename = null;
                $_validatedPath = null;
                $_videoTracks = null;
            }
        }
    }
    if ($_subFileBasename === null) {   // ★ (2026-11-11 22:29, 86차 SHP-1) ?file= 이 지금 목록의 영상과 맞지 않으면(이름이 바뀌었거나 지워진 영상·옛 링크) '재생 가능한 트랙이 없습니다'로 막히지 않고 아래 케이스 B 처럼 첫 영상을 고름 — 맞는 ?file=·?file= 없음은 종전 그대로
        // 케이스 B: ?file= 없음 — 영상 폴더 stream인 경우 첫 영상 트랙 자동 선택 (URL 변경 없음)
        $_allTracks = $shareManager->getSharedFolderTracks($token, null) ?: [];
        $_videoTracks = array_values(array_filter($_allTracks, fn($t) => ($t['type'] ?? '') === 'video'));
        $_audioTracks = array_values(array_filter($_allTracks, fn($t) => ($t['type'] ?? '') === 'audio'));
        // 영상 다수 또는 동률(영상 우선) — 라인 783 분기 로직과 동일
        if (count($_videoTracks) > 0 && count($_videoTracks) >= count($_audioTracks)) {
            $_first = $_videoTracks[0];
            $_validatedPath = $shareManager->validateSharedFolderSubPath($token, null, $_first['file']);
            if ($_validatedPath !== null) {
                $_subFileBasename = basename($_validatedPath);
                $folderAutoFirstTrack = true;
            } else {
                $_videoTracks = null;
            }
        } else {
            $_videoTracks = null;
        }
    }

    // 공통 처리: 영상 sub-file이 결정된 경우 페이지 메타 + 네비게이션 설정
    if ($_subFileBasename !== null && is_array($_videoTracks)) {
        foreach ($_videoTracks as $_idx => $_t) {
            if ($_t['file'] === $_subFileBasename) {
                $folderTrackIndex = $_idx + 1;
                if ($_idx + 1 < count($_videoTracks)) {
                    $folderTrackNext = "share.php?t=" . urlencode($token) . "&file=" . urlencode($_videoTracks[$_idx + 1]['file']);
                }
                if ($_idx > 0) {
                    $folderTrackPrev = "share.php?t=" . urlencode($token) . "&file=" . urlencode($_videoTracks[$_idx - 1]['file']);
                }
                break;
            }
        }

        $pageSubFile = $_subFileBasename;
        $folderTrackTotal = count($_videoTracks);

        // ★ $share 정보를 sub-file 정보로 교체 (단일 영상처럼 렌더링)
        $_subFileSize = @filesize($_validatedPath) ?: 0;
        $share['filename'] = $pageSubFile;       // 폴더명 → 영상 파일명
        $share['size'] = $_subFileSize;           // 폴더 크기 → 영상 크기
        $share['is_dir'] = 0;                     // 폴더 → 단일 파일로
    }
    // 음악 폴더는 폴더 stream 흐름 그대로 (트랙 목록 또는 음악 플레이어)
}

// ★ (2026-09-22) HTML 캐시 방지 — 새로 배포한 JS 를 아이폰이 받지 않던 문제.
//   [원인] index.php 에는 no-cache 헤더가 있는데(2026-09-02) share.php 에는 없었다.
//   JS 는 `?v=<파일해시>` 로 버스팅하지만, HTML 자체가 캐시되면 옛 해시를 참조한 채
//   새 파일을 아예 요청하지 않는다 → 공유 링크에서는 '캐시 초기화'를 해야 반영됐다.
//   [범위] 여기는 HTML 출력 직전이다. 커버·JSON·파일 스트리밍은 전부 이보다 앞에서 exit 로
//   빠지므로 영향이 없다(전역에 넣으면 스트리밍까지 영향이 갈 수 있어 피했다).
//   자산(js/css)은 해시 URL 이라 여전히 캐시되므로 트래픽은 늘지 않는다.
if (!headers_sent()) {
    header('Cache-Control: no-cache, must-revalidate');
    header('Pragma: no-cache');
    header('Expires: 0');
}
// ★ (2026-10-26) 화면 HTML 의 이모지 → 선 그림 아이콘(index.php 와 같은 방식, 원본 api/FsIcons.php). 여기(HTML 출력 직전)부터만 — 위쪽 스트리밍·JSON 은 이미 exit
require_once __DIR__ . '/api/FsIcons.php';
ob_start('fs_icon_convert_html');
?>
<!DOCTYPE html>
<html lang="<?= htmlspecialchars($currentLang, ENT_QUOTES) ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php
    // ★ (2026-11-02 11:49, 43차 점검) 공유 페이지 제목이 고정 APP_NAME 이라 관리자가 '사이트 이름'을 바꿔도 반영 안 됐음 → index.php 와 같게
    //   site_settings.json 의 site_name(비면 APP_NAME)을 씀. 관리자 입력값이라 글자로(escape) 넣음
    $_shSiteFile = DATA_PATH . DIRECTORY_SEPARATOR . 'site_settings.json';
    $_shSiteSet = is_file($_shSiteFile) ? json_decode(preg_replace('/^\xEF\xBB\xBF/', '', (string)@file_get_contents($_shSiteFile)), true) : null;   // ★ (2026-11-04 01:32, 54차 점검) 메모장 등으로 고쳐 BOM 이 붙으면 빈 설정으로 읽혔음(재현) → api.php(43차)와 같이 BOM 제거
    $_shSiteName = (is_array($_shSiteSet) && trim((string)($_shSiteSet['site_name'] ?? '')) !== '') ? trim((string)$_shSiteSet['site_name']) : APP_NAME;
    ?>
    <title><?= __('share_file_sharing') ?> - <?= htmlspecialchars($_shSiteName, ENT_QUOTES, 'UTF-8') ?></title>
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body {
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 20px;
        }
        .container {
            background: white;
            border-radius: 16px;
            box-shadow: 0 20px 60px rgba(0,0,0,0.3);
            padding: 40px;
            max-width: 450px;
            width: 100%;
            text-align: center;
        }
        .icon { font-size: 64px; margin-bottom: 20px; }
        h1 { font-size: 24px; color: #333; margin-bottom: 10px; word-break: break-all; overflow-wrap: break-word; }
        .filename { font-size: 18px; color: #666; word-break: break-all; margin-bottom: 20px; }
        .info { background: #f5f5f5; border-radius: 8px; padding: 15px; margin-bottom: 20px; font-size: 14px; color: #666; }
        .info div { margin: 5px 0; }
        .btn { display: inline-block; padding: 14px 40px; background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); color: white; text-decoration: none; border-radius: 30px; font-size: 16px; font-weight: 600; border: none; cursor: pointer; transition: transform 0.2s, box-shadow 0.2s; }
        .btn:hover { transform: translateY(-2px); box-shadow: 0 10px 30px rgba(102, 126, 234, 0.4); }
        .btn:disabled { opacity: 0.6; cursor: not-allowed; transform: none; }
        .btn-cancel { background: #dc3545; margin-left: 10px; }
        .btn-cancel:hover { box-shadow: 0 10px 30px rgba(220, 53, 69, 0.4); }
        .error { background: #fee; color: #c00; padding: 15px; border-radius: 8px; margin-bottom: 20px; }
        input[type="password"] { width: 100%; padding: 14px; border: 2px solid #ddd; border-radius: 8px; font-size: 16px; margin-bottom: 15px; transition: border-color 0.2s; }
        input[type="password"]:focus { outline: none; border-color: #667eea; }
        .password-form { margin-bottom: 20px; }
        .progress-container { display: none; margin-top: 20px; }
        .progress-container.active { display: block; }
        .progress-bar-wrap { background: #e9ecef; border-radius: 10px; height: 20px; overflow: hidden; margin-bottom: 10px; }
        .progress-bar { background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); height: 100%; width: 0%; transition: width 0.3s ease; border-radius: 10px; }
        .progress-text { font-size: 14px; color: #666; margin-bottom: 15px; }
        .progress-speed { font-size: 12px; color: #999; margin-bottom: 15px; }
        .toast { position: fixed; bottom: 30px; left: 50%; transform: translateX(-50%) translateY(100px); background: #333; color: white; padding: 14px 28px; border-radius: 30px; font-size: 14px; opacity: 0; transition: all 0.3s ease; z-index: 1000; max-width: 90%; text-align: center; }
        .toast.show { transform: translateX(-50%) translateY(0); opacity: 1; }
        .toast.success { background: #2e7d32; }
        .toast.error { background: #c62828; }
        .toast.info { background: #117a8b; }
        .toast.warning { background: #f0ad4e; color: #212529; }
        .player-wrap { margin-bottom: 15px; border-radius: 12px; overflow: hidden; background: #000; position: relative; }
        /* ★ (2026-10-08) ⚙ 설정 창이 열려 있는 동안만 플레이어 밖(위)으로 넘쳐 보이게 — 음성이 많으면 플레이어 위 빈 곳까지 펼친다(fs-video-skin menuRoomAbove).
           모서리는 영상에 둥글기를 줘 그대로 보이게. 전체화면은 원래 overflow: visible. */
        .player-wrap.fsvs-menu-open { overflow: visible; }
        .player-wrap.fsvs-menu-open > video { border-radius: 12px; }
        .player-wrap video { width: 100%; max-height: 70vh; display: block; }
        /* FSAudioPlayer 사용으로 다크 배경 (메인 .preview-audio-wrap 패턴 동일) */
        .player-wrap.audio-wrap {
            background: linear-gradient(135deg, #1e1e2e 0%, #13131a 100%);
            padding: 0;
            border-radius: 12px;
            text-align: center;
            width: 100%;
            /* 고정 높이로 다중 트랙 플레이리스트 스크롤 가능하게 (단일 트랙은 480px 그대로) */
            height: 600px;
            max-height: calc(100vh - 200px);
            min-width: 300px;
            min-height: 480px;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: stretch;
            box-sizing: border-box;
            overflow: hidden;
        }
        @media (max-width: 768px) {
            .player-wrap.audio-wrap {
                min-width: 0 !important;
                width: 100% !important;
                padding: 0 !important;
                height: calc(100vh - 180px) !important;
                max-height: calc(100vh - 180px) !important;
                min-height: 420px !important;
                border-radius: 8px;
            }
        }
        .container.stream-mode { max-width: 800px; }
        .container.stream-mode .filename { font-size: 15px; color: #888; margin-bottom: 12px; }
        .container.stream-mode h1 { font-size: 20px; margin-bottom: 6px; }
        .container.stream-mode .icon { font-size: 48px; margin-bottom: 12px; }
        .container.stream-mode .info { font-size: 13px; padding: 12px; margin-bottom: 15px; }

        /* ★ 폴더 stream sub-file: 사이드 플레이리스트 패널 (팟플레이어 스타일)
           container 위치는 절대 고정 (가운데 정렬) + 패널은 container 우측 바로 옆 absolute
           → 패널 토글해도 영상 흔들림 X (펜닐님 피드백 반영) */
        .share-playlist-panel {
            position: absolute;
            left: 100%;
            top: 0;
            bottom: 0;
            margin-left: 8px;
            background: #1e1e2e;
            border-radius: 14px;
            box-shadow: 0 20px 60px rgba(0,0,0,0.5);
            width: 340px;
            display: none;
            flex-direction: column;
            overflow: hidden;
            color: #ddd;
            text-align: left;
            z-index: 10;
            opacity: 0;
            transform: translateX(-12px);
            transition: transform 0.2s ease, opacity 0.2s ease;
        }
        .share-playlist-panel.open {
            display: flex;
            transform: translateX(0);
            opacity: 1;
        }
        /* container를 position relative로 — 패널의 absolute 기준 */
        .container.stream-mode { position: relative; }
        .share-playlist-header {
            padding: 16px 18px;
            border-bottom: 1px solid rgba(255,255,255,0.08);
            display: flex;
            align-items: center;
            gap: 10px;
            flex-shrink: 0;
        }
        .share-playlist-header .pl-icon { font-size: 22px; }
        /* ★ 제목 아래에 트랙 개수 (2026-08-15 펜닐님 요청 — 일반의 .fs-vp-header-main과 동일 구조) */
        .share-playlist-header .pl-header-main { flex: 1; min-width: 0; display: flex; flex-direction: column; gap: 2px; }
        .share-playlist-header .pl-title { color: #fff; font-size: 15px; font-weight: 600; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .share-playlist-header .pl-count { color: #888; font-size: 12px; flex-shrink: 0; }
        .share-playlist-header .pl-close {
            background: none;
            border: none;
            color: #aaa;
            font-size: 20px;
            cursor: pointer;
            padding: 0 4px;
            line-height: 1;
            flex-shrink: 0;
        }
        .share-playlist-header .pl-close:hover { color: #fff; }
        /* ★ 자동 다음 재생 토글 (2026-08-15) — 일반(app.js .fs-vp-autonext)과 동일하게
           ON/OFF 대신 '수동/자동' 표기. 폭 44→52, 폰트 8→9, 노브 이동 28→36으로 규격도 맞춤 */
        .share-playlist-header .pl-autonext-wrap {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            flex-shrink: 0;
        }
        .share-playlist-header .pl-toggle-label {
            color: #999;
            font-size: 11px;
            white-space: nowrap;
        }
        .share-playlist-header .pl-autonext {
            position: relative;
            width: 52px;
            height: 18px;
            background: #555;
            border: none;
            border-radius: 9px;
            cursor: pointer;
            flex-shrink: 0;
            margin-right: 4px;
            padding: 0;
            transition: background 0.2s ease;
            overflow: hidden;
        }
        .share-playlist-header .pl-autonext::before {
            content: '';
            position: absolute;
            top: 2px;
            left: 2px;
            width: 14px;
            height: 14px;
            background: #ddd;
            border-radius: 50%;
            transition: left 0.2s ease, background 0.2s ease;
            z-index: 2;
        }
        .share-playlist-header .pl-autonext::after {
            content: '수동';
            position: absolute;
            top: 50%;
            right: 6px;
            transform: translateY(-50%);
            font-size: 9px;
            font-weight: 700;
            color: #ddd;
            letter-spacing: 0.3px;
            line-height: 1;
            transition: opacity 0.2s ease;
            z-index: 1;
        }
        .share-playlist-header .pl-autonext.on {
            background: #ffc107;
        }
        .share-playlist-header .pl-autonext.on::before {
            left: 36px;
            background: #fff;
        }
        .share-playlist-header .pl-autonext.on::after {
            content: '자동';
            right: auto;
            left: 7px;
            color: #1a1a1a;
        }
        .share-playlist-header .pl-autonext:hover {
            background: #666;
        }
        .share-playlist-header .pl-autonext.on:hover {
            background: #ffca2c;
        }
        .share-playlist-body {
            flex: 1 1 auto;
            overflow-y: auto;
            padding: 8px 0;
        }
        .share-playlist-body::-webkit-scrollbar { width: 8px; }
        .share-playlist-body::-webkit-scrollbar-thumb { background: rgba(255,255,255,0.15); border-radius: 4px; }
        .share-playlist-body::-webkit-scrollbar-track { background: transparent; }
        .share-pl-item {
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 10px 14px;
            color: #ccc;
            text-decoration: none;
            font-size: 13px;
            transition: background 0.15s;
            border-left: 3px solid transparent;
        }
        .share-pl-item:hover { background: rgba(255,255,255,0.06); }
        .share-pl-item.current {
            background: rgba(102,126,234,0.15);
            border-left-color: #667eea;
            color: #fff;
        }
        .share-pl-item .pl-num { color: #888; font-size: 11px; font-family: monospace; min-width: 26px; text-align: right; flex-shrink: 0; }
        .share-pl-item.current .pl-num { color: #667eea; font-weight: 600; }
        .share-pl-item .pl-name { flex: 1; min-width: 0; overflow: hidden; white-space: nowrap; position: relative; }
        .share-pl-item .pl-name-inner {
            display: inline-block;
            max-width: 100%;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
            vertical-align: bottom;
        }
        /* 재생 중 트랙 + 텍스트 overflow 감지 시: 마퀴 (오른쪽 → 왼쪽 회전) */
        .share-pl-item.current .pl-name-inner.is-overflow {
            max-width: none;
            overflow: visible;
            text-overflow: clip;
            padding-left: 100%;
            animation: share-pl-marquee 12s linear infinite;
        }
        /* hover 시 마퀴 일시정지 */
        .share-pl-item.current:hover .pl-name-inner.is-overflow {
            animation-play-state: paused;
        }
        @keyframes share-pl-marquee {
            0%   { transform: translateX(0); }
            100% { transform: translateX(-100%); }
        }
        .share-pl-item .pl-meta { color: #666; font-size: 10px; flex-shrink: 0; }
        .share-pl-item .pl-play-icon { color: #888; font-size: 12px; flex-shrink: 0; }
        .share-pl-item.current .pl-play-icon { color: #667eea; }

        /* 목록 토글 버튼 */
        .share-pl-toggle {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            background: rgba(102,126,234,0.15);
            border: 1px solid rgba(102,126,234,0.4);
            color: #667eea;
            padding: 4px 12px;
            border-radius: 4px;
            font-size: 13px;
            cursor: pointer;
            transition: all 0.15s;
            text-decoration: none;
            font-family: inherit;
        }
        .share-pl-toggle:hover { background: rgba(102,126,234,0.25); }
        .share-pl-toggle.active { background: #667eea; color: #fff; }

        /* 모바일: 1024px 이하 — 영상 아래 세로 표시 (absolute 해제 → 본문 흐름)
           ★ (2026-11-03 11:49, 50차 점검) 1519px 이하까지 같은 배치 — 가운데 800px 틀 오른쪽에 340px 패널을 붙이면 창이 약 1500px 보다 좁을 때
             패널 오른쪽(✕·크기)이 창 밖으로 나가고 가로 스크롤이 생겼음(재현: 1280·1366·1440). 영상 위치는 그대로(패널이 아래로 감) */
        @media (max-width: 1519px) {
            .share-playlist-panel {
                position: static;
                width: 100%;
                max-width: 800px;
                margin: 12px auto 0;
                transform: none;
                max-height: 50vh;
                left: auto;
                top: auto;
                bottom: auto;
            }
            .share-playlist-panel.open { transform: none; }
        }
        .transcode-status { text-align: center; padding: 10px; color: #999; font-size: 13px; display: none; }
        .transcode-status.active { display: block; }
        .transcode-status .spinner { display: inline-block; width: 14px; height: 14px; border: 2px solid #ccc; border-top-color: #667eea; border-radius: 50%; animation: spin 0.8s linear infinite; vertical-align: middle; margin-right: 6px; }
        @keyframes spin { to { transform: rotate(360deg); } }
        /* ★ (2026-12-25 22:03, 738차 펜닐 요청 '공유 페이지도 개선') 재생 시작 준비 중 — 가운데 큰 단추 대신 도는 원(미디어와 같음) */
        .fs-holding::after { content: ''; position: absolute; left: 50%; top: 50%; width: 32px; height: 32px; margin: -16px 0 0 -16px; box-sizing: border-box; border: 3px solid rgba(255,255,255,0.3); border-top-color: #fff; border-radius: 50%; animation: spin 0.8s linear infinite; z-index: 6; pointer-events: none; }
        .fs-holding .video-play-overlay:not(.video-seek-btn) { opacity: 0 !important; }
        .play-overlay { position: absolute; top: 0; left: 0; right: 0; bottom: 0; display: flex; align-items: center; justify-content: center; cursor: pointer; background: rgba(0,0,0,0.4); transition: background 0.2s; }
        .play-overlay:hover { background: rgba(0,0,0,0.25); }
        .play-overlay svg { filter: drop-shadow(0 2px 8px rgba(0,0,0,0.5)); transition: transform 0.15s; }
        .play-overlay:hover svg { transform: scale(1.1); }
        .video-play-overlay { position: absolute; top: 50%; left: 50%; transform: translate(-50%, -50%); width: 72px; height: 72px; border-radius: 50%; background: rgba(0,0,0,0.55); display: flex; align-items: center; justify-content: center; cursor: pointer; z-index: 12; transition: opacity 0.25s, transform 0.15s; border: 2px solid rgba(255,255,255,0.6); opacity: 0; pointer-events: none; }
        .video-play-overlay:hover { background: rgba(0,0,0,0.75); transform: translate(-50%, -50%) scale(1.08); }
        .video-play-overlay:active { transform: translate(-50%, -50%) scale(0.95); }
        /* ★ (2026-10-12) 새 플레이어 스킨이 붙기 전(fsvs-pending) 가운데 버튼 숨김 — 스킨 CSS(fs-video-skin.css)는 페이지 아래쪽에서 읽혀 처음 그릴 때
           아직 없으므로 같은 규칙을 여기(머리)에도 둔다. 스킨이 붙거나 꺼져 있으면 연결 코드가 표시를 뗀다. */
        .player-wrap.fsvs-pending:not(.fsvs-on) .video-play-overlay { visibility: hidden !important; }
        .player-wrap.playing .video-play-overlay { pointer-events: auto; }
        .player-wrap.playing:hover .video-play-overlay { opacity: 0.6; }
        .player-wrap.playing:hover .video-play-overlay:hover { opacity: 1; }
        .player-wrap:not(.playing) .video-play-overlay { opacity: 1; pointer-events: auto; }
        .player-wrap.has-initial-overlay .video-play-overlay { opacity: 0 !important; pointer-events: none !important; }
        /* 재생 버튼 좌우 탐색 버튼 (±5초) — video-play-overlay 규칙을 그대로 따르고 위치·크기만 덮어씀 */
        .video-play-overlay.video-seek-btn { width: 52px; height: 52px; border-width: 1px; padding: 0; color: #fff; }
        /* 간격은 영상 폭에 비례(20%)하되 96~150px로 제한 — 크기 변할 때 자동 조정, 겹침/밀림 방지 */
        .video-play-overlay.video-seek-btn-back { left: calc(50% - clamp(96px, 20%, 150px)); }
        .video-play-overlay.video-seek-btn-fwd { left: calc(50% + clamp(96px, 20%, 150px)); }
        /* ★ 재생 중 재생 버튼은 opacity:0 이어도 클릭을 받는다(가운데 눌러 일시정지). 탐색 버튼까지
           그러면 보이지 않는 버튼이 클릭을 가로채 기존 재생/일시정지가 막히므로, 보일 때만 클릭 허용 */
        .player-wrap.playing .video-play-overlay.video-seek-btn { pointer-events: none; }
        .player-wrap.playing:hover .video-play-overlay.video-seek-btn { pointer-events: auto; }
        @media (max-width: 1024px) { .video-play-overlay { display: none !important; } }
        
        /* 시킹 오버레이 (메인 .video-seek-overlay 패턴 동일) */
        .video-seek-overlay {
            position: absolute;
            top: 50%;
            transform: translateY(-50%);
            width: 48px;
            height: 48px;
            border-radius: 50%;
            background: rgba(0, 0, 0, 0.6);
            color: #fff;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 18px;
            font-weight: bold;
            opacity: 0;
            pointer-events: none;
            z-index: 13;
        }
        .video-seek-overlay.show { animation: seekFlash 1.2s ease-out forwards; }   /* ★ (2026-10-12 밤) 0.6 → 1.2초 — 천천히 눌러도 누적이 이어지게(펜닐) */
        /* ★ (2026-10-12) 유튜브처럼 누적(+5 → +10 → +15) — 이어 누르면 보인 채로 0.8초(fsSeekFeedback). 글자가 길어지면 가로만 늘어남(−5 는 원래 48px 원). */
        .video-seek-overlay { min-width: 48px; width: auto; padding: 0 10px; box-sizing: border-box; border-radius: 24px; white-space: nowrap; }
        .video-seek-overlay.show.again { animation: seekFlashAgain 1.2s ease-out forwards; }   /* ★ (2026-10-12 밤) 0.8 → 1.2초 */
        @keyframes seekFlashAgain {
            0% { opacity: 1; transform: translateY(-50%) scale(1.06); }
            8% { opacity: 1; transform: translateY(-50%) scale(1); }
            70% { opacity: 1; transform: translateY(-50%) scale(1); }
            100% { opacity: 0; transform: translateY(-50%) scale(1); }
        }
        .video-seek-left { left: 16px; }
        .video-seek-right { right: 16px; }
        @keyframes seekFlash {   /* ★ (2026-10-12 밤) 1.2초에 맞춤 — 나타나기·튀기는 종전과 같은 실제 시간, 끝 0.36초 동안 사라짐 */
            0% { opacity: 0; transform: translateY(-50%) scale(0.8); }
            10% { opacity: 1; transform: translateY(-50%) scale(1.1); }
            20% { opacity: 1; transform: translateY(-50%) scale(1); }
            70% { opacity: 1; transform: translateY(-50%) scale(1); }
            100% { opacity: 0; transform: translateY(-50%) scale(1); }
        }
        /* ★ (2026-10-12) 좁은 '터치 기기'에서만 숨기던 규칙 → ★ (2026-10-13) 휴대폰에서도 보이게 뺌(펜닐 요청 — 탐색기와 같음) */
        .stream-badge { position: absolute; top: 10px; left: 10px; font-size: 11px; font-weight: bold; padding: 3px 8px; border-radius: 3px; z-index: 10; pointer-events: none; color: #fff; opacity: 0.9; transition: opacity 0.3s; }
        .stream-badge .encoder-info { font-weight: bold; font-size: 11px; opacity: 0.85; margin-left: 2px; }
        .stream-badge.transcode { background: rgba(255, 152, 0, 0.85); }
        .stream-badge.native { background: rgba(76, 175, 80, 0.85); }
        .player-wrap.playing .stream-badge { opacity: 0; transition: opacity 0.3s; }
        .player-wrap.playing:hover .stream-badge { opacity: 0.9; }
        .player-wrap.playing.show-controls .stream-badge { opacity: 0.9; }
        .player-wrap.playing #share-audio-track-wrap { opacity: 0 !important; transition: opacity 0.3s; }
        .player-wrap.playing:hover #share-audio-track-wrap { opacity: 1 !important; }
        .player-wrap.playing.show-controls #share-audio-track-wrap { opacity: 1 !important; }
        /* ★ Quality wrap (v5.8.1c) — audio wrap과 동일 visibility 패턴 */
        .player-wrap.playing #share-quality-wrap { opacity: 0 !important; transition: opacity 0.3s; }
        .player-wrap.playing:hover #share-quality-wrap { opacity: 1 !important; }
        .player-wrap.playing.show-controls #share-quality-wrap { opacity: 1 !important; }
        .player-wrap.fs-idle .stream-badge,
        .player-wrap.fs-idle .transcode-duration,
        .player-wrap.fs-idle #share-audio-track-wrap,
        .player-wrap.fs-idle #share-quality-wrap,
        .player-wrap.fs-idle .video-play-overlay,
        .player-wrap.fs-idle:hover .stream-badge,
        .player-wrap.fs-idle:hover .transcode-duration,
        .player-wrap.fs-idle:hover #share-audio-track-wrap,
        .player-wrap.fs-idle:hover #share-quality-wrap,
        .player-wrap.fs-idle:hover .video-play-overlay { opacity: 0 !important; pointer-events: none !important; }
        .player-wrap.fs-idle { cursor: none; }
        /* 트랜스코딩 전체 길이 표시 */
        .transcode-duration { position:absolute;bottom:65px;left:8px;background:rgba(0,0,0,0.65);color:#ff9800;padding:3px 10px;border-radius:4px;font-size:13px;font-weight:600;z-index:10;pointer-events:none;font-family:monospace;opacity:0;transition:opacity 0.3s; }
        .player-wrap:not(.playing) .transcode-duration { opacity: 1; }
        .player-wrap.playing .transcode-duration { opacity: 0; }
        .player-wrap.playing:hover .transcode-duration { opacity: 1; }
        .player-wrap.playing.show-controls .transcode-duration { opacity: 1; }
        
        /* ★ 모바일: iOS Safari sticky hover 방지 (메인 페이지 style.css 라인 10195~ 패턴 동일) */
        /*   iOS는 터치 후 :hover 상태가 유지되어 .playing:hover .stream-badge { opacity: 0.9 } 룰이 계속 적용됨 */
        /*   → 재생 중 배지/오디오 셀렉터/시간 표시가 안 사라지는 문제 해결 */
        /*   show-controls 클래스(터치로 명시적 표시)일 때는 영향 없음 */
        @media (max-width: 1024px) {
            .player-wrap.playing:not(.show-controls):hover .stream-badge { opacity: 0; }
            .player-wrap.playing:not(.show-controls):hover #share-audio-track-wrap { opacity: 0 !important; }
            .player-wrap.playing:not(.show-controls):hover #share-quality-wrap { opacity: 0 !important; }
            .player-wrap.playing:not(.show-controls):hover .transcode-duration { opacity: 0; }
            .player-wrap.playing:not(.show-controls):hover .fs-subtitle-controls { opacity: 0; pointer-events: none; }
            
            /* ★ 모바일 (v5.8.1c — 펜닐님 요청): audio wrap을 배지 아래로 이동 */
            /*   배지(좌측 top:4px) + audio (우측 top:4px right:110px) → 좁은 화면에서 겹침 */
            /*   해결: audio를 배지 아래(top:38px right:4px)로 이동, quality는 더 아래(top:72px) */
            #share-audio-track-wrap {
                top: 38px !important;
                right: 4px !important;
                left: auto !important;
            }
            /* ★ v5.8.1j: 화질은 항상 맨 위 우측(top:10px) 고정 (펜닐님 결정)
               오디오 유무와 무관하게 화질은 우상단 고정. 오디오는 있을 때만 그 아래(38px) */
            #share-quality-wrap {
                top: 10px !important;
                right: 4px !important;
                left: auto !important;
            }
            /* 모바일: 재생방식/화질 셀렉트 — PC처럼 각진 디자인(4px) 통일 + '🎬 화질:' 라벨 숨김 */
            #share-playback-mode, #share-quality-select {
                border-radius: 4px !important;
                font-size: 11px !important;
                padding: 3px 8px !important;
            }
            #share-quality-wrap .share-q-label { display: none !important; }
        }
        /* ★ (2026-09-27) 가운데 버튼(재생·±5초) :hover 고착 방지 — 아이폰에서 재생 버튼을 탭하면 :hover 가 남아(656행 '.playing:hover → 0.6') 3초 자동 숨김과
           상관없이 다른 곳을 탭할 때까지 보였다(펜닐 제보). 탐색기('.playing:not(.show-controls):hover .video-play-overlay → 0')와 같은 규칙.
           ±5초는 '보일 때만 클릭'(667~668행) 원칙대로 이때 클릭도 막는다. 가운데 재생 버튼은 투명해도 눌러 일시정지(655행) 그대로. 터치로 보이게 한 상태(show-controls)는 영향 없음.
           [범위] 손가락이 주 입력인 기기(pointer: coarse)만 — 처음엔 위 max-width 목록에 넣어 좁은 PC 창에서 마우스를 올려도 가운데 버튼이 안 보이게 바뀌었다(재검토에서 발견).
           hover: none 은 헤드리스 크롬이 PC 도 참으로 알려 시험으로 구분이 안 돼 pointer: coarse 로(실제 기기도 휴대폰·태블릿 coarse, 마우스 PC fine). */
        @media (max-width: 1024px) and (pointer: coarse) {
            .player-wrap.playing:not(.show-controls):hover .video-play-overlay { opacity: 0 !important; }
            .player-wrap.playing:not(.show-controls):hover .video-play-overlay.video-seek-btn { pointer-events: none !important; }
        }
        /* 재생방식/화질 셀렉트 공통 베이스 (본체 .playback-mode-select와 동일 톤) */
        #share-playback-mode, #share-quality-select {
            background: rgba(0, 0, 0, 0.7);
            color: #fff;
            border: 1px solid rgba(255,255,255,0.3);
            border-radius: 4px;
            padding: 3px 8px;
            font-size: 12px;
            cursor: pointer;
        }
        #share-playback-mode:hover, #share-quality-select:hover {
            background: rgba(0, 0, 0, 0.85);
            border-color: rgba(255,255,255,0.5);
        }
        .player-wrap:fullscreen .transcode-duration,
        .player-wrap:-webkit-full-screen .transcode-duration { bottom: 75px; }
        .player-wrap:fullscreen { background: #000; display: flex; align-items: center; justify-content: center; overflow: visible; }
        .player-wrap:fullscreen video { max-height: 100vh; height: 100%; }
        .player-wrap:-webkit-full-screen { background: #000; display: flex; align-items: center; justify-content: center; overflow: visible; }
        .player-wrap:-webkit-full-screen video { max-height: 100vh; height: 100%; }
        .player-wrap:fullscreen .subtitle-overlay,
        .player-wrap:-webkit-full-screen .subtitle-overlay { font-size: 2.2vw; bottom: 6%; z-index: 20; }
        video::-webkit-media-controls-fullscreen-button { display: none; }
        .player-controls { display: flex; align-items: center; justify-content: center; gap: 6px; margin-top: 10px; flex-wrap: wrap; }
        .player-controls .ctrl-btn { background: #f0f0f0; border: 1px solid #ddd; border-radius: 6px; padding: 5px 10px; font-size: 12px; cursor: pointer; transition: all 0.15s; color: #555; }
        .player-controls .ctrl-btn:hover { background: #e0e0f0; border-color: #667eea; color: #667eea; }
        .player-controls .ctrl-btn.active { background: #667eea; color: #fff; border-color: #667eea; }
        /* ★ (2026-09-11) 반복 on/off 를 한눈에 구분 (탐색기 .vec-on / .vec-badge 와 같은 규칙) */
        .player-controls .ctrl-btn.ctrl-on { box-shadow: 0 0 0 2px rgba(102, 126, 234, 0.55); font-weight: 700; }
        .ctrl-badge { font-size: 9px; font-weight: 700; line-height: 1; margin-left: 3px; padding: 1px 3px; border-radius: 3px; background: #fff; color: #667eea; vertical-align: middle; }
        .ctrl-sep { width: 1px; height: 20px; background: #ddd; margin: 0 2px; }
        /* ★ 구간 반복(A-B) 시간 표시 — 동영상은 진행바가 브라우저 기본 컨트롤이라
           시크바에 눈금을 못 그리므로 컨트롤 줄에 텍스트로 구간을 보여준다 */
        .ctrl-ab-range { font-size: 11px; font-weight: 700; color: #d98c00; font-family: monospace; white-space: nowrap; align-self: center; padding: 0 2px; }
        .subtitle-overlay { position: absolute; bottom: 8%; left: 5%; right: 5%; text-align: center; color: #fff; font-size: 1.1em; font-weight: 500; text-shadow: -1px -1px 0 #000, 1px -1px 0 #000, -1px 1px 0 #000, 1px 1px 0 #000, 0 0 6px rgba(0,0,0,0.9); pointer-events: none; z-index: 10; line-height: 1.5; word-wrap: break-word; overflow-wrap: break-word; }
        .sub-file-label { display: inline-flex; align-items: center; gap: 4px; cursor: pointer; }
        .sub-file-label input { display: none; }
        
        /* ===== Fullscreen용 floating subtitle controls ===== */
        /*   wrap 안에 absolute → fullscreen에서도 보임 */
        /*   기본은 hover/터치(.show-controls)로만 표시, .fs-idle 시엔 동기화 숨김 */
        /*   자막이 없는 영상에선 표시 안 됨 (.has-subs 게이트) */
        .fs-subtitle-controls { display: none; }
        /* ★ PC (v5.8.1c — 펜닐님 요청): 자막 컨트롤은 전체화면에서만 표시 */
        /*   일반 영상 화면에서는 표시 안 함 (영상 위에 떠 있는 게 답답하다고 판단) */
        /*   전체화면(:fullscreen / :-webkit-full-screen)일 때만 display:flex */
        .player-wrap.has-subs:fullscreen .fs-subtitle-controls,
        .player-wrap.has-subs:-webkit-full-screen .fs-subtitle-controls,
        :fullscreen .player-wrap.has-subs .fs-subtitle-controls,
        :-webkit-full-screen .player-wrap.has-subs .fs-subtitle-controls {
            display: flex;
            position: absolute;
            bottom: 190px;     /* iOS native fullscreen 컨트롤바 위로 올림 (펜닐님 요청 v5.8.1c — 70→190) */
            right: 12px;
            z-index: 14;
            gap: 4px;
            opacity: 0;
            transition: opacity 0.2s;
            flex-wrap: wrap;
            justify-content: flex-end;
            max-width: 70%;
            pointer-events: none;
        }
        .fs-subtitle-controls .fs-sub-btn,
        .fs-subtitle-controls .fs-sub-sync {
            background: rgba(0,0,0,0.6);
            color: #fff;
            border: 1px solid rgba(255,255,255,0.3);
            border-radius: 4px;
            padding: 4px 9px;
            font-size: 12px;
            line-height: 1.4;
            cursor: pointer;
            backdrop-filter: blur(4px);
            -webkit-backdrop-filter: blur(4px);
            user-select: none;
            -webkit-user-select: none;
        }
        .fs-subtitle-controls .fs-sub-btn:hover,
        .fs-subtitle-controls .fs-sub-btn:active { background: rgba(0,0,0,0.85); }
        .fs-subtitle-controls .fs-sub-sync {
            cursor: default;
            min-width: 42px;
            text-align: center;
            font-family: monospace;
            font-size: 11px;
            color: rgba(255,255,255,0.85);
        }
        /* ★ (2026-09-10) 자막 OFF 상태 표시 — 흐리게 + 취소선으로 한눈에 구분 */
        .sub-toggle-btn { font-weight: 700; letter-spacing: 0.5px; }
        .sub-toggle-btn.sub-off { opacity: 0.45; text-decoration: line-through; }
        .fs-subtitle-controls .fs-sub-sep {
            width: 1px;
            background: rgba(255,255,255,0.2);
            margin: 0 2px;
            align-self: stretch;
        }
        /* 표시 조건: hover 또는 .show-controls (터치로 명시 표시) */
        .player-wrap:hover .fs-subtitle-controls,
        .player-wrap.show-controls .fs-subtitle-controls {
            opacity: 1;
            pointer-events: auto;
        }
        /* 재생 중 hover 안 한 상태: 숨김 (배지/시간 표시와 동일 패턴) */
        .player-wrap.playing .fs-subtitle-controls { opacity: 0; pointer-events: none; }
        .player-wrap.playing:hover .fs-subtitle-controls,
        .player-wrap.playing.show-controls .fs-subtitle-controls {
            opacity: 1;
            pointer-events: auto;
        }
        /* 재생 중 비활동(.fs-idle): 숨김 동기화 — 일시정지 버튼/배지/오디오와 같이 사라짐 */
        /*   .playing:hover와의 특이도 동등화를 위해 :hover 케이스도 명시 */
        .player-wrap.fs-idle .fs-subtitle-controls,
        .player-wrap.fs-idle:hover .fs-subtitle-controls {
            opacity: 0 !important;
            pointer-events: none !important;
        }
        /* 모바일: 작은 패딩/폰트 */
        @media (max-width: 1024px) {
            /* ★ 모바일 (v5.8.1c — 펜닐님 요청): 자막 컨트롤 전체화면에서도 숨김 */
            /*   PC와 달리 모바일에선 화면이 좁아서 컨트롤이 거슬림 */
            /*   네이티브 컨트롤바로 자막 sync 등은 별도 메뉴에서 가능 */
            .player-wrap.has-subs:fullscreen .fs-subtitle-controls,
            .player-wrap.has-subs:-webkit-full-screen .fs-subtitle-controls,
            :fullscreen .player-wrap.has-subs .fs-subtitle-controls,
            :-webkit-full-screen .player-wrap.has-subs .fs-subtitle-controls {
                display: none !important;
            }
            .fs-subtitle-controls {
                bottom: 120px;    /* iOS 컨트롤바 + 여유 — 자막과 더 멀리 */
                right: 8px;
                gap: 3px;
            }
            .fs-subtitle-controls .fs-sub-btn,
            .fs-subtitle-controls .fs-sub-sync {
                padding: 6px 9px;
                font-size: 13px;
            }
            /* ★ v5.8.1j 1차 시도: 모바일 세로에서 작은/세로 동영상 시 컨트롤이 영상 밖으로
               어긋나는 문제 수정 (펜닐님 보고: 동영상 크기 따라 화질 등 컨트롤이 움직임)
               원인: player-wrap width=100%(container)인데 video는 max-height:70vh로 세로 제한 시
                     비율 유지로 width가 축소됨 → player-wrap width > video width
                     → 컨트롤(player-wrap 기준 absolute, right:4px 등)이 영상 우측 검은 여백에 위치
               해결: 일반 미리보기(모달)에서 검증된 방식 차용 — player-wrap을 영상 크기에 맞춤
                     player-wrap을 flex+가운데정렬, video를 height 기준(width:auto)으로 → wrap=video 크기
               제외: audio-wrap(음악)은 별도 처리(라인 371)라 제외
               데스크탑(>1024px) 무영향: 이 규칙은 @media max-width:1024px 안에만 존재
               ⚠️ 1차 시도 — 펜닐님 실기기 테스트 후 값 조정 필요할 수 있음 */
            .container.stream-mode .player-wrap:not(.audio-wrap) {
                display: flex;
                align-items: center;
                justify-content: center;
                max-height: 70vh;
            }
            .container.stream-mode .player-wrap:not(.audio-wrap) > video {
                width: auto !important;
                max-width: 100%;
                height: auto;
                max-height: 70vh;
            }
            /* 전체화면 복원 (위 규칙이 전체화면 영상을 70vh로 줄이지 않도록 — 기존 패턴대로 분리) */
            .container.stream-mode .player-wrap:not(.audio-wrap):fullscreen,
            .container.stream-mode .player-wrap:not(.audio-wrap):-webkit-full-screen {
                max-height: none;
            }
            .container.stream-mode .player-wrap:not(.audio-wrap):fullscreen > video {
                width: auto !important;
                height: 100%;
                max-height: 100vh;
            }
            .container.stream-mode .player-wrap:not(.audio-wrap):-webkit-full-screen > video {
                width: auto !important;
                height: 100%;
                max-height: 100vh;
            }
        }
        @media (max-width: 480px) {
            body { padding: 15px; }
            .container { padding: 25px 20px; border-radius: 12px; }
            .icon { font-size: 48px; margin-bottom: 15px; }
            h1 { font-size: 20px; }
            .filename { font-size: 15px; }
            .info { font-size: 13px; padding: 12px; }
            .btn { padding: 12px 30px; font-size: 15px; }
            .btn-cancel { margin-left: 0; margin-top: 10px; display: block; width: 100%; }
        }
        
        /* ===== FSAudioPlayer 컨테이너 ===== */
        /* .audio-wrap 자체 스타일은 라인 213 (.player-wrap.audio-wrap) 참조 */
        #fs-audio-player {
            width: 100%;
            height: 100%;
            max-width: 100%;
            /* min-height는 부모(.player-wrap.audio-wrap)에서 관리 (다중 트랙 플레이리스트 스크롤 위해) */
        }
        /* ★ (2026-10-26) 선 그림 아이콘(이모지 대신) — 글자색을 따름. 크기는 글자의 1.2em, 상태 아이콘은 뜻 색 */
        .fs-ico { width: 1.2em; height: 1.2em; vertical-align: -0.2em; flex-shrink: 0; }
        .fs-ico-ok { color: #2e7d32; }
        .fs-ico-err { color: #c62828; }
        .fs-ico-warn { color: #b45309; }
        .fs-dot-green { color: #2e9d4a; } .fs-dot-red { color: #d93025; } .fs-dot-gray { color: #9aa0a6; } .fs-dot-blue { color: #1a73e8; } .fs-dot-purple { color: #8e44ad; } .fs-dot-orange { color: #e8710a; }
    </style>
</head>
<body>
<?= fs_icon_sprite() ?>
<script nonce="<?= $cspNonce ?>">window.FS_ICO_EMOJI = <?= fs_icon_map_json() ?>;</script>
<script src="assets/js/fs-icons.js?v=<?= substr(md5_file(__DIR__ . '/assets/js/fs-icons.js'), 0, 10) ?>"></script>
    <div class="container">
        <?php if ($error): ?>
            <div class="icon">❌</div>
            <h1><?= __('share_access_denied') ?></h1>
            <div class="error"><?= htmlspecialchars($error) ?></div>
            <a href="index.php" class="btn"><?= __('share_go_home') ?></a><!-- ★ (2026-11-02 10:28, 42차 점검) '/' 고정이라 하위 폴더(/fs/) 설치에선 사이트 맨 위로 갔음 → share.php 와 같은 폴더 기준 상대 주소 -->
            
        <?php elseif ($needsPassword): ?>
            <div class="icon">🔒</div>
            <h1><?= __('share_password_required') ?></h1>
            <p style="color:#666;margin-bottom:20px;"><?= __('share_password_protected') ?></p>
            <?php if (!empty($sharePwWrong)): ?><div class="error" style="margin-bottom:12px;"><?= htmlspecialchars(__('api_err_share_password_wrong', '비밀번호가 올바르지 않습니다.')) ?></div><?php endif; ?><!-- ★ (2026-11-03 08:06, 48차 점검) -->
            <form method="post" class="password-form">
                <input type="password" name="password" placeholder="<?= __('share_enter_password') ?>" required autofocus>
                <button type="submit" class="btn"><?= __('share_confirm') ?></button>
            </form>
            
        <?php elseif ($share): ?>
            <?php
                $shareType = $share['share_type'] ?? 'download';
            ?>
            
            <?php if ($shareType === 'filedrop'): ?>
                <!-- 파일 드롭 (업로드 전용) -->
                <div class="icon">📤</div>
                <h1><?= __('filedrop_title', '파일 업로드') ?></h1>
                <p class="filename fs-noico"><?= htmlspecialchars($share['filename']) ?></p>
                
                <?php
                    $fdInfo = [];
                    if ($share['max_downloads']) {
                        $remaining = $share['max_downloads'] - ($share['download_count'] ?? 0);
                        $fdInfo[] = __('filedrop_remaining', '남은 업로드') . ": {$remaining}" . __('filedrop_count_unit', '회');
                    }
                    if ($share['expire_at']) {
                        $fdInfo[] = __('filedrop_expire', '만료') . ': ' . substr($share['expire_at'], 0, 16);
                    }
                ?>
                <?php if (!empty($fdInfo)): ?>
                <div class="info"><?= htmlspecialchars(implode(' · ', $fdInfo)) ?></div>
                <?php endif; ?>
                
                <div id="filedrop-zone" class="filedrop-zone">
                    <div class="filedrop-icon">📁</div>
                    <p><?= __('filedrop_drag', '파일을 여기에 끌어놓거나 클릭하세요') ?></p>
                    <input type="file" id="filedrop-input" multiple style="display:none;">
                </div>
                
                <div id="filedrop-list" class="filedrop-list" style="display:none;"></div>
                <div id="filedrop-progress" style="display:none;margin-top:15px;">
                    <div class="fd-progress-track"><div class="fd-progress-fill" id="filedrop-bar"></div></div>
                    <p id="filedrop-status" style="font-size:13px;color:#666;margin-top:5px;"></p>
                </div>
                <button id="filedrop-submit" class="btn" style="display:none;margin-top:15px;">
                    📤 <?= __('filedrop_upload_btn', '업로드') ?>
                </button>
                <div id="filedrop-result" style="display:none;margin-top:15px;"></div>
                
                <style>
                .filedrop-zone {
                    border: 3px dashed #ddd; border-radius: 12px; padding: 40px 20px;
                    cursor: pointer; transition: all 0.3s; margin-top: 15px;
                }
                .filedrop-zone:hover, .filedrop-zone.dragover { border-color: #667eea; background: #f0f2ff; }
                .filedrop-icon { font-size: 48px; margin-bottom: 10px; }
                .filedrop-list { margin-top: 15px; text-align: left; max-height: 200px; overflow-y: auto; }
                .filedrop-item { padding: 8px 12px; background: #f5f5f5; border-radius: 6px; margin-bottom: 5px; font-size: 13px; display: flex; justify-content: space-between; align-items: center; }
                .filedrop-item .remove { cursor: pointer; color: #e74c3c; font-weight: bold; }
                /* ★ (2026-11-11 17:29, 77차 SHM-3) 긴 이름(영문 49자)이면 휴대폰 세로에서 ✕ 가 목록 밖으로 밀려 안 보이고, 결과 줄이 화면을 가로로 넘쳤음(재현) — 이름은 줄바꿈, ✕ 는 줄지 않게 */
                .filedrop-item > span:first-child { min-width: 0; overflow-wrap: anywhere; }
                .filedrop-item .remove { flex-shrink: 0; }
                .result-ok, .result-err { overflow-wrap: anywhere; }
                .fd-progress-track { height: 8px; background: #eee; border-radius: 4px; overflow: hidden; width: 100%; }
                .fd-progress-fill { height: 100%; background: #667eea; border-radius: 4px; transition: width 0.3s; width: 0%; }
                .result-ok { color: #27ae60; } .result-err { color: #e74c3c; }
                </style>
                
                <script nonce="<?= $cspNonce ?>">
                const token = '<?= htmlspecialchars($token, ENT_QUOTES) ?>';
                const password = ''; // 비밀번호는 서버 세션에서 관리됨
                let selectedFiles = [];
                const esc = s => String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
                
                const zone = document.getElementById('filedrop-zone');
                const input = document.getElementById('filedrop-input');
                
                zone.addEventListener('click', () => input.click());
                zone.addEventListener('dragover', (e) => { e.preventDefault(); zone.classList.add('dragover'); });
                zone.addEventListener('dragleave', () => zone.classList.remove('dragover'));
                zone.addEventListener('drop', (e) => {
                    e.preventDefault(); zone.classList.remove('dragover');
                    addFiles(e.dataTransfer.files);
                });
                input.addEventListener('change', () => { addFiles(input.files); input.value = ''; });   // ★ (2026-11-11 17:29, 77차 SHM-2) 고른 뒤 입력칸을 비움 — 종전엔 같은 파일을 다시 고르면(실패 뒤 다시 보내기·✕ 로 뺀 파일 다시 넣기) change 가 안 와 아무 반응이 없었음(재현)
                
                function addFiles(files) {
                    for (const f of files) selectedFiles.push(f);
                    renderList();
                }
                
                let fdUploading = false;   // ★ (2026-11-11 17:29, 77차 SHM-1) 올리는 중엔 목록 ✕ 무시 — 종전엔 올리는 중 ✕ 로 번호가 한 칸씩 밀려, 누른 파일은 그대로 올라가고 그다음 파일이 실패 표시 없이 빠졌음(재현)
                function removeFile(idx) {
                    if (fdUploading) return;
                    selectedFiles.splice(idx, 1);
                    renderList();
                }
                
                function formatSize(b) {
                    if (b < 1024) return b + ' B';
                    if (b < 1048576) return (b/1024).toFixed(1) + ' KB';
                    if (b < 1073741824) return (b/1048576).toFixed(1) + ' MB';
                    return (b/1073741824).toFixed(2) + ' GB';
                }
                
                function renderList() {
                    const list = document.getElementById('filedrop-list');
                    const btn = document.getElementById('filedrop-submit');
                    if (selectedFiles.length === 0) {
                        list.style.display = 'none'; btn.style.display = 'none'; return;
                    }
                    list.style.display = 'block'; btn.style.display = 'inline-block';
                    list.innerHTML = selectedFiles.map((f,i) =>
                        `<div class="filedrop-item"><span>📄 ${esc(f.name)} (${formatSize(f.size)})</span><span class="remove" data-remove-idx="${i}">✕</span></div>`
                    ).join('');
                    list.querySelectorAll('.remove[data-remove-idx]').forEach(el => {
                        el.addEventListener('click', function() { removeFile(parseInt(this.dataset.removeIdx)); });
                    });
                }
                
                async function startFileDropUpload() {
                    if (selectedFiles.length === 0) return;
                    const tFdTotal = <?= json_encode(__('filedrop_total', '전체')) ?>;
                    const progress = document.getElementById('filedrop-progress');
                    const bar = document.getElementById('filedrop-bar');
                    const status = document.getElementById('filedrop-status');
                    const resultDiv = document.getElementById('filedrop-result');
                    const btn = document.getElementById('filedrop-submit');
                    
                    progress.style.display = 'block';
                    btn.disabled = true;
                    fdUploading = true;   // ★ (2026-11-11 17:29, 77차 SHM-1)
                    resultDiv.style.display = 'block';
                    resultDiv.innerHTML = '';
                    
                    let success = 0, fail = 0;
                    // ★ (2026-11-03 08:06, 48차 점검) 10MB 고정이라 PHP 업로드 한도(upload_max_filesize·post_max_size)가 그보다 작은 서버에선 2MB 넘는 파일이 413 으로 실패했음(재현) → api.php server_config 와 같은 계산(한도의 80%, 최소 1MB), 위로는 종전 10MB 그대로
                    const CHUNK_SIZE = <?php $__fdB = function ($v) { $v = trim((string)$v); if ($v === '') return 0; $l = strtolower(substr($v, -1)); $n = (int)$v; if ($l === 'g') $n *= 1073741824; elseif ($l === 'm') $n *= 1048576; elseif ($l === 'k') $n *= 1024; return $n; }; $__fdL = array_filter([$__fdB(ini_get('upload_max_filesize')), $__fdB(ini_get('post_max_size'))], function ($x) { return $x > 0; }); echo (int)max(1048576, min(10485760, $__fdL ? (int)(min($__fdL) * 0.8) : 10485760)); ?>;
                    const PARALLEL = 3;
                    
                    // 파일 1개를 청크로 분할 전송 (검증된 서버 uploadChunk 코어 재사용)
                    const uploadFileChunked = async (f, onProgress) => {
                        const totalChunks = Math.max(1, Math.ceil(f.size / CHUNK_SIZE));
                        const uploadId = 'fd_' + Date.now() + '_' + Math.random().toString(36).substr(2, 9);
                        
                        const sendChunk = async (chunkIndex, rl429 = 0) => {   // ★ (2026-11-12 04:12, 92차 개선 RL429-2) rl429: 요청 제한(429) 다시 보내기 횟수
                            const start = chunkIndex * CHUNK_SIZE;
                            const end = Math.min(start + CHUNK_SIZE, f.size);
                            const blob = f.slice(start, end);
                            const fd = new FormData();
                            fd.append('action', 'filedrop_chunk_upload');
                            fd.append('token', token);
                            if (password) fd.append('password', password);
                            fd.append('filename', f.name);
                            fd.append('chunkIndex', chunkIndex);
                            fd.append('totalChunks', totalChunks);
                            fd.append('totalSize', f.size);
                            fd.append('uploadId', uploadId);
                            fd.append('lastModified', Math.floor((f.lastModified || 0) / 1000));   // ★ (2026-11-03 08:05, 48차 점검) 초 단위(일반 업로드와 같게)
                            fd.append('chunk', blob, f.name);
                            const res = await fetch('api.php?action=filedrop_chunk_upload', { method: 'POST', body: fd });
                            // ★ (2026-11-12 04:12, 92차 개선 RL429-2) 업로드 요청 제한(IP당 분당 1000건, 서버 한도는 그대로)에 걸리면 잠시 기다렸다 같은 조각을 다시 보냄(90차 RGR9-N2 탐색기 업로드와 같은 5·10·15·20·20·20초, 창을 닫으면 멈춤) — 종전엔 바로 실패로 쳐, 같은 분에 다른 업로드 950건이 있으면 100개 중 50개가 '요청이 너무 많습니다'로 실패했음(재현)
                            if (res.status === 429 && rl429 < 6) {
                                await new Promise(r => setTimeout(r, Math.min(5000 * (rl429 + 1), 20000)));
                                return sendChunk(chunkIndex, rl429 + 1);
                            }
                            return await res.json();
                        };
                        
                        let doneChunks = 0;
                        // ★ (2026-11-02 10:29, 42차 점검) 마지막 조각은 다른 조각이 모두 끝난 뒤 따로 보냄 — 서버가 마지막 조각에서 업로드 수를 잠금 안에서 먼저 잡으므로
                        //   (ShareManager::uploadToFileDropChunk) 마지막 조각이 늘 조립을 끝내는 조각이 되게 함. 종전엔 마지막 묶음 3개가 함께 가 어느 조각이 조립할지 정해지지 않았음
                        const lastIdx = totalChunks - 1;
                        for (let batch = 0; batch < totalChunks; batch = (batch + PARALLEL > lastIdx && batch < lastIdx) ? lastIdx : batch + PARALLEL) {
                            const promises = [];
                            for (let j = 0; j < PARALLEL && batch + j < totalChunks && (batch + j < lastIdx || batch === lastIdx); j++) {
                                promises.push(sendChunk(batch + j));
                            }
                            const results = await Promise.all(promises);
                            doneChunks += results.length;
                            // 청크 단위 진행률 콜백 (큰 파일도 진행 상황 표시)
                            if (onProgress) onProgress(Math.min(doneChunks, totalChunks) / totalChunks);
                            // ★ (2026-10-29 01:12, 14차) 실패를 먼저 봄 — '이미 조립됨'(deduped) 응답이 먼저 오면 실제 조립 실패(검사 거부 등)를 놓쳤음
                            const _fail = results.find(r => r.success === false);
                            if (_fail) return _fail;
                            const _done = results.find(r => r.complete && !r.deduped) || results.find(r => r.complete);
                            if (_done) return _done;
                        }
                        return { success: true };
                    };
                    
                    for (let i = 0; i < selectedFiles.length; i++) {
                        const f = selectedFiles[i];
                        const fileStartTime = Date.now();
                        status.textContent = `${i+1}/${selectedFiles.length}: ${f.name}`;
                        
                        try {
                            // 전체 진행률 = (완료 파일 수 + 현재 파일 청크 진행) / 전체 파일 수
                            const data = await uploadFileChunked(f, (fileProgress) => {
                                const overall = ((i + fileProgress) / selectedFiles.length) * 100;
                                bar.style.width = overall.toFixed(1) + '%';
                                // 진행 정보
                                const uploaded = Math.min(f.size, Math.round(f.size * fileProgress));
                                const pct = Math.round(fileProgress * 100);
                                const elapsed = (Date.now() - fileStartTime) / 1000;
                                let speedStr = '';
                                if (elapsed > 0.5 && uploaded > 0) {
                                    speedStr = ` · ${formatSize(uploaded / elapsed)}/s`;
                                }
                                // 1줄: 카운트 + 파일명 / 2줄: 현재 파일 용량(%) + 속도
                                let info = `${i+1}/${selectedFiles.length}: ${f.name}\n${formatSize(uploaded)} / ${formatSize(f.size)} (${pct}%)${speedStr}`;
                                // 여러 파일이면 전체 진행률도 표시
                                if (selectedFiles.length > 1) {
                                    info += `\n${tFdTotal} ${overall.toFixed(0)}%`;
                                }
                                status.textContent = info;
                                status.style.whiteSpace = 'pre-line';
                            });
                            if (data.success) {
                                resultDiv.innerHTML += `<div class="result-ok">✅ ${esc(data.filename || f.name)}</div>`;
                                success++;
                            } else {
                                resultDiv.innerHTML += `<div class="result-err">❌ ${esc(f.name)}: ${esc(data.error)}</div>`;
                                fail++;
                            }
                        } catch(e) {
                            resultDiv.innerHTML += `<div class="result-err">❌ ${esc(f.name)}: ${esc(e.message)}</div>`;
                            fail++;
                        }
                    }
                    
                    bar.style.width = '100%';
                    status.textContent = `<?= __('filedrop_complete', '완료') ?>: ${success}<?= __('filedrop_success_unit', '개 성공') ?>${fail ? `, ${fail}<?= __('filedrop_fail_unit', '개 실패') ?>` : ''}`;
                    btn.disabled = false;
                    fdUploading = false;   // ★ (2026-11-11 17:29, 77차 SHM-1)
                    selectedFiles = [];
                    document.getElementById('filedrop-list').style.display = 'none';
                    btn.style.display = 'none';
                }
                
                // 인라인 onclick 대신 이벤트 바인딩 (CSP 호환)
                var fdBtn = document.getElementById('filedrop-submit');
                if (fdBtn) fdBtn.addEventListener('click', function() { startFileDropUpload(); });
                </script>
            
            <?php else: ?>
            <?php
                $ext = strtolower(pathinfo($share['filename'], PATHINFO_EXTENSION));
                $videoExts = ['mp4','webm','ogg','mov','avi','mkv','wmv','flv','ts','m2ts','mts','mpg','mpeg','m4v','3gp', 'asf','vob','ogv','3g2','divx','xvid','rm','rmvb','f4v','tp','trp'];   // ★ (2026-12-20 17:33, 708차 펜닐 요청 '706차 기록의 vob·rmvb 등·공유 페이지 asf — 알아서 해줘') 공유 파일 재생 — 탐색기·미디어가 동영상으로 보는 형식(브라우저가 못 트는 것은 아래 $nativeVideo 밖이라 wmv 처럼 변환 재생). 종전은 '3gp' 까지
                $audioExts = ['mp3', 'm4a', 'm4b', 'aac', 'ogg', 'oga', 'opus', 'flac', 'wav', 'weba'];   // ★ (2026-10-08) 음악은 웹 플레이어가 여는 형식만(펜닐 결정 — wma·ape·alac·aiff 는 브라우저가 재생 못 함)
                $isVideo = in_array($ext, $videoExts);
                $isAudio = in_array($ext, $audioExts);
                // ★ (2026-10-31 12:03, 34차 전체 점검) .ogg 는 두 목록에 다 있어 음악 플레이어 대신 맨 <video> 로 열렸음 → 탐색기·폴더 공유처럼 음악으로.
                //   폴더 공유는 이름이 'x.mp4' 여도 단일 파일 플레이어로 가지 않게(재생할 트랙이 없으면 받기 화면)
                if ($isAudio) $isVideo = false;
                if (!empty($share['is_dir'])) { $isVideo = false; $isAudio = false; }
                
                // 폴더 stream 공유: 폴더 안 미디어 트랙 자동 검색 (직속 파일만, audio + video)
                $isFolderStream = !empty($share['is_dir']) && $shareType === 'stream';
                $folderTracks = [];
                $folderAudioTracks = [];
                $folderVideoTracks = [];
                $isFolderAudioPlaylist = false;
                $isFolderVideoPlaylist = false;
                if ($isFolderStream) {
                    $folderTracks = $shareManager->getSharedFolderTracks($token, null) ?: [];
                    
                    // type 필드로 audio/video 분리
                    foreach ($folderTracks as $t) {
                        if (($t['type'] ?? '') === 'audio') $folderAudioTracks[] = $t;
                        elseif (($t['type'] ?? '') === 'video') $folderVideoTracks[] = $t;
                    }
                    
                    $audioCount = count($folderAudioTracks);
                    $videoCount = count($folderVideoTracks);
                    
                    // 다수 우선 + 동률 시 영상 우선 (펜닐님 결정)
                    if ($audioCount > 0 || $videoCount > 0) {
                        if ($videoCount >= $audioCount) {
                            // 영상 우선 (다수 또는 동률)
                            $isFolderVideoPlaylist = true;
                            $folderTracks = $folderVideoTracks;  // 화면에 표시할 트랙은 영상만
                        } else {
                            // 음악 다수
                            $isFolderAudioPlaylist = true;
                            $folderTracks = $folderAudioTracks;  // 화면에 표시할 트랙은 음악만
                        }
                    }
                } elseif ($pageSubFile !== null) {
                    // ★ 영상 sub-file 모드: 사이드 패널용 영상 트랙 목록 보존
                    //   라인 260 $share['is_dir'] = 0 처리로 $isFolderStream = false가 되어 트랙 데이터가
                    //   비워지므로, 사이드 패널 렌더링을 위해 영상 트랙 다시 채움
                    $_subAllTracks = $shareManager->getSharedFolderTracks($token, null) ?: [];
                    $folderTracks = array_values(array_filter($_subAllTracks, fn($t) => ($t['type'] ?? '') === 'video'));
                }
                
                /*
                // ★ 디버그 로그 (펜닐님 진단용 — 임시) — 주석처리됨 (다음 디버깅 위해 보존)
                $_folderDebugDir = __DIR__ . '/data/debug';
                if (!is_dir($_folderDebugDir)) @mkdir($_folderDebugDir, 0755, true);
                $_folderDebugFile = $_folderDebugDir . '/folder_stream_debug.log';
                @file_put_contents(
                    $_folderDebugFile,
                    '[' . date('Y-m-d H:i:s') . '] [SHARE-PHP] 진단 시작' . "\n" .
                    '  - filename: ' . $share['filename'] . "\n" .
                    '  - is_dir: ' . ($share['is_dir'] ?? 'NULL') . "\n" .
                    '  - shareType: ' . $shareType . "\n" .
                    '  - isFolderStream: ' . ($isFolderStream ? 'TRUE' : 'FALSE') . "\n" .
                    '  - folderTracks count: ' . count($folderTracks) . "\n" .
                    '  - isFolderAudioPlaylist: ' . ($isFolderAudioPlaylist ? 'TRUE' : 'FALSE') . "\n" .
                    '  - tracks: ' . json_encode(array_map(fn($t) => $t['file'] ?? '?', array_slice($folderTracks, 0, 5)), JSON_UNESCAPED_UNICODE) . "\n",
                    FILE_APPEND
                );
                */
                
                $isStreamable = (($isVideo || $isAudio) && $shareType === 'stream') || $isFolderAudioPlaylist || $isFolderVideoPlaylist;
                
                // 브라우저 네이티브 지원 포맷 (확장자 기반 1차 판단)
                $nativeVideo = ['mp4','webm','ogg'];
                $nativeAudio = ['mp3','wav','ogg','flac','m4a','aac','opus'];
                $needsTranscode = $isVideo && !in_array($ext, $nativeVideo);
                // ★ (2026-09-11) 재생방식 셀렉트(일반재생/트랜스코딩)를 내보낼지 — **mp4 한정**이다.
                //   [왜 mp4 만] 탐색기(app.js)가 `_navExt === 'mp4'` 조건을 쓰는데 공유만
                //   mp4/webm/ogg 전부 내보내 **두 화면의 동작이 달랐다**(펜닐 지적).
                //   기준을 탐색기에 맞춘다.
                //   [왜 $needsTranscode 로 가르지 않나] $needsTranscode 는 코덱 미지원·500MB 초과·
                //   force_transcode 로도 켜진다. 그 경우 확장자는 mp4 라 일반재생이 실제로 가능하므로
                //   선택지를 남겨야 한다(모바일 500MB 케이스). 반면 .ts 처럼 확장자 자체가 브라우저
                //   재생 불가면 눌러도 되지 않으므로 아예 내보내지 않는다.
                $canPlayNative = $isVideo && $ext === 'mp4';
                
                // ★ 디버그 로그 (펜닐님 진단용 — 비활성화: 함수 본체만 주석, 호출은 no-op)
                //   재활성 시 아래 본체 주석 해제하면 즉시 작동
                $_codecLog = function($msg) {
                    /*
                    $_dir = __DIR__ . '/data/debug';
                    if (!is_dir($_dir)) @mkdir($_dir, 0755, true);
                    @file_put_contents(
                        $_dir . '/codec_debug.log',
                        '[' . date('Y-m-d H:i:s') . '] [SHARE-PHP] ' . $msg . "\n",
                        FILE_APPEND
                    );
                    */
                };
                $_codecLog('=== 코덱 진단 시작 ===');
                $_codecLog('share filename: ' . ($share['filename'] ?? 'NULL'));
                $_codecLog('share is_dir: ' . ($share['is_dir'] ?? 'NULL'));
                $_codecLog('pageSubFile: ' . ($pageSubFile ?? 'NULL'));
                $_codecLog('ext: ' . $ext);
                $_codecLog('isVideo: ' . ($isVideo ? 'TRUE' : 'FALSE'));
                $_codecLog('isAudio: ' . ($isAudio ? 'TRUE' : 'FALSE'));
                $_codecLog('needsTranscode (초기): ' . ($needsTranscode ? 'TRUE' : 'FALSE'));
                $_codecLog('isVideo && !needsTranscode: ' . (($isVideo && !$needsTranscode) ? 'TRUE → ffprobe 진입' : 'FALSE → ffprobe 스킵'));
                // ============================================================
                
                // 네이티브 포맷이라도 코덱/크기 체크 (ffprobe)
                $videoCodec = '';
                $audioCodec = '';   // ★ (2026-10-22) 음성 코덱 — 브라우저가 못 푸는 음성(AC-3 등)이면 화면에서 트랜스코딩으로 넘기는 데 씀(data-acodec)
                $videoResolution = '';
                $fileSize = $share['size'] ?? 0;
                $_shareAudioCount = 0;   // ★ (2026-09-26) 음성 개수(아래 조사 블록에서 셈 — 조사하지 않으면 0)
                if ($isVideo && !$needsTranscode) {
                    // 실제 파일 경로 구하기
                    $_db = JsonDB::getInstance();
                    $_shareRec = $_db->find('shares', ['token' => $token]);
                    $_storageRec = $_shareRec ? $_db->find('storages', ['id' => $_shareRec['storage_id']]) : null;
                    $_codecLog('shareRec found: ' . ($_shareRec ? 'YES' : 'NO'));
                    $_codecLog('storageRec found: ' . ($_storageRec ? 'YES' : 'NO'));
                    if ($_storageRec) {
                        $_sType = $_storageRec['storage_type'] ?? 'local';
                        if ($_sType === 'home') {
                            $_owner = $_db->find('users', ['id' => $_storageRec['owner_id'] ?? 0]);
                            $_bPath = (defined('USER_FILES_ROOT') ? USER_FILES_ROOT : '') . DIRECTORY_SEPARATOR . ($_owner['username'] ?? 'unknown');
                        } elseif ($_sType === 'shared') {
                            $_bPath = defined('SHARED_FILES_ROOT') ? SHARED_FILES_ROOT : (DATA_PATH . DIRECTORY_SEPARATOR . 'shared');
                        } else {
                            $_bPath = $_storageRec['path'] ?? '';
                        }
                        $_codecLog('basePath: ' . $_bPath);
                        // ★ 폴더 stream + sub-file: 폴더 경로 + sub-file basename = 실제 영상 파일
                        if ($pageSubFile !== null) {
                            $_realFile = $_bPath . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $_shareRec['file_path']) . DIRECTORY_SEPARATOR . $pageSubFile;
                            $_codecLog('realFile (sub-file 모드): ' . $_realFile);
                        } else {
                            $_realFile = $_bPath . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $_shareRec['file_path']);
                            $_codecLog('realFile (단일): ' . $_realFile);
                        }
                        $_codecLog('file_exists: ' . (file_exists($_realFile) ? 'YES' : 'NO'));
                        
                        if (file_exists($_realFile)) {
                            $fileSize = filesize($_realFile) ?: $fileSize;
                            // ffprobe/ffmpeg 경로
                            // ★ (2026-11-02 11:49, 43차 점검) 아무도 안 쓰는 settings['thumbnails'] 를 읽어 관리자가 넣은 경로가 늘 빈 값 → PATH 에 없으면 코덱 판정이 빠졌음.
                            //   화면 저장 위치(data/site_settings.json 최상위 ffprobe_path·ffmpeg_path)를 먼저 읽고, 옛 키에 값이 있으면 대체로 받음
                            $_settings = $_db->load('settings');
                            $_thumbSettings = $_settings['thumbnails'] ?? [];
                            $_siteSetFile = DATA_PATH . DIRECTORY_SEPARATOR . 'site_settings.json';
                            $_siteSet = is_file($_siteSetFile) ? (json_decode(preg_replace('/^\xEF\xBB\xBF/', '', (string)@file_get_contents($_siteSetFile)), true) ?: []) : [];   // ★ (2026-11-04 01:32, 54차 점검) 메모장 등으로 고쳐 BOM 이 붙으면 빈 설정으로 읽혔음(재현) → api.php(43차)와 같이 BOM 제거
                            if (!is_array($_siteSet)) $_siteSet = [];
                            $_probeBin = '';
                            $_ffprobePath = trim((string)($_siteSet['ffprobe_path'] ?? ''));
                            if ($_ffprobePath === '') $_ffprobePath = trim((string)($_thumbSettings['ffprobe_path'] ?? ''));
                            $_ffmpegPath = trim((string)($_siteSet['ffmpeg_path'] ?? ''));
                            if ($_ffmpegPath === '') $_ffmpegPath = trim((string)($_thumbSettings['ffmpeg_path'] ?? ''));
                            $_codecLog('ffprobe_path 설정: ' . ($_ffprobePath ?: '(빈값)'));
                            $_codecLog('ffmpeg_path 설정: ' . ($_ffmpegPath ?: '(빈값)'));
                            if ($_ffprobePath && @is_executable($_ffprobePath)) $_probeBin = $_ffprobePath;
                            elseif ($_ffmpegPath && @is_executable($_ffmpegPath)) $_probeBin = $_ffmpegPath;
                            else { foreach (['ffprobe', 'ffmpeg'] as $_bin) { $out = @shell_exec("$_bin -version 2>&1"); if ($out && strpos($out, 'version') !== false) { $_probeBin = $_bin; break; } } }
                            $_codecLog('probeBin 선택: ' . ($_probeBin ?: '(없음 → ffprobe 스킵!)'));
                            
                            if ($_probeBin) {
                                // ★ (2026-11-04 01:37, 54차 점검) 탐색기 getMediaInfo(34차 Z17-5 runCmdLimited)와 같게 배열 proc_open(셸 없음) + 300초 제한, '-i' 정보는 stderr 라 out+err 합침 —
                                //   종전엔 escapeshellarg+shell_exec 라 윈도우에서 % ! " 가 공백으로 바뀌어 '100%.mp4' 등은 다른 경로를 열어 코덱이 비고(정적 확인), 시간 제한도 없었음.
                                //   proc_open 이 막혔거나 임시 파일을 못 만들 때만 종전 방식 그대로
                                $_probeOut = null;
                                $_pDis = array_map('trim', explode(',', (string)@ini_get('disable_functions')));
                                $_pFo = $_pFe = false;
                                if (function_exists('proc_open') && function_exists('proc_get_status') && !in_array('proc_open', $_pDis, true)
                                    && ($_pFo = @tempnam(sys_get_temp_dir(), 'fssp')) && ($_pFe = @tempnam(sys_get_temp_dir(), 'fssp'))) {
                                    $_pProc = @proc_open([$_probeBin, '-i', $_realFile], [0 => ['pipe', 'r'], 1 => ['file', $_pFo, 'w'], 2 => ['file', $_pFe, 'w']], $_pPipes);
                                    $_probeOut = '';
                                    if (is_resource($_pProc)) {
                                        if (isset($_pPipes[0])) fclose($_pPipes[0]);
                                        $_pT0 = microtime(true);
                                        while (($_pSt = @proc_get_status($_pProc)) && !empty($_pSt['running'])) {
                                            if (microtime(true) - $_pT0 > 300) { @proc_terminate($_pProc, 9); break; }
                                            usleep(30000);
                                        }
                                        @proc_close($_pProc);
                                        $_probeOut = (string)@file_get_contents($_pFo, false, null, 0, 8 * 1048576) . (string)@file_get_contents($_pFe, false, null, 0, 8 * 1048576);
                                    }
                                }
                                if ($_pFo) @unlink($_pFo);
                                if ($_pFe) @unlink($_pFe);
                                if ($_probeOut === null) $_probeOut = @shell_exec(escapeshellarg($_probeBin) . ' -i ' . escapeshellarg($_realFile) . ' 2>&1');
                                // ★ (2026-09-26) 음성 개수 — 탐색기 getMediaInfo 의 audio_count 와 같은 식(mp4 의 '#0:1[0x2]' 도 셈)
                                $_shareAudioCount = (int)preg_match_all('/Stream\s+#\d+:\d+.*Audio:/i', (string)$_probeOut);
                                $_codecLog('probeOut 길이: ' . strlen((string)$_probeOut));
                                $_codecLog('probeOut 일부: ' . substr((string)$_probeOut, 0, 500));
                                if (preg_match('/Stream\s+#\d+:\d+.*Video:\s*(\w+)/i', $_probeOut, $_vm)) {
                                    $videoCodec = strtolower($_vm[1]);
                                    $_codecLog('videoCodec 추출: ' . $videoCodec);
                                } else {
                                    $_codecLog('videoCodec 추출 실패');
                                }
                                if (preg_match('/Stream\s+#\d+:\d+.*Audio:\s*(\w+)/i', (string)$_probeOut, $_am)) {
                                    $audioCodec = strtolower($_am[1]);   // ★ (2026-10-22) 첫 음성의 코덱(탐색기 getMediaInfo 의 audio_codec 과 같은 식)
                                }
                                if (preg_match('/(\d{2,5})x(\d{2,5})/', $_probeOut, $_rm)) {
                                    $videoResolution = $_rm[1] . 'x' . $_rm[2];
                                }
                                // 코덱 미지원 → 트랜스코딩
                                $nativeCodecs = ['h264', 'vp8', 'vp9', 'av1'];
                                $_codecLog('videoCodec in nativeCodecs: ' . (in_array($videoCodec, $nativeCodecs) ? 'YES (네이티브 재생)' : 'NO (트랜스코드)'));
                                // ★ (2026-09-30) HEVC 는 브라우저가 확실히 재생하는 애플 기기(아이폰·아이패드의 모든 브라우저, 맥 사파리)면
                                //   일반재생 빠른 시작(서버가 fMP4 조각으로 복사)으로 — 서버는 브라우저 지원을 직접 알 수 없어 기기로만 가린다.
                                //   못 풀면 빠른 시작이 트랜스코딩으로 넘긴다(_shareTriggerTranscode). 그 밖의 기기는 종전처럼 트랜스코딩.
                                $_ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
                                $_hevcFastUa = ($videoCodec === 'hevc') && ($ext ?? '') === 'mp4' && ($shareType ?? '') === 'stream'
                                    && (preg_match('/iPhone|iPad|iPod/i', $_ua)
                                        || (preg_match('/Macintosh/i', $_ua) && preg_match('/Safari\//', $_ua) && !preg_match('/Chrome|Chromium|CriOS|Edg|Firefox|FxiOS|OPR/i', $_ua)));
                                if ($videoCodec && !in_array($videoCodec, $nativeCodecs) && !$_hevcFastUa) {
                                    $needsTranscode = true;
                                    // ★ (2026-09-11) 코덱 미지원이면 네이티브로 못 트므로 재생방식 셀렉트도 내린다.
                                    //   탐색기(app.js)의 `!needsTranscodeByCodec && ext==='mp4'` 조건과 맞추는 것.
                                    //   이 판정은 $canPlayNative 계산(위쪽)보다 뒤에 오므로 여기서 다시 내려준다.
                                    $canPlayNative = false;
                                    $_codecLog('needsTranscode 설정: TRUE');
                                }
                            }
                        }
                    }
                    
                    // 모바일 + 500MB 이상 → 트랜스코딩
                    if (!$needsTranscode && $fileSize > 500 * 1024 * 1024) {
                        $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
                        if (preg_match('/Android|iPhone|iPad|iPod|Mobile/i', $ua)) {
                            $needsTranscode = true;
                        }
                    }
                    // ★ (2026-09-26) 휴대폰에서 음성이 2개 이상인 파일도 트랜스코딩 — 바로 위 500MB 규칙과 같은 방식(탐색기와 같은 규칙).
                    //   다국어 mp4 는 파일 앞 목차가 음성 수만큼 커서 아이폰 일반 재생이 한참 반응이 없었다(펜닐 제보). 트랜스코딩은 서버가 첫 음성으로 보낸다.
                    if (!$needsTranscode && $_shareAudioCount >= 2) {
                        if (preg_match('/Android|iPhone|iPad|iPod|Mobile/i', $_SERVER['HTTP_USER_AGENT'] ?? '')) {
                            $needsTranscode = true;
                        }
                    }
                    // ★ 재생방식 셀렉트 '트랜스코딩' 선택 시(force_transcode=1로 새로고침) 강제 트랜스코딩
                    //   (PC/모바일 공통 — 네이티브 분기에서 사용자가 트랜스코딩 선택한 경우)
                    if (!$needsTranscode && isset($_GET['force_transcode']) && $_GET['force_transcode'] === '1') {
                        $needsTranscode = true;
                    }
                }
                $_codecLog('=== 최종 needsTranscode: ' . ($needsTranscode ? 'TRUE' : 'FALSE') . ' ===');
                
                // ★ 비번 URL 비포함: 라인 31의 $password = $_POST['password']로 GET의 password는 읽지 않음
                //   (dead code 제거) + 비로그인 사용자 환경에서 프록시/로그 노출 방지
                //   세션 인증($_SESSION['share_authenticated'][$token])으로 audio/video 모두 통과
                $streamUrl = "share.php?t=" . urlencode($token) . "&download=1&stream=1";
                // ★ 폴더 stream + sub-file: 트랙별 streamUrl
                if ($pageSubFile !== null) {
                    $streamUrl .= "&file=" . urlencode($pageSubFile);
                }
// ★ (2026-09-30) 일반재생 빠른 시작(원본 스트리밍 방식 — 다시 인코딩 없이 키프레임 조각, 원본 화질). 탐색기와 같은 조건:
//   스트리밍 공유 · mp4 · 트랜스코딩 아님 · H.264 · 음성 1개 이하. 코덱을 모르면(ffprobe 없음 등) 종전 일반재생.
//   서버 처리는 ShareManager::downloadShare(모든 공유 검증 뒤) → FileManager::directStreamFile.
$fastNative = !empty($isVideo) && empty($needsTranscode) && !empty($canPlayNative) && ($ext ?? '') === 'mp4'
    && (($videoCodec ?? '') === 'h264' || (($videoCodec ?? '') === 'hevc' && !empty($_hevcFastUa))) && ($shareType ?? '') === 'stream';   // ★ (2026-09-30) HEVC·음성 여러 개도
                
                // 같은 폴더의 자막 파일 자동 검색
                $autoSubtitles = [];
                try {
                if ($isVideo) {
                    $db = JsonDB::getInstance();
                    $shareRecord = $db->find('shares', ['token' => $token]);
                    if ($shareRecord) {
                        $storageRecord = $db->find('storages', ['id' => $shareRecord['storage_id']]);
                        // 스토리지 타입별 실제 경로 계산
                        $sType = $storageRecord["storage_type"] ?? "local";
                        if ($sType === "home") {
                            $owner = $db->find("users", ["id" => $storageRecord["owner_id"] ?? 0]);
                            $basePath = (defined("USER_FILES_ROOT") ? USER_FILES_ROOT : "") . DIRECTORY_SEPARATOR . ($owner["username"] ?? "unknown");
                        } elseif ($sType === "shared") {
                            $basePath = defined("SHARED_FILES_ROOT") ? SHARED_FILES_ROOT : (DATA_PATH . DIRECTORY_SEPARATOR . "shared");
                        } else {
                            $basePath = $storageRecord["path"] ?? "";
                        }
                        if ($basePath && is_dir($basePath)) {
                            $filePath = $shareRecord['file_path'];
                            // ★ 폴더 stream + sub-file: 폴더 안 sub-file 기준으로 자막 검색
                            if ($pageSubFile !== null) {
                                // 폴더 = $shareRecord['file_path'], sub-file = basename
                                $dir = $filePath;  // 폴더 자체가 검색 디렉토리
                                $videoBase = strtolower(pathinfo($pageSubFile, PATHINFO_FILENAME));
                            } else {
                                $dir = dirname($filePath);
                                $videoBase = strtolower(pathinfo($filePath, PATHINFO_FILENAME));
                            }
                            $fullDir = $basePath . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $dir);
                            if (is_dir($fullDir)) {
                                $subExts = ['srt', 'smi', 'sami', 'vtt', 'ass', 'ssa'];
                                // ★ (2026-11-01 09:43, 38차 점검) 찾는 조건에 구분자 검사가 없어 '1.mp4' 에 '10.srt'·'1000_private.srt', 이름이 빈 '.mp4' 엔 폴더 자막 전부가
                                //   (단일 공유는 공유 범위 밖인 부모 폴더) 페이지 소스로 나갔음 → 아래 $subRank 와 같은 규칙(같은 이름 / 앞부분이 같고 바로 뒤가 구분자)만, 빈 이름·숨김 이름은 제외
                                $_subSep = function ($c) { return $c === '.' || $c === '-' || $c === '_' || $c === ' ' || $c === '[' || $c === '('; };
                                $_subHid = class_exists('HiddenItems') ? HiddenItems::mapFor((int)$shareRecord['storage_id']) : null;
                                // ★ (2026-11-02 08:59, 41차 점검) 맥에서 온 NFD 이름(영상)과 윈도우에서 만든 NFC 이름(자막)은 바이트가 달라 짝을 못 찾았음 →
                                //   비교할 때만 양쪽을 NFC 로(Normalizer 는 intl — 없거나 UTF-8 이 아니면 종전처럼 바이트 그대로). 파일 이름·$videoBase 값은 그대로
                                $_subNfc = function ($v) { if (class_exists('Normalizer') && preg_match('/[\x80-\xFF]/', $v)) { $n = \Normalizer::normalize($v, \Normalizer::FORM_C); if (is_string($n)) return $n; } return $v; };
                                $_vbN = $_subNfc($videoBase);
                                foreach (($videoBase !== '' ? (scandir($fullDir) ?: []) : []) as $f) {
                                    if ($f === '.' || $f === '..') continue;
                                    if ($f[0] === '.' || ($_subHid !== null && (HiddenItems::isSystemName($f)
                                        || HiddenItems::isUserHidden((int)$shareRecord['storage_id'], trim(HiddenItems::norm((string)$dir) . '/' . $f, '/'), $_subHid)))) continue;
                                    $fext = strtolower(pathinfo($f, PATHINFO_EXTENSION));
                                    $fbase = $_subNfc(strtolower(pathinfo($f, PATHINFO_FILENAME)));   // ★ (2026-11-02 08:59, 41차 점검) 비교용 NFC(위 $_subNfc)
                                    if ($fbase !== '' && in_array($fext, $subExts) && (
                                        $fbase === $_vbN ||
                                        (strpos($fbase, $_vbN) === 0 && $_subSep(substr($fbase, strlen($_vbN), 1))) ||
                                        (strpos($_vbN, $fbase) === 0 && $_subSep(substr($_vbN, strlen($fbase), 1)))
                                    )) {
                                        $subFullPath = $fullDir . DIRECTORY_SEPARATOR . $f;
                                        // ★ (2026-11-04 01:37, 54차 점검) 자막 한 파일 10MB 넘으면 자동 자막에서 빼고 서버 로그만 — 종전엔 상한 없이 읽어 페이지에 (두 번) 넣어
                                        //   20MB ASS 하나로 페이지가 42.7MB 였음(재현). 글꼴 넣은 큰 ASS(수 MB)는 그대로 나오게 넉넉히 10MB
                                        $_subSz = @filesize($subFullPath);
                                        if ($_subSz !== false && $_subSz > 10 * 1048576) {
                                            if (function_exists('fsLog')) fsLog('공유 페이지 자동 자막 제외(10MB 초과): ' . $f . ' (' . $_subSz . ' bytes)', 'warning');
                                            continue;
                                        }
                                        $subContent = @file_get_contents($subFullPath);
                                        if ($subContent !== false) {
                                            // 인코딩 자동 감지: UTF-16 LE/BE, UTF-8 BOM, EUC-KR
                                            $b = $subContent;
                                            if (strlen($b) >= 2 && ord($b[0]) === 0xFF && ord($b[1]) === 0xFE) {
                                                $subContent = mb_convert_encoding(substr($b, 2), 'UTF-8', 'UTF-16LE');
                                            } elseif (strlen($b) >= 2 && ord($b[0]) === 0xFE && ord($b[1]) === 0xFF) {
                                                $subContent = mb_convert_encoding(substr($b, 2), 'UTF-8', 'UTF-16BE');
                                            } elseif (strlen($b) >= 3 && ord($b[0]) === 0xEF && ord($b[1]) === 0xBB && ord($b[2]) === 0xBF) {
                                                $subContent = substr($b, 3);
                                            } elseif (!mb_check_encoding($b, 'UTF-8')) {
                                                $subContent = mb_convert_encoding($b, 'UTF-8', 'EUC-KR,CP949,SJIS');
                                                // ★ (2026-11-12 19:45, 103차 개선 Y1) SJIS 로 읽혔어도 전각 가나가 하나도 없고, 반각 가나 바로 뒤에 영문 글자가 끼어 있으면(확장 한글의 둘째 바이트가
                                                //   SJIS 에선 영문으로 보이는 흔적) CP949 로 다시 읽어 한글이 90% 이상이고 같은 흔적이 없고 흔한 한글 음절이 하나라도 있을 때만 CP949 로 — 종전엔 '똠방각하 햏자 뷁 쀍' 한 줄 자막이
                                                //   '慶ｹ豌｢ﾇﾏ ﾁdﾀﾚ 誹 力' 로 깨졌음(재현). 가나가 있는 일본어 SJIS·일반 CP949·UTF-8·BOM·UTF-16 은 이 조건에 들지 않아 종전 그대로
                                                if (!preg_match('/[\x{3041}-\x{30FF}]/u', $subContent) && preg_match('/[\x{FF61}-\x{FF9F}]([A-Za-z][^\x00-\x7F]|[a-z](?![A-Za-z]))/u', $subContent)
                                                    && !mb_check_encoding($b, 'EUC-KR') && mb_check_encoding($b, 'CP949') && $subContent === @mb_convert_encoding($b, 'UTF-8', 'SJIS')) {
                                                    $_subKo = mb_convert_encoding($b, 'UTF-8', 'CP949');
                                                    if (!preg_match('/[^\x00-\x7F][A-Za-z]/u', $_subKo) && preg_match('/[이다는하고에가지기의를을서자사리로도나어한아요게대니들시수해그내주면라만거정일인우제보전부말여오구원장소동성신경까야것네안모각조두방마비저히미무상계실결문생러유연래국중화할했데잘좋왜뭐너난돼봐와줘습세녕반갑감합죠걸알았있없같됐렇쪽개워빨괜찮걱진짜엄빠형누친학교회집먹싫늘]/u', $_subKo)
                                                        && preg_match_all('/[\x{AC00}-\x{D7A3}]/u', $_subKo) * 10 >= preg_match_all('/[^\x00-\x7F]/u', $_subKo) * 9) $subContent = $_subKo;
                                                    unset($_subKo);
                                                }
                                            }
                                            $autoSubtitles[] = [
                                                'name' => $f,
                                                'ext' => $fext,
                                                'content' => $subContent
                                            ];
                                        }
                                    }
                                }
                                // ★ (2026-10-08) 고르는 순서 — 이름이 똑같은 자막을 먼저(탐색기와 같은 순위, 펜닐 승인). 화면엔 첫 자막만 쓰는데
                                //   폴더 순서대로라 'sub3.webm' 에 'sub3.srt' 가 있어도 'sub.srt'(앞부분만 같음)를 썼다. 찾는 규칙·찾은 목록은 그대로, 순서만.
                                if (count($autoSubtitles) > 1) {
                                    $isSep = function ($c) { return $c === '.' || $c === '-' || $c === '_' || $c === ' ' || $c === '[' || $c === '('; };
                                    $vbLen = strlen($_vbN);
                                    // ★ (2026-11-02 08:59, 41차 점검) 찾는 조건과 같게 NFC 로 비교($_vbN·$_subNfc — 위 41차 주석)
                                    $subRank = function ($name) use ($_vbN, $vbLen, $isSep, $_subNfc) {
                                        $b = $_subNfc(strtolower(pathinfo($name, PATHINFO_FILENAME)));
                                        if ($b === $_vbN) return 0;
                                        if (strpos($b, $_vbN) === 0 && $isSep(substr($b, $vbLen, 1))) return 1;
                                        if ($b !== '' && strpos($_vbN, $b) === 0 && $isSep(substr($_vbN, strlen($b), 1))) return 2;
                                        return 3;
                                    };
                                    $_subOrd = [];
                                    foreach ($autoSubtitles as $_subIdx => $_subItem) $_subOrd[] = [$subRank($_subItem['name']), $_subIdx, $_subItem];
                                    usort($_subOrd, function ($a, $b) { return ($a[0] <=> $b[0]) ?: ($a[1] <=> $b[1]); });
                                    $autoSubtitles = array_map(function ($o) { $o[2]['rank'] = $o[0]; return $o[2]; }, $_subOrd);   // ★ (2026-10-08) 순위도 넘김 — 브라우저가 기억한 언어로 다시 고를 때 씀
                                    unset($_subOrd, $_subIdx, $_subItem, $isSep, $vbLen, $subRank);   // 아래 페이지 코드와 이름이 겹치지 않게
                                }
                            }
                        }
                    }
                }
                } catch (\Throwable $e) { $autoSubtitles = []; }
            ?>
            
            <?php if ($isStreamable): ?>
            <!-- 스트리밍 모드 -->
            <script nonce="<?= $cspNonce ?>">document.querySelector('.container').classList.add('stream-mode');</script>
            <div style="margin-bottom: 16px;">
                <svg id="share-header-icon" width="56" height="56" viewBox="0 0 56 56" fill="none">
                    <rect width="56" height="56" rx="14" fill="linear-gradient(135deg, #667eea 0%, #764ba2 100%)"/>
                    <defs><linearGradient id="g1" x1="0" y1="0" x2="56" y2="56"><stop offset="0%" stop-color="#667eea"/><stop offset="100%" stop-color="#764ba2"/></linearGradient></defs>
                    <rect width="56" height="56" rx="14" fill="url(#g1)"/>
                    <?php if ($isAudio || $isFolderAudioPlaylist): ?>
                    <!-- 음표 ♪ 아이콘 (음악 stream 케이스) -->
                    <path d="M37 14V32.5C37 35 35 37 32.5 37C30 37 28 35 28 32.5C28 30 30 28 32.5 28C33.4 28 34.3 28.3 35 28.7V20L25 22V36.5C25 39 23 41 20.5 41C18 41 16 39 16 36.5C16 34 18 32 20.5 32C21.4 32 22.3 32.3 23 32.7V19L37 16V14Z" fill="white"/>
                    <?php else: ?>
                    <!-- 재생 ▶ 아이콘 (동영상 stream 등 그 외 케이스) -->
                    <path d="M22 17L42 28L22 39V17Z" fill="white"/>
                    <?php endif; ?>
                </svg>
            </div>
            <?php if (!$isFolderAudioPlaylist): ?>
            <h1 class="fs-noico"><?= htmlspecialchars($share['filename']) ?></h1>
            <?php endif; ?>
            
            <?php if ($pageSubFile !== null && $folderTrackTotal !== null && $folderTrackTotal >= 2): ?>
            <!-- 폴더 stream sub-file: 트랙 네비게이션 (동영상 2개 이상일 때만 표시 — 펜닐 v5.8.1e) -->
            <div style="margin:8px 0 12px;display:flex;align-items:center;justify-content:center;gap:12px;flex-wrap:wrap;">
                <?php if ($folderTrackPrev): ?>
                    <a id="share-track-prev" href="<?= htmlspecialchars($folderTrackPrev) ?>" style="color:#667eea;text-decoration:none;font-size:13px;padding:4px 10px;border:1px solid rgba(102,126,234,0.4);border-radius:4px;">◀ <?= __('prev_track', '이전') ?></a>
                <?php else: ?>
                    <span style="color:#888;font-size:13px;padding:4px 10px;border:1px solid rgba(255,255,255,0.1);border-radius:4px;">◀ <?= __('prev_track', '이전') ?></span>
                <?php endif; ?>
                <?php if ($folderTrackNext): ?>
                    <a id="share-track-next" href="<?= htmlspecialchars($folderTrackNext) ?>" style="color:#667eea;text-decoration:none;font-size:13px;padding:4px 10px;border:1px solid rgba(102,126,234,0.4);border-radius:4px;"><?= __('next_track', '다음') ?> ▶</a>
                <?php else: ?>
                    <span style="color:#888;font-size:13px;padding:4px 10px;border:1px solid rgba(255,255,255,0.1);border-radius:4px;"><?= __('next_track', '다음') ?> ▶</span>
                <?php endif; ?>
                <!-- ★ (2026-09-23) '📋 목록' → '☰ 3 / 12' (현재 / 전체) — 펜닐 지시. 바로 옆에 따로 있던 '📋 3 / 12' 표시는 버튼과 같은 내용이라 합쳤다 -->
                <button type="button" id="share-pl-toggle-btn" class="share-pl-toggle" title="<?= __('playlist_toggle', '목록 열기/닫기') ?>" aria-label="<?= __('playlist_toggle', '목록 열기/닫기') ?> (<?= htmlspecialchars((string)$folderTrackIndex) ?> / <?= htmlspecialchars((string)$folderTrackTotal) ?>)"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M8 6h13M8 12h13M8 18h13M3 6h.01M3 12h.01M3 18h.01"/></svg><span><?= htmlspecialchars((string)$folderTrackIndex) ?> / <?= htmlspecialchars((string)$folderTrackTotal) ?></span></button>
            </div>
            <?php endif; ?>
            
            <div class="info">
                <div><?php /* ★ (2026-09-27) 용량이 저장되지 않은 공유(폴더 음악 재생 목록 등 — size 0)는 '0 B' 대신 용량을 빼고 공유일부터(펜닐 요청) */ if ((int)($share['size'] ?? 0) > 0): ?>📦 <?= formatFileSize($share['size']) ?> · <?php endif; ?>📅 <?= htmlspecialchars(date('Y-m-d H:i', strtotime($share['created_at']))) ?><?php if ($share['expire_at']): ?> · ⏰ ~<?= htmlspecialchars(date('Y-m-d', strtotime($share['expire_at']))) ?><?php endif; ?></div>
            </div>
            
            <?php if ($isFolderAudioPlaylist): ?>
            <!-- 폴더 stream 공유: 폴더 안 음악 다중 트랙 플레이리스트 -->
            <?php
                /* @file_put_contents(__DIR__ . '/data/debug/folder_stream_debug.log',
                    '[' . date('Y-m-d H:i:s') . '] [SHARE-PHP] ★ 폴더 stream 분기 진입 (라인 732)' . "\n",
                    FILE_APPEND); */
                // 폴더 스트림 모드 — streamUrl은 sub-file 추가해서 트랙별 생성
                // (하나의 단일 streamUrl 변수 대신 트랙별로 동적 생성)
                $folderStreamBaseUrl = "share.php?t=" . urlencode($token) . "&download=1&stream=1";
            ?>
            <link rel="stylesheet" href="assets/css/fs-audio-player.css?v=<?= substr(md5_file(__DIR__ . '/assets/css/fs-audio-player.css'), 0, 10) ?>">
            <div class="player-wrap audio-wrap">
                <div id="fs-audio-player"></div>
                <audio id="stream-player" preload="metadata" style="display:none;"></audio>
            </div>
            
            <?php elseif ($isFolderVideoPlaylist): ?>
            <!-- 펜닐님 결정 (옵션 A): 영상 폴더 트랙 목록 페이지 제거 — 사이드 패널로 대체 -->
            <!-- 이 분기는 첫 영상 트랙 검증 실패 시 fallback (정상 케이스에선 자동 첫 트랙 선택됨) -->
            <div class="folder-video-list" style="background:#1e1e2e;color:#ccc;border-radius:12px;padding:24px;text-align:center;">
                <div style="font-size:48px;margin-bottom:12px;">⚠️</div>
                <div style="color:#fff;font-size:16px;font-weight:600;margin-bottom:8px;"><?= __('share_video_folder', '동영상 폴더') ?></div>
                <div style="color:#888;font-size:13px;"><?= __('share_no_playable_track', '재생 가능한 트랙이 없습니다') ?></div>
            </div>
            
            <?php elseif ($isVideo): ?>
            <?php /* ★ (2026-10-12) fsvs-pending — 새 플레이어 스킨이 붙기 전(약 0.2초) 원래 모양 가운데 버튼이 잠깐 보이지 않게 숨김(fs-video-skin.css). 스킨이 붙으면 떼고, 스킨을 꺼 두었거나 못 읽으면 아래 연결 코드가 바로 뗀다. */ ?>
            <div class="player-wrap fsvs-pending<?php if ($needsTranscode): ?> has-initial-overlay<?php endif; ?>" id="player-wrap">
                <?php if ($needsTranscode): ?>
                <?php
                    $codecLabel = strtoupper($videoCodec ?: $ext);
                    $sizeMB = round($fileSize / (1024 * 1024));
                ?>
                <div class="stream-badge transcode" id="stream-badge">⚡ <?= htmlspecialchars($codecLabel) ?><?php if ($videoResolution): ?> <?= htmlspecialchars($videoResolution) ?><?php endif; ?> → <?= __('realtime_converting', '실시간 변환 재생') ?></div>
                <!-- audio wrap: quality와 가로 배치 (v5.8.1c — quality는 right:4px, audio는 좌측 right:110px) -->
                <div id="share-audio-track-wrap" style="display:none;position:absolute;top:4px;right:110px;z-index:15;opacity:0;transition:opacity 0.3s;">
                    <label style="color:#fff;font-size:12px;text-shadow:0 0 3px #000;">🔊 <?= __('audio_label', '오디오') ?>:
                        <select id="share-audio-select" style="font-size:12px;max-width:220px;"></select>
                    </label>
                </div>
                <!-- ★ Quality 셀렉터 (v5.8.1c) — 트랜스코딩 영상 / 위치 통일: top:4px right:4px -->
                <div id="share-quality-wrap" style="display:none;position:absolute;top:4px;right:4px;z-index:14;opacity:0;transition:opacity 0.3s;">
                    <!-- ★ 재생방식 셀렉트 (트랜스코딩 영상 — 일반재생으로 전환 가능)
                         ★ (2026-09-11) 확장자가 네이티브 재생 불가(.ts 등)면 선택지가 '트랜스코딩' 하나뿐이므로
                            셀렉트 자체를 렌더하지 않는다. JS 는 getElementById 널가드가 있어 안전하다. -->
                    <?php if ($canPlayNative): ?>
                    <select id="share-playback-mode" style="font-size:12px;max-width:110px;margin-right:4px;vertical-align:middle;">
                        <option value="transcode" selected><?= __('playback_transcode', '트랜스코딩') ?></option>
                        <option value="native"><?= __('playback_native', '일반재생') ?></option>
                    </select>
                    <?php endif; ?>
                    <label style="color:#fff;font-size:12px;text-shadow:0 0 3px #000;"><span class="share-q-label">🎬 <?= __('quality_label', '화질') ?>:</span>
                        <select id="share-quality-select" style="font-size:12px;max-width:180px;"></select>
                    </label>
                </div>
                <video controls playsinline webkit-playsinline preload="none" id="stream-player" data-transcode-url="<?= htmlspecialchars($streamUrl . '&transcode=1') ?>" data-frame-url="<?= htmlspecialchars($streamUrl . '&vf=') ?>" data-frames-url="<?= htmlspecialchars($streamUrl . '&vfs=') ?>" <?php if (in_array($ext ?? '', ['mp4', 'm4v', 'mov'], true)): ?>data-keys-url="<?= htmlspecialchars($streamUrl . '&vk=1') ?>"<?php endif; ?> data-hls-url="<?= htmlspecialchars($streamUrl . '&hls=1&hls_action=start') ?>" data-acodec="<?= htmlspecialchars((string)($audioCodec ?? '')) ?>" style="min-height:220px;background:#111;aspect-ratio:auto 16/9;">
                </video>
                <?php /* ★ (2026-11-13 23:06, 117차 펜닐 제보) aspect-ratio:auto 16/9 — 처음부터 변환하는 영상(MKV 등)은 재생 전에 영상 정보를 읽지 않아(preload none)
                         브라우저 기본 높이(150px → min-height 220px)로 작게 보였다가 재생하면 영상 비율로 커졌음(PC 720×220 → 720×405).
                         재생 전엔 16:9 로 잡고, 영상 정보가 오면 'auto' 라 실제 비율(세로 영상 등)을 그대로 따름. min-height·max-height(70vh)는 종전 그대로 */ ?>
                <div class="play-overlay" id="play-overlay">
                    <svg width="72" height="72" viewBox="0 0 72 72" fill="none">
                        <circle cx="36" cy="36" r="35" fill="rgba(0,0,0,0.6)"/>
                        <path d="M28 20L54 36L28 52V20Z" fill="white" stroke="white" stroke-width="5" stroke-linejoin="round"/>
                    </svg>
                </div>
                <div class="video-play-overlay" id="share-play-pause">
                    <svg class="icon-play" viewBox="0 0 24 24" width="48" height="48" fill="white"><path d="M8 6.82v10.36a1.5 1.5 0 0 0 2.3 1.27l8.14-5.18a1.5 1.5 0 0 0 0-2.54L10.3 5.55A1.5 1.5 0 0 0 8 6.82z"/></svg>
                    <svg class="icon-pause" viewBox="0 0 24 24" width="48" height="48" fill="white" style="display:none"><rect x="6" y="5" width="4.5" height="14" rx="1.6"/><rect x="13.5" y="5" width="4.5" height="14" rx="1.6"/></svg>
                </div>
                <?php else: ?>
                <div class="stream-badge native">▶ <?= __('native_playback', '일반 재생') ?><?php if ($videoCodec): ?> (<?= htmlspecialchars(strtoupper($videoCodec)) ?><?php if ($videoResolution): ?> <?= htmlspecialchars($videoResolution) ?><?php endif; ?><?php if ($fileSize > 0): ?> <?= htmlspecialchars(formatFileSize($fileSize)) ?><?php endif; ?>)<?php endif; ?></div>
                <!-- ★ Quality 셀렉터 (v5.8.1c) — 네이티브 재생 영상에도 표시 -->
                <div id="share-quality-wrap" style="display:none;position:absolute;top:4px;right:4px;z-index:14;opacity:0;transition:opacity 0.3s;">
                    <!-- ★ 재생방식 셀렉트 (네이티브 영상 — PC/모바일에서 트랜스코딩으로 전환 가능)
                         ★ (2026-09-11) mp4 한정 — 탐색기(app.js)와 기준을 맞춘다.
                            webm/ogg 는 네이티브로 잘 재생되고 탐색기에도 셀렉트가 없다. -->
                    <?php if ($canPlayNative): ?>
                    <select id="share-playback-mode" style="font-size:12px;max-width:110px;margin-right:4px;vertical-align:middle;">
                        <option value="native" selected><?= __('playback_native', '일반재생') ?></option>
                        <option value="transcode"><?= __('playback_transcode', '트랜스코딩') ?></option>
                    </select>
                    <?php endif; ?>
                    <label style="color:#fff;font-size:12px;text-shadow:0 0 3px #000;"><span class="share-q-label">🎬 <?= __('quality_label', '화질') ?>:</span>
                        <select id="share-quality-select" style="font-size:12px;max-width:180px;"></select>
                    </label>
                </div>
                <video controls playsinline webkit-playsinline preload="metadata" id="stream-player" data-transcode-url="<?= htmlspecialchars($streamUrl . '&transcode=1') ?>" data-frame-url="<?= htmlspecialchars($streamUrl . '&vf=') ?>" data-frames-url="<?= htmlspecialchars($streamUrl . '&vfs=') ?>" <?php if (in_array($ext ?? '', ['mp4', 'm4v', 'mov'], true)): ?>data-keys-url="<?= htmlspecialchars($streamUrl . '&vk=1') ?>"<?php endif; ?> data-hls-url="<?= htmlspecialchars($streamUrl . '&hls=1&hls_action=start') ?>" data-vcodec="<?= htmlspecialchars((string)($videoCodec ?? '')) ?>" data-acodec="<?= htmlspecialchars((string)($audioCodec ?? '')) ?>"<?php if (!empty($fastNative)): ?> data-direct-url="<?= htmlspecialchars($streamUrl . '&ds=playlist') ?>" data-native-src="<?= htmlspecialchars($streamUrl) ?>" data-direct-codec="<?= htmlspecialchars((string)($videoCodec ?? '')) ?>" data-audio-count="<?= (int)($_shareAudioCount ?? 0) ?>"<?php endif; ?>>
                    <?php if (empty($fastNative)): ?><source src="<?= htmlspecialchars($streamUrl) ?>" type="video/mp4"><?php endif; ?>
                </video>
                <div class="video-play-overlay" id="share-play-pause">
                    <svg class="icon-play" viewBox="0 0 24 24" width="48" height="48" fill="white"><path d="M8 6.82v10.36a1.5 1.5 0 0 0 2.3 1.27l8.14-5.18a1.5 1.5 0 0 0 0-2.54L10.3 5.55A1.5 1.5 0 0 0 8 6.82z"/></svg>
                    <svg class="icon-pause" viewBox="0 0 24 24" width="48" height="48" fill="white" style="display:none"><rect x="6" y="5" width="4.5" height="14" rx="1.6"/><rect x="13.5" y="5" width="4.5" height="14" rx="1.6"/></svg>
                </div>
                <?php endif; ?>
                <!-- 재생 버튼 좌우 탐색 버튼 (±5초, 메인 패턴 동일) — 두 분기 공용 -->
                <button type="button" class="video-play-overlay video-seek-btn video-seek-btn-back" aria-label="<?= __('seek_back_5', '5초 뒤로') ?>" title="<?= __('seek_back_5', '5초 뒤로') ?>"><svg viewBox="0 0 24 24" width="26" height="26" fill="white" aria-hidden="true"><path d="M12 5V1L7 6l5 5V7c3.31 0 6 2.69 6 6s-2.69 6-6 6-6-2.69-6-6H4c0 4.42 3.58 8 8 8s8-3.58 8-8-3.58-8-8-8z"/><text x="12" y="16.2" text-anchor="middle" font-size="8.5" font-weight="700" font-family="system-ui,-apple-system,sans-serif">5</text></svg></button>
                <button type="button" class="video-play-overlay video-seek-btn video-seek-btn-fwd" aria-label="<?= __('seek_fwd_5', '5초 앞으로') ?>" title="<?= __('seek_fwd_5', '5초 앞으로') ?>"><svg viewBox="0 0 24 24" width="26" height="26" fill="white" aria-hidden="true"><path d="M4 13c0 4.42 3.58 8 8 8s8-3.58 8-8h-2c0 3.31-2.69 6-6 6s-6-2.69-6-6 2.69-6 6-6v4l5-5-5-5v4c-4.42 0-8 3.58-8 8z"/><text x="12" y="16.2" text-anchor="middle" font-size="8.5" font-weight="700" font-family="system-ui,-apple-system,sans-serif">5</text></svg></button>
                <!-- 시킹 오버레이 (-5/+5초 시각 피드백, 메인 패턴 동일) -->
                <div class="video-seek-overlay video-seek-left">-5</div>
                <div class="video-seek-overlay video-seek-right">+5</div>
                <div class="subtitle-overlay" id="subtitle-overlay"></div>
            </div>
            <div class="transcode-status" id="transcode-status">
                <span class="spinner"></span> <?= __('share_transcode_loading', '실시간 변환 중...') ?>
            </div>
            <div class="player-controls" id="player-controls" <?php if ($needsTranscode): ?>style="display:none;"<?php endif; ?>>
                <button class="ctrl-btn" data-speed="0.5">0.5x</button>
                <button class="ctrl-btn" data-speed="0.75">0.75x</button>
                <button class="ctrl-btn active" data-speed="1">1x</button>
                <button class="ctrl-btn" data-speed="1.25">1.25x</button>
                <button class="ctrl-btn" data-speed="1.5">1.5x</button>
                <button class="ctrl-btn" data-speed="2">2x</button>
                <div class="ctrl-sep"></div>
                <?php /* ★ (2026-09-11) 🔁(영상 전체 반복)은 **항상 렌더**한다.
                         끝→처음 되감기 1회뿐이라 실시간 변환·HLS 에서도 문제없이 동작하므로 숨길 이유가 없다.
                         반면 구간 반복(A-B)은 되감기가 잦아 그 모드에서 불안정하므로 아예 렌더하지 않는다. */ ?>
                <button class="ctrl-btn" id="btn-video-loop" title="<?= __('video_loop_one', '이 영상만 반복') ?>">🔁</button>
                <?php if (empty($needsTranscode)): ?>
                <button class="ctrl-btn" id="btn-video-ab" title="<?= __('video_ab_set_a', '구간 반복: 눌러서 A 지정') ?>">A-B</button>
                <span class="ctrl-ab-range" id="video-ab-range" style="display:none;"></span>
                <?php endif; ?>
                <div class="ctrl-sep"></div>
                <button class="ctrl-btn sub-toggle-btn" id="btn-sub-toggle" title="<?= __('sub_toggle_off', '자막 끄기') ?>">CC</button>
                <button class="ctrl-btn" id="btn-sub-down" title="<?= __('sub_size_down', '자막 축소') ?>">A-</button>
                <button class="ctrl-btn" id="btn-sub-up" title="<?= __('sub_size_up', '자막 확대') ?>">A+</button>
                <button class="ctrl-btn" id="btn-sub-pos-up" title="<?= __('sub_pos_up', '자막 위로') ?>">▲</button>
                <button class="ctrl-btn" id="btn-sub-pos-down" title="<?= __('sub_pos_down', '자막 아래로') ?>">▼</button>
                <button class="ctrl-btn" id="btn-sub-sync-down" title="<?= __('sub_sync_back', '자막 싱크 -0.5초') ?>">-0.5s</button>
                <span class="ctrl-btn" id="sub-sync-display" style="cursor:default;min-width:38px;text-align:center;font-family:monospace;font-size:11px;">0.0s</span>
                <button class="ctrl-btn" id="btn-sub-sync-up" title="<?= __('sub_sync_forward', '자막 싱크 +0.5초') ?>">+0.5s</button>
                <button class="ctrl-btn" id="btn-sub-sync-reset" title="<?= __('sub_sync_reset', '싱크 초기화') ?>">↺</button>
                <div class="ctrl-sep"></div>
                <?php /* 공유 자막 파일 업로드 (펜닐님 요청으로 주석처리)
                <label class="ctrl-btn sub-file-label" title="<?= __('sub_load', '자막 파일 불러오기') ?>">
                    📝 <?= __('subtitle', '자막') ?>
                    <input type="file" id="sub-file-input" accept=".srt,.vtt,.smi,.sami,.ass,.ssa">
                </label>
                */ ?>
                <button class="ctrl-btn" id="btn-pip" title="PIP">🖼️ PIP</button>
                <button class="ctrl-btn" id="btn-fullscreen" title="<?= __('fullscreen', '전체화면') ?>">⛶</button>
            </div>
            <?php else: ?>
            <!-- FSAudioPlayer (메인 미리보기와 동일 — 풍부한 UI) -->
            <?php
                // ★ 보안: 비밀번호는 URL에 노출하지 않음 (서버 로그/Referer 누출 방지)
                //   페이지 렌더링 시점엔 이미 $_SESSION['share_authenticated'][$token] = true 상태이므로
                //   cover=1 호출 시 accessShare가 세션 플래그로 인증 통과 (메인의 audio_cover 패턴과 동일)
                $coverUrl = "share.php?t=" . urlencode($token) . "&cover=1&sz=512";   // ★ (2026-09-23) 줄인 커버
                $coverUrl .= '&cv=' . ShareManager::COVER_VER;   // ★ (2026-11-12 16:10, 100차 CVR-2) 표지 추출 판 — 판이 바뀌면 주소가 바뀌어 방문자 브라우저의 옛 '표지 없음'(204, 7일) 캐시를 피함(서버는 이 값을 읽지 않음) — 종전엔 서버를 고쳐도 최대 7일 🎵(재현)
                // ★ (2026-11-02 10:28, 42차 점검) 단일 파일 커버 주소에도 v(파일 시각-크기) — 종전엔 v 가 없어 공유한 mp3 를 바꿔도 방문자는 30일 immutable 캐시의 옛 표지(·'표지 없음' 7일)를 봤음
                if (is_array($__shRow)) {
                    $__cvBase = (new Storage())->getRealPath((int)($__shRow['storage_id'] ?? 0));
                    $__cvFile = $__cvBase ? $__cvBase . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, (string)($__shRow['file_path'] ?? '')) : '';
                    if ($__cvFile !== '' && is_file($__cvFile)) $coverUrl .= '&v=' . (int)@filemtime($__cvFile) . '-' . (int)@filesize($__cvFile);
                }
            ?>
            <link rel="stylesheet" href="assets/css/fs-audio-player.css?v=<?= substr(md5_file(__DIR__ . '/assets/css/fs-audio-player.css'), 0, 10) ?>">
            <div class="player-wrap audio-wrap">
                <div id="fs-audio-player"></div>
                <!-- 메인과 호환을 위한 player 변수 — JS의 player 참조 안전 -->
                <audio preload="metadata" id="stream-player" style="display:none;">
                    <source src="<?= htmlspecialchars($streamUrl) ?>" type="audio/mpeg">
                </audio>
            </div>
            <?php endif; ?>
            
            <?php else: ?>
            <!-- 다운로드 모드 -->
            <?php
                /* @file_put_contents(__DIR__ . '/data/debug/folder_stream_debug.log',
                    '[' . date('Y-m-d H:i:s') . '] [SHARE-PHP] ★ 다운로드 모드 진입 (라인 854) - isStreamable=' . ($isStreamable ? 'TRUE' : 'FALSE') . "\n",
                    FILE_APPEND); */
            ?>
            <div class="icon"><?= $share['is_dir'] ? '📁' : '📄' ?></div>
            <h1><?= __('share_file_sharing') ?></h1>
            <div class="filename fs-noico" id="filename"><?= htmlspecialchars($share['filename']) ?></div>
            
            <div class="info">
                <?php if (!$share['is_dir']): ?>
                <div>📦 <?= __('share_size') ?>: <?= formatFileSize($share['size'] ?? 0) ?></div>
                <?php endif; ?>
                <div>📅 <?= __('share_date') ?>: <?= htmlspecialchars(date('Y-m-d H:i', strtotime($share['created_at']))) ?></div>
                <?php if ($share['expire_at']): ?>
                <div>⏰ <?= __('share_expire') ?>: <?= htmlspecialchars(date('Y-m-d H:i', strtotime($share['expire_at']))) ?></div>
                <?php endif; ?>
                <?php if ($share['max_downloads']): ?>
                <div>📥 <?= __('share_download_count') ?>: <?= (int)$share['download_count'] ?> / <?= (int)$share['max_downloads'] ?></div>
                <?php endif; ?>
            </div>
            
            <div id="btn-container">
                <button type="button" class="btn" id="download-btn">
                    <?= $share['is_dir'] ? __('share_zip_download') : __('share_download_btn') ?>
                </button>
            </div>
            
            <div class="progress-container" id="progress-container">
                <div class="progress-bar-wrap">
                    <div class="progress-bar" id="progress-bar"></div>
                </div>
                <div class="progress-text" id="progress-text"><?= __('share_preparing') ?></div>
                <div class="progress-speed" id="progress-speed"></div>
                <button type="button" class="btn btn-cancel" id="cancel-btn">✕ <?= __('cancel') ?></button>
            </div>
            <?php endif; /* isStreamable else */ ?>
        <?php endif; ?>

        <?php if ($pageSubFile !== null && $folderTrackTotal !== null && $folderTrackTotal >= 2 && !empty($folderTracks)): ?>
        <!-- 폴더 stream sub-file: 사이드 플레이리스트 패널 (팟플레이어 스타일)
             container 안 absolute로 배치 → 영상 위치 흔들림 X
             ★ 동영상 2개 이상일 때만 표시 (펜닐 v5.8.1e) -->
        <aside class="share-playlist-panel" id="share-playlist-panel" aria-hidden="true">
            <div class="share-playlist-header">
                <span class="pl-icon">🎬</span>
                <div class="pl-header-main">
                    <span class="pl-title"><?= __('share_video_folder', '동영상 폴더') ?></span>
                    <span class="pl-count"><?= count($folderTracks) ?><?= __('tracks_unit', '개 트랙') ?></span>
                </div>
                <span class="pl-autonext-wrap">
                    <span class="pl-toggle-label"><?= __('autonext_label', '다음재생') ?></span>
                    <button type="button" class="pl-autonext" id="share-pl-autonext" title="<?= __('autonext_toggle', '자동 다음 재생') ?>" aria-label="<?= __('autonext_toggle', '자동 다음 재생') ?>"></button>
                </span>
                <button type="button" class="pl-close" id="share-pl-close" title="<?= __('close', '닫기') ?>">✕</button>
            </div>
            <div class="share-playlist-body" id="share-pl-body">
            <?php foreach ($folderTracks as $i => $t): ?>
                <?php $isCurrent = ($t['file'] === $pageSubFile); ?>
                <a class="share-pl-item<?= $isCurrent ? ' current' : '' ?>"
                   href="share.php?t=<?= urlencode($token) ?>&file=<?= urlencode($t['file']) ?>"
                   data-track-index="<?= $i + 1 ?>"
                   <?= $isCurrent ? 'data-current="1"' : '' ?>>
                    <span class="pl-num"><?= $i + 1 ?>.</span>
                    <span class="pl-name" title="<?= htmlspecialchars($t['name']) ?>"><span class="pl-name-inner fs-noico"><?= htmlspecialchars($t['name']) ?></span></span>
                    <span class="pl-meta"><?= htmlspecialchars(strtoupper($t['ext'])) ?> · <?= formatFileSize($t['size']) ?></span>
                    <span class="pl-play-icon"><?= $isCurrent ? '▶' : '·' ?></span>
                </a>
            <?php endforeach; ?>
            </div>
        </aside>
        <?php endif; ?>
    </div>
    
    <div class="toast" id="toast" role="status" aria-live="polite" aria-atomic="true"></div><?php /* ★ (2026-11-13 01:07, 108차 ARIA-2) 공유 페이지 알림도 화면 낭독기가 읽게 함(index.php 와 같음) — 종전엔 aria-live 없음(재현) */ ?>

    <?php /* 사이드 패널은 container 안으로 이동됨 (absolute 기준) */ ?>
    
    <?php if ($share && empty($isStreamable)): ?>
    <script nonce="<?= $cspNonce ?>">
    (function() {
        const S = {
            preparing: <?= json_encode(__('share_preparing'), JSON_HEX_TAG | JSON_HEX_AMP) ?>,
            downloading: <?= json_encode(__('share_downloading'), JSON_HEX_TAG | JSON_HEX_AMP) ?>,
            complete: <?= json_encode(__('share_download_complete'), JSON_HEX_TAG | JSON_HEX_AMP) ?>,
            cancelled: <?= json_encode(__('share_download_cancelled'), JSON_HEX_TAG | JSON_HEX_AMP) ?>,
            failed: <?= json_encode(__('share_download_failed'), JSON_HEX_TAG | JSON_HEX_AMP) ?>,
            remaining: <?= json_encode(__('share_remaining'), JSON_HEX_TAG | JSON_HEX_AMP) ?>,
            sec: <?= json_encode(__('share_seconds'), JSON_HEX_TAG | JSON_HEX_AMP) ?>,
            min: <?= json_encode(__('share_minutes'), JSON_HEX_TAG | JSON_HEX_AMP) ?>,
            hr: <?= json_encode(__('share_hours'), JSON_HEX_TAG | JSON_HEX_AMP) ?>
        };
        const token = <?= json_encode($token, JSON_HEX_TAG | JSON_HEX_AMP) ?>;
        const filename = <?= json_encode($share['filename'], JSON_HEX_TAG | JSON_HEX_AMP) ?>;
        const isDir = <?= $share['is_dir'] ? 'true' : 'false' ?>;
        const fileSize = <?= (int)($share['size'] ?? 0) ?>;
        let controller = null, startTime = 0, progressTimer = null;
        
        window.startDownload = async function() {
            const downloadBtn = document.getElementById('download-btn');
            const progressContainer = document.getElementById('progress-container');
            const progressBar = document.getElementById('progress-bar');
            const progressText = document.getElementById('progress-text');
            const progressSpeed = document.getElementById('progress-speed');
            downloadBtn.disabled = true;
            downloadBtn.style.visibility = 'hidden';
            controller = new AbortController();
            startTime = Date.now();
            // 진행바는 300ms 후에 표시 (작은 파일은 그 전에 끝남)
            const cancelBtn = document.getElementById('cancel-btn');
            // 진행바는 500ms 후에 표시 (작은 파일은 그 전에 끝남)
            progressTimer = setTimeout(function() { progressContainer.classList.add('active'); }, 500);
            const downloadUrl = `share.php?t=${encodeURIComponent(token)}&download=1`;
            try {
                const response = await fetch(downloadUrl, { signal: controller.signal });
                // ★ (2026-11-01 09:45, 38차 점검) 서버가 보낸 이유(횟수 초과·만료 등 text/plain 403)를 버리고 '실패'만 보였음 → 짧은 text/plain 본문이면 그 문구를 보여 줌(textContent 로 표시)
                if (!response.ok) { let _em = ''; try { if ((response.headers.get('Content-Type') || '').indexOf('text/plain') === 0) _em = (await response.text()).trim().slice(0, 300); } catch (_e) {} throw new Error(_em || S.failed); }
                const contentLength = response.headers.get('Content-Length');
                const total = parseInt(contentLength, 10) || fileSize || 0;
                let downloadFilename = isDir ? filename + '.zip' : filename;
                const cd = response.headers.get('Content-Disposition');
                if (cd) {
                    const utf8Match = cd.match(/filename\*=UTF-8''([^;]+)/i);
                    if (utf8Match) { try { downloadFilename = decodeURIComponent(utf8Match[1]); } catch(e) {} }
                    else { const m = cd.match(/filename="([^"]+)"/); if (m) downloadFilename = m[1]; }
                }
                if (total > 0) {
                    const reader = response.body.getReader();
                    const chunks = [];
                    let received = 0;
                    while (true) {
                        const { done, value } = await reader.read();
                        if (done) break;
                        chunks.push(value);
                        received += value.length;
                        const percent = Math.round((received / total) * 100);
                        progressBar.style.width = percent + '%';
                        progressText.textContent = `${fmtSize(received)} / ${fmtSize(total)} (${percent}%)`;
                        const elapsed = (Date.now() - startTime) / 1000;
                        if (elapsed > 0) {
                            const speed = received / elapsed;
                            const remaining = (total - received) / speed;
                            progressSpeed.textContent = `${fmtSize(speed)}/s · ${S.remaining}: ${fmtTime(remaining)}`;
                        }
                    }
                    saveBlob(new Blob(chunks), downloadFilename);
                } else {
                    progressText.textContent = S.downloading;
                    saveBlob(await response.blob(), downloadFilename);
                }
                showToast(`${downloadFilename} ${S.complete}`, 'success');
                resetUI();
            } catch (e) {
                if (e.name === 'AbortError') showToast(S.cancelled, 'warning');
                else { console.error('Download error:', e); showToast(e.message || S.failed, 'error'); }
                resetUI();
            }
        };
        window.cancelDownload = function() { if (controller) { controller.abort(); controller = null; } };
        
        // 인라인 onclick 대신 이벤트 바인딩 (CSP 호환)
        var dlBtn = document.getElementById('download-btn');
        if (dlBtn) dlBtn.addEventListener('click', function() { startDownload(); });
        var clBtn = document.getElementById('cancel-btn');
        if (clBtn) clBtn.addEventListener('click', function() { cancelDownload(); });
        function resetUI() {
            clearTimeout(progressTimer);
            const b = document.getElementById('download-btn'), p = document.getElementById('progress-container');
            b.disabled = false; b.style.visibility = 'visible';
            p.classList.remove('active');
            document.getElementById('progress-bar').style.width = '0%';
            document.getElementById('progress-speed').textContent = '';
            controller = null;
        }
        function saveBlob(blob, fn) {
            const u = URL.createObjectURL(blob), a = document.createElement('a');
            a.href = u; a.download = fn; a.style.display = 'none';
            document.body.appendChild(a); a.click(); document.body.removeChild(a); URL.revokeObjectURL(u);
        }
        function fmtSize(b) {
            if (b === 0) return '0 B';
            const u = ['B','KB','MB','GB','TB'], i = Math.floor(Math.log(b)/Math.log(1024));
            return (b/Math.pow(1024,i)).toFixed(i>0?1:0)+' '+u[i];
        }
        function fmtTime(sec) {
            if (!isFinite(sec)||sec<0) return '--:--';
            if (sec<60) return Math.round(sec)+S.sec;
            if (sec<3600) return Math.floor(sec/60)+S.min+Math.round(sec%60)+S.sec;
            return Math.floor(sec/3600)+S.hr+Math.floor((sec%3600)/60)+S.min;
        }
        function showToast(msg, type='info') {
            const t = document.getElementById('toast');
            t.textContent = msg; t.className = 'toast '+type; t.classList.add('show');
            setTimeout(()=>t.classList.remove('show'), 3000);
        }
    })();
    </script>
    <?php endif; ?>
    <?php if (!empty($isStreamable)): ?>
    <script src="assets/vendor/hls.min.js?v=1.7.4"></script><script src="assets/js/fs-hls-start.js?v=<?= substr(md5_file(__DIR__ . '/assets/js/fs-hls-start.js'), 0, 10) ?>" data-gate></script><!-- 738차 재생 시작 준비 --><!-- ★ (2026-10-30 11:30) 따로 쓰던 hls.js 1.5.7 → 탐색기와 같은 1.7.4 -->
    <script nonce="<?= $cspNonce ?>">
    // === hls.js 정리(destroy) 시점 보정 ★ (2026-10-15) ===
    // hls.js 의 오류(ERROR)·기타 알림 처리 '안에서' hls.destroy() 를 부르면, hls.js 가 그 알림을 보낸 함수의 나머지를 이어서 실행하다
    // 이미 비워진 내부 값을 써 'Cannot read properties of null (reading trigger)' 예외가 난다(트랜스코딩 HLS 에서 코덱 미지원·
    // bufferAppendError 등 치명 오류 → SW 재시도·MMS 대체로 넘어갈 때 실측, hls.js 1.5.x StreamController._bufferInitSegment).
    // 2026-09-30 직접 재생 경로는 각자 setTimeout 으로 미뤄 고쳤지만 트랜스코딩·화질 변경 경로(여러 곳)는 그대로였다.
    // → 알림 처리 중(trigger 실행 중)에 부른 destroy 만 그 처리가 끝난 다음 순간(setTimeout 0)으로 미루고, 그사이 그 인스턴스의 알림은
    //   더 보내지 않는다(곧바로 정리했을 때 리스너가 없어지는 것과 같은 결과 — 같은 오류로 대체 재생이 두 번 실행되는 일 없음).
    // 알림 밖에서 부른 destroy(창 닫기·중단 등)는 종전처럼 즉시. 두 번 불러도 한 번만 예약. 미뤄진 정리의 미디어 분리는 hls.js 가
    // video.src 가 바뀌었으면(대체 재생이 이미 새 주소를 넣음) 건드리지 않는다(hls.js 'src was changed by a third party - skip cleanup').
    (function fsHlsSafeDestroy() {
        try {
            if (typeof Hls === 'undefined' || !Hls.prototype || Hls.prototype.__fsSafeDestroy) return;
            const P = Hls.prototype, origTrigger = P.trigger, origDestroy = P.destroy;
            if (typeof origTrigger !== 'function' || typeof origDestroy !== 'function') return;
            P.__fsSafeDestroy = true;
            P.trigger = function () {
                if (this.__fsDestroyPending && !this.__fsDestroyNow) return false;   // 정리 예약된 인스턴스 — 알림 중지
                this.__fsDepth = (this.__fsDepth || 0) + 1;
                try { return origTrigger.apply(this, arguments); } finally { this.__fsDepth--; }
            };
            P.destroy = function () {
                if (!this.__fsDestroyNow && (this.__fsDepth || 0) > 0) {
                    if (!this.__fsDestroyPending) {
                        this.__fsDestroyPending = true;
                        const self = this;
                        setTimeout(() => { self.__fsDestroyNow = true; try { origDestroy.call(self); } catch (e) {} }, 0);
                    }
                    return;
                }
                if (this.__fsDestroyPending && !this.__fsDestroyNow) return;   // 이미 예약됨
                this.__fsDestroyNow = true;
                return origDestroy.apply(this, arguments);
            };
        } catch (e) {}
    })();
    </script>
    <?php
    // ★ (2026-10-11) 이퀄라이저(음악용·동영상용 따로, fs-eq.js) — 공유 페이지는 로그인이 없어 이 브라우저에만 저장된다(같은 브라우저면 탐색기 설정과 공유).
    //   음악 플레이어(fs-audio-player.js)와 동영상 스킨이 쓰므로 둘보다 먼저 싣는다. 방문자 언어로 번역한 글자만 넣는다(JSON_HEX_TAG 등 — 스킨과 같은 방식).
    $__eqI18n = [
        'close' => __('close', '닫기'),
        'eq_title' => __('eq_title', '이퀄라이저'),
        'eq_on' => __('eq_on', '켬'),
        'eq_off' => __('eq_off', '끔'),
        'eq_preset' => __('eq_preset', '프리셋'),
        'eq_reset' => __('eq_reset', '초기화'),
        'eq_note_music' => __('eq_note_music', '음악용 설정'),
        'eq_note_video' => __('eq_note_video', '동영상용 설정'),
        'eq_custom' => __('eq_custom', '사용자 설정'),
        'eq_p_flat' => __('eq_p_flat', '플랫'),
        'eq_p_classical' => __('eq_p_classical', '클래식'),
        'eq_p_club' => __('eq_p_club', '클럽'),
        'eq_p_dance' => __('eq_p_dance', '댄스'),
        'eq_p_fullbass' => __('eq_p_fullbass', '저음 강조'),
        'eq_p_fullbasstreble' => __('eq_p_fullbasstreble', '저음·고음 강조'),
        'eq_p_fulltreble' => __('eq_p_fulltreble', '고음 강조'),
        'eq_p_headphones' => __('eq_p_headphones', '헤드폰'),
        'eq_p_largehall' => __('eq_p_largehall', '대형 홀'),
        'eq_p_live' => __('eq_p_live', '라이브'),
        'eq_p_party' => __('eq_p_party', '파티'),
        'eq_p_pop' => __('eq_p_pop', '팝'),
        'eq_p_reggae' => __('eq_p_reggae', '레게'),
        'eq_p_rock' => __('eq_p_rock', '록'),
        'eq_p_ska' => __('eq_p_ska', '스카'),
        'eq_p_soft' => __('eq_p_soft', '소프트'),
        'eq_p_softrock' => __('eq_p_softrock', '소프트 록'),
        'eq_p_techno' => __('eq_p_techno', '테크노')
    ];
    ?>
    <script nonce="<?= $cspNonce ?>">window.LANG_STRINGS = Object.assign(window.LANG_STRINGS || {}, <?= json_encode($__eqI18n, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>);</script>
    <link rel="stylesheet" href="assets/css/fs-eq.css?v=<?= substr(md5_file(__DIR__ . '/assets/css/fs-eq.css'), 0, 10) ?>">
    <script src="assets/js/fs-eq.js?v=<?= substr(md5_file(__DIR__ . '/assets/js/fs-eq.js'), 0, 10) ?>"></script>
    <?php if (!empty($isAudio) || !empty($isFolderAudioPlaylist)): ?>
    <!-- FSAudioPlayer (메인 미리보기와 동일 클래스, 별도 파일로 분리됨) -->
    <!-- 단일 audio 파일 OR 폴더 stream(다중 트랙) 모두 필요 -->
    <script src="assets/js/fs-audio-player.js?v=<?= substr(md5_file(__DIR__ . '/assets/js/fs-audio-player.js'), 0, 10) ?>"></script>
    <?php endif; ?>
    <?php if (empty($isAudio) && empty($isFolderAudioPlaylist)): ?>
    <!-- ★ (2026-09-23) 동영상 새 껍데기(기본 켜짐 — ?vskin=0 으로 끔, 같은 브라우저라면 탐색기에서 끈 것이 여기도 적용)
         [수정] 처음엔 이 두 줄을 바로 위 음악 조건(isAudio) 안에 넣어서 **동영상 공유에는 파일이 내려가지 않았다**(펜닐 확인).
         동영상 공유일 때만 싣는다 — 음악 공유의 #stream-player 는 <audio> 라 필요 없다. -->
    <?php
    // ★ (2026-09-23) 새 껍데기 글자 번역 — 공유 페이지엔 JS 번역 함수(window.t)가 없어 스킨이 항상 한국어로 나왔다.
    //   방문자 언어로 번역한 스킨 글자만 넣는다(JSON_HEX_TAG 로 </script> 등 끼어들기 차단).
    $__fsvsI18n = [
        'audio_track' => __('audio_track', '오디오'),   // ★ (2026-09-25) 음성을 ⚙ 로 옮기며 스킨이 쓰기 시작 — 빠져 영어 공유 페이지에서 '오디오'로 나왔다
        'close' => __('close', '닫기'),
        'fsvs_ab_clear' => __('fsvs_ab_clear', '구간 반복 해제'),
        'fsvs_ab_set_a' => __('fsvs_ab_set_a', '구간 반복: A 지정'),
        'fsvs_ab_set_b' => __('fsvs_ab_set_b', '구간 반복: B 지정'),
        'fsvs_bigger' => __('fsvs_bigger', '크게'),
        'fsvs_default' => __('fsvs_default', '기본'),
        'fsvs_muted' => __('fsvs_muted', '음소거'),   // ★ (2026-10-31 12:03, 34차 전체 점검) 음소거 표시 번역(탐색기와 같게)
        'fsvs_higher' => __('fsvs_higher', '위로'),
        'fsvs_lower' => __('fsvs_lower', '아래로'),
        'fsvs_more' => __('fsvs_more', '더 보기'),
        'fsvs_back' => __('fsvs_back', '뒤로'),   // ★ (2026-10-09) ⚙ 목록형 설정 — 하위 목록 머리줄·'보통'·자막 설정·싱크 초기화
        // ★ (2026-12-01 07:46, 376차) 화면(회전·반전·비율·색)·한 장면 이동·단축키 안내
        'fsvs_view' => __('fsvs_view', '화면'),
        'fsvs_rotate' => __('fsvs_rotate', '회전'),
        'fsvs_flip_h' => __('fsvs_flip_h', '좌우 반전'),
        'fsvs_flip_v' => __('fsvs_flip_v', '상하 반전'),
        'fsvs_aspect' => __('fsvs_aspect', '화면 비율'),
        'fsvs_ar_orig' => __('fsvs_ar_orig', '원본'),
        'fsvs_ar_cover' => __('fsvs_ar_cover', '화면 채우기'),
        'fsvs_ar_fill' => __('fsvs_ar_fill', '늘리기'),
        'fsvs_brightness' => __('fsvs_brightness', '명도'),
        'fsvs_contrast' => __('fsvs_contrast', '대비'),
        'fsvs_saturation' => __('fsvs_saturation', '채도'),
        'fsvs_hue' => __('fsvs_hue', '색상'),
        'fsvs_color' => __('fsvs_color', '색 조정'),
        'fsvs_color_reset' => __('fsvs_color_reset', '색 조정 초기화'),
        'fsvs_view_reset' => __('fsvs_view_reset', '원래대로'),
        'fsvs_view_reset_done' => __('fsvs_view_reset_done', '화면을 원래대로'),
        'fsvs_on' => __('fsvs_on', '켬'),
        'fsvs_off' => __('fsvs_off', '끔'),
        'fsvs_frame_na' => __('fsvs_frame_na', '아직 받지 않은 곳이라 한 장면 이동을 할 수 없습니다'),
        'fsvs_frame_prev' => __('fsvs_frame_prev', '이전 장면'),
        'fsvs_frame_next' => __('fsvs_frame_next', '다음 장면'),
        'fsvs_keys' => __('fsvs_keys', '단축키'),
        'fsvs_k_play' => __('fsvs_k_play', '재생 / 일시정지'),
        'fsvs_k_seek' => __('fsvs_k_seek', '5초 뒤로 / 앞으로'),
        'fsvs_k_vol' => __('fsvs_k_vol', '음량'),
        'fsvs_k_mute' => __('fsvs_k_mute', '음소거'),
        'fsvs_k_info' => __('fsvs_k_info', '동영상 정보'),
        'fsvs_k_frame' => __('fsvs_k_frame', '한 장면 뒤로 / 앞으로'),
        'fsvs_k_rotate' => __('fsvs_k_rotate', '회전 (Shift+R 반대로)'),
        'fsvs_normal' => __('fsvs_normal', '보통'),
        'fsvs_sub_settings' => __('fsvs_sub_settings', '자막 설정'),
        'fsvs_sync_reset' => __('fsvs_sync_reset', '싱크 0초로'),
        'fsvs_osd_ab_a' => __('fsvs_osd_ab_a', '구간 반복: A 지점'),   // ★ (2026-10-09) 반복·구간 반복·속도 바꿀 때 화면 알림
        'fsvs_osd_ab_off' => __('fsvs_osd_ab_off', '구간 반복: 끔'),
        'fsvs_smaller' => __('fsvs_smaller', '작게'),
        'fsvs_sub_pos' => __('fsvs_sub_pos', '위치'),
        'fsvs_sub_file' => __('fsvs_sub_file', '자막 파일'),   // ★ (2026-10-08) ⚙ 자막 파일 고르기
        'fsvs_sub_size' => __('fsvs_sub_size', '크기'),
        'fsvs_sub_sync' => __('fsvs_sub_sync', '싱크'),
        'fsvs_unmute' => __('fsvs_unmute', '소리 켜기'),
        'fullscreen' => __('fullscreen', '전체화면'),
        'mute' => __('mute', '음소거'),
        'next_video' => __('next_video', '다음 영상'),
        'pause' => __('pause', '일시정지'),
        'pip' => __('pip', 'PIP 작은 창'),
        'play' => __('play', '재생'),
        'playback_mode' => __('playback_mode', '재생 방식'),
        'playback_speed' => __('playback_speed', '재생 속도'),
        'prev_video' => __('prev_video', '이전 영상'),
        'quality' => __('quality', '화질'),
        'sec' => __('sec', '초'),
        'seek' => __('seek', '재생 위치'),
        'settings' => __('settings', '설정'),
        'sub_toggle_off' => __('sub_toggle_off', '자막 끄기'),
        'sub_toggle_on' => __('sub_toggle_on', '자막 켜기'),
        'subtitle' => __('subtitle', '자막'),
        'video_ab' => __('video_ab', '구간 반복'),
        'video_ab_clear' => __('video_ab_clear', '눌러서 해제'),
        'video_ab_set_a' => __('video_ab_set_a', '구간 반복: 눌러서 A 지정'),
        'video_ab_set_b' => __('video_ab_set_b', '눌러서 B 지정'),
        'video_loop_one' => __('video_loop_one', '이 영상만 반복'),
        'video_loop_one_off' => __('video_loop_one_off', '이 영상만 반복: 끔'),
        'video_loop_one_on' => __('video_loop_one_on', '이 영상만 반복: 켬 (끝나면 처음부터 · 다음 영상으로 안 넘어감)'),
        'video_loop_one_on_s' => __('video_loop_one_on_s', '이 영상만 반복: 켬'),
        'volume' => __('volume', '음량')
    ];
    ?>
    <script nonce="<?= $cspNonce ?>">window.LANG_STRINGS = Object.assign(window.LANG_STRINGS || {}, <?= json_encode($__fsvsI18n, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>);</script>
    <link rel="stylesheet" href="assets/css/fs-video-skin.css?v=<?= substr(md5_file(__DIR__ . '/assets/css/fs-video-skin.css'), 0, 10) ?>">
    <script src="assets/js/fs-video-skin.js?v=<?= substr(md5_file(__DIR__ . '/assets/js/fs-video-skin.js'), 0, 10) ?>"></script>
    <?php endif; ?>
    <script nonce="<?= $cspNonce ?>">
    // ★ (2026-10-12) 방향키·±5초 버튼 이동 표시 — 유튜브처럼 누적(펜닐 요청). 탐색기 App._seekFeedback(app.js)과 같은 규칙.
    //   표시가 남아 있는 동안(마지막으로 누른 뒤 1.2초 — 10-12 밤, 종전 0.6·0.8초) 같은 방향을 다시 누르면 +5 → +10 → +15 로 쌓이고 보인 채로 유지(.again),
    //   시간이 지나거나 반대 방향을 누르면 처음부터. 빠르기 표시(data-chev): 천천히 1 · 0.35초 안에 다시(누르고 있기 포함) 2 → 화살표가 밀리며 합쳐지는 움직임(스킨 CSS). 표시만 — 이동량은 호출한 쪽.
    function fsSeekFeedback(back, ev) {
        try {
            const el = document.querySelector(back ? '.video-seek-left' : '.video-seek-right');
            if (!el) return;
            const other = document.querySelector(back ? '.video-seek-right' : '.video-seek-left');
            if (other && other._fsSeek) { other._fsSeek = null; other.classList.remove('show', 'again'); }
            const now = performance.now();
            const st = el._fsSeek;
            const cont = !!(st && now < st.end);
            const gap = cont ? now - st.last : Infinity;
            const chev = gap < 350 ? 2 : 1;   // ★ (2026-10-12) 꾹 누르기 3개(›››)는 펜닐 요청으로 뺌 — 자동 반복도 빠른 연타라 2개
            const sum = (cont ? st.sum : 0) + 5;
            el._fsSeek = { sum: sum, last: now, end: now + 1200 };   // ★ (2026-10-12 밤) 표시가 남는 1.2초 동안 누적(종전 0.6·0.8초 — 천천히 누르면 끊김)
            el.textContent = (back ? '−' : '+') + sum;
            el.setAttribute('data-chev', String(chev));
            el.classList.remove('show', 'again');
            // ★ (2026-10-13) 플레이어 크기와 상관없이 표시하되, 가운데 버튼(±5초·재생)과 겹치거나 플레이어 높이가 모자라 잘리면 그때만 안 보임(펜닐 요청).
            //   움직임을 뗀 상태(위 줄)로 실제 자리를 재서 판단 — 글자가 길어져(+100 등) 겹치게 되면 그때부터 안 보임. 숨긴 버튼(준비 중 등)은 겹침에서 뺌.
            {
                const wrap = el.parentElement, r = el.getBoundingClientRect(), wr = wrap ? wrap.getBoundingClientRect() : null;
                let blocked = !wr || r.width === 0 || r.top < wr.top || r.bottom > wr.bottom || r.left < wr.left || r.right > wr.right;
                if (!blocked) wrap.querySelectorAll('.video-play-overlay').forEach(b => {
                    if (blocked) return;
                    const cs = getComputedStyle(b);
                    if (cs.display === 'none' || cs.visibility === 'hidden') return;
                    const br = b.getBoundingClientRect();
                    if (br.width > 0 && r.left < br.right + 4 && r.right > br.left - 4 && r.top < br.bottom && r.bottom > br.top) blocked = true;
                });
                if (blocked) { el._fsSeek = null; return; }
            }
            void el.offsetWidth;   // 애니메이션 재시작
            el.classList.add('show');
            if (cont) el.classList.add('again');
        } catch (x) {}
    }
    (function() {
        const player = document.getElementById('stream-player');
        if (!player) return;
        
        // 재생/일시정지 오버레이 토글
        const playerWrap = document.getElementById('player-wrap');
        const playPauseOverlay = document.getElementById('share-play-pause');
        if (playPauseOverlay && playerWrap) {
            const iconPlay = playPauseOverlay.querySelector('.icon-play');
            const iconPause = playPauseOverlay.querySelector('.icon-pause');
            
            const showPlayIcon = () => {
                if (iconPlay) iconPlay.style.display = '';
                if (iconPause) iconPause.style.display = 'none';
                playerWrap.classList.remove('playing');
            };
            const showPauseIcon = () => {
                if (iconPlay) iconPlay.style.display = 'none';
                if (iconPause) iconPause.style.display = '';
                playerWrap.classList.add('playing');
            };
            
            const togglePlay = (e) => {
                e.stopPropagation();
                if (e.type === 'touchend') e.preventDefault();
                // ★ 더블클릭/마우스 채터링 방어: 마지막 토글 후 300ms 내 재호출 무시
                //   play()는 비동기라 연속 클릭 시 재생 직후 pause로 즉시 정지되는 문제 차단
                const _nowTP = Date.now();
                if (player._lastToggleAt && _nowTP - player._lastToggleAt < 300) return;
                player._lastToggleAt = _nowTP;
                if (player._fsHold) { player._fsHold(); return; }   // 738차: 재생 시작 준비 중에 누르면 멈춤
                if (player.paused || player.ended) {
                    player.play().catch(() => {});
                } else {
                    player.pause();
                }
            };
            
            playPauseOverlay.addEventListener('click', togglePlay);
            playPauseOverlay.addEventListener('touchend', togglePlay);
            
            player.addEventListener('play', () => showPauseIcon());
            player.addEventListener('pause', () => { if (!player.ended && !player._fsHold) showPlayIcon(); });   // 738차: 시작 준비 중엔 재생 중 모양
            player.addEventListener('ended', () => showPlayIcon());
        }

        // 재생 버튼 좌우 탐색 버튼 (±5초 — 키보드 좌우 방향키와 동일 동작)
        //  · 인식 영역은 버튼 위로 한정. stopPropagation으로 기존 재생/일시정지 동작에 영향 없음
        //  · 실기기 모바일은 재생 오버레이를 숨기고 브라우저 기본 컨트롤을 쓰므로 함께 숨김
        {
            const _ua = navigator.userAgent.toLowerCase();
            const _isRealMobile = /android|iphone|ipad|ipod/i.test(_ua) && ('ontouchend' in document);
            document.querySelectorAll('.video-seek-btn').forEach(btn => {
                // ★ (2026-09-23) 새 껍데기가 켜져 있으면 휴대폰에서도 이벤트를 건다 — 종전엔 휴대폰이면 숨기고
                //   이벤트도 걸지 않았는데, 껍데기가 이 버튼을 보이게 하면서 눌러도 반응이 없었다(펜닐 제보).
                const _skinOn = (() => {
                    try {
                        if (new URLSearchParams(window.location.search).get('vskin') === '0') return false;
                        return !!window.FSVideoSkin && localStorage.getItem('fs_vskin') !== '0';
                    } catch (e) { return !!window.FSVideoSkin; }
                })();
                if (_isRealMobile && !_skinOn) { btn.style.display = 'none'; return; }
                const back = btn.classList.contains('video-seek-btn-back');
                const seek = (e) => {
                    e.stopPropagation();
                    if (e.type === 'touchend') e.preventDefault();
                    // duration은 트랜스코딩(MSE)·라이브에서 Infinity/NaN일 수 있어 무조건 막으면
                    // 키보드 좌우는 되는데 버튼만 안 되는 상태가 된다 — 키보드와 동일 처리
                    const dur = player.duration;
                    const target = player.currentTime + (back ? -5 : 5);
                    player.currentTime = Math.max(0, (isFinite(dur) && dur > 0) ? Math.min(dur, target) : target);
                    fsSeekFeedback(back, e);   // ★ (2026-10-12) 누적 표시도 키보드와 같게
                };
                btn.addEventListener('click', seek);
                btn.addEventListener('touchend', seek);
            });
        }
        
        
        <?php if (!empty($needsTranscode)): ?>
        // ★ (2026-10-22) 트랜스코딩 페이지의 ⚙ 재생방식 '일반재생' — 이 브라우저가 음성 코덱을 못 풀면(AC-3·DTS 등) 셀렉트를 지운다.
        //   서버는 영상 코덱만 보고 셀렉트를 그려($canPlayNative), 휴대폰 500MB 초과·음성 여러 개·'트랜스코딩' 선택으로 열린 이 페이지에서
        //   '일반재생' 을 고르면 원본이 소리 없이 재생됐다(재검토 시험). 일반 재생 페이지의 미리 묻기(_shareCodecNet ①)·탐색기
        //   App._acodecUnsupported 와 같은 목록·방식. 셀렉트를 쓰는 곳은 모두 없을 때를 거르고, 바인딩(아래 화질 UI)보다 먼저 지운다.
        (function _shareTcAcodecNet() {
            const sel = document.getElementById('share-playback-mode');
            if (!sel) return;
            const c = { ac3: 'ac-3', eac3: 'ec-3', dts: 'dtsc', alac: 'alac', truehd: 'mlpa' }[(player.dataset.acodec || '').toLowerCase()];
            if (!c) return;
            let bad = false;
            try { bad = document.createElement('video').canPlayType('audio/mp4; codecs="' + c + '"') === ''; } catch (e) {}
            if (bad) sel.remove();
        })();
        // === 트랜스코딩 (MMS/MSE/직접 src 자동 선택) ===
        const status = document.getElementById('transcode-status');
        const overlay = document.getElementById('play-overlay');
        const controls = document.getElementById('player-controls');
        let loaded = false;
        let _userRequestedPlay = false;
        
        async function startTranscode() {
            if (loaded) return;
            loaded = true;
            _userRequestedPlay = true;
            if (overlay) overlay.style.display = 'none';
            if (playerWrap) playerWrap.classList.remove('has-initial-overlay');
            if (status) status.classList.add('active');
            if (controls) controls.style.display = '';
            // ★ (2026-09-24) 일반 재생 중 다른 음성을 골라 넘어온 경우(fs_audio·fs_seek — 새 껍데기 ⚙ '오디오') —
            //   기존 음성 변경과 같은 방식으로 변환 주소에 &audio=·&seek= 를 붙이고 위치 보정값을 둔다.
            //   선택 표시(_curAudio)도 hlsUrl 의 audio= 로 정해지므로 함께 맞는다. 숫자만 받고, 쓴 뒤엔 주소에서 지워
            //   새로고침해도 같은 전환이 반복되지 않게 한다.
            try {
                const _q = new URLSearchParams(window.location.search);
                const _fa = _q.get('fs_audio'), _fsk = _q.get('fs_seek');
                if (_fa && /^\d{1,3}$/.test(_fa)) {
                    const _sk = parseFloat(_fsk);
                    const _hasSeek = !!_fsk && isFinite(_sk) && _sk > 1 && _sk < 1e6;
                    const _apply = (u) => {
                        let r = String(u || '').replace(/&audio=\d+/g, '').replace(/&seek=[^&]*/g, '') + '&audio=' + _fa;
                        if (_hasSeek) r += '&seek=' + _sk.toFixed(2);
                        return r;
                    };
                    if (player.dataset.hlsUrl) player.dataset.hlsUrl = _apply(player.dataset.hlsUrl);
                    if (player.dataset.transcodeUrl) player.dataset.transcodeUrl = _apply(player.dataset.transcodeUrl);
                    if (_hasSeek) player._qualitySeekOffset = _sk;
                }
                if (_fa !== null || _fsk !== null) {
                    const _cu = new URL(window.location.href);
                    _cu.searchParams.delete('fs_audio'); _cu.searchParams.delete('fs_seek');
                    history.replaceState(history.state, '', _cu.toString());
                }
            } catch (e) {}
            // ★ 실시간 변환·HLS로 넘어가면 되감기가 불안정하므로 구간 반복을 끄고 숨긴다 (v5.8.3d)
            try { if (typeof window._shareAbHide === 'function') window._shareAbHide(); } catch (e) {}
            
            // info 요청 (HLS/MMS 시작 후 — _shareHlsSession이 설정된 후 실행)
            setTimeout(() => _fetchShareInfo(), 2000);
            
            try { if (typeof window._shareVpTc === 'function') window._shareVpTc(false); } catch (e) {}   // ★ (2026-10-04) 이어 보기 — 변환 시작 위치(아래 모듈)
            const hlsStartUrl = player.dataset.hlsUrl;
            const transcodeUrl = player.dataset.transcodeUrl;
            
            // HLS 모드 시도
            try {
                const startRes = await fetch(hlsStartUrl);
                const contentType = startRes.headers.get('content-type') || '';
                if (!contentType.includes('json')) {
                    throw new Error('HLS start returned non-JSON: ' + contentType);
                }
                
                const startData = await startRes.json();
                
                if (startData.success && startData.playlist) {
                    if (status) status.classList.remove('active');
                    
                    // hls.js 우선 사용 (크롬/엣지 등 — 네이티브 HLS보다 안정적)
                    if (typeof Hls !== 'undefined' && Hls.isSupported()) {
                        
                        const hls = new Hls({
                            maxBufferLength: 30,
                            maxMaxBufferLength: 60,
                            startLevel: -1,
                            // ★ playlist 응답 시 X-Current-Encoder 헤더 읽어 배지 실시간 갱신
                            //   서버가 HW 실패 → SW fallback 실행한 경우 반영
                            xhrSetup: function(xhr, url) {
                                xhr.addEventListener('load', function() {
                                    if (url && url.indexOf('hls_action=playlist') !== -1) {
                                        try {
                                            const enc = xhr.getResponseHeader('X-Current-Encoder');
                                            const b = document.getElementById('stream-badge');
                                            if (enc && b) {
                                                const isHw = (enc !== 'libx264');
                                                const names = {'h264_nvenc':'NVIDIA','h264_qsv':'Intel','h264_amf':'AMD','libx264':'CPU'};
                                                const name = names[enc] || enc;
                                                const newText = (isHw ? 'HW' : 'SW') + ' : ' + name;
                                                const curEnc = b.querySelector('.encoder-info');
                                                if (!curEnc || curEnc.textContent !== newText) {
                                                    b.innerHTML = '⚡ HLS <?= __('streaming', '스트리밍') ?> <span class="encoder-info">' + newText + '</span>';
                                                }
                                            }
                                        } catch(e) { /* 헤더 읽기 실패 무시 */ }
                                    }
                                });
                            }
                        });
                        hls.loadSource(startData.playlist);
                        hls.attachMedia(player);
                        hls.on(Hls.Events.MANIFEST_PARSED, () => {
                            if (status) status.classList.remove('active');
                            const b = document.getElementById('stream-badge');
                            if (b) {
                                const enc = b.querySelector('span');
                                b.innerHTML = '⚡ HLS <?= __('streaming', '스트리밍') ?>' + (enc && enc.textContent.includes(':') ? ' ' + enc.outerHTML : '');
                            }
                            if (_userRequestedPlay) player.play().catch(() => {});
                        });
                        hls.on(Hls.Events.ERROR, (event, data) => {
                            console.error('[Share HLS] Error:', data.type, data.details, data.fatal ? 'FATAL' : '');
                            if (data.fatal) {
                                // ★ bufferAppendError / manifestLoadError → SW fallback 트리거 (멀티오디오 영상 회귀 대응)
                                //   메인 인덱스의 _hlsSwRetried 메커니즘과 동일 — 분석 기반, 강제 아님
                                //   - HW 인코더가 m3u8/segment 정상 생성했지만 클라이언트 디코더 실패 (EAC3 등)
                                //   - 또는 manifestLoadError로 m3u8 로드 자체 실패
                                //   - 이 세션 stop 후 force_sw=1로 재시작
                                const isManifestErr = (data.details === 'manifestLoadError' || data.details === 'manifestLoadTimeOut' || data.details === 'manifestParsingError');
                                const isBufferAppendErr = (data.details === 'bufferAppendError');
                                const is404 = data.response && (data.response.code === 404 || data.response.code === 410);
                                if ((isManifestErr || isBufferAppendErr || is404) && !hlsStartUrl.includes('force_sw=1') && !window._shareHlsSwRetried) {
                                    window._shareHlsSwRetried = true;
                                    hls.destroy();
                                    _shareHlsInstance = null;
                                    // 기존 HW 세션 stop (서버 ffmpeg 종료 — _shareHlsSession 초기화 전에)
                                    try {
                                        if (_shareHlsSession) {
                                            const stopUrl = hlsStartUrl.replace('hls_action=start', 'hls_action=stop') + '&session=' + encodeURIComponent(_shareHlsSession);
                                            fetch(stopUrl, { keepalive: true }).catch(() => {});
                                        }
                                    } catch(e) {}
                                    _shareHlsSession = null;
                                    const swBadge = document.getElementById('stream-badge');
                                    if (swBadge) swBadge.innerHTML = '⚡ HW <?= __('failed_sw_retry', '실패 — SW 재시도 중...') ?>';
                                    // SW 재시작 (비동기)
                                    (async () => {
                                        try {
                                            const swUrl = hlsStartUrl + '&force_sw=1';
                                            const swRes = await fetch(swUrl);
                                            const swCt = swRes.headers.get('content-type') || '';
                                            if (swCt.includes('json')) {
                                                const swData = await swRes.json();
                                                if (swData.success && swData.playlist) {
                                                    if (typeof Hls !== 'undefined' && Hls.isSupported()) {
                                                        const swHls = new Hls({ maxBufferLength: 30, maxMaxBufferLength: 60 });
                                                        swHls.loadSource(swData.playlist);
                                                        swHls.attachMedia(player);
                                                        swHls.on(Hls.Events.MANIFEST_PARSED, () => {
                                                            if (swBadge) swBadge.innerHTML = '⚡ HLS <?= __('streaming', '스트리밍') ?> <span class="encoder-info">SW : CPU</span>';
                                                            if (_userRequestedPlay) player.play().catch(() => {});
                                                        });
                                                        swHls.on(Hls.Events.ERROR, (e, d) => {
                                                            if (d.fatal) { swHls.destroy(); _shareHlsInstance = null; _cleanupShareHls(); _fallbackToMMS(transcodeUrl); } // ★ (2026-11-10 16:01, 65차 점검) 세션 값만 비우고 넘어가 서버 HLS 변환이 고아 정리(10분) 때까지 MMS 변환과 함께 돌았음 → 비우기 전에 stop(_cleanupShareHls)
                                                        });
                                                        _shareHlsSession = swData.session;
                                                        _shareHlsInstance = swHls;
                                                        return;
                                                    } else if (player.canPlayType('application/vnd.apple.mpegurl')) {
                                                        player.src = swData.playlist;
                                                        player.load();
                                                        if (swBadge) swBadge.innerHTML = '⚡ HLS <?= __('streaming', '스트리밍') ?> <span class="encoder-info">SW : CPU</span>';
                                                        if (_userRequestedPlay) player.play().catch(() => {});
                                                        _shareHlsSession = swData.session;
                                                        return;
                                                    }
                                                }
                                            }
                                            // SW 재시도도 실패 → MMS fallback
                                            _fallbackToMMS(transcodeUrl);
                                        } catch(swErr) {
                                            _fallbackToMMS(transcodeUrl);
                                        }
                                    })();
                                    return;
                                }
                                
                                // 그 외 fatal 에러는 MMS fallback (기존 동작)
                                hls.destroy();
                                _shareHlsInstance = null;
                                _cleanupShareHls(); // ★ (2026-11-10 16:01, 65차 점검) 세션 값만 비우고 넘어가 서버 HLS 변환이 고아 정리(10분) 때까지 MMS 변환과 함께 돌았음 → 비우기 전에 stop(_cleanupShareHls)
                                _fallbackToMMS(transcodeUrl);
                            }
                        });
                        _shareHlsSession = startData.session;
                        _shareHlsInstance = hls;
                        return;
                    }
                    
                    // Safari 등 hls.js 미지원 → 네이티브 HLS fallback
                    if (player.canPlayType('application/vnd.apple.mpegurl')) {
                        player.src = startData.playlist;
                        player.load();
                        const b = document.getElementById('stream-badge');
                        if (b) {
                            const enc = b.querySelector('span');
                            b.innerHTML = '⚡ HLS <?= __('streaming', '스트리밍') ?>' + (enc && enc.textContent.includes(':') ? ' ' + enc.outerHTML : '');
                        }
                        player.play().catch(() => {});
                        _shareHlsSession = startData.session;
                        
                        // ★ iOS 네이티브 HLS — video.error → SW fallback (멀티오디오 EAC3 등 회귀 대응)
                        //   PC hls.js의 ERROR 이벤트와 동등 메커니즘
                        // ★ (2026-11-01 01:50, 36차 전체 점검) 이 리스너들은 <video> 에 붙어 음성·화질·재생방식 변경 뒤에도 남아,
                        //   새 세션 오류 때 옛 주소(처음 음성·0초)로 SW 재시작·MMS 대체를 했다. 붙일 때의 세션 회차를 기억해 두고 바뀌었으면 손대지 않는다.
                        const _iosGen0 = player._fsIosHlsGen || 0;
                        player.addEventListener('error', async function _shareIosHlsErrorHandler() {
                            player.removeEventListener('error', _shareIosHlsErrorHandler);
                            if ((player._fsIosHlsGen || 0) !== _iosGen0) return;   // ★ (2026-11-01 01:50, 36차 전체 점검) 옛 세션의 리스너
                            if (window._shareHlsSwRetried) return;
                            window._shareHlsSwRetried = true;
                            
                            const eb = document.getElementById('stream-badge');
                            // ★ (2026-11-01 01:03, 35차 전체 점검) 배지 문구가 영어 화면에서도 한국어로 고정돼 있었다 — 탐색기(app.js)와 같은 번역 키로.
                            if (eb) eb.textContent = '⚡ ' + <?= json_encode(__('vbadge_hw_fail_sw_retry', 'HW 실패 — SW 재시도 중...'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;

                            try { player.pause(); } catch(e) {}
                            player.removeAttribute('src');
                            player.load();

                            // ★ (2026-11-01 01:03, 35차 전체 점검) 옛 HW 세션에 stop 을 보내지 않고 SW 세션으로 덮어써 서버 HW ffmpeg 가 고아 정리(10분)까지 돌았다.
                            //   같은 파일 hls.js 경로·음성 변경 뒤 iOS 경로와 같게 stop(keepalive) 을 보내고 비운 뒤 SW 를 시작한다.
                            try {
                                if (_shareHlsSession) {
                                    const _iosStopUrl0 = hlsStartUrl.replace('hls_action=start', 'hls_action=stop') + '&session=' + encodeURIComponent(_shareHlsSession);
                                    fetch(_iosStopUrl0, { keepalive: true }).catch(() => {});
                                }
                            } catch(e) {}
                            _shareHlsSession = null;

                            try {
                                const swUrl = hlsStartUrl + '&force_sw=1';
                                const swRes = await fetch(swUrl);
                                const swCt = swRes.headers.get('content-type') || '';
                                if (!swCt.includes('json')) {
                                    if (eb) eb.textContent = '❌ ' + <?= json_encode(__('vbadge_sw_restart_failed', 'SW 재시작 실패'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;   // ★ (2026-11-01 01:03, 35차 전체 점검) 번역 키로
                                    return;
                                }
                                const swData = await swRes.json();
                                if (!swData.success || !swData.playlist) {
                                    if (eb) eb.textContent = '❌ ' + <?= json_encode(__('vbadge_sw_restart_failed', 'SW 재시작 실패'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;   // ★ (2026-11-01 01:03, 35차 전체 점검) 번역 키로
                                    return;
                                }
                                
                                player.src = swData.playlist;
                                player.load();
                                if (eb) eb.innerHTML = '⚡ HLS <?= __('streaming', '스트리밍') ?> <span class="encoder-info">SW : CPU</span>';
                                if (_userRequestedPlay) player.play().catch(() => {});
                                _shareHlsSession = swData.session;
                                
                                // ★ SW도 실패 시 MMS fallback (PC와 일관성)
                                player.addEventListener('error', function _shareIosSwErrorHandler() {
                                    player.removeEventListener('error', _shareIosSwErrorHandler);
                                    if ((player._fsIosHlsGen || 0) !== _iosGen0) return;   // ★ (2026-11-01 01:50, 36차 전체 점검) 옛 세션의 리스너 — 옛 음성으로 MMS 대체하지 않음
                                    _fallbackToMMS(transcodeUrl);
                                }, { once: true });
                            } catch(swErr) {
                                _fallbackToMMS(transcodeUrl);
                            }
                        }, { once: false });
                        
                        return;
                    }

                    // ★ (2026-11-01 09:47, 38차 점검) hls.js·내장 HLS 를 둘 다 못 쓰면 시작한 서버 HLS 세션을 stop 하지 않은 채 MMS 로 가서
                    //   고아 정리 때까지 변환이 MMS 파이프 변환과 함께 두 개 돌았음 → MMS 로 가기 전에 그 세션을 멈춤(_cleanupShareHls 와 같은 요청)
                    try { if (startData.session) { const _fd = new FormData(); _fd.append('session', startData.session); navigator.sendBeacon('share.php?t=' + encodeURIComponent(<?= json_encode($token, JSON_HEX_TAG | JSON_HEX_AMP) ?>) + '&download=1&stream=1&hls=1&hls_action=stop&session=' + encodeURIComponent(startData.session), _fd); } } catch (_e) {}
                } else {
                    console.error('[Share HLS] Start failed:', startData);
                }
            } catch(e) {
                // HLS 실패 — force_sw로 1회 재시도
                if (!window._shareHlsSwRetried) {
                    window._shareHlsSwRetried = true;
                    try {
                        const swUrl = hlsStartUrl + '&force_sw=1';
                        const swRes = await fetch(swUrl);
                        const swCt = swRes.headers.get('content-type') || '';
                        if (swCt.includes('json')) {
                            const swData = await swRes.json();
                            if (swData.success && swData.playlist) {
                                if (status) status.classList.remove('active');
                                const swBadge = document.getElementById('stream-badge');
                                if (typeof Hls !== 'undefined' && Hls.isSupported()) {
                                    const hls = new Hls({ maxBufferLength: 30, maxMaxBufferLength: 60 });
                                    hls.loadSource(swData.playlist);
                                    hls.attachMedia(player);
                                    hls.on(Hls.Events.MANIFEST_PARSED, () => {
                                        if (swBadge) swBadge.innerHTML = '⚡ HLS <?= __('streaming', '스트리밍') ?> <span class="encoder-info">SW : CPU</span>';
                                        if (_userRequestedPlay) player.play().catch(() => {});
                                    });
                                    hls.on(Hls.Events.ERROR, (event, data) => {
                                        if (data.fatal) { hls.destroy(); _shareHlsInstance = null; _cleanupShareHls(); _fallbackToMMS(transcodeUrl); } // ★ (2026-11-10 16:01, 65차 점검) 세션 값만 비우고 넘어가 서버 HLS 변환이 고아 정리(10분) 때까지 MMS 변환과 함께 돌았음 → 비우기 전에 stop(_cleanupShareHls)
                                    });
                                    _shareHlsSession = swData.session;
                                    _shareHlsInstance = hls;
                                    return;
                                } else if (player.canPlayType('application/vnd.apple.mpegurl')) {
                                    player.src = swData.playlist;
                                    player.load();
                                    player.play().catch(() => {});
                                    _shareHlsSession = swData.session;
                                    return;
                                }
                                // ★ (2026-11-01 09:47, 38차 점검) 위와 같은 이유 — 재생 수단이 없으면 방금 시작한 SW 세션도 멈추고 MMS 로
                                try { if (swData.session) { const _fd = new FormData(); _fd.append('session', swData.session); navigator.sendBeacon('share.php?t=' + encodeURIComponent(<?= json_encode($token, JSON_HEX_TAG | JSON_HEX_AMP) ?>) + '&download=1&stream=1&hls=1&hls_action=stop&session=' + encodeURIComponent(swData.session), _fd); } } catch (_e) {}
                            }
                        }
                    } catch(swErr) {}
                }
            }
            
            // HLS 실패 시 기존 MMS/MSE fallback
            
            _fallbackToMMS(transcodeUrl);
        }
        
        var _shareHlsSession = null;
        var _shareHlsInstance = null;
        
        function _fallbackToMMS(transcodeUrl) {
            const MSApi = window.ManagedMediaSource || window.MediaSource;
            const mimeType = 'video/mp4; codecs="avc1.640029,mp4a.40.2"';
            
            if (MSApi && typeof MSApi.isTypeSupported === 'function' && MSApi.isTypeSupported(mimeType)) {
                try {
                    const mediaSource = new MSApi();
                    if (window.ManagedMediaSource) {
                        player.disableRemotePlayback = true;
                        player.srcObject = mediaSource;
                    } else {
                        player.src = URL.createObjectURL(mediaSource);
                    }
                    
                    mediaSource.addEventListener('sourceopen', async () => {
                        const sourceBuffer = mediaSource.addSourceBuffer(mimeType);
                        const mmsBadge = document.getElementById('stream-badge');
                        if (mmsBadge) mmsBadge.innerHTML = '⚡ MMS <?= __('streaming', '스트리밍') ?>';
                        const queue = [];
                        let appending = false;
                        let userPaused = false;
                        player.addEventListener('pause', () => { userPaused = true; });
                        player.addEventListener('play', () => { userPaused = false; });
                        
                        // ★ (2026-11-01 09:47, 38차 점검) appendBuffer 가 실패하면 꺼낸 조각을 버렸음(fMP4 는 이어져 있어 하나만 빠져도 그 뒤가 깨짐) →
                        //   탐색기 MMS 처럼 QuotaExceededError 면 조각을 되돌려 두고 재생한 앞부분(현재-5초 전)을 지운 뒤 다시 넣음. 닫힌 MediaSource 엔 넣지 않음
                        function appendNext() {
                            if (appending || queue.length === 0 || sourceBuffer.updating || mediaSource.readyState !== 'open') return;
                            appending = true;
                            const chunk = queue.shift();
                            try { sourceBuffer.appendBuffer(chunk); } catch(e) {
                                appending = false;
                                if (e && e.name === 'QuotaExceededError') {
                                    queue.unshift(chunk);
                                    try {
                                        if (sourceBuffer.buffered.length > 0) {
                                            const s = sourceBuffer.buffered.start(0), ct = player.currentTime;
                                            if (ct - s > 5) { sourceBuffer.remove(s, ct - 5); return; }   // 끝나면 updateend → appendNext
                                        }
                                    } catch (_e) {}
                                    if (!appendNext._retryT) appendNext._retryT = setTimeout(() => { appendNext._retryT = 0; appendNext(); }, 1000);   // 지울 앞부분이 아직 없으면(일시정지 등) 잠시 뒤 다시 — ★ (2026-11-01 10:13, 38차 점검) 재시도 타이머는 하나만(조각마다 쌓였음)
                                }
                            }
                        }
                        sourceBuffer.addEventListener('updateend', () => {
                            appending = false;
                            appendNext();
                            if (!userPaused && player.paused && sourceBuffer.buffered.length > 0) {
                                player.play().catch(() => {});
                            }
                        });
                        
                        try {
                            const resp = await fetch(transcodeUrl);
                            if (!resp.ok || !resp.body) throw new Error('fetch failed');
                            if (status) status.classList.remove('active');
                            const reader = resp.body.getReader();
                            // ★ (2026-11-01 09:47, 38차 점검) 음성·화질·일반재생으로 소스를 바꿔도 옛 변환 스트림을 끝까지 읽어 서버 ffmpeg 가 파일 끝까지 돌았음 →
                            //   탐색기 MMS(readyState !== 'open' 이면 멈춤)처럼 닫히면 reader 를 취소. 넣지 못한 조각이 쌓이면(일시정지·한도) 잠시 읽기를 쉼
                            while (true) {
                                if (mediaSource.readyState !== 'open') { try { reader.cancel().catch(() => {}); } catch (_e) {} break; }
                                const {done, value} = await reader.read();
                                if (done) break;
                                queue.push(value);
                                appendNext();
                                while (queue.length > 8 && mediaSource.readyState === 'open') await new Promise(r => setTimeout(r, 250));
                            }
                            const waitUpdate = () => new Promise(r => { if (!sourceBuffer.updating) return r(); sourceBuffer.addEventListener('updateend', r, {once:true}); });
                            await waitUpdate();
                            if (mediaSource.readyState === 'open') mediaSource.endOfStream();
                        } catch(e) {
                            player.srcObject = null;
                            player.src = transcodeUrl;
                            player.load();
                            player.play().catch(() => {});
                            const pb1 = document.getElementById('stream-badge');
                            if (pb1) pb1.innerHTML = '⚡ Pipe <?= __('streaming', '스트리밍') ?>';
                        }
                    }, {once: true});
                } catch(e) {
                    player.src = transcodeUrl;
                    player.load();
                    player.play().catch(() => {});
                    const pb2 = document.getElementById('stream-badge');
                    if (pb2) pb2.innerHTML = '⚡ Pipe <?= __('streaming', '스트리밍') ?>';
                }
            } else {
                player.src = transcodeUrl;
                player.load();
                player.play().catch(() => {});
                const pb3 = document.getElementById('stream-badge');
                if (pb3) pb3.innerHTML = '⚡ Pipe <?= __('streaming', '스트리밍') ?>';
            }
        }
        
        if (overlay) overlay.addEventListener('click', startTranscode);
        player.addEventListener('play', startTranscode);
        player.addEventListener('canplay', () => { if (status) status.classList.remove('active'); });
        player.addEventListener('playing', () => { if (status) status.classList.remove('active'); });
        player.addEventListener('error', () => {
            if (!loaded) return;
            const e = player.error;
            
            // ★ 네이티브 재생 video.error → 트랜스코딩 자동 전환 (펜닐님 결정 — 메인 인덱스와 일관성)
            //   PC 동영상 플레이어 (팟플레이어/곰플레이어) 수준 호환성:
            //   - 사용자가 트랜스코딩 모드로 시작한 경우는 제외 (loaded 후이지만 src에 따라 판단)
            //   - 이미 트랜스코딩 모드면 무시 (_switchingToTranscode)
            //   - ABORTED (e.code === 1) 또는 'Empty src'는 사용자 의도이므로 제외
            if (e && e.code !== 1 && !(e.message && e.message.includes('Empty src')) && !player._switchingToTranscode) {
                // 이미 HLS/MMS 모드면 (data-hls-url 사용 중) 트랜스코딩 자동 전환 무의미
                //   → 이 경우 fallback은 _fallbackToMMS에서 처리됨
                // 네이티브 재생 시도 후 실패한 경우만 startTranscode 재호출
                const isHlsMode = !!_shareHlsSession || !!_shareHlsInstance;
                const isMmsMode = player.srcObject !== null && typeof MediaSource !== 'undefined';
                if (!isHlsMode && !isMmsMode) {
                    // 네이티브 재생 실패 → 트랜스코딩 강제 시작
                    player._switchingToTranscode = true;
                    if (status) {
                        status.innerHTML = '⚡ <?= __("native_failed_transcode", "네이티브 재생 실패 — 트랜스코딩 전환 중...") ?>';
                        status.classList.add('active');
                    }
                    // loaded 플래그 리셋 → startTranscode 재실행 가능
                    loaded = false;
                    try {
                        player.pause();
                        player.removeAttribute('src');
                        player.querySelectorAll('source').forEach(s => s.remove());
                        player.load();
                    } catch(err) {}
                    setTimeout(() => startTranscode(), 100);
                    return;
                }
            }
            
            // 그 외 케이스 → 기존 에러 메시지 표시
            if (status) {
                let detail = '';
                if (e) {
                    const codes = {1:'<?= __("media_err_aborted", "중단됨") ?>',2:'<?= __("media_err_network", "네트워크 오류") ?>',3:'<?= __("media_err_decode", "디코딩 오류") ?>',4:'<?= __("media_err_not_supported", "지원하지 않는 형식") ?>'};
                    detail = ' (' + (codes[e.code] || 'code:' + e.code) + ')';
                }
                status.innerHTML = '❌ <?= __("share_transcode_failed", "동영상 변환에 실패했습니다.") ?>' + detail;
                status.classList.add('active');
            }
        });
        
        // 페이지 떠날 때 HLS 세션 정리
        function _cleanupShareHls() {
            if (_shareHlsInstance) { try { _shareHlsInstance.destroy(); _shareHlsInstance = null; } catch(e) {} }
            if (_shareHlsSession) {
                const token = <?= json_encode($token, JSON_HEX_TAG | JSON_HEX_AMP) ?>;
                const stopUrl = 'share.php?t=' + encodeURIComponent(token) + '&download=1&stream=1&hls=1&hls_action=stop&session=' + _shareHlsSession;
                const fd = new FormData();
                fd.append('session', _shareHlsSession);
                navigator.sendBeacon(stopUrl, fd);
                _shareHlsSession = null;
            }
        }
        window.addEventListener('beforeunload', _cleanupShareHls);
        window.addEventListener('pagehide', _cleanupShareHls);
        // 모바일에서만 visibilitychange로 정리 (데스크톱은 beforeunload으로 충분)
        // ★ (2026-11-01 09:46, 38차 점검) 30초 뒤 정리하고 나서 다시 시작하는 코드가 없어 돌아와도 재생이 안 됐고(loaded 가드),
        //   화면을 끄고 소리만 듣는 중에도 30초 만에 끊겼음 → 재생 중이면 정리하지 않고, 멈춘 채 정리했으면 보던 위치(절대 시각)를 기억했다가
        //   화면으로 돌아올 때 loaded 를 풀고 주소에 &seek= 를 붙여 둠(다음 ▶ 에서 startTranscode 가 그 위치부터 새 세션으로 시작)
        let _visStopAt = null;
        if (/iPhone|iPad|iPod|Android/i.test(navigator.userAgent)) {
            document.addEventListener('visibilitychange', () => {
                if (document.visibilityState === 'hidden' && _shareHlsSession) {
                    setTimeout(() => {
                        if (document.visibilityState === 'hidden' && _shareHlsSession && player.paused) {
                            _visStopAt = (player.currentTime || 0) + (player._qualitySeekOffset || 0);
                            _cleanupShareHls();
                        }
                    }, 30000); // 30초 — 모바일 탭 전환 시 충분한 대기
                } else if (document.visibilityState === 'visible' && _visStopAt !== null && !_shareHlsSession) {
                    const at = _visStopAt; _visStopAt = null;
                    const add = (u) => (u ? String(u).replace(/&seek=[^&]*/g, '') + (at >= 1 ? '&seek=' + at.toFixed(2) : '') : u);
                    if (player.dataset.hlsUrl) player.dataset.hlsUrl = add(player.dataset.hlsUrl);
                    if (player.dataset.transcodeUrl) player.dataset.transcodeUrl = add(player.dataset.transcodeUrl);
                    player._qualitySeekOffset = at >= 1 ? at : 0;
                    player._fsIosHlsGen = (player._fsIosHlsGen || 0) + 1;   // ★ (2026-11-01 10:13, 38차 점검) 옛 세션의 iOS 내장 HLS 오류 처리기가 새 세션 오류 때 옛 주소(seek 없음)로 다시 시작하지 않게 회차를 올림(음성·화질 전환과 같음)
                    try { player.pause(); if (player.srcObject) player.srcObject = null; player.removeAttribute('src'); player.querySelectorAll('source').forEach(s => s.remove()); player.load(); } catch (e) {}
                    loaded = false;
                }
            });
        }
        
        // === 트랜스코딩 info 요청 (오디오 트랙 / 인코더 / duration) ===
        async function _fetchShareInfo() {
            try {
                const transcodeUrl = player.dataset.transcodeUrl;
                const infoUrl = transcodeUrl + '&info=1';
                const resp = await fetch(infoUrl);
                const info = await resp.json();
                
                // 인코더 배지
                // ※ xhrSetup이 playlist 응답에서 이미 배지 설정한 경우 덮어쓰지 않음
                //   (HLS playlist가 info API보다 먼저 응답 오면 배지가 이미 정확한 상태)
                //   info API는 detectHwEncoder() 반환값만 알고 실제 HLS에서 SW fallback 됐는지 모름
                const badge = document.getElementById('stream-badge');
                if (badge && info.encoder && !window._shareHlsSwRetried) {
                    const names = {'h264_nvenc':'NVIDIA','h264_qsv':'Intel','h264_amf':'AMD','libx264':'CPU','libx264 (CPU)':'CPU'};
                    const isHw = !info.encoder.includes('libx264');
                    const name = names[info.encoder] || info.encoder;
                    const method = _shareHlsSession ? 'HLS' : 'MMS';
                    // xhrSetup이 먼저 SW로 바꾼 경우, info가 HW라고 해서 되돌리면 안 됨
                    const curEnc = badge.querySelector('.encoder-info');
                    const alreadySw = curEnc && curEnc.textContent.startsWith('SW');
                    if (!(alreadySw && isHw)) {
                        badge.innerHTML = `⚡ ${method} <?= __('streaming', '스트리밍') ?> <span class="encoder-info">${isHw?'HW':'SW'} : ${name}</span>`;
                    }
                }
                
                // 오디오 트랙
                if (info.audio_tracks && info.audio_tracks.length > 1) {
                    // ★ 멀티오디오 자동 SW 강제 — 스트리밍 방식별 분기 (v5.8.1b 변경)
                    //   - 이전: 무조건 SW 강제 (PC/iOS 모두)
                    //   - 변경: HLS 경로는 HW 유지, MMS 경로 + iOS만 SW 강제
                    //
                    //   근거 (펜닐님 실측 2026-04-30):
                    //   - iOS HLS는 멀티오디오 + HW 인코딩 정상 재생
                    //   - iOS MMS만 단일 스트림이라 HW 실패 시 회복 불가
                    //   - PC/Android는 hls.js ERROR 핸들러로 force_sw=1 자동 fallback
                    //
                    //   공유 페이지 특성: hlsStartUrl 먼저 발송 후 info 호출 → 이미 HW 세션 시작됨
                    //   → MMS+iOS만 stop 후 force_sw=1로 재시작
                    const _shareIsIOS = /iPhone|iPad|iPod/i.test(navigator.userAgent);
                    const _shareHlsSupported = (typeof Hls !== 'undefined' && Hls.isSupported());
                    const _shareNativeHls = player.canPlayType('application/vnd.apple.mpegurl') !== '';
                    const _shareWillUseHls = _shareHlsSupported || _shareNativeHls;
                    const _needSwForce = _shareIsIOS && !_shareWillUseHls;
                    
                    if (_needSwForce && !window._shareMultiAudioSwForced && _shareHlsSession && !window._shareHlsSwRetried) {
                        window._shareMultiAudioSwForced = true;
                        // 현재 HW 세션이면 SW로 재시작 (배지가 SW 아님 = HW 사용 중)
                        const _curBadge = document.getElementById('stream-badge');
                        const _curEnc = _curBadge ? _curBadge.querySelector('.encoder-info') : null;
                        const _isCurrentlySw = _curEnc && _curEnc.textContent.startsWith('SW');
                        if (!_isCurrentlySw) {
                            // 기존 HW 세션 stop
                            const _oldSession = _shareHlsSession;
                            const _token = <?= json_encode($token, JSON_HEX_TAG | JSON_HEX_AMP) ?>;
                            const _oldStopUrl = 'share.php?t=' + encodeURIComponent(_token) + '&download=1&stream=1&hls=1&hls_action=stop&session=' + _oldSession;
                            try {
                                if (navigator.sendBeacon) navigator.sendBeacon(_oldStopUrl);
                                fetch(_oldStopUrl, { keepalive: true }).catch(() => {});
                            } catch(e) {}
                            
                            // 기존 HLS 인스턴스 destroy
                            if (_shareHlsInstance) {
                                try { _shareHlsInstance.destroy(); } catch(e) {}
                                _shareHlsInstance = null;
                            }
                            _shareHlsSession = null;
                            
                            // 배지 즉시 SW로 갱신
                            if (_curBadge) {
                                _curBadge.innerHTML = `⏳ <?= __('realtime_converting', '실시간 변환 중...') ?> <span class="encoder-info">SW : CPU</span>`;
                            }
                            
                            // force_sw=1로 재시작
                            const _hlsStartUrl = player.dataset.hlsUrl;
                            const _swStartUrl = _hlsStartUrl + (_hlsStartUrl.includes('force_sw=1') ? '' : '&force_sw=1');
                            
                            (async () => {
                                try {
                                    const _swRes = await fetch(_swStartUrl);
                                    const _swData = await _swRes.json();
                                    if (_swData.success && _swData.playlist) {
                                        _shareHlsSession = _swData.session;
                                        // hls.js 재생성
                                        if (typeof Hls !== 'undefined' && Hls.isSupported()) {
                                            const _newHls = new Hls({
                                                manifestLoadingMaxRetry: 4,
                                                manifestLoadingRetryDelay: 1000,
                                                fragLoadingMaxRetry: 6,
                                                fragLoadingRetryDelay: 500
                                            });
                                            _newHls.loadSource(_swData.playlist);
                                            _newHls.attachMedia(player);
                                            _newHls.on(Hls.Events.MANIFEST_PARSED, () => {
                                                player.play().catch(() => {});
                                                if (_curBadge) {
                                                    _curBadge.innerHTML = `⚡ HLS <?= __('streaming', '스트리밍') ?> <span class="encoder-info">SW : CPU</span>`;
                                                }
                                            });
                                            _shareHlsInstance = _newHls;
                                        } else if (player.canPlayType('application/vnd.apple.mpegurl')) {
                                            player.src = _swData.playlist;
                                            player.play().catch(() => {});
                                        }
                                    }
                                } catch(e) {}
                            })();
                        }
                    }
                    
                    const wrap = document.getElementById('share-audio-track-wrap');
                    if (wrap) {
                        wrap.style.display = '';
                        // ★ inline opacity:0 제거 — 재생 시 셀렉터 보이게 (v5.8.1b 항목 1)
                        //   본질: HTML 라인 1173에 inline style="opacity:0"이 박혀있어서
                        //         _fetchShareInfo에서 display만 풀어줘도 opacity 0 그대로 → 안 보임
                        //   _fetchShareInfo는 startTranscode 2초 후만 호출됨 (재생 시작 후) → 자동 재생 회귀 없음
                        //   재생 중: CSS .player-wrap.playing #share-audio-track-wrap { opacity:0 } 으로 자동 숨김 (변경 없음)
                        //   재생 중 hover/터치: CSS .playing:hover/.playing.show-controls { opacity:1 } 으로 보임 (변경 없음)
                        wrap.style.opacity = '';
                        // ★ 메인 _buildAudioTrackUI와 동일 패턴 (펜닐님 결정 — 메인+공유 일관)
                        //   본질: _fetchShareInfo가 startTranscode 재호출 시 두 번 실행 → appendChild 누적으로 옵션 2배
                        //   해결: select 통째 innerHTML 교체 → 이전 옵션/change 리스너 모두 제거
                        const _curHlsUrl = player.dataset.hlsUrl || '';
                        const _curAudio = (() => {
                            try {
                                const m = _curHlsUrl.match(/[?&]audio=(\d+)/);
                                return m ? m[1] : null;
                            } catch (e) { return null; }
                        })();
                        // label만 그대로 두고 select만 새로 생성 (이전 select와 그 change 리스너 제거됨)
                        const _selOpts = info.audio_tracks.map((t, i) => {
                            const _label = [t.language, t.codec, t.channels, t.title].filter(Boolean).join(' · ') || ('Track ' + (i+1));
                            const _isSelected = _curAudio ? (String(t.index) === String(_curAudio)) : (i === 0);
                            return `<option value="${t.index}"${_isSelected ? ' selected' : ''}>${_label.replace(/[<>"']/g, c => ({'<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]))}</option>`;
                        }).join('');
                        wrap.innerHTML = `<label style="color:#fff;font-size:12px;text-shadow:0 0 3px #000;">🔊 <?= __('audio_label', '오디오') ?>:
                            <select id="share-audio-select" style="font-size:12px;max-width:220px;">${_selOpts}</select>
                        </label>`;
                        const sel = document.getElementById('share-audio-select');
                        if (sel) {
                            sel.addEventListener('change', () => {
                            sel.blur();
                            if (window._shareAutoNextPending) return;   // ★ (2026-11-12 16:42, 100차 RGR19-2) 폴더 자동 다음(1초 뒤 이동)이 예약됐으면 새 변환을 열지 않음 — 종전엔 a 를 처음부터 다시 변환하는 세션이 열린 채 b 로 넘어가 stop 이 안 나가고 ffmpeg 가 남았음(재현, 99차 RGR18-1 뒤). 화면은 종전처럼 b 로 넘어감
                            
                            // ★ audio 변경 시 메인 인덱스와 동일 패턴 적용 (펜닐님 결정 — 일관성)
                            //   1. 기존 HLS 인스턴스 destroy (두 모드 충돌 → bufferAppendError 방지)
                            //   2. HLS 서버 세션 stop (서버 세션 누적 방지)
                            //   3. _shareHlsSwRetried 플래그 리셋 (새 트랙은 새 세션)
                            //   4. transcodeUrl에서 기존 audio 파라미터 제거 후 새로 추가
                            
                            // ★ (2026-11-12 14:14, 98차 SUB-1) 보던 위치를 hls.js 정리(destroy) 전에 읽는다(탐색기 app.js 와 같은 순서) — 종전엔 정리 뒤에 읽어 늘 0초라 음성을 바꾸면 처음(또는 앞 변환 시작 위치)부터 다시 나왔음(재현)
                            const _audioRelTime = player.ended ? 0 : (player.currentTime || 0);   // ★ (2026-11-12 15:27, 99차 재검토 RGR18-1) 끝까지 본 뒤 바꾸면 끝 위치(seek=60.06)로 새 세션이 열려 0초짜리 재생 목록만 남고 검게 멈췄음(98차 SUB-1 뒤 재현) → 끝난 상태면 종전(98차 전)처럼 처음부터
                            const _audioOffset = player._qualitySeekOffset || 0;
                            const _audioAbsTime = player.ended ? 0 : (_audioRelTime + _audioOffset);   // ★ (2026-11-12 15:34, 99차 재검토 RGR18-4) 끝난 상태면 앞 변경 위치(_qualitySeekOffset)도 더하지 않고 처음부터 — 음성을 한 번 바꾸고 끝까지 본 뒤 다시 바꾸면 처음 바꾼 위치(4.6초)부터 나왔음(재현)
                            // 기존 HLS 인스턴스 정리
                            if (_shareHlsInstance) {
                                try { _shareHlsInstance.destroy(); } catch(e) {}
                                _shareHlsInstance = null;
                            }
                            // HLS 서버 세션 stop
                            if (_shareHlsSession) {
                                const token = <?= json_encode($token, JSON_HEX_TAG | JSON_HEX_AMP) ?>;
                                const stopUrl = 'share.php?t=' + encodeURIComponent(token) + '&download=1&stream=1&hls=1&hls_action=stop&session=' + _shareHlsSession;
                                try {
                                    if (navigator.sendBeacon) {
                                        navigator.sendBeacon(stopUrl);
                                    } else {
                                        fetch(stopUrl, { keepalive: true }).catch(() => {});
                                    }
                                } catch(e) {}
                                _shareHlsSession = null;
                            }
                            // SW retry 플래그 리셋 — 새 트랙도 SW fallback 가능하게
                            window._shareHlsSwRetried = false;
                            // ★ (2026-11-01 01:50, 36차 전체 점검) 세션 회차를 올려 이전 세션이 <video> 에 남긴 아이폰 오류 리스너를 무력화
                            player._fsIosHlsGen = (player._fsIosHlsGen || 0) + 1;
                            const _aGen = player._fsIosHlsGen;   // ★ (2026-11-01 17:19, 40차 점검) 이 음성 변경의 회차(화질 변경과 같은 번호) — 시작 응답 전에 다시 바꾸면 받은 세션을 끄고 끝냄
                            
                            // ★ 멀티오디오 audio 변경: 스트리밍 방식별 분기 (v5.8.1b 결정 일관 적용)
                            //   - 이전: 무조건 force_sw=1 추가 + 배지 강제 SW (PC도 SW로 떨어뜨림)
                            //   - 변경: HLS 경로는 HW 시도, MMS 경로 + iOS만 SW 강제
                            //   - 메인 페이지(app.js 라인 34577)와 동일 동작 — 펜닐님 결정
                            //   - 안전망: hls.js 에러 시 라인 1571에서 force_sw=1 자동 fallback (기존 메커니즘)
                            const _origHlsUrl = player.dataset.hlsUrl;
                            // ★ 절대 원본 시점 계산 (v5.8.1c — audio 변경에 quality offset 누적 보정)
                            //   _qualitySeekOffset이 박혀있으면 currentTime은 상대시간
                            //   audio만 변경하지만 새 세션이므로 새 seek=절대시점으로 빌드
                            // audio + force_sw + seek 제거 (quality는 유지)
                            const _cleanHlsUrl = _origHlsUrl
                                .replace(/&audio=\d+/g, '')
                                .replace(/&force_sw=1/g, '')
                                .replace(/&seek=[^&]*/g, '');
                            
                            // MMS+iOS만 SW 강제, 그 외(PC/Android/iOS HLS)는 HW 시도
                            const _audioChangeIsIOS = /iPhone|iPad|iPod/i.test(navigator.userAgent);
                            const _audioChangeHlsSupported = (typeof Hls !== 'undefined' && Hls.isSupported());
                            const _audioChangeNativeHls = player.canPlayType('application/vnd.apple.mpegurl') !== '';
                            const _audioChangeWillUseHls = _audioChangeHlsSupported || _audioChangeNativeHls;
                            const _audioChangeNeedSw = _audioChangeIsIOS && !_audioChangeWillUseHls;
                            
                            let _newHlsStartUrl = _cleanHlsUrl + '&audio=' + sel.value + (_audioChangeNeedSw ? '&force_sw=1' : '');
                            if (_audioAbsTime > 0) {
                                _newHlsStartUrl += '&seek=' + _audioAbsTime.toFixed(2);
                            }
                            // dataset 갱신 + offset 갱신 (새 세션의 stream0.ts = 절대시점)
                            player.dataset.hlsUrl = _newHlsStartUrl;
                            player._qualitySeekOffset = _audioAbsTime;
                            // ★ (2026-11-01 01:04, 35차 전체 점검) 아래 MMS·직접 src 대체가 처음 잡아 둔 transcodeUrl(옛 음성·seek 없음)을 써
                            //   고르기 전 음성으로 0초부터 재생됐다(위치 보정값은 이미 바뀌어 자막·이어 보기가 어긋남). 새 HLS 주소와 같은 규칙으로 audio·seek 를 붙인다.
                            let _audioFbUrl = String(transcodeUrl || '').replace(/&audio=\d+/g, '').replace(/&seek=[^&]*/g, '') + '&audio=' + sel.value;
                            if (_audioAbsTime > 0) _audioFbUrl += '&seek=' + _audioAbsTime.toFixed(2);

                            // 비디오 정리
                            try { player.pause(); } catch(e) {}
                            if (player.srcObject) player.srcObject = null;   // ★ (2026-11-01 09:47, 38차 점검) MMS 대체(ManagedMediaSource)는 srcObject 로 붙는데, 명세상 srcObject 가 src 보다 먼저라 새 소스가 무시됐음 → 먼저 비움
                            player.removeAttribute('src');
                            player.load();
                            
                            // 배지: SW 경로만 즉시 SW로 표시. HW 경로는 그대로 두고 playlist/info 응답이 자동 갱신
                            const _changeBadge = document.getElementById('stream-badge');
                            if (_changeBadge && _audioChangeNeedSw) {
                                _changeBadge.innerHTML = `⏳ <?= __('realtime_converting', '실시간 변환 중...') ?> <span class="encoder-info">SW : CPU</span>`;
                            }
                            
                            // 새 HLS 세션 시작 (HW 시도 또는 force_sw=1 — 위에서 결정됨)
                            (async () => {
                                try {
                                    const _newRes = await fetch(_newHlsStartUrl);
                                    const _newData = await _newRes.json();
                                    // ★ (2026-11-01 17:19, 40차 점검) 응답 전에 다시 바꿨으면 옛 세션 — 끄고 끝냄(두 hls.js 가 붙고 변환이 남던 것)
                                    // ★ (2026-11-01 17:57, 40차 재검토) 아래 4곳 공통: 서버는 같은 조건의 시작 요청에 같은 세션을 다시 주므로(720p→480p→720p 빠르게), 버릴 세션이 지금 붙은 세션과 같으면 stop 안 보냄 — 종전엔 지금 보는 재생이 끊겼음(검토 발견)
                                    if ((player._fsIosHlsGen || 0) !== _aGen) { if (_newData && _newData.session && _newData.session !== _shareHlsSession) { try { const _sx = 'share.php?t=' + encodeURIComponent(<?= json_encode($token, JSON_HEX_TAG | JSON_HEX_AMP) ?>) + '&download=1&stream=1&hls=1&hls_action=stop&session=' + encodeURIComponent(_newData.session); if (navigator.sendBeacon) navigator.sendBeacon(_sx); else fetch(_sx, { keepalive: true }).catch(() => {}); } catch (_e) {} } return; }
                                    if (_newData.success && _newData.playlist) {
                                        _shareHlsSession = _newData.session;
                                        if (typeof Hls !== 'undefined' && Hls.isSupported()) {
                                            const _changeHls = new Hls({
                                                manifestLoadingMaxRetry: 4,
                                                manifestLoadingRetryDelay: 1000,
                                                fragLoadingMaxRetry: 6,
                                                fragLoadingRetryDelay: 500
                                            });
                                            _changeHls.loadSource(_newData.playlist);
                                            _changeHls.attachMedia(player);
                                            _changeHls.on(Hls.Events.MANIFEST_PARSED, () => {
                                                player.play().catch(() => {});
                                                // ★ 배지 갱신은 xhrSetup(라인 1535)에서 X-Current-Encoder 헤더 기반으로 자동 처리됨
                                                //   여기서 SW로 강제 덮어쓰면 HW 인코딩 중인데도 SW로 표시되는 버그 발생 (v5.8.1b 수정)
                                            });
                                            // ★ HW 실패 시 SW fallback — 첫 hls 인스턴스(라인 1571)와 동일 패턴
                                            //   v5.8.1b 변경으로 오디오 변경 시 HW 시도하게 됨 → fallback 안전망 필수
                                            //   HW 시도(_newHlsStartUrl에 force_sw 없음)일 때만 의미 있음
                                            _changeHls.on(Hls.Events.ERROR, (event, data) => {
                                                if (!data.fatal) return;
                                                const _isManifestErr = (data.details === 'manifestLoadError' || data.details === 'manifestLoadTimeOut' || data.details === 'manifestParsingError');
                                                const _isBufferAppendErr = (data.details === 'bufferAppendError');
                                                const _is404 = data.response && (data.response.code === 404 || data.response.code === 410);
                                                if ((_isManifestErr || _isBufferAppendErr || _is404) && !_newHlsStartUrl.includes('force_sw=1') && !window._shareHlsSwRetried) {
                                                    window._shareHlsSwRetried = true;
                                                    _changeHls.destroy();
                                                    _shareHlsInstance = null;
                                                    // 기존 HW 세션 stop
                                                    try {
                                                        if (_shareHlsSession) {
                                                            const _retryStopUrl = _newHlsStartUrl.replace('hls_action=start', 'hls_action=stop') + '&session=' + encodeURIComponent(_shareHlsSession);
                                                            fetch(_retryStopUrl, { keepalive: true }).catch(() => {});
                                                        }
                                                    } catch(e) {}
                                                    _shareHlsSession = null;
                                                    const _retryBadge = document.getElementById('stream-badge');
                                                    if (_retryBadge) _retryBadge.innerHTML = '⚡ HW <?= __('failed_sw_retry', '실패 — SW 재시도 중...') ?>';
                                                    // SW 재시작
                                                    (async () => {
                                                        try {
                                                            const _retrySwUrl = _newHlsStartUrl + '&force_sw=1';
                                                            const _retrySwRes = await fetch(_retrySwUrl);
                                                            const _retrySwData = await _retrySwRes.json();
                                                            if (_retrySwData.success && _retrySwData.playlist) {
                                                                _shareHlsSession = _retrySwData.session;
                                                                if (typeof Hls !== 'undefined' && Hls.isSupported()) {
                                                                    const _retryHls = new Hls({ maxBufferLength: 30, maxMaxBufferLength: 60 });
                                                                    _retryHls.loadSource(_retrySwData.playlist);
                                                                    _retryHls.attachMedia(player);
                                                                    _retryHls.on(Hls.Events.MANIFEST_PARSED, () => {
                                                                        if (_retryBadge) _retryBadge.innerHTML = `⚡ HLS <?= __('streaming', '스트리밍') ?> <span class="encoder-info">SW : CPU</span>`;
                                                                        player.play().catch(() => {});
                                                                    });
                                                                    _retryHls.on(Hls.Events.ERROR, (e2, d2) => {
                                                                        if (d2.fatal) { _retryHls.destroy(); _shareHlsInstance = null; _cleanupShareHls(); _fallbackToMMS(_audioFbUrl); }   // ★ (2026-11-01 01:04, 35차 전체 점검) 지금 고른 음성·위치로 대체
                                                                    });
                                                                    _shareHlsInstance = _retryHls;
                                                                }
                                                            } else {
                                                                _fallbackToMMS(_audioFbUrl);   // ★ (2026-11-01 01:04, 35차 전체 점검) 지금 고른 음성·위치로 대체
                                                            }
                                                        } catch(swErr) {
                                                            _fallbackToMMS(_audioFbUrl);   // ★ (2026-11-01 01:04, 35차 전체 점검) 지금 고른 음성·위치로 대체
                                                        }
                                                    })();
                                                    return;
                                                }
                                                // 그 외 fatal 에러 → MMS fallback (기존 첫 hls 인스턴스와 동일 동작)
                                                _changeHls.destroy();
                                                _shareHlsInstance = null;
                                                _cleanupShareHls(); // ★ (2026-11-10 16:01, 65차 점검) 세션 값만 비우고 넘어가 서버 HLS 변환이 고아 정리(10분) 때까지 MMS 변환과 함께 돌았음 → 비우기 전에 stop(_cleanupShareHls)
                                                _fallbackToMMS(_audioFbUrl);   // ★ (2026-11-01 01:04, 35차 전체 점검) 지금 고른 음성·위치로 대체
                                            });
                                            _shareHlsInstance = _changeHls;
                                        } else if (player.canPlayType('application/vnd.apple.mpegurl')) {
                                            player.src = _newData.playlist;
                                            player.play().catch(() => {});
                                            
                                            // ★ iOS 네이티브 HLS — video.error → SW fallback (라인 1661 패턴과 일관)
                                            //   v5.8.1b 변경으로 audio 변경 시 HW 시도하게 됨 → fallback 안전망 필수
                                            //   HW 시도(_newHlsStartUrl에 force_sw 없음)일 때만 의미 있음
                                            if (!_newHlsStartUrl.includes('force_sw=1')) {
                                                const _iosGenA = player._fsIosHlsGen || 0;   // ★ (2026-11-01 01:50, 36차 전체 점검) 이 음성 변경 세션의 회차 — 다시 바꾸면 아래 리스너는 손대지 않음
                                                player.addEventListener('error', async function _shareIosAudioChangeErrorHandler() {
                                                    player.removeEventListener('error', _shareIosAudioChangeErrorHandler);
                                                    if ((player._fsIosHlsGen || 0) !== _iosGenA) return;   // ★ (2026-11-01 01:50, 36차 전체 점검) 옛 세션의 리스너
                                                    if (window._shareHlsSwRetried) return;
                                                    window._shareHlsSwRetried = true;
                                                    
                                                    const _iosRetryBadge = document.getElementById('stream-badge');
                                                    if (_iosRetryBadge) _iosRetryBadge.innerHTML = '⚡ HW <?= __('failed_sw_retry', '실패 — SW 재시도 중...') ?>';
                                                    
                                                    try { player.pause(); } catch(e) {}
                                                    if (player.srcObject) player.srcObject = null;   // ★ (2026-11-01 09:47, 38차 점검) MMS 대체(ManagedMediaSource)는 srcObject 로 붙는데, 명세상 srcObject 가 src 보다 먼저라 새 소스가 무시됐음 → 먼저 비움
                                                    player.removeAttribute('src');
                                                    player.load();
                                                    
                                                    // 기존 HW 세션 stop
                                                    try {
                                                        if (_shareHlsSession) {
                                                            const _iosStopUrl = _newHlsStartUrl.replace('hls_action=start', 'hls_action=stop') + '&session=' + encodeURIComponent(_shareHlsSession);
                                                            fetch(_iosStopUrl, { keepalive: true }).catch(() => {});
                                                        }
                                                    } catch(e) {}
                                                    _shareHlsSession = null;
                                                    
                                                    try {
                                                        const _iosSwUrl = _newHlsStartUrl + '&force_sw=1';
                                                        const _iosSwRes = await fetch(_iosSwUrl);
                                                        const _iosSwData = await _iosSwRes.json();
                                                        if (!_iosSwData.success || !_iosSwData.playlist) {
                                                            if (_iosRetryBadge) _iosRetryBadge.textContent = '❌ ' + <?= json_encode(__('vbadge_sw_restart_failed', 'SW 재시작 실패'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;   // ★ (2026-11-01 01:04, 35차 전체 점검) 한국어 고정 → 번역 키
                                                            _fallbackToMMS(_audioFbUrl);   // ★ (2026-11-01 01:04, 35차 전체 점검) 지금 고른 음성·위치로 대체
                                                            return;
                                                        }
                                                        
                                                        player.src = _iosSwData.playlist;
                                                        player.load();
                                                        if (_iosRetryBadge) _iosRetryBadge.innerHTML = `⚡ HLS <?= __('streaming', '스트리밍') ?> <span class="encoder-info">SW : CPU</span>`;
                                                        player.play().catch(() => {});
                                                        _shareHlsSession = _iosSwData.session;
                                                        
                                                        // SW도 실패 시 MMS fallback (라인 1696 패턴과 동일)
                                                        player.addEventListener('error', function _shareIosAudioChangeSwErrorHandler() {
                                                            player.removeEventListener('error', _shareIosAudioChangeSwErrorHandler);
                                                            if ((player._fsIosHlsGen || 0) !== _iosGenA) return;   // ★ (2026-11-01 01:50, 36차 전체 점검) 옛 세션의 리스너
                                                            _fallbackToMMS(_audioFbUrl);   // ★ (2026-11-01 01:04, 35차 전체 점검) 지금 고른 음성·위치로 대체
                                                        }, { once: true });
                                                    } catch(_iosSwErr) {
                                                        _fallbackToMMS(_audioFbUrl);   // ★ (2026-11-01 01:04, 35차 전체 점검) 지금 고른 음성·위치로 대체
                                                    }
                                                }, { once: false });
                                            }
                                        }
                                    } else {
                                        // HLS 실패 시 MMS fallback (기존 동작)
                                        // ★ (2026-11-01 01:04, 35차 전체 점검) seek 가 빠져 0초부터 재생됐다 — 위 _audioFbUrl(audio·seek 포함)로
                                        player.src = _audioFbUrl;
                                        player.load();
                                        player.play().catch(() => {});
                                    }
                                } catch(e) {
                                    // 네트워크 실패 시 MMS fallback
                                    // ★ (2026-11-01 01:04, 35차 전체 점검) seek 가 빠져 0초부터 재생됐다 — 위 _audioFbUrl(audio·seek 포함)로
                                    player.src = _audioFbUrl;
                                    player.load();
                                    player.play().catch(() => {});
                                }
                            })();
                        });
                        }
                    }
                }
                
                // ★ Quality 셀렉터 (v5.8.1c) — 트랜스코딩 영상에서 항상 표시
                //   audio 변경과 동일 패턴 — HLS 정리 + 새 URL로 재시작 + manifest_parsed 후 자동 재생
                {
                    const qWrap = document.getElementById('share-quality-wrap');
                    const qSel = document.getElementById('share-quality-select');
                    if (qWrap && qSel) {
                        // ★ Quality 프리셋 (v5.8.1c — 펜닐님 요청 PC/모바일 공통 7단계)
                        const _qPresets = ['original', '1080p', '720p', '480p', '360p', '240p', '144p'];
                        const _qLabels = {
                            'original': '<?= __('quality_original', '원본') ?>',
                            '1080p': '1080p',
                            '720p':  '720p',
                            '480p':  '480p',
                            '360p':  '360p',
                            '240p':  '240p',
                            '144p':  '144p',
                        };
                        // 현재 quality 파악 (data-hls-url 우선)
                        const _qCurUrl = player.dataset.hlsUrl || '';
                        let _qCur = (() => {
                            try {
                                const m = _qCurUrl.match(/[?&]quality=([^&]+)/);
                                return m ? decodeURIComponent(m[1]) : 'original';
                            } catch(e) { return 'original'; }
                        })();
                        if (!_qPresets.includes(_qCur)) _qCur = 'original';
                        
                        // option 빌드
                        qSel.innerHTML = _qPresets.map(q => {
                            const sel = (q === _qCur) ? ' selected' : '';
                            const label = (_qLabels[q] || q).replace(/[<>"']/g, c => ({'<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
                            return `<option value="${q}"${sel}>${label}</option>`;
                        }).join('');
                        
                        // wrap 표시 (initial opacity 풀고 visibility 룰 적용)
                        qWrap.style.display = '';
                        qWrap.style.opacity = '';
                        
                        // change 핸들러
                        let qReady = false;
                        setTimeout(() => { qReady = true; }, 1500);
                        
                        // ★ (2026-10-31 13:34, 34차 후속 개선) _fetchShareInfo 는 화질 변경·트랜스코딩 재시작 때마다 다시 불려 change 리스너가 누적됐다 → 처음 한 번만 붙인다.
                        if (!qSel._fsBound) { qSel._fsBound = true;
                        qSel.addEventListener('change', async () => {
                            if (!qReady) return;
                            qSel.blur();
                            
                            const newQuality = qSel.value;

                            // ★ 네이티브 재생 중(일반재생 선택 상태)에서 화질 변경 — 본체 CASE 2/3 로직 적용
                            if (player._shareNativeMode) {
                                if (newQuality === 'original') {
                                    // 원본 = 네이티브 유지 (이미 일반 재생 중) → 변화 없음
                                    return;
                                }
                                // 비-original → 트랜스코딩 모드로 전환 (재생방식 셀렉트/배지 동기화 후 아래 HLS 로직 진행)
                                player._shareNativeMode = false;
                                const _pbSel2 = document.getElementById('share-playback-mode');
                                if (_pbSel2) _pbSel2.value = 'transcode';
                                const _badge2 = document.querySelector('.stream-badge');
                                if (_badge2) { _badge2.className = 'stream-badge transcode'; _badge2.innerHTML = '⚡ <?= __('realtime_streaming', '실시간 스트리밍') ?>'; }   // ★ (2026-11-01 09:48, 38차 점검) realtime_converting(영어 'Converting in real time...' — 진행 중 표시용)을 재생 중 배지에 썼음 → 같은 상황의 일반재생 분기와 같은 realtime_streaming
                                // dataset.hlsUrl의 quality를 original로 리셋 → 아래에서 newQuality와 다르게 인식되어 전환 진행
                                player.dataset.hlsUrl = (player.dataset.hlsUrl || '').replace(/&quality=[^&]*/g, '');
                            }
                            const curUrl = player.dataset.hlsUrl || '';
                            const curQuality = (() => {
                                const m = curUrl.match(/[?&]quality=([^&]+)/);
                                return m ? decodeURIComponent(m[1]) : 'original';
                            })();
                            if (newQuality === curQuality) return;
                            
                            // ★ 절대 원본 시점 계산 (v5.8.1c — 누적 오프셋 보정)
                            //   트랜스코딩은 항상 stream0.ts = 새 세션 시작 시점이므로
                            //   currentTime은 상대시간임 → offset 더해서 절대시점 확보
                            const relativeTime = player.currentTime || 0;
                            const seekOffset = player._qualitySeekOffset || 0;
                            const absoluteTime = relativeTime + seekOffset;
                            const wasPaused = player.paused;
                            
                            // console.log('[ShareQualityChange]', curQuality, '→', newQuality, 'at', absoluteTime.toFixed(1) + 's (abs)');
                            
                            // 기존 HLS 인스턴스 정리 (fragment loader 큐 제거)
                            if (_shareHlsInstance) {
                                try { _shareHlsInstance.destroy(); } catch(e) {}
                                _shareHlsInstance = null;
                            }
                            // 기존 HLS 서버 세션 stop
                            if (_shareHlsSession) {
                                const _qToken = <?= json_encode($token, JSON_HEX_TAG | JSON_HEX_AMP) ?>;
                                const _qStopUrl = 'share.php?t=' + encodeURIComponent(_qToken) + '&download=1&stream=1&hls=1&hls_action=stop&session=' + _shareHlsSession;
                                try {
                                    if (navigator.sendBeacon) navigator.sendBeacon(_qStopUrl);
                                    else fetch(_qStopUrl, { keepalive: true }).catch(() => {});
                                } catch(e) {}
                                _shareHlsSession = null;
                            }
                            // SW retry 플래그 리셋
                            window._shareHlsSwRetried = false;
                            // ★ (2026-11-01 01:50, 36차 전체 점검) 세션 회차를 올려 이전 세션이 <video> 에 남긴 아이폰 오류 리스너를 무력화
                            player._fsIosHlsGen = (player._fsIosHlsGen || 0) + 1;
                            const _qGen = player._fsIosHlsGen;   // ★ (2026-11-01 17:19, 40차 점검) 이 변경의 회차 — 시작 응답 전에 다시 바꾸면(화질·음성·일반재생 전환) 아래에서 받은 세션을 끄고 끝냄
                            
                            // 새 hlsUrl 빌드 (quality + 절대시점 seek)
                            let _newHlsUrl = curUrl
                                .replace(/&quality=[^&]*/g, '')
                                .replace(/&seek=[^&]*/g, '');
                            if (newQuality !== 'original') {
                                _newHlsUrl += '&quality=' + encodeURIComponent(newQuality);
                            }
                            if (absoluteTime > 0) {
                                _newHlsUrl += '&seek=' + absoluteTime.toFixed(2);
                            }
                            // dataset 갱신 — 이후 audio 변경/재시도가 새 URL 사용
                            player.dataset.hlsUrl = _newHlsUrl;
                            // ★ 절대 원본 시점 저장 — 다음 변경 시 누적 보정용
                            player._qualitySeekOffset = absoluteTime;
                            
                            // 비디오 정리
                            try { player.pause(); } catch(e) {}
                            if (player.srcObject) player.srcObject = null;   // ★ (2026-11-01 09:47, 38차 점검) MMS 대체(ManagedMediaSource)는 srcObject 로 붙는데, 명세상 srcObject 가 src 보다 먼저라 새 소스가 무시됐음 → 먼저 비움
                            player.removeAttribute('src');
                            try { player.load(); } catch(e) {}
                            
                            // 새 HLS 세션 시작
                            try {
                                const _qRes = await fetch(_newHlsUrl);
                                const _qData = await _qRes.json();
                                if (!_qData.success || !_qData.playlist) {
                                    console.error('[ShareQualityChange] start failed:', _qData);
                                    return;
                                }
                                // ★ (2026-11-01 17:19, 40차 점검) 응답 전에 다시 바꿨으면 옛 세션 — 회차 비교 없이 붙여, 두 hls.js 가 같은 영상에 붙고 먼저 온 세션은 stop 이 안 가 변환이 계속 돌았음
                                if ((player._fsIosHlsGen || 0) !== _qGen) { if (_qData.session && _qData.session !== _shareHlsSession) { try { const _sx = 'share.php?t=' + encodeURIComponent(<?= json_encode($token, JSON_HEX_TAG | JSON_HEX_AMP) ?>) + '&download=1&stream=1&hls=1&hls_action=stop&session=' + encodeURIComponent(_qData.session); if (navigator.sendBeacon) navigator.sendBeacon(_sx); else fetch(_sx, { keepalive: true }).catch(() => {}); } catch (_e) {} } return; }
                                _shareHlsSession = _qData.session;
                                
                                if (typeof Hls !== 'undefined' && Hls.isSupported()) {
                                    const _qHls = new Hls({
                                        manifestLoadingMaxRetry: 4,
                                        manifestLoadingRetryDelay: 1000,
                                        fragLoadingMaxRetry: 6,
                                        fragLoadingRetryDelay: 500
                                    });
                                    _qHls.loadSource(_qData.playlist);
                                    _qHls.attachMedia(player);
                                    _qHls.on(Hls.Events.MANIFEST_PARSED, () => {
                                        // 서버에서 seek=N 적용 → 새 stream0.ts = 사용자가 본 시점
                                        // 따라서 currentTime=0 그대로 두고 wasPaused 아니면 자동 재생
                                        if (!wasPaused) {
                                            setTimeout(() => {
                                                player.play().catch(e => console.warn('[ShareQualityChange] play failed:', e?.message));
                                            }, 100);
                                        }
                                        // ★ 인코더 정보 배지 + 멀티오디오 처리 (일반재생→화질변경 시 누락되던 것)
                                        //   _fetchShareInfo는 같은 트랜스코딩 분기에 정의됨 → 호출 가능
                                        try { if (typeof _fetchShareInfo === 'function') _fetchShareInfo(); } catch(e) {}
                                    });
                                    _qHls.on(Hls.Events.ERROR, (event, data) => {
                                        if (!data.fatal) return;
                                        // console.warn('[ShareQualityChange] HLS error:', data.details);
                                        _qHls.destroy();
                                        _shareHlsInstance = null;
                                    });
                                    _shareHlsInstance = _qHls;
                                } else if (player.canPlayType('application/vnd.apple.mpegurl')) {
                                    // iOS native HLS
                                    player.src = _qData.playlist;
                                    if (!wasPaused) {
                                        player.addEventListener('loadedmetadata', () => {
                                            setTimeout(() => player.play().catch(() => {}), 100);
                                        }, { once: true });
                                    }
                                }
                            } catch(e) {
                                console.error('[ShareQualityChange] error:', e);
                            }
                        });
                        }
                    }

                    // ★ 재생방식 셀렉트 (1단계): 트랜스코딩 영상 → '일반재생'(네이티브) 전환
                    //   loaded는 이미 true(트랜스코딩 시작됨)라 네이티브 play 시 startTranscode 재호출 안 됨.
                    //   '트랜스코딩' 재선택은 페이지 새로고침으로 원복(2단계에서 매끄럽게 개선 예정).
                    {
                        const _pbModeSel = document.getElementById('share-playback-mode');
                        // ★ (2026-10-31 13:34, 34차 후속 개선) _fetchShareInfo 재호출마다 리스너가 쌓여 '일반재생' 선택 시 destroy·load·play 가 여러 번 돌았다 → 한 번만 붙인다.
                        if (_pbModeSel && !_pbModeSel._fsBound) {
                            _pbModeSel._fsBound = true;
                            let _pbReady = false;
                            setTimeout(() => { _pbReady = true; }, 1500);
                            _pbModeSel.addEventListener('change', () => {
                                if (!_pbReady) return;
                                _pbModeSel.blur();
                                const _mode = _pbModeSel.value;
                                if (_mode === 'transcode') {
                                    // 트랜스코딩 재선택 → 새로고침으로 처음부터 트랜스코딩 재생 복귀.
                                    //   ★ 의도적 설계(펜닐님 결정): 이어서 재생(seek 유지)으로 개선 안 함.
                                    //   트랜스코딩은 5MB HLS 세그먼트 방식이라 처음부터 시작이 구조에 맞고,
                                    //   seek 지점부터 변환 세션 맞추는 건 복잡·불안정. reload가 깔끔·안정적.
                                    // ★ (2026-11-04 01:37, 54차 점검) reload 대신 같은 주소(# 뒤는 뺌 — 남기면 문서 안 이동만 됨)로 GET 이동 — 비밀번호로 들어온 페이지(POST 응답)에선 reload 가 비밀번호를 다시 POST(크롬·사파리는 '양식 다시 제출' 창)했음(재현)
                                    try { location.replace(location.href.split('#')[0]); } catch(e) {}
                                    return;
                                }
                                // === '일반재생'(네이티브) 전환 ===
                                const _natUrl = (player.dataset.transcodeUrl || '').replace('&transcode=1', '');
                                if (!_natUrl) return;
                                const _wasPaused = player.paused;
                                // HLS 인스턴스 정리
                                if (_shareHlsInstance) { try { _shareHlsInstance.destroy(); } catch(e) {} _shareHlsInstance = null; }
                                // HLS 서버 세션 stop
                                if (_shareHlsSession) {
                                    const _tok = <?= json_encode($token, JSON_HEX_TAG | JSON_HEX_AMP) ?>;
                                    const _stop = 'share.php?t=' + encodeURIComponent(_tok) + '&download=1&stream=1&hls=1&hls_action=stop&session=' + _shareHlsSession;
                                    try { if (navigator.sendBeacon) navigator.sendBeacon(_stop); else fetch(_stop, { keepalive: true }).catch(() => {}); } catch(e) {}
                                    _shareHlsSession = null;
                                }
                                window._shareHlsSwRetried = false;
                                // ★ (2026-11-01 01:50, 36차 전체 점검) 일반재생 전환 — 트랜스코딩 세션이 <video> 에 남긴 아이폰 오류 리스너가 원본 재생 오류 때 SW 재시작·MMS 대체를 하지 않게 회차를 올린다
                                player._fsIosHlsGen = (player._fsIosHlsGen || 0) + 1;
                                // ★ (2026-10-08) 원본은 처음(0초)부터 실제 시각이므로 스트리밍 위치 보정값을 0 으로(재검토에서 발견) — 화질 CASE 3(아래)과 같게.
                                //   안 지우면 자막(공유는 늘 보정값을 더함)·아이폰 전체화면 자막·이어 보기 위치 저장·이후 화질 변경이 옛 보정값만큼 어긋났다.
                                player._qualitySeekOffset = 0;
                                // 네이티브 src 설정 (source 자식 제거 후)
                                player._switchingToTranscode = false;
                                try { player.pause(); } catch(e) {}
                                if (player.srcObject) player.srcObject = null;   // ★ (2026-11-01 09:47, 38차 점검) MMS 대체(ManagedMediaSource)는 srcObject 로 붙는데, 명세상 srcObject 가 src 보다 먼저라 새 소스가 무시됐음 → 먼저 비움
                                player.removeAttribute('src');
                                while (player.firstChild) player.removeChild(player.firstChild);
                                player.src = _natUrl;
                                try { player.load(); } catch(e) {}
                                if (!_wasPaused) { setTimeout(() => { player.play().catch(() => {}); }, 100); }
                                // ★ 네이티브 모드 플래그 — 화질 변경 핸들러가 '네이티브 중'임을 알도록(2단계)
                                player._shareNativeMode = true;
                                // 배지 → 일반 재생 (코덱/해상도/용량 — 원본 네이티브 배지와 동일 형식)
                                const _badge = document.getElementById('stream-badge');
                                if (_badge) {
                                    _badge.className = 'stream-badge native';
                                    _badge.innerHTML = <?= json_encode('▶ ' . __('native_playback', '일반 재생') . ($videoCodec ? ' (' . htmlspecialchars(strtoupper($videoCodec)) . ($videoResolution ? ' ' . htmlspecialchars($videoResolution) : '') . ($fileSize > 0 ? ' ' . htmlspecialchars(formatFileSize($fileSize)) : '') . ')' : ''), JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?>;
                                }
                            });
                        }
                    }
                }
                
                // duration 표시
                if (info.duration && info.duration > 0) {
                    const realDur = info.duration;
                    player._knownDuration = realDur;   // ★ (2026-09-23) 새 껍데기가 실제 길이로 진행바를 그리도록 읽기용으로 둔다
                    const fmt = (sec) => {
                        const h = Math.floor(sec/3600), m = Math.floor((sec%3600)/60), s = Math.floor(sec%60);
                        return h > 0 ? `${h}:${m.toString().padStart(2,'0')}:${s.toString().padStart(2,'0')}` : `${m}:${s.toString().padStart(2,'0')}`;
                    };
                    const durText = fmt(realDur);
                    const playerWrap = document.getElementById('player-wrap');
                    // ★ (2026-10-31 13:34, 34차 후속 개선) 재호출마다 길이 div·timeupdate 리스너가 하나씩 더 붙어 겹쳐 그려졌다 → 이미 있으면 그 div 를 다시 쓰고 리스너는 처음 한 번만.
                    const _oldDurEl = playerWrap ? playerWrap.querySelector('.transcode-duration') : null;
                    const durEl = _oldDurEl || document.createElement('div');
                    durEl._fsDurText = durText;
                    durEl.className = 'transcode-duration';
                    durEl.textContent = `${_oldDurEl ? fmt(player.currentTime) : '0:00'} / ${durText}`;
                    if (playerWrap && !_oldDurEl) {
                        playerWrap.style.position = 'relative';
                        playerWrap.appendChild(durEl);
                    }
                    if (!player._fsDurBound) {
                        player._fsDurBound = true;
                        player.addEventListener('timeupdate', () => {
                            durEl.textContent = `${fmt(player.currentTime)} / ${durEl._fsDurText}`;
                        });
                    }
                }
            } catch(e) { console.error('share info error:', e); }
        }
        <?php endif; ?>
        <?php if (empty($needsTranscode) && $isVideo): ?>
            // ★ (2026-09-30) 일반재생 빠른 시작 — 서버가 조건을 맞춘 영상만 data-direct-url 이 있다(<source> 없이 와서 원본을 미리 받지 않음).
            //   hls.js(또는 사파리 내장 HLS)로 전체 조각 목록(VOD)을 재생 — 시각 보정 0 이라 스킨·구간 반복·탐색은 일반재생처럼 그대로.
            //   시작 전 실패·첫 화면 준비 1.5초 뒤에도 영상 크기 0(못 푸는 영상) → 종전 일반재생(원본 주소)으로 조용히 복귀(탐색기와 같은 규칙).
            //   트랜스코딩 전환(화질 변경 CASE 2 · 일반재생 실패 전환)이 시작되면 거기서 player._directHls 를 정리하고 player._directOff 로 복귀를 막는다.
            (function _shareFastNative() {
                const base = player.dataset.directUrl;
                if (!base) return;
                const nativeSrc = player.dataset.nativeSrc || '';
                const isHevc = player.dataset.directCodec === 'hevc';
                const audioCount = parseInt(player.dataset.audioCount, 10) || 0;
                let fell = false, gen = 0;
                const toNative = (why) => {
                    if (fell || player._directOff) return;
                    if (player.dataset.qualityTranscoding || window._shareNativeHls || window._shareNativeHlsSession) return;
                    fell = true; player._directOn = false;
                    try { console.warn('[ShareFastNative] 빠른 시작 중단:', why); } catch (e) {}
                    if (player._directHls) { try { player._directHls.destroy(); } catch (e) {} player._directHls = null; }
                    // ★ (2026-09-30) HEVC 는 종전 일반재생도 못 풀 가능성이 커 트랜스코딩으로(일반재생 실패 전환과 같은 함수)
                    if (isHevc && typeof window._shareTriggerTranscode === 'function') { player._nativeBad = true; window._shareTriggerTranscode(); return; }   // ★ (2026-10-22) _nativeBad: 화질 CASE 3 설명
                    if (!nativeSrc) return;
                    // ★ (2026-10-08) 보던 위치(이어 보기로 옮긴 위치 포함)를 일반 재생에서도 이어서 — 탐색기의 _vpPending 과 같은 역할.
                    //   종전엔 원본을 새로 넣으면 0초부터 시작했다(이어 보기는 이미 '사용함'으로 표시돼 다시 적용되지 않음).
                    const _resumeAt = Number(player.currentTime) || 0;
                    try { if (typeof window._shareVpReseek === 'function') window._shareVpReseek(_resumeAt); } catch (e) {}
                    player.removeAttribute('src');
                    player.querySelectorAll('source').forEach((x) => x.remove());
                    const so = document.createElement('source'); so.src = nativeSrc; so.type = 'video/mp4'; player.appendChild(so);
                    try { player.load(); } catch (e) {}
                };
                // a: 음성 번호(서버 a=), start: 시작 위치(초), play: 이어서 재생 — 음성 전환 때 다시 부른다. 회차(gen)로 이전 시도의 처리를 막는다.
                const attach = (a, start, play) => {
                    const my = ++gen;
                    let started = false, recover = 0;
                    if (player._directHls) { try { player._directHls.destroy(); } catch (e) {} player._directHls = null; }
                    player._dsAudio = a; player._directOn = true;
                    const url = base + '&a=' + a;
                    const checkDims = () => setTimeout(() => {
                        if (my !== gen || fell || player._directOff) return;
                        if (player.videoWidth > 0 || player.videoHeight > 0) return;
                        toNative('no_video');
                    }, 1500);
                    const afterReady = () => {
                        if (play) { try { const pr = player.play(); if (pr && pr.catch) pr.catch(() => {}); } catch (e) {} }
                        if (audioCount >= 2 && typeof window._shareFsvsPrefetch === 'function') { try { window._shareFsvsPrefetch(); } catch (e) {} }
                    };
                    if (typeof Hls !== 'undefined' && Hls.isSupported()) {
                        // ★ (2026-10-09) 지난 구간 유지 10 → PC 90초 · 휴대폰(터치) 30초 — 탐색기 원본 스트리밍과 같게(← 로 조금만 돌아가도 조각을 다시 받던 문제)
                        const _dsBack = (window.matchMedia && matchMedia('(pointer: coarse)').matches) ? 30 : 90;
                        const hls = new Hls({ enableWorker: true, lowLatencyMode: false, maxBufferLength: 30, maxMaxBufferLength: 120, backBufferLength: _dsBack, startPosition: start || 0 });
                        player._directHls = hls;
                        // 복귀는 hls.js 오류 알림 처리가 끝난 다음 순간에(알림 안에서 destroy 하면 hls.js 내부 'reading trigger' 오류) — toNative 는 한 번만 실행
                        const later = (why) => setTimeout(() => { if (my === gen) toNative(why); }, 0);
                        hls.on(Hls.Events.ERROR, (ev, d) => {
                            if (!d || !d.fatal || my !== gen || fell || player._directOff || player._directHls !== hls) return;
                            if (!started) { later(d.details || 'error'); return; }
                            if (++recover > 3) { later('fatal:' + (d.details || '')); return; }
                            if (d.type === Hls.ErrorTypes.NETWORK_ERROR) { try { hls.startLoad(); } catch (e) { later('restart'); } }
                            else if (d.type === Hls.ErrorTypes.MEDIA_ERROR) { try { hls.recoverMediaError(); } catch (e) { later('recover'); } }
                            else later(d.details || 'fatal');
                        });
                        player.addEventListener('loadedmetadata', () => { if (my !== gen) return; started = true; afterReady(); }, { once: true });
                        player.addEventListener('loadeddata', () => { if (my === gen) checkDims(); }, { once: true });
                        // ★ (2026-10-01) 아이폰(ManagedMediaSource): 버퍼가 차 받기를 멈춘(endstreaming → pauseBuffering) 뒤 받아 둔 범위 밖으로 옮기면
                        //   다시 받으라는 신호가 오지 않아 멈췄다(탐색기 펜닐 로그 11:33). 범위 밖 이동·버퍼 바닥 멈춤 때 지금 위치부터 다시 받게 한다(탐색기와 같음).
                        const resumeIfNeeded = (ev) => {
                            const why = (ev && ev.type === 'seeking') ? 'seek' : 'waiting';
                            if (my !== gen || player._directHls !== hls || fell || !started) return;
                            const tt = player.currentTime || 0, b = player.buffered;
                            for (let i = 0; i < b.length; i++) if (tt >= b.start(i) - 0.3 && tt < b.end(i) - 0.5) return;
                            // hls.js 가 실제로 멈춘(STOPPED) 때만 — 받는 중에 부르면 받던 조각을 취소·처음부터 받는다(탐색기와 같음)
                            const sc = hls.streamController;
                            if (!sc) return;
                            // ★ (2026-10-01) 뒤로 이동 — hls.js 는 앞으로 갈 때만 받는 중인 조각을 취소해, 뒤로 가면 앞쪽 조각을 끝까지 받은 뒤에야
                            //   새 위치를 요청했다(탐색기와 같은 처리 — 설명은 app.js). 이동(seek)일 때만.
                            if (why === 'seek' && sc.state === 'FRAG_LOADING') {
                                const f = sc.fragCurrent, tol = (hls.config && hls.config.maxFragLookUpTolerance) || 0.25;
                                if (f && f.loader && isFinite(f.start) && tt < f.start - tol) { try { f.abortRequests(); sc.resetLoadingState(); } catch (e) {} }
                                return;
                            }
                            if (sc.state !== 'STOPPED') return;
                            try { hls.resumeBuffering(); } catch (e) {}
                        };
                        if (player._dsResumeFn) { player.removeEventListener('seeking', player._dsResumeFn); player.removeEventListener('waiting', player._dsResumeFn); }
                        player._dsResumeFn = resumeIfNeeded;
                        player.addEventListener('seeking', resumeIfNeeded);
                        player.addEventListener('waiting', resumeIfNeeded);
                        hls.loadSource(url);
                        hls.attachMedia(player);
                    } else if (player.canPlayType('application/vnd.apple.mpegurl')) {
                        // 사파리 내장 HLS — 시작 전 오류는 여기서 받아(아래 '일반재생 실패 → 트랜스코딩' 처리까지 가지 않게)
                        const onErr = (e) => { if (my !== gen || started || fell) return; try { e.stopImmediatePropagation(); } catch (x) {} toNative('native_hls'); };
                        player.addEventListener('error', onErr);
                        player.addEventListener('loadedmetadata', () => { if (my !== gen) return; started = true; player.removeEventListener('error', onErr); if (start > 0) { try { player.currentTime = start; } catch (e) {} } afterReady(); }, { once: true });
                        player.addEventListener('loadeddata', () => { if (my === gen) checkDims(); }, { once: true });
                        player.src = url;
                    } else {
                        toNative('no_hls');
                    }
                };
                // 음성 전환(스킨 ⚙ 음성) — 보던 위치·재생 상태 그대로 그 음성으로 다시 붙인다
                window._shareDirectSwitch = (i) => {
                    if (fell || !player._directOn || player._directOff) return;
                    attach(i, player.currentTime || 0, !player.paused);
                };
                attach(0, 0, false);
            })();
        // === 네이티브 재생 영상도 Quality 셀렉터 활성화 (v5.8.1c) ===
        // - 'original' 선택 시: 네이티브 재생 유지 (가장 빠름)
        // - 비-original 선택 시: 트랜스코딩 모드 전환 + 해당 quality 적용
        (function _shareNativeQualitySetup() {
            const qWrap = document.getElementById('share-quality-wrap');
            const qSel = document.getElementById('share-quality-select');
            if (!qWrap || !qSel) return;
            
            const _qPresets = ['original', '1080p', '720p', '480p', '360p', '240p', '144p'];
            const _qLabels = {
                'original': '<?= __('quality_original', '원본') ?>',
                '1080p': '1080p', '720p': '720p', '480p': '480p',
                '360p': '360p', '240p': '240p', '144p': '144p',
            };
            
            // 옵션 빌드
            qSel.innerHTML = _qPresets.map(q => {
                const sel = (q === 'original') ? ' selected' : '';
                const label = (_qLabels[q] || q).replace(/[<>"']/g, c => ({'<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
                return `<option value="${q}"${sel}>${label}</option>`;
            }).join('');
            
            // wrap 표시
            qWrap.style.display = '';
            qWrap.style.opacity = '';
            
            let qReady = false;
            setTimeout(() => { qReady = true; }, 1500);
            
            qSel.addEventListener('change', async () => {
                if (!qReady) return;
                qSel.blur();
                
                const newQuality = qSel.value;
                
                // 현재 트랜스코딩 모드인지 확인 (data-transcode-base 또는 _shareNativeHls 존재)
                const isTranscoding = !!(window._shareNativeHls || window._shareNativeHlsSession || player.dataset.qualityTranscoding);
                
                // CASE 1: original 유지 + 네이티브 모드 → 변화 없음
                if (newQuality === 'original' && !isTranscoding) {
                    return;
                }
                const _nqGen = player._fsNatQSeq = (player._fsNatQSeq || 0) + 1;   // ★ (2026-11-01 17:19, 40차 점검) 이 화질 변경의 회차 — 시작 응답 전에 다시 바꾸면 아래 CASE 2·4 에서 받은 세션을 끄고 끝냄
                
                // ★ 절대 원본 시점 계산 (v5.8.1c — 누적 오프셋 보정)
                //   트랜스코딩 모드는 stream0.ts = 새 세션 시작 시점이라 currentTime이 상대시간임
                //   절대시점 = currentTime + _qualitySeekOffset (네이티브 모드에선 offset=0)
                const relativeTime = player.currentTime || 0;
                const seekOffset = player._qualitySeekOffset || 0;
                const absoluteTime = isTranscoding ? (relativeTime + seekOffset) : relativeTime;
                const wasPaused = player.paused;
                
                // CASE 2: 네이티브 → 트랜스코딩 (비-original 선택)
                if (newQuality !== 'original' && !isTranscoding) {
                    // ★ (2026-10-08) 실제 길이를 기억(탐색기 _startTranscode 와 같게) — 트랜스코딩(HLS)은 브라우저가 아는 길이가 변환된 만큼이라
                    //   진행바 전체 길이가 계속 늘고 이어 보기 위치가 잘못 저장됐다. 원본을 재생하던 지금의 길이가 실제 길이.
                    if (!(Number(player._knownDuration) > 0)) { const _d0 = Number(player.duration); if (isFinite(_d0) && _d0 > 0) player._knownDuration = _d0; }
                    // ★ (2026-09-30) 일반재생 빠른 시작 중이면 그 hls 를 먼저 정리(아래에서 트랜스코딩 HLS 를 새로 붙임) — 복귀도 막음
                    if (player._directHls) { try { player._directHls.destroy(); } catch (e) {} player._directHls = null; } player._directOff = true; player._directOn = false;
                    
                    // 배지 갱신
                    const badge = document.querySelector('.stream-badge');
                    if (badge) {
                        badge.className = 'stream-badge transcode';
                        badge.textContent = '⚡ <?= __('realtime_streaming', '실시간 스트리밍') ?>';
                    }
                    // ★ (2026-09-30) 재생방식 셀렉트도 '트랜스코딩'으로 맞춘다 — 종전엔 배지만 바꿔 ⚙ 에 '일반재생'이 선택된 채 트랜스코딩(HLS)으로
                    //   재생됐다(펜닐 제보). autoTranscode 표시는 여기서 '일반재생'을 다시 고르면 새로고침으로 돌아가게 하는 데 쓴다(아래 셀렉트 처리).
                    { const _pbS = document.getElementById('share-playback-mode'); if (_pbS) { _pbS.value = 'transcode'; _pbS.dataset.autoTranscode = '1'; } }
                    
                    // 상태 표시
                    const status = document.getElementById('transcode-status');
                    if (status) status.classList.add('active');
                    const controls = document.getElementById('player-controls');
                    if (controls) controls.style.display = '';
                    
                    // 네이티브 source 제거
                    try { player.pause(); } catch(e) {}
                    player.querySelectorAll('source').forEach(s => s.remove());
                    player.removeAttribute('src');
                    try { player.load(); } catch(e) {}
                    
                    // hlsUrl 빌드 (data-hls-url + quality + seek)
                    let _newHlsUrl = player.dataset.hlsUrl || '';
                    _newHlsUrl = _newHlsUrl.replace(/&quality=[^&]*/g, '').replace(/&seek=[^&]*/g, '');
                    if (newQuality !== 'original') _newHlsUrl += '&quality=' + encodeURIComponent(newQuality);
                    if (absoluteTime > 0) _newHlsUrl += '&seek=' + absoluteTime.toFixed(2);
                    player.dataset.hlsUrl = _newHlsUrl;
                    player.dataset.qualityTranscoding = '1';
                    player._qualitySeekOffset = absoluteTime;
                    
                    // HLS 시작
                    try {
                        const _qRes = await fetch(_newHlsUrl);
                        const _qData = await _qRes.json();
                        if (!_qData.success || !_qData.playlist) {
                            console.error('[ShareQualityChange] start failed:', _qData);
                            if (status) status.classList.remove('active');
                            return;
                        }
                        // ★ (2026-11-01 17:19, 40차 점검) 응답 전에 다시 바꿨으면 옛 세션 — 끄고 끝냄(두 hls.js 가 붙고 변환이 남던 것)
                        if (player._fsNatQSeq !== _nqGen) { if (_qData.session && _qData.session !== window._shareNativeHlsSession) { try { const _sx = 'share.php?t=' + encodeURIComponent(<?= json_encode($token, JSON_HEX_TAG | JSON_HEX_AMP) ?>) + '&download=1&stream=1&hls=1&hls_action=stop&session=' + encodeURIComponent(_qData.session); if (navigator.sendBeacon) navigator.sendBeacon(_sx); else fetch(_sx, { keepalive: true }).catch(() => {}); } catch (_e) {} } return; }
                        window._shareNativeHlsSession = _qData.session;
                        
                        if (typeof Hls !== 'undefined' && Hls.isSupported()) {
                            const hls = new Hls({ maxBufferLength: 30, maxMaxBufferLength: 60, startLevel: -1 });
                            hls.loadSource(_qData.playlist);
                            hls.attachMedia(player);
                            hls.on(Hls.Events.MANIFEST_PARSED, () => {
                                if (status) status.classList.remove('active');
                                if (!wasPaused) {
                                    setTimeout(() => player.play().catch(() => {}), 100);
                                }
                                // ★ 인코더 정보 배지 업데이트 (⚡ HLS 스트리밍 HW:Intel) — 트랜스코딩 분기와 동일 형식
                                (async () => {
                                    try {
                                        const _tu = player.dataset.transcodeUrl;
                                        if (!_tu) return;
                                        const _ir = await fetch(_tu + '&info=1');
                                        const _info = await _ir.json();
                                        const _b = document.querySelector('.stream-badge');
                                        if (_b && _info.encoder) {
                                            const _names = {'h264_nvenc':'NVIDIA','h264_qsv':'Intel','h264_amf':'AMD','libx264':'CPU','libx264 (CPU)':'CPU'};
                                            const _isHw = !_info.encoder.includes('libx264');
                                            const _name = _names[_info.encoder] || _info.encoder;
                                            _b.innerHTML = '⚡ HLS <?= __('streaming', '스트리밍') ?> <span class="encoder-info">' + (_isHw ? 'HW' : 'SW') + ' : ' + _name + '</span>';
                                        }
                                    } catch(e) {}
                                })();
                            });
                            hls.on(Hls.Events.ERROR, (ev, data) => {
                                if (data.fatal) { try { hls.destroy(); } catch(e) {} }
                            });
                            window._shareNativeHls = hls;
                        } else if (player.canPlayType('application/vnd.apple.mpegurl')) {
                            player.src = _qData.playlist;
                            try { player.load(); } catch(e) {}
                            if (!wasPaused) {
                                player.addEventListener('loadedmetadata', () => {
                                    setTimeout(() => player.play().catch(() => {}), 100);
                                }, { once: true });
                            }
                        }
                    } catch(e) {
                        console.error('[ShareQualityChange] error:', e);
                        if (status) status.classList.remove('active');
                    }
                    return;
                }
                
                // CASE 3: 트랜스코딩 → 네이티브 (original 선택)
                // ★ (2026-10-22) 이 브라우저가 원본을 제대로 못 트는 영상(코덱 문제로 트랜스코딩 — player._nativeBad)은 원본 파일로 돌아가지 않고
                //   아래 CASE 4 로 원본 화질 트랜스코딩. 종전엔 480p 등으로 바꿨다가 '원본' 을 고르면 못 푸는 원본으로 돌아가 멈추고 무음이었다(재검토 시험).
                if (newQuality === 'original' && isTranscoding && !player._nativeBad) {
                    // console.log('[ShareQualityChange] transcode → native at', absoluteTime.toFixed(1) + 's');
                    
                    // 기존 HLS 정리
                    if (window._shareNativeHls) {
                        try { window._shareNativeHls.destroy(); } catch(e) {}
                        window._shareNativeHls = null;
                    }
                    if (window._shareNativeHlsSession) {
                        const _qToken = <?= json_encode($token, JSON_HEX_TAG | JSON_HEX_AMP) ?>;
                        const _qStopUrl = 'share.php?t=' + encodeURIComponent(_qToken) + '&download=1&stream=1&hls=1&hls_action=stop&session=' + window._shareNativeHlsSession;
                        try {
                            if (navigator.sendBeacon) navigator.sendBeacon(_qStopUrl);
                            else fetch(_qStopUrl, { keepalive: true }).catch(() => {});
                        } catch(e) {}
                        window._shareNativeHlsSession = null;
                    }
                    
                    delete player.dataset.qualityTranscoding;
                    player._qualitySeekOffset = 0;
                    
                    // 네이티브 src 복원
                    try { player.pause(); } catch(e) {}
                    player.removeAttribute('src');
                    try { player.load(); } catch(e) {}
                    
                    // ★ (2026-10-22) JS 문자열이라 json_encode(위 _qToken 등과 같은 방식) — 종전 htmlspecialchars 는 & 를 &amp; 로 바꿔
                    //   'share.php?t=…&amp;download=1&amp;stream=1' 이 그대로 주소가 됐고, 서버는 영상 대신 공유 페이지(HTML)를 돌려줘 화질을 바꿨다가
                    //   '원본' 으로 돌아오면 0초에서 멈추고 화면·소리가 없었다(재검토 시험 — v5.8.9 이전부터). <script> 안은 HTML 엔티티가 풀리지 않는다.
                    const _origUrl = <?= json_encode($streamUrl, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>;
                    const src = document.createElement('source');
                    src.src = _origUrl;
                    src.type = 'video/mp4';
                    player.appendChild(src);
                    try { player.load(); } catch(e) {}
                    
                    // 배지 복원
                    const badge = document.querySelector('.stream-badge');
                    if (badge) {
                        badge.className = 'stream-badge native';
                        badge.textContent = '▶ <?= __('native_playback', '일반 재생') ?>';
                    }
                    // ★ (2026-09-30) 재생방식 셀렉트도 '일반재생'으로 되돌리고 자동 전환 표시를 지운다(탐색기 CASE 3 과 같게) — CASE 2 에서 '트랜스코딩'으로
                    //   맞추게 한 뒤(같은 날) 여기서 되돌리지 않아, 화질을 바꿨다가 '원본'으로 돌아와 일반재생인데 ⚙ 에 '트랜스코딩'이 남았다(재검토에서 발견).
                    { const _pbR = document.getElementById('share-playback-mode'); if (_pbR) { _pbR.value = 'native'; delete _pbR.dataset.autoTranscode; } }
                    
                    // 시점 복원 + 자동 재생
                    player.addEventListener('loadedmetadata', () => {
                        if (absoluteTime > 0) {
                            try { player.currentTime = absoluteTime; } catch(e) {}
                        }
                        if (!wasPaused) {
                            setTimeout(() => player.play().catch(() => {}), 100);
                        }
                    }, { once: true });
                    return;
                }
                
                // CASE 4: 트랜스코딩 → 다른 quality 트랜스코딩
                // console.log('[ShareQualityChange] transcode → transcode (' + newQuality + ') at', absoluteTime.toFixed(1) + 's');
                
                // 기존 HLS 정리
                if (window._shareNativeHls) {
                    try { window._shareNativeHls.destroy(); } catch(e) {}
                    window._shareNativeHls = null;
                }
                if (window._shareNativeHlsSession) {
                    const _qToken = <?= json_encode($token, JSON_HEX_TAG | JSON_HEX_AMP) ?>;
                    const _qStopUrl = 'share.php?t=' + encodeURIComponent(_qToken) + '&download=1&stream=1&hls=1&hls_action=stop&session=' + window._shareNativeHlsSession;
                    try {
                        if (navigator.sendBeacon) navigator.sendBeacon(_qStopUrl);
                        else fetch(_qStopUrl, { keepalive: true }).catch(() => {});
                    } catch(e) {}
                    window._shareNativeHlsSession = null;
                }
                
                // 새 hlsUrl
                let _newHlsUrl2 = player.dataset.hlsUrl || '';
                _newHlsUrl2 = _newHlsUrl2.replace(/&quality=[^&]*/g, '').replace(/&seek=[^&]*/g, '');
                if (newQuality !== 'original') _newHlsUrl2 += '&quality=' + encodeURIComponent(newQuality);
                if (absoluteTime > 0) _newHlsUrl2 += '&seek=' + absoluteTime.toFixed(2);
                player.dataset.hlsUrl = _newHlsUrl2;
                player._qualitySeekOffset = absoluteTime;
                
                try { player.pause(); } catch(e) {}
                player.removeAttribute('src');
                try { player.load(); } catch(e) {}
                
                try {
                    const _qRes2 = await fetch(_newHlsUrl2);
                    const _qData2 = await _qRes2.json();
                    if (!_qData2.success || !_qData2.playlist) return;
                    if (player._fsNatQSeq !== _nqGen) { if (_qData2.session && _qData2.session !== window._shareNativeHlsSession) { try { const _sx = 'share.php?t=' + encodeURIComponent(<?= json_encode($token, JSON_HEX_TAG | JSON_HEX_AMP) ?>) + '&download=1&stream=1&hls=1&hls_action=stop&session=' + encodeURIComponent(_qData2.session); if (navigator.sendBeacon) navigator.sendBeacon(_sx); else fetch(_sx, { keepalive: true }).catch(() => {}); } catch (_e) {} } return; }   // ★ (2026-11-01 17:19, 40차 점검) 응답 전에 다시 바꿨으면 옛 세션 — 끄고 끝냄
                    window._shareNativeHlsSession = _qData2.session;
                    
                    if (typeof Hls !== 'undefined' && Hls.isSupported()) {
                        const hls2 = new Hls({ maxBufferLength: 30, maxMaxBufferLength: 60, startLevel: -1 });
                        hls2.loadSource(_qData2.playlist);
                        hls2.attachMedia(player);
                        hls2.on(Hls.Events.MANIFEST_PARSED, () => {
                            if (!wasPaused) setTimeout(() => player.play().catch(() => {}), 100);
                        });
                        hls2.on(Hls.Events.ERROR, (ev, data) => {
                            if (data.fatal) { try { hls2.destroy(); } catch(e) {} }
                        });
                        window._shareNativeHls = hls2;
                    } else if (player.canPlayType('application/vnd.apple.mpegurl')) {
                        player.src = _qData2.playlist;
                        if (!wasPaused) {
                            player.addEventListener('loadedmetadata', () => {
                                setTimeout(() => player.play().catch(() => {}), 100);
                            }, { once: true });
                        }
                    }
                } catch(e) {
                    console.error('[ShareQualityChange] transcode→transcode error:', e);
                }
            });

            // ★ 재생방식 셀렉트 (네이티브 분기 — PC/모바일): '트랜스코딩' 선택 시 force_transcode로 새로고침
            //   기존 CASE 2(화질 전환)를 건드리지 않고, 트랜스코딩 분기를 재사용(reload 방식).
            //   5MB HLS 세그먼트라 처음부터 재생이 구조에 맞음(트랜스코딩 분기와 일관).
            {
                const _pbModeNat = document.getElementById('share-playback-mode');
                if (_pbModeNat) {
                    let _pbNatReady = false;
                    setTimeout(() => { _pbNatReady = true; }, 1500);
                    _pbModeNat.addEventListener('change', () => {
                        if (!_pbNatReady) return;
                        _pbModeNat.blur();
                        if (_pbModeNat.value === 'transcode') {
                            try {
                                const _u = new URL(window.location.href);
                                _u.searchParams.set('force_transcode', '1');
                                window.location.href = _u.toString();
                            } catch(e) {
                                // URL API 실패 시 단순 추가
                                const _sep = window.location.href.indexOf('?') === -1 ? '?' : '&';
                                window.location.href = window.location.href + _sep + 'force_transcode=1';
                            }
                        }
                        // 'native'는 이미 네이티브 재생 중이므로 무동작 — ★ (2026-09-30) 단, 화질 변경·일반재생 실패로 페이지 안에서 트랜스코딩으로
                        //   넘어온 경우(autoTranscode)는 새로고침해 일반재생으로 돌아간다(이 영상은 서버가 일반재생으로 정한 것). '트랜스코딩' 선택과 같은 새로고침 방식.
                        else if (_pbModeNat.value === 'native' && _pbModeNat.dataset.autoTranscode === '1') {
                            try { const _u2 = new URL(window.location.href); _u2.searchParams.delete('force_transcode'); window.location.href = _u2.toString(); }
                            catch (e) { window.location.reload(); }
                        }
                    });
                }
            }
        })();
        
        // === 네이티브 재생 실패 → 트랜스코딩 자동 전환 ===
        (function() {
            let _nativeFallbackDone = false;
            const _triggerTranscodeFallback = () => {
                if (_nativeFallbackDone) return;
                _nativeFallbackDone = true;
                // ★ (2026-10-08) 실제 길이를 알고 있으면 기억(위 CASE 2 와 같은 이유 — 원본이 영상 정보까지 읽은 경우)
                if (!(Number(player._knownDuration) > 0)) { const _d0 = Number(player.duration); if (isFinite(_d0) && _d0 > 0) player._knownDuration = _d0; }
                // ★ (2026-09-30) 일반재생 빠른 시작 중이면 그 hls 를 정리하고 빠른 시작의 복귀를 막는다(두 복귀가 겹치지 않게)
                if (player._directHls) { try { player._directHls.destroy(); } catch (e) {} player._directHls = null; } player._directOff = true; player._directOn = false;
                // ★ 이 경로는 startTranscode()를 타지 않는다. 네이티브로 시작해 A-B 버튼이
                //   렌더된 상태이므로 여기서도 꺼줘야 변환·HLS에서 구간 반복이 남지 않는다.
                try { if (typeof window._shareAbHide === 'function') window._shareAbHide(); } catch (e) {}
                try { if (typeof window._shareVpTc === 'function') window._shareVpTc(true); } catch (e) {}   // ★ (2026-10-04) 이어 보기 — 일반 재생 실패로 넘어올 때도 그 위치부터
                const hlsUrl = player.dataset.hlsUrl;
                const transcodeUrl = player.dataset.transcodeUrl;
                if (!hlsUrl && !transcodeUrl) return;
                
                // 배지 업데이트
                const badge = document.querySelector('.stream-badge');
                if (badge) { badge.className = 'stream-badge transcode'; badge.textContent = '⚡ <?= __('realtime_streaming', '실시간 스트리밍') ?>'; }
                // ★ (2026-09-30) 재생방식 셀렉트도 '트랜스코딩'으로 맞춘다 — 종전엔 배지만 바꿔 ⚙ 에 '일반재생'이 선택된 채 트랜스코딩(HLS)으로
                //   재생됐다(펜닐 제보). autoTranscode 표시는 여기서 '일반재생'을 다시 고르면 새로고침으로 돌아가게 하는 데 쓴다(아래 셀렉트 처리).
                { const _pbS = document.getElementById('share-playback-mode'); if (_pbS) { _pbS.value = 'transcode'; _pbS.dataset.autoTranscode = '1'; } }
                
                // 상태 표시
                const status = document.getElementById('transcode-status');
                if (status) status.classList.add('active');
                const controls = document.getElementById('player-controls');
                if (controls) controls.style.display = '';
                
                // 비디오 소스 제거
                player.pause();
                player.removeAttribute('src');
                player.querySelectorAll('source').forEach(s => s.remove());
                
                // HLS 시도
                const _startFallbackTranscode = async () => {
                    try {
                        const startRes = await fetch(hlsUrl);
                        const ct = startRes.headers.get('content-type') || '';
                        if (!ct.includes('json')) throw new Error('non-JSON');
                        const startData = await startRes.json();
                        if (startData.success && startData.playlist) {
                            if (status) status.classList.remove('active');
                            if (typeof Hls !== 'undefined' && Hls.isSupported()) {
                                const hls = new Hls({ maxBufferLength: 30, maxMaxBufferLength: 60, startLevel: -1 });
                                hls.loadSource(startData.playlist);
                                hls.attachMedia(player);
                                hls.on(Hls.Events.MANIFEST_PARSED, () => {
                                    if (status) status.classList.remove('active');
                                    player.play().catch(() => {});
                                });
                                hls.on(Hls.Events.ERROR, (ev, data) => {
                                    if (data.fatal) { hls.destroy(); _fallbackMMS(); }
                                });
                                window._shareNativeHls = hls;
                                window._shareNativeHlsSession = startData.session;
                                return;
                            }
                            if (player.canPlayType('application/vnd.apple.mpegurl')) {
                                player.src = startData.playlist;
                                player.load();
                                player.play().catch(() => {});
                                window._shareNativeHlsSession = startData.session;
                                return;
                            }
                        }
                    } catch(e) {}
                    _fallbackMMS();
                };
                
                const _fallbackMMS = async () => {
                    // HLS 세션 정리 (시도했다가 실패한 경우)
                    if (window._shareNativeHlsSession) {
                        const tk = <?= json_encode($token, JSON_HEX_TAG | JSON_HEX_AMP) ?>;
                        fetch('share.php?t=' + encodeURIComponent(tk) + '&download=1&stream=1&hls=1&hls_action=stop&session=' + window._shareNativeHlsSession, { keepalive: true }).catch(() => {});
                        window._shareNativeHlsSession = null;
                    }
                    try {
                        if (status) status.classList.add('active');
                        player.src = transcodeUrl;
                        player.load();
                        player.addEventListener('canplay', () => { if (status) status.classList.remove('active'); }, { once: true });
                        player.play().catch(() => {});
                    } catch(e) {
                        if (status) { status.innerHTML = '❌ <?= __('share_transcode_failed', '동영상 변환에 실패했습니다.') ?>'; status.classList.add('active'); }
                    }
                };
                
                _startFallbackTranscode();
                
                // 자막 재적용
                <?php if (!empty($autoSubtitles)): ?>
                setTimeout(() => {
                    // ★ (2026-11-04 01:37, 54차 점검) 아래 '서버에서 찾은 자막 자동 로드'가 넣은 window._shareAutoSubs 를 같이 씀 — 종전엔 같은 자막 내용을 여기에 한 번 더 찍어 페이지가 자막 크기의 2배였음(재현)
                    const autoSubs = window._shareAutoSubs || [];
                    if (autoSubs.length > 0) {
                        const _reSub = (_shareSubList && _shareSubList[_shareSubIdx]) || autoSubs[0];   // ★ (2026-10-08) ⚙ 에서 고른 자막을 그대로
                        subCues = parseSubtitle(_reSub.content, _reSub.ext);
                        if (subCues.length > 0) _updateTrackElement();
                    }
                }, 1000);
                <?php endif; ?>
            };
            window._shareTriggerTranscode = _triggerTranscodeFallback;   // ★ (2026-09-30) 일반재생 빠른 시작(HEVC)이 못 풀면 여기로

            // ★ (2026-10-22) 일반 재생인데 코덱을 못 풀어 '영상 없이 소리만'·'영상만(소리 없음)'일 때도 트랜스코딩으로 — 탐색기와 같은 규칙.
            //   종전엔 오류(error)가 날 때만 넘겨, 오류 없이 영상이나 소리만 빠지는 경우(AV1 을 못 푸는 기기의 AV1, 크롬의 AC-3·DTS 음성 등)는
            //   '일반 재생' 그대로 검은 화면·무음으로 남았다(재검토 시험에서 확인). 빠른 시작(서버가 조각으로 보냄·음성은 AAC 로 바꿔 보냄) 중엔 그쪽 확인이 맡는다.
            (function _shareCodecNet() {
                const vcodec = (player.dataset.vcodec || '').toLowerCase();
                const acodec = (player.dataset.acodec || '').toLowerCase();
                const busy = () => _nativeFallbackDone || player._directOn || !!player.dataset.qualityTranscoding || !!window._shareNativeHls || !!window._shareNativeHlsSession;
                // 넘긴 뒤 ⚙ 재생방식 셀렉트를 내린다 — 이 브라우저는 이 영상을 일반 재생으로 제대로 못 트므로 '일반재생'을 고르면 새로고침 뒤 다시
                //   트랜스코딩으로 넘어갈 뿐이었다(재검토). 탐색기가 코덱 미지원이면 셀렉트를 두지 않는 것, 서버가 일반 재생 불가($canPlayNative 거짓)면
                //   셀렉트를 그리지 않는 것과 같게 요소를 지운다(이 셀렉트를 쓰는 곳은 모두 없을 때를 거른다). 실제로 넘어간 때만(_nativeFallbackDone).
                const go = () => {
                    player._nativeBad = true;   // 화질 '원본' 이 원본 파일로 돌아가지 않게(화질 CASE 3 설명)
                    _triggerTranscodeFallback();
                    if (_nativeFallbackDone) { const s = document.getElementById('share-playback-mode'); if (s) s.remove(); }
                };
                // ① 음성 코덱을 미리 묻기 — 못 풀어도 오류 없이 소리만 빠지는 코덱만(탐색기 App._acodecUnsupported 와 같은 목록·설명).
                //   빠른 시작이 붙는 영상(data-direct-url)은 서버가 음성을 AAC 로 바꾸므로 묻지 않는다.
                const acMap = { ac3: 'ac-3', eac3: 'ec-3', dts: 'dtsc', alac: 'alac', truehd: 'mlpa' };
                let acBad = false;
                if (acMap[acodec] && !player.dataset.directUrl) {
                    try { acBad = document.createElement('video').canPlayType('audio/mp4; codecs="' + acMap[acodec] + '"') === ''; } catch (e) {}
                }
                if (acBad) {
                    // 페이지 스크립트가 다 정의된 뒤에 넘긴다(오류 전환이 쓰는 함수들이 아래에서 정의됨)
                    setTimeout(() => { if (!busy()) { try { console.warn('[ShareCodecNet] 음성 코덱 미지원 → 트랜스코딩:', acodec); } catch (e) {} go(); } }, 0);
                    return;
                }
                // ② 영상 없이 소리만 — 서버가 영상 코덱을 알려 준(영상 트랙이 있는) 파일인데 영상 정보에 화면 크기가 없으면.
                //   영상 정보 직후 0 이어도 1.5초 뒤 다시 본다(그사이 풀리면 그대로). 소리만 있는 파일(영상 코덱 없음)은 해당 없음.
                //   이 스크립트보다 영상 정보가 먼저 준비될 수 있어(이어 보기 모듈 설명 — 실측 118ms) 이미 준비돼 있으면 바로 한 번 본다.
                if (vcodec) {
                    let vTimer = null;
                    const vCheck = () => {
                        if (busy() || player.videoWidth > 0 || player.videoHeight > 0) return;
                        clearTimeout(vTimer);
                        vTimer = setTimeout(() => {
                            if (busy() || player.videoWidth > 0 || player.videoHeight > 0) return;
                            if (!(player.readyState >= 1)) return;   // 그사이 소스가 바뀌는 중
                            try { console.warn('[ShareCodecNet] 영상 못 품(화면 0x0) → 트랜스코딩:', vcodec); } catch (e) {}
                            go();
                        }, 1500);
                    };
                    player.addEventListener('loadedmetadata', vCheck);
                    if (player.readyState >= 1) vCheck();
                }
                // ③ 재생 중 음성을 하나도 못 풀면(위 목록 밖 코덱) — 크롬·엣지(webkitAudioDecodedByteCount)만. 탐색기 App._bindAudioDecodeNet 과 같은 조건:
                //   이탈 없이 2.5초 실제 재생 뒤 한 번, 흔히 풀리는 코덱(AAC·MP3·MP2·Opus·FLAC·Vorbis·PCM)·음성 없는 파일은 보지 않음.
                const good = ['aac', 'mp3', 'mp2', 'opus', 'flac', 'vorbis'];
                if (acodec && good.indexOf(acodec) < 0 && acodec.indexOf('pcm_') !== 0) {
                    let acc = 0, last = null, done = false;
                    const reset = () => { last = null; };
                    const onTime = () => {
                        if (done) return;
                        if (busy()) { acc = 0; last = null; return; }
                        if (player.paused || player.seeking) { last = null; return; }
                        const t = player.currentTime;
                        if (last !== null && t > last && t - last < 1) acc += t - last;
                        last = t;
                        if (acc < 2.5) return;
                        done = true;
                        player.removeEventListener('timeupdate', onTime); player.removeEventListener('seeking', reset);
                        if (typeof player.webkitAudioDecodedByteCount !== 'number' || player.webkitAudioDecodedByteCount > 0) return;
                        try { console.warn('[ShareCodecNet] 음성을 못 품(무음) → 트랜스코딩:', acodec); } catch (e) {}
                        // 보던 위치부터 이어서 — 이어 보기(_shareVpTc)가 변환 시작 위치를 넣는 것과 같은 방식(seek= · _qualitySeekOffset).
                        //   이미 위치가 들어 있으면(이어 보기·화질 변경) 그대로 둔다. _shareVpTc 는 seek= 가 있으면 손대지 않는다.
                        const at = Number(player.currentTime) || 0;
                        if (at >= 1 && !/[?&]seek=/.test(player.dataset.hlsUrl || '') && !((player._qualitySeekOffset || 0) > 0)) {
                            const add = (u) => (u ? String(u) + '&seek=' + at.toFixed(2) : u);
                            if (player.dataset.hlsUrl) player.dataset.hlsUrl = add(player.dataset.hlsUrl);
                            if (player.dataset.transcodeUrl) player.dataset.transcodeUrl = add(player.dataset.transcodeUrl);
                            player._qualitySeekOffset = at;
                        }
                        go();
                    };
                    player.addEventListener('timeupdate', onTime);
                    player.addEventListener('seeking', reset);
                }
            })();
            
            // 네이티브 비디오 에러 시 전환
            // ★ (2026-11-01 01:05, 35차 전체 점검) 화질 변경(CASE 2)으로 이미 트랜스코딩 HLS 중인데도 이 대체가 돌아 세션이 하나 더 생기고
            //   옛 세션은 stop 없이 덮어써졌다(CASE 2 는 _nativeFallbackDone 을 세우지 않음). _shareCodecNet 의 busy() 와 같은 기준으로 거른다.
            const _shareTcBusy = () => !!player.dataset.qualityTranscoding || !!window._shareNativeHls || !!window._shareNativeHlsSession;
            player.addEventListener('error', (e) => {
                if (_nativeFallbackDone || _shareTcBusy()) return;   // ★ (2026-11-01 01:05, 35차 전체 점검) 트랜스코딩 중이면 넘기지 않음
                const err = player.error;
                // MEDIA_ERR_SRC_NOT_SUPPORTED(4) 또는 MEDIA_ERR_DECODE(3)
                if (err && (err.code === 4 || err.code === 3)) {
                    player._nativeBad = true;   // ★ (2026-10-22) 코덱 문제 — 화질 '원본' 이 원본 파일로 돌아가지 않게(화질 CASE 3 설명)
                    _triggerTranscodeFallback();
                }
            });
            
            // 10초 내 재생 시작 안 되면 전환 (네트워크 스톨 등)
            let _playStarted = false;
            player.addEventListener('playing', () => { _playStarted = true; });
            player.addEventListener('play', () => {
                if (_nativeFallbackDone) return;
                setTimeout(() => {
                    if (!_playStarted && !_nativeFallbackDone && !_shareTcBusy() && player.readyState < 3) {   // ★ (2026-11-01 01:05, 35차 전체 점검) 트랜스코딩 중이면 넘기지 않음
                        _triggerTranscodeFallback();
                    }
                }, 10000);
            });
            
            // 네이티브 전환 HLS 세션 정리
            const _cleanupNativeHls = () => {
                if (window._shareNativeHls) { try { window._shareNativeHls.destroy(); } catch(e) {} window._shareNativeHls = null; }
                if (window._shareNativeHlsSession) {
                    const tk = <?= json_encode($token, JSON_HEX_TAG | JSON_HEX_AMP) ?>;
                    const stopUrl = 'share.php?t=' + encodeURIComponent(tk) + '&download=1&stream=1&hls=1&hls_action=stop&session=' + window._shareNativeHlsSession;
                    navigator.sendBeacon(stopUrl, new FormData());
                    window._shareNativeHlsSession = null;
                }
            };
            window.addEventListener('beforeunload', _cleanupNativeHls);
            window.addEventListener('pagehide', _cleanupNativeHls);
        })();
        <?php endif; ?>
        const wrap = document.getElementById('player-wrap');
        if (wrap) {
            player.addEventListener('playing', () => wrap.classList.add('playing'));
            player.addEventListener('pause', () => { wrap.classList.remove('playing'); wrap.classList.remove('show-controls'); });
            player.addEventListener('ended', () => { wrap.classList.remove('playing'); wrap.classList.remove('show-controls'); });
            
            // 모바일: 터치 시 컨트롤 표시/숨김 토글 (3초 후 자동 숨김)
            if ('ontouchstart' in window || navigator.maxTouchPoints > 0) {
                // ★ (2026-10-01) 숨겨진 가운데 버튼(재생·±5초)은 첫 탭에 '보이기만' — 탐색기 App._bindFirstTapGuard 와 같은 처리(설명은 그쪽).
                //   닿는 순간 숨겨진 상태였는지 아래 기존 터치 처리보다 먼저(캡처) 기억 → 그 탭의 touchend·click 이 가운데 버튼이면 버튼까지 보내지 않고 보이기만.
                (function (w) {
                    let hiddenAtStart = false, startAt = 0, hideTimer = null, markAt = -1e9;
                    // 숨김 판단은 사용자가 실제로 본 상태(가운데 버튼의 계산된 투명도) — 넓은 터치 화면은 :hover 로 보일 수 있다(탐색기와 같음)
                    const mark = () => {
                        const ov = w.querySelector('.video-play-overlay');
                        hiddenAtStart = w.classList.contains('playing') && (!ov || +getComputedStyle(ov).opacity < 0.1);
                    };
                    // ★ (2026-10-21 밤) 손가락이 닿는 첫 신호(pointerdown 캡처)에서 판단 — 가운데 버튼을 스킨 조작 줄과 한 몸으로 묶으면서 같은 탭에서 스킨이 먼저 깨어나
                    //   가운데 버튼이 보이게 되므로(탐색기 App._bindFirstTapGuard 설명과 같음). pointer 신호가 없는 브라우저는 종전처럼 touchstart 에서.
                    w.addEventListener('pointerdown', () => { mark(); markAt = performance.now(); }, { capture: true, passive: true });
                    w.addEventListener('touchstart', () => {
                        if (performance.now() - markAt > 400) mark();
                        startAt = Date.now();
                    }, { capture: true, passive: true });
                    const guard = (e) => {
                        if (!hiddenAtStart || Date.now() - startAt > 1000) return;
                        const b = (e.target && e.target.closest) ? e.target.closest('.video-play-overlay') : null;
                        if (!b || !w.contains(b)) return;
                        e.stopPropagation();
                        if (e.cancelable) e.preventDefault();
                        if (e.type === 'click') hiddenAtStart = false;
                        if (!w.classList.contains('show-controls')) {
                            w.classList.add('show-controls');
                            clearTimeout(hideTimer);
                            const shownAt = Date.now();
                            // ★ (2026-10-21 밤) 스킨이 켜져 있으면 스킨 숨김 상태를 따름(아래 fsvs-idlechange) — 탐색기와 같음
                            if (!w.classList.contains('fsvs-on')) hideTimer = setTimeout(() => { if (startAt <= shownAt) w.classList.remove('show-controls'); }, 3000);   // 그 사이 다른 터치가 있었으면 기존 처리에 맡김
                        }
                    };
                    w.addEventListener('touchend', guard, true);
                    w.addEventListener('click', guard, true);
                })(wrap);
                let _shareControlsTimer = null;
                const _shareShowLater = () => {
                    if (_shareControlsTimer) clearTimeout(_shareControlsTimer);
                    // ★ (2026-10-21 밤) 스킨이 켜져 있으면 자기 3초 대신 스킨 숨김 상태를 따름(아래 fsvs-idlechange) — 조작 줄과 같은 순간 숨김(탐색기와 같음)
                    if (wrap.classList.contains('fsvs-on')) { _shareControlsTimer = null; return; }
                    _shareControlsTimer = setTimeout(() => {
                        wrap.classList.remove('show-controls');
                        _shareControlsTimer = null;
                    }, 3000);
                };
                // ★ (2026-10-21) 탐색기(app.js App._bindShowControlsTouch)와 같게 — 영상·영상 틀의 빈 곳(검은 여백)을 탭하면 보이기/숨기기, 조작부(가운데·±5초 버튼,
                //   화질 선택, 자막 조절, 조작 줄·메뉴 등)를 누르면 보이는 중이면 그대로 두고 3초를 다시 센다(펜닐 승인).
                //   [종전] 틀 어디를 탭해도 보이기/숨기기라, 가운데 버튼이 보이는 중에 ⚙·조작 줄을 탭하면 가운데 버튼이 꺼졌다(재검토 실측). 2026-10-13 의
                //   '보이는 중 ±5/재생 버튼은 숨기지 않고 3초만 다시' 는 아래 keep 이 조작부 전체로 넓혀 그대로 포함. 자막 글자는 pointer-events:none 이라 영상으로 감.
                //   숨겨진 가운데 버튼의 첫 탭은 위 첫 탭 처리가 '보이기만'(그 touchend 는 위에서 막혀 keep 까지 안 옴 — 그 처리의 3초가 맡음).
                const _shareIsSurface = (t) => !!(t && t.closest) && (t === wrap || !!t.closest('video'));
                // ★ (2026-10-21 밤) 스킨이 켜져 있으면 가운데 버튼·배지(show-controls)를 스킨 조작 줄과 한 몸으로 — 보이는 동안(재생 중) 보이고 숨으면 같이 숨음.
                //   영상 탭 판단은 손가락이 닿는 순간 보였는지(pointerdown 캡처). 탐색기 App._bindShowControlsTouch 와 같은 규칙·같은 이유(재검토 실측). 스킨이 없으면 종전.
                const _shareSynced = () => wrap.classList.contains('fsvs-on');
                const _shareVisibleNow = () => wrap.classList.contains('show-controls') && !(_shareSynced() && wrap.classList.contains('fsvs-idle'));
                let _shareVisAtStart = false, _shareVisAt = -1e9;
                wrap.addEventListener('pointerdown', () => { _shareVisAtStart = _shareVisibleNow(); _shareVisAt = performance.now(); }, { capture: true, passive: true });
                wrap.addEventListener('touchstart', (e) => {
                    if (performance.now() - _shareVisAt > 400) _shareVisAtStart = _shareVisibleNow();
                    if (wrap.classList.contains('playing') && _shareIsSurface(e.target)) {
                        if (_shareSynced()) {
                            if (_shareControlsTimer) { clearTimeout(_shareControlsTimer); _shareControlsTimer = null; }
                            if (_shareVisAtStart) { wrap.classList.remove('show-controls'); try { wrap.dispatchEvent(new CustomEvent('fsvs-hidenow', { detail: { evt: e } })); } catch (x) {} }
                            else wrap.classList.add('show-controls');
                            return;
                        }
                        wrap.classList.toggle('show-controls');
                        if (wrap.classList.contains('show-controls')) _shareShowLater();
                        else if (_shareControlsTimer) { clearTimeout(_shareControlsTimer); _shareControlsTimer = null; }
                    }
                }, { passive: true });
                wrap.addEventListener('fsvs-idlechange', (ev) => {
                    if (!ev.detail) return;
                    if (_shareControlsTimer) { clearTimeout(_shareControlsTimer); _shareControlsTimer = null; }
                    if (ev.detail.idle) wrap.classList.remove('show-controls');
                    else if (wrap.classList.contains('playing')) wrap.classList.add('show-controls');
                });
                // 다시 재생될 때 조작 줄이 보이는 중이면 가운데·배지도 함께(공유의 playing 표시는 'playing' 신호에서 붙음)
                wrap.addEventListener('playing', () => { setTimeout(() => { if (_shareSynced() && !wrap.classList.contains('fsvs-idle') && wrap.classList.contains('playing')) wrap.classList.add('show-controls'); }, 0); }, true);
                // 캡처 단계 — ±5초 버튼 등은 touchend 를 stopPropagation 하므로(탐색기와 같은 이유)
                const _shareKeep = (e) => {
                    if (!wrap.classList.contains('playing') || !wrap.classList.contains('show-controls')) return;
                    if (_shareIsSurface(e.target)) return;
                    _shareShowLater();
                };
                wrap.addEventListener('touchend', _shareKeep, { capture: true, passive: true });
                wrap.addEventListener('touchcancel', _shareKeep, { capture: true, passive: true });
            }
            
            // 더블클릭으로 전체화면 (wrap 우선 - 오버레이 유지, iOS 폴백: 네이티브)
            player.addEventListener('dblclick', (e) => {
                e.preventDefault();
                if (document.fullscreenElement || document.webkitFullscreenElement) {
                    (document.exitFullscreen || document.webkitExitFullscreen).call(document);
                } else if (wrap.requestFullscreen || wrap.webkitRequestFullscreen) {
                    (wrap.requestFullscreen || wrap.webkitRequestFullscreen).call(wrap).catch(() => {});
                } else if (player.webkitEnterFullscreen) {
                    // iOS Safari (iPhone) 폴백 — cue 재주입 + mode='showing' 동기 설정 후 native 진입
                    if (window._shareEnsureCues) window._shareEnsureCues();
                    try {
                        for (let i = 0; i < player.textTracks.length; i++) {
                            player.textTracks[i].mode = 'showing';
                        }
                        player.querySelectorAll('track').forEach(t => { if (t.track) t.track.mode = 'showing'; });
                    } catch(e2) {}
                    if (player.paused) player.play().catch(() => {});
                    player.webkitEnterFullscreen();
                }
            });
            // 전체화면 시 마우스/터치 비활동 → 배지/오디오 숨김
            // ★ (2026-10-21) 키보드로 조작해도 다시 보이고, 멈춤·키보드(Tab)로 버튼을 고른 동안(window.__fsKbNav + :focus-visible — fs-video-skin.js 설명)은 숨기지 않음 — 탐색기(app.js 전체화면 처리)와 같은 수정
            //   (실측: 전체화면에서 →·m·스페이스를 누르면 조작 줄만 나오고 가운데 버튼·배지는 계속 숨음, 스페이스로 멈춰도 가운데 재생 버튼이 안 보임).
            //   멈추면 바로 보이고 다시 재생하면 2.5초 뒤 숨음, 제자리에서 누르기만 해도(pointerdown) 보임. 전체화면이 아닐 땐 종전처럼 아무 일도 안 함.
            let hideTimer = null;
            const isFsNow = () => !!(document.fullscreenElement || document.webkitFullscreenElement);
            const hideUI = () => {
                const v = wrap.querySelector('video');
                if (v && (v.paused || v.ended)) return;
                const ae = document.activeElement;
                if (window.__fsKbNav && ae && ae !== document.body && wrap.contains(ae) && ae.matches && ae.matches(':focus-visible')) return;
                wrap.classList.add('fs-idle');
            };
            // ★ (2026-10-21 밤) 스킨이 켜져 있으면 자기 2.5초 대신 스킨 숨김 상태(fsvs-idlechange)를 그대로 따름 — 조작 줄과 같은 순간(탐색기 App._fsIdleStart 와 같음).
            //   [종전 실측] 전체화면에서 재생바를 끌면 가운데·배지가 먼저 숨었다(끄는 동안 이 타이머가 안 늘어남). 스킨이 없으면 종전 타이머.
            const fsSynced = () => wrap.classList.contains('fsvs-on');
            const showUI = () => {
                clearTimeout(hideTimer);
                if (fsSynced()) { hideTimer = null; if (!wrap.classList.contains('fsvs-idle')) wrap.classList.remove('fs-idle'); return; }
                wrap.classList.remove('fs-idle'); hideTimer = setTimeout(hideUI, 2500);
            };
            wrap.addEventListener('fsvs-idlechange', (ev) => {
                if (!fsSynced() || !ev.detail) return;
                if (ev.detail.idle) { if (isFsNow()) wrap.classList.add('fs-idle'); }
                else wrap.classList.remove('fs-idle');
            });
            wrap.addEventListener('mousemove', () => {
                if (isFsNow()) showUI();
            });
            // 모바일: 전체화면에서 터치 시 UI 표시
            wrap.addEventListener('touchstart', () => {
                if (isFsNow()) showUI();
            }, { passive: true });
            wrap.addEventListener('pointerdown', () => { if (isFsNow()) showUI(); }, { passive: true });
            wrap.addEventListener('focusin', () => { if (isFsNow()) showUI(); });
            wrap.addEventListener('focusout', () => { if (isFsNow()) showUI(); });
            wrap.addEventListener('pause', () => { if (isFsNow()) { clearTimeout(hideTimer); wrap.classList.remove('fs-idle'); } }, true);
            wrap.addEventListener('play', () => { if (isFsNow()) showUI(); }, true);
            document.addEventListener('keydown', (e) => {
                if (!isFsNow() || e.ctrlKey || e.metaKey || e.key === 'Shift' || e.key === 'Control' || e.key === 'Alt' || e.key === 'Meta') return;
                showUI();
            }, true);
            document.addEventListener('fullscreenchange', () => {
                const isFull = !!(document.fullscreenElement || document.webkitFullscreenElement);
                if (isFull) {
                    player.style.maxHeight = '100vh';
                    player.style.height = '100vh';
                    if (!fsSynced()) hideTimer = setTimeout(hideUI, 2500);   // ★ (2026-10-21 밤) 스킨이 켜져 있으면 스킨 상태를 따름(위)
                } else {
                    player.style.maxHeight = '';
                    player.style.height = '';
                    wrap.classList.remove('fs-idle');
                    clearTimeout(hideTimer);
                }
            });
            // iOS Safari 네이티브 전체화면 이벤트
            player.addEventListener('webkitbeginfullscreen', () => {
                if (fsBtn) fsBtn.innerHTML = '⊠';
            });
            player.addEventListener('webkitendfullscreen', () => {
                if (fsBtn) fsBtn.innerHTML = '⛶';
            });
        }
        
        // === 배속 ===
        document.querySelectorAll('.ctrl-btn[data-speed]').forEach(btn => {
            btn.addEventListener('click', () => {
                player.playbackRate = parseFloat(btn.dataset.speed);
                document.querySelectorAll('.ctrl-btn[data-speed]').forEach(b => b.classList.remove('active'));
                btn.classList.add('active');
            });
        });

        // === 반복 재생 (v5.8.3d) ===
        //   player.loop 사용 — loop=true면 명세상 ended가 발생하지 않아 폴더 '자동 다음 재생'이 자연히 멈춘다
        //   (펜닐님 결정: 반복 ON이면 다음 영상으로 안 넘어가고, OFF면 기존대로 넘어감).
        //   브라우저 편차 대비로 폴더 ended 핸들러에도 동일 가드를 둔다.
        //   sessionStorage 'share_video_loop' (자동 다음 재생 토글과 같은 저장 범위), 기본 OFF.
        const _loopBtn = document.getElementById('btn-video-loop');
        if (_loopBtn) {
            let _loopOn = false;
            try { _loopOn = sessionStorage.getItem('share_video_loop') === '1'; } catch (e) {}
            const _applyLoop = () => {
                // ★ (2026-09-11) 영상 전체 반복 — 원래 동작으로 되돌림.
                //   자동 다음 재생은 🔁 이 켜져 있으면 무시한다(기존 결정 유지).
                player.loop = _loopOn;
                _loopBtn.classList.toggle('active', _loopOn);
                _loopBtn.classList.toggle('ctrl-on', _loopOn);
                _loopBtn.setAttribute('aria-pressed', _loopOn ? 'true' : 'false');
                // ★ on/off 를 한눈에 — 켜지면 아이콘 옆에 ON 배지를 붙인다.
                _loopBtn.innerHTML = _loopOn ? '🔁<span class="ctrl-badge">ON</span>' : '🔁';
                // ★ (2026-09-11) 음악 플레이어의 🔁 은 '전체/한 곡' 3단계라, 같은 아이콘이라도
                //   동영상 쪽은 **이 영상 하나만** 반복한다는 점을 툴팁에 분명히 적는다(펜닐 지적).
                _loopBtn.title = _loopOn
                    ? <?= json_encode(__('video_loop_one_on',  '이 영상만 반복: 켬 (끝나면 처음부터 · 다음 영상으로 안 넘어감)')) ?>
                    : <?= json_encode(__('video_loop_one_off', '이 영상만 반복: 끔')) ?>;
            };
            _applyLoop();
            _loopBtn.addEventListener('click', () => {
                _loopOn = !_loopOn;
                try { sessionStorage.setItem('share_video_loop', _loopOn ? '1' : '0'); } catch (e) {}
                _applyLoop();
            });
        }

        // === 구간 반복 A-B (v5.8.3d) ===
        //   음악 플레이어와 동일한 버튼 1개 3단계 순환(A 지정 → B 지정 → 해제).
        //   동영상은 진행바가 브라우저 기본 컨트롤이라 눈금 대신 시간 텍스트로 구간을 표시한다.
        //   실시간 변환·HLS는 되감기가 불안정해 비활성(초기엔 PHP가 아예 렌더 안 하고,
        //   재생 중 변환으로 넘어가면 startTranscode에서 숨긴다).
        const _abBtn = document.getElementById('btn-video-ab');
        const _abRange = document.getElementById('video-ab-range');
        if (_abBtn) {
            let _abA = null, _abB = null;
            const _abFmt = (sec) => {
                const h = Math.floor(sec / 3600), m = Math.floor((sec % 3600) / 60), x = Math.floor(sec % 60);
                return h > 0 ? h + ':' + String(m).padStart(2,'0') + ':' + String(x).padStart(2,'0')
                             : m + ':' + String(x).padStart(2,'0');
            };
            // ★ 한 번 변환/HLS로 넘어가면 되돌아오지 않으므로 비활성도 고정한다.
            //   (플래그가 없으면, 숨긴 뒤에 HLS가 유한한 duration을 보고하는 순간
            //    durationchange → _abUpdate에서 버튼이 다시 나타난다)
            let _abDisabled = false;
            const _abSeekable = () => !_abDisabled && isFinite(player.duration) && player.duration > 0;
            // 일시적 숨김: 아직 duration이 확정되지 않은 상태(preload="none"인 단일 영상은
            // 재생을 시작해야 길이가 잡힌다). 나중에 길이가 확정되면 다시 표시된다.
            const _abHideOnly = () => {
                _abA = null; _abB = null;
                _abBtn.style.display = 'none';
                if (_abRange) _abRange.style.display = 'none';
            };
            // 영구 비활성: 변환·HLS로 넘어간 경우. 되돌아오지 않으므로 다시 표시하지 않는다.
            window._shareAbHide = () => { _abDisabled = true; _abHideOnly(); };
            // 폴더 '자동 다음 재생' 핸들러가 구간 반복 중인지 확인하는 용도 (아래 ended 가드)
            window._shareAbActive = () => _abA !== null && _abB !== null;
            // ★ (2026-09-23) 새 껍데기가 진행바에 구간을 그리도록 현재 A·B 값을 읽기 전용으로 내준다(동작 변경 없음)
            window._shareAbState = () => ({ a: _abA, b: _abB });
            const _abUpdate = () => {
                if (!_abSeekable()) { _abHideOnly(); return; }
                _abBtn.style.display = '';
                const hasA = _abA !== null, hasB = _abB !== null;
                _abBtn.textContent = (hasA && !hasB) ? 'A' : 'A-B';
                // ★ (2026-09-11) on/off 를 한눈에 — A 만 찍힌 중간 상태와 구간 확정 상태를 나눠 표시.
                _abBtn.classList.toggle('active', hasA);
                _abBtn.classList.toggle('ctrl-on', hasA && hasB);
                _abBtn.setAttribute('aria-pressed', hasA ? 'true' : 'false');
                _abBtn.title = hasB ? <?= json_encode(__('video_ab', '구간 반복') . ' · ' . __('video_ab_clear', '눌러서 해제')) ?>
                             : hasA ? <?= json_encode(__('video_ab_set_b', '눌러서 B 지정')) ?>
                                    : <?= json_encode(__('video_ab_set_a', '구간 반복: 눌러서 A 지정')) ?>;
                if (_abRange) {
                    if (hasA && hasB) { _abRange.textContent = _abFmt(_abA) + ' ~ ' + _abFmt(_abB); _abRange.style.display = ''; }
                    else _abRange.style.display = 'none';
                }
            };
            _abBtn.addEventListener('click', () => {
                if (!_abSeekable()) return;
                const cur = player.currentTime || 0;
                if (_abA === null) _abA = cur;
                else if (_abB === null) {
                    // A보다 앞이거나 같은 자리를 누르면 잘못된 구간이 생기지 않게 A를 그 자리로 다시 찍는다
                    if (cur <= _abA + 0.3) _abA = cur; else _abB = cur;
                } else { _abA = null; _abB = null; }
                _abUpdate();
            });
            player.addEventListener('timeupdate', () => {
                if (_abB !== null && _abA !== null && player.currentTime >= _abB) player.currentTime = _abA;
            });
            // 구간이 영상 끝에 붙어 있으면 되돌림보다 ended가 먼저 올 수 있다
            player.addEventListener('ended', () => {
                if (_abB !== null && _abA !== null) {
                    player.currentTime = _abA;
                    player.play().catch(() => {});
                }
            });
            player.addEventListener('loadedmetadata', _abUpdate);
            player.addEventListener('durationchange', _abUpdate);
            _abUpdate();
        }
        
        // === 비디오 키보드 단축키 (메인 modal-preview 패턴 동일) ===
        // Space: 재생/일시정지, ←/→: 5초 이동 + 시킹 오버레이 시각 피드백
        // 페이지 로드 시 자동 작동 (포커스 불필요) — 메인은 모달 떠있을 때 자동 작동, 공유는 페이지 자체가 video 환경
        if (player.tagName === 'VIDEO') {
            // ★ 폴더 stream sub-file: 영상 종료 시 자동 다음 영상 페이지 이동
            <?php if ($pageSubFile !== null && $folderTrackNext !== null): ?>
            const _folderNextUrl = <?= json_encode($folderTrackNext) ?>;
            player.addEventListener('ended', () => {
                // ★ 반복 재생이 켜져 있으면 다음 영상으로 넘어가지 않는다 (v5.8.3d 펜닐님 결정).
                //   loop=true면 원래 ended가 안 오지만 브라우저 편차 대비 명시 가드.
                if (player.loop) return;
                // ★ 구간 반복 중이면 다음 영상으로 넘어가지 않는다 (B가 영상 끝에 붙어 있으면
                //   되돌림보다 ended가 먼저 와서, 되감기와 다음 페이지 이동이 동시에 일어난다)
                try { if (typeof window._shareAbActive === 'function' && window._shareAbActive()) return; } catch (e) {}
                // ★ 자동 다음 재생 토글 체크 (v5.8.1g) — OFF면 다음 페이지로 안 넘어감
                //   기본 ON (펜닐님 룰), sessionStorage 세션 한정
                try {
                    if ((sessionStorage.getItem('share_auto_next') ?? '1') !== '1') return;
                } catch(e) {}
                // 약간 딜레이 후 이동 (마지막 프레임 보고 자연스러운 전환)
                // ★ autoplay=1 추가 — 다음 페이지에서 자동 재생 트리거 (펜닐 v5.8.1e)
                //   사용자 "다음" 버튼 클릭은 autoplay 없음 (이 핸들러 통하지 않음)
                const _autoUrl = _folderNextUrl + (_folderNextUrl.indexOf('?') >= 0 ? '&' : '?') + 'autoplay=1';
                window._shareAutoNextPending = true;   // ★ (2026-11-12 16:42, 100차 RGR19-2) 이동 예약 표시 — 음성 바꾸기가 이걸 보고 새 변환을 열지 않음
                setTimeout(() => { location.href = _autoUrl; }, 1000);
            });
            window.addEventListener('pageshow', (ev) => { if (ev.persisted) window._shareAutoNextPending = false; });   // ★ (2026-11-12 16:43, 100차 RGR19-2) 뒤로 가기 캐시로 a 페이지가 되살아나면 예약 표시를 풀어 음성 바꾸기가 다시 되게 함
            <?php endif; ?>
            
            // ★ URL의 autoplay=1 파라미터 처리 (펜닐 v5.8.1e — 폴더 stream 자동 다음 트랙)
            //   자동 다음 트랙 이동으로 페이지 로드 시 video.play() 자동 호출
            //   사용자 인터랙션(이전 페이지에서 재생 중) 직후라 브라우저 autoplay 정책 통과
            try {
                const _qs = new URLSearchParams(window.location.search);
                if (_qs.get('autoplay') === '1') {
                    // ★ 트랜스코딩 영상은 startTranscode() 자동 호출 (네이티브와 분기)
                    //   네이티브: video.play() 직접 호출
                    //   트랜스코딩: 사용자 ▶ 오버레이 클릭 대신 startTranscode() 자동 시작
                    <?php if (!empty($needsTranscode)): ?>
                    // 트랜스코딩 모드 — startTranscode() 자동 시작 (overlay 클릭 시뮬레이션)
                    if (typeof startTranscode === 'function') {
                        setTimeout(() => { try { startTranscode(); } catch(e) {} }, 200);
                    }
                    <?php else: ?>
                    // 네이티브 모드 — video.play() 직접 호출
                    //   ★ 1회용 가드 (펜닐 v5.8.1e): 한 번 시도 후 _autoPlayDone=true → 사용자가 일시정지 후 setTimeout 재시도 차단
                    let _autoPlayDone = false;
                    const _tryAutoPlay = () => {
                        if (_autoPlayDone) return;  // 이미 시도했으면 더 이상 호출 안 함 (사용자 일시정지 보호)
                        _autoPlayDone = true;
                        const _p = player.play();
                        if (_p && typeof _p.catch === 'function') {
                            _p.catch(() => {
                                // 자동 재생 거부 — 1.5초 후 한 번 더 시도 (트랜스코딩/HLS 등 늦게 준비되는 케이스)
                                _autoPlayDone = false;  // 재시도 허용
                            });
                        }
                    };
                    if (player.readyState >= 2) {  // HAVE_CURRENT_DATA 이상
                        _tryAutoPlay();
                    } else {
                        player.addEventListener('loadedmetadata', _tryAutoPlay, { once: true });
                        // 안전망: 1.5초 후 재시도 (단, _autoPlayDone 가드로 사용자 일시정지 보호)
                        setTimeout(_tryAutoPlay, 1500);
                    }
                    <?php endif; ?>
                }
            } catch (e) { /* 무시 */ }
            
            // ★ (2026-10-09) 마지막으로 포인터(마우스·터치)로 누른 요소 기억 — 아래 키 처리에서 그 요소의 키보드 테두리를 막는 데 씀(음악과 같은 값, 한 번만 등록)
            if (!window._fapPtrTrack) { window._fapPtrTrack = true; document.addEventListener('pointerdown', (ev) => { try { window._fapPtrEl = (ev.target && ev.target.closest) ? ev.target.closest('button,a,[tabindex]') : null; } catch (x) {} }, true); document.addEventListener('keydown', (ev) => { if (ev.key === 'Tab') window._fapPtrEl = null; }, true); }
            const shareVideoKeyHandler = (e) => {
                // input/textarea 안에서는 무시 (자막 검색 등)
                if (e.target.tagName === 'INPUT' || e.target.tagName === 'TEXTAREA') return;
                if (e.target.isContentEditable) return;
                // ★ (2026-10-09) 마우스로 누른 플레이어 버튼(조작 줄·⚙ 칩 등)에 포커스가 남은 채 단축키를 누르면 그 버튼에 키보드 포커스 테두리(흰 실선)가 생겼다
                //   (음악과 같은 처리) — 마지막으로 포인터로 누른 요소면 포커스를 뺀다. Tab 으로 온 경우·Tab·Enter·조합 키 단독은 그대로.
                //   탐색기는 재생·이동 때 미리보기 창으로 포커스를 옮기는 기존 동작이라 해당 없음(확인).
                try {
                    const _ae = document.activeElement;
                    const _root = document.getElementById('player-wrap');
                    if (_ae && _ae !== document.body && _ae === window._fapPtrEl && _root && _root.contains(_ae) && !/^(INPUT|TEXTAREA|SELECT)$/.test(_ae.tagName)
                        && e.key !== 'Tab' && e.key !== 'Enter' && e.key !== 'Shift' && e.key !== 'Control' && e.key !== 'Alt' && e.key !== 'Meta'
                        && typeof _ae.blur === 'function') {
                        _ae.blur();
                    }
                } catch (x) {}
                // ★ (2026-11-01 09:49, 38차 점검) 방향키·Space 가 Alt/Ctrl/Cmd 조합을 가리지 않아 Alt+←·Cmd+←(뒤로 가기)가 5초 되감기로 먹히고 막혔음 → 조합 키는 브라우저 몫(M 키와 같은 규칙)
                if (e.altKey || e.ctrlKey || e.metaKey) return;

                // ←→: 5초 이동 + 시킹 오버레이 시각 피드백 (메인 패턴 동일)
                if (e.key === 'ArrowLeft' || e.key === 'ArrowRight') {
                    const seekAmount = e.key === 'ArrowLeft' ? -5 : 5;
                    // ★ (2026-10-12) 길이를 아직 모를 때(NaN) '|| 0' 이 상한 0 이 되어 처음으로 튀었다 — ±5초 버튼과 같게 길이가 유한할 때만 상한.
                    const _vdur = player.duration;
                    const _vtgt = player.currentTime + seekAmount;
                    player.currentTime = Math.max(0, (isFinite(_vdur) && _vdur > 0) ? Math.min(_vdur, _vtgt) : _vtgt);
                    
                    // 오버레이 피드백 표시 — ★ (2026-10-12) 유튜브처럼 누적·화살표 개수(fsSeekFeedback)
                    fsSeekFeedback(e.key === 'ArrowLeft', e);
                    e.preventDefault();
                    return;
                }
                
                // ★ (2026-10-05) ↑/↓: 음량 5퍼센트(유튜브처럼, 펜닐 요청) — 위쪽 가운데에 음량 표시(스킨). 음량 막대(입력칸)에 포커스가 있으면 위에서 이미
                //   무시돼 브라우저 기본(1퍼센트)이 맡고 스킨이 표시. 위로 올리면 음소거 풀림. 아이폰·아이패드는 브라우저가 음량 변경을 막아 건너뜀(음악과 같은 규칙).
                if (e.key === 'ArrowUp' || e.key === 'ArrowDown') {
                    const _vv = player;
                    if (_vv) {
                        e.preventDefault();
                        const _ios = /iPad|iPhone|iPod/.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
                        if (!_ios) {
                            _vv.volume = Math.max(0, Math.min(1, Math.round(((Number(_vv.volume) || 0) + (e.key === 'ArrowUp' ? 0.05 : -0.05)) * 100) / 100));
                            if (e.key === 'ArrowUp' && _vv.muted) _vv.muted = false;
                            try { if (window.FSVideoSkin && typeof window.FSVideoSkin.showVolume === 'function') window.FSVideoSkin.showVolume(_vv.closest('.fsvs-on')); } catch (x) {}
                        }
                    }
                    return;
                }
                // ★ (2026-10-31 11:02, 펜닐 요청) M 키: 동영상 음소거 켜기/끄기 — 탐색기와 같음(물리 키 KeyM 이라 한글 입력 상태도, 조합키는 브라우저 몫). 음량 표시·기억은 스킨이
                if (e.code === 'KeyM' && !e.ctrlKey && !e.altKey && !e.metaKey && !e.repeat) {
                    player.muted = !player.muted;
                    try { if (window.FSVideoSkin && typeof window.FSVideoSkin.showVolume === 'function') window.FSVideoSkin.showVolume(player.closest('.fsvs-on')); } catch (x) {}
                    e.preventDefault();
                    return;
                }
                // Space: 재생/일시정지
                if (e.key === ' ' || e.code === 'Space') {
                    if (player._fsHold) { player._fsHold(); e.preventDefault(); return; }   // 738차
                    if (player.paused || player.ended) {
                        player.play().catch(() => {});
                    } else {
                        player.pause();
                    }
                    e.preventDefault();
                    return;
                }
            };
            document.addEventListener('keydown', shareVideoKeyHandler);
            // ★ (2026-11-01 09:49, 38차 점검) beforeunload 에서 이 처리기를 떼었는데, 데스크톱 크롬은 페이지를 뒤로 가기 캐시에 넣어 '뒤로' 로 돌아오면
            //   Space·←→·↑↓·M 이 안 먹었음(36차 음악 쪽과 같은 원인) → 떼는 코드를 뺌(페이지가 내려가면 처리기도 같이 사라져 따로 뗄 필요 없음)
        }
        
        // === FSAudioPlayer 초기화 (audio일 때만) ===
        // 메인 미리보기와 동일한 풍부한 UI: 커버 아트, 시킹바, 볼륨, 비주얼라이저, 셔플/반복, 키보드 단축키
        
        // ★ 디버그 (펜닐님 진단용 — 임시) — 비활성화됨 (다음 디버깅 시 본체 코드 활성화)
        const _fsDbg = (msg, data) => {
            // 디버그 비활성화: 아래 줄들의 주석 해제하면 활성화됨
            /*
            try { console.log('[FolderStreamDebug]', msg, data || ''); } catch(e) {}
            try {
                const fd = new FormData();
                fd.append('msg', '[CLIENT-JS] ' + msg);
                if (data !== undefined) fd.append('data', typeof data === 'object' ? JSON.stringify(data) : String(data));
                fetch('share.php?t=<?= urlencode($token) ?>&debug_log=1', { method: 'POST', body: fd, credentials: 'same-origin' }).catch(()=>{});
            } catch(e) {}
            */
        };
        _fsDbg('FSAudioPlayer 초기화 진입 점검', {
            playerTagName: player.tagName,
            playerExists: !!player,
            fsAudioPlayerDivExists: !!document.getElementById('fs-audio-player'),
            FSAudioPlayerDefined: typeof FSAudioPlayer !== 'undefined',
            FSAudioPlayerType: typeof FSAudioPlayer
        });
        
        if (player.tagName === 'AUDIO' && document.getElementById('fs-audio-player') && typeof FSAudioPlayer !== 'undefined') {
            try {
                <?php if ($isFolderAudioPlaylist): ?>
                _fsDbg('★ 폴더 stream 모드 진입 (다중 트랙)');
                // === 폴더 stream 모드: 다중 트랙 플레이리스트 ===
                // 서버측 ShareManager::getSharedFolderTracks가 보안 검증 + 음악만 추출
                // 각 트랙별 streamUrl/coverUrl/lyricsApiUrl는 sub-file 기반 (basename 화이트리스트 검증)
                const folderTracks = <?= json_encode($folderTracks, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;<?php /* ★ (2026-10-30 01:54, 26차 점검) 파일 이름의 '<!--' 등이 스크립트를 깨지 않게(다른 자리와 같은 옵션) */ ?><?php /* ★ (2026-11-02 08:57, 41차 점검) UTF-8 이 아닌 이름(Linux 옛 CP949) 하나면 json_encode 가 false → 'const folderTracks = ;' 로 이 스크립트 블록 전체가 문법 오류였음. autoSubs 와 같게 INVALID_UTF8_SUBSTITUTE 추가(그 트랙만 '�' 표시·재생 안 됨) */ ?>
                const folderStreamBase = "share.php?t=<?= urlencode($token) ?>&download=1&stream=1";
                const folderCoverBase = "share.php?t=<?= urlencode($token) ?>&cover=1&sz=512&cv=<?= (int)ShareManager::COVER_VER ?>";   // ★ (2026-09-23) 줄인 커버   // ★ (2026-11-12 16:10, 100차 CVR-2) &cv= 표지 추출 판(위 단일 파일 주소와 같음)
                const folderLyricsBase = "share.php?t=<?= urlencode($token) ?>&lyrics=1";
                
                _fsDbg('folderTracks parsed', { count: folderTracks.length, first: folderTracks[0] });
                
                const playlist = folderTracks.map(t => ({
                    name: t.name,
                    fullName: t.file,
                    ext: t.ext,
                    path: t.file,
                    url: folderStreamBase + "&file=" + encodeURIComponent(t.file),
                    // ★ HTTP 캐시 무효화: mtime 추가 — 같은 트랙 두 번째 요청 시 브라우저 캐시 적중
                    // ★ (2026-11-02 10:28, 42차 점검) 커버 주소 v 를 '시각-크기'로 — 시각만이라 mp3tag 처럼 시각을 유지한 채 표지를 바꾸면 주소가 그대로여서 30일 immutable 캐시가 옛 표지를 보였음
                    coverApiUrl: t.ext === 'mp3' ? (folderCoverBase + "&file=" + encodeURIComponent(t.file) + "&v=" + (t.mtime || 0) + "-" + (t.size || 0)) : null,
                    lyricsApiUrl: folderLyricsBase + "&file=" + encodeURIComponent(t.file) + "&v=" + (t.mtime || 0),
                }));
                
                _fsDbg('playlist mapped', { count: playlist.length, firstUrl: playlist[0]?.url });
                
                _fsDbg('FSAudioPlayer 인스턴스화 시작');
                const sharePlayer = new FSAudioPlayer({
                    container: document.getElementById('fs-audio-player'),
                    playlist: playlist,
                    startIndex: 0,
                    volume: 0.8,
                    loop: 'all',  // 다중 트랙은 전체 반복 (메인 패턴 동일)
                    cover: '',
                });
                _fsDbg('FSAudioPlayer 인스턴스화 완료', { instance: !!sharePlayer });
                
                // 공유 폴더 stream에서 fileSize는 합산 (메타 정보용)
                // ★ (2026-11-11 07:27, 72차) 곡마다 folderTracks 전체를 find 해 곡 수의 제곱만큼 돌아 2만 곡 폴더가 열 때 1초 넘게 멈췄음 → 한 번만 훑는 표로 같은 합계
                const _ftSize = new Map(); for (const ft of folderTracks) { if (!_ftSize.has(ft.file)) _ftSize.set(ft.file, ft.size || 0); }
                const fileSize = playlist.reduce((sum, t) => sum + (_ftSize.get(t.fullName) || 0), 0);
                <?php else: ?>
                // === 단일 파일 stream 모드 ===
                const filename = <?= json_encode($share['filename'], JSON_HEX_TAG | JSON_HEX_AMP) ?>;
                const ext = filename.split('.').pop().toLowerCase();
                const coverApiUrl = <?= json_encode($coverUrl) ?>;
                const streamUrl = <?= json_encode($streamUrl) ?>;
                
                // 공유 가사 URL — 비번 URL 비포함 (세션 인증으로 통과, getShareCover 패턴 동일)
                // 서버측 ShareManager::getShareLyrics가 LRC > USLT > TXT 우선순위로 응답
                // (mp3 외 포맷도 LRC/TXT는 서버측에서 같은 폴더 검색 가능 → ext 제한 없음)
                const lyricsApiUrl = "share.php?t=<?= urlencode($token) ?>&lyrics=1";
                
                // 단일 트랙 플레이리스트 구성 (FSAudioPlayer는 playlist 기반)
                const sharePlayer = new FSAudioPlayer({
                    container: document.getElementById('fs-audio-player'),
                    playlist: [{
                        name: filename.replace(/\.[^.]+$/, ''),
                        fullName: filename,
                        ext: ext,
                        path: filename,
                        url: streamUrl,
                        // ID3 커버 — mp3일 때만 (다른 포맷은 음악 아이콘 fallback)
                        coverApiUrl: ext === 'mp3' ? coverApiUrl : null,
                        // 가사 URL — LRC > USLT > TXT 우선순위 (서버측 ShareManager가 처리)
                        lyricsApiUrl: lyricsApiUrl,
                    }],
                    startIndex: 0,
                    volume: 0.8,
                    loop: 'one',  // 단일 트랙은 반복 재생
                    cover: '',
                });
                
                // === 메타 정보 fallback (서버 audio_durations API가 없으므로 클라이언트 직접 추출) ===
                // 메인은 audio_durations API로 sample_rate/bitrate/channels 받지만,
                // 공유 환경엔 그 API가 없음 → 파일 크기 + duration으로 평균 비트레이트만 표시
                const fileSize = <?= (int)($share['size'] ?? 0) ?>;
                <?php endif; ?>
                <?php if (!$isFolderAudioPlaylist): ?>
                // 단일 트랙: 메타 정보 fallback (폴더 stream은 트랙별로 FSAudioPlayer가 자동 처리)
                const updateShareMeta = () => {
                    if (sharePlayer._destroyed) return;
                    const metaEl = sharePlayer.$ && sharePlayer.$.meta;
                    if (!metaEl) return;
                    const dur = sharePlayer.audio.duration;
                    if (!dur || !isFinite(dur) || dur <= 0) return;
                    const parts = [(ext || 'audio').toUpperCase()];
                    if (fileSize > 0) {
                        const estBitrate = Math.round((fileSize * 8) / dur / 1000);
                        if (estBitrate > 0 && estBitrate < 10000) {
                            parts.push('~' + estBitrate + 'kbps');
                        }
                    }
                    metaEl.textContent = parts.join(' · ');
                };
                // loadedmetadata 이벤트 후 메타 갱신 (duration이 들어옴)
                sharePlayer.audio.addEventListener('loadedmetadata', updateShareMeta);
                // 즉시 한 번 시도 (이미 로드된 경우)
                if (sharePlayer.audio.readyState >= 1) updateShareMeta();
                <?php endif; ?>
                
                // === 키보드 단축키 (메인의 modal-preview 핸들러 패턴과 동일) ===
                // Space: 재생/일시정지, M: 음소거, ←→: 5초 이동, ↑↓: 볼륨 ±5%, S: 셔플, L: 반복
                // ★ Ctrl+L: 가사 모달 토글, Esc: 가사 모달 닫기 (v5.8.1c)
                // 버튼 click() 시뮬레이션으로 FSAudioPlayer 내부 로직 그대로 활용 (안전)
                // ★ (2026-10-09) 마지막으로 포인터(마우스·터치)로 누른 요소 기억 — 아래 키 처리에서 그 요소의 키보드 테두리를 막는 데 씀(한 번만 등록)
                if (!window._fapPtrTrack) { window._fapPtrTrack = true; document.addEventListener('pointerdown', (ev) => { try { window._fapPtrEl = (ev.target && ev.target.closest) ? ev.target.closest('button,a,[tabindex]') : null; } catch (x) {} }, true); document.addEventListener('keydown', (ev) => { if (ev.key === 'Tab') window._fapPtrEl = null; }, true); }
                const shareKeyHandler = (e) => {
                    // input/textarea 안에서는 무시
                    if (e.target.tagName === 'INPUT' || e.target.tagName === 'TEXTAREA') return;
                    if (e.target.isContentEditable) return;
                    if (sharePlayer._destroyed) return;
                    
                    const audio = sharePlayer.audio;
                    if (!audio) return;
                    // ★ (2026-10-09) 마우스로 누른 플레이어 버튼에 포커스가 남은 채 단축키(스페이스·방향키·M 등)를 누르면 크롬이 그 버튼에 키보드 포커스 테두리를
                    //   그렸다(펜닐 제보 사진 — 재생 버튼 둘레 검은 원). 마우스(포인터)로 누른 요소에 포커스가 그대로 있으면 포커스를 뺀다 — 크롬은 키를 누르는 순간
                    //   이미 :focus-visible 로 바꾸므로(실측) 그 값으로는 못 가리고, 마지막으로 포인터로 누른 요소를 기억해 비교한다(Tab 을 누르면 잊음).
                    //   Tab 으로 버튼에 온 경우(키보드 사용자 '지금 위치')는 그대로, Tab·Enter·조합 키 단독 입력은 건드리지 않는다. 입력칸(검색·음량 막대)은 제외.
                    try {
                        const _ae = document.activeElement;
                        const _root = sharePlayer.container;
                        if (_ae && _ae !== document.body && _ae === window._fapPtrEl && _root && _root.contains(_ae) && !/^(INPUT|TEXTAREA|SELECT)$/.test(_ae.tagName)
                            && e.key !== 'Tab' && e.key !== 'Enter' && e.key !== 'Shift' && e.key !== 'Control' && e.key !== 'Alt' && e.key !== 'Meta'
                            && typeof _ae.blur === 'function') {
                            _ae.blur();
                        }
                    } catch (x) {}
                    
                    // ★ 가사 모달이 열려있으면 Ctrl+L/Esc만 처리, 나머지 키 차단 (v5.8.1c)
                    //    Space로 재생/일시정지하면 가사 모달이 의도치 않게 닫히는 것처럼 보일 수 있음 방지
                    const _isLyricsOpen = sharePlayer.$ && sharePlayer.$.lyricsModal && 
                                          sharePlayer.$.lyricsModal.style.display !== 'none';
                    
                    // ★ Esc: 가사 모달 닫기 (가사 모달 열려있을 때만 처리)
                    if (e.key === 'Escape' && _isLyricsOpen) {
                        e.preventDefault();
                        e.stopPropagation();
                        if (sharePlayer._closeLyricsModal) sharePlayer._closeLyricsModal();
                        return;
                    }
                    
                    // ★ Ctrl+L: 가사 모달 토글 (MusicBee/Apple Music 비공식 표준 단축키 v5.8.1c)
                    //    L = Lyrics, Ctrl 조합으로 단독 L(반복 모드)와 차별화
                    if ((e.ctrlKey || e.metaKey) && (e.key === 'l' || e.key === 'L')) {
                        e.preventDefault();
                        if (sharePlayer.$ && sharePlayer.$.lyricsModal) {
                            if (_isLyricsOpen) {
                                if (sharePlayer._closeLyricsModal) sharePlayer._closeLyricsModal();
                            } else if (sharePlayer._lyrics && sharePlayer._openLyricsModal) {
                                sharePlayer._openLyricsModal();
                            }
                        }
                        return;
                    }
                    
                    // 가사 모달 열려있으면 다른 키 무시 (Ctrl+L, Esc만 위에서 처리됨)
                    if (_isLyricsOpen) return;
                    // ★ (2026-11-01 09:49, 38차 점검) 동영상 쪽과 같은 이유 — Alt/Ctrl/Cmd 조합(뒤로 가기 등)은 가로채지 않음(Ctrl/Cmd+L 가사는 위에서 먼저 처리)
                    if (e.altKey || e.ctrlKey || e.metaKey) return;

                    // ★ (2026-10-08) Shift+← / Shift+→ : 이전·다음 곡(탐색기와 같음 — 버튼 설명에도 적혀 있음). 종전엔 5초 이동으로 처리됐다.
                    if (e.shiftKey && (e.key === 'ArrowLeft' || e.key === 'ArrowRight')) {
                        if (e.key === 'ArrowLeft') { if (sharePlayer.prev) sharePlayer.prev(); }
                        else if (sharePlayer.next) sharePlayer.next();
                        e.preventDefault();
                        return;
                    }
                    // Space: 재생/일시정지
                    if (e.key === ' ' || e.code === 'Space') {
                        sharePlayer.togglePlay();
                        e.preventDefault();
                        return;
                    }
                    // M: 음소거 (볼륨 버튼 click 시뮬레이션)
                    if (e.key === 'm' || e.key === 'M') {
                        if (sharePlayer.$ && sharePlayer.$.btnVol) {
                            sharePlayer.$.btnVol.click();
                        }
                        e.preventDefault();
                        return;
                    }
                    // ←→: 5초 이동
                    if (e.key === 'ArrowLeft' || e.key === 'ArrowRight') {
                        const seekAmount = e.key === 'ArrowLeft' ? -5 : 5;
                        // ★ (2026-10-12) 길이를 아직 모를 때(NaN) 처음으로 튀지 않게 — 길이가 유한할 때만 상한(동영상 방향키와 같게)
                        const _adur = audio.duration;
                        const _atgt = audio.currentTime + seekAmount;
                        audio.currentTime = Math.max(0, (isFinite(_adur) && _adur > 0) ? Math.min(_adur, _atgt) : _atgt);
                        e.preventDefault();
                        return;
                    }
                    // ↑↓: 볼륨 ±5% (iOS는 시스템 정책상 audio.volume 변경 불가 → skip)
                    if (e.key === 'ArrowUp' || e.key === 'ArrowDown') {
                        if (sharePlayer._isIOS) return;
                        const delta = e.key === 'ArrowUp' ? 0.05 : -0.05;
                        const curVol = (typeof sharePlayer._getVolume === 'function') 
                            ? sharePlayer._getVolume() 
                            : (sharePlayer._volume || 0);
                        const newVol = Math.max(0, Math.min(1, curVol + delta));
                        if (typeof sharePlayer._setVolume === 'function') {
                            sharePlayer._setVolume(newVol);
                            if (typeof sharePlayer._updateVolUI === 'function') sharePlayer._updateVolUI();
                            if (typeof sharePlayer._showVolumeToast === 'function') sharePlayer._showVolumeToast();
                            if (typeof sharePlayer._saveVolumePref === 'function') sharePlayer._saveVolumePref();
                        }
                        e.preventDefault();
                        return;
                    }
                    // S: 셔플 토글 (단일 트랙은 효과 없지만 일관성 위해 유지)
                    if (e.key === 's' || e.key === 'S') {
                        if (sharePlayer.$ && sharePlayer.$.btnShuffle) {
                            sharePlayer.$.btnShuffle.click();
                            e.preventDefault();
                        }
                        return;
                    }
                    // L: 반복 모드 토글
                    if (e.key === 'l' || e.key === 'L') {
                        if (sharePlayer.$ && sharePlayer.$.btnLoop) {
                            sharePlayer.$.btnLoop.click();
                            e.preventDefault();
                        }
                        return;
                    }
                };
                document.addEventListener('keydown', shareKeyHandler);
                
                // 페이지 unload 시 정리 (Wake Lock 해제 등)
                // ★ (2026-11-01 01:52, 36차 전체 점검) beforeunload → pagehide(뒤로 가기 캐시에 들어가지 않을 때만) — 데스크톱 크롬은 beforeunload 가 있어도 페이지를 캐시에 넣어,
                //   다른 주소로 갔다가 뒤로 오면 파기된(빈) 플레이어가 그대로 복원됐음. 캐시에 들어가면 브라우저가 재생을 멈추고 Wake Lock 도 풀림
                window.addEventListener('pagehide', (ev) => {
                    if (ev && ev.persisted) return;
                    try { sharePlayer.destroy(); } catch(e) {}
                    document.removeEventListener('keydown', shareKeyHandler);
                });
            } catch (e) {
                console.error('[Share] FSAudioPlayer init failed:', e);
                _fsDbg('★ FSAudioPlayer 초기화 EXCEPTION', { error: String(e), stack: e?.stack?.substring(0, 500) });
                // 초기화 실패 시 숨겨둔 audio 표시 (브라우저 기본 fallback)
                player.style.display = 'block';
                player.controls = true;
            }
        } else {
            _fsDbg('★ FSAudioPlayer 초기화 if 조건 실패', {
                playerTagName: player?.tagName,
                fsAudioPlayerDivExists: !!document.getElementById('fs-audio-player'),
                FSAudioPlayerDefined: typeof FSAudioPlayer !== 'undefined'
            });
        }
        
        // === PIP ===
        const pipBtn = document.getElementById('btn-pip');
        if (pipBtn) {
            if (document.pictureInPictureEnabled) {
                pipBtn.addEventListener('click', async () => {
                    try {
                        if (document.pictureInPictureElement) await document.exitPictureInPicture();
                        else await player.requestPictureInPicture();
                    } catch(e) {}
                });
            } else {
                pipBtn.style.display = 'none';
            }
        }
        
        // === 전체화면 (wrap 우선 - 오버레이 유지, iOS 폴백: 네이티브) ===
        const fsBtn = document.getElementById('btn-fullscreen');
        if (fsBtn && wrap) {
            fsBtn.addEventListener('click', () => {
                const fsEl = document.fullscreenElement || document.webkitFullscreenElement;
                if (fsEl) {
                    (document.exitFullscreen || document.webkitExitFullscreen).call(document);
                } else if (wrap.requestFullscreen || wrap.webkitRequestFullscreen) {
                    (wrap.requestFullscreen || wrap.webkitRequestFullscreen).call(wrap).catch(() => {});
                } else if (player.webkitEnterFullscreen) {
                    // iOS Safari (iPhone) 폴백: 네이티브 전체화면
                    //   ★ 핵심: cue가 비어있으면 재주입 (iOS가 hidden 모드에서 cue 메모리 회수하는 케이스 방어)
                    //   ★ webkitEnterFullscreen 직전에 mode='showing' 동기 설정
                    //   ★ user gesture 컨텍스트 유지 위해 setTimeout 없이 동기 호출
                    if (window._shareEnsureCues) window._shareEnsureCues();
                    try {
                        for (let i = 0; i < player.textTracks.length; i++) {
                            player.textTracks[i].mode = 'showing';
                        }
                        player.querySelectorAll('track').forEach(t => { if (t.track) t.track.mode = 'showing'; });
                    } catch(e) {}
                    if (player.paused) player.play().catch(() => {});
                    // ★ (2026-09-23) 재생 전이라 영상 정보(readyState 0)가 없으면 아이폰이 전체화면을 거부했다
                    //   (예외가 처리되지 않아 재생만 시작됨 — 펜닐 제보). 정보가 오는 즉시 들어간다.
                    if (player.readyState >= 1) { try { player.webkitEnterFullscreen(); } catch (e) {} }
                    else { player.addEventListener('loadedmetadata', () => { try { player.webkitEnterFullscreen(); } catch (e) {} }, { once: true }); }
                }
            });
        }
        
        // === 자막 ===
        const subOverlay = document.getElementById('subtitle-overlay');
        const subInput = document.getElementById('sub-file-input');
        let subCues = [];
        // ★ (2026-10-08) 자동으로 찾은 자막 목록(고르는 순서대로)·지금 쓰는 번호·영상 이름 — ⚙ '자막 파일' 고르기용
        let _shareSubList = [];
        let _shareSubIdx = 0;
        let _shareSubVB = '';
        let _shareSubPicked = false;   // ⚙ 에서 자막 파일을 골랐으면(그때 이름을 보여 줌) 재생 시작 때 '자막 있음' 알림은 생략
        // 자막 이름의 언어(영화.ko.srt 의 'ko') — 탐색기 _subLangOf 와 같은 규칙
        const _shareSubLang = (name, vb) => {
            let b = String(name || '');
            const dot = b.lastIndexOf('.');
            b = (dot > 0 ? b.substring(0, dot) : b).toLowerCase();
            vb = String(vb || '').toLowerCase();
            if (vb && b.startsWith(vb)) b = b.substring(vb.length);
            const toks = b.split(/[.\-_ \[\]()]+/).filter(Boolean);
            const MAP = {
                ko: ['ko', 'kor', 'kr', 'korean', '한글', '한국어'], en: ['en', 'eng', 'english', '영어', '영문'],
                ja: ['ja', 'jp', 'jpn', 'japanese', '일본어'], zh: ['zh', 'chi', 'chs', 'cht', 'zho', 'chinese', '중국어'],
                fr: ['fr', 'fre', 'fra', 'french'], de: ['de', 'ger', 'deu', 'german'], es: ['es', 'spa', 'spanish'],
                ru: ['ru', 'rus', 'russian'], vi: ['vi', 'vie', 'vietnamese'], th: ['th', 'tha', 'thai'], it: ['it', 'ita', 'italian'], pt: ['pt', 'por', 'portuguese']
            };
            for (let k = toks.length - 1; k >= 0; k--) {
                for (const code in MAP) { if (MAP[code].includes(toks[k])) return code; }
            }
            return '';
        };
        // ★ (2026-10-22) 자막 크기·위치 기억 — 탐색기와 같은 저장 칸(이 브라우저 localStorage 'subSize'·'subBottom', 펜닐 요청: 저장할 수 있는 것 다).
        //   종전엔 공유만 열 때마다 기본값(1.1em·8%)이었다. 범위는 공유 버튼 범위(크기 0.6~2.5em·위치 0~40%) — 탐색기에서 더 크게(최대 4.0em) 맞춘 값은 2.5 로.
        //   저장값이 없으면 종전 기본값 그대로. 싱크(초)는 영상마다 다른 값이라 공유에선 기억하지 않음(종전 그대로).
        const _ssNum = (k, lo, hi, d) => { try { const r = localStorage.getItem(k); if (r === null) return d; const n = parseFloat(r); return isFinite(n) ? Math.min(hi, Math.max(lo, n)) : d; } catch (e) { return d; } };
        const _ssSave = (k, v) => { try { localStorage.setItem(k, String(Math.round(v * 100) / 100)); } catch (e) {} };
        let subSize = _ssNum('subSize', 0.6, 2.5, 1.1);
        let subBottom = _ssNum('subBottom', 0, 40, 8);
        
        if (subOverlay) {
            subOverlay.style.fontSize = subSize + 'em';
            subOverlay.style.bottom = subBottom + '%';
        }
        
        // 자막 싱크 표시 갱신 (두 곳 — player-controls의 sub-sync-display + floating 패널)
        let subSyncOffset = 0;
        const syncDisplay = document.getElementById('sub-sync-display');
        const updateSyncDisplay = () => {
            const v = (subSyncOffset >= 0 ? '+' : '') + subSyncOffset.toFixed(1) + 's';
            const color = subSyncOffset === 0 ? '' : '#ff9800';
            if (syncDisplay) {
                syncDisplay.textContent = v;
                syncDisplay.style.color = color;
            }
            // floating 패널의 sync display도 같이 갱신
            const fsSync = document.getElementById('fs-sub-sync-display');
            if (fsSync) {
                fsSync.textContent = v;
                fsSync.style.color = color;
            }
        };
        
        // 자막 액션 함수들 (기존 ctrl-btn + floating 패널 공유)
        // ★ (2026-09-10) 자막 On/Off — 기본 켜짐(★ 2026-10-23 부터 켬·끔을 기억 — 아래 fs_sub_on).
        //   표시 경로가 둘이라 두 곳 모두 이 값을 본다:
        //     ①일반 재생  : timeupdate 핸들러가 subOverlay 를 갱신
        //     ②iOS 전체화면: 네이티브 textTracks (webkitbeginfullscreen 에서 showing)
        let subEnabled = true;
        // ★ (2026-10-23) 켬·끔을 이 브라우저에 기억(localStorage 'fs_sub_on' = '0' 이면 꺼짐, 탐색기와 같은 칸) — 펜닐 요청(종전: 저장 안 함, 영상마다 켜짐).
        //   저장값이 없거나 저장소를 못 쓰면 종전처럼 켜짐. 저장은 사람이 켜고 끌 때만(subActions.toggle — 자막 버튼·스킨 CC 모두 여기로).
        try { if (localStorage.getItem('fs_sub_on') === '0') subEnabled = false; } catch (e) {}
        let _subFromUser = false;   // ★ (2026-10-08) 보는 사람이 자막 파일을 직접 골랐는지 — 그러면 '자막 있음' 알림(자동으로 찾은 자막용)을 띄우지 않음
        // ★ (2026-09-23) 새 껍데기가 자막 유무·켜짐·싱크를 읽도록 읽기 전용 창구를 연다(동작 변경 없음).
        //   껍데기 연결 코드는 이 함수 밖에 있어 subCues·subEnabled·subSyncOffset 를 직접 볼 수 없다.
        window._shareSubState = () => ({ has: subCues.length > 0, on: subEnabled !== false, sync: subSyncOffset || 0 });
        // ★ (2026-10-08) ⚙ '자막 파일' — 자동으로 찾은 자막이 2개 이상일 때만 목록과 바꾸기(크기·위치·싱크·켜짐 그대로, 아이폰 전체화면 자막도 다시 만듦).
        //   고른 언어를 이 브라우저에 기억(fs_sub_lang — 탐색기와 같은 값, 언어를 모르는 파일이면 기억을 지움).
        window._shareSubTracks = () => {
            if (!Array.isArray(_shareSubList) || _shareSubList.length < 2 || _subFromUser) return null;
            return {
                tracks: _shareSubList.map((x, i) => ({ label: x.name, on: i === _shareSubIdx })),
                select: (i) => {
                    const x = _shareSubList[i];
                    if (!x || i === _shareSubIdx) return;
                    const pw = document.getElementById('player-wrap');
                    const cues = parseSubtitle(x.content, x.ext);
                    if (!cues || !cues.length) {
                        try { if (window.FSVideoSkin && window.FSVideoSkin.showMessage) window.FSVideoSkin.showMessage(pw, <?= json_encode(__('sub_switch_fail', '자막 파일을 읽지 못했습니다.'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?> + ' — ' + (x.name || ''), { icon: 'cc', off: true, ms: 2000 }); } catch (e) {}
                        return;
                    }
                    subCues = cues;
                    _shareSubIdx = i;
                    _shareSubPicked = true;
                    if (subOverlay) subOverlay.innerHTML = '';
                    try { _updateTrackElement(); } catch (e) {}
                    try { const lg = _shareSubLang(x.name, _shareSubVB); if (lg) localStorage.setItem('fs_sub_lang', lg); else localStorage.removeItem('fs_sub_lang'); } catch (e) {}
                    try {
                        if (window.FSVideoSkin && window.FSVideoSkin.showMessage) {
                            const _lbl = subEnabled ? <?= json_encode(__('sub_osd_found', '자막'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?> : <?= json_encode(__('sub_osd_found_off', '자막 있음(꺼짐)'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
                            window.FSVideoSkin.showMessage(pw, _lbl + ': ' + (x.name || ''), { icon: 'cc', off: !subEnabled, ms: 1500 });
                        }
                    } catch (e) {}
                }
            };
        };
        const applySubEnabled = () => {
            document.querySelectorAll('.sub-toggle-btn').forEach(b => {
                b.classList.toggle('sub-off', !subEnabled);
                b.setAttribute('aria-pressed', subEnabled ? 'true' : 'false');
                b.title = subEnabled
                    ? <?= json_encode(__('sub_toggle_off', '자막 끄기')) ?>
                    : <?= json_encode(__('sub_toggle_on', '자막 켜기')) ?>;
            });
            if (!subEnabled) {
                if (subOverlay) { subOverlay.innerHTML = ''; subOverlay.style.display = 'none'; }
                try { for (let i = 0; i < player.textTracks.length; i++) player.textTracks[i].mode = _shareIdleModeFs; } catch (e) {}
            } else {
                if (subOverlay && !_iosSubActive) subOverlay.style.display = '';
                if (_iosSubActive) { try { for (let i = 0; i < player.textTracks.length; i++) player.textTracks[i].mode = 'showing'; } catch (e) {} }
            }
        };

        // ★ (2026-10-23) 꺼짐을 기억한 채 열면 자막 버튼 모양(꺼짐 표시)도 처음부터 맞춘다 — 페이지 스크립트가 다 정의된 뒤(applySubEnabled 가 쓰는 값들) 한 번.
        //   켜짐(기본)이면 종전과 같아 부르지 않는다. 자막 표시는 그리는 곳(일반 재생·아이폰 전체화면)이 subEnabled 를 보고 이미 막는다.
        if (!subEnabled) setTimeout(() => { try { applySubEnabled(); } catch (e) {} }, 0);
        const subActions = {
            toggle: () => {
                subEnabled = !subEnabled; applySubEnabled();
                try { if (subEnabled) localStorage.removeItem('fs_sub_on'); else localStorage.setItem('fs_sub_on', '0'); } catch (x) {}   // ★ (2026-10-23) 켬·끔 기억(위 subEnabled 설명)
                // ★ (2026-10-08) 켜짐/꺼짐을 화면에 1초(음량 표시 자리 — 탐색기와 같음). 스킨이 없으면 아무것도 안 함.
                try {
                    if (subCues.length > 0 && window.FSVideoSkin && typeof window.FSVideoSkin.showMessage === 'function') {
                        window.FSVideoSkin.showMessage(document.getElementById('player-wrap'), subEnabled ? <?= json_encode(__('sub_osd_on', '자막 켜짐'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?> : <?= json_encode(__('sub_osd_off', '자막 꺼짐'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>, { icon: 'cc', off: !subEnabled, ms: 1000 });
                    }
                } catch (x) {}
            },
            sizeDown: () => {
                subSize = Math.max(0.6, subSize - 0.1);
                if (subOverlay) subOverlay.style.fontSize = subSize + 'em';
                _ssSave('subSize', subSize);   // ★ (2026-10-22) 기억(위 _ssNum 설명)
            },
            sizeUp: () => {
                subSize = Math.min(2.5, subSize + 0.1);
                if (subOverlay) subOverlay.style.fontSize = subSize + 'em';
                _ssSave('subSize', subSize);
            },
            posUp: () => {
                subBottom = Math.min(40, subBottom + 2);
                if (subOverlay) subOverlay.style.bottom = subBottom + '%';
                _ssSave('subBottom', subBottom);
                if (window._shareRebuildNativeCues) window._shareRebuildNativeCues();   // ★ (2026-09-28) 아이폰 전체화면 자막에도 반영
            },
            posDown: () => {
                subBottom = Math.max(0, subBottom - 2);
                if (subOverlay) subOverlay.style.bottom = subBottom + '%';
                _ssSave('subBottom', subBottom);
                if (window._shareRebuildNativeCues) window._shareRebuildNativeCues();   // ★ (2026-09-28) 아이폰 전체화면 자막에도 반영
            },
            syncDown: () => {
                subSyncOffset = Math.max(-30, subSyncOffset - 0.5);
                updateSyncDisplay();
                if (window._shareRebuildNativeCues) window._shareRebuildNativeCues();   // ★ (2026-09-28) 아이폰 전체화면 자막에도 반영
            },
            syncUp: () => {
                subSyncOffset = Math.min(30, subSyncOffset + 0.5);
                updateSyncDisplay();
                if (window._shareRebuildNativeCues) window._shareRebuildNativeCues();   // ★ (2026-09-28) 아이폰 전체화면 자막에도 반영
            },
            syncReset: () => {
                subSyncOffset = 0;
                updateSyncDisplay();
                if (window._shareRebuildNativeCues) window._shareRebuildNativeCues();   // ★ (2026-09-28) 아이폰 전체화면 자막에도 반영
            }
        };
        
        // 기존 player-controls 버튼 바인딩
        const btnSubDown = document.getElementById('btn-sub-down');
        const btnSubUp = document.getElementById('btn-sub-up');
        const btnSubPosUp = document.getElementById('btn-sub-pos-up');
        const btnSubPosDown = document.getElementById('btn-sub-pos-down');
        const btnSubToggle = document.getElementById('btn-sub-toggle');
        if (btnSubToggle) btnSubToggle.addEventListener('click', subActions.toggle);
        if (btnSubDown) btnSubDown.addEventListener('click', subActions.sizeDown);
        if (btnSubUp) btnSubUp.addEventListener('click', subActions.sizeUp);
        if (btnSubPosUp) btnSubPosUp.addEventListener('click', subActions.posUp);
        if (btnSubPosDown) btnSubPosDown.addEventListener('click', subActions.posDown);
        
        const btnSyncDown = document.getElementById('btn-sub-sync-down');
        const btnSyncUp = document.getElementById('btn-sub-sync-up');
        const btnSyncReset = document.getElementById('btn-sub-sync-reset');
        if (btnSyncDown) btnSyncDown.addEventListener('click', subActions.syncDown);
        if (btnSyncUp) btnSyncUp.addEventListener('click', subActions.syncUp);
        if (btnSyncReset) btnSyncReset.addEventListener('click', subActions.syncReset);
        
        // ★ Fullscreen용 floating subtitle-controls — wrap 안에 절대 위치
        //   player-wrap이 fullscreen 대상이므로 그 안에 두면 fullscreen에서도 보임
        //   재생 중 + 비활동 (.fs-idle) 시엔 자동 숨김 (CSS에서 처리)
        //   자막이 없는 영상에선 표시 안 됨 — wrap.has-subs 클래스로 게이트
        if (wrap) {
            const fsSubCtrl = document.createElement('div');
            fsSubCtrl.className = 'fs-subtitle-controls';
            fsSubCtrl.innerHTML = `
                <button type="button" class="fs-sub-btn sub-toggle-btn" data-act="toggle" title="<?= __('sub_toggle_off', '자막 끄기') ?>">CC</button>
                <span class="fs-sub-sep"></span>
                <button type="button" class="fs-sub-btn" data-act="sizeDown" title="<?= __('sub_size_down', '자막 축소') ?>">A-</button>
                <button type="button" class="fs-sub-btn" data-act="sizeUp" title="<?= __('sub_size_up', '자막 확대') ?>">A+</button>
                <button type="button" class="fs-sub-btn" data-act="posUp" title="<?= __('sub_pos_up', '자막 위로') ?>">▲</button>
                <button type="button" class="fs-sub-btn" data-act="posDown" title="<?= __('sub_pos_down', '자막 아래로') ?>">▼</button>
                <span class="fs-sub-sep"></span>
                <button type="button" class="fs-sub-btn" data-act="syncDown" title="<?= __('sub_sync_back', '자막 싱크 -0.5초') ?>">-0.5s</button>
                <span class="fs-sub-sync" id="fs-sub-sync-display">0.0s</span>
                <button type="button" class="fs-sub-btn" data-act="syncUp" title="<?= __('sub_sync_forward', '자막 싱크 +0.5초') ?>">+0.5s</button>
                <button type="button" class="fs-sub-btn" data-act="syncReset" title="<?= __('sub_sync_reset', '싱크 초기화') ?>">↺</button>
            `;
            wrap.appendChild(fsSubCtrl);
            // 클릭 이벤트 위임
            fsSubCtrl.addEventListener('click', (e) => {
                const btn = e.target.closest('.fs-sub-btn');
                if (!btn) return;
                e.stopPropagation();
                e.preventDefault();
                const act = btn.dataset.act;
                if (act && subActions[act]) subActions[act]();
            });
            // 더블클릭 fullscreen 토글 방지
            fsSubCtrl.addEventListener('dblclick', (e) => { e.stopPropagation(); });
        }
        // 자막 cue가 채워지면 wrap에 has-subs 토글 (CSS에서 컨트롤 게이트)
        const _toggleHasSubs = () => {
            if (!wrap) return;
            if (subCues && subCues.length > 0) wrap.classList.add('has-subs');
            else wrap.classList.remove('has-subs');
        };
        // 초기 상태 반영 (이 시점엔 보통 비어있지만 자막 자동 로드가 동기로 끝나면 채워져있을 수도)
        _toggleHasSubs();
        // subCues가 외부에서 채워질 때마다 동기화하기 위해 글로벌 헬퍼 노출
        window._shareToggleHasSubs = _toggleHasSubs;
        
        // 자막 파일 로딩
        if (subInput) subInput.addEventListener('change', async (e) => {
            const file = e.target.files[0];
            if (!file) return;
            // ★ (2026-11-01 09:48, 38차 점검) file.text() 는 늘 UTF-8 이라 EUC-KR SMI 는 글자가 깨지고 UTF-16 은 cue 0개로 기존 자막까지 지웠음 →
            //   탐색기(_subtitleCuesFromBuffer)와 같은 순서(BOM → UTF-8 fatal → euc-kr)로 풀고, cue 가 0개면 기존 자막을 두고 '읽지 못함'만 표시
            let text = '';
            try {
                const buf = await file.arrayBuffer(), by = new Uint8Array(buf);
                if (by[0] === 0xFF && by[1] === 0xFE) text = new TextDecoder('utf-16le').decode(buf);
                else if (by[0] === 0xFE && by[1] === 0xFF) text = new TextDecoder('utf-16be').decode(buf);
                else if (by[0] === 0xEF && by[1] === 0xBB && by[2] === 0xBF) text = new TextDecoder('utf-8').decode(buf);
                else { try { text = new TextDecoder('utf-8', { fatal: true }).decode(buf); } catch (_e) { text = new TextDecoder('euc-kr').decode(buf); } }
            } catch (_e) { text = await file.text(); }
            const ext = file.name.split('.').pop().toLowerCase();
            const _newCues = parseSubtitle(text, ext);
            if (!_newCues || _newCues.length === 0) {
                if (subOverlay) { subOverlay.textContent = '⚠ ' + <?= json_encode(__('sub_switch_fail', '자막 파일을 읽지 못했습니다.'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?> + ' — ' + file.name; setTimeout(() => { subOverlay.textContent = ''; }, 2500); }
                return;
            }
            subCues = _newCues;
            _subFromUser = true;   // ★ (2026-10-08) 직접 고른 자막 — 이쪽은 원래 '✅ 파일명' 을 띄우므로 '자막 있음' 알림은 생략
            if (subCues.length > 0 && subOverlay) {
                subOverlay.textContent = '✅ ' + file.name + ' (' + subCues.length + ')';
                setTimeout(() => { subOverlay.textContent = ''; }, 2000);
            }
            // iOS 전체화면용 track 엘리먼트 갱신
            _updateTrackElement();
        });
        
        // iOS 전체화면용: subCues → addTextTrack API로 직접 cue 등록
        let _iosSubActive = false;
        let _shareNativeTrack = null;  // addTextTrack으로 만든 트랙 참조 (cue 갱신용)
        
        // cues 재주입 헬퍼 (fullscreen 진입 시 cue가 비어있으면 호출)
        // ★ (2026-09-28) 아이폰 전체화면 자막(네이티브)에도 위치·싱크 설정 반영(펜닐 요청) — 넣기 전에 기존 cue 를 비우고, 위치는 subBottom 으로
        //   '자막 상자 아래쪽을 (100-subBottom)%'에, 싱크는 플레이어 자막이 '재생 시각 + 오프셋'으로 보이므로 cue 시각에서 오프셋을 뺀다
        //   (시작 0 미만은 0, 끝 0 이하는 넣지 않음). 전체화면 진입 코드는 그대로(진입 순간엔 건드리지 않음).
        const _shareInjectCues = (track, cueArr) => {
            try { if (track.cues && track.cues.length) { for (const oc of Array.from(track.cues)) { try { track.removeCue(oc); } catch (eR) {} } } } catch (eR2) {}
            const _off = (subSyncOffset || 0) + (Number(player._qualitySeekOffset) || 0);   // ★ (2026-10-07) 스트리밍 보정값도(네이티브 트랙은 브라우저 시각 기준)
            try { track._fsInjOff = _off; } catch (eS) {}   // ★ (2026-10-08) 어떤 보정값으로 넣었는지 — 전체화면 들어갈 때 바뀌었으면 다시 넣는다(_shareEnsureCues)
            const _line = Math.max(0, Math.min(100, 100 - (isFinite(subBottom) ? subBottom : 10)));
            let added = 0;
            for (const c of cueArr) {
                try {
                    const _cs = c.start - _off, _ce = c.end - _off;
                    if (!(_ce > 0)) continue;
                    const txt = c.text.replace(/<br\s*\/?>/gi, '\n').replace(/<[^>]+>/g, '');
                    const vc = new VTTCue(Math.max(0, _cs), _ce, txt);
                    // iOS가 default 위치로 그릴 때 화면 밖 잘림 방어 — line:90% (하단)
                    vc.line = _line;
                    vc.lineAlign = 'end';
                    vc.snapToLines = false;   // ★ (2026-09-28) snapToLines=false — 없으면 line 90 이 '위에서 90번째 줄'(기본 snapToLines=true)로 해석되고 lineAlign 'end' 도 무시돼, 화면 밖 줄을 엔진마다 다르게 끌어올려 아이폰 전체화면에서 두 줄 이상이 한 줄보다 위에 나왔다(펜닐 제보). false 면 '자막 상자 아래쪽을 90% 지점에' — 주석의 원래 의도, 줄이 늘면 위로 쌓임.
                    track.addCue(vc);
                    added++;
                } catch(eC) {}
            }
            return added;
        };
        // fullscreen 직전 cue 재주입 (cues가 사라진 경우 복원)
        //   iOS Safari가 hidden 모드의 cue 메모리를 회수하거나
        //   src 전환 등으로 textTrack의 cues가 비워지는 케이스 방어
        const _shareEnsureCues = () => {
            if (subCues.length === 0) return;
            let track = _shareNativeTrack;
            if (!track || ![...player.textTracks].includes(track)) {
                try {
                    // ★ (2026-11-01 01:04, 35차 전체 점검) 아이폰 자막 메뉴의 트랙 이름이 영어 화면에서도 '자막' 이었다 — 번역 키(subtitle)로
                    track = player.addTextTrack('subtitles', <?= json_encode(__('subtitle', '자막'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>, 'ko');
                    _shareNativeTrack = track;
                } catch(eT) { return; }
            }
            // ★ (2026-10-08) 비었거나, 넣은 뒤 위치 보정값·싱크가 바뀌었으면(화질·음성 변경·이어 보기·일반재생 전환) 다시 넣는다 — 종전엔 비었을 때만이라
            //   아이폰 전체화면 자막이 옛 보정값 기준으로 어긋날 수 있었다.
            const _curOff = (subSyncOffset || 0) + (Number(player._qualitySeekOffset) || 0);
            if (!track.cues || track.cues.length === 0 || track._fsInjOff !== _curOff) {
                _shareInjectCues(track, subCues);
            }
        };
        window._shareEnsureCues = _shareEnsureCues;  // fullscreen 클릭 핸들러에서 호출
        // ★ (2026-09-28) 설정(위치·싱크)이 바뀌면 숨겨 둔 네이티브 트랙의 cue 를 새로 만든다 — 아이폰에서만(PC·안드로이드는 트랙이 disabled 라
        //   cues 가 null → 기존 cue 를 못 지워 쌓이는 것을 막음). _isIOSDeviceShare 는 아래에서 선언되지만 설정 버튼을 누를 때(초기화 뒤)만 불린다.
        window._shareRebuildNativeCues = () => {
            try { if (!_isIOSDeviceShare) return; if (_shareNativeTrack && subCues.length) _shareInjectCues(_shareNativeTrack, subCues); } catch (eRb) {}
        };
        
        function _updateTrackElement() {
            // 기존 <track> 엘리먼트 제거
            player.querySelectorAll('track').forEach(t => t.remove());
            // 기존 addTextTrack으로 만든 트랙은 제거 불가 → 모드만 disabled로 + cue 비움
            if (_shareNativeTrack) {
                // ★ (2026-09-28) 순서 바로잡음 — 종전엔 먼저 disabled 로 만든 뒤 cue 를 지우려 해, disabled 에선 cues 가 null 이라 하나도 지워지지 않았다.
                //   바로 아래에서 모든 트랙을 평소 모드(아이폰 hidden)로 되돌리므로 옛 트랙이 cue 를 가진 채 되살아나고, 전체화면 진입 때 모든 트랙을
                //   showing 으로 켜 아이폰 전체화면에서 자막 파일을 바꾸면 옛 자막과 새 자막이 겹쳐 나왔다(재검토 — 실제 Chromium 재현).
                //   cue 를 읽을 수 있게 hidden 으로 → 모두 지우고 → disabled 로(화면 표시엔 영향 없음, 트랙 감시는 showing 만 되돌림).
                try { if (_shareNativeTrack.mode === 'disabled') _shareNativeTrack.mode = 'hidden'; } catch(e) {}   // ★ (2026-09-28) cue 를 읽으려면 disabled 가 아니어야 함(disabled 면 cues 가 null)
                try {
                    while (_shareNativeTrack.cues && _shareNativeTrack.cues.length) {
                        _shareNativeTrack.removeCue(_shareNativeTrack.cues[0]);
                    }
                } catch(e) {}
                // ★ (2026-09-28) 목록에 남아 있으면 버리지 않고 다시 쓴다(아래에서 새 자막을 넣음) — 새로 만들면 지울 수 없는 빈 트랙이 쌓여
                //   아이폰 전체화면 자막 메뉴에 빈 '자막' 항목이 여러 개 생겼다(펜닐 요청). 목록에서 사라진 경우만 종전처럼 끄고 버린다.
                if (![...player.textTracks].includes(_shareNativeTrack)) {
                    try { _shareNativeTrack.mode = 'disabled'; } catch(e) {}
                    _shareNativeTrack = null;
                }
            }
            // 자막 cue 유무에 따라 floating 컨트롤 표시 토글
            if (window._shareToggleHasSubs) window._shareToggleHasSubs();
            if (subCues.length === 0) {
                // ★ (2026-09-28) 다시 쓰려고 남긴 트랙은 비울 때 잠깐 hidden 으로 바꿨으니 평소 모드로(아이폰 hidden, 그 밖 disabled)
                try { if (_shareNativeTrack) _shareNativeTrack.mode = (/iPad|iPhone|iPod/.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1)) ? 'hidden' : 'disabled'; } catch(e) {}
                return;
            }
            
            const _isIOSDevice = /iPad|iPhone|iPod/.test(navigator.userAgent) || 
                                 (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
            
            // ★ <track src=...> 방식은 iOS Safari가 native fullscreen에서
            //   메뉴엔 표시하지만 cue를 그리지 않는 알려진 이슈 (flowplayer #1151, video.js #7356)
            //   → video.addTextTrack() + track.addCue() 직접 호출이 안정적
            try {
                // ★ (2026-11-01 01:04, 35차 전체 점검) 트랙 이름을 번역 키(subtitle)로 — 영어 화면에서도 '자막' 이었다
                if (!_shareNativeTrack) _shareNativeTrack = player.addTextTrack('subtitles', <?= json_encode(__('subtitle', '자막'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>, 'ko');   // ★ (2026-09-28) 남겨 둔 트랙이 있으면 다시 씀
                _shareInjectCues(_shareNativeTrack, subCues);
            } catch(eT) {}
            
            // ★ iOS는 'hidden' 사용 (cue 활성 + 네이티브 렌더링 OFF)
            const _shareIdleMode = _isIOSDevice ? 'hidden' : 'disabled';
            try { for (let i = 0; i < player.textTracks.length; i++) player.textTracks[i].mode = _shareIdleMode; } catch(e) {}
            setTimeout(() => { try { for (let i = 0; i < player.textTracks.length; i++) player.textTracks[i].mode = _shareIdleMode; } catch(e) {} }, 300);
            setTimeout(() => { try { for (let i = 0; i < player.textTracks.length; i++) player.textTracks[i].mode = _shareIdleMode; } catch(e) {} }, 1000);
        }
        
        // iOS 전체화면 진입/종료 시 네이티브 ↔ 커스텀 자막 전환
        const _isIOSDeviceShare = /iPad|iPhone|iPod/.test(navigator.userAgent) || 
                                  (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
        const _shareIdleModeFs = _isIOSDeviceShare ? 'hidden' : 'disabled';
        player.addEventListener('webkitbeginfullscreen', () => {
            _iosSubActive = true;
            // 비디오 컨트롤바 자체 fullscreen 버튼으로 진입한 경우에도 cue 보장
            //   (fsBtn/dblclick 경로는 이미 click 핸들러에서 호출했지만 멱등)
            if (window._shareEnsureCues) window._shareEnsureCues();
            const _setShowing = () => { try { for (let i = 0; i < player.textTracks.length; i++) player.textTracks[i].mode = 'showing'; } catch(e) {} };
            _setShowing();
            // iOS Safari가 자체 자막 처리로 덮어쓰는 경우 방어 — 여러 시점에 강제 (메인 분기와 동일)
            setTimeout(_setShowing, 50);
            setTimeout(_setShowing, 200);
            setTimeout(_setShowing, 500);
            // track 요소 직접 모드 설정 (textTracks 컬렉션과 별개로)
            try { player.querySelectorAll('track').forEach(t => { if (t.track) t.track.mode = 'showing'; }); } catch(e) {}
            // ★ (2026-09-10) 2단계 — 자막 OFF 면 방금 켠 것을 즉시 되돌린다.
            //   [왜 이 형태인가] 위 강제 'showing' 은 iOS Safari 가 모드를 덮어쓰는 미해결 버그를
            //   우회하려고 여러 시점에 반복 호출된다. 그 호출들을 각각 고치면 하나만 빠져도
            //   자막이 다시 켜지므로, 마지막에 한 번 되돌리고 같은 시점들에 재확인한다.
            if (!subEnabled) {
                const _off = () => { try { for (let i = 0; i < player.textTracks.length; i++) player.textTracks[i].mode = _shareIdleModeFs; } catch(e) {} };
                _off(); setTimeout(_off, 60); setTimeout(_off, 220); setTimeout(_off, 520);
            }
            if (subOverlay) subOverlay.style.display = 'none';
        });
        player.addEventListener('webkitendfullscreen', () => {
            _iosSubActive = false;
            try { for (let i = 0; i < player.textTracks.length; i++) player.textTracks[i].mode = _shareIdleModeFs; } catch(e) {}
            if (subOverlay) subOverlay.style.display = '';
        });
        // ★ (2026-09-27) 텍스트 트랙 변경 감시 — 탐색기(app.js textTracks 'change' 감시)와 같은 역할. 아이폰이 재생을 시작하며 네이티브 자막 트랙을
        //   스스로 'showing' 으로 켜면, 플레이어가 그리는 자막(subtitle-overlay)과 함께 자막이 2개 나왔다(펜닐 제보 — 아이폰 공유, CC 를 껐다 켜면 하나).
        //   종전 공유 코드는 자막을 불러온 직후·0.3초·1초에만 숨김으로 돌려 그 뒤에 켜진 것을 되돌리지 못했다.
        //   공유는 전체화면 버튼이 들어가기 직전에 일부러 'showing' 으로 켜고(전체화면 안에서 아이폰이 자막을 그리게), 전체화면 표시(_iosSubActive)는
        //   전체화면이 실제로 시작된 뒤 켜지므로 바로 되돌리지 않고 0.25초 뒤 다시 확인해 그때 전체화면이면 건드리지 않는다. 'showing' 만 되돌린다.
        if (player.textTracks && player.textTracks.addEventListener) {
            let _shareTrackGuardTimer = 0;
            player.textTracks.addEventListener('change', () => {
                if (_iosSubActive) return;
                clearTimeout(_shareTrackGuardTimer);
                _shareTrackGuardTimer = setTimeout(() => {
                    if (_iosSubActive || player.webkitDisplayingFullscreen) return;
                    try { for (let i = 0; i < player.textTracks.length; i++) { if (player.textTracks[i].mode === 'showing') player.textTracks[i].mode = _shareIdleModeFs; } } catch (e) {}
                }, 250);
            });
        }
        
        // 자막 동기화
        player.addEventListener('timeupdate', () => {
            if (!subOverlay || subCues.length === 0) return;
            // ★ (2026-09-10) 자막 OFF 면 그리지 않는다(1단계 — 일반 재생 경로).
            if (!subEnabled) {
                if (subOverlay.innerHTML !== '') subOverlay.innerHTML = '';
                return;
            }
            if (_iosSubActive) return; // iOS 전체화면 중엔 네이티브 track이 처리
            // ★ (2026-10-07) 화면(그림)이 아직 없으면(변환 준비·재생 전) 자막을 그리지 않는다 — 탐색기와 같은 기준(펜닐 제보: 이어 보기 준비 중
            //   자막이 먼저 떠 있었음). 영상 크기는 한 번 정해지면 버퍼링 중에도 유지돼 재생 중엔 깜빡이지 않는다.
            //   소리만 있는 파일은 영상 크기가 늘 0 이므로 재생할 데이터도 없을 때(readyState < 2)만 숨긴다.
            if (!player.videoWidth && player.readyState < 2) { if (subOverlay.innerHTML !== '') subOverlay.innerHTML = ''; return; }
            // ★ (2026-10-07) 스트리밍(트랜스코딩)은 서버가 중간(이어 보기·화질/음성 변경 위치)부터 변환해 보내므로 브라우저 시각 0 = 실제 N초
            //   (_qualitySeekOffset — 일반 재생으로 돌아오면 0). 이어 보기 위치 기록(note)과 같은 기준으로 더한다(펜닐 제보: 이어 보기에서 자막 어긋남).
            const t = player.currentTime + (Number(player._qualitySeekOffset) || 0) + subSyncOffset;
            const _hits = [];
            for (const cue of subCues) {
                if (t >= cue.start && t <= cue.end) {
                    // ★ (2026-11-02 14:34, 44차 점검) 겹친 cue(두 사람 대사·ASS 표지판)는 먼저 것만 보였음(break) → 맞는 cue 를 모두 줄바꿈(<br>)으로 이어 표시(cue.text 는 이미 escape 된 값)
                    _hits.push(cue);
                }
            }
            // ★ (2026-11-02 15:17, 44차 재검토) 이어 표시는 지금 진행 중인 cue 만(여럿 맞으면 바로 지금 끝나는 것은 뺌 — SMI·연속 SRT 는 끝=다음 시작이라 경계에서 두 줄이 겹쳐 보였음) + 같은 글자 줄은 한 번만(ASS 레이어 0·1 에 같은 문장을 두는 팬자막이 두 번 보였음)
            const _live = _hits.length > 1 ? _hits.filter(c => t < c.end) : _hits;
            const _txt = [], _seen = new Set();
            for (const c of (_live.length ? _live : _hits.slice(0, 1))) { const k = String(c.text).replace(/<[^>]*>/g, '').trim(); if (_seen.has(k)) continue; _seen.add(k); _txt.push(c.text); }
            const found = _txt.join('<br>');
            subOverlay.innerHTML = found;
        });
        
        // === 자막 파서 (SRT, VTT, SMI) ===
        // ★ (2026-10-29 20:12, 23차 점검) 태그·엔티티 처리를 앱 화면(app.js _subtitleHtml, 21차)과 같게 —
        //   ① '<' 바로 뒤가 이름(또는 VTT 시간 숫자)일 때만 태그로 지움(종전엔 'a < b > c' 의 글자까지 지웠음)
        //   ② 엔티티를 풂(종전엔 &hellip; &#9834; 등이 '&hellip;' 글자 그대로 보였음). DOMParser 문서는 화면에 붙지 않아 실행·로드 없음.
        //   이후 종전대로 전부 escape 하므로 화면에 HTML 로 들어가는 것은 없음
        function subStripTags(s) {
            return String(s).replace(/<\/?[a-z][a-z0-9.]*\b[^>]*>/gi, '').replace(/<\/?\d[^>]*>/g, '');
        }
        function subDecodeEnt(s) {
            if (s.indexOf('&') === -1) return s;
            try {
                const b = new DOMParser().parseFromString('<!doctype html><body>' + s.replace(/</g, '&lt;').replace(/\n/g, '\uE002'), 'text/html').body;
                return b ? b.textContent.replace(/\uE002/g, '\n') : s;
            } catch (e) { return s; }
        }
        function parseSubtitle(text, ext) {
            if (ext === 'vtt' || ext === 'srt') return parseSrt(text);
            if (ext === 'smi' || ext === 'sami') return parseSmi(text);
            if (ext === 'ass' || ext === 'ssa') return parseAss(text);
            return parseSrt(text);
        }
        
        function parseSrt(text) {
            const cues = [];
            const blocks = text.replace(/\r/g, '').split(/\n\n+/);
            for (const block of blocks) {
                const lines = block.trim().split('\n');
                for (let i = 0; i < lines.length; i++) {
                    const m = lines[i].match(/(?:(\d{1,2}):)?(\d{2}):(\d{2})[.,](\d{3})\s*-->\s*(?:(\d{1,2}):)?(\d{2}):(\d{2})[.,](\d{3})/);   // ★ (2026-11-01 09:50, 38차 점검) WebVTT 는 시(時)를 생략할 수 있는데(00:01.000) h:mm:ss.ttt 만 받아 cue 0개였음 → 시는 선택
                    if (m) {
                        const start = (+m[1] || 0)*3600 + +m[2]*60 + +m[3] + +m[4]/1000;
                        const end = (+m[5] || 0)*3600 + +m[6]*60 + +m[7] + +m[8]/1000;
                        // 보안: HTML 태그 제거 후 엔티티 이스케이프 (XSS 방어)
                        let txt = subDecodeEnt(subStripTags(lines.slice(i+1).join('\n'))).trim();
                        if (txt) {
                            txt = txt
                                .replace(/&/g, '&amp;')
                                .replace(/</g, '&lt;')
                                .replace(/>/g, '&gt;')
                                .replace(/"/g, '&quot;')
                                .replace(/'/g, '&#39;')
                                .replace(/\n/g, '<br>');
                            cues.push({ start, end, text: txt });
                        }
                        break;
                    }
                }
            }
            return cues;
        }
        
        function parseSmi(text) {
            const cues = [];
            // CRLF 정규화 (Windows 자막 파일 대응)
            text = text.replace(/\r\n/g, '\n').replace(/\r/g, '\n');
            // ★ (2026-11-01 09:50, 38차 점검) 'Start = 1000'·'Start="1000"'·'Start=1000 End=…'·<P> 없는 SYNC 를 못 읽었음(탐색기는 공백은 읽음) → 공백·따옴표·다른 속성 허용, <p> 는 선택
            const regex = /<sync\b[^>]*?\bstart\s*=\s*["']?(\d+)["']?[^>]*>\s*(?:<p[^>]*>)?([\s\S]*?)(?=<sync|$)/gi;
            // 1단계: 모든 sync를 (ms, text) 형태로 수집 — 빈 자막도 OFF 신호로 보존
            const syncs = [];
            let m;
            while ((m = regex.exec(text)) !== null) {
                const ms = parseInt(m[1]);
                let txt = subDecodeEnt(subStripTags(m[2].replace(/<br\s*\/?>/gi, '\n')).replace(/&nbsp;/gi, ' ')).replace(/\u00a0/g, ' ').replace(/\n[ \t]+\n/g, '\n\n').replace(/\n{2,}/g, '\n').trim();
                const isEmpty = !txt || /^\s*$/.test(txt);
                if (!isEmpty) {
                    // XSS 방어 (HTML 이스케이프) + \n → <br>
                    txt = txt
                        .replace(/&/g, '&amp;')
                        .replace(/</g, '&lt;')
                        .replace(/>/g, '&gt;')
                        .replace(/"/g, '&quot;')
                        .replace(/'/g, '&#39;')
                        .replace(/\n/g, '<br>');
                    syncs.push({ ms, text: txt });
                } else {
                    // 빈 자막 = SMI의 자막 OFF 신호. cue로는 만들지 않지만 endTime 계산엔 사용
                    syncs.push({ ms, text: '' });
                }
            }
            // 2단계: 시간순 정렬 후 cue 생성 — 빈 자막은 endTime 역할만
            syncs.sort((a, b) => a.ms - b.ms);
            // ★ (2026-11-02 14:34, 44차 점검) 같은 시각 블록 합치기 — 두 언어 자막(같은 Start 의 KRCC·ENCC 블록)은 앞 블록이 길이 0 이 되어 사라졌음 → 같은 ms 는 <br> 로 이어 한 블록으로
            for (let i = syncs.length - 1; i > 0; i--) {
                if (syncs[i].ms === syncs[i - 1].ms) {
                    syncs[i - 1].text = [syncs[i - 1].text, syncs[i].text].filter(Boolean).join('<br>');
                    syncs.splice(i, 1);
                }
            }
            for (let i = 0; i < syncs.length; i++) {
                if (!syncs[i].text) continue; // 빈 자막은 cue로 만들지 않음
                const start = syncs[i].ms / 1000;
                // 다음 sync(빈 자막 포함)의 ms를 endTime으로 사용 — 빈 자막이 자막 OFF 시점이 됨
                const endMs = (i + 1 < syncs.length) ? syncs[i + 1].ms : syncs[i].ms + 5000;
                const end = endMs / 1000;
                cues.push({ start, end, text: syncs[i].text });
            }
            return cues;
        }
        
        function parseAss(text) {
            const cues = [];
            text = text.replace(/\r\n/g, '\n').replace(/\r/g, '\n');
            const lines = text.split('\n');
            for (const line of lines) {
                if (!line.startsWith('Dialogue:')) continue;
                const parts = line.substring(9).split(',');
                if (parts.length < 10) continue;
                const start = assTime(parts[1].trim());
                const end = assTime(parts[2].trim());
                // 보안: ASS 스타일 태그 {...} 제거 + HTML 태그 제거 (XSS 방어) + \N → <br>
                let txt = subDecodeEnt(subStripTags(parts.slice(9).join(',')
                    .replace(/\{[^}]*\}/g, '')))
                    .trim();
                // HTML 특수문자 이스케이프 후 \N → <br>
                txt = txt
                    .replace(/&/g, '&amp;')
                    .replace(/</g, '&lt;')
                    .replace(/>/g, '&gt;')
                    .replace(/"/g, '&quot;')
                    .replace(/'/g, '&#39;')
                    .replace(/\\N/gi, '<br>');
                if (txt) cues.push({ start, end, text: txt });
            }
            return cues;
        }
        
        function assTime(s) {
            const m = s.match(/(\d+):(\d{2}):(\d{2})[.](\d{2})/);
            return m ? +m[1]*3600 + +m[2]*60 + +m[3] + +m[4]/100 : 0;
        }
        
        // 서버에서 찾은 자막 자동 로드
        <?php if (!empty($autoSubtitles)): ?>
        (function() {
            // ★ (2026-11-04 01:37, 54차 점검) 자막 데이터는 여기 한 곳만 출력하고 트랜스코딩 전환 때 자막 재적용도 window._shareAutoSubs 로 같이 씀(종전엔 두 곳에 같은 내용 — 재현)
            const autoSubs = window._shareAutoSubs = <?= json_encode($autoSubtitles, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
            if (autoSubs.length > 0) {
                // ★ (2026-10-08) 고르는 순서 — 서버 순위(이름 같음 먼저) + 이 브라우저가 기억한 언어(⚙ 에서 고른 것, 잘 맞는 자막 안에서) + 순위가 같으면 한국어 먼저(탐색기와 같음)
                const _vb = <?= json_encode(isset($videoBase) ? (string)$videoBase : '', JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
                let _pref = '';
                try { _pref = localStorage.getItem('fs_sub_lang') || ''; } catch (e) { _pref = ''; }
                const _ord = autoSubs.map((x, i) => {
                    const r = Number.isFinite(x.rank) ? x.rank : 0;
                    const lg = _shareSubLang(x.name, _vb);
                    return { x, i, r, g: r <= 2 ? 0 : 1, m: (_pref && lg === _pref) ? 0 : 1, ko: lg === 'ko' ? 0 : 1 };
                });
                _ord.sort((a, b) => (a.g - b.g) || (a.m - b.m) || (a.r - b.r) || (a.ko - b.ko) || (a.i - b.i));
                _shareSubList = _ord.map((o) => o.x);
                _shareSubIdx = 0;
                _shareSubVB = _vb;
                let sub = _shareSubList[0]; // 첫 번째 자막 사용
                subCues = parseSubtitle(sub.content, sub.ext);
                // ★ (2026-11-12 14:21, 98차 SUB-2) 첫 자막이 깨졌거나 비었으면(cue 0개) 다음 자막부터 차례로 — 처음 cue 가 나온 것을 쓰고 그 번호를 기억(탐색기 2026-10-08 과 같은 규칙). 종전엔 정상 자막이 있어도 자막이 없고 ⚙ '자막 파일' 줄도 사라졌음(재현). 모두 깨졌으면 종전처럼 자막 없음
                for (let _k = 1; subCues.length === 0 && _k < _shareSubList.length; _k++) { const _c = parseSubtitle(_shareSubList[_k].content, _shareSubList[_k].ext); if (_c.length > 0) { sub = _shareSubList[_k]; subCues = _c; _shareSubIdx = _k; } }
                if (subCues.length > 0 && subOverlay) {
                    _updateTrackElement(); // iOS 전체화면용 track 생성
                }
                // ★ (2026-10-08) '자막 있음' 알림 — 처음 재생이 시작될 때 한 번(탐색기와 같음, 음량 표시 자리 1.5초). 서버가 자동으로 찾은 자막만:
                //   그 전에 보는 사람이 자막 파일을 직접 골랐으면(그쪽은 원래 '✅ 파일명' 을 띄움) 띄우지 않는다. 트랜스코딩 전환 때 다시 넣는 자막도 다시 안 띄움.
                if (subCues.length > 0 && player) {
                    player.addEventListener('playing', () => {
                        try {
                            if (_subFromUser || _shareSubPicked || subCues.length === 0) return;
                            if (!window.FSVideoSkin || typeof window.FSVideoSkin.showMessage !== 'function') return;
                            const _lbl = subEnabled ? <?= json_encode(__('sub_osd_found', '자막'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?> : <?= json_encode(__('sub_osd_found_off', '자막 있음(꺼짐)'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
                            const _cur = (_shareSubList && _shareSubList[_shareSubIdx]) || sub;   // ★ (2026-10-08) 재생 전에 ⚙ 에서 바꿨으면 지금 자막 이름으로
                            window.FSVideoSkin.showMessage(document.getElementById('player-wrap'), _lbl + ': ' + (_cur.name || ''), { icon: 'cc', off: !subEnabled, ms: 1500 });
                        } catch (x) {}
                    }, { once: true });
                }
            }
        })();
        <?php endif; ?>
    })();

        // ★ (2026-09-23) 동영상 새 껍데기(FSVideoSkin) — 공유 페이지 연결. 기본 켜짐(?vskin=0 으로 끔).
        //   탐색기와 같은 부품을 쓰고, 기존 버튼(#player-controls)을 '대신 눌러준다'.
        //   스트리밍(트랜스코딩·HLS)에는 붙지 않으며 재생 중 바뀌면 스스로 물러난다.
        (function () {
            // ★ (2026-09-23) 이 코드는 위 메인 함수 **밖**에 있다 — 그 안의 player·subCues 등은 보이지 않는다.
            //   (처음엔 그 변수들을 그대로 써서 실제 페이지에선 첫 줄에서 '정의되지 않음' 오류로 멈췄다)
            //   영상은 직접 찾고, 자막 상태는 window._shareSubState 창구로 읽는다.
            const player = document.getElementById('stream-player');
            const wrap = document.getElementById('player-wrap');
            // <video> 에만 붙인다(음악 공유의 #stream-player 는 <audio>) — 방어용
            if (!player || player.tagName !== 'VIDEO' || !wrap || !window.FSVideoSkin) { if (wrap) wrap.classList.remove('fsvs-pending'); return; }   // ★ (2026-10-12) 스킨 없으면 원래 버튼 그대로
            // ★ (2026-09-23) 기본 켜짐 — ?vskin=0 으로 끄고(기억) ?vskin=1 로 다시 켠다. 저장소를 못 쓰면 켜짐.
            const enabled = () => {
                try {
                    const q = new URLSearchParams(window.location.search).get('vskin');
                    if (q === '0') localStorage.setItem('fs_vskin', '0');
                    if (q === '1') localStorage.removeItem('fs_vskin');
                    return localStorage.getItem('fs_vskin') !== '0';
                } catch (e) { return true; }
            };
            const byId = (id) => document.getElementById(id);
            const shown = (b) => !!(b && b.style.display !== 'none');
            // 스트리밍 판별: 처음부터 트랜스코딩(has-initial-overlay) 이거나, 소스가 변환 주소·HLS(blob)일 때
            const isStreaming = () => {
                const src = player.currentSrc || player.getAttribute('src') || '';
                return wrap.classList.contains('has-initial-overlay') || /[?&](transcode|hls)=1/.test(src) || src.indexOf('blob:') === 0;
            };
            const SUB = { 'size-down': 'btn-sub-down', 'size-up': 'btn-sub-up', 'pos-up': 'btn-sub-pos-up', 'pos-down': 'btn-sub-pos-down',
                          'sync-down': 'btn-sub-sync-down', 'sync-up': 'btn-sub-sync-up', 'sync-reset': 'btn-sub-sync-reset' };
            // ★ (2026-09-24) 일반 재생 중 다국어 음성(펜닐 지시 — 4번 '나'). 탐색기(app.js _fsvsNativeAudio)와 같은 규칙:
            //   사파리는 audioTracks 로 즉시 전환, 그 밖의 브라우저는 그 음성으로 스트리밍 전환(보던 위치부터) —
            //   공유의 기존 '스트리밍으로 전환'처럼 force_transcode=1 로 다시 열고(autoplay=1 이면 변환 자동 시작),
            //   음성 번호·위치는 fs_audio·fs_seek 로 넘겨 startTranscode 가 변환 주소에 붙인다.
            //   음성 이름은 서버 정보(transcodeUrl + &info=1 — ffmpeg 로 읽기만 함)로 공유 음성 상자와 같은 모양.
            const fsvsAudio = { info: null, req: false };
            const fsvsPrefetchAudio = () => {
                try {
                    if (fsvsAudio.req || (isStreaming() && !player._directOn) || !player.dataset.transcodeUrl) return;   // ★ (2026-09-30) 빠른 시작 중도
                    const src = player.currentSrc || player.getAttribute('src') || '';
                    if (src.indexOf('blob:') === 0 && !player._directOn) return;
                    fsvsAudio.req = true;
                    fetch(player.dataset.transcodeUrl + '&info=1', { credentials: 'same-origin' })
                        .then((r) => (r.ok ? r.json() : null))
                        .then((d) => { fsvsAudio.info = (d && Array.isArray(d.audio_tracks)) ? d.audio_tracks : []; })
                        .catch(() => {});
                } catch (e) {}
            };
            window._shareFsvsPrefetch = fsvsPrefetchAudio;   // ★ (2026-09-30) 빠른 시작이 준비되면 부른다(음성 2개 이상)
            const fsvsNativeAudio = () => {
                // ★ (2026-09-30) 일반재생 빠른 시작 중 — 조각엔 고른 음성 하나만 담기므로 서버 음성 목록(순서 = 서버 a=번호)으로 보여 주고
                //   고르면 그 음성으로 다시 붙인다(_shareDirectSwitch — 보던 위치·재생 상태 유지).
                if (player._directOn) {
                    const ds = fsvsAudio.info;
                    if (!ds || ds.length < 2) return null;
                    const curA = player._dsAudio || 0;
                    return {
                        tracks: ds.map((t, i) => ({ label: [t.language, t.codec, t.channels, t.title].filter(Boolean).join(' · ') || ('Track ' + (i + 1)), on: i === curA })),
                        select: (i) => { if (i !== (player._dsAudio || 0) && typeof window._shareDirectSwitch === 'function') window._shareDirectSwitch(i); }
                    };
                }
                const srv = fsvsAudio.info, at = player.audioTracks;
                const safari = !!(at && at.length >= 2);
                const n = safari ? at.length : (srv ? srv.length : 0);
                if (n < 2) return null;
                const label = (i) => {
                    const s = (srv && srv.length === n) ? srv[i] : null;
                    if (s) return [s.language, s.codec, s.channels, s.title].filter(Boolean).join(' · ') || ('Track ' + (i + 1));
                    const t = safari ? at[i] : null;
                    return (t && (t.label || t.language)) || ('Track ' + (i + 1));
                };
                let cur = 0;
                if (safari) { for (let i = 0; i < at.length; i++) { if (at[i].enabled) { cur = i; break; } } }
                const tracks = [];
                for (let i = 0; i < n; i++) tracks.push({ label: label(i), on: i === cur });
                return {
                    tracks,
                    select: (i) => {
                        if (safari) { for (let k = 0; k < at.length; k++) at[k].enabled = (k === i); return; }
                        const tr = srv && srv[i]; const idx = tr ? parseInt(tr.index, 10) : NaN;
                        if (!isFinite(idx) || idx < 0) return;
                        const t = player.currentTime || 0;
                        const u = new URL(window.location.href);
                        u.searchParams.set('force_transcode', '1');
                        u.searchParams.set('autoplay', '1');
                        u.searchParams.set('fs_audio', String(idx));
                        if (t > 1) u.searchParams.set('fs_seek', t.toFixed(2)); else u.searchParams.delete('fs_seek');
                        try { player.pause(); } catch (e) {}
                        window.location.href = u.toString();
                    }
                };
            };
            const ctx = {
                // ★ (2026-10-02) 재생바 미리보기 장면 주소(스킨 fsvs-seekprev) — 영상 태그의 data-frame-url(스트리밍 주소 + &vf=). 서버는 공유 검증을 모두 거친다.
                frameUrl: (sec) => (player.dataset.frameUrl ? player.dataset.frameUrl + Math.max(0, Math.floor(sec || 0)) : null),
                // ★ (2026-10-02) 재생바 미리보기 장면 묶음 주소 — 영상 태그의 data-frames-url(스트리밍 주소 + &vfs=). 서버는 공유 검증을 모두 거친다.
                framesUrl: (secs) => (player.dataset.framesUrl ? player.dataset.framesUrl + (Array.isArray(secs) ? secs : []).map((x) => Math.max(0, Math.floor(x || 0))).join(',') : null),
                // ★ (2026-10-09) 재생바 미리보기용 키프레임 시각 목록 주소 — 영상 태그의 data-keys-url(스트리밍 주소 + &vk=1). 서버는 공유 검증을 모두 거친다.
                //   mp4·m4v·mov 일 때만 태그에 넣는다(재검토 — 다른 형식은 서버가 '해당 없음'만 답하므로 요청하지 않게).
                keyTimesUrl: () => (player.dataset.keysUrl || null),
                nativeAudio: () => ((isStreaming() && !player._directOn) ? null : fsvsNativeAudio()),   // ★ (2026-09-30) 빠른 시작 중에도
                isStreaming,
                timeOffset: () => player._qualitySeekOffset || 0,
                knownDuration: () => player._knownDuration || 0,
                setSpeed: (v) => { const b = document.querySelector('#player-controls [data-speed="' + v + '"]'); if (b) b.click(); else player.playbackRate = v; },
                toggleLoop: () => { const b = byId('btn-video-loop'); if (b) b.click(); },
                isLoop: () => !!player.loop,
                abVisible: () => shown(byId('btn-video-ab')),
                clickAb: () => { const b = byId('btn-video-ab'); if (b) b.click(); },
                abState: () => (typeof window._shareAbState === 'function' ? window._shareAbState() : {}),
                hasCc: () => { const st = window._shareSubState ? window._shareSubState() : null; return !!(st && st.has) && !!byId('btn-sub-toggle'); },
                toggleCc: () => { const b = byId('btn-sub-toggle'); if (b) b.click(); },
                ccOn: () => { const st = window._shareSubState ? window._shareSubState() : null; return st ? st.on : true; },
                subAct: (name) => { const b = byId(SUB[name]); if (b) b.click(); },
                subSync: () => { const st = window._shareSubState ? window._shareSubState() : null; return st ? st.sync : 0; },
                subTracks: () => (window._shareSubTracks ? window._shareSubTracks() : null),   // ★ (2026-10-08) ⚙ 자막 파일 고르기
                menuSheet: true,   // ★ (2026-11-12 10:09, 96차 펜닐 요청 VSET-A) 설정 창이 플레이어 안에 안 들어가면 '아래에서 올라오는 시트'(fs-video-skin fitSheetA) — 공유 페이지만
                // ★ (2026-10-08) 설정 창이 플레이어 안에 안 들어가면 플레이어 위 빈 곳(창 위쪽까지 보이는 만큼)까지 펼쳐도 됨 — 전체화면이면 0
                menuRoomAbove: () => {
                    if (document.fullscreenElement || document.webkitFullscreenElement) return 0;
                    const r = wrap.getBoundingClientRect();
                    return Math.max(0, Math.floor(r.top) - 8);
                },
                hasPip: () => shown(byId('btn-pip')),
                togglePip: () => { const b = byId('btn-pip'); if (b) b.click(); },
                toggleFs: () => { const b = byId('btn-fullscreen'); if (b) b.click(); },
                // ★ (2026-09-23) 다국어 음성(share-audio-select)도 ⚙ 로 — 음성이 2개 이상일 때만 기존 코드가 만든다
                selects: () => [byId('share-quality-select'), byId('share-playback-mode'), byId('share-audio-select')].filter((s) => s && s.options && s.options.length > 1),
                // ★ (2026-09-23) 이전·다음 영상 — 폴더 공유에서 영상이 2개 이상일 때(목록 버튼이 있을 때)만.
                //   페이지의 기존 이전·다음 링크(#share-track-prev/next)로 이동한다.
                hasList: () => !!byId('share-pl-toggle-btn'),
                canPrev: () => !!byId('share-track-prev'),
                canNext: () => !!byId('share-track-next'),
                goPrev: () => { const a = byId('share-track-prev'); if (a && a.href) window.location.href = a.href; },
                goNext: () => { const a = byId('share-track-next'); if (a && a.href) window.location.href = a.href; }
            };
            const tryAttach = () => {
                try {
                    // ★ (2026-09-23) 스트리밍에도 붙는다. 단 첫 화면의 '변환 시작' 덮개가 있는 동안엔 붙지 않는다
                    //   (덮개를 눌러야 변환이 시작되므로, 그 위를 덮으면 재생을 시작할 수 없다).
                    if (!enabled() || wrap.classList.contains('has-initial-overlay')) { window.FSVideoSkin.detach(wrap); if (!enabled()) wrap.classList.remove('fsvs-pending'); return; }   // ★ (2026-10-12) 꺼 두면 원래 버튼 그대로
                    if (!wrap._fsvs) window.FSVideoSkin.attach({ video: player, wrap: wrap, ctx: ctx });
                } catch (e) { wrap.classList.remove('fsvs-pending'); }   // ★ (2026-10-12) 붙이기 실패 시 가운데 버튼이 숨은 채 남지 않게
            };
            tryAttach();
            // ★ (2026-10-12) fsvs-pending 안전장치 — 5초가 지나도 스킨이 안 붙었으면 표시를 떼서 원래 가운데 버튼이 보이게.
            //   '변환 시작' 덮개가 있는 동안은 덮개가 가운데를 가리고, 덮개를 누르면 곧바로 붙으므로 그때는 떼지 않는다.
            setTimeout(function () {
                try { if (!wrap.classList.contains('fsvs-on') && !wrap.classList.contains('has-initial-overlay')) wrap.classList.remove('fsvs-pending'); } catch (e) {}
            }, 5000);
            // 트랜스코딩 → 일반 재생으로 되돌아온 경우 다시 붙인다(떼어지는 쪽은 부품이 스스로 감시)
            player.addEventListener('loadedmetadata', tryAttach);
            player.addEventListener('play', tryAttach);   // 덮개를 눌러 변환이 시작된 뒤 붙는다
            // ★ (2026-09-24) 일반 재생이면 음성 목록을 미리 받아 둔다(정보만 — 변환 안 함). 공유 쪽은 페이지당 영상 하나.
            if (!wrap.classList.contains('has-initial-overlay')) fsvsPrefetchAudio();
            // ★ (2026-09-23) '변환 시작' 덮개가 사라지는 **즉시** 붙인다(펜닐 제보: 공유 트랜스코딩에서 기존 조작 줄이 보임).
            //   [원인] 변환 시작을 누르면 기존 코드가 덮개를 지우고 기존 조작 줄(#player-controls)을 보이게 하는데(startTranscode),
            //   스킨은 재생 신호(play)를 기다렸다가 붙어서 변환 준비 동안 — 자동 재생이 막히면 계속 — 기존 조작 줄이 보였다.
            //   일반 재생은 덮개가 없어 처음부터 붙으므로 안 보였다. 덮개 클래스가 빠지는 순간을 지켜보다 한 번 붙이고 감시를 끝낸다.
            if (wrap.classList.contains('has-initial-overlay') && typeof MutationObserver !== 'undefined') {
                try {
                    const _ovWatch = new MutationObserver(() => {
                        if (!wrap.classList.contains('has-initial-overlay')) { _ovWatch.disconnect(); tryAttach(); }
                    });
                    _ovWatch.observe(wrap, { attributes: true, attributeFilter: ['class'] });
                } catch (e) {}
            }
        })();
    </script>
    <?php endif; ?>
    <?php endif; ?>

    <?php if ($pageSubFile !== null && $folderTrackTotal !== null && $folderTrackTotal >= 2 && !empty($folderTracks)): ?>
    <script nonce="<?= $cspNonce ?>">
    /* ★ 폴더 stream sub-file: 사이드 플레이리스트 패널 토글 (팟플레이어 스타일)
       ★ 동영상 2개 이상일 때만 작동 (펜닐 v5.8.1e) */
    (function() {
        const panel = document.getElementById('share-playlist-panel');
        const toggleBtn = document.getElementById('share-pl-toggle-btn');
        const closeBtn = document.getElementById('share-pl-close');
        const body = document.getElementById('share-pl-body');
        if (!panel || !toggleBtn) return;

        const STORAGE_KEY = 'share_playlist_panel_open';
        // ★ 사이드 패널 스크롤 위치 임시 저장 (펜닐님 결정 옵션 B)
        //   - 트랙 클릭 직전: 현재 스크롤 위치 sessionStorage 저장
        //   - 새 페이지 로드 시: 저장된 위치 복원 (없으면 가운데 — 첫 진입)
        //   - 사용 후 즉시 삭제 → 다음 첫 진입(브라우저 닫고 다시 열기 등) 시 가운데
        const SCROLL_POS_KEY = 'share_playlist_panel_scroll';

        function openPanel(skipScrollAdjust) {
            panel.classList.add('open');
            panel.setAttribute('aria-hidden', 'false');
            toggleBtn.classList.add('active');
            try { sessionStorage.setItem(STORAGE_KEY, '1'); } catch (e) {}
            // ★ 첫 로드 시만 스크롤 위치 적용 (토글로 열 때는 DOM 그대로 → 위치 자동 유지)
            if (!skipScrollAdjust) {
                applyScrollPosition();
            }
            // display:none → flex 직후 layout 적용 대기 (rAF로 다음 프레임 보장)
            requestAnimationFrame(function() {
                checkCurrentTrackOverflow();
            });
        }
        function closePanel() {
            panel.classList.remove('open');
            panel.setAttribute('aria-hidden', 'true');
            toggleBtn.classList.remove('active');
            try { sessionStorage.setItem(STORAGE_KEY, '0'); } catch (e) {}
        }
        // ★ 사용자 스크롤 감지 플래그 (펜닐 v5.8.1e — OFF→ON 토글 시 가운데 이동 여부 판단)
        //   사용자가 한 번이라도 스크롤하면 토글 ON 시 위치 보존, 안 했으면 가운데로
        //   페이지 로드 시 false로 시작 → scrollToCurrentTrack()도 scroll 이벤트 발생시키므로 등록은 setTimeout 50ms 지연
        let _userScrolled = false;
        if (body) {
            setTimeout(function() {
                body.addEventListener('scroll', function() {
                    _userScrolled = true;
                }, { passive: true });
            }, 50);
        }
        
        function togglePanel() {
            if (panel.classList.contains('open')) closePanel();
            else {
                // ★ OFF→ON 토글 시 사용자가 스크롤 안 했으면 가운데 이동 (펜닐 v5.8.1e)
                //   기존 동작 보존: 사용자가 스크롤한 후 OFF→ON은 위치 유지
                if (!_userScrolled) {
                    openPanel(false);  // skipScrollAdjust=false → applyScrollPosition() 호출
                } else {
                    openPanel(true);   // 위치 유지
                }
            }
        }
        // ★ 스크롤 위치 적용 (sessionStorage 우선, 없으면 가운데 — 펜닐님 결정 옵션 B)
        function applyScrollPosition() {
            if (!body) return;
            try {
                const savedScroll = sessionStorage.getItem(SCROLL_POS_KEY);
                if (savedScroll !== null) {
                    // 트랙 전환으로 새 페이지 로드 → 이전 스크롤 위치 복원
                    body.scrollTop = parseInt(savedScroll, 10) || 0;
                    sessionStorage.removeItem(SCROLL_POS_KEY);  // 1회용 — 다음 첫 진입 시 가운데
                } else {
                    // 첫 진입(저장 없음) → 재생 중 트랙 가운데 스크롤
                    scrollToCurrentTrack();
                }
            } catch (e) {}
        }
        function scrollToCurrentTrack() {
            if (!body) return;
            const cur = body.querySelector('.share-pl-item.current');
            if (cur) {
                // body 기준 상대 위치 — 부드럽게 스크롤
                try {
                    const offset = cur.offsetTop - body.offsetTop - (body.clientHeight / 2) + (cur.clientHeight / 2);
                    body.scrollTop = Math.max(0, offset);
                } catch (e) {}
            }
        }
        // ★ 트랙 클릭 시 현재 스크롤 위치 저장 (페이지 이동 직전 — 다음 페이지에서 복원)
        if (body) {
            body.addEventListener('click', function(e) {
                const item = e.target.closest('.share-pl-item');
                if (!item) return;
                try {
                    sessionStorage.setItem(SCROLL_POS_KEY, String(body.scrollTop));
                } catch (e) {}
                // <a> 기본 동작(href 이동) 그대로 진행 → 새 페이지 로드 → openPanel → applyScrollPosition
            });
        }
        // ★ 재생 중 트랙 제목이 컨테이너 폭 초과 시 마퀴 활성화 (is-overflow 클래스)
        //    펜닐님 결정: current 트랙만 마퀴, 다른 트랙은 ellipsis 유지
        function checkCurrentTrackOverflow() {
            if (!body) return;
            try {
                const cur = body.querySelector('.share-pl-item.current');
                if (!cur) return;
                const nameEl = cur.querySelector('.pl-name');
                const innerEl = cur.querySelector('.pl-name-inner');
                if (!nameEl || !innerEl) return;
                // 측정 전: is-overflow 제거하고 자연 폭 측정
                innerEl.classList.remove('is-overflow');
                // ★ 모든 animation 속성 리셋
                innerEl.style.removeProperty('animation');
                innerEl.style.removeProperty('animation-name');
                innerEl.style.removeProperty('animation-duration');
                innerEl.style.removeProperty('animation-timing-function');
                innerEl.style.removeProperty('animation-iteration-count');
                // scrollWidth = 텍스트 자연 폭, clientWidth = 컨테이너 가용 폭
                const textW = innerEl.scrollWidth;
                const boxW = nameEl.clientWidth;
                if (textW > boxW + 1) {
                    // 마퀴 시간: 텍스트 폭 + 컨테이너 폭(=padding-left:100%) 기준 — 픽셀당 ~25ms (대략 40px/sec)
                    const totalPx = textW + boxW;
                    const dur = Math.max(8, Math.min(30, Math.round(totalPx / 40)));
                    // ★ 개별 속성으로 !important 설정 — shorthand는 :hover paused 무시함
                    innerEl.style.setProperty('animation-name', 'share-pl-marquee', 'important');
                    innerEl.style.setProperty('animation-duration', dur + 's', 'important');
                    innerEl.style.setProperty('animation-timing-function', 'linear', 'important');
                    innerEl.style.setProperty('animation-iteration-count', 'infinite', 'important');
                    innerEl.classList.add('is-overflow');
                }
            } catch (e) { /* 무시 */ }
        }

        toggleBtn.addEventListener('click', function(e) {
            e.preventDefault();
            togglePanel();
        });
        if (closeBtn) {
            closeBtn.addEventListener('click', function(e) {
                e.preventDefault();
                closePanel();
            });
        }
        
        // ★ 자동 다음 재생 토글 버튼 (v5.8.1g — 펜닐님 결정: sessionStorage 세션 한정, 기본 ON)
        //   sessionStorage 'share_auto_next' : '1' = ON (기본), '0' = OFF
        //   ended 핸들러에서 이 값 체크 (라인 위쪽 player.addEventListener('ended', ...))
        const AUTONEXT_KEY = 'share_auto_next';
        const autonextBtn = document.getElementById('share-pl-autonext');
        if (autonextBtn) {
            // 초기 상태 — 없으면 ON 기본
            // ★ (2026-11-01 09:49, 38차 점검) 이것만 try 밖이라 사이트 데이터를 막은 브라우저에선 SecurityError 로 이 블록 뒤 초기화(자동 다음 버튼·첫 진입 열기·Esc·창 크기)가 모두 멈췄음 → try 안으로, 못 읽으면 기본 ON
            let _initOn = true;
            try { _initOn = (sessionStorage.getItem(AUTONEXT_KEY) ?? '1') === '1'; } catch (e) {}
            autonextBtn.classList.toggle('on', _initOn);
            autonextBtn.setAttribute('aria-pressed', _initOn ? 'true' : 'false');
            autonextBtn.addEventListener('click', function(e) {
                e.preventDefault();
                e.stopPropagation();
                const nowOn = !autonextBtn.classList.contains('on');
                autonextBtn.classList.toggle('on', nowOn);
                autonextBtn.setAttribute('aria-pressed', nowOn ? 'true' : 'false');
                try { sessionStorage.setItem(AUTONEXT_KEY, nowOn ? '1' : '0'); } catch(e) {}
            });
        }

        // 페이지 로드 시 sessionStorage 상태 복원
        // ★ 펜닐님 결정 (기본값 = 열림): 첫 진입 시 (saved === null) 자동 열림
        //   - saved === '1': 명시적으로 열린 상태 → 열림
        //   - saved === '0': 사용자가 명시적으로 닫음 → 닫힘
        //   - saved === null: 첫 진입 → 자동 열림 (기본값)
        try {
            const saved = sessionStorage.getItem(STORAGE_KEY);
            if (saved !== '0') {
                // '1' 또는 null (첫 진입) → 열림
                openPanel();
            }
        } catch (e) {}

        // ESC 키로 패널 닫기 (전체화면 우선이라 fullscreen 아닐 때만)
        document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape' && panel.classList.contains('open') && !document.fullscreenElement) {
                closePanel();
            }
        });

        // ★ 윈도우 리사이즈 시 마퀴 폭 재측정 (패널 폭이 변할 수 있는 모바일 환경 대응)
        let _resizeTimer = null;
        window.addEventListener('resize', function() {
            if (_resizeTimer) clearTimeout(_resizeTimer);
            _resizeTimer = setTimeout(function() {
                if (panel.classList.contains('open')) checkCurrentTrackOverflow();
            }, 200);
        });
    })();
    </script>
    <?php endif; ?>
<script nonce="<?= $cspNonce ?>">
// ★ (2026-10-04) 동영상 이어 보기 — 공유(로그인 없음 → 이 브라우저에만, localStorage 'fs_vp:토큰', 펜닐 승인).
//   탐색기와 같은 유튜브 방식: 묻지 않고 저장 위치 그대로에서 이어 재생(★ 2026-10-04 5초 앞 → 그대로) + '…부터 이어서 재생 · [처음부터]' 6초. 기준도 서버와 같다(1분 미만 안 함 — ★ 2026-10-04 5분 → 1분 ·
//   5초 전이면 지움(★ 2026-10-04 '5% 와 3분 중 짧은 쪽' → 10초 → 5초) · 90% 넘으면 다 봄으로 지움). 같은 파일인지는 저장 때 길이와 지금 길이(2초 안)로 본다. 공유 기록은 200개까지.
//   트랜스코딩: 시작 함수 두 곳(재생 버튼·일반 재생 실패 대체)이 window._shareVpTc 를 불러 HLS·변환 주소에 seek 와 위치 보정값을 넣는다
//   (음성 변경으로 넘어온 fs_seek 처럼 이미 위치가 있으면 그대로). 일반 재생·빠른 시작: 영상 정보가 준비되면 이동(변환이 시작됐으면 안 함).
//   [처음부터]: 일반 재생은 0초로, 트랜스코딩은 '이번엔 이어 보기 안 함' 표시를 남기고 페이지를 다시 연다.
//   저장: 10초마다 · 일시정지 · 끝 · 페이지 떠남. 이어 보기가 적용되기 전이거나 재생하지 않았으면 저장하지 않는다(기존 위치가 지워지지 않게).
(function () {
    const player = document.getElementById('stream-player');
    if (!player) return;
    let ls = null;
    try { ls = window.localStorage; ls.getItem('fs_vp:probe'); } catch (e) { return; }
    let tok = '', sub = '';
    // ★ (2026-11-04 01:37, 54차 점검) 주소에 file 이 없으면 서버가 자동으로 고른 첫 영상($pageSubFile)으로 — 종전엔 링크로 바로 연 첫 영상이 'fs_vp:토큰'(단일 공유 이름)에
    //   기록돼, 목록의 같은 영상(&file=)에서 이어 보기가 안 됐음(재현). 주소에 file 이 있으면·단일 공유($pageSubFile 없음)는 종전 이름 그대로
    try { const _q = new URLSearchParams(location.search); tok = _q.get('t') || ''; sub = _q.get('file') || <?= json_encode((string)($pageSubFile ?? ''), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_HEX_TAG | JSON_HEX_AMP) ?>; } catch (e) {}
    // ★ (2026-11-11 23:05, 87차 RGR6-N1) 86차 SHP-1 로 주소의 file 이 목록과 맞지 않아 서버가 첫 영상을 고른 경우엔 그 영상($pageSubFile) 이름으로 — 종전엔 주소의 옛 이름으로 읽어, 이름이 바뀐 영상의 이어 보기 위치(0:30)에서 첫 영상이 시작됐음(재현). 그 밖의 경우는 위 줄 그대로
    <?php if (!empty($folderAutoFirstTrack) && isset($_GET['file']) && (string)$_GET['file'] !== '' && (string)($pageSubFile ?? '') !== ''): ?>sub = <?= json_encode((string)$pageSubFile, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;<?php endif; ?>
    if (!tok) return;
    // ★ (2026-10-04) 폴더 공유는 같은 토큰에 &file= 로 여러 영상 — 파일마다 따로(재검토 실측: 같은 길이 영상끼리 다른 영상 위치에서 시작). 단일 파일 공유는 종전 이름 그대로.
    const _id = tok + (sub ? '|' + sub : '');
    const KEY = 'fs_vp:' + _id, SKIP = 'fs_vp_skip:' + _id;
    const st = { consumed: false, tc: false, seekT0: 0, played: false, last: null, sentPos: null, sentAt: 0 };
    try { if (sessionStorage.getItem(SKIP)) { st.consumed = true; sessionStorage.removeItem(SKIP); } } catch (e) {}
    const read = () => { try { const o = JSON.parse(ls.getItem(KEY) || 'null'); return (o && o.pos > 0 && o.dur > 0) ? o : null; } catch (e) { return null; } };
    const fmt = (sec) => { sec = Math.max(0, Math.floor(sec || 0)); const h = Math.floor(sec / 3600), m = Math.floor((sec % 3600) / 60), x = sec % 60; return (h ? h + ':' + String(m).padStart(2, '0') : String(m)) + ':' + String(x).padStart(2, '0'); };
    const T_RES = <?= json_encode(__('vp_resumed', '{time}부터 이어서 재생'), JSON_UNESCAPED_UNICODE) ?>;
    const T_RST = <?= json_encode(__('vp_restart', '처음부터'), JSON_UNESCAPED_UNICODE) ?>;
    const diag = (d) => { try { if (typeof window._diagLog === 'function') window._diagLog('vp', d); } catch (e) {} };
    const toast = (t0, mode) => {
        try {
            const wrap = document.getElementById('player-wrap') || player.parentElement;
            if (!wrap) return;
            const old = wrap.querySelector('.fs-vp-toast'); if (old) old.remove();
            const el = document.createElement('div'); el.className = 'fs-vp-toast'; el.setAttribute('role', 'status');
            const span = document.createElement('span'); span.textContent = T_RES.replace('{time}', fmt(t0));
            const btn = document.createElement('button'); btn.type = 'button'; btn.textContent = T_RST;
            const stop = (e) => { e.stopPropagation(); };
            ['pointerdown', 'pointerup', 'mousedown', 'mouseup', 'touchstart', 'touchend', 'click', 'dblclick'].forEach((ev) => el.addEventListener(ev, stop));
            btn.addEventListener('click', (e) => {
                e.preventDefault(); el.remove(); diag({ ev: 'restart', mode });
                // ★ (2026-11-04 01:37, 54차 점검) reload 대신 같은 주소(# 뒤는 뺌 — 남기면 문서 안 이동만 됨)로 GET 이동 — 비밀번호로 들어온 페이지(POST 응답)에선 reload 가 비밀번호를 다시 POST(크롬·사파리는 '양식 다시 제출' 창)했음(재현)
                if (mode === 'tc') { try { sessionStorage.setItem(SKIP, '1'); } catch (x) {} location.replace(location.href.split('#')[0]); }
                else { try { player.currentTime = 0; } catch (x) {} }
            });
            el.append(span, btn); wrap.appendChild(el);
            setTimeout(() => { try { el.remove(); } catch (x) {} }, 6000);
        } catch (e) {}
    };
    const take = (curDur) => {
        if (st.consumed) return 0;
        st.consumed = true;
        const o = read(); if (!o) return 0;
        if (curDur > 0 && Math.abs(curDur - o.dur) > 2) return 0;   // 길이가 다르면 다른 파일
        const t0 = Math.max(0, o.pos);
        return t0 < 1 ? 0 : t0;   // ★ (2026-10-04) 1초 미만이면 처음부터(알림 없음) — 5~6초에서 끈 영상이 '0:00부터 이어서 재생' 으로 보였다
    };
    // 트랜스코딩 시작 위치 — fallback: 일반 재생이 실패해 넘어올 때(이미 이어 보기로 옮겼으면 지금 위치부터)
    window._shareVpTc = (fallback) => {
        try {
            if (st.tc) return;
            st.tc = true;
            if (/[?&]seek=/.test(player.dataset.hlsUrl || '') || (player._qualitySeekOffset || 0) > 0) { st.consumed = true; return; }
            let t0 = 0;
            if (!st.consumed) t0 = take(0);
            else if (fallback && st.seekT0 > 0) t0 = Math.max(st.seekT0, Number(player.currentTime) || 0);
            if (!(t0 > 0)) return;
            const add = (u) => (u ? String(u).replace(/&seek=[^&]*/g, '') + '&seek=' + t0.toFixed(2) : u);
            if (player.dataset.hlsUrl) player.dataset.hlsUrl = add(player.dataset.hlsUrl);
            if (player.dataset.transcodeUrl) player.dataset.transcodeUrl = add(player.dataset.transcodeUrl);
            player._qualitySeekOffset = t0;
            toast(t0, 'tc'); diag({ ev: 'apply', mode: 'tc', t0: +t0.toFixed(1) });
        } catch (e) {}
    };
    const applyNative = () => {
        try {
            if (st.consumed || st.tc) return;
            if ((player._qualitySeekOffset || 0) > 0 || (player.currentTime || 0) > 3) { st.consumed = true; return; }
            const d = Number(player.duration);
            const t0 = take(isFinite(d) ? d : 0);
            if (t0 > 0) { try { player.currentTime = t0; } catch (e) {} st.seekT0 = t0; toast(t0, 'seek'); diag({ ev: 'apply', mode: 'seek', t0: +t0.toFixed(1) }); }
        } catch (e) {}
    };
    player.addEventListener('loadedmetadata', applyNative);
    // ★ (2026-10-08) 일반재생 빠른 시작이 실패해 원본으로 다시 넣을 때 보던 위치로(위 toNative 가 부름). at: 그때 재생 위치(1초 미만이면 이어 보기 위치).
    window._shareVpReseek = (at) => {
        try {
            const t0 = (Number(at) > 1) ? Number(at) : (Number(st.seekT0) || 0);
            if (!(t0 > 0)) return;
            player.addEventListener('loadedmetadata', () => { try { if ((Number(player.currentTime) || 0) < 1) player.currentTime = t0; } catch (e) {} }, { once: true });
        } catch (e) {}
    };
    // ★ (2026-10-04) 이 모듈은 페이지 끝에서 실행되는데, 일반 재생(preload=metadata)은 그보다 먼저 영상 정보가 준비돼 이벤트를 놓쳤다
    //   (실측: loadedmetadata 118ms · 모듈 228ms, readyState 4) — 이미 준비돼 있으면 바로 한 번(한 번만은 consumed 가 막음).
    if (player.readyState >= 1) applyNative();
    const note = (ended) => {
        try {
            const off = Number(player._qualitySeekOffset) || 0;
            const pos = off + (Number(player.currentTime) || 0);
            let dur = Number(player._knownDuration) || 0;
            if (!(dur > 0)) { const d = Number(player.duration); if (isFinite(d) && d > 0) dur = d + (st.tc ? off : 0); }
            if (dur > 0) st.last = { pos: ended ? dur : Math.min(pos, dur), dur };
        } catch (e) {}
    };
    const prune = () => {
        try {
            const items = [];
            for (let i = 0; i < ls.length; i++) { const k = ls.key(i); if (k && k.indexOf('fs_vp:') === 0) { let at = 0; try { at = (JSON.parse(ls.getItem(k)) || {}).at || 0; } catch (x) {} items.push([k, at]); } }
            if (items.length > 200) { items.sort((a, b) => a[1] - b[1]); items.slice(0, items.length - 200).forEach((x) => ls.removeItem(x[0])); }
        } catch (e) {}
    };
    const save = (why) => {
        try {
            if (!st.played || !st.last || !st.consumed) return;
            const pos = st.last.pos, dur = st.last.dur;
            if (why !== 'ended' && st.sentPos != null && Math.abs(pos - st.sentPos) < 2) return;
            st.sentPos = pos; st.sentAt = Date.now();
            const keep = dur >= 60 && pos >= 5 && pos < 0.9 * dur;
            if (keep) { ls.setItem(KEY, JSON.stringify({ pos: Math.round(pos * 10) / 10, dur: Math.round(dur * 10) / 10, at: Date.now() })); prune(); }
            else ls.removeItem(KEY);
            diag({ ev: 'save', why, pos: +pos.toFixed(1), dur: +dur.toFixed(1), keep });
        } catch (e) {}
    };
    player.addEventListener('playing', () => { st.played = true; if (!st.consumed && !st.tc) st.consumed = true; });
    player.addEventListener('timeupdate', () => { if (!st.played) return; note(); if (!player.paused && Date.now() - st.sentAt >= 10000) save('tick'); });
    player.addEventListener('pause', () => { if (st.played) { note(); save('pause'); } });
    player.addEventListener('ended', () => { if (st.played) { note(true); save('ended'); } });
    window.addEventListener('pagehide', () => { if (st.played) { note(); save('unload'); } });
    document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'hidden' && st.played) { note(); save('hidden'); } });
})();
</script>
</body>
</html>

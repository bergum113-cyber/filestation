<?php
/**
 * 화면 나누기 — 웹하드 두 칸을 좌우로 나란히 (★ 2026-11-30 15:47, 372차, 펜닐 요청 "윈도우 탐색기 드래그 동일 조건으로 a안 b안")
 *
 * - 칸마다 웹하드 화면(index.php?fs_pane=1)을 하나씩 띄운다. 같은 브라우저라 로그인·설정은 같이 쓴다.
 * - 칸 사이 끌어 놓기는 '창 사이 끌어 놓기'(app.js _dnd*)와 같은 길 — 같은 스토리지는 이동, 다른 스토리지는 복사,
 *   Ctrl 은 복사, Shift 는 이동(윈도우 탐색기와 같은 규칙).
 * - 칸 위쪽 막대의 [한 화면으로] 단추(웹하드 도구 막대의 같은 자리 단추)로 돌아간다.
 * - 이 파일은 화면 틀만 그린다. 파일을 읽거나 바꾸는 일은 하지 않는다(모두 각 칸의 웹하드가 api.php 로).
 */
require_once __DIR__ . '/php_version_check.php';
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lang.php';

$currentLang = getLang();

header('Cache-Control: no-cache, must-revalidate');
header('Pragma: no-cache');
header('Expires: 0');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: strict-origin-when-cross-origin');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src 'self'; frame-src 'self'; frame-ancestors 'self'; base-uri 'none'; form-action 'none';");

// 로그인 전이면 첫 화면으로(로그인·자동 로그인·SSO 는 index.php 가 처리) — 두 칸에 로그인 창이 따로 뜨지 않게
$auth = new Auth();
$ok = $auth->isLoggedIn();
if (!$ok && method_exists($auth, 'checkRememberToken') && $auth->checkRememberToken()) {
    $ok = true;
    $auth->isLoggedIn();   // index.php 와 같게 — 토큰으로 연 세션을 세션 목록에 기록
}
if (!$ok) {
    header('Location: index.php');
    exit;
}
$title = $currentLang === 'en' ? 'FileStation — Split view' : 'FileStation — 화면 나누기';
?><!DOCTYPE html>
<html lang="<?php echo htmlspecialchars($currentLang); ?>">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?php echo htmlspecialchars($title); ?></title>
<style>
html, body { margin: 0; height: 100%; overflow: hidden; background: #888; }
body { display: flex; }
iframe { flex: 1 1 0; min-width: 0; height: 100%; border: 0; background: #fff; }
iframe + iframe { margin-left: 3px; }
</style>
</head>
<body>
<iframe src="index.php?fs_pane=1" title="1"></iframe>
<iframe src="index.php?fs_pane=1" title="2"></iframe>
</body>
</html>

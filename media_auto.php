<?php
// ★ (2026-12-18 08:33, 650차 펜닐 요청 '인터넷 정보 받기 — 자동으로 다 되었으면' · 펜닐 결정: 서버가 알아서 · 30분마다)
//   서버가 자기 자신에게만 보내는 요청(30분마다 자동 다시 읽기·인터넷 정보 받기 — api/MediaAuto.php). 비밀 열쇠가 맞고 서버 자신에게서 온 요청만 받음(아니면 404)
define('MEDIA_AUTO_RUN', 1);
require_once __DIR__ . '/php_version_check.php';
require_once __DIR__ . '/config.php';
MediaAuto::serve();

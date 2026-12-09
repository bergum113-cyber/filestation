<?php
/**
 * ★ (2026-12-06 17:52, 414차 펜닐 요청) 음악 화면 — 미디어(동영상)와 따로 뜨는 음악 라이브러리 화면
 *   틀·로그인 확인·화면 글은 media.php 와 같은 것을 씀($mxSection = 'music'). 서버는 api.php media_* 에 section=music 으로 음악 라이브러리만
 *   화면: assets/js/fs-media-music.js(앨범·아티스트·지금 재생·재생 막대) + assets/js/fs-media.js(틀·라이브러리 관리)
 */
$mxSection = 'music';
require __DIR__ . '/media.php';

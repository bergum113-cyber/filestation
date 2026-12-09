<?php
/**
 * ★ (2026-12-07 09:23, 429차 펜닐 요청) 사진(갤러리) 화면 — 미디어·음악과 따로 뜨는 사진 라이브러리 화면(시안 '갤러리 시안' A 타임라인 + C 앨범 + D 사진 보기, 휴대폰 F·G)
 *   틀·로그인 확인·화면 글은 media.php 와 같은 것을 씀($mxSection = 'photo'). 서버는 api.php media_* 에 section=photo 로 사진 라이브러리만
 *   화면: assets/js/fs-media-photo.js(사진·앨범·사진 보기) + assets/js/fs-media.js(틀·라이브러리 관리)
 */
$mxSection = 'photo';
require __DIR__ . '/media.php';

<?php
require_once __DIR__ . '/php_version_check.php';
/**
 * ★ (2026-12-06 11:31, 401차 펜닐 요청) 미디어 보기 — 동영상 라이브러리 화면(젤리핀·플렉스식, 시안 '확정: 메인 B · 상세 · 목록 포스터형/목록형')
 *   웹하드와 따로 뜨는 전체 화면. 서버 쪽은 api.php 의 media_* 액션(api/MediaLibrary.php), 화면은 assets/js/fs-media.js · assets/css/fs-media.css
 *   재생은 웹하드의 플레이어를 그대로 씀 — [재생]을 누르면 index.php#storage=…&path=…&play=이름 으로 가서 그 동영상을 엶(자막·화질·이어 보기 그대로)
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lang.php';
require_once __DIR__ . '/api/FsIcons.php';   // ★ (2026-12-06 21:10, 419차 펜닐 요청) 로고 폴더 아이콘(웹하드와 같은 그림)

header('Cache-Control: no-cache, must-revalidate');
header('Pragma: no-cache');
header('Expires: 0');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: strict-origin-when-cross-origin');

$auth = new Auth();
// 세션이 없으면 로그인 유지 토큰으로 복구 시도(rhwp_viewer.php 와 같은 방식) — 그래도 아니면 웹하드 로그인 화면으로
if (!$auth->isLoggedIn() && !$auth->checkRememberToken()) {
    header('Location: index.php');
    exit;
}
$currentLang = getLang();
// ★ (2026-12-06 21:36, 420차 펜닐 요청) 사용자별 미디어·음악 사용 권한 — 꺼져 있으면 화면 대신 안내(웹하드 메뉴에서도 숨김)
if (!$auth->canUseMedia((isset($mxSection) && in_array($mxSection, ['music', 'photo'], true)) ? $mxSection : 'video')) {   // ★ (2026-12-07 09:23, 429차 펜닐 요청) 사진(gallery.php)도
    http_response_code(403);
    $mxDenyMsg = $currentLang === 'en' ? 'You do not have permission to use this page.' : '이 화면을 쓸 권한이 없습니다.';
    $mxDenyBack = $currentLang === 'en' ? 'Back to webhard' : '웹하드로';
    echo '<!DOCTYPE html><html lang="' . ($currentLang === 'en' ? 'en' : 'ko') . '"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>' . htmlspecialchars($mxDenyMsg, ENT_QUOTES, 'UTF-8') . '</title>'
        . '<style>body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;background:#101318;color:#e8ebf1;font-family:system-ui,sans-serif}div{text-align:center}a{color:#5b95ff;display:inline-block;margin-top:14px}</style></head>'
        . '<body><div><p>' . htmlspecialchars($mxDenyMsg, ENT_QUOTES, 'UTF-8') . '</p><a href="index.php">' . htmlspecialchars($mxDenyBack, ENT_QUOTES, 'UTF-8') . '</a></div></body></html>';
    exit;
}
// ★ (2026-12-06 17:52, 414차 펜닐 요청) 음악은 미디어와 따로 — music.php 가 $mxSection = 'music' 으로 이 틀을 씀(서버도 section 으로 그쪽 라이브러리만)
$mxSection = (isset($mxSection) && in_array($mxSection, ['music', 'photo'], true)) ? $mxSection : 'video';   // ★ (2026-12-07 09:23, 429차 펜닐 요청) gallery.php 는 'photo'
// ★ (2026-12-06 21:10, 419차 펜닐 요청) 왼쪽 위 로고 그림·글자를 웹하드(index.php)와 같게 — 관리자 설정의 '사이트 이름'·'로고 이미지'(data/site_settings.json), 없으면 'FileStation' · 폴더 아이콘
$mxSite = [];
if (is_file(__DIR__ . '/data/site_settings.json')) { $mxSite = json_decode(preg_replace('/^\xEF\xBB\xBF/', '', (string)@file_get_contents(__DIR__ . '/data/site_settings.json')), true) ?: []; }
$mxSiteName = (isset($mxSite['site_name']) && is_scalar($mxSite['site_name']) && (string)$mxSite['site_name'] !== '') ? (string)$mxSite['site_name'] : 'FileStation';
$mxLogo = (isset($mxSite['logo_image']) && is_string($mxSite['logo_image'])) ? $mxSite['logo_image'] : '';
$assetV = APP_VERSION . '-' . substr(md5((string)@md5_file(__DIR__ . '/assets/js/fs-media.js') . (string)@md5_file(__DIR__ . '/assets/css/fs-media.css')), 0, 10);   // ★ (2026-12-08 14:15, 471차 재검토) 두 해시를 합친 해시 — 종전엔 앞 10자(= JS 해시 앞부분)만 써서 CSS 만 바뀌면 꼬리표가 그대로였음(재현: CSS 만 바꿔도 5c656d616a 그대로)
$assetVM = APP_VERSION . '-' . substr((string)@md5_file(__DIR__ . '/assets/js/fs-media-music.js'), 0, 10);
$assetVP = APP_VERSION . '-' . substr((string)@md5_file(__DIR__ . '/assets/js/fs-media-photo.js'), 0, 10);   // ★ (2026-12-07 09:23, 429차 펜닐 요청) 사진 화면 스크립트   // ★ (2026-12-06 17:10, 413차 펜닐 요청) 음악 화면 스크립트

// 화면 글(번역) — 키가 없으면 뒤의 한국어 기본값
$mxKeys = [
    'mx_home' => '홈', 'mx_libraries' => '라이브러리', 'mx_to_webhard' => '웹하드로', 'mx_manage' => '라이브러리 관리',
    'mx_continue' => '이어 보기', 'mx_recent' => '새로 추가', 'mx_see_all' => '모두 보기', 'mx_empty_title' => '아직 라이브러리가 없습니다',
    'mx_empty_admin' => '[라이브러리 관리]에서 동영상 폴더를 라이브러리로 정해 주세요.', 'mx_empty_user' => '관리자가 동영상 폴더를 라이브러리로 정하면 여기에 보입니다.',
    'mx_type_movie' => '영화', 'mx_type_tv' => 'TV', 'mx_type_home' => '홈 비디오',
    'mx_items' => '{n}편', 'mx_items_tv' => '{n}개 시리즈', 'mx_filter' => '이 라이브러리에서 찾기', 'mx_sort_name' => '이름순', 'mx_sort_added' => '추가한 날짜',
    'mx_sort_year' => '연도', 'mx_sort_size' => '크기', 'mx_view_poster' => '포스터', 'mx_view_list' => '목록', 'mx_more' => '더 보기',
    'mx_vinfo' => '동영상 정보', 'mx_settings' => '설정', 'mx_play_mode' => '재생 방식', 'mx_mode_auto' => '자동', 'mx_mode_ds' => '원본 스트리밍', 'mx_mode_direct_d' => '원본 파일 그대로', 'mx_mode_ds_d' => '키프레임 조각, 다시 인코딩 안 함', 'mx_mode_hls_d' => '서버가 실시간 변환', 'mx_quality' => '화질', 'mx_q_original' => '원본', 'mx_quality_hint' => '원본보다 낮은 화질은 변환 재생으로 바뀝니다.', 'mx_vi_decoded' => '받는 화면 해상도', 'mx_vi_pos' => '재생 위치', 'mx_vi_buffer' => '미리 받은 양', 'mx_vi_dropped' => '끊긴 프레임', 'mx_vi_live' => '재생 상태', 'mx_vi_fail' => '동영상 정보를 읽지 못했습니다.',
    // ★ (2026-12-07 17:57, 430차 펜닐 요청) 라이브러리 폴더 여러 개 · 폴더 보기 · 홈
    'mx_m_nfolders' => '폴더 {n}개', 'mx_m_addpath' => '이 폴더 넣기', 'mx_m_paths' => '연결한 폴더 ({n})', 'mx_m_delpath' => '빼기', 'mx_m_paths_none' => '여러 폴더를 쓰려면 고른 뒤 [넣기] — 안 넣으면 고른 폴더 하나', 'mx_m_path_dup' => '이미 넣은 폴더입니다.', 'mx_m_path_nested' => '한 폴더가 다른 폴더 안에 있습니다: {a} · {b}', 'mx_m_path_many' => '폴더는 20개까지 넣을 수 있습니다.', 'mx_m_rescan_bg' => '라이브러리가 커서 뒤에서 이어 읽습니다. 다 읽으면 저절로 바뀝니다.', 'mx_walking_note' => '폴더를 처음 읽는 중입니다. 다 읽으면 저절로 보입니다.', 'mx_m_grp' => '앨범 묶기', 'mx_m_grp_auto' => '모음 폴더는 하나로', 'mx_m_grp_tag' => '곡 태그별', 'mx_m_grp_hint' => '앨범 태그가 3가지 이상 섞인 폴더(TOP100 등)를 폴더 이름의 앨범 하나로.', 'mx_m_list' => '목록', 'mx_m_addpath_s' => '넣기', 'mx_m_setting' => '설정', 'mx_m_rf' => '자동 다시 읽기', 'mx_m_rf_off' => '끔', 'mx_m_rf_min' => '{n}분마다', 'mx_m_rf_hour' => '{n}시간마다', 'mx_m_rf_day' => '하루마다', 'mx_m_rf_hint' => '서버 폴더에 직접 넣은 파일을 이 주기로 찾음(웹하드로 바꾼 파일은 바로).', 'mx_scan_n' => '(파일 {n}개 확인함)', 'mx_view_folder' => '폴더', 'mx_folder_top' => '맨 위', 'mx_folder_n' => '{n}개', 'mu_recent_played' => '최근 들은 앨범', 'mu_today' => '오늘의 앨범', 'mx_pick' => '골라 보기', 'mx_hero_more' => '자세히',
    'mx_restart' => '처음부터', 'mx_muted' => '음소거',
    // ★ (2026-12-07 09:23, 429차 펜닐 요청) 사진(갤러리)
    'ph_albums' => '앨범', 'ph_count' => '{n}장', 'ph_size' => '크기', 'ph_by_recent' => '최근순', 'ph_by_name' => '이름순', 'ph_sort' => '정렬',
    'ph_empty_admin' => '[라이브러리 관리]에서 사진 폴더를 라이브러리로 정해 주세요.', 'ph_empty_user' => '관리자가 사진 폴더를 라이브러리로 정하면 여기에 보입니다.',
    'ph_m_hint' => '로컬·공유·SMB 폴더만 · 폴더 하나가 앨범 · 날짜는 찍은 날(EXIF)',
    'mx_type_photo' => '사진', 'mx_m_type_photo_d' => '폴더마다 앨범 — 찍은 날(EXIF)·수정한 날로 정리', 'mx_m_type_other_d_ph' => '종류 이름을 정합니다 — 사진처럼(폴더마다 앨범) 보입니다',
    'ph_info' => '정보', 'ph_download' => '받기', 'ph_slideshow' => '슬라이드 쇼', 'ph_slide_stop' => '멈춤', 'ph_prev' => '이전 사진', 'ph_next' => '다음 사진', 'ph_close' => '닫기',
    'ph_taken' => '찍은 날', 'ph_modified' => '수정한 날', 'ph_file' => '파일', 'ph_dims' => '크기', 'ph_folder' => '폴더', 'ph_album' => '앨범', 'ph_open_folder' => '웹하드에서 폴더 열기',
    'ph_exif' => '촬영 정보', 'ph_map' => '위치', 'ph_map_kakao' => '카카오맵', 'ph_map_google' => '구글 지도', 'ph_no_exif' => '촬영 정보가 없습니다.', 'ph_exif_loading' => '촬영 정보를 읽는 중…', 'ph_not_found' => '사진을 찾을 수 없습니다.', 'ph_jump' => '날짜로 이동',
    'ph_keys' => '← → 넘기기 · Space 슬라이드 쇼 · I 정보 · Esc 닫기', 'ph_strip' => '사진 줄', 'ph_newest' => '가장 최근', 'ph_photo' => '사진',
    // ★ (2026-12-06 17:10, 413차 펜닐 요청) 음악
    'mx_scanning' => '라이브러리를 읽는 중입니다…',   // ★ (2026-12-06 21:32, 420차 펜닐 요청)
    'mu_page_title' => '음악', 'mu_empty_admin' => '[라이브러리 관리]에서 음악 폴더를 라이브러리로 정해 주세요.', 'mu_empty_user' => '관리자가 음악 폴더를 라이브러리로 정하면 여기에 보입니다.', 'mu_m_hint' => '로컬·공유·SMB 폴더만 · 정보는 곡 태그·폴더 이름 · 표지 cover.jpg',   // ★ (2026-12-06 17:52, 414차 펜닐 요청)
    'mx_type_other' => '기타', 'mx_m_type_other_d' => '종류 이름을 정하고 보여 주는 방식을 고릅니다', 'mx_m_type_other_d_mu' => '종류 이름을 정합니다 — 앨범식(폴더마다 앨범)으로 보입니다', 'mx_m_other_name' => '기타 이름', 'mx_m_other_ph' => '예: 강의, 다큐, 오디오북', 'mx_m_other_base' => '보여 주는 방식', 'mx_m_base_movie' => '영화식 — 파일 하나 = 하나', 'mx_m_base_tv' => 'TV식 — 폴더 하나 = 시리즈', 'mx_m_base_home' => '홈 비디오식 — 파일 하나씩, 날짜순', 'mx_m_other_need' => '기타 이름을 적어 주세요.',   // ★ (2026-12-06 23:11, 424차 펜닐 요청) 종류 '기타'
    'mx_type_music' => '음악', 'mx_m_type_music_d' => '폴더마다 앨범 — 곡 태그(제목·가수·앨범)와 폴더 이름으로', 'mu_player' => '음악 재생 막대', 'mu_albums' => '앨범', 'mu_artists' => '아티스트', 'mu_album' => '앨범', 'mu_artist' => '아티스트', 'mu_albums_n' => '앨범 {n}장', 'mu_artists_n' => '아티스트 {n}명', 'mu_tracks_n' => '{n}곡', 'mu_various' => '여러 아티스트', 'mu_unknown_artist' => '알 수 없는 아티스트', 'mu_shuffle' => '섞어 듣기', 'mu_col_title' => '제목', 'mu_col_quality' => '음질', 'mu_col_lyrics' => '가사', 'mu_col_len' => '길이', 'mu_disc' => '디스크 {n}', 'mu_album_info' => '앨범 정보', 'mu_released' => '발매', 'mu_genre' => '장르', 'mu_total_len' => '총 길이', 'mu_size' => '용량', 'mu_src_tag' => '태그', 'mu_src_folder' => '폴더·파일 이름', 'mu_other_files' => '폴더 안 다른 파일', 'mu_more_by' => '{name}의 다른 앨범', 'mu_lyrics_n' => '가사 {n}곡', 'mu_now' => '지금 재생', 'mu_next_up' => '다음 곡', 'mu_open_queue' => '대기열 열기', 'mu_queue' => '대기열', 'mu_lyrics' => '가사', 'mu_no_lyrics' => '이 곡은 가사 파일이 없습니다.', 'mu_lyrics_hint' => '줄을 누르면 그 시간으로 이동', 'mu_nothing' => '재생 중인 곡이 없습니다.', 'mu_file' => '파일', 'mu_prev' => '이전 곡', 'mu_next' => '다음 곡', 'mu_loop_all' => '반복: 전체', 'mu_loop_one' => '반복: 한 곡', 'mu_loop_none' => '반복: 끔', 'mu_shuffle_on' => '섞기 켬', 'mu_shuffle_off' => '섞기 끔', 'mu_ab' => '구간 반복', 'mu_ab_a' => '구간 반복: A 지정', 'mu_ab_b' => '구간 반복: B 지정 — 반복 중', 'mu_ab_off' => '구간 반복 해제', 'mu_play_fail' => '이 곡을 재생하지 못했습니다', 'mu_sort_artist' => '가수', 'mu_min' => '{n}분', 'mu_hm' => '{h}시간 {m}분', 'mx_sub_pos' => '위치', 'mx_sync_reset' => '싱크 0초로', 'mx_sub_osd' => '자막', 'mx_sub_osd_off' => '자막 있음(꺼짐)', 'mx_sub_osd_offed' => '자막 꺼짐', 'mx_frame_prev' => '이전 장면', 'mx_frame_next' => '다음 장면', 'mx_frame_na' => '아직 받지 않은 곳이라 한 장면 이동을 할 수 없습니다',
    'mx_next_ep' => '다음 화', 'mx_seek' => '재생 위치', 'mx_rew' => '10초 뒤로', 'mx_fwd' => '10초 앞으로', 'mx_mute' => '소리 끄기', 'mx_volume' => '음량',
    'mx_pause' => '일시정지', 'mx_fullscreen' => '전체 화면', 'mx_sub_off' => '자막 끄기', 'mx_audio' => '음성', 'mx_speed' => '속도',
    'mx_open_webhard_player' => '웹하드 플레이어로 열기', 'mx_same_item' => '같은 작품의 영상', 'mx_mode_hls' => '변환 재생', 'mx_mode_direct' => '일반 재생',
    'mx_play_fail' => '이 영상을 재생하지 못했습니다.', 'mx_sub_empty' => '자막 파일에서 읽을 줄이 없습니다.', 'mx_sub_fail' => '자막을 불러오지 못했습니다.',
    'mx_sub_size' => '글자 크기', 'mx_sub_size_s' => '작게', 'mx_sub_size_m' => '보통', 'mx_sub_size_l' => '크게', 'mx_sub_sync' => '싱크',
    'mx_sub_earlier' => '자막 0.5초 빠르게', 'mx_sub_later' => '자막 0.5초 늦게', 'mx_sec' => '초', 'mx_next_in' => '{n}초 뒤 다음 화', 'mx_resumed' => '{t}부터 이어서 재생',
    'mx_col_eps' => '회차', 'mx_audio_n' => '음성 {n}개', 'mx_col_title' => '제목', 'mx_col_year' => '연도', 'mx_col_genre' => '장르', 'mx_col_res' => '화질', 'mx_col_size' => '크기', 'mx_col_added' => '추가',
    'mx_play' => '재생', 'mx_resume' => '이어서 재생 · {m}분 남음', 'mx_open_folder' => '폴더 열기', 'mx_download' => '내려받기',
    'mx_file_info' => '파일 정보', 'mx_location' => '위치', 'mx_size' => '크기', 'mx_added' => '추가', 'mx_source' => '정보 출처',
    'mx_source_name' => '파일 이름', 'mx_video' => '비디오', 'mx_subtitles' => '자막', 'mx_no_subs' => '같은 폴더에 자막 파일 없음',
    'mx_net_src' => '인터넷 정보', 'mx_net_src_tmdb' => 'TMDB (영화·드라마)', 'mx_net_src_metatube' => 'MetaTube (품번 — JAV)', 'mx_net_src_off' => '받지 않음', 'mx_net_src_d' => '둘 다 고르면 품번이 있는 파일은 MetaTube, 품번이 없거나 MetaTube 에서 못 찾으면 TMDB. 둘 다 끄면 받지 않음. NFO 가 있는 작품은 NFO 가 우선. MetaTube 는 영화·홈 비디오 방식에서만', 'mx_net_mt' => 'MetaTube 서버 (JAV 품번)', 'mx_net_mt_token' => 'MetaTube 토큰', 'mx_net_mt_token_ph' => '토큰 (없으면 비워 두기)', 'mx_net_mt_token_set' => '토큰 있음 — 바꿀 때만 입력', 'mx_net_mt_d' => '따로 켜 둔 MetaTube 서버 주소. 파일·폴더 이름의 품번(ABP-200 등)으로 정보·표지·스틸컷을 받음. 주소를 비우고 저장하면 끔', 'mx_net_mt_test' => '연결 시험', 'mx_net_mt_ok' => 'MetaTube 연결됨 · 정보처 {n}곳',   // ★ (2026-12-08 12:41, 464차 펜닐 요청) 인터넷 정보 종류·MetaTube
    'mu_net' => '인터넷 정보 (MusicBrainz·LRCLIB)', 'mu_net_off' => '끔 — 새로 받지 않음(받아 둔 것은 그대로)', 'mu_net_on' => '켬 — 빈 곳을 인터넷에서 채움', 'mu_net_d' => '앨범(발매일·레이블·종류)·재생 중인 곡(원래 앨범·발매일)·아티스트 정보는 MusicBrainz, 앨범 그림은 Cover Art Archive(내 그림이 없을 때만), 가사는 LRCLIB(내 가사가 없을 때만). 곡 태그·내 그림·내 가사가 늘 먼저', 'mu_net_date' => '발매일', 'mu_net_type' => '종류', 'mu_net_label' => '레이블', 'mu_net_catno' => '카탈로그 번호', 'mu_net_country' => '국가', 'mu_net_atype' => '구분', 'mu_net_birth' => '출생', 'mu_track_info' => '곡 정보', 'mu_t_year' => '연도', 'mu_t_orig' => '원래 앨범', 'mu_net_born' => '생몰', 'mu_net_active' => '활동', 'mu_net_note' => '설명', 'mu_artist_info' => '아티스트 정보', 'mu_lyrics_from' => '가사 출처: {s}',   // ★ (2026-12-08 14:03, 470차 펜닐 요청) 음악 인터넷 정보
    'mx_num' => '품번', 'mx_release' => '출시일', 'mx_studio' => '제작사', 'mx_label' => '레이블', 'mx_set' => '시리즈', 'mx_stills' => '스틸컷',   // ★ (2026-12-08 11:45, 463차 펜닐 요청) nfo 칸
    'mx_director' => '감독', 'mx_cast' => '출연', 'mx_extras' => '부가 영상', 'mx_season' => '시즌 {n}', 'mx_specials' => '특별편',
    'mx_episodes' => '{n}화', 'mx_seasons' => '시즌 {n}개', 'mx_minutes' => '{n}분', 'mx_no_result' => '맞는 항목이 없습니다.',
    'mx_not_found' => '항목을 찾을 수 없습니다.', 'mx_load_fail' => '불러오지 못했습니다.', 'mx_retry' => '다시 시도', 'mx_back' => '뒤로',
    'mx_truncated' => '폴더가 너무 커서 일부만 읽었습니다.', 'mx_scanned' => '{t}에 읽음',
    'mx_m_title' => '라이브러리 관리', 'mx_m_new' => '새 라이브러리', 'mx_m_name' => '이름', 'mx_m_type' => '종류', 'mx_m_storage' => '스토리지',
    'mx_m_folder' => '폴더', 'mx_m_pick' => '폴더 고르기', 'mx_m_up' => '위로', 'mx_m_root' => '(맨 위)', 'mx_m_save' => '저장', 'mx_m_saved' => '저장됨', 'mu_art' => '앨범 그림 바꾸기', 'mu_art_d' => '앨범 그림으로 쓸 것을 누르고 [저장] — 모든 사용자에게 같게 보입니다. 그림이 없는 곡은 빠집니다', 'mu_art_auto' => '자동 (첫 곡 → 폴더 그림)', 'mu_art_bad' => '고를 수 없는 그림입니다.', 'mx_m_common' => '공통 설정', 'mx_m_common_d' => '이 화면의 모든 라이브러리에 같이 쓰입니다',
    // ★ (2026-12-08 01:01, 454차 펜닐 요청) 인터넷 정보(TMDB)
    'mx_net' => '인터넷 정보', 'mx_net_tmdb' => 'TMDB API 키 (영화·TV)', 'mx_net_tmdb_set' => '설정됨 (끝 {t})', 'mx_net_tmdb_none' => '없음 — 내 파일 정보만 씀', 'mx_net_tmdb_ph' => 'API 키(32자리) 또는 읽기 토큰 붙여넣기', 'mx_net_tmdb_d' => 'themoviedb.org 가입 → 설정 → API 에서 무료로 받습니다. .nfo 가 있는 항목은 nfo 가 우선이고, 상세 화면을 열 때 그 항목만 받습니다', 'mx_net_tmdb_clear' => 'TMDB 키 지우기', 'mx_net_tmdb_clear_q' => 'TMDB 키를 지울까요? 이미 받아 둔 정보는 그대로 보입니다.', 'mx_net_tmdb_empty' => '새 키를 붙여 넣어 주세요', 'mx_net_tmdb_ok' => 'TMDB 연결됨 · 키 정상',
    'mx_net_cleared' => ' · 못 찾음 기록 {n}개 지움(다시 찾음)', 'mx_h_warp_on' => '함께', 'mx_h_warp_off' => '안 씀', 'mx_h_warp_d' => 'WARP 를 함께 쓰면 한국 회선을 막는 정보처(JAV321 등)까지 찾습니다. FANZA·FALENO 처럼 일본 IP 만 받는 곳은 WARP 로도 안 됩니다(WARP 도 한국으로 나감)',   // ★ (2026-12-08 23:55, 486차 펜닐 요청)
    'mx_h_tips' => '알아 둘 것 (파일 이름·받는 정보)', 'mx_h_tm_tips' => '파일·폴더 이름의 제목(+연도)으로 찾습니다. 한글·영문 모두 됩니다(TMDB 에 한국어 제목이 있음) | 점·밑줄, [한글자막] 같은 대괄호 표시, 1080p·BluRay 같은 화질 말은 알아서 뺍니다 | 연도가 있으면 더 정확합니다 — 제목 (2019) · 제목.2019 · 제목 [2019] 모두 됨 | 폴더에 영화가 하나면 폴더 이름을 씁니다 | 출연 사진·스틸컷·포스터는 TMDB 에 올라온 것만 — 없는 작품도 있습니다 | NFO 가 있으면 NFO 가 먼저이고 TMDB 에 묻지 않습니다 | 못 찾은 작품은 이름을 고치면 바로 다시 찾고, [연결 시험]이 성공해도 못 찾음 기록이 지워집니다', 'mx_h_mt_tips' => '품번만 봅니다 — 대소문자, 구분 기호(- _ 띄어쓰기 없음), 앞뒤 한글·[한글자막]·화질 말은 상관없습니다 | 예: ABP-200 · abp200 · ABP_200 · abp00200 · [한글자막] ABP-200 고화질 · ABP-200-C · HJMO-745-LTX → 모두 같은 품번으로 찾음 | FC2-PPV-1234567 · HEYZO-1234 · 120623-001 같은 모양도 됩니다 | 검색 결과 가운데 품번이 정확히 같은 것만 씁니다(다른 작품이 붙지 않게) | 출연·스틸컷·포스터는 그 정보처에 있는 만큼만 — 정보처·작품마다 없는 것이 있습니다 | FANZA·FALENO 등 일본 공식 사이트는 일본 IP 에서만 됩니다(WARP 도 한국으로 나가 안 됨) — 그런 작품은 NFO 로 | 설정을 바꾼 뒤 [연결 시험]이 성공하면 못 찾음 기록이 지워져 바로 다시 찾습니다',   // ★ (2026-12-09 00:05, 487차 펜닐 요청 '설정 도우미 작업 진행내용으로 최신화')
    'mx_bg_title' => '인터넷 정보 전체 받기', 'mx_bg_wait' => '확인하는 중…', 'mx_bg_run' => '받는 중 · 남은 {n}편 · 이번에 받음 {g}편', 'mx_bg_done' => '모두 받았습니다', 'mx_bg_idle' => '남은 {n}편 — [시작]하면 창을 닫아도 서버가 끝까지 받습니다', 'mx_bg_start' => '시작', 'mx_bg_stop' => '멈춤', 'mx_bg_d' => 'TMDB 4편씩 동시 · MetaTube 한 편씩(1초 쉼) · 서버를 다시 켜면 미디어 화면을 열 때 이어서', 'mx_bg_started' => '전체 받기를 시작했습니다 — 창을 닫아도 계속 받습니다', 'mx_bg_stopped' => '전체 받기를 멈췄습니다',   // ★ (2026-12-09 02:02, 499차 펜닐 요청 '파일이 수만 개 — 개선 필요')
    'mx_fill_run' => '{s} 정보 받는 중 · 남은 {n}편', 'mx_fill_ok' => '{s} 정보 최신', 'mx_fill_run0' => '{s} 정보 받는 중', 'mx_fill_src_net' => '인터넷', 'mx_fill_src_tmdb' => 'TMDB', 'mx_fill_src_mt' => 'MetaTube', 'mx_fill_src_both' => 'TMDB·MetaTube',   // ★ (2026-12-09 01:07, 494차 펜닐 요청 'TMDB·MetaTube 정보가 자동으로 갱신되고 있는지 어디에 표시')
    'mx_frame_set' => '이 장면을 썸네일로', 'mx_frame_clear' => '자동 썸네일로 되돌리기', 'mx_frame_done' => '이 장면을 목록·상세 그림으로 정했습니다', 'mx_frame_cleared' => '자동 썸네일로 되돌렸습니다',   // ★ (2026-12-09 00:42, 491차 펜닐 요청) 재생 중 장면을 썸네일로
    'mx_h_how' => '설정 방법', 'mx_h_title_tmdb' => 'TMDB 설정 도우미', 'mx_h_title_mt' => 'MetaTube 설정 도우미', 'mx_h_title_mu' => '음악 인터넷 정보 설정 도우미', 'mx_h_loading' => '이 서버를 확인하는 중…', 'mx_h_server' => '이 서버', 'mx_h_oo_on' => 'OnlyOffice 사용 중', 'mx_h_oo_off' => 'OnlyOffice 안 씀', 'mx_h_ports' => '{p} 포트 쓰는 중', 'mx_h_ca_ok' => 'PHP 인증서 설정 ✓', 'mx_h_ca_t' => '먼저 — PHP 인증서 파일 지정(이 윈도 서버에 한 번만)', 'mx_h_ca_1' => 'cacert.pem 을 받아 이 자리에 둡니다', 'mx_h_ca_2' => 'php.ini 맨 아래에 두 줄을 넣습니다', 'mx_h_ca_3' => '웹서버(Apache 등)를 다시 시작합니다', 'mx_h_tm_1' => 'themoviedb.org 에 가입 → 설정 → API 에서 키를 만들고 ‘API 키’(32자리)를 복사합니다', 'mx_h_tm_2' => '[공통 설정]의 TMDB 칸에 붙여 넣고 [저장] → [연결 시험]', 'mx_h_docker' => '도커', 'mx_h_yes' => '있음', 'mx_h_no' => '없음', 'mx_h_port' => '포트', 'mx_h_token' => '토큰', 'mx_h_addr' => '주소', 'mx_h_running' => '이 서버 {p} 포트에서 MetaTube 가 이미 대답합니다 — 실행은 건너뛰고, 토큰만 그때 정한 값으로 넣으세요', 'mx_h_dk_1' => '명령 프롬프트(터미널)에 붙여 넣어 실행합니다 — 전에 만든 것은 지우고 다시 만들며, 컴퓨터를 다시 켜도 저절로 켜집니다', 'mx_h_open' => '눌러서 모두 보기', 'mx_h_dk_in' => 'FileStation 도 도커 안에서 돌고 있습니다 — 주소의 127.0.0.1 을 이 서버(호스트) IP 로 바꾸세요', 'mx_h_ex_1' => '{f} 를 받아 {d} 에 압축을 풉니다', 'mx_h_ex_2w' => '관리자 명령 프롬프트에서 한 번 실행합니다 — 컴퓨터를 다시 켜도 저절로 켜집니다', 'mx_h_ex_2l' => '터미널에서 실행합니다 (컴퓨터를 다시 켜면 다시 실행)', 'mx_h_save_test' => '이 주소·토큰 저장하고 연결 시험', 'mx_h_ip' => 'FANZA·FALENO 등 일본 공식 사이트는 일본 IP 에서만 됩니다 — 모음 사이트(JAV321·JavBus 등)에 있는 작품은 그대로 찾습니다', 'mx_h_copy' => '복사', 'mx_h_copied' => '복사했습니다', 'mx_h_mu_1' => '인터넷 정보를 [켬]으로 [저장] → 옆의 [연결 시험]', 'mx_h_nothing' => '이 서버는 따로 할 일이 없습니다',   // ★ (2026-12-08 23:21, 485차 펜닐 요청) 설정 도우미
    'mu_net_t_ok' => '음악 인터넷 정보 연결됨 · MusicBrainz·앨범 그림·가사 모두 정상',   // ★ (2026-12-08 22:59, 483차)
      // ★ (2026-12-08 22:38, 481차 펜닐 요청)
   
    'mx_m_delete' => '삭제', 'mx_m_delete_q' => '"{name}" 라이브러리를 지울까요? 파일은 지우지 않습니다.', 'mx_m_rescan' => '다시 읽기',
    'mx_m_rescanned' => '{n}개 읽음', 'mx_m_cancel' => '취소', 'mx_m_close' => '닫기', 'mx_m_edit' => '고치기', 'mx_m_none' => '라이브러리가 없습니다.',
    'mx_m_hint' => '로컬·공유·SMB 폴더만 · 정보는 poster.jpg·.nfo·파일 이름',
    'mx_m_unusable' => '쓸 수 없음', 'mx_m_no_storage' => '라이브러리로 쓸 수 있는 스토리지가 없습니다.',
    'mx_m_type_movie_d' => '파일 하나 = 영화 한 편', 'mx_m_type_tv_d' => '바로 아래 폴더 하나 = 시리즈 하나', 'mx_m_type_home_d' => '파일 하나씩, 날짜순',
];
$mxL = [];
foreach ($mxKeys as $k => $d) $mxL[$k] = __($k, $d);
if ($mxSection === 'photo') $mxL['mx_home'] = __('ph_photo', '사진');   // ★ (2026-12-07 09:23, 429차 펜닐 요청) 사진 화면의 첫 메뉴는 '사진'(모든 사진 — 날짜별)
?><!DOCTYPE html>
<html lang="<?php echo $currentLang === 'en' ? 'en' : 'ko'; ?>">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#101318">
<title><?php echo htmlspecialchars(Auth::mediaName(JsonDB::getInstance(), $mxSection, $currentLang) /* ★ (2026-12-06 23:11, 424차 펜닐 요청) 관리자가 바꾼 메뉴 이름(없으면 기본) */ . ' - ' . (defined('APP_NAME') ? APP_NAME : 'FileStation'), ENT_QUOTES, 'UTF-8'); ?></title>
<?php if ($mxSection === 'photo') { ?><link rel="icon" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='%235b95ff' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'%3E%3Crect x='3' y='4' width='18' height='16' rx='2'/%3E%3Ccircle cx='9' cy='10' r='2'/%3E%3Cpath d='M21 16l-5-5-9 9'/%3E%3C/svg%3E"><?php } elseif ($mxSection === 'music') { ?><link rel="icon" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='%235b95ff' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpath d='M9 18V5l11-2v13'/%3E%3Ccircle cx='6.5' cy='18' r='2.5'/%3E%3Ccircle cx='17.5' cy='16' r='2.5'/%3E%3C/svg%3E"><?php } else { ?><link rel="icon" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='%235b95ff' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'%3E%3Crect x='3' y='4' width='18' height='16' rx='2'/%3E%3Cpath d='M7 4v16M17 4v16'/%3E%3C/svg%3E"><?php } /* ★ (2026-12-06 13:18, 403차) 탭 아이콘 — 없으면 브라우저가 favicon.ico 를 찾다 404 */ ?>
<link rel="stylesheet" href="assets/css/fs-media.css?v=<?php echo htmlspecialchars($assetV, ENT_QUOTES, 'UTF-8'); ?>">
</head>
<body<?php if ($mxSection === 'photo') { ?> class="mx-photo"<?php } /* ★ (2026-12-07 09:23, 429차 펜닐 요청) */ if ($mxSection === 'music') { ?> class="mx-music"<?php } /* ★ (2026-12-06 18:32, 416차 펜닐 요청) 음악 화면 — 누름 강조 없게(fs-media.css) */ ?>>
<div id="mx-app" class="mx-app">
  <aside class="mx-side" aria-label="<?php echo htmlspecialchars($mxL['mx_libraries'], ENT_QUOTES, 'UTF-8'); ?>">
    <a class="mx-brand" href="#/"><?php if ($mxLogo !== '') { ?><img class="mx-brand-img" src="<?php echo htmlspecialchars($mxLogo, ENT_QUOTES, 'UTF-8'); ?>" alt=""><?php } else { ?><span class="mx-brand-ico"><?php echo fsi_inline('folder', '22px'); ?></span><?php } ?><span class="mx-brand-name"><?php echo htmlspecialchars($mxSiteName, ENT_QUOTES, 'UTF-8'); ?></span></a><?php /* ★ (2026-12-06 21:10, 419차 펜닐 요청) 웹하드와 같은 로고 */ ?>
    <nav class="mx-nav" id="mx-nav"></nav>
    <div class="mx-side-foot">
      <button type="button" class="mx-side-link" id="mx-btn-manage" hidden></button>
      <a class="mx-side-link" href="index.php" id="mx-to-webhard"></a>
    </div>
  </aside>
  <main class="mx-main" id="mx-main" tabindex="-1"></main>
  <nav class="mx-tabs" id="mx-tabs" aria-label="<?php echo htmlspecialchars($mxL['mx_libraries'], ENT_QUOTES, 'UTF-8'); ?>"></nav>
</div>
<div class="mx-modal" id="mx-modal" hidden>
  <div class="mx-modal-box" role="dialog" aria-modal="true" aria-labelledby="mx-modal-title">
    <div class="mx-modal-head"><h2 id="mx-modal-title"></h2><button type="button" class="mx-icon-btn" id="mx-modal-x"></button></div>
    <div class="mx-modal-body" id="mx-modal-body"></div>
  </div>
</div>
<div class="mx-toast" id="mx-toast" role="status" aria-live="polite" hidden></div>
<script>
window.MX = {
    csrf: <?php echo json_encode(getCsrfToken(), JSON_HEX_TAG | JSON_HEX_AMP); ?>,
    lang: <?php echo json_encode($currentLang === 'en' ? 'en' : 'ko'); ?>,
    section: <?php echo json_encode($mxSection); ?>,
    uid: <?php echo (int)$auth->getUserId(); ?>,   // ★ (2026-12-07 17:57, 430차 펜닐 요청) 이 기기에 남기는 '최근 들은 앨범'을 사용자마다 따로
    assetV: <?php echo json_encode(APP_VERSION, JSON_HEX_TAG); ?>,
    L: <?php echo json_encode($mxL, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>
};
</script>
<?php if ($mxSection === 'photo') { ?><script src="assets/js/fs-media-photo.js?v=<?php echo htmlspecialchars($assetVP, ENT_QUOTES, 'UTF-8'); ?>"></script><?php } /* ★ (2026-12-07 09:23, 429차 펜닐 요청) */ ?>
<?php if ($mxSection === 'music') { ?><script src="assets/js/fs-media-music.js?v=<?php echo htmlspecialchars($assetVM, ENT_QUOTES, 'UTF-8'); ?>"></script><?php } ?>
<script src="assets/js/fs-media.js?v=<?php echo htmlspecialchars($assetV, ENT_QUOTES, 'UTF-8'); ?>"></script>
</body>
</html>

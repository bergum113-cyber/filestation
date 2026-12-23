/**
 * ★ (2026-12-06 17:10, 413차 펜닐 요청) 미디어 화면(media.php) 음악 — 시안 A(스포티파이식) + H(확장 앨범 상세) + I(아티스트) + F(지금 재생), 강조색 파랑
 *   주소: #/lib/<번호>(음악 라이브러리 — 앨범·아티스트) · #/album/<라이브러리>/<열쇠> · #/artist/<라이브러리>/<이름> · #/now(지금 재생)
 *   서버: media_items·media_item(앨범·곡 — api/MediaLibrary.php buildMusic, 태그 api/AudioTags.php), audio_durations(곡 길이·음질), audio_lyrics(가사), audio_cover(MP3 안 그림), download(곡 파일)
 *   재생: 화면 아래 재생 막대 — 다른 화면으로 옮겨도 계속. 기능은 탐색기 음악 플레이어와 같게: 잠금 화면 조작(Media Session), 가사(LRC 시간 맞춤),
 *         섞기·반복(전체·한 곡·끔)·구간 반복(A-B)·음량 — 섞기·반복·음량은 탐색기 음악 플레이어와 같은 이 브라우저 저장 칸(fap-shuffle·fap-loop·fap-volume)
 *   fs-media.js 가 공통 도구(MXCore)를 넘겨 줌(MXMusic.init) — 동영상 화면 코드는 그대로
 */
(function () {
    'use strict';
    let C = null;
    const $ = (s, r) => (r || document).querySelector(s);
    const IS_IOS = /iPhone|iPad|iPod/i.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
    const lsGet = (k) => { try { return localStorage.getItem(k); } catch (e) { return null; } };
    const lsSet = (k, v) => { try { localStorage.setItem(k, String(v)); } catch (e) {} };

    const MI = {
        // ★ (2026-12-06 23:42, 426차 펜닐 요청) 재생은 모서리가 둥근 삼각형(테두리 둥근 이음으로 둥글게, 보기 가운데에 맞춰 살짝 오른쪽) — 첨부 시안처럼. 일시정지도 같은 둥근 굵기
        // ★ (2026-12-07 00:00, 428차 펜닐 요청) 426차 삼각형은 칸(24)의 절반쯤만 차서 원 안에서 작았음(실측: 원의 24~26%) → 칸을 거의 채우게(높이 16/24) 다시 그림
        play: '<path d="M7 5.4v13.2c0 .9 1 1.4 1.7 1l10.4-6.6c.7-.4.7-1.5 0-2L8.7 4.4C8 4 7 4.5 7 5.4z" fill="currentColor" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/>',
        pause: '<rect x="5.8" y="4.5" width="4.6" height="15" rx="2" fill="currentColor" stroke="none"/><rect x="13.6" y="4.5" width="4.6" height="15" rx="2" fill="currentColor" stroke="none"/>',
        prev: '<path d="M6 5v14" stroke-linecap="round"/><path d="M18.5 6.5v11L10 12z" fill="currentColor" stroke-width="2.2" stroke-linejoin="round"/>',   // ★ (2026-12-06 23:42, 426차) 이전·다음도 둥근 모서리(재생과 맞춤)
        next: '<path d="M18 5v14" stroke-linecap="round"/><path d="M5.5 6.5v11L14 12z" fill="currentColor" stroke-width="2.2" stroke-linejoin="round"/>',
        shuffle: '<path d="M16 3h5v5"/><path d="M4 20L21 3"/><path d="M21 16v5h-5"/><path d="M15 15l6 6"/><path d="M4 4l5 5"/>',
        repeat: '<path d="M17 2l4 4-4 4"/><path d="M3 11V9a3 3 0 0 1 3-3h15"/><path d="M7 22l-4-4 4-4"/><path d="M21 13v2a3 3 0 0 1-3 3H3"/>',
        lyrics: '<path d="M4 6h10M4 11h10M4 16h6"/><circle cx="18" cy="16" r="2.5"/><path d="M20.5 16V5l-3 1"/>',
        queue: '<path d="M4 6h12M4 11h12M4 16h8"/><path d="M17 14v6l4-3z" fill="currentColor"/>',
        qadd: '<path d="M4 6h12M4 11h12M4 16h7"/><path d="M18 13v8M14 17h8"/>',   // ★ (2026-12-15 11:16, 607차 펜닐 요청 '음악 — 이어서 재생, 다른 플레이어(Subsonic·Plex·젤리핀 등) 보고 개선' · 알아서) 대기열에 추가
        vol: '<path d="M4 9h4l5-4v14l-5-4H4z"/><path d="M16 9a4 4 0 0 1 0 6M18.5 6.5a7.5 7.5 0 0 1 0 11"/>',
        mute: '<path d="M4 9h4l5-4v14l-5-4H4z"/><path d="M17 9l5 6M22 9l-5 6"/>',
        disc: '<circle cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="2"/>',
        note: '<path d="M9 18V5l11-2v13"/><circle cx="6.5" cy="18" r="2.5"/><circle cx="17.5" cy="16" r="2.5"/>',
        person: '<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/>',
        x: '<path d="M6 6l12 12M18 6L6 18"/>',
        chevdown: '<path d="M6 9l6 6 6-6"/>'
    };
    const mi = (n, cls) => '<svg class="mx-i' + (cls ? ' ' + cls : '') + '" viewBox="0 0 24 24" aria-hidden="true">' + (MI[n] || '') + '</svg>';
    const fmtDur = (s) => {
        s = Math.max(0, Math.floor(Number(s) || 0));
        const h = Math.floor(s / 3600), m = Math.floor((s % 3600) / 60), x = s % 60;
        return (h ? h + ':' + String(m).padStart(2, '0') : String(m)) + ':' + String(x).padStart(2, '0');
    };
    const fmtLong = (s) => {
        s = Math.round(Number(s) || 0);
        const h = Math.floor(s / 3600), m = Math.round((s % 3600) / 60);
        return h ? C.T('mu_hm', { h, m }) : C.T('mu_min', { n: Math.max(1, m) });
    };
    const artistName = (a) => (a && a.various) ? C.T('mu_various') : ((a && a.artist) || C.T('mu_unknown_artist'));
    const artistKey = (name) => String(name || '').trim().toLowerCase();

    // ===== 표지 =====
    const coverUrl = (sid, al, size) => (al && al.cover ? C.thumbUrl(sid, al.cover, size || 400) : '');
    const AC_EXT = /\.(mp3|flac|ogg|oga|opus|m4a|m4b)$/i;   // ★ (2026-12-08 00:36, 452차) 곡 안 그림을 꺼낼 수 있는 형식(종전 MP3 만 — 서버 audio_cover 가 FLAC·OGG·Opus·M4A 도 꺼내게 됨)
    const audioCoverUrl = (sid, path) => 'api.php?action=audio_cover&storage_id=' + encodeURIComponent(sid) + '&path=' + encodeURIComponent(C.b64(path)) + '&enc=b64&sz=512';
    // ★ (2026-12-07 23:12, 437차 펜닐 제보) 곡 안 그림을 먼저, 없으면 폴더 그림(cover·folder 등) — 종전엔 폴더 그림이 있으면 곡마다 다른 그림이 있어도 모두 폴더 그림으로 덮였음.
    //   곡 안 그림은 audio_cover(서버가 MP3 만 지원 — 그 밖의 형식은 종전대로 폴더 그림). 곡 그림이 없으면 서버가 404 → 아래 오류 처리가 data-fb(폴더 그림)로 바꿈
    const artPair = (c) => (c && c.audioCover ? [c.audioCover, c.cover || ''] : [(c && c.cover) || '', '']);
    function artTag(c, lazy) {
        // ★ (2026-12-15 16:31, 613차 펜닐 요청 '음악 라이브러리 관리에 인터넷 정보가 미디어처럼 뭔가 없음 — 개선') 내 그림(곡 안 그림 → 폴더 그림)이 없거나 못 읽으면 받아 둔 인터넷 앨범 그림(c.web — 서버 목록의 wcov)을 마지막으로
        const l = artPair(c).filter(Boolean);
        if (c && c.web) l.push(c.web);
        return l.length ? '<img data-mu="1"' + (lazy ? ' loading="lazy" decoding="async"' : '') + ' alt="" src="' + C.esc(l[0]) + '"' + (l[1] ? ' data-fb="' + C.esc(l[1]) + '"' : '') + (l[2] ? ' data-fb2="' + C.esc(l[2]) + '"' : '') + '>' : '';
    }
    // ★ (2026-12-08 08:36, 460차 펜닐 요청) 앨범 그림 — 관리자가 고른 것(art_i 그림 파일 · art_t 곡 안 그림)이 먼저, 없으면 종전(첫 곡 안 그림 → 폴더 그림)
    const albumCoverUrl = (sid, al, size) => (al && al.art_i ? C.thumbUrl(sid, al.art_i, size || 400) : coverUrl(sid, al, size));
    function albumPick(sid, al, size) {
        if (al && al.art_i) return { cover: C.thumbUrl(sid, al.art_i, size || 400), audioCover: '' };
        const t = al && (al.art_t || al.first);
        return { cover: coverUrl(sid, al, size), audioCover: (t && AC_EXT.test(t)) ? audioCoverUrl(sid, t) : '', web: (al && al.wcov) || '' };   // ★ (2026-12-15 16:31, 613차 펜닐 요청 '음악 라이브러리 관리에 인터넷 정보가 미디어처럼 뭔가 없음 — 개선') 인터넷 그림은 마지막(artTag)
    }
    function coverHtml(sid, al, cls, size) {
        const title = (al && al.title) || '';
        const pick = albumPick(sid, al, size);   // ★ (2026-12-07 23:12, 437차 펜닐 제보) 앨범 첫 곡 안 그림 → 폴더 그림 · ★ 460차 고른 그림 먼저
        return '<span class="mu-cover' + (cls ? ' ' + cls : '') + '" style="background:hsl(' + C.hue(title) + ' 32% 26%)">'
            + artTag(pick, true)
            + '<span class="mu-ph">' + mi('note') + '</span></span>';
    }
    document.addEventListener('load', (e) => { const t = e.target; if (t && t.tagName === 'IMG' && t.dataset.mu) { const p = t.closest('.mu-cover'); if (p) p.classList.add('has-img'); } }, true);
    // ★ (2026-12-20 03:04, 694차 재현 — 사진·그림 썸네일에도 차례 제한을 넣으며, 사진 화면 타일·음악 표지 썸네일도 '바쁨(503)'이면 다시 받게) 썸네일이 바쁨(503)이면 먼저 다시 받기(fs-media.js MXThumbRetry) — 안 되면 아래 종전 처리(다음 대안 → 빼기)를 그대로 부름
    const muImgFail = (t) => { if (t.dataset.fb) { const f = t.dataset.fb; delete t.dataset.fb; if (t.dataset.fb2) { t.dataset.fb = t.dataset.fb2; delete t.dataset.fb2; } t.src = f; } else t.remove(); };
    document.addEventListener('error', (e) => { const t = e.target; if (t && t.tagName === 'IMG' && t.dataset.mu && window.MXThumbRetry && window.MXThumbRetry(t, () => muImgFail(t))) return; }, true);
    document.addEventListener('error', (e) => { const t = e.target; if (t && t.tagName === 'IMG' && t.dataset.mu && !t.dataset.rtw) { if (t.dataset.fb) { const f = t.dataset.fb; delete t.dataset.fb; if (t.dataset.fb2) { t.dataset.fb = t.dataset.fb2; delete t.dataset.fb2; } t.src = f; } else t.remove(); } }, true);   // ★ (2026-12-15 16:31, 613차 펜닐 요청 '음악 라이브러리 관리에 인터넷 정보가 미디어처럼 뭔가 없음 — 개선') 다음 대안(fb2 — 인터넷 그림)까지   // ★ (2026-12-07 23:12, 437차 펜닐 제보) 곡 그림이 없으면 폴더 그림으로

    function albumCard(lib, sid, al) {
        return '<div class="mx-card mu-card"><a class="mu-cardlink" href="#/album/' + lib.id + '/' + encodeURIComponent(al.key) + '">' + coverHtml(sid, al)
            + '<span class="mx-ct" title="' + C.esc(al.title) + '">' + C.esc(al.title) + '</span>'
            + '<span class="mx-cs">' + C.esc([artistName(al), al.year || ''].filter(Boolean).join(' · ')) + '</span></a>'
            + '<button type="button" class="mu-cardplay" data-mu-play-album="' + lib.id + '|' + C.esc(al.key) + '" aria-label="' + C.esc(C.T('mx_play') + ' ' + al.title) + '">' + mi('play') + '</button></div>';
    }
    // ★ (2026-12-15 17:31, 614차 펜닐 요청 '음악 인터넷 정보 개선 — 가수 사진') 가수 그림 — 받아 둔 가수 사진(Deezer — 서버 목록의 wart)이 있으면 그것, 못 읽으면 종전(가장 최근 앨범 그림 → 인터넷 앨범 그림)
    function artistPick(sid, ar, size) {
        const p = albumPick(sid, ar.albums[0], size);
        const ph = (ar.albums.find((a) => a.wart) || {}).wart || '';
        return ph ? { audioCover: ph, cover: p.audioCover || p.cover || '', web: p.audioCover && p.cover ? p.cover : p.web } : p;
    }
    function artistCover(sid, ar, cls, size) {
        return '<span class="mu-cover ' + cls + '" style="background:hsl(' + C.hue((ar.albums[0] && ar.albums[0].title) || '') + ' 32% 26%)">' + artTag(artistPick(sid, ar, size), true) + '<span class="mu-ph">' + mi('note') + '</span></span>';
    }
    function artistCard(lib, sid, ar) {
        return '<a class="mx-card mu-card mu-artist" href="#/artist/' + lib.id + '/' + encodeURIComponent(ar.name) + '">' + artistCover(sid, ar, 'round')
            + '<span class="mx-ct" title="' + C.esc(ar.name) + '">' + C.esc(ar.name) + '</span>'
            + '<span class="mx-cs">' + C.esc(C.T('mu_albums_n', { n: ar.albums.length })) + '</span></a>';
    }
    function artistsOf(items) {
        const map = new Map();
        items.forEach((al) => {
            if (al.various || !al.artist) return;
            const k = artistKey(al.artist);
            if (!map.has(k)) map.set(k, { name: al.artist, albums: [], tracks: 0, size: 0 });
            const a = map.get(k);
            a.albums.push(al); a.tracks += al.tracks_n || 0; a.size += al.size || 0;
        });
        map.forEach((a) => a.albums.sort((x, y) => (y.year || 0) - (x.year || 0) || C.cmpText(x.title, y.title)));
        return Array.from(map.values());
    }

    // ===== 라이브러리 화면: 앨범 · 아티스트 =====
    async function viewLib(seq, id) {
        const main = C.main;
        main.innerHTML = '<div class="mx-loading"><div class="mx-spin"></div></div>';
        let d;
        try { d = await C.getLibData(id); } catch (e) { if (seq === C.S.renderSeq) C.showError(e.message); return; }
        if (seq !== C.S.renderSeq) return;
        C.renderChrome();
        const lib = d.lib;
        const pref = C.store.get('lib' + id, {});
        // ★ (2026-12-07 17:57, 430차 펜닐 요청) 폴더 탭(folders)·폴더 보기 자리(fdir)
        const st = { fdir: '', tab: ['artists', 'folders'].includes(pref.tab) ? pref.tab : 'albums', sort: ['name', 'added', 'year', 'artist'].includes(pref.sort) ? pref.sort : 'name', q: '', shown: 0 };
        // ★ (2026-12-15 09:57, 604차 펜닐 요청 '음악 화면에서 폴더·라이브러리 전체 곡 재생 기능 추가') 제목 줄에 [재생]·[섞어 듣기] — 지금 보이는 것(앨범 탭: 걸러진 앨범 전부 · 아티스트 탭: 그 가수들의 앨범 · 폴더 탭: 지금 폴더와 그 아래)
        main.innerHTML = '<div class="mx-top"><h1>' + C.esc(lib.name) + '</h1><span class="mx-sub" id="mx-count"></span>'
            // ★ (2026-12-15 10:27, 605차 펜닐 요청 '음악 폴더 재생·전체 재생 단추 디자인 개선' · 펜닐 결정: 글자 달린 알약 단추, 라이브러리 화면만) 아이콘만 있어 단추로 안 보였음 → 제목 아래 따로 한 줄, 파란 [▶ 전체 재생]·테두리 [섞기] (글자는 탭·찾기·폴더에 따라 labelPlay 가 바꿈)
            + '<span class="mu-libacts"><button type="button" class="mx-btn primary mu-libbtn" data-mu-libplay="play">' + mi('play') + '<span data-mu-lplabel>' + C.esc(C.T('mu_play_all')) + '</span></button>'
            + '<button type="button" class="mx-btn mu-libbtn" data-mu-libplay="shuffle" title="' + C.esc(C.T('mu_shuffle')) + '">' + mi('shuffle') + '<span>' + C.esc(C.T('mu_shuffle_s')) + '</span></button></span></div>'
            + (d.truncated ? '<div class="mx-note">' + C.esc(C.T('mx_truncated')) + '</div>' : '')
            + (d.scanning ? '<div class="mx-note">' + C.esc(C.T('mx_walking_note')) + ' <span data-scan-n="' + C.esc(String(id)) + '"></span></div>' : '')   // ★ (2026-12-07 17:57, 430차 펜닐 요청) · ★ (2026-12-07 22:41, 433차 펜닐 제보) 확인한 파일 수
            + '<div class="mx-tools">'
            + '<span class="mx-seg" role="group"><button type="button" data-tab="albums" aria-pressed="' + (st.tab === 'albums') + '">' + mi('disc') + '<span>' + C.esc(C.T('mu_albums')) + '</span></button>'
            + '<button type="button" data-tab="artists" aria-pressed="' + (st.tab === 'artists') + '">' + mi('person') + '<span>' + C.esc(C.T('mu_artists')) + '</span></button>'
            + '<button type="button" data-tab="folders" aria-pressed="' + (st.tab === 'folders') + '">' + C.ico('folder') + '<span>' + C.esc(C.T('mx_view_folder')) + '</span></button></span>'   // ★ (2026-12-07 17:57, 430차 펜닐 요청)
            + '<label class="mx-search">' + C.ico('search') + '<span class="mx-sr">' + C.esc(C.T('mx_filter')) + '</span><input type="text" id="mx-q" placeholder="' + C.esc(C.T('mx_filter')) + '" autocomplete="off"></label>'
            + '<span class="mx-gap"></span>'
            + '<select class="mx-select" id="mx-sort" aria-label="' + C.esc(C.T('mx_sort_name')) + '">'
            + ['name', 'artist', 'added', 'year'].map((k) => '<option value="' + k + '"' + (st.sort === k ? ' selected' : '') + '>' + C.esc(C.T(k === 'artist' ? 'mu_sort_artist' : 'mx_sort_' + k)) + '</option>').join('') + '</select>'
            + '</div><div class="mx-libbody" id="mx-libbody"></div>';
        const body = $('#mx-libbody');
        const PAGE = 120;
        let list = [];
        const filtered = () => {
            const q = st.q.trim().toLowerCase();
            if (st.tab === 'artists') {
                let a = artistsOf(d.items);
                const ah = st.hitQ === q ? st.hit : null;   // ★ (2026-12-07 22:30, 432차 재검토) 아티스트 탭도 곡 제목으로(431차엔 앨범·폴더 탭만)
                if (q) a = a.filter((x) => x.name.toLowerCase().includes(q) || x.albums.some((al) => String(al.title).toLowerCase().includes(q) || (ah && ah.has(al.key))));
                return a.sort((x, y) => C.cmpText(x.name, y.name));
            }
            let a = d.items;
            // ★ (2026-12-07 22:19, 431차 펜닐 제보) 폴더 이름 + 곡 제목·곡 가수(서버 media_search 가 돌려준 앨범) — 종전엔 앨범 이름·가수·연도·장르만이라 곡 이름으로는 안 나왔음
            const hit = st.hitQ === q ? st.hit : null;
            if (q) a = a.filter((al) => (hit && hit.has(al.key)) || (String(al.title || '') + ' ' + (al.artist || '') + ' ' + (al.year || '') + ' ' + (al.genre || '') + ' ' + (al.path || '')).toLowerCase().includes(q));
            a = a.slice();
            if (st.sort === 'added') a.sort((x, y) => (C.addedOf ? C.addedOf(y) - C.addedOf(x) : (y.mtime || 0) - (x.mtime || 0)) || C.cmpText(x.title, y.title));   // ★ (2026-12-15 01:55, 599차 펜닐 요청 '홈 줄 기준 날짜·개수를 라이브러리 공통 설정에서 조정' · 펜닐 결정: 공통 설정 안 [홈 화면 ›], 날짜 기준은 둘 다 고르게·기본 '들어온 날') 공통 설정 › 홈 화면의 날짜 기준
            else if (st.sort === 'year') a.sort((x, y) => (y.year || 0) - (x.year || 0) || C.cmpText(x.title, y.title));
            else if (st.sort === 'artist') a.sort((x, y) => C.cmpText(artistName(x), artistName(y)) || (x.year || 0) - (y.year || 0) || C.cmpText(x.title, y.title));
            else a.sort((x, y) => C.cmpText(x.title, y.title));
            return a;
        };
        const cellHtml = (i) => st.tab === 'artists' ? artistCard(lib, d.storage_id, list[i]) : albumCard(lib, d.storage_id, list[i]);   // 729차: 한 칸 그리기(liveList 와 함께 씀)
        const appendMore = (upTo) => {
            const target = Math.min(list.length, Math.max(upTo || 0, st.shown + PAGE));
            const box = $('#mx-grid');
            if (!box) return;
            let h = '';
            for (let i = st.shown; i < target; i++) h += cellHtml(i);
            box.insertAdjacentHTML('beforeend', h);
            st.shown = target;
            const more = $('#mx-more');
            if (more) more.hidden = st.shown >= list.length;
        };
        // ★ (2026-12-15 10:27, 605차 펜닐 요청 '음악 폴더 재생·전체 재생 단추 디자인 개선' · 펜닐 결정: 글자 달린 알약 단추, 라이브러리 화면만) 단추 글자 — 앨범·아티스트 탭 '전체 재생'(찾는 중이면 '찾은 앨범 재생'), 폴더 탭은 맨 위가 아니면 '이 폴더 재생'. 틀 것이 없으면 단추 줄을 숨김
        const labelPlay = () => {
            const lb = main.querySelector('[data-mu-lplabel]'), box = main.querySelector('.mu-libacts');
            if (!lb || !box) return;
            let k = 'mu_play_all';
            if (st.tab === 'folders') { const cs = body.querySelectorAll('.mx-crumbs button'); if (cs.length > 1 && cs[cs.length - 1].getAttribute('aria-current') === 'page') k = 'mu_play_folder'; }
            else if (st.q.trim()) k = 'mu_play_found';
            lb.textContent = C.T(k);
            box.hidden = !list.length;
        };
        // ★ (2026-12-20 01:04, 687차 펜닐 요청 '음악에서도 검색 시 그 라이브러리에서만 됨 — 전체 라이브러리에서 노래·앨범·아티스트 찾게')
        //   찾기 칸에 글이 있으면(탭과 상관없이) 볼 수 있는 음악 라이브러리 모두에서 찾아 [아티스트] → [노래] → 이 라이브러리 앨범 → 다른 라이브러리 앨범 차례로(서버 media_find mu=1).
        //   노래를 누르면 찾은 노래 목록에서 그 곡부터 재생. 위 [찾은 앨범 재생]은 이 라이브러리에서 찾은 앨범. 같은 글로 1분 안에 돌아오면 받아 둔 결과로 바로
        let fseq = 0;
        const findHtml = (r, q) => {
            const ql = q.toLowerCase(), its = r.items || [], byLib = {}, alOf = {};
            const multi = (r.libs || []).filter((l) => l.n > 0 || (r.songs || []).some((x) => String(x._lib) === String(l.id))).length > 1;
            (r.libs || []).forEach((l) => { byLib[l.id] = l; });
            its.forEach((al) => { alOf[al._lib + '|' + al.key] = al; });
            const arts = [], amap = new Map();
            its.forEach((al) => {
                if (al.various || !al.artist || !String(al.artist).toLowerCase().includes(ql)) return;
                const k = al._lib + '|' + artistKey(al.artist);
                if (!amap.has(k)) { const a = { name: al.artist, albums: [], tracks: 0, size: 0, _lib: al._lib, _sid: al._sid }; amap.set(k, a); arts.push(a); }
                const a = amap.get(k); a.albums.push(al); a.tracks += al.tracks_n || 0;
            });
            st.fsongs = [];
            const rows = [];
            (r.songs || []).forEach((x) => {
                const al = alOf[x._lib + '|' + x.key], l = byLib[x._lib];
                if (!al || !l) return;
                const i = st.fsongs.length;
                st.fsongs.push(trackObj({ id: l.id }, l.storage_id, al, x.t));
                const sub = [x.t.artist || al.artist, x.t.al || al.title].concat(multi ? [l.name] : []).filter(Boolean).join(' · ');
                rows.push('<div class="mu-tr mu-fsong" role="row" tabindex="0" data-fs="' + i + '"' + (i >= 10 ? ' hidden' : '') + '><span class="mu-no" role="cell"><span>' + (i + 1) + '</span>' + mi('play', 'mu-noplay') + '</span>'
                    + '<span class="mu-tt" role="cell"><b>' + C.esc(x.t.title || C.baseName(x.t.path)) + '</b><span>' + C.esc(sub) + '</span></span></div>');
            });
            let h = '';
            if (arts.length) h += '<section class="mx-fsec"><div class="mx-relhead"><div class="mx-reltt"><h2 class="mx-h2">' + C.esc(C.T('mu_find_artists', { n: arts.length })) + '</h2></div></div><div class="mx-grid mu-grid">'
                + arts.map((a) => artistCard({ id: a._lib }, a._sid, a)).join('') + '</div></section>';
            if (rows.length) h += '<section class="mx-fsec"><div class="mx-relhead"><div class="mx-reltt"><h2 class="mx-h2">' + C.esc(C.T('mu_find_songs', { n: Number(r.songs_n || 0).toLocaleString() })) + '</h2></div></div><div class="mu-tracks mu-fsongs" role="table">' + rows.join('') + '</div>'
                + (rows.length > 10 ? '<button type="button" class="mx-btn mu-fsall" data-fsall>' + C.esc(C.T('mu_find_songs_all', { n: rows.length })) + '</button>' : '')
                + (rows.length < Number(r.songs_n || 0) ? '<div class="mx-note">' + C.esc(C.T('mu_find_songs_cut', { n: rows.length })) + '</div>' : '') + '</section>';
            (r.libs || []).forEach((l) => {
                const la = its.filter((al) => String(al._lib) === String(l.id));
                if (!la.length) return;
                h += '<section class="mx-fsec"><div class="mx-relhead"><div class="mx-reltt"><h2 class="mx-h2">' + C.esc((String(l.id) === String(id) ? C.T('mx_find_here') + ' · ' : '') + l.name) + '</h2><span class="mx-relnote">' + C.esc(C.T('mu_albums_n', { n: l.n })) + '</span></div></div>'
                    + '<div class="mx-grid mu-grid">' + la.map((al) => albumCard({ id: l.id }, l.storage_id, al)).join('') + '</div></section>';
            });
            if (its.length < Number(r.n || 0)) h += '<div class="mx-note">' + C.esc(C.T('mu_find_more', { n: its.length.toLocaleString() })) + '</div>';
            return h ? '<div class="mx-find">' + h + '</div>' : '<div class="mx-msg" style="flex:1">' + C.esc(C.T('mx_no_result')) + '</div>';
        };
        const findRender = () => {
            const q = st.q.trim(), my = ++fseq;
            $('#mx-sort').hidden = true;
            const mo = $('#mx-more'); if (mo) mo.hidden = true;
            const show = (r) => {
                list = [];
                if (!r || !r.success) { body.innerHTML = '<div class="mx-msg" style="flex:1">' + C.esc((r && r.error) || C.T('mx_load_fail')) + '</div>'; labelPlay(); return; }
                list = (r.items || []).filter((al) => String(al._lib) === String(id));
                $('#mx-count').textContent = C.T('mu_find_count', { a: Number(r.n || 0).toLocaleString(), s: Number(r.songs_n || 0).toLocaleString() });
                body.innerHTML = findHtml(r, q);
                labelPlay();
            };
            const fc = C.S.muFind;
            if (fc && fc.lib === String(id) && fc.q === q && Date.now() - fc.at < 60000) { show(fc.r); return; }
            body.innerHTML = '<div class="mx-loading"><div class="mx-spin"></div></div>';
            C.api('media_find', { lib: id, q, mu: 1 }).then((r) => {
                if (my !== fseq || st.q.trim() !== q || !main.contains(body)) return;
                if (r && r.success) C.S.muFind = { lib: String(id), q, r, at: Date.now() };
                show(r);
            }).catch(() => { if (my === fseq && st.q.trim() === q) show(null); });
        };
        const render = (keep) => {
            if (st.live) { st.live.stop(); st.live = null; }   // 729차
            if (st.q.trim()) { findRender(); return; }
            ++fseq;
            list = filtered();
            const want = keep ? st.shown : 0;
            st.shown = 0;
            $('#mx-count').textContent = st.tab === 'artists' ? C.T('mu_artists_n', { n: list.length }) : C.T('mu_albums_n', { n: list.length });
            $('#mx-sort').hidden = st.tab === 'artists';
            if (st.tab === 'folders') $('#mx-count').textContent = C.T('mu_albums_n', { n: list.length });
            if (!list.length) { body.innerHTML = '<div class="mx-msg" style="flex:1">' + C.esc(C.T('mx_no_result')) + '</div>'; const mo = $('#mx-more'); if (mo) mo.hidden = true; labelPlay(); return; }   // ★ (2026-12-15 10:27, 605차 펜닐 요청 '음악 폴더 재생·전체 재생 단추 디자인 개선' · 펜닐 결정: 글자 달린 알약 단추, 라이브러리 화면만) labelPlay
            if (st.tab === 'folders' && C.folderHtml) {   // ★ (2026-12-07 17:57, 430차 펜닐 요청) 폴더 보기 — 앨범 폴더의 위 폴더(가수 폴더 등)를 따라 들어감
                body.innerHTML = C.folderHtml(st, list, (al) => al.path || '', (al) => albumCard(lib, d.storage_id, al), 'mx-grid mu-grid', true, (al) => '#/album/' + lib.id + '/' + encodeURIComponent(al.key));   // ★ (2026-12-07 22:51, 434차 펜닐 제보) 모든 폴더를 타일로, 앨범 하나뿐인 폴더는 바로 앨범   // ★ (2026-12-07 22:19, 431차 펜닐 제보) 앨범 자신의 폴더 기준(탐색기처럼 모든 폴더가 보이게)
                const mo = $('#mx-more'); if (mo) mo.hidden = true;
                labelPlay();   // ★ (2026-12-15 10:27, 605차 펜닐 요청 '음악 폴더 재생·전체 재생 단추 디자인 개선' · 펜닐 결정: 글자 달린 알약 단추, 라이브러리 화면만)
                return;
            }
            body.innerHTML = '<div class="mx-grid mu-grid" id="mx-grid"></div>';
            labelPlay();   // ★ (2026-12-15 10:27, 605차 펜닐 요청 '음악 폴더 재생·전체 재생 단추 디자인 개선' · 펜닐 결정: 글자 달린 알약 단추, 라이브러리 화면만)
            if (!$('#mx-more-wrap')) main.insertAdjacentHTML('beforeend', '<div class="mx-more-wrap" id="mx-more-wrap"><button type="button" class="mx-btn" id="mx-more">' + C.esc(C.T('mx_more')) + '</button></div>');
            if (C.liveList && list.length >= 40) {   // ★ (2026-12-23 13:03, 729차 펜닐 요청 '미디어/음악 라이브러리 1만·2만 개면 찾기 힘듦') 영상과 같은 것 — 보이는 곳만 채우기 · 위치 줄. 종전: 늘 appendMore(want)
                const rl = list, art = st.tab === 'artists', so = art ? 'name' : (st.sort === 'artist' ? 'name' : st.sort), alive = () => seq === C.S.renderSeq, line = () => 8;
                let rail = null;
                st.live = C.liveList({ box: $('#mx-grid'), n: rl.length, html: cellHtml, title: (i) => art ? rl[i].name : rl[i].title, alive, line, onSize: () => { if (rail) rail.layout(); } });
                st.shown = rl.length;
                const mo = $('#mx-more'); if (mo) mo.hidden = true;
                rail = C.posRail({ host: body, live: st.live, n: rl.length, sort: so, rawTitle: true, title: (i) => art ? rl[i].name : (st.sort === 'artist' ? artistName(rl[i]) : rl[i].title), val: (i) => st.sort === 'year' ? rl[i].year : (C.addedOf ? C.addedOf(rl[i]) : rl[i].mtime), line, label: C.T(art ? 'mx_sort_name' : (st.sort === 'artist' ? 'mu_sort_artist' : 'mx_sort_' + st.sort)), alive });
                return;
            }
            appendMore(want);
            if (C.autoMore) C.autoMore(appendMore);   // ★ (2026-12-08 15:46, 479차 펜닐 요청) 스크롤하면 저절로(미디어와 같은 도우미)
        };
        // ★ (2026-12-15 09:57, 604차 펜닐 요청 '음악 화면에서 폴더·라이브러리 전체 곡 재생 기능 추가') 보이는 앨범 → 곡(서버 media_tracks, 곡 3000개까지). 섞기는 앨범 순서도 먼저 섞어 보내 3000곡을 넘는 라이브러리도 고르게
        const libAlbums = () => {
            if (st.q.trim()) return list;   // ★ (2026-12-20 01:04, 687차 펜닐 요청 '음악에서도 검색 시 그 라이브러리에서만 됨 — 전체 라이브러리에서 노래·앨범·아티스트 찾게') 찾는 중엔 이 라이브러리에서 찾은 앨범
            if (st.tab === 'artists') { const out = []; list.forEach((ar) => ar.albums.forEach((al) => out.push(al))); return out; }
            if (st.tab === 'folders') { const f = st.fdir || ''; return list.filter((al) => { const p = al.path || ''; return !f || p === f || p.indexOf(f + '/') === 0; }).sort((x, y) => C.cmpText(x.path || '', y.path || '')); }
            return list;
        };
        const libPlay = async (shuf) => {
            const als = libAlbums();
            if (!als.length) return;
            let keys = als.map((al) => al.key);
            if (shuf) for (let i = keys.length - 1; i > 0; i--) { const j = Math.floor(Math.random() * (i + 1)); [keys[i], keys[j]] = [keys[j], keys[i]]; }
            keys = keys.slice(0, 5000);
            const btns = main.querySelectorAll('[data-mu-libplay]');
            btns.forEach((b) => { b.disabled = true; });
            let r = null;
            try { r = await C.api('media_tracks', { lib: id }, 'POST', { keys }); } catch (err) { r = null; }
            btns.forEach((b) => { b.disabled = false; });
            if (!r || !r.success) { C.toast((r && r.error) || C.T('mx_load_fail'), true); return; }
            const tl = [];
            (r.albums || []).forEach((al) => (al.tracks || []).forEach((t) => tl.push(trackObj(lib, d.storage_id, al, t))));
            if (!tl.length) { C.toast(C.T('mx_load_fail'), true); return; }
            P.playList(tl, shuf ? -1 : 0, { shuffle: shuf });
            if (r.truncated) C.toast(C.T('mu_play_cut', { n: tl.length }));
        };
        const savePref = () => C.store.set('lib' + id, { tab: st.tab, sort: st.sort });
        main.onclick = (e) => {
            const lp = e.target.closest('[data-mu-libplay]');   // ★ (2026-12-15 09:57, 604차 펜닐 요청 '음악 화면에서 폴더·라이브러리 전체 곡 재생 기능 추가')
            if (lp) { if (!lp.disabled) libPlay(lp.dataset.muLibplay === 'shuffle'); return; }
            const fs = e.target.closest('[data-fs]');   // ★ (2026-12-20 01:04, 687차 펜닐 요청 '음악에서도 검색 시 그 라이브러리에서만 됨 — 전체 라이브러리에서 노래·앨범·아티스트 찾게') 찾은 노래 — 그 곡부터 찾은 노래 목록 재생 · [모두 보기]
            if (fs && st.fsongs && st.fsongs.length) { P.playList(st.fsongs, Number(fs.dataset.fs) || 0, {}); return; }
            const fa = e.target.closest('[data-fsall]');
            if (fa) { body.querySelectorAll('.mu-fsong[hidden]').forEach((x) => { x.hidden = false; }); fa.remove(); return; }
            const fd = e.target.closest('[data-fdir]');   // ★ (2026-12-07 17:57, 430차 펜닐 요청) 폴더 들어가기·위치 줄
            if (fd) { st.fdir = fd.dataset.fdir; render(); const tl = $('.mx-tools'); if (tl && tl.getBoundingClientRect().top < 0) tl.scrollIntoView({ block: 'start' }); return; }
            const tb = e.target.closest('[data-tab]');
            if (tb) { st.tab = tb.dataset.tab; main.querySelectorAll('[data-tab]').forEach((b) => b.setAttribute('aria-pressed', String(b.dataset.tab === st.tab))); savePref(); render(); return; }
            if (e.target.closest('#mx-more')) { appendMore(); }
        };
        $('#mx-sort').onchange = (e) => { st.sort = e.target.value; savePref(); render(); };
        let qt = 0;
        // ★ (2026-12-07 22:19, 431차 펜닐 제보) 앨범 목록에서 먼저 거르고, 곡 제목으로 찾은 앨범을 뒤이어 더함(늦게 온 옛 응답은 버림)
        const trackSearch = async () => {
            const q = st.q.trim().toLowerCase();
            if (!q || st.hitQ === q) return;
            try {
                const r = await C.api('media_search', { lib: id, q });
                if (st.q.trim().toLowerCase() !== q || !r || !r.success) return;
                st.hitQ = q; st.hit = new Set(r.keys || []);
                if (r.keys && r.keys.length) render();
            } catch (e) { /* 곡 검색이 안 되면 앨범 검색만 */ }
        };
        // ★ (2026-12-20 01:04, 687차 펜닐 요청 '음악에서도 검색 시 그 라이브러리에서만 됨 — 전체 라이브러리에서 노래·앨범·아티스트 찾게') 곡 찾기도 전체 찾기(media_find mu=1)가 함께 하므로 trackSearch(이 라이브러리 media_search)는 부르지 않음 — 종전: render(); trackSearch();
        $('#mx-q').oninput = (e) => { clearTimeout(qt); qt = setTimeout(() => { st.q = e.target.value; render(); }, 250); };
        main.onkeydown = (e) => { const row = e.target.closest && e.target.closest('[data-fs]'); if (row && e.key === 'Enter') { e.preventDefault(); row.click(); } };   // ★ (2026-12-20 01:04, 687차 펜닐 요청 '음악에서도 검색 시 그 라이브러리에서만 됨 — 전체 라이브러리에서 노래·앨범·아티스트 찾게') 노래 줄 Enter
        const back = C.S.scroll['lib' + id];
        if (back) { st.shown = back.shown; st.q = back.q || ''; st.fdir = back.fdir || ''; $('#mx-q').value = st.q; render(true); const toBack = () => { window.scrollTo(0, back.y); if (st.live) { st.live.update(); if (st.live.mark) st.live.mark(); } }; if (st.live) toBack(); /* 732차: 자동으로 다시 그릴 때 한 프레임 맨 위가 비치던 것(728차에도 있던 것, 프레임마다 재서 재현) — 높이를 바로 아니 곧바로 맞춤 */ requestAnimationFrame(() => { toBack(); }); /* ★ (687차) 종전: trackSearch(); — 찾기 화면이 곡까지 찾음 */ }
        else render();
        C.S.leaveLib = () => { C.S.scroll['lib' + id] = { y: window.scrollY, shown: st.shown, q: st.q, fdir: st.fdir }; };   // ★ (2026-12-07 17:57, 430차 펜닐 요청) 폴더 보기 자리도
    }

    // ===== 곡 길이·음질(audio_durations — 폴더 단위, 서버 캐시) =====
    const durCache = new Map();   // 'sid|폴더' → {durations, details}
    async function folderDurations(sid, dir) {
        const k = sid + '|' + dir;
        if (durCache.has(k)) return durCache.get(k);
        let r = null;
        for (let i = 0; i < 3; i++) {
            try { r = await C.api('audio_durations', { storage_id: sid, path: dir }); } catch (e) { r = null; }
            if (!r || !r.success || !r.pending) break;
        }
        const v = { durations: (r && r.success && r.durations) || {}, details: (r && r.success && r.details) || {} };
        if (durCache.size > 200) durCache.clear();
        durCache.set(k, v);
        return v;
    }
    async function trackInfo(sid, tracks) {
        const dirs = Array.from(new Set(tracks.map((t) => C.parentOf(t.path))));
        const res = await Promise.all(dirs.map((d) => folderDurations(sid, d)));
        const byDir = {};
        dirs.forEach((d, i) => { byDir[d] = res[i]; });
        tracks.forEach((t) => {
            const r = byDir[C.parentOf(t.path)] || {};
            const n = C.baseName(t.path);
            if (r.durations && r.durations[n] > 0) t.dur = Number(r.durations[n]);
            if (r.details && r.details[n]) t.sr = Number(r.details[n].sample_rate) || 0;
        });
    }
    const qualityOf = (t) => [String(t.ext || '').toUpperCase(), t.sr ? (Math.round(t.sr / 100) / 10) + 'kHz' : ''].filter(Boolean).join(' · ');

    // ===== 앨범 상세(시안 H) =====
    // ★ (2026-12-11 15:01, 529차 펜닐 요청 '음악에서도 상세에 미디어처럼 배경이 있었으면')
    //   앨범·가수 상세 위쪽 배경 — 폴더의 가로 배경 그림(fanart·backdrop·background — 앨범 폴더 → 가수 폴더)을 선명하게(미디어 상세와 같은 진하기),
    //   없거나 못 열면 위쪽 그림 칸에 실제로 뜬 그림(앨범 그림 · 재생 중 곡 그림 · 인터넷 그림)을 크게 흐리게. 같은 주소라 새로 받지 않음(브라우저가 이미 받아 둠).
    //   그림이 하나도 없으면 종전 색 바탕 그대로
    function bgTag(sid, fan) {
        return '<img class="mu-bg" alt="" aria-hidden="true"' + (fan ? ' data-fan="1" src="' + C.esc(C.fileUrl(sid, fan, true)) + '"' : ' hidden') + '>';
    }
    // ★ (2026-12-11 15:20, 531차 펜닐 요청·화면 '음악 상세 배경 — 내가 원하는 건 미디어 상세 배경처럼(흐리게가 아니라)')
    //   529차는 앨범 그림(400px)을 크게 흐려 깔아 미디어 상세(선명한 배경 그림 + 어둡게)와 달랐음 → 흐리지 않고 미디어와 같은 진하기로.
    //   400px 썸네일을 넓게 늘리면 뭉개지므로 원본 그림으로 — 폴더 그림은 원본 파일, 곡 안 그림은 크기 줄이지 않은 것(sz 없음). 원본을 못 받으면 위쪽 그림 그대로
    function bigOf(src) {
        const u = String(src || '');
        if (/action=audio_cover/.test(u)) return u.replace(/&sz=\d+/, '');
        const m = /action=thumbnail&storage_id=([^&]+)&path=([^&]+)/.exec(u);
        if (m) {
            try { const p = decodeURIComponent(escape(atob(decodeURIComponent(m[2])))); return 'api.php?action=download&storage_id=' + m[1] + '&path=' + encodeURIComponent(p) + '&inline=1'; } catch (e) { return u; }
        }
        return u;   // 인터넷 그림 등은 그대로
    }
    function bgFollow(main, cov) {
        const bg = main.querySelector('.mu-head > .mu-bg');
        if (!bg) return;
        const head = bg.parentNode;
        const sync = () => {
            if (bg.dataset.fan) return;   // 배경 그림 파일을 쓰는 중
            const im = cov && cov.querySelector('img');
            if (!im || !im.complete || !im.naturalWidth) return;
            const small = im.currentSrc || im.src;
            if (bg.dataset.small === small) return;
            bg.dataset.small = small;
            bg.src = bigOf(small);
        };
        bg.addEventListener('load', () => { bg.hidden = false; head.classList.add('mu-hasbg'); });
        bg.addEventListener('error', () => {
            if (bg.dataset.fan) { delete bg.dataset.fan; bg.hidden = true; head.classList.remove('mu-hasbg'); bg.removeAttribute('src'); sync(); return; }   // 배경 파일을 못 열면 앨범 그림으로
            const small = bg.dataset.small || '';
            if (small && bg.getAttribute('src') !== small) { bg.src = small; return; }   // 원본을 못 받으면 위쪽 그림 그대로
            bg.hidden = true; head.classList.remove('mu-hasbg');
        });
        if (cov) cov.addEventListener('load', sync, true);   // 위쪽 그림이 (다시) 뜰 때마다 — 재생 중 곡이 바뀌면 같이 바뀜
        sync();
    }
    async function viewAlbum(seq, libId, key) {
        const main = C.main;
        main.innerHTML = '<div class="mx-loading"><div class="mx-spin"></div></div>';
        let r = null;
        try { r = await C.api('media_item', { lib: libId, key }); } catch (e) { r = { success: false, error: C.T('mx_load_fail') }; }   // ★ (2026-12-06 18:41, 417차 재검토) 연결이 끊기면 돌기만 하고 멈춰 있었음
        if (seq !== C.S.renderSeq) return;
        if (!r || !r.success || !r.item || r.item.kind !== 'album') {
            // ★ (2026-12-08 14:52, 477차 펜닐 제보) 앨범 열쇠는 묶기 방식(448·458차)에 따라 달라져, 묶기를 바꾸면 '최근 들은 앨범'(옛 열쇠)이 '항목을 찾을 수 없습니다'였음(재현).
            //   → 최근 들은 앨범 기록의 단서(첫 곡·폴더·제목·가수)로 지금 열쇠의 같은 앨범을 찾아 그리로(기록도 새 열쇠로). 못 찾으면 오류 + 그 기록은 뺌
            if (r && r.success === false) {
                const mv = await findMovedAlbum(libId, key);
                if (seq !== C.S.renderSeq) return;
                if (mv.key) { location.replace('#/album/' + encodeURIComponent(libId) + '/' + encodeURIComponent(mv.key)); return; }
                if (mv.sure) dropRecent(libId, key);   // 목록을 다 읽은 뒤에도 없을 때만 뺌(다시 읽는 중이면 그대로 둠)
            }
            return C.showError((r && r.error) || C.T('mx_not_found'));
        }
        C.renderChrome();
        const al = r.item, lib = r.lib, sid = al.storage_id;
        syncRecent(lib.id, al);   // ★ (2026-12-08 13:54, 469차 펜닐 제보) 최근 들은 앨범 기록의 그림을 서버 최신으로(다른 기기·다른 관리자가 바꾼 경우)
        const tracks = al.tracks || [];
        window.scrollTo(0, 0);
        const discs = Array.from(new Set(tracks.map((t) => t.disc || 0)));
        const multiDisc = discs.length > 1;
        const lrcN = tracks.filter((t) => t.lrc).length;
        const fmts = Array.from(new Set(tracks.map((t) => String(t.ext || '').toUpperCase()))).join(' · ');
        const h0 = C.hue(al.title);
        const artistLink = al.various || !al.artist ? C.esc(artistName(al)) : '<a href="#/artist/' + lib.id + '/' + encodeURIComponent(al.artist) + '">' + C.esc(al.artist) + '</a>';
        let h = '<section class="mu-head" style="--mu-h:' + h0 + '">' + bgTag(sid, al.fanart || al.afanart)   // ★ (2026-12-11 15:01, 529차 펜닐 요청 '음악에서도 상세에 미디어처럼 배경이 있었으면') 배경
            + '<div class="mx-dtop"><button type="button" class="mx-btn" data-act="back">' + C.ico('back') + C.esc(lib.name) + '</button></div>'
            + '<div class="mu-headin">' + coverHtml(sid, al, 'big', 400)
            + '<div class="mu-hinfo"><span class="mu-kind">' + C.esc(C.T('mu_album')) + '</span><h1>' + C.esc(al.title) + '</h1>'
            + '<span class="mu-hmeta">' + artistLink + (al.year ? ' · ' + al.year : '') + ' · ' + C.esc(C.T('mu_tracks_n', { n: tracks.length })) + '<span id="mu-total"></span></span>'
            + '<span class="mu-chips"><span>' + C.esc(fmts) + '</span>' + (lrcN ? '<span>' + C.esc(C.T('mu_lyrics_n', { n: lrcN })) + '</span>' : '') + (al.genre ? '<span>' + C.esc(al.genre) + '</span>' : '') + '</span>'
            + '</div></div></section>';
        h += '<div class="mu-body"><div class="mu-mainc">'
            + '<div class="mu-acts"><button type="button" class="mu-bigplay" data-mu-act="play" aria-label="' + C.esc(C.T('mx_play')) + '">' + mi('play') + '</button>'
            + '<button type="button" class="mu-iconbtn" data-mu-act="shuffle" aria-label="' + C.esc(C.T('mu_shuffle')) + '" title="' + C.esc(C.T('mu_shuffle')) + '">' + mi('shuffle') + '</button>'
            // ★ (2026-12-15 11:16, 607차 펜닐 요청 '음악 — 이어서 재생, 다른 플레이어(Subsonic·Plex·젤리핀 등) 보고 개선' · 알아서) 대기열에 추가 — 누르면 [다음에 재생]·[대기열 끝에 추가]
            + '<span class="mu-qaddw"><button type="button" class="mu-iconbtn" data-mu-act="qadd" aria-haspopup="menu" aria-expanded="false" aria-label="' + C.esc(C.T('mu_qadd')) + '" title="' + C.esc(C.T('mu_qadd')) + '">' + mi('qadd') + '</button>'
            + '<span class="mu-qmenu" role="menu" hidden><button type="button" role="menuitem" data-mu-act="qnext">' + C.esc(C.T('mu_qnext')) + '</button><button type="button" role="menuitem" data-mu-act="qend">' + C.esc(C.T('mu_qend')) + '</button></span></span>'
            + (C.S.isAdmin ? '<button type="button" class="mu-iconbtn" data-mu-act="art" aria-label="' + C.esc(C.T('mu_art')) + '" title="' + C.esc(C.T('mu_art')) + '">' + C.ico('imgedit') + '</button>' : '')   /* ★ (2026-12-08 14:35, 473차 펜닐 요청) 그림 → 그림+연필(바꾸기) */   // ★ (2026-12-08 08:36, 460차 펜닐 요청) 앨범 그림 고르기(관리자)
            + (C.S.isAdmin ? '<button type="button" class="mu-iconbtn" data-mu-act="link" aria-label="' + C.esc(C.T('mu_lk_btn')) + '" title="' + C.esc(C.T('mu_lk_btn')) + '">' + C.ico('globe') + '</button>' : '')   // ★ (2026-12-15 18:46, 616차 펜닐 요청 '음악 앨범 연결 고치기' · 알아서 진행)
            + '</div>'   // ★ (2026-12-07 23:29, 441차 펜닐 요청) [폴더 열기] 없앰
            + '<div class="mu-tracks" role="table"><div class="mu-tr head" role="row"><span role="columnheader">#</span><span role="columnheader">' + C.esc(C.T('mu_col_title')) + '</span>'
            + '<span role="columnheader" class="mu-c-q">' + C.esc(C.T('mu_col_quality')) + '</span><span role="columnheader" class="mu-c-l">' + C.esc(C.T('mu_col_lyrics')) + '</span><span role="columnheader" class="mu-c-d">' + C.esc(C.T('mu_col_len')) + '</span></div>';
        let lastDisc = null;
        let seqNo = 0;   // ★ (2026-12-07 23:47, 446차 펜닐 제보) 번호는 보이는 순서대로 1, 2, 3…(CD 가 여럿이면 CD 마다 1부터) — 종전엔 곡 태그의 트랙 번호라 5, 12, 3 처럼 섞이거나 건너뛰었음(재현: 가사 앨범 1·2·3·4·6·7·8)
        tracks.forEach((t, i) => {
            if (multiDisc && t.disc !== lastDisc) { lastDisc = t.disc; seqNo = 0; h += '<div class="mu-disc">' + mi('disc') + C.esc(C.T('mu_disc', { n: t.disc || 1 })) + '</div>'; }
            const showArtist = t.artist && (al.various || t.artist !== al.artist);   // ★ (2026-12-07 23:24, 439차) '여러 아티스트' 앨범(모음 폴더)은 줄마다 가수 — 종전엔 대표 가수와 같은 곡의 가수가 빠졌음
            h += '<div class="mu-tr" role="row" tabindex="0" data-mu-idx="' + i + '" data-path="' + C.esc(t.path) + '"><span class="mu-no" role="cell"><span>' + (++seqNo) + '</span>' + mi('play', 'mu-noplay') + '</span>'
                + '<span class="mu-tt" role="cell"><b>' + C.esc(t.title) + '</b>' + (showArtist ? '<span>' + C.esc(t.artist) + '</span>' : '') + '</span>'
                + '<span class="mu-c-q" role="cell" data-q></span><span class="mu-c-l" role="cell">' + (t.lrc ? '<button type="button" class="mu-lbtn" data-mu-lyr="' + i + '" aria-label="' + C.esc(C.T('mu_lyrics') + ' — ' + t.title) + '" title="' + C.esc(C.T('mu_lyrics')) + '">' + mi('lyrics') + '</button>' : '') + '</span><span class="mu-c-d" role="cell" data-d></span></div>';
        });
        h += '</div></div>';
        // 오른쪽: 앨범 정보 · 폴더 안 다른 파일 · 가수의 다른 앨범
        // ★ (2026-12-08 14:28, 472차 펜닐 요청) 재생 중인 이 앨범 곡의 '곡 정보' 칸 — 틀면 앨범 정보 자리에 보이고, 안 틀면 앨범 정보
        h += '<aside class="mu-aside"><section class="mu-box" id="mu-tbox" hidden></section><section class="mu-box" id="mu-abox"><b>' + C.esc(C.T('mu_album_info')) + '</b><div class="mx-kv" id="mu-akv">'
            + (al.year ? '<span>' + C.esc(C.T('mu_released')) + '</span><span>' + al.year + '</span>' : '')
            + (al.genre ? '<span>' + C.esc(C.T('mu_genre')) + '</span><span>' + C.esc(al.genre) + '</span>' : '')
            + '<span>' + C.esc(C.T('mu_total_len')) + '</span><span id="mu-total2">…</span>'
            + '<span>' + C.esc(C.T('mu_size')) + '</span><span>' + C.esc(C.fmtSize(al.size)) + '</span>'
            + '<span>' + C.esc(C.T('mx_location')) + '</span><span>' + C.esc('/' + al.path) + '</span>'
            + '<span>' + C.esc(C.T('mx_source')) + '</span><span id="mu-asrc">' + C.esc([al.src_tag ? C.T('mu_src_tag') : C.T('mu_src_folder'), al.cover ? C.baseName(al.cover) : ''].filter(Boolean).join(' · ')) + '</span>'
            + '</div></section>';
        if ((al.extras || []).length) {
            h += '<section class="mu-box"><b>' + C.esc(C.T('mu_other_files')) + '</b><div class="mu-files">'
                + al.extras.map((x) => { const ext = (x.path.split('.').pop() || '').toUpperCase(); return '<a href="' + C.esc(C.fileUrl(sid, x.path, true)) + '" target="_blank" rel="noopener"><span class="mu-ext" style="background:hsl(' + C.hue(ext) + ' 45% 38%)">' + C.esc(ext.slice(0, 4)) + '</span><span class="mu-fn">' + C.esc(C.baseName(x.path)) + '</span><span class="mu-fs">' + C.esc(C.fmtSize(x.size)) + '</span></a>'; }).join('')
                + '</div></section>';
        }
        h += '<section class="mu-more" id="mu-more"></section></aside></div>';
        main.innerHTML = h;
        main.classList.add('mu-fixhead');   // ★ (2026-12-08 14:40, 474차 펜닐 요청) PC(1024px 이상)는 위쪽(그림·제목·단추·표 머리줄) 고정, 곡 목록만 스크롤(fs-media.css) — 휴대폰은 종전대로
        netAlbum(seq, lib, sid, al, main);   // ★ (2026-12-08 14:03, 470차 펜닐 요청) 인터넷 정보는 화면을 먼저 그린 뒤 따로
        // ★ (2026-12-08 00:08, 449차 펜닐 제보) 위쪽 큰 그림 — 이 앨범 곡을 재생 중이면 그 곡 그림(곡 안 그림 → 폴더 그림), 아니면 앨범 그림. 종전엔 첫 곡 그림으로 고정이라
        //   곡마다 그림이 다른 모음 폴더(TOP100 등)에서 재생해도 바뀌지 않았음. 보통 앨범은 곡 그림이 같아 보이는 차이 없음
        const headCov = main.querySelector('.mu-headin .mu-cover');
        bgFollow(main, headCov);   // ★ (2026-12-11 15:01, 529차 펜닐 요청 '음악에서도 상세에 미디어처럼 배경이 있었으면') 배경 그림 파일이 없으면 위쪽 앨범 그림(재생 중이면 그 곡 그림·인터넷 그림)을 흐리게 따라감
        let headKey = '';   // 처음엔 앨범 그림(서버가 그린 그대로)
        const drawHead = (cur) => {
            if (!headCov) return;
            const inAlbum = !!(cur && cur.sid === sid && tracks.some((t) => t.path === cur.path));
            const k = inAlbum ? cur.path : '';
            if (k === headKey) return;
            headKey = k;
            const pick = inAlbum ? cur : albumPick(sid, al, 400);   // ★ (2026-12-08 08:36, 460차) 고른 앨범 그림
            const old = headCov.querySelector('img');
            if (old) old.remove();
            headCov.classList.remove('has-img');
            headCov.insertAdjacentHTML('afterbegin', artTag(pick));
            webFallback(headCov);   // ★ (2026-12-08 14:15, 471차 재검토) 인터넷 그림(470차)이 있으면 곡 그림이 없을 때 대신 — 종전엔 재생하면 위쪽 그림이 사라졌음(재현)
        };
        // ★ (2026-12-08 14:28, 472차 펜닐 요청) 곡 정보 칸 — 곡 태그(앨범·연도·장르·음질·길이) + 인터넷 곡 정보(원래 앨범·발매일·종류·장르, 받으면 덧붙임). 같은 곡은 한 번만 물음
        const tNet = new Map();
        let infoKey = '\u0000';
        const drawInfo = (cur) => {
            const tbox = main.querySelector('#mu-tbox'), abox = main.querySelector('#mu-abox');
            if (!tbox || !abox) return;
            const t = cur && cur.sid === sid ? tracks.find((x) => x.path === cur.path) : null;
            const k = t ? t.path : '';
            if (k === infoKey) return;
            infoKey = k;
            if (!t) { tbox.hidden = true; abox.hidden = false; return; }
            const row = (a, b) => (b === '' || b === undefined || b === null || b === 0) ? '' : kvRow(a, String(b));
            const own = (k) => Object.prototype.hasOwnProperty.call(t, k);   // ★ (2026-12-08 14:48, 476차 재검토) 곡 태그는 앨범과 다를 때만 옴 — 없으면 앨범 값
            const tAlbum = own('al') ? t.al : al.title;
            const tGenre = own('gn') ? t.gn : al.genre;
            tbox.innerHTML = '<b>' + C.esc(C.T('mu_track_info')) + '</b><div class="mx-kv" id="mu-tkv">'
                + row(C.T('mu_col_title'), t.title) + row(C.T('mu_artist'), t.artist || al.artist || '') + row(C.T('mu_album'), tAlbum)
                + row(C.T('mu_t_year'), own('yr') ? t.yr : al.year) + row(C.T('mu_genre'), tGenre)
                + row(C.T('mu_col_quality'), qualityOf(t)) + row(C.T('mu_col_len'), t.dur ? fmtDur(t.dur) : '') + row(C.T('mu_file'), C.baseName(t.path))
                + '<span>' + C.esc(C.T('mx_source')) + '</span><span id="mu-tsrc">' + C.esc(C.T('mu_src_tag')) + '</span></div>';
            tbox.hidden = false; abox.hidden = true;
            const apply = (d) => {
                if (!d || infoKey !== t.path || seq !== C.S.renderSeq) return;
                const kv = tbox.querySelector('#mu-tkv');
                let add = '';
                if (d.album && MXnorm(d.album) !== MXnorm(tAlbum)) add += kvRow(C.T('mu_t_orig'), d.album);
                if (d.date) add += kvRow(C.T('mu_net_date'), d.date);
                if (d.type) add += kvRow(C.T('mu_net_type'), trType(d.type));
                if (!tGenre && (d.genres || []).length) add += kvRow(C.T('mu_genre'), d.genres.join(', '));
                const src = tbox.querySelector('#mu-tsrc');
                if (add && kv && src) { src.parentNode.insertBefore(document.createRange().createContextualFragment(add), src.previousSibling); src.textContent += ' · MusicBrainz'; }
                if (d.cover && headCov) { headCov.dataset.web = d.cover; webFallback(headCov); }   // 곡 안 그림이 없으면 그 곡 원래 앨범 그림
            };
            if (tNet.has(t.path)) { apply(tNet.get(t.path)); return; }
            C.api('mu_net_track', { lib: lib.id, key: al.key, path: t.path }).then((r) => { const d = (r && r.success && r.info) ? r.info : null; tNet.set(t.path, d); apply(d); }).catch(() => {});
        };
        // ★ (2026-12-08 14:45, 475차 펜닐 요청) 재생 곡이 바뀌면 곡 목록도 그 곡으로 스크롤(PC — 곡 목록만 스크롤되는 474차 화면). 이미 보이면 그대로, 안 보이면 위에서 1/3 자리로 부드럽게.
        //   목록을 직접 보고 있으면(4초 안에 휠·끌기·키) 끌고 가지 않음. 휴대폰(페이지 전체 스크롤)은 보던 자리가 튀지 않게 그대로
        const trBox = main.querySelector('.mu-tracks');
        let lastPlayPath = null, userScrollAt = 0;
        if (trBox) ['wheel', 'touchmove', 'pointerdown', 'keydown'].forEach((ev) => trBox.addEventListener(ev, () => { userScrollAt = Date.now(); }, { passive: true }));
        const revealPlaying = (path, smooth) => {
            if (!trBox || !main.classList.contains('mu-fixhead') || trBox.scrollHeight <= trBox.clientHeight + 2) return;
            if (Date.now() - userScrollAt < 4000) return;
            const row = [...trBox.querySelectorAll('.mu-tr[data-mu-idx]')].find((r) => r.dataset.path === path);
            if (!row) return;
            const head = trBox.querySelector('.mu-tr.head');
            const bt = trBox.getBoundingClientRect(), rt = row.getBoundingClientRect();
            const top = bt.top + (head ? head.offsetHeight : 0);
            if (rt.top >= top && rt.bottom <= bt.bottom) return;   // 이미 보임
            trBox.scrollTo({ top: Math.max(0, trBox.scrollTop + (rt.top - bt.top) - trBox.clientHeight * 0.33), behavior: smooth ? 'smooth' : 'auto' });
        };
        const markPlaying = () => {
            const cur = P.cur();
            main.querySelectorAll('.mu-tr[data-mu-idx]').forEach((row) => row.classList.toggle('on', !!(cur && cur.sid === sid && cur.path === row.dataset.path)));
            const pp = cur && cur.sid === sid && tracks.some((x) => x.path === cur.path) ? cur.path : '';
            if (pp !== lastPlayPath) { const first = lastPlayPath === null; lastPlayPath = pp; if (pp) revealPlaying(pp, !first); }   // ★ (2026-12-08 14:45, 475차 펜닐 요청) 곡이 바뀔 때만(처음 열 때는 바로)
            const inAl = !!(cur && cur.sid === sid && tracks.some((x) => x.path === cur.path));
            if (headCov && headKey !== (inAl ? cur.path : '')) headCov.dataset.web = headCov.dataset.alweb || '';   // ★ (2026-12-08 14:28, 472차 펜닐 요청) 곡이 바뀌면 인터넷 그림은 앨범 것부터(곡 것은 받으면)
            drawHead(cur);
            drawInfo(cur);
        };
        markPlaying();
        P.onChange.add(markPlaying);
        C.S.leaveLib = () => { P.onChange.delete(markPlaying); };
        const playFrom = (i, shuffle) => P.playList(tracks.map((t) => trackObj(lib, sid, al, t)), i, { shuffle });
        main.onclick = (e) => {
            const a = e.target.closest('[data-mu-act]');
            if (a) {
                const qa = a.dataset.muAct;   // ★ (2026-12-15 11:16, 607차 펜닐 요청 '음악 — 이어서 재생, 다른 플레이어(Subsonic·Plex·젤리핀 등) 보고 개선' · 알아서) 대기열에 추가 메뉴
                if (qa === 'qadd') { const m = a.parentNode.querySelector('.mu-qmenu'); m.hidden = !m.hidden; a.setAttribute('aria-expanded', String(!m.hidden)); return; }
                if (qa === 'qnext' || qa === 'qend') { const m = a.closest('.mu-qmenu'); m.hidden = true; m.parentNode.querySelector('[data-mu-act="qadd"]').setAttribute('aria-expanded', 'false'); const n = P.queueAdd(tracks.map((t) => trackObj(lib, sid, al, t)), qa === 'qnext'); C.toast(n ? C.T(qa === 'qnext' ? 'mu_qnext_ok' : 'mu_qend_ok', { n }) : C.T('mu_qfull', { n: P.QMAX })); return; }
                if (a.dataset.muAct === 'play') playFrom(0, false); else if (a.dataset.muAct === 'shuffle') playFrom(-1, true);
                else if (a.dataset.muAct === 'art') openArt(lib, sid, al, () => { headKey = '\u0000'; drawHead(P.cur()); });   // ★ (2026-12-08 08:36, 460차) 고르면 위쪽 그림도 바로
                else if (a.dataset.muAct === 'link') openLink(lib, al);   // ★ (2026-12-15 18:46, 616차 펜닐 요청 '음악 앨범 연결 고치기' · 알아서 진행)
                return;
            }
            const lb = e.target.closest('[data-mu-lyr]');   // ★ (2026-12-07 22:51, 434차 펜닐 제보) 가사 표시를 누르면 가사 창(재생은 그대로)
            if (lb) { showLyrics(sid, tracks[Number(lb.dataset.muLyr)]); return; }
            const row = e.target.closest('.mu-tr[data-mu-idx]');
            if (row) {
                const cur = P.cur();
                if (cur && cur.sid === sid && cur.path === row.dataset.path) { P.toggle(); return; }
                playFrom(Number(row.dataset.muIdx), false);
            }
        };
        main.onkeydown = (e) => { const row = e.target.closest && e.target.closest('.mu-tr[data-mu-idx]'); if (row && (e.key === 'Enter') && !e.target.closest('[data-mu-lyr]')) { e.preventDefault(); row.click(); } };   // ★ (2026-12-07 22:51, 434차 펜닐 제보) 가사 단추의 Enter 는 단추 그대로
        // 길이·음질은 늦게
        trackInfo(sid, tracks).then(() => {
            if (seq !== C.S.renderSeq) return;
            let total = 0, known = 0;
            main.querySelectorAll('.mu-tr[data-mu-idx]').forEach((row) => {
                const t = tracks[Number(row.dataset.muIdx)];
                if (t.dur) { total += t.dur; known++; }
                row.querySelector('[data-d]').textContent = t.dur ? fmtDur(t.dur) : '';
                row.querySelector('[data-q]').textContent = qualityOf(t);
            });
            const txt = known ? fmtLong(total) : '-';
            const a1 = $('#mu-total'); if (a1 && known) a1.textContent = ', ' + txt;
            const a2 = $('#mu-total2'); if (a2) a2.textContent = txt;
        });
        // 가수의 다른 앨범
        if (!al.various && al.artist) {
            C.getLibData(libId).then((d) => {
                if (seq !== C.S.renderSeq) return;
                const others = d.items.filter((x) => x.key !== al.key && !x.various && artistKey(x.artist) === artistKey(al.artist)).sort((x, y) => (y.year || 0) - (x.year || 0)).slice(0, 6);
                const box = $('#mu-more');
                if (!box || !others.length) return;
                box.innerHTML = '<b>' + C.esc(C.T('mu_more_by', { name: al.artist })) + '</b><div class="mu-minigrid">' + others.map((x) => albumCard(lib, d.storage_id, x)).join('') + '</div>';
            }).catch(() => {});
        }
    }

    // ===== 아티스트(시안 I) =====
    // ★ (2026-12-08 14:03, 470차 펜닐 요청) 음악 인터넷 정보(MusicBrainz) — 화면을 먼저 그리고 따로 받아 채움. 꺼져 있거나 못 찾으면 그대로(아무것도 안 바꿈)
    const RT_KO = { Album: '정규 앨범', Single: '싱글', EP: 'EP', Broadcast: '방송', Other: '기타', Compilation: '컴필레이션', Soundtrack: '사운드트랙', Spokenword: '낭독',
        Interview: '인터뷰', Audiobook: '오디오북', 'Audio drama': '오디오 드라마', Live: '라이브', Remix: '리믹스', 'DJ-mix': 'DJ 믹스', 'Mixtape/Street': '믹스테이프', Demo: '데모', 'Field recording': '현장 녹음' };
    const AT_KO = { Person: '개인', Group: '그룹', Orchestra: '오케스트라', Choir: '합창단', Character: '캐릭터', Other: '기타' };
    const ko = () => ((window.MX && MX.lang) || 'ko') !== 'en';
    const trType = (s) => ko() ? String(s).split(' · ').map((x) => RT_KO[x] || x).join(' · ') : s;
    const kvRow = (k, v) => '<span>' + C.esc(k) + '</span><span>' + C.esc(v) + '</span>';
    const MXnorm = (s) => String(s || '').toLowerCase().replace(/[\s\p{P}\p{S}]+/gu, '');   // ★ (2026-12-08 14:28, 472차 펜닐 요청) '원래 앨범'이 곡 앨범과 같은지(같으면 안 보임)
    async function netAlbum(seq, lib, sid, al, main) {
        let r = null;
        try { r = await C.api('mu_net_album', { lib: lib.id, key: al.key }); } catch (e) { r = null; }
        if (seq !== C.S.renderSeq || !r || !r.success || !r.info) return;
        const d = r.info;
        const kv = main.querySelector('#mu-akv');
        if (kv) {
            let add = '';
            // 발매일 — 태그 연도와 맞을 때만(다르면 태그 연도가 우선 — 내 파일 정보 우선)
            if (d.date && (!al.year || String(d.date).indexOf(String(al.year)) === 0) && String(d.date).length > 4) add += kvRow(C.T('mu_net_date'), d.date);
            if (d.type) add += kvRow(C.T('mu_net_type'), trType(d.type));
            if (d.label) add += kvRow(C.T('mu_net_label'), d.label);
            if (d.catno) add += kvRow(C.T('mu_net_catno'), d.catno);
            if (d.country) add += kvRow(C.T('mu_net_country'), d.country);
            if (!al.genre && (d.genres || []).length) add += kvRow(C.T('mu_genre'), d.genres.join(', '));
            if (add) kv.insertAdjacentHTML('afterbegin', add);
            const src = main.querySelector('#mu-asrc');
            if (src && add) src.textContent += ' · MusicBrainz';
        }
        // 그림 — 이 앨범에 내 그림(고른 그림·첫 곡 안 그림·폴더 그림)이 하나도 없을 때만 Cover Art Archive
        if (d.cover && !al.art_i) {
            const head = main.querySelector('.mu-headin .mu-cover');
            if (!head) return;
            head.dataset.web = d.cover;   // ★ (2026-12-08 14:15, 471차 재검토) 재생 중 곡 그림으로 바뀔 때도 쓰게(drawHead)
            head.dataset.alweb = d.cover;   // ★ (2026-12-08 14:28, 472차 펜닐 요청) 앨범 인터넷 그림(곡이 바뀌면 이것부터)
            webFallback(head);
        }
    }
    /** ★ (2026-12-08 14:15, 471차 재검토) 위쪽 그림 칸에 내 그림이 없으면(또는 실패하면) 인터넷 그림(data-web) — 470차 netAlbum 안에 있던 것을 재생 중 바꿀 때도 쓰게 뺌 */
    function webFallback(head) {
        const w = head && head.dataset.web;
        if (!w) return;
        const im = head.querySelector('img');
        if (!im) { head.insertAdjacentHTML('afterbegin', '<img data-mu="1" alt="" src="' + C.esc(w) + '">'); head.classList.add('has-img'); }
        else if (!(im.complete && im.naturalWidth > 0) && !im.dataset.fb) im.dataset.fb = w;   // 아직 받는 중이면 실패했을 때 쓰게
    }
    async function netArtist(seq, lib, name) {
        let r = null;
        try { r = await C.api('mu_net_artist', { lib: lib.id, name }); } catch (e) { r = null; }
        if (seq !== C.S.renderSeq || !r || !r.success) return;
        if (r.pic) {   // ★ (2026-12-15 17:31, 614차 펜닐 요청 '음악 인터넷 정보 개선 — 가수 사진') 가수 화면을 열어 처음 받은 가수 사진 — 위쪽 동그라미를 바꿈(이미 그 사진이면 그대로)
            const hc = document.querySelector('.mu-head.artist .mu-headin .mu-cover');
            const im = hc && hc.querySelector('img');
            if (hc && (!im || im.getAttribute('src') !== r.pic)) {
                if (im) { if (!im.dataset.fb) im.dataset.fb = im.getAttribute('src'); im.src = r.pic; }
                else { hc.insertAdjacentHTML('afterbegin', '<img data-mu="1" alt="" src="' + C.esc(r.pic) + '">'); }
            }
            const hm = document.querySelector('.mu-head.artist .mu-hmeta');   // 사진 출처 — 가수 이름 아래 줄(정보 상자가 없어도)
            if (hm && !hm.querySelector('.mu-picsrc')) hm.insertAdjacentHTML('beforeend', '<span class="mu-picsrc"> · ' + C.esc(C.T('mu_net_pic_src')) + '</span>');
        }
        if (!r.info) return;
        const d = r.info;
        const box = document.getElementById('mu-arnet');
        if (!box) return;
        const span = d.begin ? (String(d.begin).slice(0, 4) + ' ~ ' + (d.end ? String(d.end).slice(0, 4) : (d.ended ? '?' : ''))).trim() : '';
        let kv = '';
        if (d.type) kv += kvRow(C.T('mu_net_atype'), ko() ? (AT_KO[d.type] || d.type) : d.type);
        if (d.area || d.country) kv += kvRow(C.T('mu_net_country'), [d.area, d.country && d.country !== d.area ? d.country : ''].filter(Boolean).join(' · '));
        if (span) kv += (d.type === 'Person' && !d.end && !d.ended) ? kvRow(C.T('mu_net_birth'), String(d.begin)) : kvRow(C.T(d.type === 'Person' ? 'mu_net_born' : 'mu_net_active'), span);   // 개인이 살아 있으면 '출생 1988-07-23'
        if ((d.genres || []).length) kv += kvRow(C.T('mu_genre'), d.genres.join(', '));
        if (d.disambig) kv += kvRow(C.T('mu_net_note'), d.disambig);
        if (!kv) return;
        box.innerHTML = '<section class="mu-box mu-arbox"><b>' + C.esc(C.T('mu_artist_info')) + '</b><div class="mx-kv">' + kv + '</div><span class="mu-netsrc">MusicBrainz</span></section>';
    }
    async function viewArtist(seq, libId, name) {
        const main = C.main;
        main.innerHTML = '<div class="mx-loading"><div class="mx-spin"></div></div>';
        let d;
        try { d = await C.getLibData(libId); } catch (e) { if (seq === C.S.renderSeq) C.showError(e.message); return; }
        if (seq !== C.S.renderSeq) return;
        C.renderChrome();
        const lib = d.lib, sid = d.storage_id;
        const ar = artistsOf(d.items).find((a) => artistKey(a.name) === artistKey(name));
        if (!ar) return C.showError(C.T('mx_not_found'));
        window.scrollTo(0, 0);
        const dirs = Array.from(new Set(ar.albums.map((a) => C.parentOf(a.path))));
        const h0 = C.hue(ar.name);
        const arFan = (ar.albums.find((a) => a.afanart) || {}).afanart || (ar.albums.length === 1 ? ar.albums[0].fanart || '' : '');   // ★ (2026-12-11 15:01, 529차 펜닐 요청 '음악에서도 상세에 미디어처럼 배경이 있었으면') 가수 폴더 배경 → (앨범 하나면) 앨범 배경
        main.innerHTML = '<section class="mu-head artist" style="--mu-h:' + h0 + '">' + bgTag(sid, arFan)
            + '<div class="mx-dtop"><button type="button" class="mx-btn" data-act="back">' + C.ico('back') + C.esc(lib.name) + '</button></div>'
            + '<div class="mu-headin">' + artistCover(sid, ar, 'big round', 400)   // ★ (2026-12-15 17:31, 614차 펜닐 요청 '음악 인터넷 정보 개선 — 가수 사진')
            + '<div class="mu-hinfo"><span class="mu-kind">' + C.esc(C.T('mu_artist')) + '</span><h1>' + C.esc(ar.name) + '</h1>'
            + '<span class="mu-hmeta">' + C.esc([C.T('mu_albums_n', { n: ar.albums.length }), C.T('mu_tracks_n', { n: ar.tracks }), C.fmtSize(ar.size)].join(' · ')) + '</span></div></div></section>'
            + '<div class="mu-body"><div class="mu-mainc">'
            + '<div class="mu-acts"><button type="button" class="mu-bigplay" data-mu-act="play" aria-label="' + C.esc(C.T('mx_play')) + '">' + mi('play') + '</button>'
            + '<button type="button" class="mu-iconbtn" data-mu-act="shuffle" aria-label="' + C.esc(C.T('mu_shuffle')) + '" title="' + C.esc(C.T('mu_shuffle')) + '">' + mi('shuffle') + '</button>'
            + (C.S.isAdmin ? '<button type="button" class="mu-iconbtn" data-mu-act="plink" aria-label="' + C.esc(C.T('mu_pk_btn')) + '" title="' + C.esc(C.T('mu_pk_btn')) + '">' + C.ico('globe') + '</button>' : '')   // ★ (2026-12-15 21:18, 618차 펜닐 요청 '알아서 진행' — 가수 사진 고치기)
            + '</div>'   // ★ (2026-12-08 13:32, 467차 펜닐 요청 — 웹하드로 넘어가는 단추 없앰) 가수 화면 [폴더 열기] 뺌
            + '<div id="mu-arnet"></div>'   // ★ (2026-12-08 14:03, 470차 펜닐 요청) 아티스트 정보(MusicBrainz) — 받으면 채움
            + '<h2 class="mx-h2">' + C.esc(C.T('mu_albums')) + '</h2><div class="mx-grid mu-grid">' + ar.albums.map((a) => albumCard(lib, sid, a)).join('') + '</div>'
            + '</div></div>';
        bgFollow(main, main.querySelector('.mu-headin .mu-cover'));   // ★ (2026-12-11 15:01, 529차 펜닐 요청 '음악에서도 상세에 미디어처럼 배경이 있었으면')
        netArtist(seq, lib, ar.name);   // ★ (2026-12-08 14:03, 470차 펜닐 요청) 아티스트 정보
        main.onclick = async (e) => {
            const a = e.target.closest('[data-mu-act]');
            if (!a) return;
            if (a.dataset.muAct === 'plink') { openPicLink(lib, ar.name); return; }   // ★ (2026-12-15 21:18, 618차 펜닐 요청 '알아서 진행' — 가수 사진 고치기) 재생 단추가 아님
            a.disabled = true;
            const list = [];
            // ★ (2026-12-06 18:41, 417차 재검토) 연결이 끊기면 단추가 눌린 채(disabled) 남고 오류만 났음(재현: 오프라인에서 누르기) — 끝나면 늘 되살리고 알림
            try {
                for (const al of ar.albums) {   // 앨범 순서대로(최근 앨범 먼저) 곡을 이어 붙임
                    const r = await C.api('media_item', { lib: libId, key: al.key });
                    if (r && r.success && r.item) (r.item.tracks || []).forEach((t) => list.push(trackObj(lib, sid, r.item, t)));
                }
            } catch (err) { list.length = 0; C.toast(C.T('mx_load_fail'), true); }   // 일부만 받았으면 틀지 않음
            a.disabled = false;
            if (list.length) P.playList(list, a.dataset.muAct === 'shuffle' ? -1 : 0, { shuffle: a.dataset.muAct === 'shuffle' });
        };
    }

    // 앨범 카드의 ▶ — 그 앨범을 처음부터
    document.addEventListener('click', async (e) => {
        const b = e.target.closest('[data-mu-play-album]');
        if (!b) return;
        e.preventDefault(); e.stopPropagation();
        const [libId, key] = b.dataset.muPlayAlbum.split('|');
        b.disabled = true;
        let r = null;
        try { r = await C.api('media_item', { lib: libId, key }); } catch (err) { r = null; }   // ★ (2026-12-06 18:41, 417차 재검토) 연결이 끊기면 ▶ 가 눌린 채 남았음(재현) — 아래에서 알림
        b.disabled = false;
        if (!r || !r.success || !r.item || !(r.item.tracks || []).length) { C.toast((r && r.error) || C.T('mx_load_fail'), true); return; }
        P.playList(r.item.tracks.map((t) => trackObj(r.lib, r.item.storage_id, r.item, t)), 0, {});
    }, true);

    function trackObj(lib, sid, al, t) {
        return { alc: { key: al.key, title: al.title, artist: al.artist || '', various: !!al.various, year: al.year || 0, cover: al.cover || '', first: al.first || '', art_t: al.art_t || '', art_i: al.art_i || '', path: al.path || '' },   // ★ (2026-12-08 14:52, 477차 펜닐 제보) path — 묶기가 바뀌어 열쇠가 달라져도 찾게   // ★ (2026-12-07 17:57, 430차 펜닐 요청) 최근 들은 앨범 기록용 · ★ 460차 고른 그림도
                 sid, lib: lib.id, albumKey: al.key, album: t.al || al.title, albumArtist: al.artist || '', path: t.path, title: t.title, artist: t.artist || al.artist || '', ext: t.ext,   // ★ (2026-12-08 14:28, 472차 펜닐 요청) 곡 태그의 앨범이 있으면 그것(모음 폴더 — 재생 막대·잠금화면)
                 cover: albumCoverUrl(sid, al, 400), audioCover: AC_EXT.test(t.path) ? audioCoverUrl(sid, t.path) : '', lrc: !!t.lrc, dur: t.dur || 0, size: t.size || 0 };
    }

    // ===== 재생기 =====
    const P = {
        audio: null, list: [], order: [], pos: -1, loop: 'all', shuffle: false, vol: 0.8, ab: { a: null, b: null }, lyrics: null, lyricsFor: '', lyricsSynced: false,
        onChange: new Set(), failRun: 0, wasPlaying: false,
        qDirty: false, restoreAt: 0, restoring: false,   // ★ (2026-12-15 11:16, 607차 펜닐 요청 '음악 — 이어서 재생, 다른 플레이어(Subsonic·Plex·젤리핀 등) 보고 개선' · 알아서) 대기열을 이 기기에 다시 적을 때 · 이어 듣기 위치(초)
        cur() { return this.pos >= 0 ? this.list[this.order[this.pos]] : null; }
    };
    function initPlayer() {
        const a = new Audio();
        a.preload = 'auto';
        P.audio = a;
        const lp = lsGet('fap-loop'); if (['all', 'one', 'none'].includes(lp)) P.loop = lp;
        P.shuffle = lsGet('fap-shuffle') === '1';
        const v = parseFloat(lsGet('fap-volume')); if (isFinite(v) && v >= 0 && v <= 1) P.vol = v;
        a.volume = P.vol;
        a.addEventListener('timeupdate', onTime);
        a.addEventListener('play', () => { drawBar(); msState(); });
        a.addEventListener('pause', () => { drawBar(); msState(); });
        a.addEventListener('loadedmetadata', () => { const c = P.cur(); if (c && isFinite(a.duration)) c.dur = a.duration; drawBar(); });
        a.addEventListener('playing', () => { P.failRun = 0; });
        a.addEventListener('volumechange', drawVol);
        a.addEventListener('ended', () => {
            if (P.ab.a !== null && P.ab.b !== null) { a.currentTime = P.ab.a; a.play().catch(() => {}); return; }
            if (P.loop === 'one') { a.currentTime = 0; a.play().catch(() => {}); return; }
            next(true);
        });
        a.addEventListener('error', () => {
            const c = P.cur();
            if (!c || !a.getAttribute('src')) return;
            if (P.restoring) { restoreSkip(); return; }   // ★ (2026-12-15 11:21, 607차 펜닐 요청 '음악 — 이어서 재생' · 시험에서 확인) 이어 듣기로 올린 곡 파일이 없으면 알림 없이 다음 곡으로 멈춘 채 옮김(종전 처리는 다음 곡을 바로 틀어 열자마자 소리가 날 수 있었음)
            C.toast(C.T('mu_play_fail') + ' — ' + c.title, true);
            if (++P.failRun >= Math.min(P.list.length, 5)) { P.failRun = 0; return; }   // 연달아 못 열면 멈춤(끝없이 넘기지 않게)
            setTimeout(() => next(true), 800);
        });
        buildBar();
        bindMediaSession();
        // ★ (2026-12-16 21:44, 638차) 진단 기록(mm_*) — 재생·멈춤·곡 끝·곡 바뀜·화면 켬/끔. 화면이 꺼지거나 떠날 때 남은 기록을 바로 보냄
        a.addEventListener('play', () => mmLog('play'));
        a.addEventListener('pause', () => mmLog('pause'));
        a.addEventListener('ended', () => mmLog('ended'));
        a.addEventListener('loadstart', () => mmLog('trk'));
        // ★ (2026-12-17 08:16, 644차 펜닐 제보·사진 '잠금화면이 10초 뒤로·앞으로 대신 이전·다음 곡(◀◀▶▶)으로 바뀌고 끌기가 간헐적으로 안 됨') 탐색기 재생기(app.js 644차)와 같은 우회 —
        //   WebKit 버그(326021): 곡 길이를 알아 '끌기 가능'으로 바뀌어도 단추 목록이 그대로면 잠금화면 단추를 다시 계산하지 않아 끌기·10초가 빠진 채 남음.
        //   곡이 재생되기 시작하고 0.8초·3초 뒤(곡 길이를 안 뒤) 잠금화면에 안 보이는 '정지(stop)' 단추를 넣거나 빼 단추 목록을 실제로 바꿈. '정지'가 들어오면 일시정지. 기록 mm_kick
        {
            const K = { key: null, at: 0, n: 0, on: false };
            const stopFn = mmWrap('stop', () => { if (!P.audio.paused) P.audio.pause(); });
            const kick = (n) => {
                try {
                    if (!('mediaSession' in navigator)) return;
                    bindMediaSession();   // ★ (2026-12-17 16:17, 647차 펜닐 제보 '계속 잠김화면 플레이어 단추가 이상 — 잠금화면·제어 센터 둘 다, 곡 바꾸려면 잠금 풀고 웹하드 들어가야 함' · 12-17 16:10 로그) 넣고 빼기 전에 7단추를 먼저 다시 등록
                    const on = !K.on;
                    navigator.mediaSession.setActionHandler('stop', on ? stopFn : null);
                    K.on = on;
                    mmLog('kick', { k: n, stop: on });
                } catch (e) { try { mmLog('kick', { k: n, err: (e && e.name) || 'error' }); } catch (e2) {} }
            };
            a.addEventListener('playing', () => {
                const key = P.pos + '|' + (a.currentSrc || a.src || '');
                if (K.key !== key) { K.key = key; K.at = Date.now(); K.n = 0; }
            });
            a.addEventListener('loadstart', () => { K.key = null; });   // ★ (2026-12-17 15:21, 645차 644 재검토 재현) 같은 곡을 다시 불러오면(같은 곡 다시 재생·곡 1개 전체 반복) 키가 같아 우회가 빠졌음 — 새로 불러올 때만 오는 loadstart 에 키를 비움. 멈춤→재생에는 안 옴
            a.addEventListener('timeupdate', () => {
                if (!K.at || K.n >= 2 || a.paused) return;
                if (!(isFinite(a.duration) && a.duration > 0)) return;
                const el = Date.now() - K.at;
                if ((K.n === 0 && el >= 800) || (K.n === 1 && el >= 3000)) { K.n++; kick(K.n); }
            });
            // ★ (2026-12-17 15:49, 646차 펜닐 관찰 '처음 재생하면 스크롤바 비활성·다음 곡 단추 — 일시정지나 다음 곡 하면 새로 그려짐') 처음 재생은 넣고 빼기가 화면 켜진 동안 끝나 잠근 뒤엔 단추 목록이 안 바뀜
            //   → 재생 중 화면이 꺼지면 0.5초 뒤 한 번 더(꺼질 때마다 1번, 곡 길이를 알 때만). 꺼진 동안에도 오는 timeupdate 로 잼. 기록 mm_kick k:'h'
            const H = { seen: false, at: 0 };
            a.addEventListener('timeupdate', () => {
                if (document.visibilityState !== 'hidden') { H.seen = false; H.at = 0; return; }
                if (!H.seen) { H.seen = true; H.at = Date.now(); }
                if (!H.at || a.paused || Date.now() - H.at < 500) return;
                if (!(isFinite(a.duration) && a.duration > 0)) return;
                H.at = 0;
                kick('h');
            });
            // ★ (2026-12-17 16:17, 647차 펜닐 제보 '계속 잠김화면 플레이어 단추가 이상 — 잠금화면·제어 센터 둘 다, 곡 바꾸려면 잠금 풀고 웹하드 들어가야 함' · 12-17 16:10 로그)
            //   iOS(WebKit)는 '지금 재생 중'이 되기 전에 등록한 잠금화면 단추를 버리고 재생 세션이 새로 시작될 때도 다시 버림(다른 프로젝트들 확인 — app.js 647차 주석 참고).
            //   이 화면은 재생기를 만들 때(재생 전) 한 번만 등록했음 → 재생이 시작될 때마다 7단추를 다시 등록. 기록 mm_rereg
            a.addEventListener('playing', () => { try { if ('mediaSession' in navigator) { bindMediaSession(); mmLog('rereg', { why: 'playing' }); } } catch (e) {} });
            // ★ (2026-12-17 17:18, 648차 펜닐 제보 '작동이 아직도 마음대로 — 웹하드에서 재생 걸고 다른 탭(다른 사이트)으로 간 뒤 잠금' · 12-17 17:12~17:15 로그)
            //   같은 단추를 다시 등록만 해서는 안 바뀌고 단추 목록이 실제로 바뀌어야 다시 그려짐(app.js 648차 주석의 로그 대조) → 재생이 시작될 때마다 0.8초·3초 넣고 빼기를 다시, 8초에 한 번 더. 기록 mm_kick k 1·2·3
            a.addEventListener('playing', () => { K.at = Date.now(); K.n = 0; });
            a.addEventListener('timeupdate', () => {
                if (!K.at || K.n !== 2 || a.paused) return;
                if (!(isFinite(a.duration) && a.duration > 0)) return;
                if (Date.now() - K.at >= 8000) { K.n = 3; kick(3); }
            });
        }
        document.addEventListener('visibilitychange', () => { mmLog('vis'); if (document.hidden) mmFlush(true); });
        window.addEventListener('pagehide', () => mmFlush(true));
        // ★ (2026-12-15 11:16, 607차 펜닐 요청 '음악 — 이어서 재생, 다른 플레이어(Subsonic·Plex·젤리핀 등) 보고 개선' · 알아서) 이어 듣기 — 재생 위치를 5초마다·멈출 때·페이지를 떠날 때 이 기기에 적고, 다시 열면 지난 대기열을 그 곡·위치에서 멈춘 채 막대에 올림
        let qtLast = 0;
        a.addEventListener('timeupdate', () => { if (Date.now() - qtLast > 5000) { qtLast = Date.now(); saveQTime(); } });
        a.addEventListener('pause', saveQTime);
        a.addEventListener('loadedmetadata', applyRestore);
        a.addEventListener('play', () => { P.restoring = false; applyRestore(); a.preload = 'auto'; });
        window.addEventListener('pagehide', saveQTime);
        document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'hidden') saveQTime(); });
        document.addEventListener('pointerdown', (e) => { if (e.target.closest('.mu-qaddw')) return; document.querySelectorAll('.mu-qmenu:not([hidden])').forEach((m) => { m.hidden = true; const b = m.parentNode.querySelector('[data-mu-act="qadd"]'); if (b) b.setAttribute('aria-expanded', 'false'); }); });
        setTimeout(restoreQueue, 0);
    }
    function shuffledOrder(first) {
        const idx = P.list.map((_, i) => i).filter((i) => i !== first);
        for (let i = idx.length - 1; i > 0; i--) { const j = Math.floor(Math.random() * (i + 1)); [idx[i], idx[j]] = [idx[j], idx[i]]; }
        return first >= 0 ? [first].concat(idx) : idx;
    }
    // 곡 목록을 새로 재생 — start: 시작 곡(목록 안 번호, -1 이면 섞어서 아무 곡부터)
    function playList(list, start, opt) {
        opt = opt || {};
        if (!list.length) return;
        P.list = list.slice();
        if (opt.shuffle) { P.shuffle = true; lsSet('fap-shuffle', '1'); }
        else if (P.shuffle) { P.shuffle = false; lsSet('fap-shuffle', '0'); }   // ★ (2026-12-15 14:47, 609차 펜닐 제보 '그냥 재생해도 랜덤 표시가 있어 — 플레이 방식 개선' · 펜닐 결정: [재생]=순서대로, [섞기]=섞어 — Apple Music·유튜브 뮤직 방식) — 섞기를 고르지 않은 재생([재생]·곡 누르기·카드 ▶·[전체 재생])은 섞기를 끄고 순서대로(종전: 막대 섞기가 켜져 있으면 [재생]도 섞였음)
        const first = start >= 0 ? start : (P.shuffle ? Math.floor(Math.random() * list.length) : 0);
        P.order = P.shuffle ? shuffledOrder(first) : P.list.map((_, i) => i);
        P.pos = P.order.indexOf(first);
        P.failRun = 0;
        P.qDirty = true; P.restoreAt = 0; P.restoring = false;   // ★ (2026-12-15 11:16, 607차 펜닐 요청 '음악 — 이어서 재생, 다른 플레이어(Subsonic·Plex·젤리핀 등) 보고 개선' · 알아서)
        load(true);
    }
    function load(autoplay) {
        const c = P.cur();
        if (!c) return;
        const a = P.audio;
        P.restoreAt = 0;   // ★ (2026-12-15 13:42, 608차 재검토 재현 — 607차 내 실수) 이어 듣기 위치는 그 곡에만 — 지난 곡 정보가 늦게 오는 사이 [다음]을 누르면 다음 곡이 지난 위치(0:10)부터 시작했음. 이어 듣기는 load 뒤에 다시 넣음
        P.ab = { a: null, b: null };
        rememberAlbum(c);   // ★ (2026-12-07 17:57, 430차 펜닐 요청)
        msMeta(c);   // 잠금 화면 정보를 재생보다 먼저(탐색기 음악 플레이어와 같은 순서 — 다른 탭에 잠금 화면을 뺏기지 않게)
        a.src = C.fileUrl(c.sid, c.path, true);
        if (autoplay) a.play().catch(() => {});
        document.body.classList.add('mu-on');
        drawBar(true);
        loadLyrics(c);
        P.onChange.forEach((f) => { try { f(); } catch (e) {} });
        if (P.qDirty) { P.qDirty = false; saveQueue(); } else saveQTime();   // ★ (2026-12-15 11:16, 607차 펜닐 요청 '음악 — 이어서 재생, 다른 플레이어(Subsonic·Plex·젤리핀 등) 보고 개선' · 알아서)
    }
    // ★ (2026-12-07 17:57, 430차 펜닐 요청) 최근 들은 앨범 — 이 기기(브라우저)에 사용자마다 20개까지. 음악 홈 첫 줄
    const recentKey = () => 'mu.recent.u' + ((window.MX && MX.uid) || 0);
    function rememberAlbum(c) {
        try {
            if (!c || !c.alc || !c.alc.key) return;
            const id = String(c.lib) + '|' + c.alc.key;
            let a = C.store.get(recentKey(), []);
            if (!Array.isArray(a)) a = [];
            if (a[0] && String(a[0].lib) + '|' + a[0].key === id) return;
            a = a.filter((x) => x && String(x.lib) + '|' + x.key !== id);
            a.unshift(Object.assign({ lib: c.lib, sid: c.sid }, c.alc));
            C.store.set(recentKey(), a.slice(0, 30));   // ★ (2026-12-15 01:55, 599차 펜닐 요청 '홈 줄 기준 날짜·개수를 라이브러리 공통 설정에서 조정' · 펜닐 결정: 공통 설정 안 [홈 화면 ›], 날짜 기준은 둘 다 고르게·기본 '들어온 날') 30개까지 남김(보이는 개수는 홈 화면 설정 — 10·20·30, 종전 20)
        } catch (e) {}
    }
    // ★ (2026-12-08 13:54, 469차 펜닐 제보) 최근 들은 앨범은 들은 때의 앨범 정보를 이 기기에 저장해 그대로 그려서, 앨범 그림을 바꿔도 옛 그림이 남았음(460차 '최근 들은 앨범도 바뀜'은 이 경로를 시험 안 함).
    //   → 그림을 저장할 때·앨범을 열 때 그 기록의 그림 값(art_t·art_i·cover·first)을 맞추고, 홈은 서버가 준 최신 앨범(홈 줄 목록)이 있으면 그것으로 그림
    const ART_KEYS = ['art_t', 'art_i', 'cover', 'first'];
    function syncRecent(libId, al) {
        try {
            if (!al || !al.key) return;
            const a = C.store.get(recentKey(), []);
            if (!Array.isArray(a)) return;
            let changed = false;
            a.forEach((x) => {
                if (!x || String(x.lib) !== String(libId) || x.key !== al.key) return;
                ART_KEYS.forEach((k) => { const v = al[k] || ''; if ((x[k] || '') !== v) { x[k] = v; changed = true; } });
            });
            if (changed) C.store.set(recentKey(), a);
        } catch (e) {}
    }
    /** ★ (2026-12-08 14:52, 477차 펜닐 제보) 최근 들은 앨범 기록(옛 열쇠)의 같은 앨범을 지금 목록에서 찾기 — 첫 곡 같음 → 같은 폴더·같은 제목 → 같은 제목·가수 → 같은 폴더(첫 앨범) 순. 찾으면 기록을 새 열쇠로 고치고 새 열쇠를 돌려줌 */
    async function findMovedAlbum(libId, key) {
        let a = C.store.get(recentKey(), []);
        if (!Array.isArray(a)) a = [];
        const inRecent = a.some((x) => x && String(x.lib) === String(libId) && x.key === key);
        let ent = a.find((x) => x && String(x.lib) === String(libId) && x.key === key);
        // ★ (2026-12-08 15:17, 478차 재검토) 재생 중에 묶기를 바꾸면 재생 목록(곡마다 앨범 열쇠)이 옛 열쇠 그대로라 '지금 재생'의 앨범 링크가 '항목을 찾을 수 없습니다'(재현), 가사(LRCLIB) 요청도 실패
        //   → 최근 기록에 없으면 재생 목록 곡의 앨범 단서(alc)로 찾고, 찾으면 재생 목록의 열쇠도 새 열쇠로
        if (!ent) { const q = P.list.find((t) => t && String(t.lib) === String(libId) && t.albumKey === key && t.alc); if (q) ent = q.alc; }
        if (!ent) return { key: '', sure: false };
        let d = null;
        try { d = await C.getLibData(libId, true); } catch (e) { return { key: '', sure: false }; }
        const sure = !!(d && !d.scanning && !d.truncated && (d.items || []).length);   // 다 읽은 목록일 때만 '없음'을 믿음
        // ★ (2026-12-08 15:14, 478차 재검토) 그 열쇠가 목록에 그대로 있으면 앨범은 멀쩡함(상세 요청만 잠깐 실패 — 서버 오류·요청 한도 등) — 옮기지도 빼지도 않음(재현: 477차는 잠깐 오류에도 기록을 지웠음)
        if (((d && d.items) || []).some((i) => i && i.key === key)) return { key: '', sure: false };
        const items = ((d && d.items) || []).filter((i) => i && i.kind === 'album' && i.key !== key);
        const dir = ent.path || (ent.first ? C.parentOf(ent.first) : '');
        const hit = (ent.first && items.find((i) => i.first === ent.first))
            || (dir && items.find((i) => i.path === dir && i.title === ent.title))
            || (ent.title && items.find((i) => i.title === ent.title && (i.artist || '') === (ent.artist || '')))
            || (dir && items.find((i) => i.path === dir));
        if (!hit) return { key: '', sure };
        P.list.forEach((t) => { if (t && String(t.lib) === String(libId) && t.albumKey === key) { t.albumKey = hit.key; if (t.alc) t.alc = Object.assign({}, t.alc, { key: hit.key, title: hit.title, artist: hit.artist || '', first: hit.first || t.alc.first, path: hit.path || t.alc.path }); } });
        if (inRecent) try {
            a = a.filter((x) => !(x && String(x.lib) === String(libId) && x.key === hit.key));   // 새 열쇠 기록이 이미 있으면 겹치지 않게
            a.forEach((x) => { if (x && String(x.lib) === String(libId) && x.key === key) { x.key = hit.key; x.title = hit.title; x.artist = hit.artist || ''; x.first = hit.first || x.first; x.path = hit.path || x.path; ['cover', 'art_t', 'art_i'].forEach((k) => { x[k] = hit[k] || ''; }); } });
            C.store.set(recentKey(), a);
        } catch (e) {}
        return { key: hit.key, sure: true };
    }
    function dropRecent(libId, key) {
        try { const a = C.store.get(recentKey(), []); if (Array.isArray(a)) C.store.set(recentKey(), a.filter((x) => !(x && String(x.lib) === String(libId) && x.key === key))); } catch (e) {}
    }
    function recentRow(homeLibs, max) {
        let a = C.store.get(recentKey(), []);
        if (!Array.isArray(a)) return '';
        a = a.filter((x) => x && x.key && C.libById(x.lib)).slice(0, max > 0 ? max : 20);   // 지금 볼 수 있는 라이브러리 것만 · ★ (2026-12-15 01:55, 599차 펜닐 요청 '홈 줄 기준 날짜·개수를 라이브러리 공통 설정에서 조정' · 펜닐 결정: 공통 설정 안 [홈 화면 ›], 날짜 기준은 둘 다 고르게·기본 '들어온 날') 개수
        if (!a.length) return '';
        const arts = {};   // 홈 응답의 라이브러리마다 '그림을 고른 앨범' — 그 라이브러리가 홈에 있으면 거기 없는 앨범은 자동(고른 것 없음)
        (Array.isArray(homeLibs) ? homeLibs : []).forEach((l) => { if (l && l.arts && typeof l.arts === 'object') arts[l.id] = l.arts; });
        return '<section class="mx-row"><div class="mx-row-head"><h2>' + C.esc(C.T('mu_recent_played')) + '</h2></div><div class="mx-strip">'
            + a.map((x) => {
                const l = C.libById(x.lib);
                const am = arts[x.lib];
                if (am) { const g = am[x.key] || {}; x = Object.assign({}, x, { art_t: g.t || '', art_i: g.i || '' }); }
                return albumCard(l, l.storage_id || x.sid, x);
            }).join('') + '</div></section>';   // 표지는 지금 라이브러리의 스토리지 기준
    }
    function toggle() { const a = P.audio; if (!P.cur()) return; if (a.paused) a.play().catch(() => {}); else a.pause(); }
    function next(auto) {
        if (!P.list.length) return;
        if (P.pos + 1 < P.order.length) { P.pos++; load(true); return; }
        if (P.loop === 'all' || !auto) {
            // ★ (2026-12-15 09:41, 603차 펜닐 요청 '음악 랜덤 재생 확인·개선') 한 바퀴 다 듣고 다시 섞을 때 방금 끝난 곡이 새 바퀴 첫 곡으로 또 나오던 것(곡 n개면 약 1/n — 재현 12곡 2만 번 중 1664번) → 첫 곡이 방금 곡이면 다른 자리와 맞바꿈(탐색기 음악 플레이어처럼 연달아 안 나옴)
            if (P.shuffle) { P.qDirty = true; const last = P.order[P.pos]; P.order = shuffledOrder(-1); if (P.order.length > 1 && P.order[0] === last) { const j = 1 + Math.floor(Math.random() * (P.order.length - 1)); [P.order[0], P.order[j]] = [P.order[j], P.order[0]]; } }
            P.pos = 0; load(true); return;
        }
        P.audio.pause();   // 반복 끔 — 마지막 곡이 끝나면 멈춤
        P.audio.currentTime = 0;
        drawBar();
    }
    function prev() {
        if (!P.list.length) return;
        if (P.audio.currentTime > 3 || P.pos === 0) { P.audio.currentTime = 0; return; }
        P.pos--; load(true);
    }
    function seek(t) { const a = P.audio; const d = a.duration; if (!isFinite(d)) return; a.currentTime = Math.max(0, Math.min(d - 0.2, t)); onTime(); }
    function setVol(v) { P.vol = Math.max(0, Math.min(1, Math.round(v * 100) / 100)); P.audio.volume = P.vol; if (P.vol > 0) P.audio.muted = false; lsSet('fap-volume', P.vol); volTip(); }
    // ★ (2026-12-06 18:32, 416차 펜닐 요청) 음량을 바꾸면 탐색기 음악 플레이어처럼 음량 막대 바로 위에 잠깐(1.2초) '🔊 85%' — 종전엔 화면 아래 가운데 알림이라 재생 단추를 가렸음
    function toggleMute() { P.audio.muted = !P.audio.muted; if (!P.audio.muted && P.audio.volume === 0) setVol(0.5); else volTip(); }
    let volTipTimer = 0;
    function volTip() {
        const tip = $('#mu-voltip');
        if (!tip || !tip.offsetParent) return;   // 음량 막대가 안 보이는 화면(아이폰·좁은 화면)은 없음
        const a = P.audio;
        const off = a.muted || a.volume === 0;
        tip.textContent = (off ? '🔇 0' : '🔊 ' + Math.round(a.volume * 100)) + '%';
        tip.classList.add('show');
        clearTimeout(volTipTimer);
        volTipTimer = setTimeout(() => tip.classList.remove('show'), 1200);
    }
    function cycleLoop() { P.loop = P.loop === 'all' ? 'one' : (P.loop === 'one' ? 'none' : 'all'); lsSet('fap-loop', P.loop); drawBar(); }   // ★ (2026-12-06 18:32, 416차 펜닐 요청) 화면 알림 뺌(탐색기처럼 아이콘·안내 글로)
    function toggleShuffle() {
        P.shuffle = !P.shuffle;
        lsSet('fap-shuffle', P.shuffle ? '1' : '0');
        const curIdx = P.pos >= 0 ? P.order[P.pos] : -1;
        if (P.list.length) { P.order = P.shuffle ? shuffledOrder(curIdx) : P.list.map((_, i) => i); P.pos = Math.max(0, P.order.indexOf(curIdx)); }
        drawBar();   // ★ (2026-12-06 18:32, 416차 펜닐 요청) 화면 알림 뺌(탐색기처럼)
        drawQueue();
        saveQueue();   // ★ (2026-12-15 11:16, 607차 펜닐 요청 '음악 — 이어서 재생, 다른 플레이어(Subsonic·Plex·젤리핀 등) 보고 개선' · 알아서) 바뀐 순서를 이어 듣기에
    }
    // ★ (2026-12-15 11:16, 607차 펜닐 요청 '음악 — 이어서 재생, 다른 플레이어(Subsonic·Plex·젤리핀 등) 보고 개선' · 알아서)
    //   대기열 편집 — 다음에 재생(지금 곡 바로 뒤)·끝에 추가·빼기(지금 곡은 못 뺌). 대기열은 QMAX 곡까지(라이브러리 [전체 재생]과 같은 상한)
    const QMAX = 3000;
    function queueAdd(list, asNext) {
        if (!list || !list.length) return 0;
        if (!P.list.length || P.pos < 0) { const l = list.slice(0, QMAX); playList(l, 0, {}); return l.length; }   // ★ (2026-12-15 14:47, 609차 펜닐 제보 '그냥 재생해도 랜덤 표시가 있어 — 플레이 방식 개선' · 펜닐 결정: [재생]=순서대로, [섞기]=섞어 — Apple Music·유튜브 뮤직 방식) 빈 대기열에 넣으면 첫 곡부터 순서대로
        const room = QMAX - P.list.length;
        if (room <= 0) return 0;
        const add = list.slice(0, room);
        // 다음에 재생: 목록에서도 지금 곡 바로 뒤에 끼움(섞기를 끄면 목록 순서로 돌아가는데, 끝에 붙이면 '다음'이 맨 뒤로 갔음 — 시험에서 확인) · 끝에 추가: 목록·순서 모두 끝
        const at = asNext ? P.order[P.pos] + 1 : P.list.length, n = add.length;
        P.list.splice(at, 0, ...add);
        P.order = P.order.map((x) => (x >= at ? x + n : x));
        const idx = add.map((_, i) => at + i);
        if (asNext) P.order.splice(P.pos + 1, 0, ...idx); else idx.forEach((i) => P.order.push(i));
        queueChanged();
        return add.length;
    }
    function queueRemove(qpos) {
        if (!Number.isInteger(qpos) || qpos === P.pos || qpos < 0 || qpos >= P.order.length) return;
        const li = P.order[qpos];
        P.order.splice(qpos, 1);
        if (qpos < P.pos) P.pos--;
        P.list.splice(li, 1);
        P.order = P.order.map((x) => (x > li ? x - 1 : x));
        queueChanged();
    }
    function queueChanged() { drawBar(); drawQueue(); saveQueue(); }
    //   이어 듣기 — 이 기기(브라우저)에 사용자마다. 곡 정보는 적지 않고 '라이브러리|앨범 열쇠'와 곡 경로만 → 다시 열 때 서버(media_tracks)에서 받아 맞춤(권한이 바뀌었거나 지워진 곡은 빠짐)
    const qKey = () => 'mx.mu.queue.u' + ((window.MX && MX.uid) || 0);
    const qtKey = () => 'mx.mu.qtime.u' + ((window.MX && MX.uid) || 0);
    let qSig = '';
    function saveQueue() {
        if (!P.list.length || P.pos < 0) return;
        const keys = [], kix = new Map();
        const items = P.list.map((t) => { const k = t.lib + '|' + t.albumKey; let i = kix.get(k); if (i === undefined) { i = keys.length; keys.push(k); kix.set(k, i); } return [i, t.path]; });
        qSig = Date.now().toString(36) + Math.random().toString(36).slice(2, 7);
        try { localStorage.setItem(qKey(), JSON.stringify({ v: 1, sig: qSig, keys, items, order: P.order })); }
        catch (e) { qSig = ''; try { localStorage.removeItem(qKey()); localStorage.removeItem(qtKey()); } catch (e2) {} return; }   // 저장 칸이 모자라면 옛 대기열도 지움(엉뚱한 곡으로 이어지지 않게)
        saveQTime();
    }
    function saveQTime() {
        if (!qSig || P.pos < 0 || P.restoreAt > 0) return;   // 이어 듣기 위치를 아직 맞추기 전이면 0초로 덮어쓰지 않음
        try { localStorage.setItem(qtKey(), JSON.stringify({ sig: qSig, pos: P.pos, t: Math.floor((P.audio && P.audio.currentTime) || 0) })); } catch (e) {}
    }
    function applyRestore() {
        const a = P.audio, t = P.restoreAt;
        if (!(t > 0) || !isFinite(a.duration) || !(a.duration > 0)) return;
        P.restoreAt = 0;
        try { a.currentTime = Math.min(t, Math.max(0, a.duration - 1)); } catch (e) {}
        drawTime();
    }
    async function restoreQueue() {
        let q = null, qt = null;
        try { q = JSON.parse(localStorage.getItem(qKey()) || 'null'); qt = JSON.parse(localStorage.getItem(qtKey()) || 'null'); } catch (e) { return; }
        if (!q || q.v !== 1 || !Array.isArray(q.keys) || !Array.isArray(q.items) || !Array.isArray(q.order) || !q.items.length) return;
        const byLib = new Map();
        q.keys.forEach((k) => { const s1 = String(k), j = s1.indexOf('|'); if (j < 1) return; const lb = s1.slice(0, j); if (!byLib.has(lb)) byLib.set(lb, []); byLib.get(lb).push(s1.slice(j + 1)); });
        const found = new Map();
        for (const [lb, keys] of byLib) {
            let r = null;
            try { r = await C.api('media_tracks', { lib: lb }, 'POST', { keys }); } catch (e) { r = null; }
            if (!r || !r.success) continue;
            const lo = C.libById(lb) || { id: Number(lb) };
            (r.albums || []).forEach((al) => (al.tracks || []).forEach((t) => found.set(lb + '|' + al.key + '|' + t.path, trackObj(lo, r.storage_id, al, t))));
        }
        if (P.list.length) return;   // 받는 사이 다른 것을 틀었으면 그대로
        const list = [], map = new Map();
        q.items.forEach((it, i) => { if (!Array.isArray(it)) return; const o = found.get(String(q.keys[it[0]]) + '|' + it[1]); if (o) { map.set(i, list.length); list.push(o); } });
        if (!list.length) return;
        const seen = new Set(), order = [];
        q.order.forEach((i) => { if (map.has(i) && !seen.has(map.get(i))) { seen.add(map.get(i)); order.push(map.get(i)); } });
        list.forEach((_, i) => { if (!seen.has(i)) order.push(i); });
        let pos = 0, t = 0;
        if (qt && qt.sig === q.sig && Number.isInteger(qt.pos)) {
            for (let k = qt.pos; k < q.order.length; k++) { if (map.has(q.order[k])) { pos = order.indexOf(map.get(q.order[k])); if (k === qt.pos) t = Math.max(0, Number(qt.t) || 0); break; } }
        }
        P.list = list; P.order = order; P.pos = Math.max(0, pos); P.failRun = 0;
        qSig = q.sig;
        P.audio.preload = 'metadata';   // 열자마자 곡 전체를 받지 않게(누르면 auto 로)
        P.restoring = true;
        P.qDirty = list.length !== q.items.length;   // 빠진 곡이 있으면 새로 적음
        load(false);
        P.restoreAt = t;   // ★ (2026-12-15 13:42, 608차 재검토 재현 — 607차 내 실수) load 가 지우므로 그 뒤에
        if (t > 0) { try { localStorage.setItem(qtKey(), JSON.stringify({ sig: qSig, pos: P.pos, t: Math.floor(t) })); } catch (e) {} }   // 새로 적은 대기열에도 이어 들을 위치(곡을 안 틀고 닫아도)
    }
    function restoreSkip() {
        if (++P.failRun >= Math.min(P.order.length, 5)) { P.failRun = 0; return; }
        P.restoreAt = 0;
        P.pos = (P.pos + 1) % P.order.length;
        load(false);
    }
    // ★ (2026-12-15 14:50, 609차 펜닐 요청 '이어 듣기를 하다 보니 플레이어를 닫을 수 없네 — 닫을 수 있었으면')
    //   닫기 — 멈추고 대기열·이어 듣기 기록을 지우고 막대를 숨김(다시 틀면 다시 나옴). 섞기·반복·음량 설정은 그대로
    function closePlayer() {
        const a = P.audio;
        try { a.pause(); } catch (e) {}
        P.list = []; P.order = []; P.pos = -1; P.restoreAt = 0; P.restoring = false; P.failRun = 0; P.qDirty = false; P.ab = { a: null, b: null };
        a.removeAttribute('src');
        try { a.load(); } catch (e) {}
        qSig = '';
        try { localStorage.removeItem(qKey()); localStorage.removeItem(qtKey()); } catch (e) {}
        const q = $('#mu-queue'); if (q) q.hidden = true;
        if (C.S.route && C.S.route.name === 'now') closeNow();
        document.body.classList.remove('mu-on');
        if ('mediaSession' in navigator) { try { navigator.mediaSession.metadata = null; navigator.mediaSession.playbackState = 'none'; } catch (e) {} }
        P.onChange.forEach((f) => { try { f(); } catch (e) {} });
    }
    P.queueAdd = queueAdd;
    P.QMAX = QMAX;
    // 구간 반복 — 단추 하나로 A 지정 → B 지정(반복 시작) → 해제. A 보다 앞(0.3초 안 포함)을 B 로 누르면 A 를 그 자리로(탐색기와 같음)
    function cycleAb() {
        const a = P.audio, t = a.currentTime;
        if (!P.cur() || !isFinite(a.duration)) return;
        // ★ (2026-12-06 18:32, 416차 펜닐 요청) 화면 알림 뺌 — 탐색기처럼 단추 안내 글(title)에 A·B 시각
        if (P.ab.a === null) P.ab.a = t;
        else if (P.ab.b === null) { if (t <= P.ab.a + 0.3) P.ab.a = t; else P.ab.b = t; }
        else P.ab = { a: null, b: null };
        drawBar();
    }
    P.playList = playList;   // 화면 코드가 P.playList·P.toggle 로 부름
    P.toggle = toggle;
    function onTime() {
        const a = P.audio;
        if (P.ab.a !== null && P.ab.b !== null && a.currentTime >= P.ab.b) a.currentTime = P.ab.a;
        drawTime();
        drawLyricLine();
        msPos();
    }

    // ===== 재생 막대 =====
    function buildBar() {
        if ($('#mu-bar')) return;
        const el = document.createElement('footer');
        el.className = 'mu-bar';
        el.id = 'mu-bar';
        el.setAttribute('aria-label', C.T('mu_player'));
        el.innerHTML = '<div class="mu-bprog" id="mu-bprog2"><span></span></div>'
            + '<div class="mu-bl"><span class="mu-bcov" id="mu-bcov"></span><span class="mu-btxt"><b id="mu-btitle"></b><span class="mu-bsub"><span class="mu-bpos" id="mu-bpos" hidden></span><span id="mu-bartist"></span></span></span></div>'   // ★ (2026-12-07 23:40, 443차 펜닐 요청) 그림·제목은 눌리지 않음(보여 주기만) — 441차엔 누르면 가사 화면이었음. 가사는 오른쪽 가사 단추로
            + '<div class="mu-bc"><div class="mu-bbtns">'
            + '<button type="button" class="mu-bb" data-mb="shuffle" id="mu-bshuf">' + mi('shuffle') + '</button>'
            + '<button type="button" class="mu-bb" data-mb="prev" aria-label="' + C.esc(C.T('mu_prev')) + '" title="' + C.esc(C.T('mu_prev')) + ' (Shift+←)">' + mi('prev') + '</button>'
            + '<button type="button" class="mu-bb mu-bplay" data-mb="toggle" id="mu-bplay">' + mi('play') + '</button>'
            + '<button type="button" class="mu-bb" data-mb="next" aria-label="' + C.esc(C.T('mu_next')) + '" title="' + C.esc(C.T('mu_next')) + ' (Shift+→)">' + mi('next') + '</button>'
            + '<button type="button" class="mu-bb" data-mb="loop" id="mu-bloop">' + mi('repeat') + '<span class="mu-one">1</span></button>'
            + '<button type="button" class="mu-bb mu-bclose mu-bclose-m" data-mb="close" aria-label="' + C.esc(C.T('mu_close')) + '" title="' + C.esc(C.T('mu_close')) + '">' + mi('x') + '</button></div>'   // ★ (2026-12-15 14:47, 609차 펜닐 요청 '이어 듣기를 하다 보니 플레이어를 닫을 수 없네 — 닫을 수 있었으면') 휴대폰은 [다음] 옆(오른쪽 단추 묶음이 숨겨져서)
            + '<div class="mu-bseek"><span id="mu-tcur">0:00</span><span class="mu-range" id="mu-seek" role="slider" tabindex="0" aria-label="' + C.esc(C.T('mx_seek')) + '" title="' + C.esc(C.T('mx_seek')) + ' (←/→ 5s)"><span class="mu-rfill"></span><span class="mu-abband" hidden></span></span><span id="mu-tdur">0:00</span></div></div>'
            + '<div class="mu-br"><button type="button" class="mu-bb mu-txtb" data-mb="ab" id="mu-bab" title="' + C.esc(C.T('mu_ab')) + '">A-B</button>'
            + '<a class="mu-bb" href="#/now" id="mu-blyr" aria-label="' + C.esc(C.T('mu_lyrics')) + '" title="' + C.esc(C.T('mu_lyrics')) + ' (Ctrl+L)">' + mi('lyrics') + '</a>'
            + '<button type="button" class="mu-bb" data-mb="queue" id="mu-bq" aria-label="' + C.esc(C.T('mu_queue')) + '" title="' + C.esc(C.T('mu_queue')) + '">' + mi('queue') + '</button>'
            + '<span class="mu-bvol"><button type="button" class="mu-bb" data-mb="mute" id="mu-bmute" aria-label="' + C.esc(C.T('mx_mute')) + '" title="' + C.esc(C.T('mx_mute')) + ' (M) · ↑/↓">' + mi('vol') + '</button>'
            + '<span class="mu-range vol" id="mu-vol" role="slider" tabindex="0" aria-label="' + C.esc(C.T('mx_volume')) + '" title="' + C.esc(C.T('mx_volume')) + ' (↑/↓ 5%)"><span class="mu-rfill"></span><span class="mu-voltip" id="mu-voltip" aria-hidden="true"></span></span></span>'
            + '<button type="button" class="mu-bb mu-bclose" data-mb="close" aria-label="' + C.esc(C.T('mu_close')) + '" title="' + C.esc(C.T('mu_close')) + '">' + mi('x') + '</button></div>';   // ★ (2026-12-15 14:50, 609차 펜닐 요청 '이어 듣기를 하다 보니 플레이어를 닫을 수 없네 — 닫을 수 있었으면') PC 는 오른쪽 끝
        document.body.appendChild(el);
        // 대기열 창은 막대 밖에(휴대폰 '지금 재생'에서는 막대를 숨기므로)
        const qe = document.createElement('div');
        qe.className = 'mu-queue';
        qe.id = 'mu-queue';
        qe.hidden = true;
        qe.setAttribute('role', 'dialog');
        qe.setAttribute('aria-label', C.T('mu_queue'));
        document.body.appendChild(qe);
        qe.addEventListener('click', (e) => { const qd = e.target.closest('[data-q-del]'); if (qd) { e.stopPropagation(); queueRemove(Number(qd.dataset.qDel)); return; } });   // ★ (2026-12-15 11:16, 607차 펜닐 요청 '음악 — 이어서 재생, 다른 플레이어(Subsonic·Plex·젤리핀 등) 보고 개선' · 알아서)
        qe.addEventListener('click', (e) => { if (e.target.closest('[data-q-del]')) return; const qi = e.target.closest('[data-q-pos]'); if (qi) { P.pos = Number(qi.dataset.qPos); load(true); drawQueue(); } });
        if (IS_IOS) el.classList.add('ios');
        el.addEventListener('click', (e) => {
            if (e.target.closest('#mu-blyr') && C.S.route && C.S.route.name === 'now') { e.preventDefault(); closeNow(); return; }
            // ★ (2026-12-07 23:51, 447차 재검토) 휴대폰(599px 이하)은 오른쪽 단추(가사·대기열·A-B)가 숨겨져 그림·제목이 '지금 재생' 화면으로 가는 유일한 길 — 443차에서 막아 휴대폰에선 그 화면에 갈 수 없었음(재현).
            //   휴대폰만 441차 전처럼 누르면 열고 다시 누르면 닫음. PC 는 443차대로 눌리지 않음
            if (e.target.closest('.mu-bl') && window.matchMedia && window.matchMedia('(max-width: 599px)').matches) { if (C.S.route && C.S.route.name === 'now') closeNow(); else location.hash = '#/now'; return; }   // ★ (2026-12-07 23:27, 440차 펜닐 제보) 가사 단추를 다시 누르면 닫힘(켜고 끄기)
            const b = e.target.closest('[data-mb]');
            if (b) {
                const k = b.dataset.mb;
                if (k === 'toggle') toggle(); else if (k === 'next') next(false); else if (k === 'prev') prev();
                else if (k === 'loop') cycleLoop(); else if (k === 'shuffle') toggleShuffle(); else if (k === 'ab') cycleAb();
                else if (k === 'mute') toggleMute();
                else if (k === 'close') closePlayer();   // ★ (2026-12-15 14:50, 609차 펜닐 요청 '이어 듣기를 하다 보니 플레이어를 닫을 수 없네 — 닫을 수 있었으면')
                else if (k === 'queue') { const q = $('#mu-queue'); q.hidden = !q.hidden; if (!q.hidden) drawQueue(true); }
            }
        });
        document.addEventListener('pointerdown', (e) => { const q = $('#mu-queue'); if (q && !q.hidden && !q.contains(e.target) && !e.target.closest('#mu-bq, [data-now="queue"]')) q.hidden = true; });
        dragRange($('#mu-seek'), (r) => { const d = P.audio.duration; if (isFinite(d)) seek(r * d); }, (r) => { const d = P.audio.duration; $('#mu-tcur').textContent = fmtDur(isFinite(d) ? r * d : 0); });
        dragRange($('#mu-vol'), (r) => setVol(r), (r) => setVol(r));
        $('#mu-seek').addEventListener('keydown', (e) => { if (e.target !== document.activeElement) return; if (e.key === 'ArrowLeft' || e.key === 'ArrowRight') { e.preventDefault(); e.stopPropagation(); seek(P.audio.currentTime + (e.key === 'ArrowLeft' ? -5 : 5)); } });
        $('#mu-vol').addEventListener('keydown', (e) => { if (e.target !== document.activeElement) return; if (/^Arrow/.test(e.key)) { e.preventDefault(); e.stopPropagation(); setVol(P.vol + ((e.key === 'ArrowUp' || e.key === 'ArrowRight') ? 0.05 : -0.05)); } });
        drawVol();
    }
    // 막대 끌기(마우스·터치 같이) — move: 끄는 동안(표시만), done: 놓을 때
    function dragRange(el, done, move) {
        const ratio = (x) => { const r = el.getBoundingClientRect(); return Math.max(0, Math.min(1, (x - r.left) / (r.width || 1))); };
        el.addEventListener('pointerdown', (e) => {
            if (e.button !== undefined && e.button !== 0) return;
            el.setPointerCapture && el.setPointerCapture(e.pointerId);
            el.classList.add('drag');
            const mv = (ev) => { const r = ratio(ev.clientX); el.style.setProperty('--p', (r * 100) + '%'); if (move) move(r); };
            const up = (ev) => { el.removeEventListener('pointermove', mv); el.removeEventListener('pointerup', up); el.removeEventListener('pointercancel', up); el.classList.remove('drag'); done(ratio(ev.clientX)); };
            el.addEventListener('pointermove', mv);
            el.addEventListener('pointerup', up);
            el.addEventListener('pointercancel', up);
            mv(e);
        });
    }
    function drawBar(full) {
        const el = $('#mu-bar');
        const c = P.cur();
        if (!el || !c) return;
        const a = P.audio;
        if (full) {
            $('#mu-bcov').innerHTML = '<span class="mu-cover small" style="background:hsl(' + C.hue(c.album) + ' 32% 26%)">' + artTag(c) + '<span class="mu-ph">' + mi('note') + '</span></span>';   // ★ (2026-12-07 23:12, 437차 펜닐 제보) 곡 그림 먼저
            $('#mu-btitle').textContent = c.title;
            $('#mu-bartist').textContent = c.artist;
            document.title = c.title + ' · ' + (c.artist || '') + ' — ' + (C.baseTitle || '');
        }
        ['#mu-bplay', '#mu-nplay'].forEach((s1) => { const pl = $(s1); if (!pl) return; pl.innerHTML = mi(a.paused ? 'play' : 'pause'); pl.setAttribute('aria-label', C.T(a.paused ? 'mx_play' : 'mx_pause')); pl.title = C.T(a.paused ? 'mx_play' : 'mx_pause') + ' (Space)'; });
        ['#mu-bshuf', '#mu-nshuf'].forEach((s1) => {
            const sh = $(s1); if (!sh) return;
            sh.classList.toggle('on', P.shuffle);
            sh.setAttribute('aria-pressed', String(P.shuffle));
            sh.setAttribute('aria-label', C.T(P.shuffle ? 'mu_shuffle_on' : 'mu_shuffle_off'));
            sh.title = C.T(P.shuffle ? 'mu_shuffle_on' : 'mu_shuffle_off') + ' (S)';
        });
        // ★ (2026-12-15 11:08, 606차 펜닐 요청 '상세에서 랜덤 누르고 아래 다음 곡을 누르면 랜덤 불이 꺼짐 — 랜덤 중인지 구분이 어려움 · 아래 플레이어에 정보가 너무 없음(랜덤인지, 몇 번째인지)') 가수 앞에 섞기 표시(켜짐이면 파란 ⤮)와 대기열 몇 번째 / 몇 곡 — 휴대폰 막대는 섞기·반복 단추가 숨겨져 상태를 볼 곳이 없었음
        const bp = $('#mu-bpos');
        if (bp) {
            const n = P.order.length, i = P.pos + 1;
            bp.innerHTML = (P.shuffle ? mi('shuffle') : '') + (n > 1 ? '<span>' + i + '/' + n + '</span>' : '');
            bp.classList.toggle('on', P.shuffle);
            bp.hidden = !(P.shuffle || n > 1);
            bp.title = C.T(P.shuffle ? 'mu_shuffle_on' : 'mu_shuffle_off') + (n > 1 ? ' · ' + C.T('mu_qpos', { i, n }) : '');
        }
        ['#mu-bloop', '#mu-nloop'].forEach((s1) => {
            const lp = $(s1); if (!lp) return;
            lp.classList.toggle('on', P.loop !== 'none');
            lp.classList.toggle('one', P.loop === 'one');
            lp.setAttribute('aria-label', C.T('mu_loop_' + P.loop));
            lp.title = C.T('mu_loop_' + P.loop) + ' (L)';
        });
        const nab = $('#mu-nab');
        if (nab) { nab.classList.toggle('on', P.ab.b !== null); nab.classList.toggle('half', P.ab.a !== null && P.ab.b === null); }
        const ab = $('#mu-bab');
        ab.classList.toggle('on', P.ab.b !== null);
        ab.classList.toggle('half', P.ab.a !== null && P.ab.b === null);
        ab.setAttribute('aria-label', C.T(P.ab.a === null ? 'mu_ab' : (P.ab.b === null ? 'mu_ab_a' : 'mu_ab_off')));
        ab.title = P.ab.a === null ? C.T('mu_ab') : (P.ab.b === null ? 'A = ' + fmtDur(P.ab.a) + ' · ' + C.T('mu_ab') : C.T('mu_ab_b') + ' ' + fmtDur(P.ab.a) + ' ~ ' + fmtDur(P.ab.b) + ' · ' + C.T('mu_ab_off'));   // ★ (2026-12-06 18:32, 416차 펜닐 요청) 화면 알림 대신(탐색기처럼)
        $('#mu-blyr').classList.toggle('on', !!(C.S.route && C.S.route.name === 'now'));
        drawTime();
    }
    function drawTime() {
        const a = P.audio, d = a.duration, t = a.currentTime;
        const seekEl = $('#mu-seek');
        if (!seekEl) return;
        if (!seekEl.classList.contains('drag')) {
            $('#mu-tcur').textContent = fmtDur(t);
            seekEl.style.setProperty('--p', (isFinite(d) && d > 0 ? t / d * 100 : 0) + '%');
        }
        $('#mu-tdur').textContent = isFinite(d) ? fmtDur(d) : '0:00';
        const p2 = $('#mu-bprog2 span'); if (p2) p2.style.width = (isFinite(d) && d > 0 ? t / d * 100 : 0) + '%';
        const ns = $('#mu-nseek');   // 휴대폰 '지금 재생' 조작
        if (ns) {
            if (!ns.classList.contains('drag')) { ns.style.setProperty('--p', (isFinite(d) && d > 0 ? t / d * 100 : 0) + '%'); $('#mu-ncur').textContent = fmtDur(t); }
            $('#mu-ndur').textContent = isFinite(d) ? fmtDur(d) : '0:00';
        }
        const band = seekEl.querySelector('.mu-abband');
        if (P.ab.a !== null && isFinite(d) && d > 0) {
            const b = P.ab.b !== null ? P.ab.b : P.ab.a;
            band.hidden = false;
            band.style.left = (P.ab.a / d * 100) + '%';
            band.style.width = Math.max(0.4, (b - P.ab.a) / d * 100) + '%';
        } else band.hidden = true;
    }
    function drawVol() {
        const v = $('#mu-vol');
        if (!v) return;
        const a = P.audio;
        v.style.setProperty('--p', ((a && !a.muted ? a.volume : 0) * 100) + '%');
        $('#mu-bmute').innerHTML = mi(a && (a.muted || a.volume === 0) ? 'mute' : 'vol');
    }
    function drawQueue(scroll) {
        const q = $('#mu-queue');
        if (!q || q.hidden) return;
        let h = '<div class="mu-qhead"><b>' + C.esc(C.T('mu_queue')) + '</b><span>' + C.esc(C.T('mu_tracks_n', { n: P.list.length })) + '</span></div><div class="mu-qlist">';
        P.order.forEach((li, i) => {
            const t = P.list[li];
            h += '<div class="mu-qrow"><button type="button" class="mu-qi' + (i === P.pos ? ' on' : '') + '" data-q-pos="' + i + '"><span class="mu-qn">' + (i === P.pos ? mi('play') : (i + 1)) + '</span><span class="mu-qt"><b>' + C.esc(t.title) + '</b><span>' + C.esc(t.artist + (t.album ? ' · ' + t.album : '')) + '</span></span></button>'
                + (i === P.pos ? '' : '<button type="button" class="mu-qx" data-q-del="' + i + '" aria-label="' + C.esc(C.T('mu_qdel')) + '" title="' + C.esc(C.T('mu_qdel')) + '">' + mi('x') + '</button>') + '</div>';   // ★ (2026-12-15 11:16, 607차 펜닐 요청 '음악 — 이어서 재생, 다른 플레이어(Subsonic·Plex·젤리핀 등) 보고 개선' · 알아서) 대기열에서 빼기(지금 곡 빼고)
        });
        q.innerHTML = h + '</div>';
        if (scroll) { const on = q.querySelector('.mu-qi.on'); if (on) on.scrollIntoView({ block: 'center' }); }
    }
    P.onChange.add(() => drawQueue());

    // ===== 잠금 화면(Media Session) =====
    const absUrl = (u) => { try { return new URL(u, location.href).href; } catch (e) { return u; } };
    // ★ (2026-12-07 23:12, 437차 펜닐 제보) 잠금 화면도 곡 그림 먼저 — 곡 그림이 있는지는 한 번 확인해 기억(그 사이엔 폴더 그림, 있으면 곧바로 곡 그림으로 바꿈)
    const artOk = new Map();
    function msMeta(c) {
        if (!('mediaSession' in navigator) || typeof window.MediaMetadata !== 'function') return;
        mmDL().metaAt = Date.now();   // ★ (2026-12-16 21:44, 638차) 진단 기록용 — 마지막 잠금화면 정보 보낸 시각
        const put = (art) => {
            try { navigator.mediaSession.metadata = new MediaMetadata({ title: c.title, artist: c.artist || '', album: c.album || '', artwork: art ? [{ src: absUrl(art), sizes: '512x512' }] : [] }); } catch (e) {}
        };
        if (c.audioCover && c.cover) {
            const k = artOk.get(c.audioCover);
            if (k === undefined) {
                put(c.cover);
                const im = new Image();
                im.onload = () => { artOk.set(c.audioCover, true); if (P.cur() === c) put(c.audioCover); };
                im.onerror = () => { artOk.set(c.audioCover, false); };
                im.src = c.audioCover;
                return;
            }
            put(k ? c.audioCover : c.cover);
            return;
        }
        put(c.audioCover || c.cover);
    }
    function msState() { if ('mediaSession' in navigator) { try { navigator.mediaSession.playbackState = P.audio.paused ? 'paused' : 'playing'; } catch (e) {} } }
    let msPosAt = 0;
    function msPos() {
        if (!('mediaSession' in navigator) || !navigator.mediaSession.setPositionState) return;
        const now = Date.now();
        if (now - msPosAt < 1000) return;
        msPosAt = now;
        const a = P.audio;
        if (!isFinite(a.duration) || a.duration <= 0) return;
        try { navigator.mediaSession.setPositionState({ duration: a.duration, playbackRate: a.playbackRate || 1, position: Math.min(a.currentTime, a.duration) }); } catch (e) {}
    }
    // ★ (2026-12-16 21:44, 638차 펜닐 질문 '예전에도 로그에 기록해 달라고 했는데 확실히 로그에 남긴 하는 건가?')
    //   [빠짐] 진단 기록(ms_*)은 탐색기 음악 재생기(app.js)에만 있었고, 음악 화면(music.php) 재생기는 잠금화면 단추 7개를 등록하면서도 기록이 하나도 없었다
    //   → 이 재생기로 들으면 잠금화면 문제가 생겨도 로그에 아무것도 안 남았음. 같은 방식으로 기록(mm_* — 탐색기 ms_* 와 구별):
    //   mm_act(잠금화면 단추가 들어옴 — a·t·off·sinceMeta·sincePos) · mm_play·mm_pause·mm_ended · mm_trk(곡 바뀜) · mm_vis(화면 켬·끔).
    //   진단 기록이 꺼져 있으면(서버 data/debug_logs 없음) 첫 응답에서 멈춤. 2초마다 묶어 보내고 화면이 꺼지면 바로(sendBeacon), 실패한 묶음은 한 번만 다시
    //   동작은 바꾸지 않음(기록만). 상태는 함수에 붙여 둠 — 이 줄보다 먼저 불려도 오류 없게
    function mmDL() { return mmDL.s || (mmDL.s = { q: [], tm: 0, off: false, actAt: 0, act: '', metaAt: 0 }); }
    function mmFlush(beacon) {
        const s = mmDL();
        try {
            clearTimeout(s.tm); s.tm = 0;
            if (s.off || !s.q.length) { s.q = []; return; }
            const batch = s.q.splice(0, 50);
            const body = JSON.stringify({ batch });
            if (beacon && navigator.sendBeacon) { navigator.sendBeacon('api.php?action=debug_log', new Blob([body], { type: 'application/json' })); }
            else {
                fetch('api.php?action=debug_log', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body, keepalive: true, credentials: 'same-origin' })
                    .then((r) => r.json()).then((j) => { if (j && j.disabled) { s.off = true; s.q = []; } else if (!j || j.success === false) mmRetry(batch); })
                    .catch(() => mmRetry(batch));
            }
            if (s.q.length) mmFlush(beacon);
        } catch (e) {}
    }
    function mmRetry(batch) {
        const s = mmDL();
        const back = batch.filter((x) => x && !x._r);
        if (s.off || !back.length) return;
        back.forEach((x) => { x._r = 1; });
        s.q = back.concat(s.q).slice(0, 300);
        if (!s.tm) s.tm = setTimeout(() => mmFlush(false), 5000);
    }
    function mmLog(ev, d) {
        const s = mmDL();
        if (s.off) return;
        try {
            const a = P.audio, c = P.cur(), now = Date.now(), ms = ('mediaSession' in navigator) ? navigator.mediaSession : null;
            s.q.push({ event: 'mm_' + ev, t: now, detail: Object.assign({
                vis: document.visibilityState, state: ms ? ms.playbackState : 'na', hasMeta: !!(ms && ms.metadata),
                title: c ? String(c.title || '').slice(0, 40) : null, pos: P.pos, n: P.order.length,
                paused: a ? a.paused : null, cur: a ? Math.round((a.currentTime || 0) * 10) / 10 : null,
                dur: (a && isFinite(a.duration) && a.duration > 0) ? Math.round(a.duration * 10) / 10 : null, rs: a ? a.readyState : null,
                sinceAct: s.actAt ? now - s.actAt : null, lastAct: s.act || null,
                sinceMeta: s.metaAt ? now - s.metaAt : null, sincePos: msPosAt ? now - msPosAt : null
            }, d || {}) });
            if (s.q.length >= 25) mmFlush(false);
            else if (!s.tm) s.tm = setTimeout(() => mmFlush(false), 2000);
        } catch (e) {}
    }
    function mmWrap(k, f) {
        return (d) => {
            try {
                const s = mmDL(); s.actAt = Date.now(); s.act = k;
                mmLog('act', { a: k, t: (d && d.seekTime != null && isFinite(d.seekTime)) ? Math.round(d.seekTime * 100) / 100 : null, off: (d && d.seekOffset != null) ? d.seekOffset : null });
            } catch (e) {}
            return f(d);
        };
    }
    function bindMediaSession() {
        if (!('mediaSession' in navigator)) return;
        const set = (k, f) => { try { navigator.mediaSession.setActionHandler(k, mmWrap(k, f)); } catch (e) {} };   // ★ (2026-12-16 21:44, 638차) 들어올 때마다 mm_act 기록(처리는 그대로)
        // 잠금 화면 재생·일시정지는 지금 상태를 뒤집지 않고 그 뜻대로(탐색기 음악 플레이어 96차와 같음)
        set('play', () => { if (P.cur() && P.audio.paused) P.audio.play().catch(() => {}); });
        set('pause', () => { if (!P.audio.paused) P.audio.pause(); });
        set('previoustrack', () => prev());
        set('nexttrack', () => next(false));
        set('seekto', (d) => { if (d && isFinite(d.seekTime)) seek(d.seekTime); });
        set('seekbackward', (d) => seek(P.audio.currentTime - ((d && d.seekOffset) || 10)));
        set('seekforward', (d) => seek(P.audio.currentTime + ((d && d.seekOffset) || 10)));
    }

    // ★ (2026-12-15 21:18, 618차 펜닐 요청 '알아서 진행' — 가수 사진 고치기)
    //   가수 사진 고치기 창(관리자) — 앨범 연결 창과 같은 모양: 지금 상태(자동·직접 고름·안 씀)와 지금 사진, [자동으로 다시 찾기]·[사진 안 씀 / 다시 씀],
    //   이름으로 Deezer 가수 찾기 → 사진 후보(서버가 대신 받아 보냄) → [이것으로](그 가수 번호의 사진에 고정). 바꾸면 창은 그대로·뒤의 가수 화면 다시 그림·목록은 다음에 새로
    async function openPicLink(lib, name) {
        const L = { q: name, res: null, busy: 0, cur: null };
        C.openModal(C.T('mu_pk_btn') + ' · ' + name, '<div class="mx-loading"><div class="mx-spin"></div></div>', 'mupic');
        const load = async () => { try { L.cur = await C.api('mu_net_artist', { lib: lib.id, name }); } catch (e) { L.cur = null; } };
        const draw = () => {
            const body = document.getElementById('mx-modal-body');
            if (!body || C.modalHidden()) return;
            const r = L.cur || {}, st = r.pst || 'auto';
            let h = '<div class="mx-field"><span class="mx-flabel">' + C.esc(C.T('mu_lk_now')) + ' <em class="mx-elst ' + st + '" title="' + C.esc(C.T('mu_pk_s_' + st + '_t')) + '">' + C.esc(C.T('mx_ed_l_s_' + st)) + '</em></span>';
            if (st === 'off') h += '<p class="mx-hint">' + C.esc(C.T('mu_pk_offnow')) + '</p>';
            else if (r.pic) h += '<div class="mu-pkcur"><img alt="" src="' + C.esc(r.pic) + '"><span>' + C.esc(C.T('mu_net_pic_src')) + (r.pid ? ' · <a href="https://www.deezer.com/artist/' + Number(r.pid) + '" target="_blank" rel="noopener noreferrer">Deezer ↗</a>' : '') + '</span></div>';
            else h += '<p class="mx-hint">' + C.esc(C.T(r.dz === false ? 'mu_pk_off' : 'mu_pk_none')) + '</p>';
            h += '<div class="mx-eact"><button type="button" class="mx-btn" data-pk="auto"' + (L.busy ? ' disabled' : '') + '>' + C.esc(C.T(st === 'off' ? 'mu_pk_onbtn' : 'mx_ed_l_auto')) + '</button>'
                + (st === 'off' ? '' : '<button type="button" class="mx-btn" data-pk="off"' + (L.busy ? ' disabled' : '') + '>' + C.esc(C.T('mu_pk_offbtn')) + '</button>') + '</div></div>';
            if (r.dz !== false) {
                h += '<div class="mx-field"><label for="mu-pk-q">' + C.esc(C.T('mu_pk_q')) + '</label><div class="mx-elq noy"><input class="mx-input" id="mu-pk-q" data-pkq="1" maxlength="200" value="' + C.esc(L.q) + '">'
                    + '<button type="button" class="mx-btn primary" data-pk="find"' + (L.busy ? ' disabled' : '') + '>' + C.esc(C.T(L.finding ? 'mx_ed_l_finding' : 'mx_ed_l_find')) + '</button></div>';
                if (Array.isArray(L.res)) {
                    if (!L.res.length) h += '<p class="mx-hint">' + C.esc(C.T('mu_pk_nores')) + '</p>';
                    else h += '<div class="mu-pkres">' + L.res.map((x, i) => { const on = r.pid && x.id === r.pid && st !== 'off'; return '<button type="button" class="mu-pkc' + (on ? ' on' : '') + '" data-pk="pick" data-i="' + i + '"' + (L.busy || on ? ' disabled' : '') + ' title="' + C.esc(x.name + (x.fans ? ' · ' + C.T('mu_pk_fans', { n: Number(x.fans).toLocaleString() }) : '')) + '">'
                        + '<img alt="" loading="lazy" src="' + C.esc(x.thumb) + '"><b>' + C.esc(x.name) + '</b><small>' + C.esc(on ? C.T('mx_ed_l_cur') : (x.fans ? C.T('mu_pk_fans', { n: Number(x.fans).toLocaleString() }) : '')) + '</small></button>'; }).join('') + '</div>';
                }
                h += '<span class="mx-hint">' + C.esc(C.T('mu_pk_hint')) + '</span></div>';
            }
            h += '<div class="mx-modal-foot"><button type="button" class="mx-btn" data-m="cancel">' + C.esc(C.T('mx_m_close')) + '</button></div>';
            body.innerHTML = h;
        };
        const act = async (mode, id) => {
            L.busy++; draw();
            let res = null;
            try { res = await C.api('mu_net_plink', {}, 'POST', { lib: lib.id, name, mode, id: id || 0 }); } catch (e) {}
            L.busy = Math.max(0, L.busy - 1);
            if (!res || !res.success) { C.toast((res && res.error) || C.T('mx_load_fail'), true); draw(); return; }
            if (C.S.libData) delete C.S.libData[lib.id];
            await load();
            draw();
            C.toast(C.T(mode === 'id' ? 'mx_ed_l_done' : (mode === 'off' ? 'mu_pk_offdone' : 'mx_ed_l_autodone')));
            if (C.reroute) C.reroute();
        };
        await load();
        draw();
        const body = document.getElementById('mx-modal-body');
        if (!body) return;
        body.oninput = (e) => { if (e.target.closest('[data-pkq]')) L.q = e.target.value; };
        body.onkeydown = (e) => { if (e.key === 'Enter' && e.target.closest('[data-pkq]')) { e.preventDefault(); const b = body.querySelector('[data-pk="find"]'); if (b && !b.disabled) b.click(); } };
        body.onclick = async (e) => {
            const b = e.target.closest('[data-pk]');
            if (!b || b.disabled) return;
            const k = b.dataset.pk;
            if (k === 'auto' || k === 'off') { act(k); return; }
            if (k === 'pick') { const x = (L.res || [])[Number(b.dataset.i)]; if (x) act('id', x.id); return; }
            if (k === 'find') {
                L.busy++; L.finding = true; draw();
                let r = null;
                try { r = await C.api('mu_net_pfind', { lib: lib.id, name, q: L.q }); } catch (x) {}
                L.busy = Math.max(0, L.busy - 1); L.finding = false;
                if (!r || !r.success) C.toast((r && r.error) || C.T('mx_load_fail'), true);
                else L.res = r.items || [];
                draw();
            }
        };
    }

    // ★ (2026-12-15 18:46, 616차 펜닐 요청 '음악 앨범 연결 고치기' · 알아서 진행)
    //   앨범 인터넷 정보 연결 창(관리자) — Plex '연결 고치기'·Jellyfin '확인'처럼: 지금 상태(자동·직접 고름·안 씀)와 연결된 MusicBrainz 앨범(↗),
    //   [자동으로 다시 찾기]·[인터넷 정보 안 씀 / 다시 씀], 제목·가수로 찾아 [이것으로](그 앨범 번호에 고정 — 30일마다 다시 받을 때도 그 번호로). 주소·번호 붙여 넣기도.
    //   바꾸면 창은 그대로(상태를 새로) · 뒤의 앨범 화면은 다시 그림 · 목록(앨범 카드의 인터넷 그림)은 다음에 새로
    async function openLink(lib, al) {
        const L = { q: al.title || '', a: al.various ? '' : (al.artist || ''), res: null, busy: 0, cur: null };
        C.openModal(C.T('mu_lk_btn') + ' · ' + al.title, '<div class="mx-loading"><div class="mx-spin"></div></div>', 'mulink');
        const load = async () => { try { L.cur = await C.api('mu_net_album', { lib: lib.id, key: al.key }); } catch (e) { L.cur = null; } };
        const draw = () => {
            const body = document.getElementById('mx-modal-body');
            if (!body || C.modalHidden()) return;
            const r = L.cur || {}, d = r.info || null, st = r.st || 'auto';
            let h = '<div class="mx-field"><span class="mx-flabel">' + C.esc(C.T('mu_lk_now')) + ' <em class="mx-elst ' + st + '" title="' + C.esc(C.T('mx_ed_l_s_' + st + '_t', { p: 'MusicBrainz' })) + '">' + C.esc(C.T('mx_ed_l_s_' + st)) + '</em></span>';
            if (r.on === false) h += '<p class="mx-hint">' + C.esc(C.T('mu_lk_netoff')) + '</p>';
            else if (st === 'off') h += '<p class="mx-hint">' + C.esc(C.T('mx_ed_l_off')) + '</p>';
            else if (d) h += '<div class="mu-lkcur"><b>' + C.esc(d.title || al.title) + '</b><span>' + C.esc([d.date, d.type ? trType(d.type) : '', d.label, d.country].filter(Boolean).join(' · ')) + '</span>'
                + (r.rg ? '<a href="https://musicbrainz.org/release-group/' + encodeURIComponent(r.rg) + '" target="_blank" rel="noopener noreferrer">' + C.esc(C.T('mu_lk_mb')) + ' ↗</a>' : '') + '</div>';
            else h += '<p class="mx-hint">' + C.esc(C.T(r.miss === 'err' ? 'mx_ed_l_st_err' : (r.miss === 'miss' ? 'mx_ed_l_st_miss' : 'mx_ed_l_st_none'))) + '</p>';
            h += '<div class="mx-eact"><button type="button" class="mx-btn" data-lk="auto"' + (L.busy ? ' disabled' : '') + '>' + C.esc(C.T(st === 'off' ? 'mx_ed_l_onbtn' : 'mx_ed_l_auto')) + '</button>'
                + (st === 'off' ? '' : '<button type="button" class="mx-btn" data-lk="off"' + (L.busy ? ' disabled' : '') + '>' + C.esc(C.T('mx_ed_l_offbtn')) + '</button>') + '</div></div>';
            if (r.on !== false) {
                h += '<div class="mx-field"><label for="mu-lk-q">' + C.esc(C.T('mu_lk_q')) + '</label><div class="mx-elq mu-lkq"><input class="mx-input" id="mu-lk-q" data-lkq="q" maxlength="200" value="' + C.esc(L.q) + '" placeholder="' + C.esc(C.T('mu_lk_q_ph')) + '">'
                    + '<input class="mx-input" data-lkq="a" maxlength="200" value="' + C.esc(L.a) + '" placeholder="' + C.esc(C.T('mu_artist')) + '" aria-label="' + C.esc(C.T('mu_artist')) + '">'
                    + '<button type="button" class="mx-btn primary" data-lk="find"' + (L.busy ? ' disabled' : '') + '>' + C.esc(C.T(L.finding ? 'mx_ed_l_finding' : 'mx_ed_l_find')) + '</button></div>';
                if (Array.isArray(L.res)) {
                    if (!L.res.length) h += '<p class="mx-hint">' + C.esc(C.T('mu_lk_none')) + '</p>';
                    else h += '<div class="mu-lkres">' + L.res.map((x, i) => { const on = r.rg && x.id === r.rg; return '<div class="mu-lkrow' + (on ? ' on' : '') + '"><span><b>' + C.esc(x.title) + '</b><small>' + C.esc([x.artist, x.date, x.type ? trType(x.type) : ''].filter(Boolean).join(' · ')) + '</small>'
                        + '<a href="https://musicbrainz.org/release-group/' + encodeURIComponent(x.id) + '" target="_blank" rel="noopener noreferrer" title="' + C.esc(C.T('mu_lk_mb')) + '">↗</a></span>'
                        + '<button type="button" class="mx-btn" data-lk="pick" data-i="' + i + '"' + (L.busy || on ? ' disabled' : '') + '>' + C.esc(C.T(on ? 'mx_ed_l_cur' : 'mx_ed_l_pick')) + '</button></div>'; }).join('') + '</div>';
                }
                h += '<span class="mx-hint">' + C.esc(C.T('mu_lk_hint')) + '</span></div>';
            }
            h += '<div class="mx-modal-foot"><button type="button" class="mx-btn" data-m="cancel">' + C.esc(C.T('mx_m_close')) + '</button></div>';
            body.innerHTML = h;
        };
        const act = async (mode, id) => {
            L.busy++; draw();
            let res = null;
            try { res = await C.api('mu_net_link', {}, 'POST', { lib: lib.id, key: al.key, mode, id: id || '' }); } catch (e) {}
            L.busy = Math.max(0, L.busy - 1);
            if (!res || !res.success) { C.toast((res && res.error) || C.T('mx_load_fail'), true); draw(); return; }
            if (C.S.libData) delete C.S.libData[lib.id];   // 목록의 인터넷 그림은 다음에 새로
            await load();
            draw();
            C.toast(C.T(mode === 'rg' ? 'mx_ed_l_done' : (mode === 'off' ? 'mu_lk_offdone' : 'mx_ed_l_autodone')));
            if (C.reroute) C.reroute();   // 뒤의 앨범 화면(정보·그림)을 새로
        };
        await load();
        draw();
        const body = document.getElementById('mx-modal-body');
        if (!body) return;
        body.oninput = (e) => { const t = e.target.closest('[data-lkq]'); if (t) L[t.dataset.lkq] = t.value; };
        body.onkeydown = (e) => { if (e.key === 'Enter' && e.target.closest('[data-lkq]')) { e.preventDefault(); const b = body.querySelector('[data-lk="find"]'); if (b && !b.disabled) b.click(); } };
        body.onclick = async (e) => {
            const b = e.target.closest('[data-lk]');
            if (!b || b.disabled) return;
            const k = b.dataset.lk;
            if (k === 'auto' || k === 'off') { act(k); return; }
            if (k === 'pick') { const x = (L.res || [])[Number(b.dataset.i)]; if (x) act('rg', x.id); return; }
            if (k === 'find') {
                L.busy++; L.finding = true; draw();
                let r = null;
                try { r = await C.api('mu_net_find', { lib: lib.id, key: al.key, q: L.q, a: L.a }); } catch (x) {}
                L.busy = Math.max(0, L.busy - 1); L.finding = false;
                if (!r || !r.success) { C.toast((r && r.error) || C.T('mx_load_fail'), true); L.res = L.res || null; }
                else L.res = r.items || [];
                draw();
            }
        };
    }

    // ===== 가사(LRC 시간 맞춤 — 탐색기 _parseLrc 와 같은 규칙) =====
    // ★ (2026-12-07 22:51, 434차 펜닐 제보) 앨범 화면 가사 창 — 그 곡의 가사(audio_lyrics)를 좁고 긴 창에. 시간 표시가 있는 가사는 시간을 떼고 글만
    let lyrPopSeq = 0;
    // ★ (2026-12-08 08:36, 460차 펜닐 요청 '폴더 방식 앨범은 첫 곡 그림이 앨범 그림 — 다른 걸로') 앨범 그림 고르기 창(관리자) —
    //   [자동](첫 곡 그림 → 폴더 그림) · 곡마다 곡 안 그림(그림 없는 곡은 빠짐) · 앨범 폴더의 그림 파일. 하나를 누르고 [저장] — 창은 닫히지 않고 '저장됨'(설정 창 원칙)
    async function openArt(lib, sid, al, onSaved) {
        C.openModal(C.T('mu_art') + ' · ' + al.title, '<div class="mx-loading"><div class="mx-spin"></div></div>', 'art');
        let r = null;
        try { r = await C.api('mu_art', { lib: lib.id, key: al.key }); } catch (e) {}
        const body = document.getElementById('mx-modal-body');
        if (!body || C.modalHidden()) return;
        if (!r || !r.success) { body.innerHTML = '<p class="mx-hint">' + C.esc((r && r.error) || C.T('mx_load_fail')) + '</p>'; return; }
        const curKey = r.cur ? (r.cur.t ? 't:' + r.cur.t : 'i:' + r.cur.i) : 'auto';
        let sel = curKey;
        const tile = (k, img, label) => '<button type="button" class="mu-arttile' + (k === sel ? ' on' : '') + '" data-art="' + C.esc(k) + '" title="' + C.esc(label) + '">'
            + '<span class="mu-artimg">' + (img ? '<img alt="" loading="lazy" decoding="async" src="' + C.esc(img) + '" data-art-img="1">' : mi('note')) + '</span><span class="mu-artlab">' + C.esc(label) + '</span></button>';
        const small = (path) => 'api.php?action=audio_cover&storage_id=' + encodeURIComponent(sid) + '&path=' + encodeURIComponent(C.b64(path)) + '&enc=b64&sz=200';
        let h = '<p class="mx-hint">' + C.esc(C.T('mu_art_d')) + '</p><div class="mu-artgrid">'
            + tile('auto', '', C.T('mu_art_auto'));
        (r.images || []).forEach((p) => { h += tile('i:' + p, C.thumbUrl(sid, p, 200), C.baseName(p)); });
        (r.tracks || []).forEach((t) => { if (AC_EXT.test(t.path)) h += tile('t:' + t.path, small(t.path), t.title); });
        h += '</div><div class="mx-modal-foot"><button type="button" class="mx-btn" data-m="cancel">' + C.esc(C.T('mx_m_cancel')) + '</button>'
            + '<button type="button" class="mx-btn primary" data-art-save="1">' + C.esc(C.T('mx_m_save')) + '</button></div>';
        body.innerHTML = h;
        // 곡 안 그림이 없는 곡(서버 204·오류)은 칸을 뺌 — 고를 수 있는 것만
        body.querySelectorAll('img[data-art-img]').forEach((im) => {
            const drop = () => { const b = im.closest('.mu-arttile'); if (b && !b.classList.contains('on')) b.remove(); else im.remove(); };
            // ★ (2026-12-20 12:35, 696차 재점검 재현 — 694차 그림 썸네일 차례 제한으로 생긴 503)
            //   서버가 바빠 그림 썸네일이 503 이면 칸을 바로 빼지 않고 다시 받기(fs-media.js MXThumbRetry) — 안 되면 종전처럼 뺌.
            //   재현(첫 2번 503 흉내): 그림 파일 3칸이 모두 빠짐(흉내 없으면 3칸). 종전: im.addEventListener('error', drop);
            im.addEventListener('error', () => { if (window.MXThumbRetry && window.MXThumbRetry(im, drop)) return; drop(); });
            im.addEventListener('load', () => { if (!im.naturalWidth) drop(); });
        });
        body.onclick = async (e) => {
            const t = e.target.closest('[data-art]');
            if (t) { sel = t.dataset.art; body.querySelectorAll('.mu-arttile').forEach((x) => x.classList.toggle('on', x === t)); return; }
            const sv = e.target.closest('[data-art-save]');
            if (!sv) return;
            const kind = sel === 'auto' ? 'auto' : (sel[0] === 't' ? 'track' : 'image');
            const path = sel === 'auto' ? '' : sel.slice(2);
            sv.disabled = true;
            let res = null;
            try { res = await C.api('mu_art_save', {}, 'POST', { lib: lib.id, key: al.key, kind, path }); } catch (x) {}
            sv.disabled = false;
            if (!res || !res.success) { C.toast((res && res.error) || C.T('mx_load_fail'), true); return; }
            delete al.art_t; delete al.art_i;
            if (kind === 'track') al.art_t = path; else if (kind === 'image') al.art_i = path;
            if (C.S.libData) delete C.S.libData[lib.id];   // 목록(앨범 카드)은 다음에 새로
            syncRecent(lib.id, al);   // ★ (2026-12-08 13:54, 469차 펜닐 제보) 최근 들은 앨범 기록도 새 그림으로
            C.toast(C.T('mx_m_saved'));
            if (onSaved) onSaved();
        };
    }
    async function showLyrics(sid, t) {
        if (!t || !C.openModal) return;
        const my = ++lyrPopSeq;
        C.openModal(t.title || C.T('mu_lyrics'), '<div class="mx-loading"><div class="mx-spin"></div></div>', 'lyr');   // ★ (2026-12-07 22:59, 435차 펜닐 요청) 작은 가사 창
        let lines = null;
        try {
            const r = await fetch('api.php?action=audio_lyrics&storage_id=' + encodeURIComponent(sid) + '&path=' + encodeURIComponent(C.b64(t.path)) + '&enc=b64', { credentials: 'same-origin' });
            if (r.status === 200) {
                const j = await r.json();
                if (j && j.text) lines = (j.synced ? parseLrc(String(j.text)).map((l) => l.text) : String(j.text).split(/\r?\n/).map((s) => s.trim())).filter((s, i, a) => s !== '' || (i > 0 && a[i - 1] !== ''));
            }
        } catch (e) { lines = null; }
        if (my !== lyrPopSeq) return;
        const body = document.getElementById('mx-modal-body');
        if (!body) return;
        body.innerHTML = (t.artist ? '<p class="mu-lpop-by">' + C.esc(t.artist) + '</p>' : '')
            + (lines && lines.length ? '<div class="mu-lpop">' + lines.map((s) => '<p>' + (s ? C.esc(s) : '&nbsp;') + '</p>').join('') + '</div>' : '<p class="mu-lnone">' + C.esc(C.T('mu_no_lyrics')) + '</p>');
    }

    function parseLrc(text) {
        const out = [];
        const re = /\[(\d{1,3}):(\d{1,2})(?:[.:](\d{1,3}))?\]/g;
        const offM = text.match(/^\s*\[offset:\s*([+-]?\d+)\s*\]/im);
        const off = offM ? parseInt(offM[1], 10) / 1000 : 0;
        text.split(/\r?\n/).forEach((line) => {
            if (/^\s*\[[a-z]+:/i.test(line) && !/\[\d{1,3}:\d{1,2}/.test(line)) return;
            const ms = [...line.matchAll(re)];
            if (!ms.length) return;
            const last = ms[ms.length - 1];
            const txt = line.substring(last.index + last[0].length).trim();
            if (!txt) return;
            ms.forEach((m) => {
                const t = parseInt(m[1], 10) * 60 + parseInt(m[2], 10) + (m[3] ? parseInt(m[3].padEnd(3, '0').substring(0, 3), 10) / 1000 : 0);
                if (t >= 0 && t < 36000) out.push({ time: off ? Math.max(0, t - off) : t, text: txt });
            });
        });
        return out.sort((a, b) => a.time - b.time);
    }
    let lyrSeq = 0;
    async function loadLyrics(c) {
        const my = ++lyrSeq;
        P.lyrics = null; P.lyricsSynced = false; P.lyricsFor = c.sid + '|' + c.path;
        drawLyrics();
        try {
            const r = await fetch('api.php?action=audio_lyrics&storage_id=' + encodeURIComponent(c.sid) + '&path=' + encodeURIComponent(C.b64(c.path)) + '&enc=b64', { credentials: 'same-origin' });
            if (my !== lyrSeq) return;
            let j = r.status === 200 ? await r.json() : null;
            P.lyricsSrc = '';
            if (!j || !j.text) {   // ★ (2026-12-08 14:03, 470차 펜닐 요청) 내 가사가 없으면 LRCLIB(켜져 있을 때 — 서버가 판단)
                // ★ (2026-12-08 14:15, 471차 재검토) 재생 시간을 모르면(아티스트·홈에서 바로 틀 때) 곡 정보가 올 때까지 4초 기다림 — 종전엔 dur=0 으로 물어 정확히 찾기(±2초)를 못 썼음(재현)
                let dur = (P.cur() === c && isFinite(P.audio.duration) && P.audio.duration > 0) ? P.audio.duration : (c.dur || 0);
                if (!dur && P.cur() === c) dur = await new Promise((res) => {
                    const a = P.audio;
                    let tm = 0;
                    const done = () => { a.removeEventListener('loadedmetadata', done); clearTimeout(tm); res(isFinite(a.duration) && a.duration > 0 ? a.duration : 0); };
                    tm = setTimeout(done, 4000);
                    a.addEventListener('loadedmetadata', done);
                });
                if (my !== lyrSeq) return;
                let w = await C.api('mu_net_lyrics', { lib: c.lib, key: c.albumKey, path: c.path, dur: Math.round(dur) }).catch(() => null);
                if (my !== lyrSeq) return;
                if (w && w.success === false) {   // ★ (2026-12-08 15:17, 478차 재검토) 재생 중에 묶기가 바뀌어 옛 열쇠면 새 열쇠를 찾아 한 번만 다시
                    const mv = await findMovedAlbum(c.lib, c.albumKey);
                    if (my !== lyrSeq) return;
                    if (mv.key) { w = await C.api('mu_net_lyrics', { lib: c.lib, key: mv.key, path: c.path, dur: Math.round(dur) }).catch(() => null); if (my !== lyrSeq) return; }
                }
                j = (w && w.success && w.lyrics) ? w.lyrics : null;
                if (j) P.lyricsSrc = 'LRCLIB';
            }
            if (my !== lyrSeq || !j || !j.text) return;
            P.lyricsSynced = !!j.synced;
            P.lyrics = P.lyricsSynced ? parseLrc(String(j.text)) : String(j.text).split(/\r?\n/).map((s) => s.trim()).filter(Boolean).map((text) => ({ time: -1, text }));
            if (!P.lyrics.length) P.lyrics = null;
        } catch (e) { if (my === lyrSeq) P.lyrics = null; }
        if (my === lyrSeq) drawLyrics();
    }
    function drawLyrics() {
        const box = $('#mu-lyr');
        if (!box) return;
        const c = P.cur();
        if (!P.lyrics) {
            box.classList.add('none');
            box.innerHTML = '<p class="mu-lnone">' + C.esc(C.T('mu_no_lyrics')) + '</p>' + (c ? '<div class="mx-kv mu-lkv"><span>' + C.esc(C.T('mu_album')) + '</span><span>' + C.esc(c.album) + '</span><span>' + C.esc(C.T('mu_artist')) + '</span><span>' + C.esc(c.artist) + '</span><span>' + C.esc(C.T('mu_file')) + '</span><span>' + C.esc('/' + c.path) + '</span></div>' : '');
            return;
        }
        box.classList.remove('none');
        box.innerHTML = P.lyrics.map((l, i) => '<p class="mu-ll" data-li="' + i + '"' + (P.lyricsSynced ? ' role="button" tabindex="0"' : '') + '>' + C.esc(l.text) + '</p>').join('')
            + (P.lyricsSynced ? '<span class="mu-lhint">' + C.esc(C.T('mu_lyrics_hint')) + '</span>' : '')
            + (P.lyricsSrc ? '<span class="mu-lhint">' + C.esc(C.T('mu_lyrics_from', { s: P.lyricsSrc })) + '</span>' : '');   // ★ (2026-12-08 14:03, 470차 펜닐 요청) 인터넷 가사면 출처
        lastLine = -2;
        drawLyricLine();
    }
    let lastLine = -2;
    function drawLyricLine() {
        if (!P.lyricsSynced || !P.lyrics) return;
        const box = $('#mu-lyr');
        if (!box) return;
        const t = P.audio.currentTime + 0.15;
        let k = -1;
        for (let i = 0; i < P.lyrics.length; i++) { if (P.lyrics[i].time <= t) k = i; else break; }
        if (k === lastLine) return;
        lastLine = k;
        box.querySelectorAll('.mu-ll').forEach((p) => { const i = Number(p.dataset.li); p.classList.toggle('on', i === k); p.classList.toggle('past', i < k); });
        const on = box.querySelector('.mu-ll.on');
        if (on && !box.matches(':hover')) {
            const top = on.offsetTop - box.clientHeight * 0.35;
            box.scrollTo({ top: Math.max(0, top), behavior: 'smooth' });
        }
    }

    // ===== 지금 재생(시안 F) =====
    // ★ (2026-12-07 23:27, 440차 펜닐 제보) 지금 재생(가사) 화면 닫기 — 들어오기 전 화면으로(앱 안에서 왔으면 뒤로, 아니면 음악 홈). 종전엔 닫는 길이 없었음(휴대폰은 재생 막대도 숨김)
    function closeNow() {
        if (C.S.cameFromApp && history.length > 1) history.back(); else location.hash = '#/';
    }
    function viewNow(seq) {
        const main = C.main;
        C.renderChrome();
        const c = P.cur();
        if (!c) { main.innerHTML = '<div class="mx-msg">' + mi('note') + '<b>' + C.esc(C.T('mu_nothing')) + '</b><a class="mx-btn" href="#/">' + C.esc(C.T('mx_home')) + '</a></div>'; return; }
        const draw = () => {
            const cur = P.cur();
            if (!cur || C.S.renderSeq !== seq) return;
            const nexts = [];
            for (let i = P.pos + 1; i < P.order.length && nexts.length < 3; i++) nexts.push(P.list[P.order[i]]);
            if (nexts.length < 3 && P.loop === 'all') for (let i = 0; i < P.pos && nexts.length < 3; i++) nexts.push(P.list[P.order[i]]);
            main.innerHTML = '<div class="mu-now" style="--mu-h:' + C.hue(cur.album) + '">'
                + '<button type="button" class="mx-icon-btn mu-nowx" data-now="close" aria-label="' + C.esc(C.T('mx_m_close')) + '" title="' + C.esc(C.T('mx_m_close')) + ' (Esc)">' + C.ico('x') + '</button>'   // ★ (2026-12-07 23:27, 440차 펜닐 제보) 닫기
                + '<section class="mu-lyr" id="mu-lyr" aria-label="' + C.esc(C.T('mu_lyrics')) + '"></section>'
                + '<aside class="mu-nowside"><a class="mu-nowalbum" href="#/album/' + cur.lib + '/' + encodeURIComponent(cur.albumKey) + '">' + C.esc(cur.album) + '</a>'
                + '<span class="mu-cover big2" style="background:hsl(' + C.hue(cur.album) + ' 32% 26%)">' + artTag(cur) + '<span class="mu-ph">' + mi('note') + '</span></span>'
                + '<div class="mu-nowt"><b>' + C.esc(cur.title) + '</b><span>' + (cur.artist ? '<a href="#/artist/' + cur.lib + '/' + encodeURIComponent(cur.albumArtist || cur.artist) + '">' + C.esc(cur.artist) + '</a>' : '') + '</span></div>'
                // 휴대폰: 시안 F 휴대폰처럼 이 화면 안에 진행 막대·조작 단추(아래 재생 막대는 숨김)
                + '<div class="mu-nowctl"><span class="mu-range" id="mu-nseek" role="slider" tabindex="0" aria-label="' + C.esc(C.T('mx_seek')) + '"><span class="mu-rfill"></span></span>'
                + '<div class="mu-ntimes"><span id="mu-ncur">0:00</span><span id="mu-ndur">0:00</span></div><div class="mu-nbtns">'
                + '<button type="button" class="mu-bb" data-mbn="shuffle" id="mu-nshuf">' + mi('shuffle') + '</button>'
                + '<button type="button" class="mu-bb big" data-mbn="prev" aria-label="' + C.esc(C.T('mu_prev')) + '">' + mi('prev') + '</button>'
                + '<button type="button" class="mu-bb mu-bplay big" data-mbn="toggle" id="mu-nplay">' + mi('play') + '</button>'
                + '<button type="button" class="mu-bb big" data-mbn="next" aria-label="' + C.esc(C.T('mu_next')) + '">' + mi('next') + '</button>'
                + '<button type="button" class="mu-bb" data-mbn="loop" id="mu-nloop">' + mi('repeat') + '<span class="mu-one">1</span></button></div>'
                + '<div class="mu-nmore"><button type="button" class="mu-link" data-mbn="ab" id="mu-nab">A-B</button><button type="button" class="mu-link" data-now="queue">' + C.esc(C.T('mu_queue')) + '</button></div></div>'
                + (nexts.length ? '<div class="mu-nextbox"><div class="mu-nexth"><b>' + C.esc(C.T('mu_next_up')) + '</b><button type="button" class="mu-link" data-now="queue">' + C.esc(C.T('mu_open_queue')) + '</button></div>'
                    + nexts.map((t) => '<div class="mu-nexti"><span class="mu-cover tiny" style="background:hsl(' + C.hue(t.album) + ' 32% 26%)">' + artTag(t, true) + '<span class="mu-ph">' + mi('note') + '</span></span><span><span>' + C.esc(t.title) + '</span><span class="mu-dim">' + C.esc(t.artist) + (t.dur ? ' · ' + fmtDur(t.dur) : '') + '</span></span></div>').join('') + '</div>' : '')
                + '<div class="mu-dim mu-path">' + C.esc(C.T('mu_file')) + ': /' + C.esc(cur.path) + '</div></aside></div>';
            drawLyrics();
            const ns = $('#mu-nseek');
            if (ns) dragRange(ns, (r) => { const d = P.audio.duration; if (isFinite(d)) seek(r * d); }, (r) => { const d = P.audio.duration; $('#mu-ncur').textContent = fmtDur(isFinite(d) ? r * d : 0); });
            drawBar();
        };
        draw();
        P.onChange.add(draw);
        document.body.classList.add('mu-nowview');
        C.S.leaveLib = () => { P.onChange.delete(draw); document.body.classList.remove('mu-nowview'); drawBar(); };
        main.onclick = (e) => {
            const l = e.target.closest('.mu-ll');
            if (l && P.lyricsSynced && P.lyrics) { const it = P.lyrics[Number(l.dataset.li)]; if (it && it.time >= 0) { seek(it.time); if (P.audio.paused) P.audio.play().catch(() => {}); } return; }
            if (e.target.closest('[data-now="close"]')) { closeNow(); return; }   // ★ (2026-12-07 23:27, 440차 펜닐 제보)
            if (e.target.closest('[data-now="queue"]')) { const q = $('#mu-queue'); q.hidden = !q.hidden; if (!q.hidden) drawQueue(true); return; }
            const b = e.target.closest('[data-mbn]');
            if (b) { const k = b.dataset.mbn; if (k === 'toggle') toggle(); else if (k === 'next') next(false); else if (k === 'prev') prev(); else if (k === 'loop') cycleLoop(); else if (k === 'shuffle') toggleShuffle(); else if (k === 'ab') cycleAb(); }
        };
        main.onkeydown = (e) => { const l = e.target.closest && e.target.closest('.mu-ll'); if (l && e.key === 'Enter') { e.preventDefault(); l.click(); } };
    }

    // ===== 키 — 탐색기 음악 플레이어와 같은 키(동영상 재생 화면에서는 동영상 몫) =====
    // ★ (2026-12-06 18:32, 416차 펜닐 요청) 마우스·손가락으로 누른 단추·막대·곡 줄에 포커스가 남은 채 키를 누르면 크롬이 그 둘레에 테두리를 그리고(재현: 반복 단추 누른 뒤 → 키 — 2px 테두리),
    //   스페이스는 재생/일시정지 대신 그 단추를 한 번 더 눌렀음(재현: 반복 단추 누른 뒤 Space — 반복만 바뀌고 재생은 그대로). 탐색기 음악 플레이어와 같이
    //   마지막으로 포인터로 누른 요소를 기억해 키를 누를 때 포커스를 뺌(Tab 으로 온 키보드 사용자 위치·Tab·Enter·조합 키 단독은 그대로, 입력칸 제외)
    let ptrEl = null;
    document.addEventListener('pointerdown', (e) => { ptrEl = (e.target && e.target.closest) ? e.target.closest('button,a,[tabindex]') : null; }, true);
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Tab') { ptrEl = null; return; }
        const ae = document.activeElement;
        if (ae && ae !== document.body && ae === ptrEl && !/^(INPUT|TEXTAREA|SELECT)$/.test(ae.tagName) && !ae.isContentEditable
            && !['Enter', 'Shift', 'Control', 'Alt', 'Meta'].includes(e.key) && typeof ae.blur === 'function') ae.blur();
    }, true);
    document.addEventListener('keydown', (e) => {
        if (!P.cur() || !C) return;
        const r = C.S.route;
        if (r && r.name === 'play') return;
        const t = e.target === document.activeElement ? e.target : document.body;   // ★ (2026-12-06 18:32, 416차 펜닐 요청) 위에서 포커스를 뺀 요소는 없는 것으로
        if (t && (t.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(t.tagName))) return;
        if (!C.modalHidden() || e.altKey || e.metaKey) return;
        const c = e.code;
        if (e.ctrlKey) { if (c === 'KeyL') { e.preventDefault(); if (r && r.name === 'now') closeNow(); else location.hash = '#/now'; } return; }   // ★ (2026-12-07 23:27, 440차 펜닐 제보) Ctrl+L 도 켜고 끄기
        if (c === 'Space') { if (t && t.closest && t.closest('button, a, .mu-tr, .mu-ll')) return; e.preventDefault(); toggle(); }
        else if (e.key === 'ArrowLeft' || e.key === 'ArrowRight') {
            if (t && t.closest && t.closest('.mu-range')) return;
            e.preventDefault();
            if (e.shiftKey) { if (e.key === 'ArrowLeft') prev(); else next(false); }
            else seek(P.audio.currentTime + (e.key === 'ArrowLeft' ? -5 : 5));
        }
        else if ((e.key === 'ArrowUp' || e.key === 'ArrowDown') && !IS_IOS) { if (t && t.closest && t.closest('.mu-range')) return; e.preventDefault(); setVol(P.vol + (e.key === 'ArrowUp' ? 0.05 : -0.05)); }   // ★ (2026-12-06 18:32, 416차 펜닐 요청) 알림은 setVol 이 음량 막대 위에
        else if (c === 'KeyM' && !e.repeat) toggleMute();
        else if (c === 'KeyS' && !e.repeat) toggleShuffle();
        else if (c === 'KeyL' && !e.repeat) cycleLoop();
        else if (c === 'Escape') { const q = $('#mu-queue'); if (q && !q.hidden) q.hidden = true; else if (r && r.name === 'now') closeNow(); }   // ★ (2026-12-07 23:27, 440차 펜닐 제보) 재생 목록이 열려 있으면 그것부터, 아니면 지금 재생 화면 닫기
    });

    window.MXMusic = {
        init(core) { C = core; initPlayer(); },
        viewLib, viewAlbum, viewArtist, viewNow, albumCard, recentRow,   // ★ (2026-12-07 17:57, 430차 펜닐 요청) 홈 '최근 들은 앨범'
        // 동영상을 재생하러 가면 음악은 멈춤(소리가 겹치지 않게)
        pauseForVideo() { if (P.audio && !P.audio.paused) P.audio.pause(); },
        playing() { return !!(P.audio && !P.audio.paused); },
        refreshBar() { drawBar(); }
    };
})();

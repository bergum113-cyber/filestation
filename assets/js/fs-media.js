/**
 * ★ (2026-12-06 11:31, 401차 펜닐 요청) 미디어 보기 화면(media.php) — 동영상 라이브러리 1단계
 *   시안: 메인 = B(젤리핀·플렉스식, 왼쪽 라이브러리 메뉴) · 상세 = 첫 시안 상세 · 목록 = 포스터형 + 목록형([포스터|목록] 단추)
 *   주소: #/ 홈 · #/lib/<번호> 라이브러리 · #/item/<라이브러리>/<열쇠> 상세
 *   서버: api.php media_libs · media_home · media_items · media_item (보기), media_lib_save · media_lib_delete · media_lib_rescan (실제 관리자)
 *   재생: 웹하드 플레이어로 — index.php#storage=…&path=<폴더>&play=<파일 이름>
 */
(function () {
    'use strict';
    const MX = window.MX || { L: {}, csrf: '' };
    const $ = (sel, root) => (root || document).querySelector(sel);
    const main = $('#mx-main');
    const SEC = (MX.section === 'music' || MX.section === 'photo') ? MX.section : 'video';   // ★ (2026-12-07 09:23, 429차 펜닐 요청) 사진(gallery.php) 화면도
    //   // ★ (2026-12-06 17:52, 414차 펜닐 요청) 음악 화면(music.php)과 미디어 화면(media.php) 구분 — 서버가 그쪽 라이브러리만 줌

    // ===== 작은 도구 =====
    const T = (k, vars) => {
        let s = (MX.L && MX.L[k] !== undefined) ? String(MX.L[k]) : k;
        if (vars) Object.keys(vars).forEach((n) => { s = s.split('{' + n + '}').join(String(vars[n])); });
        return s;
    };
    const esc = (v) => String(v == null ? '' : v).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const b64 = (s) => btoa(unescape(encodeURIComponent(s)));
    const parentOf = (p) => { const i = String(p).lastIndexOf('/'); return i < 0 ? '' : String(p).slice(0, i); };
    const baseName = (p) => { const i = String(p).lastIndexOf('/'); return i < 0 ? String(p) : String(p).slice(i + 1); };
    const fmtSize = (n) => {
        n = Number(n) || 0;
        if (n >= 1099511627776) return (n / 1099511627776).toFixed(1) + ' TB';
        if (n >= 1073741824) return (n / 1073741824).toFixed(1) + ' GB';
        if (n >= 1048576) return Math.round(n / 1048576) + ' MB';
        return Math.max(1, Math.round(n / 1024)) + ' KB';
    };
    const fmtDate = (sec) => {
        if (!sec) return '';
        const d = new Date(sec * 1000);
        const p = (x) => String(x).padStart(2, '0');
        return d.getFullYear() + '-' + p(d.getMonth() + 1) + '-' + p(d.getDate());
    };
    const fmtTime = (sec) => {
        const d = new Date(sec * 1000);
        const p = (x) => String(x).padStart(2, '0');
        return fmtDate(sec) + ' ' + p(d.getHours()) + ':' + p(d.getMinutes());
    };
    const hue = (s) => { let h = 0; s = String(s || ''); for (let i = 0; i < s.length; i++) h = (h * 31 + s.charCodeAt(i)) | 0; return Math.abs(h) % 360; };
    const store = {
        get(k, d) { try { const v = localStorage.getItem('mx.' + k); return v === null ? d : JSON.parse(v); } catch (e) { return d; } },
        set(k, v) { try { localStorage.setItem('mx.' + k, JSON.stringify(v)); } catch (e) {} }
    };
    const collator = (() => { try { return new Intl.Collator(MX.lang === 'en' ? 'en' : 'ko', { numeric: true, sensitivity: 'base' }); } catch (e) { return null; } })();
    const cmpText = (a, b) => collator ? collator.compare(String(a || ''), String(b || '')) : String(a || '').localeCompare(String(b || ''));

    const ICON = {
        home: '<path d="M3 11l9-8 9 8v10h-6v-6H9v6H3z"/>',
        globe: '<circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3a14 14 0 0 1 0 18M12 3a14 14 0 0 0 0 18"/>',   // ★ (2026-12-08 01:01, 454차) 인터넷 정보
        movie: '<rect x="3" y="4" width="18" height="16" rx="2"/><path d="M7 4v16M17 4v16M3 9h4M3 15h4M17 9h4M17 15h4"/>',
        tv: '<rect x="3" y="6" width="18" height="12" rx="2"/><path d="M8 21h8M9 2l3 4 3-4"/>',
        other: '<path d="M3 12V4a1 1 0 0 1 1-1h8l9 9-9 9z"/><circle cx="7.5" cy="7.5" r="1.5"/>',   // ★ (2026-12-06 23:11, 424차 펜닐 요청) 종류 '기타'(꼬리표)
        home_video: '<path d="M4 7h11v10H4z"/><path d="M15 10l5-3v10l-5-3"/>',
        grid: '<rect x="4" y="4" width="7" height="7" rx="1"/><rect x="13" y="4" width="7" height="7" rx="1"/><rect x="4" y="13" width="7" height="7" rx="1"/><rect x="13" y="13" width="7" height="7" rx="1"/>',
        list: '<path d="M9 6h11M9 12h11M9 18h11M4 6h1M4 12h1M4 18h1"/>',
        search: '<circle cx="11" cy="11" r="7"/><path d="M20 20l-3.5-3.5"/>',
        play: '<path d="M7 4l13 8-13 8z" fill="currentColor" stroke="none"/>',
        folder: '<path d="M3 6a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/>',
        download: '<path d="M12 4v11M7 10l5 5 5-5M5 20h14"/>',
        gear: '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1z"/>',
        back: '<path d="M15 6l-6 6 6 6"/>',
        x: '<path d="M6 6l12 12M18 6L6 18"/>',
        plus: '<path d="M12 5v14M5 12h14"/>',   // ★ (2026-12-07 17:57, 430차 펜닐 요청) [이 폴더 넣기]
        folders: '<path d="M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><path d="M3 11h18"/>',
        up: '<path d="M12 19V5M6 11l6-6 6 6"/>',
        exit: '<path d="M10 4H5a1 1 0 0 0-1 1v14a1 1 0 0 0 1 1h5M15 8l4 4-4 4M19 12H9"/>',
        refresh: '<path d="M20 11a8 8 0 1 0-2.3 5.7M20 4v7h-7"/>',
        edit: '<path d="M4 20h4L19 9l-4-4L4 16z"/>',
        trash: '<path d="M4 7h16M9 7V4h6v3M6 7l1 13h10l1-13"/>',
        chev: '<path d="M9 6l6 6-6 6"/>',
        music: '<path d="M9 18V5l11-2v13"/><circle cx="6.5" cy="18" r="2.5"/><circle cx="17.5" cy="16" r="2.5"/>',   // ★ (2026-12-06 17:10, 413차 펜닐 요청) 음악 라이브러리
        photo: '<rect x="3" y="4" width="18" height="16" rx="2"/><circle cx="9" cy="10" r="2"/><path d="M21 16l-5-5-9 9"/>',   // ★ (2026-12-07 09:23, 429차 펜닐 요청) 사진
        imgedit: '<path d="M12 20H5a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2v5"/><circle cx="9" cy="9.5" r="1.8"/><path d="M3 16.5l5-5 4.5 4.5"/><path d="M19.6 13.6a1.8 1.8 0 0 1 2.6 2.6L16.8 21.6 14 22.3l.7-2.8z"/>',   // ★ (2026-12-08 14:35, 473차 펜닐 요청) 그림 + 연필 = 앨범 그림 바꾸기 (★ 476차 재검토: 473차에 위 photo 줄의 429차 주석이 이 줄 끝으로 잘못 옮겨졌던 것을 되돌림)
        albums: '<rect x="3" y="3" width="8" height="8" rx="1.5"/><rect x="13" y="3" width="8" height="8" rx="1.5"/><rect x="3" y="13" width="8" height="8" rx="1.5"/><rect x="13" y="13" width="8" height="8" rx="1.5"/>'
    };
    const ico = (n, cls) => '<svg class="mx-i' + (cls ? ' ' + cls : '') + '" viewBox="0 0 24 24" aria-hidden="true">' + (ICON[n] || '') + '</svg>';
    const typeIcon = (t, label) => label ? ico('other') : ico(t === 'tv' ? 'tv' : (t === 'home' ? 'home_video' : (t === 'music' ? 'music' : (t === 'photo' ? 'photo' : 'movie'))));

    // ===== 서버 =====
    async function api(action, params, method, body) {
        const q = new URLSearchParams(Object.assign({ action }, /^media_(libs|home|items|item|play|refresh|search)$/.test(action) ? { section: SEC } : {}, params || {}));
        const go = () => fetch('api.php?' + q.toString(), {
            method: method || 'GET', credentials: 'same-origin',
            headers: Object.assign({ 'X-CSRF-Token': MX.csrf || '' }, body ? { 'Content-Type': 'application/json' } : {}),
            body: body ? JSON.stringify(body) : undefined
        }).then(async (r) => {
            if (r.status === 401) { location.href = 'index.php'; throw new Error('login'); }
            let j = null;
            try { j = await r.json(); } catch (e) { j = { success: false, error: T('mx_load_fail') }; }
            return j || { success: false, error: T('mx_load_fail') };
        });
        let res;
        // ★ (2026-12-06 18:41, 417차 재검토) 연결이 끊기면(fetch 실패) 예외가 화면 코드까지 올라가 홈·라이브러리가 도는 표시만 남았음(재현: 미디어·음악 홈 오프라인)
        //   → 실패 응답으로 돌려 각 화면의 '불러오지 못했습니다 · 다시 시도'가 나오게. 로그인 만료(401 → 로그인 화면으로 이동)는 종전 그대로
        try { res = await go(); } catch (e) { if (e && e.message === 'login') throw e; return { success: false, error: T('mx_load_fail') }; }
        if (res && res.csrf_error) {   // 다른 탭에서 로그인을 새로 해 토큰이 바뀐 경우 — 새 토큰을 받아 한 번만 다시
            try {
                const t = await fetch('api.php?action=csrf_token', { credentials: 'same-origin' }).then((r) => r.json());
                if (t && t.csrf_token) { MX.csrf = t.csrf_token; res = await go(); }
            } catch (e) {}
        }
        return res;
    }
    const thumbUrl = (sid, path, size) => 'api.php?action=thumbnail&storage_id=' + encodeURIComponent(sid) + '&path=' + encodeURIComponent(b64(path)) + '&size=' + (size || 400) + '&enc=b64&tv=4';
    const fileUrl = (sid, path, inline) => 'api.php?action=download&storage_id=' + encodeURIComponent(sid) + '&path=' + encodeURIComponent(path) + (inline ? '&inline=1' : '');
    // ★ (2026-12-06 13:06, 403차 펜닐 요청) [재생]은 미디어 화면 안의 재생 화면(#/play/라이브러리/열쇠/파일)으로 — 종전 웹하드 플레이어 주소는 재생 화면의 [웹하드에서 열기]로만
    const playHref = (libId, key, path) => '#/play/' + encodeURIComponent(libId) + '/' + encodeURIComponent(key) + '/' + encodeURIComponent(path);
    const webhardPlayHref = (sid, path) => 'index.php#storage=' + encodeURIComponent(sid) + '&path=' + encodeURIComponent(parentOf(path)) + '&play=' + encodeURIComponent(baseName(path));
    const folderHref = (sid, dir) => 'index.php#storage=' + encodeURIComponent(sid) + '&path=' + encodeURIComponent(dir);

    // 그림: 다 받으면 자리표시 글자를 감추고, 실패하면 그림을 뺌(자리표시가 남음) — img 의 load·error 는 거품이 없어 잡기 단계에서
    document.addEventListener('load', (e) => { const t = e.target; if (t && t.tagName === 'IMG' && t.dataset.mx) { const p = t.closest('.mx-poster'); if (p) p.classList.add('has-img'); } }, true);
    document.addEventListener('error', (e) => {
        const t = e.target;
        if (!t || t.tagName !== 'IMG' || !t.dataset.mx) return;
        if (t.dataset.alt) { const a = t.dataset.alt; t.dataset.alt = ''; t.src = a; return; }   // 포스터가 없거나 깨지면 동영상 한 장면으로 한 번 더
        t.remove();
    }, true);

    let toastTimer = 0;
    // ★ (2026-12-08 13:28, 466차 펜닐 요청) 웹하드 알림과 같게 — 성공 초록·오류 빨강·안내 청록, 아래에서 올라오는 둥근 알림(3초).
    //   종전엔 성공·안내 모두 진한 남색 사각형이 그냥 나타났다 사라져 '저장됨'이 바뀐 느낌이 안 났음(펜닐). err: true = 오류, 'info' = 안내
    function toast(msg, err) {
        const el = $('#mx-toast');
        clearTimeout(toastTimer);
        el.className = 'mx-toast';
        el.textContent = msg;
        el.hidden = false;
        void el.offsetWidth;   // 다시 올라오게(연달아 띄울 때도)
        el.className = 'mx-toast show ' + (err === 'info' ? 'info' : (err ? 'err' : 'ok'));
        toastTimer = setTimeout(() => {
            el.classList.remove('show');
            toastTimer = setTimeout(() => { el.hidden = true; }, 320);
        }, 3000);
    }

    // ===== 상태 =====
    const S = { libs: [], isAdmin: false, counts: {}, libData: {}, route: null, renderSeq: 0, scroll: {} };

    function libById(id) { return S.libs.find((l) => String(l.id) === String(id)) || null; }

    async function loadLibs() {
        const r = await api('media_libs');
        if (!r || !r.success) throw new Error((r && r.error) || T('mx_load_fail'));
        S.libs = r.libs || [];
        S.isAdmin = !!r.is_admin;
        S.adminData = r;
        renderChrome();
        bgResume();   // ★ (2026-12-09 02:02, 499차 펜닐 요청 '파일이 수만 개 — 개선 필요' · 펜닐 결정: 창 닫아도 서버가 끝까지 · TMDB 4편 동시 · MetaTube 한 편씩+1초)
    }

    // ===== 틀: 왼쪽 메뉴·아래 탭 =====
    function renderChrome() {
        const r = S.route || { name: 'home' };
        const activeLib = r.name === 'lib' ? String(r.id) : ((r.name === 'item' || r.name === 'play' || r.name === 'album' || r.name === 'artist' || r.name === 'palbum' || r.name === 'photo') ? String(r.lib) : (r.name === 'albums' && r.id ? String(r.id) : ''));   // ★ (2026-12-07 09:23, 429차 펜닐 요청) 사진 앨범·사진 보기
        const PH = SEC === 'photo';   // ★ (2026-12-07 09:23, 429차 펜닐 요청) 사진 화면 — 홈 = 모든 사진(타임라인), 그 아래 '앨범'(폴더별)
        const phAlbums = PH && (r.name === 'albums' || r.name === 'palbum');   // 앨범 하나를 볼 때도 '앨범' 메뉴에 표시   // ★ (2026-12-06 17:10, 413차 펜닐 요청) 음악 앨범·아티스트
        let h = '<a href="#/" class="' + (r.name === 'home' ? 'on' : '') + '" title="' + esc(T('mx_home')) + '">' + ico(PH ? 'photo' : 'home') + '<span class="mx-t">' + esc(T('mx_home')) + '</span></a>';
        if (PH) h += '<a href="#/albums" class="' + (phAlbums && !(r.name === 'albums' && r.id) ? 'on' : '') + '" title="' + esc(T('ph_albums')) + '">' + ico('albums') + '<span class="mx-t">' + esc(T('ph_albums')) + '</span></a>';
        if (S.libs.length) h += '<div class="mx-nav-label">' + esc(T('mx_libraries')) + '</div>';
        S.libs.forEach((l) => {
            const n = S.counts[l.id];
            h += '<a href="#/lib/' + l.id + '" class="' + (activeLib === String(l.id) && !(PH && r.name === 'palbum') ? 'on' : '') + '" title="' + esc(l.name) + '">' + typeIcon(l.type, l.label)
                + '<span class="mx-t">' + esc(l.name) + '</span>' + (n !== undefined ? '<span class="mx-n">' + n + '</span>' : '') + '</a>';
        });
        $('#mx-nav').innerHTML = h;
        const mb = $('#mx-btn-manage');
        mb.hidden = !S.isAdmin;
        mb.innerHTML = ico('gear') + '<span class="mx-t">' + esc(T('mx_manage')) + '</span>';
        mb.title = T('mx_manage');
        const wh = $('#mx-to-webhard');
        wh.innerHTML = ico('exit') + '<span class="mx-t">' + esc(T('mx_to_webhard')) + '</span>';
        wh.title = T('mx_to_webhard');
        // 휴대폰 아래 탭: 홈 + 라이브러리(3개까지) + 웹하드
        let t = '<a href="#/" class="' + (r.name === 'home' ? 'on' : '') + '">' + ico(PH ? 'photo' : 'home') + '<span>' + esc(T('mx_home')) + '</span></a>';
        if (PH) t += '<a href="#/albums" class="' + (r.name === 'albums' || r.name === 'palbum' ? 'on' : '') + '">' + ico('albums') + '<span>' + esc(T('ph_albums')) + '</span></a>';   // ★ (2026-12-07 09:23, 429차 펜닐 요청) 휴대폰: 사진·앨범·웹하드
        (PH ? [] : S.libs.slice(0, 3)).forEach((l) => { t += '<a href="#/lib/' + l.id + '" class="' + (activeLib === String(l.id) ? 'on' : '') + '">' + typeIcon(l.type, l.label) + '<span>' + esc(l.name) + '</span></a>'; });
        t += '<a href="index.php">' + ico('exit') + '<span>' + esc(T('mx_to_webhard')) + '</span></a>';
        $('#mx-tabs').innerHTML = t;
    }

    // ===== 카드 =====
    // ★ (2026-12-08 01:01, 454차 펜닐 요청) TMDB 그림 주소 — 서버가 확인한 '/이름.jpg' 모양만(다른 모양이면 빈 값)
    function tmdbImg(p, size) { return /^\/[A-Za-z0-9_-]{1,80}\.(jpg|jpeg|png)$/.test(String(p || '')) ? 'https://image.tmdb.org/t/p/' + size + p : ''; }
    function posterHtml(sid, it, opts) {
        opts = opts || {};
        const wide = !!opts.wide;
        const title = it.title || baseName(it.path || '');
        let src = '';
        let alt = '';
        if (opts.img) src = opts.img;
        else if (it.poster && !wide) src = thumbUrl(sid, it.poster, 400);
        else if (it.tposter && !wide) src = tmdbImg(it.tposter, 'w342');   // ★ (2026-12-08 01:01, 454차) 내 포스터가 없으면 받아 둔 TMDB 포스터
        else if (it.mposter && !wide) src = it.mposter;   // ★ (2026-12-08 12:41, 464차 펜닐 요청) MetaTube 포스터(FileStation 이 대신 받아 보냄)
        if (it.cframe || (!it.is_series && it.path)) {   // ★ (2026-12-09 00:41, 491차 펜닐 요청 '재생중에 원하는 위치를 썸네일로') 관리자가 정한 장면이 있으면 자동 장면 대신(내 포스터·TMDB·MetaTube 포스터 다음)
            const frame = it.cframe || thumbUrl(sid, it.path, 400);
            if (!src) src = frame; else if (!opts.noFrame) alt = frame;
        }
        const pct = opts.pct ? Math.max(2, Math.min(100, opts.pct)) : 0;
        return '<span class="mx-poster' + (wide ? ' wide' : '') + '" style="background:hsl(' + hue(title) + ' 30% 24%)">'
            + (src ? '<img data-mx="1" loading="lazy" decoding="async" alt="" src="' + esc(src) + '"' + (alt ? ' data-alt="' + esc(alt) + '"' : '') + '>' : '')
            + '<span class="mx-ph">' + esc(title) + '</span>'
            + (opts.badge ? '<span class="mx-badge">' + esc(opts.badge) + '</span>' : '')
            + (pct ? '<span class="mx-bar"><span style="width:' + pct + '%"></span></span>' : '')
            + '</span>';
    }
    function subLine(it, type) {
        if (it.is_series) return [it.year || '', T('mx_episodes', { n: it.episodes || 0 })].filter(Boolean).join(' · ');
        if (type === 'home') return fmtDate(it.mtime);
        return String(it.year || '');
    }
    function cardHtml(lib, sid, it, opts) {
        opts = opts || {};
        const type = lib.type || lib.lib_type;
        return '<a class="mx-card" href="#/item/' + lib.id + '/' + encodeURIComponent(it.key) + '" data-key="' + esc(it.key) + '">'
            + posterHtml(sid, it, { wide: type === 'home', badge: opts.badge })
            + '<span class="mx-ct" title="' + esc(it.title) + '">' + esc(it.title) + '</span>'
            + '<span class="mx-cs">' + esc(subLine(it, type)) + '</span></a>';
    }

    // ===== 홈 =====
    // ★ (2026-12-07 17:57, 430차 펜닐 요청) 미디어 홈 맨 위 큰 배경 — 배경 그림(fanart)이 있는 작품을 먼저, 없으면 포스터가 있는 작품. 그림이 하나도 없으면 그리지 않음(단색 큰 상자는 보기 싫음)
    function heroHtml(libs) {
        const withFan = [], withPoster = [];
        libs.forEach((l) => {
            if (l.type === 'home' || l.type === 'music' || l.type === 'photo') return;
            const seen = {};
            (l.recent || []).concat(l.random || []).forEach((it) => {
                if (!it || seen[it.key]) return;
                seen[it.key] = 1;
                // ★ (2026-12-09 01:25, 498차 펜닐 제보 '홈에서 이어보기/골라보기/새로추가 등등 갱신이 안되네') 큰 배경도 받은 그림(TMDB 배경·MetaTube 표지 / 포스터)이 있는 작품까지 — 종전엔 내 그림 파일이 있는 작품만
                if (it.fanart || tmdbImg(it.tbackdrop, 'w1280') || it.mbackdrop) withFan.push([l, it]); else if (it.poster || tmdbImg(it.tposter, 'w342') || it.mposter) withPoster.push([l, it]);
            });
        });
        const pool = withFan.length ? withFan : withPoster;
        if (!pool.length) return '';
        const [l, it] = pool[Math.floor(Math.random() * pool.length)];
        const fan = it.fanart ? fileUrl(l.storage_id, it.fanart, true) : (tmdbImg(it.tbackdrop, 'w1280') || it.mbackdrop || '');
        const pst = it.poster ? thumbUrl(l.storage_id, it.poster, 400) : (tmdbImg(it.tposter, 'w342') || it.mposter || '');
        const bg = fan || (it.poster ? fileUrl(l.storage_id, it.poster, true) : pst);
        const meta = [it.year || '', (it.genres || []).slice(0, 3).join(', '), it.is_series ? T('mx_seasons', { n: it.seasons || 1 }) : (it.runtime ? T('mx_minutes', { n: it.runtime }) : ''), it.rating ? '★ ' + it.rating : ''].filter(Boolean).join(' · ');
        const detail = '#/item/' + l.id + '/' + encodeURIComponent(it.key);
        return '<section class="mx-hero' + (fan ? '' : ' poster') + '"><div class="mx-hero-bg" style="background-image:url(&quot;' + esc(bg) + '&quot;)"></div>'
            + (fan ? '' : '<img class="mx-hero-poster" alt="" src="' + esc(pst) + '">')
            + '<div class="mx-hero-in"><span class="mx-hero-lib">' + esc(l.name) + '</span><h2>' + esc(it.title) + '</h2>' + (meta ? '<p>' + esc(meta) + '</p>' : '')
            + '<div class="mx-hero-btns">' + (it.is_series ? '' : '<a class="mx-btn primary" href="' + esc(playHref(l.id, it.key, it.path)) + '">' + ico('play') + esc(T('mx_play')) + '</a>')
            + '<a class="mx-btn" href="' + esc(detail) + '">' + esc(T('mx_hero_more')) + '</a></div></div></section>';
    }

    async function viewHome(seq, quiet) {
        if (!quiet) main.innerHTML = '<div class="mx-loading"><div class="mx-spin"></div></div>';
        const r = await api('media_home');
        if (seq !== S.renderSeq) return;
        if (!r || !r.success) { if (!quiet) showError(r && r.error); return; }
        (r.libs || []).forEach((l) => { S.counts[l.id] = l.count; });
        renderChrome();
        // ★ (2026-12-06 21:32, 420차 펜닐 요청) 서버가 옛 캐시(30분 넘음)·빈 목록(처음 읽기 전)으로 바로 준 라이브러리는 뒤에서 다시 읽고, 바뀌면 이 화면을 조용히 다시 그림
        const scanning = new Set((r.scanning || []).map(String));
        (r.stale || []).forEach((id) => bgRefresh(id));
        if (!(r.libs || []).length) {
            const mu = SEC === 'music';   // ★ (2026-12-06 17:52, 414차 펜닐 요청)
            main.innerHTML = '<div class="mx-msg">' + ico(mu ? 'music' : 'movie') + '<b>' + esc(T('mx_empty_title')) + '</b><span>' + esc(T((mu ? 'mu' : 'mx') + (S.isAdmin ? '_empty_admin' : '_empty_user'))) + '</span>'
                + (S.isAdmin ? '<button type="button" class="mx-btn primary" data-act="manage">' + ico('gear') + esc(T('mx_manage')) + '</button>' : '') + '</div>';
            return;
        }
        let h = '<div class="mx-top"><h1>' + esc(T('mx_home')) + '</h1></div>';
        if (SEC === 'video') h += heroHtml(r.libs || []);   // ★ (2026-12-07 17:57, 430차 펜닐 요청) 큰 배경(그림이 있는 작품 하나)
        const cont = r.continue || [];
        if (cont.length) {
            h += '<section class="mx-row"><div class="mx-row-head"><h2>' + esc(T('mx_continue')) + '</h2></div><div class="mx-strip wide">';
            cont.forEach((c) => {
                const pct = c.dur > 0 ? (c.pos / c.dur) * 100 : 0;
                const left = Math.max(1, Math.round((c.dur - c.pos) / 60));
                // ★ (2026-12-09 01:25, 498차 펜닐 제보 '홈에서 이어보기/골라보기/새로추가 등등 갱신이 안되네')
                //   이어 보기(가로 그림)도 받은 정보로 — 내 회차 그림·배경 파일 → TMDB 배경 → MetaTube 표지 → 정한 장면 → 자동 장면(안 열리면 장면으로). 종전엔 인터넷 그림·정한 장면을 안 씀
                const img = c.thumb ? thumbUrl(c.storage_id, c.thumb, 400) : (c.fanart ? thumbUrl(c.storage_id, c.fanart, 400) : (tmdbImg(c.tbackdrop, 'w780') || c.mbackdrop || ''));
                const name = c.ep_title ? (c.title + ' · ' + (c.season ? 'S' + c.season + ' ' : '') + (c.episode ? 'E' + c.episode : c.ep_title)) : c.title;
                h += '<a class="mx-card" href="' + esc(playHref(c.lib, c.key, c.path)) + '">'
                    + posterHtml(c.storage_id, { title: c.title, path: c.path, cframe: c.cframe }, { wide: true, pct, img: img || '', noFrame: false })
                    + '<span class="mx-ct" title="' + esc(name) + '">' + esc(name) + '</span><span class="mx-cs">' + esc(T('mx_minutes', { n: left })) + '</span></a>';
            });
            h += '</div></section>';
        }
        // ★ (2026-12-07 17:57, 430차 펜닐 요청) 홈 다시 짜기 — 종전: '새로 추가'(모든 라이브러리 섞음) + 라이브러리마다 '새로 추가' 줄(같은 작품이 두 줄에 반복).
        //   이제: 종류(영화·TV·홈 비디오·기타 이름·음악)마다 한 줄(같은 종류 라이브러리는 합침) + '골라 보기'·'오늘의 앨범'(무작위). 음악은 맨 위에 '최근 들은 앨범'
        const libs = r.libs || [];
        const MU = SEC === 'music' && window.MXMusic;
        const cardOf = (l, it) => (l.type === 'music' && window.MXMusic) ? MXMusic.albumCard(l, l.storage_id, it) : cardHtml(l, l.storage_id, it);
        if (MU) h += MXMusic.recentRow(r.libs || []);   // ★ (2026-12-08 13:54, 469차) 홈이 받은 최신 앨범 그림으로
        const groups = [];
        const gmap = {};
        libs.forEach((l) => {
            const k = l.type + '|' + (l.label || '');
            if (!gmap[k]) { gmap[k] = { libs: [], scanning: [] }; groups.push(gmap[k]); }
            if (!l.count && scanning.has(String(l.id))) gmap[k].scanning.push(l);
            else if (l.count) gmap[k].libs.push(l);
        });
        groups.forEach((g) => {
            g.scanning.forEach((l) => { h += '<section class="mx-row"><div class="mx-row-head"><h2>' + esc(l.name) + '</h2></div><div class="mx-scanning"><span class="mx-spin sm"></span>' + esc(T('mx_scanning')) + ' <span data-scan-n="' + esc(String(l.id)) + '"></span></div></section>'; });   // ★ (2026-12-07 22:41, 433차 펜닐 제보) 확인한 파일 수   // ★ (2026-12-06 21:32, 420차 펜닐 요청)
            if (!g.libs.length) return;
            const one = g.libs.length === 1 ? g.libs[0] : null;
            const l0 = g.libs[0];
            const name = one ? one.name : (l0.label || T('mx_type_' + l0.type));
            const all = [];
            g.libs.forEach((l) => (l.recent || []).forEach((it) => all.push([l, it])));
            all.sort((a, b) => (b[1].mtime || 0) - (a[1].mtime || 0));
            h += '<section class="mx-row"><div class="mx-row-head"><h2>' + esc(name + ' · ' + T('mx_recent')) + '</h2>'
                + (one ? '<a href="#/lib/' + one.id + '">' + esc(T('mx_see_all')) + ' (' + one.count + ')</a>' : '<span class="mx-row-libs">' + g.libs.map((l) => '<a href="#/lib/' + l.id + '">' + esc(l.name) + ' (' + l.count + ')</a>').join('') + '</span>')
                + '</div><div class="mx-strip' + (l0.type === 'home' ? ' wide' : '') + '">';
            all.slice(0, 16).forEach(([l, it]) => { h += cardOf(l, it); });
            h += '</div></section>';
        });
        // 무작위 — 홈 비디오(가로 그림)는 빼고
        const pick = [];
        libs.forEach((l) => { if (l.type !== 'home') (l.random || []).forEach((it) => pick.push([l, it])); });
        for (let i = pick.length - 1; i > 0; i--) { const k = Math.floor(Math.random() * (i + 1)); const t = pick[i]; pick[i] = pick[k]; pick[k] = t; }
        if (pick.length >= 4) {
            h += '<section class="mx-row"><div class="mx-row-head"><h2>' + esc(T(MU ? 'mu_today' : 'mx_pick')) + '</h2></div><div class="mx-strip">';
            pick.slice(0, 16).forEach(([l, it]) => { h += cardOf(l, it); });
            h += '</div></section>';
        }
        main.innerHTML = h;
        if (SEC === 'video') homeFill(libs);   // ★ (2026-12-09 01:25, 498차 펜닐 제보 '홈에서 이어보기/골라보기/새로추가 등등 갱신이 안되네') 홈에 있는 동안에도 인터넷 정보를 받고, 받은 것이 있으면 다 끝난 뒤 한 번 조용히 다시 그림
        if (quiet && S.keepY != null) { window.scrollTo(0, S.keepY); }   // ★ (2026-12-06 21:32, 420차 펜닐 요청) 조용히 다시 그릴 때 보던 자리
        S.keepY = null;
    }

    // ★ (2026-12-06 21:32, 420차 펜닐 요청) 낡은 라이브러리를 뒤에서 다시 읽기(media_refresh) — 음악 태그가 남았으면 이어서(한 번에 15초까지, 최대 40번).
    //   바뀌었고 아직 그 화면(홈·그 라이브러리)에 있으면 조용히 다시 그림. 같은 라이브러리는 한 번에 하나만
    const refreshing = new Set();
    async function bgRefresh(id) {
        id = String(id);
        if (refreshing.has(id)) return;
        refreshing.add(id);
        try {
            // ★ (2026-12-07 22:41, 433차 펜닐 제보) 큰 라이브러리 첫 읽기가 '읽는 중'에서 멈춤 — 종전엔 40번(실서버 약 13분)만 이어 읽고 멈춰 새로고침 전까지 그대로였음(재현: 6만 개 중 3,870개에서 멈춤).
            //   이제 읽은 파일 수·남은 태그 수가 바뀌는 동안은 계속, 같은 값이 5번 이어지면 멈춤. 읽는 동안 '파일 N개 확인함'을 보여 줌
            let lastKey = '', same = 0;
            for (;;) {
                const r = await api('media_refresh', { lib: id });
                if (!r || !r.success) break;
                if (r.walking) document.querySelectorAll('[data-scan-n="' + id + '"]').forEach((el) => { el.textContent = T('mx_scan_n', { n: Number(r.visited || 0).toLocaleString() }); });
                const key = (r.visited || 0) + '|' + (r.pending || 0);
                if (key === lastKey) { if (++same >= 5) break; } else { same = 0; lastKey = key; }
                if (r.changed) {
                    delete S.libData[id];
                    const rt = S.route || { name: 'home' };
                    const here = rt.name === 'home' || String(rt.id || rt.lib || '') === id;
                    if (SEC === 'photo' && window.MXPhoto) { if (modal.hidden) MXPhoto.refreshed(id); }   // ★ (2026-12-07 09:23, 429차 펜닐 요청) 사진 화면은 그쪽이 보던 자리 그대로 다시 그림
                    else if (here && modal.hidden && !(document.activeElement && /^(INPUT|TEXTAREA|SELECT)$/.test(document.activeElement.tagName))) {
                        if (rt.name === 'home') { S.keepY = window.scrollY; viewHome(++S.renderSeq, true); }
                        else if (rt.name === 'lib') route();   // 라이브러리 화면은 보던 자리·찾기 글을 기억해 다시 그림(앨범·상세·재생 화면은 그대로 — 다음에 열 때 새 목록)
                    }
                }
                if (!r.pending) break;
            }
        } catch (e) {}
        refreshing.delete(id);
    }

    // ★ (2026-12-09 00:10, 488차 펜닐 요청 '미리 불러오게') 라이브러리 화면이 열려 있는 동안 아직 인터넷 정보(TMDB·MetaTube)가 없는 항목을 뒤에서 조금씩 받음(한 번에 8초까지 — 서버 media_net_fill).
    //   새로 받은 것이 있으면 목록을 조용히 다시 그림(보던 자리·찾기 글 그대로 — bgRefresh 와 같은 길). 다른 화면으로 가면 멈춤, 같은 라이브러리는 한 번에 하나만
    const filling = new Set();
    // ★ (2026-12-09 01:07, 494차 펜닐 요청 'TMDB·MetaTube 정보가 자동으로 갱신되고 있는지 어디에 표시')
    //   라이브러리 화면 머리(개수 옆)에 작게 — 받는 중이면 '○○ 정보 받는 중 · 남은 N편'(움직이는 점), 다 받았으면 흐리게 '○○ 정보 최신'.
    //   인터넷 정보를 받을 수 없는 라이브러리(끔·키·주소 없음)는 안 보임. 상태는 라이브러리마다 기억 — 목록을 다시 그려도 그대로
    const fillSt = {};
    function paintFill(id) {
        const el = document.getElementById('mx-netst');
        if (!el || el.dataset.lib !== id) return;
        const s = fillSt[id];
        el.hidden = !s;
        if (!s) return;
        const src = T('mx_fill_src_' + (s.src === 'mt' || s.src === 'both' ? s.src : 'tmdb'));
        el.className = 'mx-netst' + (s.run ? ' run' : '');
        el.textContent = s.run ? (s.n ? T('mx_fill_run', { s: src, n: Number(s.n).toLocaleString() }) : T('mx_fill_run0', { s: s.src ? src : T('mx_fill_src_net') })) : T('mx_fill_ok', { s: src });
    }
    // ★ (2026-12-09 01:25, 498차 펜닐 제보 '홈에서 이어보기/골라보기/새로추가 등등 갱신이 안되네')
    //   종전엔 라이브러리 화면에서만 받아서, 홈만 보면 이어 보기·새로 추가·골라 보기가 옛 모습. 홈의 영화·TV·홈 비디오 라이브러리를 하나씩(한 번에 8초씩) 받고,
    //   새로 받은 것이 있으면 모두 끝난 뒤 한 번만 다시 그림(받을 때마다 그리면 '골라 보기'가 자꾸 바뀜). 다른 화면으로 가면 멈춤. 같은 홈 그리기에서 한 번만
    let homeFilling = false;
    async function homeFill(libs) {
        if (homeFilling) return;
        homeFilling = true;
        const atHome = () => { const rt = S.route || { name: 'home' }; return rt.name === 'home'; };
        let got = 0;
        try {
            for (const l of libs) {
                if (!['movie', 'tv', 'home'].includes(l.type) || !l.count) continue;
                const id = String(l.id);
                for (let n = 0; n < 200 && atHome(); n++) {
                    const r = await api('media_net_fill', { lib: id }, 'POST', {});
                    if (r && r.bg) { got = 0; break; }   // ★ (2026-12-09 02:02, 499차 펜닐 요청 '파일이 수만 개 — 개선 필요' · 펜닐 결정: 창 닫아도 서버가 끝까지) 서버가 받는 중 — 홈은 받지 않음
                    if (!r || !r.success || r.busy || !r.on) break;
                    if (r.on) fillSt[id] = { run: !!(r.left && r.done), n: r.left || 0, src: r.src };
                    got += r.got || 0;
                    if (r.got > 0) delete S.libData[id];   // 그 라이브러리에 들어가면 새로 받게
                    if (!r.left || !r.done) break;
                    await new Promise((ok) => setTimeout(ok, 400));
                }
                if (!atHome()) break;
            }
        } catch (e) {}
        homeFilling = false;
        if (got > 0 && atHome() && modal.hidden && !(document.activeElement && /^(INPUT|TEXTAREA|SELECT)$/.test(document.activeElement.tagName))) {
            S.keepY = window.scrollY; viewHome(++S.renderSeq, true);
        }
    }
    async function netFill(id) {
        if (filling.has(id)) return;
        filling.add(id);
        const here = () => { const rt = S.route || {}; return rt.name === 'lib' && String(rt.id || rt.lib || '') === id; };
        try {
            let drawnLeft = -1, drawnAt = 0;
            for (let n = 0; n < 3000 && here(); n++) {
                // 첫 응답이 0.6초 넘게 걸리면(받을 것이 있음) 그동안 '받는 중'을 미리 보임 — 받을 것이 없으면 금방 와서 깜빡이지 않음
                const tm = setTimeout(() => { if (!fillSt[id] || !fillSt[id].run) { fillSt[id] = { run: true, n: 0, src: (fillSt[id] || {}).src || '', tmp: true }; paintFill(id); } }, 600);
                const r = await api('media_net_fill', { lib: id }, 'POST', {});
                clearTimeout(tm);
                if (r && r.success && r.busy && n < 20) { await new Promise((ok) => setTimeout(ok, 1500)); continue; }   // ★ (2026-12-09 01:25, 498차) 홈(또는 다른 창)이 이 라이브러리를 받는 중이면 잠깐 기다렸다 이어서 — 종전엔 그냥 멈춤
                if (!r || !r.success || r.busy) { if (fillSt[id] && fillSt[id].tmp) { delete fillSt[id]; paintFill(id); } break; }
                if (r.bg && r.on) {   // ★ (2026-12-09 02:02, 499차 펜닐 요청 '파일이 수만 개 — 개선 필요' · 펜닐 결정: 창 닫아도 서버가 끝까지)
                    //   서버의 전체 받기가 돌고 있음 — 겹쳐 받지 않고 5초마다 남은 수만 보며, 줄었으면 10초에 한 번 목록을 다시 그림
                    fillSt[id] = { run: !!r.left, n: r.left || 0, src: r.src };
                    paintFill(id);
                    if (drawnLeft < 0) drawnLeft = r.left;
                    else if (r.left < drawnLeft && Date.now() - drawnAt > 10000) {
                        drawnLeft = r.left; drawnAt = Date.now();
                        try { await getLibData(id, true); } catch (e) { break; }
                        if (here() && modal.hidden && !(document.activeElement && /^(INPUT|TEXTAREA|SELECT)$/.test(document.activeElement.tagName))) route();
                    }
                    if (!r.left) break;
                    await new Promise((ok) => setTimeout(ok, 5000));
                    continue;
                }
                if (n >= 500) break;   // 화면이 받을 때는 종전처럼 500번까지
                if (!r.on) delete fillSt[id];   // ★ (2026-12-09 01:07, 494차 펜닐 요청 'TMDB·MetaTube 정보가 자동으로 갱신되고 있는지 어디에 표시')
                else fillSt[id] = { run: !!(r.left && r.done), n: r.left || 0, src: r.src };
                paintFill(id);
                if (r.got > 0) {
                    // 새 목록을 먼저 받아 둔 뒤 다시 그림 — 종전처럼 지우고 다시 받으면 받는 동안 '읽는 중'으로 비고 맨 위로 감(재현: 300편 끝까지 내린 채 빈 화면)
                    try { await getLibData(id, true); } catch (e) { break; }
                    if (here() && modal.hidden && !(document.activeElement && /^(INPUT|TEXTAREA|SELECT)$/.test(document.activeElement.tagName))) route();
                }
                if (!r.left || !r.done) break;
                await new Promise((ok) => setTimeout(ok, 400));
            }
        } catch (e) {}
        filling.delete(id);
    }

    // ===== 라이브러리 =====
    const KO_INI = ['ㄱ', 'ㄲ', 'ㄴ', 'ㄷ', 'ㄸ', 'ㄹ', 'ㅁ', 'ㅂ', 'ㅃ', 'ㅅ', 'ㅆ', 'ㅇ', 'ㅈ', 'ㅉ', 'ㅊ', 'ㅋ', 'ㅌ', 'ㅍ', 'ㅎ'];
    const KO_BASE = { 'ㄲ': 'ㄱ', 'ㄸ': 'ㄷ', 'ㅃ': 'ㅂ', 'ㅆ': 'ㅅ', 'ㅉ': 'ㅈ' };
    const AZ_KEYS = ['#', 'ㄱ', 'ㄴ', 'ㄷ', 'ㄹ', 'ㅁ', 'ㅂ', 'ㅅ', 'ㅇ', 'ㅈ', 'ㅊ', 'ㅋ', 'ㅌ', 'ㅍ', 'ㅎ'].concat('ABCDEFGHIJKLMNOPQRSTUVWXYZ'.split(''));
    function initialOf(title) {
        const s = String(title || '').trim().replace(/^(the|a|an)\s+/i, '');
        if (!s) return '#';
        const c = s.charCodeAt(0);
        if (c >= 0xAC00 && c <= 0xD7A3) { const i = KO_INI[Math.floor((c - 0xAC00) / 588)]; return KO_BASE[i] || i; }
        if (c >= 0x3131 && c <= 0x314E) return KO_BASE[s[0]] || s[0];
        const u = s[0].toUpperCase();
        return (u >= 'A' && u <= 'Z') ? u : '#';
    }
    const sortTitle = (it) => String(it.title || '').replace(/^(the|a|an)\s+/i, '');
    function sortItems(items, sort) {
        const a = items.slice();
        if (sort === 'added') a.sort((x, y) => (y.mtime || 0) - (x.mtime || 0) || cmpText(sortTitle(x), sortTitle(y)));
        else if (sort === 'year') a.sort((x, y) => (y.year || 0) - (x.year || 0) || cmpText(sortTitle(x), sortTitle(y)));
        else if (sort === 'size') a.sort((x, y) => (y.size || 0) - (x.size || 0));
        else a.sort((x, y) => cmpText(sortTitle(x), sortTitle(y)) || (x.year || 0) - (y.year || 0));
        return a;
    }

    async function getLibData(id, force) {
        const c = S.libData[id];
        if (c && !force && Date.now() - c.at < 60000) return c;
        let r = await api('media_items', { lib: id });
        // ★ (2026-12-06 21:32, 420차 펜닐 요청) 처음 읽기 전(캐시 없음)이면 여기서 기다려 읽고 다시 받음(종전과 같은 기다림), 낡았으면 받은 것을 바로 쓰고 뒤에서 다시 읽음
        let rfPending = false;
        if (r && r.success && r.scanning) { const rf = await api('media_refresh', { lib: id }); rfPending = !!(rf && rf.pending); r = await api('media_items', { lib: id }); }
        if (rfPending) setTimeout(() => bgRefresh(id), 0);   // ★ (2026-12-06 22:54, 423차 재검토) 음악 태그가 남았으면 뒤에서 이어 읽기 — 종전엔 한 번만 읽고 멈춰, 다시 들어올 때까지 태그 대신 파일 이름(재현: 남은 태그 463)
        if (!r || !r.success) throw new Error((r && r.error) || T('mx_load_fail'));
        if (r.stale) setTimeout(() => bgRefresh(id), 0);
        const d = { at: Date.now(), lib: r.lib, storage_id: r.storage_id, items: r.items || [], scanned_at: r.scanned_at, truncated: r.truncated, scanning: !!r.scanning };   // ★ (2026-12-07 17:57, 430차 펜닐 요청) 아직 처음 읽는 중
        S.libData[id] = d;
        S.counts[id] = d.items.length;
        return d;
    }

    // ===== ★ (2026-12-07 17:57, 430차 펜닐 요청) 폴더 보기 — 탐색기처럼 원래 폴더를 따라 들어감(Plex·젤리핀에 적응이 어려웠던 점) =====
    //   items: 지금 걸러진 목록, locOf(it): 그 항목이 놓인 폴더(스토리지 안 경로), cardOf(it): 카드 HTML.
    //   맨 위는 공통 앞부분을 건너뛴 곳(폴더를 여러 개 연결했으면 그 폴더들이 첫 줄). 항목이 하나뿐인 폴더는 폴더를 거치지 않고 카드로 바로 보임
    function folderTree(items, locOf) {
        const root = { name: '', path: '', dirs: new Map(), items: [], count: 0 };
        items.forEach((it) => {
            const loc = String(locOf(it) || '');
            let n = root;
            n.count++;
            if (loc) loc.split('/').forEach((seg) => {
                let c = n.dirs.get(seg);
                if (!c) { c = { name: seg, path: n.path ? n.path + '/' + seg : seg, dirs: new Map(), items: [], count: 0 }; n.dirs.set(seg, c); }
                n = c;
                n.count++;
            });
            n.items.push(it);
        });
        let top = root;
        while (!top.items.length && top.dirs.size === 1) top = top.dirs.values().next().value;
        return top;
    }
    //   ★ (2026-12-07 22:19, 431차 펜닐 제보) leaf(음악): locOf 가 항목 자신의 폴더 — 하위 폴더가 없는 폴더(앨범 폴더)만 카드로, 나머지 폴더는 앨범이 하나여도 모두 폴더로
    //     (종전 규칙은 앨범 하나뿐인 가수 폴더·OST 폴더가 폴더 없이 카드로 섞여 '하위 폴더가 몇 개만 나옴' — 재현: 가요 안 가수 폴더 4개 중 1개만 폴더)
    //   ★ (2026-12-07 22:51, 434차 펜닐 제보) leaf 일 때 하위 폴더 없는 폴더도 폴더 이름 타일로 — 431차엔 표지 카드(태그 앨범 이름)로 그려 '태연' 폴더가 'Purpose' 카드로 보여 폴더가 빠진 듯했음(재현: 가요 폴더 6개 중 타일 4개).
    //     hrefOf(항목): 앨범 하나뿐인 그런 폴더는 타일을 누르면 그 앨범이 바로 열림(클릭이 늘지 않게)
    // ★ (2026-12-08 15:46, 479차 펜닐 요청) 라이브러리 목록 — 스크롤해서 '더보기' 가까이(1600px 앞) 오면 저절로 다음 묶음을 붙임(사진 화면과 같은 방식, 목록은 이미 받아 둔 것이라 서버에 다시 안 물음)
    //   '더보기' 버튼은 그대로 둠(IntersectionObserver 가 없는 옛 브라우저용). render 마다 불러 — 처음엔 지켜보기 시작, 그 뒤엔 지금 가까우면 바로 채움(탭·정렬을 바꿔 다시 그릴 때)
    function autoMore(appendMore) {
        const wrap = document.getElementById('mx-more-wrap');
        if (!wrap || !('IntersectionObserver' in window)) return;
        if (wrap._kick) { wrap._kick(); return; }
        let busy = false;
        const fill = () => {
            busy = false;
            if (!wrap.isConnected) { io.disconnect(); return; }
            const b = document.getElementById('mx-more');
            if (!b || b.hidden || !wrap.contains(b)) return;
            if (wrap.getBoundingClientRect().top > window.innerHeight + 1600) return;
            appendMore();
            busy = true; requestAnimationFrame(fill);   // 붙인 뒤에도 아직 가까우면(큰 화면) 한 번 더
        };
        const io = new IntersectionObserver((es) => { if (!wrap.isConnected) { io.disconnect(); return; } if (!busy && es.some((e) => e.isIntersecting)) { busy = true; requestAnimationFrame(fill); } }, { rootMargin: '1600px 0px' });
        io.observe(wrap);
        wrap._kick = () => { if (!busy) { busy = true; requestAnimationFrame(fill); } };
    }
    function folderHtml(st, items, locOf, cardOf, gridCls, leaf, hrefOf) {
        const top = folderTree(items, locOf);
        let cur = top;
        if (st.fdir && st.fdir !== top.path && st.fdir.indexOf(top.path ? top.path + '/' : '') === 0) {
            const rest = top.path ? st.fdir.slice(top.path.length + 1) : st.fdir;
            for (const seg of rest.split('/')) { const c = cur.dirs.get(seg); if (!c) { cur = top; break; } cur = c; }
        }
        st.fdir = cur.path;
        // 위치 줄: 맨 위 › … › 지금
        let crumbs = '<button type="button" data-fdir="' + esc(top.path) + '"' + (cur === top ? ' aria-current="page"' : '') + '>' + ico('folder') + esc(T('mx_folder_top')) + '</button>';
        if (cur !== top) {
            const rest = top.path ? cur.path.slice(top.path.length + 1) : cur.path;
            let acc = top.path;
            rest.split('/').forEach((seg, i, arr) => {
                acc = acc ? acc + '/' + seg : seg;
                crumbs += '<span aria-hidden="true">›</span><button type="button" data-fdir="' + esc(acc) + '"' + (i === arr.length - 1 ? ' aria-current="page"' : '') + '>' + esc(seg) + '</button>';
            });
        }
        let h = '<nav class="mx-crumbs" aria-label="' + esc(T('mx_view_folder')) + '">' + crumbs + '</nav>';
        const dirs = Array.from(cur.dirs.values()).sort((a, b) => cmpText(a.name, b.name));
        const singles = [];
        let tiles = '';
        dirs.forEach((dd) => {
            if (leaf) {
                if (!dd.dirs.size && dd.items.length === 1 && hrefOf) { tiles += '<a class="mx-ftile" href="' + esc(hrefOf(dd.items[0])) + '" title="' + esc(dd.name) + '">' + ico('folder') + '<span><b>' + esc(dd.name) + '</b><span>' + esc(T('mx_folder_n', { n: 1 })) + '</span></span></a>'; return; }
            }
            else if (dd.count === 1) { let x = dd; while (!x.items.length) x = x.dirs.values().next().value; singles.push(x.items[0]); return; }   // 항목 하나뿐인 폴더 — 카드로 바로
            tiles += '<button type="button" class="mx-ftile" data-fdir="' + esc(dd.path) + '" title="' + esc(dd.name) + '">' + ico('folder') + '<span><b>' + esc(dd.name) + '</b><span>' + esc(T('mx_folder_n', { n: dd.count })) + '</span></span></button>';
        });
        if (tiles) h += '<div class="mx-ftiles">' + tiles + '</div>';
        const cards = cur.items.concat(singles);
        if (cards.length) h += '<div class="' + gridCls + '">' + cards.map(cardOf).join('') + '</div>';
        if (!tiles && !cards.length) h += '<div class="mx-msg" style="flex:1">' + esc(T('mx_no_result')) + '</div>';
        return '<div class="mx-fview">' + h + '</div>';   // 라이브러리 몸통(가로 배치) 안에서 한 덩어리로
    }

    async function viewLib(seq, id) {
        main.innerHTML = '<div class="mx-loading"><div class="mx-spin"></div></div>';
        let d;
        try { d = await getLibData(id); } catch (e) { if (seq === S.renderSeq) showError(e.message); return; }
        if (seq !== S.renderSeq) return;
        renderChrome();
        const lib = d.lib;
        if (SEC === 'video' && ['movie', 'tv', 'home'].includes(lib.type)) netFill(String(id));   // ★ (2026-12-09 00:10, 488차 펜닐 요청 '미리 불러오게')
        const pref = store.get('lib' + id, {});
        const st = { view: ['list', 'folder'].includes(pref.view) ? pref.view : 'poster', sort: ['name', 'added', 'year', 'size'].includes(pref.sort) ? pref.sort : (lib.type === 'home' ? 'added' : 'name'), q: '', shown: 0, fdir: '' };   // ★ (2026-12-07 17:57, 430차 펜닐 요청) 폴더 보기
        const unit = lib.type === 'tv' ? 'mx_items_tv' : 'mx_items';
        main.innerHTML = '<div class="mx-top"><h1>' + esc(lib.name) + '</h1><span class="mx-sub" id="mx-count"></span>'
            + '<span class="mx-netst" id="mx-netst" data-lib="' + esc(String(id)) + '" hidden></span></div>'   // ★ (2026-12-09 01:07, 494차 펜닐 요청 'TMDB·MetaTube 정보가 자동으로 갱신되고 있는지 어디에 표시') 개수 옆 — 'TMDB 정보 받는 중 · 남은 N편' / 'TMDB 정보 최신'
            + (d.truncated ? '<div class="mx-note">' + esc(T('mx_truncated')) + '</div>' : '')
            + (d.scanning ? '<div class="mx-note">' + esc(T('mx_walking_note')) + ' <span data-scan-n="' + esc(String(id)) + '"></span></div>' : '')   // ★ (2026-12-07 17:57, 430차 펜닐 요청) 처음 읽는 중(큰 라이브러리) · ★ (2026-12-07 22:41, 433차 펜닐 제보) 확인한 파일 수
            + '<div class="mx-tools">'
            + '<label class="mx-search">' + ico('search') + '<span class="mx-sr">' + esc(T('mx_filter')) + '</span><input type="text" id="mx-q" placeholder="' + esc(T('mx_filter')) + '" autocomplete="off"></label>'
            + '<span class="mx-gap"></span>'
            + '<select class="mx-select" id="mx-sort" aria-label="' + esc(T('mx_sort_name')) + '">'
            + ['name', 'added', 'year', 'size'].map((k) => '<option value="' + k + '"' + (st.sort === k ? ' selected' : '') + '>' + esc(T('mx_sort_' + k)) + '</option>').join('') + '</select>'
            + '<span class="mx-seg" role="group"><button type="button" data-view="poster" aria-pressed="' + (st.view === 'poster') + '">' + ico('grid') + '<span>' + esc(T('mx_view_poster')) + '</span></button>'
            + '<button type="button" data-view="list" aria-pressed="' + (st.view === 'list') + '">' + ico('list') + '<span>' + esc(T('mx_view_list')) + '</span></button>'
            + '<button type="button" data-view="folder" aria-pressed="' + (st.view === 'folder') + '">' + ico('folder') + '<span>' + esc(T('mx_view_folder')) + '</span></button></span>'   // ★ (2026-12-07 17:57, 430차 펜닐 요청)
            + '</div><div class="mx-libbody" id="mx-libbody"></div>';
        const body = $('#mx-libbody');
        const PAGE = 120;
        let list = [];
        const filtered = () => {
            const q = st.q.trim().toLowerCase();
            let a = d.items;
            if (q) a = a.filter((it) => (String(it.title || '') + ' ' + (it.file_title || '') /* ★ (2026-12-08 01:01, 454차) TMDB 제목으로 바뀌어도 파일 이름 제목으로 찾기 */ + ' ' + (it.year || '') + ' ' + (it.genres || []).join(' ') + ' ' + baseName(it.path || '')).toLowerCase().includes(q));
            return sortItems(a, st.sort);
        };
        const rowHtml = (it) => {
            // ★ (2026-12-09 01:18, 496차 펜닐 제보 '포스터·폴더는 갱신된 걸로 되었는데 목록은 갱신 이전 것') 목록 보기 그림도 포스터 보기(posterHtml)와 같은 순서 —
            //   내 포스터 → TMDB 포스터 → MetaTube 포스터 → 정한 장면 → 자동 장면. 종전엔 내 포스터 아니면 늘 자동 장면(재현: JAV ABP-200 포스터 보기는 MetaTube 포스터, 목록 보기는 자동 장면)
            const frame = it.cframe || (!it.is_series && it.path ? thumbUrl(d.storage_id, it.path, 200) : '');
            const img = it.poster ? thumbUrl(d.storage_id, it.poster, 200) : (tmdbImg(it.tposter, 'w154') || it.mposter || frame);
            const alt = img && img !== frame ? frame : '';   // 포스터가 안 열리면 장면으로 한 번 더(포스터 보기와 같음)
            const genre = (it.genres || []).join(', ');
            const res = it.is_series ? T('mx_episodes', { n: it.episodes || 0 }) : (it.res || '');
            const sub = it.is_series ? T('mx_seasons', { n: it.seasons || 1 }) : (it.runtime ? T('mx_minutes', { n: it.runtime }) : baseName(it.path));
            return '<div class="mx-tr" role="row">'
                + '<span class="mx-tthumb" role="cell">' + (img ? '<img data-mx="1" loading="lazy" alt="" src="' + esc(img) + '"' + (alt ? ' data-alt="' + esc(alt) + '"' : '') + '>' : '') + '</span>'
                + '<a class="mx-tt" role="cell" href="#/item/' + lib.id + '/' + encodeURIComponent(it.key) + '"><b>' + esc(it.title) + '</b><span>' + esc(sub) + '</span></a>'
                + '<span class="mx-tc mx-c-year" role="cell">' + esc(it.year || '') + '</span>'
                + '<span class="mx-tc mx-c-genre" role="cell">' + esc(genre) + '</span>'
                + '<span class="mx-tc mx-c-res" role="cell">' + (res ? '<span class="mx-res">' + esc(res) + '</span>' : '') + '</span>'
                + '<span class="mx-tc mx-c-size" role="cell">' + esc(fmtSize(it.size)) + '</span>'
                + '<span class="mx-tc mx-c-added" role="cell">' + esc(fmtDate(it.mtime)) + '</span>'
                + (it.is_series ? '<span role="cell"></span>' : '<a class="mx-tplay" role="cell" href="' + esc(playHref(lib.id, it.key, it.path)) + '" aria-label="' + esc(T('mx_play') + ' ' + it.title) + '">' + ico('play') + '</a>')
                + '</div>';
        };
        const headHtml = () => {
            const b = (k, label, cls) => '<span class="' + (cls || '') + '" role="columnheader">' + (k ? '<button type="button" data-sort="' + k + '" class="' + (st.sort === k ? 'on' : '') + '">' + esc(label) + '</button>' : esc(label)) + '</span>';
            return '<div class="mx-tr head" role="row"><span role="columnheader"></span>' + b('name', T('mx_col_title')) + b('year', T('mx_col_year'), 'mx-c-year') + b('', T('mx_col_genre'), 'mx-c-genre')
                + b('', lib.type === 'tv' ? T('mx_col_eps') : T('mx_col_res'), 'mx-c-res') + b('size', T('mx_col_size'), 'mx-c-size') + b('added', T('mx_col_added'), 'mx-c-added') + '<span role="columnheader"></span></div>';
        };
        const appendMore = (upTo) => {
            const target = Math.min(list.length, Math.max(upTo || 0, st.shown + PAGE));
            const box = $(st.view === 'list' ? '#mx-table' : '#mx-grid');
            if (!box) return;
            let h = '';
            for (let i = st.shown; i < target; i++) h += st.view === 'list' ? rowHtml(list[i]) : cardHtml(lib, d.storage_id, list[i]);
            box.insertAdjacentHTML('beforeend', h);
            st.shown = target;
            const more = $('#mx-more');
            if (more) more.hidden = st.shown >= list.length;
        };
        const render = (keepShown) => {
            list = filtered();
            const want = keepShown ? st.shown : 0;
            st.shown = 0;
            $('#mx-count').textContent = T(unit, { n: list.length });
            paintFill(String(id));   // ★ (2026-12-09 01:07, 494차 펜닐 요청 'TMDB·MetaTube 정보가 자동으로 갱신되고 있는지 어디에 표시')
            if (!list.length) { body.innerHTML = '<div class="mx-msg" style="flex:1">' + esc(T('mx_no_result')) + '</div>'; const mo = $('#mx-more'); if (mo) mo.hidden = true; return; }
            if (st.view === 'folder') {   // ★ (2026-12-07 17:57, 430차 펜닐 요청) 폴더 보기 — 영화·홈 비디오는 파일이 있는 폴더, TV 는 시리즈 폴더의 위 폴더
                body.innerHTML = folderHtml(st, list, (it) => parentOf(it.path || ''), (it) => cardHtml(lib, d.storage_id, it), 'mx-grid' + (lib.type === 'home' ? ' wide' : ''));
                const mo = $('#mx-more'); if (mo) mo.hidden = true;
                return;
            }
            const az = (st.view === 'poster' && st.sort === 'name' && !st.q && list.length >= 40) ? (() => {   // 몇 편 안 되면 첫 글자 줄은 쓸모가 없어 감춤
                const have = {};
                list.forEach((it) => { have[initialOf(it.title)] = 1; });
                return '<nav class="mx-az" aria-label="A-Z">' + AZ_KEYS.map((k) => '<button type="button" data-az="' + esc(k) + '"' + (have[k] ? '' : ' disabled') + '>' + esc(k) + '</button>').join('') + '</nav>';
            })() : '';
            body.innerHTML = (st.view === 'list'
                ? '<div class="mx-table" id="mx-table" role="table">' + headHtml() + '</div>'
                : '<div class="mx-grid' + (lib.type === 'home' ? ' wide' : '') + '" id="mx-grid"></div>' + az);
            let mw = $('#mx-more-wrap');
            if (!mw) { main.insertAdjacentHTML('beforeend', '<div class="mx-more-wrap" id="mx-more-wrap"><button type="button" class="mx-btn" id="mx-more">' + esc(T('mx_more')) + '</button></div>'); }
            appendMore(want);
            autoMore(appendMore);   // ★ (2026-12-08 15:46, 479차 펜닐 요청) 스크롤하면 저절로
        };
        const savePref = () => store.set('lib' + id, { view: st.view, sort: st.sort });
        main.onclick = (e) => {
            const fd = e.target.closest('[data-fdir]');   // ★ (2026-12-07 17:57, 430차 펜닐 요청) 폴더 들어가기·위치 줄
            if (fd) { st.fdir = fd.dataset.fdir; render(); const tb = $('.mx-tools'); if (tb && tb.getBoundingClientRect().top < 0) tb.scrollIntoView({ block: 'start' }); return; }
            const v = e.target.closest('[data-view]');
            if (v) { st.view = v.dataset.view; main.querySelectorAll('[data-view]').forEach((b) => b.setAttribute('aria-pressed', String(b.dataset.view === st.view))); savePref(); render(); return; }
            const so = e.target.closest('[data-sort]');
            if (so) { st.sort = so.dataset.sort; $('#mx-sort').value = st.sort; savePref(); render(); return; }
            if (e.target.closest('#mx-more')) { appendMore(); return; }
            const az = e.target.closest('[data-az]');
            if (az) {
                const idx = list.findIndex((it) => initialOf(it.title) === az.dataset.az);
                if (idx < 0) return;
                if (idx >= st.shown) appendMore(idx + 40);
                const el = $('#mx-grid').children[idx];
                if (el) el.scrollIntoView({ block: 'start', behavior: 'smooth' });
            }
        };
        $('#mx-sort').onchange = (e) => { st.sort = e.target.value; savePref(); render(); };
        let qt = 0;
        $('#mx-q').oninput = (e) => { clearTimeout(qt); qt = setTimeout(() => { st.q = e.target.value; render(); }, 150); };
        // 상세에서 돌아오면 보던 만큼 그리고 그 자리로
        const back = S.scroll['lib' + id];
        if (back) { st.shown = back.shown; st.q = back.q || ''; st.fdir = back.fdir || ''; $('#mx-q').value = st.q; render(true); requestAnimationFrame(() => window.scrollTo(0, back.y)); }
        else render();
        S.leaveLib = () => { S.scroll['lib' + id] = { y: window.scrollY, shown: st.shown, q: st.q, fdir: st.fdir }; };   // ★ (2026-12-07 17:57, 430차 펜닐 요청) 폴더 보기 자리도
    }

    // ===== 상세 =====
    async function viewItem(seq, libId, key) {
        main.innerHTML = '<div class="mx-loading"><div class="mx-spin"></div></div>';
        const r = await api('media_item', { lib: libId, key });
        if (seq !== S.renderSeq) return;
        if (!r || !r.success) return showError((r && r.error) || T('mx_not_found'));
        renderChrome();
        const it = r.item;
        const lib = r.lib;
        // ★ (2026-12-09 00:20, 489차 펜닐 제보 '상세의 썸네일이 바뀌었는데 목록은 새로고침해야') 상세를 열 때 새로 받은 인터넷 정보(제목·포스터·연도)를
        //   받아 둔 목록에도 옮겨 둠 — 돌아가면 새로고침 없이 바로 보임(종전엔 받아 둔 목록을 1분 동안 그대로 써서 옛 그림)
        const lc = S.libData[String(libId)] || S.libData[libId];
        if (lc && Array.isArray(lc.items) && (it.from_tmdb || it.from_mt)) {
            const li = lc.items.find((x) => x && x.key === it.key);
            if (li) ['title', 'file_title', 'tposter', 'mposter', 'year'].forEach((k) => { if (it[k] !== undefined && it[k] !== '' && it[k] !== null) li[k] = it[k]; });
        }
        const sid = it.storage_id;
        const prog = r.progress || {};
        window.scrollTo(0, 0);
        const back = '<div class="mx-dtop"><button type="button" class="mx-btn" data-act="back">' + ico('back') + esc(lib.name) + '</button></div>';
        // ★ (2026-12-08 01:01, 454차) 내 파일 그림이 우선, 없으면 TMDB 그림(배경 → 포스터 흐리게)
        // ★ (2026-12-08 11:45, 463차 펜닐 요청) 배경 그림이 없으면 가로 표지(-thumb·landscape — MDCz·Kodi)를 선명하게
        const bd = (it.fanart || it.landscape) ? '<img class="mx-backdrop" data-mx="1" alt="" src="' + esc(fileUrl(sid, it.fanart || it.landscape, true)) + '">'
            : it.mbackdrop ? '<img class="mx-backdrop" data-mx="1" alt="" src="' + esc(it.mbackdrop) + '">'   // ★ (2026-12-08 12:41, 464차 펜닐 요청) MetaTube 표지(가로)
            : (it.poster ? '<img class="mx-backdrop blur" data-mx="1" alt="" src="' + esc(thumbUrl(sid, it.poster, 400)) + '">'
            : (tmdbImg(it.tbackdrop, 'w1280') ? '<img class="mx-backdrop" data-mx="1" alt="" src="' + esc(tmdbImg(it.tbackdrop, 'w1280')) + '">'
            : (tmdbImg(it.tposter, 'w342') ? '<img class="mx-backdrop blur" data-mx="1" alt="" src="' + esc(tmdbImg(it.tposter, 'w342')) + '">'
            : (it.cframe ? '<img class="mx-backdrop" data-mx="1" alt="" src="' + esc(it.cframe) + '">' : ''))));   // ★ (2026-12-09 00:41, 491차 펜닐 요청 '재생중에 원하는 위치를 썸네일로') 정한 장면
        const posterImg = it.poster ? fileUrl(sid, it.poster, true) : (it.mposter || tmdbImg(it.tposter, 'w500'));   // ★ (2026-12-08 12:41, 464차 펜닐 요청) MetaTube 포스터
        const meta = [];
        if (it.year) meta.push(esc(it.year));
        if (it.runtime) meta.push(esc(T('mx_minutes', { n: it.runtime })));
        if (it.mpaa) meta.push('<span class="mx-box">' + esc(it.mpaa) + '</span>');
        if (it.rating) meta.push('★ ' + esc(it.rating));
        if (it.res) meta.push('<span class="mx-box">' + esc(it.res) + '</span>');
        if (it.is_series) { meta.push(esc(T('mx_seasons', { n: it.seasons || 1 }))); meta.push(esc(T('mx_episodes', { n: it.episodes || 0 }))); }

        // 재생할 파일: 영화는 그 파일, TV 는 가장 최근에 보던 회차(없으면 첫 회)
        let playPath = it.path;
        let playLabel = T('mx_play');
        let pct = 0;
        if (it.is_series) {
            const eps = it.eps || [];
            let best = null;
            eps.forEach((e) => { const p = prog[e.path]; if (p && (!best || String(p.at) > String(best.p.at))) best = { e, p }; });
            const ep = best ? best.e : eps[0];
            playPath = ep ? ep.path : '';
            const tag = ep ? ((ep.season ? 'S' + ep.season + ' ' : '') + (ep.episode ? 'E' + ep.episode : '')).trim() : '';
            if (best && best.p.dur > 0) { pct = best.p.pos / best.p.dur * 100; playLabel = T('mx_resume', { m: Math.max(1, Math.round((best.p.dur - best.p.pos) / 60)) }) + (tag ? ' · ' + tag : ''); }
            else if (tag) playLabel = T('mx_play') + ' · ' + tag;
        } else {
            const p = prog[it.path];
            if (p && p.dur > 0) { pct = p.pos / p.dur * 100; playLabel = T('mx_resume', { m: Math.max(1, Math.round((p.dur - p.pos) / 60)) }); }
        }
        const dir = it.is_series ? it.path : parentOf(it.path);
        let h = '<section class="mx-dhead">' + bd + back + '<div class="mx-dwrap">'
            + '<div class="mx-dposter">' + posterHtml(sid, it, { img: posterImg, noFrame: false }) + '</div>'
            + '<div class="mx-dinfo"><h1>' + esc(it.title) + '</h1>'
            + '<div class="mx-dsub">' + esc([it.original_title && it.original_title !== it.title ? it.original_title : '', it.is_series ? '' : baseName(it.path)].filter(Boolean).join(' · ')) + '</div>'
            + '<div class="mx-dmeta">' + meta.join('<span aria-hidden="true">·</span>') + '</div>'
            + '<div class="mx-dact">' + (playPath ? '<a class="mx-btn primary big" href="' + esc(playHref(lib.id, it.key, playPath)) + '">' + ico('play') + esc(playLabel) + '</a>' : '')
            + (playPath && pct ? '<a class="mx-btn big" href="' + esc(playHref(lib.id, it.key, playPath).replace('#/play/', '#/play0/')) + '">' + esc(T('mx_restart')) + '</a>' : '')   // ★ (2026-12-06 15:06, 406차 펜닐 요청) 처음부터
            + '</div>'
            + (pct ? '<div class="mx-dprog"><span style="width:' + Math.min(100, pct) + '%"></span></div>' : '')
            + '</div></div></section>';

        h += '<div class="mx-dbody"><div class="mx-dmain">';
        if (it.tagline) h += '<p class="mx-tagline">' + esc(it.tagline) + '</p>';   // ★ (2026-12-08 11:45, 463차 펜닐 요청)
        if (it.plot) h += '<p class="mx-plot">' + esc(it.plot) + '</p>';
        // ★ (2026-12-08 11:45, 463차 펜닐 요청) nfo 태그도 장르 옆에(# 붙여 구분)
        const chips = (it.genres || []).map((g) => '<span>' + esc(g) + '</span>').concat((it.tags || []).map((g) => '<span class="tag">#' + esc(g) + '</span>'));
        if (chips.length) h += '<div class="mx-chips">' + chips.join('') + '</div>';
        const kv = [];
        if (!it.is_series) kv.push(['mx_video', '<span id="mx-vinfo">…</span>']);
        // ★ (2026-12-08 11:45, 463차 펜닐 요청) nfo 의 품번·출시일·제작사·레이블·시리즈(MDCz·Javinizer·Kodi)
        if (it.num) kv.push(['mx_num', esc(it.num)]);
        if (it.release) kv.push(['mx_release', esc(it.release)]);
        if (it.studio) kv.push(['mx_studio', esc(it.studio)]);
        if (it.label) kv.push(['mx_label', esc(it.label)]);
        if (it.set) kv.push(['mx_set', esc(it.set)]);
        if ((it.directors || []).length) kv.push(['mx_director', esc(it.directors.join(', '))]);
        // ★ (2026-12-08 11:45, 463차 펜닐 요청) nfo 출연에 사진(.actors 폴더·nfo 주소)이 하나라도 있으면 TMDB 처럼 사진 줄로, 없으면 지금처럼 글로
        const people = Array.isArray(it.people) && it.people.some((p) => p.file || p.url)
            ? it.people.map((p) => ({ name: p.name, role: p.role, src: p.file ? thumbUrl(sid, p.file, 200) : (p.url || '') })) : [];
        const cast = Array.isArray(it.cast) ? it.cast : [];   // ★ (2026-12-08 01:01, 454차) TMDB 출연(사진·배역)은 아래 줄로, nfo 출연은 지금처럼 글로
        const mcast = !cast.length && !people.length && Array.isArray(it.mcast) ? it.mcast : [];   // ★ (2026-12-08 23:12, 484차 펜닐 요청) MetaTube 출연 — 이름 + 사진 줄(사진은 서버가 배우 검색으로 받아 줌)
        if (!cast.length && !people.length && !mcast.length && (it.actors || []).length) kv.push(['mx_cast', esc(it.actors.join(', '))]);
        if (kv.length) h += '<div class="mx-kv">' + kv.map(([k, v]) => '<span>' + esc(T(k)) + '</span><span>' + v + '</span>').join('') + '</div>';
        if (people.length && !cast.length) {
            // 인터넷 주소 사진이 안 열리면(막힘·없어짐) 깨진 그림 대신 첫 글자
            h += '<h2 class="mx-h2">' + esc(T('mx_cast')) + '</h2><div class="mx-strip mx-cast">' + people.map((c) => '<div class="mx-person"><span class="mx-face" data-i="' + esc(String(c.name || '').slice(0, 1)) + '" style="background:hsl(' + hue(c.name || '') + ' 25% 28%)">'
                + (c.src ? '<img loading="lazy" decoding="async" alt="" referrerpolicy="no-referrer" onerror="this.parentNode.textContent=this.parentNode.dataset.i" src="' + esc(c.src) + '">' : esc(String(c.name || '').slice(0, 1))) + '</span>'
                + '<b>' + esc(c.name || '') + '</b>' + (c.role ? '<span>' + esc(c.role) + '</span>' : '') + '</div>').join('') + '</div>';
        }
        // ★ (2026-12-08 23:12, 484차 펜닐 요청) 출연 줄 — 좌우 스크롤 막대 대신 홈 줄처럼 쪽 넘김 + 아래 점(mx-strip → pagerInit). nfo 사진 출연·TMDB·MetaTube 모두
        if (mcast.length) {
            h += '<h2 class="mx-h2">' + esc(T('mx_cast')) + '</h2><div class="mx-strip mx-cast">' + mcast.map((c) => '<div class="mx-person"><span class="mx-face" data-i="' + esc(String(c.name || '').slice(0, 1)) + '" style="background:hsl(' + hue(c.name || '') + ' 25% 28%)">'
                + '<img loading="lazy" decoding="async" alt="" onerror="this.parentNode.textContent=this.parentNode.dataset.i" src="' + esc(c.img || '') + '"></span>'
                + '<b>' + esc(c.name || '') + '</b></div>').join('') + '</div>';
        }
        if (cast.length) {
            h += '<h2 class="mx-h2">' + esc(T('mx_cast')) + '</h2><div class="mx-strip mx-cast">' + cast.map((c) => {
                const im = tmdbImg(c.img, 'w185');
                return '<div class="mx-person"><span class="mx-face" style="background:hsl(' + hue(c.name || '') + ' 25% 28%)">' + (im ? '<img loading="lazy" decoding="async" alt="" src="' + esc(im) + '">' : esc(String(c.name || '').slice(0, 1))) + '</span>'
                    + '<b>' + esc(c.name || '') + '</b>' + (c.role ? '<span>' + esc(c.role) + '</span>' : '') + '</div>';
            }).join('') + '</div>';
        }
        if (it.is_series) h += episodesHtml(sid, it, prog);
        // ★ (2026-12-08 11:45, 463차 펜닐 요청) 스틸컷(extrafanart 폴더) — 누르면 원본을 새 탭으로
        // ★ (2026-12-08 22:05, 480차 펜닐 요청) 좌우 스크롤 막대 대신 홈 줄처럼 쪽 넘김 + 아래 점(mx-strip → pagerInit)
        if ((it.stills || []).length) {
            h += '<h2 class="mx-h2">' + esc(T('mx_stills')) + '</h2><div class="mx-strip wide mx-stills">'
                + it.stills.map((p) => '<a href="' + esc(fileUrl(sid, p, true)) + '" target="_blank" rel="noopener"><img loading="lazy" decoding="async" alt="" src="' + esc(thumbUrl(sid, p, 400)) + '"></a>').join('') + '</div>';
        } else if ((it.mstills || []).length) {   // ★ (2026-12-08 12:41, 464차 펜닐 요청) MetaTube 스틸컷(내 폴더에 스틸컷이 없을 때)
            h += '<h2 class="mx-h2">' + esc(T('mx_stills')) + '</h2><div class="mx-strip wide mx-stills">'
                + it.mstills.map((u) => '<a href="' + esc(u) + '" target="_blank" rel="noopener"><img loading="lazy" decoding="async" alt="" src="' + esc(u) + '"></a>').join('') + '</div>';
        } else if ((it.tstills || []).length) {   // ★ (2026-12-08 23:12, 484차 펜닐 요청) TMDB 스틸컷(배경 그림) — 누르면 원본 크기를 새 탭으로
            const ts = it.tstills.map((p) => [tmdbImg(p, 'w780'), tmdbImg(p, 'original')]).filter((x) => x[0]);
            if (ts.length) h += '<h2 class="mx-h2">' + esc(T('mx_stills')) + '</h2><div class="mx-strip wide mx-stills">'
                + ts.map((x) => '<a href="' + esc(x[1]) + '" target="_blank" rel="noopener"><img loading="lazy" decoding="async" alt="" src="' + esc(x[0]) + '"></a>').join('') + '</div>';
        }
        if ((it.extras || []).length) {
            h += '<h2 class="mx-h2">' + esc(T('mx_extras')) + '</h2><div class="mx-strip wide" style="padding:0">';
            it.extras.forEach((p) => { h += '<a class="mx-card" href="' + esc(playHref(lib.id, it.key, p)) + '">' + posterHtml(sid, { title: baseName(p), path: p }, { wide: true }) + '<span class="mx-ct">' + esc(baseName(p)) + '</span></a>'; });
            h += '</div>';
        }
        h += '</div>';
        // 파일 정보
        const src = [];
        if (it.poster) src.push(baseName(it.poster));
        if (it.has_nfo) src.push('.nfo');
        if (it.from_tmdb) src.push('TMDB');   // ★ (2026-12-08 01:01, 454차)
        if (it.from_mt !== undefined) src.push('MetaTube' + (it.from_mt ? ' · ' + it.from_mt : ''));   // ★ (2026-12-08 12:41, 464차 펜닐 요청)
        if (!src.length) src.push(T('mx_source_name'));
        h += '<aside class="mx-aside" aria-label="' + esc(T('mx_file_info')) + '"><h2>' + esc(T('mx_file_info')) + '</h2><div class="mx-kv">'
            + '<span>' + esc(T('mx_location')) + '</span><span>' + esc('/' + dir) + '</span>'
            + '<span>' + esc(T('mx_size')) + '</span><span>' + esc(fmtSize(it.size)) + '</span>'
            + '<span>' + esc(T('mx_added')) + '</span><span>' + esc(fmtDate(it.mtime)) + '</span>'
            + '<span>' + esc(T('mx_source')) + '</span><span>' + esc(src.join(' · ')) + '</span>';
        if (!it.is_series) {
            const subs = it.subtitles || [];
            h += '<span>' + esc(T('mx_subtitles')) + '</span><span class="mx-files">' + (subs.length ? subs.map((s) => '<span>' + esc(s.name) + '</span>').join('') : esc(T('mx_no_subs'))) + '</span>';
        }
        // ★ (2026-12-08 13:32, 467차 펜닐 요청 — 웹하드로 넘어가는 단추 없앰) [폴더 열기] 뺌 — [내려받기]만(TV 시리즈는 단추 줄 없음)
        h += '</div>' + (it.is_series ? '' : '<div class="mx-acts"><a class="mx-btn" href="' + esc(fileUrl(sid, it.path, false)) + '">' + ico('download') + esc(T('mx_download')) + '</a></div>') + '</aside></div>';
        main.innerHTML = h;
        it._lib = lib.id;
        if (it.is_series) bindSeasons(sid, it, prog);
        else {
            api('media_info', { storage_id: sid, path: it.path }).then((m) => {
                const el = $('#mx-vinfo');
                if (!el || seq !== S.renderSeq) return;
                if (!m || !m.success) { el.textContent = '-'; return; }
                el.textContent = [m.resolution, (m.video_codec || '').toUpperCase(), (m.audio_codec || '').toUpperCase(), m.audio_count > 1 ? T('mx_audio_n', { n: m.audio_count }) : ''].filter(Boolean).join(' · ') || '-';
            }).catch(() => { const el = $('#mx-vinfo'); if (el) el.textContent = '-'; });
        }
    }

    function episodesHtml(sid, it, prog) {
        const seasons = [];
        (it.eps || []).forEach((e) => { if (!seasons.includes(e.season)) seasons.push(e.season); });
        seasons.sort((a, b) => (a === 0) - (b === 0) || a - b);
        S.curSeason = seasons[0];
        // 보던 회차가 있는 시즌을 먼저
        let at = '';
        (it.eps || []).forEach((e) => { const p = prog[e.path]; if (p && String(p.at) > at) { at = String(p.at); S.curSeason = e.season; } });
        let h = '<h2 class="mx-h2">' + esc(seasons.length > 1 ? T('mx_seasons', { n: seasons.length }) : T('mx_episodes', { n: it.episodes })) + '</h2>';
        if (seasons.length > 1) h += '<div class="mx-seasons" role="group">' + seasons.map((s) => '<button type="button" data-season="' + s + '" aria-pressed="' + (s === S.curSeason) + '">' + esc(s === 0 ? T('mx_specials') : T('mx_season', { n: s })) + '</button>').join('') + '</div>';
        h += '<div class="mx-eplist" id="mx-eps"></div>';
        return h;
    }
    function bindSeasons(sid, it, prog) {
        const draw = () => {
            const box = $('#mx-eps');
            if (!box) return;
            box.innerHTML = (it.eps || []).filter((e) => e.season === S.curSeason).map((e) => {
                const p = prog[e.path];
                const pct = p && p.dur > 0 ? p.pos / p.dur * 100 : 0;
                const tag = (e.episode ? 'E' + e.episode + ' · ' : '');
                const img = e.thumb ? thumbUrl(sid, e.thumb, 400) : '';
                return '<a class="mx-ep" href="' + esc(playHref(it._lib, it.key, e.path)) + '">' + posterHtml(sid, { title: e.title, path: e.path }, { wide: true, pct, img })
                    + '<span class="mx-et"><b>' + esc(tag + e.title) + '</b><span>' + esc(fmtSize(e.size) + ' · ' + baseName(e.path)) + '</span>' + (e.plot ? '<p>' + esc(e.plot) + '</p>' : '') + '</span>'
                    + '<span class="mx-tplay" aria-hidden="true">' + ico('play') + '</span></a>';
            }).join('');
        };
        draw();
        main.querySelectorAll('[data-season]').forEach((b) => b.addEventListener('click', () => {
            S.curSeason = Number(b.dataset.season);
            main.querySelectorAll('[data-season]').forEach((x) => x.setAttribute('aria-pressed', String(Number(x.dataset.season) === S.curSeason)));
            draw();
        }));
    }

    function showError(msg) {
        main.innerHTML = '<div class="mx-msg"><b>' + esc(msg || T('mx_load_fail')) + '</b><button type="button" class="mx-btn" data-act="retry">' + ico('refresh') + esc(T('mx_retry')) + '</button></div>';
    }

    // ===== 재생 화면 (★ 2026-12-06 13:06, 403차 펜닐 요청 — 미디어 화면 안에서 재생, 시안 '재생 화면' 줄) =====
    //   ★ (2026-12-06 14:33, 404차 펜닐 요청) 탐색기 플레이어와 같게: 재생 방식 자동 판정(일반·원본 스트리밍·변환 — app.js 미리보기의 판정 규칙을 옮김),
    //     재생 방식·화질·음성·속도 고르기(⚙), 동영상 정보(ⓘ, media_detail + 재생 상태), 재생바 장면 미리보기(video_frame), ±10초 원형 화살표 아이콘,
    //     좌우 끝 이동 표시(누르면 쌓임 −10 → −20), 휴대폰 두 번 톡(좌우), 음량·음소거·속도 기억(탐색기와 같은 기기 저장 'fs_video_prefs'),
    //     아이폰 보정(음량 막대 숨김 — 기기 버튼만 됨, 전체 화면은 기기 플레이어 + 그 안에 자막 트랙, 큰 파일·음성 여러 개는 변환, 원격 재생 끔), 포커스 테두리 숨김
    //   서버는 탐색기와 같은 기능: download(일반), direct_stream(원본 스트리밍 — 다시 인코딩하지 않고 키프레임 조각), hls_stream(변환), transcode info=1, media_info, video_progress
    const SPEEDS = [0.5, 0.75, 1, 1.25, 1.5, 2];
    const QUALITIES = ['original', '1080p', '720p', '480p', '360p', '240p', '144p'];
    const SEEK_STEP = 10;
    const IS_IOS = /iPhone|iPad|iPod/i.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
    const IS_MOBILE = (/Android|iPhone|iPad|iPod/i.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1)) && ('ontouchend' in document);
    const MOBILE_SIZE_LIMIT = 500 * 1024 * 1024;   // 탐색기와 같음: 휴대폰은 500MB 넘으면 변환
    const VPREF_KEY = 'fs_video_prefs';            // 탐색기 플레이어(fs-video-skin.js)와 같은 저장 — { v: 음량, m: 음소거, r: 속도 }
    const vprefRead = () => { try { const o = JSON.parse(localStorage.getItem(VPREF_KEY) || 'null'); return (o && typeof o === 'object') ? o : {}; } catch (e) { return {}; } };
    const vprefSave = (patch) => { try { localStorage.setItem(VPREF_KEY, JSON.stringify(Object.assign(vprefRead(), patch))); } catch (e) {} };
    // ★ (2026-12-06 15:54, 409차 펜닐 요청) 탐색기 플레이어와 같게 — ←→ 키는 5초(app.js 미리보기 키 처리와 같음, 화면의 ±10초 단추는 그대로),
    //   자막 크기·위치·싱크·켜짐·언어는 탐색기와 **같은 이 브라우저 저장 칸**을 함께 씀(subSize·subBottom·subSyncOffset·fs_sub_on·fs_sub_lang — 한쪽에서 바꾸면 다른 쪽도)
    const KEY_STEP = 5;
    const lsGet = (k) => { try { return localStorage.getItem(k); } catch (e) { return null; } };
    const lsSet = (k, val) => { try { if (val === null) localStorage.removeItem(k); else localStorage.setItem(k, String(val)); } catch (e) {} };
    // 자막 이름의 언어(ko·en·ja…) — app.js _subLangOf 를 그대로
    function subLangOf(name, videoBaseLower) {
        let b = String(name || '');
        const dot = b.lastIndexOf('.');
        b = (dot > 0 ? b.substring(0, dot) : b).toLowerCase();
        const vb = String(videoBaseLower || '').toLowerCase();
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
    }
    // 자막 고르는 순서 — app.js 미리보기와 같은 순위: 잘 맞는 이름(같음 → 영상이름+구분자 → 자막이름+구분자 = 영상이름) 안에서 기억한 언어(fs_sub_lang) 먼저,
    //   그다음 순위, 같으면 한국어 먼저, 그다음 원래 순서
    function subOrder(list, vb) {
        const sep = (c) => c === '.' || c === '-' || c === '_' || c === ' ' || c === '[' || c === '(';
        const rank = (t) => {
            const b = t.name.substring(0, t.name.lastIndexOf('.')).toLowerCase().normalize('NFC');
            if (b === vb) return 0;
            if (b.startsWith(vb) && sep(b.charAt(vb.length))) return 1;
            if (vb.startsWith(b) && sep(vb.charAt(b.length))) return 2;
            return 3;
        };
        const pref = lsGet('fs_sub_lang') || '';
        return list.map((t, i) => { const r = rank(t), lg = subLangOf(t.name, vb); return { t, i, r, g: r <= 2 ? 0 : 1, m: (pref && lg === pref) ? 0 : 1, ko: lg === 'ko' ? 0 : 1 }; })
            .sort((a, b) => (a.g - b.g) || (a.m - b.m) || (a.r - b.r) || (a.ko - b.ko) || (a.i - b.i)).map((o) => o.t);
    }
    const PI = {
        pause: '<rect x="6" y="5" width="4" height="14" rx="1" fill="currentColor" stroke="none"/><rect x="14" y="5" width="4" height="14" rx="1" fill="currentColor" stroke="none"/>',
        vol: '<path d="M4 9h4l5-4v14l-5-4H4z"/><path d="M16 9a4 4 0 0 1 0 6M18.5 6.5a7.5 7.5 0 0 1 0 11"/>',
        mute: '<path d="M4 9h4l5-4v14l-5-4H4z"/><path d="M17 9l5 6M22 9l-5 6"/>',
        cc: '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="M7 13h4M13 13h4M7 16h7"/>',
        fs: '<path d="M4 9V4h5M20 9V4h-5M4 15v5h5M20 15v5h-5"/>',
        next: '<path d="M6 5l10 7-10 7z" fill="currentColor" stroke="none"/><path d="M18 5v14"/>',
        info: '<circle cx="12" cy="12" r="8.5"/><path d="M12 11v5M12 8v.01"/>',
        cog: '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1z"/>'
    };
    const pico = (n) => '<svg class="mx-i" viewBox="0 0 24 24" aria-hidden="true">' + (PI[n] || ICON[n] || '') + '</svg>';
    // ±10초 — 탐색기 플레이어의 원형 화살표 아이콘(app.js video-seek-btn)과 같은 그림, 숫자만 10
    const seekIco = (back) => '<svg viewBox="0 0 24 24" width="26" height="26" fill="currentColor" aria-hidden="true">'
        + (back ? '<path d="M12 5V1L7 6l5 5V7c3.31 0 6 2.69 6 6s-2.69 6-6 6-6-2.69-6-6H4c0 4.42 3.58 8 8 8s8-3.58 8-8-3.58-8-8-8z"/>'
                : '<path d="M4 13c0 4.42 3.58 8 8 8s8-3.58 8-8h-2c0 3.31-2.69 6-6 6s-6-2.69-6-6 2.69-6 6-6v4l5-5-5-5v4c-4.42 0-8 3.58-8 8z"/>')
        + '<text x="12" y="16.2" text-anchor="middle" font-size="7.5" font-weight="700" font-family="system-ui,-apple-system,sans-serif">' + SEEK_STEP + '</text></svg>';
    // ★ (2026-12-06 14:47, 405차 펜닐 요청) 재생·일시정지 — 탐색기 플레이어(app.js 가운데 단추·fs-video-skin)와 같은 둥근 그림
    const XPLAY = '<svg viewBox="0 0 24 24" width="24" height="24" fill="currentColor" aria-hidden="true"><path d="M8 6.82v10.36a1.5 1.5 0 0 0 2.3 1.27l8.14-5.18a1.5 1.5 0 0 0 0-2.54L10.3 5.55A1.5 1.5 0 0 0 8 6.82z"/></svg>';
    const XPAUSE = '<svg viewBox="0 0 24 24" width="24" height="24" fill="currentColor" aria-hidden="true"><rect x="6" y="5" width="4.5" height="14" rx="1.6"/><rect x="13.5" y="5" width="4.5" height="14" rx="1.6"/></svg>';
    const fmtClock = (t) => {
        t = Math.max(0, Math.floor(Number(t) || 0));
        const h = Math.floor(t / 3600), m = Math.floor((t % 3600) / 60), s = t % 60;
        const p = (x) => String(x).padStart(2, '0');
        return h ? h + ':' + p(m) + ':' + p(s) : m + ':' + p(s);
    };
    let hlsLoading = null;
    function loadHlsJs() {
        if (window.Hls) return Promise.resolve(window.Hls);
        if (hlsLoading) return hlsLoading;
        hlsLoading = new Promise((ok, bad) => {
            const sc = document.createElement('script');
            sc.src = 'assets/js/hls.min.js?v=' + encodeURIComponent(MX.assetV || '');
            sc.onload = () => (window.Hls ? ok(window.Hls) : bad(new Error('hls')));
            sc.onerror = () => { hlsLoading = null; bad(new Error('hls')); };
            document.head.appendChild(sc);
        });
        return hlsLoading;
    }
    const hlsCapable = () => !!((window.ManagedMediaSource || window.MediaSource) || document.createElement('video').canPlayType('application/vnd.apple.mpegurl'));
    // 탐색기 판정과 같음: 이 브라우저가 HEVC 를 조각 재생할 수 있나 / 이 음성 코덱을 못 푸나(AC-3·DTS 등은 오류 없이 소리만 빠짐)
    const hevcOk = () => { try { const T_ = 'video/mp4; codecs="hvc1.1.6.L93.B0"'; const MS = window.ManagedMediaSource || window.MediaSource; return MS && MS.isTypeSupported ? !!MS.isTypeSupported(T_) : !!document.createElement('video').canPlayType(T_); } catch (e) { return false; } };
    const acodecBad = (codec) => { const m = { ac3: 'ac-3', eac3: 'ec-3', dts: 'dtsc', alac: 'alac', truehd: 'mlpa' }; const c = m[String(codec || '').toLowerCase()]; if (!c) return false; try { return document.createElement('video').canPlayType('audio/mp4; codecs="' + c + '"') === ''; } catch (e) { return false; } };

    // --- 자막 읽기(웹하드 플레이어와 같은 규칙: BOM·UTF-8·EUC-KR, srt·smi·vtt·ass) → [{s, e, t}] ---
    function decodeSub(buf) {
        const b = new Uint8Array(buf);
        if (b[0] === 0xFF && b[1] === 0xFE) return new TextDecoder('utf-16le').decode(buf);
        if (b[0] === 0xFE && b[1] === 0xFF) return new TextDecoder('utf-16be').decode(buf);
        try { return new TextDecoder('utf-8', { fatal: true }).decode(buf).replace(/^﻿/, ''); } catch (e) {}
        try { return new TextDecoder('euc-kr').decode(buf); } catch (e) { return ''; }
    }
    const tsec = (s) => {
        const m = String(s).trim().replace(',', '.').match(/^(?:(\d+):)?(\d{1,2}):(\d{1,2})(?:\.(\d+))?$/);
        if (!m) return NaN;
        return (+(m[1] || 0)) * 3600 + (+m[2]) * 60 + (+m[3]) + (m[4] ? Number('0.' + m[4]) : 0);
    };
    const cleanText = (t) => String(t).replace(/<br\s*\/?>/gi, '\n').replace(/\{\\[^}]*\}/g, '').replace(/\\N/gi, '\n').replace(/<[^>]+>/g, '')
        .replace(/&nbsp;/gi, ' ').replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&amp;/g, '&').replace(/[ \t]+\n/g, '\n').replace(/\n{2,}/g, '\n').trim();
    function parseSub(text, ext) {
        text = String(text || '').replace(/\r\n?/g, '\n');
        const out = [];
        if (ext === 'smi') {
            const re = /<sync\b[^>]*?\bstart\s*=\s*["']?(\d+)["']?[^>]*>/gi;
            const marks = [];
            let m;
            while ((m = re.exec(text)) !== null) marks.push({ at: m.index, end: m.index + m[0].length, ms: parseInt(m[1], 10) });
            const syncs = marks.map((k, i) => ({ ms: k.ms, t: cleanText(text.slice(k.end, i + 1 < marks.length ? marks[i + 1].at : text.length).replace(/<\/?(body|sami)[^>]*>/gi, '')) }));
            syncs.sort((a, b) => a.ms - b.ms);
            for (let i = syncs.length - 1; i > 0; i--) if (syncs[i].ms === syncs[i - 1].ms) { syncs[i - 1].t = [syncs[i - 1].t, syncs[i].t].filter(Boolean).join('\n'); syncs.splice(i, 1); }
            syncs.forEach((x, i) => { if (x.t) out.push({ s: x.ms / 1000, e: (i + 1 < syncs.length ? syncs[i + 1].ms : x.ms + 5000) / 1000, t: x.t }); });
        } else if (ext === 'ass' || ext === 'ssa') {
            let fmt = [], inEv = false;
            text.split('\n').forEach((ln) => {
                const tl = ln.trim();
                if (/^\[events\]$/i.test(tl)) { inEv = true; return; }
                if (/^\[.*\]$/.test(tl)) { inEv = false; return; }
                if (!inEv) return;
                if (/^format:/i.test(tl)) { fmt = tl.slice(7).split(',').map((f) => f.trim().toLowerCase()); return; }
                if (!/^dialogue:/i.test(tl) || !fmt.length) return;
                const v = tl.slice(9).split(',');
                const si = fmt.indexOf('start'), ei = fmt.indexOf('end'), ti = fmt.indexOf('text');
                if (si < 0 || ei < 0 || ti < 0 || v.length < fmt.length) return;
                const s = tsec(v[si]), e = tsec(v[ei]), t = cleanText(v.slice(ti).join(','));
                if (isFinite(s) && isFinite(e) && t) out.push({ s, e, t });
            });
        } else {
            text.split(/\n\s*\n/).forEach((blk) => {
                const lines = blk.trim().split('\n');
                const k = lines.findIndex((l) => l.includes('-->'));
                if (k < 0) return;
                const [a, b] = lines[k].split('-->');
                const s = tsec(a), e = tsec(String(b).trim().split(/\s+/)[0]);
                const t = cleanText(lines.slice(k + 1).join('\n'));
                if (isFinite(s) && isFinite(e) && t) out.push({ s, e, t });
            });
        }
        out.sort((x, y) => x.s - y.s);
        return out;
    }

    const P = { cur: null };
    function playerLeave() {
        if (P.cur) { try { P.cur.destroy(); } catch (e) {} P.cur = null; }
        document.body.classList.remove('mx-playing');
    }

    async function viewPlay(seq, libId, key, file, fromStart) {
        document.body.classList.add('mx-playing');
        if (window.MXMusic) MXMusic.pauseForVideo();   // ★ (2026-12-06 17:10, 413차 펜닐 요청) 동영상을 틀면 음악은 멈춤
        main.innerHTML = '<div class="mx-loading"><div class="mx-spin"></div></div>';
        const [ri, rp] = await Promise.all([api('media_item', { lib: libId, key }), api('media_play', { lib: libId, key, file })]);
        if (seq !== S.renderSeq) return;
        if (!ri || !ri.success || !rp || !rp.success) { document.body.classList.remove('mx-playing'); return showError((rp && rp.error) || (ri && ri.error) || T('mx_not_found')); }
        const it = ri.item, lib = ri.lib, pl = rp.play, sid = pl.storage_id;
        let list;
        if (it.is_series) list = (it.eps || []).map((e) => ({ path: e.path, title: (e.season ? 'S' + e.season + ' ' : '') + (e.episode ? 'E' + e.episode + ' · ' : '') + e.title, thumb: e.thumb, size: e.size }));
        else list = [{ path: it.path, title: it.title, size: it.size }].concat((it.extras || []).map((p) => ({ path: p, title: baseName(p) })));
        const idx = list.findIndex((x) => x.path === file);
        const cur = list[idx] || { path: file, title: baseName(file) };
        const next = it.is_series && idx >= 0 && idx + 1 < list.length ? list[idx + 1] : null;
        const title = it.is_series ? it.title : (file === it.path ? it.title : baseName(file));
        const sub = it.is_series ? cur.title : baseName(file);
        const ext = (file.split('.').pop() || '').toLowerCase();

        main.innerHTML = '<section class="mx-player' + (IS_IOS ? ' ios' : '') + '" id="mx-player">'
            + '<video id="mx-video" playsinline webkit-playsinline preload="metadata" x-webkit-airplay="deny" disableremoteplayback></video>'
            + '<div class="mx-subline" id="mx-subline" aria-live="off"></div>'
            + '<div class="mx-seekosd left" id="mx-osd-l" aria-hidden="true"></div><div class="mx-seekosd right" id="mx-osd-r" aria-hidden="true"></div>'
            + '<div class="mx-volosd" id="mx-volosd" aria-hidden="true"></div>'   // ★ (2026-12-06 15:33, 408차 펜닐 요청) 음량 표시(탐색기 스킨 fsvs-volosd 와 같음)
            + '<div class="mx-pmsg" id="mx-pmsg" hidden></div>'
            + '<div class="mx-ptop"><button type="button" class="mx-pbtn" data-p="back" aria-label="' + esc(T('mx_back')) + '">' + ico('back') + '</button>'
            + '<div class="mx-ptitle"><b>' + esc(title) + '</b><span>' + esc(sub) + '</span><span class="mx-pbadge" id="mx-pmode" hidden></span></div>'   // ★ (2026-12-08 07:45, 457차) 재생 방식 배지
            + (next ? '<a class="mx-pbtn wide" href="' + esc(playHref(lib.id, it.key, next.path)) + '">' + pico('next') + '<span>' + esc(T('mx_next_ep')) + '</span></a>' : '')
            + '</div>'
            + '<div class="mx-pcenter"><button type="button" class="mx-pcbtn" data-p="toggle" aria-label="' + esc(T('mx_play')) + '" id="mx-pbig">' + XPLAY + '</button></div>'   // ★ (2026-12-06 15:06, 406차 펜닐 요청) 가운데는 재생 단추만
            + '<div class="mx-pspin" id="mx-pspin"><div class="mx-spin"></div></div>'
            + '<div class="mx-pbottom">'
            + '<div class="mx-prow"><span id="mx-tcur">0:00</span><span class="mx-seekwrap" id="mx-seekwrap"><input type="range" class="mx-seek" id="mx-seek" min="0" max="1000" step="1" value="0" aria-label="' + esc(T('mx_seek')) + '">'
            + '<span class="mx-sprev" id="mx-sprev" hidden><img alt="" id="mx-sprev-img" hidden><span id="mx-sprev-t">0:00</span></span></span><span id="mx-tdur">0:00</span></div>'
            + '<div class="mx-prow">'
            + '<button type="button" class="mx-pbtn" data-p="toggle" id="mx-ptoggle" aria-label="' + esc(T('mx_play')) + '">' + XPLAY + '</button>'
            + '<button type="button" class="mx-pbtn mx-pskip" data-p="rew" aria-label="' + esc(T('mx_rew')) + '" title="' + esc(T('mx_rew')) + ' (←)">' + seekIco(true) + '</button>'
            + '<button type="button" class="mx-pbtn mx-pskip" data-p="fwd" aria-label="' + esc(T('mx_fwd')) + '" title="' + esc(T('mx_fwd')) + ' (→)">' + seekIco(false) + '</button>'
            + '<span class="mx-pvol"><button type="button" class="mx-pbtn" data-p="mute" id="mx-pmute" aria-label="' + esc(T('mx_mute')) + '">' + pico('vol') + '</button>'
            + '<input type="range" id="mx-vol" min="0" max="1" step="0.05" value="1" aria-label="' + esc(T('mx_volume')) + '"></span>'
            + '<span class="mx-gap"></span>'
            + '<button type="button" class="mx-pbtn wide" data-p="menu-sub" id="mx-bsub">' + pico('cc') + '<span id="mx-bsub-t">' + esc(T('mx_sub_off')) + '</span></button>'
            + '<button type="button" class="mx-pbtn" data-p="menu-set" id="mx-bset" aria-label="' + esc(T('mx_settings')) + '" title="' + esc(T('mx_settings')) + '">' + pico('cog') + '</button>'
            + '<button type="button" class="mx-pbtn" data-p="fs" aria-label="' + esc(T('mx_fullscreen')) + '" title="' + esc(T('mx_fullscreen')) + ' (F)">' + pico('fs') + '</button>'
            + '</div></div>'
            + '<div class="mx-pmenu" id="mx-pmenu" role="dialog" hidden></div>'
            + '<div class="mx-pinfo-box" id="mx-pinfo" role="dialog" aria-label="' + esc(T('mx_vinfo')) + '" hidden></div>'
            + '<div class="mx-pnext" id="mx-pnext" hidden></div>'
            + '</section>'
            + '<section class="mx-pafter"><div class="mx-pinfo"><h1>' + esc(title) + '</h1><span>' + esc(sub) + '</span>'
            + '</div>'   // ★ (2026-12-08 13:32, 467차 펜닐 요청 — 웹하드로 넘어가는 단추 없앰) [웹하드 플레이어로 열기] 뺌
            + (list.length > 1 ? '<h2 class="mx-h2">' + esc(it.is_series ? T('mx_col_eps') : T('mx_same_item')) + '</h2><div class="mx-plist">'
                + list.map((x) => '<a class="mx-ep' + (x.path === file ? ' on' : '') + '" href="' + esc(playHref(lib.id, it.key, x.path)) + '"' + (x.path === file ? ' aria-current="true"' : '') + '>'
                    + posterHtml(sid, { title: x.title, path: x.path }, { wide: true, img: x.thumb ? thumbUrl(sid, x.thumb, 400) : '' })
                    + '<span class="mx-et"><b>' + esc(x.title) + '</b><span>' + esc(x.size ? fmtSize(x.size) : baseName(x.path)) + '</span></span></a>').join('') + '</div>' : '')
            + '</section>';

        const box = $('#mx-player');
        const v = $('#mx-video');
        try { v.disableRemotePlayback = true; } catch (e) {}
        const E = {
            cframe: it.cframe || '',   // ★ (2026-12-09 00:42, 491차) 정한 장면(⚙ 메뉴의 '자동으로 되돌리기' 보이기)
            mode: '', want: 'auto', quality: 'original', offset: 0, dur: 0, hls: null, session: '', size: pl.size || 0,
            audio: null, tracks: null, mi: null, tried: {}, dead: false, hlsSeq: 0,
            subs: [], subIdx: -1, subSync: 0, subOn: true, subSize: 1.1, subBottom: 8, subList: [], subBase: '', subName: '', subSeq: 0, timers: [], lastSaved: -1, startAt: 0, seeking: false, nextTimer: 0, iosTrack: null, canSave: false
        };
        const curTime = () => E.offset + (v.currentTime || 0);
        {   // 자막 설정 읽기 — 탐색기(app.js 자막 조작)와 같은 칸·같은 기본값·같은 범위
            const n = (x, d) => { const f = parseFloat(x); return isFinite(f) ? f : d; };
            E.subSize = Math.max(0.6, Math.min(4, n(lsGet('subSize'), 1.1)));
            const sb = lsGet('subBottom');
            E.subBottom = Math.max(0, Math.min(40, sb !== null ? n(sb, 8) : (window.innerWidth <= 1024 ? 15 : 8)));
            E.subSync = Math.max(-30, Math.min(30, n(lsGet('subSyncOffset'), 0)));
            E.subOn = lsGet('fs_sub_on') !== '0';
            E.subBase = (file.split('/').pop() || '').replace(/\.[^.]*$/, '').toLowerCase().normalize('NFC');
        }
        const setMsg = (m) => { const el = $('#mx-pmsg'); if (!el) return; el.hidden = !m; el.innerHTML = m || ''; };
        const failMsg = () => setMsg(esc(T('mx_play_fail')));   // ★ (2026-12-08 13:32, 467차 펜닐 요청 — 웹하드로 넘어가는 단추 없앰) 실패 문구 뒤 웹하드 플레이어 링크 뺌
        const busy = (on) => { const el = $('#mx-pspin'); if (el) el.style.display = on ? '' : 'none'; };
        const stopUrl = (ses) => 'api.php?action=hls_stream&hls_action=stop&session=' + encodeURIComponent(ses || E.session) + '&storage_id=' + encodeURIComponent(sid) + '&path=' + encodeURIComponent(file);
        function detachMedia() {
            if (E.hls) { try { E.hls.destroy(); } catch (e) {} E.hls = null; }
            if (E.session) { const u = stopUrl(); E.session = ''; try { fetch(u, { keepalive: true, credentials: 'same-origin' }).catch(() => {}); } catch (e) {} }
        }
        // ★ (2026-12-06 16:15, 410차 재현·수정) 이어 보기 기록의 경로를 탐색기와 같은 모양('/' 로 시작 — 탐색기 목록의 경로)으로 — 종전엔 미디어는 '영화/a.mp4', 탐색기는 '/영화/a.mp4' 로
        //   따로 저장돼(서버는 경로를 글자 그대로 비교) 탐색기에서 보던 영상을 미디어에서 열면 처음부터였고, 미디어 홈 '이어 보기'에도 안 나왔음(반대도 같음)
        const vpPath = '/' + String(file).replace(/^\/+/, '');
        E.vpOld = vpPath !== file;   // 처음 저장할 때 종전 모양 기록을 한 번 지움(아래) — [처음부터]로 열어 읽지 않은 경우에도
        function saveProgress(beacon) {
            // ★ (2026-12-06 14:47, 405차 재현·수정) 영상이 실제로 재생을 시작하기 전(이어 볼 자리로 옮기기 전 0초)·재생 방식을 바꾸는 중엔 저장하지 않음 —
            //   종전엔 열자마자 나가거나 방식을 바꾸는 순간 0초가 저장돼(서버는 5초 미만이면 기록을 지움) 이어 보기가 사라졌음(재현: 41초 기록 → 열고 0.3초 만에 나가면 기록 없음)
            if (!E.canSave) return;
            const pos = curTime(), dur = E.dur;
            if (!(dur > 0) || !isFinite(pos)) return;
            if (!beacon && Math.abs(pos - E.lastSaved) < 3) return;
            E.lastSaved = pos;
            const data = { storage_id: sid, path: vpPath, size: E.size, pos: Math.round(pos * 10) / 10, dur: Math.round(dur * 10) / 10 };
            // 종전 모양('/' 없는 경로)의 기록이 있었으면 처음 저장할 때 한 번 지움(서버는 5초 미만이면 지움) — 남아 있으면 이 영상을 다 본 뒤 옛 위치가 '이어 보기'에 다시 나옴
            if (E.vpOld) { E.vpOld = false; api('video_progress_set', {}, 'POST', { storage_id: sid, path: file, size: E.size, pos: 0, dur: Math.round(dur * 10) / 10 }).catch(() => {}); }
            if (beacon && navigator.sendBeacon) {
                const fd = new FormData();
                Object.keys(data).forEach((k) => fd.append(k, data[k]));
                fd.append('csrf_token', MX.csrf || '');
                try { if (navigator.sendBeacon('api.php?action=video_progress_set', fd)) return; } catch (e) {}
            }
            api('video_progress_set', {}, 'POST', data).catch(() => {});
        }
        const MODE_LABEL = { direct: 'mx_mode_direct', ds: 'mx_mode_ds', hls: 'mx_mode_hls' };
        // ★ (2026-12-08 07:45, 457차 펜닐 요청 '탐색기처럼 재생 방식 배지') 제목 아래 글자였던 재생 방식을 탐색기와 같은 색 배지로
        //   일반 재생·원본 스트리밍 = 초록(▶, 코덱·해상도·크기), 변환 재생 = 주황(⚡, 화질·HW/SW 인코더). 조작 막대와 함께 보였다 숨음
        const ENC_NAME = { h264_nvenc: 'NVIDIA', h264_qsv: 'Intel', h264_amf: 'AMD', h264_videotoolbox: 'Apple', h264_vaapi: 'VAAPI', libx264: 'CPU', 'libx264 (CPU)': 'CPU' };
        function setMode(m) {
            E.mode = m;
            drawBadge();
        }
        function drawBadge() {
            const el = $('#mx-pmode');
            if (!el) return;
            const m = E.mode;
            let sub = '';
            if (m === 'hls') {
                const enc = String(E.enc || '');
                if (E.quality !== 'original') sub = E.quality;
                if (enc && enc !== 'unknown') sub += (sub ? ' · ' : '') + (/libx264/.test(enc) ? 'SW' : 'HW') + ' : ' + (ENC_NAME[enc] || enc);
            } else {
                const mi = E.mi || {};
                const size = Number(mi.file_size) || E.size || 0;
                sub = [String(mi.video_codec || '').toUpperCase(), mi.resolution || '', size > 0 ? fmtSize(size) : ''].filter(Boolean).join(' ');
            }
            el.className = 'mx-pbadge' + (m === 'hls' ? ' hls' : '');
            el.textContent = (m === 'hls' ? '⚡ ' : '▶ ') + T(MODE_LABEL[m] || 'mx_mode_direct');
            if (sub) { const sp = document.createElement('small'); sp.textContent = sub; el.appendChild(sp); }
            el.hidden = false;
        }
        async function ensureInfo() {   // 길이·음성 목록(transcode info=1) — 변환·음성 고르기에 필요할 때만
            if (E.tracks) return;
            try {
                const inf = await fetch('api.php?action=transcode&storage_id=' + encodeURIComponent(sid) + '&path=' + encodeURIComponent(file) + '&info=1', { credentials: 'same-origin' }).then((r) => r.json());
                if (inf && inf.duration > 0 && !(E.dur > 0 && E.mode === 'direct')) E.dur = Number(inf.duration);
                E.tracks = Array.isArray(inf && inf.audio_tracks) ? inf.audio_tracks : [];
                if (inf && typeof inf.encoder === 'string') { E.enc = inf.encoder; if (E.mode === 'hls') drawBadge(); }   // ★ (2026-12-08 07:45, 457차) 변환 인코더 — 탐색기 배지와 같은 값
            } catch (e) { E.tracks = []; }
        }
        async function attachHls(url, startRel, onFatal) {   // hls.js(또는 사파리 자체 HLS)로 붙이기
            const useNative = v.canPlayType('application/vnd.apple.mpegurl') && !(window.ManagedMediaSource || window.MediaSource);
            if (useNative) { v.src = url; if (startRel > 0) E.startAt = startRel; return true; }
            let H;
            try { H = await loadHlsJs(); } catch (e) { return false; }
            if (E.dead || !(H.isSupported && H.isSupported())) return false;
            const h = new H({ enableWorker: true, maxBufferLength: 30, maxMaxBufferLength: 120, backBufferLength: 10, startPosition: startRel > 0 ? startRel : -1,
                manifestLoadingTimeOut: 20000, levelLoadingTimeOut: 20000, fragLoadingTimeOut: 30000, manifestLoadingMaxRetry: 30, levelLoadingMaxRetry: 30, fragLoadingMaxRetry: 3,
                xhrSetup: (x) => { x.withCredentials = true; } });
            E.hls = h;
            h.on(H.Events.ERROR, (ev, data) => { if (data && data.fatal && E.hls === h) onFatal(data); });
            // ★ (2026-12-08 07:45, 457차) 변환 중 HW → SW 로 바뀌면(서버가 목록 응답 머리글 X-Current-Encoder 로 알림) 배지도 — 탐색기와 같은 방식
            h.on(H.Events.LEVEL_LOADED, (ev, data) => {
                try {
                    const x = data && data.networkDetails;
                    const enc = x && typeof x.getResponseHeader === 'function' ? x.getResponseHeader('X-Current-Encoder') : '';
                    if (enc && E.hls === h && E.mode === 'hls' && enc !== E.enc) { E.enc = enc; drawBadge(); }
                } catch (e) {}
            });
            h.loadSource(url);
            h.attachMedia(v);
            return true;
        }
        async function startDirect(at) {   // 일반 재생(원본 파일 그대로)
            saveProgress(true);   // 바꾸기 직전 자리를 남기고(처음 시작이면 아무것도 안 함) 새 방식이 재생될 때까지 저장 멈춤
            E.canSave = false;
            detachMedia();
            setMode('direct');
            E.offset = 0;
            E.startAt = at;
            v.src = fileUrl(sid, file, true);
            try { await v.play(); } catch (e) {}
        }
        async function startDs(at) {   // 원본 스트리밍 — 다시 인코딩하지 않고 키프레임 조각(서버 direct_stream, H.264·HEVC mp4)
            saveProgress(true);   // 바꾸기 직전 자리를 남기고(처음 시작이면 아무것도 안 함) 새 방식이 재생될 때까지 저장 멈춤
            E.canSave = false;
            detachMedia();
            setMode('ds');
            E.offset = 0;
            const ai = E.audio === null ? 0 : Math.max(0, (E.tracks || []).findIndex((x) => String(x.index) === String(E.audio)));
            const url = 'api.php?action=direct_stream&ds=playlist&storage_id=' + encodeURIComponent(sid) + '&path=' + encodeURIComponent(file) + '&a=' + ai;
            const ok = await attachHls(url, at, () => { if (!E.tried.ds) { E.tried.ds = true; fallbackFrom('ds'); } });
            if (!ok) { fallbackFrom('ds'); return; }
            try { await v.play(); } catch (e) {}
        }
        async function startHls(at) {   // 변환 재생(서버 실시간 변환 — 탐색기 스트리밍과 같은 hls_stream)
            const my = ++E.hlsSeq;
            saveProgress(true);   // 바꾸기 직전 자리를 남기고(처음 시작이면 아무것도 안 함) 새 방식이 재생될 때까지 저장 멈춤
            E.canSave = false;
            busy(true);
            detachMedia();
            setMode('hls');
            await ensureInfo();
            if (E.dead || my !== E.hlsSeq) return;
            const q = 'api.php?action=hls_stream&hls_action=start&storage_id=' + encodeURIComponent(sid) + '&path=' + encodeURIComponent(file)
                + (at > 0 ? '&seek=' + (Math.round(at * 10) / 10) : '') + (E.audio !== null ? '&audio=' + encodeURIComponent(E.audio) : '')
                + (E.quality !== 'original' ? '&quality=' + encodeURIComponent(E.quality) : '');
            let d = null;
            try { d = await fetch(q, { credentials: 'same-origin' }).then((r) => r.json()); } catch (e) {}
            if (E.dead || my !== E.hlsSeq) { if (d && d.session && d.session !== E.session) { try { fetch(stopUrl(d.session), { keepalive: true, credentials: 'same-origin' }).catch(() => {}); } catch (e) {} } return; }
            if (!d || !d.success || !d.playlist) { busy(false); failMsg(); return; }
            E.session = d.session;
            E.offset = at > 0 ? at : 0;
            const ok = await attachHls(d.playlist, 0, () => { busy(false); failMsg(); });
            if (!ok) { busy(false); failMsg(); return; }
            try { await v.play(); } catch (e) {}
        }
        function fallbackFrom(m) {   // 원본 스트리밍 실패 → 일반 재생(브라우저가 여는 형식) → 변환
            const t = curTime() || E.startAt || 0;
            if (m === 'ds' && E.mi && E.mi.can_play_native !== false && ['mp4', 'm4v', 'webm', 'mov', 'ogv'].includes(ext) && !E.tried.direct) startDirect(t);
            else startHls(t);
        }
        function autoMode() {   // 탐색기 미리보기의 판정을 옮김(app.js preview_decision)
            const mi = E.mi || {};
            const codec = String(mi.video_codec || '').toLowerCase();
            const hevcFast = ext === 'mp4' && codec === 'hevc' && hevcOk();
            const byCodec = mi.can_play_native === false && !hevcFast;
            const bySize = IS_MOBILE && (Number(mi.file_size) || E.size) > MOBILE_SIZE_LIMIT;
            const byAudio = IS_MOBILE && (parseInt(mi.audio_count, 10) || 0) >= 2;
            const fastOk = ext === 'mp4' && hlsCapable() && (codec === 'h264' || hevcFast);
            const byAcodec = !byCodec && !fastOk && acodecBad(mi.audio_codec);
            if (!mi.success) return ['mp4', 'm4v', 'webm', 'mov', 'ogv'].includes(ext) ? 'direct' : 'hls';
            if (byCodec || byAcodec || bySize || byAudio) return 'hls';
            if (fastOk) return 'ds';
            return ['mp4', 'm4v', 'webm', 'mov', 'ogv', 'mkv'].includes(ext) ? 'direct' : 'hls';
        }
        function startMode(m, at) {
            E.tried = {};
            if (m === 'ds') startDs(at); else if (m === 'direct') startDirect(at); else startHls(at);
        }
        function seekTo(t) {
            const dur = E.dur || 0;
            t = Math.max(0, dur ? Math.min(t, dur - 1) : t);
            if (E.mode === 'hls') {
                const rel = t - E.offset;
                let end = 0;
                try { if (v.seekable && v.seekable.length) end = v.seekable.end(v.seekable.length - 1); } catch (e) {}
                if (rel >= 0 && rel <= end - 1) v.currentTime = rel;
                else startHls(t);   // 아직 변환하지 않은 곳 — 그 자리부터 다시 변환
            } else {
                v.currentTime = t;
            }
            drawTime();
        }
        // --- 좌우 이동 표시(탐색기 App._seekFeedback 과 같은 규칙: 1.2초 안에 같은 쪽을 다시 누르면 쌓임, 반대쪽은 지움) ---
        function seekOsd(back, step) {
            const el = $(back ? '#mx-osd-l' : '#mx-osd-r'), other = $(back ? '#mx-osd-r' : '#mx-osd-l');
            if (!el) return;
            if (other && other._st) { other._st = null; other.classList.remove('show', 'again'); }
            // ★ (2026-12-06 15:06, 406차 펜닐 요청) 탐색기와 똑같이 — 글자는 '−10'·'+20'(초 없이), 0.35초 안에 다시 누르면 화살표 합쳐지는 움직임을 빠르게(data-chev=2)
            const now = performance.now();
            const st = el._st;
            const cont = !!(st && now < st.end);
            const gap = cont ? now - st.last : Infinity;
            const sum = (cont ? st.sum : 0) + (step || SEEK_STEP);
            el._st = { sum, last: now, end: now + 1200 };
            el.textContent = (back ? '−' : '+') + sum;
            el.setAttribute('data-chev', gap < 350 ? '2' : '1');
            el.classList.remove('show', 'again');
            void el.offsetWidth;
            el.classList.add('show');
            if (cont) el.classList.add('again');
        }
        const skip = (back, step) => { step = step || SEEK_STEP; seekTo(curTime() + (back ? -step : step)); seekOsd(back, step); };   // step: ←→ 키는 5초(KEY_STEP), 단추·두 번 톡은 10초
        // --- 화면 갱신 ---
        function drawTime() {
            const t = curTime(), d = E.dur || 0;
            $('#mx-tcur').textContent = fmtClock(t);
            $('#mx-tdur').textContent = d ? fmtClock(d) : '0:00';   // ★ (2026-12-06 23:31, 425차 펜닐 요청) 왼쪽 진행 시간 · 오른쪽 총 시간(탐색기 플레이어 '진행 / 총'과 같은 뜻) — 종전 오른쪽은 남은 시간(-)
            const sl = $('#mx-seek');
            if (!E.seeking) sl.value = d ? Math.round(t / d * 1000) : 0;
            let buf = 0;
            try { if (v.buffered && v.buffered.length) buf = E.offset + v.buffered.end(v.buffered.length - 1); } catch (e) {}
            if (d) { sl.style.setProperty('--p', (t / d * 100).toFixed(2) + '%'); sl.style.setProperty('--b', Math.min(100, buf / d * 100).toFixed(2) + '%'); }
            drawSub(t);
        }
        function drawPlay() {
            const paused = v.paused;
            const html = paused ? XPLAY : XPAUSE;
            $('#mx-ptoggle').innerHTML = html;
            $('#mx-ptoggle').setAttribute('aria-label', T(paused ? 'mx_play' : 'mx_pause'));
            $('#mx-pbig').innerHTML = html;
            box.classList.toggle('paused', paused);
        }
        // ★ (2026-12-06 15:33, 408차 펜닐 요청) 음량 표시 — 탐색기 플레이어(fs-video-skin.js showVolOsd)와 같게: 위쪽 가운데에 스피커 그림 + 퍼센트(음소거면 '음소거') 1초.
        //   음량 막대(마우스·터치·키보드), 스피커 단추, ↑↓ 키, M 키로 바꿀 때 띄움
        let volOsdT = 0;
        E.timers.push(() => clearTimeout(volOsdT));
        function showVolOsd() {
            const el = $('#mx-volosd');
            if (!el) return;
            const vv = v.muted ? 0 : (Number(v.volume) || 0);
            //   막대를 0 까지 내린 건 탐색기처럼 '0%'(이 화면은 0 이면 음소거도 같이 켜므로 음량이 0 보다 클 때만 '음소거')
            el.classList.remove('msg');
            el.innerHTML = pico(vv > 0 ? 'vol' : 'mute') + '<span>' + esc(v.muted && v.volume > 0 ? T('mx_muted') : Math.round(vv * 100) + '%') + '</span>';
            el.classList.add('on');
            clearTimeout(volOsdT);
            volOsdT = setTimeout(() => el.classList.remove('on'), 1000);
        }
        // 짧은 알림 — 음량 표시와 같은 자리·같은 상자(탐색기 showMsgOsd): 자막 바꿈·한 장면 이동
        function showMsg(text, opt) {
            opt = opt || {};
            const el = $('#mx-volosd');
            if (!el) return;
            el.textContent = '';
            if (opt.icon === 'cc') { const cc = document.createElement('b'); cc.className = 'mx-osd-cc' + (opt.off ? ' is-off' : ''); cc.textContent = 'CC'; el.appendChild(cc); }
            const sp = document.createElement('span');
            sp.textContent = String(text == null ? '' : text);
            el.appendChild(sp);
            el.classList.add('on', 'msg');
            clearTimeout(volOsdT);
            volOsdT = setTimeout(() => el.classList.remove('on'), Math.max(500, Math.min(5000, Number(opt.ms) || 1500)));
        }
        function drawVol() {
            $('#mx-pmute').innerHTML = pico(v.muted || v.volume === 0 ? 'mute' : 'vol');
            const vr = $('#mx-vol');
            vr.value = v.muted ? 0 : v.volume;
            vr.style.setProperty('--p', ((v.muted ? 0 : v.volume) * 100).toFixed(0) + '%');
        }
        function drawSub(t) {
            const el = $('#mx-subline');
            if (!el) return;
            if (E.subIdx < 0 || !E.subOn || !E.subs.length) { if (el.textContent) { el.textContent = ''; el.dataset.t = ''; } return; }
            const tt = t + E.subSync;   // 탐색기와 같은 방향: + 면 자막이 빨리
            const txt = E.subs.filter((c) => c.s <= tt && tt < c.e).map((c) => c.t).join('\n');
            if (el.dataset.t !== txt) { el.dataset.t = txt; el.textContent = txt; }
        }
        // 아이폰 기기 전체 화면(webkitEnterFullscreen)에는 화면 위 자막이 안 보여 — 같은 자막을 영상 자막 트랙으로도 넣어 둠(탐색기와 같은 방식)
        function iosSubTrack() {
            if (!IS_IOS || typeof v.addTextTrack !== 'function' || typeof window.VTTCue !== 'function') return;
            try {
                if (!E.iosTrack) E.iosTrack = v.addTextTrack('subtitles', T('mx_subtitles'), 'ko');
                const tr = E.iosTrack;
                while (tr.cues && tr.cues.length) tr.removeCue(tr.cues[0]);
                // 위치·싱크도 탐색기와 같게 — 자막 상자 아래끝을 (100 − 위치)% 에, 싱크는 cue 시각에서 뺌(app.js _injectCues)
                const line = Math.max(0, Math.min(100, 100 - E.subBottom));
                if (E.subIdx >= 0 && E.subOn) E.subs.forEach((c) => { const s = c.s - E.subSync - E.offset, e = c.e - E.subSync - E.offset; if (e > 0) { const vc = new VTTCue(Math.max(0, s), e, c.t); vc.line = line; vc.lineAlign = 'end'; vc.snapToLines = false; tr.addCue(vc); } });
                tr.mode = v.webkitDisplayingFullscreen ? 'showing' : 'hidden';
            } catch (e) {}
        }
        // ★ (2026-12-06 15:54, 409차) 자막 고르기를 탐색기처럼 — 켜짐·꺼짐은 따로 기억('fs_sub_on', 끄면 자막 파일은 둔 채 숨김), 파일을 고르면 그 언어를 기억('fs_sub_lang'),
        //   바꿀 때 화면 위쪽에 짧은 알림(자막: 이름 / 자막 꺼짐). 빠르게 여러 번 고르면 마지막 것만
        function subLabel() {
            const s = E.subList[E.subIdx];
            const lm = s ? s.name.match(/\.([a-z]{2,3})\.[a-z0-9]+$/i) : null;
            $('#mx-bsub-t').textContent = (s && E.subOn) ? (lm ? lm[1].toUpperCase() + ' · ' : '') + s.ext.toUpperCase() : T('mx_sub_off');
        }
        async function chooseSub(i, manual) {
            if (i < 0) {
                const was = E.subOn;
                E.subOn = false;
                if (manual) { lsSet('fs_sub_on', '0'); if (was && E.subs.length) showMsg(T('mx_sub_osd_offed'), { icon: 'cc', off: true }); }
                subLabel(); drawSub(curTime()); iosSubTrack();
                return;
            }
            const s = E.subList[i];
            if (!s) return;
            if (manual) {
                E.subOn = true;
                lsSet('fs_sub_on', null);
                lsSet('fs_sub_lang', subLangOf(s.name, E.subBase) || null);
            }
            if (E.subIdx !== i || !E.subs.length) {
                const seq = ++E.subSeq;
                let cues = null;
                try {
                    const buf = await fetch(fileUrl(sid, s.path, true), { credentials: 'same-origin' }).then((r) => { if (!r.ok) throw new Error(r.status); return r.arrayBuffer(); });
                    cues = parseSub(decodeSub(buf), s.ext === 'sami' ? 'smi' : s.ext);
                } catch (e) { cues = null; }
                if (E.dead || seq !== E.subSeq) return;
                if (!cues) { toast(T('mx_sub_fail'), true); return; }
                E.subs = cues;
                E.subIdx = i;
                E.subName = s.name;
                if (!cues.length) toast(T('mx_sub_empty'), true);
            }
            subLabel(); drawSub(curTime()); iosSubTrack();
            if (manual && E.subs.length) showMsg(T('mx_sub_osd') + ': ' + s.name, { icon: 'cc' });
            if (!manual && E.subs.length) armSubNotice();
        }
        // 처음 자막을 붙였으면 재생이 시작될 때 한 번 '자막: 이름'(꺼져 있으면 '자막 있음(꺼짐): 이름') — 탐색기 _armSubNotice 와 같음
        function armSubNotice() {
            if (E.subNoticed) return;
            E.subNoticed = true;
            const show = () => { if (!E.dead && E.subs.length) showMsg((E.subOn ? T('mx_sub_osd') : T('mx_sub_osd_off')) + ': ' + E.subName, { icon: 'cc', off: !E.subOn, ms: 1500 }); };
            if (!v.paused && !v.ended && v.readyState >= 3) show();
            else v.addEventListener('playing', show, { once: true });
        }
        // 자막 크기·위치 그리기 — 탐색기처럼 크기는 1.1 배가 기본(16px 기준), 위치는 영상 아래에서 % . 조작 막대가 보일 때는 겹치는 만큼만 올림(fs-video-skin.js --fsvs-sub-raise 와 같은 계산)
        function applySub() {
            const el = $('#mx-subline');
            if (!el) return;
            el.style.setProperty('font-size', (Math.round(E.subSize * 160) / 10) + 'px', 'important');
            el.style.setProperty('bottom', E.subBottom + '%', 'important');
            subRaise();
        }
        function subRaise() {
            try {
                const bar = box.querySelector('.mx-pbottom');
                if (!bar) return;
                const br = box.getBoundingClientRect(), barR = bar.getBoundingClientRect();
                const subBottom = br.bottom - E.subBottom / 100 * box.clientHeight;
                const raise = Math.max(0, Math.min(barR.height, Math.round(subBottom - barR.top + 4)));
                box.style.setProperty('--mx-sub-raise', raise + 'px');
            } catch (e) {}
        }
        function subStep(k, d) {
            if (k === 'size') { E.subSize = Math.max(0.6, Math.min(4, Math.round((E.subSize + 0.1 * d) * 10) / 10)); lsSet('subSize', E.subSize); }
            else if (k === 'pos') { E.subBottom = Math.max(0, Math.min(40, E.subBottom + 2 * d)); lsSet('subBottom', E.subBottom); }
            else if (k === 'sync') { E.subSync = d === 0 ? 0 : Math.max(-30, Math.min(30, Math.round((E.subSync + 0.5 * d) * 10) / 10)); lsSet('subSyncOffset', E.subSync); }
            applySub(); drawSub(curTime()); iosSubTrack();
        }
        function menuRow(attr, label, on, extra) { return '<button type="button" ' + attr + ' aria-pressed="' + !!on + '"><span>' + esc(label) + '</span>' + (extra ? '<small>' + esc(extra) + '</small>' : '') + '</button>'; }
        async function openMenu(kind, keep) {
            const m = $('#mx-pmenu');
            $('#mx-pinfo').hidden = true;
            if (!keep && !m.hidden && m.dataset.kind === kind) { m.hidden = true; return; }
            m.dataset.kind = kind;
            let h = '';
            if (kind === 'sub') {
                // ★ (2026-12-06 15:54, 409차) 탐색기 ⚙ '자막 설정'과 같은 항목 — 크기(%)·위치(%)·싱크(±0.5초, + 면 자막 빨리)·싱크 0초로
                const subOff = !E.subOn || E.subIdx < 0;
                const stepRow = (k, label, val) => '<div class="mx-pm-row"><span>' + esc(label) + '</span><span class="mx-pm-seg"><button type="button" data-sst="' + k + ':-1" aria-label="' + esc(label) + ' −">−</button>'
                    + '<b>' + esc(val) + '</b><button type="button" data-sst="' + k + ':1" aria-label="' + esc(label) + ' +">+</button></span></div>';
                h = '<b>' + esc(T('mx_subtitles')) + '</b><div class="mx-pm-list">' + menuRow('data-sub="-1"', T('mx_sub_off'), subOff)
                    + E.subList.map((x, i) => menuRow('data-sub="' + i + '"', x.name, !subOff && E.subIdx === i)).join('') + '</div>'
                    + (E.subList.length ? '' : '<span class="mx-pm-hint">' + esc(T('mx_no_subs')) + '</span>')
                    + stepRow('size', T('mx_sub_size'), Math.round(E.subSize * 100) + '%')
                    + stepRow('pos', T('mx_sub_pos'), Math.round(E.subBottom) + '%')
                    + stepRow('sync', T('mx_sub_sync'), (E.subSync > 0 ? '+' : '') + E.subSync.toFixed(1) + T('mx_sec'))
                    + '<div class="mx-pm-list"><button type="button" data-sst="sync:0"><span>↺ ' + esc(T('mx_sync_reset')) + '</span></button></div>';
            } else {
                if (E.tracks === null) { m.hidden = false; m.innerHTML = '<div class="mx-spin" style="margin:8px auto"></div>'; await ensureInfo(); if (E.dead || m.dataset.kind !== kind) return; }
                const tracks = E.tracks || [];
                const curA = E.audio === null ? (tracks[0] ? String(tracks[0].index) : '') : String(E.audio);
                // ★ (2026-12-06 15:23, 407차 펜닐 요청) 동영상 정보(ⓘ)는 위 막대 단추 대신 ⚙ 설정 맨 위 항목으로(누르면 설정을 닫고 정보 창, I 키는 그대로)
                h = '<div class="mx-pm-list"><button type="button" class="mx-pm-act" data-p="info">' + pico('info') + '<span>' + esc(T('mx_vinfo')) + '</span><small>I</small></button>'
                    // ★ (2026-12-09 00:41, 491차 펜닐 요청 '재생중에 원하는 위치를 썸네일로') 관리자만 — 지금 보이는 장면을 목록·상세 그림으로, 정해 두었으면 자동으로 되돌리기
                    + (S.isAdmin ? '<button type="button" class="mx-pm-act" data-p="frame-set">' + pico('photo') + '<span>' + esc(T('mx_frame_set')) + '</span></button>'
                        + (E.cframe ? '<button type="button" class="mx-pm-act" data-p="frame-clear">' + pico('refresh') + '<span>' + esc(T('mx_frame_clear')) + '</span></button>' : '') : '')
                    + '</div>'
                    + '<b>' + esc(T('mx_play_mode')) + '</b><div class="mx-pm-list">'
                    + menuRow('data-mode="auto"', T('mx_mode_auto'), E.want === 'auto', E.want === 'auto' ? T(MODE_LABEL[E.mode] || 'mx_mode_direct') : '')
                    + menuRow('data-mode="direct"', T('mx_mode_direct'), E.want === 'direct', T('mx_mode_direct_d'))
                    + (ext === 'mp4' && hlsCapable() ? menuRow('data-mode="ds"', T('mx_mode_ds'), E.want === 'ds', T('mx_mode_ds_d')) : '')
                    + menuRow('data-mode="hls"', T('mx_mode_hls'), E.want === 'hls', T('mx_mode_hls_d')) + '</div>'
                    + '<b>' + esc(T('mx_quality')) + '</b><div class="mx-pm-list mx-pm-grid">'
                    + QUALITIES.map((q) => menuRow('data-q="' + q + '"', q === 'original' ? T('mx_q_original') : q, E.quality === q)).join('') + '</div>'
                    + '<span class="mx-pm-hint">' + esc(T('mx_quality_hint')) + '</span>'
                    + (tracks.length > 1 ? '<b>' + esc(T('mx_audio')) + '</b><div class="mx-pm-list">' + tracks.map((tr, i) => menuRow('data-aud="' + esc(tr.index) + '"',
                        (tr.title || tr.language || '#' + (i + 1)), curA === String(tr.index), [tr.codec ? String(tr.codec).toUpperCase() : '', tr.channels ? (/^\d+$/.test(String(tr.channels)) ? tr.channels + 'ch' : String(tr.channels)) : ''].filter(Boolean).join(' · '))).join('') + '</div>' : '')
                    + '<b>' + esc(T('mx_speed')) + '</b><div class="mx-pm-list mx-pm-grid">' + SPEEDS.map((x) => menuRow('data-spd="' + x + '"', x + '×', v.playbackRate === x)).join('') + '</div>';
            }
            m.innerHTML = h;
            m.hidden = false;
        }
        // --- 동영상 정보(ⓘ) — 탐색기와 같은 서버 정보(media_detail) + 재생 상태(1초마다) ---
        let infoTimer = 0;
        const groupsHtml = (groups) => (groups || []).filter((g) => g && Array.isArray(g.rows) && g.rows.length).map((g) => '<div class="mx-vi-g"><b>' + esc(g.title) + '</b><dl>'
            + g.rows.map((r) => '<dt>' + esc(r.k) + '</dt><dd>' + esc(r.v) + '</dd>').join('') + '</dl></div>').join('');
        const liveRows = () => {
            const rows = [{ k: T('mx_play_mode'), v: T(MODE_LABEL[E.mode] || 'mx_mode_direct') + (E.mode === 'hls' ? ' · ' + (E.quality === 'original' ? T('mx_q_original') : E.quality) : '') }];
            if (v.videoWidth) rows.push({ k: T('mx_vi_decoded'), v: v.videoWidth + ' × ' + v.videoHeight });
            rows.push({ k: T('mx_vi_pos'), v: fmtClock(curTime()) + ' / ' + fmtClock(E.dur) });
            try { let a = 0; const b = v.buffered; for (let i = 0; i < b.length; i++) if (b.start(i) <= v.currentTime + 0.5 && b.end(i) > v.currentTime) a = Math.max(a, b.end(i) - v.currentTime); rows.push({ k: T('mx_vi_buffer'), v: a.toFixed(1) + T('mx_sec') }); } catch (e) {}
            try { const q = v.getVideoPlaybackQuality && v.getVideoPlaybackQuality(); if (q && q.totalVideoFrames) rows.push({ k: T('mx_vi_dropped'), v: q.droppedVideoFrames + ' / ' + q.totalVideoFrames }); } catch (e) {}
            rows.push({ k: T('mx_speed'), v: (v.playbackRate || 1) + '×' });
            rows.push({ k: T('mx_volume'), v: v.muted ? T('mx_mute') : Math.round((v.volume || 0) * 100) + '%' });
            return rows;
        };
        async function openInfo() {
            const b = $('#mx-pinfo');
            $('#mx-pmenu').hidden = true;
            if (!b.hidden) { b.hidden = true; clearInterval(infoTimer); return; }
            b.hidden = false;
            b.innerHTML = '<div class="mx-vi-head"><b>' + esc(T('mx_vinfo')) + '</b><button type="button" class="mx-pbtn" data-p="info-x" aria-label="' + esc(T('mx_m_close')) + '">' + ico('x') + '</button></div><div class="mx-vi-body"><div class="mx-spin" style="margin:10px auto"></div></div>';
            let r = null;
            try { r = await api('media_detail', { storage_id: sid, path: file }); } catch (e) {}
            if (E.dead || b.hidden) return;
            const note = !r || !r.success ? ((r && r.error) || T('mx_vi_fail')) : (!r.supported ? T('mx_vi_fail') : (r.note || ''));
            const groups = (r && r.success && r.supported) ? (r.groups || []) : [];
            const body = b.querySelector('.mx-vi-body');
            body.innerHTML = (note ? '<p class="mx-pm-hint">' + esc(note) + '</p>' : '') + groupsHtml(groups) + '<div id="mx-vi-live"></div>';
            const live = () => { const el = $('#mx-vi-live'); if (!el || b.hidden) { clearInterval(infoTimer); return; } el.innerHTML = groupsHtml([{ title: T('mx_vi_live'), rows: liveRows() }]); };
            live();
            clearInterval(infoTimer);
            infoTimer = setInterval(live, 1000);
        }
        // --- 재생바 장면 미리보기 — ★ (2026-12-06 15:54, 409차 펜닐 요청) 탐색기 플레이어(fs-video-skin.js spShow·spPump·spBatchPump·spKeysEnsure)와 같은 규칙 ---
        //   · 구간 간격: 2분 이하 1초 · 5분 이하 2초 · 30분 이하 5초 · 그 이상 10초. 10분 이하는 서버 정확 탐색(a=1)
        //   · 10분 넘는 mp4·m4v·mov 는 키프레임마다 한 장(video_keytimes) — 같은 그림이 이어지거나 사이 장면을 건너뛰지 않게
        //   · 처음 보일 때 영상 전체에 고르게 최대 150구간을 미리 받기 — 20장씩 묶어(video_frames, 서버 ffmpeg 1번) → 못 한 것은 한 장씩(video_frame)
        //   · 받는 것은 한 번에 하나, 사용자가 올린 자리 먼저, 영상이 이동·받는 중이면 미리 받기는 0.7초 쉼, 없으면 받은 것 중 가장 가까운 장면을 바로
        //   · 변환 재생도 어느 자리든 그 자리부터 다시 변환해 갈 수 있으므로(seekTo) 탐색기의 '갈 수 있는 곳만' 조건은 늘 참
        const SP = { on: false };
        const spLoader = new Image();
        spLoader.decoding = 'async';
        const spDone = new Map(), spFailed = new Set(), spReady = [], spSingle = [];
        let spLoadingKey = null, spWant = null, spShownKey = null, spCurKey = null, spQueue = null, spQueueDur = 0, spQueueMode = 's', spAcc = false;
        let spRetryTimer = null, spBatchTimer = null, spBatchBusy = false, spBusyRun = 0, spK = null, spKLoading = null, spKLoadAt = 0, spLastShow = null;
        const spQs = 'storage_id=' + encodeURIComponent(sid) + '&path=' + encodeURIComponent(file);
        const frameUrl = (sec) => 'api.php?action=video_frame&' + spQs + '&t=' + Math.max(0, Math.floor(sec || 0)) + (spAcc ? '&a=1' : '');
        const framesUrl = (secs) => 'api.php?action=video_frames&' + spQs + '&ts=' + secs.map((x) => Math.max(0, Math.floor(x || 0))).join(',') + (spAcc ? '&a=1' : '');
        const keyTimesUrl = () => (/\.(mp4|m4v|mov)$/i.test(file) ? 'api.php?action=video_keytimes&' + spQs : null);
        const spDisplay = (key) => {
            const u = spDone.get(key), img = $('#mx-sprev-img');
            if (!u || !img) return;
            if (spShownKey !== key) { img.src = u; spShownKey = key; }
            img.hidden = false;
        };
        const spNearest = (key) => { let best = null, bd = Infinity; for (const k of spDone.keys()) { const dd = Math.abs(k - key); if (dd < bd) { bd = dd; best = k; } } return best; };
        const spRefresh = () => {
            if (!SP.on || spCurKey === null) return;
            if (spDone.has(spCurKey)) spDisplay(spCurKey);
            else { const n = spNearest(spCurKey); if (n !== null) spDisplay(n); }
        };
        const spBitRev = (keys, d, mode) => {
            let bits = 0; while ((1 << bits) < keys.length) bits++;
            const rev = (i) => { let r = 0; for (let b = 0; b < bits; b++) if (i & (1 << b)) r |= 1 << (bits - 1 - b); return r; };
            spQueue = keys.map((k, i) => [rev(i), k]).sort((a, b) => a[0] - b[0]).map((x) => x[1]);
            spQueueDur = Math.round(d);
            spQueueMode = mode;
        };
        const spBuildQueue = (d, step) => {
            const n = Math.max(1, Math.min(150, Math.ceil(d / step)));
            const keys = [];
            for (let i = 0; i < n; i++) { const k = Math.floor(((i + 0.5) * d / n) / step) * step; if (keys[keys.length - 1] !== k) keys.push(k); }
            spBitRev(keys, d, 's');
        };
        const spBuildQueueKeys = (kk, d) => {
            const all = kk.r, n = Math.min(150, all.length), keys = [];
            for (let i = 0; i < n; i++) { const k = all[Math.min(all.length - 1, Math.floor((i + 0.5) * all.length / n))]; if (keys[keys.length - 1] !== k) keys.push(k); }
            spBitRev(keys, d, 'k');
        };
        const spKeysEnsure = () => {
            const u = keyTimesUrl();
            if (!u || typeof fetch !== 'function') return null;
            if (spK && spK.url === u) return spK.ok ? spK : null;
            if (spKLoading === u) return null;
            spKLoading = u; spKLoadAt = Date.now();
            fetch(u, { credentials: 'same-origin', cache: 'no-store' })
                .then((r) => (r.ok ? r.json() : null))
                .then((j) => {
                    if (E.dead || spKLoading !== u) return;
                    spKLoading = null;
                    spK = { url: u, ok: false };
                    if (!j || !j.ok || !Array.isArray(j.keys)) return;
                    const ks = j.keys.map(Number).filter((x) => isFinite(x) && x >= 0).sort((a, b) => a - b);
                    const t = [], r = [];
                    for (let i = 0; i < ks.length; i++) {
                        const sx = Math.ceil(ks[i] - 0.001);
                        const nx = (i + 1 < ks.length) ? ks[i + 1] : Infinity;
                        if (sx + 0.01 >= nx) continue;
                        if (r.length && sx <= r[r.length - 1]) continue;
                        t.push(ks[i]); r.push(sx);
                    }
                    if (t.length < 2) return;
                    spK = { url: u, ok: true, d: Number(j.d) || 0, t, r };
                    spCurKey = null;
                    try { const d0 = E.dur || 0; if (d0 > 600 && (!spK.d || Math.abs(spK.d - d0) < 3)) spBuildQueueKeys(spK, d0); else spQueueMode = ''; } catch (e) { spQueueMode = ''; }
                    try { if (SP.on && spLastShow) spShow(spLastShow[0], spLastShow[1]); } catch (e) {}
                })
                .catch(() => { if (spKLoading === u) { spKLoading = null; spK = { url: u, ok: false }; } });
            return null;
        };
        const spMediaBusy = () => { try { return !!(v.seeking || (!v.paused && !v.ended && v.readyState < 3)); } catch (e) { return false; } };
        const spPump = () => {   // 사용자가 보는 구간 → 묶음으로 준비된 것 → 한 장씩 할 것
            if (E.dead || spLoadingKey !== null) return;
            let key = null;
            if (spWant !== null && !spDone.has(spWant)) key = spWant;
            spWant = null;
            while (key === null && spReady.length) { const k = spReady.shift(); if (!spDone.has(k)) key = k; }
            while (key === null && spSingle.length) { const k = spSingle.shift(); if (!spDone.has(k) && !spFailed.has(k)) key = k; }
            if (key === null) return;
            spLoadingKey = key;
            spLoader.src = frameUrl(key);
        };
        const spBatchPump = () => {   // 묶음 미리 받기 — 하나씩(응답이 오면 다음)
            if (E.dead || spBatchBusy || !spQueue) return;
            if (spMediaBusy()) { if (!spBatchTimer) spBatchTimer = setTimeout(() => { spBatchTimer = null; spBatchPump(); }, 700); return; }
            if (spKLoading && Date.now() - spKLoadAt < 2000) { if (!spBatchTimer) spBatchTimer = setTimeout(() => { spBatchTimer = null; spBatchPump(); }, 200); return; }
            const keys = [];
            while (keys.length < 20 && spQueue.length) {
                const k = spQueue.shift();
                if (!spDone.has(k) && !spFailed.has(k) && spReady.indexOf(k) < 0 && spSingle.indexOf(k) < 0) keys.push(k);
            }
            if (!keys.length) return;
            if (typeof fetch !== 'function') { spSingle.push(...keys); spPump(); return; }
            spBatchBusy = true;
            let bz = false;
            fetch(framesUrl(keys), { credentials: 'same-origin', cache: 'no-store' })
                .then((r) => { bz = r.status === 503; return r.json(); })
                .then((j) => {
                    if (E.dead) return;
                    const arr = (x) => (Array.isArray(x) ? x.map(Number).filter((y) => isFinite(y)) : []);
                    const ok = arr(j.ok), fail = arr(j.fail), fb = arr(j.fallback), left = arr(j.left);
                    ok.forEach((x) => { if (!spDone.has(x)) spReady.push(x); });
                    fail.forEach((x) => spFailed.add(x));
                    spSingle.push(...fb);
                    if (left.length) spQueue.unshift(...left);
                    const seen = new Set([...ok, ...fail, ...fb, ...left]);
                    keys.forEach((x) => { if (!seen.has(x)) spSingle.push(x); });
                    bz = bz || !!j.busy;
                })
                .catch(() => { if (!E.dead) spSingle.push(...keys); })
                .then(() => {
                    spBatchBusy = false;
                    if (E.dead) return;
                    spBusyRun = bz ? spBusyRun + 1 : 0;
                    spPump();
                    spBatchTimer = setTimeout(() => { spBatchTimer = null; spBatchPump(); }, bz ? (spBusyRun >= 10 ? 5000 : 1000) : 0);
                });
        };
        function spShow(ratio, clientX) {
            spLastShow = [ratio, clientX];
            const wrap = $('#mx-seekwrap'), pv = $('#mx-sprev');
            const d = E.dur || 0;
            if (!wrap || !pv || !(d > 0)) return spHide();
            const tt = Math.min(ratio * d, Math.max(0, d - 0.5));
            $('#mx-sprev-t').textContent = fmtClock(tt);
            if (!SP.on) { pv.hidden = false; SP.on = true; }
            const r = wrap.getBoundingClientRect(), w = pv.offsetWidth || 0;
            let x = clientX - r.left;
            if (w && r.width > w) x = Math.max(w / 2, Math.min(r.width - w / 2, x));   // 재생바 밖으로 넘치지 않게
            pv.style.left = x + 'px';
            const step = d <= 120 ? 1 : (d <= 300 ? 2 : (d <= 1800 ? 5 : 10));
            spAcc = d <= 600;
            let key = Math.floor(tt / step) * step;
            const kk = spAcc ? null : spKeysEnsure();
            const useK = !!(kk && (!kk.d || Math.abs(kk.d - d) < 3));
            if (useK) {
                let lo = 0, hi = kk.t.length - 1, bi = 0;
                while (lo <= hi) { const mid = (lo + hi) >> 1; if (kk.t[mid] <= tt + 0.001) { bi = mid; lo = mid + 1; } else hi = mid - 1; }
                key = kk.r[bi];
            }
            if (spQueue === null || spQueueDur !== Math.round(d) || spQueueMode !== (useK ? 'k' : 's')) { if (useK) spBuildQueueKeys(kk, d); else spBuildQueue(d, step); }
            const entered = key !== spCurKey;
            spCurKey = key;
            spRefresh();
            if (entered && !spDone.has(key) && spLoadingKey !== key) spWant = key;
            spPump();
            spBatchPump();
        }
        const spMove = (clientX) => {
            const wrap = $('#mx-seekwrap');
            if (!wrap) return;
            const r = wrap.getBoundingClientRect();
            spShow(Math.min(1, Math.max(0, (clientX - r.left) / (r.width || 1))), clientX);
        };
        function spHide() { if (!SP.on) return; SP.on = false; const pv = $('#mx-sprev'); if (pv) pv.hidden = true; }
        // --- 한 장면 이동(, .) — 탐색기 frameStep 과 같음: 멈추고 한 장면(실제 장면 간격을 재생 중에 재서, 모르면 1/30초), 스트리밍은 받아 둔 곳만 ---
        let frameDur = 0, rvfcId = 0, rvfcPrev = null;
        const rvfcTick = (now, md) => {
            try {
                if (rvfcPrev && md && md.presentedFrames === rvfcPrev.presentedFrames + 1) {
                    const dd = md.mediaTime - rvfcPrev.mediaTime;
                    if (dd > 0.004 && dd < 0.2) frameDur = frameDur ? (frameDur * 0.8 + dd * 0.2) : dd;
                }
                rvfcPrev = md ? { presentedFrames: md.presentedFrames, mediaTime: md.mediaTime } : null;
            } catch (e) {}
            if (!E.dead && typeof v.requestVideoFrameCallback === 'function' && v.isConnected) rvfcId = v.requestVideoFrameCallback(rvfcTick);
        };
        if (typeof v.requestVideoFrameCallback === 'function') rvfcId = v.requestVideoFrameCallback(rvfcTick);
        function frameStep(dir) {
            try {
                if (!v.paused) v.pause();
                const step = frameDur || (1 / 30);
                let t2 = v.currentTime + dir * step;
                const d = v.duration;
                if (isFinite(d) && d > 0) t2 = Math.min(d, t2);
                t2 = Math.max(0, t2);
                if (E.mode === 'hls' || E.mode === 'ds') {
                    let ok = false;
                    const br = v.buffered;
                    for (let i = 0; i < br.length; i++) { if (t2 >= br.start(i) && t2 <= br.end(i)) { ok = true; break; } }
                    if (!ok) { showMsg(T('mx_frame_na')); return; }
                }
                v.currentTime = t2;
                const ss = Math.max(0, E.offset + t2);
                showMsg(T(dir < 0 ? 'mx_frame_prev' : 'mx_frame_next') + ' ' + fmtClock(ss) + '.' + String(Math.floor((ss % 1) * 100)).padStart(2, '0'));
            } catch (e) {}
        }
        // --- 화면 꺼짐 방지(Wake Lock) — 탐색기 _acquireMediaWakeLock 과 같음: 재생 중에만, 기다리는 사이 멈췄으면 바로 풂, 탭으로 돌아오면 다시 ---
        let wakeLock = null;
        async function wlGet() {
            if (!('wakeLock' in navigator) || wakeLock) return;
            try {
                const l = await navigator.wakeLock.request('screen');
                if (E.dead || v.paused || wakeLock) { try { l.release(); } catch (e) {} return; }
                wakeLock = l;
                l.addEventListener('release', () => { if (wakeLock === l) wakeLock = null; });
            } catch (e) {}   // 절전 모드·권한 거부 등 — 조용히 넘어감
        }
        function wlFree() { const l = wakeLock; wakeLock = null; if (l) { try { l.release(); } catch (e) {} } }
        // --- 이벤트 ---
        const on = (el, ev, fn, opt) => { el.addEventListener(ev, fn, opt); E.timers.push(() => el.removeEventListener(ev, fn, opt)); };
        on(spLoader, 'load', () => { const key = spLoadingKey; spLoadingKey = null; if (key !== null) { spDone.set(key, spLoader.src); spRefresh(); } spPump(); });
        on(spLoader, 'error', () => {
            const key = spLoadingKey; spLoadingKey = null;
            if (key !== null) spFailed.add(key);
            clearTimeout(spRetryTimer);
            spRetryTimer = setTimeout(() => { spRetryTimer = null; spPump(); }, 300);   // 바쁨(503)일 수 있어 잠깐 쉬고 다음
        });
        on($('#mx-sprev-img'), 'error', () => { const img = $('#mx-sprev-img'); if (img) img.hidden = true; spShownKey = null; });
        on(v, 'play', wlGet);
        on(v, 'pause', wlFree);
        on(v, 'ended', wlFree);
        on(document, 'visibilitychange', () => { if (document.visibilityState === 'visible' && !v.paused) wlGet(); });
        on(window, 'resize', subRaise);
        on(document, 'fullscreenchange', () => setTimeout(subRaise, 50));
        if (typeof ResizeObserver === 'function') { const ro = new ResizeObserver(() => subRaise()); ro.observe(box); E.timers.push(() => { try { ro.disconnect(); } catch (e) {} }); }
        on(v, 'loadedmetadata', () => {
            if (E.mode !== 'hls' && isFinite(v.duration) && v.duration > 0) E.dur = v.duration;
            if (E.startAt > 0 && E.mode !== 'hls' && E.startAt < (E.dur || 0) - 5) v.currentTime = E.startAt;
            E.startAt = 0;
            drawTime();
            iosSubTrack();
        });
        on(v, 'timeupdate', drawTime);
        on(v, 'play', drawPlay);
        on(v, 'pause', () => { drawPlay(); saveProgress(false); });
        on(v, 'waiting', () => busy(true));
        on(v, 'playing', () => { busy(false); setMsg(''); if (!E.startAt) E.canSave = true; });   // 이어 볼 자리로 옮긴 뒤(startAt 을 쓴 뒤)부터 저장
        on(v, 'canplay', () => busy(false));
        on(v, 'volumechange', drawVol);
        on(v, 'webkitbeginfullscreen', () => { if (E.iosTrack) E.iosTrack.mode = (E.subIdx >= 0 && E.subOn) ? 'showing' : 'hidden'; });
        on(v, 'webkitendfullscreen', () => { if (E.iosTrack) E.iosTrack.mode = 'hidden'; });
        on(v, 'error', () => {
            if (E.dead) return;
            if (E.mode === 'direct' && !E.tried.direct) { E.tried.direct = true; startHls(curTime() || E.startAt || 0); return; }   // 브라우저가 못 여는 코덱 — 변환으로
            if (E.hls) return;   // hls.js 오류는 attachHls 에서 처리
            busy(false);
            failMsg();
        });
        on(v, 'ended', () => {
            if (E.mode === 'hls' && E.dur && curTime() < E.dur - 5) return;
            saveProgress(false);
            if (!next) return;
            let n = 5;
            const el = $('#mx-pnext');
            const tick = () => {
                if (E.dead) return;
                el.hidden = false;
                el.innerHTML = '<span>' + esc(T('mx_next_in', { n })) + '</span><b>' + esc(next.title) + '</b><span class="mx-pm-seg"><a class="mx-btn primary" href="' + esc(playHref(lib.id, it.key, next.path)) + '">' + esc(T('mx_play')) + '</a><button type="button" class="mx-btn" data-p="cancel-next">' + esc(T('mx_m_cancel')) + '</button></span>';
                if (n-- <= 0) { location.hash = playHref(lib.id, it.key, next.path); return; }
                E.nextTimer = setTimeout(tick, 1000);
            };
            tick();
        });
        const seek = $('#mx-seek');
        on(seek, 'input', (e) => { E.seeking = true; const d = E.dur || 0; $('#mx-tcur').textContent = fmtClock(seek.value / 1000 * d); seek.style.setProperty('--p', (seek.value / 10).toFixed(1) + '%');
            const r = $('#mx-seekwrap').getBoundingClientRect(); spMove(r.left + r.width * seek.value / 1000); });
        on(seek, 'change', () => { E.seeking = false; seekTo(seek.value / 1000 * (E.dur || 0)); if (matchMedia('(hover: none)').matches) spHide(); });
        on(seek, 'mousemove', (e) => spMove(e.clientX));
        on(seek, 'mouseleave', spHide);
        on(seek, 'touchend', () => setTimeout(spHide, 400), { passive: true });
        on($('#mx-vol'), 'input', (e) => { v.volume = Number(e.target.value); v.muted = v.volume === 0; vprefSave({ v: Math.round(v.volume * 100) / 100, m: v.muted }); showVolOsd(); });
        let idleT = 0;
        // ★ (2026-12-08 08:12, 459차 펜닐 요청 '탐색기 동영상과 똑같이') 조작 막대 숨김을 탐색기 재생기(fs-video-skin.js)와 같게:
        //   재생 중 2.5초 움직임이 없으면 숨김(종전 3초), 누르기만 해도 보임, 마우스가 플레이어 밖으로 나가면 바로 숨김, 멈추면 바로 보임, 재생을 시작하면 2.5초 세기 시작
        //   (종전엔 휴대폰에서 한 번 만지기 전까지 막대가 계속 보였음 — 실측)
        const canIdle = () => !v.paused && $('#mx-pmenu').hidden && $('#mx-pinfo').hidden && !SP.on && !E.seeking;
        const hideNow = () => { clearTimeout(idleT); if (canIdle()) box.classList.add('idle'); };
        const wake = () => { box.classList.remove('idle'); clearTimeout(idleT); idleT = setTimeout(() => { if (canIdle()) box.classList.add('idle'); }, 2500); };
        on(box, 'mousemove', wake);
        on(box, 'pointerdown', (e) => { if (e.pointerType === 'mouse') wake(); }, { passive: true });   // 터치는 아래 touchend 가 보이기·숨기기를 정함
        on(box, 'mouseleave', (e) => { if (!e.buttons) hideNow(); });
        on(v, 'play', wake);
        on(v, 'pause', () => { clearTimeout(idleT); box.classList.remove('idle'); });
        // 휴대폰: 영상 왼쪽·오른쪽 3분의 1을 두 번 톡 → 10초 뒤로·앞으로
        //   ★ (2026-12-08 08:12, 459차 펜닐 요청) 한 번 톡은 탐색기처럼 조작 막대 보이기/숨기기만 — 재생 중 숨어 있으면 보이고, 보이면 바로 숨김, 멈춤이면 보이기만.
        //   재생·정지는 가운데·아래 재생 단추로(종전엔 보이는 상태에서 톡하면 멈췄음)
        let lastTap = { t: 0, x: 0 }, tapTimer = 0;
        on(box, 'touchend', (e) => {
            const tgt = e.target;
            // ★ (2026-12-08 08:12, 459차) 단추·조작 줄·창 밖이면 모두 '화면 톡'(위쪽 제목 줄의 빈 곳 포함) — 종전엔 영상(video) 자체만이라 제목 줄 빈 곳을 톡하면 숨겨지지 않았음(실측)
            if (tgt.closest('button, a, input, select, .mx-pbottom, .mx-pmenu, .mx-pinfo-box, .mx-pnext, .mx-vptoast')) { wake(); return; }
            const tch = e.changedTouches && e.changedTouches[0];
            if (!tch) return;
            const r = box.getBoundingClientRect();
            const x = (tch.clientX - r.left) / (r.width || 1);
            const now = Date.now();
            e.preventDefault();   // 뒤따르는 click(재생·정지)을 막음 — 여기서 처리
            if (now - lastTap.t < 320 && Math.abs(x - lastTap.x) < 0.2 && (x < 1 / 3 || x > 2 / 3)) { clearTimeout(tapTimer); lastTap = { t: now, x }; skip(x < 1 / 3); wake(); return; }
            lastTap = { t: now, x };
            clearTimeout(tapTimer);
            // 숨어 있거나 멈춤이면 바로 보이고(탐색기처럼 기다리지 않음), 재생 중 보이는 상태면 두 번 톡인지 0.26초 본 뒤 숨김
            if (box.classList.contains('idle') || v.paused) { wake(); return; }
            tapTimer = setTimeout(hideNow, 260);
        }, { passive: false });
        on(box, 'click', (e) => {
            const b = e.target.closest('button, a, input');
            if (!b) {
                const m = $('#mx-pmenu'), ib = $('#mx-pinfo');
                if (!m.hidden || !ib.hidden) { if (!m.contains(e.target) && !ib.contains(e.target)) { m.hidden = true; ib.hidden = true; } return; }
                // ★ (2026-12-08 08:12, 459차 펜닐 요청) 영상을 눌러도 멈추지 않음(탐색기와 같음) — 조작 막대만 보임. 재생·정지는 단추·스페이스
                wake();
                return;
            }
            wake();
            const p = b.dataset.p;
            if (p === 'toggle') { v.paused ? v.play().catch(() => {}) : v.pause(); }
            else if (p === 'rew') skip(true);
            else if (p === 'fwd') skip(false);
            else if (p === 'mute') { v.muted = !v.muted; vprefSave(IS_IOS ? { m: v.muted } : { v: Math.round(v.volume * 100) / 100, m: v.muted }); showVolOsd(); }
            else if (p === 'back') { if (S.cameFromApp) history.back(); else location.hash = '#/item/' + lib.id + '/' + encodeURIComponent(it.key); }
            else if (p === 'fs') {
                const d = document;
                if (d.fullscreenElement || d.webkitFullscreenElement) (d.exitFullscreen || d.webkitExitFullscreen).call(d);
                else if (!IS_IOS && box.requestFullscreen) box.requestFullscreen().catch(() => {});
                else if (!IS_IOS && box.webkitRequestFullscreen) box.webkitRequestFullscreen();
                else if (v.webkitEnterFullscreen) { iosSubTrack(); v.webkitEnterFullscreen(); }   // 아이폰: 기기 플레이어 전체 화면(자막 트랙 포함)
            }
            else if (p === 'menu-sub') openMenu('sub');
            else if (p === 'menu-set') openMenu('set');
            else if (p === 'info' || p === 'info-x') openInfo();
            else if (p === 'frame-set' || p === 'frame-clear') {   // ★ (2026-12-09 00:41, 491차 펜닐 요청 '재생중에 원하는 위치를 썸네일로')
                $('#mx-pmenu').hidden = true;
                const set = p === 'frame-set';
                api(set ? 'media_frame_set' : 'media_frame_clear', { lib: libId }, 'POST', set ? { key, file, t: Math.max(0, curTime()) } : { key }).then((r) => {
                    if (!r || !r.success) { toast((r && r.error) || T('mx_load_fail'), true); return; }
                    E.cframe = set ? r.cframe : '';
                    // 받아 둔 목록에도 바로 — 돌아가면 새로고침 없이 보임(489차와 같은 방식)
                    const lc = S.libData[String(libId)];
                    const li = lc && Array.isArray(lc.items) ? lc.items.find((x) => x && x.key === key) : null;
                    if (li) { if (set) li.cframe = r.cframe; else delete li.cframe; }
                    toast(T(set ? 'mx_frame_done' : 'mx_frame_cleared'));
                });
            }
            else if (p === 'restart') {   // 처음부터 — 변환이면 0초부터 다시 변환, 그 밖엔 0초로 이동(탐색기 _vpRestart 와 같음)
                const tt = box.querySelector('.mx-vptoast'); if (tt) tt.remove();
                if (E.mode === 'hls') startHls(0); else { v.currentTime = 0; v.play().catch(() => {}); }
            }
            else if (p === 'cancel-next') { clearTimeout(E.nextTimer); $('#mx-pnext').hidden = true; }
            else if (b.dataset.sub !== undefined) { chooseSub(Number(b.dataset.sub), true); $('#mx-pmenu').hidden = true; }
            else if (b.dataset.sst) { const pa = b.dataset.sst.split(':'); subStep(pa[0], Number(pa[1])); openMenu('sub', true); }
            else if (b.dataset.mode) {
                E.want = b.dataset.mode;
                const m = E.want === 'auto' ? autoMode() : E.want;
                if (m !== 'hls') E.quality = 'original';
                $('#mx-pmenu').hidden = true;
                startMode(m, curTime());
            }
            else if (b.dataset.q) {
                E.quality = b.dataset.q;
                $('#mx-pmenu').hidden = true;
                if (E.quality === 'original') { if (E.want === 'hls') startHls(curTime()); else startMode(E.want === 'auto' ? autoMode() : E.want, curTime()); }
                else { if (E.want !== 'auto') E.want = 'hls'; startHls(curTime()); }   // 원본보다 낮은 화질은 변환으로만
            }
            else if (b.dataset.aud !== undefined) {
                E.audio = b.dataset.aud;
                $('#mx-pmenu').hidden = true;
                if (E.mode === 'ds') startDs(curTime()); else startHls(curTime());   // 일반 재생은 음성을 못 바꿔 변환으로
            }
            else if (b.dataset.spd) { v.playbackRate = Number(b.dataset.spd); v.defaultPlaybackRate = v.playbackRate; vprefSave({ r: v.playbackRate }); $('#mx-pmenu').hidden = true; }
        });
        // ★ (2026-12-06 15:54, 409차 펜닐 요청) 키를 탐색기와 같게(이 화면에 있는 기능만): Space 재생·정지, ←→ 5초, ↑↓ 음량 5%(올리면 음소거 풀림, 아이폰은 기기 버튼만),
        //   M 음소거, I 동영상 정보, , . 한 장면 뒤로·앞으로. 한글 입력 상태에서도 되게 글자 키는 물리 키(e.code)로. 종전 K(재생)·F(전체 화면)는 그대로 둠
        const onKey = (e) => {
            if (e.target && /^(INPUT|SELECT|TEXTAREA)$/.test(e.target.tagName) && e.target.type !== 'range') return;
            if (!modal.hidden || e.ctrlKey || e.metaKey || e.altKey) return;
            const k = e.key, c = e.code;
            if (k === ' ' || c === 'Space' || c === 'KeyK') { e.preventDefault(); if (e.repeat) return; v.paused ? v.play().catch(() => {}) : v.pause(); }
            else if (k === 'ArrowLeft') { e.preventDefault(); skip(true, KEY_STEP); }
            else if (k === 'ArrowRight') { e.preventDefault(); skip(false, KEY_STEP); }
            else if (k === 'ArrowUp' || k === 'ArrowDown') {
                e.preventDefault();
                if (IS_IOS) return;
                v.volume = Math.max(0, Math.min(1, Math.round(((Number(v.volume) || 0) + (k === 'ArrowUp' ? 0.05 : -0.05)) * 100) / 100));
                if (k === 'ArrowUp' && v.muted) v.muted = false;
                vprefSave({ v: v.volume, m: v.muted });
                showVolOsd();
            }
            else if (c === 'KeyM') { if (e.repeat) return; v.muted = !v.muted; vprefSave({ m: v.muted }); showVolOsd(); }
            else if (c === 'KeyF') { if (e.repeat) return; box.querySelector('[data-p="fs"]').click(); }
            else if (c === 'KeyI') { if (e.repeat) return; openInfo(); }
            else if (c === 'Comma' && !e.shiftKey) { e.preventDefault(); frameStep(-1); }
            else if (c === 'Period' && !e.shiftKey) { e.preventDefault(); frameStep(1); }
            else return;
            wake();
        };
        on(document, 'keydown', onKey);
        on(window, 'pagehide', () => { saveProgress(true); if (E.session) { try { navigator.sendBeacon ? navigator.sendBeacon(stopUrl()) : fetch(stopUrl(), { keepalive: true }); } catch (e) {} E.session = ''; } });
        on(document, 'visibilitychange', () => { if (document.visibilityState === 'hidden') saveProgress(true); });
        E.timers.push(((iv) => () => clearInterval(iv))(setInterval(() => { if (!v.paused) saveProgress(false); }, 15000)));

        P.cur = {
            destroy() {
                if (E.dead) return;
                saveProgress(true);
                E.dead = true;
                clearTimeout(E.nextTimer); clearTimeout(idleT); clearTimeout(E.toastTimer); clearTimeout(tapTimer); clearInterval(infoTimer);
                clearTimeout(spRetryTimer); clearTimeout(spBatchTimer); clearTimeout(volOsdT);
                try { spLoader.removeAttribute('src'); } catch (e) {}
                try { if (rvfcId && v.cancelVideoFrameCallback) v.cancelVideoFrameCallback(rvfcId); } catch (e) {}
                wlFree();
                E.timers.forEach((f) => { try { f(); } catch (e) {} });
                try { v.pause(); } catch (e) {}
                detachMedia();
                try { v.removeAttribute('src'); v.load(); } catch (e) {}
                try { if (document.fullscreenElement) document.exitFullscreen(); } catch (e) {}
            }
        };

        // --- 시작 ---
        try {   // 음량·음소거·속도 — 탐색기 플레이어와 같은 기기 저장(아이폰은 음량을 기기 버튼으로만 바꿀 수 있어 음량은 건너뜀)
            const p0 = vprefRead();
            if (!IS_IOS && typeof p0.v === 'number' && isFinite(p0.v) && p0.v >= 0 && p0.v <= 1) v.volume = p0.v;
            if (typeof p0.m === 'boolean') v.muted = p0.m;
            if (typeof p0.r === 'number' && isFinite(p0.r) && p0.r >= 0.25 && p0.r <= 4) { v.defaultPlaybackRate = p0.r; v.playbackRate = p0.r; }
        } catch (e) {}
        drawPlay(); drawVol();
        busy(true);
        wake();
        const subs = pl.subtitles || [];
        E.subList = subOrder(subs, E.subBase);   // ★ (2026-12-06 15:54, 409차) 탐색기와 같은 순서로 첫 자막(꺼짐을 기억했으면 붙이되 숨김)
        if (E.subList.length) chooseSub(0, false);
        subLabel();
        applySub();
        let resume = 0;
        try {
            let pr = fromStart ? null : await api('video_progress_get', { storage_id: sid, path: vpPath, size: E.size });   // 상세의 [처음부터]로 왔으면 이어 보기 안 함
            if (pr && !(pr.pos > 0) && vpPath !== file) {   // ★ (2026-12-06 16:15, 410차) 종전 모양으로 저장된 미디어 기록도 읽음(다음 저장 때 지움)
                const pr2 = await api('video_progress_get', { storage_id: sid, path: file, size: E.size });
                if (pr2 && pr2.pos > 0) pr = pr2;
            }
            // ★ (2026-12-06 16:23, 411차 펜닐 요청) 서버 기록 범위(1%~99%)에 맞춤 — 종전 '5초 초과 · 90% 미만'. 1초 미만은 처음부터(탐색기 _vpTake 와 같음)
            if (pr && pr.pos >= 1 && (!pr.dur || pr.pos < pr.dur * 0.99)) { resume = Number(pr.pos); if (pr.dur > 0) E.dur = Number(pr.dur); }
        } catch (e) {}
        if (E.dead || seq !== S.renderSeq) return;
        // ★ (2026-12-06 15:06, 406차 펜닐 요청) 이어 보기 알림을 탐색기처럼 영상 안에 — '…부터 이어서 재생 [처음부터]', 6초
        function vpToast(t0) {
            const old = box.querySelector('.mx-vptoast'); if (old) old.remove();
            const el = document.createElement('div');
            el.className = 'mx-vptoast';
            el.setAttribute('role', 'status');
            el.innerHTML = '<span>' + esc(T('mx_resumed', { t: fmtClock(t0) })) + '</span><button type="button" data-p="restart">' + esc(T('mx_restart')) + '</button>';
            box.appendChild(el);
            E.toastTimer = setTimeout(() => { try { el.remove(); } catch (e) {} }, 6000);
        }
        try { E.mi = await api('media_info', { storage_id: sid, path: file }); } catch (e) { E.mi = null; }
        if (E.dead || seq !== S.renderSeq) return;
        if (resume > 0) vpToast(resume);
        startMode(autoMode(), resume);
    }

    // ===== ★ (2026-12-06 19:24, 418차 펜닐 요청) 가로 줄(홈의 이어 보기·새로 추가·라이브러리 줄, 상세의 부가 영상) — 가로 스크롤 막대 대신 쪽 넘김 + 아래 점 표시 =====
    //   한 쪽 = 화면에 다 보이는 카드 수. 넘기기: 손가락으로 밀기 · 마우스로 끌기 · 점 누르기 · 노트북 터치패드 가로 밀기.
    //   끌고 난 뒤의 클릭(카드 열기·앨범 ▶)은 막음. Tab 으로 다른 쪽 카드에 가면 점도 그 쪽으로. 음악 화면(music.php)도 같은 홈을 써서 같이 적용
    const pagerSet = new Set();
    const pagerRO = (typeof ResizeObserver === 'function') ? new ResizeObserver((es) => es.forEach((en) => { const f = en.target._mxPager; if (f) f(); })) : null;
    window.addEventListener('click', (e) => {   // 문서 잡기 단계(앨범 카드 ▶)보다 먼저
        const st = e.target && e.target.closest ? e.target.closest('.mx-strip') : null;
        if (st && st._mxDragAt && Date.now() - st._mxDragAt < 400) { e.preventDefault(); e.stopImmediatePropagation(); }
    }, true);
    function pagerInit(strip) {
        if (strip.dataset.pager) return;
        strip.dataset.pager = '1';
        const dots = document.createElement('div');
        dots.className = 'mx-dots';
        dots.hidden = true;
        strip.after(dots);
        let G = { step: 1, per: 1, pages: 1, max: 0 }, cur = 0, drag = null, wheelAt = 0;
        const geo = () => {
            const cs = getComputedStyle(strip);
            const gap = parseFloat(cs.columnGap) || 0;
            const inner = strip.clientWidth - (parseFloat(cs.paddingLeft) || 0) - (parseFloat(cs.paddingRight) || 0);
            const first = strip.firstElementChild;
            const step = Math.max(1, (first ? first.getBoundingClientRect().width : 1) + gap);
            const per = Math.max(1, Math.floor((inner + gap + 1) / step));
            return { step, per, pages: Math.max(1, Math.ceil(strip.children.length / per)), max: Math.max(0, strip.scrollWidth - strip.clientWidth) };
        };
        const posOf = (i) => Math.min(G.max, i * G.per * G.step);
        const draw = () => {
            dots.hidden = G.pages <= 1;
            if (dots.children.length !== G.pages) dots.innerHTML = Array.from({ length: G.pages }, (_, i) => '<button type="button" data-pg="' + i + '" aria-label="' + (i + 1) + ' / ' + G.pages + '"></button>').join('');
            Array.prototype.forEach.call(dots.children, (b, i) => { b.classList.toggle('on', i === cur); b.setAttribute('aria-current', i === cur ? 'true' : 'false'); });
        };
        const go = (i, smooth) => { cur = Math.max(0, Math.min(G.pages - 1, i)); strip.scrollTo({ left: posOf(cur), behavior: smooth === false ? 'auto' : 'smooth' }); draw(); };
        const pageAt = () => (strip.scrollLeft >= G.max - 2 && G.max > 0) ? G.pages - 1 : Math.round(strip.scrollLeft / (G.per * G.step));
        const relayout = () => { G = geo(); cur = Math.min(cur, G.pages - 1); strip.scrollLeft = posOf(cur); draw(); };
        strip._mxPager = relayout;
        relayout();
        if (pagerRO) pagerRO.observe(strip);
        pagerSet.add(strip);
        strip.addEventListener('scroll', () => { if (drag && drag.on) return; const p = pageAt(); if (p !== cur) { cur = p; draw(); } }, { passive: true });
        dots.addEventListener('click', (e) => { const b = e.target.closest('[data-pg]'); if (b) go(Number(b.dataset.pg)); });
        strip.addEventListener('dragstart', (e) => e.preventDefault());   // 그림·링크를 끌어 옮기는 브라우저 기본 동작 대신 넘기기
        strip.addEventListener('pointerdown', (e) => {
            if ((e.button !== undefined && e.button !== 0) || G.pages <= 1) return;
            drag = { x: e.clientX, y: e.clientY, s: strip.scrollLeft, id: e.pointerId, on: false };
        });
        strip.addEventListener('pointermove', (e) => {
            if (!drag || e.pointerId !== drag.id) return;
            const dx = e.clientX - drag.x, dy = e.clientY - drag.y;
            if (!drag.on) {
                if (Math.abs(dx) < 6) return;
                if (Math.abs(dy) > Math.abs(dx)) { drag = null; return; }   // 세로로 미는 것은 화면 스크롤
                drag.on = true;
                strip.classList.add('drag');
                try { strip.setPointerCapture(e.pointerId); } catch (x) {}
            }
            strip.scrollLeft = drag.s - dx;
        });
        const end = (e) => {
            if (!drag || e.pointerId !== drag.id) return;
            const d = drag;
            drag = null;
            if (!d.on) return;
            strip.classList.remove('drag');
            strip._mxDragAt = Date.now();
            const dx = e.clientX - d.x;
            let p = Math.round(strip.scrollLeft / (G.per * G.step));
            if (p === cur && Math.abs(dx) > 40) p = cur + (dx < 0 ? 1 : -1);   // 조금만 밀어도 한 쪽
            go(p);
        };
        strip.addEventListener('pointerup', end);
        strip.addEventListener('pointercancel', end);
        strip.addEventListener('wheel', (e) => {   // 터치패드 가로 밀기·Shift+휠
            const dx = Math.abs(e.deltaX) > Math.abs(e.deltaY) ? e.deltaX : (e.shiftKey ? e.deltaY : 0);
            if (!dx || G.pages <= 1) return;
            e.preventDefault();
            const now = Date.now();
            if (now - wheelAt < 450 || Math.abs(dx) < 4) return;
            wheelAt = now;
            go(cur + (dx > 0 ? 1 : -1));
        }, { passive: false });
    }
    function pagerScan() {
        pagerSet.forEach((st) => { if (!st.isConnected) { if (pagerRO) pagerRO.unobserve(st); pagerSet.delete(st); } });
        main.querySelectorAll('.mx-strip:not([data-pager])').forEach(pagerInit);
    }
    let pagerQ = 0;
    if (typeof MutationObserver === 'function') new MutationObserver(() => { if (!pagerQ) pagerQ = requestAnimationFrame(() => { pagerQ = 0; pagerScan(); }); }).observe(main, { childList: true, subtree: true });

    // ===== 길 찾기 =====
    function parseRoute() {
        const h = (location.hash || '').replace(/^#\/?/, '');
        const parts = h.split('/').filter(Boolean);
        if (parts[0] === 'lib' && parts[1]) return { name: 'lib', id: parts[1] };
        if (parts[0] === 'play0' && parts[1] && parts[2] && parts[3]) { const dc = (x) => { try { return decodeURIComponent(x); } catch (e) { return x; } }; return { name: 'play', lib: dc(parts[1]), key: dc(parts[2]), file: dc(parts.slice(3).join('/')), fromStart: true }; }   // ★ (2026-12-06 15:06, 406차) 처음부터
        if (parts[0] === 'play' && parts[1] && parts[2] && parts[3]) { const dc = (x) => { try { return decodeURIComponent(x); } catch (e) { return x; } }; return { name: 'play', lib: dc(parts[1]), key: dc(parts[2]), file: dc(parts.slice(3).join('/')) }; }
        if (parts[0] === 'item' && parts[1] && parts[2]) { let k = parts[2]; try { k = decodeURIComponent(k); } catch (e) {} return { name: 'item', lib: parts[1], key: k }; }
        // ★ (2026-12-06 17:10, 413차 펜닐 요청) 음악 — 앨범·아티스트·지금 재생
        if ((parts[0] === 'album' || parts[0] === 'artist') && parts[1] && parts[2]) { let k = parts.slice(2).join('/'); try { k = decodeURIComponent(k); } catch (e) {} return { name: parts[0], lib: parts[1], key: k }; }
        if (parts[0] === 'now') return { name: 'now' };
        // ★ (2026-12-07 09:23, 429차 펜닐 요청) 사진 — #/albums(모든 앨범) · #/albums/<라이브러리> · #/palbum/<라이브러리>/<폴더> · #/photo/<라이브러리>/<열쇠>
        if (parts[0] === 'albums') return { name: 'albums', id: parts[1] || '' };
        if ((parts[0] === 'palbum' || parts[0] === 'photo') && parts[1]) { let k = parts.slice(2).join('/'); try { k = decodeURIComponent(k); } catch (e) {} return { name: parts[0], lib: parts[1], key: k }; }
        return { name: 'home' };
    }
    function route() {
        if (S.leaveLib) { try { S.leaveLib(); } catch (e) {} S.leaveLib = null; }
        main.classList.remove('mu-fixhead');   // ★ (2026-12-08 14:40, 474차 펜닐 요청) 음악 앨범 화면의 '위쪽 고정·곡 목록만 스크롤'은 그 화면에서만
        playerLeave();   // 재생 화면을 떠나면 이어 보기 저장·변환 멈춤
        const r = parseRoute();
        S.route = r;
        const seq = ++S.renderSeq;
        main.onclick = null;
        main.onkeydown = null;
        const mw = $('#mx-more-wrap');
        if (mw) mw.remove();
        renderChrome();
        if (SEC === 'photo' && window.MXPhoto) { MXPhoto.route(r, seq); return; }   // ★ (2026-12-07 09:23, 429차 펜닐 요청) 사진 화면은 모든 주소를 fs-media-photo.js 가
        const MU = window.MXMusic;
        if (MU) MU.refreshBar();
        const libT = (id) => { const l = libById(id); return l ? l.type : ''; };
        if (MU && r.name === 'lib' && libT(r.id) === 'music') { window.scrollTo(0, 0); MU.viewLib(seq, r.id); }   // ★ (2026-12-06 17:10, 413차 펜닐 요청) 음악 화면
        else if (MU && r.name === 'album') MU.viewAlbum(seq, r.lib, r.key);
        else if (MU && r.name === 'artist') MU.viewArtist(seq, r.lib, r.key);
        else if (MU && r.name === 'now') { window.scrollTo(0, 0); MU.viewNow(seq); }
        else if (r.name === 'lib') viewLib(seq, r.id);
        else if (r.name === 'item') viewItem(seq, r.lib, r.key);
        else if (r.name === 'play') { window.scrollTo(0, 0); viewPlay(seq, r.lib, r.key, r.file, !!r.fromStart); }
        else { window.scrollTo(0, 0); viewHome(seq); }
    }

    // 공통 단추(main.onclick 은 라이브러리 화면이 쓰므로 문서 단위로)
    document.addEventListener('click', (e) => {
        const a = e.target.closest('[data-act]');
        if (!a) return;
        const act = a.dataset.act;
        if (act === 'back') {
            e.preventDefault();
            // ★ (2026-12-07 23:45, 445차 펜닐 제보) 음악 앨범·아티스트 화면은 그 라이브러리로(보던 탭·폴더·스크롤 그대로) — 종전엔 브라우저 뒤로가기라 다른 앨범을 여러 번 눌러 들어오면 앨범을 하나씩 되짚었음. 영화·TV 상세는 종전대로
            if (S.route && (S.route.name === 'album' || S.route.name === 'artist') && S.route.lib) location.hash = '#/lib/' + S.route.lib;
            else if (S.cameFromApp) history.back(); else location.hash = '#/lib/' + (S.route && S.route.lib);
        }
        else if (act === 'retry') route();
        else if (act === 'manage') openManage();
    });
    $('#mx-btn-manage').addEventListener('click', () => openManage());
    let firstRoute = true;
    window.addEventListener('hashchange', () => { if (!firstRoute) S.cameFromApp = true; route(); });

    // ===== 라이브러리 관리(실제 관리자) — 좁고 세로로 긴 창, 저장해도 닫지 않음 =====
    const modal = $('#mx-modal');
    let lastFocus = null;
    // ★ (2026-12-07 22:59, 435차 펜닐 요청) kind: 'lyr' = 가사 창 — 작은 크기, 바깥을 눌러도 닫히지 않음(Esc·X 로만). 다른 창은 종전 그대로
    function openModal(title, html, kind) {
        lastFocus = document.activeElement;
        modal.dataset.kind = kind || '';
        $('#mx-modal-title').textContent = title;
        $('#mx-modal-body').innerHTML = html;
        const x = $('#mx-modal-x');
        x.innerHTML = ico('x');
        x.setAttribute('aria-label', T('mx_m_close'));
        modal.hidden = false;
        setTimeout(() => { const f = modal.querySelector('input, select, button'); if (f) f.focus(); }, 30);
    }
    function closeModal() { modal.hidden = true; if (lastFocus && lastFocus.focus) lastFocus.focus(); }
    $('#mx-modal-x').addEventListener('click', closeModal);
    // ★ (2026-12-08 00:36, 452차) 창 바깥을 눌러도 닫지 않음 — 라이브러리 관리 창도 [취소]·[닫기]·X·Esc 로만(펜닐 원칙: 설정 창은 취소·X 로만). 가사 창은 435차부터 같음
    //   (종전: 관리 창은 바깥을 누르면 닫혀, 고치던 내용이 저장 없이 사라질 수 있었음)
    document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && !modal.hidden) closeModal(); });

    const M = { edit: null, browsePath: '', sid: 0 };
    async function openManage() {
        if (!S.isAdmin) return;
        openModal(T('mx_m_title'), '<div class="mx-loading"><div class="mx-spin"></div></div>');
        const r = await api('media_libs');
        if (!r || !r.success) { $('#mx-modal-body').innerHTML = '<div class="mx-msg">' + esc((r && r.error) || T('mx_load_fail')) + '</div>'; return; }
        S.adminData = r;
        M.edit = null; M.view = 'list';   // ★ (2026-12-08 00:19, 450차 펜닐 요청) 창을 열면 늘 목록부터(종전엔 마지막에 고치던 라이브러리 칸이 남아 있었음)
        drawManage();
    }
    // ★ (2026-12-08 00:19, 450차 펜닐 요청) 관리 창을 두 화면으로 — 목록(라이브러리 줄마다 [설정]·[다시 읽기]·[삭제], 아래 [새 라이브러리]) · 설정(라이브러리 하나).
    //   종전엔 목록 아래에 '새 라이브러리' 칸이 늘 붙어 창이 길었고(868px 창에 내용 1172px), 그 칸에서 값을 바꿔 저장하면 새로 만들기라 '이름을 적어 주세요'가 떴음
    // ★ (2026-12-08 07:56, 458차 펜닐 요청 '공통 부분은 라이브러리 밖으로') 공통 설정 화면 — 이 화면(미디어·음악·사진)의 모든 라이브러리에 같이 쓰는 것:
    //   자동 다시 읽기(444차) · 앨범 묶기(448차, 음악) · TMDB 키(454차, 미디어 — 종전 [인터넷 정보] 화면을 여기로). [저장]해도 닫지 않음
    function commonHtml(r) {
        const sec = r.sec || {};
        let h = '<div class="mx-ftop"><button type="button" class="mx-btn" data-m="list">' + ico('back') + esc(T('mx_m_list')) + '</button><h3>' + esc(T('mx_m_common')) + '</h3></div>'
            + '<p class="mx-hint">' + esc(T('mx_m_common_d')) + '</p>'
            + '<div class="mx-field"><label for="mx-c-rf">' + esc(T('mx_m_rf')) + '</label><select class="mx-select" id="mx-c-rf">'
            + [10, 30, 60, 360, 1440, 0].map((n) => '<option value="' + n + '"' + (Number(sec.refresh === undefined ? 30 : sec.refresh) === n ? ' selected' : '') + '>' + esc(rfLabel(n)) + '</option>').join('') + '</select>'
            + '<span class="mx-hint">' + esc(T('mx_m_rf_hint')) + '</span></div>';
        if (SEC === 'music') {
            h += '<div class="mx-field"><label for="mx-c-grp">' + esc(T('mx_m_grp')) + '</label><select class="mx-select" id="mx-c-grp">'
                + ['auto', 'tag'].map((g) => '<option value="' + g + '"' + ((sec.group || 'auto') === g ? ' selected' : '') + '>' + esc(T('mx_m_grp_' + g)) + '</option>').join('') + '</select>'
                + '<span class="mx-hint">' + esc(T('mx_m_grp_hint')) + '</span></div>';
        }
        if (r.net) h += SEC === 'music' ? muNetHtml(r.net) : netHtml(r.net);   // ★ (2026-12-08 14:03, 470차 펜닐 요청) 음악 화면은 음악 인터넷 정보
        return h + '<div class="mx-modal-foot">' + (r.net && r.net.tmdb_set ? '<button type="button" class="mx-btn danger" data-m="netclear" style="margin-right:auto">' + esc(T('mx_net_tmdb_clear')) + '</button>' : '')
            + '<button type="button" class="mx-btn" data-m="cancel">' + esc(T('mx_m_cancel')) + '</button>'
            + '<button type="button" class="mx-btn primary" data-m="csave">' + esc(T('mx_m_save')) + '</button></div>';
    }
    // ★ (2026-12-08 01:01, 454차 펜닐 요청) 인터넷 정보 — TMDB 키(영화·TV). 키는 서버에만, 여기엔 '있음'과 끝 4자리만. ★ 458차: 공통 설정 화면 안 한 칸으로
    // ★ (2026-12-08 22:49, 482차 펜닐 제보) 키·토큰 칸이 type="password" 면 크롬이 이 화면을 로그인 양식으로 보고, 저장된 아이디·비밀번호 목록을 띄우며
    //   뒤쪽 라이브러리 검색칸(mx-q)에 아이디를 넣어 버림(재현: 키 칸 누름 → 검색칸 'tester' · 0편). 글자 가림(-webkit-text-security)을 지원하는 브라우저는
    //   보통 글자 칸 + 점 가림으로(비밀번호 칸이 아니라 크롬이 건드리지 않음), 지원하지 않으면 종전대로 password 칸
    // ★ (2026-12-08 23:21, 485차 펜닐 요청) 설정 도우미 — [공통 설정] 칸 제목 옆 [설정 방법] → 이 서버(운영체제·OnlyOffice·쓰는 포트·PHP 인증서)를 보고 맞는 단계·명령만 보여 줌
    const clearedTxt = (r) => (r && r.cleared > 0 ? T('mx_net_cleared', { n: r.cleared }) : '');   // ★ (2026-12-08 23:55, 486차 펜닐 요청) [연결 시험] 성공 → 못 찾음 기록 지운 개수
    const helpBtn = (k) => '<button type="button" class="mx-linkbtn" data-m="nethelp" data-k="' + k + '">' + esc(T('mx_h_how')) + '</button>';
    const randToken = () => { const a = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789'; let t = ''; const r = new Uint32Array(32); (window.crypto || window.msCrypto).getRandomValues(r); r.forEach((x) => { t += a[x % a.length]; }); return t; };
    const preHtml = (txt) => '<div class="mx-pre"><code data-m="hopen" title="' + esc(T('mx_h_open')) + '">' + esc(txt) + '</code><button type="button" class="mx-btn" data-m="hcopy">' + esc(T('mx_h_copy')) + '</button></div>';
    function mtCmds(env, H) {
        const P = String(H.port), K = H.token ? ' -token ' + H.token : '';
        const MT = (net, px) => 'docker run -d --name metatube --restart unless-stopped' + net + ' -p ' + (env.in_docker ? '' : '127.0.0.1:') + P + ':8080' + px + ' -v metatube-data:/config ghcr.io/metatube-community/metatube-server:latest -dsn /config/metatube.db -db-auto-migrate' + K;
        // ★ (2026-12-08 23:55, 486차 펜닐 요청) WARP 함께 — MetaTube 만 Cloudflare WARP(caomingjun/warp)를 거쳐 나감. 같은 도커 네트워크(mtnet)라 'warp' 이름으로 찾고, 1080 은 바깥에 열지 않음
        if (H.docker && H.warp) return [[T('mx_h_dk_1'), 'docker rm -f metatube warp\ndocker network create mtnet\n'
            + 'docker run -d --name warp --restart unless-stopped --network mtnet --cap-add NET_ADMIN --cap-add MKNOD --cap-add AUDIT_WRITE --device-cgroup-rule "c 10:200 rwm" --sysctl net.ipv6.conf.all.disable_ipv6=0 --sysctl net.ipv4.conf.all.src_valid_mark=1 -v warp-data:/var/lib/cloudflare-warp caomingjun/warp\n'
            + MT(' --network mtnet', ' -e HTTP_PROXY=socks5://warp:1080 -e HTTPS_PROXY=socks5://warp:1080')]];
        if (H.docker) return [[T('mx_h_dk_1'), 'docker rm -f metatube\n' + MT('', '')]];
        if (env.os === 'win') {
            const D = 'C:\\metatube', X = D + '\\metatube-server-windows-amd64.exe';
            return [[T('mx_h_ex_1', { f: 'metatube-server-windows-amd64.zip', d: D }), ''],
                [T('mx_h_ex_2w'), 'schtasks /create /tn MetaTube /sc onstart /ru SYSTEM /rl highest /f /tr "' + X + ' -bind 127.0.0.1 -port ' + P + K + ' -dsn ' + D + '\\metatube.db -db-auto-migrate" && schtasks /run /tn MetaTube']];
        }
        const f = env.os === 'mac' ? 'metatube-server-darwin-arm64' : 'metatube-server-linux-amd64', D = '/opt/metatube';
        return [[T('mx_h_ex_1', { f: f + '.zip', d: D }), ''],
            [T('mx_h_ex_2l'), 'cd ' + D + ' && nohup ./' + f + ' -bind 127.0.0.1 -port ' + P + K + ' -dsn ' + D + '/metatube.db -db-auto-migrate > /dev/null 2>&1 &']];
    }
    function helpHtml() {
        const k = M.helpK, env = M.env;
        let h = '<div class="mx-ftop"><button type="button" class="mx-btn" data-m="common">' + ico('back') + esc(T('mx_m_common')) + '</button><h3>' + esc(T('mx_h_title_' + k)) + '</h3></div>';
        if (!env) return h + '<p class="mx-hint">' + esc(T('mx_h_loading')) + '</p>';
        const used = Object.keys(env.ports || {});
        h += '<p class="mx-hint mx-henv">' + esc(T('mx_h_server')) + ': ' + esc({ win: 'Windows', mac: 'macOS', linux: 'Linux' }[env.os] || env.os)
            + (env.in_docker ? ' (Docker)' : '') + ' · ' + esc(T(env.oo ? 'mx_h_oo_on' : 'mx_h_oo_off')) + (used.length ? ' · ' + esc(T('mx_h_ports', { p: used.join(', ') })) : '')
            + (env.os === 'win' && env.ca_ok ? ' · ' + esc(T('mx_h_ca_ok')) : '') + '</p>';
        const steps = [];
        if (k !== 'mt' && !env.ca_ok) {   // 윈도 PHP 에 인증서 파일이 없으면 TMDB·음악(HTTPS)이 'curl 60' 으로 실패 — 먼저
            steps.push('<b>' + esc(T('mx_h_ca_t')) + '</b>');
            steps.push(esc(T('mx_h_ca_1')) + ' — <a href="https://curl.se/ca/cacert.pem" target="_blank" rel="noopener">cacert.pem</a>' + preHtml(env.pem));
            steps.push(esc(T('mx_h_ca_2')) + (env.php_ini ? ' <span class="mx-hpath">(' + esc(env.php_ini) + ')</span>' : '') + preHtml('curl.cainfo = "' + env.pem + '"\nopenssl.cafile = "' + env.pem + '"'));
            steps.push(esc(T('mx_h_ca_3')));
        }
        if (k === 'tmdb') {
            steps.push(esc(T('mx_h_tm_1')) + ' — <a href="https://www.themoviedb.org/settings/api" target="_blank" rel="noopener">themoviedb.org</a>');
            steps.push(esc(T('mx_h_tm_2')));
        } else if (k === 'mu') {
            steps.push(esc(T('mx_h_mu_1')));
        } else {
            const H = M.help;
            h += '<div class="mx-hrow"><span class="mx-flabel">' + esc(T('mx_h_docker')) + '</span><div class="mx-radios mx-h2col">'
                + [[1, 'mx_h_yes'], [0, 'mx_h_no']].map(([v, l]) => '<label><input type="radio" name="mx-h-dk" value="' + v + '"' + ((H.docker ? 1 : 0) === v ? ' checked' : '') + '>' + esc(T(l)) + '</label>').join('') + '</div></div>'
                + (H.docker ? '<div class="mx-hrow"><span class="mx-flabel">WARP</span><div class="mx-radios mx-h2col">'   // ★ (2026-12-08 23:55, 486차 펜닐 요청)
                    + [[1, 'mx_h_warp_on'], [0, 'mx_h_warp_off']].map(([v, l]) => '<label><input type="radio" name="mx-h-wp" value="' + v + '"' + ((H.warp ? 1 : 0) === v ? ' checked' : '') + '>' + esc(T(l)) + '</label>').join('') + '</div></div>' : '')
                + '<div class="mx-hrow"><label class="mx-flabel" for="mx-h-port">' + esc(T('mx_h_port')) + '</label><input class="mx-input mx-hport" id="mx-h-port" inputmode="numeric" maxlength="5" value="' + esc(String(H.port)) + '">'
                + '<label class="mx-flabel" for="mx-h-tok">' + esc(T('mx_h_token')) + '</label><input class="mx-input" id="mx-h-tok" spellcheck="false" autocomplete="off" maxlength="256" value="' + esc(H.token) + '"></div>'
                + (env.in_docker ? '<div class="mx-hrow"><label class="mx-flabel" for="mx-h-addr">' + esc(T('mx_h_addr')) + '</label><input class="mx-input" id="mx-h-addr" spellcheck="false" autocomplete="off" value="' + esc(H.addr) + '"></div>' : '');
            if (env.mt_running) steps.push(esc(T('mx_h_running', { p: env.mt_running })));
            else mtCmds(env, H).forEach(([t, c]) => steps.push(esc(t) + (c ? preHtml(c) : (H.docker ? '' : ' — <a href="https://github.com/metatube-community/metatube-server-releases/releases/latest" target="_blank" rel="noopener">GitHub</a>'))));
            if (env.in_docker) steps.push(esc(T('mx_h_dk_in')));
            steps.push('<button type="button" class="mx-btn primary" data-m="hsave">' + esc(T('mx_h_save_test')) + '</button>');
        }
        if (k !== 'mt' && env.ca_ok && steps.length < 1) steps.push(esc(T('mx_h_nothing')));
        h += '<ol class="mx-hsteps">' + steps.map((x) => '<li>' + x + '</li>').join('') + '</ol>';
        if (k === 'mt') h += '<p class="mx-hint">' + esc(T(M.help && M.help.docker && M.help.warp ? 'mx_h_warp_d' : 'mx_h_ip')) + '</p>';
        // ★ (2026-12-09 00:05, 487차 펜닐 요청 '설정 도우미 작업 진행내용으로 최신화') 알아 둘 것 — 파일 이름 규칙·받는 정보가 작품마다 다름·지역락 등 실제로 확인한 것. 접어 두어 창 높이 그대로
        if (k === 'tmdb' || k === 'mt') h += '<details class="mx-htips"><summary>' + esc(T('mx_h_tips')) + '</summary><ul>' + T(k === 'tmdb' ? 'mx_h_tm_tips' : 'mx_h_mt_tips').split('|').map((x) => '<li>' + esc(x.trim()) + '</li>').join('') + '</ul></details>';
        return h;
    }
    const secretAttr = () => ((window.CSS && CSS.supports && CSS.supports('-webkit-text-security', 'disc')) ? 'type="text" data-secret="1"' : 'type="password"');
    function netHtml(net) {
        return '<div class="mx-field"><div class="mx-lrow"><label for="mx-f-tmdb">' + ico('globe') + ' ' + esc(T('mx_net_tmdb')) + '</label>' + helpBtn('tmdb') + '</div>'
            // ★ (2026-12-08 22:38, 481차 펜닐 요청) TMDB [연결 시험] — 저장된 키로. 키 칸 옆에 둠(아래 줄로 두면 노트북 1366×768 에서 공통 설정 창에 스크롤이 생김)
            + '<div class="mx-keyrow"><input class="mx-input" id="mx-f-tmdb" ' + secretAttr() + ' autocomplete="off" spellcheck="false" maxlength="1024" placeholder="' + esc(net.tmdb_set ? T('mx_net_tmdb_set', { t: net.tmdb_tail || '' }) : T('mx_net_tmdb_ph')) + '">'
            + (net.tmdb_set ? '<button type="button" class="mx-btn" data-m="tmdbtest">' + esc(T('mx_net_mt_test')) + '</button>' : '') + '</div>'
            + '<div class="mx-hint">' + esc(net.tmdb_set ? T('mx_net_tmdb_set', { t: net.tmdb_tail || '' }) : T('mx_net_tmdb_none')) + ' · ' + esc(T('mx_net_tmdb_d')) + '</div></div>'
            + '<p class="mx-hint mx-credit">' + esc('This product uses the TMDB API but is not endorsed or certified by TMDB.') + '</p>'
            // ★ (2026-12-08 12:41, 464차 펜닐 요청) MetaTube 서버(JAV 품번) — 주소는 그대로 보임(관리자 화면), 토큰은 '있음'만. [연결 시험]은 저장된 값으로
            + '<div class="mx-field"><div class="mx-lrow"><label for="mx-f-mt">' + ico('globe') + ' ' + esc(T('mx_net_mt')) + '</label>' + helpBtn('mt') + '</div>'
            + '<input class="mx-input" id="mx-f-mt" type="url" autocomplete="off" spellcheck="false" maxlength="300" placeholder="http://127.0.0.1:8080" value="' + esc(net.mt_url || '') + '">'
            + '<input class="mx-input" id="mx-f-mtt" ' + secretAttr() + ' autocomplete="off" spellcheck="false" maxlength="256" style="margin-top:6px" placeholder="' + esc(net.mt_token_set ? T('mx_net_mt_token_set') : T('mx_net_mt_token_ph')) + '" aria-label="' + esc(T('mx_net_mt_token')) + '">'
            + '<div class="mx-hint">' + esc(T('mx_net_mt_d')) + '</div>'
            + (net.mt_url ? '<div><button type="button" class="mx-btn" data-m="mttest" style="margin-top:6px">' + esc(T('mx_net_mt_test')) + '</button></div>' : '') + '</div>';
    }
    // ★ (2026-12-08 14:03, 470차 펜닐 요청) 음악 인터넷 정보(MusicBrainz·Cover Art Archive·LRCLIB) 켬·끔 — 기본 끔(꺼져 있으면 바깥 접속 없음)
    function muNetHtml(net) {
        // ★ (2026-12-08 22:59, 483차 펜닐 요청) 켬으로 저장돼 있으면 고르기 칸 옆에 [연결 시험](TMDB 와 같은 모양 — 창 높이 그대로)
        return '<div class="mx-field"><div class="mx-lrow"><label for="mx-c-mu">' + ico('globe') + ' ' + esc(T('mu_net')) + '</label>' + helpBtn('mu') + '</div><div class="mx-keyrow"><select class="mx-select" id="mx-c-mu">'
            + '<option value="0"' + (net.mu_on ? '' : ' selected') + '>' + esc(T('mu_net_off')) + '</option>'
            + '<option value="1"' + (net.mu_on ? ' selected' : '') + '>' + esc(T('mu_net_on')) + '</option></select>'
            + (net.mu_on ? '<button type="button" class="mx-btn" data-m="mutest">' + esc(T('mx_net_mt_test')) + '</button>' : '') + '</div>'
            + '<span class="mx-hint">' + esc(T('mu_net_d')) + '</span></div>';
    }
    // ★ (2026-12-09 02:02, 499차 펜닐 요청 '파일이 수만 개 — 개선 필요' · 펜닐 결정: 창 닫아도 서버가 끝까지 · TMDB 4편 동시 · MetaTube 한 편씩+1초)
    //   라이브러리 관리(목록 화면) 아래 '인터넷 정보 전체 받기' — 남은 수·받는 중·[시작]/[멈춤]. 창이 열려 있는 동안 4초마다 상태를 새로 봄
    //   [시작] → 서버가 갈래 수(4)를 알려 주면 갈래마다 media_net_bg_run 을 한 번씩 부름(서버가 응답을 먼저 보내고 끝까지 돎 — 기다리지 않음)
    const BG = { st: null, timer: 0, startedAt: 0 };
    function bgHtml() {
        const s = BG.st;
        let line, btn = '';
        if (!s) line = T('mx_bg_wait');
        else if (s.alive > 0 || (s.run && Date.now() - BG.startedAt < 15000)) { line = T('mx_bg_run', { n: Number(s.left || 0).toLocaleString(), g: Number(s.got || 0).toLocaleString() }); btn = '<button type="button" class="mx-btn" data-m="bgstop">' + esc(T('mx_bg_stop')) + '</button>'; }
        else if (!s.left) line = T('mx_bg_done');
        else { line = T('mx_bg_idle', { n: Number(s.left).toLocaleString() }); btn = '<button type="button" class="mx-btn primary" data-m="bgstart">' + esc(T('mx_bg_start')) + '</button>'; }
        return '<div class="mx-keyrow"><span class="mx-bgtxt"><b>' + esc(T('mx_bg_title')) + '</b><span' + (btn.indexOf('bgstop') > 0 ? ' class="run"' : '') + '>' + esc(line) + '</span></span>' + btn + '</div>'
            + '<div class="mx-hint">' + esc(T('mx_bg_d')) + '</div>';
    }
    function bgPaint() { const el = document.getElementById('mx-bgfill'); if (el) el.innerHTML = bgHtml(); }
    async function bgPoll(op) {
        clearTimeout(BG.timer);
        const r = await api('media_net_bg', {}, 'POST', { op: op || 'status' });
        if (r && r.success) {
            BG.st = r;
            if (op === 'start' && r.run) BG.startedAt = Date.now();   // 갈래가 첫 표시를 남기기 전(몇 초)에도 '받는 중'으로 — 다시 [시작]을 누르지 않게
            // 갈래 부르기 — 시작할 때, 그리고 돌리는 중인데 모자란 갈래가 있으면(요청이 닿지 않았거나 먼저 끝남·남은 것이 있을 때) 다시. 이미 도는 갈래는 서버가 바로 돌려보냄(갈래 잠금)
            const short = r.run && r.left > 0 && (r.alive || 0) < (r.shards || 0) && Date.now() - BG.startedAt > 8000 && op !== 'stop';
            if (r.run && ((op === 'start' && !r.already) || short)) for (let i = 0; i < (r.shards || 0); i++) api('media_net_bg_run', {}, 'POST', { shard: i, gen: r.gen }).catch(() => {});
            if (short) BG.startedAt = Date.now();
        }
        bgPaint();
        if (!modal.hidden && M.view === 'list' && document.getElementById('mx-bgfill')) BG.timer = setTimeout(() => bgPoll(), 4000);
        return r;
    }
    // 서버를 다시 켜서 멈춘 전체 받기를 이어서 — 관리자가 미디어 화면을 열 때 한 번
    let bgResumed = false;
    async function bgResume() {
        if (bgResumed || !S.isAdmin || SEC !== 'video') return;
        bgResumed = true;
        const r = await api('media_net_bg', {}, 'POST', { op: 'status' });
        if (r && r.success && r.run && !r.alive && r.left > 0) bgPoll('start');
    }
    function drawManage() {
        const r = S.adminData || {};
        const libs = r.all_libs || [];
        const sts = r.storages || [];
        let h = '<div class="mx-libs">';
        if (!libs.length) h += '<div class="mx-hint" style="color:var(--mx-muted)">' + esc(T('mx_m_none')) + '</div>';
        libs.forEach((l) => {
            h += '<div class="mx-lib" data-m="edit" data-id="' + l.id + '" title="' + esc(T('mx_m_setting')) + '">' + typeIcon(l.type, l.label) + '<span class="mx-li"><b>' + esc(l.name) + '</b><span>' + esc((l.label || T('mx_type_' + l.type)) + ' · ' + (l.storage_name || '#' + l.storage_id) + ' / ' + ((l.paths && l.paths.length > 1) ? T('mx_m_nfolders', { n: l.paths.length }) : (l.path || T('mx_m_root'))) + ' · ' + rfLabel(l.refresh === undefined ? 30 : l.refresh) + (l.net === 'metatube' ? ' · MetaTube' : (l.net === 'both' ? ' · TMDB+MetaTube' : (l.net === 'off' ? ' · ' + T('mx_net_src_off') : ''))) + (l.usable ? '' : ' · ' + T('mx_m_unusable'))) + '</span></span>'
                + '<button type="button" class="mx-icon-btn" data-m="rescan" data-id="' + l.id + '" title="' + esc(T('mx_m_rescan')) + '" aria-label="' + esc(T('mx_m_rescan') + ' ' + l.name) + '">' + ico('refresh') + '</button>'
                + '<button type="button" class="mx-icon-btn" data-m="edit" data-id="' + l.id + '" title="' + esc(T('mx_m_setting')) + '" aria-label="' + esc(T('mx_m_setting') + ' ' + l.name) + '">' + ico('gear') + '</button>'
                + '<button type="button" class="mx-icon-btn" data-m="del" data-id="' + l.id + '" title="' + esc(T('mx_m_delete')) + '" aria-label="' + esc(T('mx_m_delete') + ' ' + l.name) + '">' + ico('trash') + '</button></div>';
        });
        h += '</div>';
        if (M.view === 'list' && SEC === 'video' && libs.length) h += '<div class="mx-bgfill" id="mx-bgfill">' + bgHtml() + '</div>';   // ★ (2026-12-09 02:02, 499차 펜닐 요청 '파일이 수만 개 — 개선 필요' · 펜닐 결정: 창 닫아도 서버가 끝까지 · TMDB 4편 동시 · MetaTube 한 편씩+1초)
        if (M.view !== 'form') {   // ★ (2026-12-08 00:19, 450차 펜닐 요청) 목록 화면
            h += '<div class="mx-modal-foot">' + (r.sec ? '<button type="button" class="mx-btn" data-m="common" style="margin-right:auto">' + ico('gear') + esc(T('mx_m_common')) + '</button>' : '')   // ★ (2026-12-08 07:56, 458차 펜닐 요청) 공통 설정(종전 454차 [인터넷 정보]도 이 안으로)
                + '<button type="button" class="mx-btn" data-m="cancel">' + esc(T('mx_m_close')) + '</button>'
                + '<button type="button" class="mx-btn primary" data-m="new">' + ico('plus') + esc(T('mx_m_new')) + '</button></div>';
            if (M.view === 'common') h = commonHtml(r);
            if (M.view === 'nethelp') h = helpHtml();   // ★ (2026-12-08 23:21, 485차 펜닐 요청)
            $('#mx-modal-body').innerHTML = h;
            if (document.getElementById('mx-bgfill')) bgPoll();   // ★ (2026-12-09 02:02, 499차) 전체 받기 상태를 새로 봄(창이 열려 있는 동안 4초마다)
            return;
        }
        h = '<div class="mx-ftop"><button type="button" class="mx-btn" data-m="list">' + ico('back') + esc(T('mx_m_list')) + '</button>';   // ★ (2026-12-08 00:19, 450차 펜닐 요청) 설정 화면 — 목록은 빼고 이 라이브러리만
        const types = SEC === 'music' ? ['music'] : (SEC === 'photo' ? ['photo'] : ['movie', 'tv', 'home']);   // ★ (2026-12-07 09:23, 429차 펜닐 요청) 사진은 사진 화면에서만
        //   // ★ (2026-12-06 17:52, 414차 펜닐 요청) 음악은 음악 화면에서만 만듦
        const ed = M.edit || { id: 0, name: '', type: types[0], label: '', storage_id: sts[0] ? sts[0].id : 0, path: '', paths: [], refresh: 30 };
        if (ed.refresh === undefined) ed.refresh = 30;   // ★ (2026-12-07 23:42, 444차 펜닐 요청)
        if (!ed.group) ed.group = 'auto';   // ★ (2026-12-08 00:04, 448차 펜닐 요청)
        M.edit = ed;
        if (!Array.isArray(ed.paths)) ed.paths = [];   // ★ (2026-12-07 17:57, 430차 펜닐 요청) 연결한 폴더들(같은 스토리지)
        // ★ (2026-12-06 23:11, 424차 펜닐 요청) 종류 '기타' — 이름(label)을 적고, 미디어 화면은 보여 주는 방식(영화식·TV식·홈 비디오식)을 고름(음악 화면은 앨범식 하나)
        const kind = ed.label ? 'other' : ed.type;
        const descKey = (v) => 'mx_m_type_' + v + '_d' + (v === 'other' && SEC !== 'video' ? (SEC === 'photo' ? '_ph' : '_mu') : '');
        h += '<h3>' + esc(ed.id ? T('mx_m_setting') + ' · ' + ed.name : T('mx_m_new')) + '</h3></div>';   // 목록 단추와 제목을 한 줄에
        if (!sts.length) {
            h += '<div class="mx-hint" style="color:var(--mx-muted)">' + esc(T('mx_m_no_storage')) + '</div>';
        } else {
            h += '<div class="mx-field"><label for="mx-f-name">' + esc(T('mx_m_name')) + '</label><input class="mx-input" id="mx-f-name" maxlength="60" value="' + esc(ed.name) + '"></div>'
                + '<div class="mx-field"><span class="mx-flabel" id="mx-f-type-l">' + esc(T('mx_m_type')) + '</span><div class="mx-radios" role="radiogroup" aria-labelledby="mx-f-type-l">'
                + types.concat(['other']).map((t) => '<label title="' + esc(T(descKey(t))) + '"><input type="radio" name="mx-f-type" value="' + t + '"' + (kind === t ? ' checked' : '') + '>' + esc(T('mx_type_' + t)) + '</label>').join('') + '</div>'
                + '<span class="mx-hint" id="mx-f-type-d">' + esc(T(descKey(kind))) + '</span>'
                + '<div class="mx-other" id="mx-f-other"' + (kind === 'other' ? '' : ' hidden') + '><input class="mx-input" id="mx-f-label" maxlength="20" placeholder="' + esc(T('mx_m_other_ph')) + '" aria-label="' + esc(T('mx_m_other_name')) + '" value="' + esc(ed.label || '') + '">'
                + (SEC !== 'video' ? '' : '<select class="mx-select" id="mx-f-base" aria-label="' + esc(T('mx_m_other_base')) + '">' + ['movie', 'tv', 'home'].map((t) => '<option value="' + t + '"' + (ed.type === t ? ' selected' : '') + '>' + esc(T('mx_m_base_' + t)) + '</option>').join('') + '</select>')
                + '</div></div>'
                // ★ (2026-12-08 12:41, 464차 펜닐 요청) 인터넷 정보 — TMDB(영화·드라마, 기본) · MetaTube(JAV 품번 — 영화·홈 비디오 방식) · 받지 않음
                // ★ (2026-12-09 00:27, 490차 펜닐 요청 '인터넷 정보 복수로도 선택') 하나만 고르던 것을 TMDB·MetaTube 따로 체크(둘 다 = both, 둘 다 끔 = 받지 않음)
                + (SEC !== 'video' ? '' : '<div class="mx-field"><span class="mx-flabel">' + esc(T('mx_net_src')) + '</span><div class="mx-radios mx-h2col" id="mx-f-net">'
                    + [['tmdb', ['tmdb', 'both']], ['metatube', ['metatube', 'both']]].map(([v, on]) => '<label><input type="checkbox" value="' + v + '"' + (on.includes(ed.net || 'tmdb') ? ' checked' : '') + '>' + esc(T('mx_net_src_' + v)) + '</label>').join('') + '</div>'
                    + '<span class="mx-hint">' + esc(T('mx_net_src_d')) + '</span></div>')
                + '<div class="mx-field"><label for="mx-f-st">' + esc(T('mx_m_storage')) + '</label><select class="mx-select" id="mx-f-st">'
                + sts.map((s) => '<option value="' + s.id + '"' + (String(s.id) === String(ed.storage_id) ? ' selected' : '') + '>' + esc(s.name) + '</option>').join('') + '</select></div>'
                + '<div class="mx-field"><span class="mx-flabel">' + esc(T('mx_m_folder')) + '</span><div class="mx-picker"><div class="mx-picker-head">'
                + '<button type="button" class="mx-icon-btn" id="mx-p-up" aria-label="' + esc(T('mx_m_up')) + '" title="' + esc(T('mx_m_up')) + '">' + ico('up') + '</button>'
                + '<span class="mx-pp" id="mx-p-path"></span>'
                + '<button type="button" class="mx-btn mx-addp" data-m="addpath" title="' + esc(T('mx_m_addpath')) + '">' + ico('plus') + esc(T('mx_m_addpath_s')) + '</button>'   // ★ (2026-12-08 00:19, 450차 펜닐 요청) [이 폴더 넣기]를 폴더 칸 머리 줄로(한 줄 줄임)
                + '</div><div class="mx-picker-list" id="mx-p-list"></div></div>'
                // ★ (2026-12-07 17:57, 430차 펜닐 요청) 폴더 여러 개 — [이 폴더 넣기]로 더하고 ✕ 로 뺌. 하나도 안 넣으면 종전처럼 위에서 고른 폴더 하나
                + '<div class="mx-paths" id="mx-paths"></div>'
                + '<span class="mx-hint">' + esc(T(SEC === 'music' ? 'mu_m_hint' : (SEC === 'photo' ? 'ph_m_hint' : 'mx_m_hint'))) + '</span></div>'
                // ★ (2026-12-08 07:56, 458차 펜닐 요청) 앨범 묶기(448차)·자동 다시 읽기(444차)는 라이브러리마다 두지 않고 목록 아래 [공통 설정]으로
                + '<div class="mx-modal-foot">'
                + '<button type="button" class="mx-btn" data-m="cancel">' + esc(T('mx_m_cancel')) + '</button>'
                + '<button type="button" class="mx-btn primary" data-m="save">' + esc(T('mx_m_save')) + '</button></div>';
        }
        $('#mx-modal-body').innerHTML = h;
        if (sts.length) { M.sid = Number($('#mx-f-st').value); M.browsePath = ed.path || ''; browse(); drawPaths(); }
        modal.querySelectorAll('input[name="mx-f-type"]').forEach((r) => r.addEventListener('change', () => {
            const d = $('#mx-f-type-d'); if (d) d.textContent = T(descKey(r.value));
            const o = $('#mx-f-other'); if (o) { o.hidden = r.value !== 'other'; if (!o.hidden) { const li = $('#mx-f-label'); if (li) li.focus(); } }   // ★ (2026-12-06 23:11, 424차 펜닐 요청)
        }));
        const st = $('#mx-f-st');
        if (st) st.onchange = () => { M.sid = Number(st.value); M.browsePath = ''; if (M.edit) M.edit.paths = []; browse(); drawPaths(); };   // ★ (2026-12-07 17:57, 430차 펜닐 요청) 폴더는 스토리지마다라 비움
        const up = $('#mx-p-up');
        if (up) up.onclick = () => { M.browsePath = parentOf(M.browsePath); browse(); };
    }
    // ★ (2026-12-07 23:42, 444차 펜닐 요청) 자동 다시 읽기 주기 이름
    function rfLabel(n) {
        n = Number(n);
        if (!n) return T('mx_m_rf_off');
        if (n < 60) return T('mx_m_rf_min', { n });
        if (n < 1440) return T('mx_m_rf_hour', { n: n / 60 });
        return T('mx_m_rf_day');
    }
    // ★ (2026-12-07 17:57, 430차 펜닐 요청) 연결한 폴더 목록
    function drawPaths() {
        const box = $('#mx-paths');
        if (!box || !M.edit) return;
        const ps = M.edit.paths || [];
        box.innerHTML = ps.length
            ? '<span class="mx-flabel">' + esc(T('mx_m_paths', { n: ps.length })) + '</span>' + ps.map((p, i) => '<div class="mx-path"><span title="' + esc('/' + p) + '">‎' + esc(p ? '/' + p : T('mx_m_root')) + '</span>'
                + '<button type="button" class="mx-icon-btn" data-m="delpath" data-i="' + i + '" aria-label="' + esc(T('mx_m_delpath') + ' ' + (p || T('mx_m_root'))) + '" title="' + esc(T('mx_m_delpath')) + '">' + ico('x') + '</button></div>').join('')
            : '<span class="mx-hint">' + esc(T('mx_m_paths_none')) + '</span>';
    }
    let browseSeq = 0;
    async function browse() {
        const my = ++browseSeq;
        const pathEl = $('#mx-p-path');
        const list = $('#mx-p-list');
        if (!pathEl || !list) return;
        pathEl.textContent = '‎' + (M.browsePath ? '/' + M.browsePath : T('mx_m_root'));
        pathEl.title = M.browsePath || T('mx_m_root');
        $('#mx-p-up').disabled = !M.browsePath;
        list.innerHTML = '<div class="mx-empty">…</div>';
        const r = await api('files', { storage_id: M.sid, path: M.browsePath });
        if (my !== browseSeq) return;
        if (!r || !r.success) { list.innerHTML = '<div class="mx-empty">' + esc((r && r.error) || T('mx_load_fail')) + '</div>'; return; }
        const dirs = (r.items || []).filter((x) => x && (x.is_dir || x.isDir)).sort((a, b) => cmpText(a.name, b.name));
        list.innerHTML = dirs.length ? dirs.map((x) => '<button type="button" data-dir="' + esc(x.name) + '">' + ico('folder') + '<span>' + esc(x.name) + '</span></button>').join('') : '<div class="mx-empty">-</div>';
    }
    // ★ (2026-12-08 23:21, 485차 펜닐 요청) 설정 도우미 — 도커 있음·없음, 포트·토큰·주소를 바꾸면 명령을 다시 그림(글자를 치는 중엔 그대로, 칸을 벗어날 때)
    $('#mx-modal-body').addEventListener('change', (e) => {
        if (M.view !== 'nethelp' || !M.help) return;
        const t = e.target;
        if (t.name === 'mx-h-dk') M.help.docker = t.value === '1';
        else if (t.name === 'mx-h-wp') M.help.warp = t.value === '1';   // ★ (2026-12-08 23:55, 486차 펜닐 요청)
        else if (t.id === 'mx-h-port') { const n = parseInt(t.value, 10); if (n >= 1 && n <= 65535) M.help.port = n; }
        else if (t.id === 'mx-h-tok') { const v = t.value.trim(); if (/^[A-Za-z0-9._~+\/=\-]{0,256}$/.test(v)) M.help.token = v; }
        else if (t.id === 'mx-h-addr') M.help.addr = t.value.trim();
        else return;
        drawManage();
    });
    $('#mx-modal-body').addEventListener('click', async (e) => {
        const d = e.target.closest('[data-dir]');
        if (d) { M.browsePath = M.browsePath ? M.browsePath + '/' + d.dataset.dir : d.dataset.dir; browse(); return; }
        const b = e.target.closest('[data-m]');
        if (!b) return;
        const m = b.dataset.m;
        const libs = (S.adminData && S.adminData.all_libs) || [];
        const lib = libs.find((l) => String(l.id) === String(b.dataset.id));
        if (m === 'cancel') { closeModal(); return; }
        if (m === 'addpath' && M.edit) {   // ★ (2026-12-07 17:57, 430차 펜닐 요청)
            const p = M.browsePath || '';
            const ps = M.edit.paths;
            if (ps.includes(p)) { toast(T('mx_m_path_dup'), true); return; }
            const bad = ps.find((q) => q === '' || p === '' || (p + '/').indexOf(q + '/') === 0 || (q + '/').indexOf(p + '/') === 0);
            if (bad !== undefined) { toast(T('mx_m_path_nested', { a: '/' + bad, b: '/' + p }), true); return; }
            if (ps.length >= 20) { toast(T('mx_m_path_many'), true); return; }
            ps.push(p);
            drawPaths();
            return;
        }
        if (m === 'delpath' && M.edit) { M.edit.paths.splice(Number(b.dataset.i), 1); drawPaths(); return; }
        if (m === 'new') { M.edit = null; M.view = 'form'; drawManage(); return; }
        if (m === 'list') { M.edit = null; M.view = 'list'; drawManage(); return; }   // ★ (2026-12-08 00:19, 450차 펜닐 요청)
        if (m === 'common') { M.edit = null; M.view = 'common'; drawManage(); return; }   // ★ (2026-12-08 07:56, 458차 펜닐 요청)
        if (m === 'csave') {   // ★ (2026-12-08 07:56, 458차) 공통 설정 저장 — 주기·묶기, TMDB 칸에 새 키를 넣었으면 키도
            const rfEl = $('#mx-c-rf'), grEl = $('#mx-c-grp'), inp = $('#mx-f-tmdb');
            const body = { section: SEC === 'music' || SEC === 'photo' ? SEC : 'video', refresh: Number(rfEl ? rfEl.value : 30) };
            if (grEl) body.group = grEl.value;
            const key = inp ? inp.value.trim() : '';
            // ★ (2026-12-08 12:41, 464차 펜닐 요청) MetaTube 주소가 바뀌었거나 토큰을 새로 적었으면 같이 저장(주소를 비우면 주소·토큰 지움)
            const mtEl = $('#mx-f-mt'), mttEl = $('#mx-f-mtt');
            const net0 = (S.adminData && S.adminData.net) || {};
            const netBody = {};
            if (key) netBody.tmdb_key = key;
            if (mtEl && mtEl.value.trim() !== (net0.mt_url || '')) netBody.mt_url = mtEl.value.trim();
            if (mttEl && mttEl.value.trim()) netBody.mt_token = mttEl.value.trim();
            const muEl = $('#mx-c-mu');   // ★ (2026-12-08 14:03, 470차 펜닐 요청)
            if (muEl && (muEl.value === '1') !== !!net0.mu_on) netBody.mu_on = muEl.value === '1' ? 1 : 0;
            b.disabled = true;
            const r1 = await api('media_sec_save', {}, 'POST', body);
            let r2 = null;
            if (r1 && r1.success && Object.keys(netBody).length) r2 = await api('media_net_save', {}, 'POST', netBody);
            b.disabled = false;
            if (!r1 || !r1.success) { toast((r1 && r1.error) || T('mx_load_fail'), true); return; }
            const grpChanged = S.adminData && S.adminData.sec && body.group && S.adminData.sec.group !== body.group;
            if (S.adminData) S.adminData.sec = r1.sec;
            if (Object.keys(netBody).length && (!r2 || !r2.success)) { toast((r2 && r2.error) || T('mx_load_fail'), true); return; }   // 주기는 저장됨, 키·MetaTube 만 안 됨(적은 값은 그대로 둠 — 고쳐 다시 저장)
            if (r2 && S.adminData) { S.adminData.net = SEC === 'music' ? { mu_on: !!(r2.net && r2.net.mu_on) } : r2.net; S.libData = {}; }   // ★ (2026-12-08 14:03, 470차 펜닐 요청) 음악 화면은 켬 값만   // 다음에 열 때 목록을 새로(받아 둔 포스터)
            toast(T('mx_m_saved'));
            if (grpChanged) { S.libData = {}; await afterChange(); return; }   // 묶기가 바뀌면 음악 목록을 새로(서버가 다시 묶음 — 라이브러리 저장 때와 같은 길)
            drawManage();
            return;
        }
        if (m === 'mttest') {   // ★ (2026-12-08 12:41, 464차 펜닐 요청) MetaTube [연결 시험] — 저장된 주소·토큰으로
            b.disabled = true;
            const r = await api('media_net_test', {}, 'POST', {});
            b.disabled = false;
            if (r && r.success) toast(T('mx_net_mt_ok', { n: r.providers }) + clearedTxt(r));
            else toast((r && r.error) || T('mx_load_fail'), true);
            return;
        }
        if (m === 'tmdbtest') {   // ★ (2026-12-08 22:38, 481차 펜닐 요청) TMDB [연결 시험] — 저장된 키로
            b.disabled = true;
            const r = await api('media_net_test', {}, 'POST', { kind: 'tmdb' });
            b.disabled = false;
            if (r && r.success) toast(T('mx_net_tmdb_ok') + clearedTxt(r));
            else toast((r && r.error) || T('mx_load_fail'), true);
            return;
        }
        if (m === 'nethelp') {   // ★ (2026-12-08 23:21, 485차 펜닐 요청) 설정 도우미 열기 — 이 서버 정보를 받아 그림
            M.view = 'nethelp'; M.helpK = b.dataset.k || 'tmdb'; M.env = null; drawManage();
            const r = await api('media_net_env', {}, 'POST', {});
            if (M.view !== 'nethelp') return;
            if (!r || !r.success) { toast((r && r.error) || T('mx_load_fail'), true); M.view = 'common'; drawManage(); return; }
            M.env = r.env;
            const net0 = (S.adminData && S.adminData.net) || {};
            const port = r.env.port || 8080;
            M.help = { docker: !!r.env.oo, warp: true, port, token: randToken(), addr: net0.mt_url && r.env.in_docker ? net0.mt_url : (r.env.in_docker ? 'http://HOST-IP:' + port : '') };
            drawManage();
            return;
        }
        if (m === 'hopen') { b.classList.toggle('open'); return; }   // ★ (2026-12-08 23:55, 486차) 긴 명령은 4줄까지 접어 두고 누르면 모두(창 높이 그대로) — [복사]는 늘 전체
        if (m === 'hcopy') {   // ★ (2026-12-08 23:21, 485차 펜닐 요청) 명령 복사 — http 주소에선 navigator.clipboard 가 없을 수 있어 고른 뒤 execCommand 로도
            const txt = (b.previousElementSibling && b.previousElementSibling.textContent) || '';
            let ok = false;
            try { if (navigator.clipboard && window.isSecureContext) { await navigator.clipboard.writeText(txt); ok = true; } } catch (e) {}
            if (!ok) { const ta = document.createElement('textarea'); ta.value = txt; ta.style.position = 'fixed'; ta.style.opacity = '0'; document.body.appendChild(ta); ta.select(); try { ok = document.execCommand('copy'); } catch (e) {} ta.remove(); }
            toast(ok ? T('mx_h_copied') : T('mx_load_fail'), !ok);
            return;
        }
        if (m === 'hsave') {   // ★ (2026-12-08 23:21, 485차 펜닐 요청) 도우미의 주소·토큰 저장 → 바로 연결 시험(창 그대로)
            const H = M.help || {};
            const addr = (M.env && M.env.in_docker ? String(H.addr || '') : 'http://127.0.0.1:' + H.port).trim();
            b.disabled = true;
            const r1 = await api('media_net_save', {}, 'POST', H.token ? { mt_url: addr, mt_token: H.token } : { mt_url: addr });
            if (r1 && r1.success && S.adminData) { S.adminData.net = r1.net; S.libData = {}; }
            const r2 = r1 && r1.success ? await api('media_net_test', {}, 'POST', {}) : null;
            b.disabled = false;
            if (!r1 || !r1.success) { toast((r1 && r1.error) || T('mx_load_fail'), true); return; }
            if (r2 && r2.success) toast(T('mx_net_mt_ok', { n: r2.providers }) + clearedTxt(r2));
            else toast((r2 && r2.error) || T('mx_load_fail'), true);
            return;
        }
        if (m === 'bgstart' || m === 'bgstop') {   // ★ (2026-12-09 02:02, 499차 펜닐 요청 '파일이 수만 개 — 개선 필요' · 펜닐 결정: 창 닫아도 서버가 끝까지 · TMDB 4편 동시 · MetaTube 한 편씩+1초)
            b.disabled = true;
            const r = await bgPoll(m === 'bgstart' ? 'start' : 'stop');
            if (r && r.success) toast(T(m === 'bgstart' ? 'mx_bg_started' : 'mx_bg_stopped'));
            else toast((r && r.error) || T('mx_load_fail'), true);
            return;
        }
        if (m === 'mutest') {   // ★ (2026-12-08 22:59, 483차 펜닐 요청) 음악 인터넷 정보 [연결 시험] — MusicBrainz·앨범 그림·가사 각각
            b.disabled = true;
            const r = await api('media_net_test', {}, 'POST', { kind: 'music' });
            b.disabled = false;
            if (r && r.success) toast(T('mu_net_t_ok') + clearedTxt(r));
            else toast((r && r.error) || T('mx_load_fail'), true);
            return;
        }
        if (m === 'netclear') {
            if (!window.confirm(T('mx_net_tmdb_clear_q'))) return;
            b.disabled = true;
            const r = await api('media_net_save', {}, 'POST', { tmdb_clear: 1 });
            b.disabled = false;
            if (!r || !r.success) { toast((r && r.error) || T('mx_load_fail'), true); return; }
            if (S.adminData) S.adminData.net = r.net;
            S.libData = {};
            drawManage();
            toast(T('mx_m_saved'));
            return;
        }
        // ★ (2026-12-07 22:30, 432차 재검토) 폴더가 하나면 목록을 비워 둠 — 종전(430차)엔 [고치기]가 목록을 [지금 폴더]로 채워, 위에서 다른 폴더를 골라 저장해도 바뀌지 않았음(재현: 가요 → 팝 저장 후에도 가요)
        if (m === 'edit' && lib) { M.edit = { id: lib.id, name: lib.name, type: lib.type, label: lib.label || '', storage_id: lib.storage_id, path: lib.path, paths: (lib.paths && lib.paths.length > 1) ? lib.paths.slice() : [], refresh: lib.refresh === undefined ? 30 : lib.refresh, group: lib.group || 'auto', net: lib.net || 'tmdb' }; M.view = 'form'; drawManage(); return; }   // ★ (2026-12-07 23:42, 444차 펜닐 요청) 주기도
        if (m === 'del' && lib) {
            if (!window.confirm(T('mx_m_delete_q', { name: lib.name }))) return;
            const r = await api('media_lib_delete', {}, 'POST', { id: lib.id });
            if (!r || !r.success) { toast((r && r.error) || T('mx_load_fail'), true); return; }
            if (M.edit && String(M.edit.id) === String(lib.id)) M.edit = null;
            await afterChange();
            return;
        }
        if (m === 'rescan' && lib) {
            b.disabled = true;
            const r = await api('media_lib_rescan', {}, 'POST', { id: lib.id });
            b.disabled = false;
            if (!r || !r.success) { toast((r && r.error) || T('mx_load_fail'), true); return; }
            delete S.libData[lib.id];
            toast(r.pending ? T('mx_m_rescan_bg') : (T('mx_m_rescanned', { n: r.count }) + (r.truncated ? ' · ' + T('mx_truncated') : '')), r.pending ? 'info' : false);   // ★ (2026-12-08 13:28, 466차 펜닐 요청) 뒤에서 이어 읽기는 안내(청록)   // ★ (2026-12-07 17:57, 430차 펜닐 요청) 큰 라이브러리는 뒤에서 이어 읽음
            if (r.pending) bgRefresh(lib.id);
            route();
            return;
        }
        if (m === 'save') {
            const name = $('#mx-f-name').value.trim();
            const typeEl = modal.querySelector('input[name="mx-f-type"]:checked');
            const body = { id: M.edit ? M.edit.id : 0, name, type: typeEl ? typeEl.value : '', label: '', storage_id: M.sid, path: M.browsePath };
            const _ps = (M.edit && M.edit.paths && M.edit.paths.length) ? M.edit.paths.slice() : [M.browsePath || ''];   // ★ (2026-12-07 17:57, 430차 펜닐 요청) 넣은 폴더가 없으면 위에서 고른 폴더 하나(종전과 같음)
            body.paths = _ps;
            body.path = _ps[0];
            const netEl = $('#mx-f-net');   // ★ (2026-12-08 12:41, 464차 펜닐 요청)
            if (netEl) {   // ★ (2026-12-09 00:27, 490차 펜닐 요청 '인터넷 정보 복수로도 선택')
                const on = (v) => !!netEl.querySelector('input[value="' + v + '"]:checked');
                body.net = on('tmdb') && on('metatube') ? 'both' : (on('tmdb') ? 'tmdb' : (on('metatube') ? 'metatube' : 'off'));
            }
            if (body.type === 'other') {   // ★ (2026-12-06 23:11, 424차 펜닐 요청) 기타 — 이름 + 보여 주는 방식
                body.label = ($('#mx-f-label').value || '').trim();
                if (!body.label) { toast(T('mx_m_other_need'), true); $('#mx-f-label').focus(); return; }
                body.type = SEC !== 'video' ? SEC : (($('#mx-f-base') || {}).value || 'movie');   // ★ (2026-12-07 09:23, 429차 펜닐 요청) 사진 화면은 사진
            }
            b.disabled = true;
            const r = await api('media_lib_save', {}, 'POST', body);
            b.disabled = false;
            if (!r || !r.success) { toast((r && r.error) || T('mx_load_fail'), true); return; }
            M.edit = { id: r.id, name: body.name, type: body.type, label: body.label, storage_id: body.storage_id, path: body.path, paths: body.paths.length > 1 ? body.paths.slice() : [], refresh: body.refresh, group: body.group || 'auto', net: body.net || 'tmdb' };   // ★ (2026-12-07 22:30, 432차 재검토) 위와 같음(저장 뒤 다시 골라 저장해도 바뀌게)
            delete S.libData[r.id];
            toast(T('mx_m_saved'));
            await afterChange();
        }
    });
    async function afterChange() {
        const r = await api('media_libs');
        if (r && r.success) { S.adminData = r; S.libs = r.libs || []; }
        if (!modal.hidden) drawManage();
        route();
    }

    // ★ (2026-12-06 17:10, 413차 펜닐 요청) 음악 화면(fs-media-music.js)에 공통 도구를 넘김
    const BASE_TITLE = document.title;
    if (window.MXMusic) {
        try {
            MXMusic.init({ api, T, esc, ico, thumbUrl, fileUrl, folderHref, toast, store, S, main, fmtSize, fmtDate, hue, cmpText, b64, baseName, parentOf,
                showError, renderChrome, libById, getLibData, baseTitle: BASE_TITLE, modalHidden: () => modal.hidden, folderHtml, bgRefresh, openModal, autoMore });   // ★ (2026-12-08 15:46, 479차) autoMore   // ★ (2026-12-07 22:51, 434차 펜닐 제보) 가사 창   // ★ (2026-12-07 17:57, 430차 펜닐 요청) 폴더 보기·이어 읽기
        } catch (e) {}
    }

    // ★ (2026-12-07 09:23, 429차 펜닐 요청) 사진 화면(fs-media-photo.js)에 공통 도구를 넘김
    if (window.MXPhoto) {
        try {
            MXPhoto.init({ api, T, esc, ico, thumbUrl, fileUrl, folderHref, toast, store, S, main, fmtSize, fmtDate, fmtTime, hue, cmpText, b64, baseName, parentOf,
                showError, renderChrome, libById, getLibData, baseTitle: BASE_TITLE, modalHidden: () => modal.hidden, openManage });
        } catch (e) {}
    }

    // ===== 시작 =====
    (async () => {
        try {
            await loadLibs();
        } catch (e) { showError(e.message); return; }
        route();
        firstRoute = false;
    })();
})();

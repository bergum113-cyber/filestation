/**
 * ★ (2026-12-07 09:23, 429차 펜닐 요청) 사진(갤러리) 화면(gallery.php) — 시안 '갤러리 시안' A(타임라인: 날짜별 정사각 격자) + C(앨범: 폴더마다 앨범) + D(사진 보기: 아래 필름 줄 + 오른쪽 정보 창),
 *   휴대폰은 F(4칸 격자 · 아래 탭)·G(사진 보기 — 아래 단추 줄) 모양. 강조색 파랑, 틀(왼쪽 메뉴·관리 창)은 미디어·음악과 같음
 *   주소: #/ 모든 사진 · #/lib/<번호> 그 라이브러리 사진 · #/albums[/<번호>] 앨범 · #/palbum/<번호>/<폴더> 앨범 하나 · #/photo/<번호>/<열쇠> 사진 보기
 *   서버: media_items(사진 목록 — api/MediaLibrary.php buildPhotos: 경로·크기·수정 시각·찍은 날(t)·가로세로), image_exif(정보 창의 촬영 정보 — 웹하드 EXIF 와 같은 것),
 *         thumbnail(격자·필름 줄), download(원본 보기·받기). 권한은 서버가 거른 목록 그대로(폴더 권한·숨김 항목)
 *   사진 보기는 격자 위에 덮는 창 — 닫으면 격자를 다시 그리지 않아 보던 자리 그대로
 *   fs-media.js 가 공통 도구를 넘겨 줌(MXPhoto.init) — 동영상·음악 화면 코드는 그대로
 */
(function () {
    'use strict';
    let C = null;
    const MX = window.MX || { L: {} };
    const $ = (s, r) => (r || document).querySelector(s);
    const LOC = MX.lang === 'en' ? 'en-US' : 'ko-KR';
    const mkFmt = (o) => { try { return new Intl.DateTimeFormat(LOC, o); } catch (e) { return null; } };
    const F_DAY = mkFmt({ month: 'long', day: 'numeric', weekday: 'long' });
    const F_DAYY = mkFmt({ year: 'numeric', month: 'long', day: 'numeric', weekday: 'long' });
    const F_DATE = mkFmt({ year: 'numeric', month: 'long', day: 'numeric' });
    const F_WD = mkFmt({ weekday: 'short' });
    const F_HM = mkFmt({ hour: 'numeric', minute: '2-digit' });
    const F_MON = mkFmt({ month: 'short' });
    const fmt = (f, sec) => { const d = new Date(sec * 1000); return f ? f.format(d) : d.toLocaleString(); };
    const fmtFull = (sec) => fmt(F_DATE, sec) + ' (' + fmt(F_WD, sec) + ') ' + fmt(F_HM, sec);   // 2026년 12월 6일 (일) 오전 11:00
    const SIZES = [90, 120, 150, 190, 240];   // 크기 막대 1~5 → 칸 최소 너비(px)
    const CHUNK = 360;   // 한 번에 그리는 사진 수(나머지는 내려가면 이어서)

    const PI = {
        back: '<path d="M15 5l-7 7 7 7"/>',
        prev: '<path d="M15 5l-7 7 7 7"/>',
        next: '<path d="M9 5l7 7-7 7"/>',
        info: '<circle cx="12" cy="12" r="9"/><path d="M12 11v6M12 7.5v.5"/>',
        download: '<path d="M12 4v11M7 10l5 5 5-5M5 20h14"/>',
        play: '<path d="M7 5.4v13.2c0 .9 1 1.4 1.7 1l10.4-6.6c.7-.4.7-1.5 0-2L8.7 4.4C8 4 7 4.5 7 5.4z" fill="currentColor" stroke="none"/>',
        pause: '<rect x="6" y="5" width="4" height="14" rx="1.5" fill="currentColor" stroke="none"/><rect x="14" y="5" width="4" height="14" rx="1.5" fill="currentColor" stroke="none"/>',
        folder: '<path d="M3 6a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/>',
        photo: '<rect x="3" y="4" width="18" height="16" rx="2"/><circle cx="9" cy="10" r="2"/><path d="M21 16l-5-5-9 9"/>',
        x: '<path d="M6 6l12 12M18 6L6 18"/>'
    };
    const pi = (n, cls) => '<svg class="mx-i' + (cls ? ' ' + cls : '') + '" viewBox="0 0 24 24" aria-hidden="true">' + (PI[n] || '') + '</svg>';

    const P = { grid: null, ctx: null, exif: {}, size: 3, albumSort: 'recent' };

    // ===== 목록 =====
    function mk(l, sid, it) {
        const path = String(it.path || '');
        return { lib: String(l.id), libName: l.name, sid, key: it.key, path, name: C.baseName(path), dir: C.parentOf(path), size: it.size || 0,
            mtime: it.mtime || 0, t: it.t || it.mtime || 0, exifT: !!it.t, w: it.w || 0, h: it.h || 0 };
    }
    async function loadPhotos(libId) {
        const libs = libId ? [C.libById(libId)].filter(Boolean) : C.S.libs.slice();
        const ds = await Promise.all(libs.map((l) => C.getLibData(l.id).then((d) => [l, d])));
        const out = [];
        ds.forEach(([l, d]) => (d.items || []).forEach((it) => { if (it && it.kind === 'photo') out.push(mk(l, d.storage_id, it)); }));
        out.sort((a, b) => (b.t - a.t) || C.cmpText(a.path, b.path));
        return out;
    }
    const thumb = (p, size) => C.thumbUrl(p.sid, p.path, size || 400);
    const photoHref = (p) => '#/photo/' + encodeURIComponent(p.lib) + '/' + encodeURIComponent(p.key);
    const albumHref = (lib, dir) => '#/palbum/' + encodeURIComponent(lib) + '/' + encodeURIComponent(dir);
    const dayKey = (t) => { const d = new Date(t * 1000); return d.getFullYear() * 10000 + (d.getMonth() + 1) * 100 + d.getDate(); };
    const loading = () => '<div class="mx-loading"><div class="mx-spin"></div></div>';

    function emptyMsg() {
        const adm = C.S.isAdmin;
        return '<div class="mx-msg">' + pi('photo') + '<b>' + C.esc(C.T('mx_empty_title')) + '</b><span>' + C.esc(C.T(adm ? 'ph_empty_admin' : 'ph_empty_user')) + '</span>'
            + (adm ? '<button type="button" class="mx-btn primary" data-act="manage">' + C.ico('gear') + C.esc(C.T('mx_manage')) + '</button>' : '') + '</div>';
    }

    // 머리 줄: 제목 · 장 수 · [사진|앨범] · 크기 막대
    function headHtml(o) {
        let h = '<div class="mx-top ph-top">';
        if (o.back) h += '<a class="mx-icon-btn" href="' + C.esc(o.back) + '" data-ph-back="1" aria-label="' + C.esc(C.T('mx_back')) + '" title="' + C.esc(C.T('mx_back')) + '">' + pi('back') + '</a>';
        h += '<h1>' + C.esc(o.title) + '</h1>' + (o.sub ? '<span class="mx-sub">' + C.esc(o.sub) + '</span>' : '') + '<span class="ph-sp"></span>';
        if (o.extra) h += o.extra;
        if (o.tabs) h += '<span class="mx-seg" role="group"><a class="ph-segb" href="' + C.esc(o.tabs.photos) + '" aria-current="' + (o.tabs.on === 'photos' ? 'page' : 'false') + '">' + C.esc(C.T('ph_photo')) + '</a>'
            + '<a class="ph-segb" href="' + C.esc(o.tabs.albums) + '" aria-current="' + (o.tabs.on === 'albums' ? 'page' : 'false') + '">' + C.esc(C.T('ph_albums')) + '</a></span>';
        if (o.zoom) h += '<label class="ph-zoom">' + C.esc(C.T('ph_size')) + '<input type="range" min="1" max="5" step="1" value="' + P.size + '" aria-label="' + C.esc(C.T('ph_size')) + '"></label>';
        return h + '</div>';
    }
    function applySize(root) { (root || document.documentElement).style.setProperty('--ph-min', SIZES[P.size - 1] + 'px'); }

    // ===== 격자(타임라인·앨범 하나) =====
    function gridView(seq, o) {
        if (seq !== C.S.renderSeq) return;
        const list = o.list;
        if (!list.length) { C.main.innerHTML = headHtml(Object.assign({}, o, { zoom: false })) + '<div class="mx-msg"><b>' + C.esc(C.T('mx_no_result')) + '</b></div>'; P.grid = { hash: location.hash, el: C.main.firstChild, list, o }; return; }
        // 날짜(그날)별 묶음
        const groups = [];
        let cur = null;
        list.forEach((p, i) => {
            const k = dayKey(p.t);
            if (!cur || cur.k !== k) { cur = { k, t: p.t, from: i, to: i }; groups.push(cur); }
            cur.to = i;
        });
        const nowY = new Date().getFullYear();
        let h = headHtml(Object.assign({ zoom: true }, o, { sub: C.T('ph_count', { n: list.length.toLocaleString(LOC) }) }));
        h += '<div class="ph-body"><div class="ph-groups"></div><div class="ph-more" aria-hidden="true"></div>';
        // 오른쪽 날짜 막대: 올해는 달, 지난해는 해
        const marks = [];
        const seen = {};
        groups.forEach((g, gi) => {
            const d = new Date(g.t * 1000);
            const y = d.getFullYear();
            const key = y === nowY ? 'm' + d.getMonth() : 'y' + y;
            if (seen[key]) return;
            seen[key] = 1;
            marks.push({ gi, label: y === nowY ? fmt(F_MON, g.t) : String(y), year: y !== nowY });
        });
        if (marks.length > 1) h += '<nav class="ph-scrub" aria-label="' + C.esc(C.T('ph_jump')) + '">' + marks.map((m) => '<button type="button" data-gi="' + m.gi + '"' + (m.year ? ' class="y"' : '') + '>' + C.esc(m.label) + '</button>').join('') + '</nav>';
        h += '</div>';
        C.main.innerHTML = h;
        applySize();
        const box = $('.ph-groups', C.main);
        const more = $('.ph-more', C.main);
        const st = { hash: location.hash, el: box, list, o, groups, shown: 0, tiles: 0 };
        P.grid = st;
        // ★ (2026-12-16 12:54, 621차 펜닐 요청 '사진/음악도 접속 시 로딩 속도 문제 있나 확인')
        //   재현(같은 날 사진 2만 장 — 찍은 날 정보가 없는 사진을 한꺼번에 넣은 경우): 나눠 그리기(360장)가 '날짜 묶음' 단위라 그 날짜를 통째로 — 사진 칸 2만 개를 한 번에 만들어 첫 그림까지 약 2초.
        //   → 360장보다 큰 날짜 묶음만 360장씩 나눠 그림(머리글과 앞부분 → 내려가면 같은 칸에 이어 붙임). 작은 묶음은 종전처럼 통째로. 날짜 바로가기로 더 아래를 고르면 그 앞 묶음은 다 그린 뒤 그 날짜를 엶
        const tileHtml = (i) => { const p = list[i]; return '<a class="ph-tile" href="' + C.esc(photoHref(p)) + '" data-i="' + i + '" title="' + C.esc(p.name) + '" style="background:hsl(' + C.hue(p.path) + ' 18% 22%)"><img loading="lazy" decoding="async" alt="" src="' + C.esc(thumb(p)) + '"></a>'; };
        const secOpen = (g, gi) => { const y = new Date(g.t * 1000).getFullYear(); return '<section class="ph-day" data-gi="' + gi + '"><h2>' + C.esc(fmt(y === nowY ? F_DAY : F_DAYY, g.t)) + '</h2><div class="ph-grid">'; };
        const groupHtml = (g, gi) => {
            let s = secOpen(g, gi);
            for (let i = g.from; i <= g.to; i++) s += tileHtml(i);
            return s + '</div></section>';
        };
        st.part = null;   // 다 못 그린 날짜 묶음(늘 맨 끝 묶음) { gi, next }
        st.renderMore = (upTo) => {
            if (st.shown >= groups.length && !st.part) return false;
            let s = '', cont = '';
            const target = st.tiles + CHUNK;
            if (st.part) {   // 다 못 그린 묶음부터 이어서
                const g = groups[st.part.gi];
                const last = (upTo != null && st.part.gi < upTo) ? g.to : Math.min(g.to, st.part.next + Math.max(1, target - st.tiles) - 1);
                for (let i = st.part.next; i <= last; i++) cont += tileHtml(i);
                st.tiles += last - st.part.next + 1;
                st.part.next = last + 1;
                if (st.part.next > g.to) st.part = null;
            }
            while (!st.part && st.shown < groups.length && (st.tiles < target || (upTo != null && st.shown <= upTo))) {
                const gi = st.shown, g = groups[gi], n = g.to - g.from + 1;
                if (n <= CHUNK || (upTo != null && gi < upTo)) { s += groupHtml(g, gi); st.tiles += n; st.shown++; continue; }   // 종전과 같음(통째로)
                const last = g.from + Math.max(1, Math.min(CHUNK, target - st.tiles)) - 1;
                s += secOpen(g, gi);
                for (let i = g.from; i <= last; i++) s += tileHtml(i);
                s += '</div></section>';
                st.tiles += last - g.from + 1;
                st.shown++;
                if (last < g.to) st.part = { gi, next: last + 1 };
            }
            if (cont) { const grid = box.lastElementChild && box.lastElementChild.querySelector('.ph-grid'); if (grid) grid.insertAdjacentHTML('beforeend', cont); }
            if (s) box.insertAdjacentHTML('beforeend', s);
            if (st.shown >= groups.length && !st.part) more.remove();
            return true;
        };
        st.renderMore();
        if ('IntersectionObserver' in window && more.isConnected) {
            const io = new IntersectionObserver((es) => { if (P.grid !== st || !box.isConnected) { io.disconnect(); return; } if (es.some((e) => e.isIntersecting)) { if (!st.renderMore()) io.disconnect(); } }, { rootMargin: '1600px 0px' });
            io.observe(more);
        } else { while (st.renderMore()) { /* 모두 */ } }
        // 사진을 누르면 이 목록을 사진 보기의 앞뒤로
        box.addEventListener('click', (e) => { const a = e.target.closest('.ph-tile'); if (a) P.ctx = { list, title: o.ctxTitle || o.title }; });
        const zr = $('.ph-zoom input', C.main);
        if (zr) zr.addEventListener('input', () => { P.size = Math.max(1, Math.min(5, Number(zr.value) || 3)); C.store.set('ph.size', P.size); applySize(); });
        const sc = $('.ph-scrub', C.main);
        if (sc) {
            sc.addEventListener('click', (e) => {
                const b = e.target.closest('[data-gi]');
                if (!b) return;
                const gi = Number(b.dataset.gi);
                if (gi >= st.shown) { st.renderMore(gi); st.renderMore(); }   // 그 날짜까지 + 아래 한 묶음 더(아래가 비면 끝에 걸려 그 자리로 못 감)
                const sec = box.querySelector('.ph-day[data-gi="' + gi + '"]');
                if (sec) window.scrollTo(0, Math.max(0, sec.getBoundingClientRect().top + window.scrollY - 12));
            });
            const btns = Array.from(sc.querySelectorAll('[data-gi]'));
            let q = 0;
            const mark = () => {
                q = 0;
                if (P.grid !== st || !sc.isConnected) return;
                let gi = 0;
                const secs = box.children;
                for (let i = 0; i < secs.length; i++) { if (secs[i].getBoundingClientRect().top > 120) break; gi = i; }
                let on = btns[0];
                btns.forEach((b) => { if (Number(b.dataset.gi) <= gi) on = b; });
                btns.forEach((b) => b.classList.toggle('on', b === on));
            };
            st.onScroll = () => { if (!q) q = requestAnimationFrame(mark); };
            mark();
        }
        if (P.keepY != null) { const y = P.keepY; P.keepY = null; while (document.documentElement.scrollHeight < y + window.innerHeight && st.renderMore()) { /* 보던 자리까지 */ } window.scrollTo(0, y); }
    }
    window.addEventListener('scroll', () => { if (P.grid && P.grid.onScroll && !V.open) P.grid.onScroll(); }, { passive: true });

    async function withPhotos(seq, libId, fn) {
        if (!C.S.libs.length) { C.main.innerHTML = emptyMsg(); P.grid = null; return; }
        if (libId && !C.libById(libId)) { C.showError(C.T('mx_not_found')); return; }
        if (P.keepY == null) C.main.innerHTML = loading();
        let list;
        try { list = await loadPhotos(libId); } catch (e) { if (seq === C.S.renderSeq) C.showError(e.message); return; }
        if (seq !== C.S.renderSeq) return;
        C.renderChrome();
        fn(list);
    }
    function timelineView(seq, libId) {
        const lib = libId ? C.libById(libId) : null;
        withPhotos(seq, libId, (list) => gridView(seq, { list, title: lib ? lib.name : C.T('ph_photo'),
            tabs: { photos: lib ? '#/lib/' + lib.id : '#/', albums: lib ? '#/albums/' + lib.id : '#/albums', on: 'photos' } }));
    }
    function albumView(seq, libId, dir) {
        withPhotos(seq, libId, (list) => {
            const lib = C.libById(libId);
            const own = list.filter((p) => p.dir === dir);
            if (!own.length) { C.showError(C.T('mx_not_found')); return; }
            const name = dir ? C.baseName(dir) : lib.name;
            gridView(seq, { list: own, title: name, back: '#/albums' });   // ★ (2026-12-08 13:32, 467차 펜닐 요청 — 웹하드로 넘어가는 단추 없앰) 앨범 위 [웹하드에서 폴더 열기] 뺌
        });
    }

    // ===== 앨범(폴더마다) =====
    function albumsView(seq, libId) {
        const lib = libId ? C.libById(libId) : null;
        withPhotos(seq, libId, (list) => {
            const map = new Map();
            list.forEach((p) => {   // 목록이 최근 것부터라 첫 사진들이 표지
                const k = p.lib + '\n' + p.dir;
                let a = map.get(k);
                if (!a) { a = { lib: p.lib, libName: p.libName, sid: p.sid, dir: p.dir, name: p.dir ? C.baseName(p.dir) : p.libName, n: 0, t: p.t, covers: [] }; map.set(k, a); }
                a.n++;
                if (a.covers.length < 3) a.covers.push(p);
            });
            const albums = Array.from(map.values());
            // 라이브러리 맨 위 폴더(그 라이브러리 사진 폴더들의 공통 앞부분) — 앨범 아래 줄에는 그 안쪽 경로만
            const roots = {};
            albums.forEach((a) => { const segs = a.dir ? a.dir.split('/') : []; const r = roots[a.lib]; if (!r) roots[a.lib] = segs; else { let i = 0; while (i < r.length && i < segs.length && r[i] === segs[i]) i++; r.length = i; } });
            const sortIt = () => albums.sort(P.albumSort === 'name' ? ((a, b) => C.cmpText(a.name, b.name) || C.cmpText(a.dir, b.dir)) : ((a, b) => b.t - a.t));
            sortIt();
            const sortSeg = '<span class="mx-seg" role="group" aria-label="' + C.esc(C.T('ph_sort')) + '"><button type="button" data-sort="recent" aria-pressed="' + (P.albumSort !== 'name') + '">' + C.esc(C.T('ph_by_recent')) + '</button>'
                + '<button type="button" data-sort="name" aria-pressed="' + (P.albumSort === 'name') + '">' + C.esc(C.T('ph_by_name')) + '</button></span>';
            const head = headHtml({ title: lib ? lib.name + ' · ' + C.T('ph_albums') : C.T('ph_albums'), sub: albums.length ? albums.length.toLocaleString(LOC) : '', extra: albums.length > 1 ? sortSeg : '',
                tabs: { photos: lib ? '#/lib/' + lib.id : '#/', albums: lib ? '#/albums/' + lib.id : '#/albums', on: 'albums' } });
            const multi = C.S.libs.length > 1 && !lib;
            const draw = () => albums.map((a) => {
                const cv = a.covers.map((p, i) => '<span class="ph-cv' + (i === 0 ? ' big' : '') + '" style="background:hsl(' + C.hue(p.path) + ' 18% 22%)"><img loading="lazy" decoding="async" alt="" src="' + C.esc(thumb(p)) + '"></span>').join('');
                const sub = C.T('ph_count', { n: a.n.toLocaleString(LOC) }) + ' · ' + C.fmtDate(a.t) + (multi ? ' · ' + a.libName : '');
                const segs = a.dir ? a.dir.split('/') : [];
                const where = segs.slice((roots[a.lib] || []).length, -1).join('/');
                return '<a class="ph-album" href="' + C.esc(albumHref(a.lib, a.dir)) + '" title="' + C.esc(a.dir || a.name) + '"><span class="ph-mosaic n' + a.covers.length + '">' + cv + '</span>'
                    + '<b>' + C.esc(a.name) + '</b><span>' + C.esc(sub) + '</span>' + (where ? '<span class="ph-where">' + C.esc(where) + '</span>' : '') + '</a>';
            }).join('');
            C.main.innerHTML = head + (albums.length ? '<div class="ph-albums">' + draw() + '</div>' : '<div class="mx-msg"><b>' + C.esc(C.T('mx_no_result')) + '</b></div>');
            P.grid = { hash: location.hash, el: C.main.firstChild, list, o: {} };
            C.main.querySelectorAll('[data-sort]').forEach((b) => b.addEventListener('click', () => {
                P.albumSort = b.dataset.sort === 'name' ? 'name' : 'recent';
                C.store.set('ph.asort', P.albumSort);
                sortIt();
                C.main.querySelectorAll('[data-sort]').forEach((x) => x.setAttribute('aria-pressed', String(x.dataset.sort === P.albumSort)));
                const g = $('.ph-albums', C.main); if (g) g.innerHTML = draw();
            }));
            if (P.keepY != null) { window.scrollTo(0, P.keepY); P.keepY = null; }
        });
    }

    // ===== 사진 보기 =====
    const V = { open: false, el: null, list: [], i: 0, show: true, slide: 0, backOk: false, seq: 0 };
    const isPhone = () => window.matchMedia('(max-width: 599px)').matches;

    function buildViewer() {
        const el = document.createElement('div');
        el.className = 'ph-viewer';
        el.setAttribute('role', 'dialog');
        el.setAttribute('aria-modal', 'true');
        el.setAttribute('aria-label', C.T('ph_photo'));
        el.tabIndex = -1;
        const act = (k, icon, label, tag) => tag === 'a'
            ? '<a class="ph-act" data-v="' + k + '" href="#" download title="' + C.esc(label) + '">' + pi(icon) + '<span>' + C.esc(label) + '</span></a>'
            : '<button type="button" class="ph-act" data-v="' + k + '" title="' + C.esc(label) + '">' + pi(icon) + '<span>' + C.esc(label) + '</span></button>';
        el.innerHTML = '<div class="ph-vtop"><button type="button" class="ph-vbtn" data-v="close" aria-label="' + C.esc(C.T('ph_close')) + '" title="' + C.esc(C.T('ph_close')) + ' (Esc)">' + pi('back') + '</button>'
            + '<div class="ph-vtitle"><b></b><span></span></div>'
            + '<div class="ph-acts">' + act('slide', 'play', C.T('ph_slideshow')) + act('down', 'download', C.T('ph_download'), 'a') + act('info', 'info', C.T('ph_info')) + '</div></div>'
            + '<div class="ph-vmain"><div class="ph-stage"><img class="ph-img" alt="" decoding="async"><div class="ph-vspin mx-spin"></div>'
            + '<button type="button" class="ph-nav prev" data-v="prev" aria-label="' + C.esc(C.T('ph_prev')) + '">' + pi('prev') + '</button>'
            + '<button type="button" class="ph-nav next" data-v="next" aria-label="' + C.esc(C.T('ph_next')) + '">' + pi('next') + '</button></div>'
            + '<aside class="ph-info" aria-label="' + C.esc(C.T('ph_info')) + '"></aside></div>'
            + '<div class="ph-film" role="list" aria-label="' + C.esc(C.T('ph_strip')) + '"></div>';
        document.body.appendChild(el);
        el.addEventListener('click', (e) => {
            const f = e.target.closest('.ph-fthumb');
            if (f) { e.preventDefault(); showAt(Number(f.dataset.i)); return; }
            const b = e.target.closest('[data-v]');
            if (!b) { if (e.target.closest('.ph-stage') && isPhone()) el.classList.toggle('bare'); return; }   // 휴대폰: 사진을 누르면 단추 감추기·보이기
            const v = b.dataset.v;
            if (v === 'down') return;   // 받기는 그대로(다운로드 주소)
            e.preventDefault();
            if (v === 'close') closeViewer();
            else if (v === 'prev') step(-1);
            else if (v === 'next') step(1);
            else if (v === 'info') toggleInfo();
            else if (v === 'slide') toggleSlide();
        });
        // 휴대폰: 옆으로 밀어 넘기기
        const stage = $('.ph-stage', el);
        let sx = 0, sy = 0, st0 = 0;
        stage.addEventListener('touchstart', (e) => { if (e.touches.length !== 1) { st0 = 0; return; } sx = e.touches[0].clientX; sy = e.touches[0].clientY; st0 = Date.now(); }, { passive: true });
        stage.addEventListener('touchend', (e) => {
            if (!st0) return;
            const t = e.changedTouches[0];
            const dx = t.clientX - sx, dy = t.clientY - sy;
            st0 = 0;
            if (Math.abs(dx) > 50 && Math.abs(dx) > Math.abs(dy) * 1.3) step(dx < 0 ? 1 : -1);
        }, { passive: true });
        const img = $('.ph-img', el);
        img.addEventListener('load', () => { el.classList.remove('busy'); });
        img.addEventListener('error', () => {   // 원본을 못 받으면(서버가 거부하는 이름 등) 큰 썸네일로 한 번 더
            const p = V.list[V.i];
            const alt = p ? new URL(thumb(p, 1600), location.href).href : '';
            if (alt && img.src !== alt) { img.src = alt; return; }
            el.classList.remove('busy');
        });
        return el;
    }

    async function openViewer(r, seq) {
        V.seq = seq;
        let list = P.ctx && P.ctx.list;
        let i = list ? list.findIndex((p) => p.lib === String(r.lib) && p.key === r.key) : -1;
        if (i < 0) {   // 주소로 바로 들어옴 — 그 라이브러리 사진 전체를 앞뒤로
            if (!V.open && !P.grid) C.main.innerHTML = loading();
            try { list = await loadPhotos(r.lib); } catch (e) { if (seq === C.S.renderSeq) C.showError(e.message); return; }
            if (seq !== C.S.renderSeq) return;
            i = list.findIndex((p) => p.key === r.key);
            if (i < 0) { if (V.open) closeViewer(true); C.showError(C.T('ph_not_found')); return; }
            P.ctx = { list, title: (C.libById(r.lib) || {}).name || '' };
        }
        if (!V.el) V.el = buildViewer();
        if (!V.open) {
            V.open = true;
            V.backOk = !!C.S.cameFromApp && !!P.grid;
            V.show = isPhone() ? C.store.get('ph.infoM', false) : C.store.get('ph.info', true);   // 휴대폰은 정보 창이 사진을 가려 처음엔 닫힘(따로 기억)
            document.documentElement.classList.add('ph-lock');
            V.el.hidden = false;
            V.lastFocus = document.activeElement;
            setTimeout(() => { if (V.open) V.el.focus({ preventScroll: true }); }, 30);
            if (!P.grid) C.main.innerHTML = '';   // 바로 들어온 경우 — 닫으면 그 라이브러리 화면을 그림
        }
        V.list = list;
        showAt(i, true);
    }
    function closeViewer(silent) {
        if (!V.open) return;
        stopSlide();
        V.open = false;
        V.el.hidden = true;
        V.el.classList.remove('bare');
        $('.ph-img', V.el).removeAttribute('src');
        document.documentElement.classList.remove('ph-lock');
        document.title = C.baseTitle;
        if (silent === true) return;
        const cur = V.list[V.i];
        if (V.backOk) history.back();
        else location.hash = (P.grid && P.grid.hash) || ('#/lib/' + (cur ? cur.lib : ''));
        if (V.lastFocus && V.lastFocus.isConnected && V.lastFocus.focus) { try { V.lastFocus.focus({ preventScroll: true }); } catch (e) {} }
    }
    function step(d) {
        const n = V.list.length;
        if (!n) return;
        let j = V.i + d;
        if (j < 0 || j >= n) { if (!V.slide) return; j = (j + n) % n; }
        showAt(j);
    }
    function showAt(i, first) {
        const p = V.list[i];
        if (!p) return;
        V.i = i;
        const el = V.el;
        const img = $('.ph-img', el);
        const full = C.fileUrl(p.sid, p.path, true);
        if (img.getAttribute('src') !== full) {
            el.classList.add('busy');
            $('.ph-stage', el).style.setProperty('--ph-bg', 'url("' + new URL(thumb(p), location.href).href.replace(/"/g, '%22') + '")');   // 원본을 받는 동안 작은 그림을 흐리게(CSS 변수 속 주소는 CSS 파일 기준이라 완전한 주소로)
            img.src = full;
        }
        $('.ph-vtitle b', el).textContent = p.name;
        $('.ph-vtitle span', el).textContent = (P.ctx && P.ctx.title ? P.ctx.title + ' · ' : '') + (i + 1).toLocaleString(LOC) + ' / ' + V.list.length.toLocaleString(LOC);
        const dl = $('[data-v="down"]', el);
        dl.href = C.fileUrl(p.sid, p.path, false);
        dl.setAttribute('download', p.name);
        $('.ph-nav.prev', el).hidden = i <= 0;
        $('.ph-nav.next', el).hidden = i >= V.list.length - 1;
        el.classList.toggle('noinfo', !V.show);
        $('[data-v="info"]', el).setAttribute('aria-pressed', String(V.show));
        document.title = p.name + ' - ' + C.baseTitle;
        // 주소는 바꾸되 기록은 늘리지 않음(닫으면 격자로 한 번에)
        const h = photoHref(p);
        if (!first && location.hash !== h) { try { history.replaceState(history.state, '', h); } catch (e) {} }
        C.S.route = { name: 'photo', lib: p.lib, key: p.key };
        drawFilm();
        drawInfo(p);
        // 앞뒤 사진 미리 받기
        [i + 1, i - 1].forEach((j) => { const q = V.list[j]; if (q) { const im = new Image(); im.decoding = 'async'; im.src = C.fileUrl(q.sid, q.path, true); } });
    }
    function drawFilm() {
        const box = $('.ph-film', V.el);
        const n = isPhone() ? 6 : 14;
        const a = Math.max(0, V.i - n), b = Math.min(V.list.length - 1, V.i + n);
        let h = '';
        for (let j = a; j <= b; j++) {
            const p = V.list[j];
            h += '<a href="' + C.esc(photoHref(p)) + '" role="listitem" class="ph-fthumb' + (j === V.i ? ' on' : '') + '" data-i="' + j + '"' + (j === V.i ? ' aria-current="true"' : '') + ' title="' + C.esc(p.name) + '" style="background:hsl(' + C.hue(p.path) + ' 18% 22%)"><img alt="" decoding="async" src="' + C.esc(thumb(p, 200)) + '"></a>';
        }
        box.innerHTML = h;
        const on = $('.ph-fthumb.on', box);
        if (on) box.scrollLeft = Math.max(0, on.offsetLeft - (box.clientWidth - on.offsetWidth) / 2);
    }
    function row(label, val, raw) { return '<div class="ph-row"><span>' + C.esc(label) + '</span><b>' + (raw ? val : C.esc(val)) + '</b></div>'; }
    function drawInfo(p) {
        const box = $('.ph-info', V.el);
        let h = '<h3>' + C.esc(C.T('ph_info')) + '</h3>';
        h += row(C.T(p.exifT ? 'ph_taken' : 'ph_modified'), fmtFull(p.t));
        h += row(C.T('ph_file'), p.name);
        h += row(C.T('ph_dims'), (p.w && p.h ? p.w + ' × ' + p.h + ' · ' : '') + C.fmtSize(p.size));
        h += row(C.T('ph_album'), '<a href="' + C.esc(albumHref(p.lib, p.dir)) + '" data-ph-album="1">' + C.esc(p.dir ? C.baseName(p.dir) : p.libName) + '</a>', true);
        h += '<h3>' + C.esc(C.T('ph_exif')) + '</h3><div class="ph-exif"><span class="ph-dim">' + C.esc(C.T('ph_exif_loading')) + '</span></div>';
        h += '<div class="ph-ibtns">'   // ★ (2026-12-08 13:32, 467차 펜닐 요청 — 웹하드로 넘어가는 단추 없앰) 사진 정보 [웹하드에서 폴더 열기] 뺌 — [내려받기]만
            + '<a class="mx-btn" href="' + C.esc(C.fileUrl(p.sid, p.path, false)) + '" download="' + C.esc(p.name) + '">' + pi('download') + C.esc(C.T('ph_download')) + '</a></div>'
            + '<p class="ph-keys">' + C.esc(C.T('ph_keys')) + '</p>';
        box.innerHTML = h;
        const al = $('[data-ph-album]', box);
        if (al) al.addEventListener('click', (e) => { e.preventDefault(); const to = al.getAttribute('href'); closeViewer(true); location.hash = to; });
        if (V.show) loadExif(p);
        else box.dataset.pending = '1';
    }
    async function loadExif(p) {
        const box = $('.ph-info', V.el);
        delete box.dataset.pending;
        const k = p.sid + '|' + p.path;
        let r = P.exif[k];
        if (!r) {
            r = await C.api('image_exif', { storage_id: p.sid, path: p.path });
            if (r && r.success) P.exif[k] = r;
        }
        if (!V.open || V.list[V.i] !== p) return;
        const ex = $('.ph-exif', box);
        if (!ex) return;
        const sm = (r && r.success && r.summary) ? r.summary : {};
        const skip = /^(촬영일시|해상도|Date taken|Resolution|Dimensions)$/i;   // 위 줄과 같은 것
        const keys = Object.keys(sm).filter((x) => !skip.test(x));
        ex.innerHTML = keys.length ? keys.map((x) => row(x, String(sm[x]))).join('') : '<span class="ph-dim">' + C.esc(C.T('ph_no_exif')) + '</span>';
        // ★ (2026-12-08 00:55, 453차 펜닐 요청) 위치(GPS)가 있으면 작은 지도 + 지도 앱 링크 — 서버 요약의 'GPS' 줄("위도, 경도")을 그대로 씀
        const old = box.querySelector('.ph-map'); if (old) old.remove();
        const g = /^\s*(-?\d+(?:\.\d+)?),\s*(-?\d+(?:\.\d+)?)\s*$/.exec(String(sm.GPS || ''));
        if (g) {
            const la = +g[1], lo = +g[2];
            if (Math.abs(la) <= 85 && Math.abs(lo) <= 180 && !(la === 0 && lo === 0)) ex.insertAdjacentHTML('afterend', mapHtml(la, lo));
        }
    }
    /** OpenStreetMap 타일 3×3 을 붙여 가운데에 핀 — 지도 라이브러리 없이(사진을 볼 때만 브라우저가 타일 9장을 받음, 미리 받기 없음 · 출처 표시는 OSM 조건) */
    function mapHtml(la, lo) {
        const z = 15, n = 1 << z, rad = la * Math.PI / 180;
        const xt = (lo + 180) / 360 * n, yt = (1 - Math.log(Math.tan(rad) + 1 / Math.cos(rad)) / Math.PI) / 2 * n;
        const tx = Math.floor(xt), ty = Math.floor(yt), fx = Math.round((xt - tx) * 256), fy = Math.round((yt - ty) * 256);
        let t = '';
        for (let dy = -1; dy <= 1; dy++) for (let dx = -1; dx <= 1; dx++) {
            const y = ty + dy; if (y < 0 || y >= n) continue;
            const x = ((tx + dx) % n + n) % n;
            t += '<img alt="" draggable="false" style="left:calc(50% + ' + (dx * 256 - fx) + 'px);top:calc(50% + ' + (dy * 256 - fy) + 'px)" src="https://tile.openstreetmap.org/' + z + '/' + x + '/' + y + '.png">';
        }
        const ll = la.toFixed(6) + ',' + lo.toFixed(6);
        const osm = 'https://www.openstreetmap.org/?mlat=' + la.toFixed(6) + '&mlon=' + lo.toFixed(6) + '#map=16/' + la.toFixed(6) + '/' + lo.toFixed(6);
        const ln = (href, txt) => '<a href="' + C.esc(href) + '" target="_blank" rel="noopener noreferrer">' + C.esc(txt) + '</a>';
        return '<div class="ph-map"><h3>' + C.esc(C.T('ph_map')) + '</h3>'
            + '<a class="ph-mapbox" href="' + C.esc(osm) + '" target="_blank" rel="noopener noreferrer" aria-label="' + C.esc(C.T('ph_map')) + '">' + t + '<i class="ph-pin"></i></a>'
            + '<div class="ph-mapft"><span>' + ln('https://map.kakao.com/link/map/' + encodeURIComponent(C.T('ph_photo')) + ',' + ll, C.T('ph_map_kakao'))
            + ln('https://www.google.com/maps/search/?api=1&query=' + ll, C.T('ph_map_google')) + '</span>'
            + '<small>© ' + ln('https://www.openstreetmap.org/copyright', 'OpenStreetMap') + '</small></div></div>';
    }
    function toggleInfo() {
        V.show = !V.show;
        C.store.set(isPhone() ? 'ph.infoM' : 'ph.info', V.show);
        V.el.classList.toggle('noinfo', !V.show);
        $('[data-v="info"]', V.el).setAttribute('aria-pressed', String(V.show));
        const box = $('.ph-info', V.el);
        if (V.show && box.dataset.pending) loadExif(V.list[V.i]);
    }
    function toggleSlide() { if (V.slide) stopSlide(); else startSlide(); }
    function startSlide() {
        stopSlide();
        V.slide = setInterval(() => { if (!V.open) { stopSlide(); return; } step(1); }, 4000);
        const b = $('[data-v="slide"]', V.el);
        b.innerHTML = pi('pause') + '<span>' + C.esc(C.T('ph_slide_stop')) + '</span>';
        b.setAttribute('aria-pressed', 'true');
        V.el.classList.add('sliding');
    }
    function stopSlide() {
        if (V.slide) clearInterval(V.slide);
        V.slide = 0;
        if (!V.el) return;
        const b = $('[data-v="slide"]', V.el);
        if (b) { b.innerHTML = pi('play') + '<span>' + C.esc(C.T('ph_slideshow')) + '</span>'; b.setAttribute('aria-pressed', 'false'); }
        V.el.classList.remove('sliding');
    }
    document.addEventListener('keydown', (e) => {
        if (!V.open || e.ctrlKey || e.metaKey || e.altKey) return;
        if (C && !C.modalHidden()) return;
        const t = e.target;
        if (t && /^(INPUT|TEXTAREA|SELECT)$/.test(t.tagName)) return;
        const k = e.key;
        if (k === 'ArrowLeft') { e.preventDefault(); step(-1); }
        else if (k === 'ArrowRight') { e.preventDefault(); step(1); }
        else if (k === 'Home') { e.preventDefault(); showAt(0); }
        else if (k === 'End') { e.preventDefault(); showAt(V.list.length - 1); }
        else if (k === ' ' || k === 'Spacebar') { e.preventDefault(); toggleSlide(); }   // 단추에 초점이 있어도 Space 는 슬라이드 쇼(단추는 Enter) — 종전처럼 두면 열자마자 Space 가 [닫기]를 눌렀음
        else if (k === 'i' || k === 'I') { e.preventDefault(); toggleInfo(); }
        else if (k === 'Escape') { e.preventDefault(); closeViewer(); }
    });
    window.addEventListener('resize', () => { if (V.open) drawFilm(); });

    // ===== 길 찾기 =====
    function route(r, seq) {
        if (r.name === 'photo') { openViewer(r, seq); return; }
        if (V.open) closeViewer(true);
        // 사진 보기를 닫고 같은 격자로 돌아오면 다시 그리지 않음(보던 자리 그대로)
        if (P.grid && P.grid.hash === location.hash && P.grid.el && P.grid.el.isConnected) { C.renderChrome(); return; }
        P.grid = null;
        window.scrollTo(0, 0);
        if (r.name === 'albums') albumsView(seq, r.id);
        else if (r.name === 'palbum') albumView(seq, r.lib, r.key);
        else if (r.name === 'lib') timelineView(seq, r.id);
        else timelineView(seq, '');
    }
    // 뒤에서 다시 읽어 목록이 바뀜 — 사진 보기 중이면 다음에, 격자면 보던 자리 그대로 다시 그림
    function refreshed() {
        if (V.open || !P.grid) return;
        const h = location.hash;
        P.grid = null;
        P.keepY = window.scrollY;
        const r = C.S.route || { name: 'home' };
        const seq = ++C.S.renderSeq;
        if (location.hash !== h) return;
        if (r.name === 'albums') albumsView(seq, r.id);
        else if (r.name === 'palbum') albumView(seq, r.lib, r.key);
        else if (r.name === 'lib') timelineView(seq, r.id);
        else timelineView(seq, '');
    }

    window.MXPhoto = {
        init(core) {
            C = core;
            P.size = Math.max(1, Math.min(5, Number(C.store.get('ph.size', 3)) || 3));
            P.albumSort = C.store.get('ph.asort', 'recent') === 'name' ? 'name' : 'recent';
        },
        route,
        refreshed
    };
})();

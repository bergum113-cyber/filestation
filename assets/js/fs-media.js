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
    // ★ (2026-12-15 01:55, 599차 펜닐 요청 '홈 줄 기준 날짜·개수를 라이브러리 공통 설정에서 조정' · 펜닐 결정: 공통 설정 안 [홈 화면 ›], 날짜 기준은 둘 다 고르게·기본 '들어온 날') '추가한 날짜' — 공통 설정 › 홈 화면의 '새로 추가 날짜 기준'(S.newBy): added = 들어온 날(수정한 날짜·만든 날짜 중 늦은 쪽, 서버 added) · mtime = 수정한 날짜(598차까지)
    const addedOf = (it) => (S.newBy === 'mtime' ? (it.mtime || 0) : Math.max(it.mtime || 0, it.added || 0));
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
        people: '<circle cx="9" cy="8" r="3.2"/><path d="M3 20a6 6 0 0 1 12 0"/><circle cx="17" cy="9" r="2.6"/><path d="M15.6 14.3A5 5 0 0 1 21 19"/>',   // ★ (2026-12-16 15:35, 628차 펜닐 요청 '검색을 라이브러리 전체 통합으로 · 배우도 검색 · 포스터를 작품별처럼 배우별로도') 배우별 보기
        albums: '<rect x="3" y="3" width="8" height="8" rx="1.5"/><rect x="13" y="3" width="8" height="8" rx="1.5"/><rect x="3" y="13" width="8" height="8" rx="1.5"/><rect x="13" y="13" width="8" height="8" rx="1.5"/>'
    };
    const ico = (n, cls) => '<svg class="mx-i' + (cls ? ' ' + cls : '') + '" viewBox="0 0 24 24" aria-hidden="true">' + (ICON[n] || '') + '</svg>';
    const typeIcon = (t, label) => label ? ico('other') : ico(t === 'tv' ? 'tv' : (t === 'home' ? 'home_video' : (t === 'music' ? 'music' : (t === 'photo' ? 'photo' : 'movie'))));

    // ===== 서버 =====
    async function api(action, params, method, body) {
        const q = new URLSearchParams(Object.assign({ action }, /^media_(libs|home|items|item|play|refresh|search|tracks|find|people)$/.test(action) ? { section: SEC } : {}, /^media_(home|items)$/.test(action) ? { tsz: listThumbSz() } : {}, params || {}));   // 723차: tsz — 이 화면의 카드 그림 크기(표지 미리 만들기가 이 크기로)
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
                const tk = t && (t.token || t.csrf_token);   // ★ (2026-12-10 14:14, 510차 재현) 서버는 'token' 으로 줌 — 종전엔 없는 csrf_token 만 봐서 다시 시도하지 않았음(다른 탭에서 다시 로그인하면 '보안 토큰' 오류로 끝남)
                if (tk) { MX.csrf = tk; res = await go(); }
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
    // ★ (2026-12-20 03:04, 694차 재현 — 사진·그림 썸네일에도 차례 제한을 넣으며, 사진 화면 타일·음악 표지 썸네일도 '바쁨(503)'이면 다시 받게)
    //   693차 다시 받기를 함수로 꺼냄(동작 같음) — 미디어 카드(data-mx)·사진 화면 타일(표시 없음)·음악 표지(data-mu, fs-media-music.js 가 부름) 모두 씀.
    //   give: 바쁨이 아니거나 12번 넘으면 부름(그림마다 종전 실패 처리). 반환: 다시 받기를 맡았으면 true
    function thumbRetry(t, give) {
        const tsrc = (t && t.getAttribute('src')) || '';
        if (t) t.classList.remove('mx-wait');
        if (tsrc.indexOf('action=thumbnail') < 0 || !t.isConnected || t.dataset.rtgo) return false;
        const base = tsrc.replace(/&rt=\d+$/, '');
        const quit = () => { t.dataset.rtgo = '1'; delete t.dataset.rtw; t.classList.remove('mx-wait'); give(); };
        t.dataset.rtw = '1';   // 다시 받는 중 — 같은 오류를 받는 다른 처리(음악 표지 대안 바꾸기)는 기다림
        // ★ (2026-12-20 15:27, 700차 재점검 재현 — 698차 큰 그림 바꿔 끼우기와 693차 다시 받기가 겹침)
        //   재현(카드 크기 장면 2번 503·큰 그림 정상): 16초 뒤 상세 배경·표지가 큰 그림(1280)이 아니라 카드 크기(400) — 큰 그림이 먼저 끼워진 뒤 다시 받은 작은 그림이 덮어씀.
        //   → 기다리는 사이 그림 주소가 바뀌었으면(다른 처리가 바꿈) 다시 받기를 그만둠. 종전: 연결만 봄(if (!t.isConnected) return;)
        const moved = () => (t.getAttribute('src') || '').replace(/&rt=\d+$/, '') !== base;
        // ★ (2026-12-23 10:23, 726차 펜닐 제보 '기다리면 ? 가 표지로 바뀌는데 간혹 일부가 안 바뀌고 스크롤을 움직이면 바뀜')
        //   재현: 다시 묻는 간격이 20초까지 늘어, 표지가 만들어진 뒤에도 보이는 카드가 최대 14.8초 그대로 → 지금 화면에 보이는 그림은 4초마다(화면 밖은 종전 간격 그대로 — 서버 부담 때문. 스크롤해 보이게 되면 바로 4초 기준).
        //   또 사파리는 loading=lazy 그림의 주소를 바꿔도 스크롤할 때까지 안 받는 일이 있어(WebKit 237703) 다시 받은 그림은 lazy 를 풀고 끼움. 기다리는 동안 깨진 그림 표시(?)는 숨겨 자리표시(제목)만 보임(.mx-wait)
        //   그만두는 때는 종전과 같게 기다린 시간으로(약 3분) — 종전: n < 11 (12번)
        t.classList.add('mx-wait');
        t.addEventListener('load', () => t.classList.remove('mx-wait'), { once: true });
        const seen = () => { const b = t.getBoundingClientRect(); return !document.hidden && b.width > 0 && b.bottom > 0 && b.top < window.innerHeight && b.right > 0 && b.left < window.innerWidth; };
        // ★ (2026-12-23 10:42, 727차 재점검 재현) 726차는 서버 대답을 기다린 시간까지 3분에 넣어, 대답이 8초씩 걸리면 종전(235초에 12장 모두 뜸)보다 일찍 포기해 12장 모두 빈 표지 → 쉰 시간만 더해 종전 12번이 쉬던 만큼(183초)과 12번을 모두 채워야 그만둠
        let slept = 0; const more = (n) => n < 11 || slept < 183000;   // 726차: const t0 = Date.now(), more = () => Date.now() - t0 < 180000;
        const later = (fn, ms) => { const s0 = Date.now(); const step = () => setTimeout(() => { const w = Date.now() - s0; if (!t.isConnected || w >= ms || (w >= 3500 && seen())) { slept += w; fn(); } else step(); }, Math.max(50, Math.min(1000, ms - (Date.now() - s0)))); step(); };
        const ask = (n) => later(() => {   // 종전: setTimeout(() => {
            if (!t.isConnected) return;
            if (moved()) { delete t.dataset.rtw; return; }
            fetch(base, { credentials: 'same-origin', cache: 'no-store' }).then((r) => {
                if (!t.isConnected) return;
                if (moved()) { delete t.dataset.rtw; return; }
                if (r.ok) { t.dataset.rtgo = '1'; delete t.dataset.rtw; t.loading = 'eager'; t.src = base + '&rt=' + (n + 1); return; }
                if ([503, 429, 502, 504].includes(r.status) && more(n)) { ask(n + 1); return; }
                quit();
            }).catch(() => { if (t.isConnected) { if (more(n)) ask(n + 1); else quit(); } });
        }, Math.min(20000, 3000 * (n + 1)) + Math.floor(Math.random() * 1500));
        ask(0);
        return true;
    }
    window.MXThumbRetry = thumbRetry;
    document.addEventListener('error', (e) => {
        const t = e.target;
        if (t && t.tagName === 'IMG' && !t.dataset.mx && !t.dataset.mu && !t.dataset.artImg) { thumbRetry(t, () => {}); return; }   // 696차: 음악 그림 고르기 칸(data-art-img)은 제 처리가 다시 받기를 부름 — 종전: !t.dataset.mu) {   // ★ (2026-12-20 03:04, 694차 재현 — 사진·그림 썸네일에도 차례 제한을 넣으며, 사진 화면 타일·음악 표지 썸네일도 '바쁨(503)'이면 다시 받게) 사진 화면 타일 등(종전엔 처리 없음 — 실패하면 그대로)
        if (!t || t.tagName !== 'IMG' || !t.dataset.mx) return;
        // ★ (2026-12-20 01:57, 690차 펜닐 제보 '갑자기 사이트가 죽었음' · 화면 '포스터가 색 자리표시로만')
        //   썸네일(api.php?action=thumbnail)이 실패하면 바로 빼지 않고 3초·7초 뒤 두 번 더 — 서버가 바빠 차례를 못 받았을 때(503) 잠깐 뒤엔 대개 됨. 종전엔 한 번 실패로 그림을 빼 색 자리표시만 남았음
        const tsrc = t.getAttribute('src') || '';
        // ★ (2026-12-20 02:35, 693차 펜닐 질문 '스펙이 안 좋은 서버여도 문제 없게')
        //   693차부터 서버는 바쁘면 기다리지 않고 바로 503 — 그래서 '바쁨'과 '정말 없음(404)'을 나눠야 함(그림 태그는 응답 번호를 모름).
        //   → 잠깐 뒤 같은 주소를 직접 물어(fetch) 200 이면 그 그림으로, 503·429·502·504·연결 실패면 점점 늘려(3·6·9…최대 20초, 조금씩 어긋나게) 최대 12번 다시, 그 밖(404 등)이면 바로 종전처럼(장면 그림 → 빼기).
        //   종전(690차): if (n < 2) { …setTimeout(() => { t.src = …'&rt=' + (n + 1) }, n ? 7000 : 3000) } — 두 번만, 응답 번호를 안 봄
        // 694차: 아래 693차 코드는 thumbRetry 로 옮김(같은 동작) — 종전 그대로 주석:
        //         if (tsrc.indexOf('action=thumbnail') >= 0 && t.isConnected && !t.dataset.rtgo) {
        //             const base = tsrc.replace(/&rt=\d+$/, '');
        //             const give = () => { t.dataset.rtgo = '1'; if (t.dataset.alt) { const a = t.dataset.alt; t.dataset.alt = ''; if (t.dataset.altblur) t.classList.add('blur'); t.src = a; } else t.remove(); };
        //             const ask = (n) => setTimeout(() => {
        //                 if (!t.isConnected) return;
        //                 fetch(base, { credentials: 'same-origin', cache: 'no-store' }).then((r) => {
        //                     if (!t.isConnected) return;
        //                     if (r.ok) { t.dataset.rtgo = '1'; t.src = base + '&rt=' + (n + 1); return; }   // 이제 서버에 만들어져 있음 — 그림 태그로 다시(빠름)
        //                     if ([503, 429, 502, 504].includes(r.status) && n < 11) { ask(n + 1); return; }
        //                     give();
        //                 }).catch(() => { if (t.isConnected) { if (n < 11) ask(n + 1); else give(); } });
        //             }, Math.min(20000, 3000 * (n + 1)) + Math.floor(Math.random() * 1500));
        //             ask(0);
        //             return;
        //         }
        if (thumbRetry(t, () => { if (t.dataset.alt) { const a = t.dataset.alt; t.dataset.alt = ''; if (t.dataset.altblur) t.classList.add('blur'); t.src = a; } else t.remove(); })) return;
        if (t.dataset.alt) { const a = t.dataset.alt; t.dataset.alt = ''; if (t.dataset.altblur) t.classList.add('blur'); t.src = a; return; }   // 포스터가 없거나 깨지면 동영상 한 장면으로 한 번 더 · ★ (2026-12-15 01:24, 597차 펜닐 제보 '연결 정보는 다 가져왔는데 배경이 안 나타나는 경우가 있음') altblur: 상세 배경 그림이 깨지면 포스터를 흐리게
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
        if (r.new_by) S.newBy = r.new_by;   // ★ (2026-12-15 01:55, 599차 펜닐 요청 '홈 줄 기준 날짜·개수를 라이브러리 공통 설정에서 조정' · 펜닐 결정: 공통 설정 안 [홈 화면 ›], 날짜 기준은 둘 다 고르게·기본 '들어온 날')
        document.body.classList.toggle('mx-bgfull', r.bg === 'full' || r.bg === 'fill'); document.body.classList.toggle('mx-bgfix', r.bg === 'fill');   // ★ (2026-12-14 22:10, 589차 펜닐 요청 '전체를 2가지로 — 현재 상태(588차 이어 붙이기)·화면 전체(584차 화면 고정)') · ★ (2026-12-14 07:09, 584차 펜닐 요청 '미디어·음악 상세 배경이 위쪽만 있는데, 지금 상태와 전체로 바꿀 수 있는 설정 추가')
        if (SEC !== 'music' && SEC !== 'photo') { S.bgOp = r.bg_op == null ? null : Number(r.bg_op); S.bgBl = r.bg_bl == null ? null : Number(r.bg_bl); S.bgDk = r.bg_dk == null ? null : Number(r.bg_dk); bgAdj(S.bgOp, S.bgBl, S.bgDk); }   // ★ (2026-12-18 00:27, 649차 펜닐 요청 '미디어 상세 배경 밝기·선명도·흐림 % 조정' · 펜닐 결정: 공통 설정 안 [상세 배경 ›] · 흐림은 모든 배경 · 밝기 하나 · 미디어만)
        renderChrome();
        bgResume();   // ★ (2026-12-09 02:02, 499차 펜닐 요청 '파일이 수만 개 — 개선 필요' · 펜닐 결정: 창 닫아도 서버가 끝까지 · TMDB 4편 동시 · MetaTube 한 편씩+1초)
    }

    // ===== 틀: 왼쪽 메뉴·아래 탭 =====
    function renderChrome() {
        const r = S.route || { name: 'home' };
        const activeLib = r.name === 'lib' ? String(r.id) : ((r.name === 'item' || r.name === 'rel' || r.name === 'play' || r.name === 'album' || r.name === 'artist' || r.name === 'palbum' || r.name === 'photo') ? String(r.lib) : (r.name === 'albums' && r.id ? String(r.id) : ''));   // ★ (2026-12-07 09:23, 429차 펜닐 요청) 사진 앨범·사진 보기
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
        // 휴대폰 아래 탭: 홈 + 라이브러리(580차부터 모두 — 넘치면 옆으로 밀기) + 웹하드
        let t = '<a href="#/" class="' + (r.name === 'home' ? 'on' : '') + '">' + ico(PH ? 'photo' : 'home') + '<span>' + esc(T('mx_home')) + '</span></a>';
        if (PH) t += '<a href="#/albums" class="' + (r.name === 'albums' || r.name === 'palbum' ? 'on' : '') + '">' + ico('albums') + '<span>' + esc(T('ph_albums')) + '</span></a>';   // ★ (2026-12-07 09:23, 429차 펜닐 요청) 휴대폰: 사진·앨범·웹하드
        (PH ? [] : S.libs).forEach((l) => { t += '<a href="#/lib/' + l.id + '" class="' + (activeLib === String(l.id) ? 'on' : '') + '">' + typeIcon(l.type, l.label) + '<span>' + esc(l.name) + '</span></a>'; });
        if (S.isAdmin) t += '<button type="button" class="mx-tabbtn" data-act="manage">' + ico('gear') + '<span>' + esc(T('mx_manage')) + '</span></button>';   // ★ (2026-12-13 16:07, 581차 펜닐 제보 '모바일 세로 모드일 경우 하단에 설정 버튼 안 보임') 재현: 휴대폰 세로는 옆 메뉴(설정 단추가 있는 곳)를 숨기고 아래 탭엔 설정이 없었음 → 관리자면 웹하드로 앞에 [설정]
        t += '<a href="index.php">' + ico('exit') + '<span>' + esc(T('mx_to_webhard')) + '</span></a>';
        $('#mx-tabs').innerHTML = t;   // ★ (2026-12-13 14:32, 580차 펜닐 제보·화면 '휴대폰 세로에서 좌우 스크롤이 안 됨') 재현: 아래 탭에 라이브러리를 3개까지만 넣어 4번째부터는 갈 수 없었음 → 모두 넣고 넘치면 옆으로 밀어 봄(CSS), 지금 탭이 보이게
        { const tb = $('#mx-tabs'), on = tb && tb.querySelector('a.on'); if (tb) tb.scrollLeft = S.tabSL || 0; if (on && tb.scrollWidth > tb.clientWidth && (on.offsetLeft < tb.scrollLeft || on.offsetLeft + on.offsetWidth > tb.scrollLeft + tb.clientWidth)) { const x = on.offsetLeft - (tb.clientWidth - on.offsetWidth) / 2; tb.scrollLeft = Math.max(0, x); } if (tb && !tb.dataset.slw) { tb.dataset.slw = '1'; tb.addEventListener('scroll', () => { S.tabSL = tb.scrollLeft; }, { passive: true }); } }   // ★ (2026-12-13 16:18, 582차 580차 재점검 재현) 화면을 다시 그릴 때마다(조용히 다시 그리기 포함) 밀어 둔 탭 줄이 처음(0)이나 가운데로 튀었음 → 밀던 자리 그대로, 지금 탭이 안 보일 때만 가운데로
    }

    // ===== 카드 =====
    // ★ (2026-12-08 01:01, 454차 펜닐 요청) TMDB 그림 주소 — 서버가 확인한 '/이름.jpg' 모양만(다른 모양이면 빈 값)
    // ★ (2026-12-16 17:50, 631차 펜닐 요청 '연동 추가 — 메인·보조 정하고(유료 제외)') Fanart.tv(보조) 그림 주소 — assets.fanart.tv 의 jpg·png 만. pv: 작은 그림(preview — 카드·목록)
    function faImg(u, pv) { u = String(u || ''); return /^https:\/\/assets\.fanart\.tv\/fanart\/[A-Za-z0-9._\-\/]+\.(jpg|jpeg|png)$/i.test(u) && u.indexOf('..') < 0 ? (pv ? u.replace('/fanart/', '/preview/') : u) : ''; }
    // ★ (2026-12-16 17:50, 631차 펜닐 요청 '연동 추가 — 메인·보조 정하고(유료 제외)') Fanart.tv(보조) 제목 로고 — 있으면 로고 그림(글 제목은 alt — 화면 읽기·그림이 깨지면 글로), 제목을 직접 고쳤으면(gt) 글 제목
    function titleHtml(it, cls) { const lg = !it.gt && faImg(it.flogo); return lg ? '<img class="' + cls + '" alt="' + esc(it.title) + '" title="' + esc(it.title) + '" onerror="this.parentNode.textContent=this.alt" src="' + esc(lg) + '">' : esc(it.title); }
    function tmdbImg(p, size) { return /^\/[A-Za-z0-9_-]{1,80}\.(jpg|jpeg|png)$/.test(String(p || '')) ? 'https://image.tmdb.org/t/p/' + size + p : ''; }
    // ★ (2026-12-19 01:36, 670차) 목록 카드 장면 표지 크기 — 화면 배율 1 이하 400(종전) · 2 미만 640 · 3 미만 960 · 3 이상 1280(상세 표지·배경과 같은 캐시). 원본보다 키우지 않음(서버)
    function listThumbSz() { const d = window.devicePixelRatio || 1; return d <= 1 ? 400 : d < 2 ? 640 : d < 3 ? 960 : 1280; }
    // ★ (2026-12-20 14:42, 698차 펜닐 제보 '표지는 연결돼 있거나 자체 표지를 만드는데, 상세로 들어가면 배경이 생성이 안 되어 있고 새로고침하면 생김')
    //   재현(4K 영상 라이브러리·저사양 흉내): 목록에서 상세로 들어가면 배경이 6초 뒤에야 생김(새로고침하면 0.3초) — 배경·상세 표지는 카드보다 큰 그림(1280)이라 처음엔 새로 만들어야 하고,
    //   목록 카드 그림들 뒤에 줄을 섬(실제 서버·많은 카드에선 더 오래 → 안 생긴 것처럼 보임).
    //   → 카드가 이미 받아 둔 그림(같은 주소 — 브라우저에 있음)을 먼저 깔고(data-hi 에 큰 그림 주소), 큰 그림을 따로 받아 오면 그때 바꿔 끼움. 큰 그림이 실패하면 3·6·9…초 뒤 다시(최대 8번), 그래도 안 되면 먼저 깐 그림 그대로
    function hiSwap(root) {
        (root || document).querySelectorAll('img[data-hi]').forEach((el) => {
            const hi = el.getAttribute('data-hi');
            el.removeAttribute('data-hi');
            if (!hi) return;
            let n = 0;
            const go = () => {
                const pre = new Image();
                pre.onload = () => { if (el.isConnected && pre.naturalWidth) el.src = pre.src; };
                pre.onerror = () => { if (!el.isConnected || n >= 8) return; n++; setTimeout(go, Math.min(20000, 3000 * n) + Math.floor(Math.random() * 1500)); };
                pre.src = n ? hi + '&rt=' + n : hi;
            };
            go();
        });
    }
    function posterHtml(sid, it, opts) {
        opts = opts || {};
        const wide = !!opts.wide;
        const title = it.title || baseName(it.path || '');
        let src = '';
        let alt = '';
        let hiF = '';   // 698차: 큰 그림(상세) — 먼저 카드 크기로 그리고 바꿔 끼움
        if (opts.img) src = opts.img;
        else if (it.poster && !wide) src = thumbUrl(sid, it.poster, (window.devicePixelRatio || 1) > 1.5 ? 640 : 400) + '&bg=1';   // ★ (2026-12-19 02:26, 670차 재점검) &bg=1 — 웹하드 '썸네일 크기' 설정(저장하면 기본 200)이 미디어 카드 포스터까지 줄였음(재현: 설정 200 → 133×200 그림을 아이폰 2.92배·아이패드 2.08배로 늘림). 크기는 종전 400 그대로(아이폰 카드에 필요한 387px 이상) · (2026-12-19 02:29 재점검) 크기는 긴 변 기준이라 세로 포스터 400 = 267×400 — 설정과 상관없이 아이폰 1.45배로 늘림(재현) → 화면 배율 1.5 초과면 640(카드 높이 약 215px × 배율 3 = 645). 배율 1.5 이하는 종전 400
        else if (it.tposter && !wide) src = tmdbImg(it.tposter, 'w342');   // ★ (2026-12-08 01:01, 454차) 내 포스터가 없으면 받아 둔 TMDB 포스터
        else if (faImg(it.fposter) && !wide) src = faImg(it.fposter, true);   // ★ (2026-12-16 17:50, 631차 펜닐 요청 '연동 추가 — 메인·보조 정하고(유료 제외)') Fanart.tv(보조) — 포스터가 하나도 없을 때만(서버가 그때만 보냄)
        else if (it.mposter && !wide) src = it.mposter;   // ★ (2026-12-08 12:41, 464차 펜닐 요청) MetaTube 포스터(FileStation 이 대신 받아 보냄)
        if (it.cframe || (!it.is_series && it.path)) {   // ★ (2026-12-09 00:41, 491차 펜닐 요청 '재생중에 원하는 위치를 썸네일로') 관리자가 정한 장면이 있으면 자동 장면 대신(내 포스터·TMDB·MetaTube 포스터 다음)
            const lsz = listThumbSz();   // ★ (2026-12-19 01:36, 670차 펜닐 요청 '목록의 표지는 갱신이 안되었는데') 목록 카드 장면 표지도 화면 배율에 맞춘 크기 — 종전 400 고정이라 아이폰(배율 3)에서 2.9~3.2배·아이패드(배율 2)에서 2.3~2.5배로 늘려 흐릿. 배율 1(일반 PC)은 종전 400 그대로 · (2026-12-19 02:26 재점검) 배율 1(PC)도 &bg=1 — 웹하드 '썸네일 크기' 설정 200 서버에서 PC 카드가 200×112 그림을 1.92배로 늘렸음(재현). 설정이 없으면 종전과 같은 400 그림·같은 캐시
            const frame = it.cframe || (opts.big ? thumbUrl(sid, it.path, 1280) + '&bg=1' : thumbUrl(sid, it.path, lsz) + '&bg=1');   // ★ (2026-12-19 01:27, 669차 펜닐 요청 '배경도 화질을 개선했잖아 표지도 화질을 개선해줘') 상세 표지(opts.big)는 배경(666차)과 같은 큰 썸네일 주소(최대 1280 · 원본보다 키우지 않음 — 캐시 하나로 같이 씀). 목록 카드는 종전 400   // ★ (2026-12-19 01:27, 669차 펜닐 요청 '배경도 화질을 개선했잖아 표지도 화질을 개선해줘') 상세 표지(opts.big)는 배경(666차)과 같은 큰 썸네일 주소(최대 1280 · 원본보다 키우지 않음 — 캐시 하나로 같이 씀). 목록 카드는 종전 400
            if (opts.big && !it.cframe && !src && lsz < 1280) { src = thumbUrl(sid, it.path, lsz) + '&bg=1'; hiF = frame; }   // 698차: 상세 표지가 장면 그림이면 카드 크기 먼저 깔고 큰 그림(frame)은 바꿔 끼우기(포스터가 있어 대안으로 쓸 때는 종전 그대로)   // ★ (2026-12-19 01:27, 669차 펜닐 요청 '배경도 화질을 개선했잖아 표지도 화질을 개선해줘') 상세 표지(opts.big)는 배경(666차)과 같은 큰 썸네일 주소(최대 1280 · 원본보다 키우지 않음 — 캐시 하나로 같이 씀). 목록 카드는 종전 400   // ★ (2026-12-19 01:27, 669차 펜닐 요청 '배경도 화질을 개선했잖아 표지도 화질을 개선해줘') 상세 표지(opts.big)는 배경(666차)과 같은 큰 썸네일 주소(최대 1280 · 원본보다 키우지 않음 — 캐시 하나로 같이 씀). 목록 카드는 종전 400
            if (!src) src = frame; else if (!opts.noFrame) alt = frame;
        }
        const pct = opts.pct ? Math.max(2, Math.min(100, opts.pct)) : 0;
        return '<span class="mx-poster' + (wide ? ' wide' : '') + '" style="background:hsl(' + hue(title) + ' 30% 24%)">'
            + (src ? '<img data-mx="1" loading="lazy" decoding="async" alt="" src="' + esc(src) + '"' + (alt ? ' data-alt="' + esc(alt) + '"' : '') + (hiF ? ' data-hi="' + esc(hiF) + '"' : '') + '>' : '')
            + '<span class="mx-ph">' + esc(title) + '</span>'
            + (opts.badge ? '<span class="mx-badge">' + esc(opts.badge) + '</span>' : '')
            + (pct ? '<span class="mx-bar"><span style="width:' + pct + '%"></span></span>' : '')
            + '</span>';
    }
    function subLine(it, type) {
        if (it.is_series) return [it.year || '', T('mx_episodes', { n: it.episodes || 0 })].filter(Boolean).join(' · ');
        if (type === 'home') return fmtDate(addedOf(it));   // ★ (2026-12-15 01:55, 599차 펜닐 요청 '홈 줄 기준 날짜·개수를 라이브러리 공통 설정에서 조정' · 펜닐 결정: 공통 설정 안 [홈 화면 ›], 날짜 기준은 둘 다 고르게·기본 '들어온 날')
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
    // ★ (2026-12-12 21:51, 559차 펜닐 제보·화면 '목록으로 보면 구분이 되는데 드라마·애니·시리즈물(OTT) 등은 포스터 보기에서 같은 포스터가 회차 수만큼(사이버펑크 10장·에반게리온 26장) — 개선 필요' · 펜닐 결정: 시리즈 하나로 묶기)
    //   영화·홈 비디오 라이브러리의 회차 파일(서버가 eg=[시즌,회차]·es=시리즈 이름을 붙임 — MediaNet::markEp)을 같은 시리즈끼리 한 장으로.
    //   같은 시리즈 = 인터넷 정보가 붙었으면 붙은 제목·포스터가 같은 것, 안 붙었으면 같은 폴더의 같은 시리즈 이름. 2편 이상일 때만 묶음(영화·회차 아닌 파일은 그대로)
    function grpKey(it) {
        if (it && typeof it._gk === 'string') return it._gk;   // ★ (2026-12-19 10:27, 674차) grpMark 로 합친 열쇠가 있으면 그것
        return grpKey0(it);
    }
    function grpKey0(it) {
        if (it && it.grp === '-') return '';   // ★ (2026-12-13 00:49, 565차 펜닐 요청 '수동으로 묶음을 추가할 수도, 묶음을 뺄 수도') 뺀 것은 묶지 않음 · 수동 묶음은 같은 머리끼리(회차 표시가 없는 영화도)
        if (it && /^k:[0-9a-f]{16}$/.test(String(it.grp || ''))) return 'm|' + it.grp.slice(2);
        if (!it || !Array.isArray(it.eg)) return '';
        // ★ (2026-12-12 22:42, 561차 펜닐 제보·화면 '영화는 묶였는데 애니 쪽은 안 됨') 붙은 정보의 그림 주소는 TMDB 포스터만 같은 작품 표시로 씀 — AniList·MetaTube 그림은 FileStation 이 파일마다 다른 주소로 보내(…&key=회차 열쇠) 회차가 하나도 안 묶였음. 그 밖엔 같은 폴더
        const gp = String(it.gp || it.tposter || '');   // ★ (2026-12-13 00:36, 564차 시험 재현) 정보 고치기로 제목·그림만 고친 회차도 묶음 그대로 — 고치기 전 제목(gt)·TMDB 포스터(gp)로
        return it.file_title !== undefined ? 't|' + (it.gt || it.title || '') + '|' + (/^\//.test(gp) ? gp : parentOf(it.path || '')) : 'f|' + (it.es || it.title || '') + '|' + parentOf(it.path || '');
    }
    // ★ (2026-12-19 10:27, 674차 펜닐 제보·화면 '부부교환 — Episode 2(AniList)는 묶였는데 BD-1화(TMDB)는 따로 · 아마기 브릴리언트 파크 BD-14SP화만 따로') 묶음 합치기
    //   재현: 열쇠가 '붙은 제목 | TMDB 포스터' 또는 '붙은 제목 | 폴더'(AniList·MetaTube 는 TMDB 포스터가 없음)라, 같은 폴더·같은 제목이라도 AniList 로 붙은 화와 TMDB 로 붙은 화가 갈림.
    //   또 인터넷 정보가 붙은 화(1화 — 직접 고름)와 못 찾은 화(14SP화)는 열쇠 꼴이 달라 갈림.
    //   → 열쇠는 그대로 두고, ① 같은 폴더 + 같은 붙은 제목 ② 같은 폴더 + 같은 파일 이름 시리즈 이름(es) 으로 이어지는 회차를 한 열쇠(가장 먼저 나온 것)로 모음.
    //   수동 묶음('m|')·뺀 회차('-' → 열쇠 없음)는 그대로. 목록 하나(라이브러리 목록·홈 줄·관련 작품)마다 다시 계산
    function grpMark(items) {
        if (!Array.isArray(items)) return items;
        const par = new Map();
        const find = (x) => { let r = x; while (par.get(r) !== r) r = par.get(r); while (par.get(x) !== r) { const n = par.get(x); par.set(x, r); x = n; } return r; };
        const add = (x) => { if (!par.has(x)) par.set(x, x); };
        const uni = (a, b) => { add(a); add(b); const ra = find(a), rb = find(b); if (ra !== rb) par.set(rb, ra); };
        const raw = [];
        items.forEach((it) => {
            const it2 = Array.isArray(it) ? it[1] : it;
            if (it2 && typeof it2 === 'object') delete it2._gk;
            const k = grpKey0(it2);
            raw.push(k);
            if (!k) return;
            add(k);
            if (/^m\|/.test(k)) return;
            const dir = parentOf(it2.path || '');
            if (!dir) return;
            if (it2.file_title !== undefined) { const t = String(it2.gt || it2.title || ''); if (t) uni(k, 'tf|' + t + '|' + dir); }
            const es = String(it2.es || '').replace(/\s+/g, '');   // ★ (2026-12-25 23:54, 739차 펜닐 요청 '제목 표시·묶음·상세·정보 고치기 연결 — 더 수정할 만한 게 있는가') 같은 폴더에서 띄어쓰기만 다른 이름('그것이 알고싶다 1380회' · '그것이 알고 싶다 1381회')도 한 묶음 — 종전 .trim() 이라 따로였음(재현). 서버 grpCount·grpSizes 와 같은 규칙
            if (es.length >= 2) uni(k, 'ef|' + es + '|' + dir);
        });
        const first = new Map();
        raw.forEach((k) => { if (k && !/^m\|/.test(k)) { const r = find(k); if (!first.has(r)) first.set(r, k); } });
        items.forEach((it, i) => { const k = raw[i]; if (!k || /^m\|/.test(k)) return; const it2 = Array.isArray(it) ? it[1] : it; if (it2 && typeof it2 === 'object') it2._gk = first.get(find(k)); });
        return items;
    }
    const epCmp = (a, b) => ((a.eg || [0])[0] - (b.eg || [0])[0]) || ((a.eg || [0, 0])[1] - (b.eg || [0, 0])[1]) || cmpText(baseName(a.path || ''), baseName(b.path || ''));
    // ★ (2026-12-20 01:44, 689차 펜닐 요청 '묶는 방법·해제·묶인 것끼리 묶는 방법 설명(어디서 되는지) · 목록에서 어디부터 어디까지 한 묶음인지 알기 쉽게 · 더 쉽고 간단하게' · 펜닐 결정: 목록 묶음 경계 표시 + 묶음 통째로 고르기 + 어디서 하는지 안내)
    //   묶음 다루는 곳 안내(라이브러리 [?]·상세 회차 목록 [?] 같은 글) — 관리자만 보임
    const grpHelpHtml = () => '<div class="mx-grphelp" role="note"><b>' + esc(T('mx_gh_title')) + '</b><ul>'
        + ['mx_gh_grp', 'mx_gh_merge', 'mx_gh_out', 'mx_gh_auto', 'mx_gh_see'].map((k) => '<li>' + esc(T(k)) + '</li>').join('') + '</ul></div>';
    function groupItems(items) {
        const by = new Map();
        items.forEach((it) => { const k = grpKey(it); if (k) { if (!by.has(k)) by.set(k, []); by.get(k).push(it); } });
        const out = [], done = new Set();
        items.forEach((it) => {
            const k = grpKey(it), g = k ? by.get(k) : null;
            if (!g || g.length < 2) { out.push(it); return; }
            if (done.has(k)) return;
            done.add(k);
            const eps = g.slice().sort(epCmp), f = eps[0];
            const yr = (eps.find((x) => x.year) || {}).year || '';
            out.push({ is_grp: true, gk: k, key: 'grp:' + k, eps, title: f.file_title !== undefined ? f.title : (f.es || f.title), year: yr, path: f.path, poster: f.poster, tposter: f.tposter, mposter: f.mposter, cframe: f.cframe,
                file_title: f.file_title, mtime: Math.max.apply(null, eps.map((x) => x.mtime || 0)), added: Math.max.apply(null, eps.map((x) => x.added || 0)), size: eps.reduce((s, x) => s + (x.size || 0), 0) });   // ★ (2026-12-15 01:55, 599차 펜닐 요청 '홈 줄 기준 날짜·개수를 라이브러리 공통 설정에서 조정' · 펜닐 결정: 공통 설정 안 [홈 화면 ›], 날짜 기준은 둘 다 고르게·기본 '들어온 날') added: 묶음 들어온 날
        });
        return out;
    }
    function grpCardHtml(lib, sid, g, href) {   // ★ (2026-12-12 22:42, 561차 펜닐 요청 '묶음을 누르면 목록 줄이 아니라 상세 페이지에 여러 회차가 나오게') 누르면 첫 회차 상세(아래 회차 목록)
        const n = T('mx_episodes', { n: g.eps ? g.eps.length : g.n });
        return '<a class="mx-card mx-grpcard" href="' + esc(href || ('#/item/' + lib.id + '/' + encodeURIComponent(g.eps[0].key))) + '" data-key="' + esc(g.eps ? g.eps[0].key : '') + '">'
            + posterHtml(sid, g, { wide: (lib.type || lib.lib_type) === 'home', badge: n })
            + '<span class="mx-ct" title="' + esc(g.title) + '">' + esc(g.title) + '</span>'
            + '<span class="mx-cs">' + esc([g.year || '', n].filter(Boolean).join(' · ')) + '</span></a>';
    }
    // ★ (2026-12-12 22:42, 561차 펜닐 요청 '묶음을 누르면 상세 페이지에 여러 회차가 나오게') 영화·홈 비디오 상세 — 이 파일과 같은 시리즈 회차(포스터 보기에서 한 장으로 묶이는 것)를 TV 상세처럼 아래에.
    //   받아 둔 라이브러리 목록(1분)으로 — 없으면 받아 옴. 2편 이상일 때만, 지금 회차는 표시, 누르면 그 회차 재생
    async function grpEps(seq, libId, key, sid, prog) {
        let d;
        try { d = await getLibData(String(libId)); } catch (e) { return; }
        const box = $('#mx-grpeps');
        if (!box || seq !== S.renderSeq) return;
        const me = (d.items || []).find((x) => x && x.key === key);
        const k = grpKey(me);
        if (!k) return;
        const eps = d.items.filter((x) => grpKey(x) === k).sort(epCmp);
        if (eps.length < 2) return;
        S.curGrp = { lib: String(libId), key, keys: eps.map((e) => e.key), es: String(me.es || '') };   /* ★ (2026-12-13 00:36, 564차 펜닐 화면 — 회차 파일의 [연결] 찾기 칸이 파일 이름째라 '찾은 작품이 없습니다') es: 시리즈 이름 */   // ★ (2026-12-13 00:20, 563차 펜닐 요청 '묶음에서 [연결]로 고르면 한 회차씩만 됨 — 일괄로') 정보 고치기가 씀
        // ★ (2026-12-13 00:20, 563차 펜닐 요청 '회차마다 표지가 다르면 상세에서 회차를 고를 때마다 상세의 대표 표지가 바뀌어야 — 누르자마자 재생 말고') 카드는 그 회차 상세로(재생은 상세의 [재생]) ·
        //   지금 보고 있는 회차는 'N화' 글자만 강조(테두리·배경 없음) · 회차끼리 옮겨 다닌 것은 뒤로 가기에 쌓지 않음(뒤로 → 라이브러리)
        // ★ (2026-12-12 23:22, 562차 펜닐 요청 '13화 말고 회차 목록 · 한 줄 말고 여러 개씩(너무 길어짐) · 썸네일·몇화·파일명만 · 맨 위 파란 테두리·배경은 의미 없음(재생은 다른 창)')
        box.innerHTML = '<div class="mx-grphd"><h2 class="mx-h2">' + esc(T('mx_grpeps_title')) + ' <small class="mx-epcnt">' + esc(T('mx_ep_pos', { n: eps.length, m: (Array.isArray(me.eg) ? epLabel(me) : String(eps.findIndex((x) => x.key === key) + 1)) })) + '</small></h2>' + (S.isAdmin ? '<button type="button" class="mx-btn sm mx-ghbtn" data-grphelp2="1" aria-expanded="false" title="' + esc(T('mx_gh_title')) + '" aria-label="' + esc(T('mx_gh_title')) + '">?</button>' : '') /* ★ (2026-12-20 01:44, 689차 펜닐 요청 '묶는 방법·해제·묶인 것끼리 묶는 방법 설명(어디서 되는지)') */ + (S.isAdmin ? '<span class="mx-grpact"><button type="button" class="mx-btn sm" data-grpout="1" title="' + esc(T('mx_grp_out_tip')) + '">' + esc(T('mx_grp_out')) + '</button></span>' : '') + '</div><div class="mx-epgrid">'   /* ★ (2026-12-13 00:49, 565차) 관리자: 이 회차를 묶음에서 빼기 */ + eps.map((e) => {
            const pg = (prog || {})[e.path];
            const pct = pg && pg.dur > 0 ? pg.pos / pg.dur * 100 : 0;
            return '<a class="mx-epc' + (e.key === key ? ' cur' : '') + '" data-epk="1" data-k="' + esc(e.key) + '" href="' + esc('#/item/' + libId + '/' + encodeURIComponent(e.key)) + '" title="' + esc(baseName(e.path)) + '"' + (e.key === key ? ' aria-current="true"' : '') + '>' + posterHtml(sid, { title: e.title, path: e.path, cframe: e.cframe }, { wide: true, pct })
                + '<b>' + (e.key === key ? '<i class="mx-epnow">' + esc(T('mx_ep_now')) + '</i>' : '') /* ★ (2026-12-13 11:13, 573차 펜닐 요청 '상세에서 지금 몇 화를 고르고 있는지 체크') */ + esc(Array.isArray(e.eg) ? epLabel(e) : (e.title || baseName(e.path))) + '</b><span>' + esc(baseName(e.path)) + '</span></a>';   // ★ (2026-12-13 00:52, 565차) 수동 묶음의 회차 번호 없는 것은 제목
        }).join('') + '</div>';
        box.hidden = false;
        // ★ (2026-12-25 15:54, 736차 펜닐 제보 '자동은 해당 회차를 눌러야 연결이 늘어나고 다른 회차를 누르면 로딩 — 자동이 아닌 것은 모든 회차가 연결되어 로딩이 없음') 이 회차는 연결됐는데 묶음에 아직 연결 안 된 회차가 있으면 뒤에서 한 번에 받음(누르기 전에) — 같은 묶음은 1분에 한 번만
        const sk = libId + '|' + k, st0 = (S.spread = S.spread || {});
        if (me.file_title !== undefined && eps.some((e) => e.file_title === undefined && !e.enoff) && Date.now() - (st0[sk] || 0) > 60000) {
            st0[sk] = Date.now();
            api('media_net_fill', { lib: libId }, 'POST', { keys: eps.map((e) => e.key) }).then((r) => { if (r && r.got > 0) { delete S.libData[String(libId)]; delete S.libData[libId]; if (seq === S.renderSeq) grpEps(seq, libId, key, sid, prog); } }).catch(() => {});
        }
        if (S.isAdmin) box.querySelector('.mx-grphd').insertAdjacentHTML('afterend', '<div class="mx-grphelpd" hidden>' + grpHelpHtml() + '</div>');   // ★ (2026-12-20 01:44, 689차 펜닐 요청 '묶는 방법·해제·묶인 것끼리 묶는 방법 설명(어디서 되는지)')
        // ★ (2026-12-20 00:43, 685차 펜닐 요청 '상세에서 묶음에서 빼기 할 때 한 화 한 화 선택해서 빼야 하니 힘듦 — 개선')
        //   [묶음에서 빼기] → 고르기 모드(지금 회차는 미리 고름) · 회차 카드를 누르면 고르기/풀기 · 위 막대 'N편 고름 · [모두 선택] [빼기] [취소]' · [빼기] → 확인 창(고른 회차) → 한 번에(media_edit_link_bulk ungrp — 종전에도 여러 열쇠를 받음)
        let pick = null;
        const pickBar = () => {
            const act = box.querySelector('.mx-grpact');
            box.classList.toggle('mx-picking', !!pick);
            box.querySelectorAll('a[data-epk]').forEach((a) => { const on = !!(pick && pick.has(a.dataset.k)); a.classList.toggle('pk', on); a.setAttribute('aria-pressed', pick ? String(on) : 'false'); if (!pick) a.removeAttribute('aria-pressed'); });
            if (!act) return;
            act.innerHTML = pick ? '<span class="mx-grppickn">' + esc(T('mx_sel_n', { n: pick.size.toLocaleString() })) + '</span>'
                + '<button type="button" class="mx-btn sm" data-gp="all">' + esc(T('mx_sel_all')) + '</button>'
                + '<button type="button" class="mx-btn sm danger" data-gp="go"' + (pick.size ? '' : ' disabled') + '>' + esc(T('mx_grp_out')) + '</button>'
                + '<button type="button" class="mx-btn sm" data-gp="x">' + esc(T('mx_ask_cancel')) + '</button>'
                : '<button type="button" class="mx-btn sm" data-grpout="1" title="' + esc(T('mx_grp_out_tip')) + '">' + esc(T('mx_grp_out')) + '</button>';
        };
        box.onclick = async (ev) => {   // ★ (2026-12-13 00:20, 563차) 회차끼리는 주소 바꾸기(replace) — 뒤로 가기에 쌓지 않음
            const hb = ev.target.closest('[data-grphelp2]');   // ★ (2026-12-20 01:44, 689차 펜닐 요청 '묶는 방법·해제·묶인 것끼리 묶는 방법 설명(어디서 되는지)')
            if (hb) { const hp = box.querySelector('.mx-grphelpd'); if (hp) { hp.hidden = !hp.hidden; hb.setAttribute('aria-expanded', String(!hp.hidden)); } return; }
            const gp = ev.target.closest('[data-gp]');
            if (gp && pick) {   // ★ (2026-12-20 00:43, 685차 펜닐 요청 '상세에서 묶음에서 빼기 할 때 한 화 한 화 선택해서 빼야 하니 힘듦 — 개선')
                if (gp.dataset.gp === 'x') { pick = null; pickBar(); return; }
                if (gp.dataset.gp === 'all') { pick = pick.size === eps.length ? new Set() : new Set(eps.map((e) => e.key)); pickBar(); return; }
                const sel = eps.filter((e) => pick.has(e.key));
                if (!sel.length) return;
                if (!await askBox(T('mx_grp_out'), askTargets(sel) + '<p class="mx-ehint">' + esc(sel.length === 1 ? T('mx_ask_out_d', { t: String(sel[0].title || baseName(sel[0].path || '')), n: eps.length }) : T('mx_ask_out_dn', { k: sel.length, n: eps.length })) + '</p>', T('mx_grp_out'), true)) return;
                gp.disabled = true;
                const r = await api('media_edit_link_bulk', { lib: libId }, 'POST', { keys: sel.map((e) => e.key), mode: 'ungrp' });
                if (!r || !r.success) { gp.disabled = false; toast((r && r.error) || T('mx_load_fail'), true); return; }
                delete S.libData[String(libId)]; delete S.libData[libId]; libDrop[String(libId)] = Date.now();
                S.peopleCache = null; S.findCache = null;   // ★ (2026-12-21 12:23, 713차 시험 재현) 배우 보기(S.peopleCache)·찾기(S.findCache)도 1분 기억 → 묶음·정보를 바꾼 직후 옛 편수·옛 묶음이 보였음(재현: 상세에서 SerX 5·6화를 뺀 직후 배우 보기 3편·찾기 1장 — 새로 불러오면 5편·3장) → 함께 지움
                toast(sel.length === 1 ? T('mx_grp_out_done') : T('mx_sel_done_ungrp', { n: sel.length.toLocaleString() }));
                route();
                return;
            }
            if (pick) {   // 고르기 모드: 카드 누르면 고르기/풀기(상세로 가지 않음)
                const a2 = ev.target.closest('a[data-epk]');
                if (!a2) return;
                ev.preventDefault();
                const k2 = a2.dataset.k;
                if (pick.has(k2)) pick.delete(k2); else pick.add(k2);
                pickBar();
                return;
            }
            const ob = ev.target.closest('[data-grpout]');
            if (ob) { pick = new Set([key]); pickBar(); return; }   // ★ (2026-12-20 00:43, 685차 펜닐 요청 '상세에서 묶음에서 빼기 할 때 한 화 한 화 선택해서 빼야 하니 힘듦 — 개선') 종전: 이 회차 하나만 확인 창 → 빼기(아래 종전 코드는 이제 쓰지 않음)
            if (false && ob) {   // ★ (2026-12-13 00:49, 565차) 이 회차를 묶음에서 빼기 — 한 번 더 누르면(4초 안) 적용
                //   ★ (2026-12-13 11:13, 573차 펜닐 요청 '버튼 두 번 누르면 빠지니 실수할 듯 — 팝업 안내로') 확인 창(무엇이 되는지·다시 넣는 법)에서 [빼기]
                if (!await askBox(T('mx_grp_out'), askTargets([me]) /* ★ (2026-12-13 11:34, 574차 펜닐 요청 '작업할 때 제목·몇 화를 작업한다는 확인 내용') */ + '<p class="mx-ehint">' + esc(T('mx_ask_out_d', { t: String(me.title || baseName(me.path || '')), n: eps.length })) + '</p>', T('mx_grp_out'), true)) return;
                ob.disabled = true;
                const r = await api('media_edit_link_bulk', { lib: libId }, 'POST', { keys: [key], mode: 'ungrp' });
                if (!r || !r.success) { ob.disabled = false; toast((r && r.error) || T('mx_load_fail'), true); return; }
                delete S.libData[String(libId)]; delete S.libData[libId]; libDrop[String(libId)] = Date.now();
                toast(T('mx_grp_out_done'));
                route();
                return;
            }
            const a = ev.target.closest('a[data-epk]');
            if (!a || ev.button || ev.ctrlKey || ev.metaKey || ev.shiftKey) return;
            ev.preventDefault();
            if (a.classList.contains('cur')) { window.scrollTo({ top: 0, behavior: 'smooth' }); return; }
            location.replace(a.getAttribute('href'));
        };
    }
    function epLabel(it) {
        const s = (it.eg || [0])[0], e = (it.eg || [0, 0])[1];
        return e > 0 ? (s > 0 ? 'S' + s + ' · ' : '') + T('mx_ep_label', { n: e }) : baseName(it.path || '');
    }

    // ===== 홈 =====
    // ★ (2026-12-07 17:57, 430차 펜닐 요청) 미디어 홈 맨 위 큰 배경 — 배경 그림(fanart)이 있는 작품을 먼저, 없으면 포스터가 있는 작품. 그림이 하나도 없으면 그리지 않음(단색 큰 상자는 보기 싫음)
    function heroHtml(libs, keep) {
        const withFan = [], withPoster = [];
        libs.forEach((l) => {
            if (l.type === 'home' || l.type === 'music' || l.type === 'photo') return;
            const seen = {};
            (l.recent || []).concat(l.random || []).forEach((it) => {
                if (!it || seen[it.key]) return;
                seen[it.key] = 1;
                // ★ (2026-12-09 01:25, 498차 펜닐 제보 '홈에서 이어보기/골라보기/새로추가 등등 갱신이 안되네') 큰 배경도 받은 그림(TMDB 배경·MetaTube 표지 / 포스터)이 있는 작품까지 — 종전엔 내 그림 파일이 있는 작품만
                if (it.fanart || tmdbImg(it.tbackdrop, 'w1280') || it.mbackdrop || faImg(it.fbackdrop)) withFan.push([l, it]); else if (it.poster || tmdbImg(it.tposter, 'w342') || it.mposter || faImg(it.fposter)) withPoster.push([l, it]);   // ★ (2026-12-16 17:50, 631차 펜닐 요청 '연동 추가 — 메인·보조 정하고(유료 제외)') Fanart.tv(보조) 배경·포스터도 후보
            });
        });
        // ★ (2026-12-13 14:32, 580차 펜닐 제보·화면 '홈 맨 위가 바뀌는 기준? 보던 게 계속 보이는 게 많네') 재현: 후보가 라이브러리마다 '최근 추가'(늘 같은 16~20편) + 무작위 12편이라
        //   절반 넘게 늘 같은 최근 작품에서 뽑혔음 → 무작위 쪽(그림 있는 것)에서 먼저 고르고, 없을 때만 최근 쪽 · 바로 전에 보인 작품은 다른 후보가 있으면 피함
        const rnd = new Set(); libs.forEach((l) => (l.random || []).forEach((it) => { if (it && it.key) rnd.add(l.id + '|' + it.key); }));
        const pref = (arr) => { const r = arr.filter(([l, it]) => rnd.has(l.id + '|' + it.key)); return r.length ? r : arr; };
        let pool = pref(withFan.length ? withFan : withPoster);
        if (!pool.length) return '';
        const same = keep && S.heroLast ? withFan.concat(withPoster).filter(([l, it]) => l.id + '|' + it.key === S.heroLast) : [];   // 조용히 다시 그릴 때(받은 정보 반영)는 보던 그림 그대로 — 보는 중에 바뀌지 않게
        // ★ (2026-12-16 12:54, 621차 펜닐 제보 '미디어에서 홈 버튼을 계속 눌렀는데 제일 윗부분이 랜덤으로 안 바뀌고 똑같은 걸 몇 번 보여줌')
        //   재현: 후보가 회차 파일 하나하나라(같은 시리즈 진격의 거인 1화·2화, 같은 작품 파일 두 개) '바로 전 작품 빼기'를 해도 같은 시리즈 다른 회차가 뽑혀 같은 그림이 이어졌고,
        //   회차가 많은 시리즈일수록 자주 뽑혔음 → 시리즈(회차 묶음 이름 es, 없으면 제목) 단위로 한 번씩만 세고, 바로 전과 같은 시리즈는 다른 후보가 있으면 뺌
        const sid = (l, it) => l.id + '|' + String(it.es || it.title || it.key);
        if (same.length) pool = same;
        else {
            const group = (arr) => { const by = new Map(); arr.forEach((c) => { const k = sid(c[0], c[1]); if (!by.has(k)) by.set(k, []); by.get(k).push(c); }); return by; };
            let by = group(pool);
            let ks = Array.from(by.keys());
            if (S.heroSid) {
                let k2 = ks.filter((k) => k !== S.heroSid);
                if (!k2.length) { const by2 = group(withFan.concat(withPoster)); const w = Array.from(by2.keys()).filter((k) => k !== S.heroSid); if (w.length) { by = by2; k2 = w; } }   // 다른 시리즈가 없으면 최근 추가·포스터만 있는 작품까지 넓혀서
                if (k2.length) ks = k2;
            }
            pool = by.get(ks[Math.floor(Math.random() * ks.length)]);
        }
        const [l, it] = pool[Math.floor(Math.random() * pool.length)];
        S.heroLast = l.id + '|' + it.key;
        S.heroSid = sid(l, it);
        const fan = it.fanart ? fileUrl(l.storage_id, it.fanart, true) : (tmdbImg(it.tbackdrop, 'w1280') || it.mbackdrop || faImg(it.fbackdrop) || '');   // ★ (2026-12-16 17:50, 631차 펜닐 요청 '연동 추가 — 메인·보조 정하고(유료 제외)') Fanart.tv(보조)
        const pst = it.poster ? thumbUrl(l.storage_id, it.poster, (window.devicePixelRatio || 1) > 1.5 ? 640 : 400) + '&bg=1' : (tmdbImg(it.tposter, 'w342') || it.mposter || faImg(it.fposter, true) || '');   // ★ (2026-12-16 17:50, 631차 펜닐 요청 '연동 추가 — 메인·보조 정하고(유료 제외)') Fanart.tv(보조) · ★ (2026-12-19 03:54, 672차) 큰 화면 포스터(내 포스터 파일) — 목록 카드 포스터(671차)와 같게: &bg=1(웹하드 '썸네일 크기' 설정에 줄지 않게) + 화면 배율 1.5 초과면 640. 포스터 칸 PC 150×225 · 휴대폰 88×132 — 400(267×400)은 아이패드 1.13배, 설정 200이면 아이패드 2.25배·아이폰 1.98배(계산)
        const bg = fan || (it.poster ? fileUrl(l.storage_id, it.poster, true) : pst);
        const meta = [it.year || '', (it.genres || []).slice(0, 3).join(', '), it.is_series ? T('mx_seasons', { n: it.seasons || 1 }) : (it.runtime ? T('mx_minutes', { n: it.runtime }) : ''), it.rating ? '★ ' + it.rating : ''].filter(Boolean).join(' · ');
        const detail = '#/item/' + l.id + '/' + encodeURIComponent(it.key);
        return '<section class="mx-hero' + (fan ? '' : ' poster') + '"><div class="mx-hero-bg" style="background-image:url(&quot;' + esc(bg) + '&quot;)"></div>'
            + (fan ? '' : '<img class="mx-hero-poster" alt="" src="' + esc(pst) + '">')
            + '<div class="mx-hero-in"><span class="mx-hero-lib">' + esc(l.name) + '</span><h2>' + titleHtml(it, 'mx-hlogo') + '</h2>' + (meta ? '<p>' + esc(meta) + '</p>' : '')
            + '<div class="mx-hero-btns">' + (it.is_series ? '' : '<a class="mx-btn primary" href="' + esc(playHref(l.id, it.key, it.path)) + '">' + ico('play') + esc(T('mx_play')) + '</a>')
            + '<a class="mx-btn" href="' + esc(detail) + '">' + esc(T('mx_hero_more')) + '</a></div></div></section>';
    }

    async function viewHome(seq, quiet) {
        if (!quiet) main.innerHTML = '<div class="mx-loading"><div class="mx-spin"></div></div>';
        const pre = S.homePre; S.homePre = null;   // ★ (2026-12-16 12:54, 621차 펜닐 요청 '미디어 접속 시 로딩 속도 개선 필요') 시작할 때 미리 보낸 홈 요청(한 번만 · 10초 안)
        const r = (pre && !quiet && Date.now() - pre.t < 10000 ? await pre.p : null) || await api('media_home');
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
        if (SEC === 'video') h += heroHtml(r.libs || [], quiet);   // ★ (2026-12-07 17:57, 430차 펜닐 요청) 큰 배경(그림이 있는 작품 하나)
        const cont = r.continue || [];
        if (cont.length) {
            h += '<section class="mx-row"><div class="mx-row-head"><h2>' + esc(T('mx_continue')) + '</h2></div><div class="mx-strip wide">';
            cont.forEach((c) => {
                const pct = c.dur > 0 ? (c.pos / c.dur) * 100 : 0;
                const left = Math.max(1, Math.round((c.dur - c.pos) / 60));
                // ★ (2026-12-09 01:25, 498차 펜닐 제보 '홈에서 이어보기/골라보기/새로추가 등등 갱신이 안되네')
                //   이어 보기(가로 그림)도 받은 정보로 — 내 회차 그림·배경 파일 → TMDB 배경 → MetaTube 표지 → 정한 장면 → 자동 장면(안 열리면 장면으로). 종전엔 인터넷 그림·정한 장면을 안 씀
                const img = c.thumb ? thumbUrl(c.storage_id, c.thumb, listThumbSz()) + '&bg=1' : (c.fanart ? thumbUrl(c.storage_id, c.fanart, listThumbSz()) + '&bg=1' : (tmdbImg(c.tbackdrop, 'w780') || c.mbackdrop || ''));   // ★ (2026-12-19 02:49, 672차) 이어 보기 회차 그림·배경 파일 — 화면 배율 크기 + &bg=1(웹하드 '썸네일 크기' 설정 무시). 재현: 400 그림을 아이패드 1.40배·아이폰 1.65배, 설정 200이면 PC 1.40배·아이폰 3.30배로 늘림. 배율 1(PC)은 400 그대로
                // ★ (2026-12-25 13:24, 733차 펜닐 제보 '묶음으로 되었을 때 이어보기 제목이 몇 화·파일명이 아니라 묶음 대표 제목으로만 나옴')
                //   재현: 인터넷 정보가 붙은 회차는 제목이 모두 작품 제목이라 2화·3화가 똑같이 보임 → 상세 회차 목록과 같은 표기(epLabel — '3화')를 뒤에. 회차 번호가 없는 직접 묶음은 파일 이름.
                //   제목에 이미 회차가 있으면(인터넷 정보 없는 '… 02화') 그대로. 제목이 길어도 회차는 잘리지 않게 따로 둠(.mx-ctep — TV 회차도 같음, 글은 종전 그대로)
                let ep = '';
                if (c.ep_title) ep = (c.season ? 'S' + c.season + ' ' : '') + (c.episode ? 'E' + c.episode : c.ep_title);
                else if (c.grp !== '-' && Array.isArray(c.eg) && c.eg[1] > 0) { if ((c.file_title !== undefined || c.title === c.es) && !String(c.title).includes(T('mx_ep_label', { n: c.eg[1] }))) ep = epLabel(c); }
                else if (/^k:/.test(String(c.grp || '')) && c.file_title !== undefined) { const fn = baseName(c.path || '').replace(/\.[A-Za-z0-9]{1,5}$/, ''); if (fn !== c.title) ep = fn; }
                const name = c.title + (ep ? ' · ' + ep : '');   // 종전: c.ep_title ? (c.title + ' · ' + (c.season ? 'S' + c.season + ' ' : '') + (c.episode ? 'E' + c.episode : c.ep_title)) : c.title
                h += '<a class="mx-card" href="' + esc(playHref(c.lib, c.key, c.path)) + '">'
                    + posterHtml(c.storage_id, { title: c.title, path: c.path, cframe: c.cframe }, { wide: true, pct, img: img || '', noFrame: false })
                    + '<span class="mx-ct' + (ep ? ' mx-cte' : '') + '" title="' + esc(name) + '">' + (ep ? '<span class="mx-ctt">' + esc(c.title) + '</span><span class="mx-ctep">' + esc(' · ' + ep) + '</span>' : esc(name)) + '</span><span class="mx-cs">' + esc(T('mx_minutes', { n: left })) + '</span></a>';
            });
            h += '</div></section>';
        }
        // ★ (2026-12-07 17:57, 430차 펜닐 요청) 홈 다시 짜기 — 종전: '새로 추가'(모든 라이브러리 섞음) + 라이브러리마다 '새로 추가' 줄(같은 작품이 두 줄에 반복).
        //   이제: 종류(영화·TV·홈 비디오·기타 이름·음악)마다 한 줄(같은 종류 라이브러리는 합침) + '골라 보기'·'오늘의 앨범'(무작위). 음악은 맨 위에 '최근 들은 앨범'
        const libs = r.libs || [];
        // ★ (2026-12-15 01:55, 599차 펜닐 요청 '홈 줄 기준 날짜·개수를 라이브러리 공통 설정에서 조정' · 펜닐 결정: 공통 설정 안 [홈 화면 ›], 날짜 기준은 둘 다 고르게·기본 '들어온 날') 홈 화면 설정(서버가 준 값 — 없으면 종전 값)
        const HS = Object.assign({ new_by: 'added', h_new: 16, h_pick: 16, h_recent: 20 }, r.home || {});
        if (r.home && r.home.new_by) S.newBy = r.home.new_by;
        const MU = SEC === 'music' && window.MXMusic;
        const cardOf = (l, it) => (l.type === 'music' && window.MXMusic) ? MXMusic.albumCard(l, l.storage_id, it) : cardHtml(l, l.storage_id, it);
        if (MU) h += MXMusic.recentRow(r.libs || [], HS.h_recent);   // ★ (2026-12-15 01:55, 599차 펜닐 요청 '홈 줄 기준 날짜·개수를 라이브러리 공통 설정에서 조정' · 펜닐 결정: 공통 설정 안 [홈 화면 ›], 날짜 기준은 둘 다 고르게·기본 '들어온 날') 개수   // ★ (2026-12-08 13:54, 469차) 홈이 받은 최신 앨범 그림으로
        const groups = [];
        const gmap = {};
        libs.forEach((l) => {
            const k = 'lib|' + l.id;   // ★ (2026-12-20 00:52, 686차 펜닐 요청 '홈에서 새로 추가가 라이브러리마다 나와야 할 것 같은데 하나로 다 묶여 있음') 라이브러리마다 한 줄('라이브러리 이름 · 새로 추가' · 모두 보기) — 종전: 종류+꼬리표가 같으면 한 줄(l.type + '|' + (l.label || ''))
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
            all.sort((a, b) => addedOf(b[1]) - addedOf(a[1]));   // ★ (2026-12-15 01:55, 599차 펜닐 요청 '홈 줄 기준 날짜·개수를 라이브러리 공통 설정에서 조정' · 펜닐 결정: 공통 설정 안 [홈 화면 ›], 날짜 기준은 둘 다 고르게·기본 '들어온 날') 새로 추가 날짜 기준
            h += '<section class="mx-row"><div class="mx-row-head"><h2>' + esc(name + ' · ' + T('mx_recent')) + '</h2>'
                + (one ? '<a href="#/lib/' + one.id + '">' + esc(T('mx_see_all')) + ' (' + one.count + ')</a>' : '<span class="mx-row-libs">' + g.libs.map((l) => '<a href="#/lib/' + l.id + '">' + esc(l.name) + ' (' + l.count + ')</a>').join('') + '</span>')
                + '</div><div class="mx-strip' + (l0.type === 'home' ? ' wide' : '') + '">';
            // ★ (2026-12-12 21:51, 559차 펜닐 요청 '드라마·애니·시리즈물 포스터 보기 개선' · 펜닐 결정: 시리즈 하나로 묶기) 같은 시리즈 회차는 한 장(새로 들어온 회차 수) — 누르면 그 라이브러리의 묶음
            const seenG = {}, cards = [];
            grpMark(all);   // ★ (2026-12-19 10:27, 674차) 홈 새로 들어온 줄도 같은 묶음 합치기
            all.forEach(([l, it]) => { const k = grpKey(it); if (!k) { cards.push([l, it]); return; } const gk = l.id + '|' + k; if (seenG[gk]) { seenG[gk][2]++; return; } seenG[gk] = [l, it, 1, k]; cards.push(seenG[gk]); });
            cards.slice(0, HS.h_new).forEach((c) => {   // ★ (2026-12-15 01:55, 599차 펜닐 요청 '홈 줄 기준 날짜·개수를 라이브러리 공통 설정에서 조정' · 펜닐 결정: 공통 설정 안 [홈 화면 ›], 날짜 기준은 둘 다 고르게·기본 '들어온 날') 개수(종전 16)
                if (c[2] >= 2) { const it = c[1]; h += grpCardHtml(c[0], c[0].storage_id, { gk: c[3], n: c[2], title: it.file_title !== undefined ? it.title : (it.es || it.title), year: it.year, path: it.path, poster: it.poster, tposter: it.tposter, mposter: it.mposter, cframe: it.cframe }, '#/item/' + c[0].id + '/' + encodeURIComponent(it.key)); }
                else h += cardOf(c[0], c[1]);
            });
            h += '</div></section>';
        });
        // 무작위 — 홈 비디오(가로 그림)는 빼고
        const pick = [];
        libs.forEach((l) => { if (l.type !== 'home') (l.random || []).forEach((it) => pick.push([l, it])); });
        for (let i = pick.length - 1; i > 0; i--) { const k = Math.floor(Math.random() * (i + 1)); const t = pick[i]; pick[i] = pick[k]; pick[k] = t; }
        if (pick.length >= 4) {
            h += '<section class="mx-row"><div class="mx-row-head"><h2>' + esc(T(MU ? 'mu_today' : 'mx_pick')) + '</h2></div><div class="mx-strip">';
            grpMark(pick);   // ★ (2026-12-19 10:27, 674차)
            const seenP = {};   // ★ (2026-12-12 21:51, 559차) 같은 시리즈 회차는 한 장만
            pick.filter(([l, it]) => { const k = grpKey(it); if (!k) return true; const gk = l.id + '|' + k; if (seenP[gk]) return false; seenP[gk] = 1; return true; }).slice(0, HS.h_pick).forEach(([l, it]) => { h += cardOf(l, it); });
            h += '</div></section>';
        }
        main.innerHTML = h;
        // ★ (2026-12-20 18:41, 709차 펜닐 요청 '홈 이어보기에서 동영상을 보고 뒤로 가기를 눌렀을 때 어떤 것을 보았는지 선택 테두리가 없음')
        //   재생 화면에서 홈으로 돌아오면(뒤로 가기 — 바로 전 화면이 재생) 이어 보기 줄의 그 카드(같은 파일 먼저, 없으면 같은 작품)에 본 작품 표시(.mx-focus — 라이브러리 699차와 같은 모양).
        //   스크롤은 하지 않음 · 홈을 조용히 다시 그려도(quiet) 다시 붙음 · 다른 화면으로 가면 없어짐
        if (S.lastPlay && S.prevRoute && S.prevRoute.name === 'play') {
            const lp = S.lastPlay, cards = Array.from(main.querySelectorAll('.mx-strip a.mx-card[href^="#/play/"]'));
            const pre = '#/play/' + encodeURIComponent(lp.lib) + '/' + encodeURIComponent(lp.key) + '/';
            const hit = cards.find((a) => a.getAttribute('href') === playHref(lp.lib, lp.key, lp.file)) || cards.find((a) => a.getAttribute('href').indexOf(pre) === 0);
            if (hit) hit.classList.add('mx-focus');
        }
        if (SEC === 'video') homeFill(libs);   // ★ (2026-12-09 01:25, 498차 펜닐 제보 '홈에서 이어보기/골라보기/새로추가 등등 갱신이 안되네') 홈에 있는 동안에도 인터넷 정보를 받고, 받은 것이 있으면 다 끝난 뒤 한 번 조용히 다시 그림
        if (quiet && S.keepY != null) { window.scrollTo(0, S.keepY); }   // ★ (2026-12-06 21:32, 420차 펜닐 요청) 조용히 다시 그릴 때 보던 자리
        S.keepY = null;
    }

    // ★ (2026-12-06 21:32, 420차 펜닐 요청) 낡은 라이브러리를 뒤에서 다시 읽기(media_refresh) — 음악 태그가 남았으면 이어서(한 번에 15초까지, 최대 40번).
    //   바뀌었고 아직 그 화면(홈·그 라이브러리)에 있으면 조용히 다시 그림. 같은 라이브러리는 한 번에 하나만
    const refreshing = new Set();
    // ★ (2026-12-23 13:46, 730차 729차 재점검 재현) 위치 줄을 끄는 중이면 자동으로 다시 그리기를 뗄 때까지 미룸 — '정보 받는 중' 10초마다 줄이 새로 만들어져 끌던 손이 끊겼음(24초 동안 150번 중 134번)
    const railIdle = async () => { for (let k = 0; k < 300 && S.railDrag && S.railDrag.isConnected; k++) await new Promise((ok) => setTimeout(ok, 200)); };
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
                    await railIdle();   // 730차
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
        const src = T('mx_fill_src_' + (s.src === 'mt' || s.src === 'both' ? s.src : (s.src === 'off' ? 'net' : 'tmdb')));   // ★ (2026-12-12 10:04, 546차) 애니만 켠 라이브러리(TMDB·MetaTube 끔)는 '인터넷 정보'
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
                    await railIdle();   // 730차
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
                    await railIdle();   // 730차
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
        if (sort === 'added') a.sort((x, y) => addedOf(y) - addedOf(x) || cmpText(sortTitle(x), sortTitle(y)));   // ★ (2026-12-15 01:55, 599차 펜닐 요청 '홈 줄 기준 날짜·개수를 라이브러리 공통 설정에서 조정' · 펜닐 결정: 공통 설정 안 [홈 화면 ›], 날짜 기준은 둘 다 고르게·기본 '들어온 날')
        else if (sort === 'year') a.sort((x, y) => (y.year || 0) - (x.year || 0) || cmpText(sortTitle(x), sortTitle(y)));
        else if (sort === 'size') a.sort((x, y) => (y.size || 0) - (x.size || 0));
        else a.sort((x, y) => cmpText(sortTitle(x), sortTitle(y)) || (x.year || 0) - (y.year || 0));
        return a;
    }

    const libDrop = {};   // ★ (2026-12-11 07:19, 514차 펜닐 제보 '정보 고치기에서 연결 > 인터넷 정보 안 씀 하면 목록에 썸네일 등도 새로고침 안 해도 자동으로 갱신이 되어야') 라이브러리 번호 → 정보 고치기로 받아 둔 목록을 버린 때
    async function getLibData(id, force) {
        const c = S.libData[id];
        if (c && !force && Date.now() - c.at < 60000) return c;
        const t0 = Date.now();
        let r = await api('media_items', { lib: id });
        // ★ (2026-12-06 21:32, 420차 펜닐 요청) 처음 읽기 전(캐시 없음)이면 여기서 기다려 읽고 다시 받음(종전과 같은 기다림), 낡았으면 받은 것을 바로 쓰고 뒤에서 다시 읽음
        let rfPending = false;
        if (r && r.success && r.scanning) { const rf = await api('media_refresh', { lib: id }); rfPending = !!(rf && rf.pending); r = await api('media_items', { lib: id }); }
        if (rfPending) setTimeout(() => bgRefresh(id), 0);   // ★ (2026-12-06 22:54, 423차 재검토) 음악 태그가 남았으면 뒤에서 이어 읽기 — 종전엔 한 번만 읽고 멈춰, 다시 들어올 때까지 태그 대신 파일 이름(재현: 남은 태그 463)
        if (!r || !r.success) throw new Error((r && r.error) || T('mx_load_fail'));
        if (r.stale) setTimeout(() => bgRefresh(id), 0);
        const d = { at: Date.now(), lib: r.lib, storage_id: r.storage_id, items: r.items || [], scanned_at: r.scanned_at, truncated: r.truncated, scanning: !!r.scanning };   // ★ (2026-12-07 17:57, 430차 펜닐 요청) 아직 처음 읽는 중
        //   ★ (2026-12-11 07:19, 514차 펜닐 제보 '정보 고치기에서 연결 > 인터넷 정보 안 씀 하면 목록에 썸네일 등도 새로고침 안 해도 자동으로 갱신이 되어야')
        //   그사이 정보 고치기로 목록을 버렸으면(고치기 전에 나간 요청의 옛 목록) 받아 두지 않음 — 종전엔 '받는 중'(media_net_fill)이 끝나 다시 받은 옛 목록이
        //   고친 뒤에 도착해 받아 두어져, 돌아가면 1분 동안 옛 제목·포스터(재현: 받기 응답 3초·목록 응답 4초 늦게 → 안 씀 뒤 돌아가도 옛 제목·포스터, 새로고침해야 바뀜)
        grpMark(d.items);   // ★ (2026-12-19 10:27, 674차) 같은 폴더·같은 제목(또는 같은 시리즈 이름) 회차 묶음 합치기 — 목록·상태 표시·상세 회차 목록이 같은 기준
        if ((libDrop[String(id)] || 0) >= t0) return d;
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
    // ★ (2026-12-23 13:03, 729차 펜닐 요청 '1만·2만 편이면 스크롤로 찾기 힘듦 — 좋은 방법' · '모바일에도 PC 와 똑같이') 큰 라이브러리 빨리 찾기 — ① 보이는 곳만 채우기(liveList) ② 위치 줄(posRail)
    //   재현(2만 편): 글자 줄에서 Z 를 누르면 그 앞 카드를 모두 그려 2.7초 멈춤·요소 119,443개·지나친 그림 1,008장 요청. 휴대폰·목록 보기·이름순 말고 다른 정렬·음악에는 글자 줄이 없었음
    //   ① 화면 가까이(위 800·아래 1600px) 온 것만 카드로 둠
    //   ② 줄 길이 = 목록 전체. 끌면 그 자리로(끄는 동안은 제목만 — 멈추거나 떼면 채움), 표시를 누르면 그 글자·연도 처음으로. 정렬에 맞춰 글자 / 연도 / 연·월 / 크기
    //   음악(fs-media-music.js)도 같은 것을 씀(MXMusic.init)
    //   ★ (2026-12-23 13:46, 730차 729차 재점검 재현) 729차는 빈 칸(.mx-gst)을 작품 수만큼 깔아 두어, 6배 느린 폰에서 다시 그릴 때마다(정보 받는 중 10초에 한 번) 9천 편 4.5초·2만 편 9~14초 멈춤(종전 0.3~0.7초)
    //     → 자리는 계산으로(칸 높이가 모두 같음 — 목록은 묶음 머리·끝 줄만 더함), 화면에는 가까운 카드만 두고 위아래는 빈 높이로. 몇만 편이어도 요소는 수백 개
    function liveList(o) {   // o: box, n, html(i), after(), alive(), tall(i)(묶음 첫 줄 ' tall' — 위에 머리 줄, 끝 줄 ' tend' — 아래 테두리 1px), line()(붙은 위쪽 아래 끝), onSize()
        const box = o.box, n = o.n, table = box.classList.contains('mx-table'), y0 = window.scrollY, tpl = document.createElement('template'), KEEP = 240;
        box.classList.add('mx-live');
        const mkPad = () => { const e = document.createElement('div'); e.className = 'mx-lpad'; e.setAttribute('aria-hidden', 'true'); box.appendChild(e); return e; };
        const p1 = mkPad(), p2 = mkPad();
        let cols = 1, rh = 1, gh = 0, gap = 0, a = 0, b = 0, raf = 0, hold = false, dead = false, w0 = 0, ro = null, focus = -1;
        const cell = new Map();   // 번호 → {e: 카드·줄, h: 위에 붙은 묶음 머리 줄(없으면 null), g: 제목만 있는 칸}
        let nh = null, ne = null;   // 앞쪽 묶음 머리·끝 줄 수(목록 보기)
        if (o.tall) { nh = new Uint32Array(n + 1); ne = new Uint32Array(n + 1); for (let i = 0; i < n; i++) { const t = o.tall(i); nh[i + 1] = nh[i] + (t === ' tall' ? 1 : 0); ne[i + 1] = ne[i] + (t === ' tend' ? 1 : 0); } }
        const yOf = (i) => table ? i * rh + (nh ? nh[i] * gh + ne[i] : 0) : Math.floor(i / cols) * (rh + gap);   // 첫 칸 위에서 i 번째 칸(머리 줄 포함) 위까지
        const total = () => table ? yOf(n) : Math.ceil(n / cols) * (rh + gap) - gap;
        const idx = (y) => {
            if (!table) return Math.max(0, Math.min(Math.floor((n - 1) / cols), Math.floor(y / (rh + gap)))) * cols;
            let lo = 0, hi = n - 1, v = 0; while (lo <= hi) { const m = (lo + hi) >> 1; if (yOf(m) <= y) { v = m; lo = m + 1; } else hi = m - 1; } return v;
        };
        const base = () => box.getBoundingClientRect().top + window.scrollY + (table ? box.clientTop + (box.firstElementChild.classList.contains('head') ? box.firstElementChild.offsetHeight : 0) : 0);   // 첫 칸 위(문서 기준)
        const make = (f, t, ghost) => {   // f~t-1 번 칸을 만들어 조각으로
            let h = '';
            for (let i = f; i < t; i++) h += ghost ? '<div class="mx-gst' + (o.tall ? o.tall(i) : '') + '" aria-hidden="true" data-t="' + esc(o.title ? o.title(i) : '') + '"></div>' : o.html(i);
            tpl.innerHTML = h;
            const k = Array.prototype.slice.call(tpl.content.children); let c = 0;
            for (let i = f; i < t; i++) { const hd = !ghost && nh && nh[i + 1] > nh[i] ? k[c++] : null, e = k[c++]; if (i === focus && !ghost && e) e.classList.add('mx-focus'); cell.set(i, { e, h: hd, g: ghost }); }
            return tpl.content;
        };
        const drop = (f, t) => { for (let i = f; i < t; i++) { const c = cell.get(i); if (c) { if (c.h) c.h.remove(); if (c.e) c.e.remove(); cell.delete(i); } } };
        const pad = (e, h) => { e.style.display = h > 0 ? '' : 'none'; e.style.height = h + 'px'; };   // 높이 0 이면 아예 뺌(그리드 줄은 최소 한 칸 높이라)
        const pads = () => { const u = yOf(a), d = b >= n ? 0 : total() - yOf(b); pad(p1, u ? u - (table ? 0 : gap) : 0); pad(p2, d); };
        const show = (na, nb, ghost) => {
            if (!table) { na = Math.floor(na / cols) * cols; nb = Math.ceil(nb / cols) * cols; }
            na = Math.max(0, na); nb = Math.min(n, nb);
            let ch = false;
            if (nb <= a || na >= b) { drop(a, b); box.insertBefore(make(na, nb, ghost), p2); a = na; b = nb; ch = true; }
            else {
                if (na > a) { drop(a, na); a = na; ch = true; } else if (na < a) { box.insertBefore(make(na, a, ghost), p1.nextSibling); a = na; ch = true; }
                if (nb < b) { drop(nb, b); b = nb; ch = true; } else if (nb > b) { box.insertBefore(make(b, nb, ghost), p2); b = nb; ch = true; }
            }
            if (!ghost) {   // 끄는 동안 제목만 둔 칸을 카드로
                for (let i = a; i < b; i++) { const c = cell.get(i); if (!c || !c.g) continue; let t = i + 1; while (t < b && cell.get(t) && cell.get(t).g) t++; const last = cell.get(t - 1).e.nextSibling; drop(i, t); box.insertBefore(make(i, t, false), last); ch = true; i = t - 1; }
            }
            if (ch) { pads(); if (o.after) o.after(); }
        };
        const update = () => {
            if (dead) return;
            const y = window.scrollY - base(), H = window.innerHeight;
            if (hold) { show(idx(y), idx(y + H) + cols, true); return; }
            const t = idx(y - 800), e = Math.min(n, idx(y + H + 1600) + cols);
            if (e <= a || t >= b) show(t, e, false);
            else show(Math.min(t, Math.max(a, t - KEEP)), Math.max(e, Math.min(b, e + KEEP)), false);   // 이어진 스크롤은 지나온 카드를 조금 남김
        };
        const measure = () => {   // 카드 하나·머리 줄 하나의 실제 높이
            if (!table) { const cs = getComputedStyle(box); cols = Math.max(1, cs.gridTemplateColumns.split(' ').length); gap = parseFloat(cs.rowGap) || 0; }
            box.style.gridAutoRows = '';
            const c = Array.from(cell.values()).find((x) => !x.g && x.e); if (c) rh = c.e.getBoundingClientRect().height || rh;
            const h = Array.from(cell.values()).find((x) => x.h); if (h) gh = h.h.getBoundingClientRect().height;
            if (table) { box.style.setProperty('--mx-rh', rh + 'px'); box.style.setProperty('--mx-gh', gh + 'px'); } else box.style.gridAutoRows = 'minmax(' + rh + 'px, auto)';
            w0 = box.clientWidth;
        };
        const start = () => {
            drop(a, b); a = b = 0;
            box.insertBefore(make(0, Math.min(n, 1), false), p2); a = 0; b = Math.min(n, 1);
            let k = -1; if (nh && nh[n]) { k = 0; while (nh[k + 1] === nh[k]) k++; if (k > 0) box.insertBefore(make(k, k + 1, false), p2); }   // 머리 줄 높이를 실제로 재려고 하나
            measure();
            if (k > 0) drop(k, k + 1);
            if (!table && b % cols) { drop(a, b); b = 0; }
            pads();
        };
        const tick = () => { raf = 0; if (!o.alive() || !box.isConnected) { stop(); return; } update(); };
        const onScroll = () => { if (!raf) raf = requestAnimationFrame(tick); };
        function stop() { dead = true; window.removeEventListener('scroll', onScroll); window.removeEventListener('resize', onScroll); if (ro) ro.disconnect(); }
        function sync() { if (dead) return; if (!box.isConnected) { stop(); return; } if (box.clientWidth === w0) return; const y = window.scrollY; start(); if (window.scrollY !== y) window.scrollTo(0, y); update(); if (o.onSize) o.onSize(); }   // 폭이 바뀌면(창 크기·돌리기·위치 줄이 붙음) 칸 높이를 다시 잼
        start();
        if (window.scrollY !== y0) window.scrollTo(0, y0);
        if (!o.wait) update();
        window.addEventListener('scroll', onScroll, { passive: true }); window.addEventListener('resize', onScroll);
        if (window.ResizeObserver) { ro = new ResizeObserver(sync); ro.observe(box); }
        return { yOf, base, update, sync, stop, at: (y) => idx(y - base()), rowEnd: (i) => table ? i : Math.min(n - 1, i + cols - 1), total,
            setHold: (v) => { hold = v; }, idx,
            setFocus: (i) => { focus = i; const c = cell.get(i); if (c && c.e && !c.g) c.e.classList.add('mx-focus'); },   // 마지막으로 본 작품 테두리 — 카드가 나중에 만들어져도
            flash: (i) => { const c = cell.get(i); if (!c || !c.e) return; c.e.classList.remove('mx-hit'); void c.e.offsetWidth; c.e.classList.add('mx-hit'); },
            center: (i) => { const y = base() + yOf(i) + rh / 2; window.scrollTo(0, Math.max(0, y - window.innerHeight / 2)); update(); } };
    }
    const RAIL_SIZE = [20, 10, 5, 2, 1, .5, .1];
    function posRail(o) {   // o: host, live, n, sort('name'|'year'|'added'|'size'), title(i), val(i)(연도·초·바이트), line(), label, alive()
        const L = o.live, ini = (t) => initialOf(o.rawTitle ? String(t || '').trim().charAt(0) : t);
        let num = 0;
        if (o.sort === 'name') { for (let i = 0; i < o.n; i++) if (ini(o.title(i)) === '#') num++; num = num > o.n / 2; }   // 숫자·기호로 시작하는 제목이 절반을 넘으면 # 하나 대신 앞 두 글자로
        const ym = (i) => { const d = new Date((o.val(i) || 0) * 1000); return o.val(i) ? d.getFullYear() + '.' + String(d.getMonth() + 1).padStart(2, '0') : '–'; };
        const key = (i) => {
            if (o.sort === 'name') { const t = String(o.title(i) || '').trim(), g = ini(t); return g === '#' && num ? (t.slice(0, 2).trim() || '#') : g; }
            if (o.sort === 'year') return String(o.val(i) || '–');
            if (o.sort === 'added') return ym(i);
            const gb = (o.val(i) || 0) / 1073741824, b = RAIL_SIZE.find((x) => gb >= x);
            return b ? (b >= 1 ? b + 'GB' : b * 1000 + 'MB') : '<100MB';
        };
        const K = []; for (let i = 0; i < o.n; i++) K.push(key(i));
        // ★ (2026-12-23 14:32, 732차 731차 재점검 재현) ① 숫자 제목(맨 앞)과 일본어·한자 제목(맨 뒤)이 같이 있으면 '#' 이 긴 쪽에만 붙어, 줄을 맨 위까지 끌어도 앞 127편에 못 감 → 뒤쪽 것은 따로('# ')
        //   ② 'É'·전각 'Ａ' 처럼 글자 사이에 끼는 것이 그 글자를 토막 내 첫 작품이 아닌 곳으로 감 → 사이에 낀 기호는 앞 글자에 넣음
        if (o.sort === 'name' && !num) {
            let lo = 0, hi = o.n - 1;
            while (lo < o.n && K[lo] === '#') lo++;
            while (hi > lo && K[hi] === '#') hi--;
            for (let i = lo + 1; i < o.n; i++) if (K[i] === '#') K[i] = i > hi ? '# ' : K[i - 1];
        }
        // 같은 표시가 여러 토막이면(묶음을 한데 모은 목록 등) 가장 긴 토막 자리에 하나만
        const best = new Map();
        for (let i = 0, s = 0; i < o.n; i++) if (K[i + 1] !== K[i]) { const b = best.get(K[i]); if (!b || i + 1 - s > b.n) best.set(K[i], { k: K[i], i: s, n: i + 1 - s }); s = i + 1; }
        const G = Array.from(best.values()).sort((a, b) => a.i - b.i);
        if (G[0].i > 0) G.unshift({ k: K[0], i: 0, n: 0 });   // 맨 앞은 늘 갈 수 있게
        G.forEach((g, x) => { g.n = (x + 1 < G.length ? G[x + 1].i : o.n) - g.i; });
        const gn = Math.max(1, o.n);
        const rail = document.createElement('div');
        rail.className = 'mx-rail'; rail.tabIndex = 0; rail.setAttribute('role', 'slider'); rail.setAttribute('aria-orientation', 'vertical'); rail.setAttribute('aria-label', o.label); rail.setAttribute('aria-valuemin', '1'); rail.setAttribute('aria-valuemax', String(o.n));
        rail.innerHTML = '<div class="mx-railm" aria-hidden="true"></div><u></u><div class="mx-railb" hidden aria-hidden="true"><b></b><em></em><small></small></div>';
        o.host.appendChild(rail);
        L.sync(); L.update();   // 줄이 붙으며 목록 폭이 줄어 한 줄 장수가 바뀔 수 있음 — 바로 다시 재지 않으면 돌아온 자리가 어긋남(재현: 7장 → 6장, 9000 → 9141)
        const mk = rail.firstChild, bar = rail.children[1], bub = rail.children[2], PAD = 7;
        const y1 = () => L.base() - o.line();
        const y2 = () => document.documentElement.scrollHeight - window.innerHeight;
        // ★ (2026-12-23 14:14, 731차 펜닐 제보 '포스터일 때 글자 줄이 많이 비어 보이고, 대충 그 근처로 가고 정확하지 않음')
        //   재현: 자리를 작품 수에 비례하게 두어 휴대폰 포스터 보기에서 글자 40개 중 25개가 점으로 빠짐(PC 17개) → 점 근처를 누르면 대충 감
        //   → 글자마다 같은 자리를 먼저 주고 남는 길이만 작품 수대로 더함(P). 모두 글자로 보이고, 누르거나 끌면 그 글자 첫 작품으로. 자리가 넓은(작품이 많은) 글자는 그 안에서도 위치대로
        //   종전: 줄 위치 = 스크롤 위치 비율(pos = (y - a) / (b - a))
        let P = [];   // 글자(묶음)마다 줄에서의 시작 자리, 마지막은 끝
        const cEnd = (k) => k + 1 < G.length ? L.yOf(G[k + 1].i) : L.total();
        // 스크롤 자리 ↔ 목록 안 자리(첫 칸 위 = 0). 맨 끝 두 화면은 마지막 작품까지 닿게 조금씩 앞서 봄
        const tail = () => { const f0 = y1(), a = Math.max(0, f0), b = y2(), vh = Math.max(0, L.total() - (b - f0)), z = Math.min(b - a, vh * 2); return { f0, b, vh, z, z0: b - z }; };
        const toC = (y) => { const t = tail(); return Math.min(L.total() - 1, Math.max(0, y - t.f0 + (t.z > 0 && y > t.z0 ? t.vh * (y - t.z0) / t.z : 0))); };
        const toY = (c) => { const t = tail(), y = c + t.f0; return y <= t.z0 || t.z <= 0 ? y : (y + t.vh * t.z0 / t.z) / (1 + t.vh / t.z); };
        const segOf = (c) => { let lo = 0, hi = G.length - 1, v = 0; while (lo <= hi) { const m = (lo + hi) >> 1; if (L.yOf(G[m].i) <= c + .5) { v = m; lo = m + 1; } else hi = m - 1; } return v; };
        const posC = (c) => { const k = segOf(c), u = L.yOf(G[k].i), w = Math.max(1, cEnd(k) - u); return P[k] + Math.min(1, Math.max(0, (c - u) / w)) * (P[k + 1] - P[k]); };
        const pick = (y) => {   // 줄에서 누른 자리 → {k: 글자, c: 목록 안 자리, s: 글자 첫 작품인지}
            let k = 0; while (k + 1 < G.length && y >= P[k + 1] - Math.min(6, (P[k + 2 < P.length ? k + 2 : k + 1] - P[k]) / 4)) k++;
            const h = P[k + 1] - P[k], d = y - P[k], u = L.yOf(G[k].i);
            if (h <= 24 || d <= 9) return { k, c: u, s: true };   // 글자 옆이거나 자리가 좁은 글자 — 첫 작품
            return { k, c: u + Math.min(1, (d - 9) / Math.max(1, h - 9 - (k + 1 < G.length ? 6 : 0))) * (cEnd(k) - u - 1), s: false };
        };
        const cur = () => L.idx(toC(window.scrollY) + 6);
        let pin = null;   // 방금 간 곳 {y: 스크롤, k, p: 줄 자리} — 맨 끝처럼 그 글자를 맨 위로 못 올려도 누른 글자에 불
        const mon = (() => { try { const f = new Intl.DateTimeFormat(document.documentElement.lang || undefined, { month: 'short' }); return (m) => f.format(new Date(2020, m - 1, 15)); } catch (e) { return (m) => String(m); } })();
        let raf = 0, lastH = 0;
        const topGap = () => { const g = Math.max(0, Math.round(o.host.getBoundingClientRect().top - o.line())), v = g + 'px'; if (rail.style.getPropertyValue('--mx-railt') !== v) rail.style.setProperty('--mx-railt', v); };   // 음악처럼 제목이 같이 올라가는 화면 — 맨 위에서는 그만큼 짧게(아래쪽이 탭 뒤에 가렸음, 재현)
        const layout = () => {
            if (!rail.isConnected) return;
            topGap();
            rail.style.setProperty('--mx-railp', Math.max(0, Math.ceil(document.documentElement.scrollHeight - window.scrollY - o.host.getBoundingClientRect().bottom)) + 'px');   // 목록 아래 여백만큼 짧게 — 맨 끝에서 줄이 위로 밀려 제목 칸 밑에 들어가 못 끌었음(재현)
            lastH = rail.clientHeight;
            const a = Math.max(0, y1()), b = y2(), H = lastH - PAD * 2, m = G.length, each = H / m, base = each >= 8.6 ? Math.min(14, each) : each / 2;
            rail.classList.toggle('mx-off', b <= a);
            P = [PAD]; G.forEach((g, k) => { P.push(P[k] + base + (H - base * m) * g.n / gn); });
            const fs = each >= 8.6 ? Math.min(12, Math.max(8.5, base - .5)) : 11, gapY = each >= 8.6 ? 0 : 12;
            rail.style.fontSize = fs + 'px';
            let py = '';
            const its = G.map((g, k) => {
                const yr = o.sort === 'added' ? g.k.slice(0, 4) : '', first = yr !== py; py = yr;
                return { i: g.i, y: P[k], yr: first && !!yr, t: o.sort === 'added' ? (first || g.k.length < 7 ? yr : mon(Number(g.k.slice(5)))) : g.k, w: (first && yr ? 1e9 : 0) + g.n };
            });
            const put = [];   // 글자가 줄 길이보다 많을 때만(추가순 여러 해 등) 연도 → 작품이 많은 것부터 글자, 나머지는 점
            its.slice().sort((p, q) => q.w - p.w).forEach((x) => { if (put.every((p) => Math.abs(p.y - x.y) >= gapY)) { x.on = true; put.push(x); } });
            let dy = -9;
            mk.innerHTML = its.map((x) => { if (x.on) return '<span data-i="' + x.i + '"' + (x.yr ? ' class="yr"' : '') + ' style="top:' + x.y.toFixed(1) + 'px">' + esc(x.t) + '</span>'; if (x.y - dy < 3) return ''; dy = x.y; return '<s style="top:' + x.y.toFixed(1) + 'px"></s>'; }).join('');
            mark();
        };
        const mark = () => {
            if (pin && Math.abs(window.scrollY - pin.y) > 2) pin = null;
            const c = pin ? pin.i : cur(), ce = pin ? pin.i : L.rowEnd(c); let on = null;   // 불은 그 줄 마지막 칸 기준 — 누른 연도가 줄 가운데서 시작하면 앞 연도에 불이 들어왔음(재현)
            bar.style.top = (pin ? pin.p : posC(toC(window.scrollY))).toFixed(1) + 'px';
            mk.querySelectorAll('span').forEach((s) => { s.classList.remove('on'); if (Number(s.dataset.i) <= ce) on = s; });
            if (on) on.classList.add('on');
            rail.setAttribute('aria-valuenow', String(c + 1)); rail.setAttribute('aria-valuetext', String(o.title(c) || ''));
        };
        const onScroll = () => { if (!raf) raf = requestAnimationFrame(() => { raf = 0; if (!o.alive() || !rail.isConnected) { window.removeEventListener('scroll', onScroll); window.removeEventListener('resize', onScroll); return; } topGap(); if (rail.clientHeight !== lastH) layout(); else mark(); }); };
        const put = (q, p) => {   // 고른 자리로 — 글자 첫 작품은 붙은 위쪽 바로 아래에
            window.scrollTo(0, Math.max(0, Math.round(q.s ? y1() + q.c : toY(q.c)))); topGap();
            pin = { y: window.scrollY, i: q.s ? G[q.k].i : L.idx(q.c), p };
        };
        const goTo = (i) => { const k = Math.max(0, G.findIndex((g) => g.i === i)); put({ k, c: L.yOf(i), s: true }, P[k]); L.update(); if (rail.clientHeight !== lastH) { layout(); pin.p = P[k]; } mark(); };
        const flash = (k) => { L.flash(G[k].i); };
        let drag = false, moved = false, sy = 0, rest = 0, q0 = null;
        const move = (e, first) => {
            const at = () => { const r = rail.getBoundingClientRect(); return Math.min(P[G.length], Math.max(PAD, e.clientY - r.top)); };
            let y = at(), q = pick(y); put(q, y);
            if (rail.clientHeight !== lastH) { layout(); if (!first) { y = at(); q = pick(y); put(q, y); } else pin.p = P[q.k]; }   // 옮기면서 줄 길이가 바뀌면(음악 맨 위) 한 번 더 — 처음 누른 것은 누른 글자 그대로
            q0 = q; L.setHold(true); L.update(); mark();
            clearTimeout(rest); rest = setTimeout(() => { if (rail.isConnected) { L.setHold(false); L.update(); } }, 180);   // 끌다 멈추면 그 자리 그림도
            const i = pin.i, t = String(o.title(i) || '');
            bub.children[0].textContent = o.sort === 'name' && num ? t.trim().slice(0, 5) : G[q.k].k;
            bub.children[1].textContent = t;
            bub.children[2].textContent = (i + 1).toLocaleString() + ' / ' + o.n.toLocaleString();
            bub.hidden = false;
            const r = rail.getBoundingClientRect(); bub.style.top = Math.min(r.height - 46, Math.max(46, e.clientY - r.top)) + 'px';
        };
        rail.addEventListener('pointerdown', (e) => { if (e.button) return; e.preventDefault(); try { rail.setPointerCapture(e.pointerId); } catch (x) {} drag = true; S.railDrag = rail; moved = false; sy = e.clientY; rail.classList.add('drag'); move(e, true); });
        rail.addEventListener('pointermove', (e) => { if (!drag) return; if (Math.abs(e.clientY - sy) > 4) moved = true; if (moved) move(e); });
        const end = (e) => {
            if (!drag) return;
            drag = false; S.railDrag = null; clearTimeout(rest); rail.classList.remove('drag'); bub.hidden = true; L.setHold(false);
            L.update(); mark();
            if (q0 && q0.s) flash(q0.k);   // 그 글자 첫 작품을 잠깐 테두리로 — 한 줄에 앞 글자 작품과 섞여 있어도 알아보게
        };
        rail.addEventListener('pointerup', end); rail.addEventListener('pointercancel', end);
        rail.addEventListener('keydown', (e) => {
            const d = { ArrowDown: 1, ArrowRight: 1, ArrowUp: -1, ArrowLeft: -1 }[e.key];
            if (d) { const c = pin ? pin.i : cur(); let s = 0; G.forEach((g, x) => { if (g.i <= c) s = x; }); goTo(G[Math.min(G.length - 1, Math.max(0, s + d))].i); }
            else if (e.key === 'Home') goTo(0);
            else if (e.key === 'End') { window.scrollTo(0, y2()); pin = null; L.update(); mark(); }
            else return;
            e.preventDefault(); e.stopPropagation();
        });
        window.addEventListener('scroll', onScroll, { passive: true }); window.addEventListener('resize', onScroll);
        layout();
        L.mark = mark;
        return { layout };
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
        const canSel = S.isAdmin && SEC === 'video' && ['movie', 'tv', 'home'].includes(lib.type);   // ★ (2026-12-11 07:51, 515차 펜닐 요청 '잘못 연결이 많아 건건이 정보 고치기에서 인터넷 정보 안 씀을 해야 함 — 체크·선택해서 목록에서 일괄로 처리')
        //   ★ (2026-12-11 08:20, 516차 재점검 재현) 고르는 중 '받는 중'(netFill)·다시 읽기(bgRefresh)가 같은 라이브러리를 다시 그리면 고른 것을 이어받음 — 515차엔 고른 것이 사라지고 동그라미만 남아 누르면 상세로 들어갔음.
        //   바로 앞 화면이 이 라이브러리일 때만(다른 화면을 거쳐 오면 새로)
        const selKeep = S.selKeep; S.selKeep = null;
        const st = { sel: (canSel && selKeep && selKeep.lib === String(id) && selKeep.seq === seq - 1) ? new Set(selKeep.keys) : null, arm: '', busy: false, view: (['list', 'folder'].includes(pref.view) || (pref.view === 'people' && SEC === 'video' && ['movie', 'tv', 'home'].includes(lib.type))) ? pref.view : 'poster', sort: ['name', 'added', 'year', 'size'].includes(pref.sort) ? pref.sort : (lib.type === 'home' ? 'added' : 'name'), q: '', shown: 0, fdir: '' };   // ★ (2026-12-07 17:57, 430차 펜닐 요청) 폴더 보기
        const unit = lib.type === 'tv' ? 'mx_items_tv' : 'mx_items';
        const isVid = SEC === 'video' && ['movie', 'tv', 'home'].includes(lib.type);   // ★ (2026-12-16 15:35, 628차 펜닐 요청 '검색을 라이브러리 전체 통합으로 · 배우도 검색 · 포스터를 작품별처럼 배우별로도') 영상 라이브러리만 — 찾기 칸은 모든 영상 라이브러리에서 작품·배우, 보기에 [배우]
        const vbtn = (v, ic, k) => '<button type="button" data-view="' + v + '" title="' + esc(T(k)) + '" aria-label="' + esc(T(k)) + '" aria-pressed="' + (st.view === v) + '">' + ico(ic) + '<span>' + esc(T(k)) + '</span></button>';   // ★ (2026-12-16 17:22, 630차) 보기 단추(폰 세로는 아이콘만 — 이름은 title·aria-label)
        main.innerHTML = '<div class="mx-libhead" id="mx-libhead"><div class="mx-top"><h1>' + esc(lib.name) + '</h1><span class="mx-sub" id="mx-count"></span>'   // ★ (2026-12-13 11:44, 575차 펜닐 요청 '목록에 스크롤해도 상단 고정') 제목·도구·선택 줄을 한 덩어리로 위에 붙임
            + '<span class="mx-netst" id="mx-netst" data-lib="' + esc(String(id)) + '" hidden></span></div>'   // ★ (2026-12-09 01:07, 494차 펜닐 요청 'TMDB·MetaTube 정보가 자동으로 갱신되고 있는지 어디에 표시') 개수 옆 — 'TMDB 정보 받는 중 · 남은 N편' / 'TMDB 정보 최신'
            + (d.truncated ? '<div class="mx-note">' + esc(T('mx_truncated')) + '</div>' : '')
            + (d.scanning ? '<div class="mx-note">' + esc(T('mx_walking_note')) + ' <span data-scan-n="' + esc(String(id)) + '"></span></div>' : '')   // ★ (2026-12-07 17:57, 430차 펜닐 요청) 처음 읽는 중(큰 라이브러리) · ★ (2026-12-07 22:41, 433차 펜닐 제보) 확인한 파일 수
            + '<div class="mx-tools mx-vtools">'   // ★ (2026-12-16 17:22, 630차 펜닐 요청 '포스터/목록/폴더/배우 순서를 이상하지 않게 · PC·모바일(가로·세로)·해상도와 상관없이 정렬 등 보기 불편하지 않게') 찾기 칸 → [보기 단추·선택 … 정렬] 한 덩어리(.mx-vbar — 좁으면 덩어리째 다음 줄, 정렬은 늘 오른쪽 끝)
            + '<label class="mx-search">' + ico('search') + '<span class="mx-sr">' + esc(T(isVid ? 'mx_find_all' : 'mx_filter')) + '</span><input type="text" id="mx-q" placeholder="' + esc(T(isVid ? 'mx_find_all' : 'mx_filter')) + '" autocomplete="off"></label>'
            + '<div class="mx-vbar">'
            + '<span class="mx-seg" role="group">' + vbtn('poster', 'grid', 'mx_view_poster') + (isVid ? vbtn('people', 'people', 'mx_view_people') : '')   // ★ (2026-12-16 17:22, 630차) 순서: 그림으로 보기(포스터·배우) → 글로 보기(목록·폴더)
            + vbtn('list', 'list', 'mx_view_list') + vbtn('folder', 'folder', 'mx_view_folder') + '</span>'   // ★ (2026-12-07 17:57, 430차 펜닐 요청)
            + (canSel ? '<button type="button" class="mx-btn" data-sel="1" aria-pressed="' + !!st.sel + '"' + (st.view === 'list' ? '' : ' hidden') /* ★ (2026-12-13 11:13, 573차 펜닐 요청 '선택은 포스터 상태에서 안 나오고 목록일 때만') */ + '>' + esc(T('mx_sel')) + '</button>' : '')   // ★ (2026-12-11 07:51, 515차 펜닐 요청 '잘못 연결이 많아 건건이 정보 고치기에서 인터넷 정보 안 씀을 해야 함 — 체크·선택해서 목록에서 일괄로 처리') 관리자 — 골라서 한 번에
            + (canSel && lib.type !== 'tv' ? '<button type="button" class="mx-btn mx-ghbtn" data-grphelp="1" aria-expanded="false" title="' + esc(T('mx_gh_title')) + '" aria-label="' + esc(T('mx_gh_title')) + '">?</button>' : '')   // ★ (2026-12-20 01:44, 689차 펜닐 요청 '묶는 방법·해제·묶인 것끼리 묶는 방법 설명(어디서 되는지) · 목록에서 어디부터 어디까지 한 묶음인지 알기 쉽게 · 더 쉽고 간단하게' · 펜닐 결정: 목록 묶음 경계 표시 + 묶음 통째로 고르기 + 어디서 하는지 안내)
            + '<span class="mx-gap"></span>'
            + '<select class="mx-select" id="mx-sort" aria-label="' + esc(T('mx_sort_name')) + '">'
            + ['name', 'added', 'year', 'size'].map((k) => '<option value="' + k + '"' + (st.sort === k ? ' selected' : '') + '>' + esc(T('mx_sort_' + k)) + '</option>').join('') + '</select>'
            + '</div>'
            + '</div>' + (canSel ? '<div class="mx-selbar" id="mx-selbar" hidden></div>' : '')
            + (canSel && lib.type !== 'tv' ? '<div id="mx-grphelp" hidden>' + grpHelpHtml() + '</div>' : '')   // ★ (2026-12-20 01:44, 689차 펜닐 요청 '묶는 방법·해제·묶인 것끼리 묶는 방법 설명(어디서 되는지)')
            + '</div><div class="mx-libbody" id="mx-libbody"></div>';   // ★ (2026-12-13 11:44, 575차 펜닐 요청 '목록에 스크롤해도 상단 고정') 덩어리 닫기
        const body = $('#mx-libbody');
        if (S.lhRO) S.lhRO.disconnect(); S.lhRO = null; { const lh = $('#mx-libhead'); if (lh && window.ResizeObserver) { S.lhRO = new ResizeObserver(() => main.style.setProperty('--mx-lhh', lh.offsetHeight + 'px')); S.lhRO.observe(lh); } }   // ★ (2026-12-13 11:44, 575차 펜닐 요청 '목록에 스크롤해도 상단 고정') 붙은 위쪽 높이 → A–Z·표 머리 줄 위치
        const PAGE = 120;
        let list = [];
        const filtered = () => {
            const q = st.q.trim().toLowerCase();
            let a = d.items;
            if (q) a = a.filter((it) => (String(it.title || '') + ' ' + (it.file_title || '') /* ★ (2026-12-08 01:01, 454차) TMDB 제목으로 바뀌어도 파일 이름 제목으로 찾기 */ + ' ' + (it.year || '') + ' ' + (it.genres || []).join(' ') + ' ' + baseName(it.path || '')).toLowerCase().includes(q));
            return sortItems(a, st.sort);
        };
        const rowHtml = (it, L, sid) => {   // ★ (2026-12-19 13:20, 678차 펜닐 제보·화면 '라이브러리 검색할 때 포스터 형태밖에 안 되네') L·sid: 통합 찾기 결과(다른 라이브러리 작품)도 — 안 주면 지금 라이브러리
            L = L || lib; if (sid === undefined) sid = d.storage_id;
            // ★ (2026-12-09 01:18, 496차 펜닐 제보 '포스터·폴더는 갱신된 걸로 되었는데 목록은 갱신 이전 것') 목록 보기 그림도 포스터 보기(posterHtml)와 같은 순서 —
            //   내 포스터 → TMDB 포스터 → MetaTube 포스터 → 정한 장면 → 자동 장면. 종전엔 내 포스터 아니면 늘 자동 장면(재현: JAV ABP-200 포스터 보기는 MetaTube 포스터, 목록 보기는 자동 장면)
            const frame = it.cframe || (!it.is_series && it.path ? thumbUrl(sid, it.path, 200) : '');
            const img = it.poster ? thumbUrl(sid, it.poster, 200) : (tmdbImg(it.tposter, 'w154') || it.mposter || faImg(it.fposter, true) || frame);   // ★ (2026-12-16 17:50, 631차 펜닐 요청 '연동 추가 — 메인·보조 정하고(유료 제외)') Fanart.tv(보조)
            const alt = img && img !== frame ? frame : '';   // 포스터가 안 열리면 장면으로 한 번 더(포스터 보기와 같음)
            // ★ (2026-12-21 13:32, 716차 펜닐 요청 '미디어 목록에서 썸네일이 작으니 마우스 hover·터치 시 크게 — 선택 모드에서도 썸네일 누르면 크게') 크게 볼 그림 —
            //   목록 그림과 같은 순서(내 포스터 → TMDB → MetaTube → Fanart → 장면)로 포스터 보기 카드와 같은 주소·크기(캐시 함께 씀). 띄우기는 tbShow
            const big = it.poster ? thumbUrl(sid, it.poster, (window.devicePixelRatio || 1) > 1.5 ? 640 : 400) + '&bg=1' : (tmdbImg(it.tposter, 'w342') || it.mposter || faImg(it.fposter, true) || it.cframe || (!it.is_series && it.path ? thumbUrl(sid, it.path, listThumbSz()) + '&bg=1' : ''));
            const genre = (it.genres || []).join(', ');
            const res = it.is_series ? T('mx_episodes', { n: it.episodes || 0 }) : (it.res || '');
            const sub = it.is_series ? T('mx_seasons', { n: it.seasons || 1 }) : (it.runtime ? T('mx_minutes', { n: it.runtime }) : baseName(it.path));
            return '<div class="mx-tr" role="row">'
                + '<span class="mx-tthumb" role="cell">' + (img ? '<img data-mx="1" loading="lazy" alt="" src="' + esc(img) + '"' + (alt ? ' data-alt="' + esc(alt) + '"' : '') + (big ? ' data-big="' + esc(big) + '"' : '') /* 716차 */ + '>' : '') + '</span>'
                + '<a class="mx-tt" role="cell" href="#/item/' + L.id + '/' + encodeURIComponent(it.key) + '"><b>' + esc(it.title) + '</b><span>' + (canSel && L === lib ? stateChips(it) : (canSel && it._gn > 1 ? '<i class="mx-chip grp">' + esc(T(/^m\|/.test(grpKey(it)) ? 'mx_st_mgrp' : 'mx_st_grp', { n: it._gn })) + '</i>' : '')) /* 733차: 찾기 결과에도 묶음 표시(_gn — 서버 media_find) */ /* ★ (2026-12-13 11:13, 573차) 관리자: 인터넷 정보·묶음 상태 */ + esc(sub) + '</span></a>'
                + '<span class="mx-tc mx-c-year" role="cell">' + esc(it.year || '') + '</span>'
                + '<span class="mx-tc mx-c-genre" role="cell">' + esc(genre) + '</span>'
                + '<span class="mx-tc mx-c-res" role="cell">' + (res ? '<span class="mx-res">' + esc(res) + '</span>' : '') + '</span>'
                + '<span class="mx-tc mx-c-size" role="cell">' + esc(fmtSize(it.size)) + '</span>'
                + '<span class="mx-tc mx-c-added" role="cell">' + esc(fmtDate(addedOf(it))) + '</span>'
                /* ★ (2026-12-19 13:44, 680차 펜닐 요청 '목록을 보면 재생 버튼은 필요 없고 제거') 줄 끝 재생 칸 뺌(줄을 누르면 상세 — 재생은 상세의 [재생]) · 종전: (it.is_series ? 빈 칸 : '<a class="mx-tplay" … playHref(…)>') */
                + '</div>';
        };
        // ★ (2026-12-13 11:13, 573차 펜닐 요청 '목록에서 인터넷 정보를 쓰는 상태인지 안 쓰는 상태인지, 묶인 상태인지 아닌지 나오게') 목록 보기 줄의 작은 표시 —
        //   인터넷 정보: 라이브러리가 안 씀 · 이 작품 안 씀(정보 고치기·일괄) · 직접 고름 · 연결됨 · 연결 안 됨(못 찾음·아직) / 묶음(영화·홈 비디오): 묶음 N편 · 직접 묶음 N편 · 묶음에서 뺌
        const libNet = (lib.net || 'tmdb') !== 'off' || !!lib.an;
        let gcnt = null;
        const gCount = () => { if (gcnt) return gcnt; gcnt = new Map(); if (lib.type !== 'tv') for (const x of d.items) { const k = grpKey(x); if (k) gcnt.set(k, (gcnt.get(k) || 0) + 1); } return gcnt; };
        const stateChips = (it) => {
            const c = [];
            if (!libNet) c.push(['off', T('mx_st_lib_off')]);
            else if (it.enoff) c.push(['off', T('mx_st_off')]);
            else if (it.epin) c.push(['on', T('mx_st_pin')]);
            else if (it.file_title !== undefined) c.push(['on', T('mx_st_on')]);
            else c.push(['none', T('mx_st_none')]);
            if (lib.type !== 'tv') {
                if (it.grp === '-') c.push(['none', T('mx_st_ungrp')]);
                else { const k = grpKey(it), n = k ? (gCount().get(k) || 0) : 0; if (n > 1) c.push(['grp', T(/^m\|/.test(k) ? 'mx_st_mgrp' : 'mx_st_grp', { n })]); }
            }
            return c.map((x) => '<i class="mx-chip ' + x[0] + '">' + esc(x[1]) + '</i>').join('');
        };
        const headHtml = (L, noSort) => {   // ★ (2026-12-19 13:20, 678차 펜닐 제보·화면 '라이브러리 검색할 때 포스터 형태밖에 안 되네') noSort: 통합 찾기 결과(서버 순서)는 정렬 단추 없이
            L = L || lib;
            const b = (k, label, cls) => '<span class="' + (cls || '') + '" role="columnheader">' + (k && !noSort ? '<button type="button" data-sort="' + k + '" class="' + (st.sort === k ? 'on' : '') + '">' + esc(label) + '</button>' : esc(label)) + '</span>';
            return '<div class="mx-tr head" role="row"><span role="columnheader"></span>' + b('name', T('mx_col_title')) + b('year', T('mx_col_year'), 'mx-c-year') + b('', T('mx_col_genre'), 'mx-c-genre')
                + b('', L.type === 'tv' ? T('mx_col_eps') : T('mx_col_res'), 'mx-c-res') + b('size', T('mx_col_size'), 'mx-c-size') + b('added', T('mx_col_added'), 'mx-c-added') + '</div>';   // 680차: 재생 칸 머리도 뺌
        };
        // ★ (2026-12-23 13:03, 729차) 한 칸 그리기를 appendMore 밖으로(liveList 와 함께 씀) — 내용은 종전 그대로
            const lgRow = (it) => {   // ★ (2026-12-20 01:44, 689차 펜닐 요청 '묶는 방법·해제·묶인 것끼리 묶는 방법 설명(어디서 되는지) · 목록에서 어디부터 어디까지 한 묶음인지 알기 쉽게 · 더 쉽고 간단하게' · 펜닐 결정: 목록 묶음 경계 표시 + 묶음 통째로 고르기 + 어디서 하는지 안내) 묶음 머리 줄 + 띠
                const m = st.lgm && st.lgm.get(it.key);
                if (!m) return rowHtml(it);
                return (m.head ? '<div class="mx-tr mx-grph' + (m.alt ? ' mx-galt' : '') + '" role="row" data-gh="' + esc(m.gk) + '"><span class="mx-ghic" role="cell" aria-hidden="true"></span><a class="mx-ghtt" role="cell" href="#/item/' + lib.id + '/' + encodeURIComponent(m.first) + '"><b>' + esc(m.title) + '</b><i>' + esc(T('mx_lg_n', { n: m.n })) + '</i><small class="mx-ghsel">' + esc(T('mx_lg_pick')) + '</small></a></div>' : '')
                    + rowHtml(it).replace('<div class="mx-tr" role="row">', '<div class="mx-tr mx-ingrp' + (m.alt ? ' mx-galt' : '') /* 691차 */ + (m.end ? ' mx-grpend' : '') + '" role="row">');
            };
        const cellHtml = (i) => st.pmode ? personHtml(list[i]) : (st.view === 'list' ? lgRow(list[i]) /* 종전: rowHtml(list[i]) */ : (list[i].is_grp ? grpCardHtml(lib, d.storage_id, list[i]) : cardHtml(lib, d.storage_id, list[i])));   // ★ (2026-12-16 15:35, 628차) 배우별 보기 카드   // ★ (2026-12-12 21:51, 559차) 묶은 시리즈 카드
        const appendMore = (upTo) => {
            const target = Math.min(list.length, Math.max(upTo || 0, st.shown + PAGE));
            const box = $(st.view === 'list' ? '#mx-table' : '#mx-grid');
            if (!box) return;
            let h = '';
            for (let i = st.shown; i < target; i++) h += cellHtml(i);
            box.insertAdjacentHTML('beforeend', h);
            st.shown = target;
            if (st.sel) paintSel();   // ★ (2026-12-11 07:51, 515차 펜닐 요청 '잘못 연결이 많아 건건이 정보 고치기에서 인터넷 정보 안 씀을 해야 함 — 체크·선택해서 목록에서 일괄로 처리') 더 그린 것에도 고른 표시
            const more = $('#mx-more');
            if (more) more.hidden = st.shown >= list.length;
        };
        // ★ (2026-12-16 15:35, 628차 펜닐 요청 '검색을 라이브러리 전체 통합으로 · 배우도 검색 · 포스터를 작품별처럼 배우별로도')
        //   ① 찾기 칸(영상 라이브러리): 글을 넣으면 모든 영상 라이브러리(볼 수 있는 것)에서 작품·배우를 찾아 [배우] 줄 → 이 라이브러리 → 다른 라이브러리 차례로(서버 media_find).
        //      관리자 [선택] 중에는 종전처럼 이 라이브러리 안에서만 거름(고른 작품 일괄 처리가 이 라이브러리 것이라). 같은 글로 돌아오면 받아 둔 결과로 바로(보던 자리 그대로)
        //   ② [배우] 보기: 이 라이브러리 배우를 사진 카드로(작품 많은 순 · 누르면 배우 화면) — 서버 media_people, 1분 동안 받아 둔 것 씀
        const personHtml = (p) => { const im = relImg(p.img, 'w185'); return '<a class="mx-person mx-pcard" href="' + esc(relHref(lib.id, 'a', p.name)) + '"><span class="mx-face" data-i="' + esc(String(p.name || '').slice(0, 1)) + '" style="background:hsl(' + hue(p.name) + ' 25% 28%)">' + (im ? '<img loading="lazy" decoding="async" alt="" onerror="this.parentNode.textContent=this.parentNode.dataset.i" src="' + esc(im) + '">' : esc(String(p.name || '').slice(0, 1))) + '</span><b>' + esc(p.name) + '</b><span>' + esc(T(lib.type === 'tv' ? 'mx_items_tv' : 'mx_items', { n: Number(p.n || 0).toLocaleString() })) + '</span></a>'; };
        let fseq = 0;
        // ★ (2026-12-25 13:24, 733차 펜닐 제보 '라이브러리 목록에서는 묶인 게 표시되는데 검색하면 표시가 안 됨')
        //   종전: 찾기 결과 목록은 its.map(rowHtml) — 머리 줄·띠가 없고 회차도 뒤섞임(포스터 보기는 묶임). 이제 라이브러리 목록(lgRow)과 같은 모양: 같은 묶음을 처음 나온 자리에 회차 순서로 모으고 머리 줄·띠
        const findRows = (L, sid, gs) => {
            let gi = 0;
            return gs.map((g) => {
                if (g.length < 2) return rowHtml(g[0], L, sid);
                const eps = g.slice().sort(epCmp), f = eps[0], alt = ++gi % 2 === 0 ? ' mx-galt' : '';
                return '<div class="mx-tr mx-grph' + alt + '" role="row"><span class="mx-ghic" role="cell" aria-hidden="true"></span><a class="mx-ghtt" role="cell" href="#/item/' + L.id + '/' + encodeURIComponent(f.key) + '"><b>' + esc(f.file_title !== undefined ? f.title : (f.es || f.title)) + '</b><i>' + esc(T('mx_lg_n', { n: Math.max(eps.length, Number(f._gn) || 0) })) + '</i></a></div>'
                    + eps.map((x, i) => rowHtml(x, L, sid).replace('<div class="mx-tr" role="row">', '<div class="mx-tr mx-ingrp' + alt + (i === eps.length - 1 ? ' mx-grpend' : '') + '" role="row">')).join('');
            }).join('');
        };
        const findHtml = (r) => {
            let h = '';
            if ((r.people || []).length) h += '<section class="mx-fsec"><div class="mx-relhead"><div class="mx-reltt"><h2 class="mx-h2">' + esc(T('mx_find_people', { n: Number(r.people_n || 0).toLocaleString() })) + '</h2></div></div><div class="mx-strip mx-cast">' + r.people.map((p) => personHtml(p)).join('') + '</div></section>';
            (r.libs || []).forEach((l) => {
                const its = (r.items || []).filter((x) => String(x._lib) === String(l.id));
                if (!its.length) return;
                const L = { id: l.id, type: l.type }, gs = relGroups(L, its);
                const asList = st.view === 'list';   // ★ (2026-12-19 13:20, 678차 펜닐 제보·화면 '라이브러리 검색할 때 포스터 형태밖에 안 되네') 목록 보기면 라이브러리마다 목록 표(한 줄씩 — 목록 보기와 같게 묶지 않음) · 폴더 보기는 여러 라이브러리라 포스터 그대로
                h += '<section class="mx-fsec"><div class="mx-relhead"><div class="mx-reltt"><h2 class="mx-h2">' + esc((String(l.id) === String(lib.id) ? T('mx_find_here') + ' · ' : '') + l.name) + '</h2><span class="mx-relnote">' + esc(T(l.type === 'tv' ? 'mx_items_tv' : 'mx_items', { n: (asList ? its.length : gs.length).toLocaleString() })) + '</span></div>'
                    /* ★ (2026-12-19 13:32, 679차 펜닐 요청 '라이브러리 열기 제거') 다른 라이브러리 묶음 오른쪽 '라이브러리 열기' 지름길 뺌 — 종전: (String(l.id) === String(lib.id) ? '' : '<a href="#/lib/…">mx_find_open</a>') */
                    + '</div>'
                    + (asList ? '<div class="mx-table" role="table">' + headHtml(L, true) + findRows(L, l.storage_id, gs) /* 733차 — 종전: its.map((x) => rowHtml(x, L, l.storage_id)).join('') */ + '</div></section>'
                        : '<div class="mx-grid' + (l.type === 'home' ? ' wide' : '') + '">' + relCardsHtml(L, l.storage_id, its, Infinity, null, gs) + '</div></section>');
            });
            if ((r.items || []).length < Number(r.n || 0)) h += '<div class="mx-note">' + esc(T('mx_find_more', { n: (r.items || []).length.toLocaleString() })) + '</div>';
            return h ? '<div class="mx-find">' + h + '</div>' : '<div class="mx-msg" style="flex:1">' + esc(T('mx_no_result')) + '</div>';
        };
        const findRender = () => {
            const q = st.q.trim(), my = ++fseq;
            st.pmode = false; list = [];
            $('#mx-sort').classList.add('mx-off');
            const mo = $('#mx-more'); if (mo) mo.hidden = true;
            const show = (r) => {
                if (!r || !r.success) { body.innerHTML = '<div class="mx-msg" style="flex:1">' + esc((r && r.error) || T('mx_load_fail')) + '</div>'; return; }
                $('#mx-count').textContent = T('mx_find_count', { n: Number(r.n || 0).toLocaleString(), p: Number(r.people_n || 0).toLocaleString() });
                body.innerHTML = findHtml(r);
            };
            const fc = S.findCache;
            if (fc && fc.lib === String(id) && fc.q === q && Date.now() - fc.at < 60000) { show(fc.r); return; }
            body.innerHTML = '<div class="mx-loading"><div class="mx-spin"></div></div>';
            api('media_find', { lib: id, q }).then((r) => {
                if (my !== fseq || seq !== S.renderSeq || st.q.trim() !== q) return;
                if (r && r.success) S.findCache = { lib: String(id), q, r, at: Date.now() };
                show(r);
            });
        };
        const peopleRender = (keepShown) => {
            const my = ++fseq;
            $('#mx-sort').classList.add('mx-off');
            const go = (r) => {
                if (!r || !r.success) { body.innerHTML = '<div class="mx-msg" style="flex:1">' + esc((r && r.error) || T('mx_load_fail')) + '</div>'; return; }
                st.pmode = true; list = r.people || [];
                const want = keepShown ? st.shown : 0;
                st.shown = 0;
                $('#mx-count').textContent = T('mx_people_n', { n: Number(r.total || 0).toLocaleString() });
                if (!list.length) { body.innerHTML = '<div class="mx-msg" style="flex:1">' + esc(T('mx_people_none')) + '</div>'; const mo = $('#mx-more'); if (mo) mo.hidden = true; return; }
                body.innerHTML = '<div class="mx-grid mx-pgrid" id="mx-grid"></div>';
                if (!$('#mx-more-wrap')) main.insertAdjacentHTML('beforeend', '<div class="mx-more-wrap" id="mx-more-wrap"><button type="button" class="mx-btn" id="mx-more">' + esc(T('mx_more')) + '</button></div>');
                appendMore(want);
                autoMore(appendMore);
            };
            const pc = (S.peopleCache || {})[id];
            if (pc && Date.now() - pc.at < 60000) { go(pc.r); return; }
            body.innerHTML = '<div class="mx-loading"><div class="mx-spin"></div></div>';
            api('media_people', { lib: id }).then((r) => {
                if (my !== fseq || seq !== S.renderSeq || st.view !== 'people' || (isVid && !st.sel && st.q.trim())) return;
                if (r && r.success) { S.peopleCache = S.peopleCache || {}; S.peopleCache[id] = { r, at: Date.now() }; }
                go(r);
            });
        };
        const render0 = (keepShown) => {
            if (st.live) { st.live.stop(); st.live = null; }   // 729차
            if (isVid && !st.sel && st.q.trim()) { findRender(); return; }   // ★ (2026-12-16 15:35, 628차) ① 통합 찾기
            if (isVid && st.view === 'people') { peopleRender(keepShown); return; }   // ★ (2026-12-16 15:35, 628차) ② 배우별 보기
            ++fseq; st.pmode = false; $('#mx-sort').classList.remove('mx-off');   /* ★ (2026-12-16 17:22, 630차) 숨겨도 자리는 그대로(단추가 옮겨 다니지 않게) */   // ★ (2026-12-16 15:35, 628차) 받는 중이던 찾기·배우 결과가 늦게 와도 덮지 않게 · 정렬은 작품 보기에서만
            list = filtered();
            // ★ (2026-12-12 21:51, 559차 펜닐 요청 '드라마·애니·시리즈물 포스터 보기 개선' · 펜닐 결정: 시리즈 하나로 묶기) 포스터 보기만(목록·폴더 보기·고르는 중은 종전처럼 한 줄씩) — 누르면 첫 회차 상세(561차)
            if (st.view === 'poster' && !st.sel) list = groupItems(list);
            // ★ (2026-12-20 01:44, 689차 펜닐 요청 '묶는 방법·해제·묶인 것끼리 묶는 방법 설명(어디서 되는지) · 목록에서 어디부터 어디까지 한 묶음인지 알기 쉽게 · 더 쉽고 간단하게' · 펜닐 결정: 목록 묶음 경계 표시 + 묶음 통째로 고르기 + 어디서 하는지 안내)
            //   목록 보기: 같은 묶음 줄을 처음 나온 자리에 회차 순서로 붙여 모음(정렬이 달라도 흩어지지 않게) + 첫 줄 위에 묶음 머리 줄·줄마다 왼쪽 초록 띠(그리는 곳 appendMore)
            st.lgm = null; st.lgg = null;
            if (st.view === 'list' && lib.type !== 'tv') {
                const by = new Map(), lgg = new Map();
                list.forEach((it) => { const k = grpKey(it); if (k) { if (!by.has(k)) by.set(k, []); by.get(k).push(it); } });
                const out = [], done = new Set(), lgm = new Map();
                list.forEach((it) => {
                    const k = grpKey(it), g = k ? by.get(k) : null;
                    if (!g || g.length < 2) { out.push(it); return; }
                    if (done.has(k)) return;
                    done.add(k);
                    const eps = g.slice().sort(epCmp), f = eps[0], alt = done.size % 2 === 0;   // ★ (2026-12-20 02:04, 691차 펜닐 제보·화면 '[?] 안내 내용이 왼쪽에 붙음 — 정렬 맞춰 줘 / 목록에서 이웃한 묶음이 같은 초록이라 같은 묶음처럼 보일 수 있음 — 구분감') 묶음마다 초록·주황 번갈아
                    // ★ (2026-12-20 02:16, 692차 재점검 재현 — 5만 편 목록에서 머리 줄 고름 표시 계산이 누를 때마다 120줄에 109ms, 회차마다 열쇠 목록을 따로 만듦)
                    //   → 묶음 정보(열쇠 목록 포함)는 묶음마다 한 번만 만들어 회차가 함께 씀 · 머리 줄 찾기는 묶음 열쇠로 바로(st.lgg). 종전: 회차마다 keys: eps.map(...) 새로
                    const g0 = { gk: k, alt, n: eps.length, title: f.file_title !== undefined ? f.title : (f.es || f.title), keys: eps.map((y) => y.key), first: f.key };
                    lgg.set(k, g0);
                    eps.forEach((x, i) => { lgm.set(x.key, Object.assign(Object.create(g0), { head: i === 0, end: i === eps.length - 1 })); out.push(x); });
                });
                if (lgm.size) { list = out; st.lgm = lgm; st.lgg = lgg; }
            }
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
            const az = '';   // ★ (2026-12-23 13:03, 729차) 글자 줄 → 위치 줄(posRail)로 바꿈. 아래 azMark·azClick 은 글자 줄이 없으면 아무 일도 안 함
            /* 종전: const az = (st.view === 'poster' && st.sort === 'name' && !st.q && list.length >= 40) ? (() => {   // 몇 편 안 되면 첫 글자 줄은 쓸모가 없어 감춤
                const have = {};
                list.forEach((it) => { have[initialOf(it.title)] = 1; });
                return '<nav class="mx-az" aria-label="A-Z">' + AZ_KEYS.map((k) => '<button type="button" data-az="' + esc(k) + '"' + (have[k] ? '' : ' disabled') + '>' + esc(k) + '</button>').join('') + '</nav>';
            })() : ''; */
            body.innerHTML = (st.view === 'list'
                ? '<div class="mx-table" id="mx-table" role="table">' + headHtml() + '</div>'
                : '<div class="mx-grid' + (lib.type === 'home' ? ' wide' : '') + '" id="mx-grid"></div>' + az);
            let mw = $('#mx-more-wrap');
            if (!mw) { main.insertAdjacentHTML('beforeend', '<div class="mx-more-wrap" id="mx-more-wrap"><button type="button" class="mx-btn" id="mx-more">' + esc(T('mx_more')) + '</button></div>'); }
            // ★ (2026-12-23 13:03, 729차 펜닐 요청 '1만·2만 편이면 찾기 힘듦') 40편부터 보이는 곳만 그림(liveList) · 위치 줄(posRail). 종전: 늘 appendMore(want)
            const bx = $(st.view === 'list' ? '#mx-table' : '#mx-grid'), alive = () => seq === S.renderSeq, rl = list;
            const line = () => { const lh = $('#mx-libhead'), th = st.view === 'list' ? body.querySelector('.mx-tr.head') : null; return (lh ? lh.offsetHeight : 0) + (th ? th.offsetHeight : 8); };
            if (list.length >= 40) {
                let rail = null;
                st.live = liveList({ box: bx, n: list.length, html: cellHtml, title: (i) => rl[i].title, alive, line, tall: st.lgm ? (i) => { const m = st.lgm.get(rl[i].key); return !m ? '' : (m.head ? ' tall' : (m.end ? ' tend' : '')); } : null, after: () => { if (st.sel) paintSel(); }, onSize: () => { if (rail) rail.layout(); } });
                st.shown = list.length;
                const mo = $('#mx-more'); if (mo) mo.hidden = true;
                rail = posRail({ host: body, live: st.live, n: list.length, sort: st.sort, title: (i) => rl[i].title, val: (i) => st.sort === 'year' ? rl[i].year : (st.sort === 'size' ? rl[i].size : addedOf(rl[i])), line, label: T('mx_sort_' + st.sort), alive });
            } else {
                appendMore(want);
                autoMore(appendMore);   // ★ (2026-12-08 15:46, 479차 펜닐 요청) 스크롤하면 저절로
            }
            azSync();   // ★ (2026-12-20 01:29, 688차 펜닐 제보·화면 '첫 글자 줄(#·ㄱ~ㅎ·A~Z) — 스크롤하면 그 위치 글자에 불이 들어와야 하는데 마우스 올릴 때만 들어오고, 눌러서 그 위치로 가도 불이 안 들어옴')
        };
        // ★ (2026-12-11 07:51, 515차 펜닐 요청 '잘못 연결이 많아 건건이 정보 고치기에서 인터넷 정보 안 씀을 해야 함 — 체크·선택해서 목록에서 일괄로 처리')
        //   [선택]을 누르면 작품(카드·목록 줄)을 눌러 고름(들어가지 않음) — 위 줄: 고른 수 · 모두 선택 · 인터넷 정보 안 씀 · 자동으로 다시 찾기 · 끝내기.
        //   적용 단추는 한 번 더 눌러야(4초 안) — 정보 고치기 [모두 원래대로]와 같음. 500편씩 나눠 보냄. 끝나면 목록을 새로 받아 보던 자리 그대로 다시 그림
        const selKey = (el) => { const a = el.matches('a.mx-card') ? el : el.querySelector('a.mx-tt'); const m = a ? String(a.getAttribute('href') || '').match(/^#\/item\/[^/]+\/(.+)$/) : null; return m ? decodeURIComponent(m[1]) : ''; };
        function paintSel() {
            if (seq !== S.renderSeq) return;   // ★ (2026-12-11 08:20, 516차 재점검 재현) 다른 화면으로 간 뒤(적용 단추 4초 타이머 등) — 그 화면에 선택 표시를 붙이지 않음
            main.classList.toggle('mx-selmode', !!st.sel);
            body.querySelectorAll('a.mx-card, .mx-tr:not(.head)').forEach((el) => el.classList.toggle('mx-picked', !!(st.sel && st.sel.has(selKey(el)))));
            body.querySelectorAll('.mx-grph[data-gh]').forEach((el) => { let on = false; if (st.sel && st.lgg) { const f = st.lgg.get(el.dataset.gh); /* 692차: 종전 [...st.lgm.values()].find((m) => m.gk === el.dataset.gh) */ on = !!(f && f.keys.every((k) => st.sel.has(k))); } el.classList.toggle('mx-picked', on); });   // ★ (2026-12-20 01:44, 689차 펜닐 요청 '묶는 방법·해제·묶인 것끼리 묶는 방법 설명(어디서 되는지) · 목록에서 어디부터 어디까지 한 묶음인지 알기 쉽게 · 더 쉽고 간단하게' · 펜닐 결정: 목록 묶음 경계 표시 + 묶음 통째로 고르기 + 어디서 하는지 안내) 묶음이 다 골라졌으면 머리 줄도
            const bar = $('#mx-selbar');
            if (!bar) return;
            bar.hidden = !st.sel;
            if (!st.sel) { bar.innerHTML = ''; return; }
            const n = st.sel.size, dis = (!n || st.busy) ? ' disabled' : '';
            const act = (a, label) => '<button type="button" class="mx-btn' + (st.arm === a ? ' danger' : '') + '" data-selact="' + a + '"' + dis + '>' + esc(st.arm === a ? T('mx_sel_again', { n: n.toLocaleString() }) : T(label)) + '</button>';
            bar.innerHTML = '<span class="mx-selnum">' + esc(n ? T('mx_sel_n', { n: n.toLocaleString() }) : T('mx_sel_hint')) + '</span>'
                + '<button type="button" class="mx-btn" data-selact="all"' + (st.busy ? ' disabled' : '') + '>' + esc(T('mx_sel_all')) + '</button>'
                + '<button type="button" class="mx-btn primary" data-selact="pick"' + dis + '>' + esc(T('mx_sel_pick')) + '</button>'   // ★ (2026-12-13 11:13, 573차 펜닐 요청 '선택 눌렀을 때 불필요한 단추(중복) 빼고 팝업으로 — 실수 없게·이해 쉽게') 할 일은 창에서 고르고 [적용]
                //   (565차 단추 5개 act('off'·'auto'·'grp'·'ungrp'·'autogrp') 는 창 안으로 옮김 — 한 번 더 누르기(arm) 대신 창의 [적용])
                //   (옮긴 줄의 주석: ★ (2026-12-13 00:49, 565차) 묶기·묶음 빼기·묶음 자동(영화·홈 비디오 — 포스터 보기 묶음))
                + '<button type="button" class="mx-btn" data-selact="end"' + (st.busy ? ' disabled' : '') + '>' + esc(T('mx_sel_end')) + '</button>';
        }
        async function selAct(a) {
            if (!st.sel || st.busy) return;
            if (a === 'end') { st.sel = null; st.arm = ''; const sb = main.querySelector('[data-sel]'); if (sb) sb.setAttribute('aria-pressed', 'false'); if (st.view === 'poster' || (isVid && st.q.trim())) render0(true); /* ★ (2026-12-16 15:37, 628차) 찾기 글이 있으면 통합 찾기로 */ paintSel(); return; }   /* ★ (2026-12-13 01:49, 567차 펜닐 제보 '선택을 닫을 수가 없음') 포스터 보기는 묶음도 다시 */
            if (a === 'all') {   // 지금 보이는 것(찾기 글로 거른 것, 폴더 보기면 그 폴더 아래) — 이미 모두 골랐으면 모두 풂
                const pre = st.view === 'folder' && st.fdir ? st.fdir + '/' : '';
                const keys = list.filter((it) => !pre || String(it.path || '').indexOf(pre) === 0).map((it) => it.key);
                const allOn = keys.length && keys.every((k) => st.sel.has(k));
                keys.forEach((k) => { if (allOn) st.sel.delete(k); else st.sel.add(k); });
                st.arm = ''; paintSel(); return;
            }
            if (!st.sel.size) return;
            if (a === 'pick') {   // ★ (2026-12-13 11:13, 573차) 할 일 고르기 창
                const nsel = st.sel.size;
                const opt = (v, k) => '<label class="mx-askopt"><input type="radio" name="mx-ask" value="' + v + '"><span><b>' + esc(T('mx_ask_' + k)) + '</b><small>' + esc(T('mx_ask_' + k + '_d')) + '</small></span></label>';
                const html = askTargets(list.filter((x) => st.sel.has(x.key)).concat(d.items.filter((x) => st.sel.has(x.key) && !list.includes(x))))   // ★ (2026-12-13 11:34, 574차) 고른 작품(제목·몇 화·파일 이름) — 보이는 순서대로
                    /* (574차) 안내 문단 'mx_ask_sel_hint' 는 대상 줄 아래 한 줄로 — 창이 화면 안에 들게 */ + '<p class="mx-asknote">' + esc(T('mx_ask_sel_hint', { n: nsel.toLocaleString() })) + '</p>'
                    + '<div class="mx-askgrp"><span class="mx-flabel">' + esc(T('mx_ask_g_net')) + '</span>' + opt('auto', 'auto') + opt('off', 'off') + '</div>'
                    + (lib.type !== 'tv' ? '<div class="mx-askgrp"><span class="mx-flabel">' + esc(T('mx_ask_g_grp')) + '</span>' + opt('grp', 'grp') + opt('ungrp', 'ungrp') + opt('autogrp', 'autogrp') + '</div>' : '');
                const v = await askBox(T('mx_ask_sel_title', { n: nsel.toLocaleString() }), html, T('mx_ask_apply'));
                if (!v || !st.sel || st.busy) return;
                a = v;
            } else if (st.arm !== a) { st.arm = a; paintSel(); setTimeout(() => { if (st.arm === a) { st.arm = ''; paintSel(); } }, 4000); return; }
            st.arm = ''; st.busy = true; paintSel();
            const keys = Array.from(st.sel);
            let n = 0, fail = '';
            if (a === 'grp' && keys.length > 500) { st.busy = false; paintSel(); toast(T('mx_sel_grp_max'), true); return; }   // ★ (2026-12-13 00:49, 565차) 묶기는 한 번에(머리가 같아야)
            if (a === 'grp' && keys.length < 2) { st.busy = false; paintSel(); toast(T('mx_sel_grp_two'), true); return; }
            for (let i = 0; i < keys.length; i += 500) {
                const r = await api('media_edit_link_bulk', { lib: id }, 'POST', { keys: keys.slice(i, i + 500), mode: a });
                if (!r || !r.success) { fail = (r && r.error) || T('mx_load_fail'); break; }
                n += Number(r.n || 0);
            }
            st.busy = false;
            delete S.libData[id]; delete S.libData[String(id)]; libDrop[String(id)] = Date.now();   // 받는 중이던 옛 목록도 받아 두지 않게(514차)
            S.peopleCache = null; S.findCache = null;   // ★ (2026-12-21 12:23, 713차 시험 재현) 배우 보기(S.peopleCache)·찾기(S.findCache)도 1분 기억 → 묶음·정보를 바꾼 직후 옛 편수·옛 묶음이 보였음(재현: 상세에서 SerX 5·6화를 뺀 직후 배우 보기 3편·찾기 1장 — 새로 불러오면 5편·3장) → 함께 지움
            const dk = { off: 'mx_sel_done_off', grp: 'mx_sel_done_grp', ungrp: 'mx_sel_done_ungrp', autogrp: 'mx_sel_done_autogrp' }[a] || 'mx_sel_done_auto';   // ★ (2026-12-13 00:49, 565차)
            if (fail) toast(n ? T(dk, { n: n.toLocaleString() }) + ' · ' + fail : fail, true);
            else toast(T(dk, { n: n.toLocaleString() }));
            st.sel = null;
            //   ★ (2026-12-11 08:20, 516차 재점검 재현) 적용하는 사이 '받는 중'이 다시 그렸어도 아직 이 라이브러리면 새로 그림(종전엔 그 화면 그대로라 옛 제목이 남을 수 있음)
            if (seq === S.renderSeq || (S.route && S.route.name === 'lib' && String(S.route.id) === String(id))) route();   // 보던 자리·찾기 글·폴더는 그대로(S.leaveLib)
        }
        const render = (keepShown) => { render0(keepShown); if (st.sel) paintSel(); };
        const savePref = () => store.set('lib' + id, { view: st.view, sort: st.sort });
        S.selEnd = () => { if (st.sel && !st.busy && main.isConnected) { selAct('end'); return true; } return false; };   // ★ (2026-12-13 01:49, 567차) Esc 로도 닫음
        main.onclick = (e) => {
            if (st.sel) {   // ★ (2026-12-11 07:51, 515차 펜닐 요청 '잘못 연결이 많아 건건이 정보 고치기에서 인터넷 정보 안 씀을 해야 함 — 체크·선택해서 목록에서 일괄로 처리')
                const sa = e.target.closest('[data-selact]');
                if (sa) { selAct(sa.dataset.selact); return; }
                const gh = e.target.closest('.mx-grph[data-gh]');   // ★ (2026-12-20 01:44, 689차 펜닐 요청 '묶는 방법·해제·묶인 것끼리 묶는 방법 설명(어디서 되는지) · 목록에서 어디부터 어디까지 한 묶음인지 알기 쉽게 · 더 쉽고 간단하게' · 펜닐 결정: 목록 묶음 경계 표시 + 묶음 통째로 고르기 + 어디서 하는지 안내) 머리 줄 → 그 묶음 통째로 고르기/풀기(묶음 두 개를 골라 [묶기]하면 하나로 합침)
                if (gh && body.contains(gh)) {
                    e.preventDefault();
                    const f = st.lgg && st.lgg.get(gh.dataset.gh);   // 692차: 종전 st.lgm && [...st.lgm.values()].find((m) => m.gk === gh.dataset.gh)
                    if (f && !st.busy) { const all = f.keys.every((k) => st.sel.has(k)); f.keys.forEach((k) => { if (all) st.sel.delete(k); else st.sel.add(k); }); st.arm = ''; paintSel(); }
                    return;
                }
                const pk = e.target.closest('a.mx-card, .mx-tr:not(.head)');
                if (pk && body.contains(pk)) {
                    e.preventDefault();
                    const k = selKey(pk);
                    if (k && !st.busy) { if (st.sel.has(k)) st.sel.delete(k); else st.sel.add(k); st.arm = ''; paintSel(); }
                    return;
                }
            }
            if (e.target.closest('[data-grphelp]')) { const hp = main.querySelector('#mx-grphelp'); if (hp) { hp.hidden = !hp.hidden; e.target.closest('[data-grphelp]').setAttribute('aria-expanded', String(!hp.hidden)); } return; }   // ★ (2026-12-20 01:44, 689차 펜닐 요청 '묶는 방법·해제·묶인 것끼리 묶는 방법 설명(어디서 되는지) · 목록에서 어디부터 어디까지 한 묶음인지 알기 쉽게 · 더 쉽고 간단하게' · 펜닐 결정: 목록 묶음 경계 표시 + 묶음 통째로 고르기 + 어디서 하는지 안내)
            const sb = e.target.closest('[data-sel]');
            if (sb) { if (st.sel) { if (!st.busy) selAct('end'); return; } st.sel = new Set(); st.arm = ''; sb.setAttribute('aria-pressed', 'true'); if (st.view === 'poster' || (isVid && st.q.trim()) /* ★ (2026-12-25 13:24, 733차 펜닐 제보 '라이브러리 목록에서는 묶인 게 표시되는데 검색하면 표시가 안 됨') 시험 재현: 목록 보기로 찾은 뒤 [선택]을 누르면 다른 라이브러리 줄이 남아 골라짐 → 포스터 보기처럼 이 라이브러리 것만 다시 그림(끝낼 때는 원래 다시 그림) */) render(true); else paintSel(); return; }   /* ★ (2026-12-13 01:49, 567차 펜닐 제보 '선택을 닫을 수가 없음' — 재현: [선택]을 다시 누르면 단추만 꺼지고 고르기 막대·고르기 상태는 그대로(포스터 보기에서 다시 그린 뒤 막대를 안 닫음)) 다시 누르면 [끝내기]와 같게 */   // ★ (2026-12-12 21:51, 559차) 포스터 보기는 고르는 동안 묶음을 풀어 한 편씩
            const fd = e.target.closest('[data-fdir]');   // ★ (2026-12-07 17:57, 430차 펜닐 요청) 폴더 들어가기·위치 줄
            if (fd) { st.fdir = fd.dataset.fdir; render(); const lb = $('#mx-libbody'), lh = $('#mx-libhead'); if (lb && lh) { const y = lb.getBoundingClientRect().top + window.scrollY - lh.offsetHeight; if (window.scrollY > y) window.scrollTo(0, Math.max(0, y)); } return; }   // ★ (2026-12-13 11:44, 575차 펜닐 요청 '목록에 스크롤해도 상단 고정') 위쪽이 붙어 있어 도구 줄 대신 목록 첫머리로 맞춤
            const v = e.target.closest('[data-view]');
            if (v) { if (st.sel && v.dataset.view !== 'list') { st.sel = null; st.arm = ''; const sb0 = main.querySelector('[data-sel]'); if (sb0) sb0.setAttribute('aria-pressed', 'false'); } const sbv = main.querySelector('[data-sel]'); if (sbv) sbv.hidden = v.dataset.view !== 'list'; /* ★ (2026-12-13 11:13, 573차) [선택]은 목록 보기에서만 */ st.view = v.dataset.view; main.querySelectorAll('[data-view]').forEach((b) => b.setAttribute('aria-pressed', String(b.dataset.view === st.view))); savePref(); render(); paintSel(); return; }
            const so = e.target.closest('[data-sort]');
            if (so) { st.sort = so.dataset.sort; $('#mx-sort').value = st.sort; savePref(); render(); return; }
            if (e.target.closest('#mx-more')) { appendMore(); return; }
            const az = e.target.closest('[data-az]');
            if (az) {
                const idx = list.findIndex((it) => initialOf(it.title) === az.dataset.az);
                if (idx < 0) return;
                if (idx >= st.shown) appendMore(idx + 40);
                const el = $('#mx-grid').children[idx];
                if (el) { const lh = $('#mx-libhead'); window.scrollTo({ top: Math.max(0, el.getBoundingClientRect().top + window.scrollY - (lh ? lh.offsetHeight : 0) - 8), behavior: 'smooth' }); }   // ★ (2026-12-13 11:44, 575차 펜닐 요청 '목록에 스크롤해도 상단 고정') 붙은 위쪽에 가리지 않게
            }
        };
        // ★ (2026-12-20 01:29, 688차 펜닐 제보·화면 '첫 글자 줄(#·ㄱ~ㅎ·A~Z) — 스크롤하면 그 위치 글자에 불이 들어와야 하는데 마우스 올릴 때만 들어오고, 눌러서 그 위치로 가도 불이 안 들어옴')
        //   종전: 불(.on) 모양은 CSS 에 있었지만 켜는 곳이 없어 마우스를 올릴 때(:hover)만 보였음.
        //   → 위에 붙은 머리 바로 아래 보이는 첫 카드의 첫 글자에 불(스크롤할 때 — 그림 틀마다 한 번). 누르면 그 글자에 바로 불(내려가는 동안·도착한 뒤에도 고정 — 다시 스크롤하면 스크롤 기준)
        let azPin = '', azPinT = 0, azRaf = 0, azRest = null;
        const azMark = () => {
            azRaf = 0;
            const nav = main.querySelector('.mx-az'), grid = $('#mx-grid');
            if (!nav || !grid || !nav.isConnected) return;
            if (azPin && azRest !== null && Math.abs(window.scrollY - azRest) > 4) { azPin = ''; azRest = null; }   // 누른 뒤 멈춘 자리에서 사용자가 다시 스크롤하면 그때부터 스크롤 기준
            let k = azPin;
            if (!k) {
                const lh = $('#mx-libhead'), line = (lh ? lh.getBoundingClientRect().bottom : 0) + 10, ch = grid.children;
                let lo = 0, hi = ch.length - 1, at = -1;
                while (lo <= hi) { const m = (lo + hi) >> 1; if (ch[m].getBoundingClientRect().bottom > line) { at = m; hi = m - 1; } else lo = m + 1; }   // 줄 순서대로라 반으로 나눠 찾음(수천 장이어도 가볍게)
                if (at >= 0 && list[at]) k = initialOf(list[at].title);
            }
            nav.querySelectorAll('button.on').forEach((b) => { if (b.dataset.az !== k) { b.classList.remove('on'); b.removeAttribute('aria-current'); } });
            const b = k ? nav.querySelector('button[data-az="' + (window.CSS && CSS.escape ? CSS.escape(k) : k) + '"]') : null;
            if (b && !b.classList.contains('on')) { b.classList.add('on'); b.setAttribute('aria-current', 'true'); }
        };
        const azOnScroll = () => {
            if (seq !== S.renderSeq) { window.removeEventListener('scroll', azOnScroll); return; }
            if (!azRaf) azRaf = requestAnimationFrame(azMark);
        };
        const azClick = (e) => {
            const az = e.target.closest('[data-az]');
            if (!az || az.disabled) return;
            azPin = az.dataset.az; azRest = null; clearTimeout(azPinT);
            azMark();
            let last = -1, same = 0;
            const wait = () => { if (seq !== S.renderSeq) return; const y = window.scrollY; if (y === last) same++; else { same = 0; last = y; } if (same >= 3) { azRest = y; return; } azPinT = setTimeout(wait, 80); };   // 다 내려가 멈추면 그 자리를 기억 — 누른 글자는 그 줄 앞에 다른 글자 카드가 같이 있어도(한 줄에 여러 장) 그대로 켜 둠, 사용자가 다시 스크롤하면 풀림
            azPinT = setTimeout(wait, 120);
        };
        const azSync = () => {   // 글자 줄은 다시 그릴 때마다 새로 생김 — 누름은 그 줄에(화면 전체에 쌓이지 않게), 스크롤은 하나만
            const nav = main.querySelector('.mx-az');
            if (!nav) return;
            nav.onclick = azClick;   // 이동은 종전 main.onclick 의 [data-az] 처리 그대로(이건 불만)
            window.removeEventListener('scroll', azOnScroll); window.addEventListener('scroll', azOnScroll, { passive: true });
            azPin = ''; azRest = null; azMark();
        };
        $('#mx-sort').onchange = (e) => { st.sort = e.target.value; savePref(); render(); };
        let qt = 0;
        $('#mx-q').oninput = (e) => { clearTimeout(qt); qt = setTimeout(() => { st.q = e.target.value; render(); }, isVid && !st.sel ? 300 : 150); };   // ★ (2026-12-16 15:35, 628차) 통합 찾기는 서버에 물으니 조금 더 기다렸다가
        // 상세에서 돌아오면 보던 만큼 그리고 그 자리로
        const back = S.scroll['lib' + id];
        // ★ (2026-12-20 14:43, 698차 펜닐 요청 '상세에서 자기 라이브러리로 가는 단추 — 라이브러리 처음으로 가지 말고 그 작품이 있는 포스터/목록 자리로 — 어느 쯤인지 알 수 있게')
        //   그 라이브러리에서 바로 온 게 아니면(홈·찾기·관련 작품·다른 작품 상세를 거쳐 옴) 종전엔 맨 처음 — 이제 상세 [‹ 라이브러리] 로 오면 그 작품 카드(묶음이면 그 묶음 카드)·목록 줄로 스크롤하고 잠깐 테두리로 표시.
        //   찾기 글은 비우고(그 작품이 걸러져 안 보일 수 있어서) 보기 방식(포스터·목록)·정렬은 그대로. 폴더 보기·찾지 못하면 종전처럼 맨 처음
        // ★ (2026-12-20 15:11, 699차 펜닐 요청 '[‹ 라이브러리] 하고 나서 뭘 보았는지 테두리가 있었으면')
        //   라이브러리에서 바로 들어갔다 [‹ 라이브러리]·뒤로 오면(보던 자리 그대로) 마지막으로 본 작품 카드(묶음 회차면 그 묶음 카드)·목록 줄에 테두리 — 스크롤은 하지 않음. 다시 그리면(정렬·보기 바꾸기 등) 없어짐
        const seenMark = () => {
            const ls = S.lastSeen;
            if (!ls || ls.lib !== String(id) || st.view === 'folder' || st.pmode) return;
            const ix = list.findIndex((x) => x && (x.key === ls.key || (x.is_grp && Array.isArray(x.eps) && x.eps.some((e) => e && e.key === ls.key))));
            if (ix < 0 || ix >= st.shown) return;
            if (st.live) { st.live.setFocus(ix); return; }   // 730차: 카드가 아직 없을 수 있음 — 만들어질 때 테두리
            const box = $(st.view === 'list' ? '#mx-table' : '#mx-grid');
            const el = !box ? null : (st.view === 'list' ? box.querySelector('.mx-tr a.mx-tt[href$="/' + encodeURIComponent(ls.key) + '"]') : box.querySelector(':scope > [data-key="' + (window.CSS && CSS.escape ? CSS.escape(ls.key) : ls.key) + '"]') || box.children[ix]);
            const row = el ? (el.closest('.mx-tr') || el) : null;
            if (row) row.classList.add('mx-focus');
        };
        const fk = (S.libFocus && S.libFocus.lib === String(id)) ? S.libFocus.key : '';
        S.libFocus = null;
        if (fk && st.view !== 'folder' && !st.pmode) {
            st.q = ''; $('#mx-q').value = '';
            render();
            const ix = list.findIndex((x) => x && (x.key === fk || (x.is_grp && Array.isArray(x.eps) && x.eps.some((e) => e && e.key === fk))));
            if (ix >= 0) {
                if (ix >= st.shown) appendMore(ix + 1);
                if (st.live) requestAnimationFrame(() => { st.live.setFocus(ix); st.live.center(ix); });   // 730차: 자리를 계산해 가운데로
                const box = $(st.view === 'list' ? '#mx-table' : '#mx-grid');
                const el = !box || st.live ? null : (st.view === 'list' ? box.querySelector('.mx-tr a.mx-tt[href$="/' + encodeURIComponent(fk) + '"]') : box.querySelector(':scope > [data-key="' + (window.CSS && CSS.escape ? CSS.escape(fk) : fk) + '"]') || box.children[ix]);
                const row = el ? (el.closest('.mx-tr') || el) : null;
                if (row) requestAnimationFrame(() => { row.scrollIntoView({ block: 'center' }); row.classList.add('mx-focus'); });   // 699차: 테두리 남김 — 종전 setTimeout(() => row.classList.remove('mx-focus'), 2500)
            }
        }
        else if (back) { st.shown = back.shown; st.q = back.q || ''; st.fdir = back.fdir || ''; $('#mx-q').value = st.q; render(true); const toBack = () => { window.scrollTo(0, back.y); if (st.live) { st.live.update(); if (st.live.mark) st.live.mark(); } }; if (st.live) toBack(); /* 732차: 자동으로 다시 그릴 때 한 프레임 맨 위가 비치던 것(728차에도 있던 것, 프레임마다 재서 재현) — 높이를 바로 아니 곧바로 맞춤 */ requestAnimationFrame(() => { toBack(); }); seenMark(); }   // 699차: seenMark() 더함
        else render();
        S.leaveLib = () => { S.scroll['lib' + id] = { y: window.scrollY, shown: st.shown, q: st.q, fdir: st.fdir }; S.selKeep = (st.sel && !st.busy) ? { lib: String(id), seq, keys: Array.from(st.sel) } : null; };   // ★ (2026-12-07 17:57, 430차 펜닐 요청) 폴더 보기 자리도   // ★ (2026-12-11 08:20, 516차 재점검 재현) 고른 것도(바로 다시 그릴 때만 이어받음)
    }

    // ===== 상세 =====
    // ★ (2026-12-13 16:07, 581차 펜닐 제보 '휴대폰 세로에서 상세의 다른 배우 출연 작품·제작사·시리즈를 눌러도 맨 위로 안 감(대부분)')
    //   상세·모아 보기는 내용을 그린 뒤에도 맨 위로 한 번 더(다음 그림 틀·조금 뒤) — 종전엔 내용을 그리기 전(빈 '읽는 중' 화면)에만 맨 위로 올려,
    //   휴대폰(주소창이 접혔다 펴지며 화면 높이가 바뀌는 동안·손가락으로 밀던 관성)에는 그 뒤에 그린 긴 내용 가운데에 머물 수 있었음. 그 사이 손으로 밀면 그대로 둠
    function toTop(seq) {
        window.scrollTo(0, 0);
        let moved = false; const mv = () => { moved = true; };
        window.addEventListener('touchstart', mv, { once: true, passive: true }); window.addEventListener('wheel', mv, { once: true, passive: true });
        requestAnimationFrame(() => { if (!moved && seq === S.renderSeq) window.scrollTo(0, 0); });
        setTimeout(() => { window.removeEventListener('touchstart', mv); window.removeEventListener('wheel', mv); if (!moved && seq === S.renderSeq && window.scrollY > 0) window.scrollTo(0, 0); }, 250);
    }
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
        if (lc && Array.isArray(lc.items) && (it.from_tmdb || it.from_mt || it.from_an)) {   // ★ (2026-12-12 10:04, 546차) 애니도
            const li = lc.items.find((x) => x && x.key === it.key);
            if (li) ['title', 'file_title', 'tposter', 'mposter', 'year'].forEach((k) => { if (it[k] !== undefined && it[k] !== '' && it[k] !== null) li[k] = it[k]; });
        }
        if (lc && Array.isArray(lc.items)) {   // ★ (2026-12-10 13:57, 509차 재점검 재현) (508차 정보 고치기) 고친 작품이거나 목록엔 고친 것으로 남아 있으면 받아 둔 목록을 버려 돌아가면 새로 받음 — 종전엔 다른 곳에서 고친 제목·그림이 1분 동안 옛것
            const li = lc.items.find((x) => x && x.key === it.key);
            if (li && (it.edited || li.edited)) { delete S.libData[String(libId)]; delete S.libData[libId]; }
        }
        const sid = it.storage_id;
        const prog = r.progress || {};
        window.scrollTo(0, 0);
        const back = '<div class="mx-dtop"><button type="button" class="mx-btn" data-act="back">' + ico('back') + esc(lib.name) + '</button></div>';
        // ★ (2026-12-08 01:01, 454차) 내 파일 그림이 우선, 없으면 TMDB 그림(배경 → 포스터 흐리게)
        // ★ (2026-12-08 11:45, 463차 펜닐 요청) 배경 그림이 없으면 가로 표지(-thumb·landscape — MDCz·Kodi)를 선명하게
        // ★ (2026-12-15 01:24, 597차 펜닐 제보 '연결 정보는 다 가져왔는데 배경이 안 나타나는 경우가 있음')
        //   재현: MetaTube 가 제목·줄거리·포스터는 줬는데 가로 표지가 없는 작품(가짜 서버 SSIS-001 — 가로 표지 404)은 배경 그림이 깨져 지워지고 배경이 아예 비었음
        //   (배경 주소는 있으니 아래 '포스터 흐리게'로 내려가지 않음). TMDB 배경·내 파일 배경·정한 장면이 깨져도 같음 → 선명한 배경이 깨지면 포스터를 흐리게(종전 '배경 없음' 순서와 같게:
        //   내 파일 포스터 → 인터넷 포스터(MetaTube·AniList) → TMDB 포스터). 또 TMDB 그림도 배경도 없고 인터넷 포스터만 있는 작품(AniList 배너 없음 등)은 맨 끝(정한 장면 뒤)에 그 포스터를 흐리게
        const bgHi = true;   // ★ (2026-12-18 09:54, 652차 펜닐 요청 '표지로 만든 배경이 너무 확대되고 나와야 하는 위치가 다른 경우가 많음 — TMDB·MetaTube 기준으로' · 펜닐 결정: 위 기준·확대 줄임) 표지로 만든 배경은 늘 �0 그림(내 표지 원본 — 상세의 포스터와 같은 주소라 다시 받지 않음 · TMDB w780). 종전(649차): 흐림 50% 아래일 때만   // ★ (2026-12-18 00:27, 649차 펜닐 요청 '미디어 상세 배경 밝기·선명도·흐림 % 조정' · 펜닐 결정: 공통 설정 안 [상세 배경 ›] · 흐림은 모든 배경 · 밝기 하나 · 미디어만) 흐림을 50% 아래로 정했으면 표지로 만든 배경도 작은 그림(400px·w342) 대신 큰 그림(내 표지 원본·TMDB w780) — 선명하게 보여도 뭉개지지 않게. 기본·50% 이상은 종전 그대로
        const bdAlt = it.poster ? (bgHi ? fileUrl(sid, it.poster, true) : thumbUrl(sid, it.poster, 400)) : (it.mposter || tmdbImg(it.tposter, bgHi ? 'w780' : 'w342'));
        const bdAltA = (src) => (bdAlt && bdAlt !== src) ? ' data-alt="' + esc(bdAlt) + '" data-altblur="1"' : '';
        // ★ (2026-12-16 12:54, 621차 펜닐 요청 '연결이 안 되면 배경이 안 보임 — 그 표지로, 묶음이면 화마다 그 화 표지로')
        //   그림이 하나도 없는 작품(인터넷 정보 없음·내 그림 파일 없음)은 배경이 비었음 → 맨 끝에 그 파일의 장면 그림(목록 카드 표지와 같은 주소 — 이미 받은 그림)을 흐리게.
        //   묶음은 회차마다 따로 된 파일이라 회차 화면마다 그 회차 장면 그림. 시리즈(TV 폴더) 화면은 파일이 하나가 아니라 종전대로 (→ 622차: 시리즈도 첫 화 표지)
        // ★ (2026-12-16 13:37, 622차 펜닐 요청 'TV 라이브러리 시리즈 화면도 — 화마다 표지는 있을 거니 그것으로') 시리즈(TV 폴더) 화면도 그림이 하나도 없으면
        //   첫 시즌(특별편은 뒤 — 화 목록과 같은 순서) 첫 화의 표지(화 그림 파일 → 없으면 그 화 영상의 장면 그림 — 화 목록 카드와 같은 주소)를 흐리게. 영상 하나인 작품은 621차 그대로
        const bdEp = (() => {
            const bgT = (pth) => thumbUrl(sid, pth, 1280) + '&bg=1';   // ★ (2026-12-19 00:49, 666차 펜닐 제보 '표지·썸네일로 만든 배경 — 되긴 되었는데 배경 화질이 표지 대비 엄청 떨어짐') 배경은 큰 썸네일(최대 1280 — 원본보다 키우지 않음). 목록·표지 카드는 종전 400
            if (!it.is_series) return it.path ? (listThumbSz() < 1280 ? [thumbUrl(sid, it.path, listThumbSz()) + '&bg=1', null, bgT(it.path)] : bgT(it.path)) : '';   // 698차: [먼저 깔 카드 그림, (대안 없음), 큰 그림] — 종전 it.path ? bgT(it.path) : ''
            const eps = (it.eps || []).filter((e) => e && e.path);
            if (!eps.length) return '';
            const ss = []; eps.forEach((e) => { if (!ss.includes(e.season)) ss.push(e.season); });
            ss.sort((a, b) => (a === 0) - (b === 0) || a - b);
            const e = eps.find((x) => x.season === ss[0]) || eps[0];
            return e.thumb ? [bgT(e.thumb), bgT(e.path)] : bgT(e.path);   // 666차: 종전 thumbUrl(…, 400)   // 화 그림 파일이 깨지면 그 화 장면으로 한 번 더(data-alt)
        })();
        const bd = (it.fanart || it.landscape) ? '<img class="mx-backdrop" data-mx="1" alt=""' + bdAltA(fileUrl(sid, it.fanart || it.landscape, true)) + ' src="' + esc(fileUrl(sid, it.fanart || it.landscape, true)) + '">'
            : it.mbackdrop ? '<img class="mx-backdrop" data-mx="1" alt=""' + bdAltA(it.mbackdrop) + ' src="' + esc(it.mbackdrop) + '">'   // ★ (2026-12-08 12:41, 464차 펜닐 요청) MetaTube 표지(가로)
            : (it.poster ? '<img class="mx-backdrop blur" data-mx="1" alt="" src="' + esc(bgHi ? fileUrl(sid, it.poster, true) : thumbUrl(sid, it.poster, 400)) + '">'
            : (tmdbImg(it.tbackdrop, 'w1280') ? '<img class="mx-backdrop" data-mx="1" alt=""' + bdAltA(tmdbImg(it.tbackdrop, 'w1280')) + ' src="' + esc(tmdbImg(it.tbackdrop, 'w1280')) + '">'
            : (faImg(it.fbackdrop) ? '<img class="mx-backdrop" data-mx="1" alt=""' + bdAltA(faImg(it.fbackdrop)) + ' src="' + esc(faImg(it.fbackdrop)) + '">'   // ★ (2026-12-16 17:50, 631차 펜닐 요청 '연동 추가 — 메인·보조 정하고(유료 제외)') Fanart.tv(보조) 배경 — 메인 배경이 하나도 없을 때만
            : (tmdbImg(it.tposter, 'w342') ? '<img class="mx-backdrop blur" data-mx="1" alt="" src="' + esc(tmdbImg(it.tposter, 'w342')) + '"' + (bgHi ? ' data-hi="' + esc(tmdbImg(it.tposter, 'w780')) + '"' : '') + '>'   // 698차: 카드와 같은 w342 먼저, w780 바꿔 끼우기 — 종전 src=tmdbImg(it.tposter, bgHi ? 'w780' : 'w342')
            : (it.cframe ? '<img class="mx-backdrop" data-mx="1" alt=""' + bdAltA(it.cframe) + ' src="' + esc(it.cframe) + '">' : (it.mposter ? '<img class="mx-backdrop blur" data-mx="1" alt="" src="' + esc(it.mposter) + '">' : (faImg(it.fposter) ? '<img class="mx-backdrop blur" data-mx="1" alt="" src="' + esc(faImg(it.fposter)) + '">' : (bdEp ? '<img class="mx-backdrop blur" data-mx="1" alt=""' + (Array.isArray(bdEp) && bdEp[1] ? ' data-alt="' + esc(bdEp[1]) + '"' : '') + (Array.isArray(bdEp) && bdEp[2] ? ' data-hi="' + esc(bdEp[2]) + '"' : '') /* 698차: 대안이 있을 때만 data-alt, 큰 그림은 data-hi */ + ' src="' + esc(Array.isArray(bdEp) ? bdEp[0] : bdEp) + '">' : ''))))))));   // ★ (2026-12-09 00:41, 491차 펜닐 요청 '재생중에 원하는 위치를 썸네일로') 정한 장면
        const posterImg = it.poster ? fileUrl(sid, it.poster, true) : (it.mposter || tmdbImg(it.tposter, 'w500') || faImg(it.fposter));   // ★ (2026-12-08 12:41, 464차 펜닐 요청) MetaTube 포스터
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
            + '<div class="mx-dposter">' + posterHtml(sid, it, { img: posterImg, noFrame: false, big: true }) + '</div>'   // 669차: 상세 표지는 큰 썸네일
            + '<div class="mx-dinfo"><h1>' + titleHtml(it, 'mx-dlogo') + '</h1>'   // ★ (2026-12-16 17:50, 631차 펜닐 요청 '연동 추가 — 메인·보조 정하고(유료 제외)') Fanart.tv(보조) 제목 로고
            + '<div class="mx-dsub">' + esc([it.original_title && it.original_title !== it.title ? it.original_title : '', it.is_series ? '' : baseName(it.path)].filter(Boolean).join(' · ')) + '</div>'
            + '<div class="mx-dmeta">' + meta.join('<span aria-hidden="true">·</span>') + '</div>'
            + '<div class="mx-dact">' + (playPath ? '<a class="mx-btn primary big" href="' + esc(playHref(lib.id, it.key, playPath)) + '">' + ico('play') + esc(playLabel) + '</a>' : '')
            + (playPath && pct ? '<a class="mx-btn big" href="' + esc(playHref(lib.id, it.key, playPath).replace('#/play/', '#/play0/')) + '">' + esc(T('mx_restart')) + '</a>' : '')   // ★ (2026-12-06 15:06, 406차 펜닐 요청) 처음부터
            + (S.isAdmin && it.edit ? '<button type="button" class="mx-btn big" data-act="edit-info">' + ico('edit') + esc(T('mx_ed_btn')) + '</button>' : '')   // ★ (2026-12-10 13:02, 508차 펜닐 요청 '정보 고치기') 관리자만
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
        //   ★ (2026-12-11 10:28, 519차 펜닐 요청 '배우의 다른 작품·시리즈 연동이 자동으로 · 정보 고치기 시리즈 검색 · 다른 작품 항목' · 펜닐 결정: 배우 화면으로 이동·같은 시리즈/배우/제작사·레이블·같은 라이브러리만) 제작사·레이블·시리즈·출연(글)은 누르면 그것으로 모아 보기
        const relA = (kind, name) => '<a class="mx-rellink" href="' + esc(relHref(lib.id, kind, name)) + '">' + esc(name) + '</a>';
        if (it.studio) kv.push(['mx_studio', relA('st', it.studio)]);
        if (it.label) kv.push(['mx_label', relA('lb', it.label)]);
        // ★ (2026-12-11 13:07, 522차 펜닐 요청 '시리즈는 비디오·감독 줄에 글자 링크 말고 주연 배우 나오는 것처럼') 시리즈 글자 줄 뺌 — 스틸컷 아래 '시리즈 · 이름' 작품 줄로(relRows)
        if ((it.directors || []).length) kv.push(['mx_director', esc(it.directors.join(', '))]);
        // ★ (2026-12-08 11:45, 463차 펜닐 요청) nfo 출연에 사진(.actors 폴더·nfo 주소)이 하나라도 있으면 TMDB 처럼 사진 줄로, 없으면 지금처럼 글로
        const people = Array.isArray(it.people) && it.people.some((p) => p.file || p.url)
            ? it.people.map((p) => ({ name: p.name, role: p.role, src: p.file ? thumbUrl(sid, p.file, (window.devicePixelRatio || 1) > 1 ? 400 : 200) + '&bg=1' : (p.url || '') })) : [];   // ★ (2026-12-19 09:45, 673차) 출연 사진(.actors 파일) — 화면 배율 1 초과면 400 + &bg=1(웹하드 '썸네일 크기' 설정 무시). 재현: 세로 사진 200 = 133×200 을 사진 칸 80×120 에 아이패드 1.20배·아이폰 1.80배로 늘림. 배율 1(PC)은 200 그대로
        const cast = Array.isArray(it.cast) ? it.cast : [];   // ★ (2026-12-08 01:01, 454차) TMDB 출연(사진·배역)은 아래 줄로, nfo 출연은 지금처럼 글로
        const mcast = !cast.length && !people.length && Array.isArray(it.mcast) ? it.mcast : [];   // ★ (2026-12-08 23:12, 484차 펜닐 요청) MetaTube 출연 — 이름 + 사진 줄(사진은 서버가 배우 검색으로 받아 줌)
        if (!cast.length && !people.length && !mcast.length && (it.actors || []).length) kv.push(['mx_cast', it.actors.map((n) => relA('a', String(n))).join(', ')]);
        if (kv.length) h += '<div class="mx-kv">' + kv.map(([k, v]) => '<span>' + esc(T(k)) + '</span><span>' + v + '</span>').join('') + '</div>';
        if (people.length && !cast.length) {
            // 인터넷 주소 사진이 안 열리면(막힘·없어짐) 깨진 그림 대신 첫 글자
            h += '<h2 class="mx-h2">' + esc(T('mx_cast')) + '</h2><div class="mx-strip mx-cast">' + people.map((c) => '<a class="mx-person" href="' + esc(relHref(lib.id, 'a', c.name || '')) + '"><span class="mx-face" data-i="' + esc(String(c.name || '').slice(0, 1)) + '" style="background:hsl(' + hue(c.name || '') + ' 25% 28%)">'
                + (c.src ? '<img loading="lazy" decoding="async" alt="" referrerpolicy="no-referrer" onerror="this.parentNode.textContent=this.parentNode.dataset.i" src="' + esc(c.src) + '">' : esc(String(c.name || '').slice(0, 1))) + '</span>'
                + '<b>' + esc(c.name || '') + '</b>' + (c.role ? '<span>' + esc(c.role) + '</span>' : '') + '</a>').join('') + '</div>';
        }
        // ★ (2026-12-08 23:12, 484차 펜닐 요청) 출연 줄 — 좌우 스크롤 막대 대신 홈 줄처럼 쪽 넘김 + 아래 점(mx-strip → pagerInit). nfo 사진 출연·TMDB·MetaTube 모두
        if (mcast.length) {
            h += '<h2 class="mx-h2">' + esc(T('mx_cast')) + '</h2><div class="mx-strip mx-cast">' + mcast.map((c) => '<a class="mx-person" href="' + esc(relHref(lib.id, 'a', c.name || '')) + '"><span class="mx-face" data-i="' + esc(String(c.name || '').slice(0, 1)) + '" style="background:hsl(' + hue(c.name || '') + ' 25% 28%)">'
                + '<img loading="lazy" decoding="async" alt="" onerror="this.parentNode.textContent=this.parentNode.dataset.i" src="' + esc(c.img || '') + '"></span>'
                + '<b>' + esc(c.name || '') + '</b></a>').join('') + '</div>';
        }
        if (cast.length) {
            h += '<h2 class="mx-h2">' + esc(T('mx_cast')) + '</h2><div class="mx-strip mx-cast">' + cast.map((c) => {
                const im = tmdbImg(c.img, 'w185');
                return '<a class="mx-person" href="' + esc(relHref(lib.id, 'a', c.name || '')) + '"><span class="mx-face" style="background:hsl(' + hue(c.name || '') + ' 25% 28%)">' + (im ? '<img loading="lazy" decoding="async" alt="" src="' + esc(im) + '">' : esc(String(c.name || '').slice(0, 1))) + '</span>'
                    + '<b>' + esc(c.name || '') + '</b>' + (c.role ? '<span>' + esc(c.role) + '</span>' : '') + '</a>';
            }).join('') + '</div>';
        }
        if (it.is_series) h += episodesHtml(sid, it, prog);
        else if (['movie', 'home'].includes(lib.type)) h += '<section id="mx-grpeps" hidden></section>';   // ★ (2026-12-12 22:42, 561차 펜닐 요청 '상세 페이지에 여러 회차가 나오게') 같은 시리즈 회차(grpEps)
        // ★ (2026-12-08 11:45, 463차 펜닐 요청) 스틸컷(extrafanart 폴더) — 누르면 원본을 새 탭으로
        // ★ (2026-12-08 22:05, 480차 펜닐 요청) 좌우 스크롤 막대 대신 홈 줄처럼 쪽 넘김 + 아래 점(mx-strip → pagerInit)
        if ((it.stills || []).length) {
            h += '<h2 class="mx-h2">' + esc(T('mx_stills')) + '</h2><div class="mx-strip wide mx-stills">'
                + it.stills.map((p) => '<a href="' + esc(fileUrl(sid, p, true)) + '" target="_blank" rel="noopener"><img loading="lazy" decoding="async" alt="" src="' + esc(thumbUrl(sid, p, listThumbSz()) + '&bg=1') + '"></a>').join('') + '</div>';   // ★ (2026-12-19 03:54, 672차) 스틸컷 — 화면 배율 크기 + &bg=1(재현: 400 그림을 아이패드 1.40배로 늘림 · 설정 200이면 더 작음). 배율 1(PC)은 400 그대로
        } else if ((it.mstills || []).length) {   // ★ (2026-12-08 12:41, 464차 펜닐 요청) MetaTube 스틸컷(내 폴더에 스틸컷이 없을 때)
            h += '<h2 class="mx-h2">' + esc(T('mx_stills')) + '</h2><div class="mx-strip wide mx-stills">'
                + it.mstills.map((u) => '<a href="' + esc(u) + '" target="_blank" rel="noopener"><img loading="lazy" decoding="async" alt="" src="' + esc(u) + '"></a>').join('') + '</div>';
        } else if ((it.tstills || []).length) {   // ★ (2026-12-08 23:12, 484차 펜닐 요청) TMDB 스틸컷(배경 그림) — 누르면 원본 크기를 새 탭으로
            const ts = it.tstills.map((p) => [tmdbImg(p, 'w780'), tmdbImg(p, 'original')]).filter((x) => x[0]);
            if (ts.length) h += '<h2 class="mx-h2">' + esc(T('mx_stills')) + '</h2><div class="mx-strip wide mx-stills">'
                + ts.map((x) => '<a href="' + esc(x[1]) + '" target="_blank" rel="noopener"><img loading="lazy" decoding="async" alt="" src="' + esc(x[0]) + '"></a>').join('') + '</div>';
        }
        if (['movie', 'tv', 'home'].includes(lib.type)) h += '<div id="mx-related"></div>';   // ★ (2026-12-11 10:28, 519차 펜닐 요청 '배우의 다른 작품·시리즈 연동이 자동으로 · 정보 고치기 시리즈 검색 · 다른 작품 항목' · 펜닐 결정: 배우 화면으로 이동·같은 시리즈/배우/제작사·레이블·같은 라이브러리만) 같은 시리즈·출연 배우·제작사·레이블의 다른 작품 줄(뒤에서 불러옴)
        if ((it.extras || []).length) {
            h += '<h2 class="mx-h2">' + esc(T('mx_extras')) + '</h2><div class="mx-strip wide" style="padding:0">';
            it.extras.forEach((p) => { h += '<a class="mx-card" href="' + esc(playHref(lib.id, it.key, p)) + '">' + posterHtml(sid, { title: baseName(p), path: p }, { wide: true }) + '<span class="mx-ct">' + esc(baseName(p)) + '</span></a>'; });
            h += '</div>';
        }
        h += '</div>';
        // ★ (2026-12-13 11:14, 573차) 인터넷 정보 상태 — 라이브러리가 안 씀 · 이 작품 안 씀(정보 고치기) · 씀(정보처 · 직접 고름) · 씀(못 찾음 — 파일 이름으로 보임)
        const netState = () => {
            if ((lib.net || 'tmdb') === 'off' && !lib.an) return T('mx_st_lib_off');
            if (it.enoff) return T('mx_st_off');
            const via = it.from_an ? String(it.from_an) : (it.from_tmdb ? 'TMDB' : (it.from_mt !== undefined ? 'MetaTube' : ''));
            if (it.has_nfo && !via) return T('mx_st_nfo');
            return via ? T('mx_st_on_via', { p: via }) + (it.epin ? ' · ' + T('mx_st_pin') : '') : T('mx_st_none_d');
        };
        // 파일 정보
        const src = [];
        if (it.poster) src.push(baseName(it.poster));
        if (it.has_nfo) src.push('.nfo');
        if (it.from_tmdb) src.push('TMDB');   // ★ (2026-12-08 01:01, 454차)
        if (it.from_mt !== undefined) src.push('MetaTube' + (it.from_mt ? ' · ' + it.from_mt : ''));   // ★ (2026-12-08 12:41, 464차 펜닐 요청)
        if (it.from_an) src.push(String(it.from_an));   // ★ (2026-12-12 10:04, 546차 펜닐 요청 '애니도 처리 — AniList + TMDB 한국어 보충' · 정보처는 체크 + 순서)
        if (it.edited) src.push(T('mx_src_edited'));   // ★ (2026-12-10 13:02, 508차 펜닐 요청 '정보 고치기')
        if (!src.length) src.push(T('mx_source_name'));
        h += '<aside class="mx-aside" aria-label="' + esc(T('mx_file_info')) + '"><h2>' + esc(T('mx_file_info')) + '</h2><div class="mx-kv">'
            + '<span>' + esc(T('mx_location')) + '</span><span>' + esc('/' + dir) + '</span>'
            + '<span>' + esc(T('mx_size')) + '</span><span>' + esc(fmtSize(it.size)) + '</span>'
            + '<span>' + esc(T('mx_added')) + '</span><span>' + esc(fmtDate(addedOf(it))) + '</span>'
            + '<span>' + esc(T('mx_source')) + '</span><span>' + esc(src.join(' · ')) + '</span>'
            + (['movie', 'tv', 'home'].includes(lib.type) ? '<span>' + esc(T('mx_netstate')) + '</span><span>' + esc(netState()) + '</span>' : '');   // ★ (2026-12-13 11:14, 573차 펜닐 요청 '상세에서 인터넷 정보를 쓰는 상태인지 안 쓰는 상태인지') 
        if (!it.is_series) {
            const subs = it.subtitles || [];
            h += '<span>' + esc(T('mx_subtitles')) + '</span><span class="mx-files">' + (subs.length ? subs.map((s) => '<span>' + esc(s.name) + '</span>').join('') : esc(T('mx_no_subs'))) + '</span>';
        }
        // ★ (2026-12-08 13:32, 467차 펜닐 요청 — 웹하드로 넘어가는 단추 없앰) [폴더 열기] 뺌 — [내려받기]만(TV 시리즈는 단추 줄 없음)
        // ★ (2026-12-11 13:07, 522차 펜닐 요청 '파일 정보에 내려받기 제거') [내려받기]도 뺌 — 단추 줄 없음
        h += '</div></aside></div>';
        main.innerHTML = h;
        hiSwap(main);   // ★ (2026-12-20 14:42, 698차 펜닐 제보 '표지는 연결돼 있거나 자체 표지를 만드는데, 상세로 들어가면 배경이 생성이 안 되어 있고 새로고침하면 생김')
        toTop(seq);   // ★ (2026-12-13 16:07, 581차 펜닐 제보 '휴대폰 세로에서 상세의 다른 배우 출연 작품·제작사·시리즈를 눌러도 맨 위로 안 감(대부분)')
        it._lib = lib.id;
        S.lastSeen = { lib: String(lib.id), key: it.key };   // ★ (2026-12-20 15:11, 699차 펜닐 요청 '[‹ 라이브러리] 하고 나서 뭘 보았는지 테두리가 있었으면') 라이브러리로 돌아가면 이 작품에 테두리
        S.curItem = it;   // ★ (2026-12-10 13:02, 508차 펜닐 요청 '정보 고치기')
        if (it.is_series) bindSeasons(sid, it, prog);
        const grpP = $('#mx-grpeps') ? grpEps(seq, lib.id, it.key, sid, prog) : null;   // ★ (2026-12-12 22:42, 561차)
        if ($('#mx-related')) relRows(seq, lib, it, grpP);   // ★ (2026-12-11 10:28, 519차 펜닐 요청 '배우의 다른 작품·시리즈 연동이 자동으로 · 정보 고치기 시리즈 검색 · 다른 작품 항목' · 펜닐 결정: 배우 화면으로 이동·같은 시리즈/배우/제작사·레이블·같은 라이브러리만)
        if (!it.is_series) {
            api('media_info', { storage_id: sid, path: it.path }).then((m) => {
                const el = $('#mx-vinfo');
                if (!el || seq !== S.renderSeq) return;
                if (!m || !m.success) { el.textContent = '-'; return; }
                el.textContent = [m.resolution, (m.video_codec || '').toUpperCase(), (m.audio_codec || '').toUpperCase(), m.audio_count > 1 ? T('mx_audio_n', { n: m.audio_count }) : ''].filter(Boolean).join(' · ') || '-';
            }).catch(() => { const el = $('#mx-vinfo'); if (el) el.textContent = '-'; });
        }
    }

    // ★ (2026-12-11 10:28, 519차 펜닐 요청 '배우의 다른 작품·시리즈 연동이 자동으로 · 정보 고치기 시리즈 검색 · 다른 작품 항목' · 펜닐 결정: 배우 화면으로 이동·같은 시리즈/배우/제작사·레이블·같은 라이브러리만)
    //   relHref: 모아 보기 주소 · relRows: 상세 아래 '다른 작품' 줄(같은 시리즈 → 출연 배우(3명까지) → 제작사 → 레이블, 줄마다 20편, [모두 보기]) · viewRel: 모아 보기 화면
    function relHref(libId, kind, name) { return '#/rel/' + encodeURIComponent(libId) + '/' + kind + '/' + encodeURIComponent(String(name || '')); }
    const relLabel = (kind) => T({ a: 'mx_cast', s: 'mx_set', st: 'mx_studio', lb: 'mx_label' }[kind] || 'mx_cast');
    const relImg = (v, size) => (String(v || '').indexOf('tmdb:') === 0 ? tmdbImg(String(v).slice(5), size) : (/^api\.php\?/.test(String(v || '')) ? String(v) : ''));
    async function relRows(seq, lib, it, grpP) {
        const r = await api('media_related', { lib: lib.id, key: it.key });
        // ★ (2026-12-15 14:56, 609차 펜닐 제보·화면 '작품 상세 배우 출연 작품에 같은 작품인데 회차대로 나옴') 배우·제작사·레이블 줄에서 지금 보는 작품의 다른 회차는 뺌(지금 작품이 회차 수만큼 다시 나왔음) — 회차 묶음(grpEps)을 기다려 그 열쇠로. 남는 게 없으면 그 줄은 안 보임
        if (grpP) { try { await grpP; } catch (e) {} }
        const same = S.curGrp && S.curGrp.lib === String(lib.id) && S.curGrp.key === it.key ? new Set(S.curGrp.keys) : null;
        if (r && r.success && same) r.rows = (r.rows || []).map((row) => (row.kind === 's' ? row : Object.assign({}, row, { _all: row.items || [], items: (row.items || []).filter((x) => !(same.has(x.key) && String(x._lib || lib.id) === String(lib.id))) }))).filter((row) => (row.items || []).length);   // 709차: _all — 편수는 빼기 전 목록으로(아래)
        const box = $('#mx-related');
        if (seq !== S.renderSeq || !box || !r || !r.success || !(r.rows || []).length) return;
        const L = { id: lib.id, type: lib.type };
        // ★ (2026-12-19 15:42, 683차 펜닐 요청 '상세의 시리즈·제작사·레이블 줄이 몇 개 보이는지 — 개수 표시, 좌우가 많으면 느리니 더 보기 눌러서 늘어나게')
        //   종전: 서버가 줄마다 최대 120편을 주고 화면은 회차를 묶은 뒤 앞 20장만(개수 표시 없음 · 더 보려면 '모두 보기').
        //   지금: 제목 옆에 전체 N편(모아 보기와 같은 셈 — 회차 묶음 반영) · 처음 20장, 줄 끝 '더 보기' 칸을 누를 때마다 20장씩(받아 둔 것으로 — 요청 없음) ·
        //   받아 둔 것을 다 보였는데 더 있으면(120편 넘는 줄) 끝 칸이 '모두 보기'
        const RPER = 20, cur0 = { lib: lib.id, key: it.key }, RS = [];
        const relMoreTile = (ri) => { const q = RS[ri]; if (q.shown < q.gs.length) return '<button type="button" class="mx-relmore" data-rmore="' + ri + '"><b>+</b><span>' + esc(T('mx_more')) + '</span><small>' + q.shown.toLocaleString() + ' / ' + q.tot.toLocaleString() + '</small></button>';
            return q.tot > q.gs.length ? '<a class="mx-relmore" href="' + esc(relHref(lib.id, q.kind, q.name)) + '"><b>›</b><span>' + esc(T('mx_see_all')) + '</span><small>' + q.tot.toLocaleString() + '</small></a>' : ''; };
        // ★ (2026-12-16 14:52, 625차 펜닐 요청 '출연 작품·시리즈 줄에 보이는 작품이 적은데 — 이 서버 라이브러리 기준으로 찾은 것이라고 표시해야 왜 적은지 앎') 줄들 맨 위에 한 줄(줄마다 넣으면 번잡)
        // ★ (2026-12-16 15:08, 626차 펜닐 요청 '안내가 각 줄 제목 옆에 따로 있는 게 좋을 듯') 625차의 맨 위 한 줄 → 줄마다 제목 옆(좁은 화면은 제목 아래로 내려감)
        box.innerHTML = r.rows.map((row, ri) => {
            // ★ (2026-12-20 18:33, 709차 펜닐 제보·화면 '배우 출연 작품 35편 — 개별 파일 기준, 묶음은 한 편으로' · 모두 보기는 11편)
            //   재현(지금 작품을 6화 묶음, 배우 출연 13파일 = 5편으로 응답을 만듦): 상세 줄 10편 · 모두 보기 5편. 서버 n 은 파일 수(지금 작품 회차 포함)인데
            //   위에서 지금 작품 회차를 목록에서 먼저 빼고 '접힌 회차 수'만 n 에서 빼 → 뺀 회차 수(묶음 크기−1)만큼 많게 셈.
            //   → 편수는 빼기 전 목록(_all)으로 모두 보기와 같은 셈(n − 접힌 회차 수). 카드(지금 작품 뺌)·'더 보기'는 그대로.
            //   종전: tot: Math.max(gs.length, Number(row.n || 0) - (its.length - gs.length))
            const its = row.items || [], all = row._all || its, gsAll = all === its ? null : relGroups(L, all), gs = relGroups(L, its);   // gsAll 먼저(묶음 표시 _gk 는 마지막 계산 — 종전처럼 카드 목록 기준으로 남음)
            // ★ (2026-12-21 12:04, 712차 펜닐 요청 '배우 출연 작품 카운트도 묶임·일부 풀기와 마찬가지로(모두 보기와 같게)' — 시험 재현)
            //   서버(MediaNet::related)는 배우·제작사·레이블 줄에서 지금 파일을 빼고 n 을 줌(시리즈 줄은 넣음) → 지금 작품이 한 편짜리(또는 묶음의 다른 화에 그 배우가 없음)면
            //   목록에 지금 작품이 하나도 없어 모두 보기보다 1편 적었음(재현: 배우 출연 10파일 — SerX 6화 묶음·SerY 3화·단편A: 단편A 상세 2편·SerX 1화 상세 3편·모두 보기 3편,
            //   SerX 5·6화를 뺀 뒤 단편A 4편·SerX 5화 4편·SerX 1화 5편·모두 보기 5편). 709차가 'n 에 지금 파일 포함'으로 잘못 봄 → 지금 작품이 목록에 없으면 1편 더함(모두 보기와 같은 셈)
            const curIn = row.kind === 's' || (same ? all.some((x) => same.has(x.key) && String(x._lib || lib.id) === String(lib.id)) : all.some((x) => x.key === it.key && String(x._lib || lib.id) === String(lib.id)));
            RS[ri] = { gs, shown: Math.min(RPER, gs.length), tot: Math.max(gs.length, Number(row.n || 0) - (all.length - (gsAll || gs).length) + (curIn ? 0 : 1)), kind: row.kind, name: row.name };   // 종전(709차) … - (all.length - (gsAll || gs).length)), (curIn 없이)
            return '<section class="mx-relrow"><div class="mx-relhead"><div class="mx-reltt"><h2 class="mx-h2">'
            + esc(row.kind === 'a' ? T('mx_rel_cast', { n: row.name }) : relLabel(row.kind) + ' · ' + row.name) + '</h2><span class="mx-relcnt">' + esc(T(lib.type === 'tv' ? 'mx_items_tv' : 'mx_items', { n: RS[ri].tot.toLocaleString() })) + '</span><span class="mx-relnote">' + esc(T('mx_rel_local')) + '</span></div>'
            + '<a href="' + esc(relHref(lib.id, row.kind, row.name)) + '">' + esc(T('mx_see_all')) + '</a></div>'
            + '<div class="mx-strip mx-relstrip' + (lib.type === 'home' ? ' wide' : '') + '">' + relCardsHtml(L, r.storage_id, null, Infinity, cur0, gs.slice(0, RPER)) + relMoreTile(ri) + '</div></section>';
        }).join('');   // 683차: 종전 relCardsHtml(L, r.storage_id, row.items || [], 20, { lib: lib.id, key: it.key })   // ★ (2026-12-15 14:46, 609차 펜닐 제보·화면 '작품 상세 배우 출연 작품에 같은 작품인데 회차대로 나옴') 회차는 한 장(20장까지)
        // ★ (2026-12-11 13:07, 522차 펜닐 요청 '시리즈도 주연 배우 나오는 것처럼') 시리즈 줄에는 이 작품도 들어 있음 — 지금 보는 작품 표시
        const curHref = '#/item/' + lib.id + '/' + encodeURIComponent(it.key);   // ★ (2026-12-11 13:59, 524차) 다른 라이브러리에 같은 열쇠가 있을 수 있어 라이브러리까지 맞춰 봄
        box.querySelectorAll('.mx-relstrip a.mx-card').forEach((a) => { if (a.getAttribute('href') === curHref) { a.classList.add('mx-relcur'); a.setAttribute('aria-current', 'page'); } });
        box.onclick = (e) => {   // ★ (2026-12-19 15:42, 683차 펜닐 요청 '상세의 시리즈·제작사·레이블 줄이 몇 개 보이는지 — 개수 표시, 좌우가 많으면 느리니 더 보기 눌러서 늘어나게') '더 보기' — 20장 더(받아 둔 것) · 다 보이면 끝 칸이 '모두 보기'(더 남았을 때) 또는 사라짐
            const b = e.target && e.target.closest ? e.target.closest('[data-rmore]') : null;
            if (!b || !box.contains(b)) return;
            e.preventDefault();
            const q = RS[Number(b.dataset.rmore)];
            if (!q) return;
            const strip = b.parentNode, next = q.gs.slice(q.shown, q.shown + RPER);
            b.insertAdjacentHTML('beforebegin', relCardsHtml(L, r.storage_id, null, Infinity, cur0, next));
            q.shown += next.length;
            strip.querySelectorAll('a.mx-card').forEach((a) => { if (a.getAttribute('href') === curHref && !a.classList.contains('mx-relcur')) { a.classList.add('mx-relcur'); a.setAttribute('aria-current', 'page'); } });
            const nt = relMoreTile(Number(b.dataset.rmore));
            if (nt) b.outerHTML = nt; else b.remove();
            if (strip._mxPager) strip._mxPager();   // 아래 점(쪽 수) 다시
        };
    }
    // ★ (2026-12-11 13:59, 524차 펜닐 요청 '클릭해서 다른 라이브러리로 못 넘어가나' · 펜닐 결정: 모든 라이브러리) 카드마다 그 작품의 라이브러리(_lib·_sid·_type)로 — 누르면 그 라이브러리 상세로
    // ★ (2026-12-15 14:46, 609차 펜닐 제보·화면 '작품 상세 배우 출연 작품에 같은 작품인데 회차대로 나옴')
    //   같은 작품 회차(grpKey — 목록·홈과 같은 기준, 라이브러리마다)는 한 장(N편 표시) · 누르면 첫 회차 상세(아래 회차 목록) · 지금 보는 회차가 든 묶음은 지금 작품 표시
    function relGroups(L, items) {
        grpMark(items);   // ★ (2026-12-19 10:27, 674차)
        const seen = new Map(), out = [];
        items.forEach((x) => { const k = grpKey(x); if (!k) { out.push([x]); return; } const gk = (x._lib || L.id) + '|' + k; if (seen.has(gk)) { seen.get(gk).push(x); return; } const g = [x]; seen.set(gk, g); out.push(g); });
        return out;
    }
    function relCardsHtml(L, sid, items, max, cur, groups) {
        return (groups || relGroups(L, items)).slice(0, max).map((g) => {
            if (g.length < 2) return relCard(L, sid, g[0]);
            const x = g[0], lib2 = x._lib ? { id: x._lib, type: x._type || L.type } : L, eps = g.slice().sort(epCmp), f = eps[0];
            let h = grpCardHtml(lib2, x._sid || sid, { eps, title: f.file_title !== undefined ? f.title : (f.es || f.title), year: (eps.find((e) => e.year) || {}).year || '', path: f.path, poster: f.poster, tposter: f.tposter, mposter: f.mposter, cframe: f.cframe });
            if (cur && String(lib2.id) === String(cur.lib) && g.some((e) => e.key === cur.key)) h = h.replace('class="mx-card mx-grpcard"', 'class="mx-card mx-grpcard mx-relcur" aria-current="page"');
            return h;
        }).join('');
    }
    const relCard = (L, sid, x) => cardHtml(x._lib ? { id: x._lib, type: x._type || L.type } : L, x._sid || sid, x);
    async function viewRel(seq, libId, kind, val) {
        main.innerHTML = '<div class="mx-loading"><div class="mx-spin"></div></div>';
        const r = await api('media_rel_list', { lib: libId, kind, name: val });
        if (seq !== S.renderSeq) return;
        if (!r || !r.success) return showError((r && r.error) || T('mx_not_found'));
        renderChrome();
        const lib = r.lib;
        const im = kind === 'a' ? relImg(r.img, 'w185') : '';
        const rgs = relGroups(lib, r.items || []), rn = Math.max(0, Number(r.n || 0) - ((r.items || []).length - rgs.length));   // ★ (2026-12-15 14:46, 609차 펜닐 제보·화면 '작품 상세 배우 출연 작품에 같은 작품인데 회차대로 나옴') 모아 보기도 회차는 한 장 · 편수도 묶은 수로
        // ★ (2026-12-16 14:52, 625차 펜닐 요청 '출연 작품·시리즈 줄에 보이는 작품이 적은데 — 이 서버 라이브러리 기준으로 찾은 것이라고 표시해야 왜 적은지 앎') 모아 보기 편수 옆에도
        // ★ (2026-12-20 18:34, 709차 펜닐 요청 '배우 출연 작품 모두 보기에서 위 라이브러리 버튼을 누르면 상세의 라이브러리 버튼처럼 라이브러리로 감 — 해당 상세 화면으로 가는 게 맞음')
        //   상세 '모두 보기'로 들어온 모아 보기면(이 주소와 적어 둔 주소가 같음 — 여기서 작품을 눌렀다 뒤로 와도 그대로) 위 버튼은 그 작품 제목·그 상세로. 주소를 바로 열었거나 새로고침이면 종전처럼 라이브러리
        const relSame = (a, b) => { try { return decodeURIComponent(String(a)) === decodeURIComponent(String(b)); } catch (e) { return String(a) === String(b); } };
        S.relBack = S.relFrom && relSame(S.relFrom.rel, location.hash) ? S.relFrom : null;
        main.innerHTML = '<div class="mx-dtop"><button type="button" class="mx-btn" data-act="back">' + ico('back') + esc(S.relBack ? (S.relBack.title || T('mx_back')) : lib.name) + '</button></div>'   // 709차: 종전 esc(lib.name) · 710차: 상세로 가는데 제목이 비면 '뒤로'(종전 709차 S.relBack && S.relBack.title ? S.relBack.title : lib.name)
            + '<div class="mx-top mx-reltop">'
            + (kind === 'a' ? '<span class="mx-face mx-relface" data-i="' + esc(String(r.name || '').slice(0, 1)) + '" style="background:hsl(' + hue(r.name || '') + ' 25% 28%)">' + (im ? '<img alt="" onerror="this.parentNode.textContent=this.parentNode.dataset.i" src="' + esc(im) + '">' : esc(String(r.name || '').slice(0, 1))) + '</span>' : '')
            + '<div class="mx-relname"><span class="mx-sub">' + esc(relLabel(kind)) + '</span><h1>' + esc(r.name) + '</h1><span class="mx-sub">' + esc(T(lib.type === 'tv' ? 'mx_items_tv' : 'mx_items', { n: rn.toLocaleString() }) + ' · ' + T('mx_rel_local')) + '</span></div></div>'
            + '<div class="mx-libbody">' + ((r.items || []).length ? '<div class="mx-grid' + (lib.type === 'home' ? ' wide' : '') + '">' + relCardsHtml(lib, r.storage_id, r.items, Infinity, null, rgs) + '</div>' : '<div class="mx-msg" style="flex:1">' + esc(T('mx_no_result')) + '</div>') + '</div>';
        toTop(seq);   // ★ (2026-12-13 16:07, 581차 펜닐 제보 '휴대폰 세로에서 상세의 다른 배우 출연 작품·제작사·시리즈를 눌러도 맨 위로 안 감(대부분)') 모아 보기도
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
                const img = e.thumb ? thumbUrl(sid, e.thumb, 400) + '&bg=1' : '';   // ★ (2026-12-19 02:49, 672차) 회차 목록 그림 파일 — 크기 400 그대로(카드 160×90·120×68 에 충분), &bg=1 로 웹하드 '썸네일 크기' 설정에 줄지 않게(재현: 설정 200 → 200×113 을 아이패드 1.60배·아이폰 1.80배)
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
            sc.onload = () => { if (window.Hls && window.fsHlsStart) fsHlsStart.tune(window.Hls); return window.Hls ? ok(window.Hls) : bad(new Error('hls')); };   // 737차 tune — 변환 목록 다시 묻기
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
        S.lastPlay = { lib: String(libId), key: String(key), file: String(file || '') };   // ★ (2026-12-20 18:41, 709차 펜닐 요청 '홈 이어보기에서 동영상을 보고 뒤로 가기를 눌렀을 때 어떤 것을 보았는지 선택 테두리가 없음') 무엇을 재생했는지(홈 이어 보기 표시용)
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
            //   ★ (2026-12-11 09:29, 517차 펜닐 요청 '미디어에서 동영상 재생 시 하단에 제목 및 파일명이 나오는데 안 나오게 · 모바일 세로 모드일 때 플레이어를 가운데로') 플레이어 아래 제목·파일 이름(.mx-pinfo)은 뺌 — 제목은 플레이어 위 줄(.mx-ptitle)에 그대로. 아래는 회차·같은 작품 목록이 있을 때만
            //   ★ (2026-12-08 13:32, 467차 펜닐 요청 — 웹하드로 넘어가는 단추 없앰) [웹하드 플레이어로 열기] 뺌
            + (list.length > 1 ? '<section class="mx-pafter"><h2 class="mx-h2">' + esc(it.is_series ? T('mx_col_eps') : T('mx_same_item')) + '</h2><div class="mx-plist">'
                + list.map((x) => '<a class="mx-ep' + (x.path === file ? ' on' : '') + '" href="' + esc(playHref(lib.id, it.key, x.path)) + '"' + (x.path === file ? ' aria-current="true"' : '') + '>'
                    + posterHtml(sid, { title: x.title, path: x.path }, { wide: true, img: x.thumb ? thumbUrl(sid, x.thumb, 400) + '&bg=1' : '' })   /* ★ (2026-12-19 02:49, 672차) 재생 화면 목록 회차 그림도 같은 이유로 &bg=1(크기 400 그대로) */
                    + '<span class="mx-et"><b>' + esc(x.title) + '</b><span>' + esc(x.size ? fmtSize(x.size) : baseName(x.path)) + '</span></span></a>').join('') + '</div></section>' : '');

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
        // ★ (2026-12-25 16:44, 737차 펜닐 제보 '탐색기·미디어 동영상이 처음 잠깐 재생되었다가 로딩 중처럼 되었다가 재생됨 — 준비한 뒤 계속 재생되어야')
        //   hls.js 로 재생할 때(원본 스트리밍·변환) 첫 조각이 오면 잠깐 세워 두고(E.hold — 화면은 '로딩 중' 그대로) 이어서 재생될 만큼 받은 뒤 시작. play() 를 먼저 부르는 것은 종전 그대로(아이폰은 누른 직후의 play 만 허락)
        function holdStart() {
            if (!E.hold || !E.hls || !window.fsHlsStart || v.paused) { E.hold = null; drawPlay(); return; }
            const tok = E.hold;
            v.pause(); busy(true);
            fsHlsStart.wait(v, E.mode === 'hls' ? { h: E.hls } : {}, () => !E.dead && E.hold === tok, () => { E.hold = null; v.play().catch(() => { busy(false); drawPlay(); }); });
        }
        async function startDirect(at) {   // 일반 재생(원본 파일 그대로)
            E.hold = null;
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
            E.hold = {};   // 737차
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
            E.hold = {};   // 737차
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
            const paused = v.paused && !E.hold;   // 737차: 시작 준비로 잠깐 세운 동안은 재생 중 모양
            const html = paused ? XPLAY : XPAUSE;
            $('#mx-ptoggle').innerHTML = html;
            $('#mx-ptoggle').setAttribute('aria-label', T(paused ? 'mx_play' : 'mx_pause'));
            $('#mx-pbig').innerHTML = html;
            box.classList.toggle('paused', paused);
            box.classList.toggle('prep', !!E.hold);   // 737차: 시작 준비 중엔 가운데 큰 단추를 숨겨 '로딩 중' 표시와 겹치지 않게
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
            holdStart();   // 737차
        });
        on(v, 'timeupdate', drawTime);
        on(v, 'play', drawPlay);
        on(v, 'pause', () => { drawPlay(); saveProgress(false); });
        on(v, 'waiting', () => busy(true));
        on(v, 'playing', () => { busy(false); setMsg(''); if (!E.startAt) E.canSave = true; });   // 이어 볼 자리로 옮긴 뒤(startAt 을 쓴 뒤)부터 저장
        on(v, 'canplay', () => { if (!E.hold) busy(false); });   // 737차: 시작 준비 중엔 '로딩 중' 그대로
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
            if (p === 'toggle' && E.hold) { E.hold = null; v.pause(); busy(false); drawPlay(); }   // 737차: 시작 준비 중에 누르면 멈춤
            else if (p === 'toggle') { v.paused ? v.play().catch(() => {}) : v.pause(); }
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
            if (k === ' ' || c === 'Space' || c === 'KeyK') { e.preventDefault(); if (e.repeat) return; if (E.hold) { E.hold = null; v.pause(); busy(false); drawPlay(); return; } /* 737차 */ v.paused ? v.play().catch(() => {}) : v.pause(); }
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
            // ★ (2026-12-19 15:45, 683차 시험 재현 — 관련 줄 '더 보기'로 카드가 늘면 휴대폰 점이 66개(약 920px)가 되어 화면(390px)을 넘고 페이지 전체가 730px 폭으로 축소됨)
            //   15쪽 넘으면 점 대신 '지금 쪽 / 전체 쪽' 글자(눌러 넘기기는 손가락·끌기 그대로). 15쪽 이하는 종전 점 그대로
            if (G.pages > 15) { dots.classList.add('mx-dtxt'); dots.textContent = (cur + 1) + ' / ' + G.pages; return; }
            if (dots.classList.contains('mx-dtxt')) { dots.classList.remove('mx-dtxt'); dots.textContent = ''; }
            if (dots.children.length !== G.pages) dots.innerHTML = Array.from({ length: G.pages }, (_, i) => '<button type="button" data-pg="' + i + '" aria-label="' + (i + 1) + ' / ' + G.pages + '"></button>').join('');
            Array.prototype.forEach.call(dots.children, (b, i) => { b.classList.toggle('on', i === cur); b.setAttribute('aria-current', i === cur ? 'true' : 'false'); });
        };
        const go = (i, smooth) => { cur = Math.max(0, Math.min(G.pages - 1, i)); strip.scrollTo({ left: posOf(cur), behavior: smooth === false ? 'auto' : 'smooth' }); draw(); };
        const pageAt = () => (strip.scrollLeft >= G.max - 2 && G.max > 0) ? G.pages - 1 : Math.round(strip.scrollLeft / (G.per * G.step));
        // ★ (2026-12-14 21:16, 587차 펜닐 요청 '미디어·음악 좌우 스크롤이 부드럽게 되어야 하는데 몇 개 단위씩 한 번에 넘어감')
        //   재현: 마우스로 120px 끌면 한 쪽(카드 4개, 664px)으로 튀고, 터치패드로 조금 밀어도 한 쪽씩 넘어감(418차 '쪽 넘김') →
        //   손가락(휴대폰)·터치패드·Shift+휠은 브라우저 기본 가로 스크롤(손 따라 부드럽게·관성), 마우스로 끌면 손 따라 움직이고 놓으면 미끄러지다 멈춤(쪽에 맞추지 않음).
        //   아래 점은 지금 보이는 자리 표시·누르면 그 쪽으로 부드럽게(종전대로). 창 크기가 바뀌어도 보던 자리 그대로
        const relayout = () => { G = geo(); if (strip.scrollLeft > G.max) strip.scrollLeft = G.max; cur = Math.min(pageAt(), G.pages - 1); draw(); };
        let glide = 0;
        const stopGlide = () => { if (glide) { cancelAnimationFrame(glide); glide = 0; } };
        strip._mxPager = relayout;
        relayout();
        if (pagerRO) pagerRO.observe(strip);
        pagerSet.add(strip);
        strip.addEventListener('scroll', () => { if (drag && drag.on) return; const p = pageAt(); if (p !== cur) { cur = p; draw(); } }, { passive: true });
        dots.addEventListener('click', (e) => { const b = e.target.closest('[data-pg]'); if (b) go(Number(b.dataset.pg)); });
        strip.addEventListener('dragstart', (e) => e.preventDefault());   // 그림·링크를 끌어 옮기는 브라우저 기본 동작 대신 넘기기
        strip.addEventListener('pointerdown', (e) => {
            stopGlide();
            if (e.pointerType !== 'mouse' || (e.button !== undefined && e.button !== 0) || G.pages <= 1) return;   // ★ (2026-12-14 21:16, 587차) 손가락·펜은 브라우저 기본 스크롤
            drag = { x: e.clientX, y: e.clientY, s: strip.scrollLeft, id: e.pointerId, on: false, vx: 0, lx: e.clientX, lt: performance.now() };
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
            const t = performance.now(), dt = t - drag.lt;   // ★ (2026-12-14 21:16, 587차) 놓을 때 미끄러질 빠르기(최근 움직임)
            if (dt > 0) { drag.vx = 0.7 * ((e.clientX - drag.lx) / dt) + 0.3 * drag.vx; drag.lx = e.clientX; drag.lt = t; }
        });
        const end = (e) => {
            if (!drag || e.pointerId !== drag.id) return;
            const d = drag;
            drag = null;
            if (!d.on) return;
            strip.classList.remove('drag');
            strip._mxDragAt = Date.now();
            { const p0 = pageAt(); if (p0 !== cur) { cur = p0; draw(); } }   // ★ (2026-12-20 00:34, 684차 펜닐 제보·화면 '좌우 스크롤 끝까지 했는데 점 표시가 제대로 안 움직임') 재현: 마우스로 끌어 끝까지 가면 스크롤 622/622 인데 켜진 점 1/3 — 끄는 동안 점 계산을 건너뛰고(587차), 놓은 뒤 미끄러짐이 없거나 이미 끝이면 스크롤 이벤트가 더 없어 그대로 남았음 → 놓을 때 한 번 다시
            // ★ (2026-12-14 21:16, 587차) 쪽에 맞추지 않고 놓은 빠르기로 잠깐 미끄러지다 멈춤(멈춘 채 놓으면 그 자리)
            let v = (performance.now() - d.lt > 80) ? 0 : -d.vx * 16;   // 화면 한 틀(16ms)에 움직일 px
            const step = () => { v *= 0.92; if (Math.abs(v) < 0.5) { glide = 0; return; } const b = strip.scrollLeft; strip.scrollLeft = b + v; if (strip.scrollLeft === b) { glide = 0; return; } glide = requestAnimationFrame(step); };
            if (Math.abs(v) >= 0.5) glide = requestAnimationFrame(step);
        };
        strip.addEventListener('pointerup', end);
        strip.addEventListener('pointercancel', end);
        strip.addEventListener('wheel', stopGlide, { passive: true });   // ★ (2026-12-14 21:16, 587차) 터치패드 가로 밀기·Shift+휠은 브라우저 기본 가로 스크롤(밀린 만큼) — 종전엔 0.45초마다 한 쪽씩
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
        if (parts[0] === 'rel' && parts[1] && parts[2] && parts[3]) { let v = parts.slice(3).join('/'); try { v = decodeURIComponent(v); } catch (e) {} return { name: 'rel', lib: parts[1], kind: parts[2], val: v }; }   // ★ (2026-12-11 10:28, 519차 펜닐 요청 '배우의 다른 작품·시리즈 연동이 자동으로 · 정보 고치기 시리즈 검색 · 다른 작품 항목' · 펜닐 결정: 배우 화면으로 이동·같은 시리즈/배우/제작사·레이블·같은 라이브러리만) 배우·시리즈·제작사·레이블 모아 보기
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
        main.classList.remove('mx-selmode');   // ★ (2026-12-11 08:20, 516차 재점검 재현) 라이브러리 [선택] 중 다른 화면으로 가면 홈 카드에도 선택 동그라미가 남았음(515차)
        playerLeave();   // 재생 화면을 떠나면 이어 보기 저장·변환 멈춤
        const r = parseRoute();
        main.classList.remove('mx-hasbg'); main.style.removeProperty('--mx-bgu');   // ★ (2026-12-14 21:35, 588차 펜닐 제보·화면 '상세 배경을 위쪽만·화면 전체로 할 때 그림이 잘림 — 다른 프로그램(Emby·Jellyfin)과 많이 다름') 화면 전체 배경(이어 붙인 그림)은 상세에서만
        if (r.name !== 'rel' && r.name !== 'item' && r.name !== 'play') S.relFrom = null;   // ★ (2026-12-20 18:37, 709차 펜닐 요청 '배우 출연 작품 모두 보기에서 위 라이브러리 버튼 — 해당 상세 화면으로 가는 게 맞음') 상세·모아 보기·재생 밖으로 가면 '모아 보기에 온 상세' 기록을 지움
        S.prevRoute = S.route;   // ★ (2026-12-13 16:25, 583차) 바로 전 화면 — 상세 [뒤로] 가 라이브러리에서 바로 왔는지 볼 때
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
        else if (r.name === 'item') { window.scrollTo(0, 0); viewItem(seq, r.lib, r.key); }   // ★ (2026-12-13 16:07, 581차 펜닐 제보 '휴대폰 세로에서 상세의 다른 배우 출연 작품·제작사·시리즈를 눌러도 맨 위로 안 감(대부분)') 다른 화면처럼 읽기 전에도
        else if (r.name === 'rel') { window.scrollTo(0, 0); viewRel(seq, r.lib, r.kind, r.val); }   // ★ (2026-12-11 10:28, 519차 펜닐 요청 '배우의 다른 작품·시리즈 연동이 자동으로 · 정보 고치기 시리즈 검색 · 다른 작품 항목' · 펜닐 결정: 배우 화면으로 이동·같은 시리즈/배우/제작사·레이블·같은 라이브러리만)
        else if (r.name === 'play') { window.scrollTo(0, 0); viewPlay(seq, r.lib, r.key, r.file, !!r.fromStart); }
        else { window.scrollTo(0, 0); viewHome(seq); }
    }

    // ★ (2026-12-21 13:32, 716차 펜닐 요청 '미디어 목록에서 선택 누를 때·안 누를 때 — 썸네일이 작으니 마우스 hover 나 터치 시 크게' · 선택 모드 터치는 '썸네일 누르면 크게')
    //   목록 보기 줄의 작은 썸네일(.mx-tr .mx-tthumb — 32×48)을 크게 띄움. 화면 어디의 목록 줄이든(라이브러리·찾기 결과) 같음.
    //   마우스: 썸네일에 올리면 옆에 크게, 벗어나면 닫힘 — 누르는 동작은 종전 그대로(선택 모드면 선택, 아니면 아무 일 없음).
    //   터치·펜: 썸네일을 누르면 크게(선택 모드도 — 썸네일 칸만, 줄의 다른 곳은 종전대로 선택), 같은 썸네일을 다시 누르거나 다른 곳을 누르거나 스크롤·화면 이동하면 닫힘.
    //   큰 그림은 줄의 data-big(포스터 보기 카드와 같은 주소), 안 열리면 줄의 작은 그림으로. 띄운 그림은 눌리지 않음(pointer-events: none).
    const TB = { el: null, th: null, ptr: '', timer: 0 };   // ★ (2026-12-21 14:11, 717차) timer — 0.15초 기다림 · 종전: { el: null, th: null, ptr: '' }
    function tbPlace() {
        if (!TB.el || TB.el.hidden || !TB.th) return;
        if (!TB.th.isConnected) { tbHide(); return; }
        const r = TB.th.getBoundingClientRect(), vw = window.innerWidth, vh = window.innerHeight, bi = TB.el.firstChild;
        const ratio = bi.dataset.ok === '1' && bi.naturalWidth > 0 && bi.naturalHeight > 0 ? bi.naturalHeight / bi.naturalWidth : 1.5;   // 열리기 전엔 포스터 비율(2:3) — 바로 전 그림 비율을 쓰지 않게 ok 표시
        let w = ratio < 1 ? Math.min(300, vw * .7) : Math.min(200, Math.max(120, vw * .5)), h = w * ratio;   // 가로 그림(장면)은 넓게, 세로(포스터)는 200
        const maxH = Math.min(300, vh - 16); if (h > maxH) { h = maxH; w = h / ratio; }
        let left = r.right + 8; if (left + w > vw - 8) left = Math.max(8, r.left - 8 - w);
        const top = Math.max(8, Math.min(vh - h - 8, r.top + r.height / 2 - h / 2));
        TB.el.style.cssText = 'left:' + Math.round(left) + 'px;top:' + Math.round(top) + 'px;width:' + Math.round(w) + 'px;height:' + Math.round(h) + 'px';
    }
    function tbShow(th) {
        const im = th.querySelector('img'); if (!im) return;
        const small = im.currentSrc || im.getAttribute('src') || '', big = im.dataset.big || small;
        if (!big) return;
        if (!TB.el) { TB.el = document.createElement('div'); TB.el.className = 'mx-tbig'; TB.el.setAttribute('aria-hidden', 'true'); TB.el.hidden = true; TB.el.appendChild(document.createElement('img')); document.body.appendChild(TB.el); }
        const bi = TB.el.firstChild;
        TB.th = th; TB.el.hidden = false;
        if (bi.dataset.want !== big) {
            bi.dataset.want = big;
            bi.dataset.ok = '';
            bi.onload = () => { bi.dataset.ok = '1'; tbPlace(); };
            bi.onerror = () => { if (small && bi.getAttribute('src') !== small) bi.src = small; else { bi.dataset.want = ''; tbHide(); } };   // 큰 그림이 안 열리면 작은 그림으로, 그것도 안 되면 닫음(빈 상자 남지 않게)
            bi.src = big;
        }
        tbPlace();
    }
    function tbHide() { clearTimeout(TB.timer); TB.timer = 0; if (TB.el) TB.el.hidden = true; TB.th = null; }   // ★ (2026-12-21 14:11, 717차) 기다리던 띄우기도 취소 · 종전: { if (TB.el) TB.el.hidden = true; TB.th = null; }
    document.addEventListener('pointerdown', (e) => { TB.ptr = e.pointerType || ''; if (TB.th && !(e.target.closest && TB.th.contains(e.target))) tbHide(); }, true);
    document.addEventListener('pointerover', (e) => {
        if (e.pointerType !== 'mouse' || !e.target.closest) return;
        const th = e.target.closest('.mx-tr .mx-tthumb');
        // ★ (2026-12-21 14:11, 717차 716차 점검 제안 '마우스로 훑고 지나가면 줄마다 큰 그림 요청' → 펜닐 '알아서 안전하게') 0.15초 멈췄을 때만 띄움(재현: 20줄을 0.7초에 훑으면 큰 그림 20건)
        //   종전: if (th && th !== TB.th && main.contains(th)) tbShow(th);
        if (th && th !== TB.th && main.contains(th)) { clearTimeout(TB.timer); TB.timer = setTimeout(() => { TB.timer = 0; if (th.isConnected && th.matches(':hover')) tbShow(th); }, 150); }
    });
    // ★ (2026-12-21 14:11, 717차) 벗어나면 기다리던 띄우기도 취소 · 종전: if (e.pointerType === 'mouse' && TB.th && !(e.relatedTarget && TB.th.contains(e.relatedTarget))) tbHide();
    document.addEventListener('pointerout', (e) => {
        if (e.pointerType !== 'mouse') return;
        if (TB.timer && e.target.closest) { const th0 = e.target.closest('.mx-tr .mx-tthumb'); if (th0 && !(e.relatedTarget && th0.contains(e.relatedTarget))) { clearTimeout(TB.timer); TB.timer = 0; } }
        if (TB.th && !(e.relatedTarget && TB.th.contains(e.relatedTarget))) tbHide();
    });
    document.addEventListener('click', (e) => {   // 잡기 단계 — 터치로 썸네일을 누르면 크게만(선택 모드의 줄 선택 main.onclick 까지 가지 않음)
        if (TB.ptr !== 'touch' && TB.ptr !== 'pen') return;
        const th = e.target.closest ? e.target.closest('.mx-tr .mx-tthumb') : null;
        if (!th || !main.contains(th) || !th.querySelector('img')) return;
        e.preventDefault(); e.stopPropagation();
        if (TB.th === th) tbHide(); else tbShow(th);
    }, true);
    window.addEventListener('scroll', () => { if (TB.th || TB.timer) tbHide(); }, { capture: true, passive: true });   // 717차: 기다리는 중에도 취소 · 종전: if (TB.th)
    window.addEventListener('resize', () => { if (TB.th || TB.timer) tbHide(); });   // 717차 · 종전: if (TB.th)
    window.addEventListener('hashchange', () => tbHide());

    // 공통 단추(main.onclick 은 라이브러리 화면이 쓰므로 문서 단위로)
    document.addEventListener('click', (e) => {
        // ★ (2026-12-20 18:37, 709차 펜닐 요청 '배우 출연 작품 모두 보기에서 위 라이브러리 버튼 — 해당 상세 화면으로 가는 게 맞음')
        //   상세에서 모아 보기(#/rel/… — 관련 줄 제목 옆·끝 칸 '모두 보기', 위쪽 배우 얼굴 등)를 누르면 어느 상세에서 왔는지 적어 둠 → 모아 보기 위 버튼이 그 상세로(viewRel·아래 'back').
        //   누를 때만 적음(모아 보기에서 작품을 눌렀다 뒤로 돌아온 것은 그대로). 홈·라이브러리 등 다른 화면으로 가면 지움(route)
        const relA = e.target.closest ? e.target.closest('a[href^="#/rel/"]') : null;
        // ★ (2026-12-20 18:52, 710차 709차 재점검 재현) 상세 제목이 로고 그림(titleHtml — <h1><img alt="제목"></h1>)이면 글자가 비어 버튼이 라이브러리 이름인데 누르면 상세로 갔음
        //   (재현: 제목을 로고 그림으로 바꿔 넣고 모두 보기 → 버튼 '애니고르기' → 누르면 #/item/…) → 글자가 없으면 그림의 alt(제목), 그래도 없으면 '뒤로'(viewRel).
        //   종전 title: String(((main.querySelector('.mx-dhead h1') || {}).textContent) || '').trim()
        const relH1 = main.querySelector('.mx-dhead h1'), relImgT = relH1 && relH1.querySelector('img[alt]');
        if (relA && S.route && S.route.name === 'item' && main.contains(relA)) S.relFrom = { rel: relA.getAttribute('href'), hash: '#/item/' + S.route.lib + '/' + encodeURIComponent(S.route.key), title: String((relH1 && relH1.textContent.trim()) || (relImgT && relImgT.getAttribute('alt')) || '').trim() };
        const a = e.target.closest('[data-act]');
        if (!a) return;
        const act = a.dataset.act;
        if (act === 'back') {
            e.preventDefault();
            // ★ (2026-12-07 23:45, 445차 펜닐 제보) 음악 앨범·아티스트 화면은 그 라이브러리로(보던 탭·폴더·스크롤 그대로) — 종전엔 브라우저 뒤로가기라 다른 앨범을 여러 번 눌러 들어오면 앨범을 하나씩 되짚었음. 영화·TV 상세는 종전대로
            if (S.route && (S.route.name === 'album' || S.route.name === 'artist') && S.route.lib) location.hash = '#/lib/' + S.route.lib;
            // ★ (2026-12-20 18:34, 709차 펜닐 요청 '배우 출연 작품 모두 보기에서 위 라이브러리 버튼을 누르면 상세의 라이브러리 버튼처럼 라이브러리로 감 — 해당 상세 화면으로 가는 게 맞음') 상세 '모두 보기'로 들어온 모아 보기는 그 상세로 — 바로 전 화면이 그 상세면 뒤로(보던 자리 그대로), 아니면 그 상세 주소로
            else if (S.route && S.route.name === 'rel' && S.relBack && S.relBack.hash) { if (S.cameFromApp && S.prevRoute && S.prevRoute.name === 'item' && ('#/item/' + S.prevRoute.lib + '/' + encodeURIComponent(S.prevRoute.key)) === S.relBack.hash) history.back(); else location.hash = S.relBack.hash; }
            else if (S.cameFromApp && S.prevRoute && S.prevRoute.name === 'lib' && String(S.prevRoute.id) === String(S.route && S.route.lib)) history.back();   // ★ (2026-12-13 16:25, 583차 펜닐 제보 '상세 위 뒤로 단추는 그 라이브러리로 가야 하는데, 출연 작품·제작자·시리즈를 누른 다음엔 브라우저 뒤로처럼 됨')
            else { if (S.route && S.route.name === 'item' && S.route.key) S.libFocus = { lib: String(S.route.lib), key: S.route.key }; location.hash = '#/lib/' + (S.route && S.route.lib); }   // ★ (2026-12-20 14:43, 698차 펜닐 요청 '상세에서 자기 라이브러리로 가는 단추 — 라이브러리 처음으로 가지 말고 그 작품이 있는 포스터/목록 자리로 — 어느 쯤인지 알 수 있게') 그 작품 자리로(아래 viewLib) — 종전: location.hash = '#/lib/' + … 만(맨 처음)   //   재현: 상세 → 배우·제작사·시리즈·관련 작품 → 상세에서 [‹ 라이브러리] 를 누르면 history.back() 이라 바로 전 화면(모아 보기·앞 작품)으로 감 → 바로 전이 그 라이브러리일 때만 뒤로(기록이 쌓이지 않게), 아니면 그 라이브러리로(보던 자리·폴더·찾기 그대로)
        }
        else if (act === 'retry') route();
        else if (act === 'manage') openManage();
        else if (act === 'edit-info') openEdit();   // ★ (2026-12-10 13:02, 508차 펜닐 요청 '정보 고치기')
    });
    $('#mx-btn-manage').addEventListener('click', () => openManage());
    // ★ (2026-12-14 21:35, 588차 펜닐 제보·화면 '상세 배경을 위쪽만·화면 전체로 할 때 그림이 잘림 — 다른 프로그램(Emby·Jellyfin)과 많이 다름') 상세 배경 그림(미디어 .mx-backdrop · 음악 배경 그림 파일 .mu-bg[data-fan])이 열리면 그 주소를 화면 전체 배경(이어 붙이기)에 — 흐리게 깐 포스터·음악 앨범 그림은 빼고
    const BGI = '.mx-dhead > .mx-backdrop', BGS = '.mx-dhead > .mx-backdrop:not(.blur)';   // ★ (2026-12-14 22:46, 591차 펜닐 요청 '음악은 원래대로 — 안 맞네') 음악은 빼고(588차 전으로) · ★ (2026-12-14 22:32, 590차 펜닐 제보 '전체(화면 꽉 채움)은 그림이 위부터여야 하는데 위가 잘림 · 음악은 미디어랑 다르게 되나 봄') 음악은 앨범 그림을 깔아도 미디어와 같게(종전: 배경 그림 파일만)
    const bgOff = () => { main.classList.remove('mx-hasbg', 'mx-bgsoftm', 'mx-bgrep'); main.style.removeProperty('--mx-bgu'); };   // 663차: 휴대폰 흐림·고정 이어 붙이기 표시도 지움
    // ★ (2026-12-18 00:27, 649차 펜닐 요청 '미디어 상세 배경 밝기·선명도·흐림 % 조정' · 펜닐 결정: 공통 설정 안 [상세 배경 ›] · 흐림은 모든 배경 · 밝기 하나 · 미디어만)
    //   밝기 op(%)·흐림 bl(%)을 CSS 변수로 — null 이면 변수를 지워 CSS 기본(종전 모양). 흐림 100% = 24px(종전 표지 배경). 진짜 배경·표지로 만든 배경·이어 붙이기에 같은 값
    function bgAdj(op, bl, dk) {
        const st = document.documentElement.style;
        if (op == null) { st.removeProperty('--mx-bgo'); st.removeProperty('--mx-bgob'); } else { st.setProperty('--mx-bgo', String(op / 100)); st.setProperty('--mx-bgob', String(op / 100)); }
        //   ★ (2026-12-18 13:56, 656차 펜닐 제보·화면 '상세 배경이 PC 기준 — 휴대폰 가로·세로 해상도별로 안 맞음 · 위쪽만·이어 붙이기·꽉 채움에 따라 글자가 안 보임 · 배경 그림이 없거나 이상하면 이미지 8(myComix)처럼' · 펜닐 결정: 글자 쪽만 어둡게 받침 · 이상한 배경 = 방향 다름·해상도 작음·세로 그림)
        //   글자 받침: 밝기를 기본(35%)보다 올렸을 때만 글자 뒤 어두운 막·글자 그림자 — 35% 이하·기본값이면 0(종전 모양 그대로). 85% 이상이면 가장 진하게
        const bs = op == null ? 0 : Math.max(0, Math.min(1, (op - 35) / 50));
        if (bs > 0) st.setProperty('--mx-bgs', bs.toFixed(2)); else st.removeProperty('--mx-bgs');
        document.documentElement.classList.toggle('mx-bgbr', bs > 0 && bgMob());   // 662차: 글자 받침도 휴대폰·태블릿만(PC 는 655)
        if (bl == null) { st.removeProperty('--mx-bgf'); st.removeProperty('--mx-bgfb'); } else { const f = bl > 0 ? 'blur(' + (bl * 0.24).toFixed(1) + 'px)' : 'none'; st.setProperty('--mx-bgf', f); st.setProperty('--mx-bgfb', f); }
        //   ★ (2026-12-18 23:50, 664차 펜닐 요청 '이어 붙이기·꽉 채움은 상세 배경 조정에서 가장 밝고 쨍함 ~ 어두운 막(위 15%→가운데 55%→아래 80%)까지 간단하면서 조정 가능하게 · 위쪽만은 제외')
        //   어두운 막(이어 붙이기·꽉 채움만 — 위쪽만 제외): 값이 있으면 두 방식 모두 꽉 채움의 막(위 15%→가운데 55%→아래 80%)을 그 % 세기로(0% 없음). 없으면 종전(이어 붙이기 없음 · 꽉 채움 100%)
        if (dk == null) st.removeProperty('--mx-bgdk'); else st.setProperty('--mx-bgdk', String(dk / 100));
        document.documentElement.classList.toggle('mx-bgdk', dk != null);
    }
    function bgLiveEnd() { if (S.bgLive) { S.bgLive = false; bgAdj(S.bgOp, S.bgBl, S.bgDk); } }   // 미리보기 끝 — 저장된 값으로 되돌림
    // ★ (2026-12-14 23:04, 592차 펜닐 요청 '알아서 안전하게 개선' — 591차 보고의 남은 것: 화면 꽉 채움 그림의 왼쪽이 왼쪽 메뉴에 가림) 왼쪽 메뉴 너비(PC 232 · 휴대폰 가로·태블릿 72 · 휴대폰 세로 0) — 꽉 채움 그림을 메뉴 오른쪽에만 깔려고(CSS --mx-ml)
    const sideW = () => { const l = Math.max(0, Math.round(main.getBoundingClientRect().left)); if (document.documentElement.style.getPropertyValue('--mx-ml') !== l + 'px') document.documentElement.style.setProperty('--mx-ml', l + 'px'); };
    sideW(); window.addEventListener('resize', sideW); if (window.ResizeObserver) new ResizeObserver(sideW).observe(main);
    // ★ (2026-12-18 13:56, 656차 펜닐 제보·화면 '상세 배경이 PC 기준 — 휴대폰 가로·세로 해상도별로 안 맞음 · 위쪽만·이어 붙이기·꽉 채움에 따라 글자가 안 보임 · 배경 그림이 없거나 이상하면 이미지 8(myComix)처럼' · 펜닐 결정: 글자 쪽만 어둡게 받침 · 이상한 배경 = 방향 다름·해상도 작음·세로 그림)
    //   이미지 8 방식(그림 전체를 가운데·위 기준으로 — 화면보다 크면 줄이고 작으면 늘리지 않음 · 남는 곳은 같은 그림을 흐리게 꽉 채움): .mx-dhead 에 mx-bgfit + 흐린 채움 그림(.mx-bdfill)
    //   ① 표지로 만든 배경(.blur — 배경 그림이 없음·연결 안 됨·배경이 깨짐)은 늘
    //   ② 진짜 배경 그림이 이상하면: 세로 그림을 가로 화면에 · 가로 그림을 세로 화면 전체(이어 붙이기·꽉 채움)에(위쪽만은 넓이에 맞춰 그림 전체가 보여 그대로) · 화면에 깔 때 2배 넘게 늘려야 할 만큼 작은 그림
    //   화면 크기: 전체는 상세 화면(왼쪽 메뉴 오른쪽 넓이 × 창 높이), 위쪽만은 위쪽 칸. 창 크기·휴대폰 방향이 바뀌면 다시 판단. 음악은 그대로(.mx-dhead 만)
    //   ★ (2026-12-18 14:44, 658차 점검 재현 — 휴대폰에서 주소창이 접히고 펼쳐질 때마다 창 높이가 바뀌어(664↔750) 657차 '이어 붙이기 반복'·656차 '꽉 채움 작은 그림' 판단이 경계에서 그때마다 뒤집힘(배경 모양이 스크롤할 때마다 바뀜)
    //   판단 높이는 주소창이 접힌 높이(100lvh — 모르는 브라우저는 0)와 지금까지 본 가장 큰 창 높이 중 큰 쪽 · 넓이가 바뀌면(방향 전환) 다시 셈 → 주소창이 오르내려도 판단이 그대로
    const bgVHs = { w: -1, h: 0 };
    function bgVH() {
        if (bgVHs.w !== window.innerWidth) {
            bgVHs.w = window.innerWidth; bgVHs.h = 0;
            try { const pr = document.createElement('div'); pr.style.cssText = 'position:fixed;top:0;left:0;width:1px;height:100lvh;visibility:hidden;pointer-events:none'; document.body.appendChild(pr); bgVHs.h = pr.offsetHeight || 0; pr.remove(); } catch (e) { bgVHs.h = 0; }
        }
        bgVHs.h = Math.max(bgVHs.h, window.innerHeight);
        return bgVHs.h;
    }
    //   ★ (2026-12-18 20:26, 662차 펜닐 지적 '배경 작업이 PC·모바일(세로)·모바일(가로) 분리가 되어야 하는데 PC 에 영향을 받아 버렸네 — PC 는 원복')
    //   656차~ 배경 작업(이미지 8 방식·글자 받침)은 휴대폰·태블릿(손가락 입력 — pointer: coarse)에서만. PC(마우스)는 655 그대로(창을 좁혀도 PC)
    function bgMob() { try { return window.matchMedia('(pointer: coarse)').matches; } catch (e) { return false; } }
    document.documentElement.classList.toggle('mx-mob', bgMob());   // 663차: 휴대폰·태블릿 전용 CSS 표시(html.mx-mob) — PC 는 없음
    function bgFitWant(im) {
        if (im.classList.contains('blur') && im.naturalWidth && im.naturalHeight) return true;   // ★ (2026-12-19 00:28, 665차 펜닐 제보·화면 'PC 에서 연결이 없어 자체 표지로 만든 배경이 너무 확대 — PC·모바일 가로세로·해상도별 확인' · 펜닐 결정: 안 B(그림 전체를 화면에 맞춰 가운데 + 양옆 흐림 — myComix 처럼) · PC·휴대폰·태블릿 모두)
        //   표지·썸네일로 만든 배경(.blur — 인터넷 배경 그림 없음)은 PC·휴대폰·태블릿 모두 이미지 8 방식: 그림 전체를 화면(위쪽만은 위쪽 칸)에 맞춰 가운데·위 기준(contain — 잘리지 않고 화면만큼만 확대) + 남는 곳 같은 그림 흐리게
        //   재현(664 · 400×400 썸네일 · 흐림 20%): PC 꽉 채움 3.0배(1946 넓이 화면이면 4.9배)·이어 붙이기 3.6배·위쪽만 3.0배 · 아이패드 2.0~2.8배 · 아이폰 가로 2.2배 — 그림 일부만 크게
        if (!bgMob()) return false;   // 662차: PC 는 이미지 8 방식 없음(655) — 665차: 표지·썸네일 배경은 위에서 먼저
        const nw = im.naturalWidth, nh = im.naturalHeight;
        if (!nw || !nh) return false;
        if (im.classList.contains('blur')) return false;   // (665차: 위에서 이미 true — 이 줄은 그림 크기를 모를 때만 닿음) ★ (2026-12-18 23:02, 663차 펜닐 제보·화면 7장(PC·아이패드 프로·아이패드 미니·아이폰 16 프로 맥스) 'PC 는 정상 · 모바일 세로가 제일 문제 · 태블릿·모바일 가로는 해상도에 맞게 · 밝기 100% 면 PC 는 원본 화질인데 다른 환경은 어두움 · 확대·특정 부위만 보이지 않게 꽉 채우거나 이어 붙이기 · 동영상 썸네일·AniList 배경 없음도 문제없이' · 펜닐 결정: 어두운 막 빼고 글자 그림자만 · 꽉 채움이 크게 잘리면 넓이 맞춤 그림을 고정해 아래로 이어 붙임 · 썸네일·표지는 TMDB 배경과 같은 꼴 + 흐림) 표지·썸네일로 만든 배경(.blur)은 이미지 8 방식 대신 TMDB 배경과 같은 꼴 + 흐림(bgApply 휴대폰 갈래) — 종전(656차): return true
        const b = document.body.classList, full = b.contains('mx-bgfull'), fix = full && b.contains('mx-bgfix');
        const hd = im.parentElement.getBoundingClientRect();
        const aw = full ? main.getBoundingClientRect().width : hd.width, ah = full ? bgVH() : hd.height;   // 658차: 창 높이 대신 bgVH(주소창이 접힌 높이)
        if (!aw || !ah) return false;
        const ar = nw / nh, aar = aw / ah;
        if (ar < 0.9 && aar > 1.1) return true;
        // ★ (2026-12-18 16:28, 661차 펜닐 지적 '이어 붙이기는 말 그대로 위에만 나오는 상태를 이어서 붙이는 것 — 늘리는 게 아니라') 세로 화면 이어 붙이기도 PC 처럼 넓이에 맞춘 그림을 그대로 이어 붙임(655 와 같음 — 이미지 8 방식·화면 높이로 키움 둘 다 안 함, 660차 bgTall 뺌) — 종전 두 줄: if (full && !fix && ar > 1.1 && aar < 0.9) return true;   // ★ (2026-12-18 16:04, 659차 펜닐 제보 '배경 가로 형태는 문제없는데 세로 화면은 전체로 해도 윗부분밖에 안 됨' · 펜닐 결정: 꽉 채움만 화면 꽉 · 이어 붙이기는 그림 전체 + 아래 흐림을 더 밝게) 가로 그림을 세로 화면에: 이어 붙이기만(꽉 채움은 655 처럼 화면 높이에 맞춰 확대 — 화면 꽉)
        //   if (full && !fix && aar < 0.9 && aw * nh / nw < ah) return true;   // ★ (2026-12-18 14:33, 657차 펜닐 요청 '알아서 개선' — 656차 남은 것: 휴대폰 세로에서 세로 그림을 이어 붙이기로 깔면 그림 높이(585px)마다 반복) 세로 화면 이어 붙이기에서 그림이 화면보다 짧으면(반복이 보임) — PC 가로 화면 이어 붙이기는 종전 그대로(588차)
        return false;   // 663차: 2배 넘게 늘려야 할 만큼 작은 그림도 이미지 8 방식 대신 같은 꼴 + 흐림(bgSoft) — 남는 이미지 8 방식은 세로 그림을 가로 화면에(위 한 줄)뿐 · 종전(656차): return (fix ? Math.max(aw / nw, ah / nh) : aw / nw) > 2;
    }
    function bgFit(im) {
        const hd = im.parentElement, on = bgFitWant(im);
        let f = hd.querySelector(':scope > .mx-bdfill');
        if (on) {
            const u = im.currentSrc || im.src;
            if (!f) { f = document.createElement('img'); f.className = 'mx-bdfill'; f.alt = ''; f.setAttribute('aria-hidden', 'true'); hd.insertBefore(f, im); }
            if (f.getAttribute('src') !== u) f.src = u;
        } else if (f) f.remove();
        hd.classList.toggle('mx-bgfit', on);
        return on;
    }
    // ★ (2026-12-18 23:02, 663차 펜닐 제보·화면 7장(PC·아이패드 프로·아이패드 미니·아이폰 16 프로 맥스) 'PC 는 정상 · 모바일 세로가 제일 문제 · 태블릿·모바일 가로는 해상도에 맞게 · 밝기 100% 면 PC 는 원본 화질인데 다른 환경은 어두움 · 확대·특정 부위만 보이지 않게 꽉 채우거나 이어 붙이기 · 동영상 썸네일·AniList 배경 없음도 문제없이' · 펜닐 결정: 어두운 막 빼고 글자 그림자만 · 꽉 채움이 크게 잘리면 넓이 맞춤 그림을 고정해 아래로 이어 붙임 · 썸네일·표지는 TMDB 배경과 같은 꼴 + 흐림)
    //   휴대폰·태블릿(bgMob)만 — PC 는 아래 종전 줄 그대로(655·662차)
    //   ① 모든 배경(진짜 배경·표지·썸네일)을 넓이에 맞춘 그림 한 가지 꼴로: 위쪽만 = 위에 한 장 · 이어 붙이기 = 아래로 이어 붙여 스크롤과 같이 움직임
    //      꽉 채움 = 화면에 맞춰도 조금만 잘리면(그림이 80% 넘게 보임 — 휴대폰 가로 등) PC 처럼 화면 꽉(cover), 크게 잘리면(휴대폰 세로·태블릿) 넓이 맞춤 그림을 화면에 고정해 아래로 이어 붙임(.mx-bgrep)
    //   ② 표지·썸네일(.blur)과 2배 넘게 늘려야 할 만큼 작은 그림은 같은 꼴 + 흐림(.mx-bgsoft · 흐림은 [조정 ›] 값 — 없으면 PC 표지 배경과 같은 24px)
    //   ③ 이미지 8 방식은 세로 그림을 가로 화면에 깔 때만(bgFitWant)
    function bgCssUrl(u) { return 'url("' + u.replace(/["\\\n\r]/g, (c) => '\\' + c.charCodeAt(0).toString(16) + ' ') + '")'; }
    function bgSoft(im) {
        if (im.classList.contains('blur')) return true;
        const full = document.body.classList.contains('mx-bgfull'), w = full ? main.getBoundingClientRect().width : im.parentElement.getBoundingClientRect().width;
        return !!(w && im.naturalWidth && w / im.naturalWidth > 2);
    }
    function bgRep(im) {
        const b = document.body.classList;
        if (!b.contains('mx-bgfix') || !im.naturalWidth || !im.naturalHeight) return false;
        const aw = main.getBoundingClientRect().width, ah = bgVH();
        if (!aw || !ah) return false;
        const ar = im.naturalWidth / im.naturalHeight, aar = aw / ah;
        return Math.min(aar / ar, ar / aar) < 0.8;
    }
    function bgApply(im) {
        const u = im.currentSrc || im.src;
        if (im.naturalWidth && u && bgFit(im)) { bgOff(); if (im.parentElement) im.parentElement.classList.remove('mx-bgsoft'); return; }   // 656차: 이미지 8 방식이면 이어 붙이기 안 함 (663차: 흐림 표시도 뺌)
        if (bgMob()) {   // 663차: 휴대폰·태블릿
            if (!im.naturalWidth || !u) { bgOff(); return; }
            const soft = bgSoft(im);
            if (im.parentElement) im.parentElement.classList.toggle('mx-bgsoft', soft);
            main.classList.toggle('mx-bgsoftm', soft);
            main.classList.toggle('mx-bgrep', bgRep(im));
            main.style.setProperty('--mx-bgu', bgCssUrl(u));
            main.classList.add('mx-hasbg');
            return;
        }
        if (!im.matches(BGS) || !im.naturalWidth || !u) { bgOff(); return; }   // 흐린 포스터·앨범 그림으로 바뀌면 종전대로
        main.style.setProperty('--mx-bgu', 'url("' + u.replace(/["\\\n\r]/g, (c) => '\\' + c.charCodeAt(0).toString(16) + ' ') + '")');
        main.classList.add('mx-hasbg');
    }
    document.addEventListener('load', (e) => {
        const im = e.target;
        if (!im || im.tagName !== 'IMG' || !im.matches(BGI) || !main.contains(im)) return;
        bgApply(im);   // 656차: 종전 처리를 bgApply 로 옮김(창 크기가 바뀔 때도 다시 쓰려고)
    }, true);
    document.addEventListener('error', (e) => { const im = e.target; if (im && im.tagName === 'IMG' && im.matches(BGI) && main.contains(im)) { bgOff(); const hd = im.parentElement; if (hd) { hd.classList.remove('mx-bgfit'); const f = hd.querySelector(':scope > .mx-bdfill'); if (f) f.remove(); } } }, true);   // 656차: 깨지면 흐린 채움도 뺌(다음 그림이 오면 다시 판단)
    let bgRz = 0;
    const bgReApply = () => { const im = main.querySelector(BGI); if (im && im.complete && im.naturalWidth) bgApply(im); };   // 656차: 창 크기·휴대폰 방향·배경 방식이 바뀌면 다시 판단
    window.addEventListener('resize', () => { clearTimeout(bgRz); bgRz = setTimeout(bgReApply, 150); });
    let firstRoute = true;
    window.addEventListener('hashchange', () => { if (!firstRoute) S.cameFromApp = true; route(); });
    // ★ (2026-12-13 14:32, 580차 펜닐 제보 '홈을 다시 누르면 반응이 없네') 재현: 지금 화면과 같은 주소(홈에서 홈·같은 라이브러리)를 누르면 주소가 안 바뀌어 아무 일도 없었음 →
    //   홈은 새로 받아 다시 그리고(맨 위 큰 그림·골라 보기가 바뀜) 맨 위로, 라이브러리는 맨 위로
    document.addEventListener('click', (e) => {
        const a = e.target.closest('#mx-nav a[href^="#/"], #mx-tabs a[href^="#/"], a.mx-brand');
        if (!a || e.button || e.ctrlKey || e.metaKey || e.shiftKey) return;
        const want = (a.getAttribute('href') || '').replace(/^#\/?/, ''), now = (location.hash || '').replace(/^#\/?/, '');
        if (want !== now) return;
        e.preventDefault();
        if (want === '') { window.scrollTo(0, 0); route(); } else window.scrollTo({ top: 0, behavior: 'smooth' });
    });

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
    function closeModal() { bgLiveEnd(); modal.hidden = true; if (lastFocus && lastFocus.focus) lastFocus.focus(); if (S.askRes) { const f = S.askRes; S.askRes = null; f(null); } /* ★ (2026-12-13 11:13, 573차) 묻는 창을 X·Esc 로 닫으면 '안 함' */ }
    /**
     * ★ (2026-12-13 11:13, 573차 펜닐 요청 '팝업으로 작업 — 실수 없게·이해 쉽게') 묻는 창 — [확인]·[취소] 를 누르면 닫힘(묻는 창 원칙).
     *   창 안에 라디오(name=mx-ask)가 있으면 고른 값을, 없으면 true 를 돌려줌(취소·X·Esc 는 null) · 라디오를 고르기 전에는 [확인]을 누를 수 없음
     */
    /** ★ (2026-12-13 11:34, 574차 펜닐 요청 '작업할 때 제목·몇 화를 작업한다는 확인 내용이 있어야') 창 맨 위 '대상' — 한 줄에 '제목 · N화'(회차 표시가 있으면) + 파일 이름, 4편 넘으면 '… 외 N편' */
    function askTargets(items) {
        const a = items.filter(Boolean), MAX = 4;   // 창이 화면 안에 들게(1366×768) 네 편까지
        if (!a.length) return '';
        return '<div class="mx-asktgt"><span class="mx-flabel">' + esc(T('mx_ask_target', { n: a.length.toLocaleString() })) + '</span><ul>'
            + a.slice(0, MAX).map((x) => '<li><b>' + esc(String(x.title || baseName(x.path || ''))) + (Array.isArray(x.eg) && x.eg[1] > 0 ? ' <em>' + esc(epLabel(x)) + '</em>' : '') + '</b><span>' + esc(baseName(x.path || '')) + '</span></li>').join('')
            + (a.length > MAX ? '<li class="more">' + esc(T('mx_ask_more', { n: (a.length - MAX).toLocaleString() })) + '</li>' : '') + '</ul></div>';
    }
    function askBox(title, html, okLabel, danger) {
        if (S.askRes) { const f = S.askRes; S.askRes = null; f(null); }
        return new Promise((res) => {
            openModal(title, '<div class="mx-ask">' + html + '<div class="mx-eact end"><button type="button" class="mx-btn" data-askx="0">' + esc(T('mx_ask_cancel')) + '</button><button type="button" class="mx-btn ' + (danger ? 'danger' : 'primary') + '" data-askx="1">' + esc(okLabel) + '</button></div></div>', 'ask');
            S.askRes = res;
            const ok = modal.querySelector('[data-askx="1"]'), radios = modal.querySelectorAll('input[name="mx-ask"]');
            if (radios.length) { ok.disabled = true; radios.forEach((r) => r.addEventListener('change', () => { ok.disabled = false; })); }
            modal.querySelectorAll('[data-askx]').forEach((b) => b.addEventListener('click', () => {
                const sel = modal.querySelector('input[name="mx-ask"]:checked');
                const v = b.dataset.askx === '1' ? (radios.length ? (sel ? sel.value : null) : true) : null;
                S.askRes = null; closeModal(); res(v);
            }));
        });
    }
    $('#mx-modal-x').addEventListener('click', closeModal);
    // ★ (2026-12-08 00:36, 452차) 창 바깥을 눌러도 닫지 않음 — 라이브러리 관리 창도 [취소]·[닫기]·X·Esc 로만(펜닐 원칙: 설정 창은 취소·X 로만). 가사 창은 435차부터 같음
    //   (종전: 관리 창은 바깥을 누르면 닫혀, 고치던 내용이 저장 없이 사라질 수 있었음)
    document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && !modal.hidden) closeModal(); else if (e.key === 'Escape' && S.selEnd && !(e.target && /^(INPUT|TEXTAREA|SELECT)$/.test(e.target.tagName))) S.selEnd(); });   // ★ (2026-12-13 01:49, 567차) Esc: 창이 없으면 고르기 끝내기

    // ===== 정보 고치기 (★ 2026-12-10 13:02, 508차 펜닐 요청 '정보 고치기 버튼을 눌러서 다 수동으로 추가할 수 있어야') =====
    //   관리자만. 탭 4개(기본·자세히·그림·출연)로 나눠 창이 세로로 길어지지 않게. 빈칸은 원래 정보(흐린 글씨)를 씀 — 서버는 채운 칸만 덮어씀.
    //   그림은 올리면 서버가 다시 그려 JPEG 로 저장(올린 것은 [저장]해야 쓰임). [저장]해도 창은 닫지 않고 '저장됨' + 뒤 상세 화면을 새로 그림
    const ED = { it: null, lib: 0, tab: 'basic', st: null, busy: 0, resetArm: 0 };
    const ED_TEXT = ['title', 'original_title', 'year', 'runtime', 'rating', 'tagline', 'plot', 'num', 'release', 'studio', 'label', 'set'];
    const ED_LIST = ['genres', 'tags', 'directors'];
    function edState(it) {
        const e = it.edit || {};
        const f = {};
        Object.keys(e.f || {}).forEach((k) => { const v = e.f[k]; f[k] = Array.isArray(v) ? v.join(', ') : String(v == null ? '' : v); });
        return {
            f,
            poster: e.poster ? { id: e.poster.id, url: e.poster.url } : null,
            backdrop: e.backdrop ? { id: e.backdrop.id, url: e.backdrop.url } : null,
            stillsOwn: Array.isArray(e.stills), stills: (e.stills || []).map((x) => ({ id: x.id, url: x.url })),
            castOwn: Array.isArray(e.cast), cast: (e.cast || []).map((p) => ({ n: p.n || '', r: p.r || '', p: p.p || '', u: p.u || '', url: p.url || '' })),
            setMode: String(f.set || '').trim() ? 'own' : (e.noset ? 'none' : 'orig')   // ★ (2026-12-11 14:41, 527차 펜닐 요청 '정보 고치기 자세히 시리즈 고르기 방식 개선 — 스틸컷처럼 · 자동·직접 입력·목록 모두 만족') 원래 정보 그대로 · 시리즈 없음 · 직접 정함
        };
    }
    function openEdit() {
        const it = S.curItem;
        if (!S.isAdmin || !it || !it.edit) return;
        ED.it = it; ED.lib = it._lib; ED.tab = 'basic'; ED.st = edState(it); ED.busy = 0; ED.resetArm = 0; ED.upBusy = 0;   // ★ (2026-12-12 00:30, 542차) upBusy: 그림 올리는 중
        ED.lq = undefined; ED.ly = ''; ED.lres = null; ED.lfinding = false; ED.lauto = 0; ED.lp = ''; /* ★ (2026-12-13 00:20, 563차) lp 도 */   // ★ (2026-12-10 23:11, 512차 펜닐 요청 '잘못 매칭된 것들은 정보 고치기에서 초기화한다든가 뭔가 있어야')
        ED.grp = S.curGrp && S.curGrp.lib === String(it._lib) && S.curGrp.key === it.key ? S.curGrp.keys.filter((k) => k !== it.key) : []; ED.all = 1;   // ★ (2026-12-13 00:20, 563차) 같은 묶음 다른 회차 — [연결]을 같이(기본 켬)
        //   ★ (2026-12-11 10:28, 519차 펜닐 요청 '배우의 다른 작품·시리즈 연동이 자동으로 · 정보 고치기 시리즈 검색 · 다른 작품 항목' · 펜닐 결정: 배우 화면으로 이동·같은 시리즈/배우/제작사·레이블·같은 라이브러리만) 이 라이브러리에 있는 시리즈·제작사·레이블·배우 이름을 받아 칸에 적으면 고르기 목록으로(라이브러리마다 한 번)
        if (!ED.names || ED.names.lib !== String(it._lib) || ED.names.old) {   // ★ (2026-12-11 10:40, 520차 재점검 재현) old: 고친 것을 저장한 뒤에는 다시 받음 — 종전엔 새로 적은 시리즈가 다른 작품의 고르기 목록에 새로고침 전까지 안 나왔음
            ED.names = (ED.names && ED.names.lib === String(it._lib)) ? Object.assign(ED.names, { old: 0 }) : { lib: String(it._lib), s: [], st: [], lb: [], a: [] };   // 받는 동안은 있던 목록 그대로
            const lb0 = String(it._lib);
            api('media_rel_names', { lib: it._lib }).then((r) => { if (r && r.success && ED.names && ED.names.lib === lb0) { ['s', 'st', 'lb', 'a'].forEach((k) => { ED.names[k] = Array.isArray(r[k]) ? r[k] : []; }); ED.names.sc = (r.sc && typeof r.sc === 'object') ? r.sc : {}; if (!modal.hidden && modal.dataset.kind === 'edit') { const dl = $('#mx-e-dls'); if (dl) dl.outerHTML = edLists(); else drawEdit(); } } }).catch(() => {});
        }
        openModal(T('mx_ed_title'), '', 'edit');
        drawEdit();
    }
    // ★ (2026-12-10 13:57, 509차 재점검 재현) 그림 주소를 style url('…') 에 넣을 때 따옴표·괄호·역슬래시·빈칸을 %로 — 종전엔 NFO 배우 사진 주소에 ' 가 있으면 칸이 깨짐(주소 뜻은 같음)
    const cssUrl = (u) => String(u || '').replace(/['"()\\\s]/g, (c) => '%' + c.charCodeAt(0).toString(16).toUpperCase().padStart(2, '0'));
    function drawEdit() {
        const o = ED.it.edit_orig || {};
        const st = ED.st;
        const ph = (k) => { const v = o[k]; return Array.isArray(v) ? v.join(', ') : (v == null ? '' : String(v)); };
        const fld = (k, label, extra) => '<div class="mx-field"><label for="mx-e-' + k + '">' + esc(T(label)) + '</label>'
            + (k === 'plot' ? '<textarea class="mx-input mx-etext" id="mx-e-plot" data-ef="plot" rows="4" placeholder="' + esc(ph(k)) + '">' + esc(st.f[k] || '') + '</textarea>'
                : '<input class="mx-input" id="mx-e-' + k + '" data-ef="' + k + '" value="' + esc(st.f[k] || '') + '" placeholder="' + esc(ph(k)) + '"' + (extra || '') + '>') + '</div>';
        const row = (cells) => '<div class="mx-frow" style="--n:' + cells.length + '">' + cells.join('') + '</div>';
        // ★ (2026-12-11 14:41, 527차 펜닐 요청 '정보 고치기 자세히 시리즈 고르기 방식 개선 — 스틸컷처럼 · 자동·직접 입력·목록 모두 만족')
        //   스틸컷·출연처럼 먼저 고름: 원래 정보 그대로(지금 시리즈 이름도 보여 줌) · 시리즈 없음 · 직접 정함. 직접 정함이면 이름 칸 + 적는 대로 찾는 목록(편수 많은 순 6개, 띄어쓰기·대소문자 무시).
        //   목록에 없는 이름은 '새 시리즈로'. 종전 브라우저 기본 목록(datalist)은 시리즈가 많아지면 전부 펼쳐져 고르기 어려웠음
        const setFld = () => {
            const ov = String(o.set || '');
            let x = '<div class="mx-field"><label for="mx-e-setm">' + esc(T('mx_set')) + '</label><div class="mx-esetrow' + (st.setMode === 'own' ? ' own' : '') + '"><select class="mx-select" id="mx-e-setm" data-em="set">'
                + [['orig', T('mx_ed_mode_orig') + (ov ? ' · ' + ov : '')], ['none', T('mx_ed_set_none')], ['own', T('mx_ed_mode_own')]]
                    .map(([v, l]) => '<option value="' + v + '"' + (st.setMode === v ? ' selected' : '') + '>' + esc(l) + '</option>').join('') + '</select>';
            if (st.setMode === 'own') x += '<div class="mx-ssug-w"><input class="mx-input" id="mx-e-set" data-ef="set" data-ssi="1" value="' + esc(st.f.set || '') + '" placeholder="' + esc(T('mx_ed_set_ph')) + '" maxlength="200" autocomplete="off" role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="mx-e-ssug">'
                + '<div class="mx-ssug" id="mx-e-ssug" role="listbox" hidden></div></div>';
            return x + '</div></div>';   // 고르기와 이름 칸을 한 줄로 — 휴대폰에서 [자세히] 탭이 길어져 스크롤이 생기지 않게
        };
        let h = '<div class="mx-seg mx-etabs" role="group">' + [['basic', 'mx_ed_t_basic'], ['more', 'mx_ed_t_more'], ['img', 'mx_ed_t_img'], ['cast', 'mx_ed_t_cast'], ['link', 'mx_ed_t_link']]
            .map(([t, l]) => '<button type="button" data-et="' + t + '" aria-pressed="' + (ED.tab === t) + '">' + esc(T(l)) + '</button>').join('') + '</div>';
        if (ED.tab === 'basic' || ED.tab === 'more') h += '<p class="mx-hint">' + esc(T('mx_ed_hint')) + '</p>';
        if (ED.tab === 'basic') {
            h += fld('title', 'mx_ed_f_title') + fld('original_title', 'mx_ed_f_otitle')
                + row([fld('year', 'mx_ed_f_year', ' inputmode="numeric" maxlength="4"'), fld('runtime', 'mx_ed_f_runtime', ' inputmode="numeric" maxlength="4"'), fld('rating', 'mx_ed_f_rating', ' inputmode="decimal" maxlength="5"')])
                + fld('plot', 'mx_ed_f_plot') + fld('genres', 'mx_ed_f_genres');
        } else if (ED.tab === 'more') {   // 한 줄 소개는 여기로 — 휴대폰(높이 664)에서 [기본] 탭이 넘쳐 스크롤이 생겨서
            h += fld('tagline', 'mx_ed_f_tagline') + fld('tags', 'mx_ed_f_tags') + fld('directors', 'mx_ed_f_directors')
                + row([fld('num', 'mx_num'), fld('release', 'mx_release')]) + row([fld('studio', 'mx_studio', ' list="mx-dl-st"'), fld('label', 'mx_label', ' list="mx-dl-lb"')]) + setFld();   // ★ (2026-12-11 10:28, 519차 펜닐 요청 '배우의 다른 작품·시리즈 연동이 자동으로 · 정보 고치기 시리즈 검색 · 다른 작품 항목' · 펜닐 결정: 배우 화면으로 이동·같은 시리즈/배우/제작사·레이블·같은 라이브러리만) 이름 고르기 목록
        } else if (ED.tab === 'img') {
            if (ED.grp && ED.grp.length) h += '<div class="mx-ehint">' + esc(T('mx_ed_img_grp')) + '</div>';   // ★ (2026-12-13 00:36, 564차 펜닐 요청 '회당 표지 바꾸는 것 설명') 묶음 회차 — 이 회차 표지만, 묶음 그대로
            const one = (k, label, wide) => '<div class="mx-field"><span class="mx-flabel">' + esc(T(label)) + '</span><div class="mx-eimg">'
                + '<span class="mx-eprev' + (wide ? ' wide' : '') + '"' + (st[k] ? ' style="background-image:url(\'' + esc(cssUrl(st[k].url)) + '\')"' : '') + '>' + (st[k] ? '' : esc(T('mx_ed_orig_img'))) + '</span>'
                + '<span class="mx-eact"><label class="mx-btn">' + ico('plus') + esc(T('mx_ed_up')) + '<input type="file" accept="image/jpeg,image/png,image/webp,image/gif" data-eu="' + k + '" hidden></label>'
                + (st[k] ? '<button type="button" class="mx-btn" data-ex="' + k + '">' + esc(T('mx_ed_orig')) + '</button>' : '') + '</span></div></div>';
            h += one('poster', 'mx_ed_poster', false) + one('backdrop', 'mx_ed_backdrop', true);
            h += '<div class="mx-field"><label for="mx-e-sm">' + esc(T('mx_stills')) + '</label><select class="mx-select" id="mx-e-sm" data-em="stills">'
                + '<option value="0"' + (st.stillsOwn ? '' : ' selected') + '>' + esc(T('mx_ed_mode_orig')) + '</option><option value="1"' + (st.stillsOwn ? ' selected' : '') + '>' + esc(T('mx_ed_mode_own')) + '</option></select>';
            if (st.stillsOwn) {
                h += '<div class="mx-estills">' + st.stills.map((x, i) => '<span style="background-image:url(\'' + esc(cssUrl(x.url)) + '\')"><button type="button" class="mx-ex" data-sx="' + i + '" aria-label="' + esc(T('mx_m_delete')) + '">' + ico('x') + '</button></span>').join('')
                    + (st.stills.length < 30 ? '<label class="mx-eadd">' + ico('plus') + '<input type="file" accept="image/jpeg,image/png,image/webp,image/gif" data-eu="still" multiple hidden></label>' : '') + '</div>'
                    + '<span class="mx-hint">' + esc(T('mx_ed_stills_hint')) + '</span>';
            }
            h += '</div>';
        } else if (ED.tab === 'link') {   // ★ (2026-12-10 23:11, 512차 펜닐 요청 '잘못 매칭된 것들은 정보 고치기에서 초기화한다든가 뭔가 있어야')
            // ★ (2026-12-12 23:22, 562차 펜닐 요청 '정보 고치기에 TMDB 검색만 직접 바꿀 수 있음 — 다른 것들도(계속 이야기했는데 적용 안 됨)' · '지금 연결된 정보에 다른 것들은 안 뜸 — 알아서 정해서 하는 건가?')
            //   ① 지금 연결된 정보: 이 라이브러리가 쓰는 정보처마다 한 줄(받음·못 찾음·아직·접속 실패·품번 없음) + 지금 화면에 보이는 것·직접 고른 것 표시
            //      (보이는 정보는 라이브러리 설정 순서대로 하나 — 자동. 다른 정보처 것으로 바꾸려면 아래에서 직접 고름)
            //   ② 찾을 정보처를 골라(TMDB·MetaTube·AniList — 쓸 수 있는 것만) 찾고 [이것으로] → 그 정보처 작품으로 고정(30일마다 다시 받을 때도 그 작품)
            const it = ED.it, e = it.edit || {};
            const PN = { tmdb: 'TMDB', mt: 'MetaTube', an: 'AniList', r18: 'R18.dev', sk: 'Shoko', fa: 'Fanart.tv' };   // ★ (2026-12-15 14:53, 609차 펜닐 요청 '연결 지원되는 것 모두와 지금 연결되는 것을 다 표기') 돕는 곳(R18.dev·Shoko)도   ★ (2026-12-16 19:15, 634차) Fanart.tv(TMDB 보조)
            const used = it.from_mt ? 'mt' : (it.from_an ? 'an' : (it.from_tmdb ? 'tmdb' : ''));
            const links = Array.isArray(e.links) ? e.links : [];
            const provs = it.has_nfo ? [] : links.filter((L) => L.on && L.use !== 0 && !L.aux && (L.p !== 'tmdb' || e.tmdb_on) && (L.p !== 'mt' || e.mt_on) && (L.p !== 'an' || e.an_on)).map((L) => L.p);
            if (!ED.lp || !provs.includes(ED.lp)) ED.lp = provs.includes(e.pin_p) ? e.pin_p : (provs.includes(used) ? used : (provs[0] || ''));
            //   (562차 전 한 줄 표시의 주석 — ★ (2026-12-12 10:04, 546차 펜닐 요청 '애니도 처리') AniList 로 연결된 작품도 표시 · ★ (2026-12-12 10:04, 546차) AniList ↗ 주소 — 지금은 정보처마다 한 줄에)
            let nowH;
            if (e.net === 'off') nowH = '<div class="mx-elnow">' + esc(T('mx_ed_l_off')) + '</div>';
            else if (it.has_nfo) nowH = '<div class="mx-elnow">' + esc(T('mx_ed_l_nfo')) + '</div>';   // ★ (2026-12-10 23:22, 513차 재점검 재현) NFO 파일이 있는 작품 — 상세는 NFO 를 씀
            else if (!links.length) nowH = '<div class="mx-elnow">' + esc(T('mx_ed_l_none')) + '</div>';
            else nowH = '<div class="mx-elinks">' + links.map((L) => {
                const url = L.st === 'ok' && L.p === 'tmdb' && L.id ? 'https://www.themoviedb.org/' + (L.tv ? 'tv' : 'movie') + '/' + Number(L.id) : (L.st === 'ok' && L.p === 'an' && L.id ? 'https://anilist.co/anime/' + Number(L.id) : '');
                // ★ (2026-12-15 14:53, 609차 펜닐 요청 '연결 지원되는 것 모두와 지금 연결되는 것을 다 표기') 줄마다 상태 — 안 씀(라이브러리 설정)·꺼짐(공통 설정)·켬 / 돕는 곳은 켬·꺼짐
                if (L.aux) return '';   // 돕는 곳(R18.dev·Shoko)은 줄 대신 MetaTube·AniList 줄 끝 표시로(휴대폰 창 높이 그대로)
                const dot = (on, tip) => '<span class="mx-eldot' + (on ? ' on' : '') + '" title="' + esc(tip) + '"></span>';   // ★ (2026-12-15 21:44, 620차 펜닐 요청·화면 '공통 설정 연결 줄처럼 정보 고치기 연결에도 어떤 게 켜져 있는지 보이게') 공통 설정 '연결:' 줄과 같은 점 — 켬 초록 ● · 꺼짐·안 씀 ○
                if (L.use === 0) return '<div class="mx-elink dim"><b>' + dot(false, T('mx_ed_l_st_unused')) + esc(PN[L.p] || L.p) + '</b><span>' + esc(T('mx_ed_l_st_unused')) + '</span><i></i></div>';
                const what = !L.on ? T('mx_ed_l_st_off') : (L.st === 'ok' ? [L.p === 'mt' && L.num && String(L.title || '').indexOf(L.num) !== 0 ? L.num : '', L.title, L.year ? '(' + L.year + ')' : ''].filter(Boolean).join(' ') : T('mx_ed_l_st_' + L.st));
                const ax = links.find((x) => x.aux && x.p === (L.p === 'mt' ? 'r18' : (L.p === 'an' ? 'sk' : (L.p === 'tmdb' ? 'fa' : ''))));   // ★ (2026-12-16 19:15, 634차) TMDB 아래 Fanart.tv
                // ★ (2026-12-15 20:32, 617차 펜닐 요청·화면 '자동·켬·R18.dev 켬·지금 보이는 정보·Shoko 안 씀 등 보기 불편 — 정리·정렬')
                //   줄 정리 — '켬' 동그라미는 뺌(켜진 것이 기본 · 꺼지면 줄이 흐리고 '꺼짐…' 글), 돕는 곳(R18.dev·Shoko)은 정보처 이름 아래 작은 회색 글,
                //   긴 제목은 두 줄까지(전체는 마우스를 올리면), ↗ 는 이름 옆(제목이 잘려도 보이게), 오른쪽은 '지금 보이는 정보'·'직접 고름'만
                const axTag = ax && ax.use ? '<small class="mx-elax' + (ax.on ? ' ok' : '') + '" title="' + esc(T('mx_ed_l_aux_' + ax.p + (ax.on ? '' : '_off'))) + '">' + dot(ax.on, T(ax.on ? 'mx_ns_on' : 'mx_ed_l_tag_off')) + esc(PN[ax.p]) + '</small>' : '';   // ★ (2026-12-15 21:44, 620차 펜닐 요청·화면 '공통 설정 연결 줄처럼 정보 고치기 연결에도 어떤 게 켜져 있는지 보이게') 돕는 곳도 점으로(글 '켬·안 씀' 대신)
                const tags = '<i>' + (L.p === used ? '<em class="on">' + esc(T('mx_ed_l_used')) + '</em>' : '') + (e.pin_p === L.p ? '<em>' + esc(T('mx_ed_l_pinned')) + '</em>' : '') + '</i>';
                return '<div class="mx-elink' + (L.p === used ? ' on' : '') + (L.on ? '' : ' dim') + '"><b>' + dot(L.on, T(L.on ? 'mx_ns_on' : 'mx_ed_l_st_off')) + esc(PN[L.p] || L.p) + (url ? ' <a href="' + esc(url) + '" target="_blank" rel="noopener noreferrer" title="' + esc(what) + '">↗</a>' : '') + axTag + '</b><span title="' + esc(what) + '">' + esc(what) + '</span>' + tags + '</div>';
            }).join('') + '</div>';   // 736차: 아래 '연결 방식' 설명 줄로 옮김 — 종전 '<span class="mx-hint">' + esc(T('mx_ed_l_order')) + '</span></div>'
            if (ED.grp.length && !it.has_nfo) h += '<label class="mx-elall"><input type="checkbox" data-el="all"' + (ED.all ? ' checked' : '') + (ED.busy ? ' disabled' : '') + '><span><b>' + esc(T('mx_ed_l_all', { n: ED.grp.length + 1 })) + '</b><small>' + esc(T(ED.all ? 'mx_ed_l_all_on' : 'mx_ed_l_all_off')) + '</small></span></label>';   // ★ (2026-12-13 00:36, 564차 펜닐 요청 '눈에 안 띔 · 한 회차만 바꾸면 표지만 바뀌나, 묶음에서 빠지나 — 설명') 강조 상자 + 켬/끔 설명   // ★ (2026-12-13 00:20, 563차) 묶음 회차 모두에
            // ★ (2026-12-15 18:24, 615차 펜닐 요청 '연결이 자동인지 수동으로 골라서 선택인지 커스텀 상태인지 표시가 되나' → 알아서 개선)
            //   '지금 연결된 정보' 옆에 연결 상태 한 단어 — 안 씀 · NFO · 직접 고름(정보처) · 자동, 그리고 다른 탭에서 직접 고친 칸이 있으면 '직접 고침'(제목·그림·출연 등 — 인터넷 정보보다 먼저 보임). 줄은 늘지 않음
            const stK = e.net === 'off' ? 'off' : (it.has_nfo ? 'nfo' : (e.pin_p ? 'pin' : 'auto'));
            const stH = ' <em class="mx-elst ' + stK + '" title="' + esc(T('mx_ed_l_s_' + stK + '_t', { p: PN[e.pin_p] || '' })) + '">' + esc(T('mx_ed_l_s_' + stK)) + '</em>'
                + (it.edited ? ' <em class="mx-elst ed" title="' + esc(T('mx_ed_l_s_ed_t')) + '">' + esc(T('mx_ed_l_s_ed')) + '</em>' : '');
            h += '<div class="mx-field"><span class="mx-flabel">' + esc(T('mx_ed_l_now')) + stH + '</span>' + nowH
                + (!it.has_nfo && links.length ? (() => {
                    // ★ (2026-12-25 15:54, 736차 펜닐 요청·화면 '중간에 있는 건 자동 연결할지 구분 및 버튼 개선 — 선택하는 것')
                    //   종전: [자동으로 다시 찾기][인터넷 정보 안 씀] / 안 쓰면 [인터넷 정보 다시 씀] — 지금 어느 상태인지 단추로는 모르고, 바꾸는 것과 다시 하는 것이 섞임
                    //   → 셋 중 하나를 고르는 단추(자동 · 직접 고름 · 안 씀 — 지금 것이 눌린 모양) + 그 상태 한 줄 설명. [다시 찾기]는 자동일 때만. 직접 고름을 누르면 지금 연결된 작품에 고정, 연결이 없으면 아래 찾기 칸으로
                    const sb = (k, a) => '<button type="button"' + (stK === k ? '' : ' data-e="' + a + '"') + ' aria-pressed="' + (stK === k) + '" title="' + esc(T('mx_ed_l_s_' + k + '_t', { p: PN[e.pin_p] || PN[used] || '' })) + '"' + (ED.busy ? ' disabled' : '') + '>' + esc(T('mx_ed_l_s_' + k)) + '</button>';
                    return '<div class="mx-eact mx-elmode"><div class="mx-seg" role="group" aria-label="' + esc(T('mx_ed_l_mode')) + '">' + sb('auto', 'l-auto') + (ED.lp ? sb('pin', 'l-pin') : '') + sb('off', 'l-off') + '</div>'
                        + (stK === 'auto' ? '<button type="button" class="mx-btn" data-e="l-auto"' + (ED.busy ? ' disabled' : '') + '>' + esc(T('mx_ed_l_re')) + '</button>' : '') + '</div><span class="mx-hint">' + esc(T('mx_ed_l_h_' + stK)) + '</span></div>';
                })() : '<div class="mx-eact"><button type="button" class="mx-btn" data-e="l-auto"' + (ED.busy ? ' disabled' : '') + '>' + esc(T(e.net === 'off' ? 'mx_ed_l_onbtn' : 'mx_ed_l_auto')) + '</button>'
                + (e.net === 'off' ? '' : '<button type="button" class="mx-btn" data-e="l-off"' + (ED.busy ? ' disabled' : '') + '>' + esc(T('mx_ed_l_offbtn')) + '</button>') + '</div></div>');
            // ★ (2026-12-19 11:35, 676차 펜닐 요청 '세부 제목이 다른 작품을 연결하면 그 제목이 굵은 제목으로 — 개선') '제목은 파일 이름으로' — 누르면 바로 저장(묶음 회차 모두를 켰으면 묶음 전체), 인터넷 정보 안 씀이면 숨김(원래 파일 이름)·NFO 작품도 숨김(제목은 NFO)
            if (e.net !== 'off' && !it.has_nfo) h += '<label class="mx-elall mx-elft"><input type="checkbox" data-el="ft"' + (e.ft ? ' checked' : '') + (ED.busy ? ' disabled' : '') + '><span><b>' + esc(T('mx_ed_l_ft')) + '</b><small>' + esc(T('mx_ed_l_ft_h')) + '</small></span></label>';
            if (it.has_nfo) {
                h += '<span class="mx-hint">' + esc(T('mx_ed_l_nfohint')) + '</span>';   // ★ (2026-12-10 23:22, 513차 재점검 재현) 종전엔 TMDB 를 고를 수 있었고 고르면 목록만 TMDB 제목(상세는 NFO)
            } else if (ED.lp) {
                const P = ED.lp;
                if (ED.lq === undefined) { ED.lq = String((P === 'mt' && it.num) || (P !== 'mt' && ED.grp.length && S.curGrp && S.curGrp.es) || it.file_title || it.title || ''); ED.ly = P === 'tmdb' ? String(it.year || '') : ''; }
                h += '<div class="mx-field"><label for="mx-e-lq">' + esc(T('mx_ed_l_q2', { p: PN[P] })) + '</label>'
                    + (provs.length > 1 ? '<div class="mx-seg mx-elp" role="group">' + provs.map((x) => '<button type="button" data-lp="' + x + '" aria-pressed="' + (x === P) + '"' + (ED.busy ? ' disabled' : '') + '>' + esc(PN[x]) + '</button>').join('') + '</div>' : '')
                    + '<div class="mx-elq' + (P === 'tmdb' ? '' : ' noy') + '"><input class="mx-input" id="mx-e-lq" data-el="q" value="' + esc(ED.lq) + '" maxlength="200">'
                    + (P === 'tmdb' ? '<input class="mx-input" data-el="y" value="' + esc(ED.ly || '') + '" placeholder="' + esc(T('mx_ed_f_year')) + '" inputmode="numeric" maxlength="4" aria-label="' + esc(T('mx_ed_f_year')) + '">' : '')
                    + '<button type="button" class="mx-btn primary" data-e="l-find"' + (ED.busy ? ' disabled' : '') + '>' + esc(T(ED.lfinding ? 'mx_ed_l_finding' : 'mx_ed_l_find')) + '</button></div>';
                // ★ (2026-12-25 14:16, 734차 펜닐 요청 '한번 연결되면 연결을 취소했다가 다시 연결할 수 없음 · 작품 연결 검색에 연결 상태인지도 표시')
                //   재현: 지금 연결된 작품 줄은 [지금 연결] 단추가 눌리지 않는 모양뿐 — ① 풀 수 없고 ② '묶음 회차 모두'를 켜도 연결 안 된 회차에 줄 수 없었음(자동으로 붙은 1화에서 3화로).
                //   → 상태는 글(지금 연결 · 묶음이면 몇 편 중 몇 편)로, 단추는 늘 눌림: 연결돼 있으면 [연결 취소](인터넷 정보 안 씀과 같음 — 목록은 남아 바로 다시 [이것으로]), 묶음에 연결 안 된 회차가 있으면 [이것으로](모두에 적용)
                const gAll = ED.all && ED.grp.length ? ED.grp.length + 1 : 1;
                const linkBtn = (id, cur, attr) => {
                    const n = gAll > 1 && ED.gl ? Number(ED.gl[id] || 0) : (cur ? gAll : 0), full = cur && n >= gAll;   // 735차 ED.gl 이 없으면(연결을 바꾼 뒤 아직 다시 못 받음) 묶음 편수는 말하지 않음
                    const tag = cur || n ? '<em class="mx-elst ' + (full ? 'auto' : 'ed') + '">' + esc(gAll > 1 && ED.gl ? T(full ? 'mx_ed_l_curn' : 'mx_ed_l_curp', { n, m: gAll }) : T('mx_ed_l_cur')) + '</em>' : '';
                    return [tag, full ? '<button type="button" class="mx-btn" data-e="l-cut" title="' + esc(T('mx_ed_l_cut_t')) + '"' + (ED.busy ? ' disabled' : '') + '>' + esc(T('mx_ed_l_cut')) + '</button>'
                        : '<button type="button" class="mx-btn" ' + attr + (ED.busy ? ' disabled' : '') + '>' + esc(T('mx_ed_l_pick')) + '</button>'];
                };
                if (Array.isArray(ED.lres) && P === 'tmdb') {
                    // ★ (2026-12-11 23:18, 538차 펜닐 제보 '같은 이름 다른 영화 — TMDB 에서 검색해도 같은 이름이 쭉 뜸') 같은 이름끼리 가르게 원래 언어(한국어·영어…)·줄거리 한 줄,
                    //   지금 연결된 작품은 [이것으로] 대신 '지금 연결' 표시(줄 높이는 그대로 — 포스터 높이 안에 세 줄)
                    const curId = it.from_tmdb && e.net !== 'off' ? String(it.tmdb_id || '') : '';
                    h += ED.lres.length ? '<div class="mx-elist">' + ED.lres.map((x) => { const lb = linkBtn(String(x.id), !!curId && String(x.id) === curId, 'data-lid="' + Number(x.id) + '"'); return '<div class="mx-elrow' + (lb[0] ? ' cur' : '') + '">'
                        + (tmdbImg(x.poster, 'w92') ? '<img src="' + esc(tmdbImg(x.poster, 'w92')) + '" alt="" loading="lazy" referrerpolicy="no-referrer">' : '<span class="mx-elnoimg"></span>')
                        + '<span><b>' + esc(x.title || x.original_title || '') + '</b>' + lb[0] + '<span>' + esc([x.original_title && x.original_title !== x.title ? x.original_title : '', x.en || '', x.year, langName(x.lang)].filter(Boolean).join(' · ')) + '</span>'
                        + (x.ov ? '<span title="' + esc(x.ov) + '">' + esc(x.ov) + '</span>' : '') + '</span>'
                        + lb[1] + '</div>'; }).join('') + '</div>'   // 734차 — 종전: 지금 연결된 작품은 눌리지 않는 [지금 연결] 단추, 나머지는 [이것으로]
                        : '<span class="mx-hint">' + esc(T('mx_ed_l_noresult')) + '</span>';
                } else if (Array.isArray(ED.lres)) {   // ★ (2026-12-12 23:22, 562차) MetaTube·AniList 결과 — 그림 없이 글자만(정보처 그림 주소를 화면이 바로 부르지 않음)
                    const L = links.find((x) => x.p === P) || {};
                    h += ED.lres.length ? '<div class="mx-elist">' + ED.lres.map((x) => {
                        const cur = used === P && e.net !== 'off' /* 734차: 받아 두기만 한 것(지금 안 보이는 정보)은 [이것으로]로 고를 수 있게 */ && L.st === 'ok' && (P === 'an' ? String(L.id) === String(x.id) : (String(L.pv) === String(x.prov) && String(L.id) === String(x.id)));
                        const name = P === 'mt' ? [x.num, x.title].filter(Boolean).join(' ') : (x.title || x.romaji || x.native || '');
                        const sub = P === 'mt' ? [x.prov, x.year].filter(Boolean).join(' · ') : [x.native && x.native !== name ? x.native : '', x.romaji && x.romaji !== name ? x.romaji : '', x.year, x.format, x.eps ? T('mx_episodes', { n: x.eps }) : ''].filter(Boolean).join(' · ');
                        const lb = linkBtn(P === 'an' ? String(x.id) : x.prov + '/' + x.id, cur, P === 'an' ? 'data-aid="' + Number(x.id) + '"' : 'data-mpv="' + esc(x.prov) + '" data-mid="' + esc(x.id) + '"');
                        return '<div class="mx-elrow noi' + (lb[0] ? ' cur' : '') + '"><span><b>' + esc(name) + '</b>' + lb[0] + '<span>' + esc(sub) + '</span></span>'
                            + lb[1] + '</div>';   // 734차 — 종전: cur 면 눌리지 않는 [지금 연결], 아니면 [이것으로]
                    }).join('') + '</div>' : '<span class="mx-hint">' + esc(T('mx_ed_l_noresult')) + '</span>';
                }
                h += '<span class="mx-hint">' + esc(T(P === 'mt' ? 'mx_ed_l_hint_mt' : (P === 'an' ? 'mx_ed_l_hint_an' : 'mx_ed_l_hint'))) + '</span></div>';
                // ★ (2026-12-11 23:39, 539차 펜닐 제보·화면 '연결 기능이 있는 줄 몰랐음 — TMDB 에서 검색이 안 되는 줄 알았음, 헷갈리지 않게 개선')
                //   이 탭을 처음 열 때(정보처를 바꿀 때도 — 561차) 채워 둔 제목으로 바로 찾아 목록을 보여 줌(한 번씩)
                //   /* ★ (2026-12-12 10:04, 546차) AniList 로 연결된 작품도 자동 찾기 안 함(MetaTube 와 같음) */
                //   ★ (2026-12-12 00:30, 542차 펜닐 화면 'MetaTube 로 연결된 작품의 [연결] 탭 — 찾는 중… · 저장 단추 올리는 중…') 재현: MetaTube 로 연결된 작품(품번)도 열자마자 TMDB 를 4번 묻고 결과 0 — 그때는 [찾기]를 누를 때만
                //   ★ (2026-12-12 23:36, 562차) 위 두 규칙은 TMDB 칸에서 그대로(MetaTube·AniList 로 연결된 작품은 TMDB 를 저절로 묻지 않음) — MetaTube·AniList 칸은 그 정보처에 한 번 물음
                if (!ED.lauto && !ED.busy && !Array.isArray(ED.lres) && !(P === 'tmdb' && (it.from_mt || it.from_an)) && String(ED.lq || '').trim()) {
                    ED.lauto = 1; setTimeout(() => { if (edShown() && ED.tab === 'link') edFind(); }, 0); }
            } else {
                h += '<span class="mx-hint">' + esc(T('mx_ed_l_nokey2')) + '</span>';
            }
        } else {
            h += '<div class="mx-field"><label for="mx-e-cm">' + esc(T('mx_cast')) + '</label><select class="mx-select" id="mx-e-cm" data-em="cast">'
                + '<option value="0"' + (st.castOwn ? '' : ' selected') + '>' + esc(T('mx_ed_mode_orig')) + '</option><option value="1"' + (st.castOwn ? ' selected' : '') + '>' + esc(T('mx_ed_mode_own')) + '</option></select>';
            if (st.castOwn) {
                h += '<div class="mx-ecast">' + st.cast.map((p, i) => '<div class="mx-erow">'
                    + '<label class="mx-eface" title="' + esc(T('mx_ed_photo')) + '"' + (p.url ? ' style="background-image:url(\'' + esc(cssUrl(p.url)) + '\')"' : '') + '>' + (p.url ? '' : ico('plus')) + '<input type="file" accept="image/jpeg,image/png,image/webp,image/gif" data-eu="actor" data-ei="' + i + '" hidden></label>'
                    + '<input class="mx-input" data-cn="' + i + '" value="' + esc(p.n) + '" placeholder="' + esc(T('mx_ed_name')) + '" maxlength="80" list="mx-dl-a">'
                    + '<input class="mx-input" data-cr="' + i + '" value="' + esc(p.r) + '" placeholder="' + esc(T('mx_ed_role')) + '" maxlength="80">'
                    + '<button type="button" class="mx-icon-btn" data-cx="' + i + '" aria-label="' + esc(T('mx_m_delete')) + '">' + ico('x') + '</button></div>').join('') + '</div>'
                    + '<div class="mx-eact">' + (st.cast.length < 60 ? '<button type="button" class="mx-btn" data-e="cast-add">' + ico('plus') + esc(T('mx_ed_cast_add')) + '</button>' : '')
                    + '<button type="button" class="mx-btn" data-e="cast-load">' + esc(T('mx_ed_cast_load')) + '</button></div>'
                    + '<span class="mx-hint">' + esc(T('mx_ed_cast_hint')) + '</span>';
            }
            h += '</div>';
        }
        h += '<div class="mx-modal-foot">' + (ED.it.edited ? '<button type="button" class="mx-btn danger" data-e="reset" style="margin-right:auto"' + (ED.busy ? ' disabled' : '') + '>' + esc(T(ED.resetArm ? 'mx_ed_reset_again' : 'mx_ed_reset')) + '</button>' : '')
            + '<button type="button" class="mx-btn" data-e="cancel">' + esc(T('mx_m_cancel')) + '</button>'
            + '<button type="button" class="mx-btn primary" data-e="save"' + (ED.busy ? ' disabled' : '') + '>' + esc(T(ED.upBusy ? 'mx_ed_uploading' : 'mx_m_save')) + '</button></div>';
        $('#mx-modal-body').innerHTML = h + edLists();
    }
    //   ★ (2026-12-11 10:28, 519차 펜닐 요청 '배우의 다른 작품·시리즈 연동이 자동으로 · 정보 고치기 시리즈 검색 · 다른 작품 항목' · 펜닐 결정: 배우 화면으로 이동·같은 시리즈/배우/제작사·레이블·같은 라이브러리만) 고르기 목록(datalist) — 칸에 글자를 적으면 이 라이브러리에 있는 이름 가운데 맞는 것이 아래에 나옴
    // ★ (2026-12-11 23:18, 538차) TMDB 원래 언어 코드(ko·en…) → 화면 언어 이름(한국어·영어). 모르면 코드 그대로
    let _lnF = null;
    function langName(c) {
        c = String(c || '');
        if (!/^[a-z]{2,3}$/.test(c)) return '';
        try { if (!_lnF) _lnF = new Intl.DisplayNames([document.documentElement.lang || 'ko'], { type: 'language' }); return _lnF.of(c) || c; } catch (e) { return c; }
    }
    function edLists() {
        const N = ED.names || {};
        const one = (k) => '<datalist id="mx-dl-' + k + '">' + (N[k] || []).map((v) => '<option value="' + esc(v) + '"></option>').join('') + '</datalist>';
        return '<div id="mx-e-dls" hidden>' + ['s', 'st', 'lb', 'a'].map(one).join('') + '</div>';
    }
    async function edUpload(file, slot) {
        if (!file || !/^image\//.test(file.type || '') || file.size > 20 * 1024 * 1024) return { success: false, error: T('mx_ed_badimg') };
        const go = () => {
            const fd = new FormData();
            fd.append('key', ED.it.key); fd.append('slot', slot); fd.append('file', file);
            return fetch('api.php?action=media_edit_upload&lib=' + encodeURIComponent(ED.lib), { method: 'POST', credentials: 'same-origin', headers: { 'X-CSRF-Token': MX.csrf || '' }, body: fd })
                .then((r) => r.json()).catch(() => null);
        };
        let r = await go();
        if (r && r.csrf_error) {
            try { const t = await fetch('api.php?action=csrf_token', { credentials: 'same-origin' }).then((x) => x.json()); const tk = t && (t.token || t.csrf_token); if (tk) { MX.csrf = tk; r = await go(); } } catch (e) {}   // 서버는 'token' 으로 줌
        }
        return r || { success: false, error: T('mx_load_fail') };
    }
    async function edAfterSave(msg) {
        toast(msg);
        if (ED.names) ED.names.old = 1;   // ★ (2026-12-11 10:40, 520차 재점검 재현) 다음에 고치기 창을 열 때 이름 목록을 다시 받음
        delete S.libData[String(ED.lib)]; delete S.libData[ED.lib];   // 목록도 새로 받게(고친 제목·그림)
        S.peopleCache = null; S.findCache = null;   // ★ (2026-12-21 12:23, 713차 시험 재현) 배우 보기(S.peopleCache)·찾기(S.findCache)도 1분 기억 → 묶음·정보를 바꾼 직후 옛 편수·옛 묶음이 보였음(재현: 상세에서 SerX 5·6화를 뺀 직후 배우 보기 3편·찾기 1장 — 새로 불러오면 5편·3장) → 함께 지움
        libDrop[String(ED.lib)] = Date.now();   // ★ (2026-12-11 07:19, 514차 펜닐 제보 '정보 고치기에서 연결 > 인터넷 정보 안 씀 하면 목록에 썸네일 등도 새로고침 안 해도 자동으로 갱신이 되어야') 지금 받는 중인 옛 목록도 받아 두지 않게
        const key = ED.it.key;
        await viewItem(S.renderSeq, ED.lib, key);   // 뒤 상세 화면 새로
        if (!main.querySelector(BGS)) bgOff();   // ★ (2026-12-14 23:13, 593차 점검 재현 — 588차가 만든 문제) 이어 붙이기 배경: 정보 고치기로 인터넷 정보를 꺼서 배경 그림이 없어져도(route 를 안 거침) 예전 그림이 뒤에 남았음 → 새 화면에 선명한 배경 그림이 없으면 지움(있으면 그 그림이 열릴 때 바뀜)
        if (S.curItem && S.curItem.key === key && !modal.hidden && modal.dataset.kind === 'edit') { ED.it = S.curItem; ED.st = edState(S.curItem); ED.resetArm = 0; drawEdit(); }
    }
    async function edSave() {
        if (ED.busy) return;
        const st = ED.st;
        const body = { key: ED.it.key, f: {} };
        ED_TEXT.concat(ED_LIST).forEach((k) => { body.f[k] = String(st.f[k] || '').trim(); });
        body.poster = st.poster ? st.poster.id : '';
        body.backdrop = st.backdrop ? st.backdrop.id : '';
        if (st.stillsOwn) body.stills = st.stills.map((x) => x.id);
        if (st.castOwn) body.cast = st.cast.filter((p) => String(p.n || '').trim()).map((p) => ({ n: p.n, r: p.r, p: p.p || '', u: p.p ? '' : (p.u || '') }));
        if (st.setMode !== 'own') body.f.set = '';   // ★ (2026-12-11 14:41, 527차 펜닐 요청 '정보 고치기 자세히 시리즈 고르기 방식 개선 — 스틸컷처럼 · 자동·직접 입력·목록 모두 만족')
        if (st.setMode === 'none') body.noset = 1;
        const r = await api('media_edit_save', { lib: ED.lib }, 'POST', body);
        if (!r || !r.success) { toast((r && r.error) || T('mx_load_fail'), true); return; }
        await edAfterSave(T('mx_ed_saved'));
    }
    // ★ (2026-12-10 23:11, 512차 펜닐 요청 '잘못 매칭된 것들은 정보 고치기에서 초기화한다든가 뭔가 있어야') [연결] — TMDB 에서 찾기 · 고르기(번호 고정) · 인터넷 정보 안 씀 · 자동으로 다시 찾기(받아 둔 것을 지우고)
    // ★ (2026-12-10 23:22, 513차 재점검 재현) 기다리는 동안 창을 닫고 '라이브러리 관리'를 열면 그 창 안이 고치기 화면으로 덮였음 — 고치기 창이 열려 있을 때만 다시 그림
    const edShown = () => !modal.hidden && modal.dataset.kind === 'edit';
    async function edFind() {
        if (ED.busy || !String(ED.lq || '').trim()) return;
        const it0 = ED.it;
        ED.busy++; ED.lfinding = true; drawEdit();
        const r = await api('media_edit_find', { lib: ED.lib }, 'POST', { key: ED.it.key, q: String(ED.lq).trim(), year: String(ED.ly || '').trim(), prov: ED.lp || 'tmdb', keys: ED.grp && ED.grp.length ? ED.grp : [] /* 734차: 묶음에서 몇 편이 연결됐는지(gl) */ });   // ★ (2026-12-12 23:22, 562차) 고른 정보처로
        if (ED.it !== it0) return;
        ED.busy = Math.max(0, ED.busy - 1); ED.lfinding = false;
        if (!r || !r.success) { toast((r && r.error) || T('mx_load_fail'), true); if (edShown()) drawEdit(); return; }
        ED.lres = r.list || []; ED.gl = r.gl || {};
        if (edShown()) drawEdit();
    }
    async function edLink(mode, id, pv) {   // ★ (2026-12-12 23:22, 562차) mode an(AniList 번호)·mt(MetaTube 정보처 pv + 번호)
        if (ED.busy) return;
        const it0 = ED.it, keep = ED.st;   // ★ (2026-12-10 23:22, 513차 재점검 재현) 다른 탭에 적고 아직 [저장] 안 한 것 — 종전엔 연결을 바꾸면 사라졌음(서버의 고친 기록은 연결만 바뀜)
        ED.busy++; drawEdit();
        const keys = ED.all && ED.grp && ED.grp.length ? ED.grp : [];   // ★ (2026-12-13 00:20, 563차) 묶음 회차 모두
        const r = await api('media_edit_link', { lib: ED.lib }, 'POST', { key: ED.it.key, mode, id: id || 0, pv: pv || '', keys });
        if (ED.it !== it0) return;
        ED.busy = Math.max(0, ED.busy - 1);
        if (!r || !r.success) { toast((r && r.error) || T('mx_load_fail'), true); if (edShown()) drawEdit(); return; }
        // 734차: 찾아 둔 목록은 그대로 두고(종전 ED.lres = null — 연결을 취소하면 목록이 사라져 다시 찾아야 했음) 연결 상태만 새로 받음(아래 edFind)
        const again = Array.isArray(ED.lres) && mode !== 'fton' && mode !== 'ftoff';
        // ★ (2026-12-25 15:09, 735차 재검토 재현) 옛 편수를 바로 버림 — 종전엔 다시 받기(edFind)가 실패하면 취소한 작품에 '4편 중 4편 연결'이 남았음. 묶음 모두에 한 일은 결과를 알고, 그 밖엔 다시 받을 때까지 모름(null)
        if (again) ED.gl = keys.length && mode !== 'auto' ? (mode === 'off' ? {} : { [pv ? pv + '/' + id : id]: r.n }) : null;
        await edAfterSave(r.n > 1 ? T('mx_ed_l_donen', { n: r.n }) : T(mode === 'fton' || mode === 'ftoff' ? 'mx_ed_saved' : mode === 'tmdb' || mode === 'an' || mode === 'mt' ? 'mx_ed_l_done' : (mode === 'off' ? 'mx_ed_l_offdone' : 'mx_ed_l_autodone')));
        if (ED.it && ED.it.key === it0.key && edShown()) { ED.st = keep; drawEdit(); if (again && ED.tab === 'link') edFind(); }
    }
    $('#mx-modal-body').addEventListener('keydown', (e) => {
        if (modal.dataset.kind === 'edit' && e.key === 'Enter' && e.target && e.target.dataset && e.target.dataset.el && e.target.dataset.el !== 'all') { e.preventDefault(); edFind(); }
        if (modal.dataset.kind === 'edit' && e.target && e.target.dataset && e.target.dataset.ssi) setSugKey(e);   // ★ (2026-12-11 14:41, 527차) 시리즈 찾기 목록 — 위·아래·Enter·Esc
    });
    // ★ (2026-12-11 14:41, 527차 펜닐 요청 '정보 고치기 자세히 시리즈 고르기 방식 개선 — 스틸컷처럼 · 자동·직접 입력·목록 모두 만족')
    //   시리즈 찾는 목록: 이름 칸 아래(위)에 뜨는 작은 목록 — 고르면 칸에 들어감, 칸을 떠나면 닫힘
    const sNorm = (v) => String(v || '').toLowerCase().replace(/\s+/g, '');
    function setSugList() {
        const inp = $('#mx-e-set');
        const N = (ED.names && Array.isArray(ED.names.s)) ? ED.names.s : [];
        const q = sNorm(inp ? inp.value : '');
        return N.filter((n) => !q || sNorm(n).indexOf(q) !== -1);
    }
    function setSug(show) {
        const inp = $('#mx-e-set'), box = $('#mx-e-ssug');
        if (!inp || !box) return;
        if (!show) { box.hidden = true; box.innerHTML = ''; inp.setAttribute('aria-expanded', 'false'); ED.sugI = -1; return; }
        const C = (ED.names && ED.names.sc) || {};
        const hits = setSugList(), list = hits.slice(0, 6), raw = inp.value.trim();
        if (ED.sugI >= list.length) ED.sugI = list.length - 1;
        let h = list.map((n, i) => '<button type="button" role="option" tabindex="-1" class="mx-ssug-i' + (i === ED.sugI ? ' on' : '') + '" aria-selected="' + (i === ED.sugI) + '" data-ss="' + esc(n) + '"><span>' + esc(n) + '</span>'
            + (C[n] ? '<small>' + esc(T('mx_ed_set_n', { n: C[n] })) + '</small>' : '') + '</button>').join('');
        if (hits.length > list.length) h += '<div class="mx-ssug-x">' + esc(T('mx_ed_set_more', { n: hits.length - list.length })) + '</div>';
        if (raw && !hits.some((n) => sNorm(n) === sNorm(raw))) h += '<div class="mx-ssug-x">' + esc(T('mx_ed_set_new', { n: raw })) + '</div>';
        box.innerHTML = h;
        box.hidden = !h;
        inp.setAttribute('aria-expanded', h ? 'true' : 'false');
    }
    function setSugPick(name) {
        const inp = $('#mx-e-set');
        if (!inp) return;
        inp.value = name; ED.st.f.set = name;
        setSug(false);
    }
    function setSugKey(e) {
        const box = $('#mx-e-ssug');
        const n = Math.min(6, setSugList().length);
        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
            e.preventDefault();
            if (!n) return;
            if (!box || box.hidden) ED.sugI = -1;
            ED.sugI = e.key === 'ArrowDown' ? (ED.sugI + 1) % n : (ED.sugI <= 0 ? n - 1 : ED.sugI - 1);
            setSug(true);
        } else if (e.key === 'Enter') {
            e.preventDefault();
            if (box && !box.hidden && ED.sugI >= 0 && ED.sugI < n) setSugPick(setSugList()[ED.sugI]); else setSug(false);
        } else if (e.key === 'Escape' && box && !box.hidden) { e.preventDefault(); e.stopPropagation(); setSug(false); }   // 목록만 닫음(창은 그대로)
    }
    $('#mx-modal-body').addEventListener('mousedown', (e) => {   // 누르는 순간 칸이 포커스를 잃어 목록이 닫히기 전에 고름
        const b = e.target && e.target.closest ? e.target.closest('[data-ss]') : null;
        if (!b || modal.dataset.kind !== 'edit') return;
        e.preventDefault();
        setSugPick(b.dataset.ss);
    });
    $('#mx-modal-body').addEventListener('focusin', (e) => { if (modal.dataset.kind === 'edit' && e.target && e.target.dataset && e.target.dataset.ssi) { ED.sugI = -1; setSug(true); } });
    $('#mx-modal-body').addEventListener('focusout', (e) => { if (modal.dataset.kind === 'edit' && e.target && e.target.dataset && e.target.dataset.ssi) setSug(false); });
    // 지금 상세에 보이는 출연(TMDB·MetaTube·NFO)을 그대로 가져와 고칠 수 있게 — 사진은 원래 주소를 그대로 씀
    function edLoadCast() {
        const it = ED.it, sid = it.storage_id;
        let list = [];
        if (Array.isArray(it.cast) && it.cast.length) list = it.cast.map((c) => ({ n: c.name || '', r: c.role || '', u: tmdbImg(c.img, 'w185') || '' }));
        else if (Array.isArray(it.people) && it.people.length) list = it.people.map((p) => ({ n: p.name || '', r: p.role || '', u: p.file ? thumbUrl(sid, p.file, 200) : (p.url || '') }));
        else if (Array.isArray(it.mcast) && it.mcast.length) list = it.mcast.map((c) => ({ n: c.name || '', r: '', u: c.img || '' }));
        else if (Array.isArray(it.actors)) list = it.actors.map((n) => ({ n: String(n), r: '', u: '' }));
        list = list.filter((p) => p.n).slice(0, 60).map((p) => { const u = cssUrl(p.u); return { n: p.n, r: p.r, p: '', u, url: u }; });   // ★ (2026-12-10 13:57, 509차 재점검 재현) 주소의 따옴표·괄호는 %로(서버는 따옴표 든 주소를 받지 않음)
        if (!list.length) { toast(T('mx_ed_cast_none'), 'info'); return; }
        ED.st.cast = list;
        drawEdit();
    }
    $('#mx-modal-body').addEventListener('input', (e) => {
        if (modal.dataset.kind !== 'edit' || !ED.st) return;
        const t = e.target;
        if (t.dataset.el === 'q') { ED.lq = t.value; return; }   // ★ (2026-12-10 23:11, 512차 펜닐 요청 '잘못 매칭된 것들은 정보 고치기에서 초기화한다든가 뭔가 있어야')
        if (t.dataset.el === 'y') { ED.ly = t.value; return; }
        if (t.dataset.el === 'all') { ED.all = t.checked ? 1 : 0; drawEdit(); return; }
        if (t.dataset.el === 'ft') { edLink(t.checked ? 'fton' : 'ftoff'); return; }   // ★ (2026-12-19 11:35, 676차)   /* ★ (2026-12-13 00:36, 564차) 설명 글 바꿈 */   // ★ (2026-12-13 00:20, 563차)
        if (t.dataset.ef) { ED.st.f[t.dataset.ef] = t.value; if (t.dataset.ssi) { ED.sugI = -1; setSug(true); } }   // ★ (2026-12-11 14:41, 527차) 시리즈 — 적는 대로 찾음
        else if (t.dataset.cn !== undefined) { const p = ED.st.cast[Number(t.dataset.cn)]; if (p) p.n = t.value; }
        else if (t.dataset.cr !== undefined) { const p = ED.st.cast[Number(t.dataset.cr)]; if (p) p.r = t.value; }
    });
    $('#mx-modal-body').addEventListener('change', async (e) => {
        if (modal.dataset.kind !== 'edit' || !ED.st) return;
        const t = e.target;
        if (t.dataset.em === 'stills') { ED.st.stillsOwn = t.value === '1'; drawEdit(); return; }
        if (t.dataset.em === 'set') { ED.st.setMode = t.value; drawEdit(); if (t.value === 'own') { const i = $('#mx-e-set'); if (i) i.focus(); } return; }   // ★ (2026-12-11 14:41, 527차 펜닐 요청 '정보 고치기 자세히 시리즈 고르기 방식 개선 — 스틸컷처럼 · 자동·직접 입력·목록 모두 만족')
        if (t.dataset.em === 'cast') { ED.st.castOwn = t.value === '1'; drawEdit(); return; }
        if (!t.dataset.eu || !t.files || !t.files.length) return;
        const slot = t.dataset.eu, idx = Number(t.dataset.ei), files = Array.from(t.files).slice(0, slot === 'still' ? Math.max(0, 30 - ED.st.stills.length) : 1);
        const it0 = ED.it;
        ED.busy++; ED.upBusy = (ED.upBusy || 0) + 1; drawEdit();   // ★ (2026-12-12 00:30, 542차 펜닐 화면 'MetaTube 로 연결된 작품의 [연결] 탭 — 찾는 중… · 저장 단추 올리는 중…') upBusy: 그림 올리는 중(저장 단추 '올리는 중…') — 종전엔 찾기·연결 바꾸는 동안에도 '올리는 중…'
        for (const f of files) {
            const r = await edUpload(f, slot);
            if (ED.it !== it0) break;   // 그사이 다른 작품 창을 열었으면 버림
            if (!r || !r.success) { toast((r && r.error) || T('mx_load_fail'), true); continue; }
            const im = { id: r.id, url: r.url };
            if (slot === 'poster' || slot === 'backdrop') ED.st[slot] = im;
            else if (slot === 'still') ED.st.stills.push(im);
            else if (slot === 'actor' && ED.st.cast[idx]) { ED.st.cast[idx].p = r.id; ED.st.cast[idx].url = r.url; ED.st.cast[idx].u = ''; }
        }
        ED.upBusy = Math.max(0, (ED.upBusy || 0) - 1);
        if (ED.it === it0) { ED.busy = Math.max(0, ED.busy - 1); if (edShown()) drawEdit(); }   // ★ (2026-12-10 23:22, 513차 재점검 재현) 창을 닫고 '라이브러리 관리'를 열면 덮였음
    });
    $('#mx-modal-body').addEventListener('click', async (e) => {
        if (modal.dataset.kind !== 'edit' || !ED.st) return;
        const b = e.target.closest('button');
        if (!b) return;
        if (b.dataset.et) { ED.tab = b.dataset.et; drawEdit(); return; }
        if (b.dataset.ex) { ED.st[b.dataset.ex] = null; drawEdit(); return; }
        if (b.dataset.sx !== undefined) { ED.st.stills.splice(Number(b.dataset.sx), 1); drawEdit(); return; }
        if (b.dataset.cx !== undefined) { ED.st.cast.splice(Number(b.dataset.cx), 1); drawEdit(); return; }
        if (b.dataset.lid !== undefined) { edLink('tmdb', Number(b.dataset.lid)); return; }   // ★ (2026-12-10 23:11, 512차 펜닐 요청 '잘못 매칭된 것들은 정보 고치기에서 초기화한다든가 뭔가 있어야')
        if (b.dataset.aid !== undefined) { edLink('an', Number(b.dataset.aid)); return; }   // ★ (2026-12-12 23:22, 562차) AniList 작품으로
        if (b.dataset.mid !== undefined) { edLink('mt', String(b.dataset.mid), String(b.dataset.mpv || '')); return; }   // ★ (2026-12-12 23:22, 562차) MetaTube 작품으로
        if (b.dataset.lp) { if (ED.busy || b.dataset.lp === ED.lp) return; ED.lp = b.dataset.lp; ED.lq = undefined; ED.ly = ''; ED.lres = null; ED.lauto = 0; drawEdit(); return; }   // ★ (2026-12-12 23:22, 562차) 찾을 정보처 바꾸기
        const a = b.dataset.e;
        if (a === 'l-find') { edFind(); return; }
        if (a === 'l-auto') { edLink('auto'); return; }
        if (a === 'l-pin') {   // ★ (2026-12-25 15:54, 736차 펜닐 요청·화면 '중간에 있는 건 자동 연결할지 구분 및 버튼 개선 — 선택하는 것') [직접 고름] — 지금 보이는 작품에 고정, 없으면 찾기 칸으로
            const it = ED.it, p = it.from_mt ? 'mt' : (it.from_an ? 'an' : (it.from_tmdb ? 'tmdb' : '')), L = ((it.edit || {}).links || []).find((x) => x.p === p && x.st === 'ok');
            if (L && L.id && (it.edit || {}).net !== 'off') { edLink(p, L.id, L.pv || ''); return; }
            toast(T('mx_ed_l_pickhow'), 'info'); const q = $('#mx-e-lq'); if (q) q.focus(); return;
        }
        if (a === 'l-off' || a === 'l-cut' /* 734차 [연결 취소] */) { edLink('off'); return; }
        if (a === 'cancel') closeModal();
        else if (a === 'save') edSave();
        else if (a === 'cast-add') { ED.st.cast.push({ n: '', r: '', p: '', u: '', url: '' }); drawEdit(); const ins = $('#mx-modal-body').querySelectorAll('[data-cn]'); if (ins.length) ins[ins.length - 1].focus(); }
        else if (a === 'cast-load') edLoadCast();
        else if (a === 'reset') {
            if (ED.busy) return;   // ★ (2026-12-10 13:57, 509차 재점검 재현) 올리는 중엔 막음 — 종전엔 눌러지고 뒤 화면을 새로 그려 [저장]이 '올리는 중…'에 멈춤
            if (!ED.resetArm) { ED.resetArm = 1; drawEdit(); setTimeout(() => { if (ED.resetArm) { ED.resetArm = 0; if (!modal.hidden && modal.dataset.kind === 'edit') drawEdit(); } }, 4000); return; }
            const r = await api('media_edit_clear', { lib: ED.lib }, 'POST', { key: ED.it.key });
            if (!r || !r.success) { toast((r && r.error) || T('mx_load_fail'), true); return; }
            await edAfterSave(T('mx_ed_reset_done'));
        }
    });

    const M = { edit: null, browsePath: '', sid: 0 };
    modal.addEventListener('input', (e) => {   // ★ (2026-12-18 00:27, 649차) 상세 배경 조정 미리보기 — 움직이는 대로 뒤 화면에
        const el = e.target;
        if (!el || (el.id !== 'mx-ba-op' && el.id !== 'mx-ba-bl' && el.id !== 'mx-ba-dk') || !M.bga) return;   // 664차: 어두운 막도
        const k = el.id === 'mx-ba-op' ? 'op' : (el.id === 'mx-ba-bl' ? 'bl' : 'dk'), n = Number(el.value);
        M.bga[k] = n;
        const t = $('#' + el.id + '-v'); if (t) t.textContent = bgaTxt(k, n);
        bgAdj(M.bga.op, M.bga.bl, M.bga.dk);
    });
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
        let h = '<div class="mx-ftop"><button type="button" class="mx-btn" data-m="list">' + ico('back') + esc(T('mx_m_list')) + '</button><h3>' + esc(T('mx_m_common')) + '</h3>'
            + (SEC !== 'photo' ? '<button type="button" class="mx-btn" data-m="home">' + esc(T('mx_m_home')) + ' ›</button>' : '') + '</div>'   // ★ (2026-12-15 01:55, 599차 펜닐 요청 '홈 줄 기준 날짜·개수를 라이브러리 공통 설정에서 조정' · 펜닐 결정: 공통 설정 안 [홈 화면 ›], 날짜 기준은 둘 다 고르게·기본 '들어온 날') 홈 화면 설정 쪽으로(위쪽 줄 — 창 높이 그대로)
            + nstatHtml(r.net)   // ★ (2026-12-15 14:53, 609차 펜닐 요청 '연결 지원되는 것 모두와 지금 연결되는 것을 다 표기' · 펜닐 결정: 공통 설정 위 한 줄) 종전 설명 한 줄 자리에 연결처 상태를 같이(창 높이 그대로)
            + '<div class="mx-field"><div class="mx-2col' + (SEC === 'photo' ? ' one' : '') + '"><div><label for="mx-c-rf">' + esc(T('mx_m_rf')) + '</label><select class="mx-select" id="mx-c-rf">'   // ★ (2026-12-14 13:57, 585차 재현 — 584차 '상세 배경' 칸이 공통 설정 창을 길게 해 1366×768·1280×800 에서 스크롤이 생김(583차 717px → 584차 795px, 창 안 669px)) → '자동 다시 읽기'와 '상세 배경'을 한 줄 두 칸으로
            + [10, 30, 60, 360, 1440, 0].map((n) => '<option value="' + n + '"' + (Number(sec.refresh === undefined ? 30 : sec.refresh) === n ? ' selected' : '') + '>' + esc(rfLabel(n)) + '</option>').join('') + '</select></div>'
            + (SEC !== 'photo' ? '<div>' + (SEC === 'music' ? '<label for="mx-c-bg">' + esc(T('mx_m_bg')) + '</label>' : '<div class="mx-lrow"><label for="mx-c-bg">' + esc(T('mx_m_bg')) + '</label><button type="button" class="mx-linkbtn" data-m="bgadj">' + esc(T('mx_bga_open')) + '</button></div>') + '<select class="mx-select" id="mx-c-bg" title="' + esc(T(SEC === 'music' ? 'mx_m_bg_mhint' : 'mx_m_bg_hint')) + '">'
                + (SEC === 'music' ? ['top', 'full'] : ['top', 'full', 'fill']).map((g) => '<option value="' + g + '"' + ((SEC === 'music' && sec.bg === 'fill' ? 'full' : (sec.bg || 'top')) === g ? ' selected' : '') + '>' + esc(T(SEC === 'music' && g === 'full' ? 'mx_m_bg_mfull' : 'mx_m_bg_' + g)) + '</option>').join('') + '</select></div>' : '') + '</div>'   // ★ (2026-12-14 22:46, 591차 펜닐 요청 '음악은 원래대로 — 안 맞네') 음악은 위쪽만·화면 전체 두 가지(589차 '꽉 채움'으로 저장돼 있으면 화면 전체로 보임 — 같은 모양)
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
    // ★ (2026-12-18 00:27, 649차 펜닐 요청 '미디어 상세 배경 밝기·선명도·흐림 % 조정' · 펜닐 결정: 공통 설정 안 [상세 배경 ›] · 흐림은 모든 배경 · 밝기 하나 · 미디어만)
    //   상세 배경 조정 화면 — 밝기(그림 진하기 10~100%)·흐림(0% 선명 ~ 100% 종전 표지 배경만큼, 모든 배경). 움직이면 뒤 상세 화면에 바로 보이고(미리보기) [저장]해야 남음.
    //   값이 없으면 '기본' = 종전 모양(진짜 배경 35%·선명, 표지로 만든 배경 40%·흐림 24px). [기본값으로] 는 둘 다 기본으로(저장해야 남음). [저장]해도 닫지 않음
    function bgaHtml() {
        const v = M.bga || { op: null, bl: null, dk: null };
        const row = (id, k, lab, val, min, hint) => '<div class="mx-field"><div class="mx-lrow"><label for="' + id + '">' + esc(T(lab)) + '</label><span class="mx-bgav" id="' + id + '-v">' + esc(bgaTxt(k, val)) + '</span></div>'
            + '<input type="range" class="mx-range" id="' + id + '" min="' + min + '" max="100" step="5" value="' + (val == null ? (k === 'op' ? 35 : (k === 'dk' ? (document.body.classList.contains('mx-bgfix') ? 100 : 0) : 0)) : val) + '" aria-describedby="' + id + '-d">'
            + '<span class="mx-hint" id="' + id + '-d">' + esc(T(hint)) + '</span></div>';
        return '<div class="mx-ftop"><button type="button" class="mx-btn" data-m="common">' + ico('back') + esc(T('mx_m_common')) + '</button><h3>' + esc(T('mx_bga_title')) + '</h3></div>'
            + '<p class="mx-hint">' + esc(T('mx_bga_d')) + '</p>'
            + row('mx-ba-op', 'op', 'mx_bga_op', v.op, 10, 'mx_bga_op_h')
            + row('mx-ba-bl', 'bl', 'mx_bga_bl', v.bl, 0, 'mx_bga_bl_h')
            + row('mx-ba-dk', 'dk', 'mx_bga_dk', v.dk, 0, 'mx_bga_dk_h')   // ★ (2026-12-18 23:50, 664차 펜닐 요청 '이어 붙이기·꽉 채움은 상세 배경 조정에서 가장 밝고 쨍함 ~ 어두운 막(위 15%→가운데 55%→아래 80%)까지 간단하면서 조정 가능하게 · 위쪽만은 제외')
            + '<div class="mx-modal-foot"><button type="button" class="mx-btn" data-m="bgdef" style="margin-right:auto">' + esc(T('mx_bga_reset')) + '</button>'
            + '<button type="button" class="mx-btn" data-m="cancel">' + esc(T('mx_m_cancel')) + '</button>'
            + '<button type="button" class="mx-btn primary" data-m="bgsave">' + esc(T('mx_m_save')) + '</button></div>';
    }
    const bgaTxt = (k, val) => val == null ? T(k === 'op' ? 'mx_bga_def_op' : (k === 'dk' ? 'mx_bga_def_dk' : 'mx_bga_def_bl')) : val + '%';   // 664차: 어두운 막
    // ★ (2026-12-15 01:55, 599차 펜닐 요청 '홈 줄 기준 날짜·개수를 라이브러리 공통 설정에서 조정' · 펜닐 결정: 공통 설정 안 [홈 화면 ›], 날짜 기준은 둘 다 고르게·기본 '들어온 날')
    //   홈 화면 설정 — 줄마다 개수(미디어: 이어 보기·새로 추가·골라 보기 / 음악: 최근 들은 앨범·새로 추가·오늘의 앨범)와 '새로 추가' 날짜 기준. 이 화면의 모든 사용자에게 같이 씀. [저장]해도 닫지 않음
    function homeHtml(r) {
        const sec = r.sec || {}, mu = SEC === 'music';
        // ★ (2026-12-15 14:46, 609차 펜닐 요청 '이어보기/골라보기/새로추가 · 최근 들은 앨범/오늘의 앨범/새로 추가 설명을 제대로 — 골라보기·오늘의 앨범은 랜덤인가' · 펜닐 결정: 무작위는 지금처럼 열 때마다) 줄마다 무엇을 보여 주는지 한 줄(hint)
        const one = (id, k, vals, def, lab, hint) => '<div class="mx-field"><label for="' + id + '">' + esc(lab) + (hint ? '<span class="mx-lhint" id="' + id + '-d">' + esc(hint) + '</span>' : '') + '</label><select class="mx-select" id="' + id + '"' + (hint ? ' aria-describedby="' + id + '-d"' : '') + '>'   // 설명은 제목 옆 같은 줄(창 높이 그대로 — 휴대폰도 스크롤 없게)
            + vals.map((n) => '<option value="' + n + '"' + (Number(sec[k] === undefined ? def : sec[k]) === n ? ' selected' : '') + '>' + esc(T('mx_m_hn', { n })) + '</option>').join('') + '</select></div>';
        let h = '<div class="mx-ftop"><button type="button" class="mx-btn" data-m="common">' + ico('back') + esc(T('mx_m_common')) + '</button><h3>' + esc(T('mx_m_home')) + '</h3></div>'
            + '<p class="mx-hint">' + esc(T('mx_m_home_d')) + '</p>'
            + (mu ? one('mx-h-rc', 'h_recent', [10, 20, 30], 20, T('mu_recent_played'), T('mx_m_hd_recent')) : one('mx-h-ct', 'h_cont', [6, 12, 20, 30], 12, T('mx_continue'), T('mx_m_hd_cont')))
            + one('mx-h-nw', 'h_new', [8, 16, 24, 32], 16, T('mx_recent'), T(mu ? 'mx_m_hd_new_mu' : 'mx_m_hd_new'))
            + one('mx-h-pk', 'h_pick', [8, 16, 24, 32], 16, T(mu ? 'mu_today' : 'mx_pick'), T(mu ? 'mx_m_hd_today' : 'mx_m_hd_pick'))
            + '<div class="mx-field"><label for="mx-h-nb">' + esc(T('mx_m_newby')) + '</label><select class="mx-select" id="mx-h-nb">'
            + ['added', 'mtime'].map((g) => '<option value="' + g + '"' + ((sec.new_by || 'added') === g ? ' selected' : '') + '>' + esc(T('mx_m_newby_' + g)) + '</option>').join('') + '</select>'
            + '<span class="mx-hint">' + esc(T('mx_m_newby_hint')) + '</span></div>';
        return h + '<div class="mx-modal-foot"><button type="button" class="mx-btn" data-m="cancel">' + esc(T('mx_m_cancel')) + '</button>'
            + '<button type="button" class="mx-btn primary" data-m="hsave">' + esc(T('mx_m_save')) + '</button></div>';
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
        h += '<p class="mx-hint mx-henv">' + esc(T('mx_h_server')) + ': ' + esc({ win: 'Windows', mac: 'macOS', linux: 'Linux' }[env.os] || env.os) + (env.win_build > 0 ? ' ' + esc(T('mx_h_build', { n: env.win_build })) : '') + (env.pkg ? ' (' + esc(env.pkg) + ')' : '')   // 654차: 윈도 빌드·리눅스 꾸러미 관리자도
            + (env.in_docker ? ' (Docker)' : '') + ' · ' + esc(T(env.oo ? 'mx_h_oo_on' : 'mx_h_oo_off')) + (used.length ? ' · ' + esc(T('mx_h_ports', { p: used.join(', ') })) : '')
            + (env.tls === 'ok' || (env.os === 'win' && env.ca_ok) ? ' · ' + esc(T('mx_h_ca_ok')) : '')   // 653차: 실제 보안 연결 시험이 되면(리눅스도)
            + (k === 'sk' && env.sk_running ? ' · <b>' + esc(T('mx_h_sk_running', { v: env.sk_running })) + '</b>' : '') + '</p>';   // ★ (2026-12-12 13:48, 552차) Shoko 가 이미 돌면 이 줄에 — 설치 명령은 그대로(창 높이 그대로)
        const steps = [];
        if (k !== 'mt' && !env.ca_ok && (env.os !== 'win' || env.in_docker)) {   // ★ (2026-12-18 10:40, 653차 펜닐 요청 'cacert.pem — 설정 방법·생성, 서버 환경에 따라 자동으로 알려 주기' · 펜닐 결정: 관리 창에 경고 줄 · 복사용 명령 한 줄)
            //   윈도가 아닌 서버(도커 포함)에서 보안 연결 시험이 인증서로 실패 — 시스템 인증서 묶음(ca-certificates) 설치. 도커면 FileStation 이 도는 컨테이너 안에서
            //   ★ (2026-12-18 10:57, 654차 펜닐 요청 '서버의 환경에 맞게 보여 주는 거지? → 알아서 개선') 맥은 Homebrew 명령 · 리눅스는 이 서버 배포판(/etc/os-release)의 꾸러미 관리자 명령 하나만(모르면 종전 apt·dnf 함께) · 도커 안은 sudo 없이(컨테이너는 보통 root)
            //   php.ini 에 curl.cainfo 를 지정해 두었으면(리눅스는 지정하지 않아도 시스템 인증서를 씀) 그 줄이 맞지 않을 수 있어 까닭·지우는 단계도
            const su = env.in_docker ? '' : 'sudo ';
            const PK = { apt: su + 'apt-get install -y ca-certificates && ' + su + 'update-ca-certificates', dnf: '(' + su + 'dnf install -y ca-certificates || ' + su + 'yum install -y ca-certificates) && ' + su + 'update-ca-trust',
                yum: su + 'yum install -y ca-certificates && ' + su + 'update-ca-trust', apk: su + 'apk add --no-cache ca-certificates && ' + su + 'update-ca-certificates',
                zypper: su + 'zypper install -y ca-certificates && ' + su + 'update-ca-certificates', pacman: su + 'pacman -S --noconfirm ca-certificates && ' + su + 'update-ca-trust' };
            const cmd = env.os === 'mac' ? 'brew reinstall ca-certificates openssl@3' : (PK[env.pkg] || su + 'apt-get install -y ca-certificates || ' + su + 'dnf install -y ca-certificates\n' + su + 'update-ca-certificates || ' + su + 'update-ca-trust');
            steps.push('<b>' + esc(T('mx_h_ca_tl')) + '</b>' + (env.ca_set && env.ca_why ? ' <span class="mx-sslw">' + esc(T('mx_h_ca_why_' + env.ca_why)) + '</span>' : ''));
            steps.push(esc(T(env.os === 'mac' ? 'mx_h_ca_lm' : (env.in_docker ? 'mx_h_ca_l1d' : 'mx_h_ca_l1'))) + preHtml(cmd));
            if (env.ca_set) steps.push(esc(T('mx_h_ca_lini')) + (env.php_ini ? ' <span class="mx-hpath">(' + esc(env.php_ini) + ')</span>' : ''));
            steps.push(esc(T('mx_h_ca_3')));
        } else if (k !== 'mt' && !env.ca_ok) {   // 윈도 PHP 에 인증서 파일이 없으면 TMDB·음악(HTTPS)이 'curl 60' 으로 실패 — 먼저
            //   653차: 까닭(지정 안 됨·지정한 파일 없음·파일로 확인 실패)을 제목 뒤에 · 받기는 윈도 기본 curl.exe(윈도 인증서로 확인하며 받음) 명령 한 줄 · 이미 지정돼 있으면 php.ini 단계는 뺌
            const dm = String(env.pem || '').match(/^(.*)[\\/][^\\/]*$/), dir = dm ? dm[1] : '';   // ★ (2026-12-18 11:11, 655차 점검 재현 — php.ini 가 'C:/php/…/cacert.pem' 처럼 / 로 적혀 있으면 cacert.pem 이름의 폴더를 만들어 받기가 실패) \\·/ 둘 다 · 폴더가 없으면(파일 이름만) 폴더 만들기를 뺌
            steps.push('<b>' + esc(T('mx_h_ca_t')) + '</b>' + (env.tls === 'ssl' && env.ca_why ? ' <span class="mx-sslw">' + esc(T('mx_h_ca_why_' + env.ca_why)) + '</span>' : ''));
            const oldWin = env.win_build > 0 && env.win_build < 17063, q1 = (x) => String(x).replace(/'/g, "''");   // ★ (2026-12-18 10:57, 654차 펜닐 요청 '서버의 환경에 맞게 보여 주는 거지? → 알아서 개선') curl.exe 가 없는 옛 윈도(빌드 17063 전 — 윈도 10 1709·서버 2016 이하)는 PowerShell 로(TLS 1.2 켜고) 받음
            steps.push(esc(T('mx_h_ca_1')) + ' — <a href="https://curl.se/ca/cacert.pem" target="_blank" rel="noopener">cacert.pem</a>' + preHtml(oldWin
                ? 'powershell -NoProfile -Command "[Net.ServicePointManager]::SecurityProtocol=[Net.SecurityProtocolType]::Tls12; ' + (dir ? 'New-Item -ItemType Directory -Force -Path \'' + q1(dir) + '\' | Out-Null; ' : '') + 'Invoke-WebRequest -UseBasicParsing -Uri \'https://curl.se/ca/cacert.pem\' -OutFile \'' + q1(env.pem) + '\'"'
                : (dir ? 'mkdir "' + dir + '" 2>nul & ' : '') + 'curl.exe -fsSL -o "' + env.pem + '" https://curl.se/ca/cacert.pem'));
            if (!env.ca_set) steps.push(esc(T('mx_h_ca_2')) + (env.php_ini ? ' <span class="mx-hpath">(' + esc(env.php_ini) + ')</span>' : '') + preHtml('curl.cainfo = "' + env.pem + '"\nopenssl.cafile = "' + env.pem + '"'));
            steps.push(esc(T('mx_h_ca_3')));
        }
        if (k === 'tmdb') {
            steps.push(esc(T('mx_h_tm_1')) + ' — <a href="https://www.themoviedb.org/settings/api" target="_blank" rel="noopener">themoviedb.org</a>');
            steps.push(esc(T('mx_h_tm_2')));
        } else if (k === 'mu') {
            steps.push(esc(T('mx_h_mu_1')));
        } else if (k === 'sk') {   // ★ (2026-12-12 11:50, 548차 펜닐 요청 'Shoko 연결 시험·설정 방법 등 추가') Shoko 설정 도우미 — Shoko 공식 문서(ShokoDocs 63c2419, 2026-12-07) 차례대로
            // ★ (2026-12-12 13:48, 552차 펜닐 요청 '배포환경 서버마다 설치 방법 · 이미 설치돼 있어 화면이 달라진 건가') 이미 돌고 있어도 설치 고르기·명령은 그대로(다시 설치·다른 방법용) — 알림만 위에.
            //   설치판은 Windows 만(Shoko 설치 프로그램은 Windows 용 — 공식 문서: Linux·NAS 는 도커) · Windows 권장 안내는 단추 '설치판 (권장)'과 알아 둘 것으로 · 도커 명령은 운영체제마다: Windows 명령 프롬프트는 $HOME·$(id -u) 를 못 읽어 이름 붙인 볼륨·고정 PUID(공식 예시 1000/100)
            const H = M.skh || {}, win = env.os === 'win' && !env.in_docker, dk = !win || H.docker;
            if (win) h += '<div class="mx-hrow"><span class="mx-flabel">' + esc(T('mx_h_sk_how')) + '</span><div class="mx-radios mx-h2col">'
                + [[0, 'mx_h_sk_inst'], [1, 'mx_h_sk_dk']].map(([v, l]) => '<label><input type="radio" name="mx-h-skdk" value="' + v + '"' + ((dk ? 1 : 0) === v ? ' checked' : '') + '>' + esc(T(l)) + '</label>').join('') + '</div></div>';
            let tz = ''; try { tz = Intl.DateTimeFormat().resolvedOptions().timeZone || ''; } catch (e) {}
            tz = /^[A-Za-z_]+(?:\/[A-Za-z0-9_+-]+){0,2}$/.test(tz) ? ' -e TZ=' + tz : '';   // 공식 compose 예시처럼 시간대(보는 사람 브라우저 기준)
            const skDir = T(win ? 'mx_h_sk_dir_w' : 'mx_h_sk_dir');
            if (!dk) steps.push(esc(T('mx_h_sk_1w')) + ' — <a href="https://shokoanime.com/downloads/" target="_blank" rel="noopener">shokoanime.com</a>');
            else steps.push(esc(T('mx_h_sk_1d', { d: skDir })) + preHtml('docker rm -f shokoserver\ndocker run -d --name shokoserver --restart unless-stopped -p ' + (env.in_docker ? '' : '127.0.0.1:') + '8111:8111 '
                + (win ? '-v shoko-data:/home/shoko/.shoko -v "' + skDir + ':/mnt/anime" -e PUID=1000 -e PGID=100' : '-v "$HOME/.shoko:/home/shoko/.shoko" -v "' + skDir + ':/mnt/anime" -e PUID=$(id -u) -e PGID=$(id -g)') + tz + ' ghcr.io/shokoanime/server:latest'));
            steps.push('<a href="http://localhost:8111/" target="_blank" rel="noopener">http://localhost:8111</a>' + esc(T('mx_h_sk_2')));   // ★ (2026-12-12 13:48, 552차) 주소를 앞으로(한 줄 줄여 창 높이 안에)
            steps.push(esc(T('mx_h_sk_3')));
            steps.push(esc(T('mx_h_sk_4')));
            steps.push(esc(T('mx_h_sk_5')));
            steps.push(esc(T('mx_h_sk_6'))
                + '<div class="mx-keyrow" style="margin-top:6px"><input class="mx-input" id="mx-h-sku" spellcheck="false" autocomplete="off" maxlength="300" value="' + esc(H.url || '') + '" aria-label="' + esc(T('mx_net_sk')) + '">'
                + '<button type="button" class="mx-btn primary" data-m="hsksave">' + esc(T('mx_h_sk_save')) + '</button></div>'
                + '<div class="mx-keyrow" style="margin-top:6px"><input class="mx-input" id="mx-h-skn" autocomplete="off" spellcheck="false" maxlength="100" placeholder="' + esc(T('mx_net_sk_user')) + '" aria-label="' + esc(T('mx_net_sk_user')) + '"><input class="mx-input" id="mx-h-skp" type="password" autocomplete="new-password" maxlength="200" placeholder="' + esc(T('mx_net_sk_pass')) + '" aria-label="' + esc(T('mx_net_sk_pass')) + '"></div>');
            steps.push(esc(T('mx_h_sk_7')));
        } else {
            const H = M.help;
            if (env.mt_running) h += '<p class="mx-hint"><b>' + esc(T('mx_h_running', { p: env.mt_running })) + '</b></p>';   // ★ (2026-12-12 13:48, 552차 펜닐 요청 '이미 설치돼 있어 화면이 달라진 건가 — 서버마다 설치 방법') 이미 대답해도 명령은 그대로(다시 설치·다른 서버용) — 알림만 위에
            h += '<div class="mx-hrow"><span class="mx-flabel">' + esc(T('mx_h_docker')) + '</span><div class="mx-radios mx-h2col">'
                + [[1, 'mx_h_yes'], [0, 'mx_h_no']].map(([v, l]) => '<label><input type="radio" name="mx-h-dk" value="' + v + '"' + ((H.docker ? 1 : 0) === v ? ' checked' : '') + '>' + esc(T(l)) + '</label>').join('') + '</div></div>'
                + (H.docker ? '<div class="mx-hrow"><span class="mx-flabel">WARP</span><div class="mx-radios mx-h2col">'   // ★ (2026-12-08 23:55, 486차 펜닐 요청)
                    + [[1, 'mx_h_warp_on'], [0, 'mx_h_warp_off']].map(([v, l]) => '<label><input type="radio" name="mx-h-wp" value="' + v + '"' + ((H.warp ? 1 : 0) === v ? ' checked' : '') + '>' + esc(T(l)) + '</label>').join('') + '</div></div>' : '')
                + '<div class="mx-hrow"><label class="mx-flabel" for="mx-h-port">' + esc(T('mx_h_port')) + '</label><input class="mx-input mx-hport" id="mx-h-port" inputmode="numeric" maxlength="5" value="' + esc(String(H.port)) + '">'
                + '<label class="mx-flabel" for="mx-h-tok">' + esc(T('mx_h_token')) + '</label><input class="mx-input" id="mx-h-tok" spellcheck="false" autocomplete="off" maxlength="256" value="' + esc(H.token) + '"></div>'
                + (env.in_docker ? '<div class="mx-hrow"><label class="mx-flabel" for="mx-h-addr">' + esc(T('mx_h_addr')) + '</label><input class="mx-input" id="mx-h-addr" spellcheck="false" autocomplete="off" value="' + esc(H.addr) + '"></div>' : '');
            mtCmds(env, H).forEach(([t, c]) => steps.push(esc(t) + (c ? preHtml(c) : (H.docker ? '' : ' — <a href="https://github.com/metatube-community/metatube-server-releases/releases/latest" target="_blank" rel="noopener">GitHub</a>'))));
            if (env.in_docker) steps.push(esc(T('mx_h_dk_in')));
            steps.push('<button type="button" class="mx-btn primary" data-m="hsave">' + esc(T('mx_h_save_test')) + '</button>');
        }
        if (k !== 'mt' && env.ca_ok && steps.length < 1) steps.push(esc(T('mx_h_nothing')));
        h += '<ol class="mx-hsteps">' + steps.map((x) => '<li>' + x + '</li>').join('') + '</ol>';
        if (k === 'mt') h += '<p class="mx-hint">' + esc(T(M.help && M.help.docker && M.help.warp ? 'mx_h_warp_d' : 'mx_h_ip')) + '</p>';
        // ★ (2026-12-09 00:05, 487차 펜닐 요청 '설정 도우미 작업 진행내용으로 최신화') 알아 둘 것 — 파일 이름 규칙·받는 정보가 작품마다 다름·지역락 등 실제로 확인한 것. 접어 두어 창 높이 그대로
        if (k === 'tmdb' || k === 'mt' || k === 'sk') h += '<details class="mx-htips"><summary>' + esc(T('mx_h_tips')) + '</summary><ul>' + T(k === 'tmdb' ? 'mx_h_tm_tips' : (k === 'sk' ? 'mx_h_sk_tips' : 'mx_h_mt_tips')).split('|').map((x) => '<li>' + esc(x.trim()) + '</li>').join('') + '</ul></details>';
        return h;
    }
    const secretAttr = () => ((window.CSS && CSS.supports && CSS.supports('-webkit-text-security', 'disc')) ? 'type="text" data-secret="1"' : 'type="password"');
    // ★ (2026-12-15 14:53, 609차 펜닐 요청 '연결 지원되는 것 모두와 지금 연결되는 것을 다 표기' · 펜닐 결정: 공통 설정 위 한 줄)
    //   지원하는 연결처 전부 — 켜짐(●)·꺼짐(○). 동영상: TMDB(키)·MetaTube(주소)·R18.dev(MetaTube 보완 체크)·AniList(키 필요 없음 — 라이브러리 설정에서 켬)·Shoko(주소·로그인) / 음악: MusicBrainz·가사
    function nstatHtml(net) {
        if (!net || SEC === 'photo') return '<p class="mx-hint">' + esc(T('mx_m_common_d')) + '</p>';
        // ★ (2026-12-16 19:15, 634차 펜닐 요청 '라이브러리 관리·연결 탭 — 주/보조 안 된 것 추가, 보조는 새 줄이 (주와) 안 맞게 — 보조니까') 주 → 그 보조(작게·바로 뒤 · 마우스를 올리면 '보조') 차례. 음악은 앨범 그림(Cover Art Archive — MusicBrainz 와 함께 켜짐)도 주로
        const L = SEC === 'music' ? [['MusicBrainz', net.mu_on, 'mx_ns_mu'], [T('mx_ns_caa_n'), net.mu_on, 'mx_ns_caa'], [T('mx_ns_lrc_n'), net.mu_on, 'mx_ns_lrc', 1], [T('mx_ns_dz_n'), net.mu_on && net.mu_dz !== false, 'mx_ns_dz', 1]]   // ★ (2026-12-15 17:31, 614차 펜닐 요청 '음악 인터넷 정보 개선 — 가수 사진') 가수 사진(Deezer)
            : [['TMDB', net.tmdb_set, 'mx_ns_tmdb'], ['Fanart', !!net.fa_set, 'mx_ns_fa', 1], ['MetaTube', !!net.mt_url, 'mx_ns_mt'], ['R18.dev', !!net.mt_url && net.r18_on, 'mx_ns_r18', 1], ['AniList', true, 'mx_ns_an'], ['Shoko', !!net.sk_url && net.sk_key_set, 'mx_ns_sk', 1]];   // ★ (2026-12-16 17:50, 631차 펜닐 요청 '연동 추가 — 메인·보조 정하고(유료 제외)') Fanart.tv(보조)
        return '<p class="mx-hint mx-nstat" title="' + esc(T('mx_m_common_d')) + '"><span class="mx-sr">' + esc(T('mx_ns_title')) + '</span>'   /* ★ (2026-12-16 17:57, 631차 — Fanart 이 늘어 한 줄을 넘어 1366×768 창에 스크롤 → '연결:' 글은 화면 읽기에만(점·이름은 그대로), 간격 10→8px) */ + L.map((x) => '<span class="mx-ns' + (x[1] ? ' on' : '') + (x[3] ? ' sub' : '') + '" title="' + esc((x[3] ? T('mx_ns_sub') + ' · ' : '') + T(x[2]) + ' — ' + T(x[1] ? 'mx_ns_on' : 'mx_ns_off')) + '">' + esc(x[0]) + '</span>').join('') + '</p>';
    }
    function netHtml(net) {
        return '<div class="mx-field"><div class="mx-lrow"><label for="mx-f-tmdb">' + ico('globe') + ' ' + esc(T('mx_net_tmdb')) + '</label>' + helpBtn('tmdb') + '</div>'
            // ★ (2026-12-08 22:38, 481차 펜닐 요청) TMDB [연결 시험] — 저장된 키로. 키 칸 옆에 둠(아래 줄로 두면 노트북 1366×768 에서 공통 설정 창에 스크롤이 생김)
            + '<div class="mx-keyrow"><input class="mx-input" id="mx-f-tmdb" ' + secretAttr() + ' autocomplete="off" spellcheck="false" maxlength="1024" placeholder="' + esc(net.tmdb_set ? T('mx_net_tmdb_set', { t: net.tmdb_tail || '' }) : T('mx_net_tmdb_ph')) + '">'
            + (net.tmdb_set ? '<button type="button" class="mx-btn" data-m="tmdbtest">' + esc(T('mx_net_mt_test')) + '</button>' : '') + '</div>'
            + (net.ssl ? '<div class="mx-hint mx-sslw">' + esc(T('mx_ssl_warn')) + '</div></div>' : '<div class="mx-hint">' + esc(net.tmdb_set ? T('mx_net_tmdb_set', { t: net.tmdb_tail || '' }) : T('mx_net_tmdb_none')) + ' · ' + esc(T('mx_net_tmdb_d')) + '</div></div>')   // 653차: 인증서 확인 실패면 경고(바로 위 [설정 방법])
            + '<p class="mx-hint mx-credit">' + esc('This product uses the TMDB API but is not endorsed or certified by TMDB.') + '</p>'
            // ★ (2026-12-08 12:41, 464차 펜닐 요청) MetaTube 서버(JAV 품번) — 주소는 그대로 보임(관리자 화면), 토큰은 '있음'만. [연결 시험]은 저장된 값으로
            + '<div class="mx-field"><div class="mx-lrow"><label for="mx-f-mt">' + ico('globe') + ' ' + esc(T('mx_net_mt')) + '</label>' + helpBtn('mt') + '</div>'
            + '<input class="mx-input" id="mx-f-mt" type="url" autocomplete="off" spellcheck="false" maxlength="300" placeholder="http://127.0.0.1:8080" value="' + esc(net.mt_url || '') + '">'
            // ★ (2026-12-12 10:34, 547차 펜닐 요청 '섞는 방식에 Shoko 도 쓸 수 있게') [연결 시험]을 토큰 칸 옆으로(TMDB 와 같은 모양) — 아래 Shoko 칸 자리를 만들어 노트북 화면에서도 스크롤 없이
            + '<div class="mx-keyrow" style="margin-top:6px"><input class="mx-input" id="mx-f-mtt" ' + secretAttr() + ' autocomplete="off" spellcheck="false" maxlength="256" placeholder="' + esc(net.mt_token_set ? T('mx_net_mt_token_set') : T('mx_net_mt_token_ph')) + '" aria-label="' + esc(T('mx_net_mt_token')) + '">'
            + (net.mt_url ? '<button type="button" class="mx-btn" data-m="mttest">' + esc(T('mx_net_mt_test')) + '</button>' : '') + '</div>'
            // ★ (2026-12-15 09:15, 602차 펜닐 요청 '체크박스 및 R18.dev 로 보완 위치를 바꿔야 — 텍스트 뒤에 두지 말고') 설명 글 끝에 붙어 있던 [R18.dev 로 보완]·ⓘ 를 토큰 줄 아래 따로 한 줄로(왼쪽 맨 앞부터), 설명 글은 그 아래
            + (net.mt_url ? '<div class="mx-r18row mx-tiphost"><label class="mx-r18" title="' + esc(T('mx_net_r18')) + '"><input type="checkbox" id="mx-f-r18"' + (net.r18_on !== false ? ' checked' : '') + '><span>' + esc(T('mx_net_r18_s')) + '</span></label>'
                // ★ (2026-12-15 09:03, 601차 펜닐 요청 'MetaTube 의 R18.dev 로 보완(기본 체크)에 설명 추가 — FANZA·FALENO 처럼 일본 IP 만 받는 곳의 표지·배경·각종 정보를 받을 수 있다는 것') ⓘ 누르면 설명 말풍선(칸 위에 떠서 창 높이 그대로 — 공통 설정 창은 PC 에서 남는 높이가 없음). 휴대폰은 마우스를 올리는 설명(title)을 못 보므로
                + '<button type="button" class="mx-tipbtn" data-m="r18tip" aria-expanded="false" aria-controls="mx-r18tip" title="' + esc(T('mx_net_r18_what')) + '" aria-label="' + esc(T('mx_net_r18_what')) + '">ⓘ</button>'
                + '<span class="mx-tip" id="mx-r18tip" role="note" data-m="r18tip" hidden>' + T('mx_net_r18_help').split('|').map((x) => '<span>' + esc(x) + '</span>').join('') + '</span></div>' : '') + '<div class="mx-hint">' + esc(T('mx_net_mt_d')) + '</div></div>'   // ★ (2026-12-14 13:57, 585차) 창이 길어지지 않게 설명 끝에 붙임(자세한 말은 마우스를 올리면)   // ★ (2026-12-14 13:51, 585차 펜닐 요청 'MetaTube 일본 지역 제한 보완') MetaTube 가 못 찾은 품번은 R18.dev 로
            // ★ (2026-12-12 10:34, 547차 펜닐 요청 '섞는 방식에 Shoko 도 쓸 수 있게') Shoko 서버(애니 — 선택): 접어 둠. 주소 + 아이디·비밀번호(저장 때 한 번 로그인해 받은 키만 저장)
            + '<details class="mx-field mx-skbox"' + (net.sk_url && !net.sk_key_set ? ' open' : '') + '><summary><span class="mx-sksum">' + ico('globe') + ' ' + esc(T('mx_net_sk')) + (net.sk_url ? ' · ' + esc(net.sk_key_set ? T('mx_net_sk_on') : T('mx_net_sk_nokey')) : '') + ' · Fanart.tv' + (net.fa_set ? ' ' + esc(T('mx_net_fa_on')) : '') + '</span>' + helpBtn('sk') + '</summary>'   // ★ (2026-12-12 11:50, 548차 펜닐 요청 'Shoko 연결 시험·설정 방법 등 추가') [설정 방법]
            + '<div class="mx-keyrow"><input class="mx-input" id="mx-f-sk" type="url" autocomplete="off" spellcheck="false" maxlength="300" placeholder="http://127.0.0.1:8111" value="' + esc(net.sk_url || '') + '">'
            + '<button type="button" class="mx-btn" data-m="sktest">' + esc(T('mx_net_mt_test')) + '</button></div>'   // ★ (2026-12-12 11:50, 548차 펜닐 요청 'Shoko 연결 시험·설정 방법 등 추가') 저장 전에도 — 적은 주소(·아이디·비밀번호)로 시험
            + '<div class="mx-keyrow" style="margin-top:6px"><input class="mx-input" id="mx-f-sku" autocomplete="off" spellcheck="false" maxlength="100" placeholder="' + esc(T('mx_net_sk_user')) + '" aria-label="' + esc(T('mx_net_sk_user')) + '">'
            + '<input class="mx-input" id="mx-f-skp" type="password" autocomplete="new-password" maxlength="200" placeholder="' + esc(T('mx_net_sk_pass')) + '" aria-label="' + esc(T('mx_net_sk_pass')) + '"></div>'
            + '<div class="mx-hint">' + esc(T('mx_net_sk_d')) + '</div>'
            // ★ (2026-12-16 17:55, 631차 재시험 재현 — 따로 접은 상자 한 줄이 늘어 1366×768·1280×800 공통 설정 창에 스크롤(667→735px)) Fanart.tv 칸은 Shoko 접힌 상자 안에(접힌 제목 줄 하나 그대로)
            + '<div class="mx-lrow mx-fahead"><label for="mx-f-fa">' + ico('globe') + ' ' + esc(T('mx_net_fa')) + (net.fa_set ? ' · ' + esc(T('mx_net_fa_on')) : '') + '</label></div>'
            + '<div class="mx-keyrow"><input class="mx-input" id="mx-f-fa" ' + secretAttr() + ' autocomplete="off" spellcheck="false" maxlength="64" placeholder="' + esc(net.fa_set ? T('mx_net_fa_set', { t: net.fa_tail || '' }) : T('mx_net_fa_ph')) + '" aria-label="' + esc(T('mx_net_fa')) + '">'
            + (net.fa_set ? '<button type="button" class="mx-btn" data-m="fatest">' + esc(T('mx_net_mt_test')) + '</button><button type="button" class="mx-btn" data-m="faclear">' + esc(T('mx_net_fa_clear')) + '</button>' : '') + '</div>'
            + '<div class="mx-hint">' + esc(T('mx_net_fa_d')) + '</div></details>';
    }
    // ★ (2026-12-08 14:03, 470차 펜닐 요청) 음악 인터넷 정보(MusicBrainz·Cover Art Archive·LRCLIB) 켬·끔 — 기본 끔(꺼져 있으면 바깥 접속 없음)
    function muNetHtml(net) {
        // ★ (2026-12-08 22:59, 483차 펜닐 요청) 켬으로 저장돼 있으면 고르기 칸 옆에 [연결 시험](TMDB 와 같은 모양 — 창 높이 그대로)
        return '<div class="mx-field"><div class="mx-lrow"><label for="mx-c-mu">' + ico('globe') + ' ' + esc(T('mu_net')) + '</label>' + helpBtn('mu') + '</div><div class="mx-keyrow"><select class="mx-select" id="mx-c-mu">'
            + '<option value="0"' + (net.mu_on ? '' : ' selected') + '>' + esc(T('mu_net_off')) + '</option>'
            + '<option value="1"' + (net.mu_on ? ' selected' : '') + '>' + esc(T('mu_net_on')) + '</option></select>'
            + (net.mu_on ? '<button type="button" class="mx-btn" data-m="mutest">' + esc(T('mx_net_mt_test')) + '</button>' : '') + '</div>'
            + '<label class="mx-r18 mx-bgauto"><input type="checkbox" id="mx-c-dz"' + (net.mu_dz === false ? '' : ' checked') + '><span>' + esc(T('mu_net_dz')) + '</span></label>'   // ★ (2026-12-15 17:31, 614차 펜닐 요청 '음악 인터넷 정보 개선 — 가수 사진') 가수 사진(Deezer — 키 필요 없음) 켬·끔(기본 켬)
            + '<span class="mx-hint' + (net.ssl ? ' mx-sslw' : '') + '">' + esc(T(net.ssl ? 'mx_ssl_warn' : 'mu_net_d')) + '</span></div>';   // 653차: 인증서 확인 실패면 경고(바로 위 [설정 방법])
    }
    // ★ (2026-12-09 02:02, 499차 펜닐 요청 '파일이 수만 개 — 개선 필요' · 펜닐 결정: 창 닫아도 서버가 끝까지 · TMDB 4편 동시 · MetaTube 한 편씩+1초)
    //   라이브러리 관리(목록 화면) 아래 '인터넷 정보 전체 받기' — 남은 수·받는 중·[시작]/[멈춤]. 창이 열려 있는 동안 4초마다 상태를 새로 봄
    //   [시작] → 서버가 갈래 수(4)를 알려 주면 갈래마다 media_net_bg_run 을 한 번씩 부름(서버가 응답을 먼저 보내고 끝까지 돎 — 기다리지 않음)
    const BG = { st: null, timer: 0, startedAt: 0 };
    // ★ (2026-12-15 16:31, 613차 펜닐 요청 '음악 라이브러리 관리에 인터넷 정보가 미디어처럼 뭔가 없음 — 개선')
    //   음악 라이브러리 관리에도 같은 상자 — 서버는 음악 전체 받기를 따로 둠(sec=music: 상태·갈래 하나·하루 한 번 자동 따로). 앨범 단위라 문구만 음악 것(mu_bg_*)으로
    const BGSEC = () => (SEC === 'music' ? 'music' : 'video');
    const MUBG = { mx_bg_run: 'mu_bg_run', mx_bg_idle: 'mu_bg_idle', mx_bg_start_t: 'mu_bg_start_t', mx_bg_d: 'mu_bg_d', mx_bg_auto: 'mu_bg_auto', mx_bg_re_row: 'mu_bg_re_row', mx_bg_re_t: 'mu_bg_re_t' };
    const bT = (k, v) => T(SEC === 'music' && MUBG[k] ? MUBG[k] : k, v);
    // ★ (2026-12-18 08:33, 650차 펜닐 요청 '인터넷 정보 받기 — 자동으로 다 되었으면' · 펜닐 결정: 서버가 알아서 · 30분마다) 서버 자동 확인 — 마지막 시각(오늘이면 시:분, 아니면 월/일 시:분)·문제가 있으면 그 표시
    const bgAutoTail = (s) => {
        if (!s || s.auto === false) return '';
        if (s.auto_err) return ' · ' + T('mx_bg_auto_fail');
        if (!s.auto_at) return '';
        const d = new Date(s.auto_at * 1000), p2 = (n) => String(n).padStart(2, '0');
        // ★ (2026-12-19 01:15, 668차 펜닐 요청 '마지막 체크 시간이 시간만 표시할 게 아니고 년도·날짜·시간으로') 늘 '2026-12-19 01:06' — 종전: 오늘이면 시:분만, 아니면 '월/일 시:분'
        const t = d.getFullYear() + '-' + p2(d.getMonth() + 1) + '-' + p2(d.getDate()) + ' ' + p2(d.getHours()) + ':' + p2(d.getMinutes());
        return ' · ' + T('mx_bg_auto_last', { t });
    };
    function bgHtml() {
        const s = BG.st;
        let line, btn = '';
        if (!s) line = T('mx_bg_wait');
        else if (s.on === false) { line = T('mu_bg_off'); btn = '<button type="button" class="mx-btn" data-m="bgstart" disabled>' + esc(T('mx_bg_start')) + '</button>'; }   // ★ (2026-12-15 16:31, 613차 펜닐 요청 '음악 라이브러리 관리에 인터넷 정보가 미디어처럼 뭔가 없음 — 개선') 음악 인터넷 정보 꺼짐
        else if (s.alive > 0 || (s.run && Date.now() - BG.startedAt < 15000)) { line = bT('mx_bg_run', { n: Number(s.left || 0).toLocaleString(), g: Number(s.got || 0).toLocaleString() }); btn = '<button type="button" class="mx-btn" data-m="bgstop">' + esc(T('mx_bg_stop')) + '</button>'; }
        else if (!s.left) { line = T('mx_bg_done'); btn = '<button type="button" class="mx-btn" data-m="bgstart" disabled title="' + esc(T('mx_bg_none')) + '">' + esc(T('mx_bg_start')) + '</button>'; }   // ★ (2026-12-15 15:43, 611차 펜닐 요청 '기존에는 수동으로 할 수 있는 기능도 있었는데 수동 기능도') 받을 것이 없을 때도 [시작]을 보임(누를 수 없게) — 종전엔 숨겨져 수동이 없어진 것처럼 보였음. 남은 것이 있으면 자동을 켜 두어도 [시작]으로 바로 받음
        else { line = bT('mx_bg_idle', { n: Number(s.left).toLocaleString() }); btn = '<button type="button" class="mx-btn primary" data-m="bgstart" title="' + esc(bT('mx_bg_start_t')) + '">' + esc(T('mx_bg_start')) + '</button>'; }
        return '<div class="mx-keyrow"><span class="mx-bgtxt"><b>' + esc(T('mx_bg_title')) + '</b><span' + (btn.indexOf('bgstop') > 0 ? ' class="run"' : '') + '>' + esc(line) + '</span></span><span class="mx-bgbtns">' + btn + '</span></div>'   // ★ (2026-12-15 15:55, 612차 펜닐 요청 '맞는 것 설명 추가와 단추 기능 개선 — Plex·젤리핀 등 확인') 단추 둘(받을 것만 받기·전체 다시 받기)을 한 묶음으로
            + (s && s.ssl ? '<div class="mx-hint mx-sslw">' + esc(T('mx_ssl_warn')) + ' ' + helpBtn(SEC === 'music' ? 'mu' : 'tmdb') + '</div>' : '<div class="mx-hint">' + esc(bT('mx_bg_d')) + '</div>')
            + (s && s.mb_hold ? '<div class="mx-hint mx-sslw">' + esc(T('mu_mb_hold', { t: (() => { const d = new Date(s.mb_hold * 1000), p2 = (n) => String(n).padStart(2, '0'); return d.getFullYear() + '-' + p2(d.getMonth() + 1) + '-' + p2(d.getDate()) + ' ' + p2(d.getHours()) + ':' + p2(d.getMinutes()); })() })) + '</div>' : '')   // ★ (2026-12-20 11:30, 695차 MusicBrainz 쉬어 가기) 쉬는 중이면 언제 다시 하는지   // ★ (2026-12-18 10:40, 653차 펜닐 요청 'cacert.pem — 설정 방법·생성, 서버 환경에 따라 자동으로 알려 주기' · 펜닐 결정: 관리 창에 경고 줄 · 복사용 명령 한 줄) 인증서 확인 실패가 남아 있으면 설명 줄 자리에 경고·[설정 방법](창 높이 그대로)
            + '<label class="mx-r18 mx-bgauto"><input type="checkbox" id="mx-bgauto" data-m="bgauto"' + (s && s.auto === false ? '' : ' checked') + '><span>' + esc(bT('mx_bg_auto') + bgAutoTail(s)) + '</span></label>'
            + '<div class="mx-lrow mx-rvrow"><span title="' + esc(bT('mx_bg_re_t')) + '">' + esc(bT('mx_bg_re_row')) + '</span>' + reBtn(s) + '</div>';   // ★ (2026-12-15 15:59, 612차) 전체 다시 찾기 — '연결 점검 ›'과 같은 모양의 한 줄(단추 둘을 한 줄에 두면 1366 관리 창에 스크롤)   // ★ (2026-12-15 14:51, 609차 펜닐 요청 '인터넷 전체 받기를 수동으로 눌러 주고 있는데 자동으로 안 되나' · 펜닐 결정: 하루 한 번 자동)
    }
    // ★ (2026-12-15 15:55, 612차 펜닐 요청 '맞는 것 설명 추가와 단추 기능 개선 — Plex·젤리핀 등 확인')
    //   [받을 것만 받기](Jellyfin '빠진 정보 찾기'·Plex 파일 스캔과 같은 자리 — 새 작품·못 찾은 지 하루·받은 지 30일·새 판 기준이 바뀐 것)
    //   [전체 다시 찾기 ›] — 받아 둔 것까지 제목으로 처음부터 다시 찾음(30일이 지난 것과 같은 길 — 연결이 바뀔 수 있음. Plex·Jellyfin '모든 정보 새로 고침'은 맞춘 작품을 유지해 다름).
    //     보던 정보는 받을 때까지 그대로, 직접 고른 연결·정보 고치기·안 씀은 그대로. 실수로 누르지 않게 4초 안에 한 번 더 눌러야 시작. 받는 중에는 누를 수 없음
    const reBtn = (s) => { const arm = BG.arm && Date.now() - BG.arm < 4000, busy = !s || s.on === false || s.alive > 0 || (s.run && Date.now() - BG.startedAt < 15000); return '<button type="button" class="mx-linkbtn' + (arm ? ' arm' : '') + '" data-m="bgre" title="' + esc(bT('mx_bg_re_t')) + '"' + (busy ? ' disabled' : '') + '>' + esc(T(arm ? 'mx_bg_re_arm' : 'mx_bg_re')) + (arm ? '' : ' ›') + '</button>'; };
    function bgPaint() { const el = document.getElementById('mx-bgfill'); if (el) el.innerHTML = bgHtml(); }
    async function bgPoll(op) {
        clearTimeout(BG.timer);
        const sec = BGSEC();
        const r = await api('media_net_bg', {}, 'POST', { op: op || 'status', sec });
        if (sec !== BGSEC()) return r;   // ★ (2026-12-15 16:31, 613차 펜닐 요청 '음악 라이브러리 관리에 인터넷 정보가 미디어처럼 뭔가 없음 — 개선') 기다리는 사이 미디어↔음악이 바뀜 — 다른 쪽 상태로 그리지 않음
        if (r && r.success) {
            BG.st = r;
            if ((op === 'start' || op === 'refetch') && r.run) BG.startedAt = Date.now();   // 갈래가 첫 표시를 남기기 전(몇 초)에도 '받는 중'으로 — 다시 [시작]을 누르지 않게
            // 갈래 부르기 — 시작할 때, 그리고 돌리는 중인데 모자란 갈래가 있으면(요청이 닿지 않았거나 먼저 끝남·남은 것이 있을 때) 다시. 이미 도는 갈래는 서버가 바로 돌려보냄(갈래 잠금)
            const short = r.run && r.left > 0 && (r.alive || 0) < (r.shards || 0) && Date.now() - BG.startedAt > 8000 && op !== 'stop';
            if (r.run && (((op === 'start' || op === 'refetch') && !r.already) || short)) for (let i = 0; i < (r.shards || 0); i++) api('media_net_bg_run', {}, 'POST', { shard: i, gen: r.gen, sec }).catch(() => {});
            if (short) BG.startedAt = Date.now();
        }
        bgPaint();
        if (!modal.hidden && M.view === 'list' && document.getElementById('mx-bgfill')) BG.timer = setTimeout(() => bgPoll(), 4000);
        return r;
    }
    // 서버를 다시 켜서 멈춘 전체 받기를 이어서 — 관리자가 미디어 화면을 열 때 한 번
    let bgResumed = false;
    async function bgResume() {
        if (bgResumed || !S.isAdmin || (SEC !== 'video' && SEC !== 'music')) return;   // ★ (2026-12-15 16:31, 613차 펜닐 요청 '음악 라이브러리 관리에 인터넷 정보가 미디어처럼 뭔가 없음 — 개선') 음악 화면도(음악 전체 받기 — 따로)
        bgResumed = true;
        const r = await api('media_net_bg', {}, 'POST', { op: 'status', sec: BGSEC() });
        if (r && r.success && r.run && !r.alive && r.left > 0) bgPoll('start');
        else if (r && r.success && r.due) bgPoll('start');   // ★ (2026-12-15 14:51, 609차 펜닐 요청 '인터넷 전체 받기를 수동으로 눌러 주고 있는데 자동으로 안 되나' · 펜닐 결정: 하루 한 번 자동) 켜져 있고 마지막 시작에서 24시간이 지났고 남은 것이 있으면
    }
    // ★ (2026-12-21 12:48, 714차 펜닐 요청 '연결 점검 — 필요 없는 거 아닌가? 제거해줘 · 연결에서 자동·수동 변경·파일 이름으로 제목 다 되잖아') 연결 점검(557차) 제거 — 옛 코드는 아래 주석('[714차 제거]')
    // ★ (2026-12-12 15:32, 557차 펜닐 요청 '언제까지 수정해야 하는지 모르겠네' → '알아서 문제없이 안전하게 자세히 개선')
    //   연결 점검 — 애매하게 붙은 연결만(서버가 받아 둔 기록으로 판단 · 바깥 접속 없음). [맞음] 그대로 두고 목록에서 뺌 · [아님] 이 작품은 인터넷 정보 안 씀(정보 고치기 [연결]의 것과 같음)
    // [714차 제거] function reviewHtml() {
        // [714차 제거] const R = M.rv || {};
        // [714차 제거] let h = '<div class="mx-ftop"><button type="button" class="mx-btn" data-m="list">' + ico('back') + esc(T('mx_m_list')) + '</button><h3>' + esc(T('mx_rv_title')) + '</h3></div>';
        // [714차 제거] h += '<p class="mx-hint mx-rvhelp">' + esc(T('mx_rv_help')) + '</p>';
        // [714차 제거] if (R.busy) return h + '<p class="mx-hint">' + esc(T('mx_rv_loading')) + '</p>';
        // [714차 제거] const rows = R.rows || [];
        // [714차 제거] if (!rows.length) return h + '<p class="mx-hint mx-rvnone">' + esc(R.err || T('mx_rv_none')) + '</p>';
        // [714차 제거] h += '<div class="mx-rvlist">' + rows.map((x, i) => '<div class="mx-rv"><div class="mx-rvt"><a href="#/item/' + encodeURIComponent(x.lib) + '/' + encodeURIComponent(x.key) + '" data-m="rvgo"><b>' + esc(x.title) + '</b>' + (x.year ? ' <span>(' + esc(x.year) + ')</span>' : '') + '</a>'
            // [714차 제거] + '<span class="mx-rvw">' + esc(x.src + ' · ' + T('mx_rv_why_' + (x.why === 'short' ? 'short' : 'diff')) + (x.from === 'folder' ? ' · ' + T('mx_rv_folder') : '')) + '</span>'
            // [714차 제거] + '<span class="mx-rvf" title="' + esc(x.lib_name + ' / ' + x.file) + '">' + esc(x.lib_name + ' · ' + x.file) + '</span></div>'
            // [714차 제거] + '<div class="mx-rvb"><button type="button" class="mx-btn" data-m="rvok" data-i="' + i + '">' + esc(T('mx_rv_ok')) + '</button><button type="button" class="mx-btn" data-m="rvno" data-i="' + i + '">' + esc(T('mx_rv_no')) + '</button></div></div>').join('') + '</div>';
        // [714차 제거] if (R.total > rows.length) h += '<p class="mx-hint">' + esc(T('mx_rv_more', { n: Number(R.total).toLocaleString(), m: rows.length })) + '</p>';
        // [714차 제거] return h;
    // [714차 제거] }
    // [714차 제거] async function reviewLoad() {
        // [714차 제거] M.rv = { busy: true }; drawManage();
        // [714차 제거] const r = await api('media_net_review', {}, 'POST', { op: 'list' });
        // [714차 제거] if (M.view !== 'review') return;
        // [714차 제거] M.rv = r && r.success ? { rows: r.rows || [], total: Number(r.total || 0) } : { rows: [], total: 0, err: (r && r.error) || T('mx_load_fail') };
        // [714차 제거] drawManage();
    // [714차 제거] }
    function drawManage() {
        const r = S.adminData || {};
        const libs = r.all_libs || [];
        const sts = r.storages || [];
        let h = '<div class="mx-libs">';
        if (!libs.length) h += '<div class="mx-hint" style="color:var(--mx-muted)">' + esc(T('mx_m_none')) + '</div>';
        libs.forEach((l) => {
            h += '<div class="mx-lib" data-m="edit" data-id="' + l.id + '" title="' + esc(T('mx_m_setting')) + '">' + typeIcon(l.type, l.label) + '<span class="mx-li"><b>' + esc(l.name) + '</b><span>' + esc((l.label || T('mx_type_' + l.type)) + ' · ' + (l.storage_name || '#' + l.storage_id) + ' / ' + ((l.paths && l.paths.length > 1) ? T('mx_m_nfolders', { n: l.paths.length }) : (l.path || T('mx_m_root'))) + ' · ' + rfLabel(l.refresh === undefined ? 30 : l.refresh) + (l.net === 'metatube' ? ' · MetaTube' : (l.net === 'both' ? ' · TMDB+MetaTube' : (l.net === 'off' && !l.an ? ' · ' + T('mx_net_src_off') : ''))) + (l.an ? ' · AniList' : '') + (l.usable ? '' : ' · ' + T('mx_m_unusable'))) + '</span></span>'   /* ★ (2026-12-12 10:04, 546차 펜닐 요청 '애니도 처리') 애니 켬 — 애니만 켠 곳을 '받지 않음'으로 적지 않음 */
                + '<button type="button" class="mx-icon-btn" data-m="rescan" data-id="' + l.id + '" title="' + esc(T('mx_m_rescan')) + '" aria-label="' + esc(T('mx_m_rescan') + ' ' + l.name) + '">' + ico('refresh') + '</button>'
                + '<button type="button" class="mx-icon-btn" data-m="edit" data-id="' + l.id + '" title="' + esc(T('mx_m_setting')) + '" aria-label="' + esc(T('mx_m_setting') + ' ' + l.name) + '">' + ico('gear') + '</button>'
                + '<button type="button" class="mx-icon-btn" data-m="del" data-id="' + l.id + '" title="' + esc(T('mx_m_delete')) + '" aria-label="' + esc(T('mx_m_delete') + ' ' + l.name) + '">' + ico('trash') + '</button></div>';
        });
        h += '</div>';
        if (M.view === 'list' && SEC === 'music' && libs.length) h += '<div class="mx-bgfill"><div id="mx-bgfill">' + bgHtml() + '</div></div>';   // ★ (2026-12-15 16:31, 613차 펜닐 요청 '음악 라이브러리 관리에 인터넷 정보가 미디어처럼 뭔가 없음 — 개선') 음악도 인터넷 정보 받기(연결 점검 줄은 영상만)
        if (M.view === 'list' && SEC === 'video' && libs.length) h += '<div class="mx-bgfill"><div id="mx-bgfill">' + bgHtml() + '</div>'   // ★ (2026-12-09 02:02, 499차 펜닐 요청 '파일이 수만 개 — 개선 필요' · 펜닐 결정: 창 닫아도 서버가 끝까지 · TMDB 4편 동시 · MetaTube 한 편씩+1초)
            + '</div>';   // ★ (2026-12-21 12:48, 714차 펜닐 요청 '연결 점검 — 필요 없는 거 아닌가? 제거해줘 · 연결에서 자동·수동 변경·파일 이름으로 제목 다 되잖아') 연결 점검(557차) 제거 — 옛 코드는 아래 주석('[714차 제거]') — 전체 받기 상자 안 '연결 점검 ›' 줄 뺌. 종전: + '<div class="mx-lrow mx-rvrow"><span>' + esc(T('mx_rv_row_d')) + '</span><button type="button" class="mx-linkbtn" data-m="review">' + esc(T('mx_rv_title')) + ' ›</button></div></div>';   /* ★ (2026-12-12 15:32, 557차 펜닐 요청 '알아서 문제없이 안전하게 개선') 연결 점검 — 이 상자 안 한 줄(따로 상자면 1366×768 관리 창에 스크롤) */
        if (M.view !== 'form') {   // ★ (2026-12-08 00:19, 450차 펜닐 요청) 목록 화면
            h += '<div class="mx-modal-foot">' + (r.sec ? '<button type="button" class="mx-btn" data-m="common" style="margin-right:auto">' + ico('gear') + esc(T('mx_m_common')) + '</button>' : '')   // ★ (2026-12-08 07:56, 458차 펜닐 요청) 공통 설정(종전 454차 [인터넷 정보]도 이 안으로)
                + '<button type="button" class="mx-btn" data-m="cancel">' + esc(T('mx_m_close')) + '</button>'
                + '<button type="button" class="mx-btn primary" data-m="new">' + ico('plus') + esc(T('mx_m_new')) + '</button></div>';
            if (M.view === 'common') h = commonHtml(r);
            if (M.view === 'bgadj') h = bgaHtml(); else bgLiveEnd();   // ★ (2026-12-18 00:27, 649차 펜닐 요청 '미디어 상세 배경 밝기·선명도·흐림 % 조정' · 펜닐 결정: 공통 설정 안 [상세 배경 ›] · 흐림은 모든 배경 · 밝기 하나 · 미디어만) 조정 화면을 떠나면(저장 안 한 미리보기) 저장된 값으로
            if (M.view === 'home') h = homeHtml(r);   // ★ (2026-12-15 01:55, 599차 펜닐 요청 '홈 줄 기준 날짜·개수를 라이브러리 공통 설정에서 조정' · 펜닐 결정: 공통 설정 안 [홈 화면 ›], 날짜 기준은 둘 다 고르게·기본 '들어온 날')
            if (M.view === 'nethelp') h = helpHtml();   // ★ (2026-12-08 23:21, 485차 펜닐 요청)
            // [714차 제거] if (M.view === 'review') h = reviewHtml();   // ★ (2026-12-12 15:32, 557차 펜닐 요청 '언제까지 수정해야 하는지 모르겠네' → '알아서 문제없이 안전하게 자세히 개선')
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
                    + [['tmdb', ['tmdb', 'both']], ['metatube', ['metatube', 'both']]].map(([v, on]) => '<label><input type="checkbox" value="' + v + '"' + (on.includes(ed.net || 'tmdb') ? ' checked' : '') + '>' + esc(T('mx_net_src_' + v)) + '</label>').join('')
                    // ★ (2026-12-12 10:04, 546차 펜닐 요청 '애니도 처리 — AniList + TMDB 한국어 보충' · 정보처는 체크 + 순서) 애니(AniList) 켬 + 애니를 TMDB 보다 먼저(순서)
                    + '<label><input type="checkbox" value="anime"' + (ed.an ? ' checked' : '') + '>' + esc(T('mx_net_src_anime')) + '</label>'
                    + '<label id="mx-f-anfirst-l"' + (ed.an && ['tmdb', 'both'].includes(ed.net || 'tmdb') ? '' : ' hidden') + '><input type="checkbox" id="mx-f-anfirst"' + (ed.an_first ? ' checked' : '') + '>' + esc(T('mx_net_an_first')) + '</label></div>'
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
        const netBox = $('#mx-f-net');   // ★ (2026-12-12 10:04, 546차 펜닐 요청 '애니도 처리') 애니·TMDB 둘 다 켰을 때만 순서 고르기
        if (netBox) netBox.addEventListener('change', () => { const l = $('#mx-f-anfirst-l'); if (l) l.hidden = !(netBox.querySelector('input[value="anime"]:checked') && netBox.querySelector('input[value="tmdb"]:checked')); });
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
        if (t.name === 'mx-h-skdk') { M.skh = M.skh || {}; M.skh.docker = t.value === '1'; drawManage(); return; }   // ★ (2026-12-12 11:50, 548차 펜닐 요청 'Shoko 연결 시험·설정 방법 등 추가')
        if (t.id === 'mx-h-sku') { M.skh = M.skh || {}; M.skh.url = t.value.trim(); return; }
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
        if (b.closest('summary')) e.preventDefault();   // ★ (2026-12-12 11:50, 548차 펜닐 요청 'Shoko 연결 시험·설정 방법 등 추가') 접는 줄 안의 단추 — 누를 때 접힘이 바뀌지 않게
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
        if (m === 'common') { M.edit = null; M.view = 'common'; drawManage(); return; }
        if (m === 'bgadj') { M.edit = null; M.view = 'bgadj'; M.bga = { op: S.bgOp == null ? null : S.bgOp, bl: S.bgBl == null ? null : S.bgBl, dk: S.bgDk == null ? null : S.bgDk }; S.bgLive = true; drawManage(); return; }   // ★ (2026-12-18 00:27, 649차 펜닐 요청 '미디어 상세 배경 밝기·선명도·흐림 % 조정' · 펜닐 결정: 공통 설정 안 [상세 배경 ›] · 흐림은 모든 배경 · 밝기 하나 · 미디어만)
        if (m === 'bgdef') { M.bga = { op: null, bl: null, dk: null }; bgAdj(null, null, null); drawManage(); return; }   // 기본값으로(미리보기 — 저장해야 남음)
        if (m === 'bgsave') {
            const v = M.bga || { op: null, bl: null, dk: null };
            b.disabled = true;
            const r1 = await api('media_sec_save', {}, 'POST', { section: 'video', bg_op: v.op, bg_bl: v.bl, bg_dk: v.dk });   // 664차: 어두운 막
            b.disabled = false;
            if (!r1 || !r1.success) { toast((r1 && r1.error) || T('mx_load_fail'), true); return; }
            if (S.adminData) S.adminData.sec = r1.sec;
            S.bgOp = r1.sec && r1.sec.bg_op != null ? Number(r1.sec.bg_op) : null; S.bgBl = r1.sec && r1.sec.bg_bl != null ? Number(r1.sec.bg_bl) : null; S.bgDk = r1.sec && r1.sec.bg_dk != null ? Number(r1.sec.bg_dk) : null;
            bgAdj(S.bgOp, S.bgBl, S.bgDk);
            toast(T('mx_m_saved'));
            return;   // 창은 그대로(저장해도 닫지 않음)
        }
        if (m === 'home') { M.edit = null; M.view = 'home'; drawManage(); return; }   // ★ (2026-12-15 01:55, 599차 펜닐 요청 '홈 줄 기준 날짜·개수를 라이브러리 공통 설정에서 조정' · 펜닐 결정: 공통 설정 안 [홈 화면 ›], 날짜 기준은 둘 다 고르게·기본 '들어온 날')
        if (m === 'r18tip') { const tp = $('#mx-r18tip'), tb = $('[data-m="r18tip"].mx-tipbtn'); if (tp) { tp.hidden = !tp.hidden; if (tb) tb.setAttribute('aria-expanded', tp.hidden ? 'false' : 'true'); } return; }   // ★ (2026-12-15 09:03, 601차 펜닐 요청 'MetaTube 의 R18.dev 로 보완(기본 체크)에 설명 추가 — FANZA·FALENO 처럼 일본 IP 만 받는 곳의 표지·배경·각종 정보를 받을 수 있다는 것') R18.dev 설명 말풍선 열고 닫기(말풍선을 눌러도 닫힘)
        if (m === 'hsave') {   // ★ (2026-12-15 01:55, 599차 펜닐 요청 '홈 줄 기준 날짜·개수를 라이브러리 공통 설정에서 조정' · 펜닐 결정: 공통 설정 안 [홈 화면 ›], 날짜 기준은 둘 다 고르게·기본 '들어온 날') 홈 화면 설정 저장 — 저장 뒤 지금 화면(홈·목록)을 그 값으로 다시 그림, 창은 그대로
            const body = { section: SEC === 'music' ? 'music' : 'video' };
            [['mx-h-ct', 'h_cont'], ['mx-h-rc', 'h_recent'], ['mx-h-nw', 'h_new'], ['mx-h-pk', 'h_pick']].forEach(([id, k]) => { const el = $('#' + id); if (el) body[k] = Number(el.value); });
            const nb = $('#mx-h-nb'); if (nb) body.new_by = nb.value;
            b.disabled = true;
            const r1 = await api('media_sec_save', {}, 'POST', body);
            b.disabled = false;
            if (!r1 || !r1.success) { toast((r1 && r1.error) || T('mx_load_fail'), true); return; }
            if (S.adminData) S.adminData.sec = r1.sec;
            if (r1.sec && r1.sec.new_by) S.newBy = r1.sec.new_by;
            toast(T('mx_m_saved'));
            await afterChange();
            return;
        }   // ★ (2026-12-08 07:56, 458차 펜닐 요청)
        // ★ (2026-12-21 12:48, 714차 펜닐 요청 '연결 점검 — 필요 없는 거 아닌가? 제거해줘 · 연결에서 자동·수동 변경·파일 이름으로 제목 다 되잖아') 연결 점검(557차) 제거 — 옛 코드는 아래 주석('[714차 제거]') — [맞음]·[아님]·제목 누름(rvgo) 처리
        // [714차 제거] if (m === 'review') { M.edit = null; M.view = 'review'; reviewLoad(); return; }   // ★ (2026-12-12 15:32, 557차 펜닐 요청 '언제까지 수정해야 하는지 모르겠네' → '알아서 문제없이 안전하게 자세히 개선')
        // [714차 제거] if (m === 'rvgo') { closeModal(); return; }   // 상세로(주소는 링크 그대로)
        // [714차 제거] if ((m === 'rvok' || m === 'rvno') && M.rv && Array.isArray(M.rv.rows)) {
            // [714차 제거] const x = M.rv.rows[Number(b.dataset.i)];
            // [714차 제거] if (!x) return;
            // [714차 제거] b.disabled = true;
            // [714차 제거] const r = m === 'rvok' ? await api('media_net_review', {}, 'POST', { op: 'ok', lib: x.lib, key: x.key })
                // [714차 제거] : await api('media_edit_link', { lib: x.lib }, 'POST', { lib: x.lib, key: x.key, mode: 'off' });
            // [714차 제거] b.disabled = false;
            // [714차 제거] if (!r || !r.success) { toast((r && r.error) || T('mx_load_fail'), true); return; }
            // [714차 제거] const j = M.rv.rows.indexOf(x); if (j >= 0) M.rv.rows.splice(j, 1);
            // [714차 제거] M.rv.total = Math.max(0, (M.rv.total || 1) - 1);
            // [714차 제거] if (m === 'rvno') S.libData = {};   // 목록을 다시 받게(그 작품은 파일 이름으로)
            // [714차 제거] toast(T(m === 'rvok' ? 'mx_rv_done_ok' : 'mx_rv_done_no'));
            // [714차 제거] drawManage();
            // [714차 제거] if (!M.rv.rows.length && M.rv.total > 0) reviewLoad();   // 보이던 것을 다 처리했으면 다음 것
            // [714차 제거] return;
        // [714차 제거] }
        if (m === 'csave') {   // ★ (2026-12-08 07:56, 458차) 공통 설정 저장 — 주기·묶기, TMDB 칸에 새 키를 넣었으면 키도
            const rfEl = $('#mx-c-rf'), grEl = $('#mx-c-grp'), inp = $('#mx-f-tmdb');
            const body = { section: SEC === 'music' || SEC === 'photo' ? SEC : 'video', refresh: Number(rfEl ? rfEl.value : 30) };
            if (grEl) body.group = grEl.value;
            const bgEl = $('#mx-c-bg'); if (bgEl) body.bg = bgEl.value;   // ★ (2026-12-14 07:09, 584차 펜닐 요청 '미디어·음악 상세 배경이 위쪽만 있는데, 지금 상태와 전체로 바꿀 수 있는 설정 추가')
            const key = inp ? inp.value.trim() : '';
            // ★ (2026-12-08 12:41, 464차 펜닐 요청) MetaTube 주소가 바뀌었거나 토큰을 새로 적었으면 같이 저장(주소를 비우면 주소·토큰 지움)
            const mtEl = $('#mx-f-mt'), mttEl = $('#mx-f-mtt');
            const net0 = (S.adminData && S.adminData.net) || {};
            const netBody = {};
            if (key) netBody.tmdb_key = key;
            if (mtEl && mtEl.value.trim() !== (net0.mt_url || '')) netBody.mt_url = mtEl.value.trim();
            if (mttEl && mttEl.value.trim()) netBody.mt_token = mttEl.value.trim();
            const skEl = $('#mx-f-sk'), skuEl = $('#mx-f-sku'), skpEl = $('#mx-f-skp');   // ★ (2026-12-12 10:34, 547차 펜닐 요청 '섞는 방식에 Shoko 도 쓸 수 있게') Shoko 주소가 바뀌었거나 아이디를 적었으면(로그인해 키를 받음)
            if (skEl && skEl.value.trim() !== (net0.sk_url || '')) netBody.sk_url = skEl.value.trim();
            if (skuEl && skuEl.value.trim()) { netBody.sk_user = skuEl.value.trim(); netBody.sk_pass = skpEl ? skpEl.value : ''; }
            const faEl = $('#mx-f-fa');   // ★ (2026-12-16 17:50, 631차 펜닐 요청 '연동 추가 — 메인·보조 정하고(유료 제외)') Fanart.tv(보조) 키를 적었으면
            if (faEl && faEl.value.trim()) netBody.fa_key = faEl.value.trim();
            const muEl = $('#mx-c-mu');   // ★ (2026-12-08 14:03, 470차 펜닐 요청)
            if (muEl && (muEl.value === '1') !== !!net0.mu_on) netBody.mu_on = muEl.value === '1' ? 1 : 0;
            const dzEl = $('#mx-c-dz');   // ★ (2026-12-15 17:31, 614차 펜닐 요청 '음악 인터넷 정보 개선 — 가수 사진')
            if (dzEl && dzEl.checked !== (net0.mu_dz !== false)) netBody.mu_dz = dzEl.checked ? 1 : 0;
            const r18El = $('#mx-f-r18');   // ★ (2026-12-14 13:51, 585차 펜닐 요청 'MetaTube 일본 지역 제한 보완')
            if (r18El && r18El.checked !== (net0.r18_on !== false)) netBody.r18_on = r18El.checked ? 1 : 0;
            b.disabled = true;
            const r1 = await api('media_sec_save', {}, 'POST', body);
            let r2 = null;
            if (r1 && r1.success && Object.keys(netBody).length) r2 = await api('media_net_save', {}, 'POST', netBody);
            b.disabled = false;
            if (!r1 || !r1.success) { toast((r1 && r1.error) || T('mx_load_fail'), true); return; }
            const grpChanged = S.adminData && S.adminData.sec && body.group && S.adminData.sec.group !== body.group;
            if (S.adminData) S.adminData.sec = r1.sec;
            if (r1.sec && r1.sec.bg) { document.body.classList.toggle('mx-bgfull', r1.sec.bg === 'full' || r1.sec.bg === 'fill'); document.body.classList.toggle('mx-bgfix', r1.sec.bg === 'fill'); if (S.adminData) S.adminData.bg = r1.sec.bg; bgReApply(); }   // 656차: 바뀐 방식으로 이미지 8 방식 다시 판단   // ★ (2026-12-14 07:09, 584차 펜닐 요청 '미디어·음악 상세 배경이 위쪽만 있는데, 지금 상태와 전체로 바꿀 수 있는 설정 추가') 저장하면 바로
            if (Object.keys(netBody).length && (!r2 || !r2.success)) { toast((r2 && r2.error) || T('mx_load_fail'), true); return; }   // 주기는 저장됨, 키·MetaTube 만 안 됨(적은 값은 그대로 둠 — 고쳐 다시 저장)
            if (r2 && S.adminData) { S.adminData.net = SEC === 'music' ? { mu_on: !!(r2.net && r2.net.mu_on), mu_dz: !!(r2.net && r2.net.mu_dz) } : r2.net;   /* ★ (2026-12-15 17:31, 614차 펜닐 요청 '음악 인터넷 정보 개선 — 가수 사진') 가수 사진 켬도 */ S.libData = {}; }   // ★ (2026-12-08 14:03, 470차 펜닐 요청) 음악 화면은 켬 값만   // 다음에 열 때 목록을 새로(받아 둔 포스터)
            toast(T('mx_m_saved'));
            if (grpChanged) { S.libData = {}; await afterChange(); return; }   // 묶기가 바뀌면 음악 목록을 새로(서버가 다시 묶음 — 라이브러리 저장 때와 같은 길)
            drawManage();
            return;
        }
        if (m === 'fatest' || m === 'faclear') {   // ★ (2026-12-16 17:50, 631차 펜닐 요청 '연동 추가 — 메인·보조 정하고(유료 제외)') Fanart.tv(보조) [연결 시험]·[지우기] — 저장된 키로
            b.disabled = true;
            const r = m === 'fatest' ? await api('media_net_test', {}, 'POST', { kind: 'fanart' }) : await api('media_net_save', {}, 'POST', { fa_clear: 1 });
            b.disabled = false;
            if (!r || !r.success) { toast((r && r.error) || T('mx_load_fail'), true); return; }
            if (m === 'faclear') { if (S.adminData) S.adminData.net = r.net; toast(T('mx_net_fa_cleared')); drawManage(); return; }
            toast(T('mx_net_fa_ok'));
            return;
        }
        if (m === 'mttest') {   // ★ (2026-12-08 12:41, 464차 펜닐 요청) MetaTube [연결 시험] — 저장된 주소·토큰으로
            b.disabled = true;
            const r = await api('media_net_test', {}, 'POST', {});
            b.disabled = false;
            if (r && r.success) toast(T('mx_net_mt_ok', { n: r.providers }) + (r.r18 && r.r18 !== 'off' ? ' · ' + T(r.r18 === 'ok' ? 'mx_net_r18_ok' : 'mx_net_r18_fail') : '') + clearedTxt(r), r.r18 === 'fail');   // ★ (2026-12-14 13:51, 585차 펜닐 요청 'MetaTube 일본 지역 제한 보완') R18.dev 도
            else toast((r && r.error) || T('mx_load_fail'), true);
            return;
        }
        if (m === 'sktest') {   // ★ (2026-12-12 10:34, 547차 펜닐 요청 '섞는 방식에 Shoko 도 쓸 수 있게') Shoko [연결 시험] — 저장된 주소·키로
            b.disabled = true;
            const net0 = (S.adminData && S.adminData.net) || {};
            const u = (($('#mx-f-sk') || {}).value || '').trim(), us = (($('#mx-f-sku') || {}).value || '').trim(), pw = ($('#mx-f-skp') || {}).value || '';
            const body = { kind: 'shoko' };   // ★ (2026-12-12 11:50, 548차 펜닐 요청 'Shoko 연결 시험·설정 방법 등 추가') 적은 주소가 저장된 것과 다르거나 아이디를 적었으면 그 값으로(저장하지 않음)
            if (u && (u !== (net0.sk_url || '') || us || !net0.sk_key_set)) { body.sk_url = u; if (us) { body.sk_user = us; body.sk_pass = pw; } }
            const r = await api('media_net_test', {}, 'POST', body);
            b.disabled = false;
            if (r && r.success) toast(Number(r.series) < 0 ? T('mx_net_sk_ok0', { v: r.ver || '' }) : T('mx_net_sk_ok', { n: Number(r.series || 0).toLocaleString(), v: r.ver || '' }) + clearedTxt(r) + (body.sk_url ? ' · ' + T('mx_net_sk_unsaved') : ''));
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
            M.skh = { docker: r.env.os !== 'win', url: net0.sk_url || (r.env.in_docker ? 'http://HOST-IP:8111' : 'http://127.0.0.1:8111') };   // ★ (2026-12-12 11:50, 548차 펜닐 요청 'Shoko 연결 시험·설정 방법 등 추가')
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
        if (m === 'hsksave') {   // ★ (2026-12-12 11:50, 548차 펜닐 요청 'Shoko 연결 시험·설정 방법 등 추가') Shoko 도우미 — 주소·아이디·비밀번호 저장(로그인해 받은 키만) → 바로 연결 시험(창 그대로)
            const u = (($('#mx-h-sku') || {}).value || '').trim(), us = (($('#mx-h-skn') || {}).value || '').trim(), pw = ($('#mx-h-skp') || {}).value || '';
            if (!u) { toast(T('mx_net_sk_nourl'), true); return; }
            const body = { sk_url: u };
            if (us) { body.sk_user = us; body.sk_pass = pw; }
            b.disabled = true;
            const r1 = await api('media_net_save', {}, 'POST', body);
            if (r1 && r1.success && S.adminData) { S.adminData.net = r1.net; S.libData = {}; }
            const r2 = r1 && r1.success && r1.net && r1.net.sk_key_set ? await api('media_net_test', {}, 'POST', { kind: 'shoko' }) : null;
            b.disabled = false;
            if (!r1 || !r1.success) { toast((r1 && r1.error) || T('mx_load_fail'), true); return; }
            if (!r2) { toast(T('mx_net_sk_needlogin'), true); return; }
            if (r2.success) toast(T('mx_net_sk_ok', { n: Number(r2.series || 0).toLocaleString(), v: r2.ver || '' }) + clearedTxt(r2));
            else toast(r2.error || T('mx_load_fail'), true);
            const p = $('#mx-h-skp'); if (p) p.value = '';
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
        if (m === 'bgauto') {   // ★ (2026-12-15 14:51, 609차 펜닐 요청 '인터넷 전체 받기를 수동으로 눌러 주고 있는데 자동으로 안 되나' · 펜닐 결정: 하루 한 번 자동) 누르면 바로 저장(창은 그대로)
            const on = !!b.checked;
            b.disabled = true;
            const r = await api('media_net_save', {}, 'POST', SEC === 'music' ? { mu_bg_auto: on ? 1 : 0 } : { bg_auto: on ? 1 : 0 });   // ★ (2026-12-15 16:31, 613차 펜닐 요청 '음악 라이브러리 관리에 인터넷 정보가 미디어처럼 뭔가 없음 — 개선') 음악은 따로
            b.disabled = false;
            if (r && r.success) { if (BG.st) BG.st.auto = on; toast(T(on ? 'mx_bg_auto_on' : 'mx_bg_auto_off')); }
            else { b.checked = !on; toast((r && r.error) || T('mx_load_fail'), true); }
            return;
        }
        if (m === 'bgre') {   // ★ (2026-12-15 15:55, 612차 펜닐 요청 '맞는 것 설명 추가와 단추 기능 개선 — Plex·젤리핀 등 확인') 전체 다시 받기 — 4초 안에 한 번 더
            if (!BG.arm || Date.now() - BG.arm >= 4000) { BG.arm = Date.now(); bgPaint(); setTimeout(() => { if (BG.arm && Date.now() - BG.arm >= 4000) { BG.arm = 0; bgPaint(); } }, 4100); return; }
            BG.arm = 0;
            b.disabled = true;
            const r = await bgPoll('refetch');
            if (r && r.success) toast(T('mx_bg_re_ok', { n: Number(r.aged || 0).toLocaleString() }));
            else { toast((r && r.error) || T('mx_load_fail'), true); bgPaint(); }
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
            if (r && r.success) toast(T('mu_net_t_ok') + clearedTxt(r) + (r.warn ? ' · ' + r.warn : ''), !!r.warn);   // ★ (2026-12-15 17:31, 614차 펜닐 요청 '음악 인터넷 정보 개선 — 가수 사진') Deezer 만 안 되면 덧붙여 빨간 알림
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
        if (m === 'edit' && lib) { M.edit = { id: lib.id, name: lib.name, type: lib.type, label: lib.label || '', storage_id: lib.storage_id, path: lib.path, paths: (lib.paths && lib.paths.length > 1) ? lib.paths.slice() : [], refresh: lib.refresh === undefined ? 30 : lib.refresh, group: lib.group || 'auto', net: lib.net || 'tmdb', an: lib.an ? 1 : 0, an_first: lib.an_first ? 1 : 0 }; M.view = 'form'; drawManage(); return; }   /* ★ (2026-12-12 10:04, 546차 시험 재현 — 애니 칸을 안 옮겨 창이 늘 '끔'으로 열리고 그대로 저장하면 애니가 꺼졌음) */   // ★ (2026-12-07 23:42, 444차 펜닐 요청) 주기도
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
                body.an = on('anime') ? 1 : 0;   // ★ (2026-12-12 10:04, 546차 펜닐 요청 '애니도 처리 — AniList + TMDB 한국어 보충' · 정보처는 체크 + 순서)
                body.an_first = body.an && on('tmdb') && !!($('#mx-f-anfirst') || {}).checked ? 1 : 0;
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
            M.edit = { id: r.id, name: body.name, type: body.type, label: body.label, storage_id: body.storage_id, path: body.path, paths: body.paths.length > 1 ? body.paths.slice() : [], refresh: body.refresh, group: body.group || 'auto', net: body.net || 'tmdb', an: body.an ? 1 : 0, an_first: body.an_first ? 1 : 0 };   // ★ (2026-12-07 22:30, 432차 재검토) 위와 같음(저장 뒤 다시 골라 저장해도 바뀌게)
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
            MXMusic.init({ liveList, posRail /* 729차 */, api, T, esc, ico, thumbUrl, fileUrl, folderHref, toast, store, S, main, fmtSize, fmtDate, hue, cmpText, b64, baseName, parentOf, addedOf,
                showError, renderChrome, libById, getLibData, baseTitle: BASE_TITLE, modalHidden: () => modal.hidden, folderHtml, bgRefresh, openModal, autoMore, reroute: route });   /* ★ (2026-12-15 18:46, 616차 펜닐 요청 '음악 앨범 연결 고치기' · 알아서 진행) reroute — 앨범 연결을 바꾼 뒤 지금 화면 다시 그리기 */   // ★ (2026-12-08 15:46, 479차) autoMore   // ★ (2026-12-07 22:51, 434차 펜닐 제보) 가사 창   // ★ (2026-12-07 17:57, 430차 펜닐 요청) 폴더 보기·이어 읽기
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
        // ★ (2026-12-16 12:54, 621차 펜닐 요청 '미디어 접속 시 로딩 속도 개선 필요') 첫 화면이 홈이면 홈 요청을 라이브러리 목록 요청과 함께 보냄(종전: 목록이 끝난 뒤에 보내 한 번 더 기다림) — viewHome 이 한 번만 씀(10초 지나면 버림)
        try { if ((SEC === 'video' || SEC === 'music') && parseRoute().name === 'home') S.homePre = { p: api('media_home').catch(() => null), t: Date.now() }; } catch (e) { S.homePre = null; }
        try {
            await loadLibs();
        } catch (e) { showError(e.message); return; }
        route();
        firstRoute = false;
    })();
})();

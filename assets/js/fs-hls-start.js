/**
 * fs-hls-start.js — 동영상 재생 시작 준비(탐색기·미디어·공유가 함께 씀 — 공유는 아래 gate)
 * ★ (2026-12-25 16:44, 737차 펜닐 제보 '탐색기·미디어 동영상이 처음 잠깐 재생되었다가 로딩 중처럼 되었다가 재생됨 — 준비한 뒤 계속 재생되어야')
 *   재현(실제 크롬, 720p 4Mbps, 회선 속도 제한):
 *   ① 미디어 변환 재생은 회선과 관계없이 첫 조각(4.8초)을 다 보고 3.6초 멈춤 — hls.js 는 첫 목록(조각 1개)을 받은 뒤 다음 목록을 '조각 길이의 두 배'(약 9.6초) 뒤로 잡음.
 *      서버는 그사이 조각 7개를 만들어 두었는데 화면이 묻지 않음 → 목록에 남은 분량이 15초보다 적은 동안만 1~2초마다 다시 물음(tune)
 *   ② 이어 보기 위치가 조각 끝 가까이면(39.3초, 조각은 40초까지) 0.7초만 받고 바로 재생 → 0.7초 뒤 멈춤. 회선이 영상보다 3배 빨라도 생김
 *      → 다음 조각이 오는 속도를 보고 이어서 재생될 만큼 받은 뒤 시작(enough·wait). 첫 조각부터 8초까지만 기다림
 */
(function () {
    'use strict';
    if (window.fsHlsStart) return;
    function ahead(v) {   // 지금 위치부터 끊김 없이 받아 둔 초
        try {
            const b = v.buffered, t = v.currentTime || 0;
            for (let i = 0; i < b.length; i++) if (t >= b.start(i) - 0.3 && t < b.end(i)) return b.end(i) - t;
        } catch (e) {}
        return 0;
    }
    function enough(v, st) {   // st: 부르는 쪽이 들고 있는 객체(처음 받은 때·양을 적음). st.h = 변환 재생의 hls 객체
        const a = ahead(v), now = performance.now();
        if (a <= 0) {   // ★ (2026-12-26 02:25, 741차 737~740차 재검토 재현) 받은 것이 있는데 지금 자리는 비어 있음(영상 앞부분에 빈틈 등) — 종전엔 영영 준비가 안 끝나 재생을 못 누름. 8초면 그만 기다리고 종전(736차)처럼 hls.js·브라우저에 맡김
            if (!v.buffered || !v.buffered.length) return false;
            if (st.g0 === undefined) st.g0 = now;
            return now - st.g0 > 8000;
        }
        if (isFinite(v.duration) && v.duration > 0 && v.currentTime + a >= v.duration - 0.5) {
            // 끝까지 받음 — 변환 중(목록이 자라는 중)엔 duration 이 지금까지의 길이라 아래 규칙으로
            if (!(st.h && st.h._fsLive !== false)) return true;
        }
        if (st.t0 === undefined) { st.t0 = now; st.a0 = st.last = a; st.step = 0; }
        if (a > st.last + 0.2) { st.step = Math.max(st.step, a - st.last); st.last = a; }   // 조각 하나의 길이(초)
        if (a >= 8 || now - st.t0 > 8000) return true;
        if (a < st.a0 + 0.5) return false;                         // 다음 조각이 아직 안 옴
        const rate = (a - st.a0) / Math.max(0.05, (now - st.t0) / 1000);   // 1초에 몇 초 분량을 받나
        // ★ (2026-12-25 22:03, 738차) 종전(737차): 1.5배 이상 3초 · 1배 이상 6초 · 그 아래 8초 → 회선이 1.46배로 충분한데도 5초 더 기다렸음(재현).
        //   이제 '다음 조각이 올 때까지 버틸 만큼'(조각 길이 ÷ 받는 빠르기 + 여유 2.4초, 적어도 3초)
        return a >= (rate >= 1.1 ? Math.max(3, st.step / rate + 2.4) : 8);
    }
    function wait(v, st, alive, done) {   // 준비되면 done — alive 가 거짓이면 그만
        let iv = 0;
        const step = () => {
            if (!alive()) { clearInterval(iv); return true; }
            if (!enough(v, st)) return false;
            clearInterval(iv); done(); return true;
        };
        if (!step()) iv = setInterval(step, 120);
    }
    function tune(H) {
        if (!H || !H.prototype || H.prototype._fsTuned || !H.Events) return;
        const attach = H.prototype.attachMedia;
        if (typeof attach !== 'function') return;
        H.prototype._fsTuned = true;
        H.prototype.attachMedia = function () {
            if (!this._fsTune1) {
                this._fsTune1 = true;
                const h = this;
                h.on(H.Events.LEVEL_LOADED, (ev, d) => {
                    const det = d && d.details;
                    h._fsLive = !!(det && det.live);
                    if (!det || !det.live) return;                 // 다 만들어진 목록(원본 스트리밍·끝난 변환)은 다시 묻지 않음
                    setTimeout(() => {
                        try {
                            const lc = h.levelController, v = h.media;
                            if (!lc || !v || typeof lc.loadPlaylist !== 'function' || !(det.requestScheduled > 0)) return;
                            const left = Number(det.edge) - (v.currentTime || 0);   // 목록에 있는(서버가 만들어 둔) 앞으로의 분량 — 받아 둔 양이 아니라 이것으로 봐야 느린 회선에서 헛되이 자꾸 묻지 않음
                            if (!(left < 15)) return;              // 넉넉하면 hls.js 가 정한 때 그대로
                            // ★ (2026-12-26 02:25, 741차 737~740차 재검토 재현) 서버 변환이 못 따라와 목록이 네 번 이어 그대로면 재촉을 멈추고 hls.js 간격으로(윈도우는 물을 때마다 tasklist 를 돌림 — 45초에 16번이던 것이 42번이 됐음). 목록이 자라면 다시 재촉
                            h._fsSame = h._fsEdge === det.edge ? (h._fsSame || 0) + 1 : 0; h._fsEdge = det.edge;
                            if (h._fsSame >= 4) return;
                            const at = performance.now() + (left < 6 ? 1000 : 2000);
                            if (det.requestScheduled > at) { det.requestScheduled = at; lc.loadPlaylist(); }
                        } catch (e) {}
                    }, 0);
                });
            }
            return attach.apply(this, arguments);
        };
    }
    // ★ (2026-12-25 22:03, 738차 펜닐 요청 '공유 페이지도 개선') 공유 페이지는 hls.js 를 붙이는 곳이 12곳(처음·화질·음성·HW 실패 뒤 SW …)이고 붙이자마자 play() 를 부름
    //   → 곳곳을 고치지 않고 '붙일 때' 한 곳에서: 재생이 시작되려는 순간(play) 아직 모자라면 잠깐 세우고(_fsHold) 이어서 재생될 만큼 받은 뒤 이어서 재생. hls 하나에 처음 한 번만(이동·멈췄다 재생에는 안 걸림)
    //   _fsHold = 지금 준비 중이면 '그만두기' 함수(재생 단추·스페이스가 부름), 아니면 null. 바뀔 때 fshold 신호(스킨이 단추를 다시 그림)
    function gate(H) {
        if (!H || !H.prototype || H.prototype._fsGateOn) return;
        const attach = H.prototype.attachMedia;
        if (typeof attach !== 'function') return;
        H.prototype._fsGateOn = true;
        const show = (v, fn) => {
            v._fsHold = fn;
            const w = v.closest('.player-wrap') || v.parentElement;
            if (w) w.classList.toggle('fs-holding', !!fn);
            try { v.dispatchEvent(new Event('fshold')); } catch (e) {}
        };
        const hold = (v, g) => {
            if (g.on) return;
            g.on = true; v._fsWant = true;
            const tok = g.tok = {};
            show(v, () => { g.on = false; g.tok = null; v._fsWant = false; show(v, null); });
            const live = () => {
                if (g.tok !== tok) return false;
                if (v._fsGate === g && g.h.media === v) return true;
                g.on = false; g.tok = null; if (v._fsGate === g) show(v, null);   // 붙어 있던 hls 가 사라짐(화질·음성 바꿈, 실패) — _fsWant 는 남겨 다음에 붙는 hls 가 이어서
                return false;
            };
            wait(v, g.st, live, () => { g.on = false; g.tok = null; g.done = true; v._fsWant = false; show(v, null); const p = v.play(); if (p && p.catch) p.catch(() => {}); });
        };
        const bind = (v) => {
            if (v._fsGateBound) return;
            v._fsGateBound = true;
            v.addEventListener('play', () => {
                const g = v._fsGate;
                if (!g || g.done || g.h.media !== v) return;
                if (!g.on && enough(v, g.st)) { g.done = true; return; }
                hold(v, g);
                v.pause();
            }, true);
        };
        H.prototype.attachMedia = function (m) {
            const v = m && m.media ? m.media : m;
            if (v && v.tagName === 'VIDEO' && !this._fsGated) {
                this._fsGated = true;
                bind(v);
                const g = v._fsGate = { h: this, st: { h: this }, on: false, done: false, tok: null };
                // 트랜스코딩은 재생을 누른 뒤에 hls 가 붙어 이미 '재생 중'(paused=false) — play 신호가 다시 안 오므로 여기서 세움
                setTimeout(() => { if (v._fsGate === g && g.h.media === v && !g.done && !g.on && (v._fsWant || !v.paused)) { hold(v, g); if (g.on) v.pause(); } }, 0);
            }
            return attach.apply(this, arguments);
        };
    }
    window.fsHlsStart = { ahead, enough, wait, tune, gate };
    if (window.Hls) {
        tune(window.Hls);
        if (document.currentScript && document.currentScript.hasAttribute('data-gate')) gate(window.Hls);   // 공유 페이지만
    }
})();

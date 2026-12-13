/**
 * ============================================================================
 * 🌐 [공유 스트리밍 MP3 플레이어] FSAudioPlayer
 * ============================================================================
 * 
 * ⚠️ 주의: 이 파일은 *공유 페이지(share.php) 전용*입니다.
 * 
 * - 사용처: share.php (외부 공유 링크에서 stream 모드로 재생)
 * - 짝 파일: assets/js/app.js 안의 FSAudioPlayer (메인 페이지용 일반 플레이어)
 * - 두 곳 모두 같은 클래스명(FSAudioPlayer)이지만 ★독립★ 입니다.
 *   하나 수정하면 다른 쪽도 수정해야 일관성 유지됩니다.
 * 
 * ⚠️ 이 파일을 수정하면 *공유 스트리밍*만 영향받습니다.
 *    메인 미리보기 플레이어를 수정하려면 → assets/js/app.js 라인 352 부근
 * ============================================================================
 * 
 * 원본 위치: assets/js/app.js (라인 352~2786)
 * 추출 사유: 공유 스트리밍(share.php)에서 동일 플레이어 사용
 * 
 * 의존성:
 *   - 외부 API: api.php?action=session_ping (실패 시 무시 — 비로그인 환경 OK)
 *   - 브라우저: Audio API, MediaSession, WakeLock, localStorage
 *   - i18n: document.documentElement.lang (한/영 분기)
 * 
 * 사용법:
 *   const player = new FSAudioPlayer({
 *     container: document.getElementById('audio-player'),
 *     playlist: [{ name, fullName, ext, path, url, coverApiUrl }],
 *     startIndex: 0,
 *     volume: 0.8,
 *     loop: 'all',
 *     cover: '...',
 *   });
 * 
 * 정리:
 *   player.destroy();
 */

// === FSCoverCacheDB — MP3 앨범 커버 IndexedDB 영구 캐시 ===
// 목적: 모달 닫혀도 blob 데이터 유지 → 재열기 시 즉시 표시
// 사용자 환경 (Apache Cache-Control 강제 덮어쓰기 등)에 무관하게 작동
//
// ★ 펜닐님 결정 (2026-04-30): 공유 페이지에도 IDB 추가 (메인과 동일 정의 + 같은 DB 공유)
//   같은 DB_NAME 사용 → 메인에서 캐시한 cover를 공유에서도 hit 가능 (PC만)
//   iOS는 메인과 동일하게 _disabled = true (IDB 손상 케이스 회피)
//
// API:
//   FSCoverCacheDB.get(url) → Promise<Blob|null>
//   FSCoverCacheDB.set(url, blob) → Promise<void>
//   FSCoverCacheDB.cleanup() → Promise<number>
//
// 정책:
//   - 만료: 30일 (lastAccess 기준)
//   - 최대 항목: 500개 (LRU)
//   - 키: 원본 API URL
//   - 값: { blob, mime, addedAt, lastAccess }
//   - DB 미지원 환경에선 모든 메서드 null/no-op (호출자는 정상 fetch fallback)
const FSCoverCacheDB = (function() {
    const DB_NAME = 'fs_cover_cache';
    const DB_VERSION = 1;
    const STORE_NAME = 'covers';
    const MAX_AGE_MS = 30 * 24 * 60 * 60 * 1000;  // 30일
    const MAX_ITEMS = 500;
    
    let _db = null;
    let _dbPromise = null;
    let _disabled = false;
    
    // ★ iOS 환경에서 IDB 영구 비활성 (펜닐님 결정 2026-04-30 — 메인과 동일 패턴)
    //   본질: iOS Safari/Chrome에서 IDB blob 직렬화/역직렬화 후 손상 케이스 발생
    //   결과: iOS는 메모리 캐시만 사용, PC는 30일 IDB 영구 캐시
    const _isIOS = /iPad|iPhone|iPod/.test(navigator.userAgent || '') 
        || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
    if (_isIOS) {
        _disabled = true;
    }
    
    function _openDB() {
        if (_disabled) return Promise.resolve(null);
        if (_db) return Promise.resolve(_db);
        if (_dbPromise) return _dbPromise;
        if (!window.indexedDB) {
            _disabled = true;
            return Promise.resolve(null);
        }
        _dbPromise = new Promise((resolve) => {
            try {
                const req = indexedDB.open(DB_NAME, DB_VERSION);
                req.onupgradeneeded = (e) => {
                    const db = e.target.result;
                    if (!db.objectStoreNames.contains(STORE_NAME)) {
                        const store = db.createObjectStore(STORE_NAME, { keyPath: 'url' });
                        store.createIndex('lastAccess', 'lastAccess', { unique: false });
                    }
                };
                req.onsuccess = (e) => {
                    _db = e.target.result;
                    _db.onversionchange = () => { try { _db.close(); } catch(_){} _db = null; };
                    resolve(_db);
                };
                req.onerror = () => {
                    _disabled = true;
                    resolve(null);
                };
                req.onblocked = () => {
                    _disabled = true;
                    resolve(null);
                };
            } catch (e) {
                _disabled = true;
                resolve(null);
            }
        });
        return _dbPromise;
    }
    
    async function get(url) {
        const db = await _openDB();
        if (!db) return null;
        return new Promise((resolve) => {
            try {
                const tx = db.transaction(STORE_NAME, 'readwrite');
                const store = tx.objectStore(STORE_NAME);
                const req = store.get(url);
                req.onsuccess = () => {
                    const entry = req.result;
                    if (!entry) { resolve(null); return; }
                    const now = Date.now();
                    if (now - entry.addedAt > MAX_AGE_MS) {
                        try { store.delete(url); } catch(_){}
                        resolve(null);
                        return;
                    }
                    try {
                        entry.lastAccess = now;
                        store.put(entry);
                    } catch(_){}
                    resolve(entry.blob || null);
                };
                req.onerror = () => resolve(null);
            } catch (e) {
                resolve(null);
            }
        });
    }
    
    async function set(url, blob) {
        const db = await _openDB();
        if (!db) return;
        if (!blob || blob.size > 5 * 1024 * 1024) return;
        return new Promise((resolve) => {
            try {
                const tx = db.transaction(STORE_NAME, 'readwrite');
                const store = tx.objectStore(STORE_NAME);
                const now = Date.now();
                const entry = {
                    url: url,
                    blob: blob,
                    mime: blob.type || 'image/jpeg',
                    addedAt: now,
                    lastAccess: now
                };
                const req = store.put(entry);
                req.onsuccess = () => resolve();
                req.onerror = () => resolve();
            } catch (e) {
                resolve();
            }
        });
    }
    
    async function cleanup() {
        const db = await _openDB();
        if (!db) return 0;
        return new Promise((resolve) => {
            try {
                const tx = db.transaction(STORE_NAME, 'readwrite');
                const store = tx.objectStore(STORE_NAME);
                const cutoff = Date.now() - MAX_AGE_MS;
                let deleted = 0;
                const expReq = store.index('lastAccess').openCursor(IDBKeyRange.upperBound(cutoff));
                expReq.onsuccess = (e) => {
                    const cursor = e.target.result;
                    if (cursor) {
                        try { cursor.delete(); deleted++; } catch(_){}
                        cursor.continue();
                    } else {
                        const countReq = store.count();
                        countReq.onsuccess = () => {
                            const cnt = countReq.result;
                            if (cnt <= MAX_ITEMS) { resolve(deleted); return; }
                            const toDelete = cnt - MAX_ITEMS;
                            let removed = 0;
                            const lruReq = store.index('lastAccess').openCursor();
                            lruReq.onsuccess = (e2) => {
                                const c = e2.target.result;
                                if (c && removed < toDelete) {
                                    try { c.delete(); removed++; deleted++; } catch(_){}
                                    c.continue();
                                } else {
                                    resolve(deleted);
                                }
                            };
                            lruReq.onerror = () => resolve(deleted);
                        };
                        countReq.onerror = () => resolve(deleted);
                    }
                };
                expReq.onerror = () => resolve(deleted);
            } catch (e) {
                resolve(0);
            }
        });
    }
    
    let _cleanupDone = false;
    function maybeCleanup() {
        if (_cleanupDone) return;
        _cleanupDone = true;
        setTimeout(() => {
            cleanup().then(n => {
                if (n > 0 && window.console) console.log('[FSCoverCacheDB] cleanup removed', n);
            });
        }, 5000);
    }
    
    async function deleteEntry(url) {
        const db = await _openDB();
        if (!db) return;
        return new Promise((resolve) => {
            try {
                const tx = db.transaction(STORE_NAME, 'readwrite');
                const store = tx.objectStore(STORE_NAME);
                const req = store.delete(url);
                req.onsuccess = () => resolve();
                req.onerror = () => resolve();
            } catch (e) {
                resolve();
            }
        });
    }
    
    return { get, set, cleanup, maybeCleanup, delete: deleteEntry };
})();

// === FSAudioPlayer — 순수 JS/CSS 커스텀 오디오 플레이어 ===
class FSAudioPlayer {
    constructor(opts) {
        this.container = opts.container;
        this.playlist = opts.playlist || [];
        this.currentIndex = opts.startIndex || 0;
        // ★ 반복 모드: localStorage 우선, 없으면 opts.loop, 그것도 없으면 'all'
        //   유효값 검사 ('all'/'one'/'none' 외엔 무시) — corrupt 데이터 안전
        let _initLoop = opts.loop || 'all';
        try {
            const savedLoop = localStorage.getItem('fap-loop');
            if (savedLoop && ['all', 'one', 'none'].includes(savedLoop)) {
                _initLoop = savedLoop;
            }
        } catch (e) { /* localStorage 비활성 — 기본값 사용 */ }
        this.loop = _initLoop;
        // ★ 셔플: localStorage 우선
        let _initShuffle = false;
        try {
            const savedShuffle = localStorage.getItem('fap-shuffle');
            if (savedShuffle === '1') _initShuffle = true;
        } catch (e) { /* localStorage 비활성 — 기본값 사용 */ }
        this.shuffle = _initShuffle;
        this.cover = opts.cover || '';
        this.onTrackChange = opts.onTrackChange || null;
        this._destroyed = false;

        // Audio element
        this.audio = new Audio();
        this.audio.preload = 'auto';
        // 주의: crossOrigin 설정 시 CORS 헤더 없는 외부 스토리지에서 재생 실패 가능
        // 비주얼라이저는 동일 출처 MP3에서만 정상 동작 (외부는 막대가 안 움직여도 재생은 OK)
        this._draggingSeek = false;
        this._draggingVol = false;
        this._shuffleOrder = [];
        this._shufflePlayed = new Set();  // ★ 셔플 한 바퀴 진행 추적 (소진 시 재셔플)
        this._optReuseShuffle = !!opts.reuseShuffleOrder;  // ★ 재생 중 재생성이면 순서 유지
        // ★ 구간 반복(A-B): 곡 단위 임시 상태 — 곡 바뀌면 해제, localStorage 저장 안 함
        this._abA = null;  // A 지점(초), null=미지정
        this._abB = null;  // B 지점(초), null=미지정

        // iOS 감지
        this._isIOS = /iPad|iPhone|iPod/.test(navigator.userAgent) ||
                      (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
        this._gainNode = null;
        this._audioCtx = null;
        // ★ (2026-10-08) 잠금화면(MediaSession) 표지 유지 — 탐색기 플레이어와 같은 값(공유에도 이식)
        this._artworkMaintenanceTimer = null;
        this._lastArtworkCheck = 0;
        this._currentMetadata = null;  // 마지막으로 설정한 잠금화면 정보(복구·같은 값 다시 설정 안 함)
        // ★ 볼륨: localStorage 저장값 우선, 없으면 opts.volume, 그것도 없으면 0.8
        //   플레이어 껐다 켜도 마지막 볼륨 유지
        let _initVolume = opts.volume ?? 0.8;
        try {
            const saved = localStorage.getItem('fap-volume');
            if (saved !== null) {
                const v = parseFloat(saved);
                if (!isNaN(v) && v >= 0 && v <= 1) _initVolume = v;
            }
        } catch (e) { /* localStorage 비활성 — 기본값 사용 */ }
        this._volume = _initVolume;
        this._prevVolume = this._volume > 0 ? this._volume : 0.8;

        // iOS: AudioContext+GainNode를 사용하면 백그라운드 재생이 불가하므로
        // iOS에서는 audio.volume을 사용 (iOS 정책상 volume 변경이 무시되지만 소리 자체는 출력됨)
        // 볼륨 조절보다 백그라운드 재생 + MediaSession이 더 중요
        this.audio.volume = this._volume;

        // 스토리지 타입 저장 (동시 tmpAudio 다운로드 수 조절용)
        this._storageType = opts.storageType || 'local';
        this._isRemote = !['home', 'shared', 'local'].includes(this._storageType);
        
        // 커버 로드 토큰 (빠른 트랙 전환 시 이전 로드 결과 무시용)
        this._coverLoadToken = 0;
        
        // 마퀴 토큰 (빠른 트랙 전환 시 이전 setTimeout 무시용)
        this._marqueeToken = 0;
        
        // ★ 커버 이미지 메모리 캐시 (Map: 원본 URL → blob URL)
        //   - 가상 스크롤로 li 재생성 시 같은 URL의 blob 재사용 → 서버 재요청 방지
        //   - 모든 환경(Apache/Nginx/배포) 일관되게 동작
        //   - destroy() 시 모든 blob URL 해제 (메모리 누수 방지)
        //   - fetch 실패 시 원본 URL 그대로 반환 (fallback 안전)
        this._coverBlobCache = new Map();
        // 진행 중인 fetch promise 캐시 (동일 URL 동시 요청 시 한 번만 fetch)
        this._coverBlobPending = new Map();
        // ★ iOS 동시 fetch 제한 큐 (펜닐님 결정 — iOS 메모리 압박/abort 회피)
        //   PC는 큐 미사용 (브라우저 동시 6개 fetch 한계 그대로 활용)
        //   ★ 펜닐님 결정 (2026-04-30): iOS 큐 제한도 해제 (Infinity)
        //     이유: 재생목록 스크롤 시 큐 대기 트랙 썸네일 늦게 보임 → 무제한이 UX 더 좋음
        //     iOS 메모리 압박 우려는 있지만, IDB 비활성화로 본질 해결됨 → 큐 안전망 불필요
        this._coverFetchQueue = [];           // 대기 중인 fetch 작업: [{ run, resolve, reject }]
        this._coverFetchActive = 0;            // 현재 실행 중인 fetch 수
        this._COVER_FETCH_LIMIT = Infinity;    // 모든 환경 무제한 (브라우저 자체 동시 fetch 한계 활용)

        this._render();
        this._bind();
        this._initSkinSelector();  // 스킨 선택기 초기화 (기본 스킨 외 추가 스킨 적용)
        if (this.playlist.length) this._loadTrack(this.currentIndex, false);
        
        this._vsDurations = this._vsDurations || [];
        
        // 플레이리스트 각 트랙 재생 시간 로드
        // 전략: 서버 응답을 우선 기다림 (최대 30초), 응답 오면 부족한 것만 tmpAudio로 측정
        // 서버 응답이 제때 오면 대량 다운로드를 피할 수 있음
        this._durationLoadScheduled = true;
        const checkAndLoad = () => {
            // ★ (2026-10-29 11:18, 20차 점검) 30초 대체 경로 등으로 이미 시작했으면 멈춤 — 공유 페이지는 서버 재생 시간을 넘겨주지 않아 종전엔 페이지를 닫을 때까지 0.5초마다 돌았음
            if (this._destroyed || this._durationLoadStarted) return;
            if (this._serverResponseReceived) {
                // 서버 응답 도착 → 즉시 시작 (부족한 것만 측정)
                this._loadPlaylistDurations();
            } else {
                // 아직 안 왔으면 500ms마다 재확인
                setTimeout(checkAndLoad, 500);
            }
        };
        // 초기 2초 대기 (서버가 대부분의 경우 2초 내 응답) 후 폴링 시작
        setTimeout(checkAndLoad, 2000);
        // 최종 타임아웃: 30초 후에는 무조건 시작 (서버가 응답 안 해도)
        setTimeout(() => {
            if (!this._destroyed && !this._durationLoadStarted) {
                this._loadPlaylistDurations();
            }
        }, 30000);
    }
    
    // 서버에서 받은 duration 일괄 적용 (비동기로 호출됨)
    _applyServerDurations(serverDurations, serverDetails) {
        if (this._destroyed || !serverDurations) return;
        this._vsDurations = this._vsDurations || [];
        this._serverAudioDetails = serverDetails || this._serverAudioDetails || {};
        this._serverResponseReceived = true; // 서버 응답 도착 플래그
        let changed = false;
        
        // 서버 캐시 hit 파일들 - tmpAudio로 측정 중이면 취소 (중복 다운로드 방지)
        // _durLoaderMap: track.fullName → tmpAudio 인스턴스
        const cachedFullNames = new Set();
        
        for (let i = 0; i < this.playlist.length; i++) {
            const track = this.playlist[i];
            // track.fullName으로 직접 매칭 (fallback: 파일명 매칭)
            let dur = null;
            let matchedKey = null;
            if (track.fullName && serverDurations[track.fullName]) {
                dur = serverDurations[track.fullName];
                matchedKey = track.fullName;
            } else {
                for (const key in serverDurations) {
                    const keyBase = key.replace(/\.[^.]+$/, '');
                    if (keyBase === track.name || key === track.name) {
                        dur = serverDurations[key];
                        matchedKey = key;
                        break;
                    }
                }
            }
            if (dur && dur > 0) {
                // 서버가 duration을 아는 파일 → _vsDurations 설정 (기존 값 덮어쓰기 OK)
                if (!this._vsDurations[i] || this._vsDurations[i] !== this._fmt(dur)) {
                    this._vsDurations[i] = this._fmt(dur);
                    changed = true;
                    const li = this.$.plList && this.$.plList.querySelector(`.fap-pl-item[data-index="${i}"]`);
                    if (li) {
                        const durEl = li.querySelector('.fap-pl-dur');
                        if (durEl) durEl.textContent = this._vsDurations[i];
                    }
                }
                // 이 파일에 대한 in-flight tmpAudio 있으면 취소 (중복 다운로드 방지)
                if (track.fullName) cachedFullNames.add(track.fullName);
            }
        }
        
        // tmpAudio 측정 중인 것들 중 캐시 hit인 것 취소
        if (this._durLoaders && this._durLoaders.length && cachedFullNames.size) {
            for (const tmpAudio of this._durLoaders) {
                if (tmpAudio._trackFullName && cachedFullNames.has(tmpAudio._trackFullName)) {
                    try {
                        tmpAudio.onloadedmetadata = null;
                        tmpAudio.onerror = null;
                        tmpAudio.src = '';
                        tmpAudio.load(); // 현재 다운로드 중단
                    } catch(e) {}
                }
            }
        }
        
        // _pendingSave에서도 서버 캐시 있는 항목 제거 (중복 저장 방지)
        if (this._pendingSave && this._pendingSave.length) {
            this._pendingSave = this._pendingSave.filter(p => !cachedFullNames.has(p.fullName));
        }
        
        // ★ 펜닐님 진단 (2026-04-30): duration 갱신은 라인 398~402에서 li.querySelector로 직접 처리됨
        //   여기서 _vsRender 강제 호출하면 모든 li 재생성 → 진행 중인 비동기 cover fetch가
        //   IMG_DISCONNECTED 떼로 발생 → 일부 트랙 썸네일 누락 (메인 app.js와 동일 본질)
        //   따라서 _vsRender 강제 호출 제거. duration 만 갱신되면 충분.
        //   메인+공유 일관성 — 메인 app.js 라인 775~778과 동일 패턴
        // if (changed && this._vsRender) {
        //     this._vsRenderedRange = { start: -1, end: -1 };
        //     this._vsRender();
        // }
        this._updateTrackMeta();
    }

    // ── Render ──
    _render() {
        const isKo = (document.documentElement.lang || navigator.language || '').startsWith('ko');
        this.container.innerHTML = `
        <div class="fap">
            <div class="fap-now">
                <div class="fap-now-cover">${this.cover ? `<img src="${this._esc(this.cover)}" alt="" draggable="false">` : '<span class="fap-now-cover-icon">🎵</span>'}</div>
                <div class="fap-now-info">
                    <div class="fap-now-title">${isKo ? '선택된 곡 없음' : 'No track selected'}</div>
                    <div class="fap-now-meta"></div>
                </div>
            </div>
            <canvas class="fap-visualizer" width="600" height="40"></canvas>
            <div class="fap-lyrics-wrap" style="display:none;">
                <div class="fap-lyrics-scroll">
                    <div class="fap-lyrics-content"></div>
                </div>
            </div>
            <div class="fap-seek">
                <span class="fap-time fap-time-cur">0:00</span>
                <div class="fap-seek-bar" title="${isKo ? '←/→로 5초 이동' : '←/→ to seek 5s'}">
                    <div class="fap-seek-loaded"></div>
                    <div class="fap-seek-ab-range" style="display:none;"></div>
                    <div class="fap-seek-played"></div>
                    <div class="fap-seek-ab-mark fap-seek-ab-a" style="display:none;"></div>
                    <div class="fap-seek-ab-mark fap-seek-ab-b" style="display:none;"></div>
                    <div class="fap-seek-thumb"></div>
                </div>
                <span class="fap-time fap-time-dur">0:00</span>
            </div>
            <div class="fap-controls">
                <button class="fap-btn fap-btn-shuffle" title="${isKo ? '셔플 (S)' : 'Shuffle (S)'}">
                    <svg viewBox="0 0 24 24" width="18" height="18"><path d="M10.59 9.17L5.41 4 4 5.41l5.17 5.17 1.42-1.41zM14.5 4l2.04 2.04L4 18.59 5.41 20 17.96 7.46 20 9.5V4h-5.5zm.33 9.41l-1.41 1.41 3.13 3.13L14.5 20H20v-5.5l-2.04 2.04-3.13-3.13z" fill="currentColor"/></svg>
                </button>
                <button class="fap-btn fap-btn-prev" title="${isKo ? '이전 곡 (Shift+←)' : 'Previous (Shift+←)'}">
                    <svg viewBox="0 0 24 24" width="20" height="20"><path d="M6 6h2v12H6zm3.5 6l8.5 6V6z" fill="currentColor"/></svg>
                </button>
                <button class="fap-btn fap-btn-play" title="${isKo ? '재생/일시정지 (Space)' : 'Play/Pause (Space)'}">
                    <svg class="fap-icon-play" viewBox="0 0 24 24" width="28" height="28"><path d="M8 5v14l11-7z" fill="currentColor"/></svg>
                    <svg class="fap-icon-pause" viewBox="0 0 24 24" width="28" height="28" style="display:none"><path d="M6 19h4V5H6v14zm8-14v14h4V5h-4z" fill="currentColor"/></svg>
                </button>
                <button class="fap-btn fap-btn-next" title="${isKo ? '다음 곡 (Shift+→)' : 'Next (Shift+→)'}">
                    <svg viewBox="0 0 24 24" width="20" height="20"><path d="M6 18l8.5-6L6 6v12zM16 6v12h2V6h-2z" fill="currentColor"/></svg>
                </button>
                <button class="fap-btn fap-btn-loop" title="${isKo ? '반복 모드 (L)' : 'Repeat (L)'}">
                    <svg viewBox="0 0 24 24" width="18" height="18"><path d="M7 7h10v3l4-4-4-4v3H5v6h2V7zm10 10H7v-3l-4 4 4 4v-3h12v-6h-2v4z" fill="currentColor"/></svg>
                </button>
                <button class="fap-btn fap-btn-ab" title="${isKo ? '구간 반복: 눌러서 A 지정' : 'A-B Repeat: click to set A'}">
                    <svg viewBox="0 0 24 24" width="18" height="18"><text class="fap-ab-label" x="12" y="16.5" text-anchor="middle" font-size="13" font-weight="700" fill="currentColor" font-family="system-ui,-apple-system,'Segoe UI',sans-serif">A-B</text></svg>
                </button>
                <button class="fap-btn fap-btn-lyrics" title="${isKo ? '가사 보기 (Ctrl+L)' : 'Show lyrics (Ctrl+L)'}" style="display:none;">
                    <svg viewBox="0 0 24 24" width="18" height="18"><path d="M4 6h16v2H4V6zm0 4h12v2H4v-2zm0 4h16v2H4v-2zm0 4h12v2H4v-2z" fill="currentColor"/></svg>
                </button>
                <!-- ★ (2026-09-26) 볼륨(음소거 버튼 + 막대)을 재생 줄 안 맨 끝으로 — 막대는 버튼 위에 뜨는 창(CSS). tabindex=-1: 막대를 누르는 동안 창이 닫히지 않게(:focus-within) -->
                <div class="fap-volume">
                    <button class="fap-btn fap-btn-vol" title="${isKo ? '음소거 (M) · ↑↓로 볼륨 조절' : 'Mute (M) · ↑↓ to adjust'}">
                        <svg class="fap-icon-vol-on" viewBox="0 0 24 24" width="18" height="18"><path d="M3 9v6h4l5 5V4L7 9H3zm13.5 3c0-1.77-1.02-3.29-2.5-4.03v8.05c1.48-.73 2.5-2.25 2.5-4.02zM14 3.23v2.06c2.89.86 5 3.54 5 6.71s-2.11 5.85-5 6.71v2.06c4.01-.91 7-4.49 7-8.77s-2.99-7.86-7-8.77z" fill="currentColor"/></svg>
                        <svg class="fap-icon-vol-off" viewBox="0 0 24 24" width="18" height="18" style="display:none"><path d="M16.5 12c0-1.77-1.02-3.29-2.5-4.03v2.21l2.45 2.45c.03-.2.05-.41.05-.63zm2.5 0c0 .94-.2 1.82-.54 2.64l1.51 1.51C20.63 14.91 21 13.5 21 12c0-4.28-2.99-7.86-7-8.77v2.06c2.89.86 5 3.54 5 6.71zM4.27 3L3 4.27 7.73 9H3v6h4l5 5v-6.73l4.25 4.25c-.67.52-1.42.93-2.25 1.18v2.06c1.38-.31 2.63-.95 3.69-1.81L19.73 21 21 19.73l-9-9L4.27 3zM12 4L9.91 6.09 12 8.18V4z" fill="currentColor"/></svg>
                    </button>
                    <div class="fap-vol-bar" tabindex="-1" title="${isKo ? '↑/↓로 5%씩 조절' : '↑/↓ to adjust 5%'}">
                        <div class="fap-vol-level"></div>
                        <div class="fap-vol-thumb"></div>
                    </div>
                </div>
            </div>
            <div class="fap-playlist">
                <div class="fap-playlist-header">
                    <span class="fap-playlist-title">${isKo ? '재생 목록' : 'Playlist'}</span>
                    <span class="fap-playlist-count">${this.playlist.length}</span>
                    <input type="text" class="fap-playlist-search" placeholder="${isKo ? '검색...' : 'Search...'}" />
                </div>
                <ul class="fap-playlist-list"><div class="fap-pl-virtual-spacer"></div></ul>
            </div>
            <!-- ★ 가사 모달 (v5.8.1c — 옵션 A) -->
            <!--   동기화 안 된 가사(USLT/TXT)는 모달에서만 정적 표시 — Apple Music 방식 -->
            <!--   동기화된 가사(LRC)는 인라인 표시 + 모달도 가능 (둘 다 지원) -->
            <div class="fap-lyrics-modal" style="display:none;">
                <div class="fap-lyrics-modal-overlay"></div>
                <div class="fap-lyrics-modal-content">
                    <div class="fap-lyrics-modal-header">
                        <div class="fap-lyrics-modal-title-wrap">
                            <div class="fap-lyrics-modal-title">${isKo ? '가사' : 'Lyrics'}</div>
                            <div class="fap-lyrics-modal-track"></div>
                        </div>
                        <button class="fap-lyrics-modal-close" title="${isKo ? '닫기 (Esc)' : 'Close (Esc)'}" aria-label="Close">
                            <svg viewBox="0 0 24 24" width="22" height="22"><path d="M19 6.41L17.59 5 12 10.59 6.41 5 5 6.41 10.59 12 5 17.59 6.41 19 12 13.41 17.59 19 19 17.59 13.41 12z" fill="currentColor"/></svg>
                        </button>
                    </div>
                    <div class="fap-lyrics-modal-body">
                        <div class="fap-lyrics-modal-text"></div>
                    </div>
                </div>
            </div>
        </div>`;
        // Cache DOM
        this.$ = {
            root: this.container.querySelector('.fap'),
            cover: this.container.querySelector('.fap-now-cover'),
            title: this.container.querySelector('.fap-now-title'),
            meta: this.container.querySelector('.fap-now-meta'),
            curTime: this.container.querySelector('.fap-time-cur'),
            durTime: this.container.querySelector('.fap-time-dur'),
            seekBar: this.container.querySelector('.fap-seek-bar'),
            seekPlayed: this.container.querySelector('.fap-seek-played'),
            seekLoaded: this.container.querySelector('.fap-seek-loaded'),
            seekThumb: this.container.querySelector('.fap-seek-thumb'),
            btnPlay: this.container.querySelector('.fap-btn-play'),
            iconPlay: this.container.querySelector('.fap-icon-play'),
            iconPause: this.container.querySelector('.fap-icon-pause'),
            btnPrev: this.container.querySelector('.fap-btn-prev'),
            btnNext: this.container.querySelector('.fap-btn-next'),
            btnLoop: this.container.querySelector('.fap-btn-loop'),
            btnShuffle: this.container.querySelector('.fap-btn-shuffle'),
            btnAb: this.container.querySelector('.fap-btn-ab'),
            abLabel: this.container.querySelector('.fap-ab-label'),
            seekAbRange: this.container.querySelector('.fap-seek-ab-range'),
            seekAbA: this.container.querySelector('.fap-seek-ab-a'),
            seekAbB: this.container.querySelector('.fap-seek-ab-b'),
            btnVol: this.container.querySelector('.fap-btn-vol'),
            iconVolOn: this.container.querySelector('.fap-icon-vol-on'),
            iconVolOff: this.container.querySelector('.fap-icon-vol-off'),
            volBar: this.container.querySelector('.fap-vol-bar'),
            volLevel: this.container.querySelector('.fap-vol-level'),
            volThumb: this.container.querySelector('.fap-vol-thumb'),
            plList: this.container.querySelector('.fap-playlist-list'),
            plSearch: this.container.querySelector('.fap-playlist-search'),
            visualizer: this.container.querySelector('.fap-visualizer'),
            lyricsWrap: this.container.querySelector('.fap-lyrics-wrap'),
            lyricsScroll: this.container.querySelector('.fap-lyrics-scroll'),
            lyricsContent: this.container.querySelector('.fap-lyrics-content'),
            // ★ 가사 모달 (v5.8.1c — 옵션 A)
            btnLyrics: this.container.querySelector('.fap-btn-lyrics'),
            lyricsModal: this.container.querySelector('.fap-lyrics-modal'),
            lyricsModalOverlay: this.container.querySelector('.fap-lyrics-modal-overlay'),
            lyricsModalClose: this.container.querySelector('.fap-lyrics-modal-close'),
            lyricsModalTrack: this.container.querySelector('.fap-lyrics-modal-track'),
            lyricsModalText: this.container.querySelector('.fap-lyrics-modal-text'),
        };
        // ★ (2026-10-25) Tab 키로 플레이어 안 버튼이 하나씩 선택되지 않게(펜닐 요청 — Tab 을 누르면 버튼에 흰 테두리가 생김).
        //   플레이어(.fap) 안 버튼·막대·입력칸을 tabindex=-1 — 마우스·터치·단축키(스페이스·방향키 등, 문서 전체에서 받음)와
        //   코드가 직접 옮기는 포커스는 그대로. 나중에 생기는 버튼(설정 메뉴·이퀄라이저 팝업·재생목록 줄 등)도 같은 처리(destroy 때 감시 해제)
        try {
            const _ntRoot = this.$.root;
            if (_ntRoot && typeof MutationObserver === 'function') {
                const _ntSel = 'button, input, select, textarea, a[href], [tabindex]';
                const _ntFix = (e) => { if (e.getAttribute('tabindex') !== '-1') e.setAttribute('tabindex', '-1'); };
                const _ntScan = (n) => { if (!n || n.nodeType !== 1) return; if (n.matches(_ntSel)) _ntFix(n); n.querySelectorAll(_ntSel).forEach(_ntFix); };
                _ntScan(_ntRoot);
                this._noTabMo = new MutationObserver((ms) => {
                    for (const m of ms) {
                        if (m.type === 'attributes') { if (m.target.nodeType === 1 && m.target.matches(_ntSel)) _ntFix(m.target); }
                        else m.addedNodes.forEach(_ntScan);
                    }
                });
                this._noTabMo.observe(_ntRoot, { childList: true, subtree: true, attributes: true, attributeFilter: ['tabindex'] });
            }
        } catch (e) {}
        // ★ iOS: 시스템 정책상 audio.volume 변경 불가 (Apple 공식 정책)
        //   YouTube iOS 웹 등과 동일하게 볼륨 영역 전체 숨김
        //   사용자는 기기 물리 볼륨 버튼으로 조절
        if (this._isIOS && this.$.root) {
            this.$.root.classList.add('fap-ios');
        }
        // ★ (2026-09-26) 재생 줄(볼륨 포함 8개)이 좁은 폭에서 넘치지 않게 — 넘치면 간격을 줄이고(fap-narrow), 그래도 넘치면 버튼 여백·재생
        //   버튼을 줄인다(fap-xnarrow). 플레이어 폭이 바뀔 때(ResizeObserver)와 스킨을 바꿀 때 다시 잰다. 재는 동안 전환을 끈다(fap-fitting —
        //   모바일 전체 규칙 '* { transition-duration: 0.1s }' 때문에 크기가 한 박자 늦게 바뀌어 잘못 재는 것을 막음, 동영상 조작 줄과 같은 이유).
        this._fapFitControls = () => {
            try {
                const r = this.$ && this.$.root, c = r && r.querySelector('.fap-controls');
                if (!r || !c || this._destroyed) return;
                r.classList.add('fap-fitting');
                r.classList.remove('fap-narrow', 'fap-xnarrow');
                const _dg = (window._hlsDiag && typeof window._diagLog === 'function') ? { cw: c.clientWidth } : null;
                if (_dg) _dg.sw0 = c.scrollWidth;
                // ★ (2026-10-14) 줄의 안쪽 여백까지 넘는지도 본다 — 종전엔 scrollWidth 만 봐서, 안쪽 여백이 있는 줄(Terminal 16px, 오늘부터 APlayer Fixed 16px —
                //   시간 글자와 같은 시작점)에서 버튼이 여백 안으로만 넘치면 못 알아챘다(실측: 탐색기 휴대폰 375·390 Terminal 이 끝 시간 글자보다 6~7px 넘침,
                //   scrollWidth = clientWidth). 보이는 칸(숨김 칸 포함 — display:none 만 뺌)의 폭 + 간격을 여백 뺀 폭과 비교. 여백 없는 스킨은 종전과 같음.
                const _over = () => {
                    if (c.scrollWidth > c.clientWidth + 1) return true;
                    const cs = getComputedStyle(c);
                    const avail = c.clientWidth - (parseFloat(cs.paddingLeft) || 0) - (parseFloat(cs.paddingRight) || 0);
                    let w = 0, n = 0;
                    for (const el of c.children) { if (getComputedStyle(el).display === 'none') continue; w += el.getBoundingClientRect().width; n++; }
                    w += Math.max(0, n - 1) * (parseFloat(cs.columnGap) || 0);
                    return w > avail + 1;
                };
                if (c.clientWidth > 0) {
                    if (_over()) r.classList.add('fap-narrow');
                    if (_dg) _dg.sw1 = c.scrollWidth;
                    if (_over()) r.classList.add('fap-xnarrow');
                }
                // ★ (2026-09-26) 진단 기록(hlsdiag=1, 탐색기) — 크기별로 제대로 되는지 실제 기기 수치로 확인(펜닐 요청). 동작 변경 없음.
                if (_dg) {
                    try {
                        const sk = r.querySelector('.fap-seek');
                        const cont = this.container;
                        const cs = getComputedStyle(r);
                        _dg.swEnd = c.scrollWidth;
                        _dg.narrow = r.classList.contains('fap-narrow'); _dg.xnarrow = r.classList.contains('fap-xnarrow');
                        _dg.skin = (String(r.className).match(/fap-skin-[\w-]+/) || ['default'])[0];
                        _dg.rootW = r.clientWidth; _dg.rootSW = r.scrollWidth; _dg.contW = cont ? cont.clientWidth : null;
                        _dg.seekW = sk ? sk.clientWidth : null; _dg.seekSW = sk ? sk.scrollWidth : null;
                        _dg.cols = cs.gridTemplateColumns; _dg.vw = window.innerWidth;
                        _dg.items = Array.prototype.map.call(c.children, (e) => ((String(e.className).match(/fap-btn-[\w-]+|fap-volume/) || ['?'])[0].replace('fap-btn-', '') + ':' + e.offsetWidth)).join(' ');
                        window._diagLog('fap_fit', _dg);
                    } catch (x) {}
                }
                r.classList.remove('fap-fitting');
            } catch (e) {}
        };
        if (typeof ResizeObserver === 'function' && this.$ && this.$.root) {
            // ★ (2026-09-26) 재생 줄의 각 버튼도 지켜본다 — 가사 버튼은 처음엔 숨겨졌다가 가사를 찾으면 나타나는데(1790행) 플레이어 크기는
            //   그대로라 다시 재지 않아, 저장된 스킨(APlayer Fixed)으로 처음 열면 간격이 안 줄고 넘쳤다(펜닐 제보 — 다른 스킨을 거쳐 돌아오면 줄어듦).
            //   재기가 버튼 크기를 바꿔 다시 알림이 오므로 다음 프레임에 한 번만(되먹임 반복 방지). 닫을 때 해제.
            this._fapRO = new ResizeObserver(() => {
                if (this._fapRaf) return;
                this._fapRaf = requestAnimationFrame(() => { this._fapRaf = 0; this._fapFitControls(); });
            });
            this._fapRO.observe(this.$.root);
            const _ctl = this.$.root.querySelector('.fap-controls');
            if (_ctl) Array.prototype.forEach.call(_ctl.children, (el) => this._fapRO.observe(el));
        }
        this._updateLoopUI();
        this._updateVolUI();
        // ★ 저장된 셔플 상태 UI 반영 (localStorage에서 셔플=true 로드된 경우)
        if (this.shuffle) {
            this.$.btnShuffle.classList.add('active');
            this._ensureShuffleOrder(this._optReuseShuffle);  // ★ 재생 중 재생성이면 순서 유지, 닫았다 열기면 새 순서
        }
        // ★ IndexedDB 만료 항목 정리 (페이지당 1회, 5초 후 백그라운드 실행)
        try { FSCoverCacheDB.maybeCleanup(); } catch (e) {}
        this._vsInit();
    }

    // ── Skin System ──
    _initSkinSelector() {
        // 사용 가능한 스킨 목록
        this._skins = [
            { id: 'default',    name: 'Default' },
            { id: 'soundcloud', name: 'SoundCloud' },
            { id: 'cassette',   name: 'Cassette' },
            { id: 'terminal',   name: 'Terminal' },
            { id: 'pixel',      name: 'Pixel Art' },
            { id: 'ap-fixed',   name: 'APlayer Fixed' },
        ];
        
        // 비주얼라이저 색상 팔레트 (audioMotion-analyzer 레퍼런스)
        // 각 색상은 하단→상단 그라디언트 정의
        this._visColors = [
            { id: 'default',    name: 'Default',    colors: ['#667eea', '#ec4899'] },  // 보라→분홍 (기본)
            { id: 'classic',    name: 'Classic',    colors: ['#22c55e', '#eab308', '#ef4444'] },  // 초록→노랑→빨강 (전통 하이파이)
            { id: 'orangered',  name: 'OrangeRed',  colors: ['#f59e0b', '#dc2626'] },  // 주황→빨강
            { id: 'prism',      name: 'Prism',      colors: ['#ef4444', '#f59e0b', '#eab308', '#22c55e', '#3b82f6', '#8b5cf6'] },  // 무지개 6색
            { id: 'rainbow',    name: 'Rainbow',    colors: ['#ff006e', '#fb5607', '#ffbe0b', '#8ac926', '#00b4d8', '#9d4edd'] },  // 네온 무지개
            { id: 'steelblue',  name: 'SteelBlue',  colors: ['#0ea5e9', '#1e40af'] },  // 청록→남색
            { id: 'matrix',     name: 'Matrix',     colors: ['#064e3b', '#10b981', '#a7f3d0'] },  // 어두운→밝은 초록 (터미널 느낌)
        ];
        
        // 저장된 스킨 복원 (기본: default)
        let savedSkin = 'default';
        try {
            savedSkin = localStorage.getItem('fap_skin') || 'default';
        } catch(e) {}
        // 유효성 체크
        if (!this._skins.find(s => s.id === savedSkin)) savedSkin = 'default';
        this._currentSkin = savedSkin;
        
        // 저장된 비주얼라이저 색상 복원 (기본: default)
        let savedVisColor = 'default';
        try {
            savedVisColor = localStorage.getItem('fap_vis_color') || 'default';
        } catch(e) {}
        if (!this._visColors.find(c => c.id === savedVisColor)) savedVisColor = 'default';
        this._currentVisColor = savedVisColor;
        
        // 비주얼라이저 ON/OFF 복원 (기본: ON) — OFF면 .fap-vis-off 클래스로 숨김 + 그리기 절약 (v5.8.2d)
        this._visEnabled = true;
        try {
            this._visEnabled = localStorage.getItem('fap_vis_enabled') !== '0';
        } catch(e) {}
        if (!this._visEnabled && this.$ && this.$.root) this.$.root.classList.add('fap-vis-off');
        
        // 스킨 선택 UI 추가 (플레이어 상단)
        this._renderSkinSelector();
        
        // 저장된 스킨 적용
        if (savedSkin !== 'default') {
            this._applySkin(savedSkin);
        }
    }
    
    _renderSkinSelector() {
        // 플레이어 루트가 없으면 (render 실패 등) 스킨 선택기 생성 안 함
        if (!this.$ || !this.$.root) return;
        const selector = document.createElement('div');
        selector.className = 'fap-skin-selector';
        const isKo = (document.documentElement.lang || navigator.language || '').startsWith('ko');
        selector.innerHTML = `
            <!-- ★ (2026-10-24) 별+스킨 이름 → 톱니바퀴 아이콘만(펜닐 요청 — 메뉴가 스킨·이퀄라이저·비주얼라이저 설정이라 '설정', 동영상 플레이어 ⚙ 와 같은 모양).
                 스킨 이름 글자(.fap-skin-label)는 그대로 두고 CSS 로 숨김 — 스킨을 바꿀 때 글자를 고치는 기존 코드가 그대로 동작 -->
            <button class="fap-skin-btn" title="${isKo ? '설정 (스킨·이퀄라이저·비주얼라이저)' : 'Settings (skin, equalizer, visualizer)'}" aria-label="${isKo ? '설정' : 'Settings'}">
                <svg viewBox="-2 -2 28 28" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 1 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06A1.65 1.65 0 0 0 4.68 15a1.65 1.65 0 0 0-1.51-1H3a2 2 0 1 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06A1.65 1.65 0 0 0 9 4.68a1.65 1.65 0 0 0 1-1.51V3a2 2 0 1 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06A1.65 1.65 0 0 0 19.4 9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 1 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"/></svg>
                <span class="fap-skin-label">${this._skins.find(s => s.id === this._currentSkin)?.name || 'Default'}</span>
            </button>
            <div class="fap-skin-menu" style="display:none;">
                <!-- ★ (2026-10-24) 구간 반복(A-B)을 재생 줄에서 이 메뉴로 옮김(펜닐 승인) — 재생 줄을 '가사·셔플·이전·▶·다음·반복·볼륨'으로 해
                     ▶ 를 정확히 가운데(실측 0px, 종전 16~24px 왼쪽)에. 누를 때마다 종전 버튼과 같은 순서(A 지정 → B 지정 → 해제, _cycleAb 그대로) -->
                <div class="fap-skin-section-title">${isKo ? '재생' : 'Playback'}</div>
                <div class="fap-vis-toggle-item fap-ab-item">
                    <span class="fap-vis-toggle-label">${isKo ? '구간 반복' : 'A-B Repeat'}</span>
                    <span class="fap-vis-toggle-state fap-ab-state"></span>
                </div>
                <div class="fap-skin-section-title">${isKo ? '스킨' : 'Skin'}</div>
                ${this._skins.map(s => `
                    <div class="fap-skin-item${s.id === this._currentSkin ? ' active' : ''}" data-skin="${s.id}">
                        ${s.name}
                    </div>
                `).join('')}
                ${(window.FSEQ && FSEQ.supported && !this._isIOS) ? `
                <div class="fap-eq-section">
                <div class="fap-skin-section-title">${isKo ? '이퀄라이저' : 'Equalizer'}</div>
                <div class="fap-vis-toggle-item fap-eq-item" data-eq-open="1">
                    <span class="fap-vis-toggle-label">${isKo ? '설정' : 'Settings'}</span>
                    <span class="fap-vis-toggle-state fap-eq-state"></span>
                </div>
                </div>` : ''}
                <div class="fap-vis-section">
                <div class="fap-skin-section-title">${isKo ? '비주얼라이저' : 'Visualizer'}</div>
                <div class="fap-vis-toggle-item" data-vis-toggle="1">
                    <span class="fap-vis-toggle-label">${isKo ? '표시' : 'Show'}</span>
                    <span class="fap-vis-toggle-state">${this._visEnabled ? 'ON' : 'OFF'}</span>
                </div>
                <div class="fap-skin-section-title">${isKo ? '비주얼라이저 색상' : 'Visualizer Color'}</div>
                ${this._visColors.map(c => `
                    <div class="fap-vis-color-item${c.id === this._currentVisColor ? ' active' : ''}" data-vis-color="${c.id}">
                        <span class="fap-vis-color-swatch" style="background: linear-gradient(to right, ${c.colors.join(', ')});"></span>
                        <span class="fap-vis-color-name">${c.name}</span>
                    </div>
                `).join('')}
                </div>
            </div>
        `;
        // 플레이어 맨 앞에 삽입
        this.$.root.insertBefore(selector, this.$.root.firstChild);
        
        // 이벤트
        const btn = selector.querySelector('.fap-skin-btn');
        const menu = selector.querySelector('.fap-skin-menu');
        btn.addEventListener('click', (e) => {
            e.stopPropagation();
            if (this._refreshAbMenu) this._refreshAbMenu();   // ★ (2026-10-24) 구간 반복 상태 글자 갱신
            menu.style.display = menu.style.display === 'none' ? 'block' : 'none';
        });
        // 외부 클릭 시 메뉴 닫기 (destroy 시 해제를 위해 참조 저장)
        this._skinMenuCloseHandler = () => {
            if (menu) menu.style.display = 'none';
        };
        document.addEventListener('click', this._skinMenuCloseHandler);
        // 메뉴 내부 클릭 (스킨 + 비주얼라이저 색상)
        // ★ (2026-10-24) 구간 반복 메뉴 항목 상태 — OFF / A 0:12(A만 지정, 다음은 B) / 0:12~0:30(반복 중). 숨긴 A-B 버튼과 같은 _abA·_abB 를 읽음
        this._refreshAbMenu = () => {
            const st = selector.querySelector('.fap-ab-state');
            if (!st) return;
            const hasA = this._abA !== null && this._abA !== undefined, hasB = this._abB !== null && this._abB !== undefined;
            st.textContent = hasB ? `${this._fmt(this._abA)}~${this._fmt(this._abB)}` : hasA ? `A ${this._fmt(this._abA)}` : 'OFF';   // 좁은 메뉴(픽셀 스킨 등)에서 줄바꿈 안 되게 짧게 — 다음 동작은 항목 툴팁
            const it = selector.querySelector('.fap-ab-item');
            if (it) {
                it.classList.toggle('active', hasA);
                it.title = hasB ? (isKo ? '눌러서 구간 반복 해제' : 'Click to clear') : hasA ? (isKo ? '지금 위치를 B 로 지정' : 'Set B at current position') : (isKo ? '지금 위치를 A 로 지정' : 'Set A at current position');
            }
        };
        this._refreshAbMenu();
        menu.addEventListener('click', (e) => {
            // ★ (2026-10-24) 구간 반복(A-B) — 종전 재생 줄 버튼과 같은 동작(_cycleAb), 누르면 메뉴 닫힘
            const abItem = e.target.closest('.fap-ab-item');
            if (abItem) {
                e.stopPropagation();
                this._cycleAb();
                menu.style.display = 'none';
                return;
            }
            // 스킨 아이템
            const skinItem = e.target.closest('.fap-skin-item');
            if (skinItem) {
                e.stopPropagation();
                const skinId = skinItem.dataset.skin;
                this._applySkin(skinId);
                // 레이블 업데이트
                const label = selector.querySelector('.fap-skin-label');
                if (label) label.textContent = this._skins.find(s => s.id === skinId)?.name || 'Default';
                // active 표시 업데이트
                menu.querySelectorAll('.fap-skin-item').forEach(el => {
                    el.classList.toggle('active', el.dataset.skin === skinId);
                });
                menu.style.display = 'none';
                return;
            }
            // 비주얼라이저 색상 아이템
            // ★ (2026-10-11) 이퀄라이저 — 스킨 메뉴를 닫고 같은 자리(오른쪽 위)에 EQ 팝업을 연다. 아래 비주얼라이저 토글과 같은 모양 클래스를 써서 먼저 가른다.
            const eqItem = e.target.closest('.fap-eq-item');
            if (eqItem) {
                e.stopPropagation();
                menu.style.display = 'none';
                try { if (window.FSEQ) FSEQ.openPopover(selector, { profile: 'music' }); } catch (x) {}   // ★ 음악용 설정(동영상과 따로)
                return;
            }
            // 비주얼라이저 ON/OFF 토글
            const visToggle = e.target.closest('.fap-vis-toggle-item');
            if (visToggle) {
                e.stopPropagation();
                this._setVisEnabled(!this._visEnabled);
                const st = visToggle.querySelector('.fap-vis-toggle-state');
                if (st) st.textContent = this._visEnabled ? 'ON' : 'OFF';
                return; // 메뉴는 닫지 않음
            }
            const visColorItem = e.target.closest('.fap-vis-color-item');
            if (visColorItem) {
                e.stopPropagation();
                const colorId = visColorItem.dataset.visColor;
                this._applyVisColor(colorId);
                // active 표시 업데이트
                menu.querySelectorAll('.fap-vis-color-item').forEach(el => {
                    el.classList.toggle('active', el.dataset.visColor === colorId);
                });
                menu.style.display = 'none';
                return;
            }
        });
        this._skinSelectorEl = selector;
        // ★ (2026-10-11) 메뉴의 이퀄라이저 상태 글자(끔·프리셋 이름) — 바뀔 때마다(다른 탭·동영상에서 바꿔도) 갱신, destroy 때 해제
        const eqState = selector.querySelector('.fap-eq-state');
        if (eqState && window.FSEQ) {
            const eqUpd = () => { try { eqState.textContent = FSEQ.summary('music'); } catch (x) {} };
            eqUpd();
            this._eqUnsub = FSEQ.subscribe(eqUpd, 'music');
        }
    }
    
    // 비주얼라이저 색상 변경 (localStorage 저장 + 즉시 반영)
    // 비주얼라이저 ON/OFF (펜닐님 요청 v5.8.2d) — app.js와 동일 패턴
    _setVisEnabled(enabled) {
        this._visEnabled = !!enabled;
        try { localStorage.setItem('fap_vis_enabled', this._visEnabled ? '1' : '0'); } catch(e) {}
        if (this.$ && this.$.root) this.$.root.classList.toggle('fap-vis-off', !this._visEnabled);
        if (this._visEnabled && !this._visInitialized && !this._visFailed) {
            try { this._initVisualizer(); } catch(e) {}
        }
    }

    _applyVisColor(colorId) {
        if (!this._visColors.find(c => c.id === colorId)) colorId = 'default';
        this._currentVisColor = colorId;
        try { localStorage.setItem('fap_vis_color', colorId); } catch(e) {}
        // 캐시된 그라디언트/피크 색상 폐기 (다음 draw에서 재생성)
        this._visCachedGradient = null;
        this._visCachedGradientKey = '';
        this._visPeakColor = null;
    }
    
    _applySkin(skinId) {
        try { if (this._fapFitControls) requestAnimationFrame(() => this._fapFitControls()); } catch (e) {}   // ★ (2026-09-26) 스킨마다 버튼 크기·간격이 달라 다시 잰다
        if (!this.$) return;
        const root = this.$.root;
        if (!root) return;
        
        // 이전 스킨 장식 요소 제거
        this._removeSkinDecorations();
        
        // 이전 skin 클래스 제거
        this._skins.forEach(s => root.classList.remove('fap-skin-' + s.id));
        
        // 새 스킨 클래스 추가
        if (skinId !== 'default') {
            root.classList.add('fap-skin-' + skinId);
        }
        
        // 스킨별 추가 HTML 요소 삽입
        this._addSkinDecorations(skinId);
        
        // localStorage 저장
        this._currentSkin = skinId;
        try { localStorage.setItem('fap_skin', skinId); } catch(e) {}
        
        // 스킨 전환으로 canvas 크기가 변경될 수 있으므로 비주얼라이저 resize
        // (ap-fixed: display:none → default: display:block 복귀 시 필수)
        if (this._visResizeHandler) {
            // 다음 프레임에서 레이아웃 안정화 후 resize
            requestAnimationFrame(() => {
                if (!this._destroyed && this._visResizeHandler) {
                    this._visResizeHandler();
                }
            });
        }
        
        // 스킨 전환 시 현재 트랙 커버 + 마퀴 재적용
        // (ap-fixed로 전환하면 fap-ap-cover-big이 새로 생기고, 영역 크기도 바뀌므로 재체크 필요)
        if (this.playlist.length && typeof this.currentIndex === 'number') {
            const currentTrack = this.playlist[this.currentIndex];
            if (currentTrack) {
                // 커버 재적용 (작은/큰 커버 모두)
                this._updateTrackCover(currentTrack);
                
                // 재생 중일 때만 마퀴 재체크 (재생 중 아니면 textContent 상태)
                if (!this.audio.paused) {
                    // 상단 제목 마퀴 재설정 (레이아웃 안정화 위해 2프레임 대기)
                    requestAnimationFrame(() => {
                        requestAnimationFrame(() => {
                            if (!this._destroyed) this._setMarqueeTitle(currentTrack.name);
                        });
                    });
                    // 플레이리스트 재생 중 항목 마퀴 재설정 (가상 스크롤이 재렌더 후)
                    setTimeout(() => {
                        if (this._destroyed) return;
                        const activeItem = this.container.querySelector('.fap-pl-item.playing .fap-pl-name');
                        if (activeItem) this._setPlMarquee(activeItem);
                    }, 100);
                }
            }
        }
    }
    
    _removeSkinDecorations() {
        if (!this.$) return;
        const root = this.$.root;
        if (!root) return;
        root.querySelectorAll('.fap-skin-decoration').forEach(el => el.remove());
    }
    
    _addSkinDecorations(skinId) {
        if (!this.$) return;
        const root = this.$.root;
        if (!root) return;
        
        // 각 스킨별 고유 장식 요소 삽입
        switch (skinId) {
            case 'cassette':
                // 카세트: 상단 라벨 + 릴 2개가 있는 창
                this._injectDecoration('beforebegin-fap-now', `
                    <div class="fap-skin-decoration fap-cass-window">
                        <div class="fap-cass-reel"></div>
                        <div class="fap-cass-center">
                            <div>TDK-60</div>
                            <div>NORMAL POSITION</div>
                        </div>
                        <div class="fap-cass-reel"></div>
                    </div>
                `);
                break;
                
            case 'terminal':
                // 터미널: 타이틀바 (macOS 스타일 dot 3개)
                this._injectDecoration('prepend', `
                    <div class="fap-skin-decoration fap-term-titlebar">
                        <span class="fap-term-dot r"></span>
                        <span class="fap-term-dot y"></span>
                        <span class="fap-term-dot g"></span>
                        <span class="fap-term-title">user@player:~/music</span>
                    </div>
                `);
                // 하단 프롬프트
                this._injectDecoration('append', `
                    <div class="fap-skin-decoration fap-term-prompt">
                        <span class="fap-term-p">$</span> play --now<span class="fap-term-cursor"></span>
                    </div>
                `);
                break;
                
            case 'ap-fixed': {
                // APlayer Fixed: 큰 앨범 커버만 (가사 없음)
                const coverSrc = this.cover || '';
                const coverHtml = coverSrc
                    ? `<img src="${this._esc(coverSrc)}" alt="" draggable="false">`
                    : `<span class="fap-ap-cover-icon">🎵</span>`;
                this._injectDecoration('after-now', `
                    <div class="fap-skin-decoration fap-ap-cover-big">
                        ${coverHtml}
                    </div>
                `);
                break;
            }
        }
    }
    
    _injectDecoration(position, html) {
        if (!this.$) return;
        const root = this.$.root;
        if (!root) return;
        const temp = document.createElement('div');
        temp.innerHTML = html.trim();
        const el = temp.firstChild;
        if (!el) return;
        
        switch (position) {
            case 'prepend': {
                // 스킨 셀렉터 다음에 삽입 (즉 요소 맨 앞쪽)
                const selectorEl = root.querySelector('.fap-skin-selector');
                if (selectorEl && selectorEl.nextSibling) {
                    root.insertBefore(el, selectorEl.nextSibling);
                } else {
                    root.insertBefore(el, root.firstChild);
                }
                break;
            }
            case 'append':
                root.appendChild(el);
                break;
            case 'beforebegin-fap-now': {
                // fap-now 바로 앞에 삽입 (카세트 릴 창)
                const now = root.querySelector('.fap-now');
                if (now) root.insertBefore(el, now);
                break;
            }
            case 'after-seek': {
                // seek bar 다음에 삽입
                const seek = root.querySelector('.fap-seek');
                if (seek && seek.nextSibling) root.insertBefore(el, seek.nextSibling);
                else if (seek) seek.parentNode.appendChild(el);
                break;
            }
            case 'after-now': {
                // fap-now 직후에 삽입 (헤더 바로 아래 큰 커버)
                const nowAfter = root.querySelector('.fap-now');
                if (nowAfter && nowAfter.nextSibling) root.insertBefore(el, nowAfter.nextSibling);
                else if (nowAfter) nowAfter.parentNode.appendChild(el);
                break;
            }
            case 'before-seek': {
                // seek bar 직전에 삽입 (커버와 seek 사이 가사 영역)
                const seekBefore = root.querySelector('.fap-seek');
                if (seekBefore) seekBefore.parentNode.insertBefore(el, seekBefore);
                break;
            }
        }
    }

    // ── Event Bindings ──
    _bind() {
        const a = this.audio;
        // Play/Pause
        this.$.btnPlay.addEventListener('click', () => this.togglePlay());
        // Prev/Next
        this.$.btnPrev.addEventListener('click', () => this.prev());
        this.$.btnNext.addEventListener('click', () => this.next());
        // Loop
        this.$.btnLoop.addEventListener('click', () => {
            if (this.loop === 'all') this.loop = 'one';
            else if (this.loop === 'one') this.loop = 'none';
            else this.loop = 'all';
            this._updateLoopUI();
            this._saveLoopPref();  // ★ localStorage 저장
        });
        // ★ 구간 반복 A-B (한 버튼 3단계: A 지정 → B 지정 → 해제)
        if (this.$.btnAb) {
            this.$.btnAb.addEventListener('click', () => this._cycleAb());
        }
        // ★ 가사 모달 (v5.8.1c — 옵션 A)
        if (this.$.btnLyrics) {
            this.$.btnLyrics.addEventListener('click', () => this._openLyricsModal());
        }
        if (this.$.lyricsModalClose) {
            this.$.lyricsModalClose.addEventListener('click', () => this._closeLyricsModal());
        }
        // ★ overlay 클릭 시 가사 모달 안 닫힘 (펜닐님 결정 v5.8.1c)
        //    다른 모달과 일관되게 외부 클릭으로 안 닫히도록 (X 버튼 또는 Esc로만 닫기)
        if (this.$.lyricsModalOverlay) {
            this.$.lyricsModalOverlay.addEventListener('click', (e) => {
                e.stopPropagation();
            });
        }
        // 모달 콘텐츠 영역 클릭도 mp3 모달로 전파 차단
        if (this.$.lyricsModal) {
            this.$.lyricsModal.addEventListener('click', (e) => {
                e.stopPropagation();
            });
        }
        // Shuffle
        this.$.btnShuffle.addEventListener('click', () => {
            this.shuffle = !this.shuffle;
            this.$.btnShuffle.classList.toggle('active', this.shuffle);
            if (this.shuffle) { this._buildShuffleOrder(); this._shufflePlayed = new Set(); this._saveShuffleOrder(); }  // ★ 새 셔플 = 새 순서 + 진행 초기화 + 저장
            this._saveShufflePref();  // ★ localStorage 저장
        });
        // Volume button (mute toggle)
        this.$.btnVol.addEventListener('click', () => {
            // ★ (2026-09-26) iOS: 볼륨 값은 바꿀 수 없으므로(audio.volume 읽기 전용) 음소거만 켜고 끈다. iOS 는 시각화(Web Audio)를
            //   쓰지 않아(_initVisualizer 가 바로 끝남) audio.muted 로 소리가 확실히 꺼진다. 그 밖의 기기는 종전 그대로(볼륨 0 ↔ 이전 볼륨).
            if (this._isIOS) { this.audio.muted = !this.audio.muted; this._updateVolUI(); return; }
            if (this._getVolume() > 0) { this._prevVolume = this._getVolume(); this._setVolume(0); }
            else { this._setVolume(this._prevVolume || 0.8); }
            this._updateVolUI();
            this._showVolumeToast();
            this._saveVolumePref();
        });
        // Volume bar drag
        this._bindDrag(this.$.volBar, '_draggingVol', (ratio) => {
            this._setVolume(ratio);
            this._updateVolUI();
            this._showVolumeToast();
            this._saveVolumePref();
        });
        // ★ (2026-10-24) PC 마우스로 볼륨 막대를 끌거나 음소거 버튼을 누른 뒤, 마우스를 치워도 볼륨 창이 안 닫히던 것(펜닐 제보) —
        //   누른 요소(막대 tabindex=-1·음소거 버튼)에 포커스가 남아 CSS :focus-within 이 창을 계속 열어 두었다(다른 곳을 눌러야 닫힘).
        //   마우스(pointerType 'mouse')로 누른 경우에만, 손을 뗀 뒤(막대 밖에서 떼도) 그 포커스를 풀어 :hover 기준(떠나면 잠시 뒤 닫힘)으로 되돌린다.
        //   끄는 동안은 포커스가 그대로라 창이 열려 있고, 터치(안드로이드 — 누르면 열린 채 유지)·키보드(Tab)는 종전 그대로. ↑↓ 볼륨은 포커스와 무관.
        const _volWrapEl = this.$.volBar && this.$.volBar.closest('.fap-volume');
        if (_volWrapEl && window.PointerEvent) {
            _volWrapEl.addEventListener('pointerdown', (e) => {
                if (e.pointerType !== 'mouse') return;
                document.addEventListener('pointerup', () => {
                    setTimeout(() => {   // click(음소거) 처리 뒤에 풀기
                        const ae = document.activeElement;
                        if (ae && ae !== document.body && _volWrapEl.contains(ae) && typeof ae.blur === 'function') ae.blur();
                    }, 0);
                }, { once: true, capture: true });
            });
        }
        // Seek bar drag
        this._bindDrag(this.$.seekBar, '_draggingSeek', (ratio) => {
            if (!a.duration) return;
            const pct = Math.max(0, Math.min(1, ratio));
            this.$.seekPlayed.style.width = (pct * 100) + '%';
            this.$.seekThumb.style.left = (pct * 100) + '%';
            this.$.curTime.textContent = this._fmt(pct * a.duration);
        }, (ratio) => {
            if (!a.duration) return;
            a.currentTime = Math.max(0, Math.min(a.duration, ratio * a.duration));
        });
        // Audio events
        a.addEventListener('timeupdate', () => {
            if (this._draggingSeek || !a.duration) return;
            // ★ 구간 반복: B를 넘으면 A로 되돌림 (timeupdate 주기가 약 250ms라 그만큼 오차 있음)
            if (this._abB !== null && this._abA !== null && a.currentTime >= this._abB) {
                a.currentTime = this._abA;
            }
            const pct = a.currentTime / a.duration;
            this.$.seekPlayed.style.width = (pct * 100) + '%';
            this.$.seekThumb.style.left = (pct * 100) + '%';
            this.$.curTime.textContent = this._fmt(a.currentTime);
            // 동기화 가사 활성 라인 갱신
            // 가사 갱신: synced=true → 활성 라인 변경 / synced=false → 자동 스크롤만
            if (this._lyrics) this._updateLyricsActiveLine();
        });
        a.addEventListener('loadedmetadata', () => {
            this.$.durTime.textContent = this._fmt(a.duration);
            this._updateTrackMeta();
            // ★ duration이 확정된 시점에 구간 반복 마커 위치 재계산
            //   (메타데이터 로드 전에 A를 찍으면 duration이 없어 눈금을 못 그리므로 여기서 반영)
            this._updateAbUI();
            
            // ★ 재생 시 duration 자동 캐시 (FTP 등 사전 측정 실패한 곡 대비)
            // 플레이리스트에 duration 표시 + 서버 캐시에 저장
            if (a.duration && isFinite(a.duration) && a.duration > 0) {
                const i = this.currentIndex;
                const track = this.playlist[i];
                if (track && !this._vsDurations[i]) {
                    this._vsDurations[i] = this._fmt(a.duration);
                    // 화면에 보이면 즉시 업데이트
                    const li = this.$.plList.querySelector(`.fap-pl-item[data-index="${i}"]`);
                    if (li) {
                        const durEl = li.querySelector('.fap-pl-dur');
                        if (durEl) durEl.textContent = this._vsDurations[i];
                    }
                    // 원격 스토리지면 서버에 캐시 저장
                    if (this._isRemote && this._saveEndpoint && this._serverFileMeta) {
                        const meta = this._serverFileMeta[track.fullName];
                        if (meta && typeof App !== 'undefined' && App.api) {
                            App.api('save_audio_durations', {
                                storage_id: this._saveStorageId || 0,
                                items: [{
                                    path: meta.path,
                                    duration: Math.round(a.duration * 100) / 100,
                                    size: meta.size,
                                    mtime: meta.mtime,
                                }],
                            }, 'POST').catch(() => {});
                        }
                    }
                }
            }
        });
        a.addEventListener('progress', () => this._updateBuffered());
        a.addEventListener('ended', () => this._onEnded());
        a.addEventListener('play', () => {
            this._updatePlayUI(true);
            // 첫 재생 시 비주얼라이저 초기화 (autoplay policy 우회 위해 사용자 상호작용 후)
            if (!this._visInitialized && !this._visFailed) this._initVisualizer();
            this._startVisualizer();
            // 재생 중 세션 keepalive + 화면 자동 잠금 방지
            this._startMediaKeepalive();
            this._acquireWakeLock();
            // ★ (2026-10-08) 다른 탭·앱이 소리를 가져가 오디오 처리(시각화)가 멈춰 있었으면 되살린다(탐색기와 같음)
            this._resumeAudioCtx();
        });
        a.addEventListener('pause', () => {
            this._updatePlayUI(false);
            this._stopVisualizer();
            // 일시정지 시 keepalive/wake lock 해제
            this._stopMediaKeepalive();
            this._releaseWakeLock();
        });
        a.addEventListener('ended', () => {
            // 마지막 곡 종료 시 keepalive/wake lock 해제 (다음 곡이 자동 재생되면 play 이벤트가 다시 켬)
            this._stopMediaKeepalive();
            this._releaseWakeLock();
        });
        
        // 재생 에러 처리 (404, 네트워크 오류, 파일 손상 등)
        // 에러 발생 시 다음 트랙으로 자동 스킵 (사용자 경험 향상)
        // 무한 스킵 방지: 연속 에러 3회 이상 시 중단
        this._errorSkipCount = 0;
        a.addEventListener('error', () => {
            if (this._destroyed) return;
            // src 설정 안 됐거나 빈 문자열일 때는 무시 (destroy 시 src='' 설정 시 error 발생)
            if (!a.src || a.src === window.location.href) return;
            
            // 재생 관련 리소스 정리
            this._stopMediaKeepalive();
            this._releaseWakeLock();
            this._stopVisualizer();
            
            // ★ (2026-10-08) 재생하지 못한 이유를 곡 정보 줄에 알린다 — 종전엔 아무 표시 없이 멈추거나 다음 곡으로 넘어갔다.
            //   음악은 웹 플레이어(브라우저가 직접 재생)라 기기·브라우저가 못 여는 형식(예: 아이폰의 일부 ogg, 크롬의 ALAC m4a)이나 깨진 파일이면 여기로 온다.
            //   다음 곡을 불러오면 _updateTrackMeta 가 원래 정보로 되돌린다. 글자는 textContent 로만.
            try {
                if (this.$ && this.$.meta) {
                    const _tr = this.playlist[this.currentIndex];
                    const _nm = String((_tr && (_tr.fullName || _tr.path || _tr.name)) || '');
                    const _dot = _nm.lastIndexOf('.');
                    const _ex = String((_tr && _tr.ext) || ((_dot > 0 && _dot < _nm.length - 1) ? _nm.slice(_dot + 1) : '')).toLowerCase().replace(/[^a-z0-9]/g, '').slice(0, 8);
                    const _ko = (document.documentElement.lang || '').indexOf('ko') === 0 || String(navigator.language || '').indexOf('ko') === 0;
                    const _code = a.error ? a.error.code : 0;   // 3 = 디코딩 실패, 4 = 형식 미지원
                    this.$.meta.textContent = '⚠ ' + (_code === 2
                        ? (_ko ? '네트워크 오류로 재생하지 못했습니다' : 'Network error — could not play')
                        : (_ko ? '이 기기(브라우저)에서 재생할 수 없는 파일입니다' : "This device (browser) can't play this file")) + (_ex ? ' (.' + _ex + ')' : '');
                }
            } catch (eMeta) {}
            
            // 연속 에러 제한
            this._errorSkipCount++;
            if (this._errorSkipCount >= 3) {
                // 연속 3곡 이상 실패 → 더 스킵 시도 안 함 (전체 플레이리스트가 깨졌을 가능성)
                this._errorSkipCount = 0;
                return;
            }
            
            // 플레이리스트에 다른 곡이 있으면 다음으로 (없으면 그냥 정지)
            // 에러로 인한 자동 스킵이므로 다음 곡은 자동 재생
            if (this.playlist.length > 1) {
                const _errSeq = this._loadTrackSeq;   // ★ (2026-11-01 09:44, 38차 점검) 0.5초 안에 사용자가 다른 곡(또는 같은 곡)을 고르면 타이머가 그 곡을 건너뛰었음 —
                //   오류 때의 곡 불러오기 순번을 잡아 두고, 그 사이 새로 불러왔으면 넘기지 않음
                setTimeout(() => {
                    if (this._destroyed) return;
                    if (this._loadTrackSeq !== _errSeq) return;
                    // next 내부는 audio.paused로 autoplay 판단하는데
                    // 에러 상태는 paused=true이므로 수동으로 재생 시도
                    // ★ (2026-11-03 21:37, 52차 점검) ⏮ 로 온 곡이 재생 불가면 앞쪽으로 넘김 — 종전엔 늘 다음 곡이라 ⏮ 를 눌러도 그 곡을 지나 앞으로 못 갔음(03 → ⏮ → 02 오류 → 다시 03, 재현)
                    const _dir = this._loadDir === -1 ? -1 : 1;
                    let idx;
                    if (this.shuffle) {
                        const pos = this._shuffleOrder.indexOf(this.currentIndex);
                        const _sl = this._shuffleOrder.length;
                        idx = this._shuffleOrder[(pos + _dir + _sl) % _sl];
                    } else {
                        idx = (this.currentIndex + _dir + this.playlist.length) % this.playlist.length;
                    }
                    // autoplay=true로 강제 재생 시도 (에러 시엔 항상 다음 곡 재생)
                    this._skipDir = _dir;   // ★ 52차 — 연속으로 재생 못 하면 같은 방향 유지
                    this._loadTrack(idx, true);
                }, 500);  // 짧은 지연 후 다음 곡 (UX 고려)
            }
        });
        
        // 재생 성공적으로 시작되면 에러 카운터 리셋
        a.addEventListener('playing', () => {
            this._errorSkipCount = 0;
            this._skipDir = 0;   // ★ 52차 — 재생이 시작되면 넘김 방향 초기화
        });
        
        // 비주얼라이저 클릭/탭 → 모드 순환
        // (VU 모드 백라이트 토글은 SVG 오버레이 자체 버튼이 처리, 9th rev)
        if (this.$.visualizer) {
            this.$.visualizer.addEventListener('click', (e) => {
                e.stopPropagation();
                this._cycleVisualizerMode();
            });
        }
        // Playlist click
        this.$.plList.addEventListener('click', (e) => {
            const li = e.target.closest('.fap-pl-item');
            if (!li) return;
            const idx = parseInt(li.dataset.index, 10);
            if (idx === this.currentIndex && !this.audio.paused) return;
            this._loadTrack(idx, true);
        });
        // Media Session API (잠금화면/알림센터 컨트롤)
        if ('mediaSession' in navigator) {
            // ★ (2026-09-18) 핸들러를 **각각 독립적으로** 등록한다 (탐색기 app.js 와 같은 수정).
            //   [종전 결함] seekbackward·seekforward·seekto 가 한 try 안에 있어,
            //   앞의 하나가 예외를 던지면 seekto 까지 등록되지 않고 조용히 삼켜졌다.
            //   seekto 핸들러가 없으면 iOS 잠금화면 스크러버는 끌려도 적용되지 않는다.
            const _msHandlers = {
                play: () => { if (this.audio.paused) this.togglePlay(); }, // ★ (2026-11-12 09:49, 96차 펜닐 제보 MUS-1) 잠금화면 '재생'·'일시정지'를 요청대로 — 종전엔 둘 다 togglePlay(뒤집기)라 이미 멈춘 상태에서 '일시정지'가 오면 다시 재생, 재생 중 '재생'이 오면 멈췄음(재현, 원본부터). 지금 맞게 되는 경우는 결과 같음
                pause: () => { if (!this.audio.paused) this.togglePlay(); },
                previoustrack: () => this.prev(),
                nexttrack: () => this.next(),
                seekbackward: (details) => {
                    if (this._trkSwitching) return;   // ★ (2026-11-12 09:49, 96차 펜닐 제보 MUS-2) 곡을 넘기는 중(새 곡 길이를 받기 전)에 늦게 온 잠금화면 탐색은 버림 — 앞 곡 위치가 새 곡에 적용돼 다음 곡이 30초쯤부터 '이어 듣기'처럼 시작했음(재현, 원본부터). 음악은 늘 처음부터
                    this.audio.currentTime = Math.max(0, this.audio.currentTime - ((details && details.seekOffset) || 10));
                },
                seekforward: (details) => {
                    if (this._trkSwitching) return;   // ★ (2026-11-12 09:49, 96차 펜닐 제보 MUS-2) 곡을 넘기는 중(새 곡 길이를 받기 전)에 늦게 온 잠금화면 탐색은 버림 — 앞 곡 위치가 새 곡에 적용돼 다음 곡이 30초쯤부터 '이어 듣기'처럼 시작했음(재현, 원본부터). 음악은 늘 처음부터
                    // ★ (2026-11-01 01:05, 35차 전체 점검) 길이를 아직 모를 때(NaN) '|| 0' 이 상한 0 이 되어 처음으로 튀었다 — 메인(app.js 2026-10-12)과 같게 길이가 유한할 때만 상한
                    const _adur = this.audio.duration;
                    const _atgt = this.audio.currentTime + ((details && details.seekOffset) || 10);
                    this.audio.currentTime = (isFinite(_adur) && _adur > 0) ? Math.min(_adur, _atgt) : _atgt;
                },
                seekto: (details) => {
                    if (this._trkSwitching) return;   // ★ (2026-11-12 09:49, 96차 펜닐 제보 MUS-2) 곡을 넘기는 중(새 곡 길이를 받기 전)에 늦게 온 잠금화면 탐색은 버림 — 앞 곡 위치가 새 곡에 적용돼 다음 곡이 30초쯤부터 '이어 듣기'처럼 시작했음(재현, 원본부터). 음악은 늘 처음부터
                    if (!details || details.seekTime == null) return;
                    // ★ (2026-09-23) 끝까지 끌면 '곡이 끝난 것'으로 처리한다 (탐색기 app.js 와 같은 이유).
                    //   iOS 가 곡 길이를 처음에 틀리게 계산하면 '끝'으로 보이는 곳이 실제 끝이 아니어서
                    //   다음 곡으로 넘어가지 않는다. 끝 0.5초 이내면 자연스러운 곡 끝 처리(_onEnded)를 부른다.
                    {
                        const _d = this.audio.duration;
                        if (_d && isFinite(_d) && details.seekTime >= _d - 0.5) {
                            const _idxBefore = this.currentIndex;
                            const _abOn = (this._abA !== null && this._abB !== null);
                            const _mode = this.loop;
                            this._onEnded();
                            const _stayed = !_abOn && _mode !== 'one' && _mode !== 'all'
                                            && this.currentIndex === _idxBefore;
                            if (_stayed) {
                                try { this.audio.currentTime = details.seekTime; } catch (e) {}
                            }
                            return;
                        }
                    }
                    // ★ (2026-09-17) 탐색 직후 1.5초는 timeupdate 발 갱신을 건너뛰고,
                    //   새 위치를 곧바로 알려 잠금화면과 앱의 인식을 맞춘다.
                    this._psSuppressUntil = Date.now() + 1500;
                    this.audio.currentTime = details.seekTime;
                    try {
                        if (this.audio.duration && isFinite(this.audio.duration)) {
                            navigator.mediaSession.setPositionState({
                                duration: this.audio.duration,
                                playbackRate: this.audio.playbackRate || 1,
                                position: Math.min(details.seekTime, this.audio.duration)
                            });
                        }
                    } catch (e) {}
                }
            };
            Object.keys(_msHandlers).forEach((_act) => {
                try { navigator.mediaSession.setActionHandler(_act, _msHandlers[_act]); } catch (e) {}
            });
            // positionState 업데이트
            // ★ (2026-09-17) 종전에는 timeupdate 마다(초당 4회쯤) 제한 없이 호출했다.
            //   그러면 사용자가 잠금화면 스크러버를 끄는 동안에도 앱이 현재 위치를 계속 보고해
            //   드래그가 되돌아간다(iOS 27 증상). 명세도 위치가 **불연속으로 바뀔 때** 부르라고 한다.
            //   ①평상시 1초 1회로 제한 ②탐색 직후 1.5초는 건너뜀.
            a.addEventListener('timeupdate', () => {
                if (!a.duration || !isFinite(a.duration)) return;
                const _now = Date.now();
                if (this._psSuppressUntil && _now < this._psSuppressUntil) return;
                if (this._psLastAt && _now - this._psLastAt < 1000) return;
                this._psLastAt = _now;
                try {
                    navigator.mediaSession.setPositionState({
                        duration: a.duration,
                        playbackRate: a.playbackRate || 1,
                        position: Math.min(a.currentTime, a.duration)
                    });
                } catch(e) {}
            });
            // ★ (2026-09-22) positionState 즉시 갱신 — 탐색기(app.js)와 같은 이유.
            //   화면이 꺼지면 iOS 가 timeupdate 를 멈춰 positionState 가 낡는다. 확실히 발생하는
            //   이벤트(화면 꺼짐·재생 시작·탐색 완료·길이 확정)에서 throttle 을 건너뛰고 갱신한다.
            const _psNow = () => {
                if (!a.duration || !isFinite(a.duration)) return;
                try {
                    navigator.mediaSession.setPositionState({
                        duration: a.duration,
                        playbackRate: a.playbackRate || 1,
                        position: Math.min(a.currentTime, a.duration)
                    });
                    this._psLastAt = Date.now();
                } catch (e) {}
            };
            ['playing', 'seeked', 'loadedmetadata', 'durationchange'].forEach((_ev) => {
                a.addEventListener(_ev, _psNow);
            });
            this._psOnHidden = () => { if (document.hidden) _psNow(); };
            document.addEventListener('visibilitychange', this._psOnHidden);
            
            // ★ BF Cache 복원 시 MediaMetadata 재설정 (z_music/simple_mp3_player 참조)
            // iOS Safari에서 뒤로가기로 페이지 복원 시 MediaMetadata가 날아감 → 썸네일 사라짐
            this._pageshowHandler = (event) => {
                if (this._destroyed) return;
                if (event.persisted) {
                    // BF Cache에서 복원된 경우
                    const track = this.playlist[this.currentIndex];
                    if (track) {
                        this._updateMediaSession(track);
                        try {
                            navigator.mediaSession.playbackState = a.paused ? 'paused' : 'playing';
                        } catch(e) {}
                    }
                }
            };
            window.addEventListener('pageshow', this._pageshowHandler);
            
            // ★ visibilitychange 시 MediaMetadata 재설정 (iOS Safari 썸네일 사라짐 방지)
            // 탭 전환/복귀 시 iOS가 MediaMetadata를 지우는 경우가 있어서 복귀할 때 재설정
            this._mediaSessionVisHandler = () => {
                if (this._destroyed) return;
                // ★ (2026-10-31 13:35, 34차 후속 개선) 탭 복귀 때 AudioContext 되살리기가 빠져 있었다(2026-10-08 이식 때 누락) → app.js 와 같게 복귀 시 _resumeAudioCtx 호출.
                if (!document.hidden) this._resumeAudioCtx();
                if (!document.hidden) {
                    // 복귀: 500ms 지연 후 재설정 (iOS Safari가 처리할 시간 확보)
                    setTimeout(() => {
                        if (this._destroyed) return;
                        const track = this.playlist[this.currentIndex];
                        if (track) {
                            const _resync = () => {
                            // ★ (2026-12-08 09:17, 461차) 복귀 때는 값이 같아도 새로 설정(force) — 사람이 화면을 보고 있는 때라 깜빡임 걱정이 없다.
                            this._updateMediaSession(track, true);
                            try {
                                navigator.mediaSession.playbackState = a.paused ? 'paused' : 'playing';
                            } catch(e) {}
                            };
                            // ★ (2026-12-11 10:59, 521차) 아이폰은 표지 주소를 바꿔 다시 넣는다 — _msVisNewArt 주석(app.js 와 같은 코드)
                            if (!this._msVisNewArt(track, _resync)) _resync();
                        }
                    }, 500);
                }
            };
            document.addEventListener('visibilitychange', this._mediaSessionVisHandler);
        }
    }

    // ── Drag helper (seek & volume) ──
    _bindDrag(barEl, flagProp, onMove, onEnd) {
        const getR = (e) => {
            const r = barEl.getBoundingClientRect();
            const x = (e.touches && e.touches[0]) ? e.touches[0].clientX
                     : (e.changedTouches && e.changedTouches[0]) ? e.changedTouches[0].clientX
                     : e.clientX;
            return (x - r.left) / (r.width || 1);
        };
        const move = (e) => { e.preventDefault(); onMove(getR(e)); };
        const up = (e) => {
            this[flagProp] = false;
            const ratio = getR(e);
            onMove(ratio);
            if (onEnd) onEnd(ratio);
            document.removeEventListener('mousemove', move);
            document.removeEventListener('mouseup', up);
            document.removeEventListener('touchmove', move);
            document.removeEventListener('touchend', up);
        };
        barEl.addEventListener('mousedown', (e) => {
            this[flagProp] = true;
            onMove(getR(e));
            document.addEventListener('mousemove', move);
            document.addEventListener('mouseup', up);
        });
        barEl.addEventListener('touchstart', (e) => {
            this[flagProp] = true;
            onMove(getR(e));
            document.addEventListener('touchmove', move, { passive: false });
            document.addEventListener('touchend', up);
        }, { passive: false });
    }

    // ── Track loading ──
    _loadTrack(idx, autoplay) {
        // ★ (2026-11-03 22:06, 52차 재검토) 넘김 방향을 이 곡의 값으로 옮기고 바로 비움 — 종전엔 재생이 시작돼야만 지워져, 멈춘 채 ⏮ 를 누른 뒤 목록에서 재생 못 하는 곡을 고르면 앞 곡으로 넘어갔음(검토 재현)
        this._loadDir = this._skipDir === -1 ? -1 : 1; this._skipDir = 0;
        if (idx < 0 || idx >= this.playlist.length) return;
        this._loadTrackSeq = (this._loadTrackSeq || 0) + 1;   // ★ (2026-11-01 09:44, 38차 점검) 곡 불러오기 순번(오류 뒤 자동 넘김이 사용자가 고른 곡을 건너뛰지 않게)
        this.currentIndex = idx;
        // ★ (2026-09-17) positionState 의 throttle·억제창을 곡 전환 시 초기화한다.
        //   스크러버를 끝까지 끌어 다음 곡으로 넘어갈 때, 탐색 억제창(1.5초)이 남아 있으면
        //   새 곡의 위치·길이가 잠금화면에 늦게 반영된다(옛 곡 정보가 잠깐 보임).
        this._psSuppressUntil = 0;
        this._psLastAt = 0;
        this._clearAb();  // ★ 구간 반복은 곡 단위 — 곡이 바뀌면 해제
        this._markShufflePlayed(idx);  // ★ 셔플 진행 추적 (전곡 소진 시 자동 재셔플)
        const track = this.playlist[idx];
        // ★ [HLS_DIAG] 음악 공유 폴더 트랙 로드
        if (window._diagLog) {
            window._diagLog('share_audio_load_track', {
                idx: idx,
                name: track.name,
                autoplay: !!autoplay,
                hasLyricsApi: !!track.lyricsApiUrl,
                hasCoverApi: !!track.coverApiUrl,
                playlistLength: this.playlist.length
            });
        }
        this._trkSwitching = true;   // ★ (2026-11-12 09:49, 96차 펜닐 제보 MUS-2) 위 탐색 버림 표시 — 새 곡 길이를 받으면(또는 3초 뒤) 풂
        { const _au = this.audio; const _clr = () => { this._trkSwitching = false; }; _au.addEventListener('loadedmetadata', _clr, { once: true }); clearTimeout(this._trkSwitchT); this._trkSwitchT = setTimeout(_clr, 3000); }
        this.audio.src = track.url;
        // 재생 중이면 마퀴, 아니면 일반 텍스트
        if (!this.audio.paused || autoplay) {
            this._setMarqueeTitle(track.name);
        } else {
            this.$.title.classList.remove('fap-marquee');
            this.$.title.textContent = track.name;
        }
        this.$.seekPlayed.style.width = '0%';
        this.$.seekThumb.style.left = '0%';
        this.$.seekLoaded.style.width = '0%';
        this.$.curTime.textContent = '0:00';
        this.$.durTime.textContent = '0:00';
        // 트랙 메타 정보 업데이트 (서버 캐시가 있으면 즉시, 없으면 loadedmetadata 대기)
        this._updateTrackMeta();
        // 트랙 커버 업데이트 (ID3 우선, 폴더 이미지 fallback)
        this._updateTrackCover(track);
        // Update playlist active (virtual scroll)
        this._vsUpdateActive();
        this._vsRender();
        // Scroll active into view
        this._vsScrollToIndex(idx);
        // ★ Media Session은 재생을 시작하기 '전에' 설정한다.
        //   브라우저는 재생이 시작되는 순간 미디어 세션을 활성화하는데, 그 시점에 metadata가
        //   비어 있거나(첫 재생) 이전 트랙 것이면 잠금화면·알림 카드에 우리 정보가 실리지 못한다.
        //   그러면 다른 탭(예: 재생하다 멈춘 동영상 사이트)이 카드를 계속 쥐고 있어
        //   커버가 안 뜨거나 그 사이트 정보가 표시되는 문제가 생긴다. (모바일에서 특히 두드러짐)
        //   artwork는 이 시점에 이전 트랙 것이 남을 수 있으나,
        //   _updateTrackCover의 비동기 콜백에서 다시 호출되어 확정됨 (iOS Safari 대응)
        this._updateMediaSession(track);
        if (autoplay) {
            this.audio.play().catch(() => {});
        }
        if (this.onTrackChange) this.onTrackChange(idx);
        // 가사 로드 (LRC > USLT > TXT) — 비동기, 실패해도 무시
        this._loadLyrics(track);
    }
    
    // ── 가사 (LRC + USLT + TXT) ──
    
    /**
     * 가사 모달 열기 (v5.8.1c — 옵션 A)
     * - 정적 가사: 전체 텍스트 정적 표시 (사용자가 스크롤)
     * - 동기화 가사: 활성 라인 표시 (LRC) — 모달에서도 동기화 표시
     */
    _openLyricsModal() {
        if (!this.$.lyricsModal || !this._lyrics) return;
        // ★ display = '' 먼저 (v5.8.1c) — _renderLyricsModalContent에서 scrollTop/clientHeight 계산하려면
        //    모달이 보여야 정확한 값이 나옴. display: none 상태에선 clientHeight=0, scrollTop도 동작 불안정
        this.$.lyricsModal.style.display = '';
        // ★ 헤더 드래그 위치 초기화 (PC만, 매번 열 때 가운데로 복귀)
        //    이전 드래그 시 position:fixed/margin:0 등이 남아있을 수 있어 모두 리셋
        //    렌더 전에 위치 리셋해야 활성라인 scrollTop 계산 시 정확한 위치
        const _content = this.$.lyricsModal.querySelector('.fap-lyrics-modal-content');
        if (_content) {
            _content.style.position = '';
            _content.style.left = '';
            _content.style.top = '';
            _content.style.margin = '';
            _content.style.transform = '';
            _content.style.transition = '';
        }
        // 렌더 + 활성라인 표시 + 스크롤 위치 설정
        this._renderLyricsModalContent();
        // 다음 프레임에 보이는 클래스 추가 → CSS transition 작동
        requestAnimationFrame(() => {
            this.$.lyricsModal.classList.add('fap-lyrics-modal-open');
        });
        this._bindLyricsModalDrag();
    }
    
    /**
     * 가사 모달 헤더 드래그 (PC만, 모바일은 풀스크린이라 불필요)
     */
    _bindLyricsModalDrag() {
        if (this._lyricsModalDragBound) return;
        this._lyricsModalDragBound = true;
        
        const modal = this.$.lyricsModal;
        const content = modal?.querySelector('.fap-lyrics-modal-content');
        const header = modal?.querySelector('.fap-lyrics-modal-header');
        if (!modal || !content || !header) return;
        
        let isDragging = false;
        let startX = 0, startY = 0;
        let startLeft = 0, startTop = 0;
        
        const onDown = (e) => {
            // 모바일은 풀스크린이라 드래그 비활성화
            if (window.innerWidth <= 768) return;
            // 닫기 버튼 클릭 시는 드래그 안 함
            if (e.target.closest('.fap-lyrics-modal-close')) return;
            
            isDragging = true;
            const rect = content.getBoundingClientRect();
            startLeft = rect.left;
            startTop = rect.top;
            startX = e.clientX;
            startY = e.clientY;
            
            // 드래그 중 transition 비활성화 (부드럽지만 즉시 따라가게)
            content.style.transition = 'none';
            // fixed 위치로 전환 (.fap-lyrics-modal의 flex 가운데 정렬에서 분리)
            content.style.position = 'fixed';
            content.style.left = startLeft + 'px';
            content.style.top = startTop + 'px';
            content.style.margin = '0';
            content.style.transform = 'none';
            
            e.preventDefault();
        };
        
        const onMove = (e) => {
            if (!isDragging) return;
            const dx = e.clientX - startX;
            const dy = e.clientY - startY;
            let newLeft = startLeft + dx;
            let newTop = startTop + dy;
            // 화면 밖으로 너무 나가지 않게 (헤더 일부는 항상 보이게)
            const minLeft = -content.offsetWidth + 100;  // 100px 보장
            const maxLeft = window.innerWidth - 100;
            const minTop = 0;
            const maxTop = window.innerHeight - 60;       // 헤더만큼은 보이게
            newLeft = Math.max(minLeft, Math.min(maxLeft, newLeft));
            newTop = Math.max(minTop, Math.min(maxTop, newTop));
            content.style.left = newLeft + 'px';
            content.style.top = newTop + 'px';
        };
        
        const onUp = () => {
            if (!isDragging) return;
            isDragging = false;
            content.style.transition = '';  // transition 복원
        };
        
        header.addEventListener('mousedown', onDown);
        document.addEventListener('mousemove', onMove);
        document.addEventListener('mouseup', onUp);
        
        // 핸들러 참조 저장 (destroy 시 정리)
        this._lyricsModalDragHandlers = { onMove, onUp };
    }
    
    /**
     * 가사 모달 닫기
     */
    _closeLyricsModal() {
        if (!this.$.lyricsModal) return;
        this.$.lyricsModal.classList.remove('fap-lyrics-modal-open');
        // transition 끝나면 display:none
        setTimeout(() => {
            if (this.$.lyricsModal && !this.$.lyricsModal.classList.contains('fap-lyrics-modal-open')) {
                this.$.lyricsModal.style.display = 'none';
            }
        }, 200);
    }
    
    /**
     * 가사 모달 내용 렌더 (트랙 변경 시 갱신)
     */
    _renderLyricsModalContent() {
        if (!this.$.lyricsModalText || !this._lyrics) return;
        
        // 트랙 정보 표시 — 헤더 우측 상단에 노래 제목/아티스트
        if (this.$.lyricsModalTrack) {
            const track = this.playlist?.[this.currentIndex];
            if (track) {
                const title = track.title || track.name || '';
                const artist = track.artist || '';
                if (artist) {
                    this.$.lyricsModalTrack.textContent = title + ' — ' + artist;
                } else {
                    this.$.lyricsModalTrack.textContent = title;
                }
            } else {
                this.$.lyricsModalTrack.textContent = '';
            }
        }
        
        // 가사 라인 렌더 (인라인과 동일 클래스 → CSS 동기화 활성 라인 작동)
        const html = this._lyrics.map((line, idx) => {
            const text = this._esc(line.text || '');
            const empty = !text;
            return `<div class="fap-lyrics-modal-line${empty ? ' fap-lyrics-empty' : ''}" data-idx="${idx}">${text || '&nbsp;'}</div>`;
        }).join('');
        
        this.$.lyricsModalText.innerHTML = html;
        this.$.lyricsModalText.setAttribute('data-synced', this._lyricsSynced ? 'true' : 'false');
        // 모달 스크롤 위치 리셋
        this.$.lyricsModalText.scrollTop = 0;
        
        // ★ 모달 열 때 현재 활성라인 즉시 표시 (v5.8.1c — 다음 timeupdate 기다리지 않음)
        //    이전엔 _updateLyricsActiveLine이 _lyricsActiveLine 변경 안 됐으면 early return해서
        //    모달이 처음 열렸을 때 활성라인이 다음 줄 진행될 때까지 표시 안 됐음
        if (this._lyricsSynced && this._lyricsActiveLine >= 0) {
            const modalLines = this.$.lyricsModalText.querySelectorAll('.fap-lyrics-modal-line');
            const activeIdx = this._lyricsActiveLine;
            if (modalLines[activeIdx]) {
                modalLines[activeIdx].classList.add('fap-lyrics-active');
                if (activeIdx > 0 && modalLines[activeIdx - 1]) {
                    modalLines[activeIdx - 1].classList.add('fap-lyrics-prev');
                }
                if (activeIdx + 1 < modalLines.length && modalLines[activeIdx + 1]) {
                    modalLines[activeIdx + 1].classList.add('fap-lyrics-next');
                }
                // 활성 라인을 모달 가운데로 (수동 scrollTop — _updateLyricsActiveLine과 동일 패턴)
                // ※ scrollIntoView는 페이지 ancestor도 스크롤시킬 위험 있어 사용 안 함
                const modalEl = this.$.lyricsModalText;
                const lineEl = modalLines[activeIdx];
                const targetTop = lineEl.offsetTop - modalEl.clientHeight / 2 + lineEl.offsetHeight / 2;
                modalEl.scrollTop = Math.max(0, targetTop);
            }
        }
    }
    
    /**
     * 트랙의 가사 로드 — track.lyricsApiUrl이 있으면 fetch
     * 응답 형식: { source: 'lrc'|'uslt'|'txt', synced: bool, text: string, language?: string }
     */
    // ★ (2026-09-26) 가사 불러오기를 감싼다 — 원래 본문(_loadLyricsInner)은 그대로. 곡을 넘기는 순간 가사 아이콘이 보이고 있었으면 확인이 끝날 때까지
    //   보이는 모습 그대로 유지(fap-lyrics-keep, 눌리지는 않음)하고, 결과가 나오면 한 번만 바뀐다 — 원래 코드는 불러오기 시작에 아이콘을 숨겨
    //   가사가 있는 곡에서도 스피커가 잠깐 당겨졌다 돌아왔다(펜닐 요청). 곡을 빨리 넘겨 옛 요청이 늦게 끝나도 순번(_lyricsLoadToken — 첫 await 전에
    //   올라감)이 달라 새 요청의 표시를 건드리지 않고, 새 요청이 시작될 때 표시를 그 요청 기준으로 다시 정하므로 표시가 남지 않는다.
    async _loadLyrics(track) {
        const root = this.$ && this.$.root, btn = this.$ && this.$.btnLyrics;
        const keep = !!(root && btn && btn.style.display !== 'none');
        if (root) root.classList.toggle('fap-lyrics-keep', keep);
        const p = this._loadLyricsInner(track);
        const myTok = this._lyricsLoadToken;
        try { await p; } finally {
            if (root && this._lyricsLoadToken === myTok) root.classList.remove('fap-lyrics-keep');
        }
    }
    async _loadLyricsInner(track) {
        if (this._destroyed) return;
        
        // 토큰: 빠른 트랙 전환 시 이전 fetch 결과 무시
        if (this._lyricsLoadToken === undefined) this._lyricsLoadToken = 0;
        this._lyricsLoadToken += 1;
        const token = this._lyricsLoadToken;
        
        // ★ 펜닐님 결정 (옵션 A): 시작 시점에 wrap 숨김 안 함 → 레이아웃 시프트 0
        //   이전 트랙 가사가 잠깐 보이다가 새 가사로 교체됨 (또는 가사 없음 시 그때 숨김)
        //   이전 동기화 활성 라인은 즉시 해제 (타임 시프트 따라 잘못된 라인 활성화 방지)
        this._lyricsActiveLine = -1;
        
        // ★ 가사 버튼 초기화 (v5.8.1c — 옵션 A) — 새 트랙 로드 시 일단 숨김, 가사 있으면 _renderLyrics에서 보임
        if (this.$.btnLyrics) this.$.btnLyrics.style.display = 'none';
        // ★ 부모 root에 no-inline-lyrics 클래스 추가 — APlayer Fixed 등 grid 스킨에서 빈 row 압축용
        if (this.$.root) this.$.root.classList.add('fap-no-inline-lyrics');
        
        // API URL 없으면 즉시 가사 비우기 + wrap 숨김 (가사 없는 트랙)
        // ★ (2026-09-26) 가사를 확인하지 않는 곡(가사 주소 없음 — 탐색기 원격 저장소·보관함 등)은 표시 — 가사 버튼 자리를 남기지 않게(CSS).
        //   가사를 확인하는 곡은 버튼이 숨겨져도 자리를 남겨, 곡을 넘길 때 재생 줄이 좌우로 흔들리지 않게 한다(펜닐 제보).
        if (this.$.root) this.$.root.classList.toggle('fap-lyrics-na', !track || !track.lyricsApiUrl);
        if (!track || !track.lyricsApiUrl) {
            this._lyrics = null;
            this._lyricsSynced = false;
            if (this.$.lyricsWrap) this.$.lyricsWrap.style.display = 'none';
            if (this.$.lyricsContent) this.$.lyricsContent.innerHTML = '';
            // 모달이 열려있던 경우 닫기
            if (this.$.lyricsModal && this.$.lyricsModal.style.display !== 'none') {
                this._closeLyricsModal();
            }
            return;
        }
        
        try {
            const res = await fetch(track.lyricsApiUrl, { credentials: 'same-origin' });
            if (this._destroyed || token !== this._lyricsLoadToken) return;
            
            // 가사 없음 (204) → 그때 비로소 wrap 숨김 + 가사 비우기
            if (res.status === 204) {
                this._lyrics = null;
                this._lyricsSynced = false;
                if (this.$.lyricsWrap) this.$.lyricsWrap.style.display = 'none';
                if (this.$.lyricsContent) this.$.lyricsContent.innerHTML = '';
                return;
            }
            if (!res.ok) {
                // 에러도 동일 처리 (가사 영역 비움)
                this._lyrics = null;
                this._lyricsSynced = false;
                if (this.$.lyricsWrap) this.$.lyricsWrap.style.display = 'none';
                if (this.$.lyricsContent) this.$.lyricsContent.innerHTML = '';
                return;
            }
            
            const data = await res.json();
            if (this._destroyed || token !== this._lyricsLoadToken) return;
            if (!data || !data.text) {
                this._lyrics = null;
                this._lyricsSynced = false;
                if (this.$.lyricsWrap) this.$.lyricsWrap.style.display = 'none';
                if (this.$.lyricsContent) this.$.lyricsContent.innerHTML = '';
                return;
            }
            
            // 가사 파싱 (이전 가사가 있다면 이 시점에 교체됨)
            this._lyricsSynced = !!data.synced;
            if (this._lyricsSynced) {
                this._lyrics = this._parseLrc(data.text);
            } else {
                this._lyrics = this._parsePlainLyrics(data.text);
            }
            
            if (!this._lyrics || this._lyrics.length === 0) {
                this._lyrics = null;
                if (this.$.lyricsWrap) this.$.lyricsWrap.style.display = 'none';
                if (this.$.lyricsContent) this.$.lyricsContent.innerHTML = '';
                return;
            }
            
            this._renderLyrics();
        } catch (e) {
            // ★ (2026-10-08) 가사를 못 받았으면 '가사 없음'과 같게 비운다 — 이 곡의 요청일 때만(옵션 A 로 이전 곡 가사를 남겨 둔 채라,
            //   종전엔 오류가 나면 앞 곡 가사가 새 곡 시간에 맞춰 강조됐다). 탐색기는 시작할 때 비워 이런 일이 없음.
            if (token === this._lyricsLoadToken && !this._destroyed) {
                this._lyrics = null;
                this._lyricsSynced = false;
                if (this.$.lyricsWrap) this.$.lyricsWrap.style.display = 'none';
                if (this.$.lyricsContent) this.$.lyricsContent.innerHTML = '';
            }
        } finally {
            // ★ (2026-10-29 18:30, 22차 점검) 이 곡 가사가 없으면(204·오류·빈 가사) 열려 있던 가사 창을 닫음 — 종전엔 '가사 주소 없음'일 때만 닫아, 가사 없는 곡으로 넘기면 앞 곡 가사·제목이 창에 남았음
            if (!this._destroyed && token === this._lyricsLoadToken && !this._lyrics && this.$.lyricsModal && this.$.lyricsModal.style.display !== 'none') this._closeLyricsModal();
        }
    }
    
    /**
     * LRC 파서 — [mm:ss.xx]가사 패턴
     * 같은 가사가 여러 시간에 반복: [00:12.50][01:30.00]후렴 → 두 항목으로 분리
     * 메타데이터 ([ti:], [ar:] 등)는 무시
     * 반환: [{time: 12.5, text: '가사'}, ...] (시간 오름차순 정렬)
     */
    _parseLrc(text) {
        const lines = text.split(/\r?\n/);
        const result = [];
        const timeTagRe = /\[(\d{1,3}):(\d{1,2})(?:[.:](\d{1,3}))?\]/g;
        // ★ (2026-11-02 14:34, 44차 점검) LRC 표준 [offset:±ms] 를 메타 줄로 건너뛰어 그런 파일은 가사가 고정으로 어긋났음 → 읽어서 모든 시각에서 ms/1000 을 뺌(양수면 가사를 앞당김, 0 아래는 0)
        const _offM = text.match(/^\s*\[offset:\s*([+-]?\d+)\s*\]/im);
        const _off = _offM ? parseInt(_offM[1], 10) / 1000 : 0;
        
        for (const line of lines) {
            // 메타데이터 라인 (시간 태그 없는 [ti:], [ar:] 등) 건너뜀
            if (/^\s*\[[a-z]+:/i.test(line) && !/\[\d{1,3}:\d{1,2}/.test(line)) continue;
            
            // 시간 태그 모두 추출
            const matches = [...line.matchAll(timeTagRe)];
            if (matches.length === 0) continue;
            
            // 가사 텍스트 = 마지막 시간 태그 이후
            const lastMatch = matches[matches.length - 1];
            const lyricText = line.substring(lastMatch.index + lastMatch[0].length).trim();
            if (!lyricText) continue;  // 빈 라인 (간주 표시 등)
            
            // 같은 가사를 여러 시간에 등록
            for (const m of matches) {
                const min = parseInt(m[1], 10);
                const sec = parseInt(m[2], 10);
                const ms = m[3] ? parseInt(m[3].padEnd(3, '0').substring(0, 3), 10) : 0;
                const time = min * 60 + sec + ms / 1000;
                if (time >= 0 && time < 36000) {  // 10시간 미만
                    result.push({ time: _off ? Math.max(0, time - _off) : time, text: lyricText });   // ★ (2026-11-02 14:34, 44차 점검) offset 반영
                }
            }
        }
        
        // 시간 오름차순 정렬
        result.sort((a, b) => a.time - b.time);
        return result;
    }
    
    /**
     * 정적 가사 파서 — 줄바꿈으로만 분리
     */
    _parsePlainLyrics(text) {
        const lines = text.split(/\r?\n/);
        const result = [];
        for (const line of lines) {
            const trimmed = line.trim();
            // 빈 줄도 포함 (가독성 위해)
            result.push({ time: -1, text: trimmed });
        }
        // 마지막 빈 줄 trim
        while (result.length > 0 && result[result.length - 1].text === '') {
            result.pop();
        }
        return result;
    }
    
    /**
     * 가사 렌더 — DOM 구성
     */
    _renderLyrics() {
        if (!this.$.lyricsContent || !this.$.lyricsWrap || !this._lyrics) return;
        
        const html = this._lyrics.map((line, idx) => {
            const text = this._esc(line.text || '');
            const empty = !text;
            return `<div class="fap-lyrics-line${empty ? ' fap-lyrics-empty' : ''}" data-idx="${idx}">${text || '&nbsp;'}</div>`;
        }).join('');
        
        this.$.lyricsContent.innerHTML = html;
        // ★ data-synced 속성: 한 줄 가사 CSS가 동기화/정적 가사 구분
        this.$.lyricsContent.setAttribute('data-synced', this._lyricsSynced ? 'true' : 'false');
        // ★ 정적 가사(USLT/TXT)면 wrap에 백업 클래스 추가 (:has() 미지원 브라우저 대비)
        if (this._lyricsSynced) {
            this.$.lyricsWrap.classList.remove('fap-lyrics-static');
        } else {
            this.$.lyricsWrap.classList.add('fap-lyrics-static');
        }
        // ★ 가사 표시 정책 (v5.8.1c — 펜닐님 결정 옵션 A):
        //    - 동기화된 가사 (LRC, synced=true): 인라인 표시 + 가사 버튼 활성화 (모달 같이 가능)
        //    - 정적 가사 (USLT/TXT, synced=false): 인라인 숨김 + 가사 버튼만 활성화 (모달에서만 표시)
        if (this._lyricsSynced) {
            this.$.lyricsWrap.style.display = '';
            // ★ 인라인 가사 표시 → 부모 grid에서 자리 차지하도록 클래스 제거
            if (this.$.root) this.$.root.classList.remove('fap-no-inline-lyrics');
        } else {
            this.$.lyricsWrap.style.display = 'none';
            // ★ 정적 가사: 인라인 숨김 → 부모 grid에서 row 압축 위해 클래스 유지
            if (this.$.root) this.$.root.classList.add('fap-no-inline-lyrics');
        }
        // ★ 가사 버튼 활성화 — 가사가 있으니 버튼 표시
        if (this.$.btnLyrics) this.$.btnLyrics.style.display = '';
        // ★ 모달이 열려있으면 새 트랙 가사로 갱신
        if (this.$.lyricsModal && this.$.lyricsModal.style.display !== 'none') {
            this._renderLyricsModalContent();
        }
        
        // ★ 수동 스크롤 이벤트 — 한 번만 등록 (중복 방지 플래그)
        if (!this._lyricsScrollHandlerBound && this.$.lyricsScroll) {
            this._lyricsScrollHandlerBound = true;
            const onManual = () => this._onLyricsManualScroll();
            this.$.lyricsScroll.addEventListener('wheel', onManual, { passive: true });
            this.$.lyricsScroll.addEventListener('touchmove', onManual, { passive: true });
        }
        
        // 새 트랙 로드 시 자동 스크롤 일시 중지 해제 + 스크롤 위치 리셋
        this._lyricsManualScrollUntil = 0;
        if (this.$.lyricsScroll) this.$.lyricsScroll.scrollTop = 0;
    }
    
    /**
     * 시간 동기화된 LRC/SYLT/TXT(synced): 활성 라인 + 이전/다음 라인 표시 (3줄 고정)
     * USLT/TXT(plain): 사용자 수동 스크롤 중이 아니면 시간 비례 자동 스크롤
     * 
     * timeupdate 이벤트에서 매번 호출됨
     */
    _updateLyricsActiveLine() {
        if (!this._lyrics || this._destroyed) return;
        if (!this.$.lyricsContent || !this.$.lyricsScroll) return;
        
        const currentTime = this.audio.currentTime || 0;
        
        // ── synced=true (LRC/SYLT/TXT synced): 3줄 고정 표시 ──
        if (this._lyricsSynced) {
            // 이진 탐색으로 현재 라인 찾기
            let activeIdx = -1;
            let lo = 0, hi = this._lyrics.length - 1;
            while (lo <= hi) {
                const mid = (lo + hi) >> 1;
                if (this._lyrics[mid].time <= currentTime) {
                    activeIdx = mid;
                    lo = mid + 1;
                } else {
                    hi = mid - 1;
                }
            }
            
            if (activeIdx === this._lyricsActiveLine) return;
            this._lyricsActiveLine = activeIdx;
            
            const allLines = this.$.lyricsContent.querySelectorAll('.fap-lyrics-line');
            allLines.forEach(el => {
                el.classList.remove('fap-lyrics-active', 'fap-lyrics-prev', 'fap-lyrics-next');
            });
            
            if (activeIdx >= 0 && allLines[activeIdx]) {
                allLines[activeIdx].classList.add('fap-lyrics-active');
                if (activeIdx > 0 && allLines[activeIdx - 1]) {
                    allLines[activeIdx - 1].classList.add('fap-lyrics-prev');
                }
                if (activeIdx + 1 < allLines.length && allLines[activeIdx + 1]) {
                    allLines[activeIdx + 1].classList.add('fap-lyrics-next');
                }
            }
            
            // ★ 모달도 동기화 활성라인 갱신 (v5.8.1c) — 모달 열려있을 때만
            if (this.$.lyricsModalText && this.$.lyricsModal && this.$.lyricsModal.style.display !== 'none') {
                const modalLines = this.$.lyricsModalText.querySelectorAll('.fap-lyrics-modal-line');
                modalLines.forEach(el => {
                    el.classList.remove('fap-lyrics-active', 'fap-lyrics-prev', 'fap-lyrics-next');
                });
                if (activeIdx >= 0 && modalLines[activeIdx]) {
                    modalLines[activeIdx].classList.add('fap-lyrics-active');
                    if (activeIdx > 0 && modalLines[activeIdx - 1]) {
                        modalLines[activeIdx - 1].classList.add('fap-lyrics-prev');
                    }
                    if (activeIdx + 1 < modalLines.length && modalLines[activeIdx + 1]) {
                        modalLines[activeIdx + 1].classList.add('fap-lyrics-next');
                    }
                    // 활성 라인을 모달 가운데로 부드럽게 스크롤 (수동 scrollTo — 메인 app.js와 동일 패턴)
                    // ※ scrollIntoView는 페이지 ancestor도 스크롤시킬 위험 있어 사용 안 함 (v5.8.1c 일관성)
                    const modalEl = this.$.lyricsModalText;
                    const lineEl = modalLines[activeIdx];
                    const targetTop = lineEl.offsetTop - modalEl.clientHeight / 2 + lineEl.offsetHeight / 2;
                    if (Math.abs(modalEl.scrollTop - targetTop) > 10) {
                        modalEl.scrollTo({ top: targetTop, behavior: 'smooth' });
                    }
                }
            }
            return;
        }
        
        // ★ synced=false (USLT/TXT plain): 자동 스크롤 비활성 (v5.8.1c — 펜닐님 결정 옵션 A)
        //    이전엔 시간 비례 자동 스크롤이었으나, 정적 가사는 사용자가 자유롭게 스크롤하도록 변경
        //    → 인라인은 어차피 _renderLyrics에서 숨김 (정적 가사는 모달에서만 보임)
        return;
    }
    
    /**
     * 사용자 수동 스크롤 감지 — 자동 스크롤 5초간 일시 중지
     */
    _onLyricsManualScroll() {
        this._lyricsManualScrollUntil = Date.now() + 5000;
    }
    
    // ★ 커버 이미지 메모리 캐시 헬퍼
    //   원본 URL을 받아서 blob URL 반환 (한 번 fetch한 건 메모리에 보관, 재요청 시 즉시 반환)
    //   - 같은 세션 내에선 100% 캐시 hit (브라우저 캐시 정책 무관)
    //   - 모바일 셀룰러에서 데이터 사용량 대폭 감소
    //   - 페이지 새로고침 시엔 캐시 비워짐 (정상)
    //
    // 동작:
    // 커버 이미지 캐시 헬퍼 — 같은 URL은 한 번만 fetch하고 blob URL로 변환
    // 동작 (3단계 캐시):
    //   1. 메모리 캐시 hit → 즉시 반환
    //   2. 진행 중 fetch 있으면 그 promise 재사용 (중복 요청 방지)
    //   3. IndexedDB 영구 캐시 조회 (모달 닫혀도 유지) — 펜닐님 환경 Apache가 HTTP 캐시 무효화하는 경우 대비
    //   4. 새 fetch → blob → URL.createObjectURL → 메모리+IDB 저장 → 반환
    //   5. fetch 실패 시 원본 URL 그대로 반환 (fallback)
    //
    // 호출자: applyCover()와 가상 스크롤 li 렌더 시
    // ★ 동시 fetch 제한 큐 처리 (펜닐님 결정 — iOS만 4개 제한)
    //   PC는 _COVER_FETCH_LIMIT = Infinity → 즉시 실행
    //   iOS는 _COVER_FETCH_LIMIT = 4 → 큐에 대기, 응답 도착 시 다음 처리
    _coverFetchProcess() {
        while (this._coverFetchActive < this._COVER_FETCH_LIMIT && this._coverFetchQueue.length > 0) {
            const task = this._coverFetchQueue.shift();
            this._coverFetchActive++;
            // task.run() 실행 → 완료/실패 시 active 감소 + 다음 처리
            task.run()
                .then(result => task.resolve(result))
                .catch(err => task.reject(err))
                .finally(() => {
                    this._coverFetchActive--;
                    // 다음 큐 처리 (재귀 — 마이크로태스크에서 안전)
                    this._coverFetchProcess();
                });
        }
    }
    // 큐를 거쳐 fetch 실행 (Promise<Response> 반환)
    _coverFetchQueued(url) {
        // PC (Infinity 제한): 큐 거치지 않고 즉시 fetch
        if (this._COVER_FETCH_LIMIT === Infinity) {
            return fetch(url, { credentials: 'same-origin', signal: this._coverTimeoutSignal(10000) });
        }
        // iOS: 큐에 추가하고 처리 시작
        return new Promise((resolve, reject) => {
            this._coverFetchQueue.push({
                run: () => fetch(url, { credentials: 'same-origin', signal: this._coverTimeoutSignal(10000) }),
                resolve,
                reject
            });
            this._coverFetchProcess();
        });
    }
    
    // ★ 커버 fetch 타임아웃용 AbortSignal (2026-08-17)
    //   커버 요청이 응답하지 않으면 _getCachedCoverUrl의 Promise가 끝나지 않고,
    //   그러면 applyCover가 호출되지 않아 잠금화면 아트워크가 기본 음표 아이콘으로 굳는다
    //   (1초마다 도는 _forceRefreshArtwork가 그 상태를 계속 다시 찍기 때문에 스스로 회복되지 않는다).
    //   AbortSignal.timeout이 없는 환경에서는 AbortController+setTimeout으로 대체하고,
    //   둘 다 없으면 undefined를 반환해 기존 동작(무한 대기)으로 안전하게 되돌아간다.
    _coverTimeoutSignal(ms) {
        try {
            if (typeof AbortSignal !== 'undefined' && AbortSignal.timeout) return AbortSignal.timeout(ms);
            if (typeof AbortController !== 'undefined') {
                const c = new AbortController();
                setTimeout(() => { try { c.abort(); } catch (e) {} }, ms);
                return c.signal;
            }
        } catch (e) {}
        return undefined;
    }
    
    // ★ (2026-11-02 10:26, 42차 점검) 커버 메모리 캐시(_coverBlobCache)에 상한이 없어 곡·재생목록을 넘길수록 원본 크기 커버 Blob 이
    //   플레이어를 닫을 때까지 쌓였음(곡 1000개 ≈ 300MB) → 최근 사용 순 200개 상한, 밀려나는 항목은 revokeObjectURL.
    //   단 폴더 커버(this.cover)·지금 곡 커버(_activeCoverUrl)·화면(플레이어 틀 안 img·onerror 글자)에 쓰이는 주소는 남김.
    _coverCacheTouch(originalUrl) {
        const v = this._coverBlobCache.get(originalUrl);
        if (v === undefined) return v;
        this._coverBlobCache.delete(originalUrl);
        this._coverBlobCache.set(originalUrl, v);
        return v;
    }

    _coverCachePut(originalUrl, blobUrl) {
        const cache = this._coverBlobCache;
        const MAX = 200;
        if (cache.has(originalUrl)) {
            const old = cache.get(originalUrl);
            cache.delete(originalUrl);
            if (old && old !== blobUrl) { try { URL.revokeObjectURL(old); } catch (e) {} }
        }
        cache.set(originalUrl, blobUrl);
        if (cache.size <= MAX) return;
        let html = null;
        try { html = this.container ? this.container.innerHTML : ''; } catch (e) { html = ''; }
        for (const [k, v] of cache) {
            if (cache.size <= MAX) break;
            if (k === originalUrl || k === this.cover || v === this._activeCoverUrl) continue;
            if (html && v && html.indexOf(v) !== -1) continue;
            cache.delete(k);
            try { URL.revokeObjectURL(v); } catch (e) {}
        }
    }

    async _getCachedCoverUrl(originalUrl) {
        if (!originalUrl) return null;
        if (this._destroyed) return originalUrl;
        // 1. 메모리 캐시 hit
        if (this._coverBlobCache.has(originalUrl)) {
            return this._coverCacheTouch(originalUrl);   // ★ (2026-11-02 10:26, 42차 점검) 최근 사용 순 갱신 — _coverCachePut 주석
        }
        // 2. 진행 중인 fetch 있으면 그 결과 기다림
        if (this._coverBlobPending.has(originalUrl)) {
            return this._coverBlobPending.get(originalUrl);
        }
        // 3. 새 작업 시작 (IDB 조회 → 미스면 fetch)
        const fetchPromise = (async () => {
            try {
                // 3-A. IndexedDB 영구 캐시 조회
                let blob = null;
                try {
                    blob = await FSCoverCacheDB.get(originalUrl);
                } catch (e) { blob = null; }
                
                if (!blob) {
                    // 3-B. IDB miss → 서버에서 fetch (iOS는 큐 거침, PC는 즉시)
                    const res = await this._coverFetchQueued(originalUrl);
                    if (!res.ok || res.status === 204) {   // ★ (2026-11-01 09:44, 38차 점검) fetch 의 ok 는 204 도 참이라 '커버 없음·권한 실패(204)'를 빈 그림으로
                        //   메모리·IndexedDB(30일)에 캐시해, 비밀번호를 다시 넣거나 커버가 생겨도 안 나왔음 — 204 는 캐시하지 않음
                        // 404/204 등 — 원본 URL 그대로 반환 (브라우저가 onerror 처리하도록)
                        return originalUrl;
                    }
                    blob = await res.blob();
                    if (!blob || blob.size === 0) return originalUrl;   // ★ (2026-11-01 09:44, 38차 점검) 빈 응답도 캐시하지 않음
                    // IDB 저장 (비동기, 결과 안 기다림 — 응답 지연 방지)
                    try { FSCoverCacheDB.set(originalUrl, blob); } catch (e) {}
                }
                
                if (this._destroyed) return originalUrl;
                const blobUrl = URL.createObjectURL(blob);
                this._coverCachePut(originalUrl, blobUrl);   // ★ (2026-11-02 10:26, 42차 점검) 상한 있는 넣기 — _coverCachePut 주석
                return blobUrl;
            } catch (e) {
                // 네트워크 에러 등 - 원본 URL 그대로 반환 (fallback)
                return originalUrl;
            } finally {
                this._coverBlobPending.delete(originalUrl);
            }
        })();
        this._coverBlobPending.set(originalUrl, fetchPromise);
        return fetchPromise;
    }
    
    // 트랙별 커버 업데이트 로직 (ID3 우선, 폴더 이미지 fallback, 🎵 아이콘 마지막)
    // 동작:
    // 1. track.coverApiUrl(ID3 커버) 있으면 Image()로 로드 시도
    //    - 성공(onload) → 이 URL을 커버로 사용
    //    - 실패(onerror, 404 등) → 폴더 이미지(this.cover)로 fallback
    // 2. coverApiUrl 없으면 → 바로 폴더 이미지 사용
    // 3. 폴더 이미지도 없으면 → 🎵 아이콘
    //
    // 적용 대상:
    //  - .fap-now-cover : 작은 커버 (모든 스킨 공통)
    //  - .fap-ap-cover-big : APlayer Fixed 스킨의 큰 커버 (있으면)
    _updateTrackCover(track) {
        if (!this.$ || !this.$.cover) return;
        
        // 현재 트랙의 커버 토큰 (경쟁 조건 방지 — 트랙 빠르게 전환 시 이전 로드 결과 무시)
        const token = ++this._coverLoadToken;
        
        const applyCover = (url) => {
            if (token !== this._coverLoadToken) return;  // 이미 다음 트랙으로 넘어감
            if (!this.$ || !this.$.cover) return;
            
            // 현재 활성 커버 URL 저장 (Media Session artwork용)
            // iOS Safari는 artwork 배열 fallback 안 함 → 확인된 URL만 단일 설정 필요
            this._activeCoverUrl = url || null;
            // 커버 확정 후 Media Session artwork 갱신 (iOS/Android 잠금화면 반영)
            // token 체크로 이미 "현재 트랙" 확정된 상태 → 안전하게 호출 가능
            if (track) this._updateMediaSession(track);
            
            // 1) 작은 커버 (메인) - 모든 스킨 공통
            if (url) {
                this.$.cover.innerHTML = `<img src="${this._esc(url)}" alt="" draggable="false">`;
            } else {
                this.$.cover.innerHTML = '<span class="fap-now-cover-icon">🎵</span>';
            }
            
            // 2) APlayer Fixed 스킨의 큰 커버 (장식 요소) - 있을 때만
            const apBigCover = this.container.querySelector('.fap-ap-cover-big');
            if (apBigCover) {
                if (url) {
                    apBigCover.innerHTML = `<img src="${this._esc(url)}" alt="" draggable="false">`;
                } else {
                    apBigCover.innerHTML = '<span class="fap-ap-cover-icon">🎵</span>';
                }
            }
        };
        
        // applyCover에 폴더 커버 URL 전달 시 메모리 캐시 사용
        //   가상 스크롤과 같은 이유: 같은 폴더 100곡 재생 시 폴더 커버 URL은 모두 동일
        //   → 첫 곡 재생 시 캐시 hit으로 즉시 적용 (재요청 없음)
        const applyCoverCached = (url) => {
            if (token !== this._coverLoadToken || this._destroyed) return;
            if (!url) {
                applyCover(null);
                return;
            }
            // 메모리 캐시 조회 (있으면 즉시, 없으면 fetch 후 적용)
            this._getCachedCoverUrl(url).then(cachedUrl => {
                if (token !== this._coverLoadToken || this._destroyed) return;
                applyCover(cachedUrl || url);
            });
        };
        
        // 1단계: ID3 커버 URL 있으면 먼저 시도 (메모리 캐시 활용)
        if (track.coverApiUrl) {
            // 이전 진행 중인 테스트 이미지가 있으면 취소 (메모리 누수 방지)
            // 빠른 트랙 전환 시 이전 로드가 메모리에 남지 않도록
            if (this._coverTestImg) {
                this._coverTestImg.onload = null;
                this._coverTestImg.onerror = null;
                // ★ (2026-08-17) 이전 로드의 타임아웃 타이머도 해제 (app.js와 동일)
                if (this._coverTestImg._timeoutClear) { try { this._coverTestImg._timeoutClear(); } catch (e) {} }
                this._coverTestImg.src = '';  // 로드 중단
                this._coverTestImg = null;
            }
            // 메모리 캐시에서 blob URL 조회 (없으면 fetch + 캐시)
            //   세션 내 같은 URL 재요청 안 함 → 데이터 절감
            this._getCachedCoverUrl(track.coverApiUrl).then(cachedUrl => {
                if (token !== this._coverLoadToken || this._destroyed) return;
                if (!cachedUrl) {
                    applyCoverCached(this.cover || null);
                    return;
                }
                // 이미지 로드 가능 여부 확인 (404/204면 폴더 이미지로 fallback)
                const testImg = new Image();
                this._coverTestImg = testImg;
                // ★ (2026-08-17) 커버 로드 타임아웃 — app.js와 동일(룰4).
                //   onload/onerror가 둘 다 오지 않으면 applyCover가 영영 호출되지 않아
                //   잠금화면 아트워크가 기본 아이콘으로 굳는다. 8초 뒤 폴더 이미지로 넘어간다.
                let _coverTimer = setTimeout(() => {
                    _coverTimer = null;
                    if (this._destroyed || token !== this._coverLoadToken) return;
                    if (this._coverTestImg !== testImg) return;
                    testImg.onload = null;
                    testImg.onerror = null;
                    try { testImg.src = ''; } catch (e) {}
                    this._coverTestImg = null;
                    applyCoverCached(this.cover || null);
                }, 8000);
                const _clearCoverTimer = () => { if (_coverTimer) { clearTimeout(_coverTimer); _coverTimer = null; } };
                testImg._timeoutClear = _clearCoverTimer;
                testImg.onload = () => {
                    _clearCoverTimer();
                    if (this._destroyed || token !== this._coverLoadToken) return;
                    applyCover(cachedUrl);
                    if (this._coverTestImg === testImg) this._coverTestImg = null;
                };
                testImg.onerror = () => {
                    _clearCoverTimer();
                    if (this._destroyed || token !== this._coverLoadToken) return;
                    // ID3 커버 없음 또는 404 → 폴더 이미지로 fallback (캐시 활용)
                    applyCoverCached(this.cover || null);
                    if (this._coverTestImg === testImg) this._coverTestImg = null;
                };
                testImg.src = cachedUrl;
            });
        } else {
            // ID3 커버 시도 대상 아님 (mp3 아님/원격 스토리지/vault) → 바로 폴더 이미지 (캐시 활용)
            //   FTP/SFTP 환경 핵심 케이스: 같은 폴더의 100곡 모두 같은 cover.jpg → 캐시로 1번만 받음
            applyCoverCached(this.cover || null);
        }
    }

    // ── Playback controls ──
    togglePlay() {
        if (!this.audio.src) return;
        // ★ (2026-10-08) 재생을 다시 시작하면 잠금화면 표지를 되살린다(탐색기와 같음 — 멈춘 동안 iOS 가 지웠을 수 있음, 유지 타이머는 재생 중에만 돈다)
        if (this.audio.paused) this.audio.play().then(() => { this._forceRefreshArtwork(); }).catch(() => {});
        else this.audio.pause();
    }
    prev() {
        if (!this.playlist.length) return;
        let idx;
        if (this.shuffle) {
            const pos = this._shuffleOrder.indexOf(this.currentIndex);
            idx = this._shuffleOrder[(pos - 1 + this._shuffleOrder.length) % this._shuffleOrder.length];
        } else {
            idx = (this.currentIndex - 1 + this.playlist.length) % this.playlist.length;
        }
        this._skipDir = -1;   // ★ (2026-11-03 21:37, 52차 점검) 재생 못 하는 곡이면 같은 방향(앞)으로 넘김 — 아래 오류 처리 참고
        this._loadTrack(idx, !this.audio.paused);
    }
    next() {
        if (!this.playlist.length) return;
        this._skipDir = 1;
        let idx;
        if (this.shuffle) {
            const pos = this._shuffleOrder.indexOf(this.currentIndex);
            idx = this._shuffleOrder[(pos + 1) % this._shuffleOrder.length];
        } else {
            idx = (this.currentIndex + 1) % this.playlist.length;
        }
        this._loadTrack(idx, !this.audio.paused);
    }

    // ── End handler ──
    _onEnded() {
        // ★ 구간 반복 중이면 다음 곡/한곡반복보다 우선 (B가 곡 끝에 붙어 있어 ended가 먼저 오는 경우)
        if (this._abA !== null && this._abB !== null) {
            this.audio.currentTime = this._abA;
            this.audio.play().catch(() => {});
            return;
        }
        if (this.loop === 'one') {
            this.audio.currentTime = 0;
            this.audio.play().catch(() => {});
        } else if (this.loop === 'all') {
            // ended 시 audio.paused=true이므로 next()의 !paused=false → 직접 loadTrack
            const nextIdx = this.shuffle
                ? this._shuffleOrder[(this._shuffleOrder.indexOf(this.currentIndex) + 1) % this._shuffleOrder.length]
                : (this.currentIndex + 1) % this.playlist.length;
            this._loadTrack(nextIdx, true);
        } else {
            // 'none': play next unless last
            if (this.shuffle) {
                // ★ (2026-11-01 11:34, 39차 점검) 셔플 순서에서의 위치(pos < 끝)로만 판단해, 순서 중간에서 시작하면
                //   앞쪽 곡을 안 듣고 멈췄음(첫 곡이 순서 끝이면 1곡만). → '들은 곡' 기록으로 판단: 아직 안 들은 곡이
                //   있으면 순서를 돌아가며 그 곡으로, 전부 들었으면 멈춤.
                if (!this._shufflePlayed) this._shufflePlayed = new Set();
                this._shufflePlayed.add(this.currentIndex);
                const n = this._shuffleOrder.length;
                const pos = this._shuffleOrder.indexOf(this.currentIndex);
                if (this._shufflePlayed.size < this.playlist.length) {
                    for (let k = 1; k <= n; k++) {
                        const cand = this._shuffleOrder[(pos + k + n) % n];
                        if (!this._shufflePlayed.has(cand)) { this._loadTrack(cand, true); break; }
                    }
                }
            } else {
                if (this.currentIndex < this.playlist.length - 1) {
                    this._loadTrack(this.currentIndex + 1, true);
                }
            }
        }
    }

    // ── UI updates ──
    _updatePlayUI(playing) {
        // 방어: this.$ 또는 개별 요소 null (destroy 중/후 잔여 호출) 대응
        if (!this.$ || !this.$.iconPlay || !this.$.iconPause) return;
        this.$.iconPlay.style.display = playing ? 'none' : '';
        this.$.iconPause.style.display = playing ? '' : 'none';
        // Media Session playbackState
        if ('mediaSession' in navigator) {
            navigator.mediaSession.playbackState = playing ? 'playing' : 'paused';
        }
        // 상단 제목 마퀴: 재생 중이면 활성, 정지 시 해제
        if (playing) {
            const track = this.playlist[this.currentIndex];
            if (track) this._setMarqueeTitle(track.name);
        } else {
            this.$.title.classList.remove('fap-marquee');
            const track = this.playlist[this.currentIndex];
            if (track) this.$.title.textContent = track.name;
        }
        // Playlist active item animation + marquee (virtual scroll)
        this._vsUpdateActive();
    }
    _updateVolUI() {
        const v = this._getVolume();
        this.$.volLevel.style.width = (v * 100) + '%';
        this.$.volThumb.style.left = (v * 100) + '%';
        if (this.$.volBar) this.$.volBar.setAttribute('data-pct', Math.round(v * 100) + '%');   // ★ (2026-09-26) 볼륨 창에 현재 크기(%) 표시 — CSS .fap-vol-bar::after(펜닐 요청)
        // ★ (2026-09-26) 음소거(iOS 버튼)도 아이콘에 반영 — 그 밖의 기기는 muted 가 늘 false 라 종전과 같다.
        // ★ (2026-09-27) iOS 는 음소거 여부로만 — 볼륨 값은 iOS 에서 소리에 영향이 없는데(읽기 전용), 저장된 값(fap-volume)이 0 이면
        //   음소거를 풀어도 '볼륨 > 0' 이 늘 거짓이라 아이콘이 계속 음소거 모양이었다(펜닐 제보 — 아이폰, PC 는 정상). 0 은 예전 코드가
        //   iOS 에서도 음소거를 볼륨 0 으로 저장하던 때 남은 값으로 보인다. 그 밖의 기기는 종전 그대로(볼륨이 실제 소리와 같이 움직임).
        const _on = this._isIOS ? !this.audio.muted : (v > 0 && !this.audio.muted);
        this.$.iconVolOn.style.display = _on ? '' : 'none';
        this.$.iconVolOff.style.display = _on ? 'none' : '';
    }
    
    // ★ 볼륨 변경 시 화면에 잠깐 표시되는 토스트 (Spotify/YouTube Music 데스크톱 스타일)
    //   - 볼륨 슬라이더 드래그 / 키보드 단축키 / 음소거 버튼 시 호출
    //   - 1.2초 후 자동 페이드아웃
    //   - 볼륨바 중앙 바로 위에 표시 (조작 위치와 피드백 위치 일치)
    _showVolumeToast() {
        if (!this.$ || !this.$.volBar) return;
        let toast = this.$.volBar.querySelector('.fap-vol-toast');
        if (!toast) {
            toast = document.createElement('div');
            toast.className = 'fap-vol-toast';
            this.$.volBar.appendChild(toast);
        }
        const v = this._getVolume();
        const pct = Math.round(v * 100);
        // 음소거 시 0% 대신 🔇 아이콘 표시
        toast.textContent = v > 0 ? `🔊 ${pct}%` : `🔇 0%`;
        toast.classList.add('show');
        // 이전 타이머 취소
        if (this._volToastTimer) clearTimeout(this._volToastTimer);
        this._volToastTimer = setTimeout(() => {
            if (!this._destroyed && toast) toast.classList.remove('show');
        }, 1200);
        // ★ (2026-10-05) 키보드(↑↓)로 바꿀 때도 음량 팝업을 잠깐 띄운다(펜닐 제보) — 알림이 팝업 안에 있는데 팝업은 마우스를 올려야 보여서,
        //   마우스를 대지 않고 키보드로만 조정하면 알림도 함께 숨겨졌다. CSS .fap-vol-kbd 가 마우스를 올렸을 때와 같게 보이게 함.
        const _vw = this.$.volBar.closest('.fap-volume');
        if (_vw) {
            _vw.classList.add('fap-vol-kbd');
            if (this._volKbdTimer) clearTimeout(this._volKbdTimer);
            this._volKbdTimer = setTimeout(() => { if (!this._destroyed) _vw.classList.remove('fap-vol-kbd'); }, 1200);
        }
    }
    
    // ★ 볼륨 영구 저장 (localStorage) — 플레이어 껐다 켜도 유지
    //   키: 'fap-volume', 값: '0.0' ~ '1.0' 문자열
    //   에러 시 무시 (localStorage 비활성/quota exceeded 등)
    _saveVolumePref() {
        try {
            localStorage.setItem('fap-volume', String(this._volume));
        } catch (e) { /* localStorage 비활성/quota — 무시 */ }
    }
    
    // ★ 반복 모드 영구 저장
    _saveLoopPref() {
        try {
            localStorage.setItem('fap-loop', this.loop);
        } catch (e) { /* localStorage 비활성/quota — 무시 */ }
    }
    
    // ★ 셔플 영구 저장
    _saveShufflePref() {
        try {
            localStorage.setItem('fap-shuffle', this.shuffle ? '1' : '0');
        } catch (e) { /* localStorage 비활성/quota — 무시 */ }
    }
    _updateBuffered() {
        const a = this.audio;
        if (a.buffered.length && a.duration) {
            this.$.seekLoaded.style.width = (a.buffered.end(a.buffered.length - 1) / a.duration * 100) + '%';
        }
    }
    _updateLoopUI() {
        const btn = this.$.btnLoop;
        btn.classList.remove('active', 'active-one');
        // 한국어/영어 자동 감지 (constructor에서 캐시 안 했으니 매번 체크)
        const _ko = (document.documentElement.lang || navigator.language || '').startsWith('ko');
        if (this.loop === 'all') {
            btn.classList.add('active');
            btn.title = _ko ? '반복: 전체 (L)' : 'Repeat: All (L)';
        } else if (this.loop === 'one') {
            btn.classList.add('active', 'active-one');
            btn.title = _ko ? '반복: 한 곡 (L)' : 'Repeat: One (L)';
        } else {
            btn.title = _ko ? '반복: 끔 (L)' : 'Repeat: Off (L)';
        }
    }

    // ── 구간 반복 (A-B) ──
    // 버튼 한 개로 3단계 순환: (없음) → A 지정 → B 지정=반복 시작 → 해제
    // A만 찍힌 상태에서 A보다 앞이나 같은 위치를 누르면 잘못된 구간이 생기지 않게 A를 그 자리로 다시 찍는다.
    _cycleAb() {
        const t = this.audio.currentTime || 0;
        if (this._abA === null) {
            this._abA = t;
        } else if (this._abB === null) {
            if (t <= this._abA + 0.3) this._abA = t;
            else this._abB = t;
        } else {
            this._abA = null;
            this._abB = null;
        }
        this._updateAbUI();
    }
    _clearAb() {
        if (this._abA === null && this._abB === null) return;
        this._abA = null;
        this._abB = null;
        this._updateAbUI();
    }
    _updateAbUI() {
        if (!this.$ || !this.$.btnAb) return;
        const btn = this.$.btnAb;
        const _ko = (document.documentElement.lang || navigator.language || '').startsWith('ko');
        const hasA = this._abA !== null;
        const hasB = this._abB !== null;
        btn.classList.toggle('active', hasA);
        btn.classList.toggle('ab-set', hasB);
        if (this.$.abLabel) this.$.abLabel.textContent = (hasA && !hasB) ? 'A' : 'A-B';
        if (hasB) {
            btn.title = _ko ? `구간 반복 중: ${this._fmt(this._abA)} ~ ${this._fmt(this._abB)} (눌러서 해제)`
                            : `A-B repeat: ${this._fmt(this._abA)} - ${this._fmt(this._abB)} (click to clear)`;
        } else if (hasA) {
            btn.title = _ko ? `A = ${this._fmt(this._abA)} · 눌러서 B 지정` : `A = ${this._fmt(this._abA)} · click to set B`;
        } else {
            btn.title = _ko ? '구간 반복: 눌러서 A 지정' : 'A-B Repeat: click to set A';
        }
        // 시크바 마커/구간 표시 (duration 없으면 숨김)
        const dur = this.audio.duration;
        const ok = !!(dur && isFinite(dur) && dur > 0);
        const pos = (sec) => Math.max(0, Math.min(100, sec / dur * 100));
        const setMark = (el, sec) => {
            if (!el) return;
            if (!ok || sec === null) { el.style.display = 'none'; return; }
            el.style.left = pos(sec) + '%';
            el.style.display = '';
        };
        setMark(this.$.seekAbA, this._abA);
        setMark(this.$.seekAbB, this._abB);
        const range = this.$.seekAbRange;
        if (range) {
            if (ok && hasA && hasB) {
                const l = pos(this._abA);
                range.style.left = l + '%';
                range.style.width = Math.max(0, pos(this._abB) - l) + '%';
                range.style.display = '';
            } else {
                range.style.display = 'none';
            }
        }
        if (this._refreshAbMenu) this._refreshAbMenu();   // ★ (2026-10-24) ⚙ 메뉴의 구간 반복 상태도 같이(곡을 넘겨 풀릴 때 등)
    }

    // ── Shuffle ──
    _buildShuffleOrder() {
        this._shuffleOrder = this.playlist.map((_, i) => i);
        for (let i = this._shuffleOrder.length - 1; i > 0; i--) {
            const j = Math.floor(Math.random() * (i + 1));
            [this._shuffleOrder[i], this._shuffleOrder[j]] = [this._shuffleOrder[j], this._shuffleOrder[i]];
        }
    }

    // ── 셔플 순서 관리 (멜론/벅스식) — app.js 본체와 동일 로직 ──
    // ① 한 바퀴 중복 없이 전곡 ② 닫았다 열면 새 순서 ③ 전곡 소진 시 자동 재셔플.
    //   재생 중 재생성(reuse=true)=순서 유지 / 닫았다 열기(reuse=false)=새 순서.
    _playlistSignature() {
        const n = this.playlist.length;
        if (!n) return 'empty';
        const key = (t) => (t && (t.path || t.fullName || t.url || t.name)) || '';
        return n + '|' + key(this.playlist[0]) + '|' + key(this.playlist[n - 1]);
    }
    _isValidShuffleOrder(arr) {
        if (!Array.isArray(arr) || arr.length !== this.playlist.length) return false;
        const seen = new Array(arr.length).fill(false);
        for (const v of arr) {
            if (!Number.isInteger(v) || v < 0 || v >= arr.length || seen[v]) return false;
            seen[v] = true;
        }
        return true;
    }
    _saveShuffleOrder() {
        try {
            localStorage.setItem('fap-shuffle-order', JSON.stringify({
                sig: this._playlistSignature(),
                order: this._shuffleOrder,
                played: Array.from(this._shufflePlayed || [])
            }));
        } catch (e) { /* quota/비활성 — 무시 */ }
    }
    _ensureShuffleOrder(reuse) {
        if (reuse) {
            try {
                const saved = localStorage.getItem('fap-shuffle-order');
                if (saved) {
                    const obj = JSON.parse(saved);
                    if (obj && obj.sig === this._playlistSignature() && this._isValidShuffleOrder(obj.order)) {
                        this._shuffleOrder = obj.order;
                        this._shufflePlayed = new Set(
                            Array.isArray(obj.played) ? obj.played.filter(v => Number.isInteger(v) && v >= 0 && v < obj.order.length) : []
                        );
                        return;
                    }
                }
            } catch (e) { /* 파싱/localStorage 실패 → 아래서 새로 생성 */ }
        }
        this._buildShuffleOrder();
        this._shufflePlayed = new Set();
        this._saveShuffleOrder();
    }
    _markShufflePlayed(idx) {
        // _loadTrack에서 호출: 재생한 곡 기록 → 전곡 한 바퀴 소진 시 자동 재셔플.
        if (!this.shuffle) return;
        if (!this._shufflePlayed) this._shufflePlayed = new Set();
        // ★ (2026-11-01 11:34, 39차 점검) 반복 끔이면 마지막 곡을 불러오는 순간 다시 섞여 곡 끝에서 멈추지 않고
        //   계속 재생됐음 → 반복 끔에서는 이번 추가로 한 바퀴가 찬 경우 다시 섞지 않음(곡 끝 _onEnded 가 멈춤).
        //   이미 다 찬 상태에서 새로 고른 곡이면 새 바퀴로 시작.
        const _wasFull = this.playlist.length > 0 && this._shufflePlayed.size >= this.playlist.length;
        this._shufflePlayed.add(idx);
        if (this.loop === 'none' && !_wasFull) { this._saveShuffleOrder(); return; }
        if (this.playlist.length > 0 && this._shufflePlayed.size >= this.playlist.length) {
            this._buildShuffleOrder();
            this._shufflePlayed = new Set([idx]);
        }
        this._saveShuffleOrder();
    }

    // ── Volume helpers (iOS GainNode / PC audio.volume) ──
    _getVolume() { return this._volume; }
    _setVolume(v) {
        this._volume = Math.max(0, Math.min(1, v));
        this.audio.volume = this._volume;
    }

    // ── Visualizer (5가지 모드: 막대/미러막대/파형/물결/피크막대) ──
    _initVisualizer() {
        if (this._visInitialized || this._visFailed) return;
        if (!this.$.visualizer) return;
        
        // iOS: MediaElementSource 연결 시 백그라운드 재생이 끊기는 이슈 있음
        // 백그라운드 재생 + MediaSession이 비주얼보다 중요하므로 iOS에서는 비활성화
        // (iOS 26.5 실기기 재확인: 잠금화면 시 재생 끊김 + 스크롤 무반응 → 차단 유지)
        // ★ 주의: 이 파일(fs-audio-player.js=공유)과 app.js(본체)에 FSAudioPlayer가 2개로 분리됨.
        //   비주얼라이저 관련 수정 시 양쪽 파일 모두 손봐야 일반/공유 동작이 일치함.
        if (this._isIOS) {
            this._visFailed = true;
            this.$.visualizer.style.display = 'none';
            return;
        }
        
        try {
            const AC = window.AudioContext || window.webkitAudioContext;
            if (!AC) { this._visFailed = true; return; }
            
            this._audioCtx = new AC();
            this._analyser = this._audioCtx.createAnalyser();
            // fftSize 2048: 저음 해상도 증가 (22Hz까지 세밀)
            // audioMotion-analyzer는 기본 8192 사용, 하지만 40px 높이엔 2048도 충분
            this._analyser.fftSize = 2048;
            // audioMotion 기본 smoothing (0.7) — 너무 높으면 둔하고 너무 낮으면 떨림
            this._analyser.smoothingTimeConstant = 0.7;
            // 동적 범위 — MDN 공식 예제와 동일
            this._analyser.minDecibels = -85;
            this._analyser.maxDecibels = -25;
            
            // MediaElementSource는 audio 당 한 번만 생성 가능
            this._mediaSource = this._audioCtx.createMediaElementSource(this.audio);
            // ★ (2026-10-11) 이퀄라이저(fs-eq.js) — 소리 → EQ 필터 줄(끄면 0dB 통과) → 분석기 → 출력. 못 끼우면 종전처럼 소리 → 분석기.
            //   이 경로는 비주얼라이저 때문에 원래 있던 것(아이폰은 비주얼라이저와 함께 꺼져 EQ 도 없음). EQ 설정은 음악용(동영상과 따로).
            this._eqOut = this._mediaSource;
            try {
                if (window.FSEQ && FSEQ.supported) {
                    this._eqChain = FSEQ.createChain(this._audioCtx, 'music');
                    if (this._eqChain) { this._mediaSource.connect(this._eqChain.input); this._eqOut = this._eqChain.output; }
                }
            } catch (eqErr) {
                try { this._mediaSource.disconnect(); } catch (x) {}
                try { if (this._eqChain) this._eqChain.dispose(); } catch (x) {}
                this._eqChain = null; this._eqOut = this._mediaSource;
            }
            this._eqOut.connect(this._analyser);
            this._analyser.connect(this._audioCtx.destination);
            
            const bufferLength = this._analyser.frequencyBinCount;  // 512
            this._visFreqData = new Uint8Array(bufferLength);
            this._visTimeData = new Uint8Array(bufferLength);
            
            // 1/6 옥타브 밴드 매핑 (_visBars는 _buildLogBandMap 내부에서 설정됨)
            // 44.1kHz 기준 약 55개 밴드 (30Hz ~ 16kHz)
            this._visBandMap = this._buildLogBandMap(bufferLength);
            
            // 각 밴드의 현재값/피크 (밴드 수 확정 후 할당)
            this._visBandValues = new Float32Array(this._visBars);
            this._visPeaks = new Float32Array(this._visBars);
            this._visPeakVelocity = new Float32Array(this._visBars);
            
            // ★ VU 미터용 스테레오 분리 (v5.8.1d)
            //   기존 그래프(mediaSource → analyser → destination) 유지하면서 VU 분석만 추가
            //   ChannelSplitter는 destination에 연결 안 함 → 기존 오디오 흐름 영향 없음 (passive monitoring)
            try {
                this._vuSplitter = this._audioCtx.createChannelSplitter(2);
                this._vuAnalyserL = this._audioCtx.createAnalyser();
                this._vuAnalyserR = this._audioCtx.createAnalyser();
                this._vuAnalyserL.fftSize = 1024;
                this._vuAnalyserR.fftSize = 1024;
                this._vuAnalyserL.smoothingTimeConstant = 0;
                this._vuAnalyserR.smoothingTimeConstant = 0;
                (this._eqOut || this._mediaSource).connect(this._vuSplitter);   // ★ (2026-10-11) EQ 뒤 소리(들리는 그대로)를 잰다
                this._vuSplitter.connect(this._vuAnalyserL, 0);
                this._vuSplitter.connect(this._vuAnalyserR, 1);
                this._vuTimeDataL = new Float32Array(this._vuAnalyserL.fftSize);
                this._vuTimeDataR = new Float32Array(this._vuAnalyserR.fftSize);
                this._vuLevelL = -60;
                this._vuLevelR = -60;
                this._vuPeakHoldTimeL = 0;
                this._vuPeakHoldTimeR = 0;
                // 백라이트 항상 ON 고정
                this._vuBacklight = true;
            } catch(e) {
                this._vuSplitter = null;
                console.warn('[VU] stereo splitter init failed, VU mode disabled:', e?.message);
            }
            
            // 모드 설정 (localStorage에서 복원, 기본: bars)
            this._visModes = ['bars', 'mirror', 'wave', 'ripple', 'peak', 'vu', 'vuled'];
            try {
                const saved = localStorage.getItem('fap_vis_mode');
                this._visModeIdx = saved ? Math.max(0, this._visModes.indexOf(saved)) : 0;
                if (this._visModeIdx < 0) this._visModeIdx = 0;
            } catch(e) { this._visModeIdx = 0; }
            
            this._visInitialized = true;
            // 호출자(play 이벤트)에서 _startVisualizer 호출 — 여기서는 중복 호출 안 함
        } catch(e) {
            // 부분 초기화 실패: AudioContext 정리하여 audio 출력 복구
            // createMediaElementSource 이후 connect 실패 시 audio가 막힐 수 있음
            console.warn('[FSAudioPlayer] Visualizer init failed:', e.message);
            this._visFailed = true;
            try {
                if (this._eqChain) { try { this._eqChain.dispose(); } catch (x) {} this._eqChain = null; this._eqOut = null; }   // ★ (2026-10-11) EQ 필터 줄도 정리
                if (this._mediaSource) {
                    this._mediaSource.disconnect();
                    this._mediaSource = null;
                }
                if (this._analyser) {
                    this._analyser.disconnect();
                    this._analyser = null;
                }
                if (this._audioCtx) {
                    this._audioCtx.close();
                    this._audioCtx = null;
                }
            } catch(e2) {}
            if (this.$.visualizer) this.$.visualizer.style.display = 'none';
        }
    }
    
    // FFT bin → 로그 스케일 밴드 매핑
    // 표준 1/3 옥타브 밴드 중심 주파수 기반 (ANSI S1.11-2004 / IEC 61260)
    // 이는 전문 스펙트럼 분석기에서 사용하는 방식과 동일
    _buildLogBandMap(binCount) {
        const sampleRate = (this._audioCtx && this._audioCtx.sampleRate) || 44100;
        const nyquist = sampleRate / 2;
        const hzPerBin = nyquist / binCount;
        
        // 1/6 옥타브 밴드 (표준 1/3옥타브보다 2배 세밀)
        // 30Hz에서 시작해 매 스텝마다 2^(1/6) 배씩 증가
        // 30 ~ 16000Hz 범위 → 약 55개 밴드
        const minHz = 30;
        const maxHz = Math.min(16000, nyquist * 0.9);  // nyquist보다 여유 있게
        const octaveFraction = 6;  // 1/6 옥타브
        const ratio = Math.pow(2, 1 / octaveFraction);
        
        const map = [];
        let centerFreq = minHz;
        while (centerFreq <= maxHz) {
            // 밴드의 경계 주파수 (중심의 -1/2 ~ +1/2 스텝)
            const freqLow = centerFreq / Math.pow(ratio, 0.5);
            const freqHigh = centerFreq * Math.pow(ratio, 0.5);
            const binLow = Math.max(1, Math.floor(freqLow / hzPerBin));
            const binHigh = Math.min(binCount - 1, Math.max(binLow + 1, Math.ceil(freqHigh / hzPerBin)));
            map.push([binLow, binHigh]);
            centerFreq *= ratio;
        }
        // 실제 밴드 수로 업데이트
        this._visBars = map.length;
        return map;
    }
    
    // 주파수 데이터를 로그 밴드로 변환 (0~1 float)
    // audioMotion-analyzer 방식: 밴드 내 peak 값 사용, 인위적 보정 없음
    // (AnalyserNode의 minDecibels/maxDecibels로 이미 dB → byte 변환 시 스케일링됨)
    _updateBandValues() {
        const data = this._visFreqData;
        const map = this._visBandMap;
        const values = this._visBandValues;
        const bars = this._visBars;
        for (let i = 0; i < bars; i++) {
            const [lo, hi] = map[i];
            // 해당 밴드에서 가장 강한 bin 값 (표준 스펙트럼 분석기 방식)
            let peak = 0;
            for (let j = lo; j < hi; j++) {
                if (data[j] > peak) peak = data[j];
            }
            values[i] = peak / 255;
        }
    }
    
    _startVisualizer() {
        if (!this._visInitialized || this._visRunning) return;
        this._visRunning = true;
        
        // ★ (2026-10-08) 'suspended' 뿐 아니라 사파리 전용 'interrupted' 도(탐색기와 같음)
        this._resumeAudioCtx();
        
        const canvas = this.$.visualizer;
        const ctx = canvas.getContext('2d');
        
        const resize = () => {
            const dpr = window.devicePixelRatio || 1;
            // ★ VU 모드 캔버스 크기 동적 조정 (v5.8.1d)
            const currentMode = this._visModes && this._visModes[this._visModeIdx];
            const isVuMode = currentMode === 'vu';
            const isVuLedMode = currentMode === 'vuled';
            if (isVuMode) {
                canvas.classList.add('vu-mode');
                canvas.classList.remove('vuled-mode');
            } else if (isVuLedMode) {
                canvas.classList.add('vuled-mode');
                canvas.classList.remove('vu-mode');
                if (this._vuSvgRoot) this._vuSvgRoot.style.display = 'none';
            } else {
                canvas.classList.remove('vu-mode');
                canvas.classList.remove('vuled-mode');
                if (this._vuSvgRoot) this._vuSvgRoot.style.display = 'none';
            }
            const cssW = canvas.offsetWidth || 600;
            const cssH = canvas.offsetHeight || (isVuMode ? 180 : (isVuLedMode ? 60 : 40));
            canvas.width = cssW * dpr;
            canvas.height = cssH * dpr;
            ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
            this._visCssW = cssW;
            this._visCssH = cssH;
        };
        resize();
        this._visResizeHandler = resize;
        window.addEventListener('resize', resize);
        
        const draw = () => {
            if (!this._visRunning || this._destroyed) return;
            this._visRafId = requestAnimationFrame(draw);
            
            if (document.hidden) return;
            if (this._visEnabled === false) return; // 비주얼라이저 OFF — 그리기 스킵 (CPU 절약)
            
            const cssW = this._visCssW;
            const cssH = this._visCssH;
            const mode = this._visModes[this._visModeIdx];
            
            // VU/VU LED 모드는 _vuAnalyserL/R 사용 — _analyser 데이터 불필요
            // 단, VU 인프라 없으면 bars fallback 위해 데이터 갱신 필요
            const isVuModeActive = (mode === 'vu' || mode === 'vuled');
            const vuInfraReady = this._vuSplitter && this._vuAnalyserL && this._vuAnalyserR;
            const skipAnalyser = isVuModeActive && vuInfraReady;
            
            if (!skipAnalyser) {
                if (mode === 'wave') {
                    this._analyser.getByteTimeDomainData(this._visTimeData);
                } else {
                    this._analyser.getByteFrequencyData(this._visFreqData);
                    this._updateBandValues();
                }
            }
            
            ctx.clearRect(0, 0, cssW, cssH);
            
            switch (mode) {
                case 'bars': this._drawBars(ctx, cssW, cssH); break;
                case 'mirror': this._drawMirror(ctx, cssW, cssH); break;
                case 'wave': this._drawWave(ctx, cssW, cssH); break;
                case 'ripple': this._drawRipple(ctx, cssW, cssH); break;
                case 'peak': this._drawPeakBars(ctx, cssW, cssH); break;
                case 'vu': this._drawVU(ctx, cssW, cssH); break;
                case 'vuled': this._drawVuLed(ctx, cssW, cssH); break;
            }
        };
        draw();
    }
    
    // 공통: 하단→상단 그라디언트 (사용자 선택 색상)
    _visGradient(ctx, y0, y1) {
        // 현재 선택된 색상 팔레트 가져오기
        const palette = (this._visColors || []).find(c => c.id === this._currentVisColor);
        const colors = palette ? palette.colors : ['#667eea', '#ec4899'];
        const g = ctx.createLinearGradient(0, y0, 0, y1);
        // 색상 배열을 0~1 범위에 고르게 분배
        const n = colors.length;
        if (n === 1) {
            g.addColorStop(0, colors[0]);
            g.addColorStop(1, colors[0]);
        } else {
            for (let i = 0; i < n; i++) {
                g.addColorStop(i / (n - 1), colors[i]);
            }
        }
        return g;
    }
    
    // 색상 팔레트의 첫/마지막 색상 (Ripple 등에서 사용)
    _visGradientColors() {
        const palette = (this._visColors || []).find(c => c.id === this._currentVisColor);
        const colors = palette ? palette.colors : ['#667eea', '#ec4899'];
        return {
            bottom: colors[0],
            top: colors[colors.length - 1],
        };
    }
    
    // hex 색상을 rgba(r,g,b,a)로 변환 (Ripple 반투명 채움용)
    _hexToRgba(hex, alpha) {
        if (!hex || hex[0] !== '#') return `rgba(102,126,234,${alpha})`;
        let h = hex.substring(1);
        if (h.length === 3) h = h.split('').map(c => c + c).join('');
        if (h.length !== 6) return `rgba(102,126,234,${alpha})`;
        const r = parseInt(h.substring(0, 2), 16);
        const g = parseInt(h.substring(2, 4), 16);
        const b = parseInt(h.substring(4, 6), 16);
        return `rgba(${r},${g},${b},${alpha})`;
    }
    
    // 모드 1: 막대 그래프 (기본)
    _drawBars(ctx, w, h) {
        const bars = this._visBars;
        const barWidth = w / bars;
        const barGap = Math.max(1, Math.floor(barWidth * 0.2));
        const drawWidth = Math.max(1, barWidth - barGap);
        for (let i = 0; i < bars; i++) {
            const v = this._visBandValues[i];
            const barHeight = Math.max(1, v * h);
            const x = i * barWidth;
            const y = h - barHeight;
            ctx.fillStyle = this._visGradient(ctx, h, y);
            ctx.fillRect(x, y, drawWidth, barHeight);
        }
    }
    
    // 모드 2: 미러 막대 (상하 대칭)
    _drawMirror(ctx, w, h) {
        const bars = this._visBars;
        const barWidth = w / bars;
        const barGap = Math.max(1, Math.floor(barWidth * 0.2));
        const drawWidth = Math.max(1, barWidth - barGap);
        const center = h / 2;
        for (let i = 0; i < bars; i++) {
            const v = this._visBandValues[i];
            const half = (v * h) / 2;
            const x = i * barWidth;
            ctx.fillStyle = this._visGradient(ctx, center + half, center - half);
            ctx.fillRect(x, center - half, drawWidth, half * 2);
        }
    }
    
    // 모드 3: 파형 (오실로스코프)
    _drawWave(ctx, w, h) {
        const data = this._visTimeData;
        const len = data.length;
        const sliceWidth = w / len;
        ctx.lineWidth = 1.5;
        ctx.strokeStyle = this._visGradient(ctx, h, 0);
        ctx.beginPath();
        let x = 0;
        for (let i = 0; i < len; i++) {
            const v = data[i] / 128.0;  // 0~2 (128이 중심)
            const y = (v * h) / 2;
            if (i === 0) ctx.moveTo(x, y);
            else ctx.lineTo(x, y);
            x += sliceWidth;
        }
        ctx.stroke();
    }
    
    // 모드 4: 물결 (영역 채움 스펙트럼)
    _drawRipple(ctx, w, h) {
        const bars = this._visBars;
        const step = w / (bars - 1);
        ctx.beginPath();
        ctx.moveTo(0, h);
        // 상단 곡선
        for (let i = 0; i < bars; i++) {
            const v = this._visBandValues[i];
            const x = i * step;
            const y = h - v * h;
            if (i === 0) ctx.lineTo(x, y);
            else {
                // quadraticCurveTo로 부드럽게
                const prevV = this._visBandValues[i - 1];
                const prevX = (i - 1) * step;
                const prevY = h - prevV * h;
                const cx = (prevX + x) / 2;
                const cy = (prevY + y) / 2;
                ctx.quadraticCurveTo(prevX, prevY, cx, cy);
            }
        }
        ctx.lineTo(w, h);
        ctx.closePath();
        // 채우기 (현재 색상 팔레트 적용)
        const palColors = this._visGradientColors();
        const fillGrad = ctx.createLinearGradient(0, h, 0, 0);
        fillGrad.addColorStop(0, this._hexToRgba(palColors.bottom, 0.2));
        fillGrad.addColorStop(1, this._hexToRgba(palColors.top, 0.9));
        ctx.fillStyle = fillGrad;
        ctx.fill();
        // 상단 라인 강조 (팔레트 상단 색상)
        ctx.strokeStyle = palColors.top;
        ctx.lineWidth = 1.2;
        ctx.stroke();
    }
    
    // 모드 5: 피크 막대 (막대 + 상단 피크 dot hold)
    _drawPeakBars(ctx, w, h) {
        const bars = this._visBars;
        const barWidth = w / bars;
        const barGap = Math.max(1, Math.floor(barWidth * 0.2));
        const drawWidth = Math.max(1, barWidth - barGap);
        const peakHeight = 2;  // 피크 dot 두께
        
        for (let i = 0; i < bars; i++) {
            const v = this._visBandValues[i];
            const barHeight = Math.max(1, v * h);
            const x = i * barWidth;
            const y = h - barHeight;
            
            // 막대 (약간 투명)
            ctx.fillStyle = this._visGradient(ctx, h, y);
            ctx.globalAlpha = 0.85;
            ctx.fillRect(x, y, drawWidth, barHeight);
            ctx.globalAlpha = 1;
            
            // 피크 업데이트 (중력 시뮬레이션)
            if (v > this._visPeaks[i]) {
                this._visPeaks[i] = v;
                this._visPeakVelocity[i] = 0;
            } else {
                // 중력으로 천천히 떨어짐
                this._visPeakVelocity[i] += 0.0008;
                this._visPeaks[i] = Math.max(0, this._visPeaks[i] - this._visPeakVelocity[i]);
            }
            
            // 피크 dot (팔레트 상단 색상)
            const peakY = h - this._visPeaks[i] * h;
            if (!this._visPeakColor) this._visPeakColor = this._visGradientColors().top;
            ctx.fillStyle = this._visPeakColor;
            ctx.fillRect(x, Math.max(0, peakY - peakHeight), drawWidth, peakHeight);
        }
    }
    
    // 클릭/탭으로 모드 순환
    _cycleVisualizerMode() {
        // 초기화 안 됐어도 모드는 바꿀 수 있음 (재생 시작 후 즉시 적용)
        // _visModes가 없으면 기본 배열 사용
        if (!this._visModes) this._visModes = ['bars', 'mirror', 'wave', 'ripple', 'peak', 'vu', 'vuled'];
        if (typeof this._visModeIdx !== 'number') this._visModeIdx = 0;
        this._visModeIdx = (this._visModeIdx + 1) % this._visModes.length;
        // 피크 초기화
        if (this._visPeaks) this._visPeaks.fill(0);
        if (this._visPeakVelocity) this._visPeakVelocity.fill(0);
        try {
            localStorage.setItem('fap_vis_mode', this._visModes[this._visModeIdx]);
        } catch(e) {}
        // ★ 모드 변경 시 캔버스 크기 재조정 (v5.8.1d)
        if (this._visResizeHandler) this._visResizeHandler();
        // 모드 변경 라벨 표시
        this._showVisModeLabel();
    }
    
    // ── VU 미터 (스테레오 아날로그 게이지, v5.8.1d 재작업 v6 — 카세트 데크 스타일) ──
    //   디자인 참고: 펜닐님 제공 카세트 데크 VU 미터 이미지
    //   - 노란 백라이트 배경 (#f5e6a8 → #e8d28a)
    //   - 호 라인 없음 (눈금 + 라벨만 호 형태로 배치)
    //   - 메인 라벨: -20 -10 -7 -5 -3 -2 -1 0 1 2 3 5
    //   - 빨강 영역: 0 초과 (1, 2, 3, 5)
    //   - 짧은 눈금 마크
    //   - VU 텍스트 (호 안쪽 가운데)
    //   - 얇은 검정 바늘 + 회전축
    //   - 좌상단 백라이트 토글
    // ── VU 미터 (스테레오 SVG, v5.8.1d 9th rev: Jun-Murakami 스타일) ──
    //   디자인: github.com/Jun-Murakami/vu-meter-react (MIT) 차용
    //   - SVG 베젤/눈금/숫자, div 바늘 (CSS transform 회전), div 피크 램프
    //   - Piecewise interpolation으로 dB→각도 매핑 (실측 비선형)
    //   - VU ballistics: 1차 lowpass, 300ms attack/release
    //   - 좌/우 미터 2개를 캔버스 위에 절대배치 오버레이
    //   - VU 모드 진입 시 SVG 보임, 캔버스 클리어 / 모드 해제 시 SVG 숨김
    // ── VU 미터 (스테레오 SVG, v5.8.1d 10th rev) ──
    //   디자인: github.com/Jun-Murakami/vu-meter-react (MIT) + matteovinci/angular-vumeter (MIT) 차용
    //   - SVG 한 장 안에 베젤/눈금/숫자/바늘/피크 모두 포함
    //   - 바늘 = SVG <line> + transform="rotate(deg cx cy)" (회전축이 viewBox 좌표계 → 항상 호 중심과 일치)
    //   - 캔버스를 wrapper div로 감싸 SVG 오버레이가 캔버스 영역에만 정확히 매칭
    //   - Piecewise interpolation, VU ballistics 300ms, 피크 1s 홀드 + 5s 페이드
    _drawVU(ctx, w, h) {
        if (!this._vuSplitter || !this._vuAnalyserL || !this._vuAnalyserR) {
            this._drawBars(ctx, w, h);
            return;
        }
        if (!this._vuSvgInitialized) {
            this._initVUSvgOverlay();
            this._vuSvgInitialized = true;
        }
        if (this._vuSvgRoot) this._vuSvgRoot.style.display = 'flex';
        ctx.clearRect(0, 0, w, h);
        
        // RMS → dBFS → VU
        this._vuAnalyserL.getFloatTimeDomainData(this._vuTimeDataL);
        this._vuAnalyserR.getFloatTimeDomainData(this._vuTimeDataR);
        let sumL = 0, sumR = 0;
        const n = this._vuTimeDataL.length;
        for (let i = 0; i < n; i++) {
            sumL += this._vuTimeDataL[i] * this._vuTimeDataL[i];
            sumR += this._vuTimeDataR[i] * this._vuTimeDataR[i];
        }
        const rmsL = Math.sqrt(sumL / n);
        const rmsR = Math.sqrt(sumR / n);
        const dbL = rmsL > 0 ? 20 * Math.log10(rmsL) : -100;
        const dbR = rmsR > 0 ? 20 * Math.log10(rmsR) : -100;
        const vuL = dbL - (-14);
        const vuR = dbR - (-14);
        
        // Piecewise interpolation — 22nd rev: 균일 간격, 0VU=+12°
        const vuToAngle = (v) => {
            if (v <= -20) return -25;
            if (v >= 3) return 24;
            if (v <= -10) return -25 + ((v + 20) / 10) * 5;
            if (v <= -7)  return -20 + ((v + 10) / 3) * 5;
            if (v <= -5)  return -15 + ((v + 7)  / 2) * 5;
            if (v <= -3)  return -10 + ((v + 5)  / 2) * 5;
            if (v <= -2)  return -5  + ((v + 3)  / 1) * 5;
            if (v <= -1)  return  0  + ((v + 2)  / 1) * 6;
            if (v <= 0)   return  6  + ((v + 1) / 1) * 6;
            if (v <= 1)   return 12  + (v / 1) * 4;
            if (v <= 2)   return 16  + ((v - 1) / 1) * 4;
            if (v <= 3)   return 20  + ((v - 2) / 1) * 4;
            return 24;
        };
        
        const targetL = vuToAngle(vuL);
        const targetR = vuToAngle(vuR);
        
        // ballistics 300ms
        const now = performance.now();
        if (typeof this._vuLastTime !== 'number') this._vuLastTime = now;
        const dt = Math.min(0.1, (now - this._vuLastTime) / 1000);
        this._vuLastTime = now;
        const coeff = 1 - Math.exp(-dt / 0.3);
        if (typeof this._vuAngleL !== 'number') { this._vuAngleL = -25; this._vuAngleR = -25; }
        this._vuAngleL += (targetL - this._vuAngleL) * coeff;
        this._vuAngleR += (targetR - this._vuAngleR) * coeff;
        
        // peak — 클립 임계값 +23°
        const HOLD = 1000, FADE = 5000, CLIP = 23;
        if (this._vuAngleL >= CLIP) this._vuPeakClipL = now;
        if (this._vuAngleR >= CLIP) this._vuPeakClipR = now;
        const peakI = (t) => {
            if (!t) return 0;
            const ms = now - t;
            if (ms <= HOLD) return 1;
            return Math.max(0, 1 - (ms - HOLD) / FADE);
        };
        
        this._updateVUMeter(this._vuMeterL, this._vuAngleL, peakI(this._vuPeakClipL));
        this._updateVUMeter(this._vuMeterR, this._vuAngleR, peakI(this._vuPeakClipR));
    }
    
    // ── LED 디지털 VU 미터 (가로형, 14b rev) ──
    _drawVuLed(ctx, w, h) {
        if (!this._vuSplitter || !this._vuAnalyserL || !this._vuAnalyserR) {
            this._drawBars(ctx, w, h);
            return;
        }
        if (this._vuSvgRoot) this._vuSvgRoot.style.display = 'none';
        
        ctx.clearRect(0, 0, w, h);
        
        this._vuAnalyserL.getFloatTimeDomainData(this._vuTimeDataL);
        this._vuAnalyserR.getFloatTimeDomainData(this._vuTimeDataR);
        let sumL = 0, sumR = 0;
        const n = this._vuTimeDataL.length;
        for (let i = 0; i < n; i++) {
            sumL += this._vuTimeDataL[i] * this._vuTimeDataL[i];
            sumR += this._vuTimeDataR[i] * this._vuTimeDataR[i];
        }
        const rmsL = Math.sqrt(sumL / n);
        const rmsR = Math.sqrt(sumR / n);
        const dbL = rmsL > 0 ? 20 * Math.log10(rmsL) : -100;
        const dbR = rmsR > 0 ? 20 * Math.log10(rmsR) : -100;
        const vuL = dbL - (-14);
        const vuR = dbR - (-14);
        
        const now = performance.now();
        if (typeof this._vuLedLastTime !== 'number') this._vuLedLastTime = now;
        const dt = Math.min(0.1, (now - this._vuLedLastTime) / 1000);
        this._vuLedLastTime = now;
        const coeff = 1 - Math.exp(-dt / 0.05);
        if (typeof this._vuLedL !== 'number') { this._vuLedL = -25; this._vuLedR = -25; }
        this._vuLedL += (vuL - this._vuLedL) * coeff;
        this._vuLedR += (vuR - this._vuLedR) * coeff;
        
        const HOLD = 1500;
        if (typeof this._vuLedPeakL !== 'number') { this._vuLedPeakL = -25; this._vuLedPeakR = -25; this._vuLedPeakTL = 0; this._vuLedPeakTR = 0; }
        if (this._vuLedL >= this._vuLedPeakL || (now - this._vuLedPeakTL) > HOLD) {
            this._vuLedPeakL = this._vuLedL;
            this._vuLedPeakTL = now;
        }
        if (this._vuLedR >= this._vuLedPeakR || (now - this._vuLedPeakTR) > HOLD) {
            this._vuLedPeakR = this._vuLedR;
            this._vuLedPeakTR = now;
        }
        if ((now - this._vuLedPeakTL) > HOLD) this._vuLedPeakL -= dt * 12;
        if ((now - this._vuLedPeakTR) > HOLD) this._vuLedPeakR -= dt * 12;
        
        const VU_MIN = -25, VU_MAX = 8;
        const VU_RANGE = VU_MAX - VU_MIN;
        const N_SEG = 33;
        const RED_FROM_VU = -1;
        
        const padL = 18, padR = 24, padT = 10, padB = 10;
        const innerW = w - padL - padR;
        const innerH = h - padT - padB;
        const rowH = (innerH - 2) / 2;
        const segW = innerW / N_SEG;
        const segGap = Math.max(1, segW * 0.15);
        const segActualW = segW - segGap;
        
        const labelTicks = [
            { vu: -20, label: '-20' }, { vu: -15, label: '-15' }, { vu: -10, label: '-10' },
            { vu: -7,  label: '-7'  }, { vu: -5,  label: '-5'  }, { vu: -3,  label: '-3'  },
            { vu: -1,  label: '-1'  }, { vu: 0,   label: '0'   }, { vu: 1,   label: '1'   },
            { vu: 3,   label: '3'   }, { vu: 5,   label: '5'   }, { vu: 8,   label: '+8'  }
        ];
        ctx.font = '600 8px monospace';
        ctx.textAlign = 'center';
        ctx.textBaseline = 'middle';
        labelTicks.forEach(t => {
            const ratio = (t.vu - VU_MIN) / VU_RANGE;
            const x = padL + ratio * innerW;
            ctx.fillStyle = t.vu >= RED_FROM_VU ? '#ff5252' : '#888';
            ctx.fillText(t.label, x, padT / 2);
            ctx.fillText(t.label, x, h - padB / 2);
        });
        
        ctx.fillStyle = '#888';
        ctx.textAlign = 'left';
        ctx.fillText('dB', w - padR + 4, padT / 2);
        ctx.fillText('dB', w - padR + 4, h - padB / 2);
        
        ctx.fillStyle = '#aaa';
        ctx.font = '700 11px monospace';
        ctx.textAlign = 'center';
        ctx.fillText('L', padL / 2, padT + rowH / 2);
        ctx.fillText('R', padL / 2, padT + rowH + 2 + rowH / 2);
        
        this._drawLedRow(ctx, padL, padT, segW, segActualW, segGap, rowH, N_SEG, VU_MIN, VU_RANGE, RED_FROM_VU, this._vuLedL, this._vuLedPeakL);
        this._drawLedRow(ctx, padL, padT + rowH + 2, segW, segActualW, segGap, rowH, N_SEG, VU_MIN, VU_RANGE, RED_FROM_VU, this._vuLedR, this._vuLedPeakR);
    }
    
    _drawLedRow(ctx, x0, y0, segW, segActualW, segGap, rowH, N, VU_MIN, VU_RANGE, RED_FROM, level, peak) {
        const segPerVU = N / VU_RANGE;
        const activeIdx = Math.floor((level - VU_MIN) * segPerVU);
        const peakIdx = Math.floor((peak - VU_MIN) * segPerVU);
        
        for (let i = 0; i < N; i++) {
            const segVu = VU_MIN + (i / segPerVU);
            const isRed = segVu >= RED_FROM;
            const isActive = i <= activeIdx;
            const isPeak = i === peakIdx && peakIdx >= 0;
            
            const x = x0 + i * segW;
            const sx = x + segGap / 2;
            const sw = segActualW;
            
            ctx.fillStyle = isRed ? 'rgba(50,15,15,0.9)' : 'rgba(15,25,15,0.9)';
            ctx.fillRect(sx, y0, sw, rowH);
            
            if (isActive || isPeak) {
                if (isRed) {
                    ctx.fillStyle = isPeak ? '#ff8080' : '#ff3030';
                    ctx.shadowColor = '#ff5252';
                } else {
                    ctx.fillStyle = isPeak ? '#7dff7d' : '#22dd22';
                    ctx.shadowColor = '#33ff33';
                }
                ctx.shadowBlur = isPeak ? 6 : 3;
                ctx.fillRect(sx, y0, sw, rowH);
                ctx.shadowBlur = 0;
                
                const grad = ctx.createLinearGradient(sx, y0, sx, y0 + rowH);
                grad.addColorStop(0, 'rgba(255,255,255,0.25)');
                grad.addColorStop(0.5, 'rgba(255,255,255,0)');
                grad.addColorStop(1, 'rgba(0,0,0,0.2)');
                ctx.fillStyle = grad;
                ctx.fillRect(sx, y0, sw, rowH);
            }
        }
    }
    
    /**
     * SVG 오버레이 초기화
     * - 캔버스를 wrapper div로 감싸 SVG가 캔버스 영역에만 정확히 매칭되게 함
     */
    _initVUSvgOverlay() {
        const canvas = this.$.visualizer;
        if (!canvas || !canvas.parentElement) return;
        
        // 캔버스 wrapper 생성 (이미 있으면 재사용)
        let wrap = canvas.parentElement.querySelector('.fap-vu-canvas-wrap');
        if (!wrap) {
            wrap = document.createElement('div');
            wrap.className = 'fap-vu-canvas-wrap';
            wrap.style.cssText = 'position:relative;width:100%;display:block;';
            canvas.parentElement.insertBefore(wrap, canvas);
            wrap.appendChild(canvas);
        }
        this._vuCanvasWrap = wrap;
        
        const root = document.createElement('div');
        root.className = 'fap-vu-svg-root';
        root.style.cssText = 'position:absolute;left:0;top:0;width:100%;height:100%;display:none;align-items:center;justify-content:center;gap:10px;padding:0 8px;box-sizing:border-box;pointer-events:none;';
        
        this._vuMeterL = this._createVUMeterElement('L');
        this._vuMeterR = this._createVUMeterElement('R');
        root.appendChild(this._vuMeterL.box);
        root.appendChild(this._vuMeterR.box);
        
        // 백라이트 항상 ON 고정 (15th rev: 토글 버튼 제거)
        this._vuBacklight = true;
        this._applyVUBacklight();
        
        wrap.appendChild(root);
        this._vuSvgRoot = root;
    }
    
    /**
     * 백라이트 색상 적용 (CSS variable로 일괄 갱신)
     */
    /**
     * 백라이트 색상 적용 — 맥킨토시 스타일 (시안 글로우 ON / 어두운 OFF)
     */
    _applyVUBacklight() {
        if (!this._vuMeterL || !this._vuMeterR) return;
        const on = this._vuBacklight;
        const apply = (m) => {
            // 박스 배경 (검정 페이스)
            const bgColor = on ? '#0a1218' : '#080a0c';
            m.box.style.background = bgColor;
            m.box.style.borderColor = on ? '#2a3a4a' : '#1a1f25';
            m.bgRect.setAttribute('fill', bgColor);
            
            // 시안 백라이트 그라디언트 (페이스 위에 깔리는 빛)
            const glow = m.svg.querySelector('.vu-glow');
            if (glow) glow.setAttribute('opacity', on ? '1' : '0');
            
            // 눈금/숫자 색상 — 백라이트 ON에서 시안빛 흰색, OFF에서 회색
            const tickColor = on ? '#e8f7fb' : '#3a4248';
            const labelColor = on ? '#e8f7fb' : '#3a4248';
            const arcColor = on ? 'rgba(180,232,245,0.4)' : 'rgba(80,90,100,0.3)';
            const plusColor = on ? '#ff5252' : '#5a2020';
            const logoColor = on ? '#4dd0e1' : '#2a3a40';
            
            m.svg.querySelectorAll('.vu-tick').forEach(el => el.setAttribute('stroke', el.dataset.plus === '1' ? plusColor : tickColor));
            m.svg.querySelectorAll('.vu-num').forEach(el => el.setAttribute('fill', el.dataset.plus === '1' ? plusColor : labelColor));
            m.svg.querySelectorAll('.vu-arc').forEach(el => el.setAttribute('stroke', arcColor));
            m.svg.querySelectorAll('.vu-logo').forEach(el => el.setAttribute('fill', logoColor));
            m.svg.querySelectorAll('.vu-chlabel').forEach(el => el.setAttribute('fill', labelColor));
            m.svg.querySelectorAll('.vu-brand').forEach(el => el.setAttribute('fill', on ? '#4dd0e1' : '#2a3a40'));
            
            // 바늘 색상 — 백라이트 ON에서 흰색에 시안 글로우, OFF에서 어두운 회색
            m.needle.setAttribute('stroke', on ? '#f5fcfd' : '#4a5258');
            m.needle.style.filter = on ? 'drop-shadow(0 0 1.5px rgba(77,208,225,0.9))' : 'none';
            
            // 회전축 점 색상
            m.pivotDot.setAttribute('fill', on ? '#1a2530' : '#0a0e12');
            m.pivotDot.setAttribute('stroke', on ? '#4dd0e1' : '#2a3a40');
        };
        apply(this._vuMeterL);
        apply(this._vuMeterR);
    }
    
    /**
     * 단일 VU 미터 SVG 생성 — 맥킨토시 스타일 (검정 페이스 + 시안 백라이트)
     */
    /**
     * 단일 VU 미터 SVG 생성 — McIntosh 가로형 비율 (12th rev)
     * - 박스 비율 약 2.15:1 (실제 McIntosh MC275 등의 가로 비율)
     * - viewBox 280×130, 호 반지름 키움 (콘텐츠가 박스를 꽉 채움)
     * - 회전축 cy=160 (viewBox 외부 30px) → 호 정점이 y=10 부근
     */
    /**
     * 단일 VU 미터 SVG 생성 — McIntosh 실물 비율 (13th rev)
     * - 회전축이 박스 외부 깊숙히 (cy=250) → 호 반지름 235로 키움
     * - 호 정점이 박스 상단 근처 (y≈15), 양 끝이 박스 좌우 41px 여백까지
     * - 눈금/숫자/바늘 모두 박스 안에 꽉 차게 보임
     */
    /**
     * 단일 VU 미터 SVG 생성 — WAVES VU 레이아웃 + McIntosh 시안 컬러 (14th rev)
     * - 박스 비율 300×120 (약 2.5:1, 더 가로형)
     * - 호가 박스 좌우 15px 여백까지 꽉 채움 (회전축 cy=330, 반지름 320)
     * - 보조 눈금 추가 (0/20/40/60/80/100 — % 표시)
     * - 0VU 라벨 굵게 강조
     * - 빨강 영역 두꺼운 호로 강조
     */
    /**
     * 단일 VU 미터 SVG 생성 — 이미지 기반 (16th rev)
     * - 박스 220×140 (1.57:1, WAVES VU 미터 비율)
     * - 회전축 cy=150 (박스 하단 10px 외부) — 시각적 피벗 점이 박스 하단에 보임
     * - 호 반지름 R=140, ±30° 대칭
     * - VU 라벨 정중앙 위쪽, 보조 % 눈금 호 안쪽
     */
    /**
     * 단일 VU 미터 SVG 생성 — 17th rev
     * - 박스 300×170 (1.76:1, 14th 가로 크기 + 더 깊은 세로)
     * - 회전축 cy=200 (박스 외부 30px), R=190
     * - 호 정점 박스 위 10px, 양 끝 ±30° (박스 좌우 55px 여백)
     * - 시각적 피벗 점은 박스 하단 (150, 155)에 시안 작은 점
     */
    /**
     * 단일 VU 미터 SVG 생성 — 18th rev (2~4번 이미지 비율)
     * - 박스 300×150 (2:1, 가로형)
     * - 회전축 cy=295 (박스 외부 145px 깊숙히), R=280
     * - 호가 박스 가로 93% 차지 (좌우 10px 여백)
     * - 호 정점 y=15 (박스 위 15px), 양 끝 y=52
     * - 박스 하단 절반은 바늘 + McIntosh 라벨 + 피벗 점 영역
     */
    _createVUMeterElement(label) {
        const NEEDLE_COLOR = '#f5fcfd';
        const BG = '#0a1218';
        const BORDER = '#2a3a4a';
        const TICK = '#e8f7fb';
        const PLUS = '#ff5252';
        const CYAN = '#4dd0e1';
        
        const box = document.createElement('div');
        box.className = 'fap-vu-box';
        // 박스 300×150 (2:1), flex 반응형
        box.style.cssText = `position:relative;flex:1 1 0;max-width:300px;min-width:0;aspect-ratio:300/150;background:${BG};border:1px solid ${BORDER};border-radius:6px;overflow:hidden;font-family:monospace;box-shadow:inset 0 1px 2px rgba(255,255,255,0.05),inset 0 -2px 4px rgba(0,0,0,0.3);`;
        
        const svgNS = 'http://www.w3.org/2000/svg';
        const svg = document.createElementNS(svgNS, 'svg');
        svg.setAttribute('viewBox', '0 0 300 150');
        svg.setAttribute('preserveAspectRatio', 'xMidYMid meet');
        svg.style.cssText = 'width:100%;height:100%;display:block;';
        
        // <defs>: 시안 백라이트 그라디언트 (중심 박스 하단 가까이)
        const defs = document.createElementNS(svgNS, 'defs');
        const grad = document.createElementNS(svgNS, 'radialGradient');
        const gradId = `vu-glow-${Math.random().toString(36).slice(2, 9)}`;
        grad.setAttribute('id', gradId);
        grad.setAttribute('cx', '50%');
        grad.setAttribute('cy', '90%');
        grad.setAttribute('r', '70%');
        const stops = [
            { offset: '0%',   color: 'rgba(77,208,225,0.4)' },
            { offset: '50%',  color: 'rgba(77,208,225,0.15)' },
            { offset: '100%', color: 'rgba(77,208,225,0)' }
        ];
        stops.forEach(s => {
            const stop = document.createElementNS(svgNS, 'stop');
            stop.setAttribute('offset', s.offset);
            stop.setAttribute('stop-color', s.color);
            grad.appendChild(stop);
        });
        defs.appendChild(grad);
        svg.appendChild(defs);
        
        // ★ 회전축 — 박스(300×150) 외부 200px 깊숙히 (19th rev: 표준 ±25° 매핑)
        const cx = 150, cy = 350;
        const ARC_R = 320;
        const polar = (deg, r) => {
            const rad = deg * Math.PI / 180;
            return { x: cx + Math.sin(rad) * r, y: cy - Math.cos(rad) * r };
        };
        
        // 1) 배경
        const bgRect = document.createElementNS(svgNS, 'rect');
        bgRect.setAttribute('x', '0'); bgRect.setAttribute('y', '0');
        bgRect.setAttribute('width', '300'); bgRect.setAttribute('height', '150');
        bgRect.setAttribute('fill', BG);
        svg.appendChild(bgRect);
        
        // 2) 시안 글로우
        const glow = document.createElementNS(svgNS, 'rect');
        glow.setAttribute('x', '0'); glow.setAttribute('y', '0');
        glow.setAttribute('width', '300'); glow.setAttribute('height', '150');
        glow.setAttribute('fill', `url(#${gradId})`);
        glow.setAttribute('class', 'vu-glow');
        svg.appendChild(glow);
        
        // 3) 빨강 영역 — +12°~+24° (0VU 라벨 위치부터)
        const band = document.createElementNS(svgNS, 'path');
        const p1 = polar(12, ARC_R - 1), p2 = polar(24, ARC_R - 1), p3 = polar(24, ARC_R - 12), p4 = polar(12, ARC_R - 12);
        band.setAttribute('d', `M ${p1.x} ${p1.y} A ${ARC_R-1} ${ARC_R-1} 0 0 1 ${p2.x} ${p2.y} L ${p3.x} ${p3.y} A ${ARC_R-12} ${ARC_R-12} 0 0 0 ${p4.x} ${p4.y} Z`);
        band.setAttribute('fill', 'rgba(255,82,82,0.6)');
        svg.appendChild(band);
        
        // 4) 메인 가이드 호 (-25° ~ +25°)
        const guide = document.createElementNS(svgNS, 'path');
        const g1 = polar(-25, ARC_R - 12), g2 = polar(25, ARC_R - 12);
        guide.setAttribute('d', `M ${g1.x} ${g1.y} A ${ARC_R-12} ${ARC_R-12} 0 0 1 ${g2.x} ${g2.y}`);
        guide.setAttribute('fill', 'none');
        guide.setAttribute('stroke', 'rgba(180,232,245,0.6)');
        guide.setAttribute('stroke-width', '1.5');
        guide.setAttribute('class', 'vu-arc');
        svg.appendChild(guide);
        
        // 5) 메인 dB 눈금 + 숫자 — 22nd rev: 균일 간격, 0VU=+12°
        const ticks = [
            { vu: -20, a: -25 },
            { vu: -10, a: -20 },
            { vu: -7,  a: -15 },
            { vu: -5,  a: -10 },
            { vu: -3,  a: -5 },
            { vu: -2,  a:  0 },
            { vu: -1,  a:  6 },
            { vu:  0,  a: 12 },
            { vu:  1,  a: 16 },
            { vu:  2,  a: 20 },
            { vu:  3,  a: 24 }
        ];
        ticks.forEach(t => {
            const len = 13;
            const a = polar(t.a, ARC_R);
            const b = polar(t.a, ARC_R - len);
            const line = document.createElementNS(svgNS, 'line');
            line.setAttribute('x1', a.x); line.setAttribute('y1', a.y);
            line.setAttribute('x2', b.x); line.setAttribute('y2', b.y);
            line.setAttribute('stroke', t.vu > 0 ? PLUS : TICK);
            line.setAttribute('stroke-width', '1.5');
            line.setAttribute('class', 'vu-tick');
            line.dataset.plus = t.vu > 0 ? '1' : '0';
            svg.appendChild(line);
            
            const npos = polar(t.a, ARC_R + 10);
            const text = document.createElementNS(svgNS, 'text');
            text.setAttribute('x', npos.x);
            text.setAttribute('y', npos.y + 3);
            text.setAttribute('fill', t.vu > 0 ? PLUS : TICK);
            text.setAttribute('font-size', '10.5');
            text.setAttribute('font-weight', '600');
            text.setAttribute('text-anchor', 'middle');
            text.setAttribute('class', 'vu-num');
            text.dataset.plus = t.vu > 0 ? '1' : '0';
            text.textContent = Math.abs(t.vu).toString();
            svg.appendChild(text);
        });
        
        // 6) 보조 % 눈금 — 22nd rev 새 매핑
        const subTicks = [
            { pct: 0,   a: -25 },
            { pct: 20,  a: -18 },
            { pct: 40,  a: -10 },
            { pct: 60,  a: -4 },
            { pct: 80,  a: 0 },
            { pct: 100, a: 12 }
        ];
        subTicks.forEach(t => {
            const a = polar(t.a, ARC_R - 13);
            const b = polar(t.a, ARC_R - 18);
            const line = document.createElementNS(svgNS, 'line');
            line.setAttribute('x1', a.x); line.setAttribute('y1', a.y);
            line.setAttribute('x2', b.x); line.setAttribute('y2', b.y);
            line.setAttribute('stroke', 'rgba(180,232,245,0.7)');
            line.setAttribute('stroke-width', '1');
            line.setAttribute('class', 'vu-arc');
            svg.appendChild(line);
            
            const npos = polar(t.a, ARC_R - 26);
            const text = document.createElementNS(svgNS, 'text');
            text.setAttribute('x', npos.x);
            text.setAttribute('y', npos.y + 3);
            text.setAttribute('fill', 'rgba(180,232,245,0.85)');
            text.setAttribute('font-size', '7.5');
            text.setAttribute('font-weight', '500');
            text.setAttribute('text-anchor', 'middle');
            text.setAttribute('class', 'vu-arc');
            text.textContent = t.pct.toString();
            svg.appendChild(text);
        });
        
        // 7) +/- 부호 (호 양 끝 -27°/+27° 호 외측, 진짜 그래프 끝)
        const minus = document.createElementNS(svgNS, 'text');
        const mp = polar(-27, ARC_R - 5);
        minus.setAttribute('x', mp.x);
        minus.setAttribute('y', mp.y + 3);
        minus.setAttribute('fill', TICK);
        minus.setAttribute('font-size', '14');
        minus.setAttribute('font-weight', '700');
        minus.setAttribute('text-anchor', 'middle');
        minus.setAttribute('class', 'vu-num');
        minus.dataset.plus = '0';
        minus.textContent = '−';
        svg.appendChild(minus);
        const plus = document.createElementNS(svgNS, 'text');
        const pp = polar(27, ARC_R - 5);
        plus.setAttribute('x', pp.x);
        plus.setAttribute('y', pp.y + 3);
        plus.setAttribute('fill', PLUS);
        plus.setAttribute('font-size', '14');
        plus.setAttribute('font-weight', '700');
        plus.setAttribute('text-anchor', 'middle');
        plus.setAttribute('class', 'vu-num');
        plus.dataset.plus = '1';
        plus.textContent = '+';
        svg.appendChild(plus);
        
        // 8) "VU" 라벨 — 세리프 폰트 (클래식 VU 미터 스타일)
        const vuLabel = document.createElementNS(svgNS, 'text');
        vuLabel.setAttribute('x', cx);
        vuLabel.setAttribute('y', '120');
        vuLabel.setAttribute('fill', CYAN);
        vuLabel.setAttribute('font-size', '16');
        vuLabel.setAttribute('font-weight', '700');
        vuLabel.setAttribute('font-family', 'Georgia, "Times New Roman", Times, serif');
        vuLabel.setAttribute('font-style', 'italic');
        vuLabel.setAttribute('text-anchor', 'middle');
        vuLabel.setAttribute('letter-spacing', '1');
        vuLabel.setAttribute('class', 'vu-logo');
        vuLabel.setAttribute('dominant-baseline', 'middle');
        vuLabel.textContent = 'VU';
        svg.appendChild(vuLabel);
        
        // 9) 채널 라벨 (L/R) — 좌상단
        const chLabel = document.createElementNS(svgNS, 'text');
        chLabel.setAttribute('x', '12');
        chLabel.setAttribute('y', '18');
        chLabel.setAttribute('fill', TICK);
        chLabel.setAttribute('font-size', '13');
        chLabel.setAttribute('font-weight', '700');
        chLabel.setAttribute('text-anchor', 'start');
        chLabel.setAttribute('class', 'vu-chlabel');
        chLabel.textContent = label;
        svg.appendChild(chLabel);
        
        // 10) McIntosh 브랜드 — 굵은 세리프 대문자
        const brand = document.createElementNS(svgNS, 'text');
        brand.setAttribute('x', cx);
        brand.setAttribute('y', '143');
        brand.setAttribute('fill', '#a8eef8');
        brand.setAttribute('font-size', '10');
        brand.setAttribute('font-weight', '700');
        brand.setAttribute('font-family', 'Georgia, "Times New Roman", Times, serif');
        brand.setAttribute('text-anchor', 'middle');
        brand.setAttribute('letter-spacing', '1.5');
        brand.setAttribute('class', 'vu-brand');
        brand.textContent = 'METER';
        svg.appendChild(brand);
        
        // 11) 바늘 — 회전축 (150, 350)
        const NEEDLE_LEN = ARC_R;
        const needle = document.createElementNS(svgNS, 'line');
        needle.setAttribute('x1', cx);
        needle.setAttribute('y1', cy);
        needle.setAttribute('x2', cx);
        needle.setAttribute('y2', cy - NEEDLE_LEN);
        needle.setAttribute('stroke', NEEDLE_COLOR);
        needle.setAttribute('stroke-width', '1.8');
        needle.setAttribute('stroke-linecap', 'round');
        needle.setAttribute('transform', `rotate(-25 ${cx} ${cy})`);
        needle.style.filter = 'drop-shadow(0 0 2px rgba(77,208,225,0.95))';
        needle.style.transition = 'none';
        svg.appendChild(needle);
        
        // 12) 회전축 점 — 22nd rev: 보이지 않게 (호환용 dummy)
        const pivotDot = document.createElementNS(svgNS, 'circle');
        pivotDot.setAttribute('cx', '-100');
        pivotDot.setAttribute('cy', '-100');
        pivotDot.setAttribute('r', '0');
        pivotDot.setAttribute('fill', 'transparent');
        pivotDot.setAttribute('stroke', 'transparent');
        svg.appendChild(pivotDot);
        
        // 13) 피크 램프 (우상단)
        const peak = document.createElementNS(svgNS, 'circle');
        peak.setAttribute('cx', '283');
        peak.setAttribute('cy', '14');
        peak.setAttribute('r', '4.5');
        peak.setAttribute('fill', '#1a2530');
        peak.setAttribute('stroke', 'rgba(255,82,82,0.5)');
        peak.setAttribute('stroke-width', '1');
        svg.appendChild(peak);
        
        box.appendChild(svg);
        
        return { box, svg, bgRect, needle, pivotDot, peak, cx, cy };
    }
    
    /**
     * 미터 갱신 — 바늘 transform 갱신 + 피크 점등
     */
    _updateVUMeter(m, angle, peakI) {
        if (!m) return;
        m.needle.setAttribute('transform', `rotate(${angle} ${m.cx} ${m.cy})`);
        if (peakI > 0.001) {
            const a = 0.3 + peakI * 0.7;
            m.peak.setAttribute('fill', `rgba(255,82,82,${a})`);
            m.peak.style.filter = `drop-shadow(0 0 ${4 + peakI * 5}px rgba(255,82,82,${0.5 + peakI * 0.4}))`;
        } else {
            m.peak.setAttribute('fill', '#1a2530');
            m.peak.style.filter = 'none';
        }
    }
    
    // 호환 stubs
    _drawSingleVU(ctx, x, y, w, h, vu) { /* SVG 방식 */ }
    _drawVUBacklightToggle(ctx, x, y, w, h) { /* SVG 토글 */ }
    
    _showVisModeLabel() {
        if (!this.$ || !this.$.visualizer) return;
        // ★ (2026-10-31 12:03, 34차 전체 점검) 영어 화면에서도 한국어였음 → 페이지 언어로
        const _visKo = (document.documentElement.lang || navigator.language || '').startsWith('ko');
        const labels = _visKo ? { bars: '막대', mirror: '미러', wave: '파형', ripple: '물결', peak: '피크', vu: 'VU', vuled: 'VU LED' }
                              : { bars: 'Bars', mirror: 'Mirror', wave: 'Wave', ripple: 'Ripple', peak: 'Peak', vu: 'VU', vuled: 'VU LED' };
        const mode = this._visModes[this._visModeIdx];
        const label = labels[mode] || mode;
        // 기존 라벨 제거
        const old = this.container.querySelector('.fap-vis-label');
        if (old) old.remove();
        const el = document.createElement('div');
        el.className = 'fap-vis-label';
        el.textContent = label;
        this.$.visualizer.parentElement.appendChild(el);
        // destroy되면 el이 container 밖에 있을 수 있으니 방어적으로 처리
        setTimeout(() => {
            if (this._destroyed) return;
            if (el && el.parentElement) el.classList.add('fap-vis-label-fade');
        }, 10);
        setTimeout(() => {
            if (el && el.parentElement) el.remove();
        }, 1200);
    }
    
    // ── 재생 중 세션 keepalive (자동 로그아웃 방지) ──
    // 5분마다 서버에 session_ping 요청 → $_SESSION['last_activity'] 갱신
    // 조건: 재생 중 + 탭 활성 (숨김 상태에서는 진짜 자리 비운 것으로 간주)
    _startMediaKeepalive() {
        if (this._mediaKeepaliveInterval) return;  // 이미 실행 중이면 중복 방지
        const ping = () => {
            if (this._destroyed) return;
            if (this.audio.paused) return;  // 일시정지 상태면 skip
            if (document.hidden) return;     // 탭 숨김 상태면 skip
            // fetch with credentials (세션 쿠키 포함)
            fetch('api.php?action=session_ping', {
                method: 'GET',
                credentials: 'same-origin',
                cache: 'no-store'
            }).catch(() => {});  // 실패해도 조용히 무시 (네트워크 일시 끊김 등)
        };
        // 5분마다 ping (세션 타임아웃 최소값이 보통 10분 이상이라 5분 주기면 안전)
        this._mediaKeepaliveInterval = setInterval(ping, 5 * 60 * 1000);
    }
    
    _stopMediaKeepalive() {
        if (this._mediaKeepaliveInterval) {
            clearInterval(this._mediaKeepaliveInterval);
            this._mediaKeepaliveInterval = null;
        }
    }
    
    // ── 화면 자동 잠금 방지 (Wake Lock API) ──
    // 재생 중엔 화면 안 꺼지게 (모바일 필수, PC에도 도움)
    // visibilitychange 시 자동 재획득 (탭 복귀 시 Wake Lock 자동 풀림 대응)
    async _acquireWakeLock() {
        if (!('wakeLock' in navigator)) return;  // 미지원 브라우저 (iOS 16 미만 등)
        try {
            if (this._wakeLock) return;  // 이미 획득됨
            // 탭 복귀 시 재획득
            // ★ (2026-11-01 01:05, 35차 전체 점검) 종전엔 요청이 성공한 뒤에만 등록돼, 화면이 꺼진(문서 숨김) 동안 곡이 넘어가면
            //   'ended' 가 핸들러를 떼고 다음 곡 요청은 거절(NotAllowedError)돼 이후 화면을 켜도 잠금이 다시 잡히지 않았다.
            //   요청 결과와 상관없이 첫 시도 때 등록한다(재생 중일 때만 동작 — 아래 조건).
            if (!this._wakeLockVisHandler && !this._destroyed) {
                this._wakeLockVisHandler = async () => {
                    if (document.visibilityState === 'visible' && 
                        !this.audio.paused && 
                        !this._wakeLock) {
                        try {
                            // ★ (2026-11-01 01:05, 35차 전체 점검) 메인(app.js 34차 후속 14:09)과 같게 지역 변수로 받고, 그사이 정지·파기됐거나
                            //   다른 요청이 이미 잡았으면 받은 잠금을 푼다 — 종전엔 바로 덮어써 겹친 요청의 앞 잠금이 참조를 잃고 남았다.
                            const _wl2 = await navigator.wakeLock.request('screen');
                            if (this._destroyed || this.audio.paused || this._wakeLock) { try { _wl2.release(); } catch(e) {} return; }
                            this._wakeLock = _wl2;
                            this._wakeLock.addEventListener('release', () => {
                                this._wakeLock = null;
                            });
                        } catch(e) {}
                    }
                };
                document.addEventListener('visibilitychange', this._wakeLockVisHandler);
            }
            // ★ (2026-11-01 01:05, 35차 전체 점검) 메인(app.js 34차 후속)과 같게 지역 변수로 받고 `|| this._wakeLock` 도 확인 —
            //   종전엔 this._wakeLock 에 바로 덮어써 요청 두 개가 겹치면 앞 잠금이 고아로 남아 일시정지 뒤에도 화면이 안 꺼졌다.
            const _wl = await navigator.wakeLock.request('screen');
            if (this._destroyed || this.audio.paused || this._wakeLock) {
                try { _wl.release(); } catch(e) {}
                return;
            }
            this._wakeLock = _wl;
            // Wake Lock이 시스템에 의해 풀릴 수 있음 (탭 숨김, 최소화 등)
            this._wakeLock.addEventListener('release', () => {
                this._wakeLock = null;
            });
        } catch(e) {
            // Wake Lock 요청 실패 (배터리 세이버 모드, 권한 거부 등) - 조용히 무시
        }
    }
    
    _releaseWakeLock() {
        if (this._wakeLock) {
            try { this._wakeLock.release(); } catch(e) {}
            this._wakeLock = null;
        }
        if (this._wakeLockVisHandler) {
            document.removeEventListener('visibilitychange', this._wakeLockVisHandler);
            this._wakeLockVisHandler = null;
        }
    }
    
    _stopVisualizer() {
        this._visRunning = false;
        if (this._visRafId) {
            cancelAnimationFrame(this._visRafId);
            this._visRafId = null;
        }
        if (this._visResizeHandler) {
            window.removeEventListener('resize', this._visResizeHandler);
            this._visResizeHandler = null;
        }
        // 막대 지우기 (일시정지 시 깨끗한 상태)
        if (this.$.visualizer) {
            const ctx = this.$.visualizer.getContext('2d');
            ctx.clearRect(0, 0, this.$.visualizer.width, this.$.visualizer.height);
        }
    }

    // ── Marquee title (좌→우 스크롤, 텍스트가 넘칠 때만) ──
    // 스킨 전환, 커버 이미지 로드 등으로 레이아웃이 변동되면 마퀴 판정이 어긋날 수 있음
    // → ResizeObserver로 크기 변화 감지 시 자동 재체크
    _setMarqueeTitle(text) {
        // this.$ null 방어 (생성자 중 호출 또는 destroy 직후 잔여 호출)
        const el = this.$ && this.$.title;
        if (!el) return;
        if (this._destroyed) return;
        
        // 현재 설정 토큰 (빠른 트랙 전환 시 이전 타이머 무시용)
        ++this._marqueeToken;
        
        el.classList.remove('fap-marquee');
        el.textContent = text;
        el._marqueeText = text;  // 재체크 시 참조용 (ResizeObserver 등)
        
        // 1차: 두 프레임 대기 후 체크 (레이아웃 안정화)
        requestAnimationFrame(() => {
            requestAnimationFrame(() => {
                if (!this._destroyed) this._checkMarqueeTitle();
            });
        });
        
        // 2차: ResizeObserver로 제목 영역 크기 변화 감지 (스킨 전환, 커버 로드 시 재체크)
        // 한 번만 설치 (메모리 누수 방지) — 콜백이 el._marqueeText를 참조하므로 클로저 문제 없음
        if (!this._marqueeResizeObserver && typeof ResizeObserver !== 'undefined') {
            this._marqueeResizeObserver = new ResizeObserver(() => {
                if (this._destroyed) return;
                // debounce (다음 프레임에 한 번만 실행)
                if (this._marqueeResizeTimer) cancelAnimationFrame(this._marqueeResizeTimer);
                this._marqueeResizeTimer = requestAnimationFrame(() => {
                    this._marqueeResizeTimer = null;
                    if (!this._destroyed) this._checkMarqueeTitle();
                });
            });
            this._marqueeResizeObserver.observe(el);
        }
        
        // 3차: 커버 이미지 로드 등 추가 지연 로딩 대응 (500ms 후 최종 체크)
        setTimeout(() => {
            if (this._destroyed) return;
            this._checkMarqueeTitle();
        }, 500);
    }
    
    // 마퀴 적용/해제 재판정 (여러 시점에서 호출됨)
    // el._marqueeText를 읽어서 판정 → 클로저 없이 현재 상태로 작동
    _checkMarqueeTitle() {
        const el = this.$ && this.$.title;
        if (!el || !el.isConnected) return;
        const currentText = el._marqueeText;
        if (!currentText) return;
        
        // 마퀴 상태면 해제 후 측정 (scrollWidth 정확히 나오도록)
        const wasMarquee = el.classList.contains('fap-marquee');
        if (wasMarquee) {
            el.classList.remove('fap-marquee');
            el.textContent = currentText;
        }
        
        const needsMarquee = el.scrollWidth > el.clientWidth + 2;
        
        if (needsMarquee) {
            const escaped = this._esc(currentText);
            const gap = '<span style="display:inline-block;width:60px;"></span>';
            el.innerHTML = `<span class="fap-marquee-inner">${escaped}${gap}${escaped}${gap}</span>`;
            const dur = Math.max(6, currentText.length * 0.28);
            el.style.setProperty('--fap-marquee-dur', dur + 's');
            el.classList.add('fap-marquee');
            // ★ prefers-reduced-motion 등 글로벌 animation:none !important 회피
            //   자식 요소 (.fap-marquee-inner)에 개별 속성 !important 설정
            //   shorthand 사용 시 :hover의 animation-play-state:paused가 무시됨 → 개별 속성 사용
            const innerEl = el.querySelector('.fap-marquee-inner');
            if (innerEl) {
                innerEl.style.setProperty('animation-name', 'fapMarquee', 'important');
                innerEl.style.setProperty('animation-duration', dur + 's', 'important');
                innerEl.style.setProperty('animation-timing-function', 'linear', 'important');
                innerEl.style.setProperty('animation-iteration-count', 'infinite', 'important');
            }
        } else if (wasMarquee) {
            // 마퀴였는데 이제 필요 없으면 해제 (스킨 전환으로 영역 커진 경우)
            el.textContent = currentText;
        }
    }

    // ── Playlist marquee (재생 중인 항목만, hover 시 일시정지 — CSS에서 처리) ──
    // 커버 이미지 로딩/스킨 전환으로 인한 크기 변동에 안전하게 대응
    _setPlMarquee(nameEl) {
        if (!nameEl) return;
        // ★ (2026-10-29 11:20, 20차 점검) 흐르는 중이면 글자가 '이름+이름' 이라 저장해 둔 원래 이름을 씀 — 종전엔 그 겹친 글자를 원래 이름으로 저장해 이름이 두 번 붙었음(재현)
        const wasScrolling = nameEl.classList.contains('pl-scrolling');
        nameEl.classList.remove('pl-scrolling');
        const text = (wasScrolling && nameEl._origText) ? nameEl._origText : (nameEl.textContent || nameEl._origText || '');
        nameEl._origText = text;
        nameEl.textContent = text;
        
        // 1차: 두 프레임 뒤 체크 (레이아웃 안정화)
        requestAnimationFrame(() => {
            requestAnimationFrame(() => {
                if (!this._destroyed) this._checkPlMarquee(nameEl);
            });
        });
        
        // 2차: 500ms 후 재체크 (커버 이미지 로드 후 영역 크기 확정 대응)
        setTimeout(() => {
            if (!this._destroyed) this._checkPlMarquee(nameEl);
        }, 500);
    }
    
    // 플레이리스트 항목 마퀴 재판정
    _checkPlMarquee(nameEl) {
        if (!nameEl || !nameEl.isConnected) return;
        const currentText = nameEl._origText;
        if (!currentText) return;
        
        // 마퀴 상태라면 해제 후 재측정 (정확한 scrollWidth 위해)
        const wasScrolling = nameEl.classList.contains('pl-scrolling');
        if (wasScrolling) {
            nameEl.classList.remove('pl-scrolling');
            nameEl.textContent = currentText;
        }
        
        if (nameEl.scrollWidth > nameEl.clientWidth + 2) {
            const escaped = this._esc(currentText);
            const gap = '<span style="display:inline-block;width:50px;"></span>';
            nameEl.innerHTML = `<span class="fap-pl-text">${escaped}${gap}${escaped}${gap}</span>`;
            const dur = Math.max(5, currentText.length * 0.25);
            nameEl.style.setProperty('--fap-pl-marquee-dur', dur + 's');
            nameEl.classList.add('pl-scrolling');
            // ★ prefers-reduced-motion 등 글로벌 animation:none !important 회피
            //   자식 요소 (.fap-pl-text)에 개별 속성 !important 설정
            //   shorthand 사용 시 :hover의 animation-play-state:paused가 무시됨 → 개별 속성 사용
            const textEl = nameEl.querySelector('.fap-pl-text');
            if (textEl) {
                textEl.style.setProperty('animation-name', 'fapMarquee', 'important');
                textEl.style.setProperty('animation-duration', dur + 's', 'important');
                textEl.style.setProperty('animation-timing-function', 'linear', 'important');
                textEl.style.setProperty('animation-iteration-count', 'infinite', 'important');
            }
        } else if (wasScrolling) {
            // 이제 필요 없으면 해제
            nameEl.textContent = currentText;
        }
    }
    _clearPlMarquee(nameEl) {
        if (!nameEl.classList.contains('pl-scrolling')) return;
        nameEl.classList.remove('pl-scrolling');
        nameEl.textContent = nameEl._origText || nameEl.textContent;
    }

    // ── Virtual Scroll (가상 스크롤) ──
    _VS_ITEM_H = 48;
    _VS_OVERSCAN = 5;
    _vsDurations = {};

    _vsInit() {
        const list = this.$.plList;
        if (!list) return;
        this._vsSpacer = list.querySelector('.fap-pl-virtual-spacer');
        if (this._vsSpacer) {
            this._vsSpacer.style.height = (this.playlist.length * this._VS_ITEM_H) + 'px';
            this._vsSpacer.style.width = '1px';
            this._vsSpacer.style.pointerEvents = 'none';
            this._vsSpacer.style.position = 'relative';
        }
        this._vsRenderedRange = { start: -1, end: -1 };
        this._vsItems = [];
        list.addEventListener('scroll', () => this._vsRender(), { passive: true });
        this._vsRender();

        // ★ 재생목록 검색 (스크롤 이동 방식 — 목록 유지, 일치 곡으로 이동 + 하이라이트)
        const _search = this.$.plSearch;
        if (_search) {
            this._plSearchMatches = [];
            this._plSearchPos = -1;
            const _doSearch = (moveNext) => {
                const q = (_search.value || '').trim().toLowerCase();
                if (!q) {
                    this._plSearchMatches = [];
                    this._plSearchPos = -1;
                    this._plSearchHighlight(-1);
                    return;
                }
                const matches = [];
                for (let i = 0; i < this.playlist.length; i++) {
                    const nm = (this.playlist[i] && this.playlist[i].name || '').toLowerCase();
                    if (nm.indexOf(q) !== -1) matches.push(i);
                }
                this._plSearchMatches = matches;
                if (!matches.length) { this._plSearchPos = -1; this._plSearchHighlight(-1); return; }
                if (moveNext) {
                    this._plSearchPos = (this._plSearchPos + 1) % matches.length;
                } else {
                    this._plSearchPos = 0;
                }
                const idx = matches[this._plSearchPos];
                const targetTop = idx * this._VS_ITEM_H;
                const viewH = list.clientHeight;
                list.scrollTop = Math.max(0, targetTop - viewH / 2 + this._VS_ITEM_H / 2);
                this._vsRender();
                this._plSearchHighlight(idx);
            };
            _search.addEventListener('input', () => _doSearch(false));
            // 한글 IME 조합 중 keydown은 key='Process'/keyCode=229로 와서 Enter 감지 불가.
            //   조합 확정 후엔 keyup에서 정상적으로 Enter가 잡히므로 keyup으로 순회 처리.
            _search.addEventListener('keyup', (e) => {
                if (e.key !== 'Enter' || e.isComposing || e.keyCode === 229) return;
                if (this._plSearchMatches && this._plSearchMatches.length) {
                    this._plSearchPos = (this._plSearchPos + 1) % this._plSearchMatches.length;
                    const idx = this._plSearchMatches[this._plSearchPos];
                    const targetTop = idx * this._VS_ITEM_H;
                    const viewH = list.clientHeight;
                    list.scrollTop = Math.max(0, targetTop - viewH / 2 + this._VS_ITEM_H / 2);
                    this._vsRender();
                    this._plSearchHighlight(idx);
                } else {
                    _doSearch(false);
                }
            });
        }
    }

    // 검색 일치 곡 하이라이트 (가상 스크롤 — 현재 렌더된 아이템에만 적용)
    _plSearchHighlight(idx) {
        const list = this.$.plList;
        if (!list) return;
        list.querySelectorAll('.fap-pl-item.fap-pl-search-hit').forEach(el => el.classList.remove('fap-pl-search-hit'));
        if (idx < 0) return;
        const item = list.querySelector('.fap-pl-item[data-index="' + idx + '"]');
        if (item) item.classList.add('fap-pl-search-hit');
    }

    // ★ (2026-09-23) 재생목록 썸네일 불러오기 순서 조절 — **곡이 먼저**(펜닐: 5Mbps 에서 랜덤 재생 시 곡 시작 3~6초).
    //   [원인] 곡이 바뀌면 재생목록이 현재 곡 위치로 스크롤되며 새로 보이는 줄의 커버를 한꺼번에 받았다(곡당 7~33장).
    //   잠금화면처럼 **아무도 목록을 안 볼 때도** 받았고, 서버는 목록용에도 원본 크기 커버를 보낸다 →
    //   지금 들을 곡 파일과 대역폭을 나눠 썼다(로그: 오전 곡 정보 0.3초 / 오후 3.6초, 커버 요청 전환당 0건 / 7건).
    //   [처리] 메모리 캐시에 있으면 즉시(종전과 같음). 없으면 대기열에 넣고
    //     ① 화면이 꺼져 있으면 받지 않는다 — 화면이 켜지면 그때 받는다
    //     ② 현재 곡을 불러오는 중이면(재생 요청 후 재생 가능 전) 기다린다 — 최대 4초, 무한정 기다리지 않음
    //     ③ 동시에 3장까지만, 이미 목록에서 빠진 줄은 건너뛴다
    //   현재 곡 커버(플레이어·잠금화면)는 이 대기열을 거치지 않는다 — 종전 그대로 즉시.
    _plCoverLoad(imgEl, origUrl) {
        if (!imgEl || !origUrl) return;
        if (this._coverBlobCache.has(origUrl)) { imgEl.src = this._coverCacheTouch(origUrl); return; }   // ★ (2026-11-02 10:26, 42차 점검) 최근 사용 순 갱신
        if (!this._plCoverQ) {
            this._plCoverQ = [];
            this._plCoverActive = 0;
            this._plCoverWaitFrom = 0;
            this._plCoverVis = () => { if (!document.hidden) this._plCoverPump(); };
            document.addEventListener('visibilitychange', this._plCoverVis);
        }
        // 화면이 꺼진 채 곡을 여러 번 넘기면 빠진 줄이 쌓이므로 가끔 정리한다(떨어진 요소를 붙잡아 두지 않게)
        if (this._plCoverQ.length > 60) this._plCoverQ = this._plCoverQ.filter((j) => j.imgEl.isConnected);
        this._plCoverQ.push({ imgEl, origUrl });
        // ★ (2026-09-26) 바로 돌리지 않고 지금 그리는 목록이 끝난 직후(마이크로태스크)에 한 번 돌린다.
        //   [결함 — 09-23 제가 만든 것] _vsRender 는 줄(li)을 DocumentFragment 에 만들고 **반복이 끝난 뒤** 목록에 붙이는데, 이 함수가
        //   그 전에 불려 곧바로 _plCoverPump 가 돌면 이미지가 아직 문서에 붙지 않아(isConnected=false) '목록에서 빠진 줄'로 모두
        //   버려졌다 → 캐시에 없는 목록 썸네일이 전혀 나오지 않았다(펜닐 제보). 빠진 줄 건너뛰기는 스크롤로 실제 빠진 줄용이라 그대로.
        if (!this._plCoverKick) {
            this._plCoverKick = true;
            Promise.resolve().then(() => { this._plCoverKick = false; this._plCoverPump(); });
        }
    }

    _plCoverPump() {
        if (this._destroyed || !this._plCoverQ) return;
        if (document.hidden) return;                       // ① 보는 사람이 없다 — 화면이 켜지면 visibilitychange 로 다시 온다
        const a = this.audio;
        const loading = !!(a && !a.paused && a.readyState < 3);
        if (loading) {                                     // ② 곡이 먼저
            if (!this._plCoverWaitFrom) this._plCoverWaitFrom = Date.now();
            if (Date.now() - this._plCoverWaitFrom < 4000) {
                clearTimeout(this._plCoverWait);
                this._plCoverWait = setTimeout(() => this._plCoverPump(), 300);
                return;
            }
        } else {
            this._plCoverWaitFrom = 0;
        }
        while (this._plCoverActive < 3 && this._plCoverQ.length) {   // ③ 동시에 3장까지
            const job = this._plCoverQ.shift();
            if (!job.imgEl.isConnected) continue;
            this._plCoverActive++;
            const done = () => { this._plCoverActive--; this._plCoverPump(); };
            this._getCachedCoverUrl(job.origUrl).then((cachedUrl) => {
                if (!this._destroyed && job.imgEl.isConnected) job.imgEl.src = cachedUrl || job.origUrl;
                done();
            }, done);
        }
    }

    _vsRender() {
        const list = this.$.plList;
        if (!list || !this.playlist.length) return;
        const scrollTop = list.scrollTop;
        const viewH = list.clientHeight;
        const total = this.playlist.length;
        const startRaw = Math.floor(scrollTop / this._VS_ITEM_H);
        const endRaw = Math.ceil((scrollTop + viewH) / this._VS_ITEM_H);
        const start = Math.max(0, startRaw - this._VS_OVERSCAN);
        const end = Math.min(total, endRaw + this._VS_OVERSCAN);
        // 범위 동일하면 스킵
        if (start === this._vsRenderedRange.start && end === this._vsRenderedRange.end) return;
        this._vsRenderedRange = { start, end };
        // 기존 아이템 제거
        this._vsItems.forEach(el => el.remove());
        this._vsItems = [];
        const frag = document.createDocumentFragment();
        
        // 루프 전 계산 (this.cover는 변하지 않으므로 반복 계산 불필요)
        const folderCover = this.cover || '';
        const folderCoverHtml = folderCover ? this._esc(folderCover) : '';
        // JS 문자열 리터럴 + HTML 속성 중첩 이스케이프
        // 1) & → &amp; (먼저, URL의 '&'를 HTML 속성에서 안전하게)
        // 2) \ → \\ (JS 이스케이프)
        // 3) ' → \' (JS 문자열 구분자)
        // 4) " → &quot; (HTML 속성 구분자 충돌 방지)
        // 5) < > → &lt; &gt; (HTML 파서 안전)
        const escForOnerror = (s) => String(s)
            .replace(/&/g, '&amp;')
            .replace(/\\/g, '\\\\')
            .replace(/'/g, "\\'")
            .replace(/"/g, '&quot;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;');
        const folderCoverJs = folderCover ? escForOnerror(folderCover) : '';
        
        // ★ 폴더 커버 prewarm: 같은 폴더의 모든 곡이 공유하는 폴더 커버 URL을
        //   가상 스크롤 루프 시작 전 한 번만 캐시 미리 로드 → 모든 li에서 hit
        //   FTP/SFTP 환경에서 100곡 같은 cover.jpg 매번 받던 문제 해결
        if (folderCover && !this._coverBlobCache.has(folderCover) && !this._coverBlobPending.has(folderCover)) {
            this._getCachedCoverUrl(folderCover);  // fire-and-forget (다음 호출 시 hit)
        }
        
        // ★ 트랙 번호 자릿수 (전체 곡 수에 맞춰 0 padding)
        //   예: 9곡 → 1자리 (1, 2, ..., 9)
        //       100곡 → 3자리 (001, 002, ..., 100)
        //       500곡 → 3자리 (001, 002, ..., 500)
        //   tabular-nums와 함께 정렬 깔끔
        const _numPadWidth = String(this.playlist.length).length;
        
        // ★ 비동기 캐시 로드 대기용 1x1 투명 PNG 데이터 URL
        //   <img src=""> 사용 시 일부 브라우저(Chrome 등)가 즉시 onerror 발동 →
        //   비동기 src 세팅 전에 onerror 트리거되어 첫 진입 시 썸네일 누락
        //   1x1 투명 PNG = 가장 호환성 좋은 표준 placeholder (모든 브라우저 정상 로드)
        const _imgPlaceholder = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkAAIAAAoAAv/lxKUAAAAASUVORK5CYII=';
        
        for (let i = start; i < end; i++) {
            const t = this.playlist[i];
            const li = document.createElement('li');
            li.className = 'fap-pl-item' + (i === this.currentIndex ? ' active' : '') + (i === this.currentIndex && !this.audio.paused ? ' playing' : '');
            // ★ (2026-10-31 13:35, 34차 후속 개선) li 를 새로 만들 때 검색 강조를 다시 붙이지 않아 한 칸만 스크롤해도 강조가 사라졌다 → 현재 일치 곡이면 클래스를 붙인다.
            if (this._plSearchMatches && this._plSearchPos >= 0 && i === this._plSearchMatches[this._plSearchPos]) li.classList.add('fap-pl-search-hit');
            li.dataset.index = i;
            li.style.position = 'absolute';
            li.style.top = (i * this._VS_ITEM_H) + 'px';
            li.style.left = '0';
            li.style.right = '0';
            li.style.height = this._VS_ITEM_H + 'px';
            // 커버 이미지: 트랙별 ID3 커버 우선, 실패 시 폴더 커버로 fallback
            // virtual scroll 친화적인 <img onerror> 방식 사용 (각 li 재사용되어도 안전)
            // 우선순위: track.coverApiUrl (ID3) → this.cover (폴더 이미지) → 🎵 아이콘
            // ★ ID3 커버 + 폴더 커버 모두 메모리 캐시 사용 (빈 img로 만든 후 비동기로 src 세팅)
            //   같은 세션 내에서 같은 URL 재요청 안 함 → 데이터 절감
            //   FTP/SFTP 환경: 폴더 cover.jpg가 100곡에 모두 같은 URL → 캐시 매우 효과적
            //
            // 폴더 커버 prewarm: 폴더 커버 캐시를 미리 로드 (한 번만 → 모든 li 공유)
            //   ID3 fallback 시 onerror가 동기적이라 async 캐시 조회 못 함 → 미리 캐시해두면 hit
            const folderCoverCachedSync = folderCover ? this._coverBlobCache.get(folderCover) : null;
            const folderCoverFallbackJs = folderCoverCachedSync 
                ? escForOnerror(folderCoverCachedSync) 
                : folderCoverJs;
            let coverHtml;
            let asyncCoverUrl = null;  // 비동기로 캐시 조회할 URL (없으면 null)
            if (t.coverApiUrl) {
                // ID3 커버 시도 (mp3 + 로컬)
                if (folderCover) {
                    // ID3 실패 → 폴더 커버로 전환 (캐시된 URL 우선), 그것도 실패 → 🎵 아이콘
                    coverHtml = `<img src="${_imgPlaceholder}" alt="" draggable="false" data-fap-fb="${this._esc(folderCoverCachedSync || folderCover)}">`;
                } else {
                    // ID3 실패 → 바로 🎵 아이콘
                    coverHtml = `<img src="${_imgPlaceholder}" alt="" draggable="false">`;
                }
                asyncCoverUrl = t.coverApiUrl;
            } else if (folderCoverHtml) {
                // ID3 시도 대상 아님 (mp3 아님/원격/vault) + 폴더 커버 있음
                //   FTP/SFTP에서 폴더 cover.jpg 사용하는 케이스 → 메모리 캐시 적용
                coverHtml = `<img src="${_imgPlaceholder}" alt="" draggable="false">`;
                asyncCoverUrl = folderCover;  // 원본 URL (escape 안 된 것)
            } else {
                // 폴더 커버도 없음 → 🎵 아이콘
                coverHtml = '<span>🎵</span>';
            }
            // ★ 트랙 번호 (1부터, 자릿수 padding) — 별도 span으로 분리해서 파일명 번호와 시각 구분
            //   예: 1자리 → "1", 3자리 → "001"
            //   CSS에서 작은 회색 박스로 표시 → 파일명에 이미 번호가 있어도 명확히 다름
            const _trackNum = String(i + 1).padStart(_numPadWidth, '0');
            li.innerHTML = `<div class="fap-pl-cover">${coverHtml}</div><span class="fap-pl-num">${_trackNum}</span><span class="fap-pl-name">${this._esc(t.name)}</span><span class="fap-pl-dur">${this._vsDurations[i] || ''}</span>`;
            // ★ (2026-10-11) 커버 실패 처리 — 종전 글자 속 onerror="…" 는 공유 페이지의 보안 정책(CSP: 인라인 스크립트 금지)에 막혀 실행되지 않아
            //   커버 없는 곡이 깨진 그림으로 보이고 콘솔 오류가 났다(탐색기는 정책이 허용해 정상 — app.js 는 그대로). 같은 동작을 코드로 붙인다:
            //   폴더 커버가 있으면 한 번 그것으로 바꾸고(data-fap-fb), 그것도 실패하거나 없으면 🎵.
            const _plImg = li.querySelector('.fap-pl-cover img');
            if (_plImg) {
                if (!this._plCoverErr) {
                    this._plCoverErr = (ev) => {
                        const im = ev.currentTarget;
                        const fb = im.getAttribute('data-fap-fb');
                        if (fb) { im.removeAttribute('data-fap-fb'); im.src = fb; return; }
                        im.removeEventListener('error', this._plCoverErr);
                        if (im.parentNode) im.parentNode.textContent = '🎵';
                    };
                }
                _plImg.addEventListener('error', this._plCoverErr);
            }
            // ★ 메모리 캐시에서 가져와 비동기로 src 세팅
            //   캐시 hit → 즉시 (네트워크 X) / 캐시 miss → 한 번 fetch 후 캐시 저장
            if (asyncCoverUrl) {
                // ★ (2026-09-23) 곧바로 받지 않고 순서 조절 대기열로(_plCoverLoad) — 곡이 먼저, 화면 꺼짐이면 나중에
                this._plCoverLoad(li.querySelector('.fap-pl-cover img'), asyncCoverUrl);
            }
            // 재생 중인 곡 마퀴
            if (i === this.currentIndex && !this.audio.paused) {
                const nameEl = li.querySelector('.fap-pl-name');
                if (nameEl) setTimeout(() => this._setPlMarquee(nameEl), 50);
            }
            frag.appendChild(li);
            this._vsItems.push(li);
        }
        list.appendChild(frag);
    }

    _vsScrollToIndex(idx) {
        const list = this.$.plList;
        if (!list) return;
        
        // 레이아웃이 아직 계산 안 됐으면 다음 프레임에 재시도 (초기 로드 대응)
        // ★ (2026-11-04 01:42, 54차 점검) 대기 중 재시도는 하나만(가장 최근 idx) 두고, 플레이어가 파기됐거나 목록이 문서에서 빠졌으면 멈춤 — 종전엔 높이 0 인 동안
        //   곡을 넘길 때마다 매 프레임 반복이 하나씩 늘었고(재현: 휴대폰 가로 공유 음악 60→120→…→300회/초), 닫힌 플레이어도 끝없이 붙잡았음. 높이가 생기면 바로 스크롤하는 동작은 그대로
        if (!list.clientHeight) {
            if (this._destroyed || !list.isConnected) return;
            this._vsScrollWant = idx;
            if (!this._vsScrollRaf) this._vsScrollRaf = requestAnimationFrame(() => { this._vsScrollRaf = 0; this._vsScrollToIndex(this._vsScrollWant); });
            return;
        }
        if (this._vsScrollRaf) { cancelAnimationFrame(this._vsScrollRaf); this._vsScrollRaf = 0; }   // ★ (2026-11-04 01:42, 54차 점검) 바로 스크롤했으면 남은 재시도(옛 idx)는 버림
        
        const itemTop = idx * this._VS_ITEM_H;
        const viewH = list.clientHeight;
        const total = this.playlist.length * this._VS_ITEM_H;
        
        // 현재 곡을 뷰포트 가운데에 배치
        // (뷰포트 높이 - 아이템 높이) / 2 만큼 위로 올려서 아이템이 중앙에 오도록
        let targetScroll = itemTop - (viewH - this._VS_ITEM_H) / 2;
        
        // 범위 제한: 0 이상, 최대 스크롤 이하
        const maxScroll = Math.max(0, total - viewH);
        targetScroll = Math.max(0, Math.min(targetScroll, maxScroll));
        
        list.scrollTop = targetScroll;
    }

    _vsUpdateActive() {
        this._vsItems.forEach(li => {
            const idx = parseInt(li.dataset.index, 10);
            const isActive = idx === this.currentIndex;
            const isPlaying = isActive && !this.audio.paused;
            li.classList.toggle('active', isActive);
            li.classList.toggle('playing', isPlaying);
            const nameEl = li.querySelector('.fap-pl-name');
            if (!nameEl) return;
            if (isPlaying) {
                this._setPlMarquee(nameEl);
            } else {
                this._clearPlMarquee(nameEl);
            }
        });
    }

    // ★ (2026-12-11 10:59, 521차) 아이폰 잠금화면 표지가 빈칸이 된 뒤 탭에 돌아와도 안 돌아오던 것 — app.js _msVisNewArt 와 같은 코드(진단 기록만 뺌).
    //   잠금화면 곡 구별 번호가 표지 주소의 해시라(WebKit) iOS 가 그 번호의 그림을 잃으면 같은 주소로는 안 돌아옴
    //   → 탭 복귀 재설정 때만 주소 끝에 _mv=시각 을 붙여 번호를 바꾸고, 그림을 먼저 받아 둔 뒤 넣는다(깜빡임 방지).
    //   바꾼 주소는 그 곡 동안 계속 씀. 받기 실패·3초 넘음이면 종전 그대로. 아이폰·아이패드만.
    _msVisNewArt(track, cb) {
        try {
            if (!this._isIOS || !('mediaSession' in navigator)) return false;
            const _m = this._currentMetadata;
            const cur = (_m && _m.artwork && _m.artwork[0]) ? String(_m.artwork[0].src || '') : '';
            if (!cur || cur.indexOf('blob:') === 0 || cur.indexOf('data:') === 0 || cur.indexOf('default-music-artwork') !== -1) return false;
            let orig = cur;
            if (this._msArtKeep && this._msArtKeep.url === cur) {
                orig = this._msArtKeep.orig;
            } else if (/[?&]_(ms|mv)=/.test(cur)) {
                const _q = cur.indexOf('?');
                const _rest = cur.slice(_q + 1).split('&').filter((s) => !/^_(ms|mv)=/.test(s));
                orig = cur.slice(0, _q) + (_rest.length ? '?' + _rest.join('&') : '');
            }
            const url = orig + (orig.indexOf('?') === -1 ? '?' : '&') + '_mv=' + Date.now();
            const idx = this.currentIndex;
            const seq = this._msVisArtSeq = (this._msVisArtSeq || 0) + 1;
            const img = new Image();
            let fin = false, to = null;
            const go = (ok) => {
                if (fin) return;
                fin = true;
                clearTimeout(to);
                img.onload = img.onerror = null;
                if (this._destroyed || seq !== this._msVisArtSeq || this.currentIndex !== idx) return;
                if (ok) this._msArtKeep = { orig: orig, url: url, img: img };
                cb(ok ? 'new' : 'same');
            };
            to = setTimeout(() => go(false), 3000);
            img.onload = () => go(true);
            img.onerror = () => go(false);
            img.src = url;
            return true;
        } catch (e) { return false; }
    }

    // ── Media Session (잠금화면/백그라운드 컨트롤) ──
    // ★ (2026-12-08 09:17, 461차) force=true 이면 값이 같아도 MediaMetadata 를 새로 만든다 — 탭으로 돌아올 때만 쓴다.
    //   잠금화면에서 iOS 가 표지 그림만 버린 경우, 같은 값이라고 건너뛰면 곡이 바뀔 때까지 표지가 안 돌아왔다.
    _updateMediaSession(track, force) {
        if (!('mediaSession' in navigator)) return;
        try {
            const artwork = [];
            // iOS Safari는 artwork 배열의 첫 번째만 시도하고 실패해도 fallback 안 함
            // 따라서 _updateTrackCover에서 확인된 _activeCoverUrl을 단일 artwork로 설정
            // 
            // _activeCoverUrl은 ID3 커버 확인 완료 후 설정됨:
            //   - ID3 로드 성공 → coverApiUrl
            //   - ID3 실패/미지원 → 폴더 이미지 URL (this.cover)
            //   - 둘 다 없음 → null → 기본 SVG 아이콘
            //
            // 첫 호출 시 (ID3 로드 전) _activeCoverUrl이 undefined일 수 있음 — 폴더 이미지로 시작
            let resolved = (typeof this._activeCoverUrl !== 'undefined')
                ? this._activeCoverUrl
                : (this.cover || null);
            // ★ (2026-08-20) 커버 확정 전에는 **직전에 성공한 커버**를 재사용한다.
            //   [로그로 확인된 증상] 다른 사이트에서 동영상을 재생했다가 웹하드로 돌아와
            //   다시 재생하면 잠금화면 썸네일이 안 나온다. 로그를 보면 항상 같은 형태다:
            //       ms_set { art:"default", activeCover:null }   ← 커버 없이 먼저 확정
            //       ms_art_blob_lookup { found:true }            ← 곧바로 커버 준비됨
            //       ms_set { art:"url", activeCover:"blob" }     ← 올바른 값으로 다시 설정
            //   코드상으로는 회복되는데 **iOS가 두 번째 설정을 반영하지 않는다**
            //   (다음 곡으로 넘기면 나오는 것도 그때 커버가 처음부터 확정되기 때문).
            //   → 애초에 '커버 없음' 상태를 한 번도 내보내지 않는 것이 해법이다.
            //   폴더 이미지(this.cover)조차 없는 폴더에서 이 구간이 생기므로,
            //   마지막으로 성공한 artwork를 기억해 두었다가 그 자리를 메운다.
            //   완전히 처음(기억된 것도 없음)일 때만 기본 아이콘으로 간다.
            //   ※ 폴백은 **'아직 확정 전'(undefined)일 때만** 적용한다.
            //     _activeCoverUrl 이 명시적으로 null 이면 "이 곡은 커버가 없다"고 확정된 것이므로
            //     그때까지 이전 곡 커버를 보여주면 엉뚱한 그림이 뜬다(부작용 방지).
            if (!resolved && typeof this._activeCoverUrl === 'undefined' && this._lastGoodArtworkUrl) {
                resolved = this._lastGoodArtworkUrl;
            }
            // ★ 잠금화면 artwork에는 blob: URL을 쓸 수 없다.
            //   커버 캐시(_getCachedCoverUrl)는 데이터 절감을 위해 blob: URL을 돌려주는데,
            //   페이지 안 <img>는 이를 정상 표시하지만 잠금화면·알림 카드의 커버는
            //   OS(브라우저 밖 별도 프로세스)가 직접 받아가므로 문서 스코프인 blob: URL을
            //   해석하지 못해 커버가 빈 채로 남는다. (iOS에서 확인 — 화면 안 커버는 정상인데
            //   잠금화면만 비어 있던 증상의 원인)
            //   → 캐시를 역조회해 원본 http(s) URL을 찾아 artwork로 사용한다.
            //     화면 표시 경로(_activeCoverUrl)는 blob 그대로 두므로 캐시 절감 효과는 유지된다.
            if (resolved && typeof resolved === 'string' && resolved.indexOf('blob:') === 0) {
                let origUrl = null;
                try {
                    if (this._coverBlobCache) {
                        // Map(원본URL → blobURL) 이므로 값으로 키를 되찾는다 (항목 수가 적어 부담 없음)
                        for (const [origKey, blobVal] of this._coverBlobCache) {
                            if (blobVal === resolved) { origUrl = origKey; break; }
                        }
                    }
                } catch(e) {}
                // 원본을 못 찾으면 깨진 blob을 넘기지 말고 기본 음표 아이콘으로 넘어가게 한다
                resolved = origUrl || null;
            }
            
            if (resolved) {
                // ★ (2026-08-20) 성공한 artwork를 기억해 둔다 — 위 폴백에서 '커버 없음' 구간을
                //   메우는 데 쓴다. blob: 는 잠금화면이 해석 못 하므로 저장하지 않는다
                //   (여기 도달한 resolved 는 이미 역조회로 원본 http(s) URL 로 바뀐 상태).
                if (String(resolved).indexOf('blob:') !== 0) this._lastGoodArtworkUrl = resolved;
                // ★ (2026-12-11 10:59, 521차) 탭 복귀 때 바꾼 표지 주소가 있으면 같은 곡 동안은 그 주소를 쓴다 — _msVisNewArt 주석
                if (this._msArtKeep && resolved === this._msArtKeep.orig) resolved = this._msArtKeep.url;
                // 이미지 MIME 자동 감지 (z_music/simple_mp3_player 참조)
                // FileStation은 주로 API URL이라 확장자 못 보지만, fallback으로 jpeg
                let imgType = 'image/jpeg';
                const lower = resolved.toLowerCase();
                if (lower.indexOf('.png') !== -1) imgType = 'image/png';
                else if (lower.indexOf('.webp') !== -1) imgType = 'image/webp';
                else if (lower.indexOf('.gif') !== -1) imgType = 'image/gif';
                
                // 여러 사이즈 제공 (z_music 방식 — iOS Safari가 적절한 걸 선택)
                artwork.push({ src: resolved, sizes: '96x96', type: imgType });
                artwork.push({ src: resolved, sizes: '128x128', type: imgType });
                artwork.push({ src: resolved, sizes: '192x192', type: imgType });
                artwork.push({ src: resolved, sizes: '256x256', type: imgType });
                artwork.push({ src: resolved, sizes: '384x384', type: imgType });
                artwork.push({ src: resolved, sizes: '512x512', type: imgType });
            } else {
                // ★ (2026-10-08) 기본 음표 아이콘 — PNG 파일(탐색기와 같음). 종전 SVG data URL 은 iOS 잠금화면에서 회색 빈 상자로 나왔다
                //   (탐색기는 v5.8.1g 에 고침, 공유엔 빠져 있었음). 공유는 mp3 만 표지를 받으므로 FLAC·M4A·OGG 는 늘 이 그림.
                if (!this._defaultArtwork) {
                    this._defaultArtwork = 'assets/images/default-music-artwork.png';
                }
                artwork.push({ src: this._defaultArtwork, sizes: '96x96', type: 'image/png' });
                artwork.push({ src: this._defaultArtwork, sizes: '128x128', type: 'image/png' });
                artwork.push({ src: this._defaultArtwork, sizes: '256x256', type: 'image/png' });
                artwork.push({ src: this._defaultArtwork, sizes: '512x512', type: 'image/png' });
            }
            const metadataObj = {
                title: track.name || '',
                artist: '',
                album: '',
                artwork: artwork
            };
            // ★ (2026-10-08) 값이 이전과 같으면 다시 설정하지 않는다(탐색기 2026-08-20 수정 이식) — 곡 전환 한 번에 이 함수가 여러 번 불리고,
            //   iOS 는 새 MediaMetadata 마다 잠금화면 카드를 다시 그려 깜빡였다. 세션이 비어 있으면 반드시 다시 설정.
            const _prev = this._currentMetadata;
            const _sameMeta = !!_prev
                && _prev.title === metadataObj.title
                && _prev.artist === metadataObj.artist
                && (_prev.artwork && _prev.artwork[0] ? _prev.artwork[0].src : null)
                   === (artwork[0] ? artwork[0].src : null)
                && !!navigator.mediaSession.metadata;
            if (!_sameMeta || force) {
                navigator.mediaSession.metadata = new MediaMetadata(metadataObj);
            }
            this._currentMetadata = metadataObj;
            // ★ (2026-10-08) 표지 유지 타이머(탐색기와 같음) — 재생 중 1초마다 잠금화면 정보가 사라졌는지만 보고, 사라졌을 때만 되살린다
            this._startArtworkMaintenance();
        } catch(e) {}
    }

    // ★ (2026-10-08) 아래 네 함수는 탐색기 플레이어(app.js)에서 이식 — 진단 기록(_msLog)만 빼고 같다.
    // 잠금화면 표지 유지: 재생 중 1초마다 정보가 사라졌는지 확인(사라졌을 때만 복구 — 무조건 재설정은 깜빡임이라 하지 않음)
    _startArtworkMaintenance() {
        if (!('mediaSession' in navigator)) return;
        if (this._artworkMaintenanceTimer) clearInterval(this._artworkMaintenanceTimer);
        this._artworkMaintenanceTimer = setInterval(() => {
            if (this._destroyed) return;
            if (!this.audio || this.audio.paused) return;
            const now = Date.now();
            if (now - this._lastArtworkCheck < 800) return;
            this._lastArtworkCheck = now;
            this._checkAndRestoreArtwork();
        }, 1000);
    }
    _checkAndRestoreArtwork() {
        if (!('mediaSession' in navigator)) return;
        if (!this._currentMetadata) return;
        let needsRestore = false;
        try {
            const meta = navigator.mediaSession.metadata;
            if (!meta || !meta.artwork || meta.artwork.length === 0) needsRestore = true;
        } catch (e) { needsRestore = true; }
        if (needsRestore) this._forceRefreshArtwork();
    }
    _forceRefreshArtwork() {
        if (!('mediaSession' in navigator)) return;
        if (!this._currentMetadata) return;
        try {
            const meta = JSON.parse(JSON.stringify(this._currentMetadata));   // 깊은 복사(참조 공유 방지)
            navigator.mediaSession.metadata = new MediaMetadata(meta);
        } catch (e) {}
    }
    // 오디오 처리(시각화)가 멈춰 있으면 되살린다 — iOS/사파리는 다른 탭·앱이 소리를 가져가면 'suspended' 가 아니라 'interrupted' 로 둔다
    _resumeAudioCtx() {
        try {
            const ctx = this._audioCtx;
            if (!ctx) return;
            if (ctx.state !== 'suspended' && ctx.state !== 'interrupted') return;
            const p = ctx.resume();
            if (p && typeof p.catch === 'function') p.catch(() => {});
        } catch (e) {}
    }

    // ── 플레이리스트 재생 시간 로드 ──
    _loadPlaylistDurations() {
        if (!this.playlist.length) return;
        if (this._durationLoadStarted) return; // 중복 실행 방지
        this._durationLoadStarted = true;
        
        // ★ FTP는 클라이언트 개별 측정(<audio> download) skip
        //   서버의 readPartial(CURLOPT_WRITEFUNCTION으로 정확히 64KB만 받음)만 사용
        //   - 성공한 곡: 시간 표시됨
        //   - 실패한 곡: 빈 칸, 재생 시 자동 캐시되어 다음부터 표시됨
        //   - 데이터 전송량 폭증 방지 (배포 사용자 912MB 이슈)
        //   - HTTP/2 프로토콜 에러 방지 (Content-Length 불일치)
        if (this._storageType === 'ftp') {
            this._skipClientMeasure = true; // 클라이언트 개별 측정 skip 플래그
        }
        
        // 스토리지 타입별 동시 연결 수 조절
        // - local/home/shared: 4 (빠름)
        // - sftp/smb/webdav: 2 (중간)
        // - ftp/s3: 1 (순차)
        let BATCH = 4;
        if (this._storageType === 'ftp' || this._storageType === 's3') {
            BATCH = 1;
        } else if (this._isRemote) {
            BATCH = 2;
        }
        let idx = 0;
        this._durLoaders = this._durLoaders || [];
        // 측정 완료한 duration 누적 (원격 스토리지일 때 서버에 일괄 저장용)
        this._pendingSave = [];
        const loadNext = () => {
            if (this._destroyed) return;
            // 이미 duration이 있는 항목은 스킵 (서버 캐시 hit)
            while (idx < this.playlist.length && this._vsDurations[idx]) {
                idx++;
            }
            if (idx >= this.playlist.length) {
                // 모든 로드 완료 → 원격 스토리지면 서버에 캐시 저장
                this._flushDurationsToServer();
                return;
            }
            const i = idx++;
            const track = this.playlist[i];
            
            // 시작 직전 한번 더 확인: 서버 응답이 방금 도착해서 _vsDurations가 채워졌을 수 있음
            if (this._vsDurations[i]) {
                loadNext();
                return;
            }
            // 시작 직전 한번 더 확인: 서버 details에 이 파일이 있으면 이미 서버가 처리
            if (track && track.fullName && this._serverAudioDetails && this._serverAudioDetails[track.fullName]) {
                loadNext();
                return;
            }
            
            // ★ FTP는 클라이언트 개별 측정 skip (Range 지원 불안정 → 전체 파일 다운로드로 퇴보)
            //   서버 readPartial로 성공한 것만 표시, 나머지는 재생 시 자동 캐시됨
            if (this._skipClientMeasure) {
                loadNext();
                return;
            }
            
            const tmpAudio = new Audio();
            tmpAudio._trackFullName = track ? track.fullName : null; // 서버 응답 시 취소용 식별자
            tmpAudio._trackIndex = i;
            this._durLoaders.push(tmpAudio);
            tmpAudio.preload = 'metadata';
            // ★ (2026-10-29 18:21, 22차 점검) 한 곡에서 다음 곡으로는 한 번만 — 측정 뒤 src='' + load() 가 error 이벤트를 다시 일으켜(빈 주소) 두 리스너가
            //   모두 loadNext 를 불러, 곡마다 동시 측정 수가 두 배로 늘었음(원격 저장소에서 받기 폭주)
            let _durSettled = false;
            const _durNext = () => { if (_durSettled) return; _durSettled = true; loadNext(); };
            tmpAudio.addEventListener('loadedmetadata', () => {
                if (this._destroyed) { tmpAudio.src = ''; tmpAudio.load(); return; }
                // 취소된 tmpAudio인지 확인 (서버 응답에 의해 취소됐을 수 있음)
                if (!tmpAudio.src) { _durNext(); return; }
                if (tmpAudio.duration && isFinite(tmpAudio.duration)) {
                    // 서버가 이미 더 정확한 값을 제공했는지 확인 (race condition 방지)
                    if (track && track.fullName && this._serverAudioDetails && this._serverAudioDetails[track.fullName]) {
                        // 서버 값 우선 → 클라이언트 측정값 버림
                        tmpAudio.src = '';
                        tmpAudio.load();
                        _durNext();
                        return;
                    }
                    this._vsDurations[i] = this._fmt(tmpAudio.duration);
                    // 현재 화면에 보이면 즉시 업데이트
                    const li = this.$.plList.querySelector(`.fap-pl-item[data-index="${i}"]`);
                    if (li) {
                        const durEl = li.querySelector('.fap-pl-dur');
                        if (durEl) durEl.textContent = this._vsDurations[i];
                    }
                    // 원격 스토리지 캐시용: 측정 결과를 _pendingSave에 누적 (서버 file_meta 올 때까지 보관)
                    if (track) {
                        this._pendingSave.push({
                            fullName: track.fullName,
                            duration: Math.round(tmpAudio.duration * 100) / 100,
                        });
                    }
                }
                tmpAudio.src = '';
                tmpAudio.load();
                _durNext();
            }, { once: true });
            tmpAudio.addEventListener('error', () => {
                if (this._destroyed) return;
                tmpAudio.src = '';
                tmpAudio.load();
                _durNext();
            }, { once: true });
            tmpAudio.src = this.playlist[i].url;
        };
        for (let b = 0; b < BATCH; b++) loadNext();
    }
    
    // 클라이언트가 측정한 duration을 서버에 저장 (원격 스토리지용)
    _flushDurationsToServer() {
        if (!this._pendingSave || !this._pendingSave.length) return;
        
        // _saveEndpoint가 아직 설정되지 않았으면 (서버 응답 대기 중) 최대 5초 대기
        if (!this._saveEndpoint) {
            if (!this._flushRetries) this._flushRetries = 0;
            if (this._flushRetries < 10) {
                this._flushRetries++;
                setTimeout(() => {
                    if (this._destroyed) return;
                    this._flushDurationsToServer();
                }, 500);
                return;
            }
            // 5초 대기 후에도 원격 정보 없음 → 로컬 스토리지로 판정 → 저장 건너뜀
            this._pendingSave = [];
            return;
        }
        
        if (!this._serverFileMeta) {
            this._pendingSave = [];
            return;
        }
        
        // 클라이언트 측정값을 서버 file_meta와 결합
        const items = [];
        for (const p of this._pendingSave) {
            const meta = this._serverFileMeta[p.fullName];
            if (!meta) continue; // 서버가 모르는 파일 (이미 삭제됐거나 추가된 후) 스킵
            items.push({
                path: meta.path,
                duration: p.duration,
                size: meta.size,
                mtime: meta.mtime,
            });
        }
        this._pendingSave = [];
        
        if (!items.length) return;
        
        // 서버에 일괄 저장 (fire-and-forget, CSRF는 App.api()가 자동 처리)
        if (typeof App !== 'undefined' && App.api) {
            App.api('save_audio_durations', {
                storage_id: this._saveStorageId || 0,
                items: items,
            }, 'POST').then(res => {
                if (window.FS_DEBUG_TRACKMETA) {
                    // console.log('[SaveAudioDurations]', {
                        // sent_items: items.length,
                        // response: res,
                    // });
                }
            }).catch(() => {});
        }
    }

    // ── Helpers ──
    // 현재 재생 중인 트랙 메타 정보 표시 (포맷, 비트레이트 등)
    _updateTrackMeta() {
        if (!this.$.meta) return;
        const track = this.playlist[this.currentIndex];
        if (!track) { this.$.meta.textContent = ''; return; }
        
        // 서버에서 받은 detailed 정보 조회 (track.fullName으로 직접 매칭)
        let detail = null;
        if (this._serverAudioDetails && track.fullName) {
            detail = this._serverAudioDetails[track.fullName];
        }
        
        // 디버그 로그 (콘솔에서 확인 가능)
        if (window.FS_DEBUG_TRACKMETA) {
            const keys = this._serverAudioDetails ? Object.keys(this._serverAudioDetails) : [];
            // console.log('[TrackMeta]', {
                // track_fullName: track.fullName,
                // track_name: track.name,
                // has_serverAudioDetails: !!this._serverAudioDetails,
                // totalDetailKeys: keys.length,
                // sampleKeys: keys.slice(0, 5),
                // keyExists: keys.includes(track.fullName),
                // detail_found: !!detail,
                // detail: detail,
                // has_serverFileMeta: !!this._serverFileMeta,
                // fileMeta: this._serverFileMeta ? this._serverFileMeta[track.fullName] : null,
            // });
        }
        
        // 확장자 표시
        const ext = (track.ext || '').toUpperCase() || 'AUDIO';
        const parts = [ext];
        
        if (detail) {
            // 서버에서 파싱한 정확한 정보 사용
            if (detail.sample_rate) parts.push(Math.round(detail.sample_rate / 1000) + 'kHz');
            if (detail.bitrate) parts.push(Math.round(detail.bitrate / 1000) + 'kbps');
            if (detail.channels === 1) parts.push('Mono');
            else if (detail.channels === 2) parts.push('Stereo');
            else if (detail.channels > 2) parts.push(detail.channels + 'ch');
        } else if (this._serverResponseReceived) {
            // 서버 응답은 도착했으나 이 파일의 details는 없음 → fallback bitrate 계산
            let fileSize = 0;
            if (this._serverFileMeta && track.fullName && this._serverFileMeta[track.fullName]) {
                fileSize = this._serverFileMeta[track.fullName].size || 0;
            }
            if (fileSize > 0 && this.audio && this.audio.duration && isFinite(this.audio.duration) && this.audio.duration > 0) {
                const estBitrate = Math.round((fileSize * 8) / this.audio.duration / 1000);
                if (estBitrate > 0 && estBitrate < 10000) {
                    parts.push('~' + estBitrate + 'kbps');
                }
            }
        }
        // else: 서버 응답 대기 중 → 확장자만 표시 (깜빡임 방지)
        
        this.$.meta.textContent = parts.join(' · ');
    }
    
    _fmt(s) {
        if (!s || !isFinite(s)) return '0:00';
        const h = Math.floor(s / 3600);
        const m = Math.floor((s % 3600) / 60);
        const sec = Math.floor(s % 60);
        const ss = (sec < 10 ? '0' : '') + sec;
        return h > 0 ? h + ':' + (m < 10 ? '0' : '') + m + ':' + ss : m + ':' + ss;
    }
    _esc(t) {
        const d = document.createElement('div');
        d.textContent = t;
        return d.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }

    // ── Destroy ──
    destroy() {
        try { if (this._fapRO) { this._fapRO.disconnect(); this._fapRO = null; } if (this._fapRaf) { cancelAnimationFrame(this._fapRaf); this._fapRaf = 0; } } catch (e) {}   // ★ (2026-09-26) 재생 줄 폭 관찰 해제
        if (this._destroyed) return;
        this._destroyed = true;
        try { if (this._noTabMo) { this._noTabMo.disconnect(); this._noTabMo = null; } } catch (e) {}   // ★ (2026-10-25) Tab 막기 감시 해제
        // ★ (2026-09-23) 재생목록 썸네일 대기열 정리(이벤트 해제·타이머 중지·떨어진 요소 참조 해제)
        clearTimeout(this._plCoverWait);
        if (this._plCoverVis) { document.removeEventListener('visibilitychange', this._plCoverVis); this._plCoverVis = null; }
        this._plCoverQ = null;
        this.audio.pause();
        // 비주얼라이저 정리
        this._stopVisualizer();
        // VU SVG 오버레이 정리 (10th rev: wrapper도 풀어주기)
        if (this._vuSvgRoot) {
            try { this._vuSvgRoot.remove(); } catch(e) {}
            this._vuSvgRoot = null;
            this._vuMeterL = null;
            this._vuMeterR = null;
            this._vuSvgInitialized = false;
        }
        if (this._vuCanvasWrap) {
            try {
                const canvas = this.$.visualizer;
                if (canvas && this._vuCanvasWrap.parentElement) {
                    this._vuCanvasWrap.parentElement.insertBefore(canvas, this._vuCanvasWrap);
                }
                this._vuCanvasWrap.remove();
            } catch(e) {}
            this._vuCanvasWrap = null;
        }
        // 미디어 keepalive / Wake Lock 정리 (자동 로그아웃/화면 잠금 방지 기능)
        this._stopMediaKeepalive();
        this._releaseWakeLock();
        // ★ (2026-10-08) 잠금화면 표지 유지 타이머 정리(탐색기와 같음)
        if (this._artworkMaintenanceTimer) { clearInterval(this._artworkMaintenanceTimer); this._artworkMaintenanceTimer = null; }
        this._currentMetadata = null;
        // 커버 테스트 이미지 정리 (메모리 누수 방지)
        if (this._coverTestImg) {
            this._coverTestImg.onload = null;
            this._coverTestImg.onerror = null;
            this._coverTestImg.src = '';
            this._coverTestImg = null;
        }
        // ★ 커버 메모리 캐시 정리 (blob URL revoke로 메모리 해제)
        //   페이지 새로고침/플레이어 종료 시 모든 blob URL 즉시 해제
        if (this._coverBlobCache) {
            this._coverBlobCache.forEach(blobUrl => {
                try { URL.revokeObjectURL(blobUrl); } catch(e) {}
            });
            this._coverBlobCache.clear();
        }
        if (this._coverBlobPending) {
            this._coverBlobPending.clear();
        }
        // ★ iOS 동시 fetch 큐 정리 (대기 중인 작업 reject)
        if (this._coverFetchQueue && this._coverFetchQueue.length > 0) {
            const _pending = this._coverFetchQueue.slice();
            this._coverFetchQueue.length = 0;
            _pending.forEach(task => {
                try { task.reject(new Error('destroyed')); } catch(e) {}
            });
        }
        // 마퀴 ResizeObserver 정리 (메모리 누수 방지)
        if (this._marqueeResizeObserver) {
            try { this._marqueeResizeObserver.disconnect(); } catch(e) {}
            this._marqueeResizeObserver = null;
        }
        if (this._marqueeResizeTimer) {
            cancelAnimationFrame(this._marqueeResizeTimer);
            this._marqueeResizeTimer = null;
        }
        // ★ 볼륨 토스트 타이머 정리 (메모리 누수 방지)
        if (this._volToastTimer) {
            clearTimeout(this._volToastTimer);
            this._volToastTimer = null;
        }
        // 스킨 선택기 document 리스너 해제 (메모리 누수 방지)
        if (this._skinMenuCloseHandler) {
            document.removeEventListener('click', this._skinMenuCloseHandler);
            this._skinMenuCloseHandler = null;
        }
        // ★ 가사 모달 드래그 document 리스너 해제 (메모리 누수 방지 v5.8.1c)
        //    _bindLyricsModalDrag에서 document에 등록한 mousemove/mouseup 정리
        if (this._lyricsModalDragHandlers) {
            try { document.removeEventListener('mousemove', this._lyricsModalDragHandlers.onMove); } catch(e) {}
            try { document.removeEventListener('mouseup', this._lyricsModalDragHandlers.onUp); } catch(e) {}
            this._lyricsModalDragHandlers = null;
        }
        this._lyricsModalDragBound = false;
        if (this._audioCtx) {
            try { this._audioCtx.close(); } catch(e) {}
            this._audioCtx = null;
            this._analyser = null;
            this._mediaSource = null;
            // ★ VU 미터용 스테레오 노드 정리 (v5.8.1d)
            this._vuSplitter = null;
            this._vuAnalyserL = null;
            this._vuAnalyserR = null;
            this._vuTimeDataL = null;
            this._vuTimeDataR = null;
        }
        // ★ (2026-10-11) 이퀄라이저 정리 — 필터 줄(설정 변경 알림 목록에서 빠짐)·상태 글자 구독·이 플레이어에 열린 팝업
        if (this._eqChain) { try { this._eqChain.dispose(); } catch (e) {} this._eqChain = null; this._eqOut = null; }
        if (this._eqUnsub) { try { this._eqUnsub(); } catch (e) {} this._eqUnsub = null; }
        try { if (window.FSEQ && this._skinSelectorEl && this._skinSelectorEl.querySelector('.fseq-pop')) FSEQ.closePopover(); } catch (e) {}
        this.audio.removeAttribute('src');
        this.audio.load();
        // 진행 중인 duration 로더 정리 (핸들러 제거 + src 클리어로 다운로드 중단)
        if (this._durLoaders && this._durLoaders.length) {
            this._durLoaders.forEach(a => {
                try { 
                    a.onloadedmetadata = null;
                    a.onerror = null;
                    // src=''+load()로 in-flight 다운로드 즉시 중단 (네트워크 낭비 방지)
                    a.removeAttribute('src');
                    a.load();
                } catch(e) {}
            });
            this._durLoaders = [];
        }
        // Media Session 정리
        if ('mediaSession' in navigator) {
            navigator.mediaSession.metadata = null;
            navigator.mediaSession.playbackState = 'none';
            try {
                ['play','pause','previoustrack','nexttrack','seekbackward','seekforward','seekto'].forEach(a => {
                    navigator.mediaSession.setActionHandler(a, null);
                });
            } catch(e) {}
        }
        // ★ MediaSession 복원 핸들러 제거 (메모리 누수 방지)
        if (this._pageshowHandler) {
            window.removeEventListener('pageshow', this._pageshowHandler);
            this._pageshowHandler = null;
        }
        if (this._mediaSessionVisHandler) {
            document.removeEventListener('visibilitychange', this._mediaSessionVisHandler);
            this._mediaSessionVisHandler = null;
        }
        // ★ (2026-09-22) positionState 즉시 갱신용 리스너 해제 — document 에 붙이므로
        //   플레이어를 닫았다 여는 매 회 쌓이지 않도록 반드시 떼어낸다.
        if (this._psOnHidden) {
            document.removeEventListener('visibilitychange', this._psOnHidden);
            this._psOnHidden = null;
        }
        this.container.innerHTML = '';
    }
}

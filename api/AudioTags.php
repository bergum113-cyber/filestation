<?php
/**
 * ★ (2026-12-06 17:10, 413차 펜닐 요청) 음악 파일 태그 읽기 — 미디어 화면 음악 라이브러리(api/MediaLibrary.php buildMusic)가 씀
 *
 *   읽는 것: 제목·가수·앨범 가수·앨범·트랙 번호·디스크 번호·연도·장르 (그 밖의 정보·그림은 읽지 않음 — 표지는 audio_cover·폴더 그림)
 *   형식: MP3(ID3v2.2·2.3·2.4, 없으면 ID3v1) · FLAC(Vorbis 주석) · OGG·Opus(Vorbis 주석) · M4A·M4B·AAC(MP4 ilst)
 *   - 파일 앞쪽만 읽음(최대 512KB, MP4 목차가 뒤에 있으면 목차만 4MB 까지) — 큰 표지 그림이 앞에 있으면 그 뒤 태그는 못 읽을 수 있음(그땐 폴더·파일 이름)
 *   - 글자: UTF-8·UTF-16 은 그대로, 옛 ISO-8859-1 칸에 들어 있는 한국어(CP949)는 UTF-8 이 아니면 CP949 로 읽어 봄
 *   - 실패하면 빈 배열(예외를 던지지 않음)
 *   ★ (2026-12-07 22:19, 431차 펜닐 제보) 가사가 들어 있는지('lyr' => 1 — 앨범 화면 '가사' 칸) · lyrics() 로 FLAC·OGG·Opus·M4A 안 가사 글
 *     (종전엔 MP3 안 가사·같은 이름 .lrc·.txt 만 보여, FLAC·M4A 에 든 가사는 '가사 없음'이었음)
 */
class AudioTags {
    const MAX_HEAD = 524288;
    const MAX_MOOV = 4194304;

    public static function read(string $abs, string $ext): array {
        $ext = strtolower($ext);
        $fh = @fopen($abs, 'rb');
        if (!$fh) return [];
        try {
            if ($ext === 'mp3') $t = self::mp3($fh);
            elseif ($ext === 'flac') $t = self::flac($fh);
            elseif (in_array($ext, ['ogg', 'oga', 'opus'], true)) $t = self::ogg($fh);
            elseif (in_array($ext, ['m4a', 'm4b', 'aac', 'mp4'], true)) $t = self::mp4($fh);
            else $t = [];
        } catch (\Throwable $e) {
            $t = [];
        }
        fclose($fh);
        return self::clean($t);
    }

    /** ★ (2026-12-07 22:19, 431차 펜닐 제보) FLAC·OGG·Opus·M4A 안 가사 글(없으면 '') — MP3 는 FileManager::getAudioLyrics 가 따로 읽음 */
    public static function lyrics(string $abs, string $ext): string {
        $ext = strtolower($ext);
        $fh = @fopen($abs, 'rb');
        if (!$fh) return '';
        try {
            if ($ext === 'flac') $t = self::flac($fh);
            elseif (in_array($ext, ['ogg', 'oga', 'opus'], true)) $t = self::ogg($fh);
            elseif (in_array($ext, ['m4a', 'm4b', 'aac', 'mp4'], true)) $t = self::mp4($fh);
            else $t = [];
        } catch (\Throwable $e) {
            $t = [];
        }
        fclose($fh);
        $v = (string)($t['_lyrics'] ?? '');
        if (substr($v, 0, 3) === "\xEF\xBB\xBF") $v = substr($v, 3);
        if ($v !== '' && !mb_check_encoding($v, 'UTF-8')) $v = self::toUtf8($v);
        return trim($v) === '' ? '' : $v;
    }

    /**
     * ★ (2026-12-08 00:36, 452차) FLAC·OGG·Opus·M4A 안 그림 — ['mime' => ..., 'data' => ...] 또는 null. MP3 는 FileManager::extractID3v2Cover 가 따로(종전대로)
     *   FLAC: PICTURE 블록(앞 표지 3번을 먼저) · OGG·Opus: 주석의 METADATA_BLOCK_PICTURE(base64, FLAC 그림 구조) · M4A: moov>udta>meta>ilst>covr
     *   그림은 16MB 까지, 파일 앞쪽(목차·주석)만 읽음
     */
    const MAX_PIC = 16777216;
    public static function cover(string $abs, string $ext): ?array {
        $ext = strtolower($ext);
        $fh = @fopen($abs, 'rb');
        if (!$fh) return null;
        try {
            if ($ext === 'flac') $c = self::flacCover($fh);
            elseif (in_array($ext, ['ogg', 'oga', 'opus'], true)) $c = self::oggCover($fh);
            elseif (in_array($ext, ['m4a', 'm4b', 'mp4', 'aac'], true)) $c = self::mp4Cover($fh);
            else $c = null;
        } catch (\Throwable $e) {
            $c = null;
        }
        fclose($fh);
        return ($c && $c['data'] !== '') ? $c : null;
    }

    /** FLAC 그림 구조(PICTURE 블록·METADATA_BLOCK_PICTURE) → [그림 종류, mime, 데이터] */
    private static function picStruct(string $b): ?array {
        $n = strlen($b);
        if ($n < 32) return null;
        $p = 0;
        $type = unpack('N', substr($b, $p, 4))[1]; $p += 4;
        $ml = unpack('N', substr($b, $p, 4))[1]; $p += 4;
        if ($ml > 256 || $p + $ml > $n) return null;
        $mime = strtolower(substr($b, $p, $ml)); $p += $ml;
        if ($p + 4 > $n) return null;
        $dl = unpack('N', substr($b, $p, 4))[1]; $p += 4;
        if ($dl > 65536 || $p + $dl + 20 > $n) return null;
        $p += $dl + 16;   // 설명 · 가로 · 세로 · 색 깊이 · 색 수
        $len = unpack('N', substr($b, $p, 4))[1]; $p += 4;
        if ($len <= 0 || $len > self::MAX_PIC || $p + $len > $n) return null;
        if ($mime === 'image/jpg') $mime = 'image/jpeg';
        return [(int)$type, $mime, substr($b, $p, $len)];
    }

    private static function flacCover($fh): ?array {
        if ((string)fread($fh, 4) !== 'fLaC') return null;
        $best = null;
        for ($i = 0; $i < 64; $i++) {
            $h = (string)fread($fh, 4);
            if (strlen($h) < 4) break;
            $last = (ord($h[0]) & 0x80) !== 0;
            $type = ord($h[0]) & 0x7F;
            $len = (ord($h[1]) << 16) | (ord($h[2]) << 8) | ord($h[3]);
            if ($type === 6 && $len > 0 && $len <= self::MAX_PIC + 65536) {
                $pic = self::picStruct((string)fread($fh, $len));
                if ($pic && ($best === null || ($pic[0] === 3 && $best[0] !== 3))) $best = $pic;
                if ($best && $best[0] === 3) break;
            } elseif ($len > 0 && fseek($fh, $len, SEEK_CUR) !== 0) break;
            if ($last) break;
        }
        return $best ? ['mime' => $best[1], 'data' => $best[2]] : null;
    }

    /** OGG·Opus — 두 번째 패킷(주석)을 그림 크기만큼 이어 붙여 METADATA_BLOCK_PICTURE(없으면 옛 COVERART)를 찾음 */
    private static function oggCover($fh): ?array {
        $buf = (string)fread($fh, self::MAX_PIC + 1048576);
        $p = 0; $n = strlen($buf); $packets = []; $cur = ''; $g = 0;
        while ($p + 27 <= $n && count($packets) < 2 && $g++ < 100000) {
            if (substr($buf, $p, 4) !== 'OggS') break;
            $segs = ord($buf[$p + 26]);
            if ($p + 27 + $segs > $n) break;
            $lace = substr($buf, $p + 27, $segs);
            $dp = $p + 27 + $segs;
            for ($i = 0; $i < $segs; $i++) {
                $l = ord($lace[$i]);
                if ($dp + $l > $n) { $g = 999999; break; }
                $cur .= substr($buf, $dp, $l);
                $dp += $l;
                if ($l < 255) { $packets[] = $cur; $cur = ''; if (count($packets) >= 2) break; }
            }
            $p = $dp;
        }
        if (count($packets) < 2) return null;
        $c = $packets[1];
        if (substr($c, 0, 7) === "\x03vorbis") $c = substr($c, 7);
        elseif (substr($c, 0, 8) === 'OpusTags') $c = substr($c, 8);
        else return null;
        $m = strlen($c);
        if ($m < 8) return null;
        $q = 4 + (unpack('V', substr($c, 0, 4))[1] ?? 0);
        if ($q + 4 > $m) return null;
        $cnt = unpack('V', substr($c, $q, 4))[1] ?? 0; $q += 4;
        $best = null; $old = ''; $oldMime = '';
        for ($i = 0; $i < $cnt && $i < 500 && $q + 4 <= $m; $i++) {
            $l = unpack('V', substr($c, $q, 4))[1] ?? 0; $q += 4;
            if ($l <= 0 || $q + $l > $m) break;
            $kv = substr($c, $q, $l); $q += $l;
            $eq = strpos($kv, '=');
            if ($eq === false) continue;
            $k = strtoupper(substr($kv, 0, $eq));
            if ($k === 'METADATA_BLOCK_PICTURE') {
                $raw = base64_decode(substr($kv, $eq + 1), true);
                $pic = $raw !== false ? self::picStruct($raw) : null;
                if ($pic && ($best === null || ($pic[0] === 3 && $best[0] !== 3))) $best = $pic;
            } elseif ($k === 'COVERART' && $old === '') {
                $raw = base64_decode(substr($kv, $eq + 1), true);
                if ($raw !== false) $old = $raw;
            } elseif ($k === 'COVERARTMIME') $oldMime = strtolower(substr($kv, $eq + 1));
        }
        if ($best) return ['mime' => $best[1], 'data' => $best[2]];
        if ($old !== '') return ['mime' => $oldMime !== '' ? $oldMime : (substr($old, 0, 3) === "\xFF\xD8\xFF" ? 'image/jpeg' : (substr($old, 0, 8) === "\x89PNG\r\n\x1A\n" ? 'image/png' : '')), 'data' => $old];
        return null;
    }

    /** M4A — moov 를 읽어 ilst 의 covr(형식 13 JPEG · 14 PNG) */
    private static function mp4Cover($fh): ?array {
        $st = fstat($fh);
        $size = $st ? (int)$st['size'] : 0;
        $pos = 0;
        for ($i = 0; $i < 64 && $pos + 8 <= $size; $i++) {
            if (fseek($fh, $pos) !== 0) break;
            $h = (string)fread($fh, 8);
            if (strlen($h) < 8) break;
            $len = unpack('N', substr($h, 0, 4))[1] ?? 0;
            $type = substr($h, 4, 4);
            $hl = 8;
            if ($len === 1) { $x = (string)fread($fh, 8); if (strlen($x) < 8) break; $len = (unpack('N', substr($x, 0, 4))[1]) * 4294967296 + unpack('N', substr($x, 4, 4))[1]; $hl = 16; }
            elseif ($len === 0) $len = $size - $pos;
            if ($len < $hl) break;
            if ($type === 'moov') {
                if ($len - $hl > self::MAX_PIC + self::MAX_MOOV) return null;
                $moov = (string)fread($fh, (int)($len - $hl));
                $udta = self::mp4Find($moov, 'udta');
                $meta = $udta !== null ? self::mp4Find($udta, 'meta') : null;
                if ($meta === null) return null;
                $ilst = self::mp4Find($meta, 'ilst', 4);
                if ($ilst === null) $ilst = self::mp4Find($meta, 'ilst', 0);
                $covr = $ilst !== null ? self::mp4Find($ilst, 'covr') : null;
                $data = $covr !== null ? self::mp4Find($covr, 'data') : null;
                if ($data === null || strlen($data) <= 8) return null;
                $flag = unpack('N', substr($data, 0, 4))[1] & 0xFFFFFF;
                $img = substr($data, 8);
                $mime = $flag === 14 ? 'image/png' : ($flag === 13 ? 'image/jpeg' : (substr($img, 0, 3) === "\xFF\xD8\xFF" ? 'image/jpeg' : (substr($img, 0, 8) === "\x89PNG\r\n\x1A\n" ? 'image/png' : '')));
                return ['mime' => $mime, 'data' => $img];
            }
            $pos += $len;
        }
        return null;
    }

    /** 값 정리 — 앞뒤 공백·널 문자 제거, 길이 제한, 트랙·디스크는 숫자, 연도는 앞 4자리 */
    private static function clean(array $t): array {
        $out = [];
        foreach (['title', 'artist', 'albumartist', 'album', 'genre'] as $k) {
            if (!isset($t[$k])) continue;
            $v = trim(str_replace("\0", ' ', (string)$t[$k]));
            if (!mb_check_encoding($v, 'UTF-8')) $v = self::toUtf8($v);
            $v = preg_replace('/\s+/u', ' ', $v);
            if ($v === null || $v === '') continue;
            if ($k === 'genre' && preg_match('/^\((\d+)\)$/', $v, $m)) continue;   // ID3 숫자 장르 '(13)' 는 이름 표가 없어 버림
            $out[$k] = mb_substr($v, 0, 200);
        }
        foreach (['track', 'disc'] as $k) {
            if (!isset($t[$k])) continue;
            if (preg_match('/^\s*(\d{1,4})/', (string)$t[$k], $m) && (int)$m[1] > 0) $out[$k] = (int)$m[1];
        }
        if (isset($t['year']) && preg_match('/((?:19|20)\d\d)/', (string)$t['year'], $m)) $out['year'] = (int)$m[1];
        if (!empty($t['lyr']) || trim((string)($t['_lyrics'] ?? '')) !== '') $out['lyr'] = 1;   // ★ (2026-12-07 22:19, 431차 펜닐 제보) 가사 글은 버리고 있다는 표시만
        return $out;
    }

    private static function toUtf8(string $s): string {
        if ($s === '' || mb_check_encoding($s, 'UTF-8')) return $s;
        if (function_exists('mb_convert_encoding')) {
            $c = @mb_convert_encoding($s, 'UTF-8', 'CP949');
            if (is_string($c) && $c !== '' && mb_check_encoding($c, 'UTF-8')) return $c;
            $c = @mb_convert_encoding($s, 'UTF-8', 'ISO-8859-1');
            if (is_string($c)) return $c;
        }
        return '';
    }

    // ===== MP3 — ID3v2, 없으면 ID3v1 =====
    private static function mp3($fh): array {
        $head = (string)fread($fh, 10);
        $t = [];
        if (strlen($head) === 10 && substr($head, 0, 3) === 'ID3') {
            $ver = ord($head[3]);
            $flags = ord($head[5]);
            $size = self::syncsafe(substr($head, 6, 4));
            $body = (string)fread($fh, min($size, self::MAX_HEAD));
            if ($flags & 0x80 && $ver < 4) $body = str_replace("\xFF\x00", "\xFF", $body);   // 태그 전체 비동기화(2.2·2.3)
            $t = self::id3v2($body, $ver, $flags);
        }
        if (empty($t['title']) || empty($t['artist'])) {
            $st = fstat($fh);
            if ($st && $st['size'] > 128 && fseek($fh, -128, SEEK_END) === 0) {
                $v1 = (string)fread($fh, 128);
                if (strlen($v1) === 128 && substr($v1, 0, 3) === 'TAG') {
                    $f = function ($o, $l) use ($v1) { return self::toUtf8(rtrim(substr($v1, $o, $l), "\0 ")); };
                    $one = ['title' => $f(3, 30), 'artist' => $f(33, 30), 'album' => $f(63, 30), 'year' => $f(93, 4)];
                    if ($v1[125] === "\0" && $v1[126] !== "\0") $one['track'] = (string)ord($v1[126]);
                    foreach ($one as $k => $v) if ($v !== '' && empty($t[$k])) $t[$k] = $v;
                }
            }
        }
        return $t;
    }

    private static function syncsafe(string $b): int {
        if (strlen($b) < 4) return 0;
        return ((ord($b[0]) & 0x7F) << 21) | ((ord($b[1]) & 0x7F) << 14) | ((ord($b[2]) & 0x7F) << 7) | (ord($b[3]) & 0x7F);
    }

    private static function id3v2(string $b, int $ver, int $flags): array {
        $map3 = ['TIT2' => 'title', 'TPE1' => 'artist', 'TPE2' => 'albumartist', 'TALB' => 'album', 'TRCK' => 'track', 'TPOS' => 'disc',
                 'TYER' => 'year', 'TDRC' => 'year', 'TORY' => 'year', 'TDOR' => 'year', 'TCON' => 'genre'];
        $map2 = ['TT2' => 'title', 'TP1' => 'artist', 'TP2' => 'albumartist', 'TAL' => 'album', 'TRK' => 'track', 'TPA' => 'disc', 'TYE' => 'year', 'TCO' => 'genre'];
        $t = [];
        $p = 0;
        $n = strlen($b);
        if ($ver >= 3 && ($flags & 0x40)) {   // 확장 머리글 건너뜀
            $ext = $ver === 4 ? self::syncsafe(substr($b, 0, 4)) : (unpack('N', substr($b, 0, 4))[1] ?? 0) + 4;
            if ($ext > 0 && $ext < $n) $p = $ext;
        }
        $guard = 0;
        while ($p + ($ver === 2 ? 6 : 10) <= $n && $guard++ < 2000) {
            if ($ver === 2) {
                $id = substr($b, $p, 3);
                $sz = (ord($b[$p + 3]) << 16) | (ord($b[$p + 4]) << 8) | ord($b[$p + 5]);
                $hl = 6;
                $fflags = 0;
            } else {
                $id = substr($b, $p, 4);
                $raw = substr($b, $p + 4, 4);
                $sz = $ver === 4 ? self::syncsafe($raw) : (unpack('N', $raw)[1] ?? 0);
                $fflags = (ord($b[$p + 9]));
                $hl = 10;
            }
            if ($id === '' || $id[0] === "\0" || !preg_match('/^[A-Z0-9]+$/', $id) || $sz <= 0 || $p + $hl + $sz > $n) break;
            $key = $ver === 2 ? ($map2[$id] ?? null) : ($map3[$id] ?? null);
            if (in_array($id, ['USLT', 'SYLT', 'ULT', 'SLT'], true) && $sz > 8) $t['lyr'] = 1;   // ★ (2026-12-07 22:19, 431차 펜닐 제보) 가사 프레임이 있음(글은 getAudioLyrics 가 읽음)
            if ($key !== null && empty($t[$key])) {
                $data = substr($b, $p + $hl, $sz);
                if ($ver === 4 && ($fflags & 0x02)) $data = str_replace("\xFF\x00", "\xFF", $data);   // 프레임 비동기화(2.4)
                if ($ver === 4 && ($fflags & 0x01) && strlen($data) > 4) $data = substr($data, 4);   // 데이터 길이 표시
                $v = self::id3text($data);
                if ($v !== '') $t[$key] = $v;
            }
            $p += $hl + $sz;
        }
        return $t;
    }

    /** ID3 글자 프레임 — 첫 바이트가 인코딩(0 ISO-8859-1 · 1 UTF-16 BOM · 2 UTF-16BE · 3 UTF-8), 여러 값은 널로 나뉨(첫 값만) */
    private static function id3text(string $d): string {
        if ($d === '') return '';
        $enc = ord($d[0]);
        $s = substr($d, 1);
        if ($enc === 1 || $enc === 2) {
            $be = $enc === 2;
            if (substr($s, 0, 2) === "\xFF\xFE") { $s = substr($s, 2); $be = false; }
            elseif (substr($s, 0, 2) === "\xFE\xFF") { $s = substr($s, 2); $be = true; }
            $cut = 0;
            for ($i = 0; $i + 1 < strlen($s); $i += 2) { if ($s[$i] === "\0" && $s[$i + 1] === "\0") { $cut = $i; break; } $cut = $i + 2; }
            $s = substr($s, 0, $cut);
            $u = function_exists('mb_convert_encoding') ? @mb_convert_encoding($s, 'UTF-8', $be ? 'UTF-16BE' : 'UTF-16LE') : '';
            return is_string($u) ? $u : '';
        }
        $z = strpos($s, "\0");
        if ($z !== false) $s = substr($s, 0, $z);
        if ($enc === 3) return mb_check_encoding($s, 'UTF-8') ? $s : self::toUtf8($s);
        return mb_check_encoding($s, 'UTF-8') ? $s : self::toUtf8($s);   // 0: ISO-8859-1 자리에 CP949·UTF-8 을 넣은 파일이 흔함
    }

    // ===== Vorbis 주석(FLAC·OGG·Opus 공통) =====
    private static function vorbis(string $d): array {
        $map = ['TITLE' => 'title', 'ARTIST' => 'artist', 'ALBUMARTIST' => 'albumartist', 'ALBUM ARTIST' => 'albumartist', 'ALBUM' => 'album',
                'TRACKNUMBER' => 'track', 'DISCNUMBER' => 'disc', 'DATE' => 'year', 'YEAR' => 'year', 'GENRE' => 'genre'];
        $t = [];
        $n = strlen($d);
        if ($n < 8) return $t;
        $vl = unpack('V', substr($d, 0, 4))[1] ?? 0;
        $p = 4 + $vl;
        if ($p + 4 > $n) return $t;
        $cnt = unpack('V', substr($d, $p, 4))[1] ?? 0;
        $p += 4;
        for ($i = 0; $i < $cnt && $i < 500 && $p + 4 <= $n; $i++) {
            $l = unpack('V', substr($d, $p, 4))[1] ?? 0;
            $p += 4;
            if ($l <= 0 || $p + $l > $n) break;
            $kv = substr($d, $p, $l);
            $p += $l;
            $eq = strpos($kv, '=');
            if ($eq === false) continue;
            $k = strtoupper(substr($kv, 0, $eq));
            if (isset($map[$k]) && empty($t[$map[$k]])) $t[$map[$k]] = substr($kv, $eq + 1);
            elseif (in_array($k, ['LYRICS', 'UNSYNCEDLYRICS', 'UNSYNCED LYRICS'], true) && empty($t['_lyrics'])) $t['_lyrics'] = substr($kv, $eq + 1);   // ★ (2026-12-07 22:19, 431차 펜닐 제보)
        }
        return $t;
    }

    private static function flac($fh): array {
        if ((string)fread($fh, 4) !== 'fLaC') return [];
        for ($i = 0; $i < 64; $i++) {
            $h = (string)fread($fh, 4);
            if (strlen($h) < 4) break;
            $last = (ord($h[0]) & 0x80) !== 0;
            $type = ord($h[0]) & 0x7F;
            $len = (ord($h[1]) << 16) | (ord($h[2]) << 8) | ord($h[3]);
            if ($type === 4) return $len > 0 && $len <= self::MAX_HEAD * 4 ? self::vorbis((string)fread($fh, $len)) : [];
            if ($len > 0 && fseek($fh, $len, SEEK_CUR) !== 0) break;
            if ($last) break;
        }
        return [];
    }

    /** OGG — 쪽(page)을 이어 붙여 두 번째 패킷(주석 머리글)을 꺼냄 */
    private static function ogg($fh): array {
        $buf = (string)fread($fh, self::MAX_HEAD);
        $p = 0;
        $n = strlen($buf);
        $packets = [];
        $cur = '';
        $guard = 0;
        while ($p + 27 <= $n && count($packets) < 2 && $guard++ < 500) {
            if (substr($buf, $p, 4) !== 'OggS') break;
            $segs = ord($buf[$p + 26]);
            if ($p + 27 + $segs > $n) break;
            $lace = substr($buf, $p + 27, $segs);
            $dp = $p + 27 + $segs;
            for ($i = 0; $i < $segs; $i++) {
                $l = ord($lace[$i]);
                if ($dp + $l > $n) { $guard = 9999; break; }
                $cur .= substr($buf, $dp, $l);
                $dp += $l;
                if ($l < 255) { $packets[] = $cur; $cur = ''; if (count($packets) >= 2) break; }
            }
            $p = $dp;
        }
        if (count($packets) < 2) return [];
        $c = $packets[1];
        if (substr($c, 0, 7) === "\x03vorbis") return self::vorbis(substr($c, 7));
        if (substr($c, 0, 8) === 'OpusTags') return self::vorbis(substr($c, 8));
        return [];
    }

    // ===== MP4(M4A) — moov > udta > meta > ilst =====
    private static function mp4($fh): array {
        $st = fstat($fh);
        $size = $st ? (int)$st['size'] : 0;
        $pos = 0;
        for ($i = 0; $i < 64 && $pos + 8 <= $size; $i++) {
            if (fseek($fh, $pos) !== 0) break;
            $h = (string)fread($fh, 8);
            if (strlen($h) < 8) break;
            $len = unpack('N', substr($h, 0, 4))[1] ?? 0;
            $type = substr($h, 4, 4);
            $hl = 8;
            if ($len === 1) { $x = (string)fread($fh, 8); if (strlen($x) < 8) break; $hi = unpack('N', substr($x, 0, 4))[1]; $lo = unpack('N', substr($x, 4, 4))[1]; $len = $hi * 4294967296 + $lo; $hl = 16; }
            elseif ($len === 0) $len = $size - $pos;
            if ($len < $hl) break;
            if ($type === 'moov') {
                if ($len - $hl > self::MAX_MOOV) return [];
                return self::mp4Moov((string)fread($fh, (int)($len - $hl)));
            }
            $pos += $len;
        }
        return [];
    }

    private static function mp4Find(string $d, string $type, int $skip = 0): ?string {
        $p = $skip;
        $n = strlen($d);
        $g = 0;
        while ($p + 8 <= $n && $g++ < 5000) {
            $len = unpack('N', substr($d, $p, 4))[1] ?? 0;
            $t = substr($d, $p + 4, 4);
            if ($len < 8 || $p + $len > $n) return null;
            if ($t === $type) return substr($d, $p + 8, $len - 8);
            $p += $len;
        }
        return null;
    }

    private static function mp4Moov(string $moov): array {
        $udta = self::mp4Find($moov, 'udta');
        if ($udta === null) return [];
        $meta = self::mp4Find($udta, 'meta');
        if ($meta === null) return [];
        $ilst = self::mp4Find($meta, 'ilst', 4);   // meta 는 앞 4바이트가 판·플래그
        if ($ilst === null) $ilst = self::mp4Find($meta, 'ilst', 0);
        if ($ilst === null) return [];
        $map = ["\xA9nam" => 'title', "\xA9ART" => 'artist', 'aART' => 'albumartist', "\xA9alb" => 'album', "\xA9day" => 'year', "\xA9gen" => 'genre'];
        $t = [];
        $p = 0;
        $n = strlen($ilst);
        $g = 0;
        while ($p + 8 <= $n && $g++ < 500) {
            $len = unpack('N', substr($ilst, $p, 4))[1] ?? 0;
            $type = substr($ilst, $p + 4, 4);
            if ($len < 8 || $p + $len > $n) break;
            $data = self::mp4Find(substr($ilst, $p + 8, $len - 8), 'data');
            if ($data !== null && strlen($data) >= 8) {
                $val = substr($data, 8);   // 판·형식 4바이트 + 지역 4바이트 뒤가 값
                if (isset($map[$type]) && empty($t[$map[$type]])) $t[$map[$type]] = $val;
                elseif ($type === "\xA9lyr" && empty($t['_lyrics'])) $t['_lyrics'] = $val;   // ★ (2026-12-07 22:19, 431차 펜닐 제보) M4A 가사
                elseif (($type === 'trkn' || $type === 'disk') && strlen($val) >= 4) {
                    $num = unpack('n', substr($val, 2, 2))[1] ?? 0;
                    if ($num > 0) $t[$type === 'trkn' ? 'track' : 'disc'] = (string)$num;
                }
            }
            $p += $len;
        }
        return $t;
    }
}

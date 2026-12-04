<?php
/**
 * phpseclib3 autoloader (FileStation 내장)
 */
spl_autoload_register(function ($class) {
    // phpseclib3 네임스페이스
    $prefix = 'phpseclib3\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) return;
    
    $relativeClass = substr($class, strlen($prefix));
    $file = __DIR__ . '/phpseclib/phpseclib/phpseclib/' . str_replace('\\', '/', $relativeClass) . '.php';
    
    if (file_exists($file)) {
        require $file;
    }
});

// ★ (2026-12-02 08:07, 382차 펜닐 결정 '공식 읽기 라이브러리 넣기') MaxMind DB Reader v1.15.0(Apache-2.0, 원본 그대로 — vendor/maxmind-db/src)
//   보안 설정의 GeoIP 'MMDB' 소스가 읽는 라이브러리. 종전엔 없어서 MMDB 를 골라도 국가가 항상 UNKNOWN 이었음
spl_autoload_register(function ($class) {
    $prefix = 'MaxMind\\Db\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) return;
    $file = __DIR__ . '/maxmind-db/src/' . str_replace('\\', '/', $class) . '.php';
    if (file_exists($file)) {
        require $file;
    }
});

<?php

/**
 * Версии статики: к css/js дописывается ?v=<хеш содержимого>, чтобы после
 * деплоя браузер сам скачал новые файлы, а не просил чистить кеш.
 *
 * Хеш от содержимого, не от mtime: rsync обновляет время всем файлам подряд.
 */

// Что учитываем в хеше сборки
const WS_BUILD_SOURCES = [
    'app/assets',
    'app/css',
    'app/js',
    'app/views',
];

function ws_asset_path(string $relative): string
{
    return __DIR__ . '/../../' . ltrim($relative, '/');
}

function ws_asset_hash(string $relative): string
{
    static $cache = [];

    if (isset($cache[$relative])) {
        return $cache[$relative];
    }

    $path = ws_asset_path($relative);
    $hash = is_file($path) ? substr(md5_file($path), 0, 10) : 'dev';

    return $cache[$relative] = $hash;
}

// 'app/js/app.js' -> 'app/js/app.js?v=1a2b3c4d5e'
function ws_asset(string $relative): string
{
    return $relative . '?v=' . ws_asset_hash($relative);
}

// Хеш всего фронтенда, по нему открытая вкладка узнаёт про новую версию
function ws_build(): string
{
    static $build = null;

    if ($build !== null) {
        return $build;
    }

    $hashes = [];

    foreach (WS_BUILD_SOURCES as $source) {
        $path = ws_asset_path($source);

        if (is_file($path)) {
            $hashes[$source] = md5_file($path);
            continue;
        }
        if (!is_dir($path)) {
            continue;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            /** @var SplFileInfo $file */
            if ($file->isFile()) {
                $hashes[$file->getPathname()] = md5_file($file->getPathname());
            }
        }
    }

    // Порядок обхода ФС не гарантирован, а хеш должен быть одинаковым
    ksort($hashes);

    return $build = substr(md5(implode('', $hashes)), 0, 10);
}

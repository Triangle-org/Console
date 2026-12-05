<?php declare(strict_types=1);

/**
 * @package     Triangle Console Component Tests
 * @link        https://github.com/Triangle-org/Console
 * @author      Ivan Zorin <creator@localzet.com>
 * @copyright   Copyright © 2016-2026 Localzet Group. All rights reserved.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * @license     AGPL-3.0-or-later
 */

require dirname(__DIR__) . '/vendor/autoload.php';

use Triangle\Console\Commands\RuntimeArtifactDownloader as Downloader;

final class RuntimeDownloadRaceStream
{
    public $context;

    public static string $payload = '';
    public static string $destination = '';

    private int $offset = 0;

    public function stream_open($path, $mode, $options, &$openedPath): bool
    {
        return true;
    }

    public function stream_read(int $count): string|false
    {
        if ($this->offset === 0) {
            file_put_contents(self::$destination, self::$payload);
        }

        $chunk = substr(self::$payload, $this->offset, $count);
        $this->offset += strlen($chunk);
        return $chunk;
    }

    public function stream_eof(): bool
    {
        return $this->offset >= strlen(self::$payload);
    }
}

final class RuntimeDownloadLateStream
{
    public $context;

    public static string $payload = '';
    public static int $now = 0;

    private int $offset = 0;

    public function stream_open($path, $mode, $options, &$openedPath): bool
    {
        return true;
    }

    public function stream_read(int $count): string|false
    {
        self::$now = 181_000_000_000;
        $chunk = substr(self::$payload, $this->offset, $count);
        $this->offset += strlen($chunk);
        return $chunk;
    }

    public function stream_eof(): bool
    {
        return $this->offset >= strlen(self::$payload);
    }
}

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

$expectFailure = static function (callable $call, string $message) use ($assert): void {
    try {
        $call();
    } catch (Throwable) {
        return;
    }

    $assert(false, $message);
};

$directory = sys_get_temp_dir() . '/triangle-console-runtime-' . bin2hex(random_bytes(8));
mkdir($directory, 0700, true);

try {
    $payload = "verified-runtime\0bytes";
    $digest = hash('sha256', $payload);
    $options = Downloader::contextOptions();
    $assert($options['ssl']['verify_peer'] === true, 'TLS certificate verification must remain enabled.');
    $assert($options['ssl']['verify_peer_name'] === true, 'TLS host verification must remain enabled.');
    $assert($options['http']['follow_location'] === 0, 'Runtime downloads must not follow redirects.');

    Downloader::validateUrl('https://static.zorin.space/php/php-8.4-micro.zip');
    $expectFailure(
        static fn() => Downloader::validateUrl('https://static.zorin.space.evil.test/php/php-8.4-micro.zip'),
        'A lookalike download host must be rejected.'
    );
    $expectFailure(
        static fn() => Downloader::normalizeDigest(null),
        'A missing trusted digest must be rejected.'
    );

    $validPath = $directory . '/valid.bin';
    $stream = fopen('php://temp', 'w+b');
    fwrite($stream, $payload);
    rewind($stream);
    Downloader::installResponse(
        $stream,
        ['HTTP/1.1 200 OK', 'Content-Length: ' . strlen($payload)],
        $validPath,
        $digest
    );
    fclose($stream);
    Downloader::verifyFile($validPath, $digest);
    $assert(file_get_contents($validPath) === $payload, 'A verified response must be installed intact.');

    if (!in_array('triangle-runtime-race', stream_get_wrappers(), true)) {
        stream_wrapper_register('triangle-runtime-race', RuntimeDownloadRaceStream::class);
    }
    $racedPath = $directory . '/raced.bin';
    RuntimeDownloadRaceStream::$destination = $racedPath;
    RuntimeDownloadRaceStream::$payload = $payload;
    $raceStream = fopen('triangle-runtime-race://runtime', 'rb');
    if (!is_resource($raceStream)) {
        throw new RuntimeException('Unable to open the runtime race test stream.');
    }
    Downloader::installResponse(
        $raceStream,
        ['HTTP/1.1 200 OK', 'Content-Length: ' . strlen($payload)],
        $racedPath,
        $digest
    );
    fclose($raceStream);
    $assert(file_get_contents($racedPath) === $payload, 'A parallel verified install must be accepted.');
    $assert(glob($directory . '/.runtime-*') === [], 'A verified concurrent install must remove its temporary file.');

    if (!in_array('triangle-runtime-late', stream_get_wrappers(), true)) {
        stream_wrapper_register('triangle-runtime-late', RuntimeDownloadLateStream::class);
    }
    $latePath = $directory . '/late.bin';
    RuntimeDownloadLateStream::$payload = $payload;
    RuntimeDownloadLateStream::$now = 0;
    $lateStream = fopen('triangle-runtime-late://runtime', 'rb');
    if (!is_resource($lateStream)) {
        throw new RuntimeException('Unable to open the runtime deadline test stream.');
    }
    $installWithClock = new ReflectionMethod(Downloader::class, 'installResponseWithClock');
    $expectFailure(
        static fn() => $installWithClock->invoke(
            null,
            $lateStream,
            ['HTTP/1.1 200 OK', 'Content-Length: ' . strlen($payload)],
            $latePath,
            $digest,
            Downloader::MAX_DOWNLOAD_BYTES,
            static fn(): int => RuntimeDownloadLateStream::$now
        ),
        'A response that finishes after the total deadline must be rejected.'
    );
    fclose($lateStream);
    $assert(!file_exists($latePath), 'A response past the total deadline must not be installed.');
    $assert(glob($directory . '/.runtime-*') === [], 'A late response must remove its temporary file.');

    $wrongDigestPath = $directory . '/wrong-digest.bin';
    $wrongDigestStream = fopen('php://temp', 'w+b');
    fwrite($wrongDigestStream, $payload);
    rewind($wrongDigestStream);
    $expectFailure(
        static fn() => Downloader::installResponse(
            $wrongDigestStream,
            ['HTTP/1.1 200 OK', 'Content-Length: ' . strlen($payload)],
            $wrongDigestPath,
            str_repeat('0', 64)
        ),
        'An artifact with a mismatched digest must be rejected.'
    );
    fclose($wrongDigestStream);
    $assert(!file_exists($wrongDigestPath), 'A failed verification must not leave a destination file.');
    $assert(glob($directory . '/.runtime-*') === [], 'A failed verification must remove temporary files.');

    $oversizedStream = fopen('php://temp', 'w+b');
    fwrite($oversizedStream, $payload);
    rewind($oversizedStream);
    $expectFailure(
        static fn() => Downloader::installResponse(
            $oversizedStream,
            ['HTTP/1.1 200 OK', 'Content-Length: ' . strlen($payload)],
            $directory . '/oversized.bin',
            $digest,
            8
        ),
        'An oversized declared response must be rejected before writing.'
    );
    fclose($oversizedStream);

    $redirectStream = fopen('php://temp', 'w+b');
    $expectFailure(
        static fn() => Downloader::installResponse(
            $redirectStream,
            ['HTTP/1.1 302 Found', 'Location: https://attacker.invalid/runtime'],
            $directory . '/redirect.bin',
            $digest
        ),
        'Redirect responses must be rejected.'
    );
    fclose($redirectStream);

    $truncatedStream = fopen('php://temp', 'w+b');
    fwrite($truncatedStream, $payload);
    rewind($truncatedStream);
    $expectFailure(
        static fn() => Downloader::installResponse(
            $truncatedStream,
            ['HTTP/1.1 200 OK', 'Content-Length: ' . (strlen($payload) + 1)],
            $directory . '/truncated.bin',
            $digest
        ),
        'A truncated response must be rejected.'
    );
    fclose($truncatedStream);

    $duplicateLengthStream = fopen('php://temp', 'w+b');
    $expectFailure(
        static fn() => Downloader::installResponse(
            $duplicateLengthStream,
            ['HTTP/1.1 200 OK', 'Content-Length: 1', 'Content-Length: 1'],
            $directory . '/duplicate-length.bin',
            $digest
        ),
        'Ambiguous duplicate Content-Length headers must be rejected.'
    );
    fclose($duplicateLengthStream);

    $tamperedCache = $directory . '/tampered-cache.bin';
    file_put_contents($tamperedCache, 'changed');
    $expectFailure(
        static fn() => Downloader::verifyFile($tamperedCache, $digest),
        'A modified cached artifact must be rejected.'
    );

    if (class_exists(ZipArchive::class)) {
        $archivePath = $directory . '/runtime.zip';
        $archive = new ZipArchive();
        if ($archive->open($archivePath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Unable to create the valid test archive.');
        }
        $archive->addFromString('php-8.4-micro', $payload);
        $archive->close();

        $archiveDigest = hash_file('sha256', $archivePath);
        if (!is_string($archiveDigest)) {
            throw new RuntimeException('Unable to hash the valid test archive.');
        }
        $extractedPath = $directory . '/extracted-runtime';
        Downloader::extractSingleArchiveMember($archivePath, $extractedPath, 'php-8.4-micro', $archiveDigest);
        $assert(file_get_contents($extractedPath) === $payload, 'The expected runtime archive entry must be extracted.');

        $unsafeArchivePath = $directory . '/unsafe.zip';
        $unsafeArchive = new ZipArchive();
        if ($unsafeArchive->open($unsafeArchivePath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Unable to create the unsafe test archive.');
        }
        $unsafeArchive->addFromString('php-8.4-micro', $payload);
        $unsafeArchive->addFromString('../outside.php', 'unexpected');
        $unsafeArchive->close();

        $unsafeDigest = hash_file('sha256', $unsafeArchivePath);
        if (!is_string($unsafeDigest)) {
            throw new RuntimeException('Unable to hash the unsafe test archive.');
        }
        $expectFailure(
            static fn() => Downloader::extractSingleArchiveMember(
                $unsafeArchivePath,
                $directory . '/unsafe-runtime',
                'php-8.4-micro',
                $unsafeDigest
            ),
            'Archives with unexpected entries must be rejected.'
        );
        $assert(!file_exists($directory . '/unsafe-runtime'), 'A rejected archive must not create an output file.');
    }

    echo "RUNTIME_ARTIFACT_DOWNLOADER=ok\n";
} finally {
    foreach (new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    ) as $entry) {
        $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($directory);
}

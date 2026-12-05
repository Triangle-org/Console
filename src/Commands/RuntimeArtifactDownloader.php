<?php declare(strict_types=1);

/**
 * @package     Triangle Console Component
 * @link        https://github.com/Triangle-org/Console
 *
 * @author      Ivan Zorin <creator@localzet.com>
 * @copyright   Copyright © 2016-2026 Localzet Group. All rights reserved.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * @license     https://www.gnu.org/licenses/agpl-3.0 GNU Affero General Public License v3.0
 *
 *              This program is free software: you can redistribute it and/or modify
 *              it under the terms of the GNU Affero General Public License as published
 *              by the Free Software Foundation, either version 3 of the License, or
 *              (at your option) any later version.
 *
 *              This program is distributed in the hope that it will be useful,
 *              but WITHOUT ANY WARRANTY; without even the implied warranty of
 *              MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 *              GNU Affero General Public License for more details.
 *
 *              You should have received a copy of the GNU Affero General Public License
 *              along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 *              For any questions, please contact <triangle@localzet.com>
 */

namespace Triangle\Console\Commands;

use InvalidArgumentException;
use RuntimeException;
use ZipArchive;

final class RuntimeArtifactDownloader
{
    private const HOST = 'static.zorin.space';
    public const MAX_DOWNLOAD_BYTES = 268_435_456;
    private const MAX_RUNTIME_BYTES = 536_870_912;
    private const SOCKET_TIMEOUT_SECONDS = 30;
    private const TOTAL_TIMEOUT_SECONDS = 180;

    public static function normalizeDigest(?string $digest): string
    {
        if ($digest === null || !preg_match('/\A[a-f0-9]{64}\z/i', $digest)) {
            throw new InvalidArgumentException('A trusted SHA-256 digest is required for the PHP runtime artifact.');
        }

        return strtolower($digest);
    }

    /** @return array{http: array<string, mixed>, ssl: array<string, mixed>} */
    public static function contextOptions(): array
    {
        return [
            'http' => [
                'method' => 'GET',
                'protocol_version' => 1.1,
                'header' => "User-Agent: triangle/console\r\nAccept-Encoding: identity\r\nConnection: close\r\n",
                'timeout' => self::SOCKET_TIMEOUT_SECONDS,
                'ignore_errors' => true,
                'follow_location' => 0,
                'max_redirects' => 0,
            ],
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
                'peer_name' => self::HOST,
                'allow_self_signed' => false,
                'SNI_enabled' => true,
            ],
        ];
    }

    public static function validateUrl(string $url): void
    {
        $parts = parse_url($url);
        if (!is_array($parts)) {
            throw new InvalidArgumentException('The PHP runtime URL is invalid.');
        }

        if (
            strtolower((string)($parts['scheme'] ?? '')) !== 'https'
            || strtolower((string)($parts['host'] ?? '')) !== self::HOST
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['query'])
            || isset($parts['fragment'])
            || (isset($parts['port']) && $parts['port'] !== 443)
            || !preg_match('#\A/php/php-[0-9]+\.[0-9]+-micro(?:\.zip)?\z#D', (string)($parts['path'] ?? ''))
        ) {
            throw new InvalidArgumentException('The PHP runtime URL must use the approved HTTPS host and artifact path.');
        }
    }

    public static function ensureFile(string $url, string $destination, string $expectedSha256): void
    {
        $expectedSha256 = self::normalizeDigest($expectedSha256);
        self::validateUrl($url);

        if (file_exists($destination) || is_link($destination)) {
            self::verifyFile($destination, $expectedSha256);
            return;
        }

        $context = stream_context_create(self::contextOptions());
        $input = @fopen($url, 'rb', false, $context);
        if (!is_resource($input)) {
            throw new RuntimeException('The PHP runtime download failed before an HTTP response was received.');
        }

        try {
            /** @var list<string> $http_response_header */
            $headers = $http_response_header ?? [];
            self::installResponse($input, $headers, $destination, $expectedSha256);
        } finally {
            fclose($input);
        }
    }

    /**
     * @param resource $input
     * @param list<string> $headers
     */
    public static function installResponse(
        mixed $input,
        array $headers,
        string $destination,
        string $expectedSha256,
        int $maxBytes = self::MAX_DOWNLOAD_BYTES
    ): void {
        self::installResponseWithClock(
            $input,
            $headers,
            $destination,
            $expectedSha256,
            $maxBytes,
            static fn(): int => hrtime(true)
        );
    }

    /**
     * @param resource $input
     * @param list<string> $headers
     * @param callable(): int $monotonicClock
     */
    private static function installResponseWithClock(
        mixed $input,
        array $headers,
        string $destination,
        string $expectedSha256,
        int $maxBytes,
        callable $monotonicClock
    ): void {
        $expectedSha256 = self::normalizeDigest($expectedSha256);
        self::validateLimit($maxBytes);
        [$status, $contentLength] = self::parseHeaders($headers, $maxBytes);

        if ($status !== 200) {
            throw new RuntimeException("The PHP runtime server returned HTTP $status.");
        }
        if (!is_resource($input) || !in_array(get_resource_type($input), ['stream', 'persistent stream'], true)) {
            throw new InvalidArgumentException('The PHP runtime response body must be a readable stream.');
        }

        $directory = dirname($destination);
        $realDirectory = realpath($directory);
        if ($realDirectory === false || !is_dir($realDirectory) || !is_writable($realDirectory)) {
            throw new RuntimeException('The PHP runtime destination directory is not writable.');
        }

        $temporary = tempnam($realDirectory, '.runtime-');
        if ($temporary === false || dirname($temporary) !== $realDirectory) {
            if (is_string($temporary) && is_file($temporary)) {
                unlink($temporary);
            }
            throw new RuntimeException('Unable to create a temporary runtime file beside the destination.');
        }

        $output = @fopen($temporary, 'wb');
        if (!is_resource($output)) {
            unlink($temporary);
            throw new RuntimeException('Unable to open the temporary PHP runtime file.');
        }

        $installed = false;
        try {
            $hash = hash_init('sha256');
            $received = 0;
            $deadline = $monotonicClock() + self::TOTAL_TIMEOUT_SECONDS * 1_000_000_000;

            while (!feof($input)) {
                if ($monotonicClock() > $deadline) {
                    throw new RuntimeException('The PHP runtime download exceeded its total time limit.');
                }

                $chunk = @fread($input, 65_536);
                if ($monotonicClock() > $deadline) {
                    throw new RuntimeException('The PHP runtime download exceeded its total time limit.');
                }
                if ($chunk === false) {
                    throw new RuntimeException('The PHP runtime response could not be read completely.');
                }
                if ($chunk === '') {
                    if (feof($input)) {
                        break;
                    }
                    $metadata = stream_get_meta_data($input);
                    throw new RuntimeException(
                        !empty($metadata['timed_out'])
                            ? 'The PHP runtime download timed out.'
                            : 'The PHP runtime response stopped before reaching EOF.'
                    );
                }

                $received += strlen($chunk);
                if ($received > $maxBytes || ($contentLength !== null && $received > $contentLength)) {
                    throw new RuntimeException('The PHP runtime response exceeded its configured or declared size.');
                }

                hash_update($hash, $chunk);
                self::writeAll($output, $chunk);
            }

            if ($received === 0 || ($contentLength !== null && $received !== $contentLength)) {
                throw new RuntimeException('The PHP runtime response was empty or had an incomplete Content-Length.');
            }
            if (!hash_equals($expectedSha256, hash_final($hash))) {
                throw new RuntimeException('The PHP runtime SHA-256 does not match the configured trusted digest.');
            }

            $flushed = fflush($output);
            $closed = fclose($output);
            $output = null;
            if (!$flushed || !$closed) {
                throw new RuntimeException('Unable to flush the verified PHP runtime to disk.');
            }
            if (file_exists($destination) || is_link($destination)) {
                self::verifyFile($destination, $expectedSha256, $maxBytes);
                if ($monotonicClock() > $deadline) {
                    throw new RuntimeException('The PHP runtime download exceeded its total time limit.');
                }
                return;
            }
            if ($monotonicClock() > $deadline) {
                throw new RuntimeException('The PHP runtime download exceeded its total time limit.');
            }
            if (!@rename($temporary, $destination)) {
                throw new RuntimeException('Unable to atomically install the verified PHP runtime.');
            }

            $installed = true;
        } finally {
            if (is_resource($output)) {
                fclose($output);
            }
            if (!$installed && is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    public static function verifyFile(
        string $path,
        string $expectedSha256,
        int $maxBytes = self::MAX_DOWNLOAD_BYTES
    ): void {
        $expectedSha256 = self::normalizeDigest($expectedSha256);
        self::validateLimit($maxBytes);
        clearstatcache(true, $path);

        if (!is_file($path) || is_link($path)) {
            throw new RuntimeException('A cached PHP runtime must be a regular file, not a symlink.');
        }

        $size = filesize($path);
        $actualSha256 = hash_file('sha256', $path);
        if ($size === false || $size < 1 || $size > $maxBytes || !is_string($actualSha256)) {
            throw new RuntimeException('The cached PHP runtime has an invalid size or could not be read.');
        }
        if (!hash_equals($expectedSha256, $actualSha256)) {
            throw new RuntimeException('The cached PHP runtime SHA-256 does not match the configured trusted digest.');
        }
    }

    public static function extractSingleArchiveMember(
        string $archivePath,
        string $destination,
        string $expectedName,
        string $archiveSha256
    ): void {
        if (!class_exists(ZipArchive::class)) {
            throw new RuntimeException('The PHP zip extension is required to unpack the micro runtime archive.');
        }

        self::verifyFile($archivePath, $archiveSha256);
        $zip = new ZipArchive();
        if ($zip->open($archivePath) !== true) {
            throw new RuntimeException('The verified PHP runtime archive could not be opened.');
        }

        $input = null;
        $output = null;
        $temporary = null;
        $installed = false;
        try {
            if ($zip->numFiles !== 1 || $zip->getNameIndex(0) !== $expectedName) {
                throw new RuntimeException('The PHP runtime archive must contain only the expected root file.');
            }

            $stat = $zip->statIndex(0);
            $expectedSize = is_array($stat) ? ($stat['size'] ?? null) : null;
            if (!is_int($expectedSize) || $expectedSize < 1 || $expectedSize > self::MAX_RUNTIME_BYTES) {
                throw new RuntimeException('The uncompressed PHP runtime has an invalid size.');
            }

            $input = $zip->getStream($expectedName);
            if (!is_resource($input)) {
                throw new RuntimeException('The PHP runtime archive member could not be read.');
            }

            $directory = realpath(dirname($destination));
            if ($directory === false || !is_writable($directory)) {
                throw new RuntimeException('The extracted PHP runtime destination is not writable.');
            }
            $temporary = tempnam($directory, '.runtime-extract-');
            if ($temporary === false || dirname($temporary) !== $directory) {
                throw new RuntimeException('Unable to create a temporary extracted runtime file.');
            }
            $output = @fopen($temporary, 'wb');
            if (!is_resource($output)) {
                throw new RuntimeException('Unable to open the temporary extracted runtime file.');
            }

            $received = 0;
            while (!feof($input)) {
                $chunk = @fread($input, 65_536);
                if ($chunk === false || ($chunk === '' && !feof($input))) {
                    throw new RuntimeException('The PHP runtime archive member was truncated.');
                }
                if ($chunk === '') {
                    break;
                }

                $received += strlen($chunk);
                if ($received > self::MAX_RUNTIME_BYTES || $received > $expectedSize) {
                    throw new RuntimeException('The extracted PHP runtime exceeded its declared size.');
                }
                self::writeAll($output, $chunk);
            }
            if ($received !== $expectedSize) {
                throw new RuntimeException('The extracted PHP runtime did not match its declared size.');
            }

            fclose($input);
            $input = null;
            if (!$zip->close()) {
                throw new RuntimeException('The PHP runtime archive could not be closed cleanly.');
            }

            $flushed = fflush($output);
            $closed = fclose($output);
            $output = null;
            if (!$flushed || !$closed) {
                throw new RuntimeException('Unable to flush the extracted PHP runtime to disk.');
            }
            if (is_link($destination) || !@rename($temporary, $destination)) {
                throw new RuntimeException('Unable to atomically install the extracted PHP runtime.');
            }

            $installed = true;
        } finally {
            if (is_resource($input)) {
                fclose($input);
            }
            if (is_resource($output)) {
                fclose($output);
            }
            if (!$installed && is_string($temporary) && is_file($temporary)) {
                unlink($temporary);
            }
            if ($zip->status !== ZipArchive::ER_OK) {
                $zip->close();
            }
        }
    }

    private static function parseHeaders(array $headers, int $maxBytes): array
    {
        if (!isset($headers[0]) || !preg_match('/\AHTTP\/\d(?:\.\d)?\s+(\d{3})(?:\s|$)/i', trim($headers[0]), $match)) {
            throw new RuntimeException('The PHP runtime server returned an invalid HTTP status line.');
        }
        $status = (int)$match[1];

        $contentLength = null;
        $transferEncoding = null;
        foreach (array_slice($headers, 1) as $header) {
            if (preg_match('/\AContent-Length:\s*([0-9]+)\s*\z/i', trim($header), $match)) {
                if ($contentLength !== null) {
                    throw new RuntimeException('The PHP runtime response repeated Content-Length.');
                }

                $value = ltrim($match[1], '0');
                $value = $value === '' ? '0' : $value;
                $limit = (string)$maxBytes;
                if (strlen($value) > strlen($limit) || (strlen($value) === strlen($limit) && strcmp($value, $limit) > 0)) {
                    throw new RuntimeException('The declared PHP runtime response exceeds the configured size limit.');
                }
                $contentLength = (int)$value;
            } elseif (preg_match('/\ATransfer-Encoding:\s*(.+)\z/i', trim($header), $match)) {
                if ($transferEncoding !== null) {
                    throw new RuntimeException('The PHP runtime response repeated Transfer-Encoding.');
                }
                $transferEncoding = strtolower(trim($match[1]));
            } elseif (preg_match('/\AContent-Encoding:\s*(.+)\z/i', trim($header), $match)) {
                if (strtolower(trim($match[1])) !== 'identity') {
                    throw new RuntimeException('Compressed PHP runtime HTTP bodies are not supported.');
                }
            }
        }

        if ($transferEncoding !== null && ($transferEncoding !== 'chunked' || $contentLength !== null)) {
            throw new RuntimeException('The PHP runtime response has unsupported HTTP transfer framing.');
        }

        return [$status, $contentLength];
    }

    private static function validateLimit(int $maxBytes): void
    {
        if ($maxBytes < 1 || $maxBytes > self::MAX_DOWNLOAD_BYTES) {
            throw new InvalidArgumentException('The PHP runtime size limit is out of range.');
        }
    }

    /** @param resource $output */
    private static function writeAll(mixed $output, string $chunk): void
    {
        $offset = 0;
        $length = strlen($chunk);
        while ($offset < $length) {
            $written = fwrite($output, substr($chunk, $offset));
            if (!is_int($written) || $written < 1) {
                throw new RuntimeException('The PHP runtime could not be written to disk.');
            }
            $offset += $written;
        }
    }
}

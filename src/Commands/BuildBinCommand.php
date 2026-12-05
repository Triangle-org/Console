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

use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use ZipArchive;

/**
 * @author Ivan Zorin <ivan@zorin.space>
 */
class BuildBinCommand extends BuildPharCommand
{
    protected static string $defaultName = 'build:bin';
    protected static string $defaultDescription = 'Упаковать проект в BIN';

    protected float $php_version = 8.4;
    protected string $php_ini = 'memory_limit = 256M';

    protected string $bin_filename = 'localzet';
    protected ?string $bin_file = null;

    protected string $php_ini_file = '';

    /**
     * @return void
     */
    protected function configure(): void
    {
        parent::configure();
        $this->addArgument('version', InputArgument::OPTIONAL, 'Версия PHP');

        $this->php_version = $this->config('build.php_version', $this->php_version);
        $this->php_ini = $this->config('build.php_ini', $this->php_ini);

        $this->bin_filename = $this->config('build.bin_filename', $this->bin_filename);
        $this->bin_file = rtrim($this->output_dir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $this->bin_filename;

        $this->php_ini_file = rtrim($this->output_dir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'custominiheader.bin';
    }

    /**
     * @param InputInterface $input
     * @param OutputInterface $output
     * @return int
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $version = self::normalizePhpVersion($input->getArgument('version') ?? $this->php_version);
        $supportZip = class_exists(ZipArchive::class);
        $artifactName = "php-$version-micro" . ($supportZip ? '.zip' : '');
        $digestMap = $this->config('build.php_micro_sha256', []);
        $configuredDigest = getenv('TRIANGLE_CONSOLE_PHP_MICRO_SHA256');
        if (!is_string($configuredDigest) || $configuredDigest === '') {
            $configuredDigest = is_array($digestMap) ? ($digestMap[$artifactName] ?? null) : null;
        }
        $expectedSha256 = RuntimeArtifactDownloader::normalizeDigest(
            is_string($configuredDigest) ? $configuredDigest : null
        );

        if (!$this->input_dir || !is_dir($this->input_dir)) {
            throw new \RuntimeException('Для сборки нужен существующий каталог входных данных.');
        }
        if (!$this->output_dir) {
            throw new \RuntimeException('Для сборки нужен каталог выходных данных.');
        }
        if ($this->phar_stub && !is_file($this->input_dir . DIRECTORY_SEPARATOR . $this->phar_stub)) {
            throw new \RuntimeException('Файл инициализации (build.phar_stub) не существует.');
        }
        $this->checkEnv();

        if (!is_dir($this->output_dir) && !@mkdir($this->output_dir, 0777, true) && !is_dir($this->output_dir)) {
            throw new \RuntimeException('Не удалось создать каталог выходных файлов.');
        }

        $outputDirectory = rtrim($this->output_dir, DIRECTORY_SEPARATOR);
        $artifactPath = $outputDirectory . DIRECTORY_SEPARATOR . $artifactName;
        $sfxFile = $outputDirectory . DIRECTORY_SEPARATOR . "php-$version-micro";
        $url = "https://static.zorin.space/php/$artifactName";

        $output->writeln("\r\nПроверка PHP micro runtime v$version ...");
        RuntimeArtifactDownloader::ensureFile($url, $artifactPath, $expectedSha256);
        if ($supportZip) {
            RuntimeArtifactDownloader::extractSingleArchiveMember(
                $artifactPath,
                $sfxFile,
                "php-$version-micro",
                $expectedSha256
            );
        }

        $buildStatus = parent::execute($input, $output);
        if ($buildStatus !== self::SUCCESS) {
            return $buildStatus;
        }

        $output->writeln('Сборка BIN ...');

        // Создание бинарника
        if (!copy($sfxFile, $this->bin_file)) {
            $output->writeln("Ошибка копирования файла: $php_errormsg");
            return self::FAILURE;
        }
        unset($sfxFile);

        // Пользовательский INI-файл
        if (!empty($this->php_ini)) {
            if (file_exists($this->php_ini_file)) {
                unlink($this->php_ini_file);
            }

            $f = fopen($this->php_ini_file, 'wb');
            if (!$f) {
                $output->writeln("Ошибка открытия файла: $php_errormsg");
                return self::FAILURE;
            }

            fwrite($f, "\xfd\xf6\x69\xe6");
            fwrite($f, pack('N', strlen($this->php_ini)));
            fwrite($f, $this->php_ini);
            fclose($f);
            unset($f);

            if (file_put_contents($this->bin_file, file_get_contents($this->php_ini_file), FILE_APPEND) === false) {
                $output->writeln("Ошибка при записи в файл $this->bin_file");
                return self::FAILURE;
            }

            unlink($this->php_ini_file);
        }

        // PHAR-файл
        if (file_put_contents($this->bin_file, file_get_contents($this->phar_file), FILE_APPEND) === false) {
            $output->writeln("Ошибка при записи в файл $this->bin_file");
            return self::FAILURE;
        }

        unlink($this->phar_file);

        // Добавим права на выполнение
        chmod($this->bin_file, 0755);

        $output->writeln("\r\nСборка прошла успешно!\r\nФайл $this->bin_filename сохранён как $this->bin_file\r\n");

        return self::SUCCESS;
    }

    private static function normalizePhpVersion(mixed $version): string
    {
        $version = trim((string)$version);
        if (!preg_match('/\A([0-9]+)\.([0-9]+)(?:\.[0-9]+)?\z/', $version, $matches)) {
            throw new \InvalidArgumentException('Версия PHP должна иметь формат major.minor, например 8.4.');
        }

        $major = (int)$matches[1];
        $minor = (int)$matches[2];
        if ($major < 8 || $minor > 99) {
            throw new \InvalidArgumentException('Для сборки BIN требуется PHP 8.0 или новее.');
        }

        return "$major.$minor";
    }
}

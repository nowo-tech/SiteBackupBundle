<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Tests\Unit\Backup;

use Nowo\SiteBackupBundle\Backup\PrivateTempDirectory;
use Nowo\SiteBackupBundle\Tests\Unit\Engine\EngineFixtures;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

use function bin2hex;
use function chmod;
use function chown;
use function dirname;
use function file_put_contents;
use function fileowner;
use function fileperms;
use function function_exists;
use function glob;
use function is_dir;
use function is_file;
use function is_link;
use function is_writable;
use function mkdir;
use function posix_geteuid;
use function random_bytes;
use function rtrim;
use function sprintf;
use function str_repeat;
use function symlink;
use function sys_get_temp_dir;
use function var_export;

use const PHP_BINARY;

/**
 * REQ-SEC-004 CG L1: backup / verify / restore staging directories are 0700 under an unpredictable name.
 * 1.38.2: a missing `backup.work_dir` is created (0700) instead of failing every attempt.
 */
final class PrivateTempDirectoryTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = EngineFixtures::tempDir('sbb-ptd-');
    }

    protected function tearDown(): void
    {
        @chmod($this->dir . '/ro', 0o700);
        (new Filesystem())->remove($this->dir);
    }

    public function testCreatesOwnerOnlyDirectoriesWithRandomSuffix(): void
    {
        $a = PrivateTempDirectory::create('nowo-sbb-ptd-');
        $b = PrivateTempDirectory::create('nowo-sbb-ptd-', '');

        try {
            self::assertNotSame($a, $b);
            foreach ([$a, $b] as $dir) {
                self::assertDirectoryExists($dir);
                self::assertMatchesRegularExpression('#/nowo-sbb-ptd-[0-9a-f]{32}$#', $dir);
                self::assertSame('700', substr(sprintf('%o', fileperms($dir)), -3));
                self::assertSame(rtrim(sys_get_temp_dir(), '/'), dirname($dir));
            }
        } finally {
            (new Filesystem())->remove([$a, $b]);
        }
    }

    /**
     * The 1.38.1 code (non-recursive leaf mkdir straight under the base) fails on a fresh volume: only var/site-backup
     * exists, var/site-backup/work does not.
     */
    public function testTheOldNonRecursiveMkdirFailsWhenWorkDirIsMissing(): void
    {
        mkdir($this->dir . '/var/site-backup', 0o755, true);
        $base = $this->dir . '/var/site-backup/work';

        $legacy = static function (string $prefix, string $base): string {
            for ($i = 0; $i < 5; ++$i) {
                $path = $base . '/' . $prefix . bin2hex(random_bytes(16));
                if (@mkdir($path, 0o700)) {
                    return $path;
                }
            }

            throw new RuntimeException('Unable to create a private temporary directory for the backup staging tree.');
        };

        try {
            $legacy('nowo-site-backup-mysql-', $base);
            self::fail('the 1.38.1 algorithm created a directory under a missing base');
        } catch (RuntimeException $e) {
            self::assertSame('Unable to create a private temporary directory for the backup staging tree.', $e->getMessage());
        }

        $staging = PrivateTempDirectory::createOwned('nowo-site-backup-mysql-', $base);
        self::assertSame($base, dirname($staging));
    }

    public function testCreatesAMissingWorkDirOwnerOnlyAndStagesInIt(): void
    {
        mkdir($this->dir . '/var', 0o755);
        chmod($this->dir . '/var', 0o755);
        $base = $this->dir . '/var/site-backup/work';

        $staging = PrivateTempDirectory::createOwned('nowo-site-backup-binlog-', $base . '/');

        self::assertSame($base, dirname($staging));
        self::assertMatchesRegularExpression('#/nowo-site-backup-binlog-[0-9a-f]{32}$#', $staging);
        foreach ([$this->dir . '/var/site-backup', $base, $staging] as $dir) {
            self::assertSame(0o700, fileperms($dir) & 0o777, $dir);
        }
        // An existing parent keeps its mode: only the directories this call created are tightened.
        self::assertSame(0o755, fileperms($this->dir . '/var') & 0o777);
        self::assertFileExists($staging . '/.owner');

        // The staging tree is usable: a file can be written in it.
        self::assertNotFalse(file_put_contents($staging . '/dump.sql', 'SELECT 1;'));
        // Second run: the base exists now and keeps its mode.
        chmod($base, 0o750);
        $second = PrivateTempDirectory::create('nowo-site-backup-binlog-', $base);
        self::assertNotSame($staging, $second);
        self::assertSame(0o750, fileperms($base) & 0o777);
    }

    public function testConcurrentWorkersCreatingTheSameWorkDirAllSucceed(): void
    {
        $base     = $this->dir . '/race/site-backup/work';
        $autoload = dirname(__DIR__, 3) . '/vendor/autoload.php';
        $code     = sprintf(
            'require %s; usleep(random_int(0, 2000)); echo Nowo\SiteBackupBundle\Backup\PrivateTempDirectory::create("w-", %s);',
            var_export($autoload, true),
            var_export($base, true),
        );

        $processes = [];
        for ($i = 0; $i < 8; ++$i) {
            $processes[$i] = new Process([PHP_BINARY, '-r', $code]);
            $processes[$i]->start();
        }
        foreach ($processes as $process) {
            $process->wait();
            self::assertTrue($process->isSuccessful(), $process->getErrorOutput() . $process->getOutput());
            self::assertTrue(is_dir($process->getOutput()));
        }
        self::assertCount(8, glob($base . '/w-*') ?: []);
        self::assertSame(0o700, fileperms($base) & 0o777);
    }

    public function testAWorkDirThatCannotBeCreatedIsReportedByPath(): void
    {
        file_put_contents($this->dir . '/file', 'x');
        $base = $this->dir . '/file/work';

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(sprintf('backup.work_dir missing / not writable: "%s"', $base));

        PrivateTempDirectory::create('x-', $base);
    }

    public function testAReadOnlyWorkDirIsReportedByPath(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('root writes into a 0500 directory.');
        }
        mkdir($this->dir . '/ro', 0o500);
        chmod($this->dir . '/ro', 0o500);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(sprintf('backup.work_dir missing / not writable: "%s"', $this->dir . '/ro'));

        PrivateTempDirectory::create('x-', $this->dir . '/ro');
    }

    public function testASymlinkedWorkDirIsRefused(): void
    {
        mkdir($this->dir . '/real');
        symlink($this->dir . '/real', $this->dir . '/link');

        try {
            PrivateTempDirectory::create('x-', $this->dir . '/link');
            self::fail('a symlinked work_dir was used');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('must not be a symbolic link', $e->getMessage());
        }
        self::assertSame([], glob($this->dir . '/real/*') ?: []);
    }

    public function testAWorkDirOwnedByAnotherUserIsRefused(): void
    {
        if (!function_exists('posix_geteuid')) {
            self::markTestSkipped('ext-posix');
        }
        if (posix_geteuid() === 0) {
            $foreign = $this->dir . '/foreign';
            mkdir($foreign);
            chown($foreign, 65534);
        } else {
            // Writable for everyone but owned by root: a sticky temp dir of a non-root runner.
            $foreign = null;
            foreach ([rtrim(sys_get_temp_dir(), '/'), '/tmp', '/var/tmp', '/dev/shm'] as $candidate) {
                if (is_dir($candidate) && is_writable($candidate) && !is_link($candidate) && fileowner($candidate) !== posix_geteuid()) {
                    $foreign = $candidate;
                    break;
                }
            }
            if ($foreign === null) {
                self::markTestSkipped('no writable directory owned by another user.');
            }
        }

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(sprintf('backup.work_dir "%s" must be owned by the user running the backup.', $foreign));

        PrivateTempDirectory::create('x-', $foreign);
    }

    public function testExhaustedAttemptsNameTheBase(): void
    {
        $base = $this->dir . '/work';

        try {
            // A name over NAME_MAX: every leaf mkdir fails although the base is fine.
            PrivateTempDirectory::create(str_repeat('n', 300), $base);
            self::fail('an over-long name was created');
        } catch (RuntimeException $e) {
            self::assertSame(sprintf('Unable to create a private temporary directory for the backup staging tree in "%s".', $base), $e->getMessage());
        }
        self::assertTrue(is_dir($base));
        self::assertFalse(is_file($base . '/.owner'));
    }
}

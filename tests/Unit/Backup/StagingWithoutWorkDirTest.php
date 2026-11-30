<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Tests\Unit\Backup;

use Nowo\SiteBackupBundle\Tests\Unit\Engine\EngineFixtures;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

use function chown;
use function dirname;
use function file_put_contents;
use function fileowner;
use function function_exists;
use function glob;
use function is_writable;
use function mkdir;
use function posix_geteuid;
use function rtrim;
use function sprintf;
use function sys_get_temp_dir;
use function var_export;

use const PHP_BINARY;

/**
 * ZFC-M1 (1.38.2): without a configured work_dir the archiver stages in the system temp dir, which is usually owned
 * by root. That directory is never subject to the work_dir checks (symlink / owner): a non-root full backup, verify
 * and decrypt-extract keep working there.
 */
final class StagingWithoutWorkDirTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = EngineFixtures::tempDir('sbb-nowork-');
        mkdir($this->dir . '/project/config', 0o755, true);
        file_put_contents($this->dir . '/project/config/app.yaml', "foo: bar\n");
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    /**
     * @return iterable<string, array{string|null}>
     */
    public static function unsetWorkDirs(): iterable
    {
        yield 'null' => [null];
        yield 'empty' => [''];
    }

    #[DataProvider('unsetWorkDirs')]
    public function testBackupAndVerifyStageInAForeignOwnedSystemTempDir(?string $workDir): void
    {
        $temp = $this->foreignTempDir();

        $autoload = dirname(__DIR__, 3) . '/vendor/autoload.php';
        $code     = sprintf(
            'require %s; $a = new Nowo\SiteBackupBundle\Backup\BackupArchiver(projectDir: %s, storageDir: %s, includePaths: ["config"], excludePatterns: [], databaseDumpCommand: null, processTimeoutSeconds: 60, workDir: %s);'
            . ' $art = $a->create("zfc", "phpunit"); $v = $a->verifyIntegrity($art); echo $v["ok"] ? "ok" : implode("; ", $v["errors"]);',
            var_export($autoload, true),
            var_export($this->dir . '/project', true),
            var_export($this->dir . '/storage', true),
            var_export($workDir, true),
        );
        $process = new Process([PHP_BINARY, '-d', 'sys_temp_dir=' . $temp, '-r', $code]);
        $process->run();

        self::assertSame('ok', $process->getOutput(), $process->getErrorOutput());
        self::assertCount(1, glob($this->dir . '/storage/*.tar.gz') ?: []);
        self::assertSame([], glob(rtrim($temp, '/') . '/nowo-site-backup-*') ?: [], 'a staging directory was left behind');
    }

    /**
     * A writable directory owned by another user to serve as the system temp dir: a fixture handed to nobody when
     * running as root, else the system temp dir itself when it is not ours (root-owned /tmp on a CI runner).
     */
    private function foreignTempDir(): string
    {
        if (!function_exists('posix_geteuid')) {
            self::markTestSkipped('ext-posix');
        }
        if (posix_geteuid() === 0) {
            $temp = $this->dir . '/foreign-tmp';
            mkdir($temp, 0o1777);
            chown($temp, 65534);

            return $temp;
        }
        $temp = rtrim(sys_get_temp_dir(), '/');
        if (fileowner($temp) === posix_geteuid() || !is_writable($temp)) {
            self::markTestSkipped('the system temp dir is owned by this user: no foreign-owned temp dir to stage in.');
        }

        return $temp;
    }
}

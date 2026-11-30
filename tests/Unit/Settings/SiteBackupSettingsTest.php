<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Tests\Unit\Settings;

use Nowo\InstanceSettingsBundle\Section\SettingField;
use Nowo\SiteBackupBundle\DependencyInjection\Configuration;
use Nowo\SiteBackupBundle\Settings\SiteBackupSettings;
use Nowo\SiteBackupBundle\Settings\SiteBackupSettingsSection;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Validator\Constraints\Range;

use function array_filter;
use function array_key_exists;
use function array_keys;
use function array_map;
use function explode;
use function file_get_contents;
use function is_array;
use function is_string;
use function iterator_to_array;
use function preg_match;
use function str_contains;
use function str_starts_with;
use function strpos;
use function substr;

/**
 * REQ-RUNTIME-004 rules 5 / 6 / 7 (1.40): the declared settings match docs/CONFIGURATION.md and the configuration
 * defaults; secrets, connection URLs and security switches are env-only.
 */
final class SiteBackupSettingsTest extends TestCase
{
    public function testDocumentationTableMatchesTheDeclaredSettings(): void
    {
        $doc = (string) file_get_contents(__DIR__ . '/../../../docs/CONFIGURATION.md');
        $at  = strpos($doc, '## Runtime settings (REQ-RUNTIME-004)');
        self::assertNotFalse($at, 'docs/CONFIGURATION.md has the runtime settings section');

        $rows = [];
        foreach (explode("\n", substr($doc, $at)) as $line) {
            if (preg_match('/^\| `([^`]+)` \| (\w+) \| .* \| (yes|no) \| (yes|no) \| `([^`]+)` \|/', $line, $m) === 1) {
                $rows[$m[1]] = ['type' => $m[2], 'secret' => $m[3] === 'yes', 'env_only' => $m[4] === 'yes', 'config' => $m[5]];
            } elseif ($rows !== [] && !str_starts_with($line, '|')) {
                break;
            }
        }

        $declared = array_map(static fn (array $s): array => ['type' => $s['type'], 'secret' => $s['secret'], 'env_only' => $s['env_only'], 'config' => $s['config']], SiteBackupSettings::settings());
        self::assertSame($declared, $rows);
    }

    public function testDefaultsMatchTheConfiguration(): void
    {
        $config = (new Processor())->processConfiguration(new Configuration(), [[]]);

        foreach (SiteBackupSettings::SETTINGS as $key => $setting) {
            $default = $setting['default'];
            if (is_string($default) && str_contains($default, '%')) {
                continue;
            }
            $value = $config;
            foreach (explode('.', $setting['config']) as $part) {
                self::assertTrue(is_array($value) && array_key_exists($part, $value), $key . ' is a configuration path');
                $value = $value[$part];
            }
            self::assertSame($default, $value, $key);
        }
    }

    public function testRuntimeKeysAndEnvOnlyRules(): void
    {
        self::assertSame([
            SiteBackupSettings::PROCESS_TIMEOUT,
            SiteBackupSettings::RETENTION_KEEP_LAST,
            SiteBackupSettings::RETENTION_MAX_AGE_DAYS,
            SiteBackupSettings::DRILL_RECORD_TABLE_STATS,
            SiteBackupSettings::DRILL_STATS_LOCK_WAIT_TIMEOUT,
        ], SiteBackupSettings::runtimeKeys());
        self::assertSame(SiteBackupSettings::SETTINGS, SiteBackupSettings::settings());

        foreach (SiteBackupSettings::SETTINGS as $key => $setting) {
            // Rule 6 / 7: no secret, connection URL or security switch can come from the database.
            if ($setting['secret'] || $setting['type'] === 'url' || str_starts_with($key, 'security') || str_contains($key, 'password') || str_contains($key, 'token')) {
                self::assertTrue($setting['env_only'], $key . ' is env-only');
            }
        }
        $secretEnvOnly = array_keys(array_filter(SiteBackupSettings::settings(), static fn (array $s): bool => $s['secret'] && $s['env_only']));
        foreach (['backup.database.url', 'backup.database.binlog_url', 'backup.database.restore_url', 'backup.drill.database_url', 'backup.signing.secret_key', 'security.password_hash', 'setup.setup_token', 'setup.cold_start.mysql_password'] as $key) {
            self::assertContains($key, $secretEnvOnly, $key . ' is an env-only secret');
        }
    }

    public function testInstanceSettingsSectionServesTheRuntimeKeysOnly(): void
    {
        $section = new SiteBackupSettingsSection();

        self::assertSame('site_backup', $section->getName());
        self::assertSame('settings.label', $section->getLabel());
        self::assertSame('settings.intro', $section->getIntro());
        self::assertSame('NowoSiteBackupBundle', $section->getTranslationDomain());
        self::assertSame('tabler:database-export', $section->getIcon());

        $fields = iterator_to_array($section->getFields(), false);
        self::assertSame(SiteBackupSettings::runtimeKeys(), array_map(static fn (SettingField $f): string => $f->name, $fields));
        foreach ($fields as $field) {
            foreach ($field->constraints as $constraint) {
                self::assertInstanceOf(Range::class, $constraint);
            }
        }

        foreach (['en', 'es', 'de', 'fr', 'it', 'nl', 'pt'] as $locale) {
            $yaml = (string) file_get_contents(__DIR__ . '/../../../src/Resources/translations/NowoSiteBackupBundle.' . $locale . '.yaml');
            foreach (['label', 'intro', 'process_timeout', 'retention_keep_last', 'retention_max_age_days', 'record_table_stats', 'stats_lock_wait_timeout'] as $key) {
                self::assertMatchesRegularExpression('/^\s+' . $key . ':/m', $yaml, $locale . ' settings.' . $key);
            }
        }
    }
}

<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Tests\Unit\Engine;

use Closure;
use DateTimeImmutable;
use InvalidArgumentException;
use LogicException;
use Nowo\SiteBackupBundle\Backup\BackupArchiver;
use Nowo\SiteBackupBundle\Command\RestoreDrillCommand;
use Nowo\SiteBackupBundle\Database\DumpImporter;
use Nowo\SiteBackupBundle\Database\TableStatsCollector;
use Nowo\SiteBackupBundle\Drill\Remote\ArchivePasswordEscrowInterface;
use Nowo\SiteBackupBundle\Drill\Remote\ConfiguredRemoteDrillSourceResolver;
use Nowo\SiteBackupBundle\Drill\Remote\DenyAllDrillApprovalGate;
use Nowo\SiteBackupBundle\Drill\Remote\DrillApproval;
use Nowo\SiteBackupBundle\Drill\Remote\DrillApprovalGateInterface;
use Nowo\SiteBackupBundle\Drill\Remote\NoArchivePasswordEscrow;
use Nowo\SiteBackupBundle\Drill\Remote\RemoteDrillRequest;
use Nowo\SiteBackupBundle\Drill\Remote\RemoteDrillSource;
use Nowo\SiteBackupBundle\Drill\Remote\RemoteDrillSourceResolverInterface;
use Nowo\SiteBackupBundle\Drill\Remote\RemoteRestoreDrill;
use Nowo\SiteBackupBundle\Drill\Remote\RemoteRestoreDrillInterface;
use Nowo\SiteBackupBundle\Drill\RestoreDrill;
use Nowo\SiteBackupBundle\Enum\ArchiveFormat;
use Nowo\SiteBackupBundle\Event\AbstractRemoteDrillEvent;
use Nowo\SiteBackupBundle\Event\RemoteDrillApprovedEvent;
use Nowo\SiteBackupBundle\Event\RemoteDrillFailedEvent;
use Nowo\SiteBackupBundle\Event\RemoteDrillFinishedEvent;
use Nowo\SiteBackupBundle\Event\RemoteDrillRequestedEvent;
use Nowo\SiteBackupBundle\Event\RemoteDrillStartedEvent;
use Nowo\SiteBackupBundle\Exception\BackupAlreadyRunningException;
use Nowo\SiteBackupBundle\Exception\CorruptArchiveException;
use Nowo\SiteBackupBundle\Exception\InsufficientDiskException;
use Nowo\SiteBackupBundle\Exception\RemoteDrillDeniedException;
use Nowo\SiteBackupBundle\Exception\RemoteTargetException;
use Nowo\SiteBackupBundle\Exception\WrongPasswordException;
use Nowo\SiteBackupBundle\Lock\BackupOperationLock;
use Nowo\SiteBackupBundle\Model\ArchivePassword;
use Nowo\SiteBackupBundle\Model\BackupArtifact;
use Nowo\SiteBackupBundle\Model\BackupOptions;
use Nowo\SiteBackupBundle\Remote\BackupRemoteTargetInterface;
use Nowo\SiteBackupBundle\Remote\InMemoryRemoteTarget;
use Nowo\SiteBackupBundle\Remote\RemoteBackupPublisher;
use Nowo\SiteBackupBundle\Remote\RemoteObject;
use Nowo\SiteBackupBundle\Restore\RestoreOrchestrator;
use Nowo\SiteBackupBundle\Service\SiteBackupManager;
use Nowo\SiteBackupBundle\Signing\BackupSigner;
use Nowo\SiteBackupBundle\Tests\Support\Lock\TtlRecordingStore;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use RuntimeException;
use SensitiveParameter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;

use function array_fill;
use function array_map;
use function base64_encode;
use function bin2hex;
use function count;
use function file_get_contents;
use function file_put_contents;
use function fileperms;
use function fopen;
use function fwrite;
use function glob;
use function hash;
use function in_array;
use function is_string;
use function json_decode;
use function random_bytes;
use function restore_error_handler;
use function rewind;
use function set_error_handler;
use function str_repeat;
use function stream_get_contents;
use function stream_get_meta_data;
use function stream_get_wrappers;
use function stream_socket_pair;
use function stream_wrapper_register;
use function strlen;
use function substr;

use const E_WARNING;
use const STREAM_IPPROTO_IP;
use const STREAM_PF_UNIX;
use const STREAM_SOCK_STREAM;

/**
 * 1.41+: remote restore drill (Beacon request 2026-12-01) — fetch, checks before decryption, approval + escrow,
 * per-run lock, cleanup on every exit path, audit events, CLI.
 */
final class RemoteDrillTest extends TestCase
{
    private const URL = 'mysql://app:pw@db/beacon';

    private string $root;

    private string $bin;

    private InMemoryRemoteTarget $target;

    private CollectingDispatcher $dispatcher;

    protected function setUp(): void
    {
        $this->root = EngineFixtures::tempDir('sbb-rdrill-');
        $this->bin  = $this->root . '/bin';
        (new Filesystem())->mkdir([$this->bin, $this->root . '/project/config', $this->root . '/stats', $this->root . '/work', $this->root . '/locks']);
        file_put_contents($this->root . '/project/config/app.yaml', 'a: b');
        $this->target     = new InMemoryRemoteTarget();
        $this->dispatcher = new CollectingDispatcher();
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    public function testRequestValidationAndSubject(): void
    {
        $run = new RemoteDrillRequest('ops@example.test', runId: 'run-42', tenantId: 't1');
        self::assertSame('t1|run:run-42', $run->subject());
        self::assertSame('|backup:20261201-030000-abcdef01', (new RemoteDrillRequest('cli', backupId: '20261201-030000-abcdef01'))->subject());
        self::assertSame(RemoteDrillRequest::DEFAULT_SCHEMA, $run->schema);

        foreach ([
            static fn (): RemoteDrillRequest => new RemoteDrillRequest('cli'),
            static fn (): RemoteDrillRequest => new RemoteDrillRequest('cli', runId: 'a', backupId: 'b'),
            static fn (): RemoteDrillRequest => new RemoteDrillRequest('cli', runId: '../x'),
            static fn (): RemoteDrillRequest => new RemoteDrillRequest('cli', runId: 'a', tenantId: 'a b'),
            static fn (): RemoteDrillRequest => new RemoteDrillRequest('two words', runId: 'a'),
            static fn (): RemoteDrillRequest => new RemoteDrillRequest('', runId: 'a'),
            static fn (): RemoteDrillRequest => new RemoteDrillRequest('cli', runId: 'a', rowTolerance: -1),
        ] as $i => $make) {
            try {
                $make();
                self::fail('Expected InvalidArgumentException #' . $i);
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testDefaultsFailClosed(): void
    {
        $request  = new RemoteDrillRequest('cli', runId: 'r1');
        $source   = new RemoteDrillSource($this->target, 'k.zip');
        $approval = new DrillApproval('|run:r1', 'cli', 'owner', new DateTimeImmutable(), new DateTimeImmutable('+5 minutes'));

        foreach ([
            static fn (): DrillApproval => (new DenyAllDrillApprovalGate())->consume('t0k', $request),
            static fn (): ArchivePassword => (new NoArchivePasswordEscrow())->release($source, $approval),
        ] as $call) {
            try {
                $call();
                self::fail('Expected RemoteDrillDeniedException');
            } catch (RemoteDrillDeniedException $e) {
                self::assertStringNotContainsString('t0k', $e->getMessage());
            }
        }
    }

    public function testConfiguredResolver(): void
    {
        $artifact = $this->publishBackup();
        $id       = $artifact->getId();
        $resolver = new ConfiguredRemoteDrillSourceResolver($this->target, 'backups/');
        $source   = $resolver->resolve(new RemoteDrillRequest('cli', backupId: $id));
        self::assertSame('backups/' . $id . '.tar.gz', $source->key);
        self::assertSame($id, $source->backupId);
        self::assertSame('backups/', $source->prefix);
        self::assertNull($source->tenantId);

        $denied = [
            [new ConfiguredRemoteDrillSourceResolver(), new RemoteDrillRequest('cli', backupId: $id), 'No remote target'],
            [$resolver, new RemoteDrillRequest('cli', runId: 'run-1'), 'Plan runs are host data'],
            [$resolver, new RemoteDrillRequest('cli', backupId: $id, tenantId: 't1'), 'tenant-scoped'],
        ];
        foreach ($denied as [$r, $request, $message]) {
            try {
                $r->resolve($request);
                self::fail('Expected RemoteDrillDeniedException');
            } catch (RemoteDrillDeniedException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }

        $this->assertRemoteError(static fn (): RemoteDrillSource => (new ConfiguredRemoteDrillSourceResolver(new InMemoryRemoteTarget(), 'nope'))->resolve(new RemoteDrillRequest('cli', backupId: $id)), 'prefix');
        $this->assertRemoteError(static fn (): RemoteDrillSource => $resolver->resolve(new RemoteDrillRequest('cli', backupId: '20991231-000000-00000000')), 'No remote archive');

        // An archive without its sidecar is not a candidate; two candidates are ambiguous.
        $this->target->upload(self::memory('x'), 'backups/' . $id . '-copy.tar.gz', 1, []);
        self::assertSame('backups/' . $id . '.tar.gz', $resolver->resolve(new RemoteDrillRequest('cli', backupId: $id))->key);
        $this->target->upload(self::memory('{}'), 'backups/' . $id . '-copy.tar.gz.backup.json', 2, []);
        $this->assertRemoteError(static fn (): RemoteDrillSource => $resolver->resolve(new RemoteDrillRequest('cli', backupId: $id)), 'Several remote archives');

        // Listing failures: a RemoteTargetException passes through, anything else is wrapped and redacted.
        foreach ([new RemoteTargetException('listing broke'), new RuntimeException('listing boom')] as $error) {
            $failing = new ScriptedRemoteTarget($this->target, list: static fn (): never => throw $error);
            try {
                (new ConfiguredRemoteDrillSourceResolver($failing))->resolve(new RemoteDrillRequest('cli', backupId: $id));
                self::fail('Expected RemoteTargetException');
            } catch (RemoteTargetException $e) {
                self::assertStringContainsString('listing', $e->getMessage());
            }
        }
    }

    public function testRemoteDrillPassesFailsAndCleansUp(): void
    {
        $artifact = $this->publishBackup();
        $drill    = $this->remoteDrill(restricted: true);

        $this->stats('drill_ok', ['user' => [3, '111']]);
        $result = $drill->drill(new RemoteDrillRequest('ops', backupId: $artifact->getId(), schema: 'drill_ok'), tick: static function (): void {});
        self::assertTrue($result->report->passed);
        self::assertSame(1, $result->report->tablesChecked);
        self::assertFalse($result->signatureVerified);
        self::assertFalse($result->escrowUsed);
        self::assertSame('backups/' . $artifact->getId() . '.tar.gz', $result->remoteKey);
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $result->drillId);
        self::assertSame(['passed', 'tables_checked', 'mismatches', 'duration_seconds', 'tolerated', 'written_during_backup', 'stats_in_snapshot'], array_keys($result->report->toArray()));
        self::assertSame([RemoteDrillRequestedEvent::class, RemoteDrillStartedEvent::class, RemoteDrillFinishedEvent::class], $this->eventClasses());
        self::assertStringContainsString('DROP DATABASE IF EXISTS `drill_ok`', (string) file_get_contents($this->root . '/statements'));
        self::assertSame([], glob($this->root . '/work/*') ?: [], 'temporary files removed');

        /** @var RemoteDrillStartedEvent $started */
        $started = $this->eventAt(1);
        self::assertSame('ops', $started->getOperator());
        self::assertSame($artifact->getId(), $started->getBackupId());
        self::assertNull($started->getRunId());
        self::assertNull($started->getTenantId());
        self::assertSame('drill_ok', $started->getSchema());
        self::assertSame($result->drillId, $started->getDrillId());
        self::assertSame($result->remoteKey, $started->getRemoteKey());
        self::assertFalse($started->isEscrowUsed());
        /** @var RemoteDrillFinishedEvent $finished */
        $finished = $this->eventAt(2);
        self::assertSame($result->report, $finished->getReport());

        $this->dispatcher->events = [];
        $this->stats('drill_bad', ['user' => [4, '112']]);
        self::assertFalse($drill->drill(new RemoteDrillRequest('ops', backupId: $artifact->getId(), schema: 'drill_bad'))->report->passed);

        // A failed import still drops the schema and the files.
        file_put_contents($this->root . '/fail-import', '1');
        $this->dispatcher->events = [];
        try {
            $drill->drill(new RemoteDrillRequest('ops', backupId: $artifact->getId(), schema: 'drill_imp'));
            self::fail('Expected a failure');
        } catch (RuntimeException) {
        }
        self::assertStringContainsString('DROP DATABASE IF EXISTS `drill_imp`', (string) file_get_contents($this->root . '/statements'));
        self::assertSame([], glob($this->root . '/work/*') ?: []);
        self::assertSame(RemoteDrillFailedEvent::class, $this->eventClasses()[2] ?? null);
    }

    public function testRefusalsBeforeAnyDownload(): void
    {
        $artifact = $this->publishBackup();
        $id       = $artifact->getId();
        $phrase   = ArchivePassword::fromString(bin2hex(random_bytes(12)));

        $cases = [
            'password and token' => [$this->remoteDrill(restricted: true), new RemoteDrillRequest('ops', backupId: $id), $phrase, 'tk-zq9', InvalidArgumentException::class],
            'empty token'        => [$this->remoteDrill(restricted: true), new RemoteDrillRequest('ops', backupId: $id), null, '', RemoteDrillDeniedException::class],
            'live schema'        => [$this->remoteDrill(restricted: true), new RemoteDrillRequest('ops', backupId: $id, schema: 'beacon'), null, null, InvalidArgumentException::class],
            'live account'       => [$this->remoteDrill(restricted: false), new RemoteDrillRequest('ops', backupId: $id), null, null, InvalidArgumentException::class],
            'other tenant'       => [$this->remoteDrill(restricted: true, resolver: new FixedResolver(new RemoteDrillSource($this->target, 'backups/' . $id . '.tar.gz', 'backups/', runId: 'r1', tenantId: 't2'))), new RemoteDrillRequest('ops', runId: 'r1', tenantId: 't1'), null, null, RemoteDrillDeniedException::class],
            'other run'          => [$this->remoteDrill(restricted: true, resolver: new FixedResolver(new RemoteDrillSource($this->target, 'backups/' . $id . '.tar.gz', 'backups/', runId: 'r2'))), new RemoteDrillRequest('ops', runId: 'r1'), null, null, RemoteDrillDeniedException::class],
            'other backup'       => [$this->remoteDrill(restricted: true, resolver: new FixedResolver(new RemoteDrillSource($this->target, 'backups/' . $id . '.tar.gz', 'backups/', backupId: 'zzz'))), new RemoteDrillRequest('ops', backupId: $id), null, null, RemoteDrillDeniedException::class],
            'unsafe key'         => [$this->remoteDrill(restricted: true, resolver: new FixedResolver(new RemoteDrillSource($this->target, '../etc/passwd', '', backupId: $id))), new RemoteDrillRequest('ops', backupId: $id), null, null, RemoteTargetException::class],
            'default gate'       => [$this->remoteDrill(restricted: true, gate: new DenyAllDrillApprovalGate()), new RemoteDrillRequest('ops', backupId: $id), null, 'tk-zq9', RemoteDrillDeniedException::class],
        ];
        foreach ($cases as $name => [$drill, $request, $password, $token, $expected]) {
            $this->dispatcher->events = [];
            try {
                $drill->drill($request, $password, $token);
                self::fail('Expected ' . $expected . ' for ' . $name);
            } catch (InvalidArgumentException|RemoteDrillDeniedException|RemoteTargetException $e) {
                self::assertSame($expected, $e::class, $name);
                self::assertStringNotContainsString('tk-zq9', $e->getMessage(), $name);
            }
            self::assertSame([RemoteDrillRequestedEvent::class, RemoteDrillFailedEvent::class], $this->eventClasses(), $name);
            /** @var RemoteDrillFailedEvent $failed */
            $failed = $this->eventAt(1);
            self::assertSame($expected, $failed->getExceptionClass(), $name);
            self::assertNotSame('', $failed->getError());
        }
        self::assertSame([], glob($this->root . '/imported-*') ?: [], 'nothing was imported');
        // ZGF-L4: the schema is created before the token is spent, and dropped again.
        self::assertSame("CREATE DATABASE `nowo_backup_drill`\nDROP DATABASE IF EXISTS `nowo_backup_drill`\n", (string) @file_get_contents($this->root . '/statements'));
        self::assertSame([], glob($this->root . '/work/*') ?: []);
    }

    public function testOneDrillPerRun(): void
    {
        $artifact = $this->publishBackup();
        $request  = new RemoteDrillRequest('ops', backupId: $artifact->getId());
        $hash     = substr(hash('sha256', $request->subject()), 0, 32);
        $held     = (new BackupOperationLock($this->root . '/locks', key: BackupOperationLock::DEFAULT_KEY . '.drill.' . $hash, fileName: '.drill-' . $hash . '.lock'))->acquire();
        try {
            $this->remoteDrill(restricted: true)->drill($request);
            self::fail('Expected BackupAlreadyRunningException');
        } catch (BackupAlreadyRunningException $e) {
            self::assertSame(60, $e->getRetryAfterSeconds());
        } finally {
            $held->release();
        }

        // Another run is not blocked by it, and the lock is free again afterwards.
        $this->stats('drill_after', ['user' => [3, '111']]);
        self::assertTrue($this->remoteDrill(restricted: true)->drill(new RemoteDrillRequest('ops', backupId: $artifact->getId(), schema: 'drill_after'))->report->passed);
    }

    /**
     * ZGF-L4: a schema in use (or left by a killed drill) fails before the token is spent and the escrow read.
     */
    public function testSchemaClashFailsBeforeTheTokenIsSpent(): void
    {
        $artifact = $this->publishBackup();
        $gate     = new FixedGate(null);
        $escrow   = new RecordingEscrow(bin2hex(random_bytes(12)));
        file_put_contents($this->root . '/fail-create', '1');
        try {
            $this->remoteDrill(restricted: true, gate: $gate, escrow: $escrow)->drill(new RemoteDrillRequest('ops', backupId: $artifact->getId()), approvalToken: 'tk-2');
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('DROP DATABASE `nowo_backup_drill`', $e->getMessage());
            self::assertStringContainsString('No approval token was spent', $e->getMessage());
        }
        self::assertSame([], $gate->tokens);
        self::assertSame([], $escrow->released);
        self::assertStringNotContainsString('DROP', (string) @file_get_contents($this->root . '/statements'), 'a schema it did not create is never dropped');
        self::assertSame([], glob($this->root . '/work/*') ?: []);

        // ZGJ-L2: no DROP advice for a schema outside the drill prefix, nor for another failure than 1007.
        foreach ([['other_schema', 'fail-create'], ['nowo_backup_drill', 'deny-create']] as [$schema, $marker]) {
            @unlink($this->root . '/fail-create');
            file_put_contents($this->root . '/' . $marker, '1');
            try {
                $this->remoteDrill(restricted: true, gate: $gate, escrow: $escrow)->drill(new RemoteDrillRequest('ops', backupId: $artifact->getId(), schema: $schema), approvalToken: 'tk-3');
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException $e) {
                self::assertStringNotContainsString('DROP', $e->getMessage(), $schema . ' / ' . $marker);
                self::assertStringContainsString('cannot be created on the drill account', $e->getMessage());
                self::assertStringContainsString('No approval token was spent', $e->getMessage());
            }
            @unlink($this->root . '/' . $marker);
        }
        self::assertSame([], $gate->tokens);
    }

    public function testEscrowNeedsAValidApprovalAndIsWiped(): void
    {
        $phrase   = ArchivePassword::fromString(bin2hex(random_bytes(12)));
        $artifact = $this->publishBackup((new BackupOptions(includeFiles: false, format: ArchiveFormat::Zip, recordTableStats: true))->withPassword($phrase, 'k-1'));
        $request  = new RemoteDrillRequest('ops', backupId: $artifact->getId(), schema: 'drill_esc');
        $clock    = new MockClock('2026-12-01 10:00:00');
        $now      = $clock->now();
        $escrow   = new RecordingEscrow($phrase->reveal());

        $approval = static fn (string $subject = '|backup:', string $operator = 'ops', string $issued = '-1 minute', string $expires = '+5 minutes'): DrillApproval => new DrillApproval(
            $subject === '|backup:' ? $request->subject() : $subject,
            $operator,
            'owner@example.test',
            $now->modify($issued),
            $now->modify($expires),
        );

        // Without a password the encrypted archive is refused; the default escrow refuses too.
        try {
            $this->remoteDrill(restricted: true)->drill($request);
            self::fail('Expected WrongPasswordException');
        } catch (WrongPasswordException) {
        }
        try {
            $this->remoteDrill(restricted: true, gate: new FixedGate($approval()))->drill($request, approvalToken: 'tok');
            self::fail('Expected RemoteDrillDeniedException');
        } catch (RemoteDrillDeniedException $e) {
            self::assertStringContainsString('escrow', $e->getMessage());
        }

        foreach ([
            'other subject'  => $approval('t9|run:x'),
            'other operator' => $approval(operator: 'mallory'),
            'expired'        => $approval(expires: '-1 second'),
            'future'         => $approval(issued: '+10 minutes', expires: '+12 minutes'),
            'too long'       => $approval(expires: '+2 hours'),
        ] as $name => $bad) {
            try {
                $this->remoteDrill(restricted: true, gate: new FixedGate($bad), escrow: $escrow, clock: $clock)->drill($request, approvalToken: 'tok');
                self::fail('Expected RemoteDrillDeniedException: ' . $name);
            } catch (RemoteDrillDeniedException) {
                $this->addToAssertionCount(1);
            }
        }
        self::assertSame([], $escrow->released, 'the escrow is never read without a valid approval');

        $this->dispatcher->events = [];
        $this->stats('drill_esc', ['user' => [3, '111']]);
        $gate   = new FixedGate($approval());
        $result = $this->remoteDrill(restricted: true, gate: $gate, escrow: $escrow, clock: $clock)->drill($request, approvalToken: 'tok');
        self::assertTrue($result->report->passed);
        self::assertTrue($result->escrowUsed);
        self::assertSame(['tok'], $gate->tokens);
        self::assertSame([RemoteDrillRequestedEvent::class, RemoteDrillApprovedEvent::class, RemoteDrillStartedEvent::class, RemoteDrillFinishedEvent::class], $this->eventClasses());
        /** @var RemoteDrillApprovedEvent $approved */
        $approved = $this->eventAt(1);
        self::assertSame('owner@example.test', $approved->getApprovedBy());
        self::assertEquals($now->modify('+5 minutes'), $approved->getExpiresAt());
        $startedEvent = $this->eventAt(2);
        self::assertTrue($startedEvent instanceof RemoteDrillStartedEvent && $startedEvent->isEscrowUsed());
        self::assertCount(1, $escrow->released);
        try {
            $escrow->released[0]->reveal();
            self::fail('The escrowed password must be wiped');
        } catch (LogicException) {
            $this->addToAssertionCount(1);
        }

        // The caller's own password works too (and is left to the caller).
        $this->stats('drill_pw', ['user' => [3, '111']]);
        self::assertTrue($this->remoteDrill(restricted: true)->drill(new RemoteDrillRequest('ops', backupId: $artifact->getId(), schema: 'drill_pw'), $phrase)->report->passed);
        self::assertSame($escrow->value(), $phrase->reveal());

        foreach ($this->dispatcher->events as $event) {
            self::assertInstanceOf(AbstractRemoteDrillEvent::class, $event);
        }
    }

    /**
     * Owner decision 2026-12-01: never the live account, signed or not. ZGF-M1: `signature_verified` only after a
     * successful verify, the signature read where the check reads it.
     */
    public function testLiveAccountIsNeverUsedAndSignaturesAreReportedOnlyWhenVerified(): void
    {
        $keys     = BackupSigner::generateKeyPair();
        $signer   = new BackupSigner($keys['secret_key']);
        $artifact = $this->publishBackup(signer: $signer);

        try {
            $this->remoteDrill(restricted: false, signer: $signer)->drill(new RemoteDrillRequest('ops', backupId: $artifact->getId(), schema: 'drill_sig'));
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException $e) {
            self::assertSame(RemoteRestoreDrill::ACCOUNT_REQUIRED, $e->getMessage());
        }

        $this->stats('drill_sig', ['user' => [3, '111']]);
        $result = $this->remoteDrill(restricted: true, signer: $signer)->drill(new RemoteDrillRequest('ops', backupId: $artifact->getId(), schema: 'drill_sig'));
        self::assertTrue($result->report->passed);
        self::assertTrue($result->signatureVerified);
        self::assertTrue($result->toArray()['signature_verified']);

        // A verifying key but an unsigned archive: drilled, not verified; refused when signatures are required.
        $unsigned = $this->publishBackup();
        $verifier = new BackupSigner(publicKeys: ['default' => $keys['public_key']], required: false);
        $this->stats('drill_us', ['user' => [3, '111']]);
        self::assertFalse($this->remoteDrill(restricted: true, signer: $verifier)->drill(new RemoteDrillRequest('ops', backupId: $unsigned->getId(), schema: 'drill_us'))->signatureVerified);
        try {
            $this->remoteDrill(restricted: true, signer: new BackupSigner(publicKeys: ['default' => $keys['public_key']]))->drill(new RemoteDrillRequest('ops', backupId: $unsigned->getId(), schema: 'drill_us'));
            self::fail('Expected CorruptArchiveException');
        } catch (CorruptArchiveException $e) {
            self::assertSame(CorruptArchiveException::SIGNATURE, $e->getCode());
        }
        self::assertSame([], glob($this->root . '/work/*') ?: []);

        // ZGF-M1: a crafted sidecar with an empty `meta` and a top-level signature is not "signed".
        $path = $unsigned->getAbsolutePath();
        foreach ([['meta' => [], 'signature' => 'x'], ['signature' => 'x', 'sha256' => $unsigned->getArchiveSha256()]] as $i => $crafted) {
            $work = $this->root . '/crafted-' . $i;
            (new Filesystem())->mkdir($work);
            try {
                $unpacked = $this->archiver($verifier)->unpackForDrill($path, $unsigned->getArchiveSha256(), $crafted, null, $work);
                self::assertFalse($unpacked['signed'], 'crafted sidecar #' . $i);
            } catch (CorruptArchiveException $e) {
                self::assertSame(CorruptArchiveException::SIGNATURE, $e->getCode(), 'crafted sidecar #' . $i);
            }
        }
        // The same sidecar through the drill: never reported as verified.
        $this->target->overwrite('backups/' . $unsigned->getId() . '.tar.gz.backup.json', (string) json_encode(['meta' => [], 'signature' => 'x'] + (array) json_decode((string) stream_get_contents($this->target->openRead('backups/' . $unsigned->getId() . '.tar.gz.backup.json')), true)));
        $this->stats('drill_cr', ['user' => [3, '111']]);
        self::assertFalse($this->remoteDrill(restricted: true, signer: $verifier)->drill(new RemoteDrillRequest('ops', backupId: $unsigned->getId(), schema: 'drill_cr'))->signatureVerified);
    }

    /**
     * 1.43 (ZJJ-13): backup.drill.skip_binlog runs a remote drill only on an archive whose signature verified.
     */
    public function testSkipBinlogNeedsAVerifiedSignature(): void
    {
        $keys     = BackupSigner::generateKeyPair();
        $signer   = new BackupSigner($keys['secret_key']);
        $signed   = $this->publishBackup(signer: $signer);
        $unsigned = $this->publishBackup();
        $verifier = new BackupSigner(publicKeys: ['default' => $keys['public_key']], required: false);

        $this->stats('drill_sb', ['user' => [3, '111']]);
        $result = $this->remoteDrill(restricted: true, signer: $signer, skipBinlog: true)->drill(new RemoteDrillRequest('ops', backupId: $signed->getId(), schema: 'drill_sb'));
        self::assertTrue($result->report->passed);
        self::assertTrue($result->signatureVerified);

        (new Filesystem())->remove([$this->root . '/statements', $this->root . '/imported-drill_sb.sql']);
        try {
            $this->remoteDrill(restricted: true, signer: $verifier, skipBinlog: true)->drill(new RemoteDrillRequest('ops', backupId: $unsigned->getId(), schema: 'drill_sb'));
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException $e) {
            self::assertSame(RemoteRestoreDrill::SKIP_BINLOG_UNSIGNED, $e->getMessage());
        }
        self::assertFileDoesNotExist($this->root . '/imported-drill_sb.sql', 'nothing imported');
        self::assertStringContainsString('DROP DATABASE', (string) file_get_contents($this->root . '/statements'));
        self::assertSame([], glob($this->root . '/work/*') ?: []);
    }

    /**
     * ZJJ-18: with skip_binlog and no verification key, refused before the token, the escrow and the schema.
     */
    public function testSkipBinlogWithoutAVerificationKeyFailsBeforeTheTokenIsSpent(): void
    {
        $artifact = $this->publishBackup();
        $gate     = new FixedGate(null);
        $escrow   = new RecordingEscrow(bin2hex(random_bytes(12)));
        foreach ([null, new BackupSigner()] as $withoutKey) {
            try {
                $this->remoteDrill(restricted: true, gate: $gate, escrow: $escrow, signer: $withoutKey, skipBinlog: true)->drill(new RemoteDrillRequest('ops', backupId: $artifact->getId(), schema: 'drill_sb'), approvalToken: 'tk-18');
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException $e) {
                self::assertSame(RemoteRestoreDrill::SKIP_BINLOG_UNSIGNED, $e->getMessage());
            }
        }
        self::assertSame([], $gate->tokens);
        self::assertSame([], $escrow->released);
        self::assertFileDoesNotExist($this->root . '/statements', 'no schema created');
        self::assertSame([], glob($this->root . '/work/*') ?: []);
    }

    public function testArchiveChecksBeforeDecryption(): void
    {
        $artifact = $this->publishBackup();
        $id       = $artifact->getId();
        $key      = 'backups/' . $id . '.tar.gz';
        $sidecar  = (string) stream_get_contents($this->target->openRead($key . '.backup.json'));
        $data     = json_decode($sidecar, true);
        $bytes    = (string) file_get_contents($artifact->getAbsolutePath());
        $size     = strlen($bytes);
        $object   = $this->target->head($key);
        self::assertInstanceOf(RemoteObject::class, $object);

        $withSidecar = fn (mixed $json): ScriptedRemoteTarget => new ScriptedRemoteTarget($this->target, open: static fn (string $k) => $k === $key . '.backup.json' ? self::memory(is_string($json) ? $json : (string) json_encode($json)) : self::memory($bytes));
        $cases       = [
            'missing archive'    => [new ScriptedRemoteTarget($this->target, head: static fn (): null => null), RemoteTargetException::class, 'does not exist'],
            'head error'         => [new ScriptedRemoteTarget($this->target, head: static fn (): never => throw new RuntimeException('head broke')), RemoteTargetException::class, 'Remote head failed'],
            'no sidecar'         => [new ScriptedRemoteTarget($this->target, open: static fn (string $k) => $k === $key ? self::memory($bytes) : throw new RemoteTargetException('No such object.')), RemoteTargetException::class, 'No such object'],
            'sidecar not json'   => [$withSidecar('{nope'), CorruptArchiveException::class, 'sidecar is unreadable'],
            'sidecar too large'  => [$withSidecar('"' . str_repeat('a', 70000) . '"'), CorruptArchiveException::class, 'sidecar is unreadable'],
            'sidecar no stream'  => [new ScriptedRemoteTarget($this->target, open: static fn (string $k) => $k === $key ? self::memory($bytes) : 'not a stream'), CorruptArchiveException::class, 'sidecar is unreadable'],
            'no checksum'        => [$withSidecar(['sha256' => null] + $data), CorruptArchiveException::class, 'no valid size and SHA-256'],
            'size differs'       => [$withSidecar(['size' => $size + 1] + $data), CorruptArchiveException::class, 'does not match its sidecar'],
            'metadata sha'       => [new ScriptedRemoteTarget($this->target, head: static fn (): RemoteObject => new RemoteObject($key, $size, $object->lastModified, ['nowo-sha256' => str_repeat('0', 64)] + $object->metadata)), CorruptArchiveException::class, 'does not match its sidecar'],
            'metadata id'        => [new ScriptedRemoteTarget($this->target, head: static fn (): RemoteObject => new RemoteObject($key, $size, $object->lastModified, ['nowo-backup-id' => 'other'] + $object->metadata)), CorruptArchiveException::class, 'does not match its sidecar'],
            'sidecar id'         => [$withSidecar(['id' => '20000101-000000-00000000'] + $data), CorruptArchiveException::class, 'does not match its sidecar'],
            'archive no stream'  => [new ScriptedRemoteTarget($this->target, open: fn (string $k) => $k === $key ? 'nope' : $this->target->openRead($k)), RemoteTargetException::class, 'no readable stream'],
            'archive read error' => [new ScriptedRemoteTarget($this->target, open: fn (string $k) => $k === $key ? throw new RuntimeException('x') : $this->target->openRead($k)), RemoteTargetException::class, 'Remote read failed'],
            'longer archive'     => [new ScriptedRemoteTarget($this->target, open: fn (string $k) => $k === $key ? self::memory($bytes . 'tail') : $this->target->openRead($k)), CorruptArchiveException::class, 'larger than its sidecar'],
            'shorter archive'    => [new ScriptedRemoteTarget($this->target, open: fn (string $k) => $k === $key ? self::memory(substr($bytes, 1)) : $this->target->openRead($k)), CorruptArchiveException::class, 'does not match the size and SHA-256'],
            'other bytes'        => [new ScriptedRemoteTarget($this->target, open: fn (string $k) => $k === $key ? self::memory(str_repeat('z', $size)) : $this->target->openRead($k)), CorruptArchiveException::class, 'does not match the size and SHA-256'],
            'read failure'       => [new ScriptedRemoteTarget($this->target, open: fn (string $k) => $k === $key ? FailingReadStream::open() : $this->target->openRead($k)), RemoteTargetException::class, 'failed or timed out'],
        ];
        $downloadPhase = ['archive no stream', 'archive read error', 'longer archive', 'shorter archive', 'other bytes', 'read failure'];
        foreach ($cases as $name => [$target, $class, $message]) {
            $gate   = new FixedGate(null);
            $escrow = new RecordingEscrow(bin2hex(random_bytes(12)));
            $drill  = $this->remoteDrill(restricted: true, resolver: new FixedResolver(new RemoteDrillSource($target, $key, 'backups/', backupId: $id)), gate: $gate, escrow: $escrow);
            try {
                $drill->drill(new RemoteDrillRequest('ops', backupId: $id), approvalToken: 'tk-1');
                self::fail('Expected ' . $class . ': ' . $name);
            } catch (CorruptArchiveException|RemoteTargetException $e) {
                self::assertSame($class, $e::class, $name);
                self::assertStringContainsString($message, $e->getMessage(), $name);
                // ZGF-L1: a host exception is never chained.
                self::assertNull($e->getPrevious(), $name);
            }
            // ZGF-I4: an archive refused by its sidecar never spends the token nor reads the escrow.
            $expectEscrow = in_array($name, $downloadPhase, true) ? 1 : 0;
            self::assertCount($expectEscrow, $gate->tokens, $name);
            self::assertCount($expectEscrow, $escrow->released, $name);
            self::assertSame([], glob($this->root . '/work/*') ?: [], $name . ': temporary files removed');
        }
        self::assertSame([], glob($this->root . '/imported-*') ?: []);
    }

    /**
     * 1.44.3: PHP gives no `timed_out` for some streams, for example a `php://temp` copy made by the storage client.
     */
    public function testBufferedCopiesAreReadWithoutWarnings(): void
    {
        $artifact = $this->publishBackup();
        $id       = $artifact->getId();
        $key      = 'backups/' . $id . '.tar.gz';
        $bytes    = (string) file_get_contents($artifact->getAbsolutePath());
        $openers  = [
            'temp' => static fn (string $data) => self::memory($data, 'php://temp'),
            'data' => static function (string $data) {
                $stream = fopen('data:application/octet-stream;base64,' . base64_encode($data), 'r');
                self::assertIsResource($stream);

                return $stream;
            },
        ];

        $warnings = [];
        // @phpstan-ignore frankenphp.worker.noSetErrorExceptionHandler (test process only, restored in the finally below)
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            // A warning silenced with @ does not count.
            if ((error_reporting() & $level) !== 0) {
                $warnings[] = $message;
            }

            return true;
        }, E_WARNING);
        try {
            foreach ($openers as $name => $open) {
                self::assertArrayNotHasKey('timed_out', stream_get_meta_data($open('x')), $name);
                $schema = 'drill_' . $name;
                $this->stats($schema, ['user' => [3, '111']]);
                $drill  = fn (string $data): RemoteRestoreDrillInterface => $this->remoteDrill(restricted: true, resolver: new FixedResolver(new RemoteDrillSource(new ScriptedRemoteTarget($this->target, open: fn (string $k) => $k === $key ? $open($data) : $open((string) stream_get_contents($this->target->openRead($k)))), $key, 'backups/', backupId: $id)));
                $result = $drill($bytes)->drill(new RemoteDrillRequest('ops', backupId: $id, schema: $schema));
                self::assertSame($key, $result->remoteKey);

                // A short copy is still refused.
                try {
                    $drill(substr($bytes, 0, -1))->drill(new RemoteDrillRequest('ops', backupId: $id, schema: $schema));
                    self::fail('Expected CorruptArchiveException: ' . $name);
                } catch (CorruptArchiveException $e) {
                    self::assertStringContainsString('does not match the size and SHA-256', $e->getMessage());
                }
            }
        } finally {
            restore_error_handler();
        }
        self::assertSame([], $warnings);
    }

    /**
     * 1.44.3: a target that downloads the whole archive in openRead() spends the same download_timeout.
     */
    public function testTheDeadlineCountsTheOpeningOfTheArchive(): void
    {
        $artifact = $this->publishBackup();
        $id       = $artifact->getId();
        $key      = 'backups/' . $id . '.tar.gz';
        $this->stats('drill_open', ['user' => [3, '111']]);
        $request = new RemoteDrillRequest('ops', backupId: $id, schema: 'drill_open');
        foreach ([60 => true, 61 => false] as $seconds => $accepted) {
            $clock  = new MockClock('2026-12-01 10:00:00');
            $target = new ScriptedRemoteTarget($this->target, open: function (string $k) use ($key, $clock, $seconds) {
                if ($k === $key) {
                    $clock->sleep($seconds);
                }

                return self::memory((string) stream_get_contents($this->target->openRead($k)), 'php://temp');
            });
            $drill = $this->remoteDrill(restricted: true, resolver: new FixedResolver(new RemoteDrillSource($target, $key, 'backups/', backupId: $id)), clock: $clock, downloadTimeout: 60);
            try {
                $drill->drill($request);
                self::assertTrue($accepted, 'a copy that arrived too late was accepted');
            } catch (RemoteTargetException $e) {
                self::assertFalse($accepted);
                self::assertStringContainsString('download_timeout', $e->getMessage());
            }
            self::assertSame([], glob($this->root . '/work/*') ?: []);
        }
    }

    /**
     * 1.44.3: a stream that brings nothing and never ends stops at the deadline, for the archive and for the sidecar.
     */
    public function testSilentStreamsStopAtTheDeadline(): void
    {
        $artifact = $this->publishBackup();
        $id       = $artifact->getId();
        $key      = 'backups/' . $id . '.tar.gz';
        foreach ([$key => 'abc', $key . '.backup.json' => '{"id":'] as $silent => $start) {
            $clock  = new MockClock('2026-12-01 10:00:00');
            $target = new ScriptedRemoteTarget($this->target, open: fn (string $k) => $k === $silent ? SilentReadStream::open($start) : $this->target->openRead($k));
            $drill  = $this->remoteDrill(restricted: true, resolver: new FixedResolver(new RemoteDrillSource($target, $key, 'backups/', backupId: $id)), clock: $clock, downloadTimeout: 60);
            try {
                $drill->drill(new RemoteDrillRequest('ops', backupId: $id));
                self::fail('Expected RemoteTargetException: ' . $silent);
            } catch (RemoteTargetException $e) {
                self::assertStringContainsString('download_timeout', $e->getMessage());
            }
            self::assertSame(61, $clock->now()->getTimestamp() - (new DateTimeImmutable('2026-12-01 10:00:00'))->getTimestamp());
        }
    }

    /**
     * 1.44.3: a healthy stream with empty reads in between passes; a read timeout of PHP itself still stops the drill.
     */
    public function testSlowStreamsPassAndASocketTimeoutStops(): void
    {
        $artifact = $this->publishBackup();
        $id       = $artifact->getId();
        $key      = 'backups/' . $id . '.tar.gz';
        $bytes    = (string) file_get_contents($artifact->getAbsolutePath());
        $source   = fn (Closure $open): FixedResolver => new FixedResolver(new RemoteDrillSource(new ScriptedRemoteTarget($this->target, open: fn (string $k) => $k === $key ? $open() : $this->target->openRead($k)), $key, 'backups/', backupId: $id));
        $this->stats('drill_slow', ['user' => [3, '111']]);
        $request = new RemoteDrillRequest('ops', backupId: $id, schema: 'drill_slow');

        $pieces = [substr($bytes, 0, 10), ...array_fill(0, 500, ''), substr($bytes, 10)];
        $result = $this->remoteDrill(restricted: true, resolver: $source(static fn () => SilentReadStream::open($pieces, ends: true)), clock: new MockClock('2026-12-01 10:00:00'), downloadTimeout: 60)->drill($request);
        self::assertSame($key, $result->remoteKey);

        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertIsArray($pair);
        try {
            // One second (the smallest download_timeout): a timeout of 0 makes PHP read without waiting, so no read times out.
            $this->remoteDrill(restricted: true, resolver: $source(static fn () => $pair[0]), clock: new MockClock('2026-12-01 10:00:00'), downloadTimeout: 1)->drill($request);
            self::fail('Expected RemoteTargetException');
        } catch (RemoteTargetException $e) {
            self::assertStringContainsString('failed or timed out', $e->getMessage());
        }
    }

    public function testLimitsDiskSpaceAndDeadline(): void
    {
        $artifact = $this->publishBackup();
        $request  = new RemoteDrillRequest('ops', backupId: $artifact->getId());
        $size     = $artifact->getSizeBytes();

        try {
            $this->remoteDrill(restricted: true, maxBytes: $size - 1)->drill($request);
            self::fail('Expected RemoteTargetException');
        } catch (RemoteTargetException $e) {
            self::assertStringContainsString('max_archive_bytes', $e->getMessage());
        }

        $seenDir  = '';
        $seenMode = 0;
        try {
            $this->remoteDrill(restricted: true, freeSpace: static function (string $dir) use (&$seenDir, &$seenMode, $size): float {
                $seenDir  = $dir;
                $seenMode = fileperms($dir) & 0o777;

                return (float) ($size * RemoteRestoreDrill::DISK_FACTOR - 1);
            })->drill($request);
            self::fail('Expected InsufficientDiskException');
        } catch (InsufficientDiskException) {
            self::assertStringStartsWith($this->root . '/work/nowo-site-backup-drill-remote-', $seenDir);
            self::assertSame(0o700, $seenMode);
            self::assertDirectoryDoesNotExist($seenDir);
        }

        // ZGF-L2: an unknown free space fails; the decompressed size is checked again before extraction.
        foreach ([false, 'budget'] as $mode) {
            $calls = [];
            try {
                $this->remoteDrill(restricted: true, freeSpace: static function (string $dir) use (&$calls, $mode): float|false {
                    $calls[] = $dir;
                    if ($mode === false) {
                        return false;
                    }

                    return count($calls) === 1 ? 1e15 : 1.0;
                })->drill($request);
                self::fail('Expected InsufficientDiskException');
            } catch (InsufficientDiskException $e) {
                self::assertCount($mode === false ? 1 : 2, $calls);
                self::assertStringContainsString('drill work directory', $e->getMessage());
            }
        }
        self::assertSame([], glob($this->root . '/work/*') ?: []);

        // The download file is created exclusively (a pre-planted path is refused).
        try {
            $this->remoteDrill(restricted: true, freeSpace: static function (string $dir): float {
                file_put_contents($dir . '/archive', 'planted');

                return 1e15;
            })->drill($request);
            self::fail('Expected RuntimeException');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('download file', $e->getMessage());
        }

        $ticking = new TickingClock(new DateTimeImmutable('2026-12-01 10:00:00'), 7200);
        try {
            $this->remoteDrill(restricted: true, clock: $ticking)->drill($request);
            self::fail('Expected RemoteTargetException');
        } catch (RemoteTargetException $e) {
            self::assertStringContainsString('download_timeout', $e->getMessage());
        }

        // The downloaded file is owner-only while it exists.
        $modes = [];
        $this->stats('drill_mode', ['user' => [3, '111']]);
        $this->remoteDrill(restricted: true)->drill(new RemoteDrillRequest('ops', backupId: $artifact->getId(), schema: 'drill_mode'), tick: function () use (&$modes): void {
            foreach (glob($this->root . '/work/*/archive') ?: [] as $file) {
                $modes[] = fileperms($file) & 0o777;
            }
        });
        self::assertContains(0o600, $modes);
        self::assertSame([], glob($this->root . '/work/*') ?: []);
    }

    /**
     * ZGF-I1 / L3: the host tick runs on every heartbeat (download, extraction, import), the lock is refreshed at most
     * every 30 s.
     */
    public function testHeartbeatThrottlesLockRefreshes(): void
    {
        $artifact = $this->publishBackup();
        $store    = new TtlRecordingStore();
        $ticks    = 0;
        $this->stats('drill_hb', ['user' => [3, '111']]);
        $result = $this->remoteDrill(restricted: true, lockFactory: new LockFactory($store))->drill(new RemoteDrillRequest('ops', backupId: $artifact->getId(), schema: 'drill_hb'), tick: static function () use (&$ticks): void {
            ++$ticks;
        });
        self::assertTrue($result->report->passed);
        self::assertGreaterThan(2, $ticks);
        self::assertCount(2, $store->ttls, 'one TTL at acquire, one refresh on the first heartbeat');
    }

    public function testNoTableStatsOrNoDump(): void
    {
        $artifact = $this->publishBackup(new BackupOptions(includeFiles: false));
        try {
            $this->remoteDrill(restricted: true)->drill(new RemoteDrillRequest('ops', backupId: $artifact->getId()));
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('no table statistics', $e->getMessage());
        }

        $drill = new RestoreDrill($this->archiver(), $this->importer(), $this->collector());
        try {
            $drill->drillDump($this->root . '/missing.sql', [], 'drill_nd');
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('no database dump', $e->getMessage());
        }
        try {
            $drill->importAndCompare($this->root . '/missing.sql', [], 'drill_nd');
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('no database dump', $e->getMessage());
        }

        // sql.gz: the decompressed size is measured and checked against the free space before gunzip (ZGF-L2).
        $sqlGz = $this->publishBackup(new BackupOptions(includeFiles: false, format: ArchiveFormat::SqlGz, recordTableStats: true));
        $calls = [];
        try {
            $this->remoteDrill(restricted: true, freeSpace: static function (string $dir) use (&$calls): float {
                $calls[] = $dir;

                return 1e15;
            })->drill(new RemoteDrillRequest('ops', backupId: $sqlGz->getId(), schema: 'drill_gz'));
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('no table statistics', $e->getMessage());
        }
        self::assertCount(2, $calls);

        file_put_contents($this->root . '/d.sql', "-- empty\n");
        self::assertTrue($drill->drillDump($this->root . '/d.sql', [], 'drill_nd')->passed);
    }

    public function testCommand(): void
    {
        $artifact = $this->publishBackup();
        $id       = $artifact->getId();
        $archiver = $this->archiver();
        $manager  = new SiteBackupManager($archiver, new RestoreOrchestrator($this->root . '/project', $archiver, new MemoryRestoreProgressStorage(), []), new MemoryHistoryStorage());
        $local    = new RestoreDrill($archiver, $this->importer(), $this->collector());
        $gate     = new FixedGate(null);
        $tester   = new CommandTester(new RestoreDrillCommand($manager, $local, $this->remoteDrill(restricted: true, gate: $gate)));

        $this->stats('drill_cli', ['user' => [3, '111']]);
        self::assertSame(Command::SUCCESS, $tester->execute(['id' => $id, '--remote' => true, '--schema' => 'drill_cli', '--json' => true]));
        $json = (array) json_decode($tester->getDisplay(), true);
        self::assertSame(['passed', 'tables_checked', 'mismatches', 'duration_seconds', 'tolerated', 'written_during_backup', 'stats_in_snapshot', 'drill_id', 'remote_key', 'signature_verified', 'escrow_used'], array_keys($json));
        self::assertSame('backups/' . $id . '.tar.gz', $json['remote_key']);
        self::assertFalse($json['signature_verified']);
        self::assertFalse($json['escrow_used']);
        self::assertSame(Command::SUCCESS, $tester->execute(['id' => $id, '--remote' => true, '--schema' => 'drill_cli']));
        self::assertStringContainsString('Drill passed', $tester->getDisplay());
        $this->stats('drill_cli2', ['user' => [9, '1']]);
        self::assertSame(Command::FAILURE, $tester->execute(['id' => $id, '--remote' => true, '--schema' => 'drill_cli2']));

        // --escrow reads the token from stdin; the default escrow refuses (exit 2), the token is never printed.
        $tester->setInputs(['one-time-approval-x1']);
        self::assertSame(2, $tester->execute(['id' => $id, '--remote' => true, '--escrow' => true, '--operator' => 'ops']));
        self::assertSame(['one-time-approval-x1'], $gate->tokens);
        self::assertStringNotContainsString('one-time-approval-x1', $tester->getDisplay());
        $tester->setInputs(['']);
        self::assertSame(2, $tester->execute(['id' => $id, '--remote' => true, '--escrow' => true]));
        self::assertStringContainsString('approval token on the first line', $tester->getDisplay());

        // --password-stdin: a plaintext archive with a password is a downgrade (refused).
        $tester->setInputs([bin2hex(random_bytes(12))]);
        self::assertSame(2, $tester->execute(['id' => $id, '--remote' => true, '--password-stdin' => true]));

        // --run goes through the resolver (the default one refuses runs) with --tenant.
        self::assertSame(2, $tester->execute(['id' => 'run-1', '--run' => true, '--tenant' => 't1']));
        self::assertStringContainsString('Plan runs are host data', $tester->getDisplay());

        foreach ([
            ['--remote' => true, '--run' => true],
            ['--remote' => true, '--password-env' => 'SOME_VAR'],
            ['--remote' => true, '--escrow' => true, '--password-stdin' => true],
            ['--remote' => true, '--row-tolerance' => '-1'],
            ['--remote' => true, '--operator' => 'two words'],
        ] as $options) {
            self::assertSame(2, $tester->execute(['id' => $id] + $options));
        }

        $without = new CommandTester(new RestoreDrillCommand($manager, $local));
        self::assertSame(2, $without->execute(['id' => $id, '--remote' => true]));
        self::assertStringContainsString('not available', $without->getDisplay());
    }

    private function eventAt(int $index): ?object
    {
        return $this->dispatcher->events[$index] ?? null;
    }

    private function assertRemoteError(Closure $call, string $message): void
    {
        try {
            $call();
            self::fail('Expected RemoteTargetException');
        } catch (RemoteTargetException $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }
    }

    /**
     * @return list<class-string>
     */
    private function eventClasses(): array
    {
        return array_map(static fn (object $e): string => $e::class, $this->dispatcher->events);
    }

    private function publishBackup(?BackupOptions $options = null, ?BackupSigner $signer = null): BackupArtifact
    {
        $this->stats('beacon', ['user' => [3, '111']]);
        $archiver = new BackupArchiver($this->root . '/project', $this->root . '/storage', ['config'], [], 'echo "-- args: dump"', 60, workDir: $this->root . '/work', signer: $signer, statsCollector: $this->collector());
        $artifact = $archiver->create($options ?? new BackupOptions(includeFiles: false, recordTableStats: true));
        (new RemoteBackupPublisher(signer: $signer))->publish($artifact, $this->target, 'backups/', 'backups/' . $artifact->getId() . '.' . $artifact->getFormat()->value);

        return $artifact;
    }

    private function remoteDrill(
        bool $restricted,
        ?RemoteDrillSourceResolverInterface $resolver = null,
        ?DrillApprovalGateInterface $gate = null,
        ?ArchivePasswordEscrowInterface $escrow = null,
        ClockInterface $clock = new MockClock('2026-12-01 10:00:00'),
        ?BackupSigner $signer = null,
        int $maxBytes = RemoteRestoreDrill::DEFAULT_MAX_ARCHIVE_BYTES,
        ?Closure $freeSpace = null,
        ?LockFactory $lockFactory = null,
        bool $skipBinlog = false,
        int $downloadTimeout = RemoteRestoreDrill::DEFAULT_DOWNLOAD_TIMEOUT,
    ): RemoteRestoreDrillInterface {
        return new RemoteRestoreDrill(
            new RestoreDrill($this->archiver($signer), $this->importer($skipBinlog), $this->collector(), $this->root . '/work', restrictedAccount: $restricted),
            $this->archiver($signer),
            $resolver ?? new ConfiguredRemoteDrillSourceResolver($this->target, 'backups/'),
            $gate ?? new FixedGate(null),
            $escrow ?? new NoArchivePasswordEscrow(),
            $this->root . '/locks',
            $lockFactory,
            workDir: $this->root . '/work',
            maxArchiveBytes: $maxBytes,
            downloadTimeoutSeconds: $downloadTimeout,
            eventDispatcher: $this->dispatcher,
            clock: $clock,
            freeSpace: $freeSpace,
        );
    }

    private function archiver(?BackupSigner $signer = null): BackupArchiver
    {
        return new BackupArchiver($this->root . '/project', $this->root . '/drill-storage', ['config'], [], null, 60, workDir: $this->root . '/work', signer: $signer);
    }

    private function collector(): TableStatsCollector
    {
        return new TableStatsCollector(self::URL, $this->client());
    }

    private function importer(bool $skipBinlog = false): DumpImporter
    {
        return new DumpImporter(self::URL, $this->client(), drillSkipBinlog: $skipBinlog);
    }

    /**
     * @return resource
     */
    public static function memory(string $data, string $url = 'php://memory')
    {
        $stream = fopen($url, 'r+');
        self::assertIsResource($stream);
        fwrite($stream, $data);
        rewind($stream);

        return $stream;
    }

    /**
     * @param array<string, array{0: int, 1: string}> $tables
     */
    private function stats(string $schema, array $tables): void
    {
        $names = $counts = $checksums = '';
        foreach ($tables as $table => [$rows, $checksum]) {
            $names .= $table . "\n";
            $counts .= $table . "\t" . $rows . "\n";
            $checksums .= $schema . '.' . $table . "\t" . $checksum . "\n";
        }
        file_put_contents($this->root . '/stats/' . $schema . '.names', $names);
        file_put_contents($this->root . '/stats/' . $schema . '.counts', $counts);
        file_put_contents($this->root . '/stats/' . $schema . '.checksums', $checksums);
    }

    private function client(): string
    {
        $root = $this->root;

        return EngineFixtures::client($this->bin, 'fake-mysql', <<<SH
            db=""; sql=""
            for a in "\$@"; do case "\$a" in --execute=*) sql="\${a#--execute=}";; esac; db="\$a"; done
            case "\$sql" in
              "CREATE DATABASE"*) if [ -f "{$root}/fail-create" ]; then echo "ERROR 1007 (HY000) at line 1: database exists" >&2; exit 1; fi; if [ -f "{$root}/deny-create" ]; then echo "ERROR 1044 (42000) at line 1: access denied" >&2; exit 1; fi; echo "\$sql" >> "{$root}/statements";;
              "DROP DATABASE"*) echo "\$sql" >> "{$root}/statements";;
              *version_comment*) echo "8.4.13 MySQL Community Server - GPL 0";;
              *information_schema*) cat "{$root}/stats/\$db.names" 2>/dev/null;;
              *"UNION ALL"*|"SELECT '"*) sort "{$root}/stats/\$db.counts" 2>/dev/null;;
              "CHECKSUM TABLE"*) cat "{$root}/stats/\$db.checksums" 2>/dev/null;;
              "") if [ -f "{$root}/fail-import" ]; then cat >/dev/null; echo "ERROR 1064 (42000) at line 1: x" >&2; exit 1; fi; cat > "{$root}/imported-\$db.sql";;
            esac
            exit 0
            SH);
    }
}

/**
 * A host resolver stand-in that always returns the same source.
 */
final class FixedResolver implements RemoteDrillSourceResolverInterface
{
    public function __construct(private readonly RemoteDrillSource $source)
    {
    }

    public function resolve(RemoteDrillRequest $request): RemoteDrillSource
    {
        return $this->source;
    }
}

/**
 * A host approval gate stand-in: records the tokens it consumed, returns a fixed approval or refuses.
 */
final class FixedGate implements DrillApprovalGateInterface
{
    /** @var list<string> */
    public array $tokens = [];

    public function __construct(private readonly ?DrillApproval $approval)
    {
    }

    public function consume(string $token, RemoteDrillRequest $request): DrillApproval
    {
        $this->tokens[] = $token;

        return $this->approval ?? new DrillApproval($request->subject(), $request->operator, 'owner', new DateTimeImmutable('2026-12-01 09:59:00'), new DateTimeImmutable('2026-12-01 10:05:00'));
    }
}

/**
 * Wraps a target and replaces some calls.
 */
final class ScriptedRemoteTarget implements BackupRemoteTargetInterface
{
    public function __construct(
        private readonly BackupRemoteTargetInterface $inner,
        private readonly ?Closure $head = null,
        private readonly ?Closure $open = null,
        private readonly ?Closure $list = null,
    ) {
    }

    public function upload($stream, string $key, int $sizeBytes, array $metadata): RemoteObject
    {
        return $this->inner->upload($stream, $key, $sizeBytes, $metadata);
    }

    public function head(string $key): ?RemoteObject
    {
        return $this->head instanceof Closure ? ($this->head)($key) : $this->inner->head($key);
    }

    public function list(string $prefix): iterable
    {
        return $this->list instanceof Closure ? ($this->list)($prefix) : $this->inner->list($prefix);
    }

    public function delete(string $key): void
    {
        $this->inner->delete($key);
    }

    public function openRead(string $key)
    {
        return $this->open instanceof Closure ? ($this->open)($key) : $this->inner->openRead($key);
    }
}

/**
 * A clock that moves forward by a fixed step on every read.
 */
final class TickingClock implements ClockInterface
{
    public function __construct(private DateTimeImmutable $now, private readonly int $stepSeconds)
    {
    }

    public function now(): DateTimeImmutable
    {
        $now       = $this->now;
        $this->now = $now->modify('+' . $this->stepSeconds . ' seconds');

        return $now;
    }
}

/**
 * A stream whose reads fail (fread() returns false), like a dropped connection.
 */
final class FailingReadStream
{
    /** @var resource|null */
    public $context;

    /**
     * @return resource
     */
    public static function open()
    {
        if (!in_array('sbbfail', stream_get_wrappers(), true)) {
            stream_wrapper_register('sbbfail', self::class);
        }
        $stream = fopen('sbbfail://x', 'r');
        TestCase::assertIsResource($stream);

        return $stream;
    }

    public function stream_open(): bool
    {
        return true;
    }

    public function stream_read(): false
    {
        return false;
    }

    public function stream_eof(): bool
    {
        return false;
    }

    /**
     * @return array<int|string, int>
     */
    public function stream_stat(): array
    {
        return [];
    }

    public function stream_set_option(): bool
    {
        return false;
    }
}

/**
 * Collects the dispatched events.
 */
final class CollectingDispatcher implements EventDispatcherInterface
{
    /** @var list<object> */
    public array $events = [];

    public function dispatch(object $event): object
    {
        $this->events[] = $event;

        return $event;
    }
}

/**
 * A host key escrow stand-in: hands out a fresh password object per release and keeps them (to check the wipe).
 */
final class RecordingEscrow implements ArchivePasswordEscrowInterface
{
    /** @var list<ArchivePassword> */
    public array $released = [];

    public function __construct(#[SensitiveParameter] private readonly string $value)
    {
    }

    public function value(): string
    {
        return $this->value;
    }

    public function release(RemoteDrillSource $source, DrillApproval $approval): ArchivePassword
    {
        return $this->released[] = ArchivePassword::fromString($this->value);
    }
}

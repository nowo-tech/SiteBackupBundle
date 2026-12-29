<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Tests\Unit\Retention;

use Closure;
use DateTimeImmutable;
use Nowo\SiteBackupBundle\Backup\BackupArchiver;
use Nowo\SiteBackupBundle\Contract\RetentionSuspensionInterface;
use Nowo\SiteBackupBundle\Exception\BackupAlreadyRunningException;
use Nowo\SiteBackupBundle\Exception\BackupDeletionRefusedException;
use Nowo\SiteBackupBundle\Exception\SiteBackupException;
use Nowo\SiteBackupBundle\Incremental\IncrementalOptions;
use Nowo\SiteBackupBundle\Lock\BackupOperationLock;
use Nowo\SiteBackupBundle\Model\BackupArtifact;
use Nowo\SiteBackupBundle\Model\BackupOptions;
use Nowo\SiteBackupBundle\Remote\BackupRemoteTargetInterface;
use Nowo\SiteBackupBundle\Remote\InMemoryRemoteTarget;
use Nowo\SiteBackupBundle\Remote\RemoteBackupPublisher;
use Nowo\SiteBackupBundle\Remote\RemoteObject;
use Nowo\SiteBackupBundle\Restore\RestoreOrchestrator;
use Nowo\SiteBackupBundle\Retention\NeverSuspendedRetention;
use Nowo\SiteBackupBundle\Retention\RetentionPolicy;
use Nowo\SiteBackupBundle\Retention\RetentionSuspension;
use Nowo\SiteBackupBundle\Service\SiteBackupManager;
use Nowo\SiteBackupBundle\Tests\Unit\Engine\EngineFixtures;
use Nowo\SiteBackupBundle\Tests\Unit\Engine\MemoryHistoryStorage;
use Nowo\SiteBackupBundle\Tests\Unit\Engine\MemoryRestoreProgressStorage;
use Nowo\SiteBackupBundle\Tests\Unit\RecordingLogger;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;

use function array_filter;
use function array_map;
use function array_values;
use function class_implements;
use function count;
use function file_put_contents;
use function sort;

/**
 * 1.44+ (LH-PURGE-HOOKS): the retention is suspended while the host says so — no backup is
 * pruned (local retention, remote prune) and a manual delete is refused; a throwing hook suspends; the answer is
 * asked under the operation lock (local) or before each archive (remote), and never kept.
 */
final class RetentionSuspensionTest extends TestCase
{
    private string $root;

    private MockClock $clock;

    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->root   = EngineFixtures::tempDir('sbb-hold-');
        $this->clock  = new MockClock(new DateTimeImmutable('-10 days'));
        $this->logger = new RecordingLogger();
        (new Filesystem())->mkdir($this->root . '/project/config');
        file_put_contents($this->root . '/project/config/app.yaml', 'a: b');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    public function testTheHelperFailsClosedAndTheDefaultNeverSuspends(): void
    {
        self::assertFalse(RetentionSuspension::isSuspended(null, $this->logger, 'retention'));
        self::assertFalse(RetentionSuspension::isSuspended(new NeverSuspendedRetention(), $this->logger, 'retention'));
        self::assertTrue(RetentionSuspension::isSuspended($this->hook(static fn (): bool => true), null, 'retention'));
        self::assertTrue(RetentionSuspension::isSuspended($this->hook(static fn (): never => throw new RuntimeException('hold store down: tenant 42')), $this->logger, 'prune'));

        self::assertSame(['warning SiteBackup: retention suspension check failed; the run deletes nothing.'], $this->logger->lines());
        self::assertSame(['bundle' => 'site_backup', 'action' => 'prune', 'exception' => RuntimeException::class], $this->logger->records[0]['context'], 'ids only: never the hook\'s message');
    }

    public function testASuspendedRetentionPrunesNothingAndLogsOneLine(): void
    {
        $state   = $this->state('hold');
        $manager = $this->manager($this->hook(static fn (): bool => $state->ask()));
        $first   = $this->backup($manager);
        self::assertSame(0, $state->asks, 'nothing to prune (the newest is always kept): the hook is not asked');

        $second = $this->backup($manager);
        $third  = $this->backup($manager);
        self::assertSame(2, $state->asks, 'asked once per run');
        self::assertSame([$first, $second, $third], $this->ids($manager));
        $suspended = $this->records('SiteBackup: retention suspended.');
        self::assertCount(2, $suspended, 'one line per run');
        self::assertSame(2, $suspended[1]['context']['kept']);
        self::assertSame($third, $suspended[1]['context']['backup_id']);
    }

    public function testAThrowingHookSuspendsAndALiftReleasesOnTheNextRun(): void
    {
        $state   = $this->state('throw');
        $manager = $this->manager($this->hook(static fn (): bool => $state->ask()));
        $this->backup($manager);
        $this->backup($manager);
        self::assertCount(2, $this->ids($manager), 'the throwing hook kept the old backup');
        self::assertCount(1, $this->records('SiteBackup: retention suspension check failed; the run deletes nothing.'));

        $state->answer = 'hold';
        $this->backup($manager);
        self::assertCount(3, $this->ids($manager));

        // Lifted: the next run asks again (nothing was cached) and prunes as before.
        $state->answer = 'lifted';
        $last          = $this->backup($manager);
        self::assertSame([$last], $this->ids($manager));
    }

    public function testWithoutAHoldTheRetentionIsUnchanged(): void
    {
        foreach ([null, new NeverSuspendedRetention()] as $hook) {
            $manager = $this->manager($hook, 'storage-' . count($this->logger->records));
            $this->backup($manager);
            $last = $this->backup($manager);
            self::assertSame([$last], $this->ids($manager));
            $manager->deleteBackup($last, 'ops');
            self::assertSame([], $this->ids($manager));
        }
        self::assertSame([], $this->records('SiteBackup: retention suspended.'));
    }

    public function testAManualDeleteIsRefusedWithANeutralErrorUnderTheLock(): void
    {
        $lock     = new BackupOperationLock($this->root . '/locks', null, 'sbb-hold', 60.0);
        $lockHeld = null;
        $manager  = $this->manager($this->hook(function () use (&$lockHeld): bool {
            // Asked after the operation lock is taken: a second holder is refused right now.
            try {
                (new BackupOperationLock($this->root . '/locks', null, 'sbb-hold', 60.0))->acquire()->release();
                $lockHeld = false;
            } catch (BackupAlreadyRunningException) {
                $lockHeld = true;
            }

            return true;
        }), lock: $lock);
        $id = $this->backup($manager);

        try {
            $manager->deleteBackup($id, 'ops');
            self::fail('a delete under a suspended retention went through');
        } catch (BackupDeletionRefusedException $e) {
            self::assertContains(SiteBackupException::class, class_implements($e));
            self::assertSame('The backup cannot be deleted right now; nothing was deleted.', $e->getMessage());
            self::assertStringNotContainsStringIgnoringCase('hold', $e->getMessage());
        }
        self::assertTrue($lockHeld, 'the hook was asked inside the operation lock');
        self::assertSame([$id], $this->ids($manager));
        self::assertCount(1, $this->records('SiteBackup: backup deletion refused.'));
        // The lock was released: the next operation runs.
        $lock->acquire()->release();

        // A throwing hook refuses too.
        $throwing = $this->manager($this->hook(static fn (): never => throw new RuntimeException('down')));
        $this->expectException(BackupDeletionRefusedException::class);
        $throwing->deleteBackup($id);
    }

    public function testARemotePruneUnderAHoldDeletesNothingAndCountsTheKeptArchives(): void
    {
        $state     = $this->state('hold');
        $logger    = new RecordingLogger();
        $publisher = new RemoteBackupPublisher(clock: $this->clock, logger: $logger, retentionSuspension: $this->hook(static fn (): bool => $state->ask()));
        $target    = new InMemoryRemoteTarget(false);
        $archiver  = $this->archiver('remote-storage');
        $ids       = [];
        for ($i = 0; $i < 3; ++$i) {
            $artifact = $archiver->create();
            $publisher->publish($artifact, $target, 'b/', 'b/' . $artifact->getId() . '.tar.gz');
            $ids[] = $artifact->getId();
            $this->clock->sleep(86400);
        }

        $report = $publisher->prune($target, 'b/', new RetentionPolicy(keepLast: 1), $ids[2]);
        self::assertSame([], $report->deletedKeys);
        self::assertSame(2, $report->kept);
        self::assertSame(1, $state->asks);
        self::assertSame(['info SiteBackup: retention suspended.'], $logger->lines());
        self::assertSame(2, $logger->records[0]['context']['kept']);

        // Nothing to prune: not asked. Lifted: the next run prunes.
        self::assertSame(0, $publisher->prune($target, 'b/', new RetentionPolicy(keepLast: 5), $ids[2])->kept);
        self::assertSame(1, $state->asks);
        $state->answer = 'lifted';
        $report        = $publisher->prune($target, 'b/', new RetentionPolicy(keepLast: 1), $ids[2]);
        self::assertSame(['b/' . $ids[0] . '.tar.gz', 'b/' . $ids[1] . '.tar.gz'], $report->deletedKeys);
        self::assertSame(0, $report->kept);
    }

    /**
     * The prune holds no operation lock: a hold placed while it runs is seen before the next archive.
     */
    public function testAHoldPlacedDuringARemotePruneKeepsTheRest(): void
    {
        $target   = new InMemoryRemoteTarget(false);
        $archiver = $this->archiver('remote-storage');
        $ids      = [];
        for ($i = 0; $i < 4; ++$i) {
            $ids[] = $this->publish($target, $archiver->create());
        }
        $logger = new RecordingLogger();
        // Placed right after the first archive is gone.
        $publisher = new RemoteBackupPublisher(clock: $this->clock, logger: $logger, retentionSuspension: $this->hook(static fn (): bool => !$target->head('b/' . $ids[0] . '.tar.gz') instanceof RemoteObject));

        $report = $publisher->prune($target, 'b/', new RetentionPolicy(keepLast: 1), $ids[3]);
        self::assertSame(['b/' . $ids[0] . '.tar.gz'], $report->deletedKeys);
        self::assertSame(2, $report->kept);
        self::assertNull($target->head('b/' . $ids[0] . '.tar.gz' . RemoteBackupPublisher::SIDECAR_SUFFIX), 'the sidecar goes with its archive');
        self::assertInstanceOf(RemoteObject::class, $target->head('b/' . $ids[1] . '.tar.gz'));
        self::assertInstanceOf(RemoteObject::class, $target->head('b/' . $ids[2] . '.tar.gz'));
        self::assertSame(['info SiteBackup: retention suspended.'], $logger->lines(), 'one line per run');
        self::assertSame(2, $logger->records[0]['context']['kept']);
    }

    /**
     * A chain that the hold stops half-way is still restorable: the head goes first, never the full backup.
     */
    public function testAHoldPlacedDuringAChainPruneLeavesARestorableChain(): void
    {
        $target   = new InMemoryRemoteTarget(false);
        $archiver = $this->archiver('remote-storage');
        $full     = $archiver->create(new BackupOptions(includeDatabase: false, recordFileManifest: true));
        $this->publish($target, $full);
        $head = $this->publish($target, $archiver->create(IncrementalOptions::fromParentMeta($full->getId(), $full->getMeta())));
        $last = $this->publish($target, $archiver->create(new BackupOptions(includeDatabase: false, recordFileManifest: true)));

        $before    = count([...$target->list('b/')]);
        $publisher = new RemoteBackupPublisher(clock: $this->clock, retentionSuspension: $this->hook(static fn (): bool => count([...$target->list('b/')]) < $before));
        $report    = $publisher->prune($target, 'b/', new RetentionPolicy(keepLast: 1), $last);

        self::assertSame(['b/' . $head . '.tar.gz'], $report->deletedKeys);
        self::assertSame(1, $report->kept);
        self::assertInstanceOf(RemoteObject::class, $target->head('b/' . $full->getId() . '.tar.gz'));
    }

    /**
     * The storage refuses to delete one incremental: what it depends on stays too, and the next run retries.
     */
    public function testAFailedRemoteDeleteKeepsTheBackupsThatArchiveDependsOn(): void
    {
        $target   = new InMemoryRemoteTarget(false);
        $archiver = $this->archiver('remote-storage');
        $old      = $this->publish($target, $archiver->create(new BackupOptions(includeDatabase: false, recordFileManifest: true)));
        $full     = $archiver->create(new BackupOptions(includeDatabase: false, recordFileManifest: true));
        $this->publish($target, $full);
        $first = $archiver->create(IncrementalOptions::fromParentMeta($full->getId(), $full->getMeta()));
        $this->publish($target, $first);
        $second = $this->publish($target, $archiver->create(IncrementalOptions::fromParentMeta($first->getId(), $first->getMeta())));
        $last   = $this->publish($target, $archiver->create(new BackupOptions(includeDatabase: false, recordFileManifest: true)));
        $key    = static fn (string $id): string => 'b/' . $id . '.tar.gz';

        $publisher = new RemoteBackupPublisher(clock: $this->clock);
        $report    = $publisher->prune($this->refusingToDelete($target, $key($second)), 'b/', new RetentionPolicy(keepLast: 1), $last);

        self::assertSame([$key($old)], $report->deletedKeys, 'another chain is not affected');
        self::assertSame([
            $key($second)         => RuntimeException::class,
            $key($first->getId()) => RemoteBackupPublisher::ERROR_DEPENDENT_NOT_DELETED,
            $key($full->getId())  => RemoteBackupPublisher::ERROR_DEPENDENT_NOT_DELETED,
        ], $report->errors);
        self::assertSame(0, $report->kept, 'kept only counts a suspended retention');
        foreach ([$full->getId(), $first->getId(), $second] as $id) {
            self::assertInstanceOf(RemoteObject::class, $target->head($key($id)));
        }

        // The storage answers again: the next run deletes the whole chain, head first.
        $report = $publisher->prune($target, 'b/', new RetentionPolicy(keepLast: 1), $last);
        self::assertSame([$key($second), $key($first->getId()), $key($full->getId())], $report->deletedKeys);
        self::assertSame([], $report->errors);
    }

    private function refusingToDelete(InMemoryRemoteTarget $target, string $refused): BackupRemoteTargetInterface
    {
        return new class($target, $refused) implements BackupRemoteTargetInterface {
            public function __construct(private readonly InMemoryRemoteTarget $target, private readonly string $refused)
            {
            }

            public function upload($stream, string $key, int $sizeBytes, array $metadata): RemoteObject
            {
                return $this->target->upload($stream, $key, $sizeBytes, $metadata);
            }

            public function head(string $key): ?RemoteObject
            {
                return $this->target->head($key);
            }

            public function list(string $prefix): iterable
            {
                return $this->target->list($prefix);
            }

            public function delete(string $key): void
            {
                if ($key === $this->refused) {
                    throw new RuntimeException('503 Service Unavailable');
                }
                $this->target->delete($key);
            }

            public function openRead(string $key)
            {
                return $this->target->openRead($key);
            }
        };
    }

    private function publish(InMemoryRemoteTarget $target, BackupArtifact $artifact): string
    {
        (new RemoteBackupPublisher(clock: $this->clock))->publish($artifact, $target, 'b/', 'b/' . $artifact->getId() . '.tar.gz');
        $this->clock->sleep(86400);

        return $artifact->getId();
    }

    private function state(string $answer): HoldState
    {
        return new HoldState($answer);
    }

    private function hook(Closure $answer): RetentionSuspensionInterface
    {
        return new class($answer) implements RetentionSuspensionInterface {
            public function __construct(private readonly Closure $answer)
            {
            }

            public function suspended(): bool
            {
                return (bool) ($this->answer)();
            }
        };
    }

    private function archiver(string $storage = 'storage'): BackupArchiver
    {
        return new BackupArchiver($this->root . '/project', $this->root . '/' . $storage, ['config'], [], null, 60, clock: $this->clock);
    }

    private function manager(?RetentionSuspensionInterface $hook, string $storage = 'storage', ?BackupOperationLock $lock = null): SiteBackupManager
    {
        $archiver = $this->archiver($storage);

        return new SiteBackupManager(
            archiver: $archiver,
            restoreOrchestrator: new RestoreOrchestrator($this->root . '/project', $archiver, new MemoryRestoreProgressStorage(), []),
            historyStorage: new MemoryHistoryStorage(),
            clock: $this->clock,
            logger: $this->logger,
            operationLock: $lock,
            localRetention: new RetentionPolicy(keepLast: 0),
            retentionSuspension: $hook,
        );
    }

    private function backup(SiteBackupManager $manager): string
    {
        $id = $manager->createBackup()->getId();
        $this->clock->sleep(86400);

        return $id;
    }

    /**
     * @return list<string> oldest first
     */
    private function ids(SiteBackupManager $manager): array
    {
        $ids = array_map(static fn (BackupArtifact $a): string => $a->getId(), $manager->listBackups());
        sort($ids);

        return $ids;
    }

    /**
     * @return list<array{level: string, message: string, context: array<mixed>}>
     */
    private function records(string $message): array
    {
        return array_values(array_filter($this->logger->records, static fn (array $r): bool => $r['message'] === $message));
    }
}

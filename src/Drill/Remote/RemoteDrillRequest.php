<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Drill\Remote;

use InvalidArgumentException;
use Nowo\SiteBackupBundle\Drill\RestoreDrill;

use function preg_match;

/**
 * What a host asks the remote restore drill to drill (1.41+): one plan run (host data, resolved by the host's
 * {@see RemoteDrillSourceResolverInterface}) or one bundle backup id, on behalf of an operator, optionally inside a
 * tenant. Identifiers only: no secret, no entity, no framework type.
 */
final readonly class RemoteDrillRequest
{
    /** Default throwaway schema (the same as `nowo:site-backup:drill --schema`). */
    public const DEFAULT_SCHEMA = 'nowo_backup_drill';

    private const ID = '/^[A-Za-z0-9][A-Za-z0-9._:@-]{0,127}$/';

    private const OPERATOR = '/^[\x21-\x7E]{1,190}$/';

    /**
     * @param string $operator who asked for the drill (a user id, an e-mail, `cli`): the approval is bound to it
     * @param string|null $runId host plan run id (exactly one of $runId and $backupId)
     * @param string|null $backupId bundle backup id
     * @param string|null $tenantId tenant of the run; the resolver must refuse a run of another tenant
     * @param string $schema throwaway schema, created and dropped by the drill
     * @param int $rowTolerance accepted row difference per table (checksums are then not compared)
     * @param list<string> $tolerateTables 1.42+: table patterns whose differences are warnings, added to
     *                                     `backup.drill.tolerate_tables` (see {@see RestoreDrill::TOLERATE_PATTERN})
     *
     * @throws InvalidArgumentException
     */
    public function __construct(
        public string $operator,
        public ?string $runId = null,
        public ?string $backupId = null,
        public ?string $tenantId = null,
        public string $schema = self::DEFAULT_SCHEMA,
        public int $rowTolerance = 0,
        public array $tolerateTables = [],
    ) {
        RestoreDrill::assertTolerated($tolerateTables);
        if (($runId === null) === ($backupId === null)) {
            throw new InvalidArgumentException('A remote drill names exactly one plan run id or one backup id.');
        }
        foreach ([$runId, $backupId, $tenantId] as $id) {
            if ($id !== null && preg_match(self::ID, $id) !== 1) {
                throw new InvalidArgumentException('Run, backup and tenant ids must match [A-Za-z0-9][A-Za-z0-9._:@-]{0,127}.');
            }
        }
        if (preg_match(self::OPERATOR, $operator) !== 1) {
            throw new InvalidArgumentException('The operator must be 1 to 190 printable ASCII characters without spaces.');
        }
        if ($rowTolerance < 0) {
            throw new InvalidArgumentException('The row tolerance cannot be negative.');
        }
    }

    /**
     * The drilled subject, as bound into approvals and locks: `<tenant>|run:<id>` or `<tenant>|backup:<id>`.
     */
    public function subject(): string
    {
        return ($this->tenantId ?? '') . '|' . ($this->runId !== null ? 'run:' . $this->runId : 'backup:' . $this->backupId);
    }
}

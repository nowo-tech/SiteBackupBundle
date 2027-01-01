<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Remote;

/**
 * Result of {@see RemoteBackupPublisher::prune()}.
 */
final readonly class PruneReport
{
    /**
     * @param list<string> $deletedKeys archive keys deleted (their sidecars too)
     * @param array<string, string> $errors key => exception class (the object stays for the next run; 1.44.3+ also when
     *                                      its metadata could not be read), or a marker:
     *                                      `UnreadableSidecar` (key of the sidecar), 1.44+
     *                                      {@see RemoteBackupPublisher::ERROR_DEPENDENT_NOT_DELETED} (key of the
     *                                      archive: an incremental that needs it is still in the prefix; 1.44.1+ also
     *                                      one the filter rejects), 1.44.3+
     *                                      {@see RemoteBackupPublisher::ERROR_TOO_MANY_UNCHECKED} (key: the prefix)
     * @param int $kept 1.44+: archives the policy dropped but kept because the retention is (or became) suspended, and
     *                  only those. Each archive the policy dropped is in exactly one of the three.
     */
    public function __construct(
        public array $deletedKeys = [],
        public array $errors = [],
        public int $kept = 0,
    ) {
    }
}

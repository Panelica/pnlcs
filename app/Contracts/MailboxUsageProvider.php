<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Models\Service;

/**
 * A server module that can say how full the mailboxes of a service are.
 *
 * Read once a day by MailboxUsageWarningService, never while a page is
 * rendered: it performs I/O for one service.
 */
interface MailboxUsageProvider
{
    /**
     * The mailboxes of the service, sizes in bytes. A limit of 0 means the
     * mailbox has none. Null when the server gave no answer, which is not
     * the same as a service without mailboxes (an empty list).
     *
     * @return list<array{address: string, used: int, limit: int}>|null
     */
    public function mailboxUsage(Service $service): ?array;
}

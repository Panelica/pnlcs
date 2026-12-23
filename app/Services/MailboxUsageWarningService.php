<?php

namespace App\Services;

use App\Contracts\MailboxUsageProvider;
use App\Mail\MailboxUsageWarningMail;
use App\Models\Service;
use App\Models\ServiceMailbox;
use App\Models\Setting;
use App\Services\Module\ModuleRegistry;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Tells a customer that mailboxes of a service are nearly full, before they
 * start refusing mail: at MailboxUsageWarningPercent of each mailbox's limit
 * (0 = off).
 *
 * The figures come from the server module of the service, when it reports
 * mailboxes (MailboxUsageProvider), and are kept in service_mailboxes. One
 * email per service lists the mailboxes that crossed the threshold since they
 * were last told. A warning is forgotten when the mailbox drops back under
 * the threshold by a margin, so one hovering around it is not warned daily.
 */
class MailboxUsageWarningService
{
    public const SETTING = 'MailboxUsageWarningPercent';

    /** Percentage points under the threshold at which a warning is forgotten. */
    public const MARGIN = 5;

    public function __construct(private ModuleRegistry $modules) {}

    public function threshold(): int
    {
        return max(0, min(100, (int) Setting::get(self::SETTING, 0)));
    }

    /**
     * Read the mailboxes of every active service whose module reports them,
     * and warn about the ones that crossed the threshold. A dry run reads
     * and reports, and neither stores nor sends.
     *
     * @return array{services: int, unanswered: int, warned: list<array{service: Service, mailboxes: Collection<int, ServiceMailbox>}>}
     */
    public function run(bool $dryRun = false): array
    {
        $report = ['services' => 0, 'unanswered' => 0, 'warned' => []];
        $percent = $this->threshold();
        if ($percent === 0) {
            return $report;
        }

        Service::with(['client', 'product', 'server'])
            ->where('status', 'active')
            ->whereNotNull('server_id')
            ->chunkById(100, function ($services) use (&$report, $percent, $dryRun) {
                foreach ($services as $service) {
                    $module = $service->server ? $this->modules->getServerModule($service->server->type) : null;
                    if (! $module instanceof MailboxUsageProvider) {
                        continue;
                    }

                    try {
                        $reported = $module->mailboxUsage($service);
                    } catch (\Throwable $e) {
                        Log::warning("Mailbox usage not read for service #{$service->id}: {$e->getMessage()}");
                        $reported = null;
                    }

                    // No answer is not an empty list: what is known stays.
                    if ($reported === null) {
                        $report['unanswered']++;

                        continue;
                    }

                    $report['services']++;
                    $due = $this->due($service, $reported, $percent, $dryRun);
                    if ($due->isEmpty() || ! $service->client?->email) {
                        continue;
                    }

                    if (! $dryRun) {
                        try {
                            Mail::to($service->client->email)->queue(new MailboxUsageWarningMail($service, $due));
                            ServiceMailbox::whereIn('id', $due->pluck('id'))->update(['warning_sent_at' => now()]);
                        } catch (\Throwable $e) {
                            Log::error("Mailbox usage warning failed for service #{$service->id}: {$e->getMessage()}");

                            continue;
                        }
                    }

                    $report['warned'][] = ['service' => $service, 'mailboxes' => $due];
                }
            });

        return $report;
    }

    /**
     * Store what the server reported and return the mailboxes to warn about.
     * A dry run compares against what is stored without changing it.
     *
     * @param  list<array{address: string, used: int, limit: int}>  $reported
     * @return Collection<int, ServiceMailbox>
     */
    private function due(Service $service, array $reported, int $percent, bool $dryRun): Collection
    {
        $known = ServiceMailbox::where('service_id', $service->id)->get()->keyBy('address');
        $seen = [];
        $due = collect();

        foreach ($reported as $row) {
            $address = mb_strtolower(trim($row['address']));
            if ($address === '' || isset($seen[$address])) {
                continue;
            }
            $seen[$address] = true;

            $mailbox = $known[$address] ?? new ServiceMailbox(['service_id' => $service->id, 'address' => $address]);
            $mailbox->used = max(0, $row['used']);
            $mailbox->limit = max(0, $row['limit']);

            // Back under the threshold by the margin, or no limit any more:
            // the next crossing is told again.
            if ($mailbox->warning_sent_at !== null
                && ($mailbox->limit === 0 || $mailbox->used * 100 < $mailbox->limit * ($percent - self::MARGIN))) {
                $mailbox->warning_sent_at = null;
            }

            if (! $dryRun) {
                $mailbox->save();
            }

            if ($mailbox->warning_sent_at === null && $mailbox->limit > 0 && $mailbox->used * 100 >= $mailbox->limit * $percent) {
                $due->push($mailbox);
            }
        }

        // A mailbox the server no longer has.
        if (! $dryRun) {
            $gone = $known->keys()->diff(array_keys($seen));
            if ($gone->isNotEmpty()) {
                ServiceMailbox::where('service_id', $service->id)->whereIn('address', $gone)->delete();
            }
        }

        return $due->sortByDesc(fn (ServiceMailbox $mailbox) => $mailbox->percent())->values();
    }
}

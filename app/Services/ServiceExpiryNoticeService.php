<?php

namespace App\Services;

use App\Contracts\ServiceExpiryProvider;
use App\Mail\ServiceExpiryNoticeMail;
use App\Models\Service;
use App\Models\ServiceExpiryNotice;
use App\Models\Setting;
use App\Services\Module\ModuleRegistry;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Tells a customer ahead of time that a service ends without renewing. A
 * service that renews is announced by its invoice; one that does not has no
 * invoice, and used to stop with nobody told.
 *
 * ServiceExpiryNoticeDays lists how many days before the end a notice goes
 * out ("15,7,1"; empty = off). A service ends without renewing when:
 *  - its server module reports an end date (ServiceExpiryProvider): a trial;
 *  - the customer asked to cancel at the end of the billing period;
 *  - automatic renewal is switched off on a recurring product.
 *
 * Each notice is sent once for an end date (service_expiry_notices). A day
 * the scheduler missed is not made up for with two emails: only the notice
 * nearest to the end is sent.
 */
class ServiceExpiryNoticeService
{
    public const SETTING = 'ServiceExpiryNoticeDays';

    public const REASON_FIXED_TERM = 'fixed_term';

    public const REASON_CANCELLATION = 'cancellation';

    public const REASON_NO_RENEWAL = 'no_renewal';

    /** No notice is sent further ahead than this. */
    public const MAX_DAYS = 365;

    public function __construct(private ModuleRegistry $modules) {}

    /**
     * The configured notices, in days before the end, nearest first.
     *
     * @return list<int>
     */
    public function days(): array
    {
        $days = [];
        foreach (preg_split('/[\s,;]+/', (string) Setting::get(self::SETTING, ''), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $value) {
            if (ctype_digit($value) && (int) $value >= 1 && (int) $value <= self::MAX_DAYS) {
                $days[] = (int) $value;
            }
        }
        $days = array_values(array_unique($days));
        sort($days);

        return $days;
    }

    /**
     * Send the notices due today. A dry run reports and neither stores nor
     * sends.
     *
     * @return list<array{service: Service, ends_on: CarbonInterface, reason: string, days_left: int, days_before: int}>
     */
    public function run(bool $dryRun = false): array
    {
        $sent = [];
        $days = $this->days();
        if ($days === []) {
            return $sent;
        }

        Service::with(['client', 'product', 'server', 'cancellationRequest'])
            ->where('status', 'active')
            ->chunkById(200, function ($services) use (&$sent, $days, $dryRun) {
                foreach ($services as $service) {
                    $end = $this->endOf($service);
                    if ($end === null || ! $service->client?->email) {
                        continue;
                    }

                    [$endsOn, $reason] = $end;
                    $left = (int) Carbon::today()->diffInDays($endsOn->copy()->startOfDay(), false);
                    $step = $this->step($days, $left);
                    if ($step === null || $this->alreadyTold($service, $endsOn, $step)) {
                        continue;
                    }

                    if (! $dryRun) {
                        try {
                            Mail::to($service->client->email)->queue(new ServiceExpiryNoticeMail($service, $endsOn, $left, $reason));
                            ServiceExpiryNotice::create(['service_id' => $service->id, 'ends_on' => $endsOn->toDateString(), 'days_before' => $step]);
                        } catch (\Throwable $e) {
                            Log::error("Service expiry notice failed for service #{$service->id}: {$e->getMessage()}");

                            continue;
                        }
                    }

                    $sent[] = ['service' => $service, 'ends_on' => $endsOn, 'reason' => $reason, 'days_left' => $left, 'days_before' => $step];
                }
            });

        return $sent;
    }

    /**
     * The day a service ends without renewing, and why; null for a service
     * that goes on.
     *
     * @return array{0: CarbonInterface, 1: string}|null
     */
    public function endOf(Service $service): ?array
    {
        $module = $service->server ? $this->modules->getServerModule($service->server->type) : null;
        if ($module instanceof ServiceExpiryProvider) {
            try {
                $ownEnd = $module->serviceExpiresOn($service);
            } catch (\Throwable $e) {
                Log::warning("Service expiry not read for service #{$service->id}: {$e->getMessage()}");
                $ownEnd = null;
            }
            if ($ownEnd !== null) {
                return [$ownEnd, self::REASON_FIXED_TERM];
            }
        }

        if ($service->next_due_date === null) {
            return null;
        }

        $due = Carbon::parse($service->next_due_date);
        $request = $service->cancellationRequest;
        if ($request && $request->processed_at === null) {
            // An immediate one is acted on at the next run: nothing to announce.
            return $request->isImmediate() ? null : [$due, self::REASON_CANCELLATION];
        }

        // A free or one-time product is not renewed either way: its due date
        // is not an end. The same for one service of a recurring product that
        // is on a free or one-time cycle, which has no length in months.
        if (! $service->auto_renew
            && ($service->product?->pay_type ?? 'recurring') === 'recurring'
            && BillingCycleHelper::months($service->billing_cycle ?: 'Monthly') !== null) {
            return [$due, self::REASON_NO_RENEWAL];
        }

        return null;
    }

    /**
     * Which of the configured notices is due with this many days left: the
     * nearest one not yet passed. Null before the first notice and from the
     * last day on.
     *
     * @param  list<int>  $days  nearest first
     */
    private function step(array $days, int $left): ?int
    {
        if ($left < 1) {
            return null;
        }

        foreach ($days as $day) {
            if ($day >= $left) {
                return $day;
            }
        }

        return null;
    }

    /** This notice, or one nearer to the end, already went out for this end date. */
    private function alreadyTold(Service $service, CarbonInterface $endsOn, int $step): bool
    {
        return ServiceExpiryNotice::where('service_id', $service->id)
            ->whereDate('ends_on', $endsOn->toDateString())
            ->where('days_before', '<=', $step)
            ->exists();
    }
}

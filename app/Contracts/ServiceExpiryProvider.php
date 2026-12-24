<?php

namespace App\Contracts;

use App\Models\Service;
use Carbon\CarbonInterface;

/**
 * A server module that knows a service stops on a day of its own, whatever
 * the billing says: a trial, an account sold for a fixed time. The expiry
 * notice (ServiceExpiryNoticeService) tells the customer ahead of that day.
 */
interface ServiceExpiryProvider
{
    /** The last day of the service, or null when it has no end of its own. */
    public function serviceExpiresOn(Service $service): ?CarbonInterface;
}

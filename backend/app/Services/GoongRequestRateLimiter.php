<?php

namespace App\Services;

use App\Exceptions\GoongRequestLimitExceededException;
use Illuminate\Support\Facades\RateLimiter;

class GoongRequestRateLimiter
{
    private const MAX_REQUESTS_PER_DAY = 5;

    public function consumeForCustomer(int $customerId): void
    {
        $now = now();
        $key = 'goong:customer:'.$customerId.':'.$now->toDateString();
        $secondsUntilReset = max(1, (int) $now->diffInSeconds($now->copy()->addDay()->startOfDay()));

        if (RateLimiter::tooManyAttempts($key, self::MAX_REQUESTS_PER_DAY)) {
            throw new GoongRequestLimitExceededException(
                RateLimiter::availableIn($key),
                'Bạn đã sử dụng hết 5 lượt gọi Goong Maps hôm nay. Vui lòng thử lại vào ngày mai.'
            );
        }

        RateLimiter::hit($key, $secondsUntilReset);
    }
}

<?php

namespace App\Domain\Payments;

use Brick\Math\BigInteger;
use Brick\Math\RoundingMode;

final class RefundProration
{
    public static function portion(int $component, int $total, int $refunded): int
    {
        if ($component < 0 || $component > $total || $total < 1 || $refunded < 0 || $refunded > $total) {
            throw new \InvalidArgumentException('Invalid cumulative refund components.');
        }

        return BigInteger::of($component)->multipliedBy($refunded)->dividedBy($total, RoundingMode::Down)->toInt();
    }
}

<?php

namespace App\Domain\Fees;

final class FeeEngine
{
    public function commission(int $amountMinor, int $basisPoints, int $minimumMinor = 0): int
    {
        if ($amountMinor < 0 || $basisPoints < 0 || $minimumMinor < 0) {
            throw new \InvalidArgumentException('Amounts and basis points must be non-negative.');
        }
        if ($basisPoints > 0 && $amountMinor > intdiv(PHP_INT_MAX - 5000, $basisPoints)) {
            throw new \OverflowException('Commission exceeds the supported integer range.');
        }
        $fee = intdiv(($amountMinor * $basisPoints) + 5000, 10000);

        return max($fee, $minimumMinor);
    }
}

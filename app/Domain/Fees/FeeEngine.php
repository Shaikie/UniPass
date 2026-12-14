<?php

namespace App\Domain\Fees;

final class FeeEngine
{
    public function commission(int $amountMinor, int $basisPoints, int $minimumMinor = 0): int
    {
        if ($amountMinor < 0 || $basisPoints < 0) {
            throw new \InvalidArgumentException('Amounts and basis points must be non-negative.');
        }
        $fee = intdiv(($amountMinor * $basisPoints) + 5000, 10000);

        return max($fee, $minimumMinor);
    }
}

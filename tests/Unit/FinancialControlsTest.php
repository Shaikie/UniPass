<?php

use App\Domain\Audit\AuditRecorder;
use App\Domain\Expenses\ApproveExpense;
use App\Domain\Handover\TransferLeadership;

it('exposes financial control actions as dedicated domain services', function () {
    $audit = new AuditRecorder;
    expect(new ApproveExpense($audit))->toBeInstanceOf(ApproveExpense::class)
        ->and(new TransferLeadership($audit))->toBeInstanceOf(TransferLeadership::class);
});

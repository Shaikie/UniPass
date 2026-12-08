<?php

use App\Domain\Audit\AuditRecorder;
use App\Domain\Contributions\ManageCampaigns;
use App\Domain\Events\ManageEvents;

it('exposes event and campaign management services', function () {
    $audit = new AuditRecorder();
    expect(new ManageEvents($audit))->toBeInstanceOf(ManageEvents::class)
        ->and(new ManageCampaigns($audit))->toBeInstanceOf(ManageCampaigns::class);
});

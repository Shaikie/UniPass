<?php

namespace App\Domain\Organizations;

use App\Domain\Audit\AuditRecorder;
use App\Models\Event;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class OrganizationBranding
{
    public const PALETTES = ['teal', 'navy', 'plum'];

    public function __construct(private readonly Entitlements $entitlements, private readonly OrganizationAuthorization $authorization, private readonly AuditRecorder $audit) {}

    public function canEdit(Organization $organization, User $actor): bool
    {
        return $actor->hasVerifiedEmail()
            && $this->authorization->forOrganization($organization->id, $actor->id, 'staff.manage')
            && $this->enabled($organization);
    }

    /** @return array{label:string, palette:string} */
    public function display(Organization $organization): array
    {
        $branding = $this->enabled($organization) ? $organization->branding : null;
        $label = $branding['public_label'] ?? null;
        $palette = $branding['palette'] ?? null;

        return [
            'label' => is_string($label) && $label !== '' ? $label : $organization->name,
            'palette' => is_string($palette) && in_array($palette, self::PALETTES, true) ? $palette : 'teal',
        ];
    }

    /**
     * @param  Collection<int, Event>  $events
     * @return Collection<int, Event>
     */
    public function decorate(Collection $events): Collection
    {
        $organizations = Organization::query()->whereIn('id', $events->pluck('organization_id')->unique()->all())
            ->get(['id', 'name', 'status', 'branding'])->keyBy('id');
        $display = [];
        foreach ($events as $event) {
            $organization = $organizations->get($event->organization_id);
            if ($organization) {
                $event->setAttribute('organization_brand', $display[$organization->id] ??= $this->display($organization));
            }
        }

        return $events;
    }

    /** @return array{label:string, palette:string} */
    public function update(Organization $organization, User $actor, ?string $label, string $palette): array
    {
        return DB::transaction(function () use ($organization, $actor, $label, $palette) {
            $organization = Organization::query()->whereKey($organization->id)->lockForUpdate()->firstOrFail();
            abort_unless($this->canEdit($organization, $actor), 403);
            $before = $this->display($organization);
            $organization->forceFill(['branding' => [...($organization->branding ?? []),
                'public_label' => $label, 'palette' => $palette,
            ]])->save();
            $after = $this->display($organization);
            $this->audit->record('organization.branding_updated', Organization::class, $organization->id, $before, $after, $organization->id);

            return $after;
        }, 3);
    }

    private function enabled(Organization $organization): bool
    {
        return $organization->status === 'active' && $this->entitlements->features($organization->id)['branding'] === true;
    }
}

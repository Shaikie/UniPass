<?php

namespace App\Domain\Organizations;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

trait BelongsToOrganization
{
    protected static function bootBelongsToOrganization(): void
    {
        static::addGlobalScope('organization', function (Builder $query): void {
            $query->where($query->getModel()->qualifyColumn('organization_id'), app(TenantContext::class)->id());
        });
        static::saving(function (Model $model): void {
            $id = app(TenantContext::class)->id();
            if ($model->exists && (int) $model->getOriginal('organization_id') !== $id) {
                throw new \LogicException('Cross-tenant write');
            }
            if ($model->organization_id !== null && (int) $model->organization_id !== $id) {
                throw new \LogicException('Cross-tenant write');
            }
            $model->organization_id = $id;
        });
        static::deleting(function (Model $model): void {
            if ((int) $model->organization_id !== app(TenantContext::class)->id()) {
                throw new \LogicException('Cross-tenant delete');
            }
        });
    }
}

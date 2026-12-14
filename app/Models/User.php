<?php

namespace App\Models;

use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Notifications\Notifiable;
use Spatie\Permission\Traits\HasRoles;

class User extends \Illuminate\Foundation\Auth\User implements MustVerifyEmail
{
    use HasRoles;
    use Notifiable;

    protected $fillable = ['name', 'email', 'password'];

    protected $hidden = ['password', 'remember_token', 'mfa_secret', 'mfa_recovery_hashes', 'mfa_last_step', 'google_subject'];

    protected function casts(): array
    {
        return ['password' => 'hashed', 'email_verified_at' => 'datetime', 'mfa_secret' => 'encrypted', 'mfa_recovery_hashes' => 'array', 'mfa_enabled_at' => 'datetime'];
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(Membership::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function tickets(): HasMany
    {
        return $this->hasMany(Ticket::class);
    }

    public function studentVerifications(): HasMany
    {
        return $this->hasMany(StudentVerification::class);
    }
}

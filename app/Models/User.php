<?php

namespace App\Models;

use App\Models\Concerns\HasBillingDeals;
use App\Notifications\QueuedResetPasswordNotification;
use App\Services\Notifications\PushDeviceService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Crypt;
use Laravel\Cashier\Billable;
use Spatie\Permission\Models\Role;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    use Billable, HasBillingDeals, HasFactory, HasRoles, Notifiable, SoftDeletes;

    protected $fillable = [
        'name', 'email', 'email_verified_at', 'password', 'account_type', 'company_name', 'phone', 'country',
        'terms_accepted_at', 'terms_version', 'privacy_accepted_at', 'dpa_accepted_at',
        'marketing_consent', 'marketing_consent_at', 'blocked_at',
        'management_fee_percent', 'management_fee_minimum_pence', 'cover_margin_percent',
        'github_id', 'github_username', 'github_token', 'github_refresh_token', 'github_token_expires_at', 'github_connected_at',
    ];

    protected $hidden = [
        'password', 'remember_token', 'github_token', 'github_refresh_token',
        'two_factor_secret', 'two_factor_recovery_codes',
    ];

    #[\Override]
    protected static function booted(): void
    {
        // Here rather than in each controller, so every way of blocking someone or changing a password is covered.
        static::updated(function (User $user): void {
            $devices = app(PushDeviceService::class);
            if ($user->wasChanged('blocked_at') && $user->isBlocked()) {
                $devices->removeAll($user);
            } elseif ($user->wasChanged('password')) {
                $devices->removeAll($user, $devices->current(request(), $user));
            }
        });
        static::deleted(fn (User $user) => app(PushDeviceService::class)->removeAll($user));
    }

    #[\Override]
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'terms_accepted_at' => 'datetime',
            'privacy_accepted_at' => 'datetime',
            'dpa_accepted_at' => 'datetime',
            'marketing_consent_at' => 'datetime',
            'marketing_consent' => 'boolean',
            'blocked_at' => 'datetime',
            'management_fee_minimum_pence' => 'integer',
            'github_connected_at' => 'datetime',
            'github_token_expires_at' => 'datetime',
            'two_factor_confirmed_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    /** @return \Illuminate\Database\Eloquent\Relations\HasMany<Site, $this> */
    public function sites(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(Site::class);
    }

    /** @return BelongsToMany<Team, $this, TeamMembership, 'membership'> */
    public function teams(): BelongsToMany
    {
        return $this->belongsToMany(Team::class)
            ->using(TeamMembership::class)
            ->as('membership')
            ->withPivot('role')
            ->withTimestamps();
    }

    /** @return \Illuminate\Database\Eloquent\Relations\HasMany<PushDevice, $this> */
    public function pushDevices(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(PushDevice::class);
    }

    /** @return HasOne<Agency, $this> */
    public function ownedAgency(): HasOne
    {
        return $this->hasOne(Agency::class, 'owner_id');
    }

    public function agencyMemberships()
    {
        return $this->hasMany(AgencyMembership::class);
    }

    /** @return BelongsToMany<Agency, $this> */
    public function agencies(): BelongsToMany
    {
        return $this->belongsToMany(Agency::class, 'agency_memberships')
            ->withPivot('role')
            ->withTimestamps();
    }

    public function supportTickets()
    {
        return $this->hasMany(SupportTicket::class);
    }

    public function localAccessTokens()
    {
        return $this->hasMany(LocalAccessToken::class);
    }

    /** @return \Illuminate\Database\Eloquent\Relations\HasMany<McpGrant, $this> */
    public function mcpGrants(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(McpGrant::class);
    }

    public function deletionRequests()
    {
        return $this->hasMany(DeletionRequest::class);
    }

    public function consentRecords()
    {
        return $this->hasMany(ConsentRecord::class);
    }

    public function isAdmin(): bool
    {
        return $this->hasRole('admin');
    }

    /** @return Collection<int, self> */
    public static function administrators(): Collection
    {
        // Spatie's role() scope throws when the role hasn't been seeded yet.
        if (! Role::where('name', 'admin')->exists()) {
            return new Collection;
        }

        return self::role('admin')->get();
    }

    public function isAgency(): bool
    {
        if ($this->account_type === 'agency') {
            return true;
        }
        if ($this->ownedAgency()->exists()) {
            return true;
        }

        return (bool) $this->agencies()->exists();
    }

    public function primaryAgency(): ?Agency
    {
        return $this->ownedAgency()->first() ?? $this->agencies()->first();
    }

    public function isBlocked(): bool
    {
        return $this->blocked_at !== null;
    }

    #[\Override]
    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new QueuedResetPasswordNotification($token));
    }

    public function hasAcceptedTerms(): bool
    {
        return $this->terms_accepted_at !== null;
    }

    public function hasGithubConnection(): bool
    {
        return $this->github_connected_at !== null && filled($this->getGithubTokenDecrypted());
    }

    public function setGithubTokenAttribute(?string $value): void
    {
        $this->attributes['github_token'] = $value ? Crypt::encryptString($value) : null;
    }

    public function getGithubTokenDecrypted(): ?string
    {
        if (! ($this->attributes['github_token'] ?? null)) {
            return null;
        }

        try {
            return Crypt::decryptString($this->attributes['github_token']);
        } catch (\Exception) {
            return null;
        }
    }

    public function hasTwoFactorEnabled(): bool
    {
        return $this->two_factor_confirmed_at !== null && filled($this->getTwoFactorSecretDecrypted());
    }

    public function setTwoFactorSecretAttribute(?string $value): void
    {
        $this->attributes['two_factor_secret'] = $value ? Crypt::encryptString($value) : null;
    }

    public function getTwoFactorSecretDecrypted(): ?string
    {
        $payload = $this->attributes['two_factor_secret'] ?? null;
        if (! is_string($payload) || $payload === '') {
            return null;
        }

        try {
            return Crypt::decryptString($payload);
        } catch (\Exception) {
            return null;
        }
    }

    /** @param list<string>|null $codes */
    public function setTwoFactorRecoveryCodesAttribute(?array $codes): void
    {
        $this->attributes['two_factor_recovery_codes'] = $codes === null ? null : Crypt::encryptString(json_encode(array_values($codes), JSON_THROW_ON_ERROR));
    }

    /** @return list<string> */
    public function getTwoFactorRecoveryCodesDecrypted(): array
    {
        $payload = $this->attributes['two_factor_recovery_codes'] ?? null;
        if (! is_string($payload) || $payload === '') {
            return [];
        }

        try {
            $codes = json_decode(Crypt::decryptString($payload), true, flags: JSON_THROW_ON_ERROR);
        } catch (\Exception) {
            return [];
        }

        return is_array($codes) ? array_values(array_filter($codes, is_string(...))) : [];
    }

    public function setGithubRefreshTokenAttribute(?string $value): void
    {
        $this->attributes['github_refresh_token'] = $value ? Crypt::encryptString($value) : null;
    }

    public function getGithubRefreshTokenDecrypted(): ?string
    {
        $payload = $this->attributes['github_refresh_token'] ?? null;
        if (! is_string($payload) || $payload === '') {
            return null;
        }

        try {
            return Crypt::decryptString($payload);
        } catch (\Exception) {
            return null;
        }
    }

    // Record consent without storing unnecessary personal data in logs
    public function recordConsent(string $type, string $version = '1.0'): ConsentRecord
    {
        return $this->consentRecords()->create([
            'type' => $type,
            'version' => $version,
            'accepted' => true,
            'ip_address' => request()->ip(),
            'user_agent' => substr(request()->userAgent() ?? '', 0, 255),
        ]);
    }
}

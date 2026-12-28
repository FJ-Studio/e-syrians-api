<?php

declare(strict_types=1);

namespace App\Models;

use Filament\Panel;
use Illuminate\Support\Str;
use App\Services\StrService;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\HasApiTokens;
use Database\Factories\UserFactory;
use App\Enums\ProfileChangeTypeEnum;
use Illuminate\Support\Facades\Date;
use Spatie\Permission\Traits\HasRoles;
use App\Services\AccountDeletionService;
use Illuminate\Notifications\Notifiable;
use Illuminate\Database\Eloquent\Builder;
use App\Contracts\AudienceServiceContract;
use Filament\Models\Contracts\FilamentUser;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Services\IdentityVerificationMatching;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use App\Services\IdentityVerificationBindingLifecycle;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;

/**
 * Docblock-declared casts so PHPStan/Larastan can resolve the
 * runtime types on account-deletion touchpoints (UserResource,
 * EnsureAccountNotPendingDeletion middleware,
 * AccountDeletionService). The values are set through the
 * `casts()` method below — this block only mirrors those casts
 * for static analysis. Add new @property entries alongside new
 * casts as they're introduced.
 *
 * @property Carbon|null $deletion_requested_at
 * @property Carbon|null $deletion_scheduled_for
 * @property Carbon|null $email_verified_at
 * @property Carbon|null $phone_verified_at
 * @property Carbon|null $two_factor_confirmed_at
 * @property string|null $password
 */
class User extends Authenticatable implements MustVerifyEmail, FilamentUser
{
    use HasApiTokens;

    /** @use HasFactory<UserFactory> */
    use HasFactory;

    use HasRoles;
    use Notifiable;
    use SoftDeletes;
    public const DEFAULT_DISPLAY_NAME = 'User';

    /**
     * Explicit deadlines take precedence. Legacy soft-deleted rows without
     * one use the same grace period, measured from their soft-deletion date.
     *
     * @param Builder<User> $query
     * @return Builder<User>
     */
    protected function scopeDueForPermanentDeletion(Builder $query, bool $includeLegacyForPreview = false): Builder
    {
        $now = now();
        $includeLegacy = $includeLegacyForPreview || config('e-syrians.account_deletion.legacy_sweep_enabled') === true;

        return $query->withTrashed()->where(function (Builder $query) use ($now, $includeLegacy): void {
            $query->where('deletion_scheduled_for', '<=', $now);
            if ($includeLegacy) {
                $query->orWhere(function (Builder $query) use ($now): void {
                    $query->whereNull('deletion_scheduled_for')
                        ->where('deleted_at', '<=', $now->copy()->subDays(AccountDeletionService::GRACE_DAYS));
                });
            }
        });
    }

    // Older social accounts stored the login email in the name column. Mask
    // it on read so every profile, poll and verification serializer is safe,
    // including those that load only the name and not the private email.
    protected function getNameAttribute(?string $value): ?string
    {
        return $value !== null && str_contains($value, '@') ? self::DEFAULT_DISPLAY_NAME : $value;
    }

    protected function getSurnameAttribute(?string $value): ?string
    {
        return $value !== null && str_contains($value, '@') ? '' : $value;
    }

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($user): void {
            $user->uuid = Str::uuid();
            $user->handleHashing([
                'national_id' => 'national_id_hashed',
                'email' => 'email_hashed',
                'phone' => 'phone_hashed',
            ]);
        });
        static::updating(function ($user): void {
            $user->handleHashing([
                'national_id' => 'national_id_hashed',
                'email' => 'email_hashed',
                'phone' => 'phone_hashed',
            ], true);
        });
        static::updated(function (self $user): void {
            if (IdentityVerificationMatching::enabled() && $user->wasChanged(['name', 'surname', 'birth_date'])) {
                $matching = resolve(IdentityVerificationMatching::class);
                // The user write precedes binding locks, as it does in decision
                // sync. Invalidate before a potentially failing re-comparison.
                $matching->invalidateProfile((int) $user->id);
                $matching->profileChanged((int) $user->id);
            }
            if (IdentityVerificationMatching::enabled() && $user->wasChanged(['deletion_requested_at', 'deletion_scheduled_for'])) {
                resolve(IdentityVerificationBindingLifecycle::class)->refreshAccount((int) $user->id, 'account_change');
            }
        });
        static::deleted(function (self $user): void {
            if (IdentityVerificationMatching::enabled() && ! $user->isForceDeleting()) {
                resolve(IdentityVerificationBindingLifecycle::class)->refreshAccount((int) $user->id, 'account_change');
            }
        });
        static::restored(function (self $user): void {
            if (IdentityVerificationMatching::enabled()) {
                resolve(IdentityVerificationBindingLifecycle::class)->refreshAccount((int) $user->id, 'account_change');
            }
        });
    }

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'uuid',
        'name',
        'middle_name',
        'surname',
        'national_id',
        'national_id_hashed',
        'gender',
        'birth_date',
        'hometown',
        'email',
        'email_hashed',
        'phone',
        'phone_hashed',
        'avatar',
        'google_id',
        'apple_id',
        'country',
        'shelter',
        'address',
        'email_verified_at',
        'phone_verified_at',
        'education_level',
        'skills',
        'marital_status',
        'source_of_income',
        'estimated_monthly_income',
        'number_of_dependents',
        'health_status',
        'health_insurance',
        'easy_access_to_healthcare_services',
        'religious_affiliation',
        'communication',
        'more_info',
        'other_nationalities',
        'languages',
        'verified_at',
        'verification_reason',
        'marked_as_fake_at',
        'marked_as_fake_reason',
        'record_place',
        'record_id',
        'ethnicity',
        // social links
        'facebook_link',
        'github_link',
        'twitter_link',
        'linkedin_link',
        'instagram_link',
        'youtube_link',
        'tiktok_link',
        'pinterest_link',
        'twitch_link',
        'snapchat_link',
        'website',
        'received_verification_email',
        'account_verified_email',
        'province',
        'language',
        // Two-factor authentication
        'two_factor_secret',
        'two_factor_enabled',
        'two_factor_confirmed_at',
        'recovery_codes',
        // Snapshot count of how many recovery codes were issued at the
        // most recent generation. The mobile + web UIs subtract from
        // count(recovery_codes) to display "N of M remaining". Set in
        // RecoveryCodeService::issueFor() — never mutated on consumption.
        'recovery_codes_total',
        // Two-stage account-deletion timestamps. Set together when the
        // user requests deletion; cleared together on cancel. The
        // `EnsureAccountNotPendingDeletion` middleware reads them to
        // block every authenticated route except cancel-deletion /
        // deletion-status / logout during the 15-day grace period.
        'deletion_requested_at',
        'deletion_scheduled_for',
    ];

    /** @return MorphMany<Report, $this> */
    public function reports(): MorphMany
    {
        return $this->morphMany(Report::class, 'reportable');
    }

    public function getRouteKeyName()
    {
        return 'uuid'; // This tells Laravel to use 'uuid' instead of 'id' in routes
    }

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'two_factor_secret',
        'recovery_codes',
        'identity_verification_eligibility_exists',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'phone_verified_at' => 'datetime',
            'password' => 'hashed',
            'address' => 'encrypted',
            'national_id' => 'encrypted',
            'recovery_codes' => 'array',
            'two_factor_enabled' => 'boolean',
            'two_factor_confirmed_at' => 'datetime',
            'deletion_requested_at' => 'datetime',
            'deletion_scheduled_for' => 'datetime',
            'marketing_notifications_opt_in' => 'boolean',
            'marketing_notifications_consented_at' => 'datetime',
            'notification_preferences' => 'array',
        ];
    }

    /**
     * True when the user has an active deletion request in flight
     * (both timestamps are always set/cleared together — checking
     * one is a defensive-check safety net).
     *
     * Read by `EnsureAccountNotPendingDeletion` on every authenticated
     * request and by `HardDeleteExpiredAccountsJob` before hard-
     * deleting rows.
     */
    public function hasPendingDeletion(): bool
    {
        return $this->deletion_requested_at !== null
            && $this->deletion_scheduled_for !== null;
    }

    /**
     * Hash the specified fields
     *
     * @param  array<string>  $fields
     * @return void
     */
    public function handleHashing(array $fields, bool $checkDirty = false)
    {
        foreach ($fields as $original => $hashed) {
            if ($checkDirty && ! $this->isDirty($original)) {
                continue;
            }
            if (! empty($this->{$original})) {
                $this->{$hashed} = StrService::hash($this->{$original});
            }
        }
    }

    /**
     * Get the verifications that this user has received
     *
     * @return HasMany
     */
    public function verifiers()
    {
        return $this->hasMany(UserVerification::class, 'user_id', 'id');
    }

    public function activeVerifiers()
    {
        return $this->verifiers()->whereNull('cancelled_at');
    }

    /**
     * Get the verifications that this user has made
     *
     * @return HasMany
     */
    public function verifications()
    {
        return $this->hasMany(UserVerification::class, 'verifier_id', 'id');
    }

    /**
     * Get the polls that this user has created
     *
     * @return HasMany
     */
    public function polls()
    {
        return $this->hasMany(Poll::class, 'created_by', 'id');
    }

    /**
     * Reusable audience lists this user has created (mixed
     * email + national_id identifiers). Attached to a poll via
     * `polls.audience_id` to delegate the allow-list to a saved
     * list instead of re-pasting the same identifiers each time.
     */
    public function audiences()
    {
        return $this->hasMany(Audience::class);
    }

    /**
     * Get the feature requests that this user has created. Mirrors
     * `polls()` — same `created_by` foreign-key convention.
     *
     * @return HasMany
     */
    public function featureRequests()
    {
        return $this->hasMany(FeatureRequest::class, 'created_by', 'id');
    }

    /**
     * Get the votes that this user has cast
     *
     * @return HasMany
     */
    public function votes()
    {
        return $this->hasMany(PollVote::class, 'user_id', 'id');
    }

    /**
     * Get the reactions that this user has made
     *
     * @return HasMany
     */
    public function reactions()
    {
        return $this->hasMany(PollReaction::class);
    }

    /**
     * Get the profile update that this user has made
     *
     * @return HasMany
     */
    public function profileUpdates()
    {
        return $this->hasMany(ProfileUpdate::class);
    }

    /**
     * Registered Expo push devices for this user. One row per
     * device the user has signed in on. Hard-deleted via cascade when
     * the user is deleted (see migration's `cascadeOnDelete`).
     *
     * @return HasMany<Device, $this>
     */
    public function devices()
    {
        return $this->hasMany(Device::class);
    }

    /**
     * Filament admin-panel access gate. Called on every request to
     * `https://admin.e-syrians.com/…` — returning false 403s the
     * user before Filament renders anything.
     *
     * Only Spatie's `admin` role can log in. The role is provisioned
     * by `Database\Seeders\RolesPermissionsSeeder`; assign it to a
     * user with `User::find($id)->assignRole('admin')` (tinker).
     *
     * The `$panel` parameter is unused today because we only have one
     * panel (`admin`) — if we ever add a second (e.g. a moderator
     * panel with narrower access), branch on `$panel->getId()` here.
     */
    public function canAccessPanel(Panel $panel): bool
    {
        return $this->hasRole('admin');
    }

    /**
     * Get the profile update that this user has made
     *
     * @return int
     */
    public function getTotalUpdatesCount(string $changeType)
    {
        return $this->profileUpdates()->where(
            'change_type',
            $changeType
        )->count();
    }

    public function getAddressUpdatesCount()
    {
        return $this->profileUpdates()
            ->where('change_type', ProfileChangeTypeEnum::Address->value)
            ->where('created_at', '>=', now()->subYear())
            ->count();
    }

    /**
     * Count of religion changes in the last 365 days. Used by
     * ProfileService::updateCensusData to enforce
     * `verification.religion_updates_limit` — polls can target by
     * religious_affiliation so we cap how often a user can flip
     * to prevent just-in-time switching for poll eligibility.
     *
     * @return int
     */
    public function getReligionUpdatesCount()
    {
        return $this->profileUpdates()
            ->where('change_type', ProfileChangeTypeEnum::Religion->value)
            ->where('created_at', '>=', now()->subYear())
            ->count();
    }

    public function hasTwoFactorEnabled(): bool
    {
        return $this->two_factor_enabled && $this->two_factor_confirmed_at !== null;
    }

    /** Participation uses community status only. Never substitute an approved ID check. */
    public function isCommunityVerified(): bool
    {
        return (bool) $this->verified_at;
    }

    /** @return HasMany<IdentityVerificationCredit, $this> */
    public function approvedIdentityChecks(): HasMany
    {
        return $this->hasMany(IdentityVerificationCredit::class, 'owner_id')
            ->where('status', 'approved')
            ->whereNotNull('provider_session_id');
    }

    /** @return HasMany<IdentityVerificationAttempt, $this> */
    public function identityVerificationAttempts(): HasMany
    {
        return $this->hasMany(IdentityVerificationAttempt::class);
    }

    /** @return HasOne<IdentityVerificationBinding, $this> */
    public function identityVerificationBinding(): HasOne
    {
        return $this->hasOne(IdentityVerificationBinding::class);
    }

    /**
     * The fields that count toward "profile completeness". Mirrors the
     * web BFF's calculation in `e-syrians-app/src/app/api/account/overview/route.ts`
     * so the percentage is consistent across web and mobile consumers.
     *
     * Adding / removing a field here is a versioning concern — clients
     * will see the percentage shift on their next request. Bump
     * cautiously and announce in release notes.
     *
     * @var array<int, string>
     */
    public const PROFILE_COMPLETENESS_FIELDS = [
        'name',
        'surname',
        'gender',
        'birth_date',
        'hometown',
        'ethnicity',
        'religious_affiliation',
        'country',
        'province',
        'avatar',
        'national_id',
        'education_level',
        'source_of_income',
        'health_status',
        'languages',
    ];

    /**
     * Compute the user's profile completeness as a `{filled, total, percentage}`
     * trio. Intended for serialization on `UserResource` so consumers
     * (web account dashboard, mobile profile-completion ring, "Complete
     * your profile" CTA) all read the same numbers.
     *
     * A field counts as "filled" when its value is truthy under PHP's
     * loose-truthiness rules — non-empty strings, non-zero numbers, etc.
     * Mirrors the web BFF's `if (profile[field])` check exactly.
     *
     * @return array{filled: int, total: int, percentage: int}
     */
    public function getProfileCompleteness(): array
    {
        $total = count(self::PROFILE_COMPLETENESS_FIELDS);
        $filled = 0;

        foreach (self::PROFILE_COMPLETENESS_FIELDS as $field) {
            if (! empty($this->{$field})) {
                $filled++;
            }
        }

        // `$total` is `count(self::PROFILE_COMPLETENESS_FIELDS)` — a
        // class constant array with 15 entries — so it's always > 0.
        // The previous defensive `$total > 0 ? … : 0` was dead code
        // and phpstan flagged it as `greater.alwaysTrue`. Keep the
        // explicit float cast on `$filled` to silence integer-divide
        // warnings under strict types.
        return [
            'filled' => $filled,
            'total' => $total,
            'percentage' => (int) round(((float) $filled / $total) * 100),
        ];
    }

    /**
     * Reset the user's profile verification
     */
    public function markAsUnverified()
    {
        $this->verified_at = null;
        $this->save();
    }

    public function canVerify(): array
    {
        // 1. check if user is not banned
        if ($this->marked_as_fake_at) {
            return [false, 'your_account_is_banned'];
        }
        // 2. check if user is verified
        if (! $this->isCommunityVerified()) {
            return [false, 'you_are_not_verified'];
        }
        // 3. check the user verifications status
        // Both counts are ACTIVE-only — cancelled rows must release
        // the quota slot they took, otherwise the UI and the cap
        // disagree: UserResource exposes `verifications_made_count`
        // as active-only, so a user who cancels would see 4/25
        // remaining on screen but `canVerify()` would still reject
        // their next attempt with `you_have_reached_the_maximum...`.
        $receivedVerifications = $this->activeVerifiers()->count();
        $givenVerifications = $this->verifications()->whereNull('cancelled_at')->count();
        $threshold = config('e-syrians.verification');
        // A. If the user exceeded the maximum number of verifications allowed
        if ($givenVerifications >= $threshold['max']) {
            return [false, 'you_have_reached_the_maximum_verifications'];
        }
        // B. If the user is not of the first registrants
        if ($this->verification_reason !== 'first_registrant') {
            // B. If user A does not have enough verifications
            if ($receivedVerifications < $threshold['min']) {
                return [false, 'you_do_not_have_enough_verifications'];
            }
            // C. If the difference between verifiers and number of verifications is less than the threshold
            if ($receivedVerifications - $givenVerifications < $threshold['diff']) {
                return [false, 'you_have_made_a_lot_of_verifications'];
            }
        }

        return [true, ''];
    }

    public function hasAnsweredPoll(int $pollId): bool
    {
        return $this->votes()->where('poll_id', $pollId)->exists();
    }

    public function isInAudience(Poll $poll): array
    {
        if ($poll->retained_audience !== null) {
            return $poll->matchesRetainedAudience($this) ? [true, []] : [false, ['not_in_allowed_voters']];
        }

        // Reusable audience list — short-circuits every demographic
        // rule. When a poll references a saved Audience the whole
        // gate becomes "is the caller's email or national_id in the
        // entries table". We delegate to AudienceService because it
        // owns the hashed-lookup logic and knows how to handle
        // soft-deleted audiences (returns false, not throws).
        if ($poll->audience_id !== null) {
            /** @var AudienceServiceContract $svc */
            $svc = resolve(AudienceServiceContract::class);
            $isMember = $svc->isUserInAudience((int) $poll->audience_id, $this);

            return $isMember ? [true, []] : [false, ['not_in_allowed_voters']];
        }

        if (! $poll->relationLoaded('audienceRules')) {
            $poll->load('audienceRules');
        }

        $rules = $poll->audienceRules;
        $failures = [];

        // Legacy safety: already-existing `allowed_voter` rows still
        // restrict voting, even though new API requests can no longer
        // create this rule type. Removing this before data cleanup
        // would accidentally open old restricted polls.
        $allowedVoters = $rules->where('criterion', 'allowed_voter')->pluck('value')->all();
        if (count($allowedVoters) > 0) {
            $allowed = array_map('strtolower', $allowedVoters);
            $emailMatch = $this->email && in_array(strtolower($this->email), $allowed);
            $nationalIdMatch = $this->national_id && in_array(strtolower($this->national_id), $allowed);

            if (! $emailMatch && ! $nationalIdMatch) {
                return [false, ['not_in_allowed_voters']];
            }

            return [true, []];
        }

        // Age check
        $ageMin = $rules->where('criterion', 'age_min')->first()?->value;
        $ageMax = $rules->where('criterion', 'age_max')->first()?->value;

        if ($ageMin !== null || $ageMax !== null) {
            if (! $this->birth_date) {
                $failures[] = 'birth_date_missing';
            } else {
                $age = Date::parse($this->birth_date)->diffInYears(now());

                if ($ageMin !== null && $age < (int) $ageMin) {
                    $failures[] = 'age_min';
                }

                if ($ageMax !== null && $age > (int) $ageMax) {
                    $failures[] = 'age_max';
                }
            }
        }

        // Criteria checks
        $criteria = ['country', 'religious_affiliation', 'hometown', 'gender', 'ethnicity', 'province'];
        foreach ($criteria as $criterion) {
            $values = $rules->where('criterion', $criterion)->pluck('value')->all();
            if (count($values) > 0) {
                if (! $this->{$criterion}) {
                    $failures[] = $criterion . '_missing';
                } elseif (! in_array($this->{$criterion}, $values)) {
                    $failures[] = $criterion;
                }
            }
        }

        return [count($failures) === 0, $failures];
    }
}

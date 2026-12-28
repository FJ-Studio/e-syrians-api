<?php

declare(strict_types=1);

namespace App\Models;

use LogicException;
use Illuminate\Support\Str;
use Illuminate\Support\Carbon;
use Illuminate\Database\Eloquent\Model;
use App\Enums\IdentityVerificationEvidenceStatus;
use Illuminate\Database\Eloquent\Relations\HasOne;
use App\Enums\IdentityVerificationProviderDecision;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Enums\IdentityVerificationExpiryMetadataStatus;

/**
 * @property int $id
 * @property string $uuid
 * @property int $user_id
 * @property int $credit_id
 * @property string $provider
 * @property string $environment
 * @property ?string $provider_session_id
 * @property ?string $workflow_id
 * @property ?string $application_id
 * @property ?string $provider_status
 * @property ?Carbon $consented_at
 * @property ?Carbon $session_creation_started_at
 * @property ?Carbon $provider_updated_at
 * @property ?Carbon $last_synced_at
 * @property ?Carbon $approved_at
 * @property ?Carbon $provider_expires_at
 * @property ?Carbon $document_expires_on
 * @property ?Carbon $reconciliation_due_at
 * @property ?string $reconciliation_lease_token
 * @property ?Carbon $reconciliation_lease_expires_at
 * @property int $reconciliation_failures
 * @property ?string $reconciliation_last_error_code
 * @property ?string $document_expiry_node_id
 * @property ?IdentityVerificationExpiryMetadataStatus $provider_expiry_metadata_status
 * @property ?IdentityVerificationExpiryMetadataStatus $document_expiry_metadata_status
 * @property ?array<array-key, mixed> $verified_identity
 * @property ?string $identity_document_node_id
 * @property ?IdentityVerificationEvidenceStatus $identity_evidence_status
 * @property int $decision_revision
 * @property ?int $identity_evidence_revision
 */
class IdentityVerificationAttempt extends Model
{
    protected $guarded = ['id'];

    // Explicit allowlist also excludes private data when relations are eager-loaded.
    protected $visible = ['provider_status', 'provider_updated_at', 'last_synced_at', 'approved_at', 'provider_expires_at', 'document_expires_on', 'created_at', 'updated_at'];

    protected $attributes = ['provider' => 'didit', 'environment' => 'live'];

    protected function casts(): array
    {
        return [
            'consented_at' => 'datetime',
            'session_creation_started_at' => 'datetime',
            'provider_updated_at' => 'datetime',
            'last_synced_at' => 'datetime',
            'approved_at' => 'datetime',
            'provider_expires_at' => 'datetime',
            'document_expires_on' => 'date',
            'reconciliation_due_at' => 'datetime',
            'reconciliation_lease_expires_at' => 'datetime',
            'reconciliation_failures' => 'integer',
            'provider_expiry_metadata_status' => IdentityVerificationExpiryMetadataStatus::class,
            'document_expiry_metadata_status' => IdentityVerificationExpiryMetadataStatus::class,
            'verified_identity' => 'encrypted:array',
            'identity_evidence_status' => IdentityVerificationEvidenceStatus::class,
            'decision_revision' => 'integer',
            'identity_evidence_revision' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $attempt): void {
            $attempt->uuid ??= (string) Str::uuid();
        });

        static::saving(function (self $attempt): void {
            if ($attempt->provider !== 'didit' || $attempt->environment !== 'live') {
                throw new LogicException('Live verification attempts require Didit live sessions.');
            }

            if (! $attempt->exists || $attempt->isDirty(['user_id', 'credit_id'])) {
                $credit = IdentityVerificationCredit::query()->find($attempt->credit_id);
                if ($credit === null || $credit->owner_id !== $attempt->user_id) {
                    throw new LogicException('The verification credit must belong to the attempt account.');
                }
            }

            foreach (['uuid', 'user_id', 'credit_id', 'provider', 'environment', 'provider_session_id', 'workflow_id', 'application_id', 'document_expiry_node_id', 'identity_document_node_id'] as $field) {
                if ($attempt->exists && $attempt->getRawOriginal($field) !== null && $attempt->isDirty($field)) {
                    throw new LogicException('Verification attempt ownership and provider references cannot be reassigned.');
                }
            }

            // Only the minimal claims reserved for matching, never a complete provider report.
            $identity = $attempt->verified_identity;
            if ($identity !== null && (array_diff(array_keys($identity), ['given_names', 'family_name', 'birth_date']) !== []
                || array_any($identity, static fn (mixed $value): bool => $value !== null && ! is_string($value)))) {
                throw new LogicException('Only minimal verified identity claims may be stored.');
            }
        });
    }

    // Provider-only interpretation. This does not evaluate account eligibility,
    // select an attempt, update a binding, or claim the profile has been matched.
    public function providerDecision(): IdentityVerificationProviderDecision
    {
        return IdentityVerificationProviderDecision::fromStatus($this->provider_status, $this->approved_at !== null);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<IdentityVerificationCredit, $this> */
    public function credit(): BelongsTo
    {
        return $this->belongsTo(IdentityVerificationCredit::class);
    }

    /** @return HasMany<IdentityVerificationStatusChange, $this> */
    public function statusChanges(): HasMany
    {
        return $this->hasMany(IdentityVerificationStatusChange::class, 'attempt_id')->oldest('observed_at')->orderBy('id');
    }

    /** @return HasOne<IdentityVerificationBinding, $this> */
    public function selectedBinding(): HasOne
    {
        return $this->hasOne(IdentityVerificationBinding::class, 'attempt_id');
    }

    /** @return HasMany<DiditWebhookEvent, $this> */
    public function webhookEvents(): HasMany
    {
        return $this->hasMany(DiditWebhookEvent::class, 'attempt_id');
    }
}

<?php

namespace App\Models;

use App\Enums\MeetingSource;
use App\Enums\MeetingStatus;
use App\Services\PM\IdentityResolverService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class ClientMeeting extends Model
{
    use HasFactory;

    protected $fillable = [
        'client_id',
        'project_key',
        'google_calendar_id',
        'google_event_id',
        'google_ical_uid',
        'scanned_by_user_id',
        'title',
        'meeting_start_at',
        'meeting_end_at',
        'timezone',
        'internal_owner_id',
        'external_attendees',
        'internal_attendees',
        'status',
        'source',
        'metadata',
        'visibility_classification',
        'is_customer_visible',
    ];

    protected $casts = [
        'status' => MeetingStatus::class,
        'source' => MeetingSource::class,
        'external_attendees' => 'array',
        'internal_attendees' => 'array',
        'metadata' => 'array',
        'meeting_start_at' => 'datetime',
        'meeting_end_at' => 'datetime',
        'is_customer_visible' => 'boolean',
    ];

    // ── Auto-update status when client is mapped ────────────────────────

    protected static function booted(): void
    {
        static::saving(function (ClientMeeting $meeting) {
            if ($meeting->isDirty('client_id')
                && $meeting->client_id !== null
                && $meeting->status === MeetingStatus::NeedsMapping
            ) {
                $meeting->status = MeetingStatus::Detected;
            }
        });
    }

    // ── Relationships ────────────────────────────────────────────────────

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'internal_owner_id');
    }

    public function internalOwner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'internal_owner_id');
    }

    public function scannedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'scanned_by_user_id');
    }

    public function prep(): HasOne
    {
        return $this->hasOne(MeetingPrep::class);
    }

    public function followUp(): HasOne
    {
        return $this->hasOne(MeetingFollowUp::class);
    }

    public function actionItems(): HasMany
    {
        return $this->hasMany(MeetingActionItem::class);
    }

    // ── Scopes ───────────────────────────────────────────────────────────

    public function scopeUpcoming(Builder $query): Builder
    {
        return $query->where('meeting_start_at', '>', now());
    }

    public function scopeOwnedBy(Builder $query, User $user): Builder
    {
        return $query->where('internal_owner_id', $user->id);
    }

    /**
     * Check if this meeting was organized by an external client or third party.
     */
    public function isOrganizedByExternalParty(): bool
    {
        $organizerEmail = strtolower(trim($this->metadata['organizer_email'] ?? ''));
        $creatorEmail = strtolower(trim($this->metadata['creator_email'] ?? ''));

        // If organizer is a group/resource calendar, determine the real organizer from creator
        if (str_ends_with($organizerEmail, '@group.calendar.google.com') || str_ends_with($organizerEmail, '@resource.calendar.google.com')) {
            $effectiveEmail = $creatorEmail;
        } else {
            $effectiveEmail = $organizerEmail ?: $creatorEmail;
        }

        if (empty($effectiveEmail)) {
            return false;
        }

        // If effective organizer matches any internal user
        $isInternalUser = User::whereRaw('LOWER(email) = ?', [$effectiveEmail])->exists();
        if ($isInternalUser) {
            return false;
        }

        // If effective organizer has company domain
        $companyDomains = config('meeting_agent.calendar.company_domains', ['technopath.co', 'technopath.com.au']);
        $companyDomains[] = 'technopath.ai';
        $domain = substr(strrchr($effectiveEmail, '@'), 1);
        if ($domain && in_array(strtolower($domain), array_map('strtolower', $companyDomains), true)) {
            return false;
        }

        // Google calendar group resources are internal room/calendar artifacts
        if (str_ends_with($effectiveEmail, '@group.calendar.google.com') || str_ends_with($effectiveEmail, '@resource.calendar.google.com')) {
            return false;
        }

        return true;
    }

    /**
     * Scope query to meetings where the user is either the owner or the creator/organizer.
     * Strictly excludes meetings where the user is merely an invited attendee.
     * For meetings organized by external clients or assigned to a Project Lead,
     * ownership is attributed strictly to the internal_owner_id.
     */
    public function scopeOwnedOrCreatedBy(Builder $query, User $user): Builder
    {
        $effectiveUser = IdentityResolverService::resolveEffectiveUser($user);

        $userIds = array_values(array_unique(array_filter([$user->id, $effectiveUser->id])));
        if (in_array($effectiveUser->id, [2, 6], true)) {
            $userIds = array_values(array_unique(array_merge($userIds, [2, 6])));
        } elseif (in_array($effectiveUser->id, [4, 7], true)) {
            $userIds = array_values(array_unique(array_merge($userIds, [4, 7])));
        } elseif ($effectiveUser->id === 3) {
            $userIds = array_values(array_unique(array_merge($userIds, [3])));
        }

        $userEmails = array_values(array_unique(array_filter([
            strtolower(trim($user->email ?? '')),
            strtolower(trim($effectiveUser->email ?? '')),
        ])));

        if (in_array($effectiveUser->id, [2, 6], true)) {
            $userEmails = array_values(array_unique(array_merge($userEmails, ['jp@technopath.co', 'jeanpaulhanna@gmail.com'])));
        } elseif ($effectiveUser->id === 3) {
            $userEmails = array_values(array_unique(array_merge($userEmails, ['donia@technopath.co', 'doniaakhaled@gmail.com'])));
        } elseif (in_array($effectiveUser->id, [4, 7], true)) {
            $userEmails = array_values(array_unique(array_merge($userEmails, ['nour@technopath.co', 'nour@technopath.ai', 'nour.ayman91@gmail.com'])));
        }

        return $query->where(function (Builder $q) use ($userIds, $userEmails) {
            // 1. User is the assigned internal owner (e.g. Project Lead)
            $q->whereIn('internal_owner_id', $userIds);

            // 2. User is the organizer or creator of the meeting,
            // PROVIDED the meeting does NOT have an assigned internal owner belonging to another user
            // and was NOT organized by an external client
            $q->orWhere(function (Builder $sub) use ($userEmails, $userIds) {
                $sub->where(function (Builder $ownerCheck) use ($userIds) {
                    $ownerCheck->whereNull('internal_owner_id')
                        ->orWhereIn('internal_owner_id', $userIds);
                })->where(function (Builder $matchRole) use ($userEmails) {
                    $matchRole->where(function (Builder $organizerMatch) use ($userEmails) {
                        foreach ($userEmails as $email) {
                            if (! empty($email)) {
                                $emailLower = strtolower(trim($email));
                                $organizerMatch->orWhere('metadata->organizer_email', $emailLower)
                                    ->orWhere('metadata->organizer_email', $email);
                            }
                        }
                    })->orWhere(function (Builder $creatorMatch) use ($userEmails) {
                        foreach ($userEmails as $email) {
                            if (! empty($email)) {
                                $emailLower = strtolower(trim($email));
                                $creatorMatch->orWhere(function (Builder $cSub) use ($emailLower, $email) {
                                    $cSub->where(function (Builder $emailCheck) use ($emailLower, $email) {
                                        $emailCheck->where('metadata->creator_email', $emailLower)
                                            ->orWhere('metadata->creator_email', $email);
                                    })->where(function (Builder $notExternal) {
                                        $notExternal->whereNull('metadata->organizer_email')
                                            ->orWhere('metadata->organizer_email', '')
                                            ->orWhere('metadata->is_external_organizer', false)
                                            ->orWhere('metadata->organizer_email', 'like', '%@technopath.co')
                                            ->orWhere('metadata->organizer_email', 'like', '%@technopath.ai')
                                            ->orWhere('metadata->organizer_email', 'like', '%@technopath.com.au')
                                            ->orWhere('metadata->organizer_email', 'like', '%@group.calendar.google.com');
                                    });
                                });
                            }
                        }
                    });
                });
            });
        });
    }

    public function scopeForClient(Builder $query, int $clientId): Builder
    {
        return $query->where('client_id', $clientId);
    }

    /**
     * Check whether the meeting carries a restricted private/confidential classification.
     */
    public function isRestrictedPrivateClassification(): bool
    {
        $classification = strtolower(trim((string) ($this->visibility_classification ?? '')));

        return in_array($classification, ['private', 'confidential'], true);
    }

    /**
     * Verify that an internal staff user is explicitly listed in `internal_attendees`
     * by normalized email address. Never inspects `external_attendees` or `scanned_by_user_id`.
     */
    public function hasVerifiedInternalParticipant(User $user): bool
    {
        if (! $user->isInternalStaff()) {
            return false;
        }

        $targetEmail = strtolower(trim((string) ($user->email ?? '')));
        if ($targetEmail === '') {
            return false;
        }

        foreach ((array) ($this->internal_attendees ?? []) as $attendee) {
            $email = is_array($attendee)
                ? strtolower(trim((string) ($attendee['email'] ?? '')))
                : (is_string($attendee) ? strtolower(trim($attendee)) : '');

            if ($email !== '' && $email === $targetEmail) {
                return true;
            }
        }

        return false;
    }

    /**
     * Reusable meeting read-visibility check shared across policies, Filament resources, and widgets:
     * 1. Super Admin has full visibility.
     * 2. Meeting owner (`internal_owner_id`, internal staff) has visibility (never `scanned_by_user_id`).
     * 3. Assigned customer meetings (`client_id IS NOT NULL`) with `meetings.view` for that customer
     *    (excluding private/confidential records and respecting customer visibility for external users).
     * 4. Verified internal participants (`internal_attendees`) on unmapped non-private internal meetings (`client_id IS NULL`).
     */
    public function isVisibleTo(User $user): bool
    {
        if ($user->isSuperAdmin()) {
            return true;
        }

        if ($this->internal_owner_id !== null && (int) $this->internal_owner_id === (int) $user->id) {
            return true;
        }

        if (! $user->hasPermission('meetings.view') && ! $user->hasPermission('meetings.view_any')) {
            return false;
        }

        if ($this->isRestrictedPrivateClassification()) {
            return false;
        }

        if ($this->client_id !== null) {
            $clientId = (int) $this->client_id;
            $assignedClientIds = $user->getAssignedClientIds();
            $isAssigned = in_array('*', $assignedClientIds, true)
                || in_array($clientId, array_map('intval', $assignedClientIds), true);

            if (! $isAssigned || ! $user->hasPermission('meetings.view', $clientId)) {
                return false;
            }

            if (! $user->isInternalStaff()) {
                $classification = strtolower(trim((string) ($this->visibility_classification ?? '')));
                if ($classification === 'internal_only') {
                    return false;
                }
            }

            return true;
        }

        if (! $user->isInternalStaff()) {
            return false;
        }

        $classification = strtolower(trim((string) ($this->visibility_classification ?? 'internal')));
        if ($classification !== '' && $classification !== 'internal') {
            return false;
        }

        return $this->hasVerifiedInternalParticipant($user);
    }

    /**
     * Query-level equivalent of `isVisibleTo()` so Filament tables, tabs, widgets, and route binding
     * enforce identical isolation rules.
     */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if ($user->isSuperAdmin()) {
            return $query;
        }

        $hasViewPermission = $user->hasPermission('meetings.view') || $user->hasPermission('meetings.view_any');
        $isInternal = $user->isInternalStaff();

        $permittedClientIds = [];
        if ($hasViewPermission) {
            $assignedRaw = array_diff($user->getAssignedClientIds(), ['*']);
            $permittedClientIds = array_values(array_filter(
                array_unique(array_map('intval', $assignedRaw)),
                static fn (int $cid): bool => $cid > 0 && $user->hasPermission('meetings.view', $cid),
            ));
        }

        $userEmail = ($hasViewPermission && $isInternal) ? strtolower(trim((string) ($user->email ?? ''))) : '';
        $driver = $query->getConnection()->getDriverName();

        return $query->where(function (Builder $q) use ($user, $isInternal, $permittedClientIds, $userEmail, $driver): void {
            // 1. Explicit owner visibility (never scanned_by_user_id)
            $q->where('internal_owner_id', $user->id);

            // 2. Assigned customer visibility (respecting meetings.view and non-private classifications)
            if ($permittedClientIds !== []) {
                $q->orWhere(function (Builder $clientQ) use ($permittedClientIds, $isInternal): void {
                    $clientQ->whereIn('client_id', $permittedClientIds)
                        ->where(function (Builder $visQ) use ($isInternal): void {
                            $visQ->whereNull('visibility_classification')
                                ->orWhereRaw(
                                    $isInternal
                                        ? "LOWER(visibility_classification) NOT IN ('private', 'confidential')"
                                        : "LOWER(visibility_classification) NOT IN ('private', 'confidential', 'internal_only')"
                                );
                        });
                });
            }

            // 3. Verified internal participant on unmapped non-private internal meetings
            if ($isInternal && $userEmail !== '') {
                $q->orWhere(function (Builder $partQ) use ($userEmail, $driver): void {
                    $partQ->whereNull('client_id')
                        ->where(function (Builder $visQ): void {
                            $visQ->whereNull('visibility_classification')
                                ->orWhereRaw("LOWER(visibility_classification) = 'internal'");
                        });

                    if ($driver === 'sqlite') {
                        $partQ->whereRaw(
                            "internal_attendees IS NOT NULL AND json_valid(internal_attendees) AND EXISTS (
                                SELECT 1 FROM json_each(client_meetings.internal_attendees)
                                WHERE LOWER(TRIM(COALESCE(
                                    CASE WHEN json_each.type = 'object' THEN json_extract(json_each.value, '$.email')
                                         WHEN json_each.type = 'text' THEN json_each.value
                                         ELSE NULL END,
                                    ''
                                ))) = ?
                            )",
                            [$userEmail]
                        );
                    } else {
                        $partQ->whereRaw(
                            "internal_attendees IS NOT NULL AND JSON_VALID(internal_attendees) AND (
                                JSON_CONTAINS(CAST(LOWER(CAST(internal_attendees AS CHAR)) AS JSON), JSON_OBJECT('email', ?))
                                OR JSON_CONTAINS(CAST(LOWER(CAST(internal_attendees AS CHAR)) AS JSON), JSON_QUOTE(?))
                            )",
                            [$userEmail, $userEmail]
                        );
                    }
                });
            }
        });
    }
}

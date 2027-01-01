<?php

namespace Escalated\Laravel\Models;

use Escalated\Laravel\Concerns\UsesEscalatedConnection;
use Escalated\Laravel\Contracts\Ticketable;
use Escalated\Laravel\Database\Factories\TicketFactory;
use Escalated\Laravel\Enums\ActivityType;
use Escalated\Laravel\Enums\TicketChannel;
use Escalated\Laravel\Enums\TicketPriority;
use Escalated\Laravel\Enums\TicketStatus;
use Escalated\Laravel\Escalated;
use Escalated\Laravel\Events;
use Escalated\Laravel\Listeners\SendNewTicketNotifications;
use Escalated\Laravel\Services\GuestEmailVerification;
use Escalated\Laravel\Services\TicketReads;
use Escalated\Laravel\Services\TicketSubjectResolver;
use Escalated\Laravel\Services\TicketSubjectService;
use Escalated\Laravel\Support\RequiredDepartment;
use Escalated\Laravel\Support\TicketAccounts;
use Escalated\Laravel\Tenancy\TenantContext;
use Escalated\Laravel\Tenancy\TenantReferences;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class Ticket extends Model
{
    use HasFactory, SoftDeletes, UsesEscalatedConnection;

    public const TYPES = ['question', 'problem', 'incident', 'task'];

    /** Aggregate creators dispatch only after related records have committed. */
    public bool $deferCreatedEvent = false;

    /** Depth of {@see withoutUpdatedEvent()} calls in progress. */
    protected static int $quietUpdatedDepth = 0;

    /** Reason handed to TicketEscalated by {@see withEscalationReason()}. */
    protected static ?string $pendingEscalationReason = null;

    /** Whether markEscalated() consumed the pending reason. */
    protected static bool $escalationReasonConsumed = false;

    protected $guarded = ['id'];

    // Creation listeners run before database defaults are reloaded.
    protected $attributes = ['ticket_type' => 'question'];

    protected $hidden = ['guest_token', 'guest_access_hash', 'guest_verified_email'];

    protected $appends = [
        'requester_name',
        'requester_email',
        'last_reply_at',
        'last_reply_author',
        'is_live_chat',
        'is_snoozed',
    ];

    protected $dispatchesEvents = [
        'updated' => Events\TicketUpdated::class,
    ];

    protected static function boot(): void
    {
        parent::boot();

        static::addGlobalScope(new Scopes\TicketVisibilityScope);

        static::saving(function (self $ticket) {
            if (($ticket->account_type !== null || $ticket->account_id !== null)
                && TicketAccounts::identity(['type' => $ticket->account_type, 'id' => $ticket->account_id]) === null) {
                throw new \InvalidArgumentException('Ticket accounts require both a non-empty type and identity.');
            }
        });

        static::creating(function (self $ticket) {
            if (config('escalated.accounts.enabled', false) && $ticket->account_type === null && $ticket->account_id === null
                && ($account = TicketAccounts::resolve($ticket->requester))) {
                $ticket->account()->associate($account);
            }
            RequiredDepartment::apply($ticket);

            if (empty($ticket->reference)) {
                $ticket->reference = 'TEMP-'.Str::uuid()->toString();
            }

            if (empty($ticket->status)) {
                $ticket->status = TicketStatus::Open;
            }

            TicketReads::ticketCreating($ticket);
        });

        // The foreign key cascades too; this also covers SQLite without
        // foreign keys and a package connection separate from the host's.
        static::forceDeleted(fn (self $ticket) => TicketRead::query()->where('ticket_id', $ticket->getKey())->delete());

        static::created(function (self $ticket) {
            // Generate the final reference from the primary key, then dispatch TicketCreated
            // so listeners always receive the real reference (not TEMP-).
            if (Str::startsWith($ticket->reference, 'TEMP-')) {
                $ticket->updateQuietly([
                    'reference' => $ticket->generateReference(),
                ]);
            }

            if (! $ticket->deferCreatedEvent) {
                Events\TicketCreated::dispatch($ticket);
            }
        });

        // A live chat mutes its new-ticket email. Leaving Live for anything
        // but resolved or closed (an unanswered chat turned into a ticket)
        // makes it an email ticket, so the requester gets that email now.
        // Nothing moves a ticket back to Live, so this happens once.
        static::updated(function (self $ticket) {
            if ($ticket->channel === TicketChannel::Chat && $ticket->wasChanged('status')
                && $ticket->getOriginal('status') === TicketStatus::Live && $ticket->status->isOpen()) {
                $ticket->runAfterCommit(fn (self $current) => app(SendNewTicketNotifications::class)->afterLiveChat($current));
            }
        });
    }

    public function getRouteKeyName(): string
    {
        return 'reference';
    }

    /**
     * Run internal bookkeeping writes (SLA deadlines and the like) without
     * dispatching TicketUpdated, which means "ticket details changed" to
     * webhooks and ticket.updated workflows. Other model events still fire.
     */
    public static function withoutUpdatedEvent(callable $callback): mixed
    {
        static::$quietUpdatedDepth++;

        try {
            return $callback();
        } finally {
            static::$quietUpdatedDepth--;
        }
    }

    protected function fireCustomModelEvent($event, $method)
    {
        if ($event === 'updated' && static::$quietUpdatedDepth > 0) {
            return null;
        }

        return parent::fireCustomModelEvent($event, $method);
    }

    /**
     * Escalate inside the callback with this reason on TicketEscalated.
     * Returns whether TicketEscalated was dispatched locally (it is not when
     * a remote driver performs the transition).
     */
    public static function withEscalationReason(?string $reason, callable $callback): bool
    {
        [$previousReason, $previousConsumed] = [static::$pendingEscalationReason, static::$escalationReasonConsumed];
        static::$pendingEscalationReason = $reason;
        static::$escalationReasonConsumed = false;

        try {
            $callback();

            return static::$escalationReasonConsumed;
        } finally {
            static::$pendingEscalationReason = $previousReason;
            static::$escalationReasonConsumed = $previousConsumed;
        }
    }

    public function dispatchCreatedAfterCommit(): void
    {
        $this->runAfterCommit(fn (self $ticket) => Events\TicketCreated::dispatch($ticket));
    }

    /**
     * Run $callback with this ticket freshly loaded once the transaction
     * commits (at once outside one), in the ticket's tenant.
     */
    protected function runAfterCommit(callable $callback): void
    {
        $tenant = app(TenantContext::class)->enabled() ? (string) $this->tenant_id : null;
        $id = $this->getKey();
        $connection = $this->getConnectionName();
        $this->getConnection()->afterCommit(static function () use ($tenant, $id, $connection, $callback) {
            $dispatch = static function () use ($id, $connection, $callback) {
                if ($ticket = static::on($connection)->find($id)) {
                    $callback($ticket);
                }
            };
            if ($tenant !== null) {
                app(TenantContext::class)->run($tenant, $dispatch);
            } else {
                $dispatch();
            }
        });
    }

    protected function casts(): array
    {
        return [
            'status' => TicketStatus::class,
            'priority' => TicketPriority::class,
            'channel' => TicketChannel::class,
            'metadata' => 'array',
            'chat_ended_at' => 'datetime',
            'chat_metadata' => 'array',
            'first_response_at' => 'datetime',
            'first_response_due_at' => 'datetime',
            'resolution_due_at' => 'datetime',
            'sla_first_response_breached' => 'boolean',
            'sla_resolution_breached' => 'boolean',
            'resolved_at' => 'datetime',
            'closed_at' => 'datetime',
            'snoozed_until' => 'datetime',
            'last_customer_activity_at' => 'datetime',
            'guest_access_expires_at' => 'datetime',
            'guest_email_verified_at' => 'datetime',
        ];
    }

    public function getTable(): string
    {
        return Escalated::table('tickets');
    }

    public function setGuestEmailAttribute(?string $value): void
    {
        $email = $value === null ? null : GuestEmailVerification::email($value);
        if (array_key_exists('guest_email', $this->attributes) && $this->attributes['guest_email'] !== $email) {
            foreach (['guest_token', 'guest_access_hash', 'guest_access_expires_at', 'guest_email_verified_at', 'guest_verified_email'] as $field) {
                $this->attributes[$field] = null;
            }
        }
        $this->attributes['guest_email'] = $email;
    }

    public function requester(): MorphTo
    {
        return $this->morphTo();
    }

    public function account(): MorphTo
    {
        return $this->morphTo();
    }

    public function scopeForAccount($query, Model $account)
    {
        return TicketAccounts::constrain($query, ['type' => $account->getMorphClass(), 'id' => (string) $account->getKey()]);
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'contact_id');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(Escalated::userModel(), 'assigned_to');
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'department_id');
    }

    public function slaPolicy(): BelongsTo
    {
        return $this->belongsTo(SlaPolicy::class, 'sla_policy_id');
    }

    public function replies(): HasMany
    {
        return $this->hasMany(Reply::class, 'ticket_id');
    }

    public function publicReplies(): HasMany
    {
        return $this->replies()->where('is_internal_note', false);
    }

    public function internalNotes(): HasMany
    {
        return $this->replies()->where('is_internal_note', true);
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }

    /**
     * The host-app entities this ticket is about (Project, Customer, …),
     * each resolvable via `$link->subject`.
     */
    public function subjects(): HasMany
    {
        return $this->hasMany(TicketSubjectLink::class, 'ticket_id')->orderBy('position');
    }

    /**
     * Attach a host model as a subject of this ticket (idempotent on the
     * ticket+type+id key). Rejects types outside the configured allowlist when
     * one is set (see config `escalated.ticket_subjects.types`).
     */
    public function attachSubject(Model $subject, ?string $role = null, ?int $position = null): TicketSubjectLink
    {
        $type = $subject->getMorphClass();

        app(TicketSubjectResolver::class)->assertAllowedModel($subject);
        $context = app(TenantContext::class);
        $context->assertOwns($this);
        if ($context->enabled()) {
            app(TenantReferences::class)->assertReference($subject, $subject->getKey());
        }

        $attach = fn () => $this->subjects()->updateOrCreate(
            ['subject_type' => $type, 'subject_id' => (string) $subject->getKey()],
            ['role' => $role, 'position' => $position ?? ($this->subjects()->max('position') + 1)],
        );
        if (! config('escalated.accounts.enabled', false)) {
            return $attach();
        }

        return $this->getConnection()->transaction(function () use ($subject, $attach) {
            // The supplied model has already been authorized. Keep tenancy, but
            // allow trusted creators to fill an account on an unallocated ticket.
            $locked = $this->newQuery()->withoutGlobalScope(Scopes\TicketVisibilityScope::class)
                ->whereKey($this->getKey())->lockForUpdate()->firstOrFail();
            $this->account_type = $locked->account_type;
            $this->account_id = $locked->account_id;
            $this->unsetRelation('account');
            $link = $attach();
            if ($this->account_type === null && $this->account_id === null
                && ($account = TicketAccounts::resolve($subject))) {
                $this->account()->associate($account);
                $this->save();
            }

            return $link;
        });
    }

    /**
     * Detach a host model from this ticket's subjects. Returns the number of
     * links removed (0 or 1).
     */
    public function detachSubject(Model $subject): int
    {
        return $this->subjects()
            ->where('subject_type', $subject->getMorphClass())
            ->where('subject_id', (string) $subject->getKey())
            ->delete();
    }

    /**
     * Replace this ticket's subjects with the given host models, preserving
     * order. Accepts an iterable of Models or [Model, role] pairs.
     */
    public function syncSubjects(iterable $subjects): void
    {
        app(TicketSubjectService::class)->replace($this, $subjects);
    }

    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class, Escalated::table('ticket_tag'), 'ticket_id', 'tag_id');
    }

    public function activities(): HasMany
    {
        return $this->hasMany(TicketActivity::class, 'ticket_id');
    }

    public function latestReply(): HasOne
    {
        // The constraint goes inside ofMany() so it picks the latest public
        // reply. Applied outside, the latest reply of any kind was picked and
        // then discarded when it was a note, leaving no latest reply at all.
        return $this->hasOne(Reply::class, 'ticket_id')
            ->ofMany(['id' => 'max'], fn ($query) => $query->where('is_internal_note', false));
    }

    public function followers(): BelongsToMany
    {
        return $this->belongsToMany(Escalated::userModel(), Escalated::table('ticket_followers'), 'ticket_id', 'user_id')->withTimestamps();
    }

    public function satisfactionRating(): HasOne
    {
        return $this->hasOne(SatisfactionRating::class, 'ticket_id');
    }

    public function sideConversations(): HasMany
    {
        return $this->hasMany(SideConversation::class, 'ticket_id');
    }

    public function chatSession(): HasOne
    {
        return $this->hasOne(ChatSession::class, 'ticket_id');
    }

    public function linksAsParent(): HasMany
    {
        return $this->hasMany(TicketLink::class, 'parent_ticket_id');
    }

    public function linksAsChild(): HasMany
    {
        return $this->hasMany(TicketLink::class, 'child_ticket_id');
    }

    public function mergedInto(): BelongsTo
    {
        return $this->belongsTo(self::class, 'merged_into_id');
    }

    public function pinnedNotes(): HasMany
    {
        return $this->hasMany(Reply::class, 'ticket_id')->where('is_internal_note', true)->where('is_pinned', true);
    }

    public function isFollowedBy(int|string $userId): bool
    {
        // Asked of the pivot rather than through the relation: `where('user_id',
        // ...)` would land on the host's users table, which has no such column,
        // and cannot be joined to the pivot at all once Escalated is on its own
        // connection. The pivot alone answers this, on either arrangement.
        return $this->followers()->newPivotStatement()
            ->where('ticket_id', $this->getKey())
            ->where('user_id', $userId)
            ->exists();
    }

    public function follow(int|string $userId): void
    {
        $this->followers()->syncWithoutDetaching([$userId]);
    }

    public function unfollow(int|string $userId): void
    {
        $this->followers()->detach($userId);
    }

    // Scopes

    public function scopeOpen($query)
    {
        return $query->whereNotIn('status', [TicketStatus::Resolved->value, TicketStatus::Closed->value]);
    }

    public function scopeUnassigned($query)
    {
        return $query->whereNull('assigned_to');
    }

    public function scopeAssignedTo($query, int|string $agentId)
    {
        return $query->where('assigned_to', $agentId);
    }

    public function scopeWithStatus($query, TicketStatus $status)
    {
        return $query->where('status', $status->value);
    }

    public function scopeWithPriority($query, TicketPriority $priority)
    {
        return $query->where('priority', $priority->value);
    }

    public function scopeInDepartment($query, int $departmentId)
    {
        return $query->where('department_id', $departmentId);
    }

    public function scopeWithTicketType($query, string $ticketType)
    {
        return $query->where('ticket_type', $ticketType);
    }

    public function scopeBreachedSla($query)
    {
        return $query->where(function ($q) {
            $q->where('sla_first_response_breached', true)
                ->orWhere('sla_resolution_breached', true);
        });
    }

    public function scopeSearch($query, string $term)
    {
        return $query->where(function ($q) use ($term) {
            $q->where('subject', 'like', "%{$term}%")
                ->orWhere('reference', 'like', "%{$term}%")
                ->orWhere('description', 'like', "%{$term}%")
                ->orWhere('guest_name', 'like', "%{$term}%")
                ->orWhere('guest_email', 'like', "%{$term}%")
                ->orWhere(fn ($rq) => $rq->whereRequesterMatches($term));
        });
    }

    /**
     * Resolve polymorphic requester keys on each requester's own connection.
     * A whereHas subquery would execute against the ticket database, where
     * the host tables do not exist. Keep type and key paired: different host
     * models can legitimately have the same primary key.
     */
    public function scopeWhereRequesterMatches($query, string $term)
    {
        $types = static::query()->whereNotNull('requester_type')
            ->distinct()->pluck('requester_type');

        return $query->where(function ($matches) use ($types, $term) {
            $matches->whereRaw('1 = 0');

            foreach ($types as $type) {
                $class = Relation::getMorphedModel($type) ?? $type;
                $requester = new $class;
                $ids = $requester->newQuery()
                    ->where(fn ($q) => Escalated::applyUserSearch($q, $term))
                    ->pluck($requester->getKeyName())->all();

                $matches->orWhere(fn ($q) => $q->where('requester_type', $type)
                    ->whereIn('requester_id', $ids));
            }
        });
    }

    public function scopeLive($query)
    {
        return $query->where('status', TicketStatus::Live->value);
    }

    public function scopeSnoozed($query)
    {
        return $query->whereNotNull('snoozed_until')->where('snoozed_until', '>', now());
    }

    public function scopeNotSnoozed($query)
    {
        return $query->where(function ($q) {
            $q->whereNull('snoozed_until')->orWhere('snoozed_until', '<=', now());
        });
    }

    // Guest helpers

    public function isGuest(): bool
    {
        return $this->requester_type === null && ($this->guest_email !== null || $this->guest_token !== null);
    }

    /**
     * The guest address that customer mail goes to, or null when the
     * requester's own account is notified instead. A requester whose email
     * is not the guest email is the shared guest account
     * (guest_policy_mode = guest_user), which is never mailed for the guest.
     */
    public function guestNotificationEmail(): ?string
    {
        if (! is_string($this->guest_email) || trim($this->guest_email) === '') {
            return null;
        }

        $requester = $this->requester;
        if ($requester !== null && strcasecmp(trim((string) ($requester->email ?? '')), trim($this->guest_email)) === 0) {
            return null;
        }

        return $this->guest_email;
    }

    public function getRequesterNameAttribute(): string
    {
        if ($this->isGuest()) {
            return $this->guest_name ?? 'Guest';
        }

        return $this->requester?->ticketable_name ?? 'Unknown';
    }

    public function getRequesterEmailAttribute(): string
    {
        if ($this->isGuest()) {
            return $this->guest_email ?? '';
        }

        return $this->requester?->email ?? '';
    }

    public function getLastReplyAtAttribute(): ?string
    {
        return $this->latestReply?->created_at?->toIso8601String();
    }

    public function getLastReplyAuthorAttribute(): ?string
    {
        return $this->latestReply?->author?->name;
    }

    public function getIsLiveChatAttribute(): bool
    {
        return $this->status === TicketStatus::Live && $this->channel === TicketChannel::Chat;
    }

    public function getIsSnoozedAttribute(): bool
    {
        return $this->snoozed_until !== null && $this->snoozed_until->isFuture();
    }

    public function getChatSessionIdAttribute(): ?int
    {
        return $this->chatSession?->id;
    }

    public function getChatStartedAtAttribute(): ?string
    {
        return $this->chatSession?->started_at?->toIso8601String();
    }

    public function getChatMessagesAttribute(): array
    {
        if (! $this->is_live_chat) {
            return [];
        }

        $replies = $this->relationLoaded('replies')
            ? $this->replies->sortBy('created_at')
            : $this->replies()->with('author')->oldest()->get();

        return $replies
            ->reject(fn ($r) => $r->is_internal_note)
            ->map(function ($r) {
                $isAgent = $this->isChatAgentReply($r);

                return [
                    'id' => $r->id,
                    'body' => $r->body,
                    'is_internal_note' => false,
                    'is_agent' => $isAgent,
                    'author' => $r->author ? [
                        'id' => $r->author->getKey(),
                        // A guest's lines written as the ticket's requester
                        // (guest_policy_mode = guest_user) carry the guest's name.
                        'name' => ! $isAgent && $this->guest_name ? $this->guest_name : $r->author->name,
                    ] : null,
                    'created_at' => $r->created_at?->toIso8601String(),
                ];
            })
            ->values()
            ->toArray();
    }

    /**
     * Whether a chat line came from staff: it has an author who is not the
     * ticket's requester. Decided by identity, not by account type, as staff
     * and customers are often the same user model. One without an author is
     * the visitor's, unless a workflow, automation or the system wrote it.
     */
    public function isChatAgentReply(Reply $reply): bool
    {
        if ($reply->author_type === null) {
            return ! TicketReads::isCustomerSide($reply);
        }

        return ! $this->isRequesterIdentity($reply->author_type, $reply->author_id);
    }

    public function getRequesterTicketCountAttribute(): int
    {
        if ($this->isGuest()) {
            return $this->guest_email
                ? self::where('guest_email', $this->guest_email)->count()
                : 1;
        }

        if (! $this->requester_type || ! $this->requester_id) {
            return 1;
        }

        return self::where('requester_type', $this->requester_type)
            ->where('requester_id', $this->requester_id)
            ->count();
    }

    public function getRelatedTicketsAttribute(): array
    {
        // Loaded links may have been narrowed to the tickets a user may view.
        $parentIds = ($this->relationLoaded('linksAsChild') ? $this->linksAsChild : $this->linksAsChild())->pluck('parent_ticket_id');
        $childIds = ($this->relationLoaded('linksAsParent') ? $this->linksAsParent : $this->linksAsParent())->pluck('child_ticket_id');

        return self::whereIn('id', $parentIds->merge($childIds))
            ->get(['id', 'reference', 'subject', 'status'])
            // The appended attributes need columns that are not read here, and
            // load full user records.
            ->each->setAppends([])
            ->toArray();
    }

    // Helpers

    public function generateReference(): string
    {
        $prefix = EscalatedSettings::get('ticket_reference_prefix', 'ESC');

        return sprintf('%s-%05d', $prefix, $this->id);
    }

    public function isOpen(): bool
    {
        return $this->status->isOpen();
    }

    protected function canTransitionTo(TicketStatus $newStatus): bool
    {
        return $this->status->canTransitionTo($newStatus);
    }

    protected static function newFactory(): TicketFactory
    {
        return TicketFactory::new();
    }

    public function changeDepartment(Department|int $newDepartment, ?Ticketable $causer): self
    {
        // If an ID is provided, attempt to find the department
        if (is_int($newDepartment)) {
            $departmentId = $newDepartment;
            $newDepartment = Department::find($departmentId);

            if (! $newDepartment) {
                throw new \InvalidArgumentException("No department found with ID {$departmentId}");
            }
        }

        $oldDepartmentId = $this->department_id;
        $this->update(['department_id' => $newDepartment->id]);

        $this->logActivity(ActivityType::DepartmentChanged, $causer, [
            'old_department_id' => $oldDepartmentId,
            'new_department_id' => $newDepartment->id,
        ]);

        Events\DepartmentChanged::dispatch($this, $oldDepartmentId, $newDepartment->id, $causer);

        return $this->fresh();
    }

    public function changePriority(TicketPriority $priority, ?Ticketable $causer = null): self
    {
        $oldPriority = $this->priority;
        $this->update(['priority' => $priority]);

        $this->logActivity(ActivityType::PriorityChanged, $causer, [
            'old_priority' => $oldPriority->value,
            'new_priority' => $priority->value,
        ]);

        Events\TicketPriorityChanged::dispatch($this, $oldPriority, $priority, $causer);

        return $this->fresh();
    }

    public function assign(Model|int|string $user, ?Ticketable $causer = null): self
    {
        $userModel = Escalated::userModel();

        // If a scalar id (int or string/UUID) is provided, attempt to find the user.
        if (! $user instanceof Model) {
            $userId = $user;
            $user = Escalated::findUser($userId);

            if (! $user) {
                throw new \InvalidArgumentException("No user found with ID {$userId}");
            }
        }

        // If an Eloquent model is provided, ensure it's the correct type
        if (! $user instanceof $userModel) {
            throw new \InvalidArgumentException("Assigned user must be an instance of {$userModel}");
        }

        $this->update(['assigned_to' => $user->getKey()]);

        $this->logActivity(ActivityType::Assigned, $causer, ['agent_id' => $user->getKey()]);

        Events\TicketAssigned::dispatch($this, $user->getKey(), $causer);

        return $this->fresh();
    }

    public function unassignTicket(?Ticketable $causer = null): self
    {
        $previousAgentId = $this->assigned_to;
        $this->update(['assigned_to' => null]);

        $this->logActivity(ActivityType::Unassigned, $causer, ['previous_agent_id' => $previousAgentId]);

        Events\TicketUnassigned::dispatch($this, $previousAgentId, $causer);

        return $this->fresh();
    }

    public function logActivity(ActivityType $type, ?Ticketable $causer = null, array $properties = []): void
    {
        $data = [
            'type' => $type,
            'properties' => $properties ?: null,
        ];

        if ($causer) {
            $data['causer_type'] = $causer->getMorphClass();
            $data['causer_id'] = $causer->getKey();
        }

        $this->activities()->create($data);
    }

    /**
     * Add a reply or note. $author is null for a system reply (a plugin
     * acting outside a signed-in request).
     */
    public function addReply(?Ticketable $author, string $body, bool $isNote = false): Reply
    {
        $reply = $this->replies()->make([
            'ticket_id' => $this->id,
            'author_type' => $author?->getMorphClass(),
            'author_id' => $author?->getKey(),
            'body' => $body,
            'is_internal_note' => $isNote,
            'type' => $isNote ? 'note' : 'reply',
        ]);
        // For the listeners: the author may just have moved the ticket to a
        // department they cannot see, and loading it would come back empty.
        $reply->setRelation('ticket', $this->fresh());
        $reply->save();

        $activityType = $isNote ? ActivityType::NoteAdded : ActivityType::Replied;
        $this->logActivity($activityType, $author);

        // ReplyCreated / InternalNoteAdded events are automatically dispatched by Reply::booted()

        return $reply;
    }

    /** Compare polymorphic identity, including a guest's first-class contact. */
    public function isRequesterIdentity(?string $type, int|string|null $id): bool
    {
        if ($id === null) {
            return $type === null && $this->requester_id === null;
        }

        return ($type === $this->requester_type && (string) $id === (string) $this->requester_id)
            || ($type === (new Contact)->getMorphClass() && (string) $id === (string) $this->contact_id);
    }

    public function markResolved(?Ticketable $causer = null): self
    {
        $oldStatus = $this->status;
        $newStatus = TicketStatus::Resolved;

        if (! $this->canTransitionTo($newStatus)) {
            throw new \InvalidArgumentException("Cannot transition from {$this->status->value} to {$newStatus->value}");
        }

        $this->update([
            'status' => $newStatus->value,
            'resolved_at' => now(),
        ]);

        // Moved logging to Listener of TicketStatusChanged event

        Events\TicketStatusChanged::dispatch($this, $oldStatus, $newStatus, $causer);
        Events\TicketResolved::dispatch($this, $causer);

        return $this->fresh();
    }

    public function markClosed(?Ticketable $causer = null): self
    {
        $oldStatus = $this->status;
        $newStatus = TicketStatus::Closed;

        if (! $this->canTransitionTo($newStatus)) {
            throw new \InvalidArgumentException("Cannot transition from {$this->status->value} to {$newStatus->value}");
        }

        $this->update([
            'closed_at' => now(),
            'status' => $newStatus->value,
        ]);

        // Moved logging to Listener of TicketStatusChanged event

        Events\TicketStatusChanged::dispatch($this, $oldStatus, $newStatus, $causer);
        Events\TicketClosed::dispatch($this, $causer);

        return $this->fresh();
    }

    public function markReopened(?Ticketable $causer = null): self
    {
        $oldStatus = $this->status;
        $newStatus = TicketStatus::Reopened;

        if (! $this->canTransitionTo($newStatus)) {
            throw new \InvalidArgumentException("Cannot transition from {$this->status->value} to {$newStatus->value}");
        }

        $this->update([
            'resolved_at' => null,
            'closed_at' => null,
            'status' => $newStatus->value,
        ]);

        // Moved logging to Listener of TicketStatusChanged event

        Events\TicketStatusChanged::dispatch($this, $oldStatus, $newStatus, $causer);
        Events\TicketReopened::dispatch($this, $causer);

        return $this->fresh();
    }

    public function markEscalated(?Ticketable $causer = null): self
    {
        $oldStatus = $this->status;
        $newStatus = TicketStatus::Escalated;

        if (! $this->canTransitionTo($newStatus)) {
            throw new \InvalidArgumentException("Cannot transition from {$this->status->value} to {$newStatus->value}");
        }

        $this->update([
            'status' => $newStatus->value,
        ]);

        // Moved logging to Listener of TicketStatusChanged event

        Events\TicketStatusChanged::dispatch($this, $oldStatus, $newStatus, $causer);

        // The reason is free text (an escalation rule name); the causer is
        // recorded on the TicketStatusChanged event and the activity log.
        $reason = static::$pendingEscalationReason;
        static::$escalationReasonConsumed = true;
        Events\TicketEscalated::dispatch($this, $reason);

        return $this->fresh();
    }

    public function transitionTo(TicketStatus $newStatus, ?Ticketable $causer = null): self
    {
        // Handle special status transitions with dedicated methods to ensure proper timestamp management and event dispatching
        switch ($newStatus) {
            case TicketStatus::Resolved:
                return $this->markResolved($causer);

            case TicketStatus::Closed:
                return $this->markClosed($causer);

            case TicketStatus::Reopened:
                return $this->markReopened($causer);

            case TicketStatus::Escalated:
                return $this->markEscalated($causer);
        }

        $oldStatus = $this->status;

        if (! $oldStatus->canTransitionTo($newStatus)) {
            throw new \InvalidArgumentException("Cannot transition from {$this->status->value} to {$newStatus->value}");
        }

        $this->update([
            'status' => $newStatus->value,
        ]);

        // Moved logging to Listener of TicketStatusChanged event

        Events\TicketStatusChanged::dispatch($this, $oldStatus, $newStatus, $causer);

        return $this->fresh();
    }
}

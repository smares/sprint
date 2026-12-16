<?php

namespace App\Models;

use App\Enums\AmbientBackground;
use App\Enums\MineView;
use App\Enums\ProjectView;
use App\Notifications\EmailChanged;
use App\Notifications\ResetPassword;
use App\Notifications\VerifyNewEmail;
use App\Services\LocaleService;
use App\Services\PushService;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Sanctum\HasApiTokens;
use NotificationChannels\WebPush\HasPushSubscriptions;
use SensitiveParameter;

#[Fillable(['name', 'email', 'password', 'is_admin', 'locale', 'timezone', 'deactivated_at', 'digest_enabled', 'reminders_enabled', 'celebrations_enabled', 'join_own_tasks', 'absent_from', 'absent_until', 'quiet_from', 'quiet_until', 'quiet_days'])]
#[Hidden(['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes', 'interface'])]
class User extends Authenticatable implements HasLocalePreference, PasskeyUser
{
    use HasApiTokens;
    use HasFactory;
    use HasPushSubscriptions;
    use Notifiable;
    use PasskeyAuthenticatable;
    use TwoFactorAuthenticatable;

    /** How often a change of the interface state is tried again when another request wrote the row meanwhile. */
    private const int INTERFACE_WRITE_ATTEMPTS = 10;

    /** Boards with collapsed columns, and collapsed columns of one board, that are kept (the most recently changed ones). */
    public const int INTERFACE_MAX_BOARDS = 200;

    public const int INTERFACE_MAX_COLUMNS = 50;

    /** Flux's avatar colors that avatarColor() picks from. Appending keeps everyone's color; reordering changes it. */
    public const array AVATAR_COLORS = ['red', 'orange', 'amber', 'lime', 'green', 'emerald', 'teal', 'cyan', 'sky', 'blue', 'indigo', 'violet', 'purple', 'fuchsia', 'pink', 'rose'];

    /**
     * Old names of time zones that browsers still report (Intl) and that PHP's list does not have, with the current name.
     *
     * @var array<string, string>
     */
    public const array LEGACY_TIMEZONES = [
        'Asia/Calcutta' => 'Asia/Kolkata',
        'Asia/Katmandu' => 'Asia/Kathmandu',
        'Asia/Rangoon' => 'Asia/Yangon',
        'Asia/Saigon' => 'Asia/Ho_Chi_Minh',
        'America/Buenos_Aires' => 'America/Argentina/Buenos_Aires',
        'Atlantic/Faeroe' => 'Atlantic/Faroe',
        'Europe/Kiev' => 'Europe/Kyiv',
        'Pacific/Truk' => 'Pacific/Chuuk',
        'Pacific/Ponape' => 'Pacific/Pohnpei',
        'Pacific/Enderbury' => 'Pacific/Kanton',
        'Pacific/Samoa' => 'Pacific/Pago_Pago',
        'Africa/Asmera' => 'Africa/Asmara',
        'Asia/Thimbu' => 'Asia/Thimphu',
        'Asia/Macao' => 'Asia/Macau',
        'Asia/Ujung_Pandang' => 'Asia/Makassar',
        'Asia/Ulan_Bator' => 'Asia/Ulaanbaatar',
        'America/Godthab' => 'America/Nuuk',
        'America/Indianapolis' => 'America/Indiana/Indianapolis',
        'America/Louisville' => 'America/Kentucky/Louisville',
        'America/Coral_Harbour' => 'America/Atikokan',
        'America/Cordoba' => 'America/Argentina/Cordoba',
        'America/Mendoza' => 'America/Argentina/Mendoza',
        'America/Jujuy' => 'America/Argentina/Jujuy',
        'America/Catamarca' => 'America/Argentina/Catamarca',
        'Etc/UTC' => 'UTC',
        'Etc/GMT' => 'UTC',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = ['digest_enabled' => true, 'reminders_enabled' => true, 'celebrations_enabled' => true, 'join_own_tasks' => true];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_admin' => 'boolean',
            'deactivated_at' => 'datetime',
            'two_factor_confirmed_at' => 'datetime',
            'digest_enabled' => 'boolean',
            'reminders_enabled' => 'boolean',
            'celebrations_enabled' => 'boolean',
            'join_own_tasks' => 'boolean',
            'avatar_updated_at' => 'datetime',
            'absent_from' => 'date',
            'absent_until' => 'date',
            'quiet_days' => 'array',
            'interface' => 'array',
        ];
    }

    /**
     * Whoever opens a task has seen what the inbox reported about it, so those unread entries count as read (they stay in the
     * inbox). Entries that bundle several tasks into one (`*_many`) name only the first task and stay as they are.
     *
     * A text search narrows the unread entries (a JSON path in the query is not available on PostgreSQL, where the
     * column is text), and the rest is filtered here.
     *
     * @return int how many entries were marked
     */
    public function markTaskNotificationsRead(int $taskId): int
    {
        // The text search only narrows the rows (the id may also stand inside another number); the exact check is made in PHP
        $ids = $this->unreadNotifications()->whereLike('data', '%"task_id":'.$taskId.'%')->get(['id', 'data'])
            ->filter(fn ($entry) => (int) ($entry->data['task_id'] ?? 0) === $taskId && ! str_ends_with((string) ($entry->data['kind'] ?? ''), '_many'))
            ->pluck('id');

        if ($ids->isEmpty()) {
            return 0;
        }

        return $this->unreadNotifications()->whereKey($ids)->update(['read_at' => now()]);
    }

    /**
     * @return HasMany<SocialAccount, $this>
     */
    public function socialAccounts(): HasMany
    {
        return $this->hasMany(SocialAccount::class);
    }

    /**
     * What the person has arranged in the interface, which follows them from one device to the next: the appearance, the
     * background, the sidebar, the collapsed board columns, the view of "My tasks" they used last, the view they used last in each project (last_views) and the saved view of a project that opens by default (default_views).
     *
     * @return array{rev?: int, appearance?: string, ambient?: string, sidebar_collapsed?: bool, mine_view?: string, last_views?: array<int|string, string>, board_collapsed?: array<int|string, list<int>>, mine_board_collapsed?: list<int>, default_views?: array<int|string, array<string, int>>}
     */
    public function interfaceState(): array
    {
        return $this->interface ?? [];
    }

    /**
     * What this person wants behind the pages; the animated background until they choose otherwise.
     */
    public function ambientBackground(): AmbientBackground
    {
        return AmbientBackground::tryFrom($this->interfaceState()['ambient'] ?? '') ?? AmbientBackground::Animated;
    }

    /**
     * The columns of a board that are collapsed: those of a project, or (without one) those of "My tasks".
     *
     * @return list<int>
     */
    public function collapsedColumns(?int $projectId = null): array
    {
        $state = $this->interfaceState();

        return $projectId === null ? ($state['mine_board_collapsed'] ?? []) : ($state['board_collapsed'][$projectId] ?? []);
    }

    /**
     * The saved view of the list or of the board that this person opens by default in a project: its id, 0 for none (even if
     * the project has a default), or null to follow the project's default.
     *
     * @param  string  $view  SavedFilter::LIST or SavedFilter::BOARD
     */
    public function defaultSavedView(int $projectId, string $view): ?int
    {
        return $this->interfaceState()['default_views'][$projectId][$view] ?? null;
    }

    /**
     * @param  int|null  $savedViewId  the id, 0 for none, null to follow the project's default
     */
    public function rememberDefaultSavedView(int $projectId, string $view, ?int $savedViewId): void
    {
        $this->rememberInterface(['default_views' => [$projectId => [$view => $savedViewId]]]);
    }

    /**
     * Merges changes into the interface state. Only the given keys are replaced, and a collapsed column is added or removed
     * on its own (`board_collapsed` by project, `mine_board_collapsed`: column id => collapsed), so a device that has not
     * seen another one's change does not take it back. The row is written only if its version (`interface_rev`, a plain integer, so it works on every database) is still the one that was read (and read
     * again if not), so two requests of the same person at once lose nothing. The state stays small: boards without a
     * collapsed column are dropped, and only the most recently changed boards and columns are kept. Every change raises
     * `rev`, so a page can tell an older state from a newer one (a page that comes back from the browser's history).
     *
     * @param  array<string, mixed>  $changes  validated, see InterfaceController, or one of the known keys with a known value
     * @return int the revision of the state
     */
    public function rememberInterface(array $changes): int
    {
        $settled = false;

        for ($attempt = 0; $attempt < self::INTERFACE_WRITE_ATTEMPTS; $attempt++) {
            $row = DB::table($this->getTable())->where($this->getKeyName(), $this->getKey())->first(['interface', 'interface_rev']);

            // The person is gone (deleted meanwhile): nothing to keep
            if ($row === null) {
                return 0;
            }

            $stored = $row->interface;
            $version = (int) $row->interface_rev;
            $current = $stored === null ? [] : json_decode($stored, true);
            $state = $this->mergeInterface($current, $changes);

            if ($state === $current) {
                $settled = true;

                break;
            }

            $state['rev'] = ($current['rev'] ?? 0) + 1;

            $written = DB::table($this->getTable())
                ->where($this->getKeyName(), $this->getKey())
                ->where('interface_rev', $version)
                ->update(['interface' => json_encode($state), 'interface_rev' => $version + 1]);

            if ($written === 1) {
                $settled = true;

                break;
            }
        }

        // Every attempt lost against other writers: report what is stored, not what was meant to be, so the browser does not run ahead of the server
        if (! $settled) {
            $stored = DB::table($this->getTable())->where($this->getKeyName(), $this->getKey())->value('interface');
            $state = $stored === null ? [] : json_decode($stored, true);
        }

        $this->setAttribute('interface', $state);
        $this->syncOriginalAttribute('interface');

        return $state['rev'] ?? 0;
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function mergeInterface(array $state, array $changes): array
    {
        foreach ($changes as $key => $value) {
            if ($key === 'board_collapsed') {
                foreach ($value as $project => $columns) {
                    $collapsed = $this->applyCollapsed($state[$key][$project] ?? [], $columns);

                    // the board that was changed last goes to the end, where it is kept longest
                    unset($state[$key][$project]);

                    if ($collapsed !== []) {
                        $state[$key][$project] = $collapsed;
                    }
                }

                $state[$key] = array_slice($state[$key] ?? [], -self::INTERFACE_MAX_BOARDS, preserve_keys: true);

                if ($state[$key] === []) {
                    unset($state[$key]);
                }
            } elseif ($key === 'default_views') {
                foreach ($value as $project => $views) {
                    $chosen = array_filter([...($state[$key][$project] ?? []), ...$views], fn (?int $id) => $id !== null);

                    unset($state[$key][$project]);

                    if ($chosen !== []) {
                        $state[$key][$project] = $chosen;
                    }
                }

                $state[$key] = array_slice($state[$key] ?? [], -self::INTERFACE_MAX_BOARDS, preserve_keys: true);

                if ($state[$key] === []) {
                    unset($state[$key]);
                }
            } elseif ($key === 'last_views') {
                foreach ($value as $project => $view) {
                    // the project that was changed last goes to the end, where it is kept longest; the list is what opens without an entry
                    unset($state[$key][$project]);

                    if ($view !== ProjectView::List->value) {
                        $state[$key][$project] = $view;
                    }
                }

                $state[$key] = array_slice($state[$key] ?? [], -self::INTERFACE_MAX_BOARDS, preserve_keys: true);

                if ($state[$key] === []) {
                    unset($state[$key]);
                }
            } elseif ($key === 'mine_board_collapsed') {
                $state[$key] = $this->applyCollapsed($state[$key] ?? [], $value);
            } else {
                $state[$key] = $value;
            }
        }

        return $state;
    }

    /**
     * @param  list<int>  $collapsed
     * @param  array<int|string, bool>  $changes  column id => whether it is collapsed now
     * @return list<int>
     */
    private function applyCollapsed(array $collapsed, array $changes): array
    {
        foreach ($changes as $column => $isCollapsed) {
            $collapsed = collect($collapsed)->diff([(int) $column])->values()->all();

            if ($isCollapsed) {
                $collapsed[] = (int) $column;
            }
        }

        return array_slice($collapsed, -self::INTERFACE_MAX_COLUMNS);
    }

    /**
     * The route that opens a project in the view the person used there last (list, board, calendar, timeline or statistics); the
     * list if they never chose.
     */
    public function projectRoute(Project|int $project): string
    {
        $id = $project instanceof Project ? $project->getKey() : $project;
        $view = ProjectView::tryFrom($this->interfaceState()['last_views'][$id] ?? '') ?? ProjectView::List;

        return $view->routeName();
    }

    /**
     * Notes that the person opened a project in one of its views, so the project opens that way next time.
     */
    public function rememberProjectView(Project $project, ProjectView $view): void
    {
        if (($this->interfaceState()['last_views'][$project->getKey()] ?? null) !== $view->value) {
            $this->rememberInterface(['last_views' => [$project->getKey() => $view->value]]);
        }
    }

    /** The route of "My tasks" in the view they had open last. */
    public function mineTasksRoute(): string
    {
        return (MineView::tryFrom($this->interfaceState()['mine_view'] ?? '') ?? MineView::List)->routeName();
    }

    protected static function booted(): void
    {
        static::creating(function (self $user) {
            $user->locale ??= config('app.locale');
        });
    }

    /**
     * The link for a new password, in the person's language.
     */
    public function sendPasswordResetNotification(#[SensitiveParameter] $token): void
    {
        $this->notify(new ResetPassword($token));
    }

    /**
     * The confirmation of a new address goes to that address, the notice about a change to the previous one.
     */
    public function routeNotificationForMail(Notification $notification): string
    {
        return match (true) {
            $notification instanceof VerifyNewEmail => (string) $this->pending_email,
            $notification instanceof EmailChanged => $notification->previousEmail,
            default => $this->email,
        };
    }

    /**
     * Keeps the new address aside and sends it a confirmation link; until then everything goes to the current one.
     */
    public function requestEmailChange(string $email): void
    {
        $this->forceFill(['pending_email' => $email])->save();
        $this->notify(new VerifyNewEmail);
    }

    /**
     * Takes over the confirmed address and tells the previous one.
     */
    public function confirmPendingEmail(): void
    {
        $previous = $this->email;

        $this->forceFill(['email' => $this->pending_email, 'pending_email' => null, 'email_verified_at' => now()])->save();
        $this->notify(new EmailChanged($previous));
    }

    /**
     * Mails and notifications to this person go out in their language.
     */
    public function preferredLocale(): string
    {
        return LocaleService::isSupported($this->locale) ? $this->locale : config('app.locale');
    }

    /**
     * An e-mail address as it is stored and looked up: without surrounding spaces and in lower case, so that
     * "Max@Firma.de" and "max@firma.de" are the same person.
     */
    public static function normalizeEmail(string $email): string
    {
        return Str::lower(trim($email));
    }

    /**
     * @return Attribute<string, string>
     */
    protected function email(): Attribute
    {
        return Attribute::set(fn (string $value): string => self::normalizeEmail($value));
    }

    /**
     * @return Attribute<?string, ?string>
     */
    protected function pendingEmail(): Attribute
    {
        return Attribute::set(fn (?string $value): ?string => $value === null ? null : self::normalizeEmail($value));
    }

    /**
     * The person with this address, however it is written.
     *
     * @param  Builder<static>  $query
     */
    protected function scopeWithEmail(Builder $query, string $email): void
    {
        $query->where('email', self::normalizeEmail($email));
    }

    /**
     * People who can still sign in and be assigned work.
     *
     * @param  Builder<static>  $query
     */
    protected function scopeActive(Builder $query): void
    {
        $query->whereNull('deactivated_at');
    }

    public function isActive(): bool
    {
        return $this->deactivated_at === null;
    }

    /**
     * The one planned absence from the profile, both days included. While it lasts no emails go out to this person
     * (the inbox still collects everything) and the interface shows "away until …" with a faded avatar.
     */
    public function isAbsent(): bool
    {
        if ($this->absent_from === null || $this->absent_until === null) {
            return false;
        }

        $today = $this->today()->toDateString();

        return $this->absent_from->toDateString() <= $today && $today <= $this->absent_until->toDateString();
    }

    /**
     * Whether an absence is entered that has not ended yet (it may still lie ahead).
     */
    public function hasPlannedAbsence(): bool
    {
        return $this->absent_until !== null && $this->absent_until->toDateString() >= $this->today()->toDateString();
    }

    /**
     * The current name for a time zone, the same for one that is up to date.
     */
    public static function canonicalTimezone(string $zone): string
    {
        return self::LEGACY_TIMEZONES[$zone] ?? $zone;
    }

    /**
     * The person's time zone: their own from the profile, or else the application's.
     */
    public function preferredTimezone(): string
    {
        return $this->timezone ?? config('app.timezone');
    }

    /**
     * A point in time as it reads on the person's clock. Only the display changes: the moment stays the same, so the
     * hour that clocks repeat or skip when summer time starts or ends is shown correctly. Dates without a time
     * (due date, start date) are calendar days and must not go through here.
     */
    public function inTimezone(CarbonInterface $moment): CarbonInterface
    {
        return $moment->copy()->setTimezone($this->preferredTimezone());
    }

    /**
     * Today where the person is; an absence starts and ends by their calendar.
     */
    public function today(): Carbon
    {
        return today($this->preferredTimezone());
    }

    /**
     * "away until 2026-10-20" while the absence lasts, otherwise null.
     */
    public function absenceNote(): ?string
    {
        return $this->isAbsent() ? __('away until :date', ['date' => $this->absent_until->isoFormat('L')]) : null;
    }

    /**
     * Do not disturb (profile): no emails between quiet_from and quiet_until ("18:30" to "08:00" spans midnight) and
     * all day on quiet_days (ISO weekdays, 1 = Monday). Times are in the person's time zone.
     */
    public function isQuietAt(CarbonInterface $moment): bool
    {
        $moment = $this->inTimezone($moment);

        if (in_array($moment->dayOfWeekIso, $this->quiet_days ?? [], true)) {
            return true;
        }

        if ($this->quiet_from === null || $this->quiet_until === null || $this->quiet_from === $this->quiet_until) {
            return false;
        }

        $time = $moment->format('H:i');

        return $this->quiet_from < $this->quiet_until
            ? $this->quiet_from <= $time && $time < $this->quiet_until
            : $time >= $this->quiet_from || $time < $this->quiet_until;
    }

    /**
     * Whether an email or a push notification may go out to this person right now: not during an absence or a quiet
     * time. The inbox gets everything regardless.
     */
    public function acceptsNotificationsNow(): bool
    {
        return ! $this->isAbsent() && ! $this->isQuietAt(now());
    }

    /**
     * The name with what tells others about the person: "Anna (deactivated)" or "Anna (away until 2026-10-20)".
     */
    public function labelledName(): string
    {
        $note = $this->isActive() ? $this->absenceNote() : __('deactivated');

        return $note === null ? $this->name : "{$this->name} ({$note})";
    }

    /**
     * Whether this is the only administrator who can still sign in.
     */
    public function isLastActiveAdmin(): bool
    {
        return $this->is_admin
            && $this->isActive()
            && ! self::query()->active()->where('is_admin', true)->whereKeyNot($this->getKey())->exists();
    }

    /**
     * Block the sign-in and end all sessions; tasks, comments and history stay as they are.
     */
    public function deactivate(): void
    {
        $this->forceFill(['deactivated_at' => now()])->save();
        $this->signOutEverywhere();
    }

    /**
     * Keeps push notifications to the devices set up last (PushService::MAX_DEVICES), so the list cannot grow without end.
     */
    public function dropOldestPushSubscriptions(): void
    {
        $kept = $this->pushSubscriptions()->latest('updated_at')->latest('id')->limit(PushService::MAX_DEVICES)->pluck('id');

        $this->pushSubscriptions()->whereNotIn('id', $kept)->delete();
    }

    /**
     * End all sessions, "stay signed in" cookies and API tokens, except the given session (the person's current one).
     * Push notifications stop on every device too, since a browser cannot be told apart from the server; whoever
     * still wants them turns them on again in the profile. Passkeys are removed only with $withPasskeys, which
     * a password reset needs because a passkey would otherwise outlive the reason for the reset; the same holds for
     * the connection to a Google account.
     */
    public function signOutEverywhere(?string $exceptSessionId = null, bool $withPasskeys = false): void
    {
        $this->forceFill(['remember_token' => Str::random(60)])->save();
        $this->tokens()->delete();
        $this->pushSubscriptions()->delete();

        if ($withPasskeys) {
            $this->passkeys()->delete();
            $this->socialAccounts()->delete();
        }

        if (config('session.driver') === 'database') {
            DB::table(config('session.table', 'sessions'))
                ->where('user_id', $this->getKey())
                ->when($exceptSessionId !== null, fn ($query) => $query->where('id', '!=', $exceptSessionId))
                ->delete();
        }
    }

    /**
     * For people locked out: drop the authenticator app, all passkeys and the Google connection so that the password is enough again.
     */
    public function resetSecondFactors(): void
    {
        $this->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null])->save();
        $this->passkeys()->delete();
        $this->socialAccounts()->delete();
    }

    public function reactivate(): void
    {
        $this->forceFill(['deactivated_at' => null])->save();
    }

    /**
     * @return HasOne<UserAvatar, $this>
     */
    public function avatar(): HasOne
    {
        return $this->hasOne(UserAvatar::class);
    }

    /**
     * Address of the profile picture, versioned so that browsers may keep it; null without one.
     */
    public function avatarUrl(): ?string
    {
        return $this->avatar_updated_at === null
            ? null
            : route('avatars.show', ['user' => $this->getKey(), 'v' => $this->avatar_updated_at->getTimestamp()]);
    }

    public function setAvatar(string $contents, string $mimeType): void
    {
        $this->avatar()->updateOrCreate([], ['mime_type' => $mimeType, 'data' => base64_encode($contents)]);
        $this->forceFill(['avatar_updated_at' => now()])->save();
    }

    public function removeAvatar(): void
    {
        $this->avatar()->delete();
        $this->forceFill(['avatar_updated_at' => null])->save();
    }

    /**
     * @return BelongsToMany<Project, $this>
     */
    public function projects(): BelongsToMany
    {
        return $this->belongsToMany(Project::class, 'project_members')->withPivot('role')->withTimestamps();
    }

    /**
     * Projects starred on the projects page, in the person's own order.
     *
     * @return BelongsToMany<Project, $this>
     */
    public function favoriteProjects(): BelongsToMany
    {
        return $this->belongsToMany(Project::class, 'project_favorites')->withPivot('position')->orderByPivot('position');
    }

    /**
     * Ids of the favorite projects in the person's own order (projects page, sidebar, command palette).
     *
     * @return list<int>
     */
    public function favoriteProjectIds(): array
    {
        return $this->favoriteProjects()->pluck('projects.id')->all();
    }

    /**
     * Ids of the projects the person opened, the most recent first.
     *
     * @return list<int>
     */
    public function recentProjectIds(): array
    {
        return $this->visitedProjects()->pluck('projects.id')->all();
    }

    /**
     * Projects in the order the person last opened them (list, board, calendar, timeline, statistics), the most recent
     * first.
     *
     * @return BelongsToMany<Project, $this>
     */
    public function visitedProjects(): BelongsToMany
    {
        return $this->belongsToMany(Project::class, 'project_visits')->withPivot('visited_at')->orderByPivot('visited_at', 'desc');
    }

    /**
     * Notes that the person opened the project. Returns whether that changed the order, i.e. it was not already the
     * most recent one (switching between list and board does not).
     */
    public function rememberProjectVisit(Project $project): bool
    {
        $wasMostRecent = $this->visitedProjects()->value('projects.id') === $project->id;

        DB::table('project_visits')->upsert(
            ['user_id' => $this->id, 'project_id' => $project->id, 'visited_at' => now()],
            ['user_id', 'project_id'],
            ['visited_at'],
        );

        return ! $wasMostRecent;
    }

    /**
     * The columns of this person's own board in "My tasks", in their order.
     *
     * @return HasMany<PersonalColumn, $this>
     */
    public function personalColumns(): HasMany
    {
        return $this->hasMany(PersonalColumn::class)->orderBy('position')->orderBy('id');
    }

    /**
     * @return BelongsToMany<Team, $this>
     */
    public function teams(): BelongsToMany
    {
        return $this->belongsToMany(Team::class);
    }

    /**
     * What others see of this person in "who else is here" (presence channels).
     *
     * @return array{id: int, name: string, initials: string, avatar: string|null, color: string}
     */
    public function presenceData(): array
    {
        return ['id' => $this->id, 'name' => $this->name, 'initials' => $this->initials(), 'avatar' => $this->avatarUrl(), 'color' => $this->avatarColor()];
    }

    /**
     * The color of the initials while there is no profile picture, one of Flux's avatar colors: derived from the id, so a
     * person keeps it everywhere and after a change of name.
     */
    public function avatarColor(): string
    {
        return self::AVATAR_COLORS[crc32((string) $this->id) % count(self::AVATAR_COLORS)];
    }

    public function initials(): string
    {
        return Str::of($this->name)
            ->explode(' ')
            ->take(2)
            ->map(fn (string $word) => Str::substr($word, 0, 1))
            ->implode('');
    }
}

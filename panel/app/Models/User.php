<?php

namespace App\Models;

use App\Enums\NotificationEvent;
use App\Enums\Permission;
use App\Models\Concerns\HasPublicUuid;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;

/**
 * A staff account of the panel. There are no customer accounts: customers
 * live in the billing system (docs/adr/0007). What an administrator may do
 * comes from their role and overrides (docs/adr/0067).
 *
 * @property int $id
 * @property string $uuid
 * @property string $name
 * @property string $email
 * @property Carbon|null $email_verified_at
 * @property string $password
 * @property string|null $locale
 * @property string|null $theme the theme they chose (docs/adr/0067 §4); null follows the panel-wide one
 * @property array<string, array<string, string|int|float|bool>>|null $theme_settings what they adjusted in each theme, by theme ID (docs/adr/0113)
 * @property list<string>|null $notification_events NotificationEvent values to get email about; null: NotificationEvent::defaults() (docs/adr/0044)
 * @property int|null $role_id
 * @property list<string>|null $permissions_allow Permission values added to the role's
 * @property list<string>|null $permissions_deny Permission values taken away; a deny always wins
 * @property bool $scope_all whether the resource scope is unrestricted (docs/adr/0067 §2)
 * @property int $access_version raised whenever the user's access changes
 * @property Carbon|null $disabled_at disabled users cannot sign in (docs/adr/0067 §3)
 * @property int|null $created_by_id
 * @property Carbon|null $last_login_at
 * @property string|null $last_login_ip
 * @property int $session_epoch raised to end every session of the user (docs/adr/0067 §2.9)
 * @property-read Role|null $role
 * @property-read User|null $createdBy
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property string|null $remember_token
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['name', 'email', 'password', 'locale'])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token'])]
class User extends Authenticatable implements HasLocalePreference, MustVerifyEmail, PasskeyUser
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasPublicUuid, Notifiable, PasskeyAuthenticatable, TwoFactorAuthenticatable;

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
            'two_factor_confirmed_at' => 'datetime',
            'notification_events' => 'array',
            'theme_settings' => 'array',
            'permissions_allow' => 'array',
            'permissions_deny' => 'array',
            'scope_all' => 'boolean',
            'access_version' => 'integer',
            'disabled_at' => 'datetime',
            'last_login_at' => 'datetime',
            'session_epoch' => 'integer',
        ];
    }

    /**
     * Mail and other notifications are written in the administrator's language.
     */
    public function preferredLocale(): ?string
    {
        return $this->locale;
    }

    /**
     * The events this administrator gets email about (docs/adr/0044).
     *
     * @return list<NotificationEvent>
     */
    public function notificationEvents(): array
    {
        if ($this->notification_events === null) {
            return NotificationEvent::defaults();
        }

        return array_values(array_filter(array_map(NotificationEvent::tryFrom(...), $this->notification_events)));
    }

    public function wantsNotification(NotificationEvent $event): bool
    {
        return in_array($event, $this->notificationEvents(), true);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(self::class, 'created_by_id');
    }

    public function isDisabled(): bool
    {
        return $this->disabled_at !== null;
    }

    /**
     * @return BelongsTo<Role, $this>
     */
    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    public function isOwner(): bool
    {
        return $this->role?->is_owner === true;
    }

    /**
     * Whether the user's resource scope is unrestricted (Owners always are).
     */
    public function hasUnrestrictedScope(): bool
    {
        return $this->isOwner() || $this->scope_all;
    }

    /**
     * What the user may do: Owner ? all : (role + allow) - deny, global
     * permissions only with an unrestricted scope (docs/adr/0067 §1.1, §1.4).
     *
     * @return list<Permission>
     */
    public function permissions(): array
    {
        // A disabled account holds nothing, even when one of its sessions is still open.
        if ($this->isDisabled()) {
            return [];
        }

        if ($this->isOwner()) {
            return Permission::cases();
        }

        $granted = [...($this->role?->grants() ?? []), ...Permission::fromValues($this->permissions_allow ?? [])];
        $denied = Permission::fromValues($this->permissions_deny ?? []);
        $unrestricted = $this->hasUnrestrictedScope();

        return array_values(array_filter(
            Permission::cases(),
            fn (Permission $p): bool => in_array($p, $granted, true)
                && ! in_array($p, $denied, true)
                && ($unrestricted || ! $p->isGlobal()),
        ));
    }

    public function hasPermission(Permission|string $permission): bool
    {
        $permission = $permission instanceof Permission ? $permission : Permission::tryFrom($permission);

        return $permission !== null && in_array($permission, $this->permissions(), true);
    }
}

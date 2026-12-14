<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Enums\Role;
use App\Mail\StaffPasswordReset;
use Carbon\CarbonImmutable;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;

/**
 * @property string|null $locale
 * @property string|null $totp_secret
 * @property CarbonImmutable|null $totp_confirmed_at
 * @property array<int,string>|null $totp_recovery_codes
 * @property int|null $totp_last_step
 * @property Role $role
 * @property CarbonImmutable|null $disabled_at
 * @property CarbonImmutable|null $invited_at
 */
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'locale',
    ];

    /**
     * A model made in memory is what the column default would make it.
     * `role` is deliberately not fillable: it is set by name, by an
     * owner, and never by whatever a form happened to post.
     *
     * @var array<string,mixed>
     */
    protected $attributes = [
        'role' => 'owner',
    ];

    public function isOwner(): bool
    {
        return $this->role === Role::Owner;
    }

    /**
     * In the hotel's own wording and the reader's own language, rather
     * than the framework's English notification.
     *
     * @param  string  $token
     */
    public function sendPasswordResetNotification(#[\SensitiveParameter] $token): void
    {
        Mail::to($this->email)->send(new StaffPasswordReset($this, (string) $token));
    }

    /**
     * Second-factor state (§14). Encrypted at rest; never serialised.
     */
    public function hasTwoFactor(): bool
    {
        return $this->totp_confirmed_at !== null && $this->totp_secret !== null;
    }

    /**
     * Spend a recovery code. Each works exactly once: a code that could
     * be replayed is a second password, not a recovery.
     */
    public function useRecoveryCode(string $code): bool
    {
        $codes = $this->totp_recovery_codes ?? [];
        $code = strtoupper(trim($code));

        foreach ($codes as $index => $hash) {
            if (Hash::check($code, $hash)) {
                unset($codes[$index]);
                $this->forceFill(['totp_recovery_codes' => array_values($codes)])->save();

                return true;
            }
        }

        return false;
    }

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'totp_secret',
        'totp_recovery_codes',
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
            'password' => 'hashed',
            'totp_secret' => 'encrypted',
            'totp_recovery_codes' => 'encrypted:array',
            'totp_confirmed_at' => 'immutable_datetime',
            'role' => Role::class,
            'disabled_at' => 'immutable_datetime',
            'invited_at' => 'immutable_datetime',
        ];
    }
}

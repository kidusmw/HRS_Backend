<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Enums\UserRole;
use App\Notifications\ResetPasswordNotification;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\HasApiTokens;

// Sanctum token management

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable; // Include HasApiTokens to manage tokens

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'email_verified_at',
        'password',
        'role',
        'hotel_id',
        'supervisor_id',
        'active',
        'phone_number',
        'avatar_path',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'google_subject',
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
            'last_login_at' => 'datetime',
            'password' => 'hashed',
            'active' => 'boolean',
            'role' => UserRole::class,
        ];
    }

    /**
     * Relationships
     */
    public function hotel(): BelongsTo
    {
        return $this->belongsTo(Hotel::class);
    }

    public function supervisor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'supervisor_id');
    }

    public function subordinates(): HasMany
    {
        return $this->hasMany(User::class, 'supervisor_id');
    }

    public function auditLogs(): HasMany
    {
        return $this->hasMany(AuditLog::class);
    }

    public function scopeWithLastRecordedLogin(Builder $query): Builder
    {
        return $query->withMax([
            'auditLogs as last_login_at' => fn (Builder $logs) => $logs->where('action', 'user.login'),
        ], 'timestamp');
    }

    public function lastRecordedLoginAt(): ?Carbon
    {
        if (array_key_exists('last_login_at', $this->getAttributes())) {
            return $this->last_login_at;
        }

        return $this->auditLogs()->where('action', 'user.login')
            ->orderByDesc('timestamp')->first(['timestamp'])?->timestamp;
    }

    public function reservations(): HasMany
    {
        return $this->hasMany(Reservation::class);
    }

    /**
     * Any payment-linked ownership must survive administrative account deletion.
     * Check before deletion side effects, within the account mutation transaction.
     */
    public function ownsFinancialRecords(): bool
    {
        return Payment::query()
            ->whereHas('reservation', fn ($query) => $query->where('user_id', $this->getKey()))
            ->orWhereHas('reservationIntent', fn ($query) => $query->where('user_id', $this->getKey()))
            ->exists();
    }

    public function createdBackups(): HasMany
    {
        return $this->hasMany(Backup::class, 'created_by');
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(Review::class);
    }

    public function collectedPayments(): HasMany
    {
        return $this->hasMany(Payment::class, 'collected_by');
    }

    /**
     * Role Check Helper methods
     */
    public function isSuperAdmin(): bool
    {
        return $this->role === UserRole::SUPERADMIN;
    }

    public function isAdmin(): bool
    {
        return $this->role === UserRole::ADMIN;
    }

    public function isManager(): bool
    {
        return $this->role === UserRole::MANAGER;
    }

    public function isReceptionist(): bool
    {
        return $this->role === UserRole::RECEPTIONIST;
    }

    public function isClient(): bool
    {
        return $this->role === UserRole::CLIENT;
    }

    /**
     * Get the email address that should be used for password reset.
     */
    public function getEmailForPasswordReset()
    {
        return $this->email;
    }

    /**
     * Get the email address that should be used for verification.
     */
    public function getEmailForVerification()
    {
        return $this->email;
    }

    /**
     * Send the password reset notification.
     *
     * Security: Uses custom notification that doesn't log sensitive information.
     */
    public function sendPasswordResetNotification($token)
    {
        $this->notify(new ResetPasswordNotification($token));
    }

    /**
     * Retire persisted bearer and email-keyed recovery credentials.
     * Call inside the transaction holding the current account row.
     */
    public function retireCredentials(?string $previousEmail = null): void
    {
        $this->tokens()->delete();
        DB::table(config('auth.passwords.users.table'))
            ->whereIn('email', array_unique([$this->email, $previousEmail ?? $this->email]))
            ->delete();
    }

    /**
     * Model event hooks
     *
     * Revoke all tokens when role or active status changes to prevent stale privileges.
     */
    protected static function booted(): void
    {
        static::updating(function (self $user): void {
            if ($user->isDirty('email')) {
                $user->email_verified_at = null;
            }
            if ($user->isDirty('email') || $user->isDirty('password')) {
                $user->remember_token = Str::random(60);
            }
        });

        static::updated(function (self $user): void {
            if ($user->wasChanged('email')) {
                $user->retireCredentials($user->getRawOriginal('email'));
            }
            // If role or active flag changed, invalidate all tokens (role escalation/activation safety)
            if ($user->wasChanged('role') || $user->wasChanged('active')) {
                // Inline rationale: Deleting tokens forces new tokens to be minted with up-to-date abilities
                $user->tokens()->delete();
            }
        });

        static::deleting(function (self $user): void {
            $user->retireCredentials();
        });
    }
}

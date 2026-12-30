<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Enums\StaffRight;
use App\Enums\StaffRole;
use App\Support\HallPackage;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token', 'active_session_token_hash', 'two_factor_secret', 'two_factor_recovery_codes'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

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
            'extra_roles' => 'array',
            'given_rights' => 'array',
            'taken_rights' => 'array',
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'array', // hashes only
            'two_factor_confirmed_at' => 'datetime',
        ];
    }

    /**
     * Whether they may approve what they made themselves: questions, exams and candidate lists. Only a
     * super admin may, and only by choosing to; everyone else needs a second person.
     */
    public function mayApproveOwnWork(): bool
    {
        return $this->hasStaffRole(StaffRole::SuperAdmin);
    }

    /**
     * The roles the person has now, their main one first. A role the organisation does not use gives nothing.
     *
     * @return list<StaffRole>
     */
    public function staffRoles(): array
    {
        $roles = array_map(fn ($role) => StaffRole::tryFrom((string) $role), array_unique([$this->role, ...($this->extra_roles ?? [])]));

        return array_values(array_filter($roles, fn (?StaffRole $role) => $role?->isAvailable()));
    }

    /** Whether they have the role, as their main one or another, and may sign in. */
    public function hasStaffRole(StaffRole $role): bool
    {
        return $this->is_active && in_array($role, $this->staffRoles(), true);
    }

    public function hasTwoFactor(): bool
    {
        return $this->two_factor_confirmed_at !== null;
    }

    /**
     * Super admins must have two-step sign-in, as they can change marks and everyone's access. Not on
     * an exam hall's computer, which holds no phone secrets.
     */
    public function mustHaveTwoFactor(): bool
    {
        return config('auth.staff_two_factor_required')
            && $this->hasStaffRole(StaffRole::SuperAdmin)
            && HallPackage::state() === null;
    }

    /** Turns off two-step sign-in. Written straight to the table, so a secret that cannot be read any more is no obstacle. */
    public function forgetTwoFactor(): void
    {
        self::whereKey($this->id)->update(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null]);
        $this->refresh();
    }

    /** Their roles in words, main one first. */
    public function roleLabel(): string
    {
        $labels = array_map(fn (StaffRole $role) => $role->label(), $this->staffRoles());

        return $labels === [] ? (string) StaffRole::tryFrom((string) $this->role)?->label() : implode(', ', $labels);
    }

    /**
     * What the person may do: the rights of all their roles and those given to them, less those taken away.
     * A super admin always has every right.
     *
     * @return list<StaffRight>
     */
    public function rights(): array
    {
        if (! $this->is_active) {
            return [];
        }

        $roles = $this->staffRoles();
        $isSuperAdmin = in_array(StaffRole::SuperAdmin, $roles, true);
        $given = $isSuperAdmin ? StaffRight::cases() : array_filter(array_map(StaffRight::tryFrom(...), $this->given_rights ?? []));
        $has = [...array_merge(...array_map(fn (StaffRole $role) => $role->rights(), $roles)), ...$given, ...array_map(fn (StaffRight $right) => $right->needs(), $given)];
        $taken = $isSuperAdmin ? [] : ($this->taken_rights ?? []);

        return array_values(array_filter(StaffRight::available(), fn (StaffRight $right) => in_array($right, $has, true)
            && ! in_array($right->value, $taken, true)
            && ! in_array($right->needs()?->value, $taken, true)));
    }

    public function hasRight(StaffRight $right): bool
    {
        return in_array($right, $this->rights(), true);
    }

    public function hasAnyRight(StaffRight ...$rights): bool
    {
        return array_any($this->rights(), fn (StaffRight $right) => in_array($right, $rights, true));
    }

    /** Whether the right was taken from them: it stops what a position, such as head of department, would allow. */
    public function hasLostRight(StaffRight $right): bool
    {
        return ! $this->hasStaffRole(StaffRole::SuperAdmin) && in_array($right->value, $this->taken_rights ?? [], true);
    }

    /** People who write questions see only their own, unless they also review or manage the bank. */
    public function seesAllQuestions(): bool
    {
        return $this->hasAnyRight(StaffRight::ReviewQuestions, StaffRight::ManageQuestions);
    }

    /** People with the role, as their main one or another. Also for the rule that checks a chosen person. */
    public function scopeWithRole(Builder $query, StaffRole $role): Builder
    {
        return self::whereRole($query, $role);
    }

    public static function whereRole(Builder $query, StaffRole $role): Builder
    {
        return $query->where(fn (Builder $query) => $query->where('role', $role->value)->orWhereJsonContains('extra_roles', $role->value));
    }
}

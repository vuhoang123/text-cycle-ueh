<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Collator;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Collection;
use Laravel\Sanctum\HasApiTokens;

#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    public static function sortByGivenName(Collection $students): Collection
    {
        $collator = new Collator('vi_VN');

        return $students->sort(function (object $left, object $right) use ($collator): int {
            $leftParts = preg_split('/\s+/u', trim($left->name), -1, PREG_SPLIT_NO_EMPTY);
            $rightParts = preg_split('/\s+/u', trim($right->name), -1, PREG_SPLIT_NO_EMPTY);

            return $collator->compare(end($leftParts) ?: '', end($rightParts) ?: '')
                ?: $collator->compare($left->name, $right->name)
                ?: $left->id <=> $right->id;
        })->values();
    }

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
            'is_active' => 'boolean',
        ];
    }
}

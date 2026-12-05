<?php

namespace App\Support;

use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Builder;

class AccountEmail
{
    /** Keep saved email text intact; account matching never uses LIKE or unaccent. */
    public static function matching(string $email): Builder
    {
        $query = User::query();
        $column = $query->getQuery()->getGrammar()->wrap('users.email');

        return $query->whereRaw('LOWER('.$column.') = LOWER(?)', [$email]);
    }

    public static function unique(?int $ignoreId = null): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail) use ($ignoreId): void {
            $query = self::matching((string) $value);
            if ($ignoreId !== null) {
                $query->whereKeyNot($ignoreId);
            }
            if ($query->exists()) {
                $fail(__('validation.unique', ['attribute' => $attribute]));
            }
        };
    }
}

<?php

namespace App\Support;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use LogicException;
use Normalizer;
use PDO;
use WeakMap;

final class TextSearch
{
    private static ?WeakMap $sqliteFunctions = null;

    public static function register(): void
    {
        Builder::macro('whereTextLike', function (string $column, string $pattern, string $boolean = 'and') {
            return TextSearch::whereLike($this, $column, $pattern, $boolean);
        });
        Builder::macro('orWhereTextLike', function (string $column, string $pattern) {
            return TextSearch::whereLike($this, $column, $pattern, 'or');
        });
        Builder::macro('whereTextEquals', function (string $column, string $value, string $boolean = 'and') {
            return TextSearch::whereEquals($this, $column, $value, $boolean);
        });
        Builder::macro('orWhereTextEquals', function (string $column, string $value) {
            return TextSearch::whereEquals($this, $column, $value, 'or');
        });
        Builder::macro('orderByNullable', function (string $column, string $direction = 'asc') {
            return TextSearch::orderNullable($this, $column, $direction);
        });
        Builder::macro('latestNullable', function (string $column = 'created_at') {
            return TextSearch::orderNullable($this, $column, 'desc');
        });
    }

    public static function whereLike(Builder $query, string $column, string $pattern, string $boolean): Builder
    {
        $connection = $query->getConnection();
        $wrapped = $connection->getQueryGrammar()->wrap($column);
        // Keep % and _ as the existing wildcards; backslashes and ! are literal.
        $pattern = str_replace('!', '!!', Normalizer::normalize($pattern, Normalizer::FORM_C) ?: $pattern);

        [$expression, $operator, $placeholder] = match ($connection->getDriverName()) {
            'pgsql' => ["public.unaccent(CAST({$wrapped} AS text))", 'ILIKE', 'public.unaccent(?)'],
            'mysql', 'mariadb' => [$wrapped, 'LIKE', '?'],
            'sqlite' => [self::foldSql($connection, $wrapped), 'LIKE', 'sid_text_fold(?)'],
            default => throw new LogicException('Unsupported text search database driver.'),
        };

        return $query->whereRaw("{$expression} {$operator} {$placeholder} ESCAPE '!'", [$pattern], $boolean);
    }

    public static function order(EloquentBuilder $query, string $column): EloquentBuilder
    {
        return self::orderExpression($query, $query->getConnection()->getQueryGrammar()->wrap($column));
    }

    /** The expression must be a fixed SQL fragment, never request input. */
    public static function orderExpression(EloquentBuilder $query, string $expression): EloquentBuilder
    {
        return $query->orderByRaw("CASE WHEN {$expression} IS NULL THEN 0 ELSE 1 END")
            ->orderByRaw(self::foldSql($query->getConnection(), "RTRIM({$expression})"));
    }

    public static function orderNullable(Builder $query, string $column, string $direction): Builder
    {
        if (! in_array($direction, ['asc', 'desc'], true)) {
            throw new LogicException('Invalid nullable sort direction.');
        }
        if ($query->getConnection()->getDriverName() === 'pgsql') {
            $wrapped = $query->getGrammar()->wrap($column);
            $nullRank = $direction === 'asc' ? 0 : 1;
            $valueRank = 1 - $nullRank;
            $query->orderByRaw("CASE WHEN {$wrapped} IS NULL THEN {$nullRank} ELSE {$valueRank} END");
        }

        return $query->orderBy($column, $direction);
    }

    public static function whereEquals(Builder $query, string $column, string $value, string $boolean): Builder
    {
        if (in_array($query->getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            return $query->where($column, '=', $value, $boolean);
        }
        $connection = $query->getConnection();
        $wrapped = $connection->getQueryGrammar()->wrap($column);
        $placeholder = self::foldSql($connection, '?');
        $value = rtrim(Normalizer::normalize($value, Normalizer::FORM_C) ?: $value, ' ');

        return $query->whereRaw(self::foldSql($connection, "RTRIM({$wrapped})").' = '.$placeholder, [$value], $boolean);
    }

    public static function counts(EloquentBuilder $query, string $column, bool $byTotal = false): Collection
    {
        $qualified = $query->getModel()->getTable().'.'.$column;
        $expression = $query->getConnection()->getQueryGrammar()->wrap($qualified);

        return self::aggregate($query, $expression, $column, ['total' => 'COUNT(*)'], $byTotal);
    }

    /** Integer counters only; expressions and aliases are fixed SQL, never user input. */
    public static function aggregate(EloquentBuilder $query, string $expression, string $label, array $aggregates, bool $byTotal = false): Collection
    {
        $model = $query->getModel();
        $table = $model->getTable();
        $connection = $query->getConnection();
        $grammar = $connection->getQueryGrammar();
        $id = $grammar->wrap($table.'.id');
        // Choose the label on the earliest matching row, independently of the
        // engine's arbitrary representative for case/accent-equivalent groups.
        $groups = (clone $query)->reorder()->selectRaw("MIN({$id}) as first_id")
            ->groupByRaw(self::foldSql($connection, "RTRIM({$expression})"));
        foreach ($aggregates as $alias => $aggregate) {
            $groups->selectRaw($aggregate.' as '.$grammar->wrap($alias));
        }
        $result = $model->newQuery()
            ->joinSub($groups, 'text_counts', fn ($join) => $join->on($table.'.id', '=', 'text_counts.first_id'))
            ->selectRaw($expression.' as '.$grammar->wrap($label));
        foreach (array_keys($aggregates) as $alias) {
            $result->addSelect('text_counts.'.$alias);
        }
        if ($byTotal) {
            $result->orderByDesc('text_counts.total');
        }

        return self::orderExpression($result, $expression)->orderBy($table.'.id')->get()
            ->map(function ($row) use ($label, $aggregates) {
                $values = [$label => $row->{$label}];
                foreach (array_keys($aggregates) as $alias) {
                    $values[$alias] = (int) $row->{$alias};
                }

                return (object) $values;
            });
    }

    public static function genderExpression(ConnectionInterface $connection): string
    {
        $expression = 'COALESCE(jenis_kelamin, gender)';
        $folded = self::foldSql($connection, "RTRIM({$expression})");

        return "CASE WHEN {$folded} = 'laki-laki' THEN 'Laki-laki' WHEN {$folded} = 'perempuan' THEN 'Perempuan' ELSE {$expression} END";
    }

    public static function values(EloquentBuilder $query, string $column): Collection
    {
        $wrapped = $query->getConnection()->getQueryGrammar()->wrap($column);

        return self::counts((clone $query)->whereNotNull($column)->whereRaw("RTRIM({$wrapped}) <> ''"), $column)
            ->pluck($column);
    }

    private static function foldSql(ConnectionInterface $connection, string $expression): string
    {
        if ($connection->getDriverName() === 'sqlite') {
            $pdo = $connection->getPdo();
            self::$sqliteFunctions ??= new WeakMap;
            if (! isset(self::$sqliteFunctions[$pdo])) {
                $pdo->sqliteCreateFunction('sid_text_fold', static function (?string $value): ?string {
                    if ($value === null) {
                        return null;
                    }
                    $decomposed = Normalizer::normalize($value, Normalizer::FORM_D) ?: $value;

                    return mb_strtolower(preg_replace('/\p{Mn}+/u', '', $decomposed) ?? $value, 'UTF-8');
                }, 1, PDO::SQLITE_DETERMINISTIC);
                self::$sqliteFunctions[$pdo] = true;
            }

            return "sid_text_fold({$expression})";
        }

        return match ($connection->getDriverName()) {
            'pgsql' => "LOWER(public.unaccent(CAST({$expression} AS text)))",
            'mysql', 'mariadb' => "LOWER({$expression})",
            default => throw new LogicException('Unsupported text grouping database driver.'),
        };
    }
}

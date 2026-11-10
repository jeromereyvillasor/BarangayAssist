<?php

namespace App\Http\Requests;

use Closure;
use Illuminate\Database\Eloquent\Builder;

/**
 * The `sort` query parameter of the paginated list endpoints (CP-06).
 *
 * Syntax: up to two comma-separated field names, each optionally prefixed with
 * "-" for descending order, for example `sort=-submitted_at` or `sort=status,-submitted_at`.
 *
 * Safety: the client's text never reaches the query. Each public field name is
 * looked up in sortable(), a fixed map to a database column chosen in code, and
 * the direction comes from a fixed asc/desc choice. Anything else is a 422.
 * The primary key is always added last, so equal values keep a stable order
 * across pages. Without `sort`, the endpoint's own default order is used.
 */
trait AcceptsSortParameter
{
    /** The most fields one request may sort by. */
    public const MAX_SORT_FIELDS = 2;

    /**
     * Public sort name => database column, or [column, [values in order]] for an
     * enum that must sort in its declared (workflow) order on every database.
     *
     * @return array<string, string|array{0: string, 1: array<int, string>}>
     */
    protected function sortable(): array
    {
        return [];
    }

    /** @return array<int, mixed> */
    protected function sortRules(): array
    {
        return ['nullable', 'string', 'max:100', function (string $attribute, mixed $value, Closure $fail) {
            if (! is_string($value)) {
                return; // arrays and other types already fail the "string" rule
            }
            $problem = $this->sortProblem($value);
            if ($problem !== null) {
                $fail($problem);
            }
        }];
    }

    /** Why the sort value is not acceptable, or null when it is. */
    private function sortProblem(string $value): ?string
    {
        $allowed = implode(', ', array_keys($this->sortable()));
        $fields = explode(',', $value);

        if (count($fields) > self::MAX_SORT_FIELDS) {
            return 'Sort by at most '.self::MAX_SORT_FIELDS.' fields.';
        }

        $seen = [];
        foreach ($fields as $field) {
            if ($field === '' || $field === '-') {
                return 'A sort field is empty. Use field names separated by commas, for example "-submitted_at".';
            }
            // \z (not $): "$" would also accept a trailing newline.
            if (preg_match('/^-?[a-z_]+\z/', $field) !== 1) {
                return "A sort field may contain only lower-case letters and underscores, with an optional leading \"-\". Allowed fields: {$allowed}.";
            }
            $name = ltrim($field, '-');
            if (! array_key_exists($name, $this->sortable())) {
                return "Unknown sort field. Allowed fields: {$allowed}.";
            }
            if (isset($seen[$name])) {
                return 'Each sort field may appear only once.';
            }
            $seen[$name] = true;
        }

        return null;
    }

    /**
     * The validated sort fields, in order, as [public name, descending?] pairs.
     * Empty when the request has no `sort`.
     *
     * @return array<int, array{0: string, 1: bool}>
     */
    public function sortFields(): array
    {
        $value = $this->validated('sort');
        if (! is_string($value) || $value === '') {
            return [];
        }

        return array_map(fn (string $field) => [ltrim($field, '-'), str_starts_with($field, '-')], explode(',', $value));
    }

    /**
     * Orders the query by the requested fields and then the primary key, or by
     * the endpoint's default order when no sort was requested.
     *
     * @param  Closure(Builder): mixed  $default
     */
    public function applySort(Builder $query, string $primaryKey, Closure $default): Builder
    {
        $fields = $this->sortFields();
        if ($fields === []) {
            $default($query);

            return $query;
        }

        $map = $this->sortable();
        $usedColumns = [];
        foreach ($fields as [$name, $descending]) {
            $direction = $descending ? 'desc' : 'asc';
            $spec = $map[$name];

            if (is_array($spec)) {
                // Enum in its declared order: CASE column WHEN ? THEN 0 WHEN ? THEN 1 ... END.
                // The column and the values come from code; the values are bound parameters.
                [$column, $values] = $spec;
                $bindings = [];
                foreach (array_values($values) as $position => $enumValue) {
                    array_push($bindings, $enumValue, $position);
                }
                $cases = implode(' ', array_fill(0, count($values), 'WHEN ? THEN ?'));
                $query->orderByRaw("CASE {$column} {$cases} END {$direction}", $bindings);
                $usedColumns[] = $column;
            } else {
                $query->orderBy($spec, $direction);
                $usedColumns[] = $spec;
            }
        }

        if (! in_array($primaryKey, $usedColumns, true)) {
            $query->orderBy($primaryKey);
        }

        return $query;
    }
}

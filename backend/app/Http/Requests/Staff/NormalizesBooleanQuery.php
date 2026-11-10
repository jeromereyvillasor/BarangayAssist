<?php

namespace App\Http\Requests\Staff;

/**
 * Query strings carry text, so a flag may arrive as "true" or "false". Laravel's
 * boolean rule accepts only true, false, 1, 0, "1", and "0", so the words
 * "true" and "false" (in any letter case) are turned into "1" and "0" before
 * validation. Any other value is left as sent and fails the boolean rule (422).
 */
trait NormalizesBooleanQuery
{
    /** @param  array<int, string>  $keys */
    protected function normalizeBooleanQuery(array $keys): void
    {
        $normalized = [];
        foreach ($keys as $key) {
            $value = $this->query($key);
            if (! is_string($value)) {
                continue;
            }
            $word = strtolower(trim($value));
            if ($word === 'true' || $word === 'false') {
                $normalized[$key] = $word === 'true' ? '1' : '0';
            }
        }

        if ($normalized !== []) {
            $this->merge($normalized);
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Text read from an address nobody validated. `?status[]=x` makes PHP hand over
 * an array, on which Request::string() fails with a server error; anything that
 * is not a single value counts as not given.
 */
final class ScalarInput
{
    public static function text(Request $request, string $key): string
    {
        $value = $request->input($key);

        return is_scalar($value) ? trim((string) $value) : '';
    }

    /**
     * The named values that are single ones.
     *
     * @param  list<string>  $keys
     * @return array<string, scalar>
     */
    public static function only(Request $request, array $keys): array
    {
        return array_filter($request->only($keys), is_scalar(...));
    }
}

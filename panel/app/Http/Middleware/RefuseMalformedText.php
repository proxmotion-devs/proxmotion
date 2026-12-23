<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * Query strings and form fields must be UTF-8. Other bytes cannot go into a
 * page's JSON or the database and ended as a server error there. A JSON body
 * needs no check: PHP does not decode one with such bytes.
 */
final class RefuseMalformedText
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! self::valid($request->query->all()) || ! self::valid($request->request->all())) {
            throw new BadRequestHttpException(__('The request contains text that is not valid UTF-8.'));
        }

        return $next($request);
    }

    /** @param  array<mixed>  $values */
    private static function valid(array $values): bool
    {
        foreach ($values as $key => $value) {
            if (! mb_check_encoding((string) $key, 'UTF-8')
                || (is_string($value) && ! mb_check_encoding($value, 'UTF-8'))
                || (is_array($value) && ! self::valid($value))) {
                return false;
            }
        }

        return true;
    }
}

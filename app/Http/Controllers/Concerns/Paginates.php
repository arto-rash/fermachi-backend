<?php

namespace App\Http\Controllers\Concerns;

use Illuminate\Http\Request;

/**
 * Resolves a safe page size from the request.
 *
 * Clients send `?per_page=` to control page size and `?page=` (handled by
 * Laravel's paginator) to walk the pages. We always clamp to [1, $max] and
 * fall back to $default, so a caller can never ask a list for an unbounded
 * page. Admin lists pass a larger $max; member-facing lists use the default.
 */
trait Paginates
{
    protected function perPage(Request $request, int $default = 20, int $max = 100): int
    {
        return min($max, max(1, $request->integer('per_page', $default)));
    }
}

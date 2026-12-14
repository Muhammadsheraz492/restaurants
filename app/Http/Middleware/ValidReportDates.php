<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * One rule for every report's date range.
 *
 * Each report read `from`/`to` its own way: most quietly fell back to a
 * default or swapped an inverted range and answered 200 with an empty or
 * different period, so a typo read as "no sales". A report now refuses a date
 * that is not a date, or a range that ends before it starts, before any
 * controller sees it.
 */
class ValidReportDates
{
    public function handle(Request $request, Closure $next): Response
    {
        $check = Validator::make($request->query(), [
            'from' => ['sometimes', 'nullable', 'date'],
            // Compared only when there is a start to compare with — without
            // one, the rule would read the word "from" as a date and fail.
            'to' => array_merge(['sometimes', 'nullable', 'date'], $request->filled('from') ? ['after_or_equal:from'] : []),
            'as_of' => ['sometimes', 'nullable', 'date'],
        ], [
            'from.date' => 'The start date is not a valid date.',
            'to.date' => 'The end date is not a valid date.',
            'to.after_or_equal' => 'The end date is before the start date.',
            'as_of.date' => 'The "as of" date is not a valid date.',
        ]);

        if ($check->fails()) {
            throw new ValidationException($check);
        }

        return $next($request);
    }
}

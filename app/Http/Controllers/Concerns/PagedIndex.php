<?php

namespace App\Http\Controllers\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * A list screen's rows, a page at a time.
 *
 * Lists used to return the first 200 or 500 rows and page through those in
 * the browser, so once a restaurant had traded for a while everything older
 * silently fell off the end. A screen that sends `page` now gets exactly that
 * page of the WHOLE result, with `per_page`, `sort` and `dir` honoured on the
 * server; a caller that sends no `page` (a picker, an export) keeps the old
 * capped list.
 *
 * `sort` is only ever one of the keys the controller names, mapped to its own
 * column or expression — a query string never reaches the SQL.
 */
trait PagedIndex
{
    /**
     * @param  array<string, string>  $sortable  screen column key => SQL column or expression
     * @return array{0: Collection, 1: array{page:int, per_page:int, total:int, last_page:int}|null}
     */
    protected function pageOf(Request $request, Builder $query, int $cap, array $sortable = []): array
    {
        if (! $request->filled('page')) {
            return [$query->limit($cap)->get(), null];
        }

        $perPage = min(100, max(1, (int) $request->query('per_page', 25)));
        $sort = (string) $request->query('sort', '');

        if ($sort !== '' && isset($sortable[$sort])) {
            $dir = $request->query('dir') === 'desc' ? 'desc' : 'asc';

            // The key breaks ties, so a page boundary never splits equal rows
            // differently from one request to the next.
            $query->reorder()
                ->orderByRaw($sortable[$sort].' '.$dir)
                ->orderBy($query->getModel()->getQualifiedKeyName(), $dir);
        }

        $page = $query->paginate($perPage, ['*'], 'page', max(1, (int) $request->query('page', 1)));

        return [$page->getCollection(), [
            'page' => $page->currentPage(),
            'per_page' => $page->perPage(),
            'total' => $page->total(),
            'last_page' => $page->lastPage(),
        ]];
    }
}

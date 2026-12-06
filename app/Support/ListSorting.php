<?php

namespace App\Support;

use App\Models\Client;
use Closure;
use Illuminate\Contracts\Database\Query\Builder as BuilderContract;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * Sorting an admin list by clicking a column heading.
 *
 * One convention for every list: ?sort=<key>&dir=asc|desc. The first click on
 * a heading sorts ascending, the next one descending.
 *
 * Each list hands over an allowlist that maps a public key to what is really
 * ordered by - a column, a subquery or a closure. The key in the query string
 * is only ever looked up in that list, so nothing a visitor types reaches the
 * query. A key that is not on it gives the list its own default order, the one
 * it had before headings could be clicked.
 *
 * The chosen order is remembered per list for the rest of the session: an
 * operator who sorted invoices by due date and went to open one comes back to
 * the same order, and the filter forms and status tabs, which do not carry the
 * sort in their links, keep it too. Asking for an order that is not on the list
 * - the reset links do so with RESET - forgets it.
 */
final class ListSorting
{
    /** The sort value the reset links send: not a key, so the list's default. */
    public const RESET = 'default';

    private const SESSION_PREFIX = 'admin_list_sort.';

    /**
     * @param  array<string, string|BuilderContract|Closure(Builder, string): void>  $columns
     */
    private function __construct(
        private readonly Request $request,
        private readonly array $columns,
        private readonly ?string $key,
        private readonly string $direction,
    ) {}

    /**
     * Read the order asked for, or the one remembered for this list.
     *
     * @param  string  $list  a name for the list, unique among the admin lists
     * @param  array<string, string|BuilderContract|Closure(Builder, string): void>  $columns
     */
    public static function for(Request $request, string $list, array $columns): self
    {
        $sessionKey = self::SESSION_PREFIX.$list;
        $session = $request->hasSession() ? $request->session() : null;

        if ($request->query->has('sort')) {
            $key = $request->query('sort');
            // Anything but a plain string - sort[]=x included - is not a key.
            $key = is_string($key) && array_key_exists($key, $columns) ? $key : null;
            $direction = self::normaliseDirection($request->query('dir'));

            if ($key === null) {
                $session?->forget($sessionKey);
            } else {
                $session?->put($sessionKey, ['sort' => $key, 'dir' => $direction]);
            }

            return new self($request, $columns, $key, $direction);
        }

        $remembered = $session?->get($sessionKey);

        // A key remembered from before a column was taken off the list is no
        // longer a key.
        if (is_array($remembered) && is_string($remembered['sort'] ?? null)
            && array_key_exists($remembered['sort'], $columns)) {
            return new self($request, $columns, $remembered['sort'], self::normaliseDirection($remembered['dir'] ?? null));
        }

        return new self($request, $columns, null, 'asc');
    }

    /**
     * Order the query. With no order chosen, the list's own default does it.
     *
     * @param  Closure(Builder): mixed  $default
     */
    public function apply(Builder $query, Closure $default): Builder
    {
        if ($this->key === null) {
            $default($query);

            return $query;
        }

        $column = $this->columns[$this->key];

        if ($column instanceof Closure) {
            $column($query, $this->direction);
        } else {
            $query->orderBy($column, $this->direction);
        }

        // Rows that tie - two invoices on the same date - would otherwise come
        // back in whatever order the database likes, and a row could show on
        // two pages or on none.
        $query->orderBy($query->getModel()->getQualifiedKeyName(), $this->direction);

        return $query;
    }

    /**
     * Carry the order on the page links, so it survives paging even where the
     * order came from the session rather than the address.
     */
    public function paginate(LengthAwarePaginator $paginator): LengthAwarePaginator
    {
        if ($this->key !== null) {
            $paginator->appends(['sort' => $this->key, 'dir' => $this->direction]);
        }

        return $paginator;
    }

    /** Whether an order other than the list's default is in force. */
    public function isActive(): bool
    {
        return $this->key !== null;
    }

    public function key(): ?string
    {
        return $this->key;
    }

    public function direction(): string
    {
        return $this->direction;
    }

    /**
     * Where a click on the heading for $key goes: ascending, or descending if
     * the list is already ascending by it. Filters stay; the page does not,
     * since page 4 of one order is not page 4 of another.
     */
    public function url(string $key): string
    {
        $direction = $this->key === $key && $this->direction === 'asc' ? 'desc' : 'asc';

        return $this->request->fullUrlWithQuery(['sort' => $key, 'dir' => $direction, 'page' => null]);
    }

    /** The list with no filters and its default order, forgetting the one remembered. */
    public function resetUrl(): string
    {
        return $this->request->url().'?'.http_build_query(['sort' => self::RESET]);
    }

    /** The arrow beside the heading the list is sorted by. */
    public function mark(string $key): string
    {
        if ($this->key !== $key) {
            return '';
        }

        return $this->direction === 'asc' ? ' ▲' : ' ▼';
    }

    /** The aria-sort value for a heading, so a screen reader hears the order too. */
    public function ariaSort(string $key): ?string
    {
        if ($this->key !== $key) {
            return null;
        }

        return $this->direction === 'asc' ? 'ascending' : 'descending';
    }

    /**
     * Order by the name of the client a row belongs to, as the lists print it:
     * first name, then last. A subquery rather than a join, so the list's own
     * columns stay unambiguous for its filters and search, and no row is
     * repeated. Rows with no client - a guest's ticket - come first ascending.
     *
     * @return Closure(Builder, string): void
     */
    public static function byClientName(string $foreignKey): Closure
    {
        return function (Builder $query, string $direction) use ($foreignKey): void {
            foreach (['first_name', 'last_name'] as $column) {
                $query->orderBy(
                    Client::query()->select($column)->whereColumn('clients.id', $foreignKey)->limit(1),
                    $direction
                );
            }
        };
    }

    private static function normaliseDirection(mixed $value): string
    {
        return is_string($value) && strtolower($value) === 'desc' ? 'desc' : 'asc';
    }
}

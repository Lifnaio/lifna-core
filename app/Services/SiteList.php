<?php

namespace App\Services;

use App\Models\Site;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * A workspace's sites, counted, filtered and ordered by the same summary each row shows, so the number that need
 * you, the filters and the order always agree with what is on the page.
 *
 * @phpstan-import-type SiteCard from SiteCardSummary
 */
class SiteList
{
    /** The first is the default. */
    public const array SHOW = ['all' => 'All statuses', 'attention' => 'Needs attention', 'working' => 'Working', 'not-live' => 'Not live'];

    /** The first is the default. */
    public const array SORT = ['attention' => 'Attention first', 'name' => 'Name', 'deployed' => 'Last deployed', 'newest' => 'Newest'];

    public const int GRID_UP_TO = 8;

    public function __construct(private readonly SiteCardSummary $cards) {}

    /**
     * @param  Collection<int, Site>  $sites  Newest first.
     * @param  array{q: string, show: string, sort: string, view: string}  $filters
     * @return array{sites: LengthAwarePaginator<int, Site>, cards: array<int, SiteCard>, matching: int, needYou: int}
     */
    public function page(Collection $sites, array $filters, int $page): array
    {
        $this->cards->preload($sites);
        $rows = $sites->toBase()->map(function (Site $site): array {
            $card = $this->cards->for($site);
            $keys = array_column($card['needs'], 'key');

            return [
                'site' => $site,
                'card' => $card,
                'rank' => match (true) {
                    array_intersect($keys, ['setup-failed', 'not-responding', 'deploy-failed', 'server-offline']) !== [] => 0,
                    $keys !== [] => 1,
                    default => 2,
                },
            ];
        });
        $needYou = $rows->where('rank', '<', 2)->count();
        $matching = $rows->count();

        $rows = match ($filters['show']) {
            'attention' => $rows->where('rank', '<', 2),
            'working' => $rows->filter(fn (array $row): bool => $row['card']['health']['tone'] === 'success'),
            'not-live' => $rows->filter(fn (array $row): bool => $row['card']['health']['tone'] !== 'success'),
            default => $rows,
        };
        $rows = match ($filters['sort']) {
            'name' => $rows->sortBy(fn (array $row): string => mb_strtolower($row['site']->name)),
            'deployed' => $rows->sortByDesc(fn (array $row): int => $row['card']['deploy']['at']),
            'newest' => $rows,
            default => $rows->sortBy('rank'),
        };

        $perPage = $filters['view'] === 'list' ? 50 : 24;
        $shown = $rows->values()->forPage($page, $perPage);
        $items = $shown->map(fn (array $row): Site => $row['site'])->values();
        // Icons are only read for the sites on this page.
        (new Collection($items->all()))->load('favicon');

        return [
            'sites' => new LengthAwarePaginator($items, $rows->count(), $perPage, $page),
            'cards' => $shown->mapWithKeys(fn (array $row): array => [$row['site']->id => $row['card']])->all(),
            'matching' => $matching,
            'needYou' => $needYou,
        ];
    }
}

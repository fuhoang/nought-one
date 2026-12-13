<?php

namespace App\Services;

use App\Models\Card;
use Carbon\CarbonImmutable;

class CardAnalytics
{
    public const RETENTION_DAYS = 30;

    public static function retentionCutoff(?CarbonImmutable $at = null): CarbonImmutable
    {
        return ($at ?? CarbonImmutable::now('UTC'))->utc()->startOfDay()->subDays(self::RETENTION_DAYS - 1);
    }

    public function report(Card $card, int $days, CarbonImmutable $at, bool $premium): array
    {
        $today = $at->utc()->startOfDay();
        $start = $today->subDays($days - 1);
        $availableFrom = $start->max(self::retentionCutoff($at));
        $aggregates = $card->events()->toBase()
            ->where('created_at', '>=', $availableFrom->toDateTimeString())
            ->where('created_at', '<', $today->addDay()->toDateTimeString())
            ->whereIn('event_type', ['view', 'link_click'])
            ->selectRaw("DATE(created_at) as date, COUNT(CASE WHEN event_type = 'view' THEN 1 END) as views, COUNT(CASE WHEN event_type = 'link_click' THEN 1 END) as link_clicks");
        if ($premium) {
            // Both breakdowns use one PostgreSQL statement snapshot. Only link rows have a null date.
            $rows = $aggregates->addSelect('card_link_id')
                ->groupByRaw('GROUPING SETS ((DATE(created_at)), (card_link_id))')->get();
            [$counts, $linkCounts] = $rows->partition(fn (object $row): bool => $row->date !== null);
            $clicks = $linkCounts->pluck('link_clicks', 'card_link_id');
        } else {
            $counts = $aggregates->groupByRaw('DATE(created_at)')->get();
        }
        $counts = $counts->keyBy('date');
        $daily = [];
        for ($day = $availableFrom; $day->lessThanOrEqualTo($today); $day = $day->addDay()) {
            $count = $counts->get($day->toDateString());
            $daily[] = ['date' => $day->toDateString(), 'views' => (int) ($count->views ?? 0), 'link_clicks' => (int) ($count->link_clicks ?? 0)];
        }

        $report = [
            'card_id' => $card->id,
            'period' => ['days' => $days, 'timezone' => 'UTC', 'from' => $start->toDateString(), 'to' => $today->toDateString()],
            'totals' => ['views' => array_sum(array_column($daily, 'views')), 'link_clicks' => array_sum(array_column($daily, 'link_clicks'))],
            'daily' => $daily,
        ];

        if ($premium) {
            $unattributed = (int) $clicks->pull('', 0);
            $links = $card->links()->get(['id', 'label', 'is_visible'])->map(fn ($link) => [
                'id' => $link->id,
                'label' => $link->label,
                'is_visible' => $link->is_visible,
                'clicks' => (int) $clicks->pull($link->id, 0),
            ]);
            $report['available_from'] = $availableFrom->toDateString();
            $report['link_performance'] = [
                'links' => $links,
                'unattributed_clicks' => $unattributed,
                'removed_link_clicks' => $clicks->sum(),
            ];
        }

        return $report;
    }
}

<?php

namespace App\Services;

use App\Models\Card;
use Carbon\CarbonImmutable;

class CardAnalytics
{
    public const RETENTION_DAYS = 30;

    public static function retentionCutoff(): CarbonImmutable
    {
        return CarbonImmutable::now('UTC')->startOfDay()->subDays(self::RETENTION_DAYS - 1);
    }

    public function report(Card $card, int $days): array
    {
        $today = CarbonImmutable::now('UTC')->startOfDay();
        $start = $today->subDays($days - 1);
        $counts = $card->events()->toBase()
            ->where('created_at', '>=', $start->toDateTimeString())
            ->where('created_at', '<', $today->addDay()->toDateTimeString())
            ->whereIn('event_type', ['view', 'link_click'])
            ->selectRaw("DATE(created_at) as date, COUNT(CASE WHEN event_type = 'view' THEN 1 END) as views, COUNT(CASE WHEN event_type = 'link_click' THEN 1 END) as link_clicks")
            ->groupByRaw('DATE(created_at)')->orderBy('date')->get()->keyBy('date');
        $daily = [];
        for ($day = $start; $day->lessThanOrEqualTo($today); $day = $day->addDay()) {
            $count = $counts->get($day->toDateString());
            $daily[] = ['date' => $day->toDateString(), 'views' => (int) ($count->views ?? 0), 'link_clicks' => (int) ($count->link_clicks ?? 0)];
        }

        return [
            'card_id' => $card->id,
            'period' => ['days' => $days, 'timezone' => 'UTC', 'from' => $start->toDateString(), 'to' => $today->toDateString()],
            'totals' => ['views' => array_sum(array_column($daily, 'views')), 'link_clicks' => array_sum(array_column($daily, 'link_clicks'))],
            'daily' => $daily,
        ];
    }
}

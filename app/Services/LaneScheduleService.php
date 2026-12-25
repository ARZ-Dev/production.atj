<?php

namespace App\Services;

use App\Models\Event;
use Carbon\Carbon;

/**
 * One event at a time on a preparation or line. A lane is the placeable alone:
 * the same mixer under two production lines is still one mixer. Planned,
 * running and paused events count; an ended one has freed its lane, whether it
 * ran at its planned time or not.
 */
class LaneScheduleService
{
    /** How long an event without a duration occupies — what the board draws. */
    public const DEFAULT_MINUTES = 60;

    /** How far back mixes may be pushed looking for free mixer time. */
    public const LOOK_BACK_DAYS = 31;

    /**
     * The first event already on the lane in [from, to), or null when it's
     * free. Back to back is fine: one may start the minute another ends.
     */
    public function conflict(string $placeableType, int $placeableId, $from, $to, array $exceptIds = []): ?Event
    {
        $from = Carbon::parse($from);
        $to   = $to ? Carbon::parse($to) : $from->copy()->addMinutes(self::DEFAULT_MINUTES);

        return $this->occupying($placeableType, [$placeableId], $from, $to, $exceptIds)
            ->with('eventType', 'recipe')
            ->orderBy('from_time')
            ->first();
    }

    /** "Preparation Bolacha" (Maria), 26 Dec 01:15 – 03:58 */
    public function describe(Event $event): string
    {
        $from = Carbon::parse($event->from_time);
        $to   = $event->to_time ? Carbon::parse($event->to_time) : $from->copy()->addMinutes(self::DEFAULT_MINUTES);

        return '"' . ($event->eventType?->name ?? $event->name) . '"'
            . ($event->recipe ? " ({$event->recipe->name})" : '')
            . ', ' . $from->format('d M H:i')
            . ' – ' . $to->format($to->isSameDay($from) ? 'H:i' : 'd M H:i')
            . ($event->to_time ? '' : ' (no duration, so it counts as ' . self::DEFAULT_MINUTES . ' min)');
    }

    /**
     * What each lane is busy with up to $until, looking LOOK_BACK_DAYS back
     * from $since: placeable id => [[from, to], …] timestamps.
     */
    public function busy(string $placeableType, array $placeableIds, Carbon $since, Carbon $until, array $exceptIds = []): array
    {
        $busy = array_fill_keys($placeableIds, []);

        $since = $since->copy()->subDays(self::LOOK_BACK_DAYS);

        foreach ($this->occupying($placeableType, $placeableIds, $since, $until, $exceptIds)->get(['id', 'placeable_id', 'from_time', 'to_time']) as $event) {
            $from = Carbon::parse($event->from_time)->getTimestamp();
            $to   = $event->to_time ? Carbon::parse($event->to_time)->getTimestamp() : $from + self::DEFAULT_MINUTES * 60;

            $busy[$event->placeable_id][] = [$from, $to];
        }

        return $busy;
    }

    /**
     * The latest moment, no later than $end, a job of $seconds can end without
     * overlapping any of the busy periods. Timestamps in and out.
     */
    public function latestEnd(array $busy, int $end, int $seconds): int
    {
        do {
            $blocking = array_filter($busy, fn(array $slot) => $slot[0] < $end && $slot[1] > $end - $seconds);

            if ($blocking) {
                $end = min(array_column($blocking, 0));
            }
        } while ($blocking);

        return $end;
    }

    /** Events not ended yet, placed on these lanes, that overlap [from, to). */
    protected function occupying(string $placeableType, array $placeableIds, Carbon $from, Carbon $to, array $exceptIds)
    {
        return Event::notEnded()
            ->where('placeable_type', $placeableType)
            ->whereIn('placeable_id', $placeableIds)
            ->whereNotIn('id', $exceptIds)
            ->where('from_time', '<', $to->format('Y-m-d H:i:s'))
            ->where(fn($q) => $q
                ->where('to_time', '>', $from->format('Y-m-d H:i:s'))
                ->orWhere(fn($q) => $q
                    ->whereNull('to_time')
                    ->where('from_time', '>', $from->copy()->subMinutes(self::DEFAULT_MINUTES)->format('Y-m-d H:i:s'))));
    }
}

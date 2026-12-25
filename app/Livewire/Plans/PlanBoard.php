<?php

namespace App\Livewire\Plans;

use App\Exports\PlanEventsExport;
use App\Livewire\Plans\Concerns\RunsLineRuns;
use App\Models\Event;
use App\Models\EventPauseActivity;
use App\Models\EventQuantity;
use App\Models\EventStatusLog;
use App\Models\EventType;
use App\Models\EventTypeItem;
use App\Models\Line;
use App\Models\Plan;
use App\Models\Preparation;
use App\Models\ProductionLine;
use App\Models\RecipeInput;
use App\Models\RecipeSideProduct;
use App\Models\ReportItem;
use App\Models\StockIn;
use App\Models\Waste;
use App\Services\ApiService;
use App\Services\InventoryService;
use App\Services\LaneScheduleService;
use App\Services\LineRunService;
use App\Services\PlanCarryOverService;
use App\Services\RecipeDurationService;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Url;
use Livewire\Component;
use Maatwebsite\Excel\Facades\Excel;

class PlanBoard extends Component
{
    use RunsLineRuns;

    public const EVENT_STATUS_LABELS = [
        'in_progress' => 'In Progress',
        'paused'      => 'Paused',
        'terminated'  => 'Ended',
    ];

    public const EVENT_TRANSITIONS = [
        'start'     => ['from' => [null], 'to' => 'in_progress'],
        'pause'     => ['from' => ['in_progress'], 'to' => 'paused'],
        'resume'    => ['from' => ['paused'], 'to' => 'in_progress'],
        'terminate' => ['from' => ['in_progress', 'paused'], 'to' => 'terminated'],
    ];

    public const LANE_ICONS = [
        'preparation' => 'egg-fried',
        'line'        => 'diagram-3',
    ];

    public Plan $plan;
    public $productionLines = [];
    public $unplacedEvents = [];
    public ?string $factoryName = null;
    public ?array $selectedEvent = null;

    // ─── Status-action modal state ────────────────────────────────────────────
    public ?array $eventAction = null;        // ['action', 'event_id', 'type_name', …]
    public array $actionInputs = [];          // start: recipe input rows
    public array $actionOutputs = [];         // terminate: produced item rows
    public array $actionSideProducts = [];    // terminate: side product rows
    public array $actionReconciliation = [];  // terminate: leftover reconciliation rows
                                              // (unverifiable-start event types only)
    public ?string $actionNotes = null;       // start/end global notes
    public ?string $actionReason = null;      // pause/resume reason
    public ?string $actionTime = null;        // when the action happened (defaults to now)
    public array $pauseEventTypes = [];       // emergency events: dropdown options
    public array $pauseActivityRows = [];     // emergency events: rows being added
    public ?array $endingActivity = null;     // emergency event being ended: ['id', 'time', 'note']

    // ─── History modal state ──────────────────────────────────────────────────
    public ?array $eventHistory = null;

    /** Per-request cache of items fetched from the API (id => data). */
    protected array $itemCache = [];

    /** Per-request cache of item type names (id => name), lazily loaded. */
    protected ?array $itemTypeNames = null;

    /** Per-request cache of resolved placeables ("Type:id" => model|null). */
    protected array $placeableCache = [];

    /** Per-request cache of warehouse names (id => name), lazily loaded. */
    protected ?array $warehouseNames = null;

    #[Url(except: 'board')]
    public string $view = 'board';

    // Which board grid is shown: planned (editable), actual (real run times
    // with emergency segments) or downtime (emergency events only).
    #[Url(except: 'planned')]
    public string $boardMode = 'planned';

    protected Collection $allEvents;

    protected ApiService $api;
    protected RecipeDurationService $durationService;
    protected PlanCarryOverService $carryOverService;
    protected InventoryService $inventory;
    protected LineRunService $lineRuns;
    protected LaneScheduleService $laneSchedule;

    public function boot(ApiService $api, RecipeDurationService $durationService, PlanCarryOverService $carryOverService, InventoryService $inventory, LineRunService $lineRuns, LaneScheduleService $laneSchedule): void
    {
        $this->api              = $api;
        $this->durationService  = $durationService;
        $this->carryOverService = $carryOverService;
        $this->inventory        = $inventory;
        $this->lineRuns         = $lineRuns;
        $this->laneSchedule     = $laneSchedule;
    }

    public function mount($id): void
    {
        authorizeRequest('production.plan-list');

        $this->loadPlan($id);

        if (!in_array($this->view, ['board', 'list'], true)) {
            $this->view = 'board';
        }

        if (!in_array($this->boardMode, ['planned', 'actual', 'downtime'], true)) {
            $this->boardMode = 'planned';
        }
    }

    public function updatedView($value): void
    {
        if (!in_array($value, ['board', 'list'], true)) {
            $this->view = 'board';
        }
    }

    public function updatedBoardMode($value): void
    {
        if (!in_array($value, ['planned', 'actual', 'downtime'], true)) {
            $this->boardMode = 'planned';
        }
    }

    protected function loadPlan(int $id): void
    {
        $this->plan = Plan::findOrFail($id);

        $this->productionLines = ProductionLine::with('preparations.eventTypes', 'lines.eventTypes')
            ->where('factory_id', $this->plan->factory_id)
            ->orderBy('name')
            ->get();

        $this->factoryName = null;

        if ($this->plan->factory_id) {
            $warehouses = $this->api->get('/v1/warehouses', ['related_to_production' => true])['data'] ?? [];
            $this->factoryName = collect($warehouses)->firstWhere('id', $this->plan->factory_id)['name'] ?? null;
        }
    }

    // ─── Date navigation: jump to the sibling plan (same factory) for the
    //     previous/next day, if one exists ─────────────────────────────────────
    public function goToPreviousDay()
    {
        return $this->navigateToDate(-1);
    }

    public function goToNextDay()
    {
        return $this->navigateToDate(1);
    }

    protected function navigateToDate(int $dayOffset)
    {
        $targetDate = Carbon::parse($this->plan->date)->addDays($dayOffset);

        $targetPlan = Plan::where('factory_id', $this->plan->factory_id)
            ->whereDate('date', $targetDate->format('Y-m-d'))
            ->first();

        if (!$targetPlan) {
            $this->dispatch('swal:error', [
                'title' => 'No plan found',
                'text'  => 'There is no plan for ' . $targetDate->format('d F Y') . ($this->factoryName ? " at {$this->factoryName}" : '') . '.',
            ]);

            return;
        }

        return redirect()->route('plans.view', array_filter([
            'id'   => $targetPlan->id,
            'view' => $this->view !== 'board' ? $this->view : null,
        ]));
    }

    protected function loadEvents(): void
    {
        $events = Event::with('eventType', 'recipe', 'productionLine', 'placeable', 'statusLogs', 'pauseActivities', 'recipe.stages')
            ->withExists(['pauseActivities as has_open_emergencies' => fn($q) => $q->whereNull('ended_at')])
            ->where('plan_id', $this->plan->id)
            ->orderBy('from_time')
            ->get();

        $this->unplacedEvents = $events->whereNull('placeable_id')->values();

        $this->allEvents = $events->concat($this->carryOverEvents());
    }

    /**
     * Placed events from earlier days (same factory) still running when
     * this board's day starts — they spill into this board from 00:00 up
     * to their end (or the whole day, for events spanning several days).
     */
    protected function carryOverEvents(): Collection
    {
        if (!$this->plan->factory_id) {
            return collect();
        }

        $dayStart = Carbon::parse($this->plan->date)->startOfDay();

        return Event::with('eventType', 'recipe', 'productionLine', 'placeable', 'statusLogs', 'pauseActivities', 'recipe.stages')
            ->where('plan_id', '!=', $this->plan->id)
            ->whereNotNull('placeable_id')
            ->whereNotNull('from_time')
            ->whereNotNull('to_time')
            ->where('from_time', '<', $dayStart)
            ->where('to_time', '>', $dayStart)
            ->whereHas('plan', fn($q) => $q->where('factory_id', $this->plan->factory_id))
            ->get()
            ->each(fn(Event $e) => $e->setAttribute('is_carry_over', true));
    }

    protected function adjacentPlan(string $direction): ?Plan
    {
        $query = Plan::where('factory_id', $this->plan->factory_id);

        return $direction === 'prev'
            ? $query->whereDate('date', '<', $this->plan->date)->orderByDesc('date')->first()
            : $query->whereDate('date', '>', $this->plan->date)->orderBy('date')->first();
    }

    // ─── List view ────────────────────────────────────────────────────────────

    /**
     * Every event on this board (placed, unplaced and carry-over) in
     * chronological order, for the list view.
     */
    public function listRows(): Collection
    {
        return $this->allEvents
            ->sortBy(fn(Event $e) => [$e->is_carry_over ? 0 : 1, $this->eventFromHour($e)])
            ->values();
    }

    /**
     * Actual run times for the list view, from the status logs: the first
     * "start" and the last "end" (terminate). Delay is how many minutes the
     * actual start ran past the planned from_time (positive = late, negative
     * = early, null = not started or not scheduled).
     */
    public function eventActualTimes(Event $event): array
    {
        $startLog = $event->statusLogs->firstWhere('action', 'start');
        $endLog   = $event->statusLogs->where('action', 'terminate')->last();

        $actualStart = $startLog ? $this->logHappenedAt($startLog) : null;
        $actualEnd   = $endLog ? $this->logHappenedAt($endLog) : null;

        $delay = null;
        if ($actualStart && $event->from_time) {
            $delay = (int) round(
                ($actualStart->getTimestamp() - Carbon::parse($event->from_time)->getTimestamp()) / 60
            );
        }

        return [
            'start'   => $actualStart,
            'end'     => $actualEnd,
            'running' => $startLog && !$endLog,
            'delay'   => $delay,
        ];
    }

    // ─── Calendar layout ──────────────────────────────────────────────────────
    //
    // One row per production line, its preparations and lines as lanes:
    //   ['key', 'label', 'production_line_id', 'lanes', 'empty']

    public function laneRows(): array
    {
        return array_map(function (array $row) {
            $row['lanes'] = array_map(fn(array $lane) => [
                'lane'   => $lane,
                'layout' => $this->layoutTracks(
                    $this->laneEvents($row['production_line_id'], $lane)
                        ->sortBy(fn(Event $e) => $this->eventFromHour($e))
                        ->values()
                ),
            ], $row['lanes']);

            return $row;
        }, $this->boardRows());
    }

    /** Row skeletons (lanes without events). */
    protected function boardRows(): array
    {
        return collect($this->productionLines)->map(fn($pl) => [
            'key'                => "pl-{$pl->id}",
            'label'              => $pl->name,
            'production_line_id' => $pl->id,
            'lanes'              => $this->laneList($pl)->all(),
            'empty'              => 'No preparations or lines attached to this production line.',
        ])->all();
    }

    protected function laneList($productionLine): Collection
    {
        return collect($productionLine->preparations->map(fn($p) => $this->lane('preparation', $p)))
            ->concat($productionLine->lines->map(fn($l) => $this->lane('line', $l)))
            ->values();
    }

    protected function lane(string $type, $placeable): array
    {
        return [
            'type' => $type,
            'id'   => $placeable->id,
            'name' => $placeable->name,
            'icon' => self::LANE_ICONS[$type] ?? 'diagram-3',
        ];
    }

    /**
     * Events on one lane. A preparation or line can sit under several
     * production lines, so a lane also matches on the production line.
     */
    protected function laneEvents(int $productionLineId, array $lane, ?Collection $events = null): Collection
    {
        return ($events ?? $this->allEvents)
            ->where('placeable_type', $this->classForAlias($lane['type']))
            ->where('placeable_id', $lane['id'])
            ->where('production_line_id', $productionLineId);
    }

    protected function layoutTracks(Collection $events): array
    {
        $items     = [];
        $trackEnds = [];

        foreach ($events as $event) {
            $fromHour  = $this->eventFromHour($event);
            $spanHours = $this->eventSpanHours($event);
            $end       = $fromHour + $spanHours;

            $track = null;
            foreach ($trackEnds as $i => $endHour) {
                if ($fromHour >= $endHour - 0.001) {
                    $track          = $i;
                    $trackEnds[$i]  = $end;
                    break;
                }
            }
            if ($track === null) {
                $trackEnds[] = $end;
                $track       = count($trackEnds) - 1;
            }

            $items[] = [
                'event'     => $event,
                'track'     => $track,
                'fromHour'  => $fromHour,
                'spanHours' => $spanHours,
            ];
        }

        return ['tracks' => max(count($trackEnds), 1), 'items' => $items];
    }

    protected function eventFromHour(Event $event): float
    {
        if (!$event->from_time) {
            return 0.0;
        }

        $dayStart = Carbon::parse($this->plan->date)->startOfDay()->getTimestamp();
        $from     = Carbon::parse($event->from_time)->getTimestamp();

        // Clamp into this board's 24h window — carry-overs start before it
        // and render from midnight.
        return max(0, min(($from - $dayStart) / 60, 24 * 60)) / 60;
    }

    protected function eventSpanHours(Event $event): float
    {
        if ($event->from_time && $event->to_time) {
            $dayStart = Carbon::parse($this->plan->date)->startOfDay()->getTimestamp();
            $dayEnd   = $dayStart + 24 * 60 * 60;

            // Only the part inside this board's day is drawn; the rest
            // renders on the neighbouring days' boards.
            $from = max(Carbon::parse($event->from_time)->getTimestamp(), $dayStart);
            $to   = min(Carbon::parse($event->to_time)->getTimestamp(), $dayEnd);

            return max(($to - $from) / 60, 15) / 60;
        }

        $minutes = $event->calculated_duration ?: $event->planned_duration;

        return $minutes ? max((float) $minutes, 15) / 60 : 1.0;
    }

    // ─── Actual & Downtime grids ──────────────────────────────────────────────

    /**
     * Lane rows for the read-only grids: 'actual' shows events at their real
     * run times (start → end status logs) with emergency events as red
     * segments; 'downtime' shows only the emergency events.
     */
    public function readonlyLaneRows(string $mode): array
    {
        $events = $this->allEvents->concat($this->eventsRunHereFromOtherPlans());

        return array_map(function (array $row) use ($mode, $events) {
            $row['lanes'] = array_map(function (array $lane) use ($mode, $row, $events) {
                $events = $this->laneEvents($row['production_line_id'], $lane, $events);

                $items = $mode === 'actual'
                    ? $this->actualItems($events)
                    : $this->downtimeItems($events);

                return [
                    'lane'   => $lane,
                    'layout' => $this->packTracks($items),
                ];
            }, $row['lanes']);

            return $row;
        }, $this->boardRows());
    }

    /**
     * Events planned for another day (same factory) that really ran on this
     * one — started early, late, or still running. They're part of what
     * happened on these lanes today.
     */
    protected function eventsRunHereFromOtherPlans(): Collection
    {
        if (!$this->plan->factory_id) {
            return collect();
        }

        $dayStart = Carbon::parse($this->plan->date)->startOfDay();
        $dayEnd   = $dayStart->copy()->addDay();
        $at       = DB::raw('COALESCE(happened_at, created_at)');

        return Event::with('eventType', 'recipe', 'productionLine', 'placeable', 'statusLogs', 'pauseActivities', 'recipe.stages')
            ->whereNotIn('id', $this->allEvents->pluck('id'))
            ->whereNotNull('placeable_id')
            ->whereNotNull('status')
            ->whereHas('plan', fn($q) => $q->where('factory_id', $this->plan->factory_id))
            ->whereHas('statusLogs', fn($q) => $q->where('action', 'start')->where($at, '<', $dayEnd))
            ->where(fn($q) => $q
                ->where('status', '!=', 'terminated')
                ->orWhereHas('statusLogs', fn($q) => $q->whereIn('action', ['start', 'terminate'])->where($at, '>=', $dayStart)))
            ->get();
    }

    /**
     * Where a real period is drawn: at its hours on this board's day or, for
     * one of this plan's own events that ran on another day altogether, at its
     * hours on the day it started — flagged, so the card says which day.
     *
     * @return array{0: float, 1: float, 2: Carbon, 3: bool}|null
     *         [from hour, span hours, day drawn, ran on another day]
     */
    protected function boardWindow(Event $event, Carbon $from, Carbon $to): ?array
    {
        $day = Carbon::parse($this->plan->date)->startOfDay();

        if ($hours = $this->hoursWindow($from, $to, $day)) {
            return [...$hours, $day, false];
        }

        if ((int) $event->plan_id !== (int) $this->plan->id) {
            return null;
        }

        $day   = $from->copy()->startOfDay();
        $hours = $this->hoursWindow($from, $to, $day);

        return $hours ? [...$hours, $day, true] : null;
    }

    /**
     * "07:10 – 08:15", with the date on a start that isn't on this board's day
     * and on an end that isn't on the start's: "25 Dec 07:10 – 08:15".
     */
    protected function periodLabel(Carbon $from, ?Carbon $to, string $openLabel): string
    {
        return $from->format($from->isSameDay(Carbon::parse($this->plan->date)) ? 'H:i' : 'd M H:i')
            . ' – ' . ($to ? $to->format($to->isSameDay($from) ? 'H:i' : 'd M H:i') : $openLabel);
    }

    /**
     * The real run window of an event: first start log → last end log, or
     * "still running" (now) when it hasn't been ended yet.
     */
    protected function actualWindow(Event $event): ?array
    {
        $startLog = $event->statusLogs->firstWhere('action', 'start');

        if (!$startLog) {
            return null;
        }

        $endLog  = $event->statusLogs->where('action', 'terminate')->last();
        $running = !$endLog;

        $start = $this->logHappenedAt($startLog);
        $end   = $endLog ? $this->logHappenedAt($endLog) : now();

        if ($end->lte($start)) {
            $end = $start->copy()->addMinutes(15);
        }

        return [$start, $end, $running];
    }

    protected function actualItems(Collection $events): array
    {
        $items = [];

        foreach ($events as $event) {
            $window = $this->actualWindow($event);

            if (!$window) {
                continue;
            }

            [$start, $end, $running] = $window;

            $drawn = $this->boardWindow($event, $start, $end);

            if (!$drawn) {
                continue;
            }

            [$fromHour, $spanHours, $day, $otherDay] = $drawn;

            $segments       = [];
            $emergencyCount = 0;

            foreach ($event->pauseActivities as $activity) {
                $segStart = $activity->happened_at ? Carbon::parse($activity->happened_at) : $activity->created_at;
                $segEnd   = $activity->ended_at ? Carbon::parse($activity->ended_at) : now();

                $segHours = $this->hoursWindow($segStart, $segEnd, $day);

                if (!$segHours) {
                    continue;
                }

                [$segFromHour, $segSpanHours] = $segHours;

                // Position relative to the card, clamped inside it.
                $left  = ($segFromHour - $fromHour) / $spanHours * 100;
                $width = $segSpanHours / $spanHours * 100;

                if ($left >= 100 || $left + $width <= 0) {
                    continue;
                }

                $left  = max($left, 0);
                $width = min($width, 100 - $left);

                $typeName = $activity->event_type_name ?: ($activity->eventType?->name ?? 'Emergency');

                $segments[] = [
                    'left'  => round($left, 2),
                    'width' => round(max($width, 1), 2),
                    'title' => $typeName . ': ' . $segStart->format('H:i') . ' – ' . ($activity->ended_at ? $segEnd->format('H:i') : 'ongoing'),
                ];
                $emergencyCount++;
            }

            $items[] = [
                'key'       => 'actual-' . $event->id . ($event->is_carry_over ?? false ? '-carry' : ''),
                'event_id'  => $event->id,
                'color'     => $event->eventType?->color ?? '#818cf8',
                'label'     => $event->eventType?->name ?? 'No type',
                'sub'       => $this->periodLabel($start, $running ? null : $end, 'now'),
                'title'     => ($event->eventType?->name ?? 'No type')
                    . ' — actual ' . $start->format('d M H:i') . ' – ' . ($running ? 'still running' : $end->format('d M H:i'))
                    . ($emergencyCount ? " · {$emergencyCount} emergency event" . ($emergencyCount > 1 ? 's' : '') : ''),
                'running'   => $running,
                'other_day' => $otherDay,
                'fromHour'  => $fromHour,
                'spanHours' => $spanHours,
                'segments'  => $segments,
            ];
        }

        return $items;
    }

    protected function downtimeItems(Collection $events): array
    {
        $items = [];

        foreach ($events as $event) {
            foreach ($event->pauseActivities as $activity) {
                $start   = $activity->happened_at ? Carbon::parse($activity->happened_at) : $activity->created_at;
                $ongoing = !$activity->ended_at;
                $end     = $activity->ended_at ? Carbon::parse($activity->ended_at) : now();

                $drawn = $this->boardWindow($event, $start, $end);

                if (!$drawn) {
                    continue;
                }

                [$fromHour, $spanHours, , $otherDay] = $drawn;

                $typeName = $activity->event_type_name ?: ($activity->eventType?->name ?? 'Emergency');

                $items[] = [
                    'key'       => 'downtime-' . $activity->id,
                    'event_id'  => $event->id,
                    'color'     => '#dc3545',
                    'label'     => $typeName,
                    'sub'       => $this->periodLabel($start, $ongoing ? null : $end, 'ongoing'),
                    'title'     => $typeName . ' — ' . ($event->eventType?->name ?? $event->name)
                        . ' · ' . $start->format('d M H:i') . ' – ' . ($ongoing ? 'ongoing' : $end->format('d M H:i'))
                        . ($activity->end_note ? ' · ' . $activity->end_note : ''),
                    'running'   => $ongoing,
                    'other_day' => $otherDay,
                    'fromHour'  => $fromHour,
                    'spanHours' => $spanHours,
                    'segments'  => [],
                ];
            }
        }

        return $items;
    }

    /**
     * Converts a datetime window to board hours, clipped to the given 24h
     * day; null when the window falls entirely outside it.
     */
    protected function hoursWindow($from, $to, Carbon $day): ?array
    {
        $dayStart = $day->getTimestamp();
        $dayEnd   = $dayStart + 24 * 60 * 60;

        $fromTs = max(Carbon::parse($from)->getTimestamp(), $dayStart);
        $toTs   = min(Carbon::parse($to)->getTimestamp(), $dayEnd);

        if ($toTs <= $fromTs) {
            return null;
        }

        return [
            ($fromTs - $dayStart) / 3600,
            max(($toTs - $fromTs) / 3600, 0.25),
        ];
    }

    /**
     * Same track packing as layoutTracks, for pre-computed item arrays.
     */
    protected function packTracks(array $items): array
    {
        usort($items, fn($a, $b) => $a['fromHour'] <=> $b['fromHour']);

        $trackEnds = [];

        foreach ($items as &$item) {
            $end   = $item['fromHour'] + $item['spanHours'];
            $track = null;

            foreach ($trackEnds as $i => $endHour) {
                if ($item['fromHour'] >= $endHour - 0.001) {
                    $track         = $i;
                    $trackEnds[$i] = $end;
                    break;
                }
            }

            if ($track === null) {
                $trackEnds[] = $end;
                $track       = count($trackEnds) - 1;
            }

            $item['track'] = $track;
        }
        unset($item);

        return ['tracks' => max(count($trackEnds), 1), 'items' => $items];
    }

    public function dropEvent(int $eventId, ?int $productionLineId, string $placeableAlias, int $placeableId, int $slot): void
    {
        authorizeRequest('production.event-create');

        $event = Event::with('eventType')
            ->where('plan_id', $this->plan->id)
            ->findOrFail($eventId);

        // A started event (ended included) stays where it is: its warehouse
        // and stock are tied to its lane, and its run is recorded against the
        // time it was planned for — neither another lane nor another time.
        if ($event->status) {
            $label = self::EVENT_STATUS_LABELS[$event->status] ?? $event->status;
            $this->dispatch('dropRejected', message: "\"{$event->eventType?->name}\" can't be moved — it is \"{$label}\".");

            return;
        }

        $placeableClass = $this->classForAlias($placeableAlias);

        if (!$placeableClass) {
            return;
        }

        // Preparations and lines always sit under a production line.
        if (!$productionLineId) {
            return;
        }

        $target = $placeableClass::find($placeableId);

        if (!$target || !$event->event_type_id || !$target->eventTypes()->where('event_types.id', $event->event_type_id)->exists()) {
            $this->dispatch('dropRejected', message: "\"{$event->eventType?->name}\" is not an allowed event type on \"" . ($target->name ?? 'this lane') . '".');

            return;
        }

        // A line run runs across a line's stations — only a line can take it.
        if ($placeableClass !== Line::class && $this->lineRuns->isRun($event)) {
            $this->dispatch('dropRejected', message: "\"{$event->recipe?->name}\" runs across a line's stations — drop it on a line.");

            return;
        }

        $currentLineId = $event->production_line_id === null ? null : (int) $event->production_line_id;

        $laneChanged = $currentLineId !== $productionLineId
            || $event->placeable_type !== $placeableClass
            || (int) $event->placeable_id !== $placeableId;

        // The board is divided into 15-minute slots (96 per day); the drop
        // reports which slot the card landed on.
        $slot    = max(0, min(95, $slot));
        $newFrom = Carbon::parse($this->plan->date)->startOfDay()
            ->addMinutes($slot * 15)
            ->format('Y-m-d H:i:s');

        $oldFrom = $event->from_time;

        $event->production_line_id = $productionLineId;
        $event->placeable_type     = $placeableClass;
        $event->placeable_id       = $placeableId;

        $hasRecipe = (bool) $event->eventType?->has_recipe;

        if ($hasRecipe && $laneChanged) {
            $event->calculated_duration = ($event->recipe_id && $event->item_id)
                ? $this->durationService->compute($event, $placeableClass, $placeableId)
                : null;
        }

        $event->from_time = $newFrom;

        $durationMinutes = $hasRecipe ? $event->calculated_duration : $event->planned_duration;
        $event->to_time   = $durationMinutes
            ? Carbon::parse($newFrom)->addMinutes((int) $durationMinutes)->format('Y-m-d H:i:s')
            : null;

        // One event at a time on a preparation or line. Nothing is saved yet,
        // so the card simply stays where it was.
        if ($other = $this->laneSchedule->conflict($placeableClass, $placeableId, $event->from_time, $event->to_time, [$event->id])) {
            $this->dispatch('dropRejected', message: "\"{$target->name}\" is already taken at that time by "
                . $this->laneSchedule->describe($other) . '.');

            return;
        }

        // Runs past midnight → link the event to the plan of the day it
        // ends on, creating that plan (and month plan) when missing.
        // Moved back before midnight → the link is cleared.
        ['to_plan_id' => $toPlanId, 'created' => $createdPlans] =
            $this->carryOverService->carryOverLink($this->plan, $event->from_time, $event->to_time);

        $event->to_plan_id = $toPlanId;
        $event->save();

        // The mixes planned for a run move with it.
        if ($oldFrom) {
            $mixPlans = $this->shiftPlannedMixes($event, $oldFrom);

            if ($message = $this->carryOverService->describeCreatedPlans($mixPlans)) {
                $this->dispatch('carryOverPlanCreated', message: "Its mixes start on another day — {$message}");
            }
        }

        if ($message = $this->carryOverService->describeCreatedPlans($createdPlans)) {
            $this->dispatch('carryOverPlanCreated', message: "This event runs past midnight — {$message}");
        }
    }

    public function unplaceEvent(int $eventId): void
    {
        authorizeRequest('production.event-create');

        $event = Event::with('eventType')->where('plan_id', $this->plan->id)->findOrFail($eventId);

        // A started event can't be unplaced — its warehouse and reserved stock
        // are tied to its placement.
        if ($event->status) {
            $label = self::EVENT_STATUS_LABELS[$event->status] ?? $event->status;
            $this->dispatch('dropRejected', message: "\"{$event->eventType?->name}\" can't be unplaced while it is \"{$label}\".");

            return;
        }

        $this->clearPlacement($event);
    }

    protected function clearPlacement(Event $event): void
    {
        $event->production_line_id  = null;
        $event->placeable_type      = null;
        $event->placeable_id        = null;
        $event->calculated_duration = null;
        $event->from_time           = null;
        $event->to_time             = null;
        $event->to_plan_id          = null;
        $event->save();
    }

    // ─── Event lifecycle ──────────────────────────────────────────────────────

    public function updateEventStatus(int $eventId, string $action): void
    {
        authorizeRequest('production.event-create');

        if (!isset(self::EVENT_TRANSITIONS[$action])) {
            return;
        }

        $event = Event::with('eventType.eventTypeItems', 'recipe.inputs', 'recipe.sideProducts')
            ->where('plan_id', $this->plan->id)
            ->findOrFail($eventId);

        if (!$this->assertTransitionAllowed($event, $action)) {
            return;
        }

        // A line run has one Stop for the whole line and for one station; a
        // stop of the whole line (a pause) is that modal's "whole line" choice.
        if ($action === 'pause' && $this->lineRuns->isRun($event)) {
            $this->openPauseActivities($eventId);
            $this->runStopScope = 'line';

            return;
        }

        // An event must be placed on a preparation or line before it
        // can be started — that placement determines which warehouse stock
        // moves from.
        if ($action === 'start' && !$event->placeable_id) {
            $this->dispatch('swal:error', [
                'title' => 'Event not placed',
                'text'  => 'Place this event on a preparation or line before starting it.',
            ]);

            return;
        }

        // Resuming or ending requires every emergency event to be closed first.
        if (in_array($action, ['resume', 'terminate'], true) && $this->blockedByOpenEmergencies($event, $action)) {
            return;
        }

        $this->resetActionForm();

        // A line run is started and ended from what is counted along the line;
        // nothing is taken at Start (see RunsLineRuns).
        if ($this->lineRuns->isRun($event) && in_array($action, ['start', 'terminate'], true)) {
            if (!($action === 'start' ? $this->prepareRunStartModal($event) : $this->prepareRunEndModal($event))) {
                return;
            }

            $this->dispatch('openEventActionModal');

            return;
        }

        // Every status change opens a modal: start records used items (recipe
        // inputs, or the event type's defined items) and the start time; end
        // records produced quantities and the end time; pause/resume a reason.
        match ($action) {
            'start'     => $this->prepareStartModal($event),
            'terminate' => $this->prepareTerminateModal($event),
            'pause'     => $this->preparePauseModal($event),
            'resume'    => $this->prepareResumeModal($event),
        };

        $this->dispatch('openEventActionModal');
    }

    protected function assertTransitionAllowed(Event $event, string $action, string $subject = 'an event'): bool
    {
        $current = $event->status ?: null;

        if (in_array($current, self::EVENT_TRANSITIONS[$action]['from'], true)) {
            return true;
        }

        $label = $current ? (self::EVENT_STATUS_LABELS[$current] ?? $current) : 'Planned';
        $verb  = $action === 'terminate' ? 'end' : $action;

        $this->dispatch('swal:error', [
            'title' => 'Action not allowed',
            'text'  => "You can't {$verb} {$subject} while it is \"{$label}\".",
        ]);

        return false;
    }

    protected function openEmergencyCount(int $eventId): int
    {
        return EventPauseActivity::where('event_id', $eventId)
            ->whereNull('ended_at')
            ->count();
    }

    /**
     * Resume/end are blocked while emergency events are still ongoing, so
     * every one of them gets an end time and note.
     */
    protected function blockedByOpenEmergencies(Event $event, string $action, string $subject = 'This event'): bool
    {
        // A line run's station stops are one machine down while the rest runs:
        // they don't keep the line from resuming, only from ending.
        if ($action === 'resume' && $this->lineRuns->isRun($event)) {
            return false;
        }

        $count = $this->openEmergencyCount($event->id);

        if ($count === 0) {
            return false;
        }

        $verb   = $action === 'terminate' ? 'ending' : 'resuming';
        $plural = $count > 1;
        $isRun  = $this->lineRuns->isRun($event);
        $noun   = $isRun ? 'station stop' : 'emergency event';

        $this->dispatch('swal:error', [
            'title' => 'Ongoing ' . $noun . 's',
            'text'  => "{$subject} has {$count} ongoing {$noun}" . ($plural ? 's' : '')
                . '. Use the "' . ($isRun ? 'Stop' : 'Emergency') . '" button to end ' . ($plural ? 'them' : 'it')
                . " before {$verb} the " . ($isRun ? 'run' : 'event') . '.',
        ]);

        return true;
    }

    protected function resetActionForm(): void
    {
        $this->eventAction        = null;
        $this->actionInputs       = [];
        $this->actionOutputs      = [];
        $this->actionSideProducts = [];
        $this->actionReconciliation = [];
        $this->actionNotes        = null;
        $this->actionReason       = null;
        $this->actionTime         = now()->format('Y-m-d\TH:i');
        $this->pauseEventTypes    = [];
        $this->pauseActivityRows  = [];
        $this->endingActivity     = null;

        $this->resetRunForm();
        $this->resetValidation();
    }

    protected function baseActionPayload(Event $event, string $action): array
    {
        return [
            'action'     => $action,
            'event_id'   => $event->id,
            'event_name' => $event->name,
            'type_name'  => $event->eventType?->name ?? 'No type',
            'color'      => $event->eventType?->color ?? '#818cf8',
        ];
    }

    protected function prepareStartModal(Event $event): void
    {
        $hasRecipe = (bool) $event->eventType?->has_recipe && $event->recipe;

        $this->actionInputs = $this->startRows($event);

        $this->eventAction = array_merge($this->baseActionPayload($event, 'start'), [
            'has_recipe'  => $hasRecipe,
            'batch_count' => $hasRecipe ? $this->batchCountFor($event) : 1,
        ]);
    }

    /** The event's rows for the start modal: recipe inputs, or the event type's items. */
    protected function startRows(Event $event): array
    {
        $hasRecipe = (bool) $event->eventType?->has_recipe && $event->recipe;

        $this->primeItems($event, $hasRecipe ? $event->recipe->inputs : ($event->eventType?->eventTypeItems ?? collect()));

        if ($hasRecipe) {
            // Recipe events: the recipe's inputs — stated per batch — times
            // the event's batch count.
            $batchCount = $this->batchCountFor($event);

            $rows = $event->recipe->inputs
                ->map(fn(RecipeInput $input) => $this->perBatchRow(
                    $input->item_type_id,
                    $input->item_id,
                    $input->item_unit_id,
                    (float) $input->quantity,
                    $batchCount,
                    recipeInputId: $input->id,
                ))
                ->values()
                ->all();
        } else {
            // Non-recipe events: the standard items defined on the event type,
            // each with its planned quantity as the "original".
            $rows = $this->eventTypeItemRows($event->eventType);
        }

        foreach ($rows as $i => $row) {
            $rows[$i]['role']    = 'lead';
            $rows[$i]['handoff'] = false;
        }

        return $this->withAvailableStock($event, $this->withPlannedAsActual($rows));
    }

    /**
     * Seed each start row's used quantity with its planned one, so the
     * operator only corrects what actually differed instead of retyping every
     * line. The field stays editable and nothing downstream tells a pre-filled
     * value apart from a typed one — the quantities are still validated and
     * still checked against live stock on submit.
     */
    protected function withPlannedAsActual(array $rows): array
    {
        foreach ($rows as $i => $row) {
            $planned = (float) ($row['planned_quantity'] ?? 0);

            if ($planned <= 0) {
                continue;
            }

            $rows[$i]['actual_quantity'] = $this->normalizeQuantity($planned);
            $rows[$i]['percentage']      = $this->percentageOf($planned, $planned);
        }

        return $rows;
    }

    /**
     * A quantity as it should sit in a bound number input: whole amounts as
     * ints so the field reads "30" rather than "30.0" next to a disabled
     * column showing "30".
     */
    protected function normalizeQuantity(float $quantity)
    {
        return $quantity == (int) $quantity ? (int) $quantity : $quantity;
    }

    /**
     * Decorate start rows with what is currently available in the warehouse
     * each item type is consumed from.
     *
     * Read once, when the modal opens — this is a hint for the operator, never
     * a gate. submitStart() re-reads the inventory through stockAvailable()
     * and the parent re-validates again on apply, so a stale number here can
     * neither let an unavailable start through nor block an available one.
     */
    protected function withAvailableStock(Event $event, array $rows): array
    {
        $pairs = [];

        foreach ($rows as $i => $row) {
            $warehouseId = $this->outWarehouseId($event, $row['item_type_id'] ?? null);
            $itemId      = (int) ($row['item_id'] ?? 0);
            $unitId      = (int) ($row['item_unit_id'] ?? 0);

            $rows[$i]['warehouse_id']       = $warehouseId;
            $rows[$i]['warehouse_name']     = $warehouseId ? $this->warehouseName($warehouseId) : null;
            $rows[$i]['available_quantity'] = null;

            if ($warehouseId && $itemId && $unitId) {
                $pairs[$warehouseId][$i] = [$itemId, $unitId];
            }
        }

        // One read per warehouse, not per row. Null (shown as "—") when the
        // warehouse's stock couldn't be read.
        foreach ($pairs as $warehouseId => $rowPairs) {
            $available = $this->inventory->availableMany($warehouseId, $rowPairs);

            foreach ($rowPairs as $i => [$itemId, $unitId]) {
                $rows[$i]['available_quantity'] = $available["{$itemId}:{$unitId}"];
            }
        }

        return $rows;
    }

    /** Warehouse names live in the parent service; fall back to the id when it's down. */
    protected function warehouseName(int $warehouseId): string
    {
        if ($this->warehouseNames === null) {
            // Unfiltered: a placeable can consume from a warehouse outside the
            // production module, and this is only ever used to label a row.
            $data = $this->api->get('/v1/warehouses')['data'] ?? [];
            $this->warehouseNames = collect($data)->pluck('name', 'id')->all();
        }

        return $this->warehouseNames[$warehouseId] ?? "Warehouse #{$warehouseId}";
    }

    /**
     * Quantity rows from an event type's defined items (item + unit + planned
     * quantity). Used for non-recipe start events and emergency events.
     */
    protected function eventTypeItemRows(?EventType $eventType): array
    {
        if (!$eventType) {
            return [];
        }

        return $eventType->eventTypeItems
            ->map(fn(EventTypeItem $item) => $this->quantityRow(
                $item->item_type_id,
                $item->item_id,
                $item->item_unit_id,
                (float) $item->quantity,
            ))
            ->values()
            ->all();
    }

    protected function prepareTerminateModal(Event $event): void
    {
        $hasRecipe = (bool) $event->eventType?->has_recipe && $event->recipe;

        [$this->actionOutputs, $this->actionSideProducts] = $this->producedRows($event);

        // Event types whose consumed quantities can't be verified at start were
        // started on their planned amounts; ending reconciles them against what
        // was really used and files the leftover.
        $this->actionReconciliation = $this->reconciliationRows($event);

        // Non-recipe events have nothing produced — the modal just collects
        // the end time and optional notes.
        $this->eventAction = array_merge($this->baseActionPayload($event, 'terminate'), [
            'has_recipe'  => $hasRecipe,
            'batch_count' => $this->batchCountFor($event),
        ]);
    }

    /**
     * The event's produced item and side products for the end modal.
     *
     * @return array{0: array, 1: array} [outputs, side products]
     */
    protected function producedRows(Event $event): array
    {
        if (!$event->eventType?->has_recipe || !$event->recipe) {
            return [[], []];
        }

        $recipe     = $event->recipe;
        $batchCount = $this->batchCountFor($event);

        $output = $this->perBatchRow(
            $recipe->item_type_id,
            $event->item_id ?: $recipe->item_id,
            $recipe->item_unit_id,
            (float) ($recipe->quantity_per_batch ?? 0),
            $batchCount,
        ) + [
            'role'    => 'lead',
            'handoff' => false,
        ];

        $sides = $recipe->sideProducts
            ->map(fn(RecipeSideProduct $side) => $this->perBatchRow(
                $side->item_type_id,
                $side->item_id,
                $side->item_unit_id,
                (float) $side->quantity,
                $batchCount,
                recipeSideProductId: $side->id,
            ) + ['role' => 'lead', 'handoff' => false])
            ->values()
            ->all();

        return [[$output], $sides];
    }

    /**
     * Leftover-reconciliation rows for the end modal: one per input quantity
     * recorded at start, with the actual used quantity pre-filled from it so
     * an event that consumed exactly what it took needs no edits.
     *
     * Empty unless the event type is flagged `start_items_unverifiable` — every
     * other event type keeps the original behaviour of confirming out exactly
     * what was held.
     */
    protected function reconciliationRows(Event $event, string $role = 'lead'): array
    {
        if (!$event->eventType?->start_items_unverifiable) {
            return [];
        }

        return $this->reservedInputQuantities($event)
            ->map(function (EventQuantity $qty) use ($event, $role) {
                $start = (float) $qty->actual_quantity;

                return [
                    'role'                 => $role,
                    'event_quantity_id'    => $qty->id,
                    'item_type_id'         => $qty->item_type_id ? (int) $qty->item_type_id : null,
                    'item_type_name'       => $this->itemTypeName($qty->item_type_id ? (int) $qty->item_type_id : null),
                    'item_id'              => $qty->item_id,
                    'item_unit_id'         => $qty->item_unit_id,
                    'item_name'            => $qty->item_name ?: ($qty->item_id ? "Item #{$qty->item_id}" : '—'),
                    'unit_name'            => $qty->unit_name,
                    // Where it was held; rows written before warehouse_id existed
                    // fall back to the placeable's routing, as confirm-out does.
                    'warehouse_id'         => $qty->warehouse_id
                        ? (int) $qty->warehouse_id
                        : $this->outWarehouseId($event, $qty->item_type_id ? (int) $qty->item_type_id : null),
                    'start_quantity'       => $start,
                    'actual_used_quantity' => $this->normalizeQuantity($start),
                    'remaining_quantity'   => 0,
                    'remaining_action'     => null,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * How many batches this event runs. Recipe quantities are stated per
     * batch, so consumed and produced amounts scale by it. batch_count is a
     * text column and is only set on recipe events — anything missing or not
     * a positive number means a single batch.
     */
    protected function batchCountFor(Event $event): float
    {
        $count = (float) str_replace(',', '', (string) $event->batch_count);

        return $count > 0 ? $count : 1.0;
    }

    /**
     * A recipe quantity's row (input, finished item or side product). The
     * recipe states the amount for one batch, so the planned total is that
     * amount × the event's batch count; both halves stay on the row so the
     * modals can show the multiplication rather than just its result. Rounded
     * to the 4 decimals event_quantities keeps, so 0.015 × 3 isn't 0.0449….
     */
    protected function perBatchRow(?int $itemTypeId, ?int $itemId, ?int $itemUnitId, float $perBatch, float $batchCount, ?int $recipeInputId = null, ?int $recipeSideProductId = null): array
    {
        return array_merge(
            $this->quantityRow(
                $itemTypeId,
                $itemId,
                $itemUnitId,
                round($perBatch * $batchCount, 4),
                recipeInputId: $recipeInputId,
                recipeSideProductId: $recipeSideProductId,
            ),
            [
                'per_batch_quantity' => $perBatch,
                'batch_count'        => $batchCount,
            ]
        );
    }

    protected function preparePauseModal(Event $event): void
    {
        // A line run's pause is the Stop modal's "whole line" (updateEventStatus).
        $this->eventAction = $this->baseActionPayload($event, 'pause');
    }

    protected function prepareResumeModal(Event $event): void
    {
        $pauseLog = $this->latestPauseLog($event->id);
        $pausedAt = $pauseLog ? $this->logHappenedAt($pauseLog) : null;

        // Emergency events of this pause; for pauses recorded before status
        // logging existed (no pause log), fall back to all of the event's.
        $activities = $pauseLog
            ? $this->activitiesFor($pauseLog)
            : $this->eventActivities($event->id);

        $expectedTotal = collect($activities)->sum(fn($a) => (int) ($a['expected_duration'] ?? 0)) ?: null;

        $this->eventAction = array_merge($this->baseActionPayload($event, 'resume'), [
            'activities'        => $activities,
            'pause_reason'      => $pauseLog?->reason,
            'expected_duration' => $expectedTotal,
            'paused_at'         => $pausedAt?->format('d M Y H:i'),
            'paused_at_raw'     => $pausedAt?->format('Y-m-d H:i:s'),
            'actual_duration'   => $pausedAt ? $this->minutesBetween($pausedAt, now()) : null,
        ]);
    }

    /**
     * When a status change happened: the user-entered time, falling back to
     * the row's insert time for logs recorded before the time field existed.
     */
    protected function logHappenedAt(EventStatusLog $log): Carbon
    {
        return $log->happened_at ? Carbon::parse($log->happened_at) : $log->created_at;
    }

    protected function latestPauseLog(int $eventId): ?EventStatusLog
    {
        return EventStatusLog::where('event_id', $eventId)
            ->where('action', 'pause')
            ->latest('id')
            ->first();
    }

    /**
     * Activities (Cleaning, Maintenance, …) recorded under a pause log.
     */
    protected function activitiesFor(?EventStatusLog $pauseLog): array
    {
        if (!$pauseLog) {
            return [];
        }

        return $pauseLog->pauseActivities()
            ->with('eventType', 'quantities')
            ->orderBy('id')
            ->get()
            ->map(fn(EventPauseActivity $activity) => $this->activityRow($activity))
            ->all();
    }

    /**
     * Every activity ever recorded for an event, across all its pauses.
     */
    protected function eventActivities(int $eventId): array
    {
        return EventPauseActivity::with('eventType', 'quantities')
            ->where('event_id', $eventId)
            ->orderBy('id')
            ->get()
            ->map(fn(EventPauseActivity $activity) => $this->activityRow($activity))
            ->all();
    }

    protected function activityRow(EventPauseActivity $activity): array
    {
        $startedAt = $activity->happened_at ? Carbon::parse($activity->happened_at) : $activity->created_at;

        return [
            'id'                => $activity->id,
            'type_name'         => $activity->event_type_name ?: ($activity->eventType?->name ?? '—'),
            // A line run's station stop: which station.
            'station'           => $activity->station_name ?: null,
            'reason'            => $activity->reason,
            'expected_duration' => $activity->expected_duration,
            'at'                => $startedAt->format('d M Y H:i'),
            'by'                => $activity->created_by_name,
            'ended_at'          => $activity->ended_at ? Carbon::parse($activity->ended_at)->format('d M Y H:i') : null,
            'end_note'          => $activity->end_note,
            'actual_duration'   => $activity->ended_at ? $this->minutesBetween($startedAt, $activity->ended_at) : null,
            'items'             => $activity->quantities->map(fn(EventQuantity $qty) => [
                'item_name' => $qty->item_name ?: ($qty->item_id ? "Item #{$qty->item_id}" : '—'),
                'unit_name' => $qty->unit_name,
                'quantity'  => (float) $qty->actual_quantity,
            ])->all(),
        ];
    }

    protected function minutesBetween($from, $to): int
    {
        return max(0, (int) round(Carbon::parse($from)->diffInMinutes(Carbon::parse($to))));
    }

    /**
     * The user-entered action time, falling back to now.
     */
    protected function parsedActionTime(): Carbon
    {
        return $this->actionTime ? Carbon::parse($this->actionTime) : now();
    }

    /**
     * One row of the quantity tables shown in the start/terminate modals.
     * Item and unit names come from the items API (cached per request).
     */
    protected function quantityRow(?int $itemTypeId, ?int $itemId, ?int $itemUnitId, float $planned, ?int $recipeInputId = null, ?int $recipeSideProductId = null): array
    {
        [$itemName, $unitName] = $this->itemAndUnitNames($itemId, $itemUnitId);

        return [
            'recipe_input_id'        => $recipeInputId,
            'recipe_side_product_id' => $recipeSideProductId,
            'item_type_id'           => $itemTypeId,
            'item_type_name'         => $this->itemTypeName($itemTypeId),
            'item_id'                => $itemId,
            'item_unit_id'           => $itemUnitId,
            'item_name'              => $itemName,
            'unit_name'              => $unitName,
            'planned_quantity'       => $planned,
            'actual_quantity'        => null,
            'percentage'             => null,
        ];
    }

    /**
     * Resolve an item type id to its name (Raw Material, Packaging, …) from
     * the external item-types list, loaded once per request.
     */
    protected function itemTypeName(?int $itemTypeId): ?string
    {
        if (!$itemTypeId) {
            return null;
        }

        if ($this->itemTypeNames === null) {
            $this->itemTypeNames = collect($this->api->get('/v1/item-types')['data'] ?? [])
                ->pluck('name', 'id')
                ->all();
        }

        return $this->itemTypeNames[$itemTypeId] ?? null;
    }

    /**
     * Load the items of these lines (recipe inputs, event type items) from
     * their source warehouses' item lists — one call per warehouse instead of
     * one per item, which took seconds on a long recipe. What a list doesn't
     * have (an item the warehouse isn't set to hold, or one made inactive) is
     * still fetched on its own by itemAndUnitNames().
     */
    protected function primeItems(Event $event, Collection $lines): void
    {
        $lines
            ->filter(fn($line) => $line->item_id && !array_key_exists($line->item_id, $this->itemCache))
            ->unique('item_id')
            ->groupBy(fn($line) => $this->outWarehouseId($event, $line->item_type_id) ?? 0)
            ->each(function (Collection $lines, int $warehouseId) {
                // For one or two, asking for just those is the smaller read.
                if (!$warehouseId || $lines->count() < 3) {
                    return;
                }

                $items = $this->api->get("/v1/warehouses/{$warehouseId}/items")['data'] ?? [];

                $this->itemCache += collect($items)
                    ->whereIn('id', $lines->pluck('item_id'))
                    ->keyBy('id')
                    ->all();
            });
    }

    protected function itemAndUnitNames(?int $itemId, ?int $itemUnitId): array
    {
        if (!$itemId) {
            return [null, null];
        }

        if (!array_key_exists($itemId, $this->itemCache)) {
            $this->itemCache[$itemId] = $this->api->get("/v1/items/{$itemId}")['data'] ?? [];
        }

        $item = $this->itemCache[$itemId];
        $unit = collect($item['units'] ?? [])->firstWhere('id', $itemUnitId);

        $unitName = $unit
            ? ($unit['name'] ?? '') . (!empty($unit['symbol']) ? " ({$unit['symbol']})" : '')
            : null;

        return [$item['name'] ?? "Item #{$itemId}", $unitName ?: null];
    }

    /**
     * Recalculations for the action modals. The quantity inputs bind deferred,
     * so these run when the modal is submitted (or on the next round trip)
     * rather than per keystroke — the browser keeps the derived columns live
     * while typing, using the same formulas.
     */
    public function updated($property, $value): void
    {
        if (preg_match('/^(actionInputs|actionOutputs|actionSideProducts)\.(\d+)\.actual_quantity$/', $property, $matches)) {
            $rows  = $matches[1];
            $index = (int) $matches[2];

            $this->{$rows}[$index]['percentage'] = $this->percentageOf(
                $this->{$rows}[$index]['planned_quantity'] ?? null,
                $value
            );
        }

        // Keep "remaining" in step with the actual used quantity at end.
        if (preg_match('/^actionReconciliation\.(\d+)\.actual_used_quantity$/', $property, $matches)) {
            $this->recalcRemaining((int) $matches[1]);
        }

        // Picking an emergency event type loads the items it may consume.
        if (preg_match('/^pauseActivityRows\.(\d+)\.event_type_id$/', $property, $matches)) {
            $this->loadPauseActivityItems((int) $matches[1], $value);
        }

        // "% difference" for an emergency item's used quantity.
        if (preg_match('/^pauseActivityRows\.(\d+)\.items\.(\d+)\.quantity$/', $property, $matches)) {
            $rowIndex  = (int) $matches[1];
            $itemIndex = (int) $matches[2];

            if (isset($this->pauseActivityRows[$rowIndex]['items'][$itemIndex])) {
                $this->pauseActivityRows[$rowIndex]['items'][$itemIndex]['percentage'] = $this->percentageOf(
                    $this->pauseActivityRows[$rowIndex]['items'][$itemIndex]['planned_quantity'] ?? null,
                    $value
                );
            }
        }

        // An hourly count's figures follow its time and counter reading.
        if (($this->eventAction['action'] ?? null) === 'count' && in_array($property, ['actionTime', 'runCount.counter'], true)) {
            // A refused time's error goes with the time; the preview warns
            // again if the new one is still too early.
            if ($property === 'actionTime') {
                $this->resetErrorBag('actionTime');
            }

            $this->refreshCountPreview();
        }

        // Changing the resume time re-computes the pause's actual duration.
        if ($property === 'actionTime'
            && ($this->eventAction['action'] ?? null) === 'resume'
            && !empty($this->eventAction['paused_at_raw'])
            && strtotime((string) $value) !== false
        ) {
            $this->eventAction['actual_duration'] = $this->minutesBetween($this->eventAction['paused_at_raw'], $value);
        }
    }

    /**
     * Remaining = what was taken for the event − what was actually used.
     * Recomputed server-side so the disabled field and the inventory movement
     * can never disagree with the entered quantity. Clamped at zero: using
     * more than was taken is rejected by validation, not silently negated.
     *
     * A row with nothing left over needs no disposition, so the dropdown is
     * cleared (and disabled in the view) as soon as it balances.
     */
    protected function recalcRemaining(int $index): void
    {
        if (!isset($this->actionReconciliation[$index])) {
            return;
        }

        $row  = $this->actionReconciliation[$index];
        $used = $row['actual_used_quantity'];
        $used = is_numeric($used) ? (float) $used : 0.0;

        $remaining = max(0.0, round((float) ($row['start_quantity'] ?? 0) - $used, 4));

        $this->actionReconciliation[$index]['remaining_quantity'] = $remaining;

        if ($remaining <= 0) {
            $this->actionReconciliation[$index]['remaining_action'] = null;
        }
    }

    /**
     * Variance between actual and planned: (actual − planned) / planned × 100.
     * Negative = under the original quantity, positive = over.
     */
    protected function percentageOf($planned, $actual): ?float
    {
        if ($actual === null || $actual === '' || !is_numeric($actual) || (float) $planned <= 0) {
            return null;
        }

        return round(((float) $actual - (float) $planned) / (float) $planned * 100, 2);
    }

    // ─── Pause activities (Cleaning, Maintenance, … while paused) ─────────────

    public function openPauseActivities(int $eventId): void
    {
        authorizeRequest('production.event-create');

        $event = Event::with('eventType')
            ->where('plan_id', $this->plan->id)
            ->findOrFail($eventId);

        $isRun    = $this->lineRuns->isRun($event);
        $isPaused = $event->status === 'paused';
        // A line run's station stop is one machine down while the line runs
        // on, so it can be recorded while running as well as while paused.
        $canAdd   = $isPaused || ($isRun && $event->status === 'in_progress');

        // Open while one can be added, and for any event that still has
        // ongoing emergency events, so they can always be ended.
        if (!$canAdd && $this->openEmergencyCount($event->id) === 0) {
            $this->dispatch('swal:error', [
                'title' => 'Action not allowed',
                'text'  => $isRun
                    ? 'Station stops can only be recorded while the run is running or paused.'
                    : 'Emergency events can only be added while the event is paused.',
            ]);

            return;
        }

        $this->resetActionForm();

        $this->pauseEventTypes = EventType::where('has_recipe', false)
            ->orderBy('name')
            ->get(['id', 'name', 'duration'])
            ->map(fn(EventType $type) => [
                'id'       => $type->id,
                'name'     => $type->name,
                'duration' => $type->duration,
            ])
            ->all();

        $this->pauseActivityRows = [$this->blankPauseActivityRow()];

        $pauseLog = $this->latestPauseLog($event->id);

        $this->eventAction = array_merge($this->baseActionPayload($event, 'activities'), [
            'pause_log_id'        => $pauseLog?->id,
            'paused_at'           => $pauseLog ? $this->logHappenedAt($pauseLog)->format('d M Y H:i') : null,
            'paused'              => $isPaused,
            // New ones can only be added while paused (or, on a line run, while
            // running); otherwise the modal is just for ending the ongoing ones.
            'can_add'             => $canAdd,
            'run'                 => $isRun,
            // A running line can also be stopped as a whole from here (a pause).
            'can_stop_line'       => $isRun && $event->status === 'in_progress',
            'stations'            => $isRun ? $this->runStations($event) : [],
            // All activities ever recorded for the event, so earlier pauses
            // (and legacy pauses without a log) stay visible.
            'existing_activities' => $this->eventActivities($event->id),
        ]);

        $this->dispatch('openEventActionModal');
    }

    public function addPauseActivityRow(): void
    {
        $this->pauseActivityRows[] = $this->blankPauseActivityRow();
    }

    protected function blankPauseActivityRow(): array
    {
        return ['event_type_id' => null, 'station_id' => null, 'items' => []];
    }

    /**
     * The items consumed during an emergency event, taken from the standard
     * items defined on the selected event type — each with its planned
     * quantity as the "original" to compare the used quantity against.
     */
    protected function loadPauseActivityItems(int $index, $eventTypeId): void
    {
        if (!isset($this->pauseActivityRows[$index])) {
            return;
        }

        $eventType = $eventTypeId ? EventType::with('eventTypeItems')->find((int) $eventTypeId) : null;

        if (!$eventType) {
            $this->pauseActivityRows[$index]['items'] = [];

            return;
        }

        $this->pauseActivityRows[$index]['items'] = $eventType->eventTypeItems
            ->map(function (EventTypeItem $item) {
                [$itemName, $unitName] = $this->itemAndUnitNames($item->item_id, $item->item_unit_id);

                return [
                    'item_type_id'     => $item->item_type_id,
                    'item_type_name'   => $this->itemTypeName($item->item_type_id) ?: 'Other',
                    'item_id'          => $item->item_id,
                    'item_name'        => $itemName,
                    'item_unit_id'     => $item->item_unit_id,
                    'unit_name'        => $unitName,
                    'planned_quantity' => (float) $item->quantity,
                    'quantity'         => null,
                    'percentage'       => null,
                ];
            })
            ->values()
            ->all();
    }

    public function removePauseActivityRow(int $index): void
    {
        if (count($this->pauseActivityRows) <= 1) {
            return;
        }

        unset($this->pauseActivityRows[$index]);
        $this->pauseActivityRows = array_values($this->pauseActivityRows);
    }

    // ─── Ending an emergency event (time + note) ──────────────────────────────

    public function beginEndActivity(int $activityId): void
    {
        $this->endingActivity = [
            'id'   => $activityId,
            'time' => now()->format('Y-m-d\TH:i'),
            'note' => null,
        ];

        $this->resetValidation();
    }

    public function cancelEndActivity(): void
    {
        $this->endingActivity = null;
        $this->resetValidation();
    }

    public function submitEndActivity(): void
    {
        authorizeRequest('production.event-create');

        if (!$this->endingActivity) {
            return;
        }

        $this->validate(
            [
                'endingActivity.time' => 'required|date',
                'endingActivity.note' => 'nullable|string',
            ],
            ['endingActivity.time.required' => 'Please enter the end time.', 'endingActivity.time.date' => 'Please enter a valid end time.']
        );

        $activity = EventPauseActivity::with('quantities', 'event')
            ->whereHas('event', fn($q) => $q->where('plan_id', $this->plan->id))
            ->whereNull('ended_at')
            ->findOrFail($this->endingActivity['id']);

        // Each recorded quantity remembers the warehouse it was held in; older
        // rows fall back to the placeable's default source store.
        $fallbackWarehouseId = $activity->event ? $this->outWarehouseId($activity->event) : null;
        $endedAt             = Carbon::parse($this->endingActivity['time']);

        DB::beginTransaction();
        try {
            $activity->update([
                'ended_at' => $endedAt->format('Y-m-d H:i:s'),
                'end_note' => $this->endingActivity['note'] ?: null,
            ]);

            // The items used were held in process when the emergency was added
            // — confirm them out of stock now that it has ended.
            $this->inventory->applyOrFail(
                $this->confirmOutOpsByWarehouse($activity->quantities, $fallbackWarehouseId)
            );

            // Mark them confirmed out for the activity report.
            $activity->quantities()->whereNull('confirmed_at')->update(['confirmed_at' => $endedAt]);

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->dispatch('swal:error', [
                'title' => 'Cannot end emergency event',
                'text'  => $e->getMessage(),
            ]);

            return;
        }

        $this->endingActivity = null;

        // Refresh the list shown in the open modal.
        if (($this->eventAction['action'] ?? null) === 'activities') {
            $this->eventAction['existing_activities'] = $this->eventActivities($this->eventAction['event_id']);
        }
    }

    protected function submitPauseActivities(Event $event): void
    {
        $isRun = $this->lineRuns->isRun($event);

        if (!($event->status === 'paused' || ($isRun && $event->status === 'in_progress'))) {
            $this->dispatch('swal:error', [
                'title' => 'Action not allowed',
                'text'  => $isRun
                    ? 'Station stops can only be recorded while the run is running or paused.'
                    : 'Emergency events can only be added while the event is paused.',
            ]);
            $this->closeActionModal();

            return;
        }

        $allowedIds = collect($this->pauseEventTypes)->pluck('id')->implode(',');
        $stationIds = $isRun ? collect($this->runStations($event))->pluck('id')->implode(',') : '';

        $this->validate(
            array_merge([
                'actionReason'                      => 'required|string|max:1000',
                'pauseActivityRows'                 => 'required|array|min:1',
                'pauseActivityRows.*.event_type_id' => "required|in:{$allowedIds}",
                'pauseActivityRows.*.items.*.quantity' => 'nullable|numeric|min:0',
            ], $isRun && $stationIds !== '' ? [
                // On a line run every stop is one station's.
                'pauseActivityRows.*.station_id' => "required|in:{$stationIds}",
            ] : []),
            [
                'actionReason.required'                      => 'Please enter a reason.',
                'pauseActivityRows.*.event_type_id.required' => 'Please select an event type.',
                'pauseActivityRows.*.event_type_id.in'       => 'Please select a valid event type.',
                'pauseActivityRows.*.items.*.quantity.numeric' => 'Quantity must be a number.',
                'pauseActivityRows.*.station_id.required' => 'Which station stopped?',
                'pauseActivityRows.*.station_id.in'       => 'Which station stopped?',
            ]
        );

        // A stop recorded while the line runs belongs to no pause.
        $pauseLog = $event->status === 'paused' ? $this->latestPauseLog($event->id) : null;

        // Items to hold in process (every entered quantity across all rows),
        // grouped by the warehouse their item type is routed to.
        $reserve = [];
        foreach ($this->pauseActivityRows as $row) {
            foreach ($row['items'] ?? [] as $item) {
                $qty = (float) ($item['quantity'] ?? 0);

                if ($qty > 0 && !empty($item['item_id']) && !empty($item['item_unit_id'])) {
                    $reserve[] = [
                        'item_type_id' => $item['item_type_id'] ?? null,
                        'item_id'      => $item['item_id'],
                        'item_unit_id' => $item['item_unit_id'],
                        'quantity'     => $qty,
                        'item_name'    => $item['item_name'] ?? null,
                    ];
                }
            }
        }

        $grouped = $this->groupRowsBySourceWarehouse($event, $reserve);

        // Block the emergency if any used item is not available in the
        // warehouse it comes from, before touching the DB or the holds.
        if (!$this->stockAvailableForGroups($grouped, 'Cannot record emergency events')) {
            return;
        }

        DB::beginTransaction();
        try {
            foreach ($this->pauseActivityRows as $row) {
                $type = collect($this->pauseEventTypes)->firstWhere('id', (int) $row['event_type_id']);

                $station = $isRun ? $this->runStation($event, $row['station_id'] ?? null) : null;

                $activity = EventPauseActivity::create([
                    'event_id'            => $event->id,
                    'event_status_log_id' => $pauseLog?->id,
                    'event_type_id'       => (int) $row['event_type_id'],
                    'event_type_name'     => $type['name'] ?? null,
                    'station_id'          => $station['id'] ?? null,
                    'station_name'        => $station['name'] ?? null,
                    'reason'              => $this->actionReason,
                    'expected_duration'   => $type['duration'] ?? null,
                    'happened_at'         => $this->parsedActionTime(),
                    'created_by'          => authUser()?->id,
                    'created_by_name'     => authUser()?->name,
                ]);

                $this->storeEmergencyQuantities($event, $pauseLog, $activity, $row['items'] ?? []);
            }

            // Hold the used items in process. The pre-check above guards
            // availability; this still throws on a race and rolls back.
            $this->inventory->applyOrFail($this->reserveOutOpsForGroups($grouped));

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->dispatch('swal:error', [
                'title' => 'Cannot record emergency events',
                'text'  => $e->getMessage(),
            ]);

            return;
        }

        $this->closeActionModal();
    }

    /**
     * Persist only the emergency items the user actually entered a quantity
     * for — the table lists every candidate item, most stay empty.
     */
    protected function storeEmergencyQuantities(Event $event, ?EventStatusLog $pauseLog, EventPauseActivity $activity, array $items): void
    {
        foreach ($items as $item) {
            $quantity = $item['quantity'] ?? null;

            if ($quantity === null || $quantity === '' || (float) $quantity <= 0) {
                continue;
            }

            $planned = $item['planned_quantity'] ?? null;

            EventQuantity::create([
                'event_id'                => $event->id,
                'event_status_log_id'     => $pauseLog?->id,
                'event_pause_activity_id' => $activity->id,
                'warehouse_id'            => $this->outWarehouseId($event, $item['item_type_id'] ?? null),
                'source'                  => 'emergency',
                'item_type_id'            => $item['item_type_id'] ?? null,
                'item_id'                 => $item['item_id'] ?? null,
                'item_unit_id'            => $item['item_unit_id'] ?? null,
                'item_name'               => $item['item_name'] ?? null,
                'unit_name'               => $item['unit_name'] ?? null,
                'planned_quantity'        => $planned !== null ? (float) $planned : null,
                'actual_quantity'         => (float) $quantity,
                'percentage'              => $this->percentageOf($planned, $quantity),
            ]);
        }
    }

    public function submitEventAction(): void
    {
        authorizeRequest('production.event-create');

        if (!$this->eventAction) {
            return;
        }

        $action = $this->eventAction['action'];

        $event = Event::with('eventType')
            ->where('plan_id', $this->plan->id)
            ->findOrFail($this->eventAction['event_id']);

        $this->validate(
            ['actionTime' => 'required|date'],
            ['actionTime.required' => 'Please enter the time.', 'actionTime.date' => 'Please enter a valid time.']
        );

        // Recording emergency events is not a status transition — except a
        // run's Stop of the whole line, which pauses it, charged to a station.
        if ($action === 'activities') {
            if ($this->runStopScope === 'line' && $this->lineRuns->isRun($event)) {
                if (!$this->assertTransitionAllowed($event, 'pause', 'a run')) {
                    $this->closeActionModal();

                    return;
                }

                $this->submitPause($event);

                return;
            }

            $this->submitPauseActivities($event);

            return;
        }

        // Nor is a line run's hourly count.
        if ($action === 'count') {
            $this->submitHourlyCount($event);

            return;
        }

        // The board may have changed since the modal opened.
        if (!$this->assertTransitionAllowed($event, $action)) {
            $this->closeActionModal();

            return;
        }

        if (in_array($action, ['resume', 'terminate'], true) && $this->blockedByOpenEmergencies($event, $action)) {
            $this->closeActionModal();

            return;
        }

        // A line run: started and ended from the line's counts.
        if (!empty($this->eventAction['run']) && in_array($action, ['start', 'terminate'], true)) {
            $action === 'start' ? $this->submitRunStart($event) : $this->submitRunEnd($event);

            return;
        }

        match ($action) {
            'start'     => $this->submitStart($event),
            'terminate' => $this->submitTerminate($event),
            'pause'     => $this->submitPause($event),
            'resume'    => $this->submitResume($event),
        };
    }

    // ─── Warehouse inventory ──────────────────────────────────────────────────
    //
    // The plan's factory is the production warehouse. Consumed items are held
    // as "pending out" from when an event/emergency starts until it ends, then
    // confirmed out; produced items and side products are added in when the
    // event ends. All operations go through the parent inventory API and throw
    // on insufficient stock so the surrounding transaction rolls back.

    /**
     * The placeable (preparation or line) the event runs on. Resolved once per
     * request — a single status change asks for it per quantity row.
     */
    protected function placeableFor(Event $event)
    {
        if (!$event->placeable_type || !$event->placeable_id) {
            return null;
        }

        $key = $event->placeable_type . ':' . $event->placeable_id;

        if (!array_key_exists($key, $this->placeableCache)) {
            $this->placeableCache[$key] = $event->placeable_type::find($event->placeable_id);
        }

        return $this->placeableCache[$key];
    }

    /**
     * Warehouse items of a given item type are consumed from: the warehouse
     * the placeable routes that item type to, otherwise its default source
     * store — a preparation's raw-material warehouse or a line's
     * semi-finished-goods warehouse. Pass no item type for the default.
     */
    protected function outWarehouseId(Event $event, ?int $itemTypeId = null): ?int
    {
        return $this->placeableFor($event)?->sourceWarehouseFor($itemTypeId);
    }

    /**
     * Warehouse produced items and side products are added into: the
     * finished-goods store, a single warehouse for both preparations and lines.
     */
    protected function inWarehouseId(Event $event): ?int
    {
        return $this->placeableFor($event)?->destinationWarehouseId();
    }

    /**
     * Group quantity rows by the warehouse their item type is consumed from.
     * Rows on a placeable with no source warehouse configured are dropped —
     * that leg of the inventory update is skipped, as it always has been.
     *
     * @return array<int, array<int, array>> warehouse id => rows
     */
    protected function groupRowsBySourceWarehouse(Event $event, array $rows): array
    {
        $grouped = [];

        foreach ($rows as $row) {
            $warehouseId = $this->outWarehouseId($event, $row['item_type_id'] ?? null);

            if ($warehouseId) {
                $grouped[$warehouseId][] = $row;
            }
        }

        return $grouped;
    }

    /**
     * Verify every grouped batch against its own warehouse before anything is
     * written. Returns false (after showing the error) on the first shortfall.
     */
    protected function stockAvailableForGroups(array $grouped, string $errorTitle): bool
    {
        foreach ($grouped as $warehouseId => $rows) {
            if (!$this->stockAvailable($warehouseId, $rows, $errorTitle)) {
                return false;
            }
        }

        return true;
    }

    /** reserve_process ops across every warehouse in a grouped batch. */
    protected function reserveOutOpsForGroups(array $grouped): array
    {
        $ops = [];

        foreach ($grouped as $warehouseId => $rows) {
            $ops = array_merge($ops, $this->reserveOutOps($warehouseId, $rows));
        }

        return $ops;
    }

    /** reserve_process ops (hold in process) for [item_id, item_unit_id, quantity] rows. */
    protected function reserveOutOps(int $warehouseId, iterable $rows): array
    {
        $ops = [];

        foreach ($rows as $row) {
            $qty = (float) ($row['quantity'] ?? 0);

            if (!empty($row['item_id']) && !empty($row['item_unit_id']) && $qty > 0) {
                $ops[] = InventoryService::reserveProcess($warehouseId, $row['item_id'], $row['item_unit_id'], $qty);
            }
        }

        return $ops;
    }

    /**
     * confirm_process_out ops that put each recorded quantity back out of the
     * warehouse it was actually held in. Rows recorded before the warehouse
     * was stored fall back to the placeable's default source store.
     */
    protected function confirmOutOpsByWarehouse(iterable $quantities, ?int $fallbackWarehouseId): array
    {
        $ops = [];

        foreach ($quantities as $qty) {
            $warehouseId = $qty->warehouse_id ? (int) $qty->warehouse_id : $fallbackWarehouseId;

            if ($warehouseId) {
                $ops = array_merge($ops, $this->confirmOutOps($warehouseId, [$qty]));
            }
        }

        return $ops;
    }

    /** confirm_process_out ops (in process → out) for a set of recorded quantities. */
    protected function confirmOutOps(int $warehouseId, iterable $quantities): array
    {
        $ops = [];

        foreach ($quantities as $qty) {
            $amount = (float) $qty->actual_quantity;

            if ($qty->item_id && $qty->item_unit_id && $amount > 0) {
                $ops[] = InventoryService::confirmProcessOut($warehouseId, $qty->item_id, $qty->item_unit_id, $amount, $amount);
            }
        }

        return $ops;
    }

    /** reserve_process + confirm_process_in ops (add straight to stock) for recorded quantities. */
    protected function stockInOps(int $warehouseId, iterable $quantities): array
    {
        $ops = [];

        foreach ($quantities as $qty) {
            $amount = (float) $qty->actual_quantity;

            if ($qty->item_id && $qty->item_unit_id && $amount > 0) {
                $ops[] = InventoryService::reserveProcess($warehouseId, $qty->item_id, $qty->item_unit_id, $amount);
                $ops[] = InventoryService::confirmProcessIn($warehouseId, $qty->item_id, $qty->item_unit_id, $amount, $amount);
            }
        }

        return $ops;
    }

    /**
     * Explicitly verify the requested quantities are available in stock before
     * holding them in process. Available = on-hand − pending out − in process.
     * Requests for the same item/unit are summed. On a shortfall, shows an
     * error naming the item and returns false; otherwise true.
     */
    protected function stockAvailable(int $warehouseId, array $rows, string $errorTitle): bool
    {
        $needed = [];

        foreach ($rows as $row) {
            $itemId = (int) ($row['item_id'] ?? 0);
            $unitId = (int) ($row['item_unit_id'] ?? 0);
            $qty    = (float) ($row['quantity'] ?? 0);

            if (!$itemId || !$unitId || $qty <= 0) {
                continue;
            }

            $key = "{$itemId}:{$unitId}";
            $needed[$key] ??= [
                'item_id'      => $itemId,
                'item_unit_id' => $unitId,
                'item_name'    => $row['item_name'] ?? "Item #{$itemId}",
                'quantity'     => 0.0,
            ];
            $needed[$key]['quantity'] += $qty;
        }

        $stock = $this->inventory->availableMany(
            $warehouseId,
            array_map(fn(array $entry) => [$entry['item_id'], $entry['item_unit_id']], array_values($needed))
        );

        foreach ($needed as $key => $entry) {
            // An unreadable inventory counts as zero here, as it always has:
            // a start is never let through on a failed lookup.
            $available = $stock[$key] ?? 0.0;

            if ($entry['quantity'] > $available + 1e-6) {
                $this->dispatch('swal:error', [
                    'title' => $errorTitle,
                    'text'  => "Not enough stock for \"{$entry['item_name']}\": you need "
                        . $this->trimNumber($entry['quantity']) . ' but only '
                        . $this->trimNumber(max($available, 0)) . ' is available.',
                ]);

                return false;
            }
        }

        return true;
    }

    protected function trimNumber(float $number): string
    {
        return rtrim(rtrim(number_format($number, 4, '.', ''), '0'), '.') ?: '0';
    }

    protected function submitStart(Event $event): void
    {
        $events = $this->actionEvents($event);

        $hasRecipe = ['lead' => (bool) ($this->eventAction['has_recipe'] ?? false)];

        // Recipe inputs are all consumed, so each quantity is required;
        // non-recipe items are candidates — only the ones used are recorded.
        $rules      = [];
        $attributes = [];

        foreach ($this->actionInputs as $i => $row) {
            if (!empty($row['handoff'])) {
                continue;
            }

            $rules["actionInputs.{$i}.actual_quantity"]      = (($hasRecipe[$row['role'] ?? 'lead'] ?? false) ? 'required' : 'nullable') . '|numeric|min:0';
            $attributes["actionInputs.{$i}.actual_quantity"] = 'used quantity';
        }

        $this->validate($rules, [], $attributes);

        // Items to reserve out of stock (every row with a quantity), grouped by
        // the warehouse their item type is routed to; an item listed twice is
        // summed against the warehouse it comes from.
        $grouped = [];

        foreach ($events as $role => $roleEvent) {
            $reserve = [];

            foreach ($this->inputRowsFor($role) as $row) {
                if ((float) ($row['actual_quantity'] ?? 0) > 0) {
                    $reserve[] = [
                        'item_type_id' => $row['item_type_id'] ?? null,
                        'item_id'      => $row['item_id'],
                        'item_unit_id' => $row['item_unit_id'],
                        'quantity'     => (float) $row['actual_quantity'],
                        'item_name'    => $row['item_name'] ?? null,
                    ];
                }
            }

            foreach ($this->groupRowsBySourceWarehouse($roleEvent, $reserve) as $warehouseId => $rows) {
                $grouped[$warehouseId] = array_merge($grouped[$warehouseId] ?? [], $rows);
            }
        }

        // Block the start if any consumed item is not available in the
        // warehouse it comes from, before touching the event or its holds.
        if (!$this->stockAvailableForGroups($grouped, 'Cannot start event')) {
            // Show the stock the start was refused on — it may have dropped
            // since the window opened — so every short row turns red.
            $this->actionInputs = $this->withAvailableStock($event, $this->actionInputs);

            return;
        }

        DB::beginTransaction();
        try {
            foreach ($events as $role => $roleEvent) {
                $log = $this->applyStatusChange($roleEvent, 'start', [
                    'notes'       => $this->actionNotes,
                    'happened_at' => $this->parsedActionTime(),
                ]);

                foreach ($this->inputRowsFor($role) as $row) {
                    $quantity = $row['actual_quantity'] ?? null;

                    // For non-recipe events, skip items with no entered quantity.
                    if (!($hasRecipe[$role] ?? false) && ($quantity === null || $quantity === '' || (float) $quantity <= 0)) {
                        continue;
                    }

                    $this->storeQuantity($roleEvent, $log, 'input', $row, $this->outWarehouseId($roleEvent, $row['item_type_id'] ?? null));
                }
            }

            // Hold the consumed items in process. The pre-check above guards
            // availability; this still throws on a race and rolls back.
            $this->inventory->applyOrFail($this->reserveOutOpsForGroups($grouped));

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->dispatch('swal:error', [
                'title' => 'Cannot start event',
                'text'  => $e->getMessage(),
            ]);

            return;
        }

        $this->closeActionModal();
    }

    /**
     * The events a start/end modal acts on, by role — just the event itself.
     *
     * @return array<string, Event>
     */
    protected function actionEvents(Event $event): array
    {
        return ['lead' => $event];
    }

    /** One role's start rows. */
    protected function inputRowsFor(string $role): array
    {
        return array_filter(
            $this->actionInputs,
            fn(array $row) => ($row['role'] ?? 'lead') === $role && empty($row['handoff'])
        );
    }

    /** One role's rows of an end-modal table, keeping their indexes. */
    protected function rowsOfRole(array $rows, string $role): array
    {
        return array_filter($rows, fn(array $row) => ($row['role'] ?? 'lead') === $role);
    }

    protected function submitTerminate(Event $event): void
    {
        // Recompute every leftover server-side first: a row whose debounced
        // update never committed must not reach the inventory with a stale
        // figure, and validation below reads these numbers.
        foreach (array_keys($this->actionReconciliation) as $index) {
            $this->recalcRemaining($index);
        }

        $this->validate(
            array_merge(
                [
                    'actionOutputs.*.actual_quantity'      => 'required|numeric|min:0',
                    'actionSideProducts.*.actual_quantity' => 'required|numeric|min:0',
                ],
                $this->reconciliationRules()
            ),
            $this->reconciliationMessages(),
            [
                'actionOutputs.*.actual_quantity'      => 'produced quantity',
                'actionSideProducts.*.actual_quantity' => 'produced quantity',
            ]
        );

        $endedAt = $this->parsedActionTime();

        DB::beginTransaction();
        try {
            $ops = [];

            foreach ($this->actionEvents($event) as $role => $roleEvent) {
                $ops = array_merge($ops, $this->endEvent($roleEvent, $role, $endedAt));
            }

            $this->inventory->applyOrFail($ops);

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->dispatch('swal:error', [
                'title' => 'Cannot end event',
                'text'  => $e->getMessage(),
            ]);

            return;
        }

        $this->closeActionModal();
    }

    /**
     * End one event of what's being ended (the event, or each one of a group):
     * writes its log and quantities, and returns its inventory operations for
     * the caller to apply as its last step.
     */
    protected function endEvent(Event $event, string $role, Carbon $endedAt): array
    {
        $inWarehouseId = $this->inWarehouseId($event);

        $log = $this->applyStatusChange($event, 'terminate', [
            'notes'       => $this->actionNotes,
            'happened_at' => $endedAt,
        ]);

        $produced = collect();

        // Produced items are added straight in, so they're confirmed now.
        foreach ($this->rowsOfRole($this->actionOutputs, $role) as $row) {
            $produced->push($this->storeQuantity($event, $log, 'output', $row, $inWarehouseId, $endedAt));
        }

        foreach ($this->rowsOfRole($this->actionSideProducts, $role) as $row) {
            $produced->push($this->storeQuantity($event, $log, 'side_product', $row, $inWarehouseId, $endedAt));
        }

        // Consumed inputs (held in process at start): in process → out of
        // the warehouse each was held in — item types can be routed to
        // different stores. Produced item + side products: added into the
        // single finished-goods store.
        //
        // Event types whose start quantities can't be verified take the
        // reconciled route instead: only what was really used is consumed,
        // and the leftover is filed as its own Stock In / Waste document.
        $reconciliation = $this->rowsOfRole($this->actionReconciliation, $role);

        $ops = $reconciliation
            ? $this->settleLeftovers($event, $endedAt, $reconciliation)
            : $this->confirmOutOpsByWarehouse(
                $this->reservedInputQuantities($event),
                $this->outWarehouseId($event)
            );

        if ($inWarehouseId) {
            $ops = array_merge($ops, $this->stockInOps($inWarehouseId, $produced));
        }

        // Mark the consumed inputs as confirmed out for the activity report.
        EventQuantity::where('event_id', $event->id)
            ->where('source', 'input')
            ->whereNull('confirmed_at')
            ->update(['confirmed_at' => $endedAt]);

        return $ops;
    }

    /**
     * Validation for the leftover table. Empty — so no extra rules at all —
     * unless the event type is flagged.
     *
     * Rules are built per row rather than with a `*` wildcard: the cap is that
     * row's own start quantity, and a disposition is only demanded of rows that
     * actually have something left over. It also has to be `required` rather
     * than a closure, because a non-implicit rule is skipped on the empty value
     * ("" from the select, or null) that this is exactly meant to catch.
     */
    protected function reconciliationRules(): array
    {
        $rules = [];

        foreach ($this->actionReconciliation as $i => $row) {
            $start     = (float) ($row['start_quantity'] ?? 0);
            $remaining = (float) ($row['remaining_quantity'] ?? 0);

            $rules["actionReconciliation.{$i}.actual_used_quantity"] = ['required', 'numeric', 'min:0', "max:{$start}"];

            $rules["actionReconciliation.{$i}.remaining_action"] = $remaining > 0
                ? ['required', 'in:stock_in,waste']
                : ['nullable'];
        }

        return $rules;
    }

    /** Row-specific wording for the leftover rules above. */
    protected function reconciliationMessages(): array
    {
        $messages = [];

        foreach ($this->actionReconciliation as $i => $row) {
            $start = $this->trimNumber((float) ($row['start_quantity'] ?? 0));

            $messages["actionReconciliation.{$i}.actual_used_quantity.required"] = 'Enter how much was actually used.';
            $messages["actionReconciliation.{$i}.actual_used_quantity.max"]      = "You can't use more than the {$start} taken for this event.";
            $messages["actionReconciliation.{$i}.remaining_action.required"]     = 'Choose what happens to the remaining quantity.';
            $messages["actionReconciliation.{$i}.remaining_action.in"]           = 'Choose what happens to the remaining quantity.';
        }

        return $messages;
    }

    /**
     * Reconcile an event whose consumed quantities couldn't be verified at
     * start: confirm out only what was really used, and file the leftover as a
     * confirmed Stock In (booked back into the store) or Waste (written off)
     * against the warehouse the item was held in.
     *
     * The documents and the updated quantity rows are written here, inside the
     * caller's transaction; the inventory operations are returned for it to
     * apply as its last step.
     *
     * The two dispositions unwind the in-process hold differently, on purpose:
     *
     *   - **Stock In** — the leftover leaves the store on the event's ticket
     *     (`confirm_process_out`) and the document's own `reserve_in` +
     *     `confirm_in` puts it back, so on-hand nets out unchanged and the
     *     document's arithmetic is genuinely applied rather than implied.
     *   - **Waste** — the hold is simply released (`release_process`, on-hand
     *     untouched) and the document's `reserve_out` + `confirm_out` removes
     *     it, exactly as approving a hand-written waste would.
     *
     * Either way the total confirmed out of the warehouse equals what was held,
     * so the on-hand a successful end requires is unchanged from before.
     */
    protected function settleLeftovers(Event $event, Carbon $endedAt, array $rows): array
    {
        $ops       = [];
        $documents = [];   // "warehouseId:action" => one document per group

        foreach ($rows as $row) {
            $quantity = EventQuantity::find($row['event_quantity_id'] ?? null);

            // The modal's rows are client state: only settle quantities that
            // really belong to the event being ended.
            if (!$quantity || (int) $quantity->event_id !== (int) $event->id || $quantity->source !== 'input') {
                continue;
            }

            $warehouseId = (int) ($row['warehouse_id'] ?? 0);
            $used        = (float) ($row['actual_used_quantity'] ?? 0);
            $remaining   = (float) ($row['remaining_quantity'] ?? 0);
            $action      = $remaining > 0 ? ($row['remaining_action'] ?? null) : null;
            $document    = null;

            // No source warehouse configured: that leg of the inventory update
            // is skipped, as it always has been — but the figures are still
            // recorded so the history shows what happened.
            if ($warehouseId) {
                if ($used > 0) {
                    $ops[] = InventoryService::confirmProcessOut($warehouseId, $quantity->item_id, $quantity->item_unit_id, $used, $used);
                }

                if ($remaining > 0 && $action && $quantity->item_id && $quantity->item_unit_id) {
                    $key      = "{$warehouseId}:{$action}";
                    $document = $documents[$key] ??= $this->leftoverDocument($event, $action, $warehouseId, $endedAt);

                    ReportItem::create([
                        ($action === 'stock_in' ? 'stock_in_id' : 'waste_id') => $document->id,
                        'warehouse_id' => $warehouseId,
                        'item_id'      => $quantity->item_id,
                        'item_unit_id' => $quantity->item_unit_id,
                        'quantity'     => $remaining,
                    ]);

                    $ops = array_merge($ops, $this->leftoverOps($action, $warehouseId, $quantity->item_id, $quantity->item_unit_id, $remaining));
                }
            }

            $quantity->update([
                'actual_used_quantity'    => $used,
                'remaining_quantity'      => $remaining,
                'remaining_action'        => $action,
                'remaining_document_type' => $document ? $document::class : null,
                'remaining_document_id'   => $document?->id,
                'confirmed_at'            => $endedAt,
            ]);
        }

        return $ops;
    }

    /** The inventory operations that move one leftover to its chosen destination. */
    protected function leftoverOps(string $action, int $warehouseId, $itemId, $itemUnitId, float $quantity): array
    {
        if ($action === 'stock_in') {
            return [
                InventoryService::confirmProcessOut($warehouseId, $itemId, $itemUnitId, $quantity, $quantity),
                InventoryService::reserveIn($warehouseId, $itemId, $itemUnitId, $quantity),
                InventoryService::confirmIn($warehouseId, $itemId, $itemUnitId, $quantity, $quantity),
            ];
        }

        return [
            InventoryService::releaseProcess($warehouseId, $itemId, $itemUnitId, $quantity),
            InventoryService::reserveOut($warehouseId, $itemId, $itemUnitId, $quantity),
            InventoryService::confirmOut($warehouseId, $itemId, $itemUnitId, $quantity, $quantity),
        ];
    }

    /** An approved Stock In / Waste for one warehouse's share of the leftover. */
    protected function leftoverDocument(Event $event, string $action, int $warehouseId, Carbon $endedAt)
    {
        $attributes = [
            'warehouse_id' => $warehouseId,
            'status'       => 'approved',
            'notes'        => $this->leftoverDocumentNote($event, $action, $endedAt),
        ];

        return $action === 'stock_in' ? StockIn::create($attributes) : Waste::create($attributes);
    }

    /**
     * Says on the document itself where it came from — these are created
     * without anyone filling a form, so the trail back to the event has to be
     * readable from the Stock In / Waste page alone.
     */
    protected function leftoverDocumentNote(Event $event, string $action, Carbon $endedAt): string
    {
        $planDate = $event->plan?->date ? Carbon::parse($event->plan->date)->format('d M Y') : null;

        return sprintf(
            'Auto-created from production event #%d "%s"%s%s, ended %s by %s. %s',
            $event->id,
            $event->name,
            $event->eventType?->name ? " ({$event->eventType->name})" : '',
            $planDate ? ", planned for {$planDate}" : '',
            $endedAt->format('d M Y H:i'),
            authUser()?->name ?: 'system',
            $action === 'stock_in'
                ? 'Quantities taken for the event but not used, booked back into stock.'
                : 'Quantities taken for the event but not used, written off as waste.'
        );
    }

    /**
     * Input quantities that were reserved as pending out when the event
     * started (source = input), to be confirmed out when it ends.
     */
    protected function reservedInputQuantities(Event $event)
    {
        return EventQuantity::where('event_id', $event->id)
            ->where('source', 'input')
            ->get();
    }

    protected function submitPause(Event $event): void
    {
        $station = null;

        $stationIds = $this->lineRuns->isRun($event) ? collect($this->runStations($event))->pluck('id')->implode(',') : '';

        if ($stationIds !== '') {
            $this->validate(
                ['actionStationId' => "required|in:{$stationIds}"],
                ['actionStationId.required' => 'Which station stopped the line?', 'actionStationId.in' => 'Which station stopped the line?']
            );

            $station = $this->runStation($event, $this->actionStationId);
        }

        DB::transaction(fn() => $this->applyStatusChange($event, 'pause', [
            'reason'          => $this->actionReason,
            'happened_at'     => $this->parsedActionTime(),
            'station_id'      => $station['id'] ?? null,
            'station_name'    => $station['name'] ?? null,
        ]));

        $this->closeActionModal();
    }

    protected function submitResume(Event $event): void
    {
        $this->validate(
            ['actionReason' => 'required|string|max:1000'],
            ['actionReason.required' => 'Please enter a reason.']
        );

        $pauseLog = $this->latestPauseLog($event->id);
        $resumeAt = $this->parsedActionTime();

        $actualDuration = $pauseLog
            ? $this->minutesBetween($this->logHappenedAt($pauseLog), $resumeAt)
            : null;

        DB::transaction(function () use ($event, $pauseLog, $resumeAt, $actualDuration) {
            $this->applyStatusChange($event, 'resume', [
                'actual_duration' => $actualDuration,
                'reason'          => $this->actionReason,
                'happened_at'     => $resumeAt,
            ]);

            // Close the pause entry with how long it actually lasted.
            $pauseLog?->update(['actual_duration' => $actualDuration]);
        });

        $this->closeActionModal();
    }

    protected function applyStatusChange(Event $event, string $action, array $logData = []): EventStatusLog
    {
        $from = $event->status ?: null;

        $event->status = self::EVENT_TRANSITIONS[$action]['to'];
        $event->save();

        return EventStatusLog::create(array_merge([
            'event_id'        => $event->id,
            'action'          => $action,
            'from_status'     => $from,
            'to_status'       => $event->status,
            'happened_at'     => now(),
            'changed_by'      => authUser()?->id,
            'changed_by_name' => authUser()?->name,
        ], $logData));
    }

    protected function storeQuantity(Event $event, EventStatusLog $log, string $source, array $row, ?int $warehouseId = null, $confirmedAt = null): EventQuantity
    {
        return EventQuantity::create([
            'event_id'               => $event->id,
            'event_status_log_id'    => $log->id,
            'warehouse_id'           => $warehouseId,
            'source'                 => $source,
            'recipe_input_id'        => $row['recipe_input_id'] ?? null,
            'recipe_side_product_id' => $row['recipe_side_product_id'] ?? null,
            'item_type_id'           => $row['item_type_id'],
            'item_id'                => $row['item_id'],
            'item_unit_id'           => $row['item_unit_id'],
            'item_name'              => $row['item_name'],
            'unit_name'              => $row['unit_name'],
            'planned_quantity'       => ($row['planned_quantity'] ?? null) !== null ? (float) $row['planned_quantity'] : null,
            'actual_quantity'        => (float) ($row['actual_quantity'] ?? 0),
            'percentage'             => $this->percentageOf($row['planned_quantity'] ?? null, $row['actual_quantity'] ?? null),
            'confirmed_at'           => $confirmedAt,
        ]);
    }

    public function closeActionModal(): void
    {
        $this->resetActionForm();
        $this->dispatch('closeEventActionModal');
    }

    // ─── Event history ────────────────────────────────────────────────────────

    public function showEventHistory(int $eventId): void
    {
        // Same visibility rule as showEventDetails: this plan's events plus
        // carry-overs from the same factory (read only).
        $event = Event::with([
                'eventType',
                'statusLogs' => fn($q) => $q->with('quantities', 'pauseActivities.eventType', 'pauseActivities.quantities')->orderByDesc('id'),
                // Activities recorded without a pause log (pauses that predate
                // status logging) — shown in their own block.
                'pauseActivities' => fn($q) => $q->whereNull('event_status_log_id')->with('eventType', 'quantities')->orderBy('id'),
            ])
            ->where(function ($query) {
                $query->where('plan_id', $this->plan->id)
                    ->orWhereHas('plan', fn($q) => $q->where('factory_id', $this->plan->factory_id));
            })
            ->findOrFail($eventId);

        $this->eventHistory = [
            'run'        => $this->runHistory($event),
            'event_id'   => $event->id,
            'event_name' => $event->name,
            'type_name'  => $event->eventType?->name ?? 'No type',
            'color'      => $event->eventType?->color ?? '#818cf8',
            'other_activities' => $event->pauseActivities
                ->map(fn(EventPauseActivity $activity) => $this->activityRow($activity))
                ->all(),
            'logs'       => $event->statusLogs->map(fn(EventStatusLog $log) => [
                'action'          => $log->action,
                'from'            => $log->from_status ? (self::EVENT_STATUS_LABELS[$log->from_status] ?? $log->from_status) : 'Planned',
                'to'              => self::EVENT_STATUS_LABELS[$log->to_status] ?? $log->to_status,
                'at'              => $this->logHappenedAt($log)->format('d M Y H:i'),
                'by'              => $log->changed_by_name,
                'actual_duration' => $log->actual_duration,
                'reason'          => $log->reason,
                'notes'           => $log->notes,
                'station'         => $log->station_name,
                'activities'      => $log->pauseActivities
                    ->map(fn(EventPauseActivity $activity) => $this->activityRow($activity))
                    ->all(),
                'quantities'        => $log->quantities->map(fn(EventQuantity $qty) => [
                    'source'     => $qty->source,
                    'item_name'  => $qty->item_name ?: ($qty->item_id ? "Item #{$qty->item_id}" : '—'),
                    'unit_name'  => $qty->unit_name,
                    'planned'    => (float) $qty->planned_quantity,
                    'actual'     => (float) $qty->actual_quantity,
                    'percentage' => $qty->percentage !== null ? (float) $qty->percentage : null,
                    // Set only once an unverifiable-start event has been ended
                    // and its leftover routed.
                    'reconciled' => $qty->actual_used_quantity === null ? null : [
                        'used'      => (float) $qty->actual_used_quantity,
                        'remaining' => (float) $qty->remaining_quantity,
                        'action'    => $qty->remaining_action,
                    ],
                ])->all(),
            ])->all(),
        ];

        $this->dispatch('openEventHistoryModal');
    }

    public function showEventDetails(int $eventId): void
    {
        // Carry-over cards belong to earlier days' plans of the same
        // factory, so allow those events here too (view only — see
        // is_carry_over below).
        $event = Event::with(['eventType', 'recipe', 'recipeType', 'plan'])
            ->where(function ($query) {
                $query->where('plan_id', $this->plan->id)
                    ->orWhereHas('plan', fn($q) => $q->where('factory_id', $this->plan->factory_id));
            })
            ->findOrFail($eventId);

        $hasRecipe = (bool) ($event->eventType?->has_recipe);

        $placeableName = null;
        if ($event->placeable_type && $event->placeable_id) {
            $placeableName = $event->placeable_type::find($event->placeable_id)?->name;
        }

        $productionLineName = $event->production_line_id
            ? ProductionLine::find($event->production_line_id)?->name
            : null;

        $itemName = null;
        if ($event->item_id) {
            $itemName = $this->api->get("/v1/items/{$event->item_id}")['data']['name'] ?? null;
        }

        $isCarryOver     = (int) $event->plan_id !== (int) $this->plan->id;
        $crossesMidnight = $this->carryOverService->crossesMidnight($event->from_time, $event->to_time);

        // How many days after its start day the event ends (0 = same day),
        // for the "+N day(s)" hint next to the end time.
        $toDayOffset = $crossesMidnight
            ? (int) Carbon::parse($event->from_time)->startOfDay()
                ->diffInDays(Carbon::parse($event->to_time)->subSecond()->startOfDay())
            : 0;

        $this->selectedEvent = [
            'id'                   => $event->id,
            'type_name'            => $event->eventType?->name ?? 'No type',
            'color'                => $event->eventType?->color ?? '#818cf8',
            'has_recipe'           => $hasRecipe,
            'is_carry_over'        => $isCarryOver,
            // Planned into this day from an earlier one; otherwise another
            // day's event is here because it really ran on this one.
            'runs_into_day'        => $isCarryOver && $crossesMidnight
                && Carbon::parse($event->from_time)->lt(Carbon::parse($this->plan->date)->startOfDay())
                && Carbon::parse($event->to_time)->gt(Carbon::parse($this->plan->date)->startOfDay()),
            'crosses_midnight'     => $crossesMidnight,
            'to_day_offset'        => $toDayOffset,
            'plan_date'            => Carbon::parse($event->plan->date)->format('d M Y'),
            'from_time'            => $event->from_time ? Carbon::parse($event->from_time)->format('H:i') : null,
            'to_time'              => $event->to_time ? Carbon::parse($event->to_time)->format('H:i') : null,
            'duration'             => $hasRecipe ? $event->calculated_duration : $event->planned_duration,
            'batch_count'          => $event->batch_count,
            'item_name'            => $itemName,
            'recipe_type_name'     => $event->recipeType?->name,
            'recipe_name'          => $event->recipe?->name,
            'production_line_name' => $productionLineName,
            'placeable_kind'       => match ($event->placeable_type) {
                Preparation::class => 'Preparation',
                Line::class        => 'Line',
                default            => null,
            },
            'placeable_name'       => $placeableName,
            // A line run: its line's rate, planned mixes and counts. A mix:
            // the run it feeds.
            'run'                  => $this->runDetails($event),
            'feeds'                => $event->feeds_event_id ? $this->feedsDetails($event) : null,
            'description'          => $event->description,
            'started'              => (bool) $event->status,
            'status'               => $event->status
                ? (self::EVENT_STATUS_LABELS[$event->status] ?? ucfirst($event->status))
                : 'Planned',
        ];

        $this->dispatch('openEventModal');
    }

    public function deleteEvent(int $eventId): void
    {
        authorizeRequest('production.event-create');

        $event = Event::with('eventType')->where('plan_id', $this->plan->id)->find($eventId);

        if (!$event) {
            return;
        }

        // A started event holds stock in process (or, once ended, carries the
        // record of what it moved) — deleting it would strand that hold. The
        // same rule as unplacing.
        if ($event->status) {
            $label = self::EVENT_STATUS_LABELS[$event->status] ?? $event->status;
            $this->dispatch('swal:error', [
                'title' => 'Event already started',
                'text'  => "\"{$event->eventType?->name}\" can't be deleted while it is \"{$label}\" — its stock movements are tied to it.",
            ]);

            return;
        }

        DB::transaction(function () use ($event) {
            // The mixes planned for a run only exist for it; started ones stay.
            Event::where('feeds_event_id', $event->id)->whereNull('status')->delete();
            $event->delete();
        });

        $this->selectedEvent = null;
        $this->dispatch('closeEventDetailsModal');
    }

    public function exportExcel()
    {
        return Excel::download(
            new PlanEventsExport($this->plan->id),
            "plan-{$this->plan->id}-events.xlsx"
        );
    }

    protected function classForAlias(string $alias): ?string
    {
        return match ($alias) {
            'preparation' => Preparation::class,
            'line' => Line::class,
            default => null,
        };
    }

    public function render()
    {
        $this->loadEvents();

        return view('livewire.plans.plan-board', [
            'prevPlan' => $this->adjacentPlan('prev'),
            'nextPlan' => $this->adjacentPlan('next'),
        ]);
    }
}

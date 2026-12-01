@php
    $hasRecipe = (bool) ($event->eventType?->has_recipe);
    $durationMinutes = $hasRecipe ? $event->calculated_duration : $event->planned_duration;
    $color = $event->eventType->color ?? '#818cf8';

    $durationLabel = null;
    if ($durationMinutes) {
        $h = intdiv((int) $durationMinutes, 60);
        $m = $durationMinutes % 60;
        $durationLabel = $h > 0 ? ($m > 0 ? "{$h}h {$m}m" : "{$h}h") : "{$m}m";
    }

    $isCarryOver = (bool) ($event->is_carry_over ?? false);
    // A started event (ended included) is pinned to its lane and time.
    $isLocked = (bool) $event->status;
    // Moving cards is editing the plan — only for users who may (the server checks too).
    $canMove = !$isCarryOver && !$isLocked && (authUser()?->hasPermission('production.event-create') ?? false);
    // Placed event running past midnight — it continues on a later day's
    // board (carry-over cards are the tail end, not a continuation).
    $continuesNextDay = !$isCarryOver && $event->placeable_id && $event->from_time && $event->to_time
        && \Carbon\Carbon::parse($event->to_time)->gt(\Carbon\Carbon::parse($event->from_time)->startOfDay()->addDay());

    // A line run (one event across a line's stations) and a mix planned for one.
    $isRun = $hasRecipe && $event->recipe && $event->recipe->stages->isNotEmpty();

    $timeLabel = $event->from_time ? ' — ' . \Carbon\Carbon::parse($event->from_time)->format('H:i') : '';
    $timeLabel .= $event->to_time ? ' – ' . \Carbon\Carbon::parse($event->to_time)->format('H:i') : '';
    if ($isCarryOver) {
        $timeLabel .= ' (started ' . \Carbon\Carbon::parse($event->from_time)->format('d M') . ')';
    } elseif ($continuesNextDay) {
        $timeLabel .= ' (ends ' . \Carbon\Carbon::parse($event->to_time)->format('d M') . ')';
    }
@endphp
<div class="pbc-card {{ $isCarryOver ? 'pbc-card--carry' : '' }} {{ $continuesNextDay ? 'pbc-card--continues' : '' }}"
    draggable="{{ $canMove ? 'true' : 'false' }}" data-event-id="{{ $event->id }}" wire:key="pbc-event-{{ $event->id }}"
    wire:click="showEventDetails({{ $event->id }})"
    style="left: calc(var(--pbc-hour-w) * {{ $fromHour }}); width: calc(var(--pbc-hour-w) * {{ $spanHours }} - 4px); top: {{ $track * 48 + 4 }}px; background-color: {{ $color }}; color: #fff;"
    title="{{ $event->eventType->name ?? 'No type' }}{{ $isRun ? ' · line run: ' . $event->recipe->name : '' }}{{ $timeLabel }}{{ $event->feeds_event_id ? ' · mix for run #' . $event->feeds_event_id : '' }}{{ $isLocked && !$isCarryOver ? ' · started — can\'t be moved' : '' }}">
    <span class="pbc-card-type">
        @if($isLocked && !$isCarryOver)<i class="bi bi-lock-fill"></i>@endif
        @if($isRun)<i class="bi bi-diagram-3"></i>@endif
        @if($event->feeds_event_id)<i class="bi bi-arrow-right-circle"></i>@endif
        @if($isCarryOver)<i class="bi bi-arrow-bar-right"></i>@endif
        {{ $event->eventType->name ?? 'No type' }}{{ $event->batch_count ? ' · '.$event->batch_count.' batches' : '' }}
        @if($continuesNextDay)<i class="bi bi-arrow-bar-right"></i>@endif
    </span>
    @if($durationLabel)
        <span class="pbc-card-duration">Duration: {{ $durationLabel }}</span>
    @elseif($hasRecipe)
        <span class="pbc-card-duration text-warning">
            <i class="bi bi-exclamation-circle"></i> Drop on an allowed lane
        </span>
    @endif
</div>

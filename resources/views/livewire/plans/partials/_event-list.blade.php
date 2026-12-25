@php
    $statusMeta = [
        ''            => ['label' => 'Planned',     'badge' => 'bg-secondary'],
        'in_progress' => ['label' => 'In Progress', 'badge' => 'bg-success'],
        'paused'      => ['label' => 'Paused',      'badge' => 'bg-warning text-dark'],
        'terminated'  => ['label' => 'Ended',       'badge' => 'bg-danger'],
    ];
@endphp
<div class="card mb-0">
    <div class="card-body">
        <div class="d-flex align-items-center gap-2 mb-3 flex-wrap">
            <i class="bi bi-list-ul text-primary"></i>
            <span class="fw-bold" style="font-size: 13px;">Day Events</span>
            <span class="badge bg-primary rounded-pill">{{ count($rows) }}</span>
            <span class="text-muted ms-auto" style="font-size: 11px;">Click a row for details</span>
        </div>

        @if($rows->isEmpty())
        <div class="pb-empty-hint">No events in this plan yet.</div>
        @else
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead>
                    <tr>
                        <th style="white-space: nowrap;">Planned</th>
                        <th style="white-space: nowrap;">Actual</th>
                        <th>Event</th>
                        <th>Recipe</th>
                        <th>Duration</th>
                        <th>Production Line</th>
                        <th>Lane</th>
                        <th>Status</th>
                        <th class="text-end">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($rows as $event)
                    @php
                        $hasRecipe       = (bool) ($event->eventType?->has_recipe);
                        $durationMinutes = $hasRecipe ? $event->calculated_duration : $event->planned_duration;

                        $durationLabel = null;
                        if ($durationMinutes) {
                            $h = intdiv((int) $durationMinutes, 60);
                            $m = ((int) $durationMinutes) % 60;
                            $durationLabel = $h > 0 ? ($m > 0 ? "{$h}h {$m}m" : "{$h}h") : "{$m}m";
                        }

                        $isCarryOver = (bool) ($event->is_carry_over ?? false);
                        $continuesNextDay = !$isCarryOver && $event->placeable_id && $event->from_time && $event->to_time
                            && \Carbon\Carbon::parse($event->to_time)->gt(\Carbon\Carbon::parse($event->from_time)->startOfDay()->addDay());

                        $statusKey = $event->status ?: '';
                        $status    = $statusMeta[$statusKey] ?? ['label' => ucfirst($statusKey), 'badge' => 'bg-secondary'];

                        $actual = $this->eventActualTimes($event);

                        $fmtDelay = function ($mins) {
                            $m = abs((int) $mins);
                            if ($m >= 60) {
                                $h = intdiv($m, 60); $r = $m % 60;
                                return $r ? "{$h}h {$r}m" : "{$h}h";
                            }
                            return "{$m}m";
                        };
                    @endphp
                    <tr wire:key="pbl-row-{{ $event->id }}{{ $isCarryOver ? '-carry' : '' }}"
                        wire:click="showEventDetails({{ $event->id }})"
                        style="cursor: pointer;" class="{{ $isCarryOver ? 'opacity-75' : '' }}">
                        <td style="white-space: nowrap;">
                            @if($event->from_time)
                            <div class="text-muted" style="font-size: 11px;"><i class="bi bi-calendar3 me-1"></i>{{ \Carbon\Carbon::parse($event->from_time)->format('d M Y') }}</div>
                            <div><span class="fw-semibold">{{ \Carbon\Carbon::parse($event->from_time)->format('H:i') }}</span>{{ $event->to_time ? ' – ' . \Carbon\Carbon::parse($event->to_time)->format('H:i') : '' }}</div>
                            @if($isCarryOver)
                            <div class="text-muted" style="font-size: 11px;"><i class="bi bi-arrow-bar-right"></i> started {{ \Carbon\Carbon::parse($event->from_time)->format('d M') }}</div>
                            @elseif($continuesNextDay)
                            <div class="text-muted" style="font-size: 11px;">ends {{ \Carbon\Carbon::parse($event->to_time)->format('d M') }} <i class="bi bi-arrow-bar-right"></i></div>
                            @endif
                            @else
                            <span class="badge bg-light-secondary text-secondary">Not placed</span>
                            @endif
                        </td>
                        <td style="white-space: nowrap;">
                            @if($actual['start'])
                            <div class="text-muted" style="font-size: 11px;"><i class="bi bi-calendar-check me-1"></i>{{ $actual['start']->format('d M Y') }}</div>
                            <div>
                                <span class="fw-semibold">{{ $actual['start']->format('H:i') }}</span>@if($actual['running'])<span class="text-success fw-semibold"> – running</span>@elseif($actual['end']) – {{ $actual['end']->format('H:i') }}@endif
                            </div>
                            @if($actual['delay'] !== null)
                                @if($actual['delay'] > 0)
                                <span class="badge bg-danger-subtle text-danger" style="font-size: 10px;" title="Started {{ $fmtDelay($actual['delay']) }} after the planned time">
                                    <i class="bi bi-hourglass-split me-1"></i>{{ $fmtDelay($actual['delay']) }} late
                                </span>
                                @elseif($actual['delay'] < 0)
                                <span class="badge bg-success-subtle text-success" style="font-size: 10px;" title="Started {{ $fmtDelay($actual['delay']) }} before the planned time">
                                    <i class="bi bi-lightning-charge me-1"></i>{{ $fmtDelay($actual['delay']) }} early
                                </span>
                                @else
                                <span class="badge bg-light-secondary text-secondary" style="font-size: 10px;">on time</span>
                                @endif
                            @endif
                            @else
                            <span class="text-muted">—</span>
                            @endif
                        </td>
                        <td>
                            <span class="d-inline-block rounded-circle me-1"
                                style="width: 10px; height: 10px; background-color: {{ $event->eventType->color ?? '#818cf8' }};"></span>
                            {{ $event->eventType->name ?? 'No type' }}
                            @if($event->batch_count)
                            <span class="text-muted" style="font-size: 11px;">· {{ $event->batch_count }} batches</span>
                            @endif
                            @php $isRun = $event->eventType?->has_recipe && $event->recipe && $event->recipe->stages->isNotEmpty(); @endphp
                            @if($isRun)
                            <div class="text-muted" style="font-size: 11px;" title="One event for the whole line: every station runs at once">
                                <i class="bi bi-diagram-3"></i> Line run{{ $event->needs_review ? ' · needs review' : '' }}
                            </div>
                            @elseif($event->feeds_event_id)
                            <div class="text-muted" style="font-size: 11px;">
                                <i class="bi bi-arrow-right-circle"></i> Mix for run #{{ $event->feeds_event_id }}
                            </div>
                            @endif
                        </td>
                        <td>{{ $event->recipe?->name ?? '—' }}</td>
                        <td style="white-space: nowrap;">{{ $durationLabel ?? '—' }}</td>
                        <td>{{ $event->productionLine?->name ?? '—' }}</td>
                        <td>
                            @if($event->placeable_id)
                            @php
                                $laneIcon = match ($event->placeable_type) {
                                    \App\Models\Preparation::class => 'egg-fried',
                                    default                        => 'diagram-3',
                                };
                            @endphp
                            <i class="bi bi-{{ $laneIcon }} me-1"></i>{{ $event->placeable?->name ?? '—' }}
                            @else
                            <span class="badge bg-primary">Unplaced</span>
                            @endif
                        </td>
                        <td><span class="badge {{ $status['badge'] }}">{{ $status['label'] }}</span></td>
                        <td class="text-end" style="white-space: nowrap;">
                            <button type="button" class="btn btn-light-secondary btn-sm"
                                wire:click.stop="showEventHistory({{ $event->id }})"
                                wire:loading.attr="disabled" wire:target="showEventHistory"
                                title="Status history">
                                @include('livewire.plans.partials._busy-icon', ['icon' => 'clock-history', 'call' => "showEventHistory({$event->id})"])
                            </button>
                            @if($isCarryOver)
                            <span class="text-muted" style="font-size: 11px;" title="Manage this event from the previous day's plan">—</span>
                            @else
                            @hasPermission('production.event-create')
                            @if($isRun && in_array($statusKey, ['in_progress', 'paused'], true))
                            {{-- A line run: hourly counts, and one Stop — of one station
                                 while the rest runs, or of the whole line (its pause). --}}
                            <button type="button" class="btn btn-light-info btn-sm"
                                wire:click.stop="openHourlyCount({{ $event->id }})"
                                wire:loading.attr="disabled" wire:target="openHourlyCount"
                                title="Record the last station's counter against the hour's target">
                                @include('livewire.plans.partials._busy-icon', ['icon' => 'speedometer2', 'call' => "openHourlyCount({$event->id})"]) Count
                            </button>
                            <button type="button" class="btn btn-light-warning btn-sm"
                                wire:click.stop="openPauseActivities({{ $event->id }})"
                                wire:loading.attr="disabled" wire:target="openPauseActivities"
                                title="{{ $statusKey === 'paused' ? 'The line is stopped — record what is done meanwhile, or end a station stop' : 'A station stopped, or the whole line' }}">
                                @include('livewire.plans.partials._busy-icon', ['icon' => 'exclamation-octagon', 'call' => "openPauseActivities({$event->id})"]) Stop
                                @if($event->has_open_emergencies ?? false)
                                <span class="badge bg-danger ms-1">!</span>
                                @endif
                            </button>
                            @elseif($statusKey === 'paused' || ($event->has_open_emergencies ?? false))
                            <button type="button" class="btn btn-light-primary btn-sm"
                                wire:click.stop="openPauseActivities({{ $event->id }})"
                                wire:loading.attr="disabled" wire:target="openPauseActivities"
                                title="{{ $statusKey === 'paused' ? 'Record emergency events during this pause (cleaning, maintenance, …)' : 'This event still has ongoing emergency events — end them here' }}">
                                @include('livewire.plans.partials._busy-icon', ['icon' => 'exclamation-triangle', 'call' => "openPauseActivities({$event->id})"]) Emergency
                                @if($event->has_open_emergencies ?? false)
                                <span class="badge bg-danger ms-1">!</span>
                                @endif
                            </button>
                            @endif
                            @if($statusKey === '')
                                @if(!$event->placeable_id)
                                <span class="text-muted" style="font-size: 11px;" title="Place this event on a preparation, line or packaging to start it">
                                    <i class="bi bi-geo-alt"></i> Place to start
                                </span>
                                @else
                                <button type="button" class="btn btn-light-success btn-sm"
                                    wire:click.stop="updateEventStatus({{ $event->id }}, 'start')"
                                    wire:loading.attr="disabled" wire:target="updateEventStatus">
                                    @include('livewire.plans.partials._busy-icon', ['icon' => 'play-fill', 'call' => "updateEventStatus({$event->id}, 'start')"]) Start
                                </button>
                                @endif
                            @elseif($statusKey === 'in_progress')
                            {{-- A run pauses through its Stop button. --}}
                            @unless($isRun)
                            <button type="button" class="btn btn-light-warning btn-sm"
                                wire:click.stop="updateEventStatus({{ $event->id }}, 'pause')"
                                wire:loading.attr="disabled" wire:target="updateEventStatus">
                                @include('livewire.plans.partials._busy-icon', ['icon' => 'pause-fill', 'call' => "updateEventStatus({$event->id}, 'pause')"]) Pause
                            </button>
                            @endunless
                            <button type="button" class="btn btn-light-danger btn-sm"
                                wire:click.stop="updateEventStatus({{ $event->id }}, 'terminate')"
                                wire:loading.attr="disabled" wire:target="updateEventStatus">
                                @include('livewire.plans.partials._busy-icon', ['icon' => 'stop-fill', 'call' => "updateEventStatus({$event->id}, 'terminate')"]) End
                            </button>
                            @elseif($statusKey === 'paused')
                            <button type="button" class="btn btn-light-success btn-sm"
                                wire:click.stop="updateEventStatus({{ $event->id }}, 'resume')"
                                wire:loading.attr="disabled" wire:target="updateEventStatus">
                                @include('livewire.plans.partials._busy-icon', ['icon' => 'play-fill', 'call' => "updateEventStatus({$event->id}, 'resume')"]) Resume
                            </button>
                            <button type="button" class="btn btn-light-danger btn-sm"
                                wire:click.stop="updateEventStatus({{ $event->id }}, 'terminate')"
                                wire:loading.attr="disabled" wire:target="updateEventStatus">
                                @include('livewire.plans.partials._busy-icon', ['icon' => 'stop-fill', 'call' => "updateEventStatus({$event->id}, 'terminate')"]) End
                            </button>
                            @else
                            <span class="text-muted" style="font-size: 11px;">—</span>
                            @endif
                            @endhasPermission
                            @endif
                        </td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @endif
    </div>
</div>

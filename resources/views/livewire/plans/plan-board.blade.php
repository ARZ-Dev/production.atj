<div>
    @if(session('success'))
    <div class="alert alert-success alert-dismissible fade show" role="alert">
        {{ session('success') }}
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
    @endif

    {{-- Opening an event's popup reads names and stock from the auth service
         first. The short delay keeps quick ones from flickering. --}}
    <div class="pb-opening" wire:loading.flex.delay role="status" aria-live="polite"
        wire:target="updateEventStatus, showEventDetails, showEventHistory, openHourlyCount, openPauseActivities">
        <div class="ec-busy-pill">
            <span class="spinner-border spinner-border-sm" aria-hidden="true"></span>
            <span>Opening…</span>
        </div>
    </div>

    <div class="pv-header">
        <div>
            <div class="pv-title">Plan #{{ $plan->id }}</div>
            <div class="pv-chips">
                <div class="btn-group btn-group-sm me-1">
                    <button type="button" class="btn btn-light" wire:click="goToPreviousDay"
                        wire:loading.attr="disabled" wire:target="goToPreviousDay" title="Previous day">
                        <i class="bi bi-chevron-left"></i>
                    </button>
                    <span class="pv-chip mx-2">
                        <i class="bi bi-calendar3 text-primary chip-icon"></i>
                        {{ \Carbon\Carbon::parse($plan->date)->format('d F Y') }}
                    </span>
                    <button type="button" class="btn btn-light" wire:click="goToNextDay"
                        wire:loading.attr="disabled" wire:target="goToNextDay" title="Next day">
                        <i class="bi bi-chevron-right"></i>
                    </button>
                </div>
                @if($factoryName)
                <span class="pv-chip green">
                    <i class="bi bi-building chip-icon"></i>
                    {{ $factoryName }}
                </span>
                @endif
            </div>
        </div>
        <div class="d-flex gap-2 flex-shrink-0 align-items-start">
            @if($plan->factory_id)
            <div class="btn-group btn-group-sm" role="group" aria-label="Switch view">
                <button type="button" class="btn {{ $view === 'board' ? 'btn-primary' : 'btn-light' }}"
                    wire:click="$set('view', 'board')" title="Timeline board view">
                    <i class="bi bi-kanban me-1"></i> Board
                </button>
                <button type="button" class="btn {{ $view === 'list' ? 'btn-primary' : 'btn-light' }}"
                    wire:click="$set('view', 'list')" title="List view">
                    <i class="bi bi-list-ul me-1"></i> List
                </button>
            </div>
            @endif
            @hasPermission('production.event-create')
            <button type="button" id="addEventBtn" class="btn btn-primary btn-sm">
                <i class="bi bi-plus-circle me-1"></i> Add Event
            </button>
            @endhasPermission
            <button type="button" class="btn btn-success btn-sm" wire:click="exportExcel" wire:loading.attr="disabled" wire:target="exportExcel">
                <span wire:loading wire:target="exportExcel" class="spinner-border spinner-border-sm me-1"></span>
                <i class="bi bi-file-earmark-excel me-1" wire:loading.remove wire:target="exportExcel"></i>
                Export Excel
            </button>
            <a href="{{ route('plans') }}" class="btn btn-light btn-sm">
                <i class="bi bi-arrow-left me-1"></i> Back
            </a>
        </div>
    </div>

    @if(!$plan->factory_id)
    <div class="alert alert-warning">
        <i class="bi bi-exclamation-triangle me-2"></i>
        This plan has no factory assigned. Edit the plan to assign a factory before placing events on a line.
    </div>
    @elseif($view === 'list')

    @include('livewire.plans.partials._event-list', ['rows' => $this->listRows()])

    @else

    <div class="d-flex align-items-center gap-3 mb-3 flex-wrap">
        <div class="btn-group btn-group-sm" role="group" aria-label="Board mode">
            <button type="button" class="btn {{ $boardMode === 'planned' ? 'btn-primary' : 'btn-light' }}"
                wire:click="$set('boardMode', 'planned')" title="Planned times — drag & drop to schedule">
                <i class="bi bi-calendar-check me-1"></i> Planned
            </button>
            <button type="button" class="btn {{ $boardMode === 'actual' ? 'btn-primary' : 'btn-light' }}"
                wire:click="$set('boardMode', 'actual')" title="Real run times, with emergency events in red">
                <i class="bi bi-activity me-1"></i> Actual
            </button>
            <button type="button" class="btn {{ $boardMode === 'downtime' ? 'btn-primary' : 'btn-light' }}"
                wire:click="$set('boardMode', 'downtime')" title="Emergency events only">
                <i class="bi bi-exclamation-triangle me-1"></i> Downtime
            </button>
        </div>
        @if($boardMode === 'actual')
        <div class="pbc-legend">
            <span class="pbc-legend-item"><span class="pbc-legend-swatch" style="background:#818cf8;"></span> Actual run time</span>
            <span class="pbc-legend-item"><span class="pbc-legend-swatch pbc-legend-swatch--emergency"></span> Emergency event</span>
            <span class="pbc-legend-item"><span class="pbc-legend-swatch pbc-legend-swatch--other-day"></span> Ran on another day (date on the card)</span>
            <span class="text-muted" style="font-size: 11px;">Only events that have been started appear here.</span>
        </div>
        @elseif($boardMode === 'downtime')
        <div class="pbc-legend">
            <span class="pbc-legend-item"><span class="pbc-legend-swatch pbc-legend-swatch--emergency"></span> Emergency event (cleaning, maintenance, …)</span>
            <span class="pbc-legend-item"><span class="pbc-legend-swatch pbc-legend-swatch--other-day"></span> Happened on another day (date on the card)</span>
        </div>
        @endif
    </div>

    @if($boardMode !== 'planned')

    @php
        $readonlyRows = $this->readonlyLaneRows($boardMode);
        $readonlyHasItems = collect($readonlyRows)->contains(
            fn($row) => collect($row['lanes'])->contains(fn($laneRow) => count($laneRow['layout']['items']) > 0)
        );
    @endphp

    @unless($readonlyHasItems)
    <div class="alert alert-light border text-muted py-2 px-3 mb-3" style="font-size: 12px;">
        <i class="bi bi-info-circle me-1"></i>
        {{ $boardMode === 'actual'
            ? 'No events have been started on this day yet — start an event from the list view and it will appear here with its real run time.'
            : 'No emergency events have been recorded on this day.' }}
    </div>
    @endunless

    <div class="pbc-wrap">
        @include('livewire.plans.partials._readonly-grid', [
            'rows'         => $readonlyRows,
            'mode'         => $boardMode,
            'emptyMessage' => 'No production lines found for this factory.',
        ])
    </div>

    @else

    <div class="pbc-wrap">
        <div class="pbc-tray">
            <div class="pbc-tray-head">
                <i class="bi bi-inbox text-primary"></i>
                <span class="pb-tray-title">Unplaced Events</span>
                <span class="badge bg-primary rounded-pill">{{ count($unplacedEvents) }}</span>
            </div>
            <div class="pbc-tray-body pbc-drop" data-tray>
                @forelse($unplacedEvents as $event)
                    @include('livewire.plans.partials._calendar-event-card', [
                        'event' => $event,
                        'track' => 0,
                        'fromHour' => 0,
                        'spanHours' => 1,
                    ])
                @empty
                <div class="pb-empty-hint">All events are placed.</div>
                @endforelse
            </div>
        </div>

        @include('livewire.plans.partials._planned-grid', [
            'rows'         => $this->laneRows(),
            'emptyMessage' => 'No production lines found for this factory.',
        ])
    </div>

    @endif
    @endif

    <!-- Event Details Modal -->
    <div class="modal fade" id="eventDetailsModal" tabindex="-1" aria-labelledby="eventDetailsModalLabel" aria-hidden="true" wire:ignore.self>
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="eventDetailsModalLabel">
                        @if($selectedEvent)
                        <span class="d-inline-block rounded-circle me-2" style="width:12px;height:12px;background-color: {{ $selectedEvent['color'] }}"></span>
                        {{ $selectedEvent['type_name'] }}
                        @else
                        Event Details
                        @endif
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                @if($selectedEvent)
                <div class="modal-body">
                    @if($selectedEvent['is_carry_over'])
                    <div class="alert alert-info py-2 px-3 mb-3" style="font-size:12px;">
                        <i class="bi bi-arrow-return-right me-1"></i>
                        @if($selectedEvent['runs_into_day'])
                        Started on {{ $selectedEvent['plan_date'] }} and runs past midnight into this day.
                        @else
                        Planned for {{ $selectedEvent['plan_date'] }}, but it ran on this day.
                        @endif
                        Open that day's plan to edit it.
                    </div>
                    @endif
                    <div class="row g-3">
                        <div class="col-6">
                            <div class="pvc-body-label">Time</div>
                            <div>
                                {{ $selectedEvent['from_time'] ?? '—' }}{{ $selectedEvent['to_time'] ? ' – '.$selectedEvent['to_time'] : '' }}
                                @if($selectedEvent['crosses_midnight'] && $selectedEvent['to_time'])
                                <span class="text-muted" style="font-size:11px;">(+{{ $selectedEvent['to_day_offset'] }} day{{ $selectedEvent['to_day_offset'] > 1 ? 's' : '' }})</span>
                                @endif
                            </div>
                        </div>
                        <div class="col-6">
                            <div class="pvc-body-label">Duration</div>
                            <div>{{ $selectedEvent['duration'] ? $selectedEvent['duration'].' min' : '—' }}</div>
                        </div>

                        @if($selectedEvent['has_recipe'])
                        <div class="col-6">
                            <div class="pvc-body-label">Batch Count</div>
                            <div>{{ $selectedEvent['batch_count'] ?? '—' }}</div>
                        </div>
                        <div class="col-6">
                            <div class="pvc-body-label">Item</div>
                            <div>{{ $selectedEvent['item_name'] ?? '—' }}</div>
                        </div>
                        <div class="col-6">
                            <div class="pvc-body-label">Recipe Type</div>
                            <div>{{ $selectedEvent['recipe_type_name'] ?? '—' }}</div>
                        </div>
                        <div class="col-6">
                            <div class="pvc-body-label">Recipe</div>
                            <div>{{ $selectedEvent['recipe_name'] ?? '—' }}</div>
                        </div>
                        @endif

                        <div class="col-6">
                            <div class="pvc-body-label">Production Line</div>
                            <div>
                                {{ $selectedEvent['production_line_name'] ?? '—' }}
                            </div>
                        </div>
                        <div class="col-6">
                            <div class="pvc-body-label">{{ $selectedEvent['placeable_kind'] ?? 'Lane' }}</div>
                            <div>{{ $selectedEvent['placeable_name'] ?? '—' }}</div>
                        </div>

                        @if($selectedEvent['status'])
                        <div class="col-6">
                            <div class="pvc-body-label">Status</div>
                            <div>{{ $selectedEvent['status'] }}</div>
                        </div>
                        @endif

                        @if(!empty($selectedEvent['run']))
                        @include('livewire.plans.partials._run-details')
                        @endif

                        @if(!empty($selectedEvent['feeds']))
                        <div class="col-12">
                            <div class="pvc-body-label">Feeds</div>
                            <div>
                                <i class="bi bi-arrow-right-circle text-primary me-1"></i>
                                {{ $selectedEvent['feeds']['name'] }} run #{{ $selectedEvent['feeds']['id'] }}{{ $selectedEvent['feeds']['from'] ? ' · starts ' . $selectedEvent['feeds']['from'] : '' }}
                            </div>
                        </div>
                        @endif

                        @if($selectedEvent['description'])
                        <div class="col-12">
                            <div class="pvc-body-label">Description</div>
                            <div>{{ $selectedEvent['description'] }}</div>
                        </div>
                        @endif
                    </div>
                </div>
                @endif
                <div class="modal-footer">
                    @hasPermission('production.event-create')
                    @if($selectedEvent && !$selectedEvent['is_carry_over'])
                    @if($selectedEvent['started'])
                    {{-- A started event's stock is tied to it — see PlanBoard::deleteEvent(). --}}
                    <span class="text-muted small me-auto">
                        <i class="bi bi-lock me-1"></i>Started events can't be deleted.
                    </span>
                    @else
                    <button type="button" class="btn btn-danger me-auto"
                        wire:click="deleteEvent({{ $selectedEvent['id'] }})"
                        wire:confirm="Delete this event? This cannot be undone.">
                        <i class="bi bi-trash me-1"></i> Delete
                    </button>
                    @endif
                    <button type="button" id="editEventBtn" class="btn btn-primary" data-event-id="{{ $selectedEvent['id'] }}">
                        <i class="bi bi-pencil-square me-1"></i> Edit
                    </button>
                    @endif
                    @endhasPermission
                    <button type="button" class="btn btn-light-secondary" data-bs-dismiss="modal">Close</button>
                </div>
            </div>
        </div>
    </div>

    @hasPermission('production.event-create')
    <!-- Event Create/Edit Modal -->
    <div class="modal fade" id="eventCreateModal" tabindex="-1" aria-labelledby="eventCreateModalLabel" aria-hidden="true" wire:ignore.self>
        <div class="modal-dialog modal-xl">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="eventCreateModalLabel">
                        <i class="bi bi-list-task text-primary me-2"></i>
                        <span id="eventCreateModalTitleText">Add Event</span> — Plan #{{ $plan->id }}
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    @livewire('events.event-create', ['planId' => $plan->id], key('event-create-' . $plan->id))
                </div>
            </div>
        </div>
    </div>
    @endhasPermission

    @hasPermission('production.event-create')
    <!-- Event Status Action Modal (start / pause / resume / terminate) -->
    <div class="modal fade" id="eventActionModal" tabindex="-1" aria-labelledby="eventActionModalLabel" aria-hidden="true"
        data-bs-backdrop="static" wire:ignore.self>
        <div class="modal-dialog modal-xl modal-dialog-scrollable">
            <div class="modal-content">
                @if($eventAction)
                @php
                    $actionMeta = [
                        'start'      => ['title' => 'Start Event',      'icon' => 'play-fill',             'btn' => 'btn-success', 'submit' => 'Start Event'],
                        'pause'      => ['title' => 'Pause Event',      'icon' => 'pause-fill',            'btn' => 'btn-warning', 'submit' => 'Pause Event'],
                        'resume'     => ['title' => 'Resume Event',     'icon' => 'play-fill',             'btn' => 'btn-success', 'submit' => 'Resume Event'],
                        'terminate'  => ['title' => 'End Event',        'icon' => 'stop-fill',             'btn' => 'btn-danger',  'submit' => 'End Event'],
                        'activities' => ['title' => 'Emergency Events', 'icon' => 'exclamation-triangle',  'btn' => 'btn-primary', 'submit' => 'Save Emergency Events'],
                        'count'      => ['title' => 'Hourly Count',     'icon' => 'speedometer2',          'btn' => 'btn-primary', 'submit' => 'Save Count'],
                    ][$eventAction['action']];

                    // A line run: one event for the whole line.
                    if (!empty($eventAction['run'])) {
                        $actionMeta = array_merge($actionMeta, match ($eventAction['action']) {
                            'start'      => ['title' => 'Start Run', 'submit' => 'Start Run'],
                            'terminate'  => ['title' => 'End Run', 'submit' => 'End Run'],
                            // One Stop for the whole line (a pause) and for one station.
                            'activities' => !empty($eventAction['can_stop_line']) && $runStopScope === 'line'
                                ? ['title' => 'Stop', 'icon' => 'pause-fill', 'btn' => 'btn-warning', 'submit' => 'Stop the Line']
                                : ['title' => 'Stop', 'icon' => 'exclamation-octagon', 'submit' => 'Save Station Stops'],
                            default      => [],
                        });
                    }
                @endphp
                <div class="modal-header">
                    <h5 class="modal-title" id="eventActionModalLabel">
                        <i class="bi bi-{{ $actionMeta['icon'] }} me-1"></i>
                        {{ $actionMeta['title'] }} —
                        <span class="d-inline-block rounded-circle mx-1" style="width:12px;height:12px;background-color: {{ $eventAction['color'] }}"></span>
                        {{ $eventAction['type_name'] }}
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    @if($eventAction['action'] === 'start' && !empty($eventAction['run']))

                    @include('livewire.plans.partials._run-start')

                    @elseif($eventAction['action'] === 'start')

                    @php
                        $startSections = [[
                            'role'       => 'lead',
                            'has_recipe' => (bool) ($eventAction['has_recipe'] ?? false),
                        ]];
                    @endphp

                    @foreach($startSections as $section)
                    @php $sectionRows = collect($actionInputs)->filter(fn($row) => ($row['role'] ?? 'lead') === $section['role'])->all(); @endphp

                    @if(count($sectionRows))
                    @if($section['has_recipe'])
                    @php $startBatchCount = ($eventAction['batch_count'] ?? 1) + 0; @endphp
                    <div class="alert alert-info py-2 px-3 mb-2" style="font-size: 12px;">
                        <i class="bi bi-stack me-1"></i>
                        This event runs <strong>{{ $startBatchCount }}</strong>
                        {{ $startBatchCount == 1 ? 'batch' : 'batches' }}. The recipe states its quantities
                        for 1 batch ("Per Batch"), so each original quantity below is that amount × {{ $startBatchCount }}.
                    </div>
                    @endif
                    <p class="text-muted mb-2" style="font-size: 12px;">
                        @if($section['has_recipe'])
                        Used quantities are pre-filled for all the batches — adjust any that differed, then start the event.
                        @else
                        Used quantities are pre-filled from this event type's planned amounts — adjust any that
                        differed, clear the items you didn't use, then start the event.
                        @endif
                    </p>
                    @include('livewire.plans.partials._action-quantity-table', [
                        'rows'          => $sectionRows,
                        'model'         => 'actionInputs',
                        'keyPrefix'     => 'actionInputs-' . $section['role'],
                        'actualLabel'   => 'Used Qty',
                        'percentLabel'  => '% Difference',
                        'showOriginal'  => true,
                        'showAvailable' => true,
                        'showPerBatch'  => $section['has_recipe'],
                        'totalLabel'    => 'Original Qty',
                    ])
                    @else
                    <div class="alert alert-warning py-2 px-3" style="font-size: 12px;">
                        <i class="bi bi-exclamation-triangle me-1"></i>
                        @if($section['has_recipe'])
                        This recipe has no input items defined — no quantities will be recorded.
                        @else
                        No items are defined for this event type — no quantities will be recorded.
                        Add items to this event type if you want to track usage. You can still start the event below.
                        @endif
                    </div>
                    @endif
                    @endforeach

                    @if(count($actionInputs))
                    <div class="text-muted mb-2" style="font-size: 11px;">
                        <i class="bi bi-info-circle me-1"></i>
                        "In Stock" is what the source warehouse had when this window opened
                        (on hand minus reserved and in process). A row in red uses more than that,
                        and the event can't start with it. Availability is checked again
                        against live stock when you start the event.
                    </div>
                    @endif
                    <div class="row g-3 mt-0">
                        <div class="col-md-6">
                            <label class="form-label">Start Time <span class="text-danger">*</span></label>
                            <input type="datetime-local" class="form-control @error('actionTime') is-invalid @enderror"
                                wire:model="actionTime">
                            @error('actionTime')
                            <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="col-12">
                            <label class="form-label">Notes</label>
                            <textarea class="form-control" rows="3" wire:model="actionNotes"
                                placeholder="Optional notes about the quantities used…"></textarea>
                        </div>
                    </div>

                    @elseif($eventAction['action'] === 'terminate' && !empty($eventAction['run']))

                    @include('livewire.plans.partials._run-end')

                    @elseif($eventAction['action'] === 'terminate')

                    @php
                        $endSections = [[
                            'role'        => 'lead',
                            'has_recipe'  => (bool) ($eventAction['has_recipe'] ?? false),
                            'batch_count' => $eventAction['batch_count'] ?? 1,
                        ]];
                        $ofRole = fn(array $rows, string $role) => collect($rows)->filter(fn($row) => ($row['role'] ?? 'lead') === $role)->all();
                    @endphp

                    @foreach($endSections as $section)
                    @php
                        $sectionOutputs = $ofRole($actionOutputs, $section['role']);
                        $sectionSides   = $ofRole($actionSideProducts, $section['role']);
                        $sectionRecon   = $ofRole($actionReconciliation, $section['role']);
                        $endBatchCount  = $section['batch_count'];
                    @endphp

                    @if($section['has_recipe'])
                    <div class="alert alert-info py-2 px-3 mb-2" style="font-size: 12px;">
                        <i class="bi bi-stack me-1"></i>
                        This event runs <strong>{{ $endBatchCount + 0 }}</strong>
                        {{ $endBatchCount == 1 ? 'batch' : 'batches' }}. The recipe states its
                        quantities per batch, so every expected total below is the per-batch
                        amount × {{ $endBatchCount + 0 }}.
                    </div>
                    <div class="fw-bold mb-1" style="font-size: 13px;">
                        <i class="bi bi-box-seam me-1 text-primary"></i> Produced Item
                    </div>
                    @include('livewire.plans.partials._action-quantity-table', [
                        'rows'         => $sectionOutputs,
                        'model'        => 'actionOutputs',
                        'keyPrefix'    => 'actionOutputs-' . $section['role'],
                        'actualLabel'  => 'Produced Qty',
                        'percentLabel' => '% Produced',
                        'showPerBatch' => true,
                    ])

                    @if(count($sectionSides))
                    <div class="fw-bold mb-1 mt-3" style="font-size: 13px;">
                        <i class="bi bi-boxes me-1 text-primary"></i> Side Products
                    </div>
                    @include('livewire.plans.partials._action-quantity-table', [
                        'rows'         => $sectionSides,
                        'model'        => 'actionSideProducts',
                        'keyPrefix'    => 'actionSideProducts-' . $section['role'],
                        'actualLabel'  => 'Produced Qty',
                        'percentLabel' => '% Produced',
                        'showPerBatch' => true,
                    ])
                    @endif
                    @endif

                    @if(count($sectionRecon))
                    <div class="fw-bold mb-1 mt-3" style="font-size: 13px;">
                        <i class="bi bi-clipboard-check me-1 text-primary"></i> Used Items — Actual
                    </div>
                    <p class="text-muted mb-2" style="font-size: 12px;">
                        These quantities were taken when the event started but couldn't be verified then.
                        Enter what was really used; anything left over is booked back into stock or
                        written off as waste, on its own document.
                    </p>
                    @include('livewire.plans.partials._end-reconciliation-table', [
                        'rows'      => $sectionRecon,
                        'model'     => 'actionReconciliation',
                        'keyPrefix' => 'actionReconciliation-' . $section['role'],
                    ])
                    <div class="text-muted mb-2" style="font-size: 11px;">
                        <i class="bi bi-info-circle me-1"></i>
                        Only the actual used quantity is deducted from stock. A leftover sent
                        <strong>back to stock</strong> creates an approved Stock In and leaves the on-hand
                        unchanged; a leftover sent to <strong>waste</strong> creates an approved Waste and
                        deducts it. Both name this event in their notes.
                    </div>
                    @endif
                    @endforeach

                    <div class="row g-3 mt-0">
                        <div class="col-md-6">
                            <label class="form-label">End Time <span class="text-danger">*</span></label>
                            <input type="datetime-local" class="form-control @error('actionTime') is-invalid @enderror"
                                wire:model="actionTime">
                            @error('actionTime')
                            <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="col-12">
                            <label class="form-label">Notes</label>
                            <textarea class="form-control" rows="3" wire:model="actionNotes"
                                placeholder="Optional notes about ending this event…"></textarea>
                        </div>
                    </div>

                    @elseif($eventAction['action'] === 'pause')

                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label">Pause Time <span class="text-danger">*</span></label>
                            <input type="datetime-local" class="form-control @error('actionTime') is-invalid @enderror"
                                wire:model="actionTime">
                            @error('actionTime')
                            <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="col-12">
                            <label class="form-label">Reason</label>
                            <textarea class="form-control" rows="3" wire:model="actionReason"
                                placeholder="Why is this event being paused?"></textarea>
                        </div>
                        <div class="col-12">
                            <div class="alert alert-info py-2 px-3 mb-0" style="font-size: 12px;">
                                <i class="bi bi-exclamation-triangle me-1"></i>
                                Once paused, use the "Emergency" button on the event to record
                                emergency events (Cleaning, Maintenance, …).
                            </div>
                        </div>
                    </div>

                    @elseif($eventAction['action'] === 'resume')

                    <div class="row g-3">
                        @if($eventAction['paused_at'])
                        <div class="col-md-4">
                            <div class="pvc-body-label">Paused At</div>
                            <div>{{ $eventAction['paused_at'] }}</div>
                        </div>
                        <div class="col-md-4">
                            <div class="pvc-body-label">Expected Duration</div>
                            <div>{{ $eventAction['expected_duration'] ? $eventAction['expected_duration'] . ' min' : '—' }}</div>
                        </div>
                        <div class="col-md-4">
                            <div class="pvc-body-label">Actual Duration (so far)</div>
                            <div>
                                {{ $eventAction['actual_duration'] !== null ? $eventAction['actual_duration'] . ' min' : '—' }}
                                @if($eventAction['expected_duration'] && $eventAction['actual_duration'] > $eventAction['expected_duration'])
                                <span class="badge bg-danger ms-1">over expected</span>
                                @endif
                            </div>
                        </div>
                        <div class="col-12">
                            <div class="pvc-body-label">Emergency Events During Pause</div>
                            @if(count($eventAction['activities']))
                            <div class="mt-1">
                                @foreach($eventAction['activities'] as $activity)
                                <span class="badge bg-primary me-1 mb-1">
                                    {{ $activity['type_name'] }}{{ $activity['expected_duration'] ? ' · ' . $activity['expected_duration'] . ' min' : '' }}
                                </span>
                                @endforeach
                            </div>
                            @else
                            <div class="text-muted" style="font-size: 12px;">No emergency events were recorded during this pause.</div>
                            @endif
                        </div>
                        @if($eventAction['pause_reason'])
                        <div class="col-12">
                            <div class="pvc-body-label">Pause Reason</div>
                            <div>{{ $eventAction['pause_reason'] }}</div>
                        </div>
                        @endif
                        @else
                        <div class="col-12">
                            <div class="alert alert-info py-2 px-3 mb-0" style="font-size: 12px;">
                                No pause record was found for this event.
                            </div>
                        </div>
                        @endif
                        <div class="col-md-6">
                            <label class="form-label">Resume Time <span class="text-danger">*</span></label>
                            <input type="datetime-local" class="form-control @error('actionTime') is-invalid @enderror"
                                wire:model.live="actionTime">
                            @error('actionTime')
                            <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="col-12">
                            <label class="form-label">Reason <span class="text-danger">*</span></label>
                            <textarea class="form-control @error('actionReason') is-invalid @enderror" rows="3"
                                wire:model="actionReason" placeholder="Why is this event being resumed?"></textarea>
                            @error('actionReason')
                            <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>
                    </div>

                    @elseif($eventAction['action'] === 'count')

                    @include('livewire.plans.partials._run-count')

                    @elseif($eventAction['action'] === 'activities')

                    @php
                        // A line run's one Stop: the whole line (a pause) or one station.
                        $runStop  = !empty($eventAction['run']);
                        $lineStop = !empty($eventAction['can_stop_line']) && $runStopScope === 'line';
                    @endphp

                    @if($eventAction['can_add'] && $runStop && empty($eventAction['paused']))
                    <div class="d-flex align-items-center gap-2 mb-3" style="font-size: 12px;">
                        <span class="badge bg-success">Running</span>
                        <span class="text-muted">Record a stop of one station, or of the whole line, below.</span>
                    </div>
                    @elseif($eventAction['can_add'])
                    <div class="d-flex align-items-center gap-2 mb-3" style="font-size: 12px;">
                        <span class="badge bg-warning text-dark">{{ $runStop ? 'Line stopped' : 'Paused' }}</span>
                        <span class="text-muted">since {{ $eventAction['paused_at'] ?? '—' }}</span>
                    </div>
                    @else
                    <div class="alert alert-warning py-2 px-3 mb-3" style="font-size: 12px;">
                        <i class="bi bi-exclamation-triangle me-1"></i>
                        @if($runStop)
                        This run still has ongoing station stops — end them below.
                        @else
                        This event still has ongoing emergency events — end them below.
                        New emergency events can only be added while the event is paused.
                        @endif
                    </div>
                    @endif

                    <div class="mb-3">
                        <div class="fw-bold mb-1" style="font-size: 13px;">{{ $runStop ? 'Recorded Station Stops' : 'Recorded Emergency Events' }}</div>
                        @if(count($eventAction['existing_activities']))
                        <div class="table-responsive">
                            <table class="table table-sm mb-0" style="font-size: 12px;">
                                <thead>
                                    <tr>
                                        <th>Event Type</th>
                                        <th>Expected Duration</th>
                                        <th>Added</th>
                                        <th>Ended</th>
                                        <th></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach($eventAction['existing_activities'] as $activity)
                                    <tr wire:key="existing-activity-{{ $activity['id'] }}">
                                        <td>
                                            {{ $activity['type_name'] }}
                                            @if(!empty($activity['station']))
                                            <span class="badge bg-light-secondary text-secondary ms-1">{{ $activity['station'] }}</span>
                                            @endif
                                            @if($activity['reason'])
                                            <div class="text-muted" style="font-size: 11px;"><i class="bi bi-chat-left-text me-1"></i>{{ $activity['reason'] }}</div>
                                            @endif
                                            @if(!empty($activity['items']))
                                            <div class="text-muted" style="font-size: 11px;">
                                                <i class="bi bi-box-seam me-1"></i>
                                                @foreach($activity['items'] as $usedItem)
                                                {{ $usedItem['item_name'] }} {{ $usedItem['quantity'] + 0 }}{{ $usedItem['unit_name'] ? ' ' . $usedItem['unit_name'] : '' }}@if(!$loop->last), @endif
                                                @endforeach
                                            </div>
                                            @endif
                                        </td>
                                        <td>{{ $activity['expected_duration'] ? $activity['expected_duration'] . ' min' : '—' }}</td>
                                        <td>{{ $activity['at'] }}{{ $activity['by'] ? ' · ' . $activity['by'] : '' }}</td>
                                        <td>
                                            @if($activity['ended_at'])
                                            {{ $activity['ended_at'] }}{{ $activity['actual_duration'] !== null ? ' · ' . $activity['actual_duration'] . ' min' : '' }}
                                            @if($activity['end_note'])
                                            <i class="bi bi-chat-left-text ms-1" title="{{ $activity['end_note'] }}"></i>
                                            @endif
                                            @else
                                            <span class="text-muted">Ongoing</span>
                                            @endif
                                        </td>
                                        <td class="text-end">
                                            @if(!$activity['ended_at'])
                                            <button type="button" class="btn btn-light-danger btn-sm py-0"
                                                wire:click="beginEndActivity({{ $activity['id'] }})">
                                                <i class="bi bi-stop-fill"></i> End
                                            </button>
                                            @endif
                                        </td>
                                    </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                        @else
                        <div class="text-muted" style="font-size: 12px;">{{ $runStop ? 'No station stops have been recorded for this run yet.' : 'No emergency events have been recorded for this event yet.' }}</div>
                        @endif

                        @if($endingActivity)
                        @php $endingRow = collect($eventAction['existing_activities'])->firstWhere('id', $endingActivity['id']); @endphp
                        <div class="border rounded p-3 mt-2 bg-light">
                            <div class="fw-bold mb-2" style="font-size: 13px;">
                                <i class="bi bi-stop-fill text-danger me-1"></i>
                                {{ $runStop ? 'End Station Stop' : 'End Emergency Event' }}{{ $endingRow ? ' — ' . $endingRow['type_name'] : '' }}
                            </div>
                            <div class="row g-2">
                                <div class="col-md-5">
                                    <label class="form-label mb-1" style="font-size: 12px;">End Time <span class="text-danger">*</span></label>
                                    <input type="datetime-local" class="form-control form-control-sm @error('endingActivity.time') is-invalid @enderror"
                                        wire:model="endingActivity.time">
                                    @error('endingActivity.time')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                    @enderror
                                </div>
                                <div class="col-md-7">
                                    <label class="form-label mb-1" style="font-size: 12px;">Note</label>
                                    <input type="text" class="form-control form-control-sm"
                                        wire:model="endingActivity.note" placeholder="Optional note…">
                                </div>
                                <div class="col-12 d-flex gap-2 justify-content-end">
                                    <button type="button" class="btn btn-light-secondary btn-sm" wire:click="cancelEndActivity">Cancel</button>
                                    <button type="button" class="btn btn-danger btn-sm" wire:click="submitEndActivity"
                                        wire:loading.attr="disabled" wire:target="submitEndActivity">
                                        <i class="bi bi-stop-fill me-1"></i> {{ $runStop ? 'End Station Stop' : 'End Emergency Event' }}
                                    </button>
                                </div>
                            </div>
                        </div>
                        @endif
                    </div>

                    @if($eventAction['can_add'])
                    @if(!empty($eventAction['can_stop_line']))
                    <div class="mb-3">
                        <div class="fw-bold mb-1" style="font-size: 13px;">What stopped?</div>
                        <div class="btn-group w-100" role="group" aria-label="What stopped">
                            <input type="radio" class="btn-check" name="run_stop_scope" id="run_stop_station"
                                wire:model.live="runStopScope" value="station" autocomplete="off">
                            <label class="btn btn-outline-primary btn-sm" for="run_stop_station">
                                <i class="bi bi-gear me-1"></i> One station — the line runs on
                            </label>
                            <input type="radio" class="btn-check" name="run_stop_scope" id="run_stop_line"
                                wire:model.live="runStopScope" value="line" autocomplete="off">
                            <label class="btn btn-outline-warning btn-sm" for="run_stop_line">
                                <i class="bi bi-pause-fill me-1"></i> The whole line
                            </label>
                        </div>
                        <div class="form-text">
                            @if($lineStop)
                            The run pauses until you resume it, charged to the station that stopped it. What's done
                            meanwhile (cleaning, a repair …) is recorded with Stop again, as a station stop.
                            @else
                            One machine is down while the rest of the line runs on, as fast as that stage's other
                            stations allow.
                            @endif
                        </div>
                    </div>
                    @endif

                    @if($lineStop)
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label">Stop Time <span class="text-danger">*</span></label>
                            <input type="datetime-local" class="form-control @error('actionTime') is-invalid @enderror"
                                wire:model="actionTime">
                            @error('actionTime')
                            <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>
                        @if(!empty($eventAction['stations']))
                        <div class="col-md-6">
                            <label class="form-label">Station that stopped the line <span class="text-danger">*</span></label>
                            <select class="form-select @error('actionStationId') is-invalid @enderror" wire:model="actionStationId">
                                <option value="">Select station…</option>
                                @foreach(collect($eventAction['stations'])->groupBy('type') as $type => $group)
                                <optgroup label="{{ $type }}">
                                    @foreach($group as $station)
                                    <option value="{{ $station['id'] }}">{{ $station['name'] }}</option>
                                    @endforeach
                                </optgroup>
                                @endforeach
                            </select>
                            @error('actionStationId')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        @endif
                        <div class="col-12">
                            <label class="form-label">Reason</label>
                            <textarea class="form-control" rows="3" wire:model="actionReason"
                                placeholder="What happened? e.g. oven belt drifting"></textarea>
                        </div>
                    </div>
                    @else
                    @if(empty($eventAction['can_stop_line']))
                    <div class="fw-bold mb-1" style="font-size: 13px;">{{ $runStop ? 'Add Station Stops' : 'Add Emergency Events' }}</div>
                    @endif
                    <div class="mb-2" style="max-width: 260px;">
                        <label class="form-label mb-1" style="font-size: 12px;">Time <span class="text-danger">*</span></label>
                        <input type="datetime-local" class="form-control form-control-sm @error('actionTime') is-invalid @enderror"
                            wire:model="actionTime">
                        @error('actionTime')
                        <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>
                    <div class="mb-3">
                        <label class="form-label mb-1" style="font-size: 12px;">Reason <span class="text-danger">*</span></label>
                        <textarea class="form-control form-control-sm @error('actionReason') is-invalid @enderror" rows="2"
                            wire:model="actionReason" placeholder="{{ $runStop ? 'What happened? e.g. film roll change' : 'Why are these emergency events happening?' }}"></textarea>
                        @error('actionReason')
                        <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>
                    @foreach($pauseActivityRows as $i => $row)
                    <div class="border rounded p-2 mb-2" wire:key="pause-activity-row-{{ $i }}">
                        <div class="d-flex gap-2 align-items-start">
                            <div class="flex-grow-1">
                                <select class="form-select form-select-sm @error("pauseActivityRows.{$i}.event_type_id") is-invalid @enderror"
                                    wire:model.live="pauseActivityRows.{{ $i }}.event_type_id">
                                    <option value="">Select event type…</option>
                                    @foreach($pauseEventTypes as $type)
                                    <option value="{{ $type['id'] }}">{{ $type['name'] }}</option>
                                    @endforeach
                                </select>
                                @error("pauseActivityRows.{$i}.event_type_id")
                                <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                            </div>
                            @if(!empty($eventAction['run']) && !empty($eventAction['stations']))
                            <div style="width: 220px;">
                                <select class="form-select form-select-sm @error("pauseActivityRows.{$i}.station_id") is-invalid @enderror"
                                    wire:model="pauseActivityRows.{{ $i }}.station_id">
                                    <option value="">Station…</option>
                                    @foreach(collect($eventAction['stations'])->groupBy('type') as $type => $group)
                                    <optgroup label="{{ $type }}">
                                        @foreach($group as $station)
                                        <option value="{{ $station['id'] }}">{{ $station['name'] }}</option>
                                        @endforeach
                                    </optgroup>
                                    @endforeach
                                </select>
                                @error("pauseActivityRows.{$i}.station_id")<div class="invalid-feedback">{{ $message }}</div>@enderror
                            </div>
                            @endif
                            <div style="width: 140px;">
                                @php $rowType = collect($pauseEventTypes)->firstWhere('id', (int) ($row['event_type_id'] ?? 0)); @endphp
                                <input type="text" class="form-control form-control-sm" disabled
                                    title="Expected duration"
                                    value="{{ $rowType && $rowType['duration'] ? $rowType['duration'] . ' min' : '—' }}">
                            </div>
                            <button type="button" class="btn btn-light-danger btn-sm"
                                wire:click="removePauseActivityRow({{ $i }})"
                                @if(count($pauseActivityRows) <= 1) disabled @endif>
                                <i class="bi bi-trash"></i>
                            </button>
                        </div>

                        @if(!empty($row['items']))
                        @php
                            $itemGroups = [];
                            foreach ($row['items'] as $j => $emItem) {
                                $itemGroups[$emItem['item_type_name'] ?? 'Other'][$j] = $emItem;
                            }
                        @endphp
                        <div class="text-muted mt-2 mb-1" style="font-size: 11px;">
                            <i class="bi bi-box-seam me-1"></i>Enter the quantity used for any item consumed — leave the rest empty.
                        </div>
                        <div class="table-responsive">
                            <table class="table table-sm align-middle mb-0 aqt-table" style="font-size: 12px;">
                                <thead>
                                    <tr>
                                        <th>Item</th>
                                        <th style="width: 150px;">Unit</th>
                                        <th style="width: 110px;">Original Qty</th>
                                        <th style="width: 120px;">Used Qty</th>
                                        <th style="width: 110px;">% Difference</th>
                                    </tr>
                                </thead>
                                @foreach($itemGroups as $groupName => $groupItems)
                                <tbody wire:key="pa-{{ $i }}-group-{{ $loop->index }}">
                                    <tr class="aqt-group-row">
                                        <td colspan="5" class="aqt-group-title">
                                            <i class="bi bi-tag-fill me-1"></i>{{ $groupName }}
                                            <span class="aqt-group-count">{{ count($groupItems) }}</span>
                                        </td>
                                    </tr>
                                    @foreach($groupItems as $j => $emItem)
                                    <tr wire:key="pa-{{ $i }}-item-{{ $j }}">
                                        <td>{{ $emItem['item_name'] ?? '—' }}</td>
                                        <td>{{ $emItem['unit_name'] ?? '—' }}</td>
                                        <td>
                                            <input type="number" class="form-control form-control-sm"
                                                value="{{ ($emItem['planned_quantity'] ?? 0) + 0 }}" disabled>
                                        </td>
                                        <td>
                                            <input type="number" step="any" min="0" placeholder="0"
                                                class="form-control form-control-sm @error("pauseActivityRows.{$i}.items.{$j}.quantity") is-invalid @enderror"
                                                wire:model="pauseActivityRows.{{ $i }}.items.{{ $j }}.quantity"
                                                data-qty-input data-planned="{{ $emItem['planned_quantity'] ?? '' }}">
                                            @error("pauseActivityRows.{$i}.items.{$j}.quantity")
                                            <div class="invalid-feedback">{{ $message }}</div>
                                            @enderror
                                        </td>
                                        <td>
                                            <div class="input-group input-group-sm">
                                                <input type="text" class="form-control" data-qty-percent
                                                    value="{{ ($emItem['percentage'] ?? null) !== null ? $emItem['percentage'] + 0 : '' }}" disabled>
                                                <span class="input-group-text">%</span>
                                            </div>
                                        </td>
                                    </tr>
                                    @endforeach
                                </tbody>
                                @endforeach
                            </table>
                        </div>
                        @elseif(!empty($row['event_type_id']))
                        <div class="text-muted mt-2" style="font-size: 11px;">
                            <i class="bi bi-info-circle me-1"></i>No items are defined for this event type.
                        </div>
                        @endif
                    </div>
                    @endforeach
                    <button type="button" class="btn btn-light-primary btn-sm" wire:click="addPauseActivityRow">
                        <i class="bi bi-plus-circle me-1"></i> Add another
                    </button>
                    @endif
                    @endif

                    @endif
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-light-secondary" data-bs-dismiss="modal">
                        {{ $eventAction['action'] === 'activities' && !$eventAction['can_add'] ? 'Close' : 'Cancel' }}
                    </button>
                    @if($eventAction['action'] !== 'activities' || $eventAction['can_add'])
                    <button type="button" class="btn {{ $actionMeta['btn'] }}" wire:click="submitEventAction"
                        wire:loading.attr="disabled" wire:target="submitEventAction">
                        <span wire:loading wire:target="submitEventAction" class="spinner-border spinner-border-sm me-1"></span>
                        {{ $actionMeta['submit'] }}
                    </button>
                    @endif
                </div>
                @endif
            </div>
        </div>
    </div>
    @endhasPermission

    <!-- Event Status History Modal -->
    <div class="modal fade" id="eventHistoryModal" tabindex="-1" aria-labelledby="eventHistoryModalLabel" aria-hidden="true" wire:ignore.self>
        <div class="modal-dialog modal-lg modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="eventHistoryModalLabel">
                        <i class="bi bi-clock-history text-primary me-2"></i>
                        @if($eventHistory)
                        Status History —
                        <span class="d-inline-block rounded-circle mx-1" style="width:12px;height:12px;background-color: {{ $eventHistory['color'] }}"></span>
                        {{ $eventHistory['type_name'] }}
                        @else
                        Status History
                        @endif
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    @if($eventHistory)
                    @if(!empty($eventHistory['run']) && ($eventHistory['run']['summary'] || $eventHistory['run']['stages'] || $eventHistory['run']['counts']))
                    @include('livewire.plans.partials._run-history')
                    @endif
                    @if(empty($eventHistory['logs']) && empty($eventHistory['other_activities']))
                    <div class="pb-empty-hint">No status changes have been recorded for this event yet.</div>
                    @else
                    @php
                        $actionBadges = [
                            'start'     => 'bg-success',
                            'pause'     => 'bg-warning text-dark',
                            'resume'    => 'bg-info text-dark',
                            'terminate' => 'bg-danger',
                        ];
                        $actionLabels = ['terminate' => 'End'];
                        $sourceLabels = [
                            'input' => 'Used', 'output' => 'Produced', 'side_product' => 'Side Product',
                            // A line run's
                            'stage_output' => 'Went through', 'reject' => 'Waste', 'input_leftover' => 'Left over', 'stage_leftover' => 'Left over',
                        ];
                    @endphp
                    <div class="d-flex flex-column gap-3">
                        @foreach($eventHistory['logs'] as $log)
                        <div class="border rounded p-3">
                            <div class="d-flex align-items-center gap-2 flex-wrap">
                                <span class="badge {{ $actionBadges[$log['action']] ?? 'bg-secondary' }}">{{ $actionLabels[$log['action']] ?? ucfirst($log['action']) }}</span>
                                <span style="font-size: 12px;">{{ $log['from'] }} <i class="bi bi-arrow-right"></i> {{ $log['to'] }}</span>
                                <span class="text-muted ms-auto" style="font-size: 12px;">
                                    {{ $log['at'] }}{{ $log['by'] ? ' · ' . $log['by'] : '' }}
                                </span>
                            </div>
                            @if($log['actual_duration'] !== null)
                            <div class="mt-2" style="font-size: 12px;">
                                <span class="text-muted">Pause duration:</span> {{ $log['actual_duration'] }} min
                            </div>
                            @endif
                            @if(!empty($log['station']))
                            <div class="mt-1" style="font-size: 12px;">
                                <span class="text-muted">Station:</span> {{ $log['station'] }}
                            </div>
                            @endif
                            @if(!empty($log['activities']))
                            <div class="mt-2" style="font-size: 12px;">
                                <span class="text-muted">Emergency events:</span>
                                <div class="d-flex flex-column gap-1 mt-1">
                                    @foreach($log['activities'] as $activity)
                                    <div>
                                        <span class="badge bg-primary me-1">{{ $activity['type_name'] }}</span>
                                        <span class="text-muted">
                                            {{ $activity['at'] }}{{ $activity['by'] ? ' · ' . $activity['by'] : '' }}{{ $activity['expected_duration'] ? ' · expected ' . $activity['expected_duration'] . ' min' : '' }}{{ $activity['ended_at'] ? ' · ended ' . $activity['ended_at'] : '' }}{{ $activity['actual_duration'] !== null ? ' · actual ' . $activity['actual_duration'] . ' min' : '' }}
                                        </span>
                                        @if($activity['reason'])
                                        <div class="ms-1" style="font-size: 11px;">
                                            <span class="text-muted">Reason:</span> {{ $activity['reason'] }}
                                        </div>
                                        @endif
                                        @if(!empty($activity['items']))
                                        <div class="ms-1" style="font-size: 11px;">
                                            <span class="text-muted">Items used:</span>
                                            @foreach($activity['items'] as $usedItem)
                                            {{ $usedItem['item_name'] }} {{ $usedItem['quantity'] + 0 }}{{ $usedItem['unit_name'] ? ' ' . $usedItem['unit_name'] : '' }}@if(!$loop->last), @endif
                                            @endforeach
                                        </div>
                                        @endif
                                        @if($activity['end_note'])
                                        <div class="ms-1" style="font-size: 11px;">
                                            <i class="bi bi-chat-left-text me-1 text-muted"></i>{{ $activity['end_note'] }}
                                        </div>
                                        @endif
                                    </div>
                                    @endforeach
                                </div>
                            </div>
                            @endif
                            @if($log['reason'])
                            <div class="mt-1" style="font-size: 12px;"><span class="text-muted">Reason:</span> {{ $log['reason'] }}</div>
                            @endif
                            @if($log['notes'])
                            <div class="mt-1" style="font-size: 12px;"><span class="text-muted">Notes:</span> {{ $log['notes'] }}</div>
                            @endif
                            @if(count($log['quantities']))
                            <div class="table-responsive mt-2">
                                <table class="table table-sm mb-0" style="font-size: 12px;">
                                    <thead>
                                        <tr>
                                            <th></th>
                                            <th>Item</th>
                                            <th>Unit</th>
                                            <th class="text-end">Original</th>
                                            <th class="text-end">Actual</th>
                                            <th class="text-end">%</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach($log['quantities'] as $qty)
                                        <tr>
                                            <td><span class="badge bg-primary">{{ $sourceLabels[$qty['source']] ?? $qty['source'] }}</span></td>
                                            <td>{{ $qty['item_name'] }}</td>
                                            <td>{{ $qty['unit_name'] ?? '—' }}</td>
                                            <td class="text-end">{{ $qty['planned'] + 0 }}</td>
                                            <td class="text-end">
                                                {{ $qty['actual'] + 0 }}
                                                @if($qty['reconciled'])
                                                <div class="aqt-batch-math">
                                                    used {{ $qty['reconciled']['used'] + 0 }}@if($qty['reconciled']['remaining'] > 0),
                                                    {{ $qty['reconciled']['remaining'] + 0 }}
                                                    {{ $qty['reconciled']['action'] === 'waste' ? 'wasted' : 'back to stock' }}
                                                    @endif
                                                </div>
                                                @endif
                                            </td>
                                            <td class="text-end">{{ $qty['percentage'] !== null ? ($qty['percentage'] + 0) . '%' : '—' }}</td>
                                        </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                            @endif
                        </div>
                        @endforeach

                        @if(!empty($eventHistory['other_activities']))
                        <div class="border rounded p-3">
                            <div class="fw-bold mb-1" style="font-size: 13px;">
                                <i class="bi bi-exclamation-triangle me-1 text-primary"></i> Emergency Events
                            </div>
                            <div class="text-muted mb-2" style="font-size: 11px;">
                                Recorded while paused, before pause logging was available.
                            </div>
                            <div class="d-flex flex-column gap-1" style="font-size: 12px;">
                                @foreach($eventHistory['other_activities'] as $activity)
                                <div>
                                    <span class="badge bg-primary me-1">{{ $activity['type_name'] }}</span>
                                    <span class="text-muted">
                                        {{ $activity['at'] }}{{ $activity['by'] ? ' · ' . $activity['by'] : '' }}{{ $activity['expected_duration'] ? ' · expected ' . $activity['expected_duration'] . ' min' : '' }}{{ $activity['ended_at'] ? ' · ended ' . $activity['ended_at'] : '' }}{{ $activity['actual_duration'] !== null ? ' · actual ' . $activity['actual_duration'] . ' min' : '' }}
                                    </span>
                                    @if($activity['reason'])
                                    <div class="ms-1" style="font-size: 11px;">
                                        <span class="text-muted">Reason:</span> {{ $activity['reason'] }}
                                    </div>
                                    @endif
                                    @if(!empty($activity['items']))
                                    <div class="ms-1" style="font-size: 11px;">
                                        <span class="text-muted">Items used:</span>
                                        @foreach($activity['items'] as $usedItem)
                                        {{ $usedItem['item_name'] }} {{ $usedItem['quantity'] + 0 }}{{ $usedItem['unit_name'] ? ' ' . $usedItem['unit_name'] : '' }}@if(!$loop->last), @endif
                                        @endforeach
                                    </div>
                                    @endif
                                    @if($activity['end_note'])
                                    <div class="ms-1" style="font-size: 11px;">
                                        <i class="bi bi-chat-left-text me-1 text-muted"></i>{{ $activity['end_note'] }}
                                    </div>
                                    @endif
                                </div>
                                @endforeach
                            </div>
                        </div>
                        @endif
                    </div>
                    @endif
                    @endif
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-light-secondary" data-bs-dismiss="modal">Close</button>
                </div>
            </div>
        </div>
    </div>

    <div id="pbToastHost" class="position-fixed bottom-0 end-0 p-3" style="z-index: 1080;"></div>

    @script
    <script>
    // End of a line run (_run-end.blade.php): the figures, live from what is
    // typed. The same sums as LineRunService::settle(), which decides on End.
    Alpine.data('runEndForm', (slack, weighedMaxOff, tolerance) => ({
        num(value) {
            const text = String(value ?? '').replace(/,/g, '').trim();
            return text === '' || !Number.isFinite(Number(text)) ? null : Number(text);
        },
        fmt(value, decimals = 4) {
            return Number(value ?? 0).toLocaleString('en-US', { maximumFractionDigits: decimals });
        },
        get figures() {
            const form = this.$wire.runEnd ?? {};
            const keys = Object.keys(form.stages ?? {});
            const out  = { made: null, good: 0, flagged: false, blocked: false, stages: {}, inputs: {} };
            // PHP's round(…, 4): on the digits, not on the float they landed on.
            const round4 = value => Math.round(Number((value * 1e4).toPrecision(14))) / 1e4;

            // Each station used what the next one took, from the last back;
            // what went through it is that and its waste.
            let took = 0;
            [...keys].reverse().forEach((key, i) => {
                const stage   = form.stages[key];
                const counted = this.num(stage.good);
                const waste   = this.num(stage.rejects) ?? 0;
                const left    = stage.has_leftover ? this.num(stage.leftover) ?? 0 : 0;

                if (i === 0) {
                    out.made = counted;
                    out.good = counted ?? 0;
                }

                const needs   = i === 0 ? counted ?? 0 : took * stage.count_per_batch;
                const used    = counted ?? needs;
                const through = used + left + waste;
                const room    = stage.weighed ? Math.max(slack, needs * weighedMaxOff / 100) : slack;

                took = through / stage.count_per_batch;
                out.stages[key] = {
                    batches: took,
                    needs, used, waste, through,
                    typed: counted !== null,
                    off: out.made !== null && counted !== null && Math.abs(counted - needs) > room,
                };
            });

            // Put in − left over = used. Not measured: what the recipe needs is
            // what was used, so that plus what is left was put in.
            Object.entries(form.inputs ?? {}).forEach(([key, input]) => {
                const needs = out.made === null ? null
                    : round4((out.stages[input.stage_key]?.batches ?? 0) * input.per_batch);
                const putIn = this.num(input.fed);
                const left  = this.num(input.left) ?? 0;
                const used  = putIn !== null ? putIn - left : needs;
                const off   = needs > 0 && used !== null ? (used - needs) / needs * 100 : null;
                const over  = tolerance !== null && off !== null && Math.abs(off) > tolerance;

                out.flagged = out.flagged || over;
                out.inputs[key] = {
                    needs, left, used, off, over,
                    measured: putIn !== null,
                    putIn: putIn ?? (needs ?? 0) + left,
                    waste: input.left_action === 'waste',
                };
            });

            // End would refuse these.
            out.blocked = Object.values(out.stages).some(stage => stage.off)
                || Object.values(out.inputs).some(input => input.used < 0);
            out.wasted = Object.values(out.stages).some(stage => stage.waste > 0);

            return out;
        },
        // Safe to ask for while the window closes and its form is emptied.
        stage(key) { return this.figures.stages[key] ?? {}; },
        input(key) { return this.figures.inputs[key] ?? { used: null }; },
        // Under a weighed station's Used: how far it is off the recipe.
        offRecipe(key) {
            const { typed, off, needs, used } = this.stage(key);
            if (!typed || off || !needs || this.figures.made === null) return '';
            const percent = this.fmt(Math.abs(used - needs) / needs * 100, 1);
            return percent === '0' ? 'as the recipe says' : `recipe says ${this.fmt(needs)} · ${percent} % ${used > needs ? 'more' : 'less'}`;
        },
        compared(key) {
            const { needs, used, off } = this.input(key);
            if (needs === null || needs === undefined) return '';
            if (used < 0) return 'more left over than was put in';
            const expected = 'expected ' + this.fmt(needs);
            if (off === null) return expected;
            const percent = this.fmt(Math.abs(off), 1);
            return percent === '0' ? 'as expected' : `${expected} · ${percent} % ${off > 0 ? 'more' : 'less'}`;
        },
    }));

    (() => {
        const eventDetailsModal = new bootstrap.Modal(document.getElementById('eventDetailsModal'));
        $wire.on('openEventModal', () => eventDetailsModal.show());
        $wire.on('closeEventDetailsModal', () => eventDetailsModal.hide());

        // Status action modal (start / pause / resume / terminate) — only in
        // the DOM for users with the event-create permission.
        const eventActionModalEl = document.getElementById('eventActionModal');
        const eventActionModal = eventActionModalEl
            ? bootstrap.Modal.getOrCreateInstance(eventActionModalEl)
            : null;
        $wire.on('openEventActionModal', () => eventActionModal?.show());
        $wire.on('closeEventActionModal', () => eventActionModal?.hide());

        const eventHistoryModal = bootstrap.Modal.getOrCreateInstance(document.getElementById('eventHistoryModal'));
        $wire.on('openEventHistoryModal', () => eventHistoryModal.show());

        const eventCreateModalEl = document.getElementById('eventCreateModal');
        const eventCreateModalTitleText = document.getElementById('eventCreateModalTitleText');
        const eventCreateModal = eventCreateModalEl
            ? bootstrap.Modal.getOrCreateInstance(eventCreateModalEl)
            : null;

        document.addEventListener('click', (e) => {
            if (e.target.closest('#addEventBtn')) {
                Livewire.dispatchTo('events.event-create', 'openForCreate');
                if (eventCreateModalTitleText) eventCreateModalTitleText.textContent = 'Add Event';
                eventCreateModal?.show();
                return;
            }

            const editBtn = e.target.closest('#editEventBtn');
            if (editBtn) {
                const eventId = parseInt(editBtn.dataset.eventId);
                if (!eventId) return;
                Livewire.dispatchTo('events.event-create', 'openForEdit', { eventId });
                if (eventCreateModalTitleText) eventCreateModalTitleText.textContent = 'Edit Event';
                eventDetailsModal.hide();
                eventCreateModal?.show();
            }
        });

        const pxPerSlot = (el) => {
            const v = parseFloat(getComputedStyle(el).getPropertyValue('--pbc-slot-w'));
            return isFinite(v) && v > 0 ? v : 46;
        };

        const showToast = (message, variant = 'danger', delay = 4000) => {
            const host = document.getElementById('pbToastHost');
            const toastEl = document.createElement('div');
            toastEl.className = `toast align-items-center text-bg-${variant} border-0`;
            toastEl.setAttribute('role', 'alert');
            toastEl.innerHTML = `
                <div class="d-flex">
                    <div class="toast-body"></div>
                    <button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast"></button>
                </div>`;
            // As text: messages carry names people typed (recipes, lanes).
            toastEl.querySelector('.toast-body').textContent = message;
            host.appendChild(toastEl);
            const toast = new bootstrap.Toast(toastEl, { delay });
            toast.show();
            toastEl.addEventListener('hidden.bs.toast', () => toastEl.remove());
        };

        $wire.on('dropRejected', ({ message }) => showToast(message, 'danger', 7000));
        $wire.on('carryOverPlanCreated', ({ message }) => showToast(message, 'success', 6000));
        $wire.on('runNotice', ({ message }) => showToast(message, 'success', 9000));

        const initCalendarDrag = () => {
            document.querySelectorAll('.pbc-card[draggable="true"]').forEach(card => {
                if (card.dataset.dragInit) return;
                card.dataset.dragInit = '1';

                card.addEventListener('dragstart', (e) => {
                    e.dataTransfer.setData('text/plain', card.dataset.eventId);
                    e.dataTransfer.effectAllowed = 'move';
                });
            });

            document.querySelectorAll('.pbc-drop').forEach(drop => {
                if (drop.dataset.dropInit) return;
                drop.dataset.dropInit = '1';

                drop.addEventListener('dragover', (e) => e.preventDefault());

                drop.addEventListener('drop', (e) => {
                    e.preventDefault();
                    const eventId = parseInt(e.dataTransfer.getData('text/plain'));
                    if (!eventId) return;

                    const productionLineId = drop.dataset.productionLineId
                        ? parseInt(drop.dataset.productionLineId) : null;
                    const placeableType = drop.dataset.placeableType || null;
                    const placeableId   = drop.dataset.placeableId
                        ? parseInt(drop.dataset.placeableId) : null;

                    if (drop.hasAttribute('data-tray')) {
                        $wire.call('unplaceEvent', eventId);
                        return;
                    }

                    if (!placeableType || !placeableId || !productionLineId) {
                        return;
                    }

                    const rect = drop.getBoundingClientRect();
                    const offsetX = e.clientX - rect.left + drop.scrollLeft;
                    const slotW = pxPerSlot(drop);
                    let slot = Math.round(offsetX / slotW);
                    slot = Math.max(0, Math.min(95, slot));

                    $wire.call('dropEvent', eventId, productionLineId, placeableType, placeableId, slot);
                });
            });
        };

        // ─── Live maths in the status-action modals ──────────────────────
        // The quantity inputs bind deferred (plain wire:model): nothing is
        // sent while the operator types, so a response already in flight can
        // never write a stale value back over the character just typed — the
        // "last digit appears then disappears" bug. The derived columns are
        // recomputed here instead, mirroring PlanBoard::percentageOf() and
        // ::recalcRemaining(); the server recomputes both from the submitted
        // figures, so these are display only.
        //
        // Delegated on document so they keep working across Livewire morphs.

        // PHP's round(), which differs from JS twice over: it takes halves
        // away from zero rather than up, and it rounds the decimal the digits
        // spell rather than the binary double they land on (1.005 → 1.01, not
        // 1.00). Shifting through exponent notation re-parses the decimal, so
        // both agree and a figure cannot change when the server recomputes it.
        const roundTo = (value, decimals) => {
            const magnitude = Math.abs(value);
            const factor    = Math.pow(10, decimals);
            const shifted   = Number(`${magnitude}e${decimals}`);
            const rounded   = isFinite(shifted) ? Number(`${Math.round(shifted)}e-${decimals}`) : NaN;

            return Math.sign(value) * (isFinite(rounded) ? rounded : Math.round(magnitude * factor) / factor);
        };

        document.addEventListener('input', (e) => {
            const input = e.target.closest('[data-qty-input]');
            if (!input) return;

            const output = input.closest('tr')?.querySelector('[data-qty-percent]');
            if (!output) return;

            const planned = parseFloat(input.dataset.planned);
            const actual  = parseFloat(input.value);

            output.value = (input.value === '' || isNaN(actual) || !(planned > 0))
                ? ''
                : String(roundTo((actual - planned) / planned * 100, 2));
        });

        // Start modal: rows using more than their warehouse holds turn red.
        // Rows of the same warehouse, item and unit count together — the sum
        // is what the start is checked on.
        document.addEventListener('input', (e) => {
            const row = e.target.closest('[data-qty-input]')?.closest('tr[data-stock-key]');
            if (!row) return;

            const rows = [...row.closest('table').querySelectorAll('tr[data-stock-key]')]
                .filter((r) => r.dataset.stockKey === row.dataset.stockKey);
            const used = rows.reduce((sum, r) => sum + (parseFloat(r.querySelector('[data-qty-input]')?.value) || 0), 0);
            const short = Math.max(0, roundTo(used - (parseFloat(row.dataset.stockAvailable) || 0), 4));

            rows.forEach((r) => {
                r.classList.toggle('aqt-row--short', short > 0);

                const label = r.querySelector('[data-stock-short]');
                if (label) label.textContent = short > 0 ? short.toLocaleString('en-US', { maximumFractionDigits: 4 }) : '';
            });
        });

        document.addEventListener('input', (e) => {
            const input = e.target.closest('[data-recon-input]');
            if (!input) return;

            const row       = input.closest('tr');
            const output    = row?.querySelector('[data-recon-remaining]');
            const selectEl  = row?.querySelector('[data-recon-action]');
            if (!output) return;

            const start = parseFloat(input.dataset.start) || 0;
            const used  = parseFloat(input.value);
            const remaining = Math.max(0, roundTo(start - (isNaN(used) ? 0 : used), 4));

            output.value = String(remaining);
            output.classList.toggle('aqt-remaining', remaining > 0);

            if (!selectEl) return;

            selectEl.disabled = remaining <= 0;

            const placeholder = selectEl.querySelector('option[value=""]');
            if (placeholder) placeholder.textContent = remaining > 0 ? 'Select…' : '—';

            // A row that balances needs no disposition — clear it the way the
            // server does, notifying wire:model with a native change event.
            if (remaining <= 0 && selectEl.value !== '') {
                selectEl.value = '';
                selectEl.dispatchEvent(new Event('change', { bubbles: true }));
            }
        });

        const initAll = () => {
            initCalendarDrag();
        };

        initAll();

        Livewire.hook('morph.added', ({ el }) => {
            if (el.nodeType === 1) initAll();
        });
    })();
    </script>
    @endscript
</div>

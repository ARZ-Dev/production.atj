{{-- A preparation (a mix) in the add-event popup, the line-run panel's twin:
     every preparation of the plan's factory that takes it — how much it makes
     an hour and how long the batches take there — and the ingredients. $prep
     comes from EventCreate::preparationInfo().

     Folds like the line-run panel, wire:ignore.self included (see there). --}}
@php
    $prepMinutes = fn ($m) => $m === null ? null : ($m < 0.5 ? 'under 1m' : $ecMinutes((int) round($m)));
    $lead        = $prep['lead'];
    $unit        = $prep['output_unit'];
@endphp
<details class="ec-run" wire:key="ec-prep-{{ $rowKey }}" wire:ignore.self>
    <summary class="ec-run-head">
        <i class="bi bi-chevron-right ec-run-caret"></i>
        <i class="bi bi-egg-fried"></i>
        <span>Preparation</span>
        <span class="ec-run-sub">
            {{ $ecQty($prep['output_quantity'], 4) }} {{ $unit }}
            @if($lead)
                · {{ $prep['placed'] ? 'on' : 'fastest on' }} {{ $lead['name'] }} — {{ $prepMinutes($lead['minutes']) ?? 'no capacity yet' }}
            @elseif(count($prep['lanes']))
                · no preparation has a capacity for it yet
            @else
                · no preparation takes this event type
            @endif
        </span>
        <span class="ec-run-chips">
            @if(count($prep['lanes']) > 1)
            <span class="ec-run-chip">{{ count($prep['lanes']) }} preparations</span>
            @endif
            @if($prep['short'])
            <span class="ec-run-chip is-short" title="Not enough in stock now">
                <i class="bi bi-exclamation-circle"></i> {{ $prep['short'] }} short
            </span>
            @endif
        </span>
    </summary>

    <div class="ec-run-body">
        @if($prep['lanes'])
        <div class="ec-run-lines">
            @foreach($prep['lanes'] as $lane)
            <details class="ec-run-line {{ $lane['fastest'] ? 'is-fastest' : '' }}" wire:key="ec-prep-{{ $rowKey }}-lane-{{ $lane['id'] }}" wire:ignore.self>
                <summary class="ec-run-line-head">
                    <i class="bi bi-chevron-right ec-run-caret"></i>
                    <span class="ec-run-line-name">
                        {{ $lane['name'] }}
                        @if($lane['placed'])<span class="ec-run-badge ec-run-badge--placed">placed</span>@endif
                        @if($lane['fastest'])<span class="ec-run-badge ec-run-badge--fastest">fastest</span>@endif
                    </span>
                    <span class="ec-run-line-slowest">{{ $lane['feeds'] ? 'feeds ' . $lane['feeds'] : 'on no production line' }}</span>
                    <span class="ec-run-line-rate">{{ $lane['per_hour'] ? $ecQty($lane['per_hour']) . ' ' . $unit . '/h' : '—' }}</span>
                    <span class="ec-run-line-time">{{ $prepMinutes($lane['minutes']) ?? '—' }}</span>
                </summary>

                <div class="ec-run-line-body">
                    <div class="ec-run-stations">
                        <div class="ec-run-station">
                            <div class="ec-run-station-name">One batch</div>
                            <div class="ec-run-station-rate">{{ $ecQty($prep['per_batch'], 4) }} {{ $unit }} · {{ $prepMinutes($lane['batch_minutes']) ?? 'no time' }}</div>
                        </div>
                        @if(abs($prep['batches'] - 1) > 1e-9)
                        <div class="ec-run-station">
                            <div class="ec-run-station-name">{{ $ecQty($prep['batches'], 4) }} batches</div>
                            <div class="ec-run-station-rate">{{ $ecQty($prep['output_quantity'], 4) }} {{ $unit }} · {{ $prepMinutes($lane['minutes']) ?? 'no time' }}</div>
                        </div>
                        @endif
                        <div class="ec-run-station {{ $lane['from'] ? '' : 'is-missing' }}">
                            <div class="ec-run-station-name">Takes from</div>
                            <div class="ec-run-station-rate">{{ $lane['from'] ?: 'no warehouse set' }}</div>
                        </div>
                        <div class="ec-run-station {{ $lane['into'] ? '' : 'is-missing' }}">
                            <div class="ec-run-station-name">Goes into</div>
                            <div class="ec-run-station-rate">{{ $lane['into'] ?? 'no warehouse set' }}</div>
                        </div>
                    </div>

                    @if($lane['minutes'] === null)
                    <div class="ec-run-warn">
                        <i class="bi bi-exclamation-triangle"></i>
                        @if($prep['per_batch'])
                        {{ $lane['name'] }} has no capacity for {{ $prep['item_name'] }} yet, so the duration can't be worked out. Set it on the preparation's Capacity page.
                        @else
                        The recipe has no quantity per batch, so the duration can't be worked out.
                        @endif
                    </div>
                    @endif
                </div>
            </details>
            @endforeach
        </div>
        @unless($prep['placed'])
        <div class="ec-run-note">
            <i class="bi bi-info-circle"></i>
            Estimates — the duration is worked out again for the preparation the event is placed on.
        </div>
        @endunless
        @else
        <div class="ec-run-warn">
            <i class="bi bi-info-circle"></i>
            No preparation of this plan's factory takes this event type. Allow it on a preparation first.
        </div>
        @endif

        @if($prep['materials'])
        @include('livewire.events.partials._panel-materials', [
            'materials' => $prep['materials'],
            'perBatch'  => true,
            'showStock' => !$prep['started'],
        ])
        <div class="ec-run-note">
            <i class="bi bi-info-circle"></i>
            @if($prep['started'])
            This event has started, so its ingredients were already taken — these are the recipe's quantities. What was really used is in the event's history.
            @else
            Every ingredient has to be in stock at Start, which holds it for this event. What the mix makes goes into stock at End.
            @endif
        </div>
        @endif
    </div>
</details>

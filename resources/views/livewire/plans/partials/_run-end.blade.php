{{-- End of a line run, in the order it's worked out: what the line made, what
     each station used and wasted, what that took of each material (put in −
     left over = used), and what it does to the stock. The figures follow the
     typing in the browser (Alpine "runEndForm" in plan-board.blade.php);
     LineRunService::settle() works them out again on End. Rework, stage
     leftovers and the tolerance are hidden while LineRunService::LOSS_FIELDS
     is off. --}}
@php
    $losses     = \App\Services\LineRunService::LOSS_FIELDS;
    $stageRows  = $runEnd['stages'] ?? [];
    $lastKey    = array_key_last($stageRows);
    $last       = $stageRows[$lastKey] ?? null;
    $stageKeys  = array_keys($stageRows);
    $unit       = $eventAction['unit'];
    $lastCount  = collect($eventAction['counts'])->last();
    $endErrors  = $errors->has('runEnd') ? ($runEndCheck['errors'] ?? []) : [];
@endphp

<div x-data="runEndForm(@js(\App\Services\LineRunService::COUNT_SLACK), @js(\App\Services\LineRunService::WEIGHED_MAX_OFF), @js($losses ? $eventAction['tolerance'] : null))">

@if($endErrors)
<div class="alert alert-danger py-2 px-3" style="font-size: 13px;">
    <div class="fw-semibold"><i class="bi bi-x-circle me-1"></i>The run can't end yet:</div>
    <ul class="mb-0 ps-3">
        @foreach($endErrors as $error)<li>{{ $error }}</li>@endforeach
    </ul>
</div>
@endif

{{-- 1. Made --}}
<section class="re-step">
    <div class="re-step-title"><span class="re-step-no">1</span> What did the line make?</div>
    <div class="re-made">
        <div class="input-group">
            <input type="text" inputmode="decimal" id="re-made" aria-label="Made ({{ $unit }})"
                class="form-control @error("runEnd.stages.{$lastKey}.good") is-invalid @enderror"
                wire:model="runEnd.stages.{{ $lastKey }}.good" placeholder="How many?">
            <span class="input-group-text">× {{ $unit }}</span>
        </div>
        <div class="re-made-of">
            of <strong x-text="fmt({{ (float) $eventAction['planned'] }})"></strong> planned
            <span x-show="figures.made !== null" x-text="'(' + fmt(figures.made / {{ (float) $eventAction['planned'] ?: 1 }} * 100, 1) + ' %)'" style="display: none;"></span>
        </div>
    </div>
    @error("runEnd.stages.{$lastKey}.good")<div class="text-danger re-hint">{{ $message }}</div>@enderror
    @if($eventAction['biscuits'] ?? null)
    <div class="mb-1" x-show="figures.made > 0" style="display: none;">
        = @if($eventAction['packets'] != 1)<span x-text="fmt(figures.made * {{ (float) $eventAction['packets'] }})"></span> packets = @endif
        <strong x-text="fmt(figures.made * {{ (float) $eventAction['biscuits'] }}, 0)"></strong> biscuits
    </div>
    @endif
    <div class="re-hint">
        Good ones only, counted after {{ $last['name'] ?? 'the last station' }}@if($eventAction['fg_name']). They go into stock in {{ $eventAction['fg_name'] }}@endif.
        @if($lastCount)Filled in from the last count, at {{ $lastCount['at'] }}.@endif
    </div>
</section>

{{-- 2. Stations --}}
<section class="re-step">
    <div class="re-step-title"><span class="re-step-no">2</span> What did each station use and waste?</div>
    <div class="re-hint mb-2">
        <strong>Used</strong> is what went on to the next station, <strong>waste</strong> is what was thrown away there.
        Used is worked out from what the line made; only change what you counted or weighed.
    </div>
    <div class="table-responsive">
    <table class="table table-sm align-top mb-0 re-table">
        <thead>
            <tr>
                <th>Station</th>
                <th class="re-col-in">Used</th>
                <th class="re-op" aria-hidden="true">+</th>
                <th class="re-col-left">Waste</th>
                <th class="re-op" aria-hidden="true">=</th>
                <th class="re-col-used">Went through</th>
            </tr>
        </thead>
        <tbody>
            @foreach($stageRows as $key => $stage)
            @php $next = $stageRows[$stageKeys[$loop->index + 1] ?? '']['name'] ?? null; @endphp
            <tr wire:key="re-stage-{{ $key }}" @class(['re-has-extra' => $losses])>
                <td>
                    <div class="fw-semibold">{{ $stage['name'] }}</div>
                    <div class="re-hint">{{ $stage['count_unit'] }} · {{ $next ? "on to {$next}" : 'into stock' }}</div>
                </td>
                <td>
                    @if($next)
                    <input type="text" inputmode="decimal" aria-label="{{ $stage['name'] }}: used ({{ $stage['count_unit'] }})"
                        class="form-control form-control-sm re-auto @error("runEnd.stages.{$key}.good") is-invalid @enderror"
                        x-bind:class="stage('{{ $key }}').off && 'border-danger'"
                        wire:model="runEnd.stages.{{ $key }}.good"
                        x-bind:placeholder="figures.made === null ? '' : fmt(stage('{{ $key }}').needs)">
                    @error("runEnd.stages.{$key}.good")<div class="text-danger re-hint">{{ $message }}</div>@enderror
                    @if($stage['weighed'])
                    <div class="re-hint" x-text="offRecipe('{{ $key }}')"></div>
                    @endif
                    <div class="re-hint text-danger" x-show="stage('{{ $key }}').off" style="display: none;">
                        @if($stage['weighed'])
                        Too far from the <span x-text="fmt(stage('{{ $key }}').needs)"></span> {{ $next }} needed. Check it, or leave it blank.
                        @else
                        {{ $next }} took <span x-text="fmt(stage('{{ $key }}').needs)"></span>.
                        <span x-text="stage('{{ $key }}').used > stage('{{ $key }}').needs ? 'Put the rest under Waste, or leave this blank.' : 'Correct it, or leave it blank.'"></span>
                        @endif
                    </div>
                    @else
                    <div class="re-used" x-text="figures.made === null ? '—' : fmt(figures.made)">—</div>
                    <div class="re-hint">what the line made</div>
                    @endif
                </td>
                <td class="re-op" aria-hidden="true">+</td>
                <td>
                    <input type="text" inputmode="decimal" aria-label="{{ $stage['name'] }}: waste ({{ $stage['count_unit'] }})"
                        class="form-control form-control-sm @error("runEnd.stages.{$key}.rejects") is-invalid @enderror"
                        wire:model="runEnd.stages.{{ $key }}.rejects" placeholder="0">
                    @error("runEnd.stages.{$key}.rejects")<div class="text-danger re-hint">{{ $message }}</div>@enderror
                </td>
                <td class="re-op" aria-hidden="true">=</td>
                <td>
                    <div class="re-used" x-text="figures.made === null ? '—' : fmt(stage('{{ $key }}').through)">—</div>
                </td>
            </tr>
            @if($losses)
            <tr class="re-extra" wire:key="re-stage-extra-{{ $key }}">
                <td colspan="6">
                    <div class="row g-2">
                        @include('livewire.plans.partials._run-end-losses', ['key' => $key, 'stage' => $stage])
                    </div>
                </td>
            </tr>
            @endif
            @endforeach
        </tbody>
    </table>
    </div>
</section>

{{-- 3. Materials --}}
<section class="re-step">
    <div class="re-step-title"><span class="re-step-no">3</span> What materials did it take?</div>
    <div class="re-hint mb-2">
        Worked out from the recipe for what went through each station, waste included. Only change what you weighed or measured.
    </div>
    <div class="table-responsive">
    <table class="table table-sm align-top mb-0 re-table">
        <thead>
            <tr>
                <th>Material</th>
                <th class="re-col-in">Put in</th>
                <th class="re-op" aria-hidden="true">−</th>
                <th class="re-col-left">Left over</th>
                <th class="re-op" aria-hidden="true">=</th>
                <th class="re-col-used">Used</th>
            </tr>
        </thead>
        <tbody>
            @foreach($runEnd['inputs'] ?? [] as $key => $input)
            @php $store = $input['warehouse_name'] ?: 'its warehouse'; @endphp
            <tr wire:key="re-input-{{ $key }}">
                <td>
                    <div class="fw-semibold">{{ $input['item_name'] }}</div>
                    <div class="re-hint">{{ $input['unit_name'] }} · used at {{ $input['stage_name'] }}</div>
                </td>
                <td>
                    <input type="text" inputmode="decimal" aria-label="{{ $input['item_name'] }}: put in"
                        class="form-control form-control-sm re-auto @error("runEnd.inputs.{$key}.fed") is-invalid @enderror"
                        wire:model="runEnd.inputs.{{ $key }}.fed"
                        x-bind:placeholder="figures.made === null ? '' : fmt(input('{{ $key }}').putIn)">
                    @error("runEnd.inputs.{$key}.fed")<div class="text-danger re-hint">{{ $message }}</div>@enderror
                    <div class="re-hint" x-text="input('{{ $key }}').measured ? @js($input['from_mixes'] ? 'from the mixes, or as you typed' : 'as you typed') : 'worked out'"></div>
                </td>
                <td class="re-op" aria-hidden="true">−</td>
                <td>
                    <input type="text" inputmode="decimal" aria-label="{{ $input['item_name'] }}: left over"
                        class="form-control form-control-sm @error("runEnd.inputs.{$key}.left") is-invalid @enderror"
                        wire:model="runEnd.inputs.{{ $key }}.left" placeholder="0">
                    @error("runEnd.inputs.{$key}.left")<div class="text-danger re-hint">{{ $message }}</div>@enderror
                    <select class="form-select form-select-sm mt-1" aria-label="{{ $input['item_name'] }}: what happens to what is left over"
                        wire:model="runEnd.inputs.{{ $key }}.left_action"
                        x-show="input('{{ $key }}').left > 0" style="display: none;">
                        <option value="keep">Keep in {{ $store }}</option>
                        <option value="waste">Throw away</option>
                    </select>
                </td>
                <td class="re-op" aria-hidden="true">=</td>
                <td>
                    <div class="re-used" x-bind:class="input('{{ $key }}').used < 0 && 'text-danger'" x-text="input('{{ $key }}').used === null ? '—' : fmt(input('{{ $key }}').used)">—</div>
                    <div class="re-hint" x-bind:class="input('{{ $key }}').over && 'text-warning fw-semibold'" x-text="compared('{{ $key }}')"></div>
                </td>
            </tr>
            @endforeach
        </tbody>
    </table>
    </div>
</section>

{{-- 4. When --}}
<section class="re-step">
    <div class="re-step-title"><span class="re-step-no">4</span> When did it end?</div>
    <div class="row g-3">
        <div class="col-md-5">
            <label class="form-label" for="re-ended">End Time <span class="text-danger">*</span></label>
            <input type="datetime-local" id="re-ended" class="form-control @error('actionTime') is-invalid @enderror" wire:model="actionTime">
            @error('actionTime')<div class="invalid-feedback">{{ $message }}</div>@enderror
        </div>
        <div class="col-md-7">
            <label class="form-label" for="re-notes">Notes</label>
            <textarea id="re-notes" class="form-control" rows="1" wire:model="actionNotes" placeholder="Optional"></textarea>
        </div>
    </div>
</section>

{{-- What End does --}}
<div class="re-result" aria-live="polite">
    <div class="fw-semibold mb-1">When you press End Run</div>
    <div class="text-muted" x-show="figures.made === null">Enter what the line made, and the stock changes show here.</div>
    <div class="text-danger" x-show="figures.blocked" style="display: none;">Correct the figure in red first.</div>
    <div x-show="figures.made !== null && !figures.blocked" style="display: none;">
        @if($eventAction['fg_name'])
        <div><i class="bi bi-plus-circle-fill text-success me-1"></i><strong x-text="fmt(figures.good)"></strong> × {{ $unit }} added to {{ $eventAction['fg_name'] }}</div>
        @else
        <div class="text-danger"><i class="bi bi-exclamation-circle me-1"></i>The line has no finished goods warehouse, so what was made isn't added to any stock.</div>
        @endif
        @foreach($runEnd['inputs'] ?? [] as $key => $input)
        @php $f = "input('{$key}')"; @endphp
        @if($input['warehouse_name'])
        <div wire:key="re-out-{{ $key }}" x-show="{{ $f }}.used > 0">
            <i class="bi bi-dash-circle-fill text-danger me-1"></i><strong x-text="fmt({{ $f }}.used)"></strong> {{ $input['unit_name'] }} {{ $input['item_name'] }} taken from {{ $input['warehouse_name'] }}
        </div>
        <div wire:key="re-waste-{{ $key }}" x-show="{{ $f }}.left > 0 && {{ $f }}.waste" style="display: none;">
            <i class="bi bi-trash-fill text-danger me-1"></i><strong x-text="fmt({{ $f }}.left)"></strong> {{ $input['unit_name'] }} {{ $input['item_name'] }} taken from {{ $input['warehouse_name'] }} as waste
        </div>
        @else
        <div wire:key="re-out-{{ $key }}" class="text-danger"><i class="bi bi-exclamation-circle me-1"></i>The line has no warehouse for {{ $input['item_name'] }}, so it isn't taken from any stock.</div>
        @endif
        @endforeach
        <div x-show="figures.wasted" style="display: none;">
            <i class="bi bi-trash text-muted me-1"></i>Waste noted on the run:
            @foreach($stageRows as $key => $stage)
            <span wire:key="re-wasted-{{ $key }}" class="re-wasted" x-show="stage('{{ $key }}').waste > 0"><strong x-text="fmt(stage('{{ $key }}').waste)"></strong> {{ $stage['weighed'] ? '' : '× ' }}{{ $stage['count_unit'] }} at {{ $stage['name'] }}</span>
            @endforeach
            <span class="text-muted">— already counted in the materials above.</span>
        </div>
        <div class="text-warning" x-show="figures.flagged" style="display: none;"><i class="bi bi-flag me-1"></i>A material is off the recipe by more than the tolerance, so the run is marked for review.</div>
    </div>
</div>

</div>

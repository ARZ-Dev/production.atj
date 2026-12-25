{{-- End of a line run, in the order it's worked out: what the line made, what
     it used (put in − left over = used), and what that does to the stock. The
     figures follow the typing in the browser (Alpine "runEndForm" in
     plan-board.blade.php); LineRunService::settle() works them out again on End.
     Rejects, stage leftovers and the tolerance are hidden while
     LineRunService::LOSS_FIELDS is off. --}}
@php
    $losses     = \App\Services\LineRunService::LOSS_FIELDS;
    $stageRows  = $runEnd['stages'] ?? [];
    $lastKey    = array_key_last($stageRows);
    $last       = $stageRows[$lastKey] ?? null;
    $others     = array_diff_key($stageRows, [$lastKey => null]);
    $unit       = $eventAction['unit'];
    $lastCount  = collect($eventAction['counts'])->last();
    $endErrors  = $errors->has('runEnd') ? ($runEndCheck['errors'] ?? []) : [];
    $openOthers = $losses || $endErrors || collect($others)->keys()->contains(fn($key) => $errors->has("runEnd.stages.{$key}.made"));
@endphp

<div x-data="runEndForm(@js(\App\Services\LineRunService::COUNT_SLACK), @js($losses ? $eventAction['tolerance'] : null))">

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
                class="form-control @error("runEnd.stages.{$lastKey}.made") is-invalid @enderror"
                wire:model="runEnd.stages.{{ $lastKey }}.made" placeholder="How many?">
            <span class="input-group-text">× {{ $unit }}</span>
        </div>
        <div class="re-made-of">
            of <strong x-text="fmt({{ (float) $eventAction['planned'] }})"></strong> planned
            <span x-show="figures.made !== null" x-text="'(' + fmt(figures.made / {{ (float) $eventAction['planned'] ?: 1 }} * 100, 1) + ' %)'" style="display: none;"></span>
        </div>
    </div>
    @error("runEnd.stages.{$lastKey}.made")<div class="text-danger re-hint">{{ $message }}</div>@enderror
    <div class="re-hint">
        {{ $losses ? 'Counted at' : 'Good ones only, counted after' }} {{ $last['name'] ?? 'the last station' }}@if($eventAction['fg_name']). They go into stock in {{ $eventAction['fg_name'] }}@endif.
        @if($lastCount)Filled in from the last count, at {{ $lastCount['at'] }}.@endif
    </div>

    @if($losses && $last)
    <div class="row g-2 mt-1">
        @include('livewire.plans.partials._run-end-losses', ['key' => $lastKey, 'stage' => $last])
    </div>
    @endif

    @if($others)
    {{-- Keeps its fold across re-renders; the key replaces it, opened, when End refuses a counter. --}}
    <details class="re-more" wire:ignore.self wire:key="re-more-{{ $openOthers ? 'open' : 'fold' }}" @if($openOthers) open @endif>
        <summary>Other stations' counters <span class="text-muted fw-normal">(optional)</span></summary>
        <div class="re-hint mb-2">
            Only a cross-check, for stations with a counter you read. Left blank, a station is worked out from what was made.
        </div>
        @foreach($others as $key => $stage)
        <div class="re-counter" wire:key="re-stage-{{ $key }}">
            <label class="re-counter-name" for="re-stage-{{ $key }}">{{ $stage['name'] }}</label>
            <div class="input-group input-group-sm re-counter-input">
                <input type="text" inputmode="decimal" id="re-stage-{{ $key }}"
                    class="form-control @error("runEnd.stages.{$key}.made") is-invalid @enderror"
                    x-bind:class="stage('{{ $key }}').off && 'border-danger'"
                    wire:model="runEnd.stages.{{ $key }}.made"
                    x-bind:placeholder="figures.made === null ? '' : fmt(stage('{{ $key }}').needs)">
                <span class="input-group-text">{{ $stage['count_unit'] }}</span>
            </div>
            <div class="re-hint text-danger" x-show="stage('{{ $key }}').off" style="display: none;">
                Should be <span x-text="fmt(stage('{{ $key }}').needs)"></span> for what the next station made. Correct it, or leave it blank.
            </div>
            @error("runEnd.stages.{$key}.made")<div class="text-danger re-hint">{{ $message }}</div>@enderror
            @if($losses)
            <div class="row g-2 w-100">
                @include('livewire.plans.partials._run-end-losses', ['key' => $key, 'stage' => $stage])
            </div>
            @endif
        </div>
        @endforeach
    </details>
    @endif
</section>

{{-- 2. Used --}}
<section class="re-step">
    <div class="re-step-title"><span class="re-step-no">2</span> What did it use?</div>
    <div class="re-hint mb-2">
        Worked out from the recipe for you. Only change what you weighed or measured.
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
                    <div class="re-hint" x-text="input('{{ $key }}').measured ? @js($input['from_mixes'] ? 'from the mixes, or as you typed' : 'as you typed') : 'from the recipe'"></div>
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

{{-- 3. When --}}
<section class="re-step">
    <div class="re-step-title"><span class="re-step-no">3</span> When did it end?</div>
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
        <div class="text-warning" x-show="figures.flagged" style="display: none;"><i class="bi bi-flag me-1"></i>A material is off the recipe by more than the tolerance, so the run is marked for review.</div>
    </div>
</div>

</div>

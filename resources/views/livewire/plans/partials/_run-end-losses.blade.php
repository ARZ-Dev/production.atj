{{-- End of a line run: one station's rejects and leftovers, while
     LineRunService::LOSS_FIELDS is on. Expects: $key, $stage. --}}
<div class="col-md-2">
    <label class="form-label re-hint" for="re-rejects-{{ $key }}">Rejects</label>
    <input type="text" inputmode="decimal" id="re-rejects-{{ $key }}" class="form-control form-control-sm @error("runEnd.stages.{$key}.rejects") is-invalid @enderror"
        wire:model="runEnd.stages.{{ $key }}.rejects" placeholder="0">
    @error("runEnd.stages.{$key}.rejects")<div class="invalid-feedback">{{ $message }}</div>@enderror
</div>
<div class="col-md-4">
    <label class="form-label re-hint" for="re-reason-{{ $key }}">Reject reason</label>
    <input type="text" id="re-reason-{{ $key }}" class="form-control form-control-sm" wire:model="runEnd.stages.{{ $key }}.reject_reason" placeholder="e.g. broken, burnt">
</div>
<div class="col-md-3">
    <label class="form-label re-hint" for="re-action-{{ $key }}">Rejects go to</label>
    <select id="re-action-{{ $key }}" class="form-select form-select-sm" wire:model="runEnd.stages.{{ $key }}.reject_action">
        <option value="waste">Waste</option>
        @if($stage['can_rework'])
        <option value="rework">Rework → {{ $stage['rework_label'] }}</option>
        @endif
    </select>
</div>
@if($stage['has_leftover'])
<div class="col-md-3">
    <label class="form-label re-hint" for="re-left-{{ $key }}">Left over → stock</label>
    <input type="text" inputmode="decimal" id="re-left-{{ $key }}" class="form-control form-control-sm @error("runEnd.stages.{$key}.leftover") is-invalid @enderror"
        wire:model="runEnd.stages.{{ $key }}.leftover" placeholder="0">
    @error("runEnd.stages.{$key}.leftover")<div class="invalid-feedback">{{ $message }}</div>@enderror
</div>
@endif

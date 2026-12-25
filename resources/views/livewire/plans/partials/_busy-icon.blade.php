{{-- A button's icon, replaced by a spinner while that very button's call runs.
     Expects: $icon (Bootstrap icon name), $call (the button's wire:click expression). --}}
<span class="spinner-border spinner-border-sm pbl-busy" role="status" aria-label="Opening" wire:loading wire:target="{{ $call }}"></span><i class="bi bi-{{ $icon }}" wire:loading.remove wire:target="{{ $call }}"></i>

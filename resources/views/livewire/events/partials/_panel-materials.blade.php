{{-- What an event in the add-event popup uses, against what's in stock — the
     table of the line-run and preparation panels.

     $materials rows from EventCreate::withStock()
     $perBatch  a preparation's: the recipe's figure in place of the stage
     $showStock false once the event holds its ingredients --}}
@php
    $perBatch  ??= false;
    $showStock ??= true;
@endphp
<table class="ec-run-materials">
    <thead>
        <tr>
            @unless($perBatch)<th>Stage</th>@endunless
            <th>Material</th>
            @if($perBatch)<th class="text-end">Per batch</th>@endif
            <th class="text-end">Needed</th>
            @if($showStock)<th class="text-end">In stock now</th>@endif
        </tr>
    </thead>
    <tbody>
        @foreach($materials as $material)
        <tr>
            @unless($perBatch)<td class="text-muted">{{ $material['stage'] ?? '—' }}</td>@endunless
            <td>{{ $material['item_name'] }}</td>
            @if($perBatch)<td class="text-end text-muted">{{ $ecQty($material['per_batch'], 4) }}</td>@endif
            <td class="text-end">{{ $ecQty($material['total'], 4) }} {{ $material['unit_name'] }}</td>
            @if($showStock)
            <td class="text-end">
                @forelse($material['stock'] as $stock)
                <div>
                    @if($stock['available'] === null)
                        <span class="text-muted">—</span>
                    @else
                        <span class="{{ $stock['short'] ? 'text-danger' : 'text-success' }}">{{ $ecQty($stock['available'], 3) }}</span>
                    @endif
                    <div class="ec-run-where">{{ $stock['warehouse_name'] }}</div>
                </div>
                @empty
                <span class="text-muted">—</span>
                @endforelse
            </td>
            @endif
        </tr>
        @endforeach
    </tbody>
</table>

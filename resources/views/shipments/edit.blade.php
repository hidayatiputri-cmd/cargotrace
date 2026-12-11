@extends('layouts.app')

@section('content')
<div class="max-w-4xl mx-auto space-y-6">
    <div class="flex items-center space-x-3">
        <a href="{{ route('shipments.show', $shipment) }}" class="p-2 rounded-xl bg-[#33215c] hover:bg-[#3d276e] text-slate-300 transition">
            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"/></svg>
        </a>
        <div>
            <h1 class="text-2xl font-extrabold text-white">Edit Shipment <x-tracking-number :number="'#' . $shipment->shipment_number" class="font-mono text-pink-300 px-1.5 py-0.5 bg-[#120b24] border border-[#33215c] rounded-md" /></h1>
            <p class="text-xs text-slate-400">Modify operational parameters, route nodes and schedules</p>
        </div>
    </div>

    @if($errors->any())
        <div class="p-4 rounded-xl bg-rose-950/80 border border-rose-800 text-rose-300 text-xs shadow-lg space-y-1">
            <div class="font-bold flex items-center space-x-1.5">
                <svg class="w-4 h-4 text-rose-400 shrink-0" fill="currentColor" viewBox="0 0 20 20"><path fill-rule="evenodd" d="M18 10a8 8 0 11-16 0 8 8 0 0116 0zm-7 4a1 1 0 11-2 0 1 1 0 012 0zm-1-9a1 1 0 00-1 1v4a1 1 0 102 0V6a1 1 0 00-1-1z" clip-rule="evenodd"/></svg>
                <span>Update rejected — please review the errors below:</span>
            </div>
            <ul class="list-disc pl-5 space-y-0.5">
                @foreach($errors->all() as $err)
                    <li>{{ $err }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <div class="bg-[#1c1236] rounded-2xl border border-[#33215c] shadow-xl p-6 sm:p-8">
        <form action="{{ route('shipments.update', $shipment) }}" method="POST" class="space-y-6">
            @csrf
            @method('PUT')

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label class="block text-xs font-bold uppercase tracking-wider text-slate-300 mb-1">Customer</label>
                    <select name="customer_id" required class="w-full px-3.5 py-2.5 bg-[#120b24] border border-[#33215c] rounded-xl text-xs text-white focus:ring-2 focus:ring-pink-500 focus:border-pink-500 focus:outline-none">
                        @foreach($customers as $c)
                            <option value="{{ $c->id }}" {{ old('customer_id', $shipment->customer_id) == $c->id ? 'selected' : '' }}>
                                {{ $c->name }} ({{ $c->email }})
                            </option>
                        @endforeach
                    </select>
                </div>

                <div>
                    <label class="block text-xs font-bold uppercase tracking-wider text-slate-300 mb-1">Carrier Line</label>
                    <select name="carrier_id" required class="w-full px-3.5 py-2.5 bg-[#120b24] border border-[#33215c] rounded-xl text-xs text-white focus:ring-2 focus:ring-pink-500 focus:border-pink-500 focus:outline-none">
                        @foreach($carriers as $car)
                            <option value="{{ $car->id }}" {{ old('carrier_id', $shipment->carrier_id) == $car->id ? 'selected' : '' }}>
                                {{ $car->name }} ({{ $car->code }})
                            </option>
                        @endforeach
                    </select>
                </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label class="block text-xs font-bold uppercase tracking-wider text-slate-300 mb-1">Origin Port/Hub</label>
                    <select name="origin_location_id" required class="w-full px-3.5 py-2.5 bg-[#120b24] border border-[#33215c] rounded-xl text-xs text-white focus:ring-2 focus:ring-pink-500 focus:border-pink-500 focus:outline-none">
                        @foreach($locations as $loc)
                            <option value="{{ $loc->id }}" {{ old('origin_location_id', $shipment->origin_location_id) == $loc->id ? 'selected' : '' }}>
                                {{ $loc->name }} ({{ $loc->code }})
                            </option>
                        @endforeach
                    </select>
                </div>

                <div>
                    <label class="block text-xs font-bold uppercase tracking-wider text-slate-300 mb-1">Destination Port/Hub</label>
                    <select name="destination_location_id" required class="w-full px-3.5 py-2.5 bg-[#120b24] border border-[#33215c] rounded-xl text-xs text-white focus:ring-2 focus:ring-pink-500 focus:border-pink-500 focus:outline-none">
                        @foreach($locations as $loc)
                            <option value="{{ $loc->id }}" {{ old('destination_location_id', $shipment->destination_location_id) == $loc->id ? 'selected' : '' }}>
                                {{ $loc->name }} ({{ $loc->code }})
                            </option>
                        @endforeach
                    </select>
                </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-4 gap-4">
                <div>
                    <label class="block text-xs font-bold uppercase tracking-wider text-slate-300 mb-1">Cargo Classification</label>
                    <input type="text" name="cargo_type" value="{{ old('cargo_type', $shipment->cargo_type) }}" required
                        class="w-full px-3.5 py-2.5 bg-[#120b24] border border-[#33215c] rounded-xl text-xs text-white focus:ring-2 focus:ring-pink-500 focus:border-pink-500 focus:outline-none">
                </div>

                <div>
                    <label class="block text-xs font-bold uppercase tracking-wider text-slate-300 mb-1">Weight (kg)</label>
                    <input type="number" step="0.01" min="0" name="weight" value="{{ old('weight', $shipment->weight) }}" required
                        class="w-full px-3.5 py-2.5 bg-[#120b24] border border-[#33215c] rounded-xl text-xs text-white focus:ring-2 focus:ring-pink-500 focus:border-pink-500 focus:outline-none">
                </div>

                <div>
                    <label class="block text-xs font-bold uppercase tracking-wider text-slate-300 mb-1">Volume (m³)</label>
                    <input type="number" step="0.01" min="0" name="volume" value="{{ old('volume', $shipment->volume) }}" required
                        class="w-full px-3.5 py-2.5 bg-[#120b24] border border-[#33215c] rounded-xl text-xs text-white focus:ring-2 focus:ring-pink-500 focus:border-pink-500 focus:outline-none">
                </div>

                <div>
                    <label class="block text-xs font-bold uppercase tracking-wider text-slate-300 mb-1">Current Status</label>
                    <select name="current_status" required class="w-full px-3.5 py-2.5 bg-[#120b24] border border-[#33215c] rounded-xl text-xs text-white focus:ring-2 focus:ring-pink-500 focus:border-pink-500 focus:outline-none">
                        @foreach(['created', 'booked', 'picked_up', 'in_transit', 'customs_hold', 'exception', 'delivered', 'cancelled'] as $st)
                            <option value="{{ $st }}" {{ old('current_status', $shipment->current_status) == $st ? 'selected' : '' }}>
                                {{ strtoupper(str_replace('_', ' ', $st)) }}
                            </option>
                        @endforeach
                    </select>
                </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                <div>
                    <label class="block text-xs font-bold uppercase tracking-wider text-slate-300 mb-1">Expected Departure (ETD)</label>
                    <input type="datetime-local" name="expected_departure" value="{{ old('expected_departure', $shipment->expected_departure->format('Y-m-d\TH:i')) }}" required
                        class="w-full px-3.5 py-2.5 bg-[#120b24] border border-[#33215c] rounded-xl text-xs text-white focus:ring-2 focus:ring-pink-500 focus:border-pink-500 focus:outline-none">
                </div>

                <div>
                    <label class="block text-xs font-bold uppercase tracking-wider text-slate-300 mb-1">Expected Arrival (ETA)</label>
                    <input type="datetime-local" name="expected_arrival" value="{{ old('expected_arrival', $shipment->expected_arrival->format('Y-m-d\TH:i')) }}" required
                        class="w-full px-3.5 py-2.5 bg-[#120b24] border border-[#33215c] rounded-xl text-xs text-white focus:ring-2 focus:ring-pink-500 focus:border-pink-500 focus:outline-none">
                </div>

                <div>
                    <label class="block text-xs font-bold uppercase tracking-wider text-slate-300 mb-1">Estimated Arrival (Revised)</label>
                    <input type="datetime-local" name="estimated_arrival" value="{{ old('estimated_arrival', $shipment->estimated_arrival?->format('Y-m-d\TH:i')) }}"
                        class="w-full px-3.5 py-2.5 bg-[#120b24] border border-[#33215c] rounded-xl text-xs text-white focus:ring-2 focus:ring-pink-500 focus:border-pink-500 focus:outline-none">
                </div>
            </div>

            @if($shipment->current_status === 'delivered')
                <div class="p-3.5 rounded-xl bg-rose-950/50 border border-rose-800 space-y-2">
                    <div class="text-xs font-bold text-rose-300">Terminal Status Administrative Override</div>
                    <p class="text-[11px] text-slate-400">Reverting a DELIVERED shipment requires an Administrator role and a mandatory justification reason (min. 10 characters).</p>
                    <label class="flex items-center space-x-2 text-xs text-slate-300">
                        <input type="checkbox" name="allow_terminal_reversal" value="1" {{ old('allow_terminal_reversal') ? 'checked' : '' }} class="rounded bg-[#120b24] border-[#33215c] text-rose-600">
                        <span>Authorize Terminal Status Reversal</span>
                    </label>
                    <input type="text" name="reversal_reason" value="{{ old('reversal_reason') }}" placeholder="Mandatory reversal justification reason..."
                        class="w-full px-3 py-2 bg-[#120b24] border border-[#33215c] rounded-lg text-xs text-white focus:outline-none focus:ring-1 focus:ring-rose-500">
                </div>
            @endif

            <div class="pt-4 border-t border-[#33215c] flex items-center justify-between">
                <div>
                    @if(auth()->user()->isAdmin())
                        <button type="button"
                            onclick="if (confirm('Delete this shipment?')) { document.getElementById('delete-shipment-form').submit(); }"
                            class="text-xs text-rose-400 hover:text-rose-300 font-semibold">
                            Delete Shipment
                        </button>
                    @endif
                </div>
                <div class="flex items-center space-x-2">
                    <a href="{{ route('shipments.show', $shipment) }}" class="px-4 py-2 rounded-xl bg-[#33215c] hover:bg-[#3d276e] text-slate-300 text-xs font-semibold">Cancel</a>
                    <button type="submit" class="px-5 py-2 rounded-xl bg-gradient-to-r from-pink-500 via-fuchsia-500 to-rose-600 hover:from-pink-400 hover:to-rose-500 text-white font-bold text-xs shadow-lg shadow-pink-600/20">Update Shipment</button>
                </div>
            </div>
        </form>

        @if(auth()->user()->isAdmin())
            <form id="delete-shipment-form" action="{{ route('shipments.destroy', $shipment) }}" method="POST" class="hidden">
                @csrf
                @method('DELETE')
            </form>
        @endif
    </div>
</div>
@endsection

{{-- Shared fare schedule fields. Expects $schedule, $classes, $organizations, $prefix. --}}
@php $platform = $prefix === 'platform-fares'; $locked = $schedule->exists; @endphp

@if ($platform)
    <div class="mb-3">
        <label for="organization_id" class="form-label">Organization</label>
        <select name="organization_id" id="organization_id" class="form-select @error('organization_id') is-invalid @enderror" @disabled($locked)>
            <option value="">Reference scope (LTFRB-based estimate, never confirmed)</option>
            @foreach ($organizations as $org)
                <option value="{{ $org->id }}" @selected(old('organization_id', $schedule->organization_id) === $org->id)>{{ $org->name }}</option>
            @endforeach
        </select>
        @error('organization_id') <div class="invalid-feedback">{{ $message }}</div> @enderror
        <div class="form-text">
            Leave on the reference scope for a general estimate. Pick an organization to enter its schedule on its behalf;
            a source note is then required. The scope of an existing schedule cannot be changed.
        </div>
    </div>
    <div class="form-check mb-3">
        <input type="hidden" name="is_confirmed" value="0">
        <input class="form-check-input" type="checkbox" name="is_confirmed" id="is_confirmed" value="1"
               @checked(old('is_confirmed', $schedule->is_confirmed))>
        <label class="form-check-label" for="is_confirmed">Confirmed by the organization</label>
        <div class="form-text">Only applies to an organization schedule. Riders then see it as set by the provider. The reference scope is never confirmed.</div>
    </div>
@endif

<div class="row">
    <div class="col-md-6 mb-3">
        <label for="fare_class" class="form-label">Vehicle class <span class="text-danger">*</span></label>
        <select name="fare_class" id="fare_class" class="form-select @error('fare_class') is-invalid @enderror" required>
            <option value="">Select a class</option>
            @foreach ($classes as $class)
                <option value="{{ $class->code }}" @selected(old('fare_class', $schedule->fare_class) === $class->code)>{{ $class->label }}</option>
            @endforeach
        </select>
        @error('fare_class') <div class="invalid-feedback">{{ $message }}</div> @enderror
    </div>
</div>

<div class="row">
    <div class="col-6 col-md-3 mb-3">
        <label for="base_km" class="form-label">Base distance (km) <span class="text-danger">*</span></label>
        <input type="text" inputmode="decimal" name="base_km" id="base_km" value="{{ old('base_km', $schedule->base_km) }}"
               class="form-control @error('base_km') is-invalid @enderror" required>
        @error('base_km') <div class="invalid-feedback">{{ $message }}</div> @enderror
    </div>
    <div class="col-6 col-md-3 mb-3">
        <label for="base_fare" class="form-label">Base fare <span class="text-danger">*</span></label>
        <input type="text" inputmode="decimal" name="base_fare" id="base_fare" value="{{ old('base_fare', $schedule->base_fare) }}"
               class="form-control @error('base_fare') is-invalid @enderror" required>
        @error('base_fare') <div class="invalid-feedback">{{ $message }}</div> @enderror
    </div>
    <div class="col-6 col-md-3 mb-3">
        <label for="per_km" class="form-label">Per km after the base <span class="text-danger">*</span></label>
        <input type="text" inputmode="decimal" name="per_km" id="per_km" value="{{ old('per_km', $schedule->per_km) }}"
               class="form-control @error('per_km') is-invalid @enderror" required>
        @error('per_km') <div class="invalid-feedback">{{ $message }}</div> @enderror
    </div>
    <div class="col-6 col-md-3 mb-3">
        <label for="discount_percent" class="form-label">Discount % <span class="text-danger">*</span></label>
        <input type="text" inputmode="decimal" name="discount_percent" id="discount_percent" value="{{ old('discount_percent', $schedule->discount_percent ?? '20.00') }}"
               class="form-control @error('discount_percent') is-invalid @enderror" required>
        @error('discount_percent') <div class="invalid-feedback">{{ $message }}</div> @enderror
    </div>
    <div class="col-6 col-md-3 mb-3">
        <label for="rounding_step" class="form-label">Rounding step <span class="text-danger">*</span></label>
        <input type="text" inputmode="decimal" name="rounding_step" id="rounding_step" value="{{ old('rounding_step', $schedule->rounding_step ?? '0.25') }}"
               class="form-control @error('rounding_step') is-invalid @enderror" required>
        @error('rounding_step') <div class="invalid-feedback">{{ $message }}</div> @enderror
    </div>
</div>

<div class="row">
    <div class="col-md-6 mb-3">
        <label for="effective_from" class="form-label">In force from <span class="text-danger">*</span></label>
        <input type="date" name="effective_from" id="effective_from" value="{{ old('effective_from', $schedule->exists ? $schedule->fromDate() : '') }}"
               class="form-control @error('effective_from') is-invalid @enderror" required>
        @error('effective_from') <div class="invalid-feedback">{{ $message }}</div> @enderror
    </div>
    <div class="col-md-6 mb-3">
        <label for="effective_to" class="form-label">Last day (blank = open ended)</label>
        <input type="date" name="effective_to" id="effective_to" value="{{ old('effective_to', $schedule->exists ? $schedule->toDate() : '') }}"
               class="form-control @error('effective_to') is-invalid @enderror">
        @error('effective_to') <div class="invalid-feedback">{{ $message }}</div> @enderror
        <div class="form-text">Dates are Philippine time. Two schedules of the same class cannot overlap.</div>
    </div>
</div>

<div class="mb-3">
    <label for="source_note" class="form-label">Source note @if ($platform)<span class="text-muted">(required when entering for an organization)</span>@endif</label>
    <textarea name="source_note" id="source_note" rows="2" maxlength="500"
              class="form-control @error('source_note') is-invalid @enderror">{{ old('source_note', $schedule->source_note) }}</textarea>
    @error('source_note') <div class="invalid-feedback">{{ $message }}</div> @enderror
    <div class="form-text">Where this fare comes from, for example the poster or the order. Up to 500 characters.</div>
</div>

<div class="row">
    <div class="col-md-8 mb-3">
        <label for="ltfrb_reference" class="form-label">LTFRB reference</label>
        <input type="text" name="ltfrb_reference" id="ltfrb_reference" maxlength="200"
               value="{{ old('ltfrb_reference', $schedule->ltfrb_reference) }}" class="form-control @error('ltfrb_reference') is-invalid @enderror">
        @error('ltfrb_reference') <div class="invalid-feedback">{{ $message }}</div> @enderror
    </div>
    <div class="col-md-4 mb-3">
        <label for="ltfrb_effective_date" class="form-label">LTFRB order date</label>
        <input type="date" name="ltfrb_effective_date" id="ltfrb_effective_date"
               value="{{ old('ltfrb_effective_date', $schedule->ltfrb_effective_date ? substr($schedule->ltfrb_effective_date, 0, 10) : '') }}"
               class="form-control @error('ltfrb_effective_date') is-invalid @enderror">
        @error('ltfrb_effective_date') <div class="invalid-feedback">{{ $message }}</div> @enderror
        <div class="form-text">For reference only.</div>
    </div>
</div>

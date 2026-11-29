{{-- Shared fixed fare fields. Expects $fare, $routes, $places, $classes. --}}
@php
    $routeId = old('route_id', $fare->route_id);
    $fromId = old('from_place_id', $fare->from_place_id);
    $toId = old('to_place_id', $fare->to_place_id);
@endphp

<div class="row">
    <div class="col-md-6 mb-3">
        <label for="route_id" class="form-label">Route <span class="text-danger">*</span></label>
        <select name="route_id" id="route_id" class="form-select @error('route_id') is-invalid @enderror" required>
            <option value="">Select a route</option>
            @foreach ($routes as $r)
                <option value="{{ $r->id }}" @selected($routeId === $r->id)>{{ $r->code }} - {{ $r->name }}</option>
            @endforeach
        </select>
        @error('route_id') <div class="invalid-feedback">{{ $message }}</div> @enderror
    </div>
    <div class="col-md-6 mb-3">
        <label for="fare_class" class="form-label">Vehicle class <span class="text-danger">*</span></label>
        <select name="fare_class" id="fare_class" class="form-select @error('fare_class') is-invalid @enderror" required>
            <option value="">Select a class</option>
            @foreach ($classes as $class)
                <option value="{{ $class->code }}" @selected(old('fare_class', $fare->fare_class) === $class->code)>{{ $class->label }}</option>
            @endforeach
        </select>
        @error('fare_class') <div class="invalid-feedback">{{ $message }}</div> @enderror
    </div>
</div>

<div class="row">
    <div class="col-md-6 mb-3">
        <label for="from_place_id" class="form-label">From <span class="text-danger">*</span></label>
        <select name="from_place_id" id="from_place_id" class="form-select place-select @error('from_place_id') is-invalid @enderror" required>
            <option value="">Select a place</option>
            @foreach ($places as $p)
                <option value="{{ $p->id }}" data-route="{{ $p->route_id }}" @selected($fromId === $p->id)>{{ $p->name }}</option>
            @endforeach
        </select>
        @error('from_place_id') <div class="invalid-feedback">{{ $message }}</div> @enderror
    </div>
    <div class="col-md-6 mb-3">
        <label for="to_place_id" class="form-label">To <span class="text-danger">*</span></label>
        <select name="to_place_id" id="to_place_id" class="form-select place-select @error('to_place_id') is-invalid @enderror" required>
            <option value="">Select a place</option>
            @foreach ($places as $p)
                <option value="{{ $p->id }}" data-route="{{ $p->route_id }}" @selected($toId === $p->id)>{{ $p->name }}</option>
            @endforeach
        </select>
        @error('to_place_id') <div class="invalid-feedback">{{ $message }}</div> @enderror
        <div class="form-text">Only the visible places of the chosen route. The two places must be different.</div>
    </div>
</div>

<div class="row">
    <div class="col-md-6 mb-3">
        <label for="regular_fare" class="form-label">Regular fare <span class="text-danger">*</span></label>
        <input type="text" inputmode="decimal" name="regular_fare" id="regular_fare" value="{{ old('regular_fare', $fare->regular_fare) }}"
               class="form-control @error('regular_fare') is-invalid @enderror" required>
        @error('regular_fare') <div class="invalid-feedback">{{ $message }}</div> @enderror
        <div class="form-text">More than 0 and at most 5000, up to two decimals.</div>
    </div>
    <div class="col-md-6 mb-3">
        <label for="discounted_fare" class="form-label">Discounted fare</label>
        <input type="text" inputmode="decimal" name="discounted_fare" id="discounted_fare" value="{{ old('discounted_fare', $fare->discounted_fare) }}"
               class="form-control @error('discounted_fare') is-invalid @enderror">
        @error('discounted_fare') <div class="invalid-feedback">{{ $message }}</div> @enderror
        <div class="form-text">Optional. Never more than the regular fare.</div>
    </div>
</div>

<div class="row">
    <div class="col-md-6 mb-3">
        <label for="effective_from" class="form-label">In force from <span class="text-danger">*</span></label>
        <input type="date" name="effective_from" id="effective_from" value="{{ old('effective_from', $fare->exists ? $fare->fromDate() : '') }}"
               class="form-control @error('effective_from') is-invalid @enderror" required>
        @error('effective_from') <div class="invalid-feedback">{{ $message }}</div> @enderror
    </div>
    <div class="col-md-6 mb-3">
        <label for="effective_to" class="form-label">Last day (blank = open ended)</label>
        <input type="date" name="effective_to" id="effective_to" value="{{ old('effective_to', $fare->exists ? $fare->toDate() : '') }}"
               class="form-control @error('effective_to') is-invalid @enderror">
        @error('effective_to') <div class="invalid-feedback">{{ $message }}</div> @enderror
    </div>
</div>

<script>
    // Convenience only: show just the places of the chosen route. The server re-checks everything.
    (function () {
        var route = document.getElementById('route_id');
        var selects = document.querySelectorAll('.place-select');
        function filter() {
            selects.forEach(function (sel) {
                Array.prototype.forEach.call(sel.options, function (o) {
                    if (!o.value) { return; }
                    var show = o.getAttribute('data-route') === route.value;
                    o.hidden = !show;
                    o.disabled = !show;
                    if (!show && o.selected) { sel.value = ''; }
                });
            });
        }
        route.addEventListener('change', filter);
        filter();
    })();
</script>

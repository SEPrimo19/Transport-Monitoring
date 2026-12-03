@extends('layouts.app')

@section('title', 'Suggested places: '.$route->code)
@section('heading', 'Suggested places on '.$route->code)
@section('nav_routes', 'active')

@section('content')
    <div class="page-toolbar d-flex justify-content-between align-items-center flex-wrap gap-2">
        <p class="text-muted mb-0">
            {{ $candidates ? count($candidates) : 'No' }} {{ Str::plural('place', count($candidates)) }} within {{ number_format($corridorM) }} m of the route
        </p>
        <a href="{{ route('places.index', $route) }}" class="btn btn-light">Back to places</a>
    </div>

    <p class="text-muted small">
        These come from OpenStreetMap, a free community map, so coverage in Samar is incomplete and some names may be wrong.
        Tick only the ones you recognise; nothing is saved until you press Import. Places already on the route are left out.
    </p>

    @if (! $candidates)
        <div class="alert alert-info">OpenStreetMap has nothing new near this route. Add places by hand on the previous page.</div>
    @else
        <form method="POST" action="{{ route('places.import', $route) }}">
            @csrf
            <div class="card border-0 shadow-sm mb-3">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th style="width:2.5rem"><input type="checkbox" class="form-check-input" id="pick-all" aria-label="Select all"></th>
                                <th>Place</th>
                                <th>Type</th>
                                <th class="text-end">Distance along route</th>
                                <th class="text-end">Off the road</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($candidates as $c)
                                <tr>
                                    <td><input type="checkbox" class="form-check-input pick" name="pick[]" value="{{ $c['id'] }}" aria-label="Import {{ $c['name'] }}"></td>
                                    <td class="fw-semibold">{{ $c['name'] }}</td>
                                    <td class="text-capitalize">{{ $c['type'] }}</td>
                                    <td class="text-end">{{ number_format($c['distance_m'] / 1000, 2) }} km</td>
                                    <td class="text-end">{{ number_format($c['offset_m']) }} m</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
            <button type="submit" class="btn btn-primary"><i class="bi bi-download me-1"></i>Import ticked places</button>
            <span class="text-muted small ms-2">Map data &copy; OpenStreetMap contributors (ODbL)</span>
        </form>
        <script>
            document.getElementById('pick-all')?.addEventListener('change', function () {
                document.querySelectorAll('.pick').forEach(function (c) { c.checked = this.checked; }, this);
            });
        </script>
    @endif
@endsection

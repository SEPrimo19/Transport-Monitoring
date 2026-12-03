@extends('layouts.app')

@section('title', 'Places: '.$route->code)
@section('heading', 'Places on '.$route->code)
@section('nav_routes', 'active')

@section('content')
    <div class="page-toolbar d-flex justify-content-between align-items-center flex-wrap gap-2">
        <p class="text-muted mb-0">
            {{ $route->name }} &middot; {{ $places->count() }} {{ Str::plural('place', $places->count()) }}
            @if ($lengthM !== null) &middot; polyline {{ number_format($lengthM / 1000, 2) }} km @endif
        </p>
        <div class="d-flex gap-2 flex-wrap">
            <a href="{{ route('routes.index') }}" class="btn btn-light">Back to routes</a>
            @if ($hasPolyline)
                <form method="POST" action="{{ route('places.terminals', $route) }}">
                    @csrf
                    <button type="submit" class="btn btn-outline-secondary"><i class="bi bi-pin-map me-1"></i>Ensure terminals</button>
                </form>
                <form method="POST" action="{{ route('places.suggest', $route) }}">
                    @csrf
                    <button type="submit" class="btn btn-outline-primary"><i class="bi bi-cloud-download me-1"></i>Suggest places from OpenStreetMap</button>
                </form>
                <form method="POST" action="{{ route('places.reverse', $route) }}"
                      data-confirm="Copy this route's places onto the opposite-direction route? Distances are measured on that route's own polyline. Names it already has are skipped." data-confirm-action="Copy">
                    @csrf
                    <button type="submit" class="btn btn-outline-secondary"><i class="bi bi-arrow-left-right me-1"></i>Copy places to reverse route</button>
                </form>
                <form method="POST" action="{{ route('places.recompute', $route) }}">
                    @csrf
                    <button type="submit" class="btn btn-outline-secondary"><i class="bi bi-arrow-repeat me-1"></i>Recompute distances</button>
                </form>
            @endif
        </div>
    </div>

    @if (! $hasPolyline)
        <div class="alert alert-warning">This route has no polyline yet. Draw it first; places get their distance from it.</div>
    @endif
    @if ($mismatch)
        <div class="alert alert-warning">
            The polyline length ({{ number_format($lengthM / 1000, 2) }} km) differs from the route distance
            ({{ rtrim(rtrim((string) $route->distance_km, '0'), '.') }} km) by more than 3 percent. Check the polyline or the route distance.
        </div>
    @endif

    <div class="card border-0 shadow-sm mb-4">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th>Place</th>
                        <th class="text-end">Distance</th>
                        <th>Kind</th>
                        <th>Source</th>
                        <th>Status</th>
                        <th class="text-end">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($places as $p)
                        <tr>
                            <td>
                                <form method="POST" action="{{ route('places.update', [$route, $p->id]) }}" class="d-flex gap-2">
                                    @csrf
                                    @method('PUT')
                                    <input type="text" name="name" value="{{ $p->name }}" maxlength="120" class="form-control form-control-sm" aria-label="Place name">
                                    <button type="submit" class="btn btn-sm btn-outline-secondary" title="Rename"><i class="bi bi-check-lg"></i></button>
                                </form>
                            </td>
                            <td class="text-end">{{ $p->distanceKm() }} km</td>
                            <td>{{ $p->kind === 'terminal' ? 'Terminal' : 'Place' }}</td>
                            <td>{{ $p->source === 'osm' ? 'OpenStreetMap' : 'Admin' }}</td>
                            <td>
                                @if ($p->is_hidden)
                                    <span class="badge text-bg-secondary">Hidden</span>
                                @else
                                    <span class="badge text-bg-success">Shown</span>
                                @endif
                            </td>
                            <td class="text-end text-nowrap">
                                <form method="POST" action="{{ route('places.visibility', [$route, $p->id]) }}" class="d-inline">
                                    @csrf
                                    <button type="submit" class="btn btn-sm btn-outline-secondary">{{ $p->is_hidden ? 'Show' : 'Hide' }}</button>
                                </form>
                                <form method="POST" action="{{ route('places.destroy', [$route, $p->id]) }}" class="d-inline"
                                      data-confirm="Delete this place? Any fixed fares that use it are deleted with it. A place with rider fare reports cannot be deleted: hide it instead." data-confirm-action="Delete">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="btn btn-sm btn-outline-danger" title="Delete"><i class="bi bi-trash"></i></button>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="text-center text-muted py-4">No places yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    @if ($hasPolyline)
        <div class="card border-0 shadow-sm">
            <div class="card-body p-4">
                <h2 class="h6">Add a place</h2>
                <form method="POST" action="{{ route('places.store', $route) }}" class="row g-2 align-items-start" novalidate>
                    @csrf
                    <div class="col-12 col-md-5">
                        <input type="text" name="name" value="{{ old('name') }}" maxlength="120" placeholder="Name" class="form-control @error('name') is-invalid @enderror" aria-label="Name">
                        @error('name')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-6 col-md-3">
                        <input type="text" name="latitude" value="{{ old('latitude') }}" placeholder="Latitude" class="form-control @error('latitude') is-invalid @enderror" aria-label="Latitude">
                        @error('latitude')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-6 col-md-3">
                        <input type="text" name="longitude" value="{{ old('longitude') }}" placeholder="Longitude" class="form-control @error('longitude') is-invalid @enderror" aria-label="Longitude">
                        @error('longitude')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-12 col-md-1"><button type="submit" class="btn btn-primary w-100">Add</button></div>
                </form>
                <p class="text-muted small mb-0 mt-2">The distance along the route is worked out from the polyline when you save.</p>
            </div>
        </div>
    @endif
@endsection

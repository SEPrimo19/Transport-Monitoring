@extends('layouts.app')

@section('title', 'Routes')
@section('heading', 'Routes')
@section('nav_routes', 'active')

@section('content')
    <div class="page-toolbar d-flex justify-content-between align-items-center">
        <p class="text-muted mb-0">
            {{ $routes->count() }} {{ Str::plural('route', $routes->count()) }}
            {{ $ctx->isSuperAdmin() ? 'across all organizations' : 'in your organization' }}
        </p>
        <div class="d-flex gap-2">
            <a href="{{ route('report-center.fleet') }}" class="btn btn-outline-secondary">
                <i class="bi bi-file-earmark-text me-1"></i>Generate report
            </a>
            <a href="{{ route('routes.create') }}" class="btn btn-primary">
                <i class="bi bi-plus-lg me-1"></i>Add route
            </a>
        </div>
    </div>

    <div class="card border-0 shadow-sm">
        @include('partials.table-search', ['placeholder' => 'Search code, name, origin, destination…'])
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th>Code</th>
                        <th>Name</th>
                        <th>Origin → Destination</th>
                        <th class="text-end">Distance</th>
                        <th class="text-end">Duration</th>
                        <th>Polyline</th>
                        <th>Status</th>
                        @if ($ctx->isSuperAdmin())
                            <th>Organization</th>
                        @endif
                        <th class="text-end">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($routes as $route)
                        <tr>
                            <td class="fw-semibold">{{ $route->code }}</td>
                            <td>{{ $route->name }}</td>
                            <td>
                                <span class="text-muted">{{ $route->originTerminal?->code ?? '—' }}</span>
                                <i class="bi bi-arrow-right mx-1"></i>
                                <span class="text-muted">{{ $route->destinationTerminal?->code ?? '—' }}</span>
                            </td>
                            <td class="text-end">{{ rtrim(rtrim($route->distance_km, '0'), '.') }} km</td>
                            <td class="text-end">{{ $route->duration_minutes ? $route->duration_minutes . ' min' : '—' }}</td>
                            <td>
                                @if ($route->geometry)
                                    <span class="badge text-bg-info" title="Polyline point count">
                                        <i class="bi bi-bezier2 me-1"></i>{{ number_format($route->geometry->point_count) }} pts
                                    </span>
                                @else
                                    <span class="badge text-bg-light border" title="No polyline stored">none</span>
                                @endif
                            </td>
                            <td><span class="badge {{ $route->statusBadge() }}">{{ $route->is_active ? 'Active' : 'Inactive' }}</span></td>
                            @if ($ctx->isSuperAdmin())
                                <td>{{ $orgNames[$route->organization_id] ?? '—' }}</td>
                            @endif
                            <td class="text-end text-nowrap">
                                <a href="{{ route('routes.geometry.edit', $route) }}"
                                   class="btn btn-sm btn-outline-secondary" title="Edit polyline on map">
                                    <i class="bi bi-geo-alt"></i>
                                </a>
                                <a href="{{ route('places.index', $route) }}"
                                   class="btn btn-sm btn-outline-secondary" title="Places and distances">
                                    <i class="bi bi-pin-map"></i>
                                </a>
                                <a href="{{ route('routes.edit', $route) }}"
                                   class="btn btn-sm btn-outline-secondary" title="Edit">
                                    <i class="bi bi-pencil"></i>
                                </a>
                                <form method="POST" action="{{ route('routes.destroy', $route) }}"
                                      class="d-inline"
                                      data-confirm="Delete route {{ $route->code }}? This cannot be undone." data-confirm-action="Delete">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="btn btn-sm btn-outline-danger" title="Delete">
                                        <i class="bi bi-trash"></i>
                                    </button>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="{{ $ctx->isSuperAdmin() ? 9 : 8 }}" class="p-0">
                                <div class="empty-state text-center">
                                    <i class="bi bi-signpost-2"></i>
                                    <p class="empty-state-title mb-1">No routes yet</p>
                                    <p class="text-muted small mb-0">
                                        <a href="{{ route('routes.create') }}">Add the first one</a>.
                                    </p>
                                </div>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
@endsection

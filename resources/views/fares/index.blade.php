@extends('layouts.app')

@php $platform = $prefix === 'platform-fares'; @endphp
@section('title', $platform ? 'Fare schedules' : 'Fares')
@section('heading', $platform ? 'Fare schedules' : 'Fares')
@section($platform ? 'nav_platform_fares' : 'nav_fares', 'active')

@section('content')
    <div class="page-toolbar d-flex justify-content-between align-items-center">
        <p class="text-muted mb-0">
            {{ $schedules->count() }} {{ Str::plural('fare schedule', $schedules->count()) }}
            {{ $platform ? 'across all organizations and the reference scope' : 'in your organization' }}
        </p>
        <a href="{{ route($prefix.'.create') }}" class="btn btn-primary">
            <i class="bi bi-plus-lg me-1"></i>Add fare schedule
        </a>
    </div>

    <p class="text-muted small">
        Fare = base fare up to the base distance, plus the per-km rate for each whole km beyond it
        (distance is rounded up to a whole km). The discounted fare applies the discount to both parts.
        The result is rounded once, to the nearest rounding step. Fare classes are maintained by the platform team.
    </p>

    <div class="card border-0 shadow-sm mb-4">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        @if ($platform)<th>Organization</th>@endif
                        <th>Class</th>
                        <th>Formula</th>
                        <th>Preview (regular / discounted)</th>
                        <th>Dates</th>
                        <th>Status</th>
                        <th class="text-end">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($schedules as $s)
                        @php $status = $s->status($today); @endphp
                        <tr>
                            @if ($platform)
                                <td>
                                    @if ($s->organization_id === null)
                                        <span class="badge text-bg-secondary">Reference</span>
                                        <div class="text-muted small">LTFRB-based estimate</div>
                                    @else
                                        {{ $orgNames[$s->organization_id] ?? 'Unknown organization' }}
                                    @endif
                                </td>
                            @endif
                            <td class="fw-semibold">
                                {{ $classLabels[$s->fare_class] ?? $s->fare_class }}
                                <div>
                                    @if ($s->organization_id === null)
                                        <span class="badge text-bg-secondary">Estimate</span>
                                    @elseif ($s->is_confirmed)
                                        <span class="badge text-bg-success">Confirmed</span>
                                    @else
                                        <span class="badge text-bg-warning">Not confirmed</span>
                                    @endif
                                </div>
                                @if ($s->source_note)<div class="text-muted small fw-normal">{{ $s->source_note }}</div>@endif
                            </td>
                            <td class="small">
                                {{ $s->base_fare }} up to {{ $s->base_km }} km,<br>
                                then {{ $s->per_km }} per km<br>
                                {{ $s->discount_percent }}% discount, step {{ $s->rounding_step }}
                            </td>
                            <td class="small">
                                @foreach ($s->preview() as $km => $p)
                                    <div>{{ $km }} km: {{ $p['regular'] }} / {{ $p['discounted'] }}</div>
                                @endforeach
                            </td>
                            <td class="small text-nowrap">
                                {{ $s->fromDate() }}<br>to {{ $s->toDate() ?? 'open ended' }}
                            </td>
                            <td>
                                <span class="badge {{ $status === 'in force' ? 'text-bg-success' : ($status === 'upcoming' ? 'text-bg-info' : 'text-bg-secondary') }}">
                                    {{ ucfirst($status) }}
                                </span>
                            </td>
                            <td class="text-end text-nowrap">
                                <a href="{{ route($prefix.'.edit', $s->id) }}" class="btn btn-sm btn-outline-secondary" title="Edit">
                                    <i class="bi bi-pencil"></i>
                                </a>
                                @if ($status === 'in force')
                                    <form method="POST" action="{{ route($prefix.'.end', $s->id) }}" class="d-inline"
                                          data-confirm="End this fare schedule? Its last day will be today." data-confirm-action="End now">
                                        @csrf
                                        <button type="submit" class="btn btn-sm btn-outline-danger" title="End now">
                                            <i class="bi bi-stop-circle"></i>
                                        </button>
                                    </form>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="{{ $platform ? 7 : 6 }}" class="text-center text-muted py-4">No fare schedules yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    @unless ($platform)
        <div class="page-toolbar d-flex justify-content-between align-items-center">
            <h2 class="h6 mb-0">Fixed fares</h2>
            <a href="{{ route('fares.fixed.create') }}" class="btn btn-outline-primary btn-sm">
                <i class="bi bi-plus-lg me-1"></i>Add fixed fare
            </a>
        </div>
        <p class="text-muted small">A fixed fare overrides the formula for one pair of places on a route (the pair works in both directions).</p>
        <div class="card border-0 shadow-sm">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Route</th><th>Places</th><th>Class</th>
                            <th class="text-end">Regular</th><th class="text-end">Discounted</th>
                            <th>Dates</th><th class="text-end">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($fixedFares as $f)
                            <tr>
                                <td class="fw-semibold">{{ $routeCodes[$f->route_id] ?? '—' }}</td>
                                <td>{{ $places[$f->from_place_id] ?? '—' }} &harr; {{ $places[$f->to_place_id] ?? '—' }}</td>
                                <td>{{ $classLabels[$f->fare_class] ?? $f->fare_class }}</td>
                                <td class="text-end">{{ $f->regular_fare }}</td>
                                <td class="text-end">{{ $f->discounted_fare ?? '—' }}</td>
                                <td class="small text-nowrap">{{ $f->fromDate() }}<br>to {{ $f->toDate() ?? 'open ended' }}</td>
                                <td class="text-end text-nowrap">
                                    <a href="{{ route('fares.fixed.edit', $f->id) }}" class="btn btn-sm btn-outline-secondary" title="Edit">
                                        <i class="bi bi-pencil"></i>
                                    </a>
                                    <form method="POST" action="{{ route('fares.fixed.destroy', $f->id) }}" class="d-inline"
                                          data-confirm="Remove this fixed fare?" data-confirm-action="Remove">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="btn btn-sm btn-outline-danger" title="Remove">
                                            <i class="bi bi-trash"></i>
                                        </button>
                                    </form>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="7" class="text-center text-muted py-4">No fixed fares yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    @endunless
@endsection

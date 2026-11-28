@extends('layouts.app')

@section('title', 'Official posts')
@section('heading', 'Official posts')
@section('nav_community_reports', 'active')

@section('content')
    <div class="row g-4">
        <div class="col-12 col-lg-6">
            <div class="card border-0 shadow-sm">
                <div class="card-body p-4">
                    <h2 class="h6 mb-3">New official post</h2>
                    <form method="POST" action="{{ route('community-reports.store') }}" novalidate>
                        @csrf
                        <div class="mb-3">
                            <label for="report_type" class="form-label">What happened <span class="text-danger">*</span></label>
                            <select name="report_type" id="report_type" class="form-select @error('report_type') is-invalid @enderror" required>
                                @foreach (\App\Support\CommunityReportRules::TYPES as $value => $label)
                                    <option value="{{ $value }}" @selected(old('report_type') === $value)>{{ $label }}</option>
                                @endforeach
                            </select>
                            @error('report_type') <div class="invalid-feedback">{{ $message }}</div> @enderror
                        </div>
                        <div class="mb-3">
                            <label for="vehicle_type" class="form-label">Vehicle type <span class="text-danger">*</span></label>
                            <select name="vehicle_type" id="vehicle_type" class="form-select @error('vehicle_type') is-invalid @enderror" required>
                                @foreach (\App\Support\CommunityReportRules::VEHICLE_TYPES as $value => $label)
                                    <option value="{{ $value }}" @selected(old('vehicle_type') === $value)>{{ $label }}</option>
                                @endforeach
                            </select>
                            @error('vehicle_type') <div class="invalid-feedback">{{ $message }}</div> @enderror
                        </div>
                        <div class="mb-3">
                            <label for="detail" class="form-label">Detail</label>
                            <select name="detail" id="detail" class="form-select @error('detail') is-invalid @enderror">
                                <option value="">None</option>
                                <optgroup label="Vehicle at terminal: seats left">
                                    @foreach (\App\Support\CommunityReportRules::TERMINAL_DETAILS as $value => $label)
                                        <option value="{{ $value }}" @selected(old('detail') === $value)>{{ $label }}</option>
                                    @endforeach
                                </optgroup>
                                <optgroup label="Road problem: kind">
                                    @foreach (\App\Support\CommunityReportRules::ROAD_DETAILS as $value => $label)
                                        <option value="{{ $value }}" @selected(old('detail') === $value)>{{ $label }}</option>
                                    @endforeach
                                </optgroup>
                            </select>
                            @error('detail') <div class="invalid-feedback">{{ $message }}</div> @enderror
                            <div class="form-text">Required for "Vehicle at terminal" and "Road problem"; leave as None for the others.</div>
                        </div>
                        <div class="mb-3">
                            <label for="no_trips_hours" class="form-label">No trips: for the next N hours</label>
                            <input type="number" name="no_trips_hours" id="no_trips_hours" min="1" max="24"
                                   value="{{ old('no_trips_hours') }}" class="form-control @error('no_trips_hours') is-invalid @enderror"
                                   placeholder="blank = until midnight today">
                            @error('no_trips_hours') <div class="invalid-feedback">{{ $message }}</div> @enderror
                            <div class="form-text">Only used by "No trips". Blank means until midnight tonight (Philippine time).</div>
                        </div>
                        <div class="row">
                            <div class="col-6 mb-3">
                                <label for="latitude" class="form-label">Latitude <span class="text-danger">*</span></label>
                                <input type="number" step="any" min="-90" max="90" name="latitude" id="latitude" required
                                       value="{{ old('latitude') }}" class="form-control @error('latitude') is-invalid @enderror" placeholder="12.5057">
                                @error('latitude') <div class="invalid-feedback">{{ $message }}</div> @enderror
                            </div>
                            <div class="col-6 mb-3">
                                <label for="longitude" class="form-label">Longitude <span class="text-danger">*</span></label>
                                <input type="number" step="any" min="-180" max="180" name="longitude" id="longitude" required
                                       value="{{ old('longitude') }}" class="form-control @error('longitude') is-invalid @enderror" placeholder="124.2861">
                                @error('longitude') <div class="invalid-feedback">{{ $message }}</div> @enderror
                            </div>
                        </div>
                        <div class="mb-3">
                            <label for="route_id" class="form-label">Route</label>
                            <select name="route_id" id="route_id" class="form-select @error('route_id') is-invalid @enderror">
                                <option value="">None</option>
                                @foreach ($routes as $route)
                                    <option value="{{ $route->id }}" @selected(old('route_id') === $route->id)>{{ $route->code }} {{ $route->name }}</option>
                                @endforeach
                            </select>
                            @error('route_id') <div class="invalid-feedback">{{ $message }}</div> @enderror
                        </div>
                        <div class="mb-3">
                            <label for="note" class="form-label">Note</label>
                            <input type="text" name="note" id="note" maxlength="{{ \App\Support\CommunityReportRules::NOTE_MAX }}"
                                   value="{{ old('note') }}" class="form-control @error('note') is-invalid @enderror">
                            @error('note') <div class="invalid-feedback">{{ $message }}</div> @enderror
                            <div class="form-text">Up to {{ \App\Support\CommunityReportRules::NOTE_MAX }} characters. Riders see it with an Official badge.</div>
                        </div>
                        <p class="text-muted small">
                            <i class="bi bi-geo-alt me-1"></i>The point is entered as latitude and longitude numbers (copy them from a terminal or route on the map).
                            The post starts now and ends by itself: terminal 1 hour, vehicle passed and long wait 30 minutes, road problem 6 hours.
                        </p>
                        <button type="submit" class="btn btn-primary"><i class="bi bi-megaphone me-1"></i>Publish official post</button>
                    </form>
                </div>
            </div>
        </div>

        <div class="col-12 col-lg-6">
            <div class="card border-0 shadow-sm">
                <div class="card-body p-4">
                    <h2 class="h6 mb-3">Your live official posts</h2>
                    @forelse ($mine as $post)
                        <div class="d-flex justify-content-between align-items-start gap-2 border-bottom py-2">
                            <div>
                                <strong>{{ $post['type'] }}</strong>
                                <span class="badge text-bg-light border">{{ $post['vehicle_type'] }}</span>
                                @if ($post['detail']) <span class="small text-muted">{{ $post['detail'] }}</span> @endif
                                @if ($post['note']) <div class="small">{{ $post['note'] }}</div> @endif
                                <div class="small text-muted">Expires {{ $post['expires_at']?->diffForHumans() }}</div>
                            </div>
                            <form method="POST" action="{{ route('community-reports.destroy', $post['id']) }}"
                                  data-confirm="Remove this official post? It cannot be restored." data-confirm-action="Remove">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="btn btn-sm btn-outline-danger">Remove</button>
                            </form>
                        </div>
                    @empty
                        <p class="text-muted mb-0">No live official posts.</p>
                    @endforelse
                </div>
            </div>
        </div>
    </div>
@endsection

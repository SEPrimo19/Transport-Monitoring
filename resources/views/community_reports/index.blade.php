@extends('layouts.app')

@section('title', 'Community reports')
@section('heading', 'Community reports')
@section('nav_community_reports', 'active')

@section('content')
    @if ($errors->any())
        <div class="alert alert-danger" role="alert">
            <i class="bi bi-exclamation-triangle me-1"></i>{{ $errors->first() }}
        </div>
    @endif

    <p class="text-muted small">
        Posts from the last 7 days that are live, hidden or flagged. Who posted is never shown here: blocking acts on the
        account behind the chosen post. Blocking hides that account's live posts; unblocking does not bring them back.
    </p>

    <div class="card border-0 shadow-sm">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th>Posted</th>
                        <th>Report</th>
                        <th>Note</th>
                        <th class="text-center">Still true / Not true</th>
                        <th class="text-center">Flags</th>
                        <th>Status</th>
                        <th class="text-end">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($rows as $row)
                        <tr>
                            <td class="text-nowrap">
                                {{ $row['created_at']?->diffForHumans() }}
                                <div class="text-muted small">{{ $row['expired'] ? 'Expired' : 'Expires '.$row['expires_at']?->diffForHumans() }}</div>
                            </td>
                            <td>
                                <strong>{{ $row['type'] }}</strong>
                                <span class="badge text-bg-light border">{{ $row['vehicle_type'] }}</span>
                                @if ($row['detail'])
                                    <div class="small text-muted">{{ $row['detail'] }}</div>
                                @endif
                                @if ($row['is_official'])
                                    <div class="mt-1">
                                        <span class="badge text-bg-primary">Official</span>
                                        <span class="small text-muted">{{ $row['organization'] }}</span>
                                    </div>
                                @endif
                            </td>
                            <td style="max-width: 18rem;">{{ $row['note'] ?: '-' }}</td>
                            <td class="text-center">{{ $row['still_true'] }} / {{ $row['not_true'] }}</td>
                            <td class="text-center">
                                @if ($row['flags'] > 0)
                                    <span class="badge text-bg-warning">{{ $row['flags'] }}</span>
                                @else
                                    0
                                @endif
                            </td>
                            <td>
                                @php($cls = ['live' => 'success', 'hidden' => 'secondary', 'removed' => 'dark'][$row['status']] ?? 'light')
                                <span class="badge text-bg-{{ $cls }}">{{ ucfirst($row['status']) }}</span>
                                @if ($row['author_blocked'])
                                    <div><span class="badge text-bg-danger mt-1">Author blocked</span></div>
                                @endif
                            </td>
                            <td class="text-end" style="min-width: 15rem;">
                                <div class="d-flex flex-column gap-1 align-items-end">
                                    <div class="d-flex gap-1">
                                        @if ($row['flags'] > 0)
                                            <form method="POST" action="{{ route('community-reports.clear-flags', $row['id']) }}" class="d-inline">
                                                @csrf
                                                <button type="submit" class="btn btn-sm btn-outline-secondary">Clear flags</button>
                                            </form>
                                        @endif
                                        <form method="POST" action="{{ route('community-reports.destroy', $row['id']) }}" class="d-inline"
                                              data-confirm="Remove this post? It cannot be restored." data-confirm-action="Remove">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="btn btn-sm btn-outline-danger">Remove</button>
                                        </form>
                                    </div>
                                    @if ($row['can_block'])
                                        @if ($row['author_blocked'])
                                            <form method="POST" action="{{ route('community-reports.unblock', $row['id']) }}" class="d-inline">
                                                @csrf
                                                <button type="submit" class="btn btn-sm btn-outline-success">Unblock this report's author</button>
                                            </form>
                                        @else
                                            <form method="POST" action="{{ route('community-reports.block', $row['id']) }}" class="d-flex gap-1">
                                                @csrf
                                                <input type="text" name="reason" required maxlength="{{ \App\Support\CommunityReportRules::BLOCK_REASON_MAX }}"
                                                       class="form-control form-control-sm" placeholder="Reason" aria-label="Reason for blocking">
                                                <button type="submit" class="btn btn-sm btn-danger text-nowrap">Block author</button>
                                            </form>
                                        @endif
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="text-center text-muted py-4">No community reports to review.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
@endsection

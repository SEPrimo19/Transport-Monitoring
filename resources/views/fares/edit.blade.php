@extends('layouts.app')

@php $platform = $prefix === 'platform-fares'; @endphp
@section('title', 'Edit fare schedule')
@section('heading', 'Edit fare schedule')
@section($platform ? 'nav_platform_fares' : 'nav_fares', 'active')

@section('content')
    <div class="row">
        <div class="col-12 col-lg-9">
            <div class="card border-0 shadow-sm">
                <div class="card-body p-4">
                    <form method="POST" action="{{ route($prefix.'.update', $schedule->id) }}" novalidate>
                        @csrf
                        @method('PUT')
                        @include('fares._form')
                        <div class="d-flex gap-2 mt-3 form-actions">
                            <button type="submit" class="btn btn-primary"><i class="bi bi-check-lg me-1"></i>Save changes</button>
                            <a href="{{ route($prefix.'.index') }}" class="btn btn-light">Cancel</a>
                        </div>
                    </form>
                </div>
            </div>
            <div class="card border-0 shadow-sm mt-3">
                <div class="card-body small">
                    <div class="fw-semibold mb-1">Preview with the saved values (regular / discounted)</div>
                    @foreach ($schedule->preview() as $km => $p)
                        <div>{{ $km }} km: {{ $p['regular'] }} / {{ $p['discounted'] }}</div>
                    @endforeach
                </div>
            </div>
        </div>
    </div>
@endsection

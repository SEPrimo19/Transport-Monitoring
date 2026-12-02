@extends('layouts.app')

@section('title', 'Add fixed fare')
@section('heading', 'Add fixed fare')
@section('nav_fares', 'active')

@section('content')
    <div class="row">
        <div class="col-12 col-lg-9">
            <div class="card border-0 shadow-sm">
                <div class="card-body p-4">
                    <form method="POST" action="{{ route('fares.fixed.store') }}" novalidate>
                        @csrf
                        @include('fares.fixed._form')
                        <div class="d-flex gap-2 mt-3 form-actions">
                            <button type="submit" class="btn btn-primary"><i class="bi bi-check-lg me-1"></i>Save fixed fare</button>
                            <a href="{{ route('fares.index') }}" class="btn btn-light">Cancel</a>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
@endsection

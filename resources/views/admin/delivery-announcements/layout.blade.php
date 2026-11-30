@extends('shared.layouts.app')
@section('styles')
    <link rel="stylesheet" href="{{ asset('css/pages/export-delivery-plans.css') }}">
    <link rel="stylesheet" href="{{ asset('css/pages/delivery-announcements.css') }}?v={{ filemtime(public_path('css/pages/delivery-announcements.css')) }}">
    @yield('announcement-styles')
@endsection
@section('content')
<div class="delivery-plan-page announcement-page">
    @yield('announcement-content')
</div>
@endsection

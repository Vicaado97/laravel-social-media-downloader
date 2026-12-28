@extends('layout')
@section('title','Operator sign-in · '.\App\Models\ServiceSetting::settings()['name'])
@section('body','auth')
@push('head')
<link rel="stylesheet" href="/assets/admin.css">
@endpush
@section('content')
<main>
    <x-brand/>
    <form class="panel" action="{{ route('admin.login') }}" method="post">
        @csrf
        <div class="badge"><x-icon name="lock-keyhole"/></div>
        <h1>Admin sign in</h1>
        <p>Monitor downloads and service health.</p>
        @if($errors->any())<p role="alert" class="notice">{{ $errors->first() }}</p>@endif
        <label>Email address<input type="email" name="email" required autocomplete="username" value="{{ old('email') }}"></label>
        <label>Password<input type="password" name="password" required autocomplete="current-password"></label>
        <button class="primary button" type="submit">Sign in <x-icon name="arrow-right"/></button>
    </form>
    <a href="/"><x-icon name="arrow-left"/> Back to downloader</a>
</main>
@endsection

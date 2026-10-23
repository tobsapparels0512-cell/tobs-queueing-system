@extends('layouts.app')

@section('title', 'Admin login')

@section('content')
    <section class="narrow-card">
        <p class="eyebrow">Administration</p>
        <h1>Admin login</h1>
        <p class="muted">Enter the password configured as <code>ADMIN_PASSWORD</code>.</p>
        <form method="POST" action="{{ route('admin.login.store') }}" class="stack">
            @csrf
            <label for="password">Password</label>
            <input id="password" name="password" type="password" autocomplete="current-password" required autofocus>
            <button class="button primary" type="submit">Log in</button>
        </form>
    </section>
@endsection

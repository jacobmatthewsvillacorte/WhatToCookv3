<!DOCTYPE html>
<html lang="en">
<head>
    @include('admin.partials.head')
    <title>Admin login · WhatToCook</title>
</head>
<body>
    <main class="auth">
        <div class="card auth-card">
            <h1>Recipe Admin</h1>
            <p class="subheading">Sign in with an account that has been granted administrator access.</p>

            @if ($errors->any())
                <div class="notice notice--danger" role="alert">{{ $errors->first() }}</div>
            @endif

            <form method="POST" action="{{ route('admin.login.store') }}">
                @csrf
                <div class="field">
                    <label for="email">Email address</label>
                    <input id="email" name="email" type="email" value="{{ old('email') }}" autocomplete="email" required autofocus @if ($errors->has('email')) aria-invalid="true" @endif>
                </div>
                <div class="field">
                    <label for="password">Password</label>
                    <input id="password" name="password" type="password" autocomplete="current-password" required>
                </div>
                <label class="check"><input name="remember" type="checkbox" value="1"> Keep me signed in on this device</label>
                <button class="btn btn--block" type="submit">Sign in to admin</button>
            </form>

            <p class="help">This login is separate from the app session, but uses the same WhatToCook account.</p>
        </div>
    </main>
</body>
</html>

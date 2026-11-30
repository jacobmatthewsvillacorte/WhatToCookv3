<!DOCTYPE html>
<html lang="en">
<head>
    @include('admin.partials.head')
    <title>@yield('title', 'Admin') · WhatToCook</title>
    @stack('head')
</head>
<body>
    <a class="skip-link" href="#main">Skip to content</a>
    <header class="topbar">
        <div class="topbar-inner">
            <a class="brand" href="{{ route('admin.recipes.index') }}">WhatToCook <small>Admin</small></a>
            <nav class="topbar-nav" aria-label="Admin navigation">
                <a href="{{ route('admin.recipes.index') }}" @if (request()->routeIs('admin.recipes.*')) aria-current="page" @endif>Recipes</a>
                <a href="{{ route('admin.meal-plans.index') }}" @if (request()->routeIs('admin.meal-plans.*')) aria-current="page" @endif>Meal plans</a>
                <a href="{{ route('admin.nutrition.daily-plan') }}" @if (request()->routeIs('admin.nutrition.daily-plan*')) aria-current="page" @endif>Daily plan</a>
            </nav>
            <div class="topbar-actions">
                <span class="admin-name">{{ auth()->user()->name }}</span>
                <form method="POST" action="{{ route('admin.logout') }}">
                    @csrf
                    <button class="btn btn--plain btn--small" type="submit">Log out</button>
                </form>
            </div>
        </div>
    </header>

    <main class="container" id="main">
        @if (session('success'))
            <div class="notice notice--success" role="status"><span><strong>Done.</strong> {{ session('success') }}</span></div>
        @endif

        @if ($errors->any())
            <div class="notice notice--danger" role="alert">
                <span><strong>Please correct the highlighted fields.</strong></span>
            </div>
        @endif

        @yield('content')
    </main>

    @stack('scripts')
</body>
</html>

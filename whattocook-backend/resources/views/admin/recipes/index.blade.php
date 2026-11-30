@extends('admin.layout')

@section('title', 'Recipes')

@section('content')
    <div class="page-heading">
        <div>
            <h1>Recipe library</h1>
            <p class="subheading">Create and maintain the recipes shown in the WhatToCook app.</p>
        </div>
        <a class="btn" href="{{ route('admin.recipes.create') }}">+ Add recipe</a>
    </div>

    @unless ($usdaConfigured)
        <div class="notice notice--warning" role="status">
            <span><strong>USDA nutrition is not set up.</strong> Add <code>USDA_API_KEY</code> to the backend <code>.env</code> file to search and connect USDA foods. Recipes can still be saved without it.</span>
        </div>
    @endunless

    <section class="card health" aria-labelledby="health-title">
        <div class="health-head">
            <div>
                <h2 id="health-title">Library health</h2>
                <p class="subheading"><strong>{{ $counts['ready'] }} of {{ $counts['all'] }}</strong> recipes are ready: photo, description, times and nutrition all set.</p>
            </div>
            <progress class="health-bar" max="{{ max(1, $counts['all']) }}" value="{{ $counts['ready'] }}" aria-label="Recipes ready">{{ $counts['ready'] }} of {{ $counts['all'] }}</progress>
        </div>
        <ul class="health-tiles">
            @foreach (['photo' => 'No photo', 'nutrition' => 'Nutrition not connected', 'description' => 'No description'] as $key => $label)
                <li>
                    <a href="{{ route('admin.recipes.index', array_filter(['q' => $search, 'filter' => $key])) }}" @if ($filter === $key) aria-current="true" @endif>
                        <strong>{{ $counts[$key] }}</strong>
                        <span>{{ $label }}</span>
                    </a>
                </li>
            @endforeach
        </ul>
    </section>

    <section class="card">
        <nav class="chips" aria-label="Filter recipes">
            @foreach ($filters as $key => $label)
                <a class="chip" href="{{ route('admin.recipes.index', array_filter(['q' => $search, 'filter' => $key === 'all' ? null : $key])) }}" @if ($filter === $key) aria-current="true" @endif>
                    {{ $label }} <span class="chip-count">{{ $counts[$key] }}</span>
                </a>
            @endforeach
        </nav>

        <form method="GET" action="{{ route('admin.recipes.index') }}" class="search-bar" role="search">
            @if ($filter !== 'all') <input type="hidden" name="filter" value="{{ $filter }}"> @endif
            <div class="field">
                <label for="q">Search recipes</label>
                <input id="q" name="q" type="search" value="{{ $search }}" placeholder="Name, region, or meal type">
            </div>
            <div class="actions">
                <button class="btn" type="submit">Search</button>
                @if ($search !== '' || $filter !== 'all')
                    <a class="btn btn--secondary" href="{{ route('admin.recipes.index') }}">Clear</a>
                @endif
            </div>
        </form>

        <div class="table-wrap">
            <table class="stack-table" role="table">
                <thead role="rowgroup">
                    <tr role="row">
                        <th role="columnheader">Recipe</th>
                        <th role="columnheader">Meal type</th>
                        <th role="columnheader">Difficulty</th>
                        <th role="columnheader">Calories</th>
                        <th role="columnheader">Status</th>
                        <th role="columnheader"><span class="sr-only">Actions</span></th>
                    </tr>
                </thead>
                <tbody role="rowgroup">
                    @forelse ($recipes as $recipe)
                        @php
                            $report = $recipe->completeness_report;
                            $difficulty = $recipe->difficulty ?: 'easy';
                            $tone = ['easy' => 'success', 'medium' => 'warning', 'hard' => 'danger'][$difficulty] ?? '';
                            $nutrition = $report['nutrition'];
                        @endphp
                        <tr role="row">
                            <td role="cell" class="primary-cell">
                                <div class="recipe-cell">
                                    @if ($recipe->image_url)
                                        <img class="thumb" src="{{ $recipe->image_url }}" alt="" loading="lazy" width="48" height="48">
                                    @else
                                        <span class="thumb thumb--empty" aria-hidden="true"></span>
                                    @endif
                                    <span>
                                        <strong>{{ $recipe->name }}</strong>
                                        <small class="meta">{{ $recipe->region ?: 'No region' }} · {{ $recipe->ingredients_count }} ingredients</small>
                                    </span>
                                </div>
                            </td>
                            <td role="cell" data-label="Meal type">{{ $recipe->meal_type ?: '—' }}</td>
                            <td role="cell" data-label="Difficulty"><span class="badge {{ $tone ? 'badge--'.$tone : '' }}">{{ ucfirst($difficulty) }}</span></td>
                            <td role="cell" data-label="Calories">
                                @if ($recipe->calories !== null && (float) $recipe->calories > 0 && $nutrition['linked'] === 0)
                                    {{ round($recipe->calories) }} kcal <small class="meta">entered by hand</small>
                                @elseif ($recipe->calories !== null && $nutrition['status'] === 'complete')
                                    {{ round($recipe->calories) }} kcal
                                @elseif ($recipe->calories !== null && (float) $recipe->calories > 0)
                                    ~{{ round($recipe->calories) }} kcal <small class="meta">approximate: only some ingredients counted</small>
                                @else
                                    —
                                @endif
                            </td>
                            <td role="cell" data-label="Status" class="status-cell">
                                @if ($report['ready'])
                                    <span class="badge-list">
                                        <span class="badge badge--success">Ready</span>
                                        @if ($report['breakdown']['has_warnings']) <span class="badge badge--warning" title="Open the recipe to see which ingredient looks wrong">Check calories</span> @endif
                                    </span>
                                @else
                                    <span class="badge-list">
                                        @if (in_array('photo', $report['missing'], true)) <span class="badge badge--warning">No photo</span> @endif
                                        @if (in_array('description', $report['missing'], true)) <span class="badge badge--warning">No description</span> @endif
                                        @if (in_array('times', $report['missing'], true)) <span class="badge badge--warning">No times</span> @endif
                                        @if ($report['breakdown']['has_warnings']) <span class="badge badge--warning" title="Open the recipe to see which ingredient looks wrong">Check calories</span> @endif
                                        @if (in_array('nutrition', $report['missing'], true))
                                            @if ($nutrition['linked'] === 0)
                                                <span class="badge badge--danger" title="{{ $report['checks']['nutrition']['detail'] }}">USDA not connected</span>
                                            @elseif ($nutrition['linked'] === $nutrition['total'] && $nutrition['no_weight'] === 0)
                                                <span class="badge badge--warning" title="{{ $report['checks']['nutrition']['detail'] }}">All connected, some nutrients unknown</span>
                                            @else
                                                <span class="badge badge--warning" title="{{ $report['checks']['nutrition']['detail'] }}">USDA {{ $nutrition['linked'] }}/{{ $nutrition['total'] }} connected{{ $nutrition['no_weight'] > 0 ? ', needs weight' : '' }}</span>
                                            @endif
                                        @endif
                                    </span>
                                @endif
                            </td>
                            <td role="cell" class="actions-cell">
                                <div class="row-actions">
                                    <a class="btn btn--secondary btn--small" href="{{ route('admin.recipes.edit', $recipe) }}">{{ $report['ready'] ? 'Edit' : 'Fix' }}<span class="sr-only"> {{ $recipe->name }}</span></a>
                                    <form method="POST" action="{{ route('admin.recipes.destroy', $recipe) }}" onsubmit="return confirm({{ json_encode('Delete '.$recipe->name.'? This cannot be undone.') }});">
                                        @csrf
                                        @method('DELETE')
                                        <button class="btn btn--danger btn--small" type="submit">Delete<span class="sr-only"> {{ $recipe->name }}</span></button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr role="row"><td role="cell" class="empty" colspan="6">
                            @if ($filter !== 'all' || $search !== '')
                                No recipes match this view. <a href="{{ route('admin.recipes.index') }}">Show all recipes</a>.
                            @else
                                No recipes found. Add the first one with the button above.
                            @endif
                        </td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if ($recipes->hasPages())
            <nav class="pagination" aria-label="Recipe pages">
                <span>
                    @if ($recipes->onFirstPage()) Previous @else <a href="{{ $recipes->previousPageUrl() }}">← Previous</a> @endif
                </span>
                <span>Page {{ $recipes->currentPage() }} of {{ $recipes->lastPage() }}</span>
                <span>
                    @if ($recipes->hasMorePages()) <a href="{{ $recipes->nextPageUrl() }}">Next →</a> @else Next @endif
                </span>
            </nav>
        @endif
    </section>
@endsection

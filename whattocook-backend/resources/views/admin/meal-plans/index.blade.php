@extends('admin.layout')

@section('title', 'Meal plans')

@section('content')
    <div class="page-heading">
        <div>
            <h1>Meal plans</h1>
            <p class="subheading">View stored meal plan records created by the app and their status.</p>
        </div>
    </div>

    <section class="card">
        <form method="GET" action="{{ route('admin.meal-plans.index') }}" class="search-bar" role="search">
            <div class="field">
                <label for="q">Search meal plans</label>
                <input id="q" name="q" type="search" value="{{ $search }}" placeholder="Recipe, date, meal type, or status">
            </div>
            <div class="actions">
                <button class="btn" type="submit">Search</button>
                @if ($search !== '')
                    <a class="btn btn--secondary" href="{{ route('admin.meal-plans.index') }}">Clear</a>
                @endif
            </div>
        </form>

        <div class="table-wrap">
            <table class="stack-table" role="table">
                <thead role="rowgroup">
                    <tr role="row">
                        <th role="columnheader">Recipe</th>
                        <th role="columnheader">Date</th>
                        <th role="columnheader">Meal type</th>
                        <th role="columnheader">Servings</th>
                        <th role="columnheader">Status</th>
                        <th role="columnheader">Family</th>
                    </tr>
                </thead>
                <tbody role="rowgroup">
                    @forelse ($mealPlans as $mealPlan)
                        @php
                            $status = (string) ($mealPlan->status ?? 'scheduled');
                            $tone = ['completed' => 'success', 'cooked' => 'success', 'skipped' => 'warning', 'cancelled' => 'danger'][strtolower($status)] ?? '';
                        @endphp
                        <tr role="row">
                            <td role="cell" class="primary-cell"><strong>{{ $mealPlan->recipe?->name ?? 'Unknown recipe' }}</strong></td>
                            <td role="cell" data-label="Date">{{ $mealPlan->planned_date?->toDateString() ?? '—' }}</td>
                            <td role="cell" data-label="Meal type">{{ $mealPlan->meal_type ?: '—' }}</td>
                            <td role="cell" data-label="Servings">{{ $mealPlan->servings ?? '—' }}</td>
                            <td role="cell" data-label="Status"><span class="badge {{ $tone ? 'badge--'.$tone : '' }}">{{ ucfirst($status) }}</span></td>
                            <td role="cell" data-label="Family">{{ $mealPlan->family ? $mealPlan->family->name : ($mealPlan->user?->name ?? 'Personal') }}</td>
                        </tr>
                    @empty
                        <tr role="row"><td role="cell" class="empty" colspan="6">No meal plans found in storage.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if ($mealPlans->hasPages())
            <nav class="pagination" aria-label="Meal plan pages">
                <span>
                    @if ($mealPlans->onFirstPage()) Previous @else <a href="{{ $mealPlans->previousPageUrl() }}">← Previous</a> @endif
                </span>
                <span>Page {{ $mealPlans->currentPage() }} of {{ $mealPlans->lastPage() }}</span>
                <span>
                    @if ($mealPlans->hasMorePages()) <a href="{{ $mealPlans->nextPageUrl() }}">Next →</a> @else Next @endif
                </span>
            </nav>
        @endif
    </section>
@endsection

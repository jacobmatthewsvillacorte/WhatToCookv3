@php
    $nutrition = $report['nutrition'];
    $jump = ['photo' => '#image_file', 'description' => '#description', 'times' => '#prep_time', 'nutrition' => '#ingredientRows'];
    $statusWords = ['complete' => 'Complete', 'partial' => 'Partial: some nutrient values are unknown', 'incomplete' => 'Incomplete: not every ingredient is connected'];
@endphp
<section class="card status-panel" aria-labelledby="status-title">
    <div class="health-head">
        <div>
            <h2 id="status-title">Recipe status</h2>
            <p class="subheading">
                @if ($report['ready'] && $report['breakdown']['has_warnings'])
                    Everything is filled in, but some calorie numbers look wrong. See "Where the calories come from" below.
                @elseif ($report['ready'])
                    Everything is filled in. This recipe is ready.
                @else
                    {{ count($report['missing']) }} {{ count($report['missing']) === 1 ? 'thing is' : 'things are' }} still missing.
                @endif
            </p>
        </div>
        <span class="badge {{ $report['ready'] ? 'badge--success' : 'badge--warning' }}">{{ $report['ready'] ? 'Ready' : 'Needs attention' }}</span>
    </div>

    <ul class="check-list">
        @foreach ($report['checks'] as $key => $check)
            <li>
                <span class="badge {{ $check['ok'] ? 'badge--success' : 'badge--warning' }}">{{ $check['ok'] ? 'Done' : 'Missing' }}</span>
                <span><strong>{{ $check['label'] }}</strong> <span class="meta">{{ $check['detail'] }}</span></span>
                @unless ($check['ok'])
                    <a class="btn btn--secondary btn--small" href="{{ $jump[$key] }}">Go to field</a>
                @endunless
            </li>
        @endforeach
    </ul>

    <div class="saved-nutrition">
        <h3>Saved nutrition per serving</h3>
        @if ($nutrition['total'] === 0 || $nutrition['linked'] === 0)
            <p class="subheading">Nothing is calculated yet: no ingredient is connected to a USDA food record.</p>
        @else
            <div class="nutrition-preview">
                <div><span>Calories</span><strong>{{ round($nutrition['per_serving']['calories']) }}</strong><small> kcal</small></div>
                <div><span>Protein</span><strong>{{ round($nutrition['per_serving']['protein'], 1) }}</strong><small> g</small></div>
                <div><span>Carbs</span><strong>{{ round($nutrition['per_serving']['carbs'], 1) }}</strong><small> g</small></div>
                <div><span>Fat</span><strong>{{ round($nutrition['per_serving']['fat'], 1) }}</strong><small> g</small></div>
            </div>
            <p class="nutrition-preview-status">{{ $statusWords[$nutrition['status']] ?? $nutrition['status'] }}. {{ $nutrition['linked'] }} of {{ $nutrition['total'] }} ingredients are connected. Calculated on the server from the saved recipe; the live preview further down updates as you edit.</p>
        @endif
    </div>

    @php $breakdown = $report['breakdown']; @endphp
    @if (count($breakdown['rows']) > 0)
        <div class="breakdown">
            <h3>Where the calories come from</h3>
            <p class="subheading">The server adds up each ingredient's USDA calories. If one line looks wrong, open that ingredient and choose a better USDA food.</p>
            @if ($breakdown['recipe_warning'])
                <div class="notice notice--warning" role="status"><span><strong>Check this.</strong> {{ $breakdown['recipe_warning'] }}</span></div>
            @endif
            <ul class="breakdown-list">
                @foreach ($breakdown['rows'] as $row)
                    <li>
                        <div class="breakdown-main">
                            <span><strong>{{ $row['name'] }}</strong> <span class="meta">{{ $row['food'] }}, {{ rtrim(rtrim(number_format($row['grams'], 1), '0'), '.') }} g, {{ round($row['kcal_per_100g']) }} kcal per 100 g</span></span>
                            <span class="breakdown-kcal">{{ number_format(round($row['kcal'])) }} kcal · {{ round($row['share'] * 100) }}%</span>
                        </div>
                        <progress class="health-bar" max="100" value="{{ round($row['share'] * 100) }}" aria-label="Share of calories: {{ $row['name'] }}">{{ round($row['share'] * 100) }}%</progress>
                        @foreach ($row['warnings'] as $warning)
                            <p class="breakdown-warning"><span class="badge badge--warning">Check this match</span> {{ $warning }}</p>
                        @endforeach
                    </li>
                @endforeach
            </ul>
        </div>
    @endif
</section>

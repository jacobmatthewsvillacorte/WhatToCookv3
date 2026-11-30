@extends('admin.layout')

@section('title', 'Daily plan')

@section('content')
<div class="page-heading">
    <div>
        <h1>Daily Serving Plan</h1>
        <p class="subheading">Estimate a daily calorie and macro target, then explore servings by food group.</p>
    </div>
</div>
<form id="daily-plan-form" class="stack">
    @csrf
    <section class="card">
        <h2>About the person</h2>
        <div class="field-grid three">
            <div class="field full">
                <label for="profile_id">Saved household profile</label>
                <select id="profile_id" name="profile_id"><option value="">Enter details below</option>@foreach($profiles as $profile)<option value="{{ $profile->id }}">{{ $profile->name }}</option>@endforeach</select>
            </div>
            <div class="field"><label for="age">Age</label><input id="age" name="age" type="number" min="18" max="120"></div>
            <div class="field"><label for="sex">Sex</label><select id="sex" name="sex"><option value="female">Female</option><option value="male">Male</option></select></div>
            <div class="field"><label for="weight_kg">Weight (kg)</label><input id="weight_kg" name="weight_kg" type="number" step="0.1"></div>
            <div class="field"><label for="height_cm">Height (cm)</label><input id="height_cm" name="height_cm" type="number" step="0.1"></div>
            <div class="field"><label for="activity_level">Activity</label><select id="activity_level" name="activity_level"><option value="sedentary">Sedentary</option><option value="light">Light</option><option value="moderate" selected>Moderate</option><option value="active">Active</option><option value="very_active">Very active</option></select></div>
            <div class="field"><label for="goal">Goal</label><select id="goal" name="goal"><option value="maintain">Maintain</option><option value="weight_loss">Weight loss</option><option value="weight_gain">Weight gain</option></select></div>
            <div class="field full"><label for="health_conditions">Health conditions</label><input id="health_conditions" name="health_conditions" placeholder="e.g. diabetic"></div>
        </div>
    </section>

    <section class="card">
        <h2>Food per group <span class="help">(optional)</span></h2>
        <div class="stack">
        @foreach(['rice_staple' => 'Rice / staple', 'ulam_protein' => 'Ulam / protein', 'fruit' => 'Fruit', 'vegetable' => 'Vegetable'] as $key => $label)
            <fieldset data-group="{{ $key }}" class="food-group"><legend>{{ $label }}</legend>
                <div class="search-bar">
                    <div class="field"><label for="query-{{ $key }}">Search USDA food</label><input id="query-{{ $key }}" data-query placeholder="Search USDA food"></div>
                    <button class="btn btn--secondary" type="button" data-search>Search USDA</button>
                </div>
                <div data-results class="nutrition-results" aria-live="polite"></div>
                <input type="hidden" name="foods[{{ $key }}][fdc_id]" data-fdc>
                <div class="field"><label for="serving-{{ $key }}">Serving size (g)</label><input id="serving-{{ $key }}" name="foods[{{ $key }}][serving_size_g]" type="number" value="{{ $key === 'rice_staple' ? 150 : ($key === 'ulam_protein' ? 100 : 80) }}" min="1"></div>
            </fieldset>
        @endforeach
        </div>
    </section>

    <div class="actions"><button class="btn" type="submit">Calculate plan</button></div>
</form>
<pre id="plan-result" class="result" aria-live="polite"></pre>
<script>
(() => {
    const form = document.querySelector('#daily-plan-form'), output = document.querySelector('#plan-result');
    form.addEventListener('click', async event => {
        const button = event.target.closest('[data-search]'); if (!button) return;
        const row = button.closest('fieldset'), query = row.querySelector('[data-query]').value.trim(), results = row.querySelector('[data-results]');
        if (query.length < 2) { results.textContent = 'Enter at least two characters.'; return; }
        try {
            const response = await fetch(`{{ route('admin.nutrition.search') }}?query=${encodeURIComponent(query)}`, {headers:{Accept:'application/json'}});
            const isJson = response.headers.get('content-type')?.includes('application/json'), data = isJson ? await response.json() : null;
            if (!response.ok) throw new Error(data?.message || (response.status === 503 ? 'USDA search is unavailable. Check the backend USDA_API_KEY configuration.' : `USDA search failed (HTTP ${response.status}).`));
            if (!data) throw new Error('USDA search returned an unexpected response.');
            results.replaceChildren(...data.foods.map(food => { const choice = document.createElement('button'); choice.type = 'button'; choice.className = 'nutrition-result'; choice.textContent = `${food.description} (FDC ${food.fdc_id})`; choice.onclick = () => { row.querySelector('[data-fdc]').value = food.fdc_id; results.textContent = `Selected ${food.description}`; }; return choice; }));
            if (!data.foods.length) results.textContent = 'No results found.';
        } catch (error) { results.textContent = error.message; }
    });
    form.addEventListener('submit', async event => {
        event.preventDefault(); output.textContent = 'Calculating…';
        try { const response = await fetch('{{ route('admin.nutrition.daily-plan.calculate') }}', {method:'POST', headers:{'Accept':'application/json','X-CSRF-TOKEN':form.querySelector('[name=_token]').value}, body:new FormData(form)}); const data = await response.json(); if (!response.ok) throw new Error(data.message || 'Could not calculate plan.'); output.textContent = JSON.stringify(data, null, 2); }
        catch (error) { output.textContent = error.message; }
    });
})();
</script>
@endsection

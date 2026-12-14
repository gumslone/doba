@php
    $label = 'block text-xs text-neutral-500';
    $field = 'mt-1 rounded border border-neutral-300 px-2 py-1.5 text-sm';
@endphp
<div>
    <label for="season-name" class="{{ $label }}">{{ __('admin.name') }}</label>
    <input id="season-name" name="name" required maxlength="120" value="{{ old('name', $season?->name) }}" class="{{ $field }} w-52">
</div>
<div>
    <label for="season-starts" class="{{ $label }}">{{ __('admin.season_first_night') }}</label>
    <input id="season-starts" type="date" name="starts_on" required value="{{ old('starts_on', $season?->starts_on?->toDateString()) }}" class="{{ $field }}">
</div>
<div>
    <label for="season-ends" class="{{ $label }}">{{ __('admin.season_last_night') }}</label>
    <input id="season-ends" type="date" name="ends_on" required value="{{ old('ends_on', $season?->ends_on?->toDateString()) }}" class="{{ $field }}">
</div>
<div>
    <label for="season-priority" class="{{ $label }}">{{ __('admin.season_priority') }}</label>
    <input id="season-priority" type="number" name="priority" min="0" max="65535" value="{{ old('priority', $season?->priority ?? 0) }}" class="{{ $field }} w-20">
</div>

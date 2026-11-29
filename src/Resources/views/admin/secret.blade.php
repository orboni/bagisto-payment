@php
    $isKey = $field->getName() === 'secret_key';
    $saved = ($isKey ? \Orboni\Bagisto\Settings::secretKey() : \Orboni\Bagisto\Settings::webhookSecret()) !== '';
    $placeholder = $saved
        ? trans('orboni::app.admin.saved')
        : ($isKey ? 'sk_test_… / sk_live_…' : 'whsec_…');
    $id = 'orboni_'.$field->getName();
@endphp

<div class="mb-4">
    <label for="{{ $id }}" class="mb-1.5 flex items-center gap-1 text-xs font-medium text-gray-800 dark:text-white">
        {{ trans($field->getTitle()) }}
    </label>

    {{-- A saved secret is never printed: left empty, it stays as it is. --}}
    <input
        type="password"
        id="{{ $id }}"
        name="{{ $field->getNameField() }}"
        value=""
        autocomplete="new-password"
        spellcheck="false"
        placeholder="{{ $placeholder }}"
        class="w-full rounded-md border px-3 py-2.5 text-sm text-gray-600 transition-all hover:border-gray-400 focus:border-gray-400 dark:border-gray-800 dark:bg-gray-900 dark:text-gray-300 dark:hover:border-gray-400 dark:focus:border-gray-400"
    >

    <p class="mt-1 block text-xs italic leading-5 text-gray-600 dark:text-gray-300">
        {{ trans($isKey ? 'orboni::app.admin.secret-key-info' : 'orboni::app.admin.webhook-secret-info') }}
    </p>

    @error($field->getNameKey())
        <p class="mt-1 text-xs italic text-red-600">{{ $message }}</p>
    @enderror
</div>

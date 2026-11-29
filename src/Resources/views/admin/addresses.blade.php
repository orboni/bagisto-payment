@unless (\Orboni\Bagisto\Settings::supported())
    <p class="mb-4 text-sm font-medium text-red-600">
        @lang('orboni::app.admin.unsupported', ['needed' => \Orboni\Bagisto\Settings::BAGISTO_MIN, 'version' => core()->version()])
    </p>
@endunless

<div class="mb-4">
    <p class="mb-1.5 text-xs font-medium text-gray-800 dark:text-white">
        @lang('orboni::app.admin.webhook-address')
    </p>

    <code class="block select-all break-all rounded-md border border-gray-200 bg-gray-50 px-3 py-2.5 text-sm text-gray-700 dark:border-gray-800 dark:bg-gray-950 dark:text-gray-300">{{ route('orboni.webhook') }}</code>

    <p class="mt-1 block text-xs italic leading-5 text-gray-600 dark:text-gray-300">
        @lang('orboni::app.admin.webhook-address-info')
    </p>
</div>

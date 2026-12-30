<details data-admin-regions class="relative text-sm text-gray-700 dark:text-gray-200">
    <summary
        aria-label="@lang('admin::regional.scope')"
        class="flex cursor-pointer items-center rounded-md hover:bg-gray-100 dark:hover:bg-gray-950"
        style="padding:5px 6px;gap:4px;list-style:none;white-space:nowrap;font-size:13px"
    >
        <span aria-hidden="true" style="width:6px;height:6px;border-radius:50%;background:#159568"></span>
        <span>{{ trans('admin::regional.'.$context['current']) }}</span>
        <span aria-hidden="true" style="font-size:10px">▾</span>
    </summary>

    <div
        class="absolute rounded-lg border bg-white shadow-lg dark:border-gray-800 dark:bg-gray-900"
        style="top:calc(100% + 12px);right:-64px;width:min(248px,70vw);padding:14px;max-height:55vh;overflow:auto"
    >
        <p class="font-semibold">@lang('admin::regional.scope')</p>
        @foreach ($context['markets'] as $zone => $markets)
            <div style="margin-top:12px">
                <span>{{ trans('admin::regional.'.$zone) }}</span>
                @if ($zone === $context['current'])
                    <span class="text-xs text-gray-500">@lang('admin::regional.current')</span>
                @endif
                <p class="text-xs text-gray-600 dark:text-gray-400" style="margin-top:4px;overflow-wrap:anywhere">
                    {{ implode(' · ', $markets) }}
                </p>
            </div>
        @endforeach
        @if (! empty($context['destinations']))
            @include('admin::regional.switch', ['destinations' => $context['destinations'], 'scope' => $context['scope']])
        @endif
        @if (! empty($context['listingDesk']))
            @include('admin::regional.listings', ['listingDesk' => $context['listingDesk'], 'scope' => $context['scope']])
        @endif
        @if (! empty($context['partnerDesk']))
            @include('admin::regional.partners', ['partnerDesk' => $context['partnerDesk'], 'scope' => $context['scope']])
        @endif
        @if (! empty($context['catalogDesk']))
            @include('admin::regional.masters', ['catalogDesk' => $context['catalogDesk'], 'scope' => $context['scope']])
        @endif
        @if (! empty($context['controls']))
            @include('admin::regional.policies', ['controls' => $context['controls'], 'scope' => $context['scope']])
        @endif
        @if (! empty($context['manage']))
            @include('admin::regional.grants', ['manage' => $context['manage'], 'scope' => $context['scope']])
        @endif
    </div>
</details>

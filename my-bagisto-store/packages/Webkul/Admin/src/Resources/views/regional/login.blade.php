<x-admin::layouts.anonymous>
    <x-slot:title>@lang('admin::regional.login')</x-slot>

    <main class="flex min-h-screen items-center justify-center px-4" v-pre>
        <form method="post" action="{{ route('admin.regional.authenticate') }}"
            class="box-shadow flex w-full flex-col gap-4 rounded-lg bg-white p-6" style="max-width:400px">
            @csrf
            <img src="{{ bagisto_asset('images/logo.svg') }}" class="h-10 w-auto self-start" alt="SUMMON MECHA">
            <h1 class="text-xl font-bold text-gray-800">@lang('admin::regional.login')</h1>
            @if ($failed)
                <p role="alert" class="text-sm text-red-600">@lang('admin::regional.denied')</p>
            @endif
            <label class="flex flex-col gap-1 text-sm">
                @lang('admin::regional.email')
                <input type="email" name="email" class="rounded-md border p-2" required autocomplete="username" maxlength="254">
            </label>
            <label class="flex flex-col gap-1 text-sm">
                @lang('admin::regional.password')
                <input type="password" name="password" class="rounded-md border p-2" required autocomplete="current-password" maxlength="512">
            </label>
            <button class="primary-button justify-center" type="submit">@lang('admin::regional.signin')</button>
        </form>
    </main>
</x-admin::layouts.anonymous>

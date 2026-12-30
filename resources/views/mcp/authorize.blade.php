{{-- موافقة الموظف على ربط برنامج ذكاء اصطناعي بحسابه (AppServiceProvider: Passport::authorizationView) --}}
@php($canConnect = $user->can(App\Mcp\Access::CONNECT))
@php($canWrite = $user->can(App\Mcp\Access::WRITE))
<x-guest-layout>
    <x-authentication-card>
        <x-slot name="logo">
            <x-authentication-card-logo />
        </x-slot>

        <div dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}">
            <h1 class="text-lg font-semibold text-gray-900">{{ __('Connect :name to your account', ['name' => $client->name]) }}</h1>

            <p class="mt-2 text-sm text-gray-600">{{ __('You are signed in as :name', ['name' => $user->name]) }} <bdi>({{ $user->email }})</bdi></p>

            @if ($canConnect)
                <p class="mt-4 text-sm text-gray-600">{{ __(':name will only reach what your permissions allow in the system.', ['name' => $client->name]) }}</p>

                <fieldset class="mt-4 space-y-3">
                    <legend class="text-sm font-medium text-gray-900">{{ __('What can it do?') }}</legend>
                    <label class="flex items-start gap-2 text-sm text-gray-700">
                        <input type="radio" name="access" value="read" form="approve" class="mt-1" checked>
                        <span><strong>{{ __('Read only') }}</strong><br><span class="font-normal text-gray-600">{{ __('It answers questions and changes nothing.') }}</span></span>
                    </label>
                    <label @class(['flex items-start gap-2 text-sm text-gray-700', 'opacity-50' => ! $canWrite])>
                        <input type="radio" name="access" value="write" form="approve" class="mt-1" @disabled(! $canWrite)>
                        <span><strong>{{ __('Read and write') }}</strong><br><span class="font-normal text-gray-600">{{ $canWrite
                            ? __('It also adds, edits and deletes what your permissions allow, after showing you the change and asking you.')
                            : __('Your account does not have permission to let AI programs make changes. Ask the administrator for it.') }}</span></span>
                    </label>
                </fieldset>
                <p class="mt-4 text-sm text-gray-600">{{ __('You will return to: :host', ['host' => parse_url((string) $request->query('redirect_uri', $client->redirect_uris[0] ?? ''), PHP_URL_HOST)]) }}</p>
                <p class="mt-1 text-sm text-gray-600">{{ __('Approve only if you started this connection yourself.') }}</p>
            @else
                <p class="mt-4 text-sm text-red-600">{{ __('Your account does not have permission to connect AI programs. Ask the administrator for it.') }}</p>
            @endif

            <div class="flex items-center gap-4 mt-6">
                @if ($canConnect)
                    <form id="approve" method="POST" action="{{ route('passport.authorizations.approve') }}">
                        @csrf
                        <input type="hidden" name="auth_token" value="{{ $authToken }}">
                        <x-button>{{ __('Approve connection') }}</x-button>
                    </form>
                @endif

                <form method="POST" action="{{ route('passport.authorizations.deny') }}">
                    @csrf
                    @method('DELETE')
                    <input type="hidden" name="auth_token" value="{{ $authToken }}">
                    <x-secondary-button type="submit">{{ __('Cancel') }}</x-secondary-button>
                </form>
            </div>
        </div>
    </x-authentication-card>
</x-guest-layout>

<section class="border-b border-gray-200 px-6 py-4 dark:border-white/10">
    <h2 class="text-sm font-semibold">{{ __('members.pending_invitations') }}</h2>

    <ul class="mt-2 divide-y divide-gray-200 dark:divide-white/10">
        @for ($number = 1; $number <= $count; $number++)
            <li class="flex items-center justify-between gap-4 py-2 text-sm">
                <span class="font-medium">ID#{{ $number }}</span>
                <x-filament::badge color="warning" icon="heroicon-m-clock">
                    {{ __('members.invite_pending') }}
                </x-filament::badge>
            </li>
        @endfor
    </ul>
</section>

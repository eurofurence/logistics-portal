<ul class="divide-y divide-gray-200 text-sm dark:divide-white/10">
    @forelse ($emails as $email)
        <li class="flex flex-wrap items-center gap-x-4 gap-y-2 py-2">
            <span class="font-medium">ID#{{ $loop->iteration }}</span>
            <span class="min-w-0 flex-1 break-all">{{ $email }}</span>
            <x-filament::badge color="warning" icon="heroicon-m-clock">
                {{ __('members.invite_pending') }}
            </x-filament::badge>
        </li>
    @empty
        <li>{{ __('members.no_pending_invitations') }}</li>
    @endforelse
</ul>

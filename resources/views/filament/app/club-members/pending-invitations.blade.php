<ul class="divide-y divide-gray-200 text-sm dark:divide-white/10">
    @forelse ($invitations as $invitation)
        <li class="flex flex-wrap items-center gap-x-4 gap-y-2 py-2">
            <span class="font-medium">ID#{{ $loop->iteration }}</span>
            <span class="min-w-0 flex-1">
                <span class="block break-all">{{ $invitation['email'] }}</span>
                <time datetime="{{ $invitation['sent_at']->toIso8601String() }}" class="block text-xs text-gray-500 dark:text-gray-400">
                    {{ __('members.invitation_sent_at', ['datetime' => \App\Services\ApplicationTime::local($invitation['sent_at'])->format('d.m.Y H:i')]) }}
                </time>
            </span>
            <x-filament::badge color="warning" icon="heroicon-m-clock">
                {{ __('members.invite_pending') }}
            </x-filament::badge>
            {{ ($action->getModalAction('revokeInvitation'))(['email' => $invitation['email'], 'version' => $invitation['version']]) }}
        </li>
    @empty
        <li>{{ __('members.no_pending_invitations') }}</li>
    @endforelse
</ul>

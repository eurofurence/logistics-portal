<div class="fi-sc fi-sc-has-gap" x-data="{
    options: null,
    busy: false,
    error: '',
    async registerPasskey(wire) {
        if (this.busy) return;

        this.error = '';
        if (!window.isSecureContext || !window.PublicKeyCredential || typeof window.startRegistration !== 'function') {
            this.error = @js(__('member-portal.ui.security.passkeys_unavailable'));
            return;
        }

        this.busy = true;
        try {
            if (!this.options) {
                this.options = await wire.preparePasskeyRegistration();
                if (!this.options || navigator.userActivation?.isActive === false) return;
            }

            const passkey = await window.startRegistration({ optionsJSON: this.options });
            this.options = null;
            await wire.storePasskey(JSON.stringify(passkey));
        } catch (error) {
            if (error.name !== 'NotAllowedError') this.options = null;
            this.error = @js(__('member-portal.ui.security.passkey_registration_failed'));
        } finally {
            this.busy = false;
        }
    },
}">
    <form x-on:submit.prevent="registerPasskey($wire)" class="fi-sc fi-sc-has-gap">
        <div class="fi-fo-field">
            <label for="passkey-name" class="fi-fo-field-label-content">{{ __('filament-passkeys::passkeys.name') }}</label>
            <x-filament::input.wrapper :valid="! $errors->has('name')">
                <x-filament::input id="passkey-name" type="text" wire:model="name" :placeholder="__('settings.passkey_placeholder')" autocomplete="off" required maxlength="255" x-on:input="options = null" x-bind:readonly="busy" />
            </x-filament::input.wrapper>
            @error('name')
                <p class="fi-fo-field-wrp-error-message" role="alert">{{ $message }}</p>
            @enderror
        </div>
        <div class="mt-4 mb-4">
            <x-filament::button type="submit" icon="heroicon-o-plus" x-bind:disabled="busy">
                <span x-text="options ? @js(__('member-portal.ui.security.open_passkey_prompt')) : @js(__('settings.add_passkey'))">{{ __('settings.add_passkey') }}</span>
            </x-filament::button>
            <p x-cloak x-show="busy" role="status">{{ __('member-portal.ui.security.passkey_registration_busy') }}</p>
            <p x-cloak x-show="error" x-text="error" class="fi-fo-field-wrp-error-message" role="alert"></p>
        </div>
    </form>

    @forelse ($passkeys as $passkey)
        <x-filament::section :heading="$passkey->name" icon="heroicon-o-key" compact secondary wire:key="passkey-{{ $passkey->id }}">
            <x-slot name="description">
                {{ __('passkeys::passkeys.last_used') }}: {{ $passkey->last_used_at?->diffForHumans() ?? __('passkeys::passkeys.not_used_yet') }}
            </x-slot>
            <x-slot name="afterHeader">{{ ($this->deleteAction)(['passkey' => $passkey->id]) }}</x-slot>
        </x-filament::section>
    @empty
        <x-filament::section icon="heroicon-o-device-phone-mobile" compact secondary>
            <x-slot name="heading">{{ __('settings.empty_passkeys') }}</x-slot>
            <x-slot name="description">{{ __('settings.empty_passkeys_description') }}</x-slot>
        </x-filament::section>
    @endforelse

    <x-filament-actions::modals />
</div>

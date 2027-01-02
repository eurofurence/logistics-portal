<style>
    .role-permissions-list.fi-fo-checkbox-list-options {
        max-height: min(60vh, 36rem);
        overflow: auto;
        gap: 0.5rem;
        padding: 0.5rem;
        border: 1px solid var(--gray-200);
        border-radius: 0.5rem;
        background: var(--gray-50);
    }

    .role-permissions-list .fi-fo-checkbox-list-option {
        height: 100%;
        padding: 0.5rem 0.75rem;
        border-radius: 0.375rem;
        cursor: pointer;
    }

    .role-permissions-list .fi-fo-checkbox-list-option:hover {
        background: var(--gray-100);
    }

    .role-permissions-list .fi-fo-checkbox-list-option:has(.fi-checkbox-input:checked) {
        background: var(--primary-50);
    }

    .dark .role-permissions-list.fi-fo-checkbox-list-options {
        border-color: rgb(255 255 255 / 10%);
        background: rgb(255 255 255 / 5%);
    }

    .dark .role-permissions-list .fi-fo-checkbox-list-option:hover {
        background: rgb(255 255 255 / 10%);
    }

    .dark .role-permissions-list .fi-fo-checkbox-list-option:has(.fi-checkbox-input:checked) {
        background: color-mix(in oklab, var(--primary-500) 15%, transparent);
    }
</style>

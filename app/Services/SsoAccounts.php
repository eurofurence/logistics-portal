<?php

namespace App\Services;

use App\Models\Department;
use App\Models\IdpRankSync;
use App\Models\Role;
use App\Models\SsoIdentity;
use App\Models\SsoProvider;
use App\Models\User;
use App\Models\Whitelist;
use App\Settings\LoginSettings;
use Filament\Panel;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

class SsoAccounts
{
    public function resolve(SsoProvider $provider, array $claims, ?User $linkTo = null, ?Panel $panel = null): User
    {
        $subjectHash = hash('sha256', $claims['sub']);
        $externalId = $claims['external_id'] ?? null;
        $name = $claims['name'] ?? null;
        $profile = [
            'external_id' => is_string($externalId) || is_int($externalId) ? Str::limit(trim((string) $externalId), 1024, '') : null,
            'email' => $claims['email'],
            'name' => is_string($name) ? Str::limit(trim($name), 255, '') : null,
            'avatar' => ProfileImageUrl::normalize($claims['avatar'] ?? null),
            'groups' => $this->profileGroups($claims['mapped_groups'] ?? []),
        ];

        try {
            return DB::transaction(function () use ($provider, $claims, $linkTo, $subjectHash, $panel, $profile): User {
                $currentProvider = SsoProvider::query()->lockForUpdate()->findOrFail($provider->id);

                if (! $currentProvider->enabled || $currentProvider->revision !== $provider->revision) {
                    throw new SsoException('expired');
                }

                $connection = $provider->identities()->where('subject_hash', $subjectHash)->first();

                if ($linkTo) {
                    $user = User::query()->lockForUpdate()->findOrFail($linkTo->id);
                    $this->ensureAllowed($user);

                    if ($connection?->user_id === $user->id) {
                        $connection->update(['profile' => $profile]);

                        return $user;
                    }

                    if ($connection || $provider->identities()->where('user_id', $user->id)->exists()) {
                        throw new SsoException('linked');
                    }

                    $this->connect($provider, $user, $subjectHash, $claims['sub'], $profile);

                    return $user;
                }

                $user = $connection?->user()->lockForUpdate()->first();
                $email = $claims['email'];

                if ($user?->trashed()) {
                    throw new SsoException('account_deleted', 403);
                }

                if ($user?->locked) {
                    throw new SsoException('account_locked', 403);
                }

                if ((! $user || $provider->isIdentity()) && User::withTrashed()->where('email', $email)
                    ->when($user, fn ($query) => $query->whereKeyNot($user->id))->exists()) {
                    throw new SsoException('existing_account');
                }

                if ($user && $provider->isIdentity() && $user->email !== $email) {
                    Whitelist::query()->where('email', $user->email)->update(['email' => $email]);
                }

                $this->ensureWhitelist($provider->isIdentity() ? $email : ($user?->email ?? $email), $provider->isIdentity());

                if (! $user) {
                    $user = new User;
                    $user->email = $email;
                    $user->name = $this->availableName($claims['name'] ?? null, $email);
                    $user->email_verified_at = ($claims['email_verified'] ?? false) ? now() : null;
                    $user->save();
                    $this->connect($provider, $user, $subjectHash, $claims['sub'], $profile);
                } else {
                    $connection->update(['profile' => $profile]);
                }

                if ($provider->isIdentity()) {
                    $this->syncIdentityProfile($user, $claims);
                }

                if ($panel && ! $user->canAccessPanel($panel)) {
                    throw new SsoException('panel', 403);
                }

                return $user;
            }, 3);
        } catch (UniqueConstraintViolationException) {
            throw new SsoException($linkTo ? 'linked' : 'existing_account');
        }
    }

    public function ensureAllowed(User $user): void
    {
        if ($user->trashed() || $user->locked) {
            throw new SsoException('account_locked', 403);
        }

        $this->ensureWhitelist($user->email);
    }

    public function canUnlink(User $user, SsoIdentity $connection): bool
    {
        return filled($user->password)
            || (app(LoginSettings::class)->passkeys_enabled && $user->passkeys()->exists())
            || SsoIdentity::query()->where('user_id', $user->id)->whereKeyNot($connection->id)
                ->whereHas('provider', fn ($query) => $query->where('enabled', true))->exists();
    }

    public function unlink(User $owner, int $connectionId, ?User $administrator = null): void
    {
        $providerId = $owner->ssoIdentities()->findOrFail($connectionId)->sso_provider_id;

        DB::transaction(function () use ($owner, $connectionId, $providerId, $administrator): void {
            SsoProvider::query()->lockForUpdate()->findOrFail($providerId);
            $user = User::query()->lockForUpdate()->findOrFail($owner->id);

            if ($administrator) {
                Gate::forUser($administrator)->authorize('update', $user);
            } else {
                $this->ensureAllowed($user);
            }

            $connection = $user->ssoIdentities()->findOrFail($connectionId);

            if (! $this->canUnlink($user, $connection)) {
                throw new SsoException('last_method');
            }

            if ($connection->provider->isIdentity()) {
                $user->forceFill(['ex_id' => null, 'avatar' => null])->save();
            }

            $connection->delete();
        }, 3);
    }

    /** @param array{external_id: ?string, email: string, name: ?string, avatar: ?string, groups: list<string>} $profile */
    private function connect(SsoProvider $provider, User $user, string $subjectHash, string $subject, array $profile): void
    {
        $provider->identities()->create(['user_id' => $user->id, 'subject_hash' => $subjectHash, 'profile' => $profile]);

        if ($provider->isIdentity()) {
            $user->forceFill(['ex_id' => $subject])->save();
        }
    }

    /** @return list<string> */
    private function profileGroups(mixed $value): array
    {
        $groups = is_array($value) ? $value : [$value];
        $uniqueGroups = [];
        $encodedBytes = 0;

        foreach ($groups as $group) {
            if (! is_string($group) && ! is_int($group)) {
                continue;
            }

            $group = trim((string) $group);

            if ($group === '' || isset($uniqueGroups[$group])) {
                continue;
            }

            $encoded = json_encode($group);

            // Limit the encoded group list so the encrypted profile fits in its TEXT column.
            if ($encoded === false || $encodedBytes + strlen($encoded) + 1 > 12000) {
                continue;
            }

            $uniqueGroups[$group] = $group;
            $encodedBytes += strlen($encoded) + 1;
        }

        return array_values($uniqueGroups);
    }

    private function ensureWhitelist(string $email, bool $required = false): void
    {
        if (($required || app(LoginSettings::class)->whitelist_active) && ! Whitelist::query()->where('email', $email)->exists()) {
            throw new SsoException('whitelist', 403);
        }
    }

    private function availableName(mixed $name, string $email): string
    {
        $name = is_string($name) && trim($name) !== '' ? trim($name) : $email;
        $name = Str::limit($name, 255, '');

        while (User::withTrashed()->where('name', $name)->exists()) {
            $name = Str::limit($name, 244, '').' '.Str::random(10);
        }

        return $name;
    }

    private function syncIdentityProfile(User $user, array $claims): void
    {
        $groups = array_values(array_filter(is_array($claims['groups'] ?? null) ? $claims['groups'] : [], fn (mixed $group): bool => is_string($group) || is_int($group)));
        $name = is_string($claims['name'] ?? null) ? Str::limit(trim($claims['name']), 255, '') : '';
        if ($name !== '' && ! User::withTrashed()->whereKeyNot($user->id)->where('name', $name)->exists()) {
            $user->name = $name;
        }

        $user->forceFill([
            'email' => $claims['email'],
            'email_verified_at' => now(),
            'ex_groups' => $groups,
            'avatar' => null,
        ])->save();

        if ($groups === []) {
            return;
        }

        if (! $user->separated_rights) {
            $mappings = IdpRankSync::query()->whereIn('idp_group', $groups)->get();

            if ($mappings->isNotEmpty()) {
                $roles = Role::query()->whereKey($mappings->where('active', true)->pluck('local_role')->all())->get();
                $user->syncRoles($roles);
            }
        }

        if (! $user->separated_departments) {
            $user->departments()->sync(Department::query()->whereIn('idp_group_id', $groups)->pluck('id'));
        }
    }
}

<?php

namespace App\Sync;

use App\ExerciseLibrary\ExerciseLibraryEditors;
use App\Models\User;
use App\Sync\Models\AthleteBlueprint;

/**
 * The signed-in user as a sync client sees them (#138). Every sign-in answer, `GET /me` and the
 * `X-Capabilities` header on authenticated sync answers build from here, so they always agree.
 * The capabilities only decide what a client shows; the server stays the only authority.
 */
class SignedInUser
{
    public function __construct(public User $user) {}

    /**
     * What the user may do. Clients ignore keys they don't know, so new keys may be added; existing
     * keys are never renamed or moved. `prism` is the user's Prism level and `gym` the gym they work
     * on (#150): an Admin with no gym may open any.
     *
     * @return array{library_editor: bool, admin: bool, prism: 'editor'|'viewer'|null, gym: ?string}
     */
    public function capabilities(): array
    {
        $roles = $this->roleNames();
        $admin = in_array('Admin', $roles, true);

        return [
            'library_editor' => $admin && ExerciseLibraryEditors::includes($this->user),
            'admin' => $admin,
            'prism' => $this->prismLevel($roles),
            'gym' => $this->user->gym_id,
        ];
    }

    /**
     * The user's role names, in one query unless they are already loaded.
     *
     * @return list<string>
     */
    private function roleNames(): array
    {
        $roles = $this->user->relationLoaded('roles')
            ? $this->user->roles->pluck('name')
            : $this->user->roles()->pluck('name');

        return $roles->values()->all();
    }

    /**
     * `editor` with `Programmer` (it wins over `Coach`), `viewer` with `Coach`, else none.
     *
     * @param  list<string>  $roles
     * @return 'editor'|'viewer'|null
     */
    private function prismLevel(array $roles): ?string
    {
        if (in_array('Programmer', $roles, true)) {
            return 'editor';
        }
        if (in_array('Coach', $roles, true)) {
            return 'viewer';
        }

        return null;
    }

    public function capabilitiesJson(): string
    {
        return json_encode($this->capabilities(), JSON_THROW_ON_ERROR);
    }

    /**
     * The JSON body of a password, register or Apple sign-in.
     *
     * @return array{status: string, token: string, athlete: string, email: string, onboarded: bool, capabilities: array{library_editor: bool, admin: bool, prism: 'editor'|'viewer'|null, gym: ?string}}
     */
    public function signInBody(string $token): array
    {
        return [
            'status' => 'ok',
            'token' => $token,
            'athlete' => $this->user->name,
            'email' => $this->user->email,
            'onboarded' => $this->onboarded(),
            'capabilities' => $this->capabilities(),
        ];
    }

    /**
     * The query of the Google sign-in redirect: the same fields, `onboarded` as `1` or `0` and capabilities as JSON.
     *
     * @return array{token: string, athlete: string, email: string, onboarded: string, capabilities: string}
     */
    public function signInRedirectQuery(string $token): array
    {
        return [
            'token' => $token,
            'athlete' => $this->user->name,
            'email' => $this->user->email,
            'onboarded' => $this->onboarded() ? '1' : '0',
            'capabilities' => $this->capabilitiesJson(),
        ];
    }

    /**
     * Whether the user's saved Athlete profile holds onboarding answers, so Athlete can skip its onboarding after a
     * sign-in on a new device. No saved profile is not onboarded.
     */
    public function onboarded(): bool
    {
        return AthleteBlueprint::where('user_id', $this->user->id)->first()?->hasOnboardingAnswers() ?? false;
    }

    /**
     * The body of `GET /me`.
     *
     * @return array{id: int, name: string, admin: bool, capabilities: array{library_editor: bool, admin: bool, prism: 'editor'|'viewer'|null, gym: ?string}}
     */
    public function whoAmIBody(): array
    {
        $capabilities = $this->capabilities();

        return [
            'id' => $this->user->id,
            'name' => $this->user->name,
            'admin' => $capabilities['admin'],
            'capabilities' => $capabilities,
        ];
    }
}

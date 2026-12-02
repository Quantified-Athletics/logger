<?php

namespace App\Sync;

use App\ExerciseLibrary\ExerciseLibraryEditors;
use App\Models\User;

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
     * keys are never renamed or moved.
     *
     * @return array{library_editor: bool, admin: bool}
     */
    public function capabilities(): array
    {
        $admin = $this->user->hasRole('Admin');

        return [
            'library_editor' => $admin && ExerciseLibraryEditors::includes($this->user),
            'admin' => $admin,
        ];
    }

    public function capabilitiesJson(): string
    {
        return json_encode($this->capabilities(), JSON_THROW_ON_ERROR);
    }

    /**
     * The JSON body of a password, register or Apple sign-in.
     *
     * @return array{status: string, token: string, athlete: string, email: string, capabilities: array{library_editor: bool, admin: bool}}
     */
    public function signInBody(string $token): array
    {
        return [
            'status' => 'ok',
            'token' => $token,
            'athlete' => $this->user->name,
            'email' => $this->user->email,
            'capabilities' => $this->capabilities(),
        ];
    }

    /**
     * The query of the Google sign-in redirect: the same fields, capabilities as JSON.
     *
     * @return array{token: string, athlete: string, email: string, capabilities: string}
     */
    public function signInRedirectQuery(string $token): array
    {
        return [
            'token' => $token,
            'athlete' => $this->user->name,
            'email' => $this->user->email,
            'capabilities' => $this->capabilitiesJson(),
        ];
    }

    /**
     * The body of `GET /me`.
     *
     * @return array{id: int, name: string, admin: bool, capabilities: array{library_editor: bool, admin: bool}}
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

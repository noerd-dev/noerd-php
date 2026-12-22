<?php

declare(strict_types=1);

namespace Noerd\Services;

use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Noerd\Helpers\NoerdAuth;
use Noerd\Models\NoerdUser;
use SensitiveParameter;

/**
 * The user provider of the noerd guard: no remember cookie without password login, no blocked account.
 *
 * @internal
 */
class NoerdUserProviderService extends EloquentUserProvider
{
    public const DRIVER = 'noerd';

    /**
     * @param  array<string, mixed>  $credentials
     */
    public function retrieveByCredentials(#[SensitiveParameter] array $credentials): ?Authenticatable
    {
        return self::unlessBlocked($this->findByCredentials($credentials));
    }

    public function retrieveById($identifier): ?Authenticatable
    {
        return self::unlessBlocked(parent::retrieveById($identifier));
    }

    public function retrieveByToken($identifier, #[SensitiveParameter] $token): ?Authenticatable
    {
        if (! NoerdAuth::passwordLoginEnabled()) {
            return null;
        }

        return self::unlessBlocked(parent::retrieveByToken($identifier, $token));
    }

    /**
     * @template TUser of Authenticatable|null
     *
     * @param  TUser  $user
     * @return TUser|null
     */
    private static function unlessBlocked(?Authenticatable $user): ?Authenticatable
    {
        return $user instanceof NoerdUser && $user->signInRefusal() !== null ? null : $user;
    }

    /**
     * @param  array<string, mixed>  $credentials
     * @return (Authenticatable&Model)|null
     */
    private function findByCredentials(#[SensitiveParameter] array $credentials): ?Authenticatable
    {
        if (array_key_exists('login', $credentials)) {
            if (! is_string($credentials['login'])) {
                return null;
            }

            // A host may point the provider at a NoerdUser subclass with a table of its own.
            $model = $this->createModel();

            return $model instanceof NoerdUser
                ? $model::findForLogin($credentials['login'])
                : parent::retrieveByCredentials(['email' => mb_trim($credentials['login'])]);
        }

        $model = $this->createModel();

        return $model instanceof NoerdUser && array_keys($credentials) === ['email'] && is_string($credentials['email'])
            ? $model::findByEmail($credentials['email'])
            : parent::retrieveByCredentials($credentials);
    }
}

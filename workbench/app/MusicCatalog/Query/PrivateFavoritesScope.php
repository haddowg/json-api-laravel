<?php

declare(strict_types=1);

namespace Workbench\App\MusicCatalog\Query;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Illuminate\Http\Request;
use Workbench\App\MusicCatalog\Models\User;

/**
 * The access scope of `favorites`: a private favorite is shown to its own user alone. The
 * example's bearer token is the user's email (`Bearer ada@music.example`, with any scopes
 * after a `#`). The admin server reads favorites from this server as a remote type, with
 * the caller's forwarded token, so the same rule applies to what it includes.
 *
 * @implements Scope<Model>
 */
final class PrivateFavoritesScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $column = $model->qualifyColumn('is_private');
        $email = self::caller();
        if ($email === null) {
            $builder->where($column, false);

            return;
        }

        $builder->where(static function (Builder $query) use ($column, $model, $email): void {
            $query->where($column, false)
                ->orWhereIn($model->qualifyColumn('user_id'), User::query()->select('id')->where('email', $email));
        });
    }

    private static function caller(): ?string
    {
        $request = \app()->bound('request') ? \app('request') : null;
        $token = $request instanceof Request ? $request->bearerToken() : null;
        if ($token === null || $token === '') {
            return null;
        }

        $email = \explode('#', $token, 2)[0];

        return $email === '' ? null : $email;
    }
}

<?php

namespace App\Filament\Concerns;

use App\Support\Permissions;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;

/**
 * Applies the PHPRunner permission mask of `$permissionTable` to a Filament resource.
 * Set `protected static string $permissionTable = 'transfers';` on the resource.
 *
 * Filament 5.11.2 checks a page opened by its address (create/edit/view) and the default actions
 * through `get*AuthorizationResponse()`, no longer through `can*()`; without the responses below
 * those pages skipped the mask (no policies = allowed). Each answer follows `static::can*()`, so a
 * resource's own `can*()` (e.g. the portal's 48-hour rule) keeps deciding.
 */
trait UsesPhpRunnerPermissions
{
    protected static function allows(string $ability): bool
    {
        return Permissions::allows(auth()->user(), static::$permissionTable, $ability);
    }

    public static function canViewAny(): bool
    {
        return static::allows('viewAny');
    }

    public static function canView(Model $record): bool
    {
        return static::allows('view');
    }

    public static function canCreate(): bool
    {
        return static::allows('create');
    }

    public static function canEdit(Model $record): bool
    {
        return static::allows('update');
    }

    public static function canDelete(Model $record): bool
    {
        return static::allows('delete');
    }

    public static function canDeleteAny(): bool
    {
        return static::allows('delete');
    }

    public static function getViewAnyAuthorizationResponse(): Response
    {
        return static::canViewAny() ? Response::allow() : Response::deny();
    }

    public static function getViewAuthorizationResponse(Model $record): Response
    {
        return static::canView($record) ? Response::allow() : Response::deny();
    }

    public static function getCreateAuthorizationResponse(): Response
    {
        return static::canCreate() ? Response::allow() : Response::deny();
    }

    public static function getEditAuthorizationResponse(Model $record): Response
    {
        return static::canEdit($record) ? Response::allow() : Response::deny();
    }

    public static function getDeleteAuthorizationResponse(Model $record): Response
    {
        return static::canDelete($record) ? Response::allow() : Response::deny();
    }

    public static function getDeleteAnyAuthorizationResponse(): Response
    {
        return static::canDeleteAny() ? Response::allow() : Response::deny();
    }
}

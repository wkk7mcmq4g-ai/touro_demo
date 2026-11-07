<?php

namespace App\Listeners;

use App\Support\ActivityLog;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Port of PHPRunner's AfterSuccessfulLogin / AfterLogout events:
 * one row in access_log per login and logout (and one in the activity log, App\Support\ActivityLog).
 *
 * This bookkeeping never blocks the login or logout itself: each write waits at most
 * LOCK_WAIT seconds for a table lock and is dropped if it fails (2026-11-07: a lock held on the
 * server left every login spinning on these writes).
 */
class LogAccess
{
    /** Seconds a bookkeeping write may wait for a table lock. */
    public const LOCK_WAIT = 5;

    public function login(Login $event): void
    {
        $this->bounded(function () use ($event): void {
            // This bookkeeping is the login itself in the activity log, not two separate writes.
            ActivityLog::quietly(function () use ($event): void {
                $this->write($event->user?->username, 'In');

                DB::table((string) config('auth.legacy_users_table'))
                    ->where('ID', $event->user?->getAuthIdentifier())
                    ->update(['LastLoginDateTime' => now()]);
            });

            ActivityLog::login($event->user?->username);
        });
    }

    public function logout(Logout $event): void
    {
        $this->bounded(function () use ($event): void {
            ActivityLog::quietly(fn () => $this->write($event->user?->username, 'Out'));

            ActivityLog::logout($event->user?->username);
        });
    }

    /** Runs the bookkeeping with a short lock wait on both connections; a failure is reported, not thrown. */
    private function bounded(callable $callback): void
    {
        $connections = [DB::connection(), DB::connection(ActivityLog::CONNECTION)];

        try {
            foreach ($connections as $connection) {
                $connection->statement('SET SESSION lock_wait_timeout = '.self::LOCK_WAIT);
            }

            $callback();
        } catch (Throwable $e) {
            report($e);
        } finally {
            foreach ($connections as $connection) {
                try {
                    $connection->statement('SET SESSION lock_wait_timeout = DEFAULT');
                } catch (Throwable) {
                    // The next request opens a fresh connection anyway.
                }
            }
        }
    }

    private function write(?string $username, string $status): void
    {
        if (! $username) {
            return;
        }

        DB::table('access_log')->insert([
            'userid' => $username,
            'AccessStatus' => $status,
            'LogDate' => now(),
        ]);
    }
}

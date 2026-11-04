<?php

use App\Http\Controllers\McpController;
use Illuminate\Support\Facades\Route;

/*
 * MCP (App\Http\Controllers\McpController): outside the web group — no session, cookies or CSRF;
 * the token is the only way in. Off unless MCP_TOKEN is set.
 */
Route::match(['get', 'post', 'delete'], '/mcp/{token?}', McpController::class)
    ->middleware('throttle:120,1')
    ->name('mcp');

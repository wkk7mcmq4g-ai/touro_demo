<?php

use App\Filament\Pages\DayTimeline;
use App\Http\Controllers\TransferFileController;
use App\Http\Controllers\VoucherController;
use App\Models\MyatTaskFile;
use App\Models\Tour;
use App\Support\Help;
use App\Support\LegacyFiles;
use App\Support\Tasks;
use App\Support\Walkthrough;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\HeaderUtils;

// One way in for everyone: the login sends office users to /admin and everyone else to /portal.
Route::get('/', fn () => redirect()->to(match (auth()->user()?->homePanelId()) {
    'admin' => '/admin',
    'portal' => '/portal',
    default => '/login',
}));
Route::redirect('/login', '/admin/login')->name('login');

// The portal's web app manifest ("Add to Home Screen"), named and coloured from config/business.php.
Route::get('/portal.webmanifest', fn () => response()->json([
    'name' => config('business.name'),
    'short_name' => config('business.short_name'),
    'start_url' => '/portal',
    'scope' => '/portal',
    'display' => 'standalone',
    'background_color' => config('business.colors.page'),
    'theme_color' => config('business.colors.navy'),
    'icons' => [
        ['src' => asset(config('business.logo.icon_192')), 'sizes' => '192x192', 'type' => 'image/png'],
        ['src' => asset(config('business.logo.icon_512')), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any maskable'],
    ],
], 200, ['Content-Type' => 'application/manifest+json'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))->name('portal.manifest');

// Transfer files are stored in the database (myat_transfers_files.Attachment).
Route::get('/files/transfers/{id}', [TransferFileController::class, 'download'])
    ->whereNumber('id')
    ->name('transfer-files.download');
Route::get('/files/partners/{id}', [TransferFileController::class, 'download'])
    ->defaults('kind', 'partners')
    ->whereNumber('id')
    ->name('partner-files.download');
Route::get('/files/assignments/{id}', [TransferFileController::class, 'download'])
    ->defaults('kind', 'assignments')
    ->whereNumber('id')
    ->name('assignment-files.download');
Route::get('/files/loads/{id}', [TransferFileController::class, 'download'])
    ->defaults('kind', 'loads')
    ->whereNumber('id')
    ->name('load-files.download');

// A tour's files (tours.Files, PHPRunner's upload field: files in PHPRunner's own `files` folder),
// for the office and the drivers (portal «Εκδρομή»). Always answered from this site, so Android's
// PDF save (pdf-download.js, same-origin fetch) works: from that folder when this server can read
// it (PHPRUNNER_ROOT), else fetched from our own PHPRunner site; a redirect there only if that fails.
Route::get('/files/tours/{tour}/{index}', function (int $tour, int $index) {
    abort_unless(auth()->check(), 403);
    $file = LegacyFiles::parse(Tour::query()->whereKey($tour)->value('Files'))[$index] ?? abort(404);
    $path = ltrim(preg_replace('#^files/#', '', $file['name']), '/');
    $name = str_replace(['/', '\\'], '_', $file['usrName'] ?? basename($path));
    $disk = Storage::disk('phprunner_files');

    if (! str_contains($path, '..') && $disk->exists($path)) {
        return $disk->response($path, $name, ['X-Content-Type-Options' => 'nosniff']);
    }

    $url = LegacyFiles::url($file['name']);

    try {
        $remote = str_starts_with($url, 'http') ? Http::timeout(20)->get($url) : null;
    } catch (Throwable) {
        $remote = null;
    }

    $type = (string) $remote?->header('Content-Type');

    if (! $remote?->successful() || str_starts_with($type, 'text/html')) {
        return redirect()->away($url);
    }

    return response($remote->body(), 200, [
        'Content-Type' => $type ?: 'application/octet-stream',
        'Content-Disposition' => HeaderUtils::makeDisposition('inline', $name,
            preg_replace('/[^A-Za-z0-9._ ()-]/', '_', Str::ascii($name)) ?: 'file'),
        'X-Content-Type-Options' => 'nosniff',
    ]);
})->whereNumber(['tour', 'index'])->middleware('web')->name('tour-files.show');

// Files attached to tasks (Εργασίες), kept in the database; for the office and the task's drivers.
Route::get('/files/tasks/{id}', function (int $id) {
    $user = auth()->user();
    abort_unless($user !== null, 403);
    $file = MyatTaskFile::query()->findOrFail($id);
    // The office sees every task's files; a driver those of the tasks given to them or of the
    // projects they are a member of.
    abort_unless($user->canAccessPanel(filament()->getPanel('admin'))
        || DB::table('myat_task_assignees')->where('TaskID', $file->TaskID)->where('Username', $user->username)->exists()
        || Tasks::isMember((int) DB::table('myat_tasks')->where('ID', $file->TaskID)->value('ProjectID')), 403);
    $name = str_replace(['/', '\\'], '_', $file->Flnm ?: "file-{$file->ID}");
    $content = (string) $file->getRawOriginal('Attachment');
    $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($content) ?: 'application/octet-stream';
    $inline = in_array($mime, ['application/pdf', 'image/jpeg', 'image/png', 'image/gif', 'image/webp'], true);

    return response($content, 200, [
        'Content-Type' => $inline ? $mime : 'application/octet-stream',
        'Content-Length' => (string) strlen($content),
        'Content-Disposition' => HeaderUtils::makeDisposition($inline ? 'inline' : 'attachment', $name,
            preg_replace('/[^A-Za-z0-9._ ()-]/', '_', Str::ascii($name)) ?: "file-{$file->ID}"),
        'X-Content-Type-Options' => 'nosniff',
    ]);
})->whereNumber('id')->middleware('web')->name('task-files.download');

// Βοήθεια: one article as JSON, for the "?" side panel (App\Support\Help).
Route::get('/help-content/{panel}/{slug}', function (string $panel, string $slug) {
    $user = auth()->user();
    abort_unless($user && in_array($panel, Help::PANELS, true) && $user->canAccessPanel(filament()->getPanel($panel)), 403);
    $article = Help::find($panel, $slug) ?? abort(404);

    return response()->json(['title' => $article['title'], 'html' => Help::html($panel, $article)->toHtml(), 'url' => Help::url($panel, $slug)]);
})->where(['panel' => 'admin|portal', 'slug' => '[a-z0-9-]+'])->middleware('web')->name('help.content');

// Περιήγηση (Walkthrough): a tour seen / all tours off / on, from the runner.
Route::post('/tour-state', function (Request $request) {
    abort_unless(auth()->check(), 403);
    $data = $request->validate(['action' => 'required|in:seen,off,on', 'key' => 'nullable|string|max:40']);
    if ($data['action'] === 'on') {
        Walkthrough::setOff(false);
    } else {
        if ($data['action'] === 'off') {
            Walkthrough::setOff(true);
        }
        if (filled($data['key'] ?? null) && array_key_exists($data['key'], Walkthrough::tours())) {
            Walkthrough::markSeen($data['key']);
        }
    }

    return response()->noContent();
})->middleware('web')->name('tour.state');

// Daily dispatch vouchers (PDF of the PHPRunner v_transfers voucher pages).
Route::get('/documents/vouchers/{page}/{transfer}', [VoucherController::class, 'show'])
    ->whereNumber('transfer')
    ->name('vouchers.show');

// Ημερήσιο πλάνο as PDF, for the date shown on the page.
Route::get('/documents/day-plan/{date}', function (string $date) {
    abort_unless(auth()->check() && DayTimeline::canAccess(), 403);
    // Carbon would roll 2026-02-31 over into March: refuse dates that don't exist.
    [$y, $m, $d] = array_map('intval', explode('-', $date));
    abort_unless(checkdate($m, $d, $y), 404);
    $day = CarbonImmutable::createFromDate($y, $m, $d)->startOfDay();

    return response(DayTimeline::pdf($day), 200, [
        'Content-Type' => 'application/pdf',
        'Content-Disposition' => 'inline; filename="'.'plano-'.$day->format('Y-m-d').'.pdf"',
    ]);
})->where('date', '\d{4}-\d{2}-\d{2}')->middleware('web')->name('day-plan.pdf');

// A table export made a moment ago by the signed-in user (App\Support\TableExports); used once.
Route::get('/exports/{token}', function (string $token) {
    $export = session()->pull("myat.exports.{$token}");
    abort_unless(auth()->check() && is_array($export) && is_file($export['path'] ?? ''), 404);

    return response()->download($export['path'], $export['name'], [
        'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    ])->deleteFileAfterSend();
})->where('token', '[A-Za-z0-9]{40}')->middleware('web')->name('table-exports.download');

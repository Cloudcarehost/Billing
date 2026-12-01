<?php

use App\Models\Hotel;
use App\Models\IdempotencyKey;
use App\Models\ReportExport;
use App\Models\UserDeviceSession;
use App\Services\DiningSessionTimelineService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Storage;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('timeline:backfill-recent {--hotel=}', function (DiningSessionTimelineService $timeline): int {
    $migration = '2026_12_01_000044_create_dining_session_events';
    if (! DB::table('migrations')->where('migration', $migration)->exists()) {
        $this->error('The timeline migration has not run. Run "php artisan migrate" before this command.');

        return 1;
    }

    $hotelId = $this->option('hotel');
    $hotels = Hotel::query()
        ->when($hotelId, fn ($query) => $query->whereKey((int) $hotelId))
        ->get();
    if ($hotels->isEmpty()) {
        $this->error('No matching hotel was found.');

        return 1;
    }
    $created = 0;
    foreach ($hotels as $hotel) {
        $count = $timeline->backfillRecent($hotel);
        $created += $count;
        $this->line("{$hotel->name}: {$count} timeline events created.");
    }
    $this->info("Backfill complete. {$created} events created.");

    return 0;
})->purpose('Backfill available table-session timeline events for the latest seven business dates');

Schedule::call(function (): void {
    ReportExport::query()->whereNotNull('expires_at')->where('expires_at', '<', now())->each(function (ReportExport $export): void {
        if ($export->disk && $export->path) {
            Storage::disk($export->disk)->delete($export->path);
        } $export->delete();
    });
})->daily();

Schedule::call(function (): void {
    if (config('session.driver') !== 'database') {
        return;
    }

    $expiredBefore = now()->subMinutes((int) config('session.lifetime'))->timestamp;
    $sessionIds = DB::table('sessions')->where('last_activity', '<', $expiredBefore)->pluck('id');
    DB::table('sessions')->whereIn('id', $sessionIds)->delete();
    UserDeviceSession::query()->whereIn('session_id', $sessionIds)->delete();
})->hourly();

Schedule::call(fn () => IdempotencyKey::query()->where('expires_at', '<=', now())->delete())->hourly();
Schedule::call(fn () => app(DiningSessionTimelineService::class)->pruneExpired())->dailyAt('06:30');

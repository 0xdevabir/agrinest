<?php

use App\Models\Field;
use App\Models\User;
use App\Services\WeatherSync;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('agrinest:sync-weather', function (WeatherSync $weather) {
    $counts = $weather->syncAll((int) config('services.weather_breaker.sync_budget', 1500));
    $this->info("Weather: {$counts['synced']} synced, {$counts['failed']} failed, {$counts['skipped']} skipped (time budget).");
})->purpose('Refresh weather (Atlas, then Open-Meteo) and risk for every field');

// Government accounts are never self-registered; this is how they are created.
Artisan::command('agrinest:provision {role : admin, officer or agent} {phone} {name} {--district=} {--organization=}', function () {
    $role = $this->argument('role');
    if (! in_array($role, ['admin', 'officer', 'agent'], true)) {
        $this->error('Role must be admin, officer or agent.');

        return 1;
    }
    if ($role !== 'admin' && ! $this->option('district')) {
        $this->error('Officers and agents need --district.');

        return 1;
    }
    if (User::where('phone', $this->argument('phone'))->exists()) {
        $this->error('This phone number already has an account.');

        return 1;
    }
    $password = $this->secret('Password (at least 8 characters)');
    if (strlen((string) $password) < 8) {
        $this->error('Password must be at least 8 characters.');

        return 1;
    }

    User::create(['role' => $role, 'phone' => $this->argument('phone'), 'name' => $this->argument('name'), 'password' => $password, 'district' => $this->option('district'), 'organization' => $this->option('organization')]);
    $this->info("Created $role account for ".$this->argument('phone').'.');
})->purpose('Create an admin, officer or agent account');

Schedule::command('agrinest:sync-weather')->hourly()->withoutOverlapping();

// WS4: nightly DAM prices (Dhaka evening, after markets report) and weekly NASA POWER warm-up.
Schedule::command('agrinest:prices:fetch')->dailyAt('21:30')->timezone('Asia/Dhaka')->withoutOverlapping(60);
Schedule::command('agrinest:nasa-power:warm')->weekly()->withoutOverlapping()->when(fn () => (bool) config('agri.yield.use_nasa_power'));

// Outbreak Radar: cluster verified scans, refresh district risk, warn nearby farmers (also runs after each verdict).
Artisan::command('agrinest:outbreaks:detect', function (\App\Services\Outbreak\OutbreakDetector $detector) {
    $this->info('Outbreak Radar: '.json_encode($detector->run()));
})->purpose('Detect crop-disease outbreaks and alert nearby farmers');
Schedule::command('agrinest:outbreaks:detect')->everyThirtyMinutes()->withoutOverlapping(10);

// Disaster Shield: turn the hourly field weather risk into suggested events. Nobody is notified until an officer confirms.
Artisan::command('agrinest:disasters:suggest', function (\App\Services\Disaster\DisasterSuggester $suggester) {
    $created = $suggester->suggest();
    $this->info(count($created).' disaster suggestion(s) created.');
    foreach ($created as $e) {
        $this->line("  #{$e->id} {$e->name}");
    }
})->purpose('Suggest disaster events from high field weather risk');

Schedule::command('agrinest:disasters:suggest')->hourlyAt(20)->withoutOverlapping();

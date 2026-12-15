<?php

use App\Models\Field;
use App\Models\User;
use App\Services\AtlasClient;
use App\Services\Disaster\DisasterSuggester;
use App\Services\Outbreak\OutbreakDetector;
use App\Services\WeatherSync;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('agrinest:sync-weather', function (WeatherSync $weather) {
    $counts = $weather->syncAll((int) config('services.weather_breaker.sync_budget', 1500));
    $this->info("Weather: {$counts['synced']} synced, {$counts['failed']} failed, {$counts['skipped']} skipped (time budget).");
})->purpose('Refresh weather (Atlas, then Open-Meteo) and risk for every field');

// Government accounts are never self-registered; this is how they are created.
Artisan::command('agrinest:provision {role : admin, officer, agent or buyer (government buyers)} {phone} {name} {--district=} {--organization=} {--buyer-type=government} {--level=district : officers: district (DD), upazila (UAO) or union (SAAO)} {--upazila=} {--union=}', function () {
    $role = $this->argument('role');
    if (! in_array($role, ['admin', 'officer', 'agent', 'buyer'], true)) {
        $this->error('Role must be admin, officer, agent or buyer.');

        return 1;
    }
    if ($role !== 'admin' && ! $this->option('district')) {
        $this->error('Officers and agents need --district.');

        return 1;
    }
    $level = $role === 'officer' ? $this->option('level') : null;
    if ($level !== null && ! in_array($level, User::OFFICER_LEVELS, true)) {
        $this->error('Level must be district, upazila or union.');

        return 1;
    }
    if (in_array($level, ['upazila', 'union'], true) && ! $this->option('upazila')) {
        $this->error('Upazila and union officers need --upazila.');

        return 1;
    }
    if ($level === 'union' && ! $this->option('union')) {
        $this->error('Union officers need --union.');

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

    User::create(['role' => $role, 'phone' => $this->argument('phone'), 'name' => $this->argument('name'), 'password' => $password, 'district' => $this->option('district'), 'organization' => $this->option('organization'),
        'buyer_type' => $role === 'buyer' ? $this->option('buyer-type') : null,
        'officer_level' => $level, 'upazila' => $this->option('upazila'), 'union_name' => $this->option('union')]);
    $this->info("Created $role account for ".$this->argument('phone').($level ? " ($level level)" : '').'.');
})->purpose('Create an admin, officer or agent account');

Schedule::command('agrinest:sync-weather')->hourly()->withoutOverlapping();

// WS4: nightly DAM prices (Dhaka evening, after markets report) and weekly NASA POWER warm-up.
Schedule::command('agrinest:prices:fetch')->dailyAt('21:30')->timezone('Asia/Dhaka')->withoutOverlapping(60);
Schedule::command('agrinest:nasa-power:warm')->weekly()->withoutOverlapping()->when(fn () => (bool) config('agri.yield.use_nasa_power'));

// Outbreak Radar: cluster verified scans, refresh district risk, warn nearby farmers (also runs after each verdict).
// Land with no upazila or union is invisible to upazila and union officers. Fill the gaps:
// the farmer's own profile first, then Atlas reverse geocoding (rate-limited, fails safe).
Artisan::command('agrinest:fields:locate {--limit=200 : most fields to send to Atlas in one run}', function (AtlasClient $atlas) {
    $fromProfile = $fromAtlas = $left = 0;
    $calls = (int) $this->option('limit');
    Field::query()->where(fn ($q) => $q->whereNull('upazila')->orWhereNull('union_name'))
        ->with('farmer:id,upazila,union_name')
        ->chunkById(100, function ($fields) use ($atlas, &$fromProfile, &$fromAtlas, &$left, &$calls) {
            foreach ($fields as $field) {
                $field->upazila ??= $field->farmer?->upazila;
                $field->union_name ??= $field->farmer?->union_name;
                if ($field->isDirty()) {
                    $fromProfile++;
                }
                if (($field->upazila === null || $field->union_name === null) && $calls-- > 0) {
                    $place = $atlas->locate((float) $field->lat, (float) $field->lng);
                    $before = $field->isDirty();
                    $field->upazila ??= $place['upazila'];
                    $field->union_name ??= $place['union'];
                    if ($field->isDirty() && ! $before) {
                        $fromAtlas++;
                    }
                }
                $field->save();
                if ($field->upazila === null || $field->union_name === null) {
                    $left++;
                }
            }
        });
    $this->info("Filled from the farmer's profile: $fromProfile. From Atlas: $fromAtlas. Still missing an upazila or union: $left.");
})->purpose('Fill missing upazila and union on fields, so upazila and union officers can see them');

Artisan::command('agrinest:outbreaks:detect', function (OutbreakDetector $detector) {
    $this->info('Outbreak Radar: '.json_encode($detector->run()));
})->purpose('Detect crop-disease outbreaks and alert nearby farmers');
Schedule::command('agrinest:outbreaks:detect')->everyThirtyMinutes()->withoutOverlapping(10);

// Disaster Shield: turn the hourly field weather risk into suggested events. Nobody is notified until an officer confirms.
Artisan::command('agrinest:disasters:suggest', function (DisasterSuggester $suggester) {
    $created = $suggester->suggest();
    $this->info(count($created).' disaster suggestion(s) created.');
    foreach ($created as $e) {
        $this->line("  #{$e->id} {$e->name}");
    }
})->purpose('Suggest disaster events from high field weather risk');

Schedule::command('agrinest:disasters:suggest')->hourlyAt(20)->withoutOverlapping();

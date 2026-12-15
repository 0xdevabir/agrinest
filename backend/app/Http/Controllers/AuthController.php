<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Audit;
use App\Services\Game;
use App\Support\Districts;
use App\Support\Phone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    /** Failed sign-ins allowed per phone number, and per IP, in DECAY_SECONDS. */
    private const PHONE_ATTEMPTS = 5;

    private const IP_ATTEMPTS = 30;

    private const DECAY_SECONDS = 900;

    public function register(Request $request): JsonResponse
    {
        $request->merge([
            'phone' => Phone::normalize($request->input('phone')),
            'district' => Districts::normalize($request->input('district')) ?? $request->input('district'),
        ]);

        // Agents and officers are provisioned by the administration, never self-registered.
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'phone' => ['required', 'string', Phone::rule(), 'unique:users,phone'],
            'password' => 'required|string|min:8|max:100',
            'role' => ['required', Rule::in(['farmer', 'buyer'])],
            // Government buyers are provisioned on the server (agrinest:provision buyer ... --buyer-type=government),
            // so nobody can sign themselves up as a ministry and mislead farmers in the market.
            'buyer_type' => ['nullable', 'required_if:role,buyer', Rule::in(['broker', 'company'])],
            'organization' => 'nullable|string|max:160',
            'district' => ['required', 'string', Rule::in(Districts::names())],
            'upazila' => 'nullable|string|max:80',
            'union_name' => 'nullable|string|max:80',
            'village' => 'nullable|string|max:120',
        ], $this->messages());

        $user = User::create($data);

        return response()->json($this->session($user), 201);
    }

    public function login(Request $request, Audit $audit): JsonResponse
    {
        $request->merge(['phone' => Phone::normalize($request->input('phone'))]);
        $data = $request->validate(['phone' => 'required|string|max:20', 'password' => 'required|string|max:100']);

        $keys = ['login:phone:'.$data['phone'] => self::PHONE_ATTEMPTS, 'login:ip:'.$request->ip() => self::IP_ATTEMPTS];
        foreach ($keys as $key => $max) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                $audit->record('auth.login_throttled', context: ['actor' => null, 'label' => $data['phone']]);

                throw ValidationException::withMessages([
                    'phone' => [__('agrinest.auth.throttled', ['minutes' => (int) ceil(RateLimiter::availableIn($key) / 60)])],
                ])->status(429);
            }
        }

        $user = User::where('phone', $data['phone'])->first();
        if (! $user || ! Hash::check($data['password'], $user->password)) {
            foreach (array_keys($keys) as $key) {
                RateLimiter::hit($key, self::DECAY_SECONDS);
            }
            $audit->record('auth.login_failed', context: ['actor' => null, 'label' => $data['phone'], 'district' => $user?->district]);

            throw ValidationException::withMessages(['phone' => [__('agrinest.auth.failed')]]);
        }

        RateLimiter::clear('login:phone:'.$data['phone']);
        $audit->record('auth.login', $user, context: ['actor' => $user]);

        return response()->json($this->session($user));
    }

    /** Public: what the sign-in page may offer. */
    public function config(): JsonResponse
    {
        return response()->json([
            'demo' => (bool) config('demo.login'),
            'demo_roles' => config('demo.login') ? config('demo.roles') : [],
        ]);
    }

    /** One-tap sign-in to the seeded demo account of a role. Only when DEMO_LOGIN=true. */
    public function demo(string $role, Audit $audit): JsonResponse
    {
        abort_unless(config('demo.login'), 404, __('agrinest.auth.demo_off'));
        abort_unless(in_array($role, config('demo.roles'), true), 404, __('agrinest.auth.demo_missing'));

        $levels = ['officer' => 'district', 'uao' => 'upazila', 'saao' => 'union'];
        $user = User::where('is_demo', true)->where('role', isset($levels[$role]) ? 'officer' : $role)
            ->when(isset($levels[$role]), fn ($q) => $role === 'officer'
                ? $q->where(fn ($w) => $w->where('officer_level', 'district')->orWhereNull('officer_level'))
                : $q->where('officer_level', $levels[$role]))
            ->orderBy('id')->first();
        abort_unless($user, 404, __('agrinest.auth.demo_missing'));

        $audit->record('auth.demo_login', $user, context: ['actor' => $user]);

        return response()->json($this->session($user) + ['demo' => true]);
    }

    public function me(Request $request, Game $game): JsonResponse
    {
        $user = $request->user();

        return response()->json(['user' => $this->userOut($user), 'level' => $game->level($user->xp)]);
    }

    public function logout(Request $request, Audit $audit): JsonResponse
    {
        $audit->record('auth.logout', $request->user());
        $request->user()->currentAccessToken()->delete();

        return response()->json(['ok' => true]);
    }

    /** Public: the 64 districts in their 8 divisions, Bangla and English. */
    public function districts(): JsonResponse
    {
        return response()->json(['divisions' => Districts::grouped()])
            ->setPublic()->setMaxAge(86400);
    }

    private function session(User $user): array
    {
        $expires = now()->addDays((int) config('sanctum.token_ttl_days', 30));
        $token = $user->createToken('app', ['*'], $expires);

        return ['token' => $token->plainTextToken, 'expires_at' => $expires->toIso8601String(), 'user' => $this->userOut($user)];
    }

    private function userOut(User $user): array
    {
        return $user->only(['id', 'name', 'phone', 'role', 'buyer_type', 'organization', 'district', 'upazila', 'union_name', 'village', 'xp'])
            + ['is_demo' => (bool) $user->is_demo, 'officer_level' => $user->officerLevel(), 'area' => $user->officerAreaLabel()];
    }

    private function messages(): array
    {
        return [
            'phone.regex' => __('agrinest.phone.invalid'),
            'district.in' => __('agrinest.district.invalid'),
            'buyer_type.in' => __('agrinest.auth.government_provisioned'),
        ];
    }
}

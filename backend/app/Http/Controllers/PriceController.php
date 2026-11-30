<?php

namespace App\Http\Controllers;

use App\Services\Prices\PriceInsights;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PriceController extends Controller
{
    public function __construct(private PriceInsights $insights) {}

    /**
     * GET /api/prices?commodity=&district=
     * One commodity: full summary with series. No commodity: a short summary per commodity.
     * District defaults to the user's own; falls back to national, then to the reference price.
     */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'commodity' => ['nullable', 'string', Rule::in($this->insights->commodities())],
            'district' => ['nullable', 'string', 'max:80'],
        ]);
        $district = $data['district'] ?? $request->user()->district;

        if (! empty($data['commodity'])) {
            return response()->json(['price' => $this->insights->summary($data['commodity'], $district)]);
        }

        $prices = collect($this->insights->commodities())
            ->map(fn ($c) => collect($this->insights->summary($c, $district))->except(['series', 'disclaimer'])->all())
            ->values();

        return response()->json(['prices' => $prices, 'district' => $district, 'disclaimer' => config('agri.prices.disclaimer')]);
    }
}

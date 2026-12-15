<?php

namespace App\Http\Controllers;

use App\Models\CropCycle;
use App\Models\LedgerEntry;
use App\Models\User;
use App\Services\FarmLedger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** F2: the farmer (or their agent) writes down costs and income; the app works out profit per bigha. */
class LedgerController extends Controller
{
    public function index(Request $request, FarmLedger $ledger): JsonResponse
    {
        $farmer = $this->farmer($request);

        return response()->json([
            'cycles' => $ledger->summary($farmer),
            'categories' => ['cost' => LedgerEntry::COSTS, 'income' => LedgerEntry::INCOMES],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $farmer = $this->farmer($request);
        $data = $request->validate([
            'crop_cycle_id' => 'required|integer',
            'kind' => 'required|in:cost,income',
            'category' => ['required', Rule::in($request->input('kind') === 'income' ? LedgerEntry::INCOMES : LedgerEntry::COSTS)],
            'amount_tk' => 'required|numeric|min:1|max:10000000',
            'note' => 'nullable|string|max:200',
            'spent_on' => 'nullable|date|before_or_equal:today',
        ]);
        $cycle = CropCycle::with('field:id,farmer_id')->find($data['crop_cycle_id']);
        abort_unless($cycle && $cycle->field?->farmer_id === $farmer->id, 404);

        $entry = LedgerEntry::create($data + ['farmer_id' => $farmer->id, 'created_by' => $request->user()->id, 'spent_on' => $data['spent_on'] ?? today()]);

        return response()->json(['entry' => ['id' => $entry->id]], 201);
    }

    public function destroy(Request $request, LedgerEntry $entry): JsonResponse
    {
        $farmer = $this->farmer($request);
        abort_unless($entry->farmer_id === $farmer->id, 404);
        $entry->delete();

        return response()->json(['deleted' => true]);
    }

    /** The farmer themself, or a farmer the signed-in agent looks after (?farmer_id=). */
    private function farmer(Request $request): User
    {
        $user = $request->user();
        if ($user->isRole('farmer')) {
            return $user;
        }
        abort_unless($user->isRole('agent'), 403);
        $farmer = User::where('role', 'farmer')->where('agent_id', $user->id)->find($request->integer('farmer_id'));
        abort_unless($farmer, 404);

        return $farmer;
    }
}

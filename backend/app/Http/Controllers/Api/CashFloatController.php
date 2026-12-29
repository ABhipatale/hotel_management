<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\CashFloatEntry;
use App\Support\BizTime;
use App\Support\Tenant;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Change money in the drawer: the owner's own cash put in the counter so there is change to give. Kept in its own table, which no
 * sales, payment, expense or profit figure reads. Owner and counter manager; the platform admin switches it on per company.
 */
class CashFloatController extends Controller
{
    private function enabled(): void
    {
        abort_unless(Tenant::company()?->cash_float_enabled, 403, 'Change money is not enabled for this hotel. Ask the platform admin to switch it on.');
    }

    public function index(Request $r)
    {
        $this->enabled();
        $d = $r->validate(['from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d']);
        $branch = $this->branch($r);
        $range = fn () => CashFloatEntry::where('branch_id', $branch)
            ->where('entry_date', '>=', $d['from'] ?? BizTime::now()->startOfMonth()->toDateString())
            ->where('entry_date', '<=', $d['to'] ?? BizTime::today());

        return [
            'balance' => $this->balance($branch),   // of all time, whatever dates are shown
            'added' => round((float) $range()->where('type', 'in')->sum('amount'), 2),
            'taken' => round((float) $range()->where('type', 'out')->sum('amount'), 2),
            'entries' => $range()->with('creator:id,name')->orderByDesc('entry_date')->orderByDesc('id')->limit(500)->get()->map(fn ($e) => [
                'id' => $e->id, 'type' => $e->type, 'amount' => $e->amount, 'entry_date' => substr((string) $e->entry_date, 0, 10),
                'note' => $e->note, 'by' => $e->creator?->name,
            ]),
        ];
    }

    public function store(Request $r)
    {
        $this->enabled();
        $d = $r->validate([
            'type' => 'required|in:in,out',
            'amount' => 'required|numeric|min:0.01|max:10000000',
            'entry_date' => 'nullable|date_format:Y-m-d|before_or_equal:'.BizTime::today(),
            'note' => 'nullable|string|max:255',
        ]);
        $branch = $this->branch($r);
        $e = DB::transaction(function () use ($d, $r, $branch) {
            Branch::whereKey($branch)->lockForUpdate()->first(); // two people taking money out at once cannot both take the same money
            if ($d['type'] === 'out' && round((float) $d['amount'], 2) > $this->balance($branch)) {
                throw ValidationException::withMessages(['amount' => 'You cannot take out more than the change money in the drawer.']);
            }

            return CashFloatEntry::create([
                'branch_id' => $branch, 'type' => $d['type'], 'amount' => $d['amount'], 'entry_date' => $d['entry_date'] ?? BizTime::today(),
                'note' => $d['note'] ?? null, 'created_by' => $r->user()->id,
            ]);
        });
        AuditLog::record('cash_float.'.$e->type, 'cash_float', $e->id, ['amount' => $e->amount, 'branch_id' => $branch]);

        return response()->json($e, 201);
    }

    /** A wrong entry: only the owner removes it, and the audit log keeps what it was. */
    public function destroy(Request $r, int $id)
    {
        $this->enabled();
        abort_unless($r->user()->role === 'owner', 403, 'Only the owner can delete this entry.');
        DB::transaction(function () use ($id) {
            $e = CashFloatEntry::findOrFail($id);
            Branch::whereKey($e->branch_id)->lockForUpdate()->first();
            abort_if($e->type === 'in' && $e->amount > $this->balance($e->branch_id), 422, 'This money was already taken out. Delete that entry first.');
            AuditLog::record('cash_float.delete', 'cash_float', $id, ['type' => $e->type, 'amount' => $e->amount, 'entry_date' => substr((string) $e->entry_date, 0, 10), 'branch_id' => $e->branch_id]);
            $e->delete();
        });

        return response()->noContent();
    }

    private function balance(int $branch): float
    {
        $sum = fn (string $type) => (float) CashFloatEntry::where('branch_id', $branch)->where('type', $type)->sum('amount');

        return round($sum('in') - $sum('out'), 2);
    }
}

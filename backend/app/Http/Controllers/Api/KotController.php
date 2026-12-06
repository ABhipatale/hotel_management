<?php

namespace App\Http\Controllers\Api;

use App\Support\BizTime;
use App\Http\Controllers\Controller;
use App\Models\Kot;
use App\Services\KotService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Kitchen screen: live tickets, moving them along, and "ready" alerts for waiters. Off unless the company has KOT enabled. */
class KotController extends Controller
{
    /** $screen: the kitchen board / alerts / status need the kitchen screen; marking a slip printed only needs KOT itself. */
    private function guard(bool $screen = true): void
    {
        abort_unless(KotService::enabled(), 403, 'Kitchen tickets (KOT) are not enabled for this hotel.');
        abort_if($screen && ! KotService::screen(), 403, 'The kitchen screen is not enabled for this hotel.');
    }

    /** Every ticket query goes through here: a chef sees only the counters they were given, the owner follows the counter pills. */
    private function scoped(Request $r)
    {
        $chef = $r->attributes->get('kitchen_branches');

        return Kot::query()->when($chef, fn ($q) => $q->whereIn('branch_id', $chef), fn ($q) => $q->when($this->branchScope($r), fn ($w, $b) => $w->where('branch_id', $b)));
    }

    private function base(Request $r)
    {
        return $this->scoped($r)->with('items', 'order:id,order_no,table_id,type,status,notes,waiter_id', 'order.table:id,number,section', 'sender:id,name,role');
    }

    /** Kitchen board: every ticket still in progress plus what was finished in the last hour. `done=1` lists today's finished ones. */
    public function index(Request $r)
    {
        $this->guard();
        $q = $this->base($r);
        if ($r->boolean('done')) {
            $q->whereIn('status', ['served', 'cancelled'])->where('kot_date', BizTime::today())->latest('id')->limit(100);
        } else {
            $q->where(fn ($w) => $w->whereIn('status', ['new', 'cooking', 'ready'])->orWhere(fn ($x) => $x->where('status', 'served')->where('served_at', '>=', now()->subHour())->whereHas('order', fn ($o) => $o->whereNotIn('status', ['served', 'billed', 'paid']))))
                ->orderBy('id');
        }

        return KotService::withMarathiNames($q->get());
    }

    /**
     * Waiters / captains / owner: tickets that became ready at or after `since` (a timestamp watermark; the app skips ids it already showed). Without `since` it only returns the newest
     * watermark, so a freshly opened app never rings for old tickets. Staff are alerted about their own tables; owner / billing about all.
     */
    public function ready(Request $r)
    {
        $this->guard();
        $branch = $this->branchScope($r);
        $r->validate(['since' => 'nullable|string|max:40']);

        $since = $r->query('since');
        $newest = Kot::when($branch, fn ($q) => $q->where('branch_id', $branch))->where('type', 'new')->whereNotNull('ready_at')->max('ready_at');
        if (! $since) {
            return ['since' => $newest ? (string) $newest : now()->toDateTimeString(), 'kots' => []];
        }
        $me = $r->user();
        $own = in_array($me->role, ['waiter', 'captain'], true);
        $kots = $this->base($r)->where('type', 'new')->where('ready_at', '>=', $since)
            ->when($own, fn ($q) => $q->where(fn ($w) => $w->where('sent_by', $me->id)->orWhereHas('order', fn ($o) => $o->where('waiter_id', $me->id))))
            ->orderBy('ready_at')->limit(10)->get()
            ->map(fn (Kot $k) => [
                'id' => $k->id, 'number' => $k->number, 'order_no' => $k->order?->order_no, 'table' => $k->order?->table?->number,
                'items' => $k->items->take(3)->map(fn ($i) => $i->quantity.' x '.$i->name)->values(), 'items_count' => $k->items->sum('quantity'),
            ])->values();

        return ['since' => (string) ($newest ?: $since), 'kots' => $kots];
    }

    public function status(Request $r, int $id)
    {
        $this->guard();
        $kot = $this->scoped($r)->findOrFail($id);
        $d = $r->validate(['status' => ['required', Rule::in(['new', 'cooking', 'ready', 'served'])]]);
        // The kitchen moves tickets along; waiters / billing may only mark a ticket served (collected).
        $kitchen = $r->user()->hasPermission('orders.kitchen');
        abort_unless($kitchen || $d['status'] === 'served', 403, 'Only the kitchen can do this.');
        abort_if($kot->status === 'cancelled', 422, 'This ticket was cancelled.');
        // A "stop cooking" ticket has nothing to cook: it is just acknowledged
        abort_if($kot->type === 'cancel' && $d['status'] !== 'served', 422, 'Acknowledge this ticket.');

        return app(KotService::class)->setStatus($kot, $d['status'])->load('order.table:id,number,section');
    }

    /**
     * "KOT not printed" (company switch `kot_unprinted_alert`, see KotService::unprintedAlert), for the owner and counter manager: kitchen slips of the last few hours
     * that nobody printed and the kitchen has not started, sent by someone else (whoever chose not to print is not reminded of their
     * own). Full tickets, so this device can print them as they are. `age` = seconds since the ticket was made: the app waits a
     * little before alerting, so the sender's own printer gets the first chance. An empty list while the switch is off.
     * `id`: just that ticket, whoever sent it and however old, if it is still waiting to be printed (checked right before printing,
     * so a slip a colleague printed a moment ago is not printed twice).
     */
    public function unprinted(Request $r)
    {
        // only the owner and the counter manager are told (waiters and captains never see these alerts)
        if (! KotService::unprintedAlert() || in_array($r->user()->role, ['waiter', 'captain'], true)) {
            return ['kots' => []];
        }
        $r->validate(['id' => 'nullable|integer|min:1']);
        $me = $r->user()->id;
        $now = now();
        $kots = $this->base($r)
            ->whereNull('printed_at')
            ->where('status', 'new')
            ->when($r->filled('id'), fn ($q) => $q->whereKey((int) $r->query('id')), fn ($q) => $q
                ->where('kot_date', BizTime::today())
                ->where('created_at', '>=', $now->copy()->subHours(3))
                ->where(fn ($w) => $w->whereNull('sent_by')->orWhere('sent_by', '!=', $me)))
            ->orderByDesc('id')->limit(20)->get()->sortBy('id') // the newest 20 (a new slip is always announced), oldest first
            ->each(fn (Kot $k) => $k->setAttribute('age', max(0, $now->getTimestamp() - $k->created_at->getTimestamp())));

        return ['kots' => KotService::withMarathiNames($kots)->values()];
    }

    /** Remember that a slip was printed (so the screen can show it). */
    public function printed(Request $r, int $id)
    {
        $this->guard(false);
        $kot = $this->scoped($r)->findOrFail($id);
        $kot->update(['printed_at' => now()]);
        app(KotService::class)->closePrinted($kot);

        return ['ok' => true];
    }
}

<?php

namespace App\Services\Reviews;

use App\Models\AuditLog;
use App\Models\BusinessReviewSetting;
use App\Models\Company;
use App\Models\ReviewNfcCard;
use Illuminate\Support\Facades\DB;

/** Making, assigning and retiring NFC cards (platform admin only: runs unscoped). A card's URL never changes after it is made. */
class NfcCardService
{
    private const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789'; // no 0/O, 1/I/L: can be typed by hand

    public function __construct(private ReviewAccess $access)
    {
    }

    /** @return array{from: string, to: string, count: int} */
    public function generate(int $count, ?int $userId): array
    {
        return DB::transaction(function () use ($count, $userId) {
            $last = (int) ReviewNfcCard::orderByDesc('serial')->lockForUpdate()->value('serial');
            $now = now();
            $rows = [];
            for ($i = 1; $i <= $count; $i++) {
                $code = self::code($last + $i);
                $rows[] = ['serial' => $last + $i, 'code' => $code, 'token' => $code.'-'.self::secret(), 'status' => 'unassigned', 'created_by' => $userId, 'created_at' => $now, 'updated_at' => $now];
            }
            foreach (array_chunk($rows, 250) as $chunk) {
                ReviewNfcCard::insert($chunk);
            }
            AuditLog::record('super.nfc.generate', 'nfc_card', null, ['count' => $count, 'from' => $rows[0]['code'], 'to' => end($rows)['code']]);

            return ['from' => $rows[0]['code'], 'to' => end($rows)['code'], 'count' => $count];
        });
    }

    /** Give the card to a company (null = take it back). */
    public function assign(ReviewNfcCard $card, ?Company $company): void
    {
        DB::transaction(function () use ($card, $company) {
            if ($company && $card->company_id !== $company->id) {
                Company::whereKey($company->id)->lockForUpdate()->first(); // two assignments at once must not pass the limit together
                $this->needRoom($company);

                // The first card also opens the company's review page; later choices of the owner are never overruled
                $s = BusinessReviewSetting::forCompany($company);
                if (! $s->exists) {
                    $s->forceFill(['is_enabled' => true])->save();
                }
            }
            $from = $card->company_id;
            $card->update(['company_id' => $company?->id, 'assigned_at' => $company ? now() : null, 'status' => $company ? 'active' : 'unassigned', 'label' => $from === $company?->id ? $card->label : null]);
            AuditLog::record('super.nfc.assign', 'nfc_card', $card->id, ['code' => $card->code, 'from' => $from, 'to' => $company?->id]);
        });
    }

    private function needRoom(Company $company): void
    {
        $limit = $this->access->cardLimit($company);
        abort_if($limit !== null && $this->access->cardsInUse($company) >= $limit, 422, $limit === 0
            ? 'NFC cards are not part of this company\'s plan.'
            : "This company already has its {$limit} cards. Add extra cards to its plan first.");
    }

    public function setStatus(ReviewNfcCard $card, string $status, ?ReviewNfcCard $replacement = null): void
    {
        abort_if($status === 'active' && ! $card->company_id, 422, 'Assign the card to a company first.');
        if ($status === 'unassigned') {
            $this->assign($card, null);

            return;
        }
        DB::transaction(function () use ($card, $status, $replacement) {
            if ($status === 'replaced' && $replacement) {
                abort_if($replacement->id === $card->id || $replacement->status !== 'unassigned' || ! $card->company_id, 422, 'Choose an unassigned card as the replacement.');
                $card->update(['status' => 'replaced', 'replaced_by_id' => $replacement->id]); // first: frees its place in the card limit
                $this->assign($replacement, $card->company);
                $replacement->update(['label' => $card->label]);
            } else {
                if (in_array($status, ['active', 'inactive'], true) && ! in_array($card->status, ['active', 'inactive'], true) && $card->company) {
                    $this->needRoom($card->company); // a card that comes back (found again) takes a place in the limit
                }
                $card->update(['status' => $status] + ($status === 'active' ? ['replaced_by_id' => null] : []));
            }
            AuditLog::record('super.nfc.status', 'nfc_card', $card->id, ['code' => $card->code, 'status' => $status, 'replaced_by' => $replacement?->code]);
        });
    }

    public static function code(int $serial): string
    {
        return 'AB'.str_pad((string) $serial, 6, '0', STR_PAD_LEFT);
    }

    private static function secret(): string
    {
        $s = '';
        for ($i = 0; $i < 10; $i++) {
            $s .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return $s;
    }
}

<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Company;
use App\Models\FoodCategory;
use App\Models\Permission;
use App\Models\PrinterSetting;
use App\Models\Role;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CompanyProvisioner
{
    public function __construct(private SubscriptionService $subs)
    {
    }

    /** Creates tenant + owner + defaults atomically. Returns [company, owner]. */
    public function provision(array $data, ?string $logoPath, SubscriptionPlan $plan, ?string $cycle = 'monthly', ?array $offline = null): array
    {
        // $cycle === null -> the customer buys the plan themselves on first login (no subscription yet)
        return DB::transaction(function () use ($data, $logoPath, $plan, $cycle, $offline) {
            $company = (new Company())->forceFill([
                'uid' => 'CMP-'.strtoupper(Str::random(8)),
                'status' => 'active',
                'name' => $data['company_name'],
                'business_name' => $data['business_name'] ?? $data['company_name'],
                'slug' => $this->uniqueSlug($data['company_name']),
                'logo_path' => $logoPath,
                'address' => $data['address'] ?? null,
                'city' => $data['city'] ?? null,
                'state' => $data['state'] ?? null,
                'pin_code' => $data['pin_code'] ?? null,
                'phone' => $data['phone'] ?? null,
                'email' => $data['email'],
                'gst_enabled' => (bool) ($data['gst_enabled'] ?? true),
                'qr_enabled' => (bool) ($data['qr_enabled'] ?? true),
                'multi_counter' => (bool) ($data['multi_counter'] ?? false),
                'parcel_enabled' => (bool) ($data['parcel_enabled'] ?? false),
                'parcel_take_money' => (bool) ($data['parcel_take_money'] ?? false),
                'payroll_enabled' => (bool) ($data['payroll_enabled'] ?? false),
                'recipe_stock_enabled' => (bool) ($data['recipe_stock_enabled'] ?? false),
                'cash_float_enabled' => (bool) ($data['cash_float_enabled'] ?? false),
                'upi_qr_enabled' => (bool) ($data['upi_qr_enabled'] ?? false),
                'table_sharing_enabled' => (bool) ($data['table_sharing_enabled'] ?? false),
                'business_type' => $data['business_type'] ?? 'restaurant',
                'kot_enabled' => (bool) ($data['kot_enabled'] ?? false),
                'kot_screen' => ! ($data['kot_enabled'] ?? false) || ($data['kot_screen'] ?? true),
                'kot_print' => (bool) (($data['kot_enabled'] ?? false) && (($data['kot_print'] ?? false) || ! ($data['kot_screen'] ?? true))),
                'kot_print_mode' => (($data['kot_enabled'] ?? false) && (($data['kot_print'] ?? false) || ! ($data['kot_screen'] ?? true))) ? ($data['kot_print_mode'] ?? null) : null,
                'kot_unprinted_alert' => (bool) ($data['kot_unprinted_alert'] ?? false), // "KOT not printed" alerts for owner / manager / captains
                'default_language' => $data['default_language'] ?? 'en',
                'gst_number' => ($data['gst_enabled'] ?? true) ? ($data['gst_number'] ?? null) : null,
                'bill_footer' => 'Thank you! Visit again.',
                'settings' => ['currency' => 'INR', 'expiry_grace_days' => 0],
            ]);
            $company->save();

            $owner = Tenant::as($company, function () use ($company, $data) {
                $roles = $this->seedRoles();

                // Several counters: the names the platform admin typed (default "Counter 1", "Counter 2"); otherwise one "Main Branch" as always
                $names = ! empty($data['multi_counter'])
                    ? collect($data['counters'] ?? [])->map(fn ($n) => trim((string) $n))->filter()->unique()->values()->all()
                    : [];
                if (! empty($data['multi_counter']) && ! $names) {
                    $names = ['Counter 1', 'Counter 2'];
                }
                if ($names) {
                    foreach ($names as $i => $n) {
                        Branch::create(['name' => $n, 'address' => $data['address'] ?? null, 'is_default' => $i === 0]);
                    }
                } else {
                    Branch::create(['name' => 'Main Branch', 'address' => $data['address'] ?? null, 'is_default' => true]);
                }

                foreach (config('hms.default_categories') as $i => $name) {
                    FoodCategory::create(['name' => $name, 'sort_order' => $i]);
                }
                PrinterSetting::create([]);

                $owner = new User([
                    'name' => $data['owner_name'],
                    'email' => $data['email'],
                    'phone' => $data['phone'] ?? null,
                    'password' => $data['password'],
                ]);
                $owner->forceFill([
                    'company_id' => $company->id,
                    'role' => 'owner',
                    'role_id' => $roles['owner']->id,
                    'branch_id' => null,
                ])->save();

                return $owner;
            });

            if ($cycle) {
                $this->subs->grant($company, $plan, $cycle, $offline, $data['plan_ends_on'] ?? null);
            }

            return [$company->refresh(), $owner];
        });
    }

    /** Per-company roles with default permission sets (owner-editable later). */
    public function seedRoles(): array
    {
        $perms = Permission::pluck('id', 'slug');
        $out = [];
        foreach (config('hms.role_defaults') as $slug => $slugs) {
            $role = Role::create(['name' => Str::headline($slug), 'slug' => $slug]);
            $ids = in_array('*', $slugs, true) ? $perms->values() : collect($slugs)->map(fn ($s) => $perms[$s] ?? null)->filter()->values();
            $role->permissions()->sync($ids);
            $out[$slug] = $role;
        }

        return $out;
    }

    private function uniqueSlug(string $name): string
    {
        $base = Str::slug($name) ?: 'company';
        $slug = $base;
        $i = 2;
        while (Company::withTrashed()->where('slug', $slug)->exists()) {
            $slug = $base.'-'.$i++;
        }

        return $slug;
    }
}

<?php

namespace App\Services;

use App\Models\Company;
use App\Models\DataProgram;
use App\Models\Dealer;
use App\Models\TelemarketingContact;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Keeps regional dealers, unsettled Data Program rows, and Telemarketing user accounts aligned with Master Telemarketing.
 */
class TelemarketingContactSyncService
{
    /**
     * Sync a Master Telemarketing contact to matching dealers, active Data Program rows, and user account.
     *
     * @return array{dealers_updated: int, data_programs_updated: int, user_action: string}
     */
    public function sync(
        TelemarketingContact $contact,
        ?string $previousWhatsapp = null,
        ?string $previousName = null,
    ): array {
        $dealersUpdated = 0;
        $dataProgramsUpdated = 0;

        if ($contact->is_active) {
            $brand = trim((string) $contact->brand);

            $dealersUpdated = Dealer::withoutGlobalScopes(['area', 'brand'])
                ->when($brand !== '', fn ($query) => $query->where('brand', $brand))
                ->whereRaw('UPPER(TRIM(region)) = ?', [$contact->region])
                ->update([
                    'telemarketing' => $contact->name,
                    'telemarketing_phone' => $contact->whatsapp,
                ]);

            $dataProgramsUpdated = DataProgram::withoutGlobalScopes(['area', 'brand'])
                ->when($brand !== '', fn ($query) => $query->where('brand', $brand))
                ->whereRaw('UPPER(TRIM(region)) = ?', [$contact->region])
                ->where(function ($query): void {
                    $query->whereNull('status_potong_purchase')
                        ->orWhereNotIn('status_potong_purchase', ['SUDAH POTONG', DataProgram::DONE_TRANSFER]);
                })
                ->update([
                    'telemarketing' => $contact->name,
                    'telemarketing_phone' => $contact->whatsapp,
                ]);
        }

        $userAction = $this->syncUserAccount($contact, $previousWhatsapp, $previousName);

        return [
            'dealers_updated' => $dealersUpdated,
            'data_programs_updated' => $dataProgramsUpdated,
            'user_action' => $userAction,
        ];
    }

    /**
     * Create or update the telemarketing User account corresponding to a Master Telemarketing contact.
     */
    private function syncUserAccount(
        TelemarketingContact $contact,
        ?string $previousWhatsapp = null,
        ?string $previousName = null,
    ): string {
        $normalizedWa = User::normalizeWhatsapp($contact->whatsapp);
        if ($normalizedWa === null) {
            return 'skipped';
        }

        $companySlug = Company::query()->whereKey(app(CompanyContext::class)->id())->value('slug') ?? 'top';
        $usersWithWa = User::query()->whereNotNull('whatsapp')->get();

        $user = $usersWithWa->first(
            fn (User $candidate): bool => User::normalizeWhatsapp($candidate->whatsapp) === $normalizedWa
        );

        if ($user === null && $previousWhatsapp !== null) {
            $oldNormalizedWa = User::normalizeWhatsapp($previousWhatsapp);
            if ($oldNormalizedWa !== null && $oldNormalizedWa !== $normalizedWa && ! $this->whatsappUsedByAnotherContact($contact, $oldNormalizedWa)) {
                $user = $usersWithWa->first(
                    fn (User $candidate): bool => $candidate->role === 'telemarketing'
                        && User::normalizeWhatsapp($candidate->whatsapp) === $oldNormalizedWa
                );
            }
        }

        if ($user !== null) {
            $companySlugs = array_values(array_unique([...($user->company_slugs ?? []), $companySlug]));
            $updates = ['company_slugs' => $companySlugs];

            if ($user->role === 'telemarketing') {
                $updates['whatsapp'] = $normalizedWa;

                if ($contact->is_active) {
                    $updates['is_active'] = true;
                } elseif (! $this->whatsappUsedByAnotherContact($contact, $normalizedWa, activeOnly: true)) {
                    $updates['is_active'] = false;
                }

                $nameTakenByOther = User::query()
                    ->whereKeyNot($user->id)
                    ->whereRaw('LOWER(name) = ?', [mb_strtolower($contact->name)])
                    ->exists();
                if (! $nameTakenByOther) {
                    $updates['name'] = $contact->name;
                }
            }

            $user->update($updates);

            return 'updated';
        }

        if (! $contact->is_active) {
            return 'unchanged';
        }

        $nameMatches = User::query()
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($contact->name)])
            ->first();

        if ($nameMatches !== null) {
            $oldUserWa = User::normalizeWhatsapp($nameMatches->whatsapp);
            $canReuseByName = $nameMatches->role === 'telemarketing'
                && ($oldUserWa === null || ! $this->whatsappUsedByAnotherContact($contact, $oldUserWa));

            if ($canReuseByName) {
                $companySlugs = array_values(array_unique([...($nameMatches->company_slugs ?? []), $companySlug]));
                $nameMatches->update([
                    'whatsapp' => $normalizedWa,
                    'company_slugs' => $companySlugs,
                    'is_active' => true,
                ]);

                return 'updated';
            }

            return 'skipped';
        }

        User::create([
            'name' => $contact->name,
            'email' => null,
            'whatsapp' => $normalizedWa,
            'role' => 'telemarketing',
            'permissions' => User::getDefaultPermissionsForRole('telemarketing'),
            'company_slugs' => [$companySlug],
            'password' => Str::random(40),
            'is_active' => true,
        ]);

        return 'created';
    }

    /**
     * Check whether any other TelemarketingContact in the current company references the given normalized WhatsApp.
     */
    private function whatsappUsedByAnotherContact(
        TelemarketingContact $current,
        string $normalizedWa,
        bool $activeOnly = false,
    ): bool {
        return TelemarketingContact::query()
            ->whereKeyNot($current->id)
            ->when($activeOnly, fn ($query) => $query->where('is_active', true))
            ->get(['whatsapp'])
            ->contains(fn (TelemarketingContact $other): bool => User::normalizeWhatsapp($other->whatsapp) === $normalizedWa);
    }
}

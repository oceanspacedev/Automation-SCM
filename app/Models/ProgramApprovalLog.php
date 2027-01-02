<?php

namespace App\Models;

use App\Models\Concerns\BelongsToArea;
use App\Models\Concerns\BelongsToBrand;
use App\Models\Concerns\BelongsToCompany;
use Database\Factories\ProgramApprovalLogFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * One step of the approval flow of a Data Program row: WhatsApp to telemarketing (and reminders while the dealer has
 * not approved), the dealer's approval or postponement (through the telemarketing's link), WhatsApp to AR, the cut by
 * AR, WhatsApp to the tax team and their tax check (through their link), then the result's WhatsApp to the SCM team.
 * A claim paid by transfer goes to the SCM team instead of AR: WhatsApp to SCM, then the transfer (through their link).
 */
class ProgramApprovalLog extends Model
{
    /** @use HasFactory<ProgramApprovalLogFactory> */
    use BelongsToArea, BelongsToBrand, HasFactory;

    use BelongsToCompany;

    public const TELEMARKETING_NOTIFIED = 'telemarketing_notified';

    public const TELEMARKETING_REMINDED = 'telemarketing_reminded';

    public const APPROVED = 'approved';

    public const POSTPONED = 'postponed';

    public const AR_NOTIFIED = 'ar_notified';

    public const CUT = 'cut';

    public const SCM_CUT_NOTIFIED = 'scm_cut_notified';

    public const SCM_MANAGER_CUT_NOTIFIED = 'scm_manager_cut_notified';

    public const TELEMARKETING_CUT_NOTIFIED = 'telemarketing_cut_notified';

    public const TAX_NOTIFIED = 'tax_notified';

    public const TAX_CHECKED = 'tax_checked';

    public const TAX_REJECTED = 'tax_rejected';

    public const AP_NOTIFIED = 'ap_notified';

    public const SCM_NOTIFIED = 'scm_notified';

    public const TRANSFER_APPROVED = 'transfer_approved';

    public const SCM_TRANSFER_NOTIFIED = 'scm_transfer_notified';

    public const TRANSFERRED = 'transferred';

    public const ROLLED_BACK = 'rolled_back';

    /**
     * Who acted through a WhatsApp confirmation link, by the link's role.
     *
     * @var array<string, string>
     */
    public const LINK_ACTORS = [
        'telemarketing' => 'Telemarketing (link WA)',
        'ar' => 'AR (link WA)',
        'pajak' => 'Tim Pajak (link WA)',
        'scm' => 'Tim SCM (link WA)',
    ];

    public const AUTOMATIC = 'Otomatis';

    protected $guarded = ['id'];

    protected $casts = [
        'success' => 'boolean',
    ];

    public function dataProgram(): BelongsTo
    {
        return $this->belongsTo(DataProgram::class)->withoutGlobalScopes(['area', 'brand']);
    }

    /**
     * Who a WhatsApp to AR about the row goes to, picked like WhatsAppService does: the given number, else the AR of
     * the row's area in Master AR, else the default AR number.
     */
    public static function arRecipient(?DataProgram $dataProgram, ?string $phone = null): ?string
    {
        if (filled($phone)) {
            return $phone;
        }

        if ($dataProgram === null) {
            return null;
        }

        $contact = ArContact::forRecord($dataProgram->areaEnum(), $dataProgram->brand, $dataProgram->region, $dataProgram->big_region);

        return $contact ? trim("{$contact->name} {$contact->whatsapp}") : 'Nomor AR default';
    }

    /**
     * Who a WhatsApp to the tax or SCM team about the row goes to: the given number, else the team's active members in
     * Master Tim Pajak & SCM.
     */
    public static function teamRecipient(DataProgram $dataProgram, string $team, ?string $phone = null): ?string
    {
        if ($phone) {
            return $phone;
        }

        return TeamContact::activeOf($team, $dataProgram->brand)->map(fn (TeamContact $contact) => "{$contact->name} {$contact->whatsapp}")->implode(', ') ?: null;
    }

    /**
     * Who a WhatsApp to Telemarketing about a cut claim goes to: the given number, else Data Program / Master Dealer /
     * Master Telemarketing contact.
     */
    public static function telemarketingRecipient(DataProgram $dataProgram, ?string $phone = null): ?string
    {
        $resolved = $dataProgram->resolvedTelemarketingContact();
        $targetPhone = filled($phone) ? trim((string) $phone) : $resolved['phone'];

        if (blank($targetPhone)) {
            return $resolved['name'];
        }

        return trim(($resolved['name'] ? "{$resolved['name']} " : '').$targetPhone) ?: null;
    }

    /**
     * Record a step for a Data Program row (and the Form Program submission it went through, if any).
     * Recording never stops the flow itself: a failure is only logged.
     */
    public static function record(
        ?DataProgram $dataProgram,
        string $event,
        bool $success = true,
        ?string $actor = null,
        ?string $recipient = null,
        ?string $note = null,
        ?ProgramSubmission $submission = null,
    ): void {
        $owner = $dataProgram ?? $submission;
        if ($owner === null) {
            return;
        }

        try {
            static::query()->create([
                'area' => $owner->area,
                'brand' => $owner->brand,
                'data_program_id' => $dataProgram?->id,
                'program_submission_id' => $submission?->id,
                'event' => $event,
                'success' => $success,
                'actor' => $actor,
                'recipient' => $recipient,
                'note' => $note,
            ]);
        } catch (Throwable $e) {
            Log::warning("Riwayat approval ({$event}) tidak tercatat: ".$e->getMessage());
        }
    }
}

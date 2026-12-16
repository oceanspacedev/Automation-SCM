<?php

namespace App\Services;

use App\Mail\InvoiceMail;
use App\Models\EmailAccount;
use App\Models\EmailLog;
use App\Models\Invoice;
use Closure;
use Exception;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;

class InvoiceBatchSendService
{
    public function __construct(
        protected GoogleMailService $googleMailService,
        protected InvoiceRegionSender $regionSender,
    ) {}

    /**
     * Resolve active email sender account.
     */
    public function resolveSender(?int $senderId = null): EmailAccount
    {
        if ($senderId) {
            $sender = EmailAccount::where('id', $senderId)->where('is_active', true)->first();
            if ($sender) {
                return $sender;
            }
        }

        $defaultSender = EmailAccount::where('is_default', true)->where('is_active', true)->first();
        if ($defaultSender) {
            return $defaultSender;
        }

        $activeSender = EmailAccount::where('is_active', true)->first();
        if ($activeSender) {
            return $activeSender;
        }

        return new EmailAccount([
            'id' => 0,
            'name' => 'Rebate. MSI',
            'email' => 'ade@mediaselularindonesia.com',
            'is_default' => true,
            'is_active' => true,
        ]);
    }

    /**
     * Email each invoice to its dealer (skipping already-emailed invoices unless $resend is true), then WhatsApp one
     * ZIP per region to telemarketing. Each invoice's delivery timestamp is persisted immediately as it completes so
     * partial progress is never lost and retries never double-send completed channels.
     *
     * @param  Collection<int, Invoice>  $invoices
     * @param  (Closure(array<string, mixed>): void)|null  $onProgress
     * @return array{
     *     success: bool,
     *     message: string,
     *     sent: int,
     *     failed: int,
     *     emailed: int,
     *     whatsapp_files: list<array{region: string, phone: string, count: int, success: bool, message: string}>
     * }
     */
    public function send(Collection $invoices, EmailAccount $sender, bool $resend = false, ?Closure $onProgress = null): array
    {
        $sentIds = [];
        $emailedIds = [];
        $emailFailed = [];

        $emailInvoices = ($resend ? $invoices : $invoices->whereNull('email_sent_at'))->values();
        $totalInvoices = $invoices->count();
        $emailTotal = $emailInvoices->count();
        $emailDone = 0;

        if ($onProgress !== null) {
            $onProgress([
                'phase' => $emailTotal > 0 ? 'email' : 'whatsapp',
                'email_done' => 0,
                'email_total' => $emailTotal,
                'wa_done' => 0,
                'wa_total' => 0,
                'sent' => 0,
                'total' => $totalInvoices,
                'current_region' => null,
            ]);
        }

        foreach ($emailInvoices as $invoice) {
            $emails = Invoice::emailAddresses($invoice->dealerEmail());

            if ($emails !== []) {
                if ($this->emailInvoice($invoice, $sender, $emails)) {
                    $invoice->update([
                        'email_sent_at' => now(),
                        'email' => implode(', ', $emails),
                        'status' => 'sent',
                    ]);
                    $sentIds[$invoice->id] = true;
                    $emailedIds[$invoice->id] = true;
                } else {
                    $emailFailed[] = $invoice->invoice_number;
                }
            }

            $emailDone++;
            if ($onProgress !== null) {
                $onProgress([
                    'phase' => 'email',
                    'email_done' => $emailDone,
                    'email_total' => $emailTotal,
                    'wa_done' => 0,
                    'wa_total' => 0,
                    'sent' => count($sentIds),
                    'total' => $totalInvoices,
                    'current_region' => null,
                ]);
            }
        }

        $waInvoices = ($resend ? $invoices : $invoices->whereNull('whatsapp_sent_at'))->values();
        $whatsApp = $this->regionSender->send($waInvoices, function (string $region, string $phone, Collection $groupInvoices, array $result, int $doneGroups, int $totalGroups) use (&$sentIds, $onProgress, $emailDone, $emailTotal, $totalInvoices): void {
            if ($result['success']) {
                $now = now();
                foreach ($groupInvoices as $invoice) {
                    $invoice->update([
                        'whatsapp_sent_at' => $now,
                        'status' => 'sent',
                    ]);
                    $sentIds[$invoice->id] = true;
                }
            }

            if ($onProgress !== null) {
                $onProgress([
                    'phase' => 'whatsapp',
                    'email_done' => $emailDone,
                    'email_total' => $emailTotal,
                    'wa_done' => $doneGroups,
                    'wa_total' => $totalGroups,
                    'sent' => count($sentIds),
                    'total' => $totalInvoices,
                    'current_region' => $region,
                ]);
            }
        });

        $files = collect($whatsApp['files']);
        $emailed = count($emailedIds);
        $sentCount = count($sentIds);

        $statusWord = $resend ? 'terkirim / dikirim ulang' : 'terkirim';
        $message = array_filter([
            "Pengiriman selesai: {$sentCount} dari {$totalInvoices} invoice {$statusWord}.",
            $emailed > 0 ? "Email ke dealer: {$emailed} {$statusWord}." : null,
            $emailFailed ? 'Email gagal: '.$this->invoiceNumberList($emailFailed).'.' : null,
            $files->where('success', true)->isNotEmpty()
                ? 'WhatsApp ke telemarketing: '.$files->where('success', true)->map(fn (array $file) => "Region {$file['region']} → {$file['phone']} ({$file['count']} invoice, 1 ZIP)")->implode(', ').'.'
                : null,
            ...$files->where('success', false)->map(fn (array $file) => "WhatsApp Region {$file['region']} gagal: {$file['message']}")->all(),
            $whatsApp['without_phone']
                ? 'Nomor WA telemarketing belum ada di Master Dealer untuk invoice: '.$this->invoiceNumberList($whatsApp['without_phone']).'.'
                : null,
        ]);

        return [
            'success' => $sentCount > 0,
            'message' => implode(' ', $message),
            'sent' => $sentCount,
            'failed' => $totalInvoices - $sentCount,
            'emailed' => $emailed,
            'whatsapp_files' => $whatsApp['files'],
        ];
    }

    /**
     * Email an invoice to its dealer (via Gmail API when connected), recorded in the email history.
     *
     * @param  list<string>  $emails
     */
    public function emailInvoice(Invoice $invoice, EmailAccount $sender, array $emails): bool
    {
        $email = implode(', ', $emails);

        try {
            if ($this->googleMailService->isConnected()) {
                $this->googleMailService->sendInvoiceMail(invoice: $invoice, sender: $sender, to: $email);
            } else {
                Mail::to($emails)->send(new InvoiceMail(invoice: $invoice, senderEmail: $sender->email, senderName: $sender->name));
            }

            $error = null;
        } catch (Exception $e) {
            $error = $e->getMessage();
        }

        EmailLog::create([
            'invoice_id' => $invoice->id,
            'invoice_number' => $invoice->invoice_number,
            'sender_email' => $sender->email,
            'sender_name' => $sender->name,
            'recipient_email' => $email,
            'status' => $error === null ? 'sent' : 'failed',
            'error_message' => $error,
        ]);

        return $error === null;
    }

    /**
     * A short list of invoice numbers for a message: the first five, then how many more.
     *
     * @param  list<string>  $invoiceNumbers
     */
    public function invoiceNumberList(array $invoiceNumbers): string
    {
        $more = count($invoiceNumbers) - 5;

        return implode(', ', array_slice($invoiceNumbers, 0, 5)).($more > 0 ? " dan {$more} lainnya" : '');
    }
}

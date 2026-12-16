<?php

namespace App\Jobs;

use App\Area;
use App\Models\Invoice;
use App\Services\AreaContext;
use App\Services\BrandContext;
use App\Services\InvoiceBatchSendService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sends a batch of invoices in the background (email per dealer + one ZIP PDF per region via WhatsApp) so large
 * batches (e.g. 65+ invoices) never hit HTTP/proxy timeouts while reporting live progress to the Invoices page.
 */
class SendInvoiceBatchJob implements ShouldQueue
{
    use Queueable;

    private const STALE_AFTER_MINUTES = 35;

    public int $tries = 1;

    public int $timeout = 1800;

    /**
     * @param  list<int>  $invoiceIds
     */
    public function __construct(
        public array $invoiceIds,
        public ?int $senderId,
        public bool $resend,
        public string $area,
        public string $brand,
        public string $token,
    ) {}

    public static function statusKey(string $area, string $brand): string
    {
        return "invoice_batch_send_status:{$area}:{$brand}";
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function status(string $area, string $brand): ?array
    {
        return Cache::get(self::statusKey($area, $brand));
    }

    public static function isBusy(string $area, string $brand): bool
    {
        $status = self::status($area, $brand);
        if (! in_array($status['state'] ?? null, ['queued', 'running'], true)) {
            return false;
        }

        $updatedAt = $status['updated_at'] ?? null;

        return $updatedAt !== null && Carbon::parse($updatedAt)->gt(now()->subMinutes(self::STALE_AFTER_MINUTES));
    }

    /**
     * Queue a batch invoice delivery for the given area & brand; returns false if another batch is already running.
     *
     * @param  list<int>  $invoiceIds
     */
    public static function start(array $invoiceIds, ?int $senderId, bool $resend, string $area, string $brand, string $startedBy): bool
    {
        if (self::isBusy($area, $brand)) {
            return false;
        }

        $ids = array_values(array_unique(array_map('intval', $invoiceIds)));
        $token = (string) Str::uuid();
        $total = count($ids);

        Cache::forever(self::statusKey($area, $brand), [
            'state' => 'queued',
            'total' => $total,
            'resend' => $resend,
            'started_by' => $startedBy,
            'progress' => [
                'phase' => 'queued',
                'email_done' => 0,
                'email_total' => $total,
                'wa_done' => 0,
                'wa_total' => 0,
                'sent' => 0,
                'total' => $total,
                'current_region' => null,
            ],
            'result' => null,
            'message' => null,
            'job' => $token,
            'queued_at' => now()->toIso8601String(),
            'updated_at' => now()->toIso8601String(),
        ]);

        self::dispatch($ids, $senderId, $resend, $area, $brand, $token);

        return true;
    }

    public function handle(InvoiceBatchSendService $batchSender, AreaContext $areaContext, BrandContext $brandContext): void
    {
        if (! $this->isCurrent()) {
            return;
        }

        $this->report(['state' => 'running']);

        try {
            $result = $areaContext->run(
                Area::from($this->area),
                fn (): array => $brandContext->run($this->brand, function () use ($batchSender): array {
                    $invoices = Invoice::with('draft')
                        ->whereIn('id', $this->invoiceIds)
                        ->orderBy('id')
                        ->get();

                    $sender = $batchSender->resolveSender($this->senderId);

                    return $batchSender->send(
                        $invoices,
                        $sender,
                        resend: $this->resend,
                        onProgress: fn (array $progress) => $this->report([
                            'state' => 'running',
                            'progress' => $progress,
                        ]),
                    );
                })
            );

            $this->report([
                'state' => 'done',
                'result' => $result,
                'message' => $result['message'],
            ]);
        } catch (Throwable $e) {
            Log::error('SendInvoiceBatchJob gagal: '.$e->getMessage(), [
                'area' => $this->area,
                'brand' => $this->brand,
                'count' => count($this->invoiceIds),
            ]);

            $this->report([
                'state' => 'failed',
                'message' => 'Pengiriman batch terhenti: '.$e->getMessage(),
            ]);
        }
    }

    public function failed(?Throwable $e): void
    {
        if (! $this->isCurrent()) {
            return;
        }

        $this->report([
            'state' => 'failed',
            'message' => $e ? 'Pengiriman batch gagal: '.$e->getMessage() : 'Pengiriman batch berhenti di tengah jalan.',
        ]);
    }

    private function isCurrent(): bool
    {
        return (self::status($this->area, $this->brand)['job'] ?? null) === $this->token;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function report(array $attributes): void
    {
        $current = self::status($this->area, $this->brand) ?? [];
        Cache::forever(self::statusKey($this->area, $this->brand), [
            ...$current,
            ...$attributes,
            'updated_at' => now()->toIso8601String(),
        ]);
    }
}

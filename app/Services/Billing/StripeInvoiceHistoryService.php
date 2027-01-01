<?php

namespace App\Services\Billing;

use App\Models\Organization;
use Illuminate\Support\Carbon;
use Stripe\StripeClient;

/** Read-only Stripe invoice history, shared by the tenant and superadmin portals. */
class StripeInvoiceHistoryService
{
    public function customerId(Organization $organization): ?string
    {
        // Cancelled organizations have no current subscription but still have invoices.
        return $organization->stripe_customer_id
            ?: $organization->currentSubscription?->stripe_customer_id
            ?: $organization->subscriptions()->whereNotNull('stripe_customer_id')->latest()->value('stripe_customer_id');
    }

    /** @return array<int, array<string, mixed>> */
    public function list(StripeClient $stripe, Organization $organization, string $customerId): array
    {
        $subscription = $organization->currentSubscription;
        $invoices = $stripe->invoices->all([
            'customer' => $customerId,
            'limit' => 100,
            'expand' => ['data.lines'],
        ]);

        return collect($invoices->data)->map(function ($invoice) use ($organization, $subscription): array {
            $lines = collect($invoice->lines->data ?? []);
            $linePeriod = $lines
                ->map(fn ($line) => $line->period ?? null)
                ->filter(fn ($period) => $period && isset($period->start, $period->end))
                ->first();
            $periodStart = $linePeriod?->start ?? $invoice->period_start ?? null;
            $periodEnd = $linePeriod?->end ?? $invoice->period_end ?? null;

            // Stripe can return identical invoice-level dates for a
            // subscription's initial charge. Use the persisted
            // subscription cycle so annual plans show the full year.
            if ($periodStart && $periodEnd && $periodStart === $periodEnd
                && $subscription?->billing_cycle === 'yearly'
                && $subscription->latest_invoice_id === $invoice->id) {
                $periodStart = $subscription->current_period_start?->timestamp;
                $periodEnd = $subscription->current_period_end?->timestamp;
            }

            $total = (int) ($invoice->total ?? 0);

            return [
                'id' => $invoice->id,
                'number' => $invoice->number,
                'description' => $lines->map(fn ($line) => $line->description ?? null)->filter()->implode(', ') ?: null,
                'status' => $invoice->status,
                'currency' => strtoupper((string) ($invoice->currency ?? 'AUD')),
                'subtotal' => ((float) ($invoice->subtotal ?? 0)) / 100,
                'tax_amount' => ($total - (int) ($invoice->total_excluding_tax ?? $total)) / 100,
                'total' => $total / 100,
                'amount_paid' => ((float) ($invoice->amount_paid ?? 0)) / 100,
                'created_at' => isset($invoice->created) ? Carbon::createFromTimestamp($invoice->created)->toISOString() : null,
                'period_start' => $periodStart ? Carbon::createFromTimestamp($periodStart)->toISOString() : null,
                'period_end' => $periodEnd ? Carbon::createFromTimestamp($periodEnd)->toISOString() : null,
                'invoice_pdf' => $invoice->invoice_pdf,
                'hosted_invoice_url' => $invoice->hosted_invoice_url,
                'member_since' => $organization->created_at?->toISOString(),
            ];
        })->values()->all();
    }
}

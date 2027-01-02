<?php

namespace App\Http\Resources\SuperAdmin;

use App\Http\Resources\Admin\AdminInquiryResource;
use App\Http\Resources\InvoiceResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\URL;

class OrganizationResource extends JsonResource
{
    /**
     * Logos are stored as file paths. <img> tags cannot send a login token, so
     * the link is signed, which also covers businesses that are not public.
     */
    private function mediaUrl(Request $request, ?string $url, string $type): ?string
    {
        if (!$url || preg_match('#^https?://#i', $url)) {
            return $url ?: null;
        }

        return rtrim($request->getSchemeAndHttpHost(), '/').URL::temporarySignedRoute(
            'organization-media.show',
            now()->startOfHour()->addHours(24),
            ['organization' => $this->id, 'type' => $type, 'v' => $this->updated_at?->timestamp],
            absolute: false,
        );
    }

    public function toArray(Request $request): array
    {
        $isAbnVerifiedCategory = in_array($this->organizationType?->slug, ['trades-professionals', 'builders', 'buyers-agent'], true)
            || in_array($this->plan?->plan_family, ['property_owner', 'buyers_agent'], true);
        $effectiveVerificationStatus = $isAbnVerifiedCategory
            ? ($this->abn_verified ? 'verified' : 'rejected')
            : $this->business_verification_status;

        return [
            'id' => $this->id,
            'generated_id' => $this->generated_id,
            'display_id' => $this->generated_id ?: $this->id,
            'referral_code' => $this->referral_code,
            'referred_by_organization_id' => $this->referred_by_organization_id,
            'referred_by_name' => $this->whenLoaded('referredByOrganization', fn () => $this->referredByOrganization?->name),
            'referred_organizations_count' => $this->referred_organizations_count ?? $this->referredOrganizations()->count(),
            'name' => $this->name,
            'trading_name' => $this->trading_name,
            'entity_name' => $this->entity_name,
            'entity_type' => $this->entity_type,
            'entity_status' => $this->entity_status,
            'slug' => $this->slug,
            'abn' => $this->abn,
            'acn' => $this->acn,
            'abn_verified' => (bool) $this->abn_verified,
            'abn_verified_at' => $this->abn_verified_at?->toISOString(),
            'gst_registered' => (bool) $this->gst_registered,
            'abn_effective_from' => $this->abn_effective_from?->toDateString(),
            'business_type' => $this->business_type,
            'business_verification_status' => $effectiveVerificationStatus,
            'plan_id' => $this->plan_id,
            'plan' => $this->whenLoaded('plan', fn () => $this->plan ? [
                'id' => $this->plan->id,
                'name' => $this->plan->name,
                'monthly_price' => $this->plan->monthly_price !== null ? (float) $this->plan->monthly_price : null,
                'yearly_price' => $this->plan->discountedYearlyPrice(),
                'currency' => $this->plan->currency ?? 'AUD',
            ] : null),
            'subscription' => $this->whenLoaded('currentSubscription', fn () => $this->currentSubscription ? (new SubscriptionResource($this->currentSubscription))->toArray($request) : null),
            'enquiries_count' => $this->when(isset($this->enquiries_count), fn () => (int) $this->enquiries_count),
            'recent_enquiries' => $this->whenLoaded('inquiries', fn (): array => $this->inquiries->map(fn ($inquiry): array => [
                'id' => $inquiry->id,
                'name' => $inquiry->seeker_name,
                'subtitle' => $inquiry->subject,
                'status' => $inquiry->status,
                'date' => $inquiry->created_at?->toISOString(),
                'organization_id' => $inquiry->organization_id,
            ])->values()->all()),
            'activity_count' => $this->whenLoaded('activityLogs', fn () => $this->activityLogs->count()),
            'timeline_events' => $this->whenLoaded('activityLogs', fn (): array => $this->activityLogs->map(fn ($log): array => [
                'id' => $log->id,
                'action' => $log->action,
                'title' => str($log->action ?: 'Activity')->replace('_', ' ')->title()->toString(),
                'description' => $log->description,
                'actor' => $log->user_name,
                'created_at' => $log->created_at?->toISOString(),
            ])->values()->all()),
            'orders' => $this->whenLoaded('orders', fn (): array => $this->orders->map(fn ($order): array => [
                'id' => $order->id,
                'number' => $order->display_number,
                'description' => $order->plan?->name ?: 'Order',
                'status' => $order->order_status ?: $order->payment_status ?: '—',
                'date' => $order->created_at?->toISOString(),
                'amount' => (float) $order->total_amount,
                'currency' => $order->currency,
            ])->values()->all()),
            'invoices' => $this->whenLoaded('orders', fn (): array => $this->orders->filter(fn ($order) => $order->relationLoaded('invoice') && $order->invoice)->map(fn ($order): array => [
                'id' => $order->invoice->id,
                'number' => $order->invoice->invoice_number,
                'description' => $order->plan?->name ?: 'Invoice',
                'amount' => (float) $order->invoice->total_amount,
                'status' => in_array(strtolower((string) ($order->invoice->payment_status ?: $order->invoice->status)), ['paid', 'succeeded'], true) ? 'Paid' : 'Due',
                'date' => $order->invoice->issue_date?->toISOString(),
                'currency' => $order->invoice->currency,
            ])->values()->all()),
            'type' => $this->whenLoaded('organizationType', fn () => [
                'id' => $this->organizationType?->id,
                'name' => $this->organizationType?->name,
                'slug' => $this->organizationType?->slug,
                'module' => $this->organizationType?->module,
                'label' => $this->organizationType?->label,
                'capability_profile' => $this->organizationType?->capability_profile,
                'plan_family' => $this->organizationType?->plan_family,
                'is_active' => (bool) ($this->organizationType?->is_active ?? true),
            ]),
            'pending_properties_count' => (int) ($this->pending_properties_count ?? 0),
            'builder_project_count' => (int) ($this->builder_project_count ?? 0),
            'pending_builder_projects_count' => (int) ($this->pending_builder_projects_count ?? 0),
            'property_count' => (int) ($this->property_count ?? 0),
            'service_count' => (int) ($this->service_count ?? 0),
            'contact_email' => $this->contact_email,
            'contact_phone' => $this->contact_phone,
            'address' => $this->address,
            'state' => $this->state,
            'postcode' => $this->postcode,
            'ranking_priority' => $this->ranking_priority,
            'avg_org_rating' => $this->avg_org_rating,
            'stripe_customer_id' => $this->stripe_customer_id,
            'is_verified' => $isAbnVerifiedCategory ? (bool) $this->abn_verified : (bool) $this->is_verified,
            'status' => $this->deleted_at ? 'Inactive' : 'Active',
            'logo_url' => $this->mediaUrl($request, $this->logo_url, 'profile'),
            'banner_url' => $this->mediaUrl($request, $this->banner_url, 'banner'),
            'latitude' => $this->latitude,
            'longitude' => $this->longitude,
            'offices' => $this->whenLoaded('offices', fn (): array => $this->offices->map(fn ($office): array => [
                'id' => $office->id,
                'name' => $office->name,
                'address' => $office->address,
                'state' => $office->state,
                'postcode' => $office->postcode,
                'latitude' => $office->latitude,
                'longitude' => $office->longitude,
                'contact_phone' => $office->contact_phone,
                'contact_email' => $office->contact_email,
            ])->values()->all()),
            'office_count' => $this->whenLoaded('offices', fn () => $this->offices->count()),
            'open_tickets_count' => null,
            'brand_primary_color' => $this->brand_primary_color,
            'brand_secondary_color' => $this->brand_secondary_color,
            'licensed_staff_seats' => $this->licensed_staff_seats,
            'staff_count' => (int) ($this->staff_count ?? 0),
            'created_at' => $this->created_at?->toISOString(),
            'member_since' => $this->created_at?->toISOString(),
        ];
    }
}

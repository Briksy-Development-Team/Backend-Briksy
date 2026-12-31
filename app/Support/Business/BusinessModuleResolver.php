<?php

namespace App\Support\Business;

use App\Models\User;

class BusinessModuleResolver
{
    public function __construct(private readonly PlanCapabilityResolver $capabilities)
    {
    }

    public function resolve(User $user): array
    {
        if ($user->hasRole('super_admin') || $user->hasRole('super_admin_employee')) {
            return BusinessModules::all();
        }

        if (!$user->hasActiveSubscriptionAccess()) {
            return [];
        }

        $category = $this->category($user);
        $capabilities = $this->capabilities->capabilities($user);

        $modules = [
            BusinessModules::DASHBOARD,
            BusinessModules::USER_MANAGEMENT,
            BusinessModules::SETTINGS,
        ];

        if ($category === 'real-estate' && ($capabilities['property_management'] ?? false)) {
            $modules[] = BusinessModules::PROPERTY_MANAGEMENT;
            if ($capabilities['property_enquiries'] ?? false) {
                $modules[] = BusinessModules::INQUIRY_MANAGEMENT;
            }
        }

        // A trades account's service workspace is part of its core portal. Do
        // not hide the entire module when a trial/checkout account is active
        // but its plan capabilities have not been hydrated yet; feature-level
        // limits are enforced separately by the service controllers.
        if ($category === 'trades-professionals') {
            $modules[] = BusinessModules::SERVICE_MANAGEMENT;
            if ($capabilities['service_enquiry'] ?? false) {
                $modules[] = BusinessModules::INQUIRY_MANAGEMENT;
            }
        }

        if (in_array($category, ['buyers-agent', 'real-estate-agent'], true)
            && (($capabilities['buyer_profile'] ?? false) || ($capabilities['business_profile'] ?? false) || ($capabilities['buyer_briefs'] ?? false))) {
            $modules[] = BusinessModules::BUYER_MANAGEMENT;
            if ($capabilities['buyer_enquiries'] ?? false) {
                $modules[] = BusinessModules::INQUIRY_MANAGEMENT;
            }
        }

        if ($category === 'builders' && ($capabilities['projects'] ?? false)) {
            $modules[] = BusinessModules::BUILDER_MANAGEMENT;
            if ($capabilities['enquiries'] ?? false) {
                $modules[] = BusinessModules::INQUIRY_MANAGEMENT;
            }
        }

        return array_values(array_unique($modules));
    }

    public function businessType(User $user): ?string
    {
        return $user->organization?->business_type;
    }

    public function category(User $user): ?string
    {
        return $this->capabilities->category($user);
    }

    public function isAgent(User $user): bool
    {
        return $this->capabilities->isAgent($user);
    }

    public function capabilities(User $user): array
    {
        return $this->capabilities->capabilities($user);
    }

    public function verificationStatus(User $user): ?string
    {
        return $user->organization?->business_verification_status;
    }

    public function isPropertyAllowed(User $user): bool
    {
        if ($user->hasRole('super_admin') || $user->hasRole('super_admin_employee')) {
            return true;
        }

        if (!$user->hasActiveSubscriptionAccess()) {
            return false;
        }

        $modules = $this->resolve($user);

        return in_array(BusinessModules::PROPERTY_MANAGEMENT, $modules, true)
            || in_array(BusinessModules::BUILDER_MANAGEMENT, $modules, true);
    }

    public function isServiceAllowed(User $user): bool
    {
        if ($user->hasRole('super_admin') || $user->hasRole('super_admin_employee')) {
            return true;
        }

        if (!$user->hasActiveSubscriptionAccess()) {
            return false;
        }

        return $this->category($user) === 'trades-professionals' && ($this->capabilities($user)['business_profile'] ?? false);
    }

}

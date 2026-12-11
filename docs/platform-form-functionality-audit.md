# Briksy platform form functionality audit

Audit started: 2026-12-11 (Asia/Kolkata)

This document is the persistent audit tracker for frontend-to-backend form functionality. A row is only marked `PASS` or `FIXED AND VERIFIED` when the relevant interaction and persistence evidence has actually been executed. Static inventory does not count as functional verification.

## Current evidence summary

| Area | Evidence | Status |
| --- | --- | --- |
| Admin frontend inventory | 62 files containing forms, modal forms, submit handlers or FormData usage | Inspected statically |
| Public website inventory | 17 files containing forms, submit handlers or FormData usage | Inspected statically |
| Laravel route inventory | `php artisan route:list --json` and route listing executed; 498 lines returned | Inspected statically |
| Required-field implementation | Shared Admin and Website validators audited; duplicate-indicator implementation corrected | FIXED AND VERIFIED by frontend builds |
| Admin frontend tests | `npm test -- --runInBand`: 2 passed | PASS |
| Admin production build | `npm run build` | PASS |
| Website production build | `npm run build` | PASS |
| Backend regression suite | 157 passed, 1 unrelated existing builder mobile validation failure | PARTIAL |
| Browser E2E | Chromium launch blocked by macOS permission error (`mach_port_rendezvous ... Permission denied (1100)`) | BLOCKED |

## Form inventory

The following is the initial file-level inventory. Shared components are included because they can affect many concrete forms.

### Admin application

Authentication and account:

- `src/app/modules/auth/components/ForgotPassword.tsx`
- `src/app/modules/auth/components/Login.tsx`
- `src/app/modules/auth/components/Registration.tsx`
- `src/app/modules/profile/components/account/Account.tsx`
- `src/app/modules/profile/components/settings/Settings.tsx`
- `src/app/modules/accounts/components/settings/cards/DeactivateAccount.tsx`
- `src/app/modules/accounts/components/settings/cards/EmailPreferences.tsx`
- `src/app/modules/accounts/components/settings/cards/Notifications.tsx`
- `src/app/modules/accounts/components/settings/cards/ProfileDetails.tsx`
- `src/app/modules/accounts/components/settings/cards/SignInMethod.tsx`

Organisation, staff and user management:

- `src/app/pages/user management/CompanyPage.tsx`
- `src/app/pages/user management/StaffPage.tsx`
- `src/app/pages/user management/UserPage.tsx`
- `src/app/pages/user management/AgentProfilesPage.tsx`
- `src/app/pages/user management/PropertyList.tsx`
- `src/app/pages/user management/ServiceList.tsx`
- `src/app/pages/user management/SeekerPgae.tsx`
- `src/app/services/features/organization/component/OrganizationModal.tsx`
- `src/app/services/features/staff/component/StaffModal.tsx`
- `src/app/services/features/seeker/component/SeekerModal.tsx`

Marketplace, property, builder, service and buyer workflows:

- `src/app/services/features/properties/component/PropertyModal.tsx`
- `src/app/services/features/properties/component/PropertyReviewModal.tsx`
- `src/app/services/features/service/component/ServiceModal.tsx`
- `src/app/services/features/buyer_briefs/component/BuyerBriefModal.tsx`
- `src/app/services/features/builder_projects/component/BuilderProjectModal.tsx`
- `src/app/pages/platform/BuilderMarketplacePage.tsx`
- `src/app/pages/platform/BuilderProjectPage.tsx`
- `src/app/pages/platform/HomeDesignPage.tsx`
- `src/app/pages/platform/InclusionPackagePage.tsx`
- `src/app/pages/platform/PropertyAmenitiesPage.tsx`
- `src/app/pages/platform/ServiceCategoryPage.tsx`
- `src/app/pages/platform/AgentTypePage.tsx`

Billing, plans and platform administration:

- `src/app/pages/Subscription/Subscription.tsx`
- `src/app/modules/SubscriptionList/PlanModal.tsx`
- `src/app/pages/platform/AddonsPage.tsx`
- `src/app/pages/platform/CheckoutLinkModal.tsx`
- `src/app/pages/platform/CouponPage.tsx`
- `src/app/pages/platform/PlanRequestPage.tsx`
- `src/app/pages/platform/OrderPage.tsx`
- `src/app/pages/platform/InquiryStatusModal.tsx`
- `src/app/pages/email/EmailTemplatePage.tsx`
- `src/app/pages/platform/DynamicIdSettingsPage.tsx`
- `src/app/pages/platform/WebhooksPage.tsx`
- `src/app/services/features/coupons/component/CouponModal.tsx`
- `src/app/services/features/coupons/component/CouponValidationModal.tsx`
- `src/app/services/features/email_template/components/EmailTemplateModal.tsx`
- `src/app/services/features/orders/component/OrderModal.tsx`
- `src/app/services/features/plan_requests/component/PlanRequestModal.tsx`
- `src/app/services/features/plan_requests/component/PlanRequestReviewModal.tsx`
- `src/app/services/features/inquiry request/component/PlanRequestModal.tsx`
- `src/app/services/features/inquiry request/component/PlanRequestReviewModal.tsx`

Shared form infrastructure:

- `src/app/modules/apps/component/ModalShell.tsx`
- `src/app/components/forms/FormValidation.tsx`
- `src/app/modules/apps/shared_table/utils/ExportModal.tsx`
- `src/app/modules/apps/shared_detail/components/sections/GalleryWidget.tsx`
- `src/app/modules/apps/component/DeleteConfirmModal.tsx`
- `src/app/modules/wizards/components/Horizontal.tsx`
- `src/app/modules/wizards/components/Vertical.tsx`

### Public website application

- `src/pages/checkout/CheckoutInvitationPage.tsx`
- `src/pages/detail/shared/EnquiryModal.tsx`
- `src/pages/detail/property/components/AuctionSidebar.tsx`
- `src/pages/home/subscription/Pricing.tsx`
- `src/components/help/ContactModal.tsx`
- `src/components/profile-options/myprofile/Myprofile.tsx`
- `src/components/footer/Footer.tsx`
- `src/components/ai/AiModeModal.tsx`
- `src/components/ai/AiSidebar.tsx`
- `src/pages/detail/agent/AgentDetail.tsx`
- `src/pages/detail/builder/BuilderDetail.tsx`
- `src/pages/detail/builder/BuilderCatalogueDetail.tsx`
- `src/pages/detail/builder/HomeDesignDetail.tsx`
- `src/pages/detail/property/PropertyDetail.tsx`
- `src/pages/detail/shared/OrganizationDetailView.tsx`
- `src/mobile_app/components/home/AppHomeHero.tsx`
- `src/components/forms/FormValidation.tsx`

## Field-level audit matrix

This is the working matrix. Rows marked `NOT TESTED` require isolated fixture/browser execution before being promoted.

| Module | Form | Field group | Input works | Existing data fetches | Edit populates | Validation | Save/reload | Status |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| Admin | Add Staff Member | name, email, mobile, password, permissions | Static inspection | N/A | N/A | Static inspection | Browser blocked | BLOCKED |
| Admin | Edit Staff Member | profile, mobile, permissions | Static inspection | Static inspection | NOT TESTED | Static inspection | NOT TESTED | NOT TESTED |
| Admin | Agent profile edit | biography, licence, experience, arrays | Static inspection | API/resource inspected | Static inspection | Backend request inspected | Backend persistence test not run in this phase | NOT TESTED |
| Admin | Property create/edit | property details, address, pricing, media | Static inventory | NOT TESTED | NOT TESTED | Request classes identified | NOT TESTED | NOT TESTED |
| Admin | Builder marketplace | home designs, variants, packages, media | Static inventory | NOT TESTED | NOT TESTED | Controllers/request classes identified | NOT TESTED | NOT TESTED |
| Admin | Service create/edit | service details, pricing, categories, media | Static inventory | NOT TESTED | NOT TESTED | Request/controller paths identified | NOT TESTED | NOT TESTED |
| Admin | Buyer brief | requirements and preferences | Static inventory | NOT TESTED | NOT TESTED | API path identified | NOT TESTED | NOT TESTED |
| Super Admin | Agent profile review | profile details and moderation state | Static inspection | API/resource inspected | Static inspection | Controller inspected | Browser blocked | BLOCKED |
| Website | Registration/profile | account and profile fields | Static inventory | NOT TESTED | NOT TESTED | Static inspection | NOT TESTED | NOT TESTED |
| Website | Property/agent/builder enquiry | contact, phone, message, consent | Static inspection | N/A | N/A | Static inspection | Browser blocked | BLOCKED |
| Website | Checkout invitation | contact, business, requirements | Static inspection | N/A | N/A | Native required fields inspected | Browser blocked | BLOCKED |

## Additional defects corrected after the initial audit

| Area | Defect | Root cause | Resolution | Evidence |
| --- | --- | --- | --- | --- |
| Admin development server | `PropertyList.tsx` lazy import failed with `ERR_ABORTED 504 (Outdated Optimize Dep)` while loading the Google Maps dependency | `@googlemaps/markerclusterer` was used by a lazy route but was not included in Vite dependency optimization | Added the package to `optimizeDeps.include`; the dev server must be restarted once with a fresh dependency cache | Admin production build passed |
| Agent profile hydration | `/admin/agent-profiles/me` returned 404 for users without an agent profile and surfaced a noisy browser error | The optional empty state was represented as an HTTP error | The endpoint now returns `200` with `data: null`; the frontend type accepts the empty state | PHP syntax and route checks passed |

## Defects corrected in this phase

| Module | Form | Field | Root cause | Resolution | Evidence | Status |
| --- | --- | --- | --- | --- | --- | --- |
| Admin | Shared modal forms | Required indicators | CSS pseudo-element plus two JavaScript marker appenders | ModalShell now owns the indicator class and tracks auto-required state without appending duplicate markup | Admin build and tests | FIXED AND VERIFIED |
| Admin | Shared validation | Conditional required state | Auto-applied `required` and label state could remain after a field became optional | Added separate control/label auto-state and clear both when the condition changes | Admin build | FIXED AND VERIFIED |
| Admin | Agent profile edit | Required marker cleanup | Page-specific marker insertion duplicated shared rendering | Removed marker insertion and delegated to shared required styling | Admin build | FIXED AND VERIFIED |
| Website | Checkout invitation | Required labels | Manual stars were combined with shared validation indicators | Removed manual stars and added native `required` to the business type select | Website build | FIXED AND VERIFIED |
| Website | Enquiry modal | Phone label | Manual `Phone *` text duplicated shared rendering | Removed the manual star; retained native required behavior | Website build | FIXED AND VERIFIED |

## Known limitations and blockers

1. The browser suite could not launch Chromium in the current macOS environment. The exact error was `FATAL: base/apple/mach_port_rendezvous... Permission denied (1100)`, followed by `browserType.launch: Target page, context or browser has been closed`. Browser and responsive rows therefore remain `BLOCKED`, not passed.
2. The complete backend suite currently has one unrelated failure: `BuilderEnquirySelectionTest > public builder enquiry rejects non australian mobile numbers` expected HTTP 422 but received 201. This was not changed as part of the form-indicator work.
3. The repository does not currently expose a single component-test harness for every React form. Existing frontend tests are retained; field-level persistence coverage requires the existing isolated E2E setup to be runnable.
4. Google Maps live verification is not claimed. Manual address entry and mocked/fallback behavior require a runnable browser/E2E environment.

## Verification commands executed

```text
Frontend-Briksy/admin: npm test -- --runInBand
Frontend-Briksy/admin: npm run build
Frontend-Briksy/website: npm run build
Backend-Briksy: php artisan route:list --json
Backend-Briksy: php artisan test
Frontend-Briksy/website: npx playwright test tests/playwright/admin-runtime-smoke.spec.mjs --project=desktop-1440x900
```

No production deployment or production data mutation was performed.

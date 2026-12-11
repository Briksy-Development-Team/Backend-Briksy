# Subscription Add-on Entitlement Audit

This is the repository audit baseline for add-ons. Database-backed counts and payment lifecycle results must be refreshed against an isolated environment before any production decision.

## Discovered configured add-ons

The seed configuration contains nine add-ons, plus the Briksy Exclusive migration creates or updates a tenth stable slug.

| Stable key | Configured benefit mapping | Price configuration | Entitlement status |
| --- | --- | --- | --- |
| extra-properties | limits.properties per purchased unit | Monthly/yearly | Fixed: effective limit now applies quantity × capacity |
| extra-employees | limits.employees per purchased unit | Monthly/yearly | Fixed: effective staff limit now applies quantity × capacity |
| map-view | Feature access | Monthly/yearly | Fixed: mapped to property map capability |
| ai-features | Feature key ai | Monthly/yearly | Partially implemented: no repository-wide AI feature enforcement was found |
| priority-support | Feature key support | Monthly/yearly | Not functionally verified |
| custom-branding | Feature key branding | Monthly/yearly | Partially mapped through existing profile capability aliases |
| extra-storage | limits.gb | Usage based | Not enforced by the inspected entitlement limits |
| service-management | Feature key service_management | Monthly/yearly | Partially mapped through service capability checks |
| property-management-addon | Feature key property_management | Monthly/yearly | Feature alias only; no separate capacity mapping |
| briksy-exclusive | Promotional feature key | One-time, configured at zero | Activation path fixed for authorised zero-cost purchase; promotion scope requires business-policy verification |

## Defects fixed

1. Capacity entitlements previously ignored subscription addon quantity. Effective property and staff limits now calculate base plan limit plus the sum of active purchase quantity multiplied by configured capacity per unit.

2. Zero-priced add-ons could be displayed but could not be purchased because the checkout path rejected a zero amount. Active subscriptions can now activate configured zero-cost add-ons through a server-side transaction, with duplicate active benefits ignored.

3. Map View used the property_management feature area but was not connected to the property_map capability. The capability now recognises the stable map-view key.

4. Add-on completion now locks the subscription row before checking the checkout session, preventing concurrent duplicate webhook/verification processing for the same subscription.

5. Add-ons without a configured price are rejected by the purchase endpoint instead of producing an empty or misleading checkout.

## Verification status

Static inspection covered seed definitions, add-on models, subscription/add-on relations, capability resolution, property/staff/project/home-design enforcement call sites, checkout creation, Stripe completion/webhook handling, invoice backfill, Super Admin add-on configuration routes, and the Admin purchase UI.

The repository does not currently contain a complete isolated payment sandbox test suite for every configured add-on. Therefore payment renewal, cancellation, expiration, cross-organisation, and live Stripe browser scenarios remain NOT TESTED until executed with the project's isolated E2E fixtures and sandbox credentials.

No production records, payments, subscriptions, invoices, or refunds were modified.

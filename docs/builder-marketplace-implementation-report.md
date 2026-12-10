# Briksy Builder Marketplace — Implementation Report

## Scope

The builder module now treats a builder organisation as the owner of a public catalogue rather than using ordinary property listings as the primary design record. The catalogue is composed of:

- Builder profile, branding, service areas and FAQs
- Reusable Home Designs
- Home Design Variants
- Approved Facades
- Interior customisation options
- Reusable Inclusion Packages
- Display Homes
- House and Land Packages
- Existing Builder Projects
- Builder Enquiries and catalogue analytics

## Data model and migration order

The initial marketplace schema is created by `2026_12_09_000001_create_builder_marketplace_tables.php`. Later migrations add inclusion-package relationships, media ownership and analytics. The enquiry workflow extension is added by `2026_12_10_000001_extend_builder_enquiry_workflow.php`; operational Display Home and House & Land Package fields are added by `2026_12_10_000002_extend_builder_catalogue_operational_fields.php`; builder documents use `2026_12_10_000003_add_builder_documents_to_media.php`; enquiry assignment, follow-ups, notes and status history use `2026_12_10_000004_add_builder_enquiry_follow_up.php`; `2026_12_10_000007_add_builder_media_category.php` adds reusable document categories without replacing the shared media table; `2026_12_10_000008_add_display_home_slugs.php` adds backward-compatible Display Home slugs; `2026_12_10_000009_create_builder_catalogue_approval_events.php` records publication transitions for Display Homes and House & Land Packages; `2026_12_10_000010_create_builder_profile_approval_events.php` records Builder Profile approval/rejection history and reasons; and `2026_12_10_000011_add_land_listing_to_builder_packages.php` links packages to an organisation-owned published land listing without duplicating it.

Media remains on the shared `media` table. Home designs, display homes and packages reference that table through nullable ownership columns; this avoids creating a second media subsystem.

The core relationships are:

```mermaid
erDiagram
    ORGANIZATIONS ||--o| BUILDER_PROFILES : owns
    ORGANIZATIONS ||--o{ HOME_DESIGNS : publishes
    HOME_DESIGNS ||--o{ HOME_DESIGN_VARIANTS : has
    HOME_DESIGNS ||--o{ HOME_DESIGN_FACADES : offers
    HOME_DESIGNS ||--o{ HOME_DESIGN_INTERIOR_OPTIONS : offers
    HOME_DESIGNS }o--o{ INCLUSION_PACKAGES : includes
    HOME_DESIGNS ||--o{ DISPLAY_HOMES : demonstrated_by
    HOME_DESIGNS ||--o{ HOUSE_LAND_PACKAGES : packaged_as
    HOME_DESIGNS ||--o{ BUILDER_ENQUIRIES : selected_in
    ORGANIZATIONS ||--o{ BUILDER_ENQUIRIES : receives
    HOME_DESIGNS ||--o{ BUILDER_ANALYTICS_EVENTS : measured_by
    DISPLAY_HOMES ||--o{ BUILDER_CATALOGUE_APPROVAL_EVENTS : audited_by
    HOUSE_LAND_PACKAGES ||--o{ BUILDER_CATALOGUE_APPROVAL_EVENTS : audited_by
```

The migration is additive and safe to rerun through Laravel's migration tracking. Existing builder-project records are audited by:

```bash
php artisan briksy:builder-project-audit
php artisan briksy:builder-project-audit --apply
```

Use `--apply` only after reviewing the report. Ambiguous records are reported rather than guessed. Confident converted records retain their original Builder Project and clone existing shared media and marketing reels onto the draft Home Design; reruns skip designs identified by the legacy reference.

The read-only audit against the current local database found 22 legacy records: 10 confidently classified as candidate Home Designs, 10 classified as physical projects, and 2 marked `needs_review` because their legacy type does not identify a safe catalogue destination. The audit made no changes. The 10 candidate records can be converted into draft Home Designs after business review with `--apply`; the 10 physical projects should remain in the physical-project workflow until their Display Home or House & Land Package data is supplied.

## API surface

Public endpoints include builder profile/project/catalogue retrieval, Home Design search and detail, Display Home and House & Land Package detail, land compatibility checks, favourites, builder enquiry submission and analytics event tracking. Home Design search supports builder/state, lot-dimension and customisation filters plus price, popularity and recency sorting; the public comparison flow supports up to four designs.

Admin and Super Admin endpoints cover Home Designs, builder profiles, Display Homes, House and Land Packages, Inclusion Packages, Builder Enquiries and builder analytics. Home Designs can be duplicated into a new draft with child option IDs remapped and shared media associations retained. Home Design submit/approve/reject/archive/restore actions append immutable approval events with actor, status transition and rejection reason; Display Home and House & Land Package publication, approval, archive and restore actions now append the shared catalogue approval event log. Enquiry responses include the source entity, customer context and immutable selection snapshot; submissions notify the owning organisation's permitted staff and authenticated customers, with route throttling for public submissions. Builder enquiries support tenant-scoped search/status/type filters and CSV export; organisation admins and Super Admins can also export filtered builder analytics events as CSV. Super Admins can manage reusable Inclusion Packages across builder organisations with explicit organisation ownership.

Home Design search supports text, bedrooms, bathrooms, storeys, price, floor area, category, collection, service area, Display Home availability, House and Land Package availability and sorting. Display Home records now retain village, appointment, contact, accessibility, temporary closure and availability metadata. House and Land Packages now retain estate/lot, land and house areas, additional costs, construction status, availability status and inclusions. Builder profiles, Home Designs, Display Homes and House & Land Packages can upload shared-media documents. New uploads can be categorised as information packs, design or collection brochures, standard inclusions, upgrade packages, technical specifications or general documents; the category is exposed in published public records and existing documents remain compatible as `general`.

## Enquiry workflow

Builder enquiries retain organisation and source entity IDs, enquiry type, land status, budget, timeline, preferred contact method, privacy acknowledgement, customer message, preferences and a server-generated selection snapshot. The snapshot captures the published design, variant, facade, interior options, inclusion packages and prices at submission time. Admins can assign enquiries to organisation staff, set follow-up dates, save internal notes and review an immutable status/workflow event history.

Supported lifecycle states are `new`, `contacted`, `consultation_scheduled`, `quotation_in_progress`, `quotation_provided`, `qualified`, `converted`, `closed` and `lost`. Existing mobile clients remain compatible when they do not yet send the optional privacy field; the web builder flow is responsible for collecting it.

## Public experience

The website includes a dedicated Home Design detail route, public catalogue search, compare and save actions, builder branding/FAQs, selection controls, fixed-facade handling for single-facade designs, variant-specific specifications/pricing/floorplans, preliminary land compatibility checks, Display Home and House & Land Package detail routes, media galleries, in-page floorplan previews, Google-only Display Home multi-location maps with embed fallback, Google Maps directions for physical catalogue entities, SEO metadata and analytics events. Public Home Design, Display Home and House & Land Package APIs resolve both SEO slugs and legacy UUID URLs. Builder profile and Home Design visits, design shares, saves and option selections are recorded from the public website. Builder admins manage FAQ question/answer pairs through an ordered editor with add, remove, move-up and move-down controls; public information-pack downloads remain available alongside an `information_pack` enquiry request.

Home Design locations are not treated as ordinary property locations. Maps are only exposed for physical Display Homes and House & Land Packages.

## Entitlements and publication

Builder-specific admin routes are permission/module protected. Public catalogue queries return published records only; archived, draft and rejected records remain available to authorised management workflows but are excluded from public responses. Enquiry communications can be logged by permitted tenant staff or Super Admins with channel, direction, subject, body and occurrence time, and are returned alongside the enquiry history. Due follow-ups are checked every minute by the scheduler and notify the assigned staff member, or permitted organisation staff when unassigned, with a deduplicated reminder. Home Designs, Display Homes and House & Land Packages now reuse the existing builder `Projects`/`Project Listings` plan capabilities and limits, while allowing explicit resource feature names in future plans.

## Verification evidence

- `php -l` passes for the modified builder model, controllers and migration.
- `php artisan test --filter=BuilderEnquirySelectionTest` passes: 27 tests, 151 assertions, including API creation of reusable designs without physical addresses, tenant-validated house-and-land links to available published land listings, hiding packages and rejecting enquiries when linked land later becomes sold, server-side design-variant limits, automatic selection of a sole approved facade, slug-based Home Design/Display Home/House & Land Package detail resolution, categorised document upload coverage, catalogue publication approval-history coverage, Super Admin Builder Profile approval/rejection history, Super Admin Inclusion Package management, public search filter/sort coverage, immutable pricing snapshot coverage, non-destructive legacy media/reel migration, preservation of linked child IDs during Home Design edits, Australian mobile validation for builder enquiries, Super Admin catalogue rejection with reasons, and hiding published builder profiles, builder projects, catalogue records, public enquiries, analytics events and stale child enquiries when their builder profile or parent design is unpublished.
- Website production build passes.
- Admin production build passes.
- Playwright admin runtime smoke passes: both `/login` and `/auth/login` rendered successfully at the desktop 1440×900 profile.
- After applying all pending migrations, the local public Home Design, Display Home and House & Land Package search endpoints each returned HTTP 200; the local database currently has no published catalogue rows, so the verified response data is empty.
- The read-only legacy audit completed successfully: 22 records inspected, 10 candidate Home Designs, 10 physical projects and 2 ambiguous records requiring review; no records were changed.
- Home Design child edits now update existing variants, facades and interior options by ID and archive removed options, preventing edits from detaching linked Display Homes and House & Land Packages.
- Builder plan capabilities now support an explicit `Design Variants` feature/limit when configured, with guarded create and update flows; legacy plans without that feature continue to use the existing behaviour.
- The backend exposes `sitemap-builders.xml`, containing only published builder profiles, published catalogue records, and available house-and-land packages; deployment should proxy this route from the public website domain if the API and website use different origins.
- Full backend suite: 158 passed (820 assertions). The focused builder suite is green at 27 tests / 151 assertions, including dependent-record guards, profile approval-history auditing, land-listing association validation and configured variant-limit enforcement. The suite includes the platform-wide Australian `+61` mobile validation and the current published-property edit workflow.

The full backend suite is green after updating the affected fixtures to the current Australian mobile, password and published-property workflow rules.

## Known limitations

- The local database currently contains no published builder catalogue rows, so runtime public API checks prove the endpoint and publication filtering but return empty data. A builder must publish records, or the audit command must create drafts for review, before a populated storefront can be verified.
- Authenticated end-to-end browser coverage for builder creation, approval and enquiry submission remains staging-dependent because local builder credentials were not supplied; the unauthenticated admin login smoke test passes.
- The public Home Design detail page consumes associated Display Home and House & Land Package data from the API. Document categories are available in the API and Home Design admin upload form; dedicated category-specific presentation sections remain a future content-design increment.
- Enquiry communications include in-app/email notifications plus a permission-protected communication history for permitted organisation staff and Super Admins. Due follow-up reminders are scheduled and deduplicated; external two-way delivery remains a future workflow increment.
- Analytics records the event primitives, summary metrics, daily historical activity series, evidence-based insights and tenant-scoped raw event CSV export. Unique-visitor attribution remains bounded by the identifiers available at event time.

## Deployment

1. Deploy backend code and run `php artisan migrate --force`.
2. Run the builder audit command and review ambiguous records.
3. Build and publish the admin and website bundles.
4. Verify published builder profile, Home Design detail, enquiry submission and admin enquiry status update with a non-production account.

The communications migration uses an explicit short MySQL index name and is safe to resume if a prior deployment created the table before failing while adding the index.

## Rollback

Do not delete marketplace data as a rollback mechanism. Revert the application bundle first. If schema rollback is required, take a database backup and roll back only the latest additive migration after confirming no newer records depend on its columns.

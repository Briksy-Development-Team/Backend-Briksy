# Builder marketplace migration

The new builder marketplace keeps `builder_projects` as the source of truth for genuine physical developments and adds reusable catalogue records in `home_designs`.

## Audit first

Run the audit in the backend directory:

```bash
php artisan briksy:builder-project-audit --json > storage/app/builder-project-audit.json
```

The audit is read-only. It classifies records as:

- `physical_project`: retained in the existing Builder Projects workflow.
- `candidate_home_design`: eligible for an explicit draft Home Design conversion.
- `needs_review`: ambiguous; no automatic conversion is attempted.

Use `--organization=<uuid>` to inspect one builder at a time.

## Create draft designs

After reviewing the report, run:

```bash
php artisan briksy:builder-project-audit --organization=<uuid> --apply --json
```

The command is idempotent. It creates only draft Home Designs for confident candidates, records the legacy project UUID in the design reference, and never deletes or changes the legacy project. Existing project media and marketing reels are cloned to the new draft Home Design while the original legacy associations remain intact; the JSON report records migrated counts.

Converted designs must be reviewed by the builder and submitted through the normal approval workflow before publication.

## Deployment order

1. Back up the database and storage.
2. Deploy backend code and run `php artisan migrate --force`.
3. Run the read-only audit and review ambiguous records.
4. Apply only reviewed organisation batches.
5. Deploy the admin and website builds.
6. Verify public visibility, enquiry snapshots and analytics in staging.

## Public catalogue API notes

The public catalogue exposes reusable designs and their related catalogue records without treating them as properties:

- `GET /api/seeker/home-designs` and `GET /api/seeker/home-designs/{id}`
- `GET /api/seeker/organizations/{organization}/display-homes`
- `GET /api/seeker/display-homes/{id}`
- `GET /api/seeker/organizations/{organization}/house-land-packages`
- `GET /api/seeker/house-land-packages/{id}`
- `POST /api/seeker/home-designs/{id}/land-compatibility`

Uploaded catalogue media is returned in `media` with a stable public media URL. Legacy `images` JSON is retained as a fallback for migrated records. Public detail endpoints return only published records and hide display homes/packages whose linked design is not published.

Builder enquiries validate selected variants, facades, interior options and inclusion packages against the published design. The API stores a server-generated `selection_snapshot`, so later catalogue edits do not rewrite the customer's original selection.

The land compatibility endpoint compares supplied width, depth and area against the selected design/variant minimums and returns `potentially_compatible`, `potentially_incompatible` or `insufficient_information`. It is advisory only and never replaces a builder, council or site assessment.

## Rollback

The conversion command is non-destructive. To roll back a conversion, archive the created draft Home Designs using the recorded `created_home_design_id`; do not delete the legacy Builder Projects. If the migration itself must be rolled back, follow the normal Laravel migration rollback procedure only before dependent marketplace data is created.

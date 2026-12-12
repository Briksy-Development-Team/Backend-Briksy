# Archive and Restore Standardisation

## Scope

Archive and restore lifecycle handling was audited for Properties, Services, Builder Projects and Builder Home Designs across the admin and Super Admin management flows.

## Implemented changes

- Management row actions now expose only the valid operation for the current record:
  - active/non-archived: `Archive`
  - archived/inactive: `Restore`
- Updated Property Management, Service Management, Builder Projects and Builder Home Designs action menus.
- Builder Home Designs now have Builder Admin and Super Admin Archive/Restore actions, archived filtering, status badges and confirmation dialogs.
- Home Design public APIs already require the published status, so archived designs are excluded from public search, detail, enquiry and related catalogue flows.
- Home Design restore returns Builder Admin records to the private workflow and requires the normal submit/approval path before public visibility. Super Admin restore no longer silently publishes a design.
- Added `archived_from_status` to Properties, Builder Projects and Home Designs. New archive operations preserve the previous workflow status; restore uses it when safe and clears the metadata. Legacy archived records without metadata use the existing safe defaults.
- Builder Project restore no longer blindly overwrites a construction/workflow status with `Published`.
- Existing organization ownership checks, permission middleware, approval events and soft deletion remain in place. Archive does not delete record data or media.

## Entitlements and public visibility

Home Design creation, duplication and Builder Admin restoration continue to use the central `PlanCapabilityResolver`; archived designs are excluded from the active Home Design capacity count. Existing public queries and enquiry guards require `published`, so archived records cannot be publicly actionable.

No subscription policy was changed for Properties, Services or Builder Projects. Media is not deleted during archive or restore.

## Migration

`2026_12_12_000001_add_archived_from_status_to_lifecycle_records.php` adds nullable, backward-compatible metadata columns. It does not archive or modify existing records. Rollback drops only the new metadata columns.

## Verification executed

- Admin `npx tsc --noEmit`: passed.
- PHP syntax checks for all changed models, controllers and migration: passed.
- Targeted Laravel feature run was attempted. Most selected Builder Enquiry and Property Workflow tests passed, but the run reported two pre-existing/unrelated failures (`public builder enquiry rejects non australian mobile numbers` and `builder catalogue features use legacy project plan entitlements`) before the process was stopped. It is not a clean regression pass.

Browser-based Playwright scenarios, the full Laravel regression suite, database migration execution and production deployment were not run in this environment. No screenshots are claimed.

## Verification matrix

| Module | Archive | Restore | Status filter | Public exclusion | Entitlement check | Browser verified |
| --- | --- | --- | --- | --- | --- | --- |
| Properties | Implemented and permission-protected | Implemented and permission-protected | Existing Archived filter | Existing workflow/public scopes | Existing policy preserved | Not run |
| Services | Implemented as inactive state | Implemented as active state | Existing service list behavior | Existing inactive service scopes | Existing policy preserved | Not run |
| Builder Projects | Implemented with prior-status preservation | Implemented with prior-status restoration | Existing Archived filter | Existing published-only public scopes | Existing policy preserved | Not run |
| Builder Home Designs | Implemented in Builder and Super Admin flows | Implemented with approval-safe restoration | Existing Archived filter | Published-only public APIs/enquiries | Central catalogue entitlement on Builder restore | Not run |

## Remaining follow-up

The requested full E2E matrix requires the isolated E2E database, seeded accounts, running Laravel services and browser runtime. Those scenarios should be executed before production release, especially subscription downgrade/restore, cross-organization API isolation and responsive confirmation dialogs.

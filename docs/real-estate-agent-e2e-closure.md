# Real Estate Agent Module — E2E Closure

## Final verification

- Super Admin browser login, pending-profile review, approval, rejection and suspension were exercised against the isolated services.
- Suspension returned the public agent profile as `404`, removed the agent from the property's public agent contact list, and restored organisation fallback contact behaviour. The profile was restored to `published` for subsequent checks.
- Historical fixture data was preserved during deactivation: the test agent retained its enquiry and analytics-event rows after suspension and restoration.
- The Admin dashboard was opened in a browser and displayed enquiry activity.
- Agent analytics event capture and tenant-scoped analytics summaries were verified through the real API. There is currently no dedicated agent analytics dashboard route in the Admin portal; this is documented rather than represented as browser-verified UI coverage.
- Cross-organisation profile, analytics and property-assignment requests were rejected. Agent self-approval returned HTTP 403.

## Isolated E2E environment

The fixture environment uses a separate SQLite database and test-only runtime settings:

```bash
cd Backend-Briksy
E2E_TEST_PASSWORD='local-test-password' \
E2E_DB_PATH=/private/tmp/briksy-e2e.sqlite \
./scripts/prepare-e2e.sh
```

The preparation script refuses paths that are not named as E2E SQLite databases, runs migrations and `BriksyE2ETestSeeder`, and writes the fixture manifest to `storage/app/e2e/fixtures.json`. Use a test-only password supplied through the shell; no password is committed.

Start the isolated services with `APP_ENV=e2e`, `DB_CONNECTION=sqlite`, `DB_DATABASE` set to the E2E path, `MAIL_MAILER=array`, `QUEUE_CONNECTION=sync`, and explicit loopback CORS/API origins. The website and Admin loopback API overrides are development-only environment variables; production builds use their deployed API configuration.

## Reproducing verification

```bash
# Backend regression
cd Backend-Briksy
php artisan test --without-tty

# Admin and website production builds
cd ../Frontend-Briksy/admin && npm run build
cd ../website && npm run build

# Responsive browser suite; run serially with the local single-process API
PHASE5_API_BASE_URL=http://127.0.0.1:8001 \
npx playwright test tests/playwright/organization-details.spec.mjs \
  --project=desktop-1440x900 \
  --project=laptop-1024x768 \
  --project=tablet-768x1024 \
  --project=mobile-390x844 \
  --project=mobile-375x812 \
  --workers=1
```

Test screenshots, traces and diagnostics remain under `Frontend-Briksy/website/phase4-results/`; additional closure screenshots are stored there or in the local temporary evidence directory.

## Staging deployment

1. Deploy the backend application bundle to staging.
2. Confirm the staging environment and database are not production before changing schema.
3. Run the additive migrations:

   ```bash
   php artisan migrate --force
   ```

4. Build and publish the Admin and public website bundles:

   ```bash
   cd Frontend-Briksy/admin && npm ci && npm run build
   cd ../website && npm ci && npm run build
   ```

5. Configure the deployed API origin, CORS origins, queue/mail settings and storage through staging secrets/configuration. Do not copy the local E2E SQLite path or test credentials into staging or production.
6. Verify login, agent profile publication, enquiry routing, property fallback and tenant isolation with staging-only accounts.

No production deployment or production data mutation was performed by this closure work.

## External limitation and release decision

Google Maps live integration remains limited by the external `BillingNotEnabledMapError`. No Google Cloud billing, API key or credential was changed. Application map fallback and diagnostic coverage are separate from live billing verification.

**Real Estate Agent module:** Ready for staging; feature-complete for the verified scope.

**Overall Briksy platform:** Ready for staging only; production readiness remains conditional on the separate Google Maps billing/integration decision and the normal platform release controls.

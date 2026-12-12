# Builder subscription entitlement enhancement

Builder plan features are stored as editable plan feature rows and resolved by `PlanCapabilityResolver`.

## Supported builder capacities

- Home Designs
- Properties
- Projects
- Images
- Videos
- Team Members
- Reels

Home Designs, Properties and Projects are separate catalogue capacities. An archived design is not counted for creation, while existing records remain available after a downgrade. New media is checked by `PublicMediaEntitlementService` before storage; home-design floorplans share the image allowance, and videos are independent.

Add-ons can contribute capacity through their `limits` JSON using the keys `home_designs`, `projects`, `images`, `videos`, `properties` or `employees`. Quantity is multiplied by the configured per-unit capacity.

## Enforcement points

Home design create, duplicate and restore, project creation, property creation, and home-design/project/property media uploads are checked server-side. The admin UI shows the configured plan values and provides client-side guidance, but server-side checks remain authoritative for API, staff and concurrent requests.

## Seed data and plan editing

The subscription plan seeder includes illustrative Builder Growth and Builder Enterprise feature rows for local/demo environments. It is not a production migration and should only be run when updating seeded demo plans is intended. Existing commercial plan rows are not changed automatically by application boot.

Numeric plan values must be whole numbers greater than or equal to zero. A disabled configured feature has zero capacity; a missing legacy feature keeps the existing fallback behaviour where supported.

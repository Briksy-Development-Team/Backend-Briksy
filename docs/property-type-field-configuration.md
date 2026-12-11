# Property type field configuration

This document describes the implemented applicability source used by the property-type endpoint and the Admin Add/Edit Property form. The backend class is `app/Support/Properties/PropertyTypeApplicability.php`.

The database currently seeds these property types:

| Category | Property types |
| --- | --- |
| Residential | Retirement Living, House, Land, Townhouse, Acreage, Apartment and Unit, Rural, Villa, Block Of Units |
| Commercial | Commercial, Office, Shop, Warehouse, Showroom, Industrial, Retail |

## Common fields

Title, description, category/type, listing purpose, transaction status, pricing, address, Australian location fields, media, features, organisation association, status and existing approval metadata remain common form/API fields.

## Measurement applicability

| Category | Property type | Applicable measurements | Residential Bedrooms/Bathrooms |
| --- | --- | --- | --- |
| Residential | House, Townhouse, Acreage, Rural, Villa, Block Of Units, Retirement Living | Bedrooms, bathrooms, car spaces, land area, floor area | Yes |
| Residential | Apartment and Unit | Bedrooms, bathrooms, car spaces, floor area | Yes; no individual land area |
| Residential | Land | Land area | No |
| Commercial | Office | Car spaces, land area, floor area, internal/carpet area | No |
| Commercial | Shop, Retail, Showroom | Car spaces, land area, floor area, internal/carpet area | No |
| Commercial | Warehouse, Industrial | Car spaces, land area, floor area | No |
| Commercial | Commercial or future commercial type | Car spaces, land area, floor area | No |

The API returns these capabilities with each active property type. The frontend uses that response for both Add and Edit forms. If the response is unavailable while a category is selected, the frontend falls back to the same safe category rules: commercial types do not show bedrooms or bathrooms, and residential Land only shows land area.

## Submission and backend policy

The frontend removes non-applicable measurement values from the active submission payload. Laravel validation also rejects a non-empty incompatible measurement submitted directly to the API with a field-level validation error. Existing database values are not deleted by this change; incompatible legacy values are not made active by the new form.

Dynamic property features continue to use the existing `property_feature_groups`, `property_features` and property-feature pivot architecture. No duplicate attribute system or taxonomy was introduced.

## Adding a new property type

1. Add or configure the type through the existing property type management/migration path.
2. Add its measurement applicability to `PropertyTypeApplicability::measurements()` when it does not fit an existing category/slug rule.
3. Add backend and frontend regression coverage for the new type.
4. Verify public resources and search filters before enabling publication.

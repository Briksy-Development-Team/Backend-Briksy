# Property address-based title policy

Property listings use the structured Australian address as their canonical current title. The backend formatter is `app/Support/Properties/PropertyAddressFormatter.php` and is applied by both Admin and Super Admin create/update controllers. The frontend uses the matching `propertyAddress.ts` helper only for the live preview; the backend remains authoritative.

## Formatting rules

- Address line 1 is combined with suburb, state and postcode using comma-separated components.
- Address line 2 is treated as a unit-like identifier. A numeric unit before a numeric street number becomes `12/85 Collins Street`; labels such as `Suite 5`, `Shop 4` and `Level 3` use a comma.
- Empty components are omitted.
- Whitespace and duplicate separators are normalised.
- Existing formatted/full address text is used when structured locality fields are unavailable.
- No address is fabricated. An incomplete draft uses `Untitled Property Draft` unless a legacy fallback title is required for compatibility.
- Existing property IDs, URLs, descriptions, media, assignments, enquiries, analytics and approval status are not changed by title regeneration.

## API behavior

The `title` request field is now optional. If address data is present, Admin and Super Admin create/update endpoints derive and persist the canonical title, ignoring any marketing title supplied by a client. Legacy clients may still send `title`; it is only used as a compatibility fallback when no address is available. New UI forms no longer expose an editable Property Name field.

## UI behavior

Add and Edit Property display a read-only `Property Listing Title` preview beneath the address editor. The preview updates as address components change. Marketing text remains in the Description field.

## Migration and privacy

No production migration was executed. Existing records are not overwritten in bulk. A future migration must provide dry-run output for complete, incomplete and ambiguous addresses before changing legacy titles. The current platform does not expose a separate confidential-address title policy; public title privacy therefore follows the existing public address/resource behavior and requires a separate approved privacy change if withheld addresses are introduced.

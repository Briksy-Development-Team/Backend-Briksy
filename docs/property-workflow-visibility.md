# Property workflow visibility rules

These rules reflect the existing implementation and staging verification documentation. They preserve the distinction between approval/public visibility and location verification/publication state.

| Current status | Action | Required condition | Next status | Public visibility |
|---|---|---|---|---|
| Draft | Submit/create | Valid property payload | Pending Review | No |
| Pending Review | Approve | No location verification required for approval | Approved, or Published when already location-verified | Yes |
| Pending Review | Reject | Rejection reason | Rejected | No |
| Approved | Verify location | Super-admin verification permission | Published | Yes before and after verification |
| Approved | Edit non-address fields through normal admin flow | Valid edit | Approved | Yes |
| Approved | Edit address/location fields | Valid edit | Pending Review | No |
| Published | Edit non-address fields or media through normal admin flow | Valid edit | Published | Yes |
| Published | Edit address/location fields | Valid edit | Pending Review | No |
| Published | Unverify location | Super-admin verification permission | Published | Yes; verification is a quality/map attribute |
| Any non-terminal public state | Archive/deactivate/delete | Authorized action | Archived, soft-deleted, or inactive | No |

The public property listing and detail APIs use `PropertyListing::visibleToSeekers()`, which includes `Approved` and `Published` and excludes Draft, Pending Review, Rejected, Archived, and soft-deleted rows. Organization-filtered property results and Builder property sections use the same public query path.

The organization-admin update controller intentionally distinguishes ordinary edits from address/location edits: price, description, amenity, and media-only changes preserve an approved/published state, while changes to address, coordinates, suburb, state, postcode, country, or place ID resubmit a public property for review and remove it from public visibility until approved again.

The previous `PropertyWorkflowVisibilityTest` failures asserted an older contract in which approved properties were hidden and ordinary published edits forced `Pending Review`. The current code comments, commit history, and staging verification document explicitly describe the current contract above, so the regression expectations were corrected rather than changing the workflow implementation.

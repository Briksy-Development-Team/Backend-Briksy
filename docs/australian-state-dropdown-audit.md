# Australian State and Territory Dropdown Audit

## Canonical values

Geographical Australian state/territory fields use the codes NSW, VIC, QLD, WA, SA, TAS, ACT, and NT. Labels are supplied by the shared Admin AUSTRALIAN_STATES list and the backend AustralianState rule normalises full names and case variants before persistence.

## Changes applied

| Area | Field | Before | After | Status |
| --- | --- | --- | --- | --- |
| Admin properties | Add/Edit Property state | Free text | Shared Australian state selector | Implemented |
| Admin builder projects | State | Free text | Shared selector; backend rule and normalisation | Implemented |
| Admin display homes/packages | State | Free text | Shared selector; backend rule and normalisation | Implemented |
| Admin registration | State/Territory | Free text | Canonical selector; ABN verification is normalised | Implemented |
| Admin property list/map | State filter | Free text filter | Canonical options | Implemented |
| Organisations, agent licence state | Existing backend state rule | Existing validation | Retained and shared with property flows | Verified |

## Scope notes

The audit distinguishes geographical state fields from workflow/status fields. Search-only text fields and public display values were not changed into selectors. Existing records are accepted when they contain a canonical code or a recognised full state name; newly submitted geographical values are validated and stored as canonical codes.

## Verification

Static repository inspection covered Admin geographical state inputs, builder catalogue/project controllers, property request rules, organisation registration, agent licence state, and property filters. Automated frontend build and backend focused tests are the verification steps for this change. Browser verification remains environment-dependent and must be reported separately from static inspection.

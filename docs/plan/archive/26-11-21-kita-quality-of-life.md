# Kita Quality of Life

Created and completed `26-11-21`. Branch `feat/kita-qol` from `staging`.

## Scope

- [x] Preserve error status, access boundaries, JSON and retry metadata. Use the approved light and dark PNGs for 403, 404, 429 and 500.
- [x] Offer Make a Wish on a genuine name miss in a loaded public directory, with the selected town carried over.
- [x] Deliver each flashed write notification once and retain up to four per tab. The fifth evicts the oldest. After six seconds, the preview folds into a count that can reopen the stack.
- [x] Verify targeted PostGIS and frontend cases, production build, design and privacy, and browser behavior at desktop and phone widths.

## Change History

| Date | Change | Reason |
| :- | :- | :- |
| `26-11-21` | Approved error artwork and recovery actions, search to wish, and four-message toast stack | Preserve a next step after errors or empty search and keep recent write feedback available |

## Verification

- PostGIS scope covering error recovery, public wishes, Capitol workspace writes, the public directory, and app sessions passed 93 tests and 704 assertions. The isolated error-response rerun passed 5 tests and 107 assertions after the retry timestamp and test-fixture corrections. Pint and PHPStan passed.
- The directory and toast frontend tests passed 9 cases. Formatting, lint, TypeScript, and the production build passed. The build retained the large-chunk advisory.
- Isolated Edge at 1440 px light and 375 px dark verified the real 404 and error artwork. The 403, 429 and 500 view controls were exercised with controlled response props. Verified the live directory’s town handoff, retained input focus, and zero application requests during loaded search and notification interactions.
- Browser flash fixtures exercised initial delivery, duplicate IDs, fifth-message eviction, keyboard collapse and focus return, touch dismissal, and Back/Forward. The timed preview became an expandable count. Mobile placement cleared the bottom navigation and the checked views had no horizontal overflow or JavaScript errors.
- Design review confirmed the existing directory layout, one wish action, token surfaces, reachable controls, and reduced-motion handling. Privacy review found no new data exposure. P8, P10, P12, P13, P14, and P15 hold for the changed surfaces. P1–P7, P9 and P11 are outside the changed data paths. The branch was verified with targeted checks.

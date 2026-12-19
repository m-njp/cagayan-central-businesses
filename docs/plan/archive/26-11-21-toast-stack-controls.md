# Toast Stack Controls

Created and completed `26-11-21` on `feat/kita-qol`, following the [Kita Quality of Life update](26-11-21-kita-quality-of-life.md).

- [x] Replace separate controls with a tappable stack. Tap the front card, tap outside, or press Escape to collapse.
- [x] Preserve the four-item queue, compact count after six seconds, and keyboard focus.
- [x] Verify desktop and narrow mobile layouts, including dark appearance and safe clearance above the bottom bar.

Six queue tests, lint, TypeScript, and the production build passed. Edge checks covered keyboard and touch at 1440 × 900, 375 × 812, and 320 × 240. The short viewport scrolls the older cards, and the fifth notification still evicts the oldest. The expanded stack has one interactive card and fits above mobile navigation. Screenshots used local flash fixtures.

Follow-up `26-11-21`. The owner asked for the rear cards to show above the front card. Lint, TypeScript, and build passed. Edge screenshots at 1440 × 900 light and 375 × 812 dark confirmed three visible rear layers for four notifications and toggling both ways on the same front card.

Motion follow-up `26-11-21`. The list now slides out and back behind the front card, with motion skipped for reduced motion. Lint, TypeScript, and the production build passed. Edge verified intermediate positions in both directions and immediate reduced-motion behavior at 1440 × 900 light and 375 × 812 dark. Both browser captures were encoded as animated GIFs.

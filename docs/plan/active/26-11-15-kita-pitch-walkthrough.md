---
title: "Kita Pitch Walkthrough"
created: "26-11-15"
updated: "26-11-15"
status: in-review
branch: "docs/kita-mvp-abstract"
base: staging
---

# Kita Pitch Walkthrough

## Objective

A second, simpler cut of the pitch video: the real app in a real browser with a visible cursor, clicks, key and transition sounds, timed to the owner's narration (`Kita-Script Record.m4a`, 229.76 seconds). Team Composition is a plain card and Traction is typed full screen, ending on a fade out. No music. No invented screens, maps or figures.

## Scope

- Production files live under ignored `storage/app/kita-pitch/`. No app source, package, Docker or data change. No existing `.md` altered.
- Tools installed outside the app's dependencies: ffmpeg, uv, faster-whisper (own venv), earshot (sound bank only, no MCP, no models), Playwright (own `package.json`).
- Simulated business records stay on (`CAGAYAN_SIMULATED=true` was already set) and the label stays visible.
- The voice is not cut. It is only raised to a normal level; the recording arrived at about minus 48 LUFS with a clean noise floor.

## Timing

Word times come from faster-whisper `medium.en`; names are corrected from the script.

| Section | Start | End |
| :- | -: | -: |
| Problem Statement | 0.69 | 60.63 |
| Proposed Solution | 61.37 | 98.71 |
| Target Users | 99.57 | 118.43 |
| Minimum Viable Product | 118.89 | 184.57 |
| Existing and Competing Solutions | 186.10 | 194.42 |
| Team Composition | 195.28 | 208.98 |
| Traction | 209.99 | 227.52 |

## Shot List

| Clip | Time | Screen | What happens |
| :- | :- | :- | :- |
| problemMap | 0 to 30.3 | Home map | Hover the province, click Tuguegarao City then Enrile as they are named, back to All of Cagayan, year 2014 then 2025 |
| problemText1 | 30.3 to 46.9 | Typed card | The data behind this growth is spread across many offices and platforms. Finances, population, and business records. |
| problemText2 | 46.9 to 61.3 | Typed card | Fragmented. Underutilized. Residents, businesses, and government. |
| solution | 61.3 to 99.4 | Home, Economy, Businesses, Suggestions | Map towns, Government Finances table and charts, Tuguegarao businesses, wish word cloud, wish form (not submitted) |
| usersCapitol | 99.4 to 105.1 | Staff sign-in | Demo Super Admin sign-in to the Capitol dashboard |
| usersPublic | 105.1 to 118.7 | Businesses, Economy | Category filter, a business page, finance charts |
| mvpPublic | 118.7 to 152.9 | Home, About the Data, Businesses | Municipality Overview with barangays, COA report list, population and boundary sources, BIR filter, a business with permit and years |
| mvpCapitol | 152.9 to 181.5 | Capitol Analytics, Businesses, Activity Logs | Category filter, charts and table, Assets, Liabilities, Appropriations, Allotments, Obligations rows |
| openData | 181.5 to 195.1 | About the Data | Boundary, census and COA sources |
| team | 195.1 to 209.6 | Typed card | Logo slot, St. Paul University Philippines, Adviser, Students |
| traction | 209.6 to 229.76 | Typed card | Narration typed word by word, then fade out |

## Script Lines With No Matching Screen

- "with its own APIs" (script only, not spoken): no API exists yet, so nothing on screen claims one.
- "Business sales are never disclosed": shown over the Capitol business directory, which lists public fields only.

## Change History

| Date | Change | Reason |
| :- | :- | :- |
| "26-11-15" | Plan approved; tools installed; narration transcribed; recorder, cards and assembly built | Owner request for a simple walkthrough cut |

## Version 2

Owner feedback on version 1 ("26-11-15"): liked it, but too static, some effects too loud, wanted captions and the script's own words used as motion. Version 1 is kept as `videos/kita-pitch-walkthrough-v1.mp4`.

Version 2 (`videos/kita-pitch-walkthrough-v2.mp4`) alternates motion scenes (`cards/scene.html`) with shorter live clips (`capture/clips-v2.cjs`):

| Clip | Time | Kind |
| :- | :- | :- |
| intro1 | 0 to 4.9 | Kinetic text, financial powerhouse underlined |
| introMap | 4.9 to 20.0 | Live map, Tuguegarao overview, Enrile |
| intro2 | 20.0 to 30.8 | Kinetic text, not new, scale, demand |
| problem | 30.8 to 61.3 | Kinetic text, fragmented splits, underutilized enlarged, cycle circled |
| solutionIntro | 61.3 to 70.5 | Kinetic text with the Kita logo |
| solution | 70.5 to 82.6 | Live Economy and Businesses |
| cycle | 82.6 to 99.4 | Drawn cycle: Kita, Businesses, Residents, Province |
| users | 99.4 to 118.7 | Kita is for, three audiences |
| mvpIntro | 118.7 to 123.6 | Kinetic text, already circled |
| mvpPublic, mvpCapitol | 123.6 to 171.5 | Live public pages and Capitol Analytics |
| privacy | 171.5 to 177.2 | Kinetic text, never disclosed |
| restricted, openData | 177.2 to 185.8 | Live Capitol Businesses, Activity Logs, About the Data |
| existing | 185.8 to 195.1 | Kinetic text, replace struck through |
| team, traction | 195.1 to 229.76 | Typed cards, unchanged |

Captions (`capture/captions.cjs`) run over live clips, the cycle and the users scene, with the spoken word highlighted. Kinetic and typed scenes carry the narration themselves. Effects are mixed lower. "blend" in "integrate, blend, and adapt" follows the script because the recording was unclear there.

After a dev server restart each page's first load takes over 30 seconds; run `node capture/warm.cjs` before recording live clips.

## Verification

Version 2: 1920 by 1080, constant 30 fps, 229.77 s, minus 14.3 LUFS, true peak minus 2.9 dBTP, no clipping. Thirty frames across the video were reviewed for the right screen, captions and the Simulated data label. Not verified by watching playback. Known gaps: a few live cues trail the voice by one to three seconds around 127 to 133 s, and a map panel shows grey for a moment while tiles load.

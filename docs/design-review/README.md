# Design review screenshots (`PK-00-P4-12`)

The screenshots shown for the design approval (plan B1, B3 step 5). Approved on 30 November 2026 by the parent session under the owner's delegation: accent A, ink teal `#1a7569`, and typeface A, IBM Plex Sans Arabic with IBM Plex Sans and IBM Plex Mono (conventions C6). The owner may change it at any time; it is a token change only.

- `approved/1440/` and `approved/390/`: every dev page of the approved version, desktop and phone: the style guide (`style`), the base components (`ui`), the nine page foundations (`foundation-*`), the shared components (`dev-components`, added by `PK-00-P4-13`, grown by each later shared-component step, and taken with `SCREENSHOT_ROUTES=/dev/components`) and every step of the six flows (`flow-fN-<number>-<step>`, numbered in the order of the flow).
- `approved/<width>/dev-components-print-one.png` and `-print-three.png` (`PK-00-P4-19`): the print layout on screen, taken with `SCREENSHOT_ROUTES=/dev/components,/dev/components?print=one,/dev/components?print=three`; `approved/print/`: the printed pages themselves, the PDF Chromium makes from `?print=one` (one page) and `?print=three` (three pages), each page rendered at 96 dpi with `pdftoppm -r 96 -png`.
- `pk-00-g5/1440/` and `pk-00-g5/390/` (`PK-00-P7-01`): the walkthrough of gate G5 of PK-00, the baseline of gate G7 that later packages compare with, numbered in the order of the walk: both widths `01-style` to `15-offline`, then `390/16-drawer-open` (item 9, phone only) and `1440/g6-amounts-on-screen` (gate G6's two amounts on screen). The browser's own reload with the network off (item 8) shows Chromium's error page, which a screenshot cannot capture, so it has none. Taken by `pk-00-g5/walk.js` and `pk-00-g5/g6-amounts.js` (Playwright, run with `node` from the repository root, `BASE` the address of the built frontend with `VITE_SHOW_DEV_PAGES=1` behind `deploy/compose/nginx.conf`, `OUT` the folder to write) and reduced as below; `walk.log` is what the walk printed, `expected-nav.json` the navigation of each role read from screens S1-06 part 1 and conventions C5 (gate G4).
- `pk-01-g5/1440/` and `pk-01-g5/390/` (`PK-01-P7-01`): the walkthrough of gate G5 of PK-01 on the real backend, flow F1 and the first step of F2, `01-register` to `09-second-company` at both widths, taken at device scale 2 by `pk-01-g5/walk.js` (Playwright, run with `node` from the repository root against `php artisan serve` on the database `accounting_e2e` and the built frontend's `vite preview`) and reduced to 64 colours as below; `walk.log` and `result.json` are what it printed, `g4-roles.js` and `g6-limits.js` (with their logs) check gates G4 and G6 on the same servers, and `g7-walk.log` is PK-00's walk run again for gate G7 (its screenshots equal `pk-00-g5/`, so they are not kept twice).
- `compare/1440/` and `compare/390/`: the style guide, the list page and the document form with each of the four pairs, `accent-{a|b}-type-{a|b}-*`. Accent A is ink teal `#1a7569`, B ink blue `#2e589f`; typeface A is IBM Plex, B Noto.

## Taking them again

`frontend/e2e/design-review.spec.ts` writes them to `frontend/test-results/design-review/` at device scale 1 (`npx playwright test e2e/design-review.spec.ts --trace off` in `frontend/`). They are then reduced to 64 colours and copied here, from the repository root:

```sh
python3 -c "
from pathlib import Path
from PIL import Image
src, dst = Path('frontend/test-results/design-review'), Path('docs/design-review')
for p in sorted(src.rglob('*.png')):
    out = dst / p.relative_to(src); out.parent.mkdir(parents=True, exist_ok=True)
    Image.open(p).convert('RGB').quantize(colors=64, method=Image.Quantize.MEDIANCUT, dither=Image.Dither.NONE).save(out, optimize=True)
"
```

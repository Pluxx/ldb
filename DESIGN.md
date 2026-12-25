# Design

A calm, dense tool: quiet surfaces, clear sizes, and colour only where something needs attention. The data is the most colourful thing on the
screen. LDB shares its look and its motion with the hosting panel BulwarkCP, which opens it as its database tool: both should feel like one
product. Tokens and components live in `resources/css/app.css`.

## Rules

1. **Colour means something.** What is fine is grey with a small green sign. Red, amber and blue tints are for what a person should see.
   Buttons and links are near-black (near-white in the dark theme); the dark blue of the brand
   is only in the logo, the light red `nav-mark` only at the current tree row.
2. **Three levels:** page (`bg`), sheet (`.card`: white, thin edge, radius 10), control (radius 7). Only what floats has a real shadow.
3. **Corners from one scale:** 4 (check box, small mark), 6 (badge, segment), 7 (control: `rounded-md`), 8 (groove, choice, diagram card),
   10 (sheet, menu, toast: `rounded-lg`), 12 (dialog), or fully round. Cells of the grid, the editor and dialogs on phones are square.
4. **WCAG 2.2 AA in both themes.** Text at least 4.5:1 on every surface it can sit on, edges of fields and chart colours at least 3:1.
   Targets are at least 24px. Usable at 360px, right to left and with the keyboard alone.
5. **Never colour alone.** States also have a word, a sign, a line or a shape. Links in text are underlined.
6. **One focus ring:** 2px solid in the text colour (`--o-focus`), offset 2px, inside where the surroundings clip.
7. **Dragging is optional.** Whatever can be dragged also works with a click and the keyboard.
8. **Nothing the CSP blocks:** no inline script, no `data:` image for new things, no request to another host.

## Colour

| Token | Light | Dark | Use |
|---|---|---|---|
| `bg` | `#f4f5f7` | `#101216` | page behind the sheets; the side bar is always dark |
| `surface` | `#ffffff` | `#181b20` | sheets, inputs, dialogs, top bar |
| `surface-2`, `surface-3` | `#f6f7f9`, `#eaecef` | `#1e2127`, `#292d35` | headers, hover, current item |
| `border` | `#e0e3e8` | `#2c3038` | edges of sheets, rules (decorative) |
| `border-strong` | `#7d8592` | `#7f8896` | edges of fields, 3:1 or more |
| `fg`, `muted`, `subtle` | `#14171c`, `#474e5a`, `#59616e` | `#eceef1`, `#b6bcc6`, `#9da5b1` | text, all readable |
| `accent-fill` | `#1b1f27` | `#eceef1` | filled: primary button, checked box; on it always `accent-fg`, never a fixed white |
| `accent-soft` | `#e9ebef` | `#2a2f38` | selected rows |
| `brand`, `nav-mark` | `#1e3f7d`, `#f0627a` | the same | logo; mark of the current tree row |
| `danger`, `warning`, `success`, `info` | `#c1121f`, `#8a4600`, `#17692f`, `#14559e` | `#ff9a9a`, `#f2b65c`, `#86d98f`, `#8fc1ff` | states, environment tags; each has a `-soft` tint as surface |
| `--mon-1` to `--mon-4` | `#2468bd`, `#c8511f`, `#12855a`, `#a86f00` | `#5b9df0`, `#ea7a4a`, `#35b888`, `#dba22e` | chart lines, always in this order |

A token that uses another one (`focus`, `row-selected`) is repeated in `[data-theme="dark"]`, because the dark side bar sits in a light page.
Syntax colours (`--o-syn-*`) are for SQL and JSON only.

**Logo:** `ui/logo.js` (and `resources/favicon.svg`, the same drawing): an L made of the first column and last row of a table, holding two records,
on a rounded dark blue square (`brand`; BulwarkCP's is red, so that their browser tabs differ), the records in `#c5d6f2`.
Use it at 28 or 56 px, never mirrored.

## Type

- Sizes: page title 22 (`.page-title`), section title 15, text 13 to 14, lists and tables 13, grid 12.5, `text-xs` (12.5px) the smallest text. Only
  counters on icons, types in grid headers, keys and `NULL` are smaller. No capitals, no wide tracking, no extra label above headings.
- Noto Sans for the interface, Noto Sans Mono for data, identifiers and SQL: variable fonts from `public/assets/fonts`, cut down (45 kB for
  English). Cyrillic, extended Latin and Arabic load only when a page shows them. Vietnamese, Hebrew, Hindi, Bengali, Chinese, Japanese and Korean
  use the fonts of the system, so that a word never mixes two faces.
- Icons: 1.75 stroke with round ends (`ui/icons.js`); arrows are mirrored right to left.

## Components

- **Buttons:** white with a thin edge; one filled `btn-primary` per area; `btn-danger` is outlined and filled only under the pointer; `btn-ghost`
  for toolbars.
- **Badges:** grey without an edge. `badge-danger`, `badge-warning` and `badge-info` are tinted; `badge-success` is only a green sign (give it an icon)
  and a grey word. `badge-count` is a number on an icon.
- **Choices:** `createSegmented` for one of a few words, `.choice` for one of a few cards, `createTabs` for parts of a page.
- **Tables:** thin rules, a quiet header, no bands. In the grid the chosen row is `accent-soft`, the active cell has 2px in the text colour, and
  new, changed, deleted and failed rows keep their signs.
- **Notices** (`callout`): tinted surface with an icon, no edge.
- **Side bar:** always dark (`data-theme="dark"`), full height. Its switch sits first and stays there; below the name is the version. Closed it is a rail
  with the switch and the search; the tree is then hidden from everybody. Below 1024px it is a drawer.
- **Environment stripe:** 4px across the whole window, for presets with an `env`.

## Motion

Soft, only for a change of state. Nothing waits for it: focus, keys and clicks work at once.

- Curves of Material 3: `--o-fade` (.3s) for every colour and opacity, `--o-move` (.5s) with `--o-ease` for moves, `--o-spring` for small things and
  `--o-spring-soft` for menus, dialogs and toasts, which may overshoot a little. Closing takes 220 ms.
- What is chosen is marked by one marker that glides (`.segmented`, `.tabs`, `.tree`), by CSS anchors; browsers without them mark each one by itself.
- A new page or tab fades in and rises 10px, once per page and not when its data loads again. A new theme fades the whole page in 600 ms.
- **Never animated:** rows and cells of the grid (their hover too), the editor, dragging and resizing, anything that scrolls.
- **Off** with "reduce motion" of the system (only the theme still fades) or "Animations" in the theme menu, which wins. Both set
  `<html data-motion="off">`, which `reducedMotion()` reads too, so that scripts and styles agree.
- No blur, gradients or glow; loading placeholders are the only gradient.

`tests/e2e/a11y.spec.mjs` checks corners, contrast, names, targets and reflow on every screen.

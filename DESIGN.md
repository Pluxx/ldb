# Design

White in the light theme, very dark grey in the dark one, with thin rules, square corners and a little
dark red. The data is the most colourful thing on the screen. Tokens and components live in `resources/css/app.css`.

## Rules

1. **Square corners, without exception.** `--radius-*` is cleared, so `rounded-*` utilities do not
   exist, and a base rule resets browser controls. This includes icons (square caps), charts,
   diagram cards, scrollbars, check boxes and radios.
2. **Lines, not shadows.** Surfaces are separated by 1px rules. Only what floats (menus, dialogs,
   toasts) has a shadow.
3. **WCAG 2.2 AA in both themes.** Text at least 4.5:1 on every surface it can sit on, control edges
   and chart colours at least 3:1. Targets are at least 24px.
4. **Never colour alone.** States also have a word, a sign, a line or a shape. Links are underlined.
5. **One focus ring:** 2px solid in the text colour (`--o-focus`), offset 2px, inside where the
   surroundings clip. Never remove it or replace it with a glow.
6. **Dragging is optional.** Whatever can be dragged also works with a click and the keyboard.
7. **System fonts.** Sans for the interface, monospace only for data, identifiers and SQL.

## Colour

| Token | Light | Dark | Use |
|---|---|---|---|
| `bg` | `#fafafa` | `#121212` | page behind the sheets |
| `surface` | `#ffffff` | `#181818` | sheets, inputs, dialogs, top bar |
| `surface-2`, `surface-3` | `#f4f4f4`, `#e8e8e8` | `#202020`, `#2c2c2c` | headers, hover, current item |
| `band` (CSS only) | `#f8f8f8` | `#1c1c1c` | every other table row |
| `border` | `#d9d9d9` | `#363636` | rules inside a sheet (decorative) |
| `border-strong` | `#757575` | `#8c8c8c` | edges of controls, 3:1 or more |
| `fg`, `muted`, `subtle` | `#1a1a1a`, `#4a4a4a`, `#5c5c5c` | `#ededed`, `#b8b8b8`, `#a6a6a6` | text, all readable |
| `accent-fill` | `#8a1c2a` | `#9e2334` | filled: primary button, checked box, logo; text on it is white |
| `accent` | `#8a1c2a` | `#f0808a` | lines, icons and links: tab edge, current item, selected cell |
| `accent-soft` | `#f5e9ea` | `#38242a` | selected rows only |
| `danger`, `warning`, `success`, `info` | `#c1121f`, `#8a4600`, `#17692f`, `#14559e` | `#ff9a9a`, `#f2b65c`, `#86d98f`, `#8fc1ff` | states, environment tags |

**Logo:** `ui/logo.js` (and `resources/favicon.svg`, the same drawing): an L made of the first column and last
row of a table, holding two records. Use it at 28 or 56 px, never mirrored in right-to-left layouts.

**The accent is rare:** one filled button per area, thin lines for what is current. Large areas, hover and
menus stay neutral.

Badges have an opaque background, so their contrast does not depend on the row below them. Disabled
controls use `subtle` text and lighter or dashed edges instead of opacity.

## Components

- **Buttons:** white with a strong edge; one filled `btn-primary` per area; `btn-danger` for destructive
  actions is outlined, because the filled primary button is red too; `btn-ghost` for toolbar icons.
- **Tabs:** index cards on a rule. The open one has edges and a 3px dark red top.
- **Tables:** strong rule under the header, bands on even rows, a slight red tint for selected rows.
- **Check boxes** show a tick, a bar when mixed; **radios** an inner square.
- **Motion:** 90 to 260 ms and only for a change of state; off with "reduce motion".
- **Radius, blur, gradients, glow:** none (loading placeholders are the only gradient).

`tests/e2e/a11y.spec.mjs` checks corners, contrast, names, targets and reflow on every screen.

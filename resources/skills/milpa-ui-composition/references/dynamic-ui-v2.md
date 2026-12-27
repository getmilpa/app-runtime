# Dynamic UI v2: house words, declarative screens, and safe theme morphing

Prefer declarative composition (`component:define` + `screen:declare` + `ui:theme:set`) whenever
built-in primitives and house words can express the interface. Every change carries zero raw HTML,
JS, or CSS, rehearses in a confined trial, and crosses into the house only via `sandbox:promote`.

## 1. Discover primitives and words

- Call `screen_types` or `components_catalogue` to inspect all installed primitives and house words.
- Built-in layout and SaaS primitives include:
  - Containers: `dashboard-shell`, `dashboard-sidebar`, `dashboard-main`, `dashboard-topbar`,
    `dashboard-grid`, `dashboard-panel`, `stack` (`direction`: `vertical|horizontal`, `gap`:
    `none|xs|sm|md|lg|xl`, `align`, `justify`, `wrap`), `disclosure` (`title`, `body`, `open`, `children`).
  - Display & status: `dashboard-page-header`, `metric-card`, `data-table`, `content`, `badge`
    (`label`, `tone`: `neutral|accent|success|warning|danger|info`, `dot`, `size`), `callout`
    (`title`, `body`, `tone`: `info|success|warning|danger|tip`), `progress` (`label`, `value`,
    `max`, `tone`, `showValue`), `tabs` (`tabs: [{id, label, content}]`, `active`), `state-machine`,
    `brand-mark`, `code-block`.
  - Inputs & actions: `input`, `textarea`, `select`, `checkbox`, `autocomplete`, `dashboard-action-button`,
    `dashboard-alert-list`.

## 2. Define reusable house words (`component:define`)

Define a reusable word in `config/components.json` before declaring screens that repeat a pattern:

- Typed inputs accept `type` (`string|integer|number|boolean`), optional `required`, `default`,
  `enum`, and `description`.
- Bind props using `"$input"` or formatted bindings:
  `{"$bind": "mrr", "format": "currency", "options": {"currency": "USD"}}`.
  Supported formatters: `currency`, `number`, `percent`, `compactNumber`, `date`, `relativeTime`,
  `truncate`, `upper`, `lower`, `plural`, `booleanLabel`, `badgeMap`.
- Compose existing primitives OR other house words (word-in-word). Cycles and exponential expansion
  are refused at define time.
- Gate conditional children with bounded `visibleWhen` AST predicates (for example:
  `{"eq": [{"var": "overdue"}, true]}` — operators: `eq`, `neq`, `gt`, `gte`, `lt`, `lte`, `in`,
  `and`, `or`, `not`, `isEmpty`, `var`).
- Promote the trial returned by `component:define` (`sandbox:promote`) BEFORE declaring a screen
  that uses the new word.
- `component:forget` retires a word and reports `usedBy` (`words` and `screens`).

## 3. Mount declarative screens (`screen:declare`)

- Call `screen:declare` with `name`, `type` (primitive or promoted house word), `props`, optional
  `route` (for example `"/catalog"` or `"/"`), and optional `source` (`entity` + `columns` for
  entities declaring public visibility).
- A house word is the `type` of the screen, or a part of another word. As a child inside `props.children` of a literal
  tree it is refused, with its `path`, and nothing is stored.
- Promote the trial (`sandbox:promote`) and verify live HTTP output with `screen:observe` or
  `route:observe`.

## 4. Morph the house theme (`ui:theme:get`, `ui:theme:set`, `ui:theme:reset`)

- Inspect the current theme, contrast report, and layered CSS tokens with `ui:theme:get`.
- Morph across six closed parametric axes via `ui:theme:set` (partial patch merges onto current):
  - `mode`: `dark|light`
  - `density`: `compact|comfortable|spacious`
  - `contrast`: `standard|high` (WCAG 2.1 AA / AAA enforced automatically over OKLCH)
  - `palette`: `accentHue` (`0..360`), `accentChroma` (`muted|balanced|vivid`), `neutralTint` (`pure|warm|cool|tinted`)
  - `geometry`: `radius` (`sharp|soft|rounded|pill`), `borderWeight` (`hairline|standard|bold`)
  - `typography`: `fontPreset` (`editorial|geometric|system|mono`), `scale` (`sm|md|lg`)
  - `chrome`: `navStyle` (`sidebar|topbar|minimal`), `reducedMotion` (`true|false`)
- Unknown keys and raw CSS are refused. Promote the trial returned by `ui:theme:set` so
  `config/theme.json` takes effect on live pages.
- The theme that was there is kept. `ui:theme:reset` with `previous: true` puts it back, and run again it returns to the
  newer one. Without `previous` the reset goes to Milpa's defaults. The answer of `ui:theme:set` gives that call in `undo`.

## 5. Report real framework friction (`proposal:raise`)

If you encounter a genuine contract gap, missing primitive, or repeated framework boilerplate while
completing the task within current boundaries, record one structured proposal with `proposal:raise`
(append-only, zero authority escalation). Complete the user's task using clean workarounds without
bypassing any gate.

Apache-2.0 · (c) Rodrigo Vicente - TeamX Agency

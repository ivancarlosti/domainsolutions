# Internationalization and themes

## Locales

Server-rendered catalogs live in `locales/<locale>.json`:

* `en-US`
* `pt-BR`
* `es-ES`
* `fr-FR`
* `zh-CN`
* `hi-IN`
* `ar-SA` (RTL)

The translator loads the selected catalog and falls back to English for a missing
key. `tests/run.php` verifies that every locale has the same keys and the same
`{placeholder}` set as English.

## Locale selection

Resolution order:

1. `?lang=` on the current request
2. `ds_locale` cookie
3. `Accept-Language`
4. `default_locale` from Settings
5. `en-US`

Changing the language stores a one-year cookie and redirects back to the same page
without the `lang` parameter.

## RTL

`ar-SA` sets `dir="rtl"` on `<html>`. Layouts use logical properties (`margin-inline`,
`padding-inline`, `inset-inline`) so the same components mirror correctly. Icons
and the language/theme controls remain usable in both directions.

## Themes

Themes are `system`, `light` and `dark`.

* `system` uses `prefers-color-scheme` with no JavaScript dependency, avoiding a
  flash of the wrong theme.
* The selected theme is stored in `ds_theme` and mirrored in `data-theme` on
  `<html>`.
* CSS custom properties define all colors; components never hard-code a light or
  dark color.
* `color-scheme` is set so native controls follow the theme.

## Adding a locale

1. Copy `locales/en-US.json` to `locales/<code>.json`.
2. Translate values, keeping placeholder names unchanged.
3. Add the locale to `Translator::SUPPORTED` in `src/I18n/Translator.php`,
   including its label and direction.
4. Run `composer test`.

## Accessibility

* Skip-free landmarks: top bar, primary navigation, main content, footer.
* Visible focus rings.
* Table headers are keyboard-sortable and expose `aria-sort`.
* Theme controls have text alternatives and `aria-pressed`.
* Motion is disabled under `prefers-reduced-motion`.
* Language links carry `hreflang` and `lang`.

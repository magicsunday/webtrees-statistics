# Bundled web font

This module ships one self-hosted typeface, used for the page title and the
section titles only. Everything else inherits the font of the active webtrees
theme.

| Family   | Files                                                                | Source                                         |
|----------|----------------------------------------------------------------------|------------------------------------------------|
| Marmelad | `Marmelad-Regular-latin.woff2`, `-latin-ext.woff2`, `-cyrillic.woff2` | https://github.com/cyrealtype/Marmelad-Cyrillic |

Marmelad is licensed under the SIL Open Font License 1.1, see `OFL.txt`.
The files are subsets of the npm package `@fontsource/marmelad` 5.3.1. The
typeface has one weight only.

The subsets cover the Latin and Cyrillic languages the module is translated
into. Check the letters of a new translation against the font: a browser takes
a missing letter from another font in the middle of a word. A title in another
script, such as Chinese, falls back to the font of the theme as a whole.

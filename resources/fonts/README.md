# Bundled web font

This module ships one self-hosted typeface, used for the page title and the
section titles only. Everything else inherits the font of the active webtrees
theme.

| Family      | Files                                                              | Source                                   |
|-------------|--------------------------------------------------------------------|------------------------------------------|
| Philosopher | `Philosopher-Bold-latin.woff2`, `-latin-ext.woff2`, `-cyrillic.woff2` | https://github.com/alexeiva/philosopher |

Philosopher is licensed under the SIL Open Font License 1.1, see `OFL.txt`.
The files are the weight 700 subsets of the npm package
`@fontsource/philosopher` 5.3.1. The subsets cover the Latin and Cyrillic
languages the module is translated into, a title in another script falls back
to the font of the theme.

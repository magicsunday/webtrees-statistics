# Bundled web font

This module ships one self-hosted typeface, used for the page title and the
section titles only. Everything else inherits the font of the active webtrees
theme.

| Family      | Files                                                              | Source                                   |
|-------------|--------------------------------------------------------------------|------------------------------------------|
| Philosopher | `Philosopher-Bold-latin.woff2`, `-latin-ext.woff2`, `-cyrillic.woff2` | https://github.com/alexeiva/philosopher |

Philosopher is licensed under the SIL Open Font License 1.1, see `OFL.txt`.
The files are the weight 700 subsets of the npm package
`@fontsource/philosopher` 5.3.1.

The typeface itself lacks some Latin letters, among them the Czech č ě ř ů and
the Polish ą ę ł ś. No subset adds them. `statistics.css` therefore sets the
titles of a Czech or Polish page in the font of the theme. Check the letters of
a new translation against the font and add its language to that rule if one is
missing. A title in another script, such as Chinese, falls back to the font of
the theme as a whole.

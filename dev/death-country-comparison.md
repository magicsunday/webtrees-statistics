# Compare the two death-country paths (#243)

The two cards have different outputs. The Places map counts people by country
across the tree, including deaths with a place but without a usable date. The Life
span card finds mortality spikes first, then uses countries represented by at
least two distinct individuals in those years to look up historical annotations.
An annotation is not a country count. Comparing the two widget totals directly
would not measure the effect of the place resolver.

## Reproduce the place-index difference

From this module's directory in the buildbox, use the normal integration entry:

```sh
composer ci:test:php:integration -- --filter deathCountryComparisonDistinguishesTheTwoPaths
```

With the default integration configuration this imports the existing synthetic
`mortality-events.ged` into in-memory SQLite. Do not select a real database.
The test records both public repository results, then removes only the
disposable fixture tree's place links and calls the same repositories again.
Birth/death dates and the GEDCOM remain the same.

| Fixture state | Places map | Mortality anomaly |
| --- | --- | --- |
| Indexed | Germany: 12 | 1915: 12 deaths; First World War annotation |
| Place links removed | No country rows | 1915: 12 deaths; same annotation |

This is a before/after test of the index, not a population-wide estimate.

## Measure whole-card cost separately

On an explicitly authorized test tree, optionally run the existing
`dev/profile-tabs.php` in the serving PHP container, once per card per process:

```sh
php dev/profile-tabs.php --guest --card=getDeathsByCountry TREE places
php dev/profile-tabs.php --guest --card=getMortalityAnomalies TREE life-span
```

Keep repeats and database version comparable. Record only durations, query
counts and peak memory, not names, XREFs, GEDCOM, or place values. These commands
measure the whole-card workload, including its different counting stages; they
are not interchangeable resolver benchmarks. Do not remove place links on a
real tree. This comparison does not choose between index-only coverage and
resolving unindexed death places from GEDCOM.

# Calculation rules

Who counts in which card, and what a card shows when the data is thin. Where a card has an info popover,
the popover must not contradict this file, but it does not name every limit. A change to one of these rules
changes the code, the popover, this file and the places in `AGENTS.md` and the README that repeat the rule.

## When a death has to be recorded

A card asks for a recorded death only where the death decides the value. Where the answer is known
without it, living people count.

| Card | Is the death relevant? | Who counts |
|---|---|---|
| Age at death (bands, by century) | Yes, the age at death is the value | People with a date of birth and a date of death |
| Age at death by sex and century, average lifespan by sex × century | Yes | The same, recorded as male or female |
| Survival curve | Yes | The same people as in the age at death |
| Child mortality (under 5) and its peak value | Only before the fifth birthday | People born at least five years ago whose birth names a day and who are living, as survivors, or have a date of death that is certain to lie before or after the fifth birthday |
| Oldest living people, life stages | No | Living people with a date of birth |

- The age that a living person has today is never taken as a lifespan. It would treat everybody as if they
  died today.
- Nobody born in the last five years counts in the child mortality, alive or not. None of them can have
  reached the fifth birthday yet, so only the early deaths would remain.
- A deceased person without a date of death is left out of every card above. The child mortality also
  leaves out a deceased person whose date of death can lie on both sides of the fifth birthday. If that
  person reached it, a survivor is missing, which can make the value too high.

## Who is living

A person is living when no death, burial or cremation is recorded and the birth is not older than the
maximum age that the tree allows (the `MAX_ALIVE_AGE` preference). A birth that names a range is older only
when the whole range is. Every card uses this one definition. A person whose death nobody recorded therefore
counts as living until that age is reached, and a person without a dated birth always does.

## Centuries

- The cards on lifespans and child mortality sort people by the century of the birth, the cards on marriages
  by the one of the wedding. Deaths and divorces by century use the date of the event itself. The year 2000
  is part of the 20th century.
- **The century that is still running is left out** of the cards on the age at death by century, the average
  lifespan and the survival curve, however many deaths it has. Whoever was born in it and has died, died
  young. The child mortality keeps it, because the living count there.
- The century before it keeps its value, although people born in it may still be alive. Its average lifespan
  is probably too low, and the popover says so.

## How many people a value needs

A value below its floor is not shown.

| Card | Floor |
|---|---|
| Age at death by century (box plot), average lifespan, child mortality | 5 people, for the lifespan per sex |
| Age at death by sex and century | None, the card shows counts |
| Survival curve | 30 people per century |
| Average family size by century | 5 families |
| Mean age at first child by decade | 5 parents per sex |
| Same-sex name passdown by century | 10 pairs per line |
| Multiple-birth rate by century | 200 births that name a day and a month |
| Source coverage by century | 5 people |
| Winter-peak score | 12 deaths whose date names a month |
| Migration distance | 5 people with coordinates for both places |
| Mortality outliers | A median of 2 deaths per year in the eleven-year window |
| Divorce rate by marriage decade | 3 marriages, or 1 % of all counted marriages, rounded down, if that is more |
| Sibling deaths in the same year | 2 families that lost 2 children each |
| Occupation inheritance | 2 people per flow |
| One-sided sex ratios | 6 children recorded as male or female, 80 % of one sex |
| Cards on the partnership reach | A connected group of 3 people |

In a timeline of rates or averages, a period below the floor stays on the axis as a gap when it lies between
two periods with enough data, and falls off the axis at either end. It is never drawn as zero. The box plot
and the source coverage still drop such a century. The peak value of the child mortality skips a century
without a recorded child death.

## Dates

- A date range counts a person once. The lifespan runs from the earliest possible birth to the latest
  possible death.
- The child mortality needs a birth that names a day, because its limit is a day. A person is taken as five
  years old 1826 days after the birth. A birth that names a range counts there with the earliest of its
  bounds that names a day. All other cards on the lifespan also take a birth that names only the year.
- A death counts in the child mortality when its first and its last possible day lie on the same side of the
  fifth birthday. For somebody born on 1 March 1850 a death in 1910 is a survival, a death in 1852 is an
  early death, and a death in 1855 is left out. A range runs from its first to its last bound. Several dates
  of death count like one range. A date with "before", "after", "from" or "to" alone is open on one side, so
  a death before 1910 is left out there and a death after 1855 is a survival. Other qualifiers such as about,
  and every qualifier of the birth, are not taken into account there.
- When several calendars name the same day, the Gregorian date decides.
- A death before the birth is left out.
- A marriage ends with the first divorce after the wedding or with an earlier death of a spouse. A divorce that is certainly earlier
  than every wedding the viewer may see does not count.
- A divorce dated "before" a day gives an upper limit only. The marriage then counts in the durations when
  that limit leaves only the first band. A wedding in 1925 with a divorce "before 1930" counts there,
  one with a divorce "before 1960" is left out. The list of the shortest marriages shows the first one as "< 5 years"
  and ranks a marriage by its limit. The longest marriages and the records of the marriage durations leave it out. An
  earlier death of a spouse does not change the limit. The limit needs a known earliest day of every dated
  wedding. When one of them is dated "before 1925", for example, the marriage is left out of these lists,
  records and durations.
- In the marriage durations a death dated "before" a day counts from the named day, like every other date of a
  death there.

## Implausible values

| Card | Left out |
|---|---|
| Age at death, average lifespan, survival curve, oldest person | An age above the maximum age of the tree. The top 10 of the oldest deceased has no limit |
| Age at first child | A parent younger than 12 or older than 65 |
| Youngest and oldest spouse | An age at marriage below 10 or above 90 |
| Longest marriages | A marriage of more than 90 years |

## What a card counts

- Occupations and religions count mentions, names count people, the age at marriage counts marriages.
- Adoption and foster links are not followed in the cards on ancestors, descendants and cousin marriages, the
  occupation inheritance, the age at the first child, the multiple births, the sibling age gap and the
  one-sided sex ratios. The other cards on children and grandchildren count every child that the family names.
- Two people can read different numbers, because these cards count only what the viewer may see: marriages and
  divorces, the surname diagram of the couples, children per family, sibling age gap, multiple births, first
  children by month, the one-sided sex ratios, the largest families and the families with the most
  grandchildren, the people with the most children or marriages, mortality outliers, sibling deaths,
  the oldest living people, occupations and their inheritance, religions, causes of death and
  partnerships. The privacy rules of the cards are in the key patterns of
  [`AGENTS.md`](https://github.com/magicsunday/webtrees-statistics/blob/main/AGENTS.md).

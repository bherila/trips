<?php

namespace App\Domain\Merged;

/**
 * Orders the columns so that a plan for several people can be one card across neighbours: a driver
 * ends up between the people they pick up. Keeps the given order when nothing is gained.
 */
final class LaneOrder
{
    /** Above this many lanes, trying every order costs too much; keep the order they joined in. */
    private const MOST = 6;

    /**
     * @param  list<string>  $lanes
     * @param  list<list<string>>  $groups  the lanes each plan covers
     * @return list<string>
     */
    public static function best(array $lanes, array $groups): array
    {
        $groups = array_values(array_filter(array_unique($groups, SORT_REGULAR), fn (array $g): bool => count($g) > 1 && count($g) < count($lanes)));
        if ($groups === [] || count($lanes) < 3 || count($lanes) > self::MOST) {
            return $lanes;
        }

        $best = $lanes;
        $fewest = self::broken($lanes, $groups);
        foreach (self::orders($lanes) as $order) {
            if ($fewest === 0) {
                break;
            }
            $broken = self::broken($order, $groups);
            if ($broken < $fewest) {
                [$best, $fewest] = [$order, $broken];
            }
        }

        return $best;
    }

    /**
     * @param  list<string>  $order
     * @param  list<list<string>>  $groups
     */
    private static function broken(array $order, array $groups): int
    {
        $at = array_flip($order);

        return count(array_filter($groups, function (array $group) use ($at): bool {
            $columns = array_map(fn (string $id): int => $at[$id], $group);

            return $columns !== [] && max($columns) - min($columns) + 1 !== count($group);
        }));
    }

    /**
     * @param  list<string>  $items
     * @return iterable<list<string>>
     */
    private static function orders(array $items): iterable
    {
        if (count($items) < 2) {
            yield $items;

            return;
        }
        foreach ($items as $i => $first) {
            $rest = $items;
            array_splice($rest, $i, 1);
            foreach (self::orders($rest) as $order) {
                yield [$first, ...$order];
            }
        }
    }
}

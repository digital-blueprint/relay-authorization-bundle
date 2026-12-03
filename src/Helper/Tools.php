<?php

declare(strict_types=1);

namespace Dbp\Relay\AuthorizationBundle\Helper;

class Tools
{
    /**
     * @param int|null $maxNumResults null means no limit
     */
    public static function getFilteredPage(
        array $items,
        ?callable $predicate = null,
        int $firstResultIndex = 0,
        ?int $maxNumResults = null): array
    {
        if (null === $predicate) {
            return array_slice($items, $firstResultIndex, $maxNumResults);
        }

        $matchesSeen = 0;
        $filteredPage = [];
        foreach ($items as $key => $item) {
            if (false === $predicate($item, $key)) {
                continue;
            }

            if ($matchesSeen++ < $firstResultIndex) {
                continue;
            }

            $filteredPage[$key] = $item;
            if (count($filteredPage) === $maxNumResults) {
                break;
            }
        }

        return $filteredPage;
    }
}

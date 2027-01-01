<?php declare(strict_types=1);

namespace App\SourceFetcher\QueryBuilder;

use App\SourceFetcher\Query\Query;
use App\SourceFetcher\UbaTimeZone;

class QueryBuilder
{
    protected function __construct()
    {
    }

    /** @return array<string, int|string> */
    public static function buildQueryParameters(Query $query): array
    {
        $fromDateTime = $query->fromDateTime->setTimezone(UbaTimeZone::get());
        $untilDateTime = $query->untilDateTime->setTimezone(UbaTimeZone::get());

        // Das UBA zählt die Stunden von 1 bis 24: Stunde 1 reicht von 00:00 bis 01:00 Uhr.
        return [
            'component' => $query->pollutant->component(),
            'scope' => $query->pollutant->scope(),
            'date_from' => $fromDateTime->format('Y-m-d'),
            'time_from' => ((int) $fromDateTime->format('H') + 1),
            'date_to' => $untilDateTime->format('Y-m-d'),
            'time_to' => ((int) $untilDateTime->format('H') + 1),
        ];
    }
}

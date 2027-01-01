<?php declare(strict_types=1);

namespace App\SourceFetcher;

use App\SourceFetcher\Query\Pollutant;
use App\SourceFetcher\Query\Query;
use App\SourceFetcher\QueryBuilder\QueryBuilder;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class SourceFetcher implements SourceFetcherInterface
{
    private const API_URL = 'https://luftdaten.umweltbundesamt.de/api/air-data/v4/measures/json';

    /**
     * Das UBA hängt zeitweise rund einen Tag hinterher. Der Zeitraum muss deutlich länger sein als dieser Rückstand,
     * sonst gehen Werte verloren. luft.jetzt muss dafür schon gespeicherte Werte überspringen.
     */
    private const string DEFAULT_PERIOD = 'PT48H';

    public function __construct(
        private readonly HttpClientInterface $httpClient,
    ) {
    }

    public function fetch(Pollutant $pollutant, ?\DateTimeImmutable $untilDateTime = null, ?\DateTimeImmutable $fromDateTime = null): string
    {
        if (!$untilDateTime) {
            $untilDateTime = new \DateTimeImmutable();
        }

        if (!$fromDateTime) {
            $fromDateTime = $untilDateTime->sub(new \DateInterval(self::DEFAULT_PERIOD));
        }

        $query = new Query($pollutant, $untilDateTime, $fromDateTime);

        $response = $this->httpClient->request('GET', self::API_URL, [
            'query' => QueryBuilder::buildQueryParameters($query),
        ]);

        return $response->getContent();
    }
}

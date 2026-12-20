<?php declare(strict_types=1);

namespace App\StationLoader;

use Caldera\LuftApiBundle\Api\StationApiInterface;
use Caldera\LuftModel\Model\Station;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class StationLoader implements StationLoaderInterface
{
    const SOURCE_URL = 'https://luftdaten.umweltbundesamt.de/api/air-data/v4/meta/json';

    /** v4 nennt nur Stationen, die im angefragten Zeitraum gemessen haben. */
    const ACTIVE_PERIOD = 'P7D';

    const PROVIDER_IDENTIFIER = 'uba_de';

    const FIELD_ID = 0;
    const FIELD_STATION_CODE = 1;
    const FIELD_TITLE = 2;
    const FIELD_CITY = 3;
    const FIELD_START_DATE = 5;
    const FIELD_LONGITUDE = 7;
    const FIELD_LATITUDE = 8;
    const FIELD_STATE_CODE = 12;
    const FIELD_STATE = 13;
    const FIELD_AREA_TYPE = 15;
    const FIELD_STATION_TYPE = 16;

    protected bool $update = false;

    /** @var array<int, array<int, mixed>> */
    protected array $ubaStationList = [];

    public function __construct(
        protected StationApiInterface $stationApi,
        private readonly HttpClientInterface $httpClient,
    ) {
    }

    protected function stationExists(StationLoadResult $stationLoadResult, string $stationCode): bool
    {
        return array_key_exists($stationCode, $stationLoadResult->getNewStationList()) || array_key_exists($stationCode, $stationLoadResult->getChangedStationList()) || array_key_exists($stationCode, $stationLoadResult->getExistingStationList());
    }

    /** @param array<int, mixed> $stationData */
    protected function mergeStation(Station $station, array $stationData): Station
    {
        $station
            ->setTitle($stationData[self::FIELD_TITLE])
            ->setProvider('uba_de')
            ->setStationCode($stationData[self::FIELD_STATION_CODE])
            ->setLatitude((float)$stationData[self::FIELD_LATITUDE])
            ->setLongitude((float)$stationData[self::FIELD_LONGITUDE])
            ->setFromDate(new \DateTime($stationData[self::FIELD_START_DATE]))
            ->setStationType($this->mapStationType($stationData[self::FIELD_STATION_TYPE]))
            ->setAreaType($this->mapAreaType($stationData[self::FIELD_AREA_TYPE]))
            ->setUbaStationId((int)$stationData[self::FIELD_ID]);

        return $station;
    }

    public function load(): StationLoadResult
    {
        $existingStationList = $this->getExistingStationList();
        $stationLoadResult = new StationLoadResult();
        $stationLoadResult->setExistingStationList($existingStationList);

        $this->fetchStationList();

        foreach ($this->ubaStationList as $stationData) {
            if (!array_key_exists(self::FIELD_STATION_CODE, $stationData) || !$stationData[self::FIELD_STATION_CODE]) {
                continue;
            }

            $stationCode = $stationData[self::FIELD_STATION_CODE];

            if (!$this->stationExists($stationLoadResult, $stationCode)) {
                $station = $this->createStation($stationData);

                $stationLoadResult->addNewStation($station);
            } elseif ($this->update === true) {
                $station = $stationLoadResult->getExistingStationList()[$stationCode];

                $this->mergeStation($station, $stationData);

                $stationLoadResult->addChangedStation($station);
            }
        }

        return $stationLoadResult;
    }

    public function setUpdate(bool $update = false): StationLoaderInterface
    {
        $this->update = $update;

        return $this;
    }

    /** @return array<int, array<int, mixed>> */
    protected function fetchStationList(): array
    {
        $untilDate = new \DateTimeImmutable();

        $response = $this->httpClient->request('GET', self::SOURCE_URL, [
            'query' => [
                'use' => 'measure',
                'lang' => 'de',
                'date_from' => $untilDate->sub(new \DateInterval(self::ACTIVE_PERIOD))->format('Y-m-d'),
                'time_from' => 1,
                'date_to' => $untilDate->format('Y-m-d'),
                'time_to' => 24,
            ],
        ]);
        $data = $response->toArray();

        if (!isset($data['stations']) || !is_array($data['stations'])) {
            throw new \RuntimeException('Unexpected UBA response: missing or invalid "stations" key.');
        }

        $this->ubaStationList = $data['stations'];

        return $this->ubaStationList;
    }

    /** @param array<int, mixed> $stationData */
    protected function createStation(array $stationData): Station
    {
        $latitude = (float)$stationData[self::FIELD_LATITUDE];
        $longitude = (float)$stationData[self::FIELD_LONGITUDE];

        $station = new Station();
        $station
            ->setLatitude($latitude)
            ->setLongitude($longitude);

        $this->mergeStation($station, $stationData);

        return $station;
    }

    /** @return array<string, Station> */
    public function getExistingStationList(): array
    {
        return $this->stationApi->getStations();
    }

    protected function mapAreaType(string $areaType): string
    {
        return match ($areaType) {
            'vorstädtisch' => 'suburban',
            'städtisch' => 'urban',
            'ländlich' => 'rural',
            default => throw new \InvalidArgumentException(sprintf('Unknown area type: %s', $areaType)),
        };
    }

    protected function mapStationType(string $stationType): string
    {
        return match ($stationType) {
            'Hintergrund' => 'background',
            'Verkehr' => 'traffic',
            'Industrie' => 'industrial',
            default => throw new \InvalidArgumentException(sprintf('Unknown station type: %s', $stationType)),
        };
    }
}

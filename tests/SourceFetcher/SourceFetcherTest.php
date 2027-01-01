<?php declare(strict_types=1);

namespace App\Tests\SourceFetcher;

use App\SourceFetcher\Query\Pollutant;
use App\SourceFetcher\SourceFetcher;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

class SourceFetcherTest extends TestCase
{
    public function testFetchDefaultsToLast48Hours(): void
    {
        $query = [];
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$query): MockResponse {
            $query = $options['query'];

            return new MockResponse('{"data":{}}');
        });

        $result = (new SourceFetcher($httpClient))->fetch(Pollutant::PM10, new \DateTimeImmutable('2026-12-31 20:30:00+00:00'));

        $this->assertSame('{"data":{}}', $result);
        $this->assertSame('2026-12-29', $query['date_from']);
        $this->assertSame(22, $query['time_from']);
        $this->assertSame('2026-12-31', $query['date_to']);
        $this->assertSame(22, $query['time_to']);
    }

    public function testFetchUsesProvidedDates(): void
    {
        $from = new \DateTimeImmutable('2024-06-15 10:00:00+01:00');
        $until = new \DateTimeImmutable('2024-06-15 12:00:00+01:00');

        $response = $this->createMock(ResponseInterface::class);
        $response->method('getContent')->willReturn('{"data":{}}');

        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->expects($this->once())
            ->method('request')
            ->with('GET', $this->anything(), $this->callback(function (array $options): bool {
                return $options['query']['date_from'] === '2024-06-15'
                    && $options['query']['time_from'] === 11
                    && $options['query']['date_to'] === '2024-06-15'
                    && $options['query']['time_to'] === 13;
            }))
            ->willReturn($response);

        $fetcher = new SourceFetcher($httpClient);
        $fetcher->fetch(Pollutant::PM10, $until, $from);
    }

    public function testFetchSendsCorrectPollutantParameters(): void
    {
        $response = $this->createMock(ResponseInterface::class);
        $response->method('getContent')->willReturn('{}');

        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->expects($this->once())
            ->method('request')
            ->with('GET', $this->anything(), $this->callback(function (array $options): bool {
                return $options['query']['component'] === 5
                    && $options['query']['scope'] === 2;
            }))
            ->willReturn($response);

        $fetcher = new SourceFetcher($httpClient);
        $fetcher->fetch(Pollutant::NO2, new \DateTimeImmutable(), new \DateTimeImmutable());
    }
}

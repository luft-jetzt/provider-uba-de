<?php declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\LuftFetchCommand;
use App\SourceFetcher\Parser\ParserInterface;
use App\SourceFetcher\Query\Pollutant;
use App\SourceFetcher\SourceFetcherInterface;
use Caldera\LuftApiBundle\Api\ValueApiInterface;
use Caldera\LuftModel\Model\Value;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class LuftFetchCommandTest extends TestCase
{
    private function createCommandTester(
        ?SourceFetcherInterface $fetcher = null,
        ?ParserInterface $parser = null,
        ?ValueApiInterface $valueApi = null,
    ): CommandTester {
        $fetcher ??= $this->createMock(SourceFetcherInterface::class);
        $parser ??= $this->createMock(ParserInterface::class);
        $valueApi ??= $this->createMock(ValueApiInterface::class);

        $command = new LuftFetchCommand($fetcher, $parser, $valueApi);

        $application = new Application();
        $application->addCommand($command);

        return new CommandTester($application->find('luft:fetch'));
    }

    public function testExecuteWithoutPollutantsShowsError(): void
    {
        $tester = $this->createCommandTester();
        $tester->execute([]);

        $this->assertSame(1, $tester->getStatusCode());
        $this->assertStringContainsString('Please specify at least one pollutant', $tester->getDisplay());
    }

    public function testExecuteWithInvalidPollutantShowsError(): void
    {
        $tester = $this->createCommandTester();
        $tester->execute(['pollutants' => ['invalid']]);

        $this->assertSame(1, $tester->getStatusCode());
        $this->assertStringContainsString('Unknown pollutant "invalid"', $tester->getDisplay());
    }

    public function testExecuteWithValidPollutantFetchesData(): void
    {
        $fetcher = $this->createMock(SourceFetcherInterface::class);
        $fetcher->expects($this->once())
            ->method('fetch')
            ->with(Pollutant::PM10, $this->anything(), $this->anything())
            ->willReturn('{"data":{}}');

        $parser = $this->createMock(ParserInterface::class);
        $parser->expects($this->once())
            ->method('parse')
            ->with('{"data":{}}', 'pm10')
            ->willReturn([]);

        $valueApi = $this->createMock(ValueApiInterface::class);
        $valueApi->expects($this->never())->method('putValues');

        $tester = $this->createCommandTester($fetcher, $parser, $valueApi);
        $tester->execute(['pollutants' => ['pm10']]);

        $this->assertSame(0, $tester->getStatusCode());
        $this->assertStringContainsString('Fetched 0 values for pollutant "pm10"', $tester->getDisplay());
    }

    public function testExecuteWithTagSetsTagOnValues(): void
    {
        $value = new Value();
        $value->setStationCode('DEBW001');
        $value->setDateTime(new \DateTime());
        $value->setPollutant('pm10');
        $value->setValue(42.0);

        $fetcher = $this->createMock(SourceFetcherInterface::class);
        $fetcher->method('fetch')->willReturn('{}');

        $parser = $this->createMock(ParserInterface::class);
        $parser->method('parse')->willReturn([$value]);

        $valueApi = $this->createMock(ValueApiInterface::class);

        $tester = $this->createCommandTester($fetcher, $parser, $valueApi);
        $tester->execute(['pollutants' => ['pm10'], '--tag' => 'test-tag']);

        $this->assertSame('test-tag', $value->getTag());
    }

    public function testExecuteWithFromDateTimeParsesDate(): void
    {
        $fetcher = $this->createMock(SourceFetcherInterface::class);
        $fetcher->expects($this->once())
            ->method('fetch')
            ->with(
                Pollutant::NO2,
                $this->isNull(),
                $this->callback(fn (\DateTimeImmutable $dt) => $dt->format('Y-m-d H:i P') === '2024-01-15 00:00 +01:00'),
            )
            ->willReturn('{"data":{}}');

        $parser = $this->createMock(ParserInterface::class);
        $parser->method('parse')->willReturn([]);

        $tester = $this->createCommandTester($fetcher, $parser);
        $tester->execute([
            'pollutants' => ['no2'],
            '--from-date-time' => '2024-01-15',
        ]);

        $this->assertSame(0, $tester->getStatusCode());
    }

    public function testExecuteIsCaseInsensitive(): void
    {
        $fetcher = $this->createMock(SourceFetcherInterface::class);
        $fetcher->expects($this->once())
            ->method('fetch')
            ->with(Pollutant::PM10)
            ->willReturn('{"data":{}}');

        $parser = $this->createMock(ParserInterface::class);
        $parser->method('parse')->willReturn([]);

        $tester = $this->createCommandTester($fetcher, $parser);
        $tester->execute(['pollutants' => ['PM10']]);

        $this->assertSame(0, $tester->getStatusCode());
    }

    public function testExecuteMultiplePollutants(): void
    {
        $fetcher = $this->createMock(SourceFetcherInterface::class);
        $fetcher->expects($this->exactly(2))
            ->method('fetch')
            ->willReturn('{"data":{}}');

        $parser = $this->createMock(ParserInterface::class);
        $parser->method('parse')->willReturn([new Value()]);

        $valueApi = $this->createMock(ValueApiInterface::class);
        $valueApi->expects($this->exactly(2))->method('putValues');

        $tester = $this->createCommandTester($fetcher, $parser, $valueApi);
        $tester->execute(['pollutants' => ['pm10', 'no2']]);

        $this->assertSame(0, $tester->getStatusCode());
    }

    /** @param list<string> $pollutants */
    private function runWithValues(int $valueCount, ValueApiInterface $valueApi, array $pollutants = ['no2']): CommandTester
    {
        $fetcher = $this->createStub(SourceFetcherInterface::class);
        $fetcher->method('fetch')->willReturn('{}');

        $parser = $this->createStub(ParserInterface::class);
        $parser->method('parse')->willReturn(array_map(static fn (): Value => new Value(), array_fill(0, $valueCount, null)));

        $tester = $this->createCommandTester($fetcher, $parser, $valueApi);
        $tester->execute(['pollutants' => $pollutants], ['verbosity' => OutputInterface::VERBOSITY_NORMAL]);

        return $tester;
    }

    /** @param list<int> $statusCodes */
    private function createHttpValueApi(array $statusCodes, int &$requestCount): ValueApiInterface
    {
        $httpClient = new MockHttpClient(array_map(static fn (int $statusCode): MockResponse => new MockResponse('', ['http_code' => $statusCode]), $statusCodes), 'https://example.org');

        $valueApi = $this->createStub(ValueApiInterface::class);
        $valueApi->method('putValues')->willReturnCallback(function () use ($httpClient, &$requestCount): void {
            ++$requestCount;
            // Wie im Bundle: Die Antwort wird nicht gelesen, Fehler meldet erst ihr Abbau.
            $httpClient->request('PUT', '/api/value');
        });

        return $valueApi;
    }

    public function testValuesAreSentInBatches(): void
    {
        $sizes = [];
        $valueApi = $this->createStub(ValueApiInterface::class);
        $valueApi->method('putValues')->willReturnCallback(function (array $values) use (&$sizes): void {
            $sizes[] = count($values);
        });

        $tester = $this->runWithValues(2 * LuftFetchCommand::BATCH_SIZE + 1, $valueApi);

        $this->assertSame([LuftFetchCommand::BATCH_SIZE, LuftFetchCommand::BATCH_SIZE, 1], $sizes);
        $this->assertSame(0, $tester->getStatusCode());
    }

    public function testFailedBatchIsReportedAndOthersAreStillSent(): void
    {
        $requestCount = 0;
        $tester = $this->runWithValues(2 * LuftFetchCommand::BATCH_SIZE + 1, $this->createHttpValueApi([200, 500, 200], $requestCount));

        $this->assertSame(3, $requestCount);
        $this->assertSame(1, $tester->getStatusCode());
        $this->assertStringContainsString('Batch 2 of 3 (1000 values)', $tester->getDisplay());
        $this->assertStringContainsString('Sent only 1001 of 2001', $tester->getDisplay());
        $this->assertStringNotContainsString('[OK]', $tester->getDisplay());
    }

    public function testRejectedTokenAbortsRun(): void
    {
        $requestCount = 0;
        $tester = $this->runWithValues(2 * LuftFetchCommand::BATCH_SIZE + 1, $this->createHttpValueApi([403], $requestCount), ['no2', 'o3']);

        $this->assertSame(1, $requestCount);
        $this->assertSame(1, $tester->getStatusCode());
        $this->assertStringContainsString('Aborting', $tester->getDisplay());
    }

    public function testConnectionErrorAbortsRun(): void
    {
        $valueApi = $this->createMock(ValueApiInterface::class);
        $valueApi->expects($this->once())->method('putValues')->willThrowException(new TransportException('timeout'));

        $tester = $this->runWithValues(LuftFetchCommand::BATCH_SIZE + 1, $valueApi, ['no2', 'o3']);

        $this->assertSame(1, $tester->getStatusCode());
    }

    public function testFetchErrorDoesNotStopOtherPollutants(): void
    {
        $fetcher = $this->createStub(SourceFetcherInterface::class);
        $fetcher->method('fetch')->willReturnCallback(static fn (Pollutant $pollutant): string => Pollutant::CO === $pollutant ? throw new TransportException('timeout') : '{}');

        $parser = $this->createStub(ParserInterface::class);
        $parser->method('parse')->willReturn([new Value()]);

        $valueApi = $this->createMock(ValueApiInterface::class);
        $valueApi->expects($this->once())->method('putValues');

        $tester = $this->createCommandTester($fetcher, $parser, $valueApi);
        $tester->execute(['pollutants' => ['co', 'no2']]);

        $this->assertSame(1, $tester->getStatusCode());
        $this->assertStringContainsString('Could not fetch pollutant "co"', $tester->getDisplay());
        $this->assertStringContainsString('Fetched 1 values for pollutant "no2"', $tester->getDisplay());
    }

    public function testUnreadableDateDoesNotStopOtherPollutants(): void
    {
        $fetcher = $this->createStub(SourceFetcherInterface::class);
        $fetcher->method('fetch')->willReturn('{}');

        $parser = $this->createStub(ParserInterface::class);
        $parser->method('parse')->willReturnCallback(static fn (string $response, string $pollutant): array => 'co' === $pollutant ? throw new \DateMalformedStringException('unlesbar') : [new Value()]);

        $valueApi = $this->createMock(ValueApiInterface::class);
        $valueApi->expects($this->once())->method('putValues');

        $tester = $this->createCommandTester($fetcher, $parser, $valueApi);
        $tester->execute(['pollutants' => ['co', 'no2']]);

        $this->assertSame(1, $tester->getStatusCode());
        $this->assertStringContainsString('Could not fetch pollutant "co": unlesbar', $tester->getDisplay());
    }

    public function testMissingStationCacheIsReportedAsFailure(): void
    {
        $fetcher = $this->createStub(SourceFetcherInterface::class);
        $fetcher->method('fetch')->willReturn('{}');

        $parser = $this->createStub(ParserInterface::class);
        $parser->method('parse')->willReturn([]);
        $parser->method('getSkippedStationValueCount')->willReturn(5);

        $tester = $this->createCommandTester($fetcher, $parser);
        $tester->execute(['pollutants' => ['no2']]);

        $this->assertSame(1, $tester->getStatusCode());
        $this->assertStringContainsString('station:cache', $tester->getDisplay());
        $this->assertStringNotContainsString('[OK]', $tester->getDisplay());
    }
}

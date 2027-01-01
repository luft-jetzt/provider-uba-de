<?php declare(strict_types=1);

namespace App\Command;

use App\SourceFetcher\Parser\ParserInterface;
use App\SourceFetcher\Query\Pollutant;
use App\SourceFetcher\SourceFetcherInterface;
use App\SourceFetcher\UbaTimeZone;
use Caldera\LuftApiBundle\Api\ValueApiInterface;
use Caldera\LuftModel\Model\Value;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientException;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

#[AsCommand(
    name: 'luft:fetch',
    description: 'Fetch pollutants from uba api'
)]
class LuftFetchCommand extends Command
{
    /** Werte je Anfrage an luft.jetzt: hält Laufzeit und Speicher der Gegenseite klein, ein Fehler trifft nur einen Stapel. */
    public const int BATCH_SIZE = 1000;

    public function __construct(
        private readonly SourceFetcherInterface $sourceFetcher,
        private readonly ParserInterface $parser,
        private readonly ValueApiInterface $valueApi,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('pollutants', InputArgument::IS_ARRAY, 'List pollutants to fetch')
            ->addOption('from-date-time', null, InputOption::VALUE_REQUIRED, 'Only fetch values after this date time (CET, UTC+1, unless a time zone is given)')
            ->addOption('until-date-time', null, InputOption::VALUE_REQUIRED, 'Only fetch values before this date time (CET, UTC+1, unless a time zone is given)')
            ->addOption('tag', null, InputOption::VALUE_REQUIRED, 'Add a tag to fetched values')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $pollutantList = $input->getArgument('pollutants');

        if (empty($pollutantList)) {
            $io->error('Please specify at least one pollutant to fetch.');

            return Command::FAILURE;
        }

        $exitCode = Command::SUCCESS;

        foreach ($pollutantList as $pollutantIdentifier) {
            $pollutant = Pollutant::tryFrom(strtolower($pollutantIdentifier));

            if (!$pollutant) {
                $io->error(sprintf('Unknown pollutant "%s". Valid values: %s', $pollutantIdentifier, implode(', ', array_column(Pollutant::cases(), 'value'))));

                $exitCode = Command::FAILURE;

                continue;
            }

            $fromDateTime = $input->getOption('from-date-time')
                ? new \DateTimeImmutable($input->getOption('from-date-time'), UbaTimeZone::get())
                : null;

            $untilDateTime = $input->getOption('until-date-time')
                ? new \DateTimeImmutable($input->getOption('until-date-time'), UbaTimeZone::get())
                : null;

            try {
                $dataString = $this->sourceFetcher->fetch($pollutant, $untilDateTime, $fromDateTime);

                $valueList = $this->parser->parse($dataString, $pollutant->value);
            } catch (HttpClientException|\RuntimeException|\DateMalformedStringException $exception) {
                $io->error(sprintf('Could not fetch pollutant "%s": %s', $pollutant->value, $exception->getMessage()));

                $exitCode = Command::FAILURE;

                continue;
            }

            $skippedCount = $this->parser->getSkippedStationValueCount();

            if ($skippedCount > 0 && count($valueList) === 0) {
                $io->warning(sprintf('All %d fetched value(s) for pollutant "%s" were dropped because their stations are not in the cache. Run "station:cache" (the cache has a 1h TTL).', $skippedCount, $pollutant->value));

                $exitCode = Command::FAILURE;

                continue;
            } elseif ($skippedCount > 0) {
                $io->note(sprintf('Skipped %d value(s) for pollutant "%s" because their stations are not in the cache.', $skippedCount, $pollutant->value));
            }

            if ($tag = $input->getOption('tag')) {
                foreach ($valueList as $value) {
                    $value->setTag($tag);
                }
            }

            if ($output->isVerbose()) {
                $io->table([
                    'Station Code',
                    'Date Time (UTC)',
                    'Value',
                    'Tag',
                ], array_map(function (Value $value): array {
                    return [
                        $value->getStationCode(),
                        $value->getDateTime()->format('Y-m-d H:i:s'),
                        $value->getValue(),
                        $value->getTag(),
                    ];
                }, $valueList)
                );
            }

            $sentCount = 0;
            $batchList = array_chunk($valueList, self::BATCH_SIZE);

            foreach ($batchList as $index => $batch) {
                try {
                    $this->valueApi->putValues($batch);

                    $sentCount += count($batch);
                } catch (HttpClientException $exception) {
                    $io->error(sprintf('Batch %d of %d (%d values) for pollutant "%s" failed: %s', $index + 1, count($batchList), count($batch), $pollutant->value, $exception->getMessage()));

                    $exitCode = Command::FAILURE;

                    if ($this->isPermanent($exception)) {
                        $io->error('Aborting: luft.jetzt is unreachable or rejects the token, further requests would fail as well.');

                        return $exitCode;
                    }
                }
            }

            if ($sentCount < count($valueList)) {
                $io->warning(sprintf('Sent only %d of %d fetched values for pollutant "%s"', $sentCount, count($valueList), $pollutant->value));
            } else {
                $io->success(sprintf('Fetched %d values for pollutant "%s"', count($valueList), $pollutant->value));
            }
        }

        return $exitCode;
    }

    /** Bei Verbindungsfehlern und abgelehntem Token wären alle weiteren Stapel ebenso vergeblich. */
    private function isPermanent(HttpClientException $exception): bool
    {
        return $exception instanceof TransportExceptionInterface
            || ($exception instanceof HttpExceptionInterface && in_array($exception->getResponse()->getStatusCode(), [401, 403], true));
    }
}

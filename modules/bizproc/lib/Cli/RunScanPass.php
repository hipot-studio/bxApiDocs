<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Cli;

use Bitrix\Bizproc\Internal\Service\RunScan\RunScanSettings;
use Bitrix\Bizproc\Public\Command\RunScan\RunScanCleanupCommand;
use Bitrix\Bizproc\Public\Command\RunScan\RunScanCleanupResult;
use Bitrix\Bizproc\Public\Command\RunScan\RunScanPassCommand;
use Bitrix\Bizproc\Public\Command\RunScan\RunScanPassResult;
use Bitrix\Main\Loader;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The manual pass of the run scanner: the very pass the agent makes, at the current moment, with the counters it
 * reached by source. With --cleanup, one step of the cleanup the daily agent makes instead.
 *
 * Usage:
 *   php bitrix/bitrix.php bizproc:run-scan
 *   php bitrix/bitrix.php bizproc:run-scan --cleanup
 */
final class RunScanPass extends Command
{
	private const COUNTER_TITLES = [
		RunScanPassResult::CANDIDATES => 'Candidates',
		RunScanPassResult::FIRED => 'Fired',
		RunScanPassResult::DEFERRED => 'Deferred',
		RunScanPassResult::REFUSED => 'Refused',
		RunScanPassResult::EXCLUDED => 'Excluded',
		RunScanPassResult::FAILED => 'Failed',
		RunScanPassResult::ERRORS => 'Errors',
	];

	public function isEnabled(): bool
	{
		return Loader::includeModule('bizproc');
	}

	protected function configure(): void
	{
		$this
			->setName('bizproc:run-scan')
			->setDescription('Run a pass of the run scanner the way its agent does')
			->addOption('cleanup', null, InputOption::VALUE_NONE, 'Run a step of the cleanup of the scanner instead')
		;
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);

		return $input->getOption('cleanup') ? $this->runCleanup($io) : $this->runPass($io);
	}

	private function runPass(SymfonyStyle $io): int
	{
		/** @var RunScanPassResult $result */
		$result = (new RunScanPassCommand())->run();

		$io->title('Bizproc run scan pass');
		$skipReason = $result->getSkipReason();
		if ($skipReason !== null)
		{
			$io->text(sprintf('Skipped: %s', $skipReason));
		}

		$io->text([
			sprintf('Candidates: %d', $result->getCandidates()),
			sprintf('Fired: %d', $result->getFired()),
		]);

		$rows = [];
		foreach ($result->getSources() as $source => $counters)
		{
			$row = [$source];
			foreach (array_keys(self::COUNTER_TITLES) as $counter)
			{
				$row[] = (int)($counters[$counter] ?? 0);
			}
			$rows[] = $row;
		}
		if ($rows !== [])
		{
			$io->table(['Source', ...array_values(self::COUNTER_TITLES)], $rows);
		}

		if (!$result->isSuccess())
		{
			$io->error($result->getErrorMessages());

			return self::FAILURE;
		}

		return self::SUCCESS;
	}

	private function runCleanup(SymfonyStyle $io): int
	{
		$limit = (new RunScanSettings())->getCleanupBatchSize();

		/** @var RunScanCleanupResult $result */
		$result = (new RunScanCleanupCommand($limit))->run();

		$io->title('Bizproc run scan cleanup');
		$io->text([
			sprintf('Step limit: %d', $limit),
			sprintf('More to delete: %s', $result->hasMore ? 'yes' : 'no'),
		]);

		if (!$result->isSuccess())
		{
			$io->error($result->getErrorMessages());

			return self::FAILURE;
		}

		return self::SUCCESS;
	}
}

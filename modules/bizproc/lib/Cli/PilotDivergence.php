<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Cli;

use Bitrix\Bizproc\Internal\Service\Pilot\PilotDivergenceReader;
use Bitrix\Bizproc\Internal\Service\Pilot\PortalDayRange;
use Bitrix\Main\Loader;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * How far the pilot coverage of a period diverged: the starts of employees who belonged to the audience
 * of a pilot and ran the common scheme all the same.
 *
 * Usage:
 *   php bitrix/bitrix.php bizproc:pilot-divergence --from=2026-09-01 --to=2026-09-15
 *
 * Both days belong to the report and the boundaries they stand for belong to the portal and not to the
 * zone of whoever is running the command; the moments themselves come from {@see PortalDayRange}.
 */
final class PilotDivergence extends Command
{
	/**
	 * What the count of the divergences is for. The choice of the version gives a checked member of the
	 * audience the pilot scheme and records nothing where a stopped pilot sends them back to the common
	 * one, so a divergence is a fault of that choice and never an ordinary outcome. The reach of the pilot
	 * is read out of the checked starts and the surfaces below them instead.
	 */
	private const DIVERGENCE_NOTE =
		'Divergent starts are a regression detector, not a measure of the coverage: above zero means the'
		. ' choice of the version went wrong. How far the pilot reached is the checked starts and the'
		. ' surfaces below.'
	;

	private const INCOMPLETE_REASONS = [
		PilotDivergenceReader::REASON_BEFORE_DIAGNOSTICS_START
			=> 'the period begins before the portal started storing the marks',
		PilotDivergenceReader::REASON_WRITE_FAILURE_DAY
			=> 'at least one day of the period lost the marks of a start',
	];

	public function __construct(
		private readonly PilotDivergenceReader $reader = new PilotDivergenceReader(),
	)
	{
		parent::__construct();
	}

	public function isEnabled(): bool
	{
		return Loader::includeModule('bizproc');
	}

	protected function configure(): void
	{
		$this
			->setName('bizproc:pilot-divergence')
			->setDescription('Count the starts of a pilot audience that ran the common scheme')
			->addOption('from', null, InputOption::VALUE_REQUIRED, 'First day of the period, YYYY-MM-DD, included')
			->addOption('to', null, InputOption::VALUE_REQUIRED, 'Last day of the period, YYYY-MM-DD, included')
		;
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);

		$period = PortalDayRange::ofDays($input->getOption('from'), $input->getOption('to'));

		if ($period === null)
		{
			$io->error('The period is --from=YYYY-MM-DD --to=YYYY-MM-DD, two days of the portal, both included');

			return self::FAILURE;
		}

		if ($period->isReversed())
		{
			$io->error(
				"The period is reversed: --from={$period->firstDay()} is later than --to={$period->lastDay()}"
			);

			return self::FAILURE;
		}

		$result = $this->reader->readDays($period);
		if (!$result->isSuccess())
		{
			$io->error(implode('; ', $result->getErrorMessages()));

			return self::FAILURE;
		}

		$this->report($io, $period, $result->getData());

		return self::SUCCESS;
	}

	/**
	 * @param array{
	 *     divergentStarts: int, checkedStarts: int, unavailableChecks: int,
	 *     surfaces: array<string, int>, complete: bool, incompleteReasons: string[]
	 * } $data
	 */
	private function report(SymfonyStyle $io, PortalDayRange $period, array $data): void
	{
		$io->title('Bizproc pilot coverage');
		$io->text([
			sprintf('Period: %s .. %s, days of the portal, both included', $period->firstDay(), $period->lastDay()),
			sprintf('Divergent starts: %d', $data['divergentStarts']),
			sprintf('Checked starts: %d', $data['checkedStarts']),
			sprintf('Unavailable checks: %d', $data['unavailableChecks']),
			'',
			self::DIVERGENCE_NOTE,
		]);

		$surfaces = [];
		foreach ($data['surfaces'] as $surface => $starts)
		{
			$surfaces[] = [$surface, $starts];
		}

		$io->table(['Surface', 'Starts'], $surfaces);

		if (!$data['complete'])
		{
			$io->warning(
				'The period is incomplete, so the numbers above are a lower bound: '
				. implode('; ', self::reasonsOf($data['incompleteReasons']))
			);
		}
	}

	/**
	 * @param string[] $reasons
	 *
	 * @return string[]
	 */
	private static function reasonsOf(array $reasons): array
	{
		$texts = [];
		foreach ($reasons as $reason)
		{
			$texts[] = self::INCOMPLETE_REASONS[$reason] ?? $reason;
		}

		return $texts;
	}
}

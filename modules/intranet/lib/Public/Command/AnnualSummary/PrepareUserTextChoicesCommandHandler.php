<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Public\Command\AnnualSummary;

use Bitrix\Intranet\Internal\Entity\AnnualSummary\TextChoice;
use Bitrix\Intranet\Internal\Repository\AnnualSummaryTextChoiceRepository;
use Bitrix\Intranet\Internal\Service\AnnualSummary\MetricLevelResolver;
use Bitrix\Intranet\Internal\Service\AnnualSummary\PreparedTexts\MonthlyMetricData;
use Bitrix\Intranet\Internal\Service\AnnualSummary\PreparedTexts\PredictionTexts;
use Bitrix\Intranet\Internal\Service\AnnualSummary\PreparedTexts\PreparedTextsCatalog;
use Bitrix\Intranet\Public\Provider\AnnualSummary\GenerationUserProvider;
use Bitrix\Main\Security\Random;

final class PrepareUserTextChoicesCommandHandler
{
	public function __construct(
		private readonly GenerationUserProvider $provider = new GenerationUserProvider(),
		private readonly AnnualSummaryTextChoiceRepository $repository = new AnnualSummaryTextChoiceRepository(),
		private readonly PreparedTextsCatalog $catalog = new PreparedTextsCatalog(),
		private readonly ?\Closure $randomIndex = null,
	)
	{
	}

	public function __invoke(PrepareUserTextChoicesCommand $command): void
	{
		$summaries = $this->provider->getSummaries($command->userId);
		$thresholds = $this->provider->getThresholds();
		$top = $this->provider->getTop($summaries, $thresholds);
		$resolver = new MetricLevelResolver();
		$choices = [];
		foreach ($top as $summary)
		{
			$type = $summary->getId();
			$level = $resolver->resolve($summary->getTotal(), $thresholds->getThreshold($type));
			[$month] = MonthlyMetricData::get($type, $summaries);
			$codes = $this->catalog->getMetric($type)->getVariantCodes($level, $month !== null);
			$choices[] = new TextChoice($command->userId, $type, $this->pick($codes));
		}
		if (!$top->empty())
		{
			$choices[] = new TextChoice($command->userId, 'prediction', $this->pick((new PredictionTexts())->getVariantCodes()));
		}
		$this->repository->saveByUserId($command->userId, $choices);
	}

	private function pick(array $codes): string
	{
		$maximum = count($codes) - 1;
		$index = $this->randomIndex === null ? Random::getInt(0, $maximum) : ($this->randomIndex)($maximum);

		return $codes[$index];
	}
}

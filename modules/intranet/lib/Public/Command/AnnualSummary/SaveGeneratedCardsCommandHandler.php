<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Public\Command\AnnualSummary;

use Bitrix\Intranet\Internal\Entity\AnnualSummary\Card;
use Bitrix\Intranet\Internal\Entity\AnnualSummary\GenerationJob;
use Bitrix\Intranet\Internal\Repository\AnnualSummaryCardRepository;
use Bitrix\Intranet\Internal\Repository\AnnualSummaryGenerationJobRepository;
use Bitrix\Main\ArgumentException;

final class SaveGeneratedCardsCommandHandler
{
	public function __invoke(SaveGeneratedCardsCommand $command): void
	{
		$expected = [];
		$pairs = [];
		$jobs = $command->jobs;
		$pending = 0;
		foreach ($jobs as $job)
		{
			$key = $job->getUserId() . ':' . $job->getCardType();
			if (isset($expected[$job->getId()]) || isset($pairs[$key]))
			{
				throw new ArgumentException('Duplicate generation job.');
			}
			$expected[$job->getId()] = $job;
			$pairs[$key] = true;
			$pending += (int)($job->getStatus() === GenerationJob::PENDING);
		}
		$sources = [];
		foreach ($command->cards as $card)
		{
			$key = $card->getUserId() . ':' . $card->getCardType();
			if (!isset($pairs[$key]) || isset($sources[$key]))
			{
				throw new ArgumentException('Unexpected generated card.');
			}
			$sources[$key] = $card;
		}
		if ($expected === [] || count($sources) !== count($expected))
		{
			throw new ArgumentException('Incomplete generation result.');
		}
		$repository = new AnnualSummaryGenerationJobRepository();
		if ($pending !== count($jobs))
		{
			return;
		}
		$cards = new AnnualSummaryCardRepository();
		$existing = [];
		foreach ($jobs as $job)
		{
			$existing[$job->getUserId()] ??= $cards->getByUserId($job->getUserId());
		}
		foreach ($jobs as $job)
		{
			$source = $sources[$job->getUserId() . ':' . $job->getCardType()];
			$target = $existing[$job->getUserId()]->find(
				static fn (Card $card): bool => $card->getCardType() === $job->getCardType(),
			) ?? new Card($job->getUserId(), $job->getCardType());
			$target->setTitle($source->getTitle())->setStatistic($source->getStatistic())
				->setDescription($source->getDescription())->setTheme($source->getTheme())
			;
			$cards->save($target);
		}
		foreach ($jobs as $job)
		{
			$workingJob = clone $job;
			$workingJob->accept();
			$repository->save($workingJob);
		}
	}
}

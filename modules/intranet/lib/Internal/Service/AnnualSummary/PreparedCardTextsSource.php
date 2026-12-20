<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Service\AnnualSummary;

use Bitrix\Intranet\Internal\Entity\AnnualSummary\Card;
use Bitrix\Intranet\Internal\Entity\AnnualSummary\CardCollection;
use Bitrix\Intranet\Internal\Entity\AnnualSummary\SummaryCollection;
use Bitrix\Intranet\Internal\Repository\AnnualSummaryTextChoiceRepository;
use Bitrix\Intranet\Internal\Service\AnnualSummary\PreparedTexts\MonthlyMetricData;
use Bitrix\Intranet\Internal\Service\AnnualSummary\PreparedTexts\PredictionTexts;
use Bitrix\Intranet\Internal\Service\AnnualSummary\PreparedTexts\PreparedTextsCatalog;
use Bitrix\Main\ArgumentException;

final class PreparedCardTextsSource
{
	public function __construct(
		private readonly AnnualSummaryTextChoiceRepository $repository = new AnnualSummaryTextChoiceRepository(),
		private readonly PreparedTextsCatalog $catalog = new PreparedTextsCatalog(),
		private readonly PredictionTexts $predictions = new PredictionTexts(),
	)
	{
	}

	public function getByUserId(int $userId, SummaryCollection $summaries): CardCollection
	{
		$cards = new CardCollection();
		foreach ($this->repository->getByUserId($userId) as $choice)
		{
			$type = $choice->getCardType();
			$code = $choice->getVariantCode();
			try
			{
				$card = new Card(userId: $userId, cardType: $type);
				if ($type === 'prediction')
				{
					$card->setDescription($this->predictions->getText($code));
				}
				else
				{
					$summary = $summaries->getById($type);
					if ($summary === null)
					{
						continue;
					}
					[$month, $count] = MonthlyMetricData::get($type, $summaries);
					$text = $this->catalog->getMetric($type)->render($code, $summary->getTotal(), $month, $count);
					$card->setTitle($text['title'])->setStatistic($text['statistic'])->setDescription($text['description']);
				}
				$cards->add($card);
			}
			catch (ArgumentException)
			{
				continue;
			}
		}

		return $cards;
	}
}

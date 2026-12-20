<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Repository\Mapper;

use Bitrix\Intranet\Internal\Entity\AnnualSummary\Card;
use Bitrix\Intranet\Internal\Model\AnnualSummaryCardTable;
use Bitrix\Intranet\Internal\Model\EO_AnnualSummaryCard;

final class AnnualSummaryCardMapper
{
	public function convertFromOrm(EO_AnnualSummaryCard $model): Card
	{
		$card = (new Card($model->getUserId(), $model->getCardType()))
			->setTitle($model->getTitle())
			->setStatistic($model->getStatistic())
			->setDescription($model->getDescription())
			->setTheme($model->getTheme())
		;
		if ($model->getId() !== null)
		{
			$card->setId($model->getId());
		}

		return $card;
	}

	public function convertToOrm(Card $card): EO_AnnualSummaryCard
	{
		$model = $card->getId() === null
			? AnnualSummaryCardTable::createObject()
			: AnnualSummaryCardTable::wakeUpObject($card->getId());
		$model
			->setUserId($card->getUserId())
			->setCardType($card->getCardType())
			->setTitle($card->getTitle())
			->setStatistic($card->getStatistic())
			->setDescription($card->getDescription())
			->setTheme($card->getTheme())
		;

		return $model;
	}
}

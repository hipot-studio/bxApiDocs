<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Repository;

use Bitrix\Intranet\Internal\Entity\AnnualSummary\Card;
use Bitrix\Intranet\Internal\Entity\AnnualSummary\CardCollection;
use Bitrix\Intranet\Internal\Model\AnnualSummaryCardTable;
use Bitrix\Intranet\Internal\Repository\Mapper\AnnualSummaryCardMapper;
use Bitrix\Main\Repository\Exception\PersistenceException;
use Bitrix\Main\Repository\RepositoryInterface;

final class AnnualSummaryCardRepository implements RepositoryInterface
{
	private const TEXT_FIELDS = ['TITLE', 'STATISTIC', 'DESCRIPTION', 'THEME'];

	public function __construct(private readonly AnnualSummaryCardMapper $mapper = new AnnualSummaryCardMapper())
	{
	}

	/**
	 * Returns saved cards belonging to the specified user.
	 *
	 * @param int $userId
	 * @return CardCollection
	 */
	public function getByUserId(int $userId): CardCollection
	{
		$result = AnnualSummaryCardTable::query()
			->setSelect(['ID', 'USER_ID', 'CARD_TYPE', ...self::TEXT_FIELDS])
			->where('USER_ID', $userId)
			->setOrder(['CARD_TYPE' => 'ASC'])
			->exec()
		;
		$cards = new CardCollection();
		while ($model = $result->fetchObject())
		{
			$cards->add($this->mapper->convertFromOrm($model));
		}

		return $cards;
	}

	/**
	 * Saves the card through ORM and sets its persisted ID.
	 *
	 * @param Card $card
	 * @return void
	 * @throws PersistenceException
	 */
	public function save(Card $card): void
	{
		try
		{
			$model = $this->mapper->convertToOrm($card);
			$result = $model->save();
			if (!$result->isSuccess())
			{
				throw new PersistenceException('Annual summary card could not be saved.', errors: $result->getErrors());
			}
			$card->setId($model->getId());
		}
		catch (PersistenceException $exception)
		{
			throw $exception;
		}
		catch (\Throwable $exception)
		{
			throw new PersistenceException('Annual summary card could not be saved.', $exception);
		}
	}
}

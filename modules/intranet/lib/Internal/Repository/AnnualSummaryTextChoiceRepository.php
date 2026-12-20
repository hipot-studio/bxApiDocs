<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Repository;

use Bitrix\Intranet\Internal\Entity\AnnualSummary\TextChoice;
use Bitrix\Intranet\Internal\Model\AnnualSummaryTextChoiceTable;
use Bitrix\Main\Application;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Repository\Exception\PersistenceException;
use Bitrix\Main\Repository\RepositoryInterface;

class AnnualSummaryTextChoiceRepository implements RepositoryInterface
{
	public function getByUserId(int $userId): array
	{
		$this->assertUserId($userId);
		$rows = AnnualSummaryTextChoiceTable::query()
			->setSelect(['ID', 'USER_ID', 'CARD_TYPE', 'VARIANT_CODE'])
			->where('USER_ID', $userId)
			->setOrder(['CARD_TYPE' => 'ASC'])
			->exec()
		;
		$choices = [];
		while ($row = $rows->fetch())
		{
			$choices[] = (new TextChoice((int)$row['USER_ID'], $row['CARD_TYPE'], $row['VARIANT_CODE']))
				->setId((int)$row['ID'])
			;
		}

		return $choices;
	}

	public function saveByUserId(int $userId, array $choices): void
	{
		$this->assertUserId($userId);
		$types = [];
		foreach ($choices as $choice)
		{
			if (!($choice instanceof TextChoice) || $choice->getUserId() !== $userId
				|| isset($types[$choice->getCardType()]))
			{
				throw new ArgumentException('Annual summary text choices must identify distinct cards of one user.');
			}
			$types[$choice->getCardType()] = true;
		}
		if ($choices === [])
		{
			return;
		}
		try
		{
			$connection = Application::getConnection();
			$helper = $connection->getSqlHelper();
			$rows = [];
			foreach ($choices as $choice)
			{
				$rows[] = [
					'USER_ID' => $userId,
					'CARD_TYPE' => $choice->getCardType(),
					'VARIANT_CODE' => $choice->getVariantCode(),
				];
			}
			$sql = $helper->prepareMergeValues(
				AnnualSummaryTextChoiceTable::getTableName(),
				['USER_ID', 'CARD_TYPE'],
				$rows,
				['VARIANT_CODE'],
			);
			$connection->queryExecute($sql);
			AnnualSummaryTextChoiceTable::cleanCache();
			$idsByType = [];
			foreach ($this->getByUserId($userId) as $savedChoice)
			{
				$idsByType[$savedChoice->getCardType()] = $savedChoice->getId();
			}
			foreach ($choices as $choice)
			{
				$choice->setId($idsByType[$choice->getCardType()]);
			}
		}
		catch (PersistenceException $exception)
		{
			throw $exception;
		}
		catch (\Throwable $exception)
		{
			throw new PersistenceException('Annual summary text choices could not be saved.', $exception);
		}
	}

	private function assertUserId(int $userId): void
	{
		if ($userId <= 0 || $userId > 2147483647)
		{
			throw new ArgumentException('Annual summary user ID is invalid.');
		}
	}
}

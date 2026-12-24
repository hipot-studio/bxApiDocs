<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RequestTemplate\Repository;

use Bitrix\AiAssistant\RequestTemplate\Model\RequestTemplateFavoriteTable;
use Bitrix\Main\Application;
use Bitrix\Main\DB\SqlQueryException;
use Bitrix\Main\Error;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;

/**
 * What a user marked as a favorite, kept by TEMPLATE_KEY.
 *
 * The keys are returned as they are stored, without being held against the catalog: whether a
 * record behind a key is still visible is decided by {@see \Bitrix\AiAssistant\RequestTemplate\Access\VisibilityScope}
 * where the section is built, and a mark of a record hidden today is not worth losing, because the
 * record may come back tomorrow.
 */
final class FavoriteRepository
{
	/** @return string[] */
	public function getKeys(int $userId): array
	{
		if ($userId < 1)
		{
			return [];
		}

		$rows = RequestTemplateFavoriteTable::query()
			->setSelect(['TEMPLATE_KEY'])
			->where('USER_ID', $userId)
			->setOrder(['ID' => 'ASC'])
			->fetchAll()
		;

		return array_map(static fn(array $row): string => (string)$row['TEMPLATE_KEY'], $rows);
	}

	/** Idempotent both ways: marking what is already marked and removing what is not are no-ops. */
	public function set(int $userId, string $key, bool $isFavorite): Result
	{
		$result = new Result();
		if ($userId < 1 || $key === '')
		{
			return $result->addError(new Error('A favorite is kept for a user and a key.'));
		}

		if (!$isFavorite)
		{
			RequestTemplateFavoriteTable::deleteByFilter(
				Query::filter()
					->where('USER_ID', $userId)
					->where('TEMPLATE_KEY', $key)
			);

			return $result;
		}

		// One statement instead of a lookup and an insert: two requests marking the same record at
		// once meet on the unique index, and the one that comes second keeps the first row as it is.
		$connection = Application::getConnection();
		$queries = $connection->getSqlHelper()->prepareMerge(
			RequestTemplateFavoriteTable::getTableName(),
			['USER_ID', 'TEMPLATE_KEY'],
			[
				'USER_ID' => $userId,
				'TEMPLATE_KEY' => $key,
				'DATE_CREATE' => new DateTime(),
			],
			['USER_ID' => $userId],
		);

		try
		{
			foreach ($queries as $query)
			{
				$connection->queryExecute($query);
			}
		}
		catch (SqlQueryException)
		{
			// The text of the query stays out of the answer.
			return $result->addError(new Error('The favorite was not saved.'));
		}

		return $result;
	}
}

<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Repository;

use Bitrix\AiAssistant\Core\Model\GenerationStopTable;
use Bitrix\Main\Type\DateTime;

/**
 * Storage of stop intents. Every read and write goes through the primary key: the polling endpoint
 * has a one-second budget for the whole answer, so there is nothing here to scan.
 */
class GenerationStopRepository
{
	public function find(string $contextId): ?array
	{
		if ($contextId === '')
		{
			return null;
		}

		$row = GenerationStopTable::getByPrimary($contextId)->fetch();

		return $row === false ? null : $row;
	}

	public function add(string $contextId, DateTime $requestedAt): bool
	{
		return GenerationStopTable::add([
			'CONTEXT_ID' => $contextId,
			'REQUESTED_AT' => $requestedAt,
		])->isSuccess();
	}

	public function refreshRequestedAt(string $contextId, DateTime $requestedAt): bool
	{
		return GenerationStopTable::update($contextId, ['REQUESTED_AT' => $requestedAt])->isSuccess();
	}

	public function acknowledge(string $contextId, DateTime $acknowledgedAt): bool
	{
		return GenerationStopTable::update($contextId, ['ACKNOWLEDGED_AT' => $acknowledgedAt])->isSuccess();
	}

	public function delete(string $contextId): bool
	{
		if ($contextId === '')
		{
			return false;
		}

		return GenerationStopTable::delete($contextId)->isSuccess();
	}

	/** @param string[] $contextIds */
	public function deleteMany(array $contextIds): void
	{
		if ($contextIds === [])
		{
			return;
		}

		GenerationStopTable::deleteByFilter(['CONTEXT_ID' => $contextIds]);
	}
}

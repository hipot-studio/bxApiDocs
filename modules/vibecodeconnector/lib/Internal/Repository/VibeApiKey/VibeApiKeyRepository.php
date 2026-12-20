<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Repository\VibeApiKey;

use Bitrix\Main\Application;
use Bitrix\Main\ORM\Fields\CryptoField;
use Bitrix\Main\Repository\Exception\PersistenceException;
use Bitrix\Main\Repository\RepositoryInterface;
use Bitrix\Vibecodeconnector\Internal\Entity\VibeApiKey\VibeApiKey;
use Bitrix\Vibecodeconnector\Internal\Model\VibeApiKey\VibeApiKeyTable;

class VibeApiKeyRepository implements RepositoryInterface
{
	public function get(int $userId, string $consumer): ?VibeApiKey
	{
		if (!CryptoField::cryptoAvailable())
		{
			return null;
		}

		$row = VibeApiKeyTable::getRow(['filter' => ['=USER_ID' => $userId, '=CONSUMER' => $consumer]]);

		return $row
			? new VibeApiKey(
				$userId,
				$consumer,
				(string)$row['API_KEY'],
				$row['EXPIRES_AT'],
				(string)$row['API_BASE_URL'],
			)
			: null
		;
	}

	public function save(VibeApiKey $entity): void
	{
		if (!CryptoField::cryptoAvailable())
		{
			throw new PersistenceException('The portal has no encryption key, the Vibe API key cannot be stored');
		}

		$filter = ['=USER_ID' => $entity->getUserId(), '=CONSUMER' => $entity->getConsumer()];
		$fields = [
			'API_KEY' => $entity->getApiKey(),
			'API_BASE_URL' => $entity->getApiBaseUrl(),
			'EXPIRES_AT' => $entity->getExpiresAt(),
		];
		$id = VibeApiKeyTable::getRow(['select' => ['ID'], 'filter' => $filter])['ID'] ?? null;
		$result = $id
			? VibeApiKeyTable::update($id, $fields)
			: VibeApiKeyTable::add(['USER_ID' => $entity->getUserId(), 'CONSUMER' => $entity->getConsumer()] + $fields)
		;
		if (!$result->isSuccess())
		{
			throw new PersistenceException('Unable to save the Vibe API key', errors: $result->getErrors());
		}
	}

	public function deleteAllForUser(int $userId): int
	{
		VibeApiKeyTable::deleteByFilter(['=USER_ID' => $userId]);

		return Application::getConnection()->getAffectedRowsCount();
	}
}

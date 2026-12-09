<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Repository\Catalog;

use Bitrix\Main\Application;
use Bitrix\Main\Entity\EntityInterface;
use Bitrix\Main\ORM\Fields\CryptoField;
use Bitrix\Main\Repository\Exception\PersistenceException;
use Bitrix\Main\Repository\RepositoryInterface;
use Bitrix\Main\Type\DateTime;
use Bitrix\Vibecodeconnector\Internal\Entity\Catalog\ExternalToken;
use Bitrix\Vibecodeconnector\Internal\Model\Catalog\ExternalTokenTable;

class ExternalTokenRepository implements RepositoryInterface
{
	private const SELECT_FIELDS = [
		'ID',
		'USER_ID',
		'CATALOG_ITEM_ID',
		'TOKEN',
		'KEY_VERSION',
		'LAST_CHARS',
		'SAVED_BY',
		'SAVED_AT',
	];

	public function getById(mixed $id): ?ExternalToken
	{
		return $this->findOne(['=ID' => (int)$id]);
	}

	public function getByOwner(int $userId, int $catalogItemId): ?ExternalToken
	{
		return $this->findOne(['=USER_ID' => $userId, '=CATALOG_ITEM_ID' => $catalogItemId]);
	}

	public function save(EntityInterface $entity): void
	{
		if (!$entity instanceof ExternalToken)
		{
			throw new PersistenceException('Entity must be an instance of ExternalToken');
		}
		if (!$this->isTokenEncrypted())
		{
			throw new PersistenceException('The portal has no encryption key, the token cannot be stored');
		}

		$token = $entity->getToken();
		$lastChars = mb_substr($token, -4);
		$savedBy = $entity->getUserId();
		$savedAt = new DateTime();
		$fields = [
			'TOKEN' => $token,
			'KEY_VERSION' => $entity->getKeyVersion(),
			'FINGERPRINT' => hash('sha256', $token),
			'LAST_CHARS' => $lastChars,
			'SAVED_BY' => $savedBy,
			'SAVED_AT' => $savedAt,
		];

		$existing = ExternalTokenTable::query()
			->setSelect(['ID'])
			->where('USER_ID', $entity->getUserId())
			->where('CATALOG_ITEM_ID', $entity->getCatalogItemId())
			->fetch()
		;

		try
		{
			$result = $existing
				? ExternalTokenTable::update((int)$existing['ID'], $fields)
				: ExternalTokenTable::add(
					['USER_ID' => $entity->getUserId(), 'CATALOG_ITEM_ID' => $entity->getCatalogItemId()] + $fields,
				)
			;
		}
		catch (\Exception $exception)
		{
			throw new PersistenceException($exception->getMessage(), previous: $exception);
		}

		if (!$result->isSuccess())
		{
			throw new PersistenceException('Unable to save the solution token', errors: $result->getErrors());
		}

		$entity
			->setId((int)$result->getId())
			->setLastChars($lastChars)
			->setSavedBy($savedBy)
			->setSavedAt($savedAt)
		;
	}

	public function delete(mixed $id): void
	{
		$this->deleteById((int)$id);
	}

	public function deleteById(int $id): int
	{
		return $this->deleteByFilter(['=ID' => $id]);
	}

	public function deleteAllForUser(int $userId): int
	{
		return $this->deleteByFilter(['=USER_ID' => $userId]);
	}

	public function deleteAllForCatalogItem(int $catalogItemId): int
	{
		return $this->deleteByFilter(['=CATALOG_ITEM_ID' => $catalogItemId]);
	}

	public function deleteByFingerprint(string $fingerprint): int
	{
		return $this->deleteByFilter(['=FINGERPRINT' => $fingerprint]);
	}

	private function findOne(array $filter): ?ExternalToken
	{
		if (!CryptoField::cryptoAvailable())
		{
			return null;
		}

		$row = ExternalTokenTable::query()->setSelect(self::SELECT_FIELDS)->setFilter($filter)->fetch();

		return $row ? $this->mapRow($row) : null;
	}

	private function deleteByFilter(array $filter): int
	{
		ExternalTokenTable::deleteByFilter($filter);

		return Application::getConnection()->getAffectedRowsCount();
	}

	private function isTokenEncrypted(): bool
	{
		$field = ExternalTokenTable::getEntity()->getField('TOKEN');

		return in_array([$field, 'encrypt'], $field->getSaveDataModifiers(), true);
	}

	private function mapRow(array $row): ExternalToken
	{
		return (new ExternalToken(
			(int)$row['USER_ID'],
			(int)$row['CATALOG_ITEM_ID'],
			(string)$row['TOKEN'],
			(int)$row['KEY_VERSION'],
			(int)$row['ID'],
		))
			->setLastChars((string)$row['LAST_CHARS'])
			->setSavedBy((int)$row['SAVED_BY'])
			->setSavedAt($row['SAVED_AT'])
		;
	}
}

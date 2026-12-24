<?php

declare(strict_types=1);

namespace Bitrix\Rest\Internal\Repository;

use Bitrix\Main\Application;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\DB\TransactionException;
use Bitrix\Main\Entity\EntityInterface;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Repository\Exception\PersistenceException;
use Bitrix\Main\Type\Date;
use Bitrix\Rest\APAuth\PasswordTable;
use Bitrix\Rest\APAuth\PermissionTable;
use Bitrix\Rest\Enum\APAuth\PasswordType;
use Bitrix\Rest\Internal\Contract\Repository\IncomingWebhookRepositoryInterface;
use Bitrix\Rest\Internal\Entity\IncomingWebhook\IncomingWebhookAttribute;
use Bitrix\Rest\Internal\Entity\IncomingWebhook\IncomingWebhookAttributeCollection;
use Bitrix\Rest\Internal\Entity\IncomingWebhook\IncomingWebhookCollection;
use Bitrix\Rest\Internal\Entity\IncomingWebhook\IncomingWebhookExternalAttribute;
use Bitrix\Rest\Internal\Entity\IncomingWebhook\IncomingWebhook;
use Bitrix\Rest\Internal\Integration\Bitrix24\LicenseScannerStateInvalidator;
use Bitrix\Rest\Internal\Model\IncomingWebhookAttributeTable;
use Bitrix\Rest\Internal\Repository\IncomingWebhook\WebhookFilter;
use Bitrix\Rest\Internal\Repository\IncomingWebhook\WebhookPager;
use Bitrix\Rest\Internal\Repository\IncomingWebhook\WebhookSort;
use Bitrix\Rest\Internal\Repository\Mapper\IncomingWebhookMapper;

class IncomingWebhookRepository implements IncomingWebhookRepositoryInterface
{
	public function __construct(
		private readonly IncomingWebhookMapper $mapper = new IncomingWebhookMapper(),
	)
	{
	}

	public function getById(mixed $id): ?IncomingWebhook
	{
		$ormModel = PasswordTable::query()
			->setSelect(['*'])
			->where('ID', $id)
			->setLimit(1)
			->fetchObject()
		;

		if (!$ormModel)
		{
			return null;
		}

		$passwordId = (int)$ormModel->getId();
		$scopes = $this->getScopes($passwordId);
		$attributes = $this->getExternalAttributes($passwordId);

		return $this->mapper->convertFromOrm($ormModel, $scopes, $attributes);
	}

	public function getByWebhookId(string $webhookId): ?IncomingWebhook
	{
		$ormModel = PasswordTable::query()
			->setSelect(['*'])
			->where('PASSWORD', $webhookId)
			->setLimit(1)
			->fetchObject()
		;

		if (!$ormModel)
		{
			return null;
		}

		$passwordId = (int)$ormModel->getId();
		$scopes = $this->getScopes($passwordId);
		$attributes = $this->getExternalAttributes($passwordId);

		return $this->mapper->convertFromOrm($ormModel, $scopes, $attributes);
	}

	/**
	 * @return IncomingWebhook[]
	 */
	public function getListByUser(int $userId, int $offset = 0, int $limit = 50): array
	{
		$ormModels = PasswordTable::query()
			->setSelect(['*'])
			->where('USER_ID', $userId)
			->where('TYPE', PasswordType::User->value)
			->addOrder('ID', 'ASC')
			->setOffset($offset)
			->setLimit($limit)
			->fetchCollection()
		;

		$passwordIds = [];
		foreach ($ormModels as $ormModel)
		{
			$passwordIds[] = $ormModel->getId();
		}

		$scopesByPassword = $this->getScopesBatch($passwordIds);
		$attributesByPassword = $this->getExternalAttributesBatch($passwordIds);

		$result = [];
		foreach ($ormModels as $ormModel)
		{
			$passwordId = (int)$ormModel->getId();
			$scopes = $scopesByPassword[$passwordId] ?? [];
			$attributes = $attributesByPassword[$passwordId] ?? new IncomingWebhookAttributeCollection();
			$result[] = $this->mapper->convertFromOrm($ormModel, $scopes, $attributes);
		}

		return $result;
	}

	public function getList(
		WebhookFilter $filter,
		?WebhookSort $sort = null,
		?WebhookPager $pager = null,
	): IncomingWebhookCollection
	{
		$sort ??= new WebhookSort();
		$pager ??= new WebhookPager();

		$query = $this->buildFilterQuery($filter)
			->setSelect(['*'])
			->setOffset($pager->getOffset())
			->setLimit($pager->getLimit())
		;

		$orderBy = $sort->isEmpty() ? ['ID' => 'DESC'] : $sort->toArray();
		foreach ($orderBy as $field => $order)
		{
			$query->addOrder($field, $order);
		}

		$ormModels = $query->fetchCollection();

		$passwordIds = [];
		foreach ($ormModels as $ormModel)
		{
			$passwordIds[] = (int)$ormModel->getId();
		}

		$scopesByPassword = $this->getScopesBatch($passwordIds);
		$attributesByPassword = $this->getExternalAttributesBatch($passwordIds);

		$collection = new IncomingWebhookCollection();
		foreach ($ormModels as $ormModel)
		{
			$passwordId = (int)$ormModel->getId();
			$scopes = $scopesByPassword[$passwordId] ?? [];
			$attributes = $attributesByPassword[$passwordId] ?? new IncomingWebhookAttributeCollection();
			$collection->add($this->mapper->convertFromOrm($ormModel, $scopes, $attributes));
		}

		return $collection;
	}

	public function getCount(WebhookFilter $filter): int
	{
		return (int)$this->buildFilterQuery($filter)
			->addSelect('ID')
			->countTotal(true)
			->exec()
			->getCount()
		;
	}

	public function exists(WebhookFilter $filter): bool
	{
		return $this->buildFilterQuery($filter)
			->setSelect(['ID'])
			->setLimit(1)
			->fetch() !== false
		;
	}

	private function buildFilterQuery(WebhookFilter $filter): Query
	{
		$query = PasswordTable::query();

		$userId = $filter->getUserId();
		if ($userId !== null)
		{
			$query->where('USER_ID', $userId);
		}

		$type = $filter->getType();
		if ($type !== null)
		{
			$query->where('TYPE', $type->value);
		}

		$active = $filter->getActive();
		if ($active !== null)
		{
			$query->where('ACTIVE', $active ? PasswordTable::ACTIVE : PasswordTable::INACTIVE);
		}

		$scopes = $filter->getScopes();
		if ($scopes !== null)
		{
			$query->whereIn('ID', PermissionTable::query()
				->setSelect(['PASSWORD_ID'])
				->whereIn('PERM', $scopes));
		}

		$attributes = $filter->getExternalAttributes();
		if ($attributes !== null)
		{
			$query->whereIn('ID', $this->buildPasswordIdsByExternalAttributesQuery($attributes));
		}

		return $query;
	}

	private function buildPasswordIdsByExternalAttributesQuery(array $attributes): Query
	{
		$codeFilter = Query::filter()->logic('or');
		foreach ($attributes as $code => $value)
		{
			$condition = Query::filter()->where('CODE', $code);
			if ($value !== null)
			{
				$condition->where('VALUE', $value);
			}
			$codeFilter->where($condition);
		}

		return IncomingWebhookAttributeTable::query()
			->setSelect(['PASSWORD_ID'])
			->where('TYPE', IncomingWebhookAttribute::TYPE_EXTERNAL)
			->where($codeFilter)
			->setGroup(['PASSWORD_ID'])
			->registerRuntimeField(new ExpressionField('MATCHED_CODES', 'COUNT(DISTINCT %s)', 'CODE'))
			->where('MATCHED_CODES', count($attributes))
		;
	}

	/**
	 * @param IncomingWebhook $entity
	 *
	 * @throws PersistenceException
	 */
	public function save(EntityInterface $entity): void
	{
		try
		{
			$result = $this->mapper->convertToOrm($entity)->save();
		}
		catch (\Exception $e)
		{
			throw new PersistenceException($e->getMessage(), previous: $e);
		}

		if ($result->isSuccess() && !$entity->getId())
		{
			$entity->setId($result->getId());
		}

		if (!$result->isSuccess())
		{
			throw new PersistenceException('Unable to save incoming webhook');
		}

		$this->saveExternalAttributes($entity);
	}

	/**
	 * @throws PersistenceException
	 */
	public function delete(mixed $id): void
	{
		try
		{
			$result = PasswordTable::delete($id);
		}
		catch (\Exception $e)
		{
			throw new PersistenceException($e->getMessage(), previous: $e);
		}

		if (!$result->isSuccess())
		{
			throw new PersistenceException('Unable to delete incoming webhook');
		}
	}

	private function getScopes(int $passwordId): array
	{
		$permissions = PermissionTable::query()
			->setSelect(['PERM'])
			->where('PASSWORD_ID', $passwordId)
			->fetchAll()
		;

		return array_column($permissions, 'PERM');
	}

	private function getExternalAttributes(int $passwordId): IncomingWebhookAttributeCollection
	{
		$ormAttributes = IncomingWebhookAttributeTable::query()
			->setSelect(['*'])
			->where('PASSWORD_ID', $passwordId)
			->where('TYPE', IncomingWebhookAttribute::TYPE_EXTERNAL)
			->fetchCollection()
		;

		$collection = new IncomingWebhookAttributeCollection();
		foreach ($ormAttributes as $attribute)
		{
			$collection->add(
				(new IncomingWebhookExternalAttribute(
					(int)$attribute->getPasswordId(),
					$attribute->getCode(),
					$attribute->getValue(),
				))
					->setId((int)$attribute->getId()),
			);
		}

		return $collection;
	}

	private function getScopesBatch(array $passwordIds): array
	{
		if (empty($passwordIds))
		{
			return [];
		}

		$permissions = PermissionTable::query()
			->setSelect(['PASSWORD_ID', 'PERM'])
			->whereIn('PASSWORD_ID', $passwordIds)
			->fetchAll()
		;

		$result = [];
		foreach ($permissions as $permission)
		{
			$result[(int)$permission['PASSWORD_ID']][] = $permission['PERM'];
		}

		return $result;
	}

	/**
	 * @param int[] $passwordIds
	 *
	 * @return array<int, IncomingWebhookAttributeCollection>
	 */
	private function getExternalAttributesBatch(array $passwordIds): array
	{
		if (empty($passwordIds))
		{
			return [];
		}

		$ormAttributes = IncomingWebhookAttributeTable::query()
			->setSelect(['*'])
			->whereIn('PASSWORD_ID', $passwordIds)
			->where('TYPE', IncomingWebhookAttribute::TYPE_EXTERNAL)
			->fetchCollection()
		;

		$result = [];
		foreach ($ormAttributes as $attribute)
		{
			$passwordId = (int)$attribute->getPasswordId();
			$result[$passwordId] ??= new IncomingWebhookAttributeCollection();
			$result[$passwordId]->add(
				(new IncomingWebhookExternalAttribute(
					$passwordId,
					$attribute->getCode(),
					$attribute->getValue(),
				))
					->setId((int)$attribute->getId()),
			);
		}

		return $result;
	}

	/**
	 * @throws PersistenceException
	 */
	private function saveExternalAttributes(IncomingWebhook $entity): void
	{
		$passwordId = $entity->getId();
		if ($passwordId === null)
		{
			return;
		}

		$codes = [];
		$rows = [];

		foreach ($entity->getExternalAttributes() as $attribute)
		{
			$codes[] = $attribute->getCode();
			$rows[] = [
				'PASSWORD_ID' => $passwordId,
				'TYPE' => IncomingWebhookAttribute::TYPE_EXTERNAL,
				'CODE' => $attribute->getCode(),
				'VALUE' => $attribute->getValue(),
			];
		}

		if (!empty($rows))
		{
			$result = IncomingWebhookAttributeTable::addMergeMulti($rows, ignoreEvents: true);
			if (!$result->isSuccess())
			{
				throw new PersistenceException(
					'Unable to save incoming webhook external attributes: '
					. implode(', ', $result->getErrorMessages()),
				);
			}
		}

		IncomingWebhookAttributeTable::deleteOrphansByPasswordId(
			$passwordId,
			IncomingWebhookAttribute::TYPE_EXTERNAL,
			$codes,
		);
	}

	/**
	 * The guard repeats the caller checks inside the statement, so a webhook deactivated or prolonged further
	 * between the read and this write is left untouched.
	 *
	 * @return bool whether the row was updated
	 * @throws ArgumentException
	 * @throws PersistenceException
	 */
	public function prolong(int $passwordId, Date $dateExpire, Date $currentDate): bool
	{
		if ($passwordId <= 0)
		{
			throw new ArgumentException('Incoming webhook id must be a positive integer', 'passwordId');
		}

		$isProlongable = Query::filter()
			->logic('or')
			->where('ACTIVE', PasswordTable::ACTIVE)
			->where('DATE_EXPIRE', '<', $currentDate)
		;

		$filter = Query::filter()
			->where('ID', $passwordId)
			->whereNotNull('DATE_EXPIRE')
			->where('DATE_EXPIRE', '<=', $dateExpire)
			->where($isProlongable)
		;

		try
		{
			$result = PasswordTable::updateByFilter($filter, [
				'DATE_EXPIRE' => $dateExpire,
				'ACTIVE' => PasswordTable::ACTIVE,
			]);
		}
		catch (\Exception $e)
		{
			throw new PersistenceException($e->getMessage(), previous: $e);
		}

		// updateByFilter skips ORM events, so the ACTIVE change has to invalidate the scanner state on its own.
		$affected = $result->getAffectedRowsCount() > 0;
		if ($affected)
		{
			LicenseScannerStateInvalidator::reset();
		}

		return $affected;
	}

	/**
	 * @throws ArgumentException
	 * @throws PersistenceException
	 */
	public function deactivateIfExpired(int $passwordId, Date $currentDate): void
	{
		if ($passwordId <= 0)
		{
			throw new ArgumentException('Incoming webhook id must be a positive integer', 'passwordId');
		}

		$filter = Query::filter()
			->where('ID', $passwordId)
			->where('ACTIVE', PasswordTable::ACTIVE)
			->whereNotNull('DATE_EXPIRE')
			->where('DATE_EXPIRE', '<', $currentDate)
		;

		try
		{
			$result = PasswordTable::updateByFilter($filter, ['ACTIVE' => PasswordTable::INACTIVE]);
		}
		catch (\Exception $e)
		{
			throw new PersistenceException($e->getMessage(), previous: $e);
		}

		// updateByFilter skips ORM events, so the ACTIVE change has to invalidate the scanner state on its own.
		// Called on every request of an expired webhook, hence the affected rows guard.
		if ($result->getAffectedRowsCount() > 0)
		{
			LicenseScannerStateInvalidator::reset();
		}
	}

	public function replaceScopes(IncomingWebhook $webhook, array $scopes): void
	{
		$passwordId = (int)$webhook->getId();

		try
		{
			$currentScopes = $webhook->getScopes();
			$obsolete = array_values(array_diff($currentScopes, $scopes));
			$added = array_values(array_diff($scopes, $currentScopes));

			if (empty($obsolete) && empty($added))
			{
				return;
			}

			$this->runInTransaction(static function () use ($passwordId, $obsolete, $added): void {
				if (!empty($obsolete))
				{
					PermissionTable::deleteByFilter([
						'=PASSWORD_ID' => $passwordId,
						'@PERM' => $obsolete,
					]);
				}

				if (!empty($added))
				{
					$result = PermissionTable::addMulti(
						array_map(
							static fn(string $scope): array => [
								'PASSWORD_ID' => $passwordId,
								'PERM' => $scope,
							],
							$added,
						),
						ignoreEvents: true,
					);
					if (!$result->isSuccess())
					{
						throw new PersistenceException(
							'Unable to save incoming webhook scopes: ' . implode(', ', $result->getErrorMessages()),
						);
					}
				}
			});

			PermissionTable::cleanCache();
		}
		catch (PersistenceException $e)
		{
			throw $e;
		}
		catch (\Exception $e)
		{
			throw new PersistenceException($e->getMessage(), previous: $e);
		}
	}

	public function deleteScopes(int $passwordId): void
	{
		try
		{
			PermissionTable::deleteByFilter(['=PASSWORD_ID' => $passwordId]);
		}
		catch (\Exception $e)
		{
			throw new PersistenceException($e->getMessage(), previous: $e);
		}
	}

	public function updateTitle(int $passwordId, string $title): void
	{
		try
		{
			$result = PasswordTable::update($passwordId, ['TITLE' => $title]);
		}
		catch (\Exception $e)
		{
			throw new PersistenceException($e->getMessage(), previous: $e);
		}

		if (!$result->isSuccess())
		{
			throw new PersistenceException(
				'Unable to update incoming webhook title: ' . implode(', ', $result->getErrorMessages()),
			);
		}
	}

	private function runInTransaction(callable $operation): void
	{
		$connection = Application::getConnection();
		$connection->startTransaction();

		try
		{
			$operation();
			$connection->commitTransaction();
		}
		catch (\Throwable $exception)
		{
			try
			{
				$connection->rollbackTransaction();
			}
			catch (TransactionException)
			{
			}

			throw $exception;
		}
	}
}

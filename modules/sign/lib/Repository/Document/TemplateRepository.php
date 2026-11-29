<?php

namespace Bitrix\Sign\Repository\Document;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\Application;
use Bitrix\Main\DB\SqlExpression;
use Bitrix\Main\Error;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Filter\ConditionTree;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Result;
use Bitrix\Main\Security\Random;
use Bitrix\Sign\Helper\IterationHelper;
use Bitrix\Sign\Internal;
use Bitrix\Sign\Internal\Document\Template as TemplateModel;
use Bitrix\Sign\Internal\Document\Template\TemplateFolderRelationTable;
use Bitrix\Sign\Internal\Document\TemplateCollection as TemplateCollectionModel;
use Bitrix\Sign\Internal\Document\TemplateTable;
use Bitrix\Sign\Item;
use Bitrix\Sign\Model\ItemBinder\BaseItemToModelBinder;
use Bitrix\Sign\Result\Operation\Document\Template\CreateTemplateResult;
use Bitrix\Sign\Type;
use Bitrix\Sign\Type\Document\InitiatedByType;
use Bitrix\Sign\Type\Member\EntityType;
use Bitrix\Sign\Type\Member\Role;
use Bitrix\Sign\Type\Template\Status;
use Bitrix\Sign\Type\Template\Visibility;

class TemplateRepository
{
	public function add(Item\Document\Template $item): Result
	{
		$item->uid = $this->generateUniqueUid();
		$filledMemberEntity = $this
			->extractModelFromItem($item)
		;

		$saveResult = $filledMemberEntity->save();

		if (!$saveResult->isSuccess())
		{
			return (new Result())->addErrors($saveResult->getErrors());
		}

		$item->id = $saveResult->getId();
		$item->initOriginal();

		return (new CreateTemplateResult($item));
	}

	public function getByUid(string $uid): ?Item\Document\Template
	{
		$model = TemplateTable::query()
			->setSelect(['*'])
			->where('UID', $uid)
			->setLimit(1)
			->fetchObject()
		;

		if ($model === null)
		{
			return null;
		}

		return $this->extractItemFromModel($model);
	}

	public function getCompletedAndVisibleCompanyTemplateByUid(string $uid): ?Item\Document\Template
	{
		$model = TemplateTable::query()
			->setSelect(['*'])
			->where('UID', $uid)
			->where('STATUS', Status::COMPLETED->toInt())
			->where('VISIBILITY', Visibility::VISIBLE->toInt())
			->where('DOCUMENT.INITIATED_BY_TYPE', InitiatedByType::COMPANY->toInt())
			->setLimit(1)
			->fetchObject()
		;

		if ($model === null)
		{
			return null;
		}

		return $this->extractItemFromModel($model);
	}

	public function update(Item\Document\Template $item): Result
	{
		$item->dateModify = new Type\DateTime();
		$model = TemplateTable::getByPrimary($item->id)->fetchObject();

		$binder = new BaseItemToModelBinder($item, $model);
		$binder->setChangedItemPropertiesToModel();

		$saveResult = $model->save();

		if (!$saveResult->isSuccess())
		{
			return (new Result())->addErrors($saveResult->getErrors());
		}

		$item->initOriginal();

		return (new Result());
	}

	public function list(?int $limit = null): Item\Document\TemplateCollection
	{
		$query = TemplateTable::query()
			->setSelect(['*'])
		;

		if ($limit !== null)
		{
			$query->setLimit($limit);
		}

		$models = $query->fetchCollection();

		return $this->extractItemCollectionFromModelCollection($models);
	}

	/**
	 * @param Status[] $statuses
	 * @param Visibility[] $visibilities
	 */
	public function listWithStatusesAndVisibility(
		array $statuses,
		array $visibilities,
	): Item\Document\TemplateCollection
	{
		$query = TemplateTable::query()
			->setSelect(['*'])
			->whereIn('STATUS', array_map(static fn($status) => $status->toInt(), $statuses))
			->whereIn('VISIBILITY', array_map(static fn($visibility) => $visibility->toInt(), $visibilities))
			->where('DOCUMENT.INITIATED_BY_TYPE', InitiatedByType::EMPLOYEE->toInt());

		$models = $query->fetchCollection();

		return $this->extractItemCollectionFromModelCollection($models);
	}

	public function getCompletedAndVisibleCompanyTemplateList(): Item\Document\TemplateCollection
	{
		$query = TemplateTable::query()
			->setSelect(['*'])
			->where('STATUS', Status::COMPLETED->toInt())
			->where('VISIBILITY', Visibility::VISIBLE->toInt())
			->where('DOCUMENT.INITIATED_BY_TYPE', InitiatedByType::COMPANY->toInt())
			->setLimit(1000)
			->addOrder('ID', 'DESC')
		;

		$models = $query->fetchCollection();

		return $this->extractItemCollectionFromModelCollection($models);
	}

	/**
	 * A page of the company templates a document can be sent from, newest first. The access filter narrows
	 * the page and is joined to the conditions of a sendable template, so it can never widen them.
	 */
	public function listSendableCompanyTemplates(
		ConditionTree $accessFilter,
		int $limit,
		int $offset,
	): Item\Document\TemplateCollection
	{
		if ($limit < 1)
		{
			return new Item\Document\TemplateCollection();
		}

		$models = $this->applySendableCompanyTemplateConditions(TemplateTable::query())
			->setSelect(['*'])
			->where($accessFilter)
			->addOrder('ID', 'DESC')
			->setLimit($limit)
			->setOffset(max(0, $offset))
			->fetchCollection()
		;

		return $this->extractItemCollectionFromModelCollection($models);
	}

	/**
	 * Template relations of the given folders keyed by folder and template id, newest template first; the value
	 * is null unless the template is a sendable company template the filter lets through. A folder holds what
	 * its relations name: a copy into another folder keeps FOLDER_ID of its source. The limit caps the answer.
	 *
	 * @param list<int> $folderIds
	 *
	 * @return array<int, array<int, Item\Document\Template|null>>
	 */
	public function listSendableCompanyTemplatesByFolderIds(
		array $folderIds,
		ConditionTree $accessFilter,
		int $limit,
	): array
	{
		if ($folderIds === [] || $limit < 1)
		{
			return [];
		}

		// A join with documents would repeat a template per document, and the repeats would eat the limit.
		$sendableTemplateIds = $this->applySendableCompanyTemplateConditions(TemplateTable::query())
			->setSelect(['ID'])
			->where($accessFilter)
		;

		$result = TemplateFolderRelationTable::query()
			->registerRuntimeField(
				new Reference(
					'SENDABLE_TEMPLATE',
					TemplateTable::class,
					Join::on('this.ENTITY_ID', 'ref.ID')->whereIn('ref.ID', $sendableTemplateIds),
					['join_type' => Join::TYPE_LEFT],
				),
			)
			->setSelect(['ID', 'ENTITY_ID', 'PARENT_ID', 'SENDABLE_TEMPLATE'])
			->where('ENTITY_TYPE', Type\Template\EntityType::TEMPLATE->value)
			->whereIn('PARENT_ID', $folderIds)
			->addOrder('ENTITY_ID', 'DESC')
			->setLimit($limit)
			->exec()
		;

		$templatesByFolderId = [];
		while ($relation = $result->fetchObject())
		{
			$model = $relation->get('SENDABLE_TEMPLATE');
			$template = $model === null ? null : $this->extractItemFromModel($model);
			$templatesByFolderId[$relation->getParentId()][$relation->getEntityId()] = $template;
		}

		return $templatesByFolderId;
	}

	/**
	 * @template TQuery of Query
	 *
	 * @param TQuery $query
	 *
	 * @return TQuery
	 */
	private function applySendableCompanyTemplateConditions(Query $query): Query
	{
		return $query
			->where('STATUS', Status::COMPLETED->toInt())
			->where('VISIBILITY', Visibility::VISIBLE->toInt())
			->where('HIDDEN', false)
			->where('DOCUMENT.INITIATED_BY_TYPE', InitiatedByType::COMPANY->toInt())
		;
	}

	public function getHiddenTemplatesByTitle(
		string $templateTitle,
	): Item\Document\TemplateCollection
	{
		$filter = (new ConditionTree())
			->logic('and')
			->where('TITLE', $templateTitle)
			->where('HIDDEN', true)
		;

		return $this->getB2eEmployeeTemplateList($filter);
	}

	public function getB2eEmployeeTemplateList(
		ConditionTree $filter,
		int $limit = 10,
		int $offset = 0,
	): Item\Document\TemplateCollection
	{
		$limit = max(0, $limit);
		$offset = max(0, $offset);

		$query = $this->prepareB2eEmployeeTemplateListQuery($filter, $limit, $offset);
		$models = $query->fetchCollection();

		return $this->extractItemCollectionFromModelCollection($models);
	}

	public function getB2eEmployeeTemplateListCount(ConditionTree $filter): int
	{
		$query = $this->prepareB2eEmployeeTemplateListQuery($filter);

		return $query->queryCountTotal();
	}

	private function prepareB2eEmployeeTemplateListQuery(ConditionTree $filter, int $limit = 10, int $offset = 0): Query
	{
		return TemplateTable::query()
			->setSelect(['*'])
			->setLimit($limit)
			->setOffset($offset)
			->where($filter)
			->addOrder('ID', 'DESC')
		;
	}

	private function extractModelFromItem(Item\Document\Template $item): TemplateModel
	{
		return $this->getFilledModelFromItem($item, TemplateTable::createObject(false));
	}

	private function getFilledModelFromItem(Item\Document\Template $item, TemplateModel $model): TemplateModel
	{
		return $model
			->setCreatedById($item->createdById)
			->setStatus($item->status->toInt())
			->setDateCreate($item->dateCreate)
			->setUid($item->uid)
			->setDateModify($item->dateModify)
			->setModifiedById($item->modifiedById)
			->setTitle($item->title)
			->setVisibility($item->visibility->toInt())
			->setFolderId($item->folderId)
			->setHidden($item->hidden)
		;
	}

	private function extractItemFromModel(TemplateModel $model): Item\Document\Template
	{
		return new Item\Document\Template(
			title: $model->getTitle(),
			createdById: $model->getCreatedById(),
			status: Type\Template\Status::tryFromInt($model->getStatus()) ?? Type\Template\Status::NEW,
			dateCreate: Type\DateTime::createFromMainDateTime($model->getDateCreate()),
			id: $model->getId(),
			uid: $model->getUid(),
			dateModify: Type\DateTime::createFromMainDateTimeOrNull($model->getDateModify()),
			modifiedById: $model->getModifiedById(),
			visibility: Type\Template\Visibility::tryFromInt($model->getVisibility()) ?? Type\Template\Visibility::VISIBLE,
			folderId: $model->getFolderId(),
			hidden: $model->getHidden(),
		);
	}

	private function generateUniqueUid(): string
	{
		do
		{
			$uid = $this->generateUid();
		}
		while ($this->existByUid($uid));

		return $uid;
	}

	private function generateUid(): string
	{
		return Random::getStringByAlphabet(32, Random::ALPHABET_ALPHALOWER | Random::ALPHABET_NUM);
	}

	private function existByUid(string $uid): bool
	{
		$row = TemplateTable::query()
			->setSelect(['ID'])
			->where('UID', $uid)
			->setLimit(1)
			->fetch()
		;

		return !empty($row);
	}

	private function extractItemCollectionFromModelCollection(TemplateCollectionModel $models): Item\Document\TemplateCollection
	{
		$items = array_map($this->extractItemFromModel(...), $models->getAll());

		return new Item\Document\TemplateCollection(...$items);
	}

	public function updateTitle(int $templateId, string $title): Result
	{
		return TemplateTable::update($templateId, ['TITLE' => $title]);
	}

	public function updateVisibility(int $templateId, Type\Template\Visibility $visibility): Result
	{
		return TemplateTable::update($templateId, ['VISIBILITY' => $visibility->toInt()]);
	}

	/**
	 * @param list<int> $templateIds
	 */
	public function updateStatusesAndVisibilitiesIfUserRelationExists(
		array $templateIds,
		Type\Template\Status $status,
		Type\Template\Visibility $visibility,
		int $userId,
	): Result
	{
		if (empty($templateIds))
		{
			return new Result();
		}

		// A structure role assignee keeps a role id in REPRESENTATIVE_ID, so the representative branch
		// also requires a company assignee member, the same way relations are discovered.
		$sql = (new SqlExpression(
			'UPDATE ?# SET ?# = ?i, ?# = ?i WHERE ?# IN (?@) AND EXISTS ('
				. 'SELECT 1 FROM ?# D WHERE D.?# = ?#.?# AND D.?# = ?s AND ('
				. '(D.?# = ?i AND EXISTS ('
				. 'SELECT 1 FROM ?# C WHERE C.?# = D.?# AND C.?# = ?s AND C.?# = ?i'
				. ')) OR EXISTS ('
				. 'SELECT 1 FROM ?# M WHERE M.?# = D.?# AND M.?# = ?s AND M.?# = ?i AND M.?# IN (?@)'
				. ')))',
			TemplateTable::getTableName(),
			'STATUS',
			$status->toInt(),
			'VISIBILITY',
			$visibility->toInt(),
			'ID',
			array_values(array_unique($templateIds)),
			Internal\DocumentTable::getTableName(),
			'TEMPLATE_ID',
			TemplateTable::getTableName(),
			'ID',
			'ENTITY_TYPE',
			Type\Document\EntityType::SMART_B2E,
			'REPRESENTATIVE_ID',
			$userId,
			Internal\MemberTable::getTableName(),
			'DOCUMENT_ID',
			'ID',
			'ENTITY_TYPE',
			EntityType::COMPANY,
			'ROLE',
			Role::convertRoleToInt(Role::ASSIGNEE),
			Internal\MemberTable::getTableName(),
			'DOCUMENT_ID',
			'ID',
			'ENTITY_TYPE',
			EntityType::USER,
			'ENTITY_ID',
			$userId,
			'ROLE',
			[
				Role::convertRoleToInt(Role::REVIEWER),
				Role::convertRoleToInt(Role::EDITOR),
			],
		))->compile();
		Application::getConnection()->queryExecute($sql);

		return new Result();
	}

	/**
	 * @param int[] $templateIds
	 * @param Type\Template\Visibility $visibility
	 * @return Result
	 */
	public function updateVisibilities(array $templateIds, Type\Template\Visibility $visibility): Result
	{
		if (empty($templateIds))
		{
			return (new Result())->addError(new Error('Template ids cannot be empty'));
		}

		try
		{
			TemplateTable::updateByFilter(
				['@ID' => $templateIds, '!=STATUS' => Status::NEW->toInt()],
				['VISIBILITY' => $visibility->toInt()],
			);
		}
		catch (ArgumentException $e)
		{
			return (new Result())->addError(new Error($e->getMessage()));
		}

		return new Result();
	}

	public function getById(int $id): ?Item\Document\Template
	{
		$model = TemplateTable::getByPrimary($id)->fetchObject();

		if ($model === null)
		{
			return null;
		}

		return $this->extractItemFromModel($model);
	}

	/**
	 * @param list<int> $ids
	 * @return Item\Document\TemplateCollection
	 */
	public function getByIds(array $ids): Item\Document\TemplateCollection
	{
		if (empty($ids))
		{
			return new Item\Document\TemplateCollection();
		}

		$models = TemplateTable::query()
			->setSelect(['*'])
			->whereIn('ID', $ids)
			->fetchCollection()
		;

		return $this->extractItemCollectionFromModelCollection($models);
	}

	public function deleteById(int $id): Result
	{
		return TemplateTable::delete($id);
	}

	/**
	 * @param iterable<int> $ids
	 * @return Result
	 */
	public function deleteByIds(iterable $ids): Result
	{
		$ids = IterationHelper::getArrayByIterable($ids);
		if (empty($ids))
		{
			return new Result();
		}

		try
		{
			TemplateTable::deleteByFilter([
				'@ID' => $ids,
			]);
		}
		catch (ArgumentException $e)
		{
			return (new Result())->addError(new Error($e->getMessage()));
		}

		return new Result();
	}

	/**
	 * @param array<int> $templateIds
	 */
	public function isAllInitiatedByTypeByIds(array $templateIds, InitiatedByType $initiatedByType): bool
	{
		$query = TemplateTable::query()
			->setSelect(['ID'])
			->whereIn('ID', $templateIds)
			->where('DOCUMENT.INITIATED_BY_TYPE', $initiatedByType->toInt())
			->setLimit(count($templateIds))
		;

		return (int)$query->queryCountTotal() === count($templateIds);
	}

	public function listByUids(array $uids): Item\Document\TemplateCollection
	{
		if (empty($uids))
		{
			return new Item\Document\TemplateCollection();
		}

		$models = TemplateTable::query()
			->setSelect(['*'])
			->whereIn('UID', $uids)
			->fetchCollection()
		;

		return $this->extractItemCollectionFromModelCollection($models);
	}
}

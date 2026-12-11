<?php

namespace Bitrix\Crm\Kanban\RelatedFields;

use Bitrix\Crm\Field;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Factory;
use Bitrix\Crm\Service\ParentFieldManager;
use Bitrix\Crm\UserField\Visibility\VisibilityManager;
use Bitrix\Crm\V2\Internal\Entity\SystemField\NameDictionary;
use Bitrix\Crm\V2\Internal\Service\SystemField\LegacyHistoryGuard;
use Bitrix\Crm\V2\Internal\Service\SystemField\LegacySurfaceGuard;
use Bitrix\Crm\V2\Public\EntityType;

/**
 * Fields of the parent elements in the popup "Configure view card" of the kanban: a section per custom parent
 * relation of the type, with the system fields and the visible user fields of the parent type.
 *
 * The settings of the system fields reach them the way they reach the columns of the parent fields of a list
 * ({@see \Bitrix\Crm\Component\EntityList\ParentField\ParentFieldsPreparer}): a parent whose binding
 * `PARENT_ID_<parentEntityTypeId>` of the card is closed to the user in the pipelines of the board is not offered,
 * and a system field of the parent closed to the user in any pipeline of the parent is not offered either.
 */
final class ParentPopupFields
{
	private const SECTION_NAME_TEMPLATE = 'related_#ENTITY_TYPE_ID#_fields';

	/** @var array<int, array<int, Factory>> child entity type ID => parent entity type ID => factory */
	private array $parentFactories = [];

	private ?LegacySurfaceGuard $surfaceGuard = null;

	/**
	 * @param int[]|null $childCategoryIds the pipelines of the board; null - every pipeline
	 * @return array<string, array{ID: string, TYPE: string, NAME: string, LABEL: string}> Field code => popup field.
	 */
	public function getFields(int $childEntityTypeId, ?array $childCategoryIds = null): array
	{
		$result = [];
		$userId = Container::getInstance()->getContext()->getUserId();
		$factories = $this->getOfferedParentFactories($childEntityTypeId, $childCategoryIds);
		foreach ($factories as $parentEntityTypeId => $factory)
		{
			foreach ($this->getAllowedFields($factory, $userId) as $field)
			{
				$code = ParentFieldCode::build($parentEntityTypeId, $field->getName());
				$result[$code] = [
					'ID' => 'field_' . $code,
					'TYPE' => mb_strtoupper($field->getType()),
					'NAME' => $code,
					'LABEL' => $field->getTitle(),
				];
			}
		}

		return $result;
	}

	/**
	 * @param int[]|null $childCategoryIds the pipelines of the board; null - every pipeline
	 * @return list<array{name: string, title: string, type: string, elementsRule: string, viewTypes: string[]}>
	 */
	public function getSections(int $childEntityTypeId, ?array $childCategoryIds = null): array
	{
		$result = [];
		$factories = $this->getOfferedParentFactories($childEntityTypeId, $childCategoryIds);
		foreach ($factories as $parentEntityTypeId => $factory)
		{
			$result[] = [
				'name' => str_replace('#ENTITY_TYPE_ID#', (string)$parentEntityTypeId, self::SECTION_NAME_TEMPLATE),
				'title' => $factory->getEntityDescription(),
				'type' => 'section',
				'elementsRule' => '/^' . preg_quote(ParentFieldCode::build($parentEntityTypeId, ''), '/') . '/',
				'viewTypes' => ['view'],
			];
		}

		return $result;
	}

	/**
	 * Parent types of custom binding relations that are available by the tariff and readable by the user.
	 *
	 * @return array<int, Factory>
	 */
	private function getParentFactories(int $childEntityTypeId): array
	{
		if (isset($this->parentFactories[$childEntityTypeId]))
		{
			return $this->parentFactories[$childEntityTypeId];
		}

		$container = Container::getInstance();
		$toolsManager = $container->getIntranetToolsManager();
		$typePermissions = $container->getUserPermissions()->entityType();

		$result = [];
		foreach ($container->getRelationManager()->getParentRelations($childEntityTypeId) as $relation)
		{
			if ($relation->isPredefined() || !$relation->getSettings()->isBinding())
			{
				continue;
			}

			$parentEntityTypeId = $relation->getParentEntityTypeId();
			if (
				isset($result[$parentEntityTypeId])
				|| !$toolsManager->checkEntityTypeAvailability($parentEntityTypeId)
				|| !$typePermissions->canReadItems($parentEntityTypeId)
			)
			{
				continue;
			}

			$factory = $container->getFactory($parentEntityTypeId);
			if ($factory !== null)
			{
				$result[$parentEntityTypeId] = $factory;
			}
		}

		$this->parentFactories[$childEntityTypeId] = $result;

		return $result;
	}

	/**
	 * @param int[]|null $childCategoryIds
	 * @return array<int, Factory> the parent types without the ones whose binding of the card is closed to the user
	 */
	private function getOfferedParentFactories(int $childEntityTypeId, ?array $childCategoryIds): array
	{
		return array_diff_key(
			$this->getParentFactories($childEntityTypeId),
			$this->getParentEntityTypeIdsOfClosedBindings($childEntityTypeId, $childCategoryIds),
		);
	}

	/**
	 * The parent types whose binding `PARENT_ID_<parentEntityTypeId>` of the card is closed to the current user in
	 * the pipelines of the board. No read of the settings for a user nothing may be closed to.
	 *
	 * @internal
	 * @param int[]|null $childCategoryIds the pipelines of the board; null - every pipeline
	 * @return array<int, true>
	 */
	public function getParentEntityTypeIdsOfClosedBindings(int $childEntityTypeId, ?array $childCategoryIds): array
	{
		$readerId = $this->getReaderIdWhoMayBeClosedFrom();
		if ($readerId === null || !EntityType::isValid($childEntityTypeId))
		{
			return [];
		}

		$closed = [];
		$names = $this->getSurfaceGuard()->unavailableNames(
			EntityType::fromId($childEntityTypeId),
			$childCategoryIds,
			$readerId,
			NameDictionary::Canonical,
		);
		foreach ($names as $name)
		{
			if (ParentFieldManager::isParentFieldName($name))
			{
				$closed[ParentFieldManager::getEntityTypeIdFromFieldName($name)] = true;
			}
		}

		return $closed;
	}

	/**
	 * @return array<string, true> the system fields of the parent type closed to the user in any of its pipelines
	 */
	private function getClosedSystemFieldNames(int $parentEntityTypeId, int $userId): array
	{
		$readerId = $this->getReaderIdWhoMayBeClosedFrom($userId);
		if ($readerId === null || !EntityType::isValid($parentEntityTypeId))
		{
			return [];
		}

		return array_fill_keys(
			$this->getSurfaceGuard()->unavailableNames(
				EntityType::fromId($parentEntityTypeId),
				null,
				$readerId,
				NameDictionary::Canonical,
			),
			true,
		);
	}

	/**
	 * @return int|null the user (of the hit when none is given), or null for one nothing may be hidden from - no read
	 *     of the settings
	 */
	private function getReaderIdWhoMayBeClosedFrom(?int $userId = null): ?int
	{
		$readerId = $userId ?? (int)Container::getInstance()->getContext()->getUserId();

		return $readerId > 0 && (new LegacyHistoryGuard())->mayCloseAnythingTo($readerId) ? $readerId : null;
	}

	private function getSurfaceGuard(): LegacySurfaceGuard
	{
		return $this->surfaceGuard ??= new LegacySurfaceGuard();
	}

	/**
	 * Fields of the parent type that may be offered and shown on the card. Every field once: hidden fields,
	 * the bindings to the parents of the parent, fields with a title already offered, the system fields closed to
	 * the current user in any pipeline of the parent and the user fields hidden from the user by the visibility
	 * settings are skipped.
	 *
	 * @return array<string, Field> Field name => field.
	 */
	public function getAllowedFields(Factory $factory, int $userId): array
	{
		$fields = [];
		$userFields = [];
		$titles = [];
		$closed = $this->getClosedSystemFieldNames($factory->getEntityTypeId(), $userId);
		foreach ($factory->getFieldsCollection() as $field)
		{
			$fieldName = $field->getName();
			$title = trim((string)$field->getTitle());
			if (
				$title === ''
				|| isset($titles[$title])
				|| $field->isHidden()
				|| !$field->isDisplayed()
				|| ParentFieldManager::isParentFieldName($fieldName)
				|| (!$field->isUserField() && isset($closed[$fieldName]))
			)
			{
				continue;
			}

			$titles[$title] = true;
			$fields[$fieldName] = $field;
			if ($field->isUserField())
			{
				$userFields[$fieldName] = $field->getUserField();
			}
		}

		if (!empty($userFields))
		{
			$visibleUserFields = VisibilityManager::getVisibleUserFields($userFields, $userId);
			foreach (array_keys($userFields) as $fieldName)
			{
				if (!isset($visibleUserFields[$fieldName]))
				{
					unset($fields[$fieldName]);
				}
			}
		}

		return $fields;
	}
}

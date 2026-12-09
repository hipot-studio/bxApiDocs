<?php

namespace Bitrix\Lists\Integration\UI\EntitySelector;

use Bitrix\Iblock\PropertyTable;
use Bitrix\Iblock\SectionTable;
use Bitrix\Lists\Security\IblockRight;
use Bitrix\Lists\Security\Right;
use Bitrix\Lists\Security\RightParam;
use Bitrix\Lists\Service\Param;
use Bitrix\Main\Loader;
use Bitrix\UI\EntitySelector\BaseProvider;
use Bitrix\UI\EntitySelector\Dialog;
use Bitrix\UI\EntitySelector\Item;
use Bitrix\UI\EntitySelector\SearchQuery;

/**
 * Elements of the list linked by an "E:EList" field of another list.
 * The linked list is resolved on the server from the list and the field, never taken from the options.
 *
 * The ui module keeps one provider instance per entity id in a hit, created with the options of the first entity.
 * So the availability of the instance depends only on the access to the list from the instance options, the dialog
 * methods check the field from the options of their own entity, and the item methods, which get no dialog, accept
 * the elements of any list linked by an "E:EList" field of the list from the instance options.
 */
final class ElistElementProvider extends BaseProvider
{
	public const ENTITY_ID = 'lists-elist-element';

	private const LIMIT = 50;
	private const FIELD_ID_PATTERN = '/^PROPERTY_(\d+)$/D';

	/** @var array<string, bool> */
	private array $listAccess = [];
	/** @var array<string, int> */
	private array $linkIblockIds = [];
	/** @var array<string, int[]> */
	private array $listLinkIblockIds = [];

	public function __construct(array $options = [])
	{
		parent::__construct();

		$this->options = self::normalizeOptions($options);
	}

	/**
	 * Does not depend on the field: the instance also serves the other "E:EList" fields of the list in the hit.
	 */
	public function isAvailable(): bool
	{
		return $this->canReadList($this->getOptions());
	}

	public function fillDialog(Dialog $dialog): void
	{
		$linkIblockId = $this->getLinkIblockId($this->getDialogOptions($dialog));
		if ($linkIblockId <= 0)
		{
			return;
		}

		// Dialog::load() resolves the remaining preselected items of other entities after this call.
		$this->loadPreselectedItems($dialog, $linkIblockId);

		foreach ($this->getElements($linkIblockId, [], self::LIMIT) as $element)
		{
			$dialog->addRecentItem($this->makeItem($element));
		}
	}

	public function doSearch(SearchQuery $searchQuery, Dialog $dialog): void
	{
		$linkIblockId = $this->getLinkIblockId($this->getDialogOptions($dialog));
		if ($linkIblockId <= 0)
		{
			return;
		}

		$query = trim($searchQuery->getQuery());
		if ($query === '')
		{
			return;
		}

		$filter = ['%NAME' => $query];
		if (preg_match('/^\d+$/', $query))
		{
			$filter = [
				[
					'LOGIC' => 'OR',
					'%NAME' => $query,
					'=ID' => (int)$query,
				],
			];
		}

		$elements = $this->getElements($linkIblockId, $filter, self::LIMIT);
		if (count($elements) >= self::LIMIT)
		{
			$searchQuery->setCacheable(false);
		}

		foreach ($elements as $element)
		{
			$dialog->addItem($this->makeItem($element));
		}
	}

	/**
	 * Labels of selected values come without a dialog, so the ids are accepted from any list linked
	 * by an "E:EList" field of the list from the instance options.
	 */
	public function getItems(array $ids): array
	{
		if (!$this->isAvailable())
		{
			return [];
		}

		$ids = $this->normalizeIds($ids);
		if (empty($ids))
		{
			return [];
		}

		$linkIblockIds = $this->getListLinkIblockIds((int)$this->getOption('iblockId'));
		if (empty($linkIblockIds))
		{
			return [];
		}

		$items = [];
		foreach ($this->getElements($linkIblockIds, ['=ID' => $ids], count($ids)) as $element)
		{
			$items[] = $this->makeItem($element);
		}

		return $items;
	}

	public function getPreselectedItems(array $ids): array
	{
		return $this->getItems($ids);
	}

	private static function normalizeOptions(array $options): array
	{
		return [
			'iblockId' => max(0, (int)($options['iblockId'] ?? 0)),
			'fieldId' => is_string($options['fieldId'] ?? null) ? $options['fieldId'] : '',
			'socnetGroupId' => max(0, (int)($options['socnetGroupId'] ?? 0)),
			'sectionId' => max(0, (int)($options['sectionId'] ?? 0)),
		];
	}

	/**
	 * Options of the entity of this call: the cached instance may have been created for another field.
	 */
	private function getDialogOptions(Dialog $dialog): array
	{
		$entity = $dialog->getEntity(self::ENTITY_ID);

		return $entity ? self::normalizeOptions($entity->getOptions()) : $this->getOptions();
	}

	/**
	 * Returns the id of the linked list when the current user may read the list of the field, otherwise 0.
	 */
	private function getLinkIblockId(array $options): int
	{
		$key = $this->getCurrentUserId() . '|' . serialize($options);
		$this->linkIblockIds[$key] ??= $this->resolveLinkIblockId($options);

		return $this->linkIblockIds[$key];
	}

	/**
	 * Whether the current user may read the elements of the existing list from the options.
	 */
	private function canReadList(array $options): bool
	{
		$key = implode('|', [
			$this->getCurrentUserId(),
			$options['iblockId'],
			$options['socnetGroupId'],
			$options['sectionId'],
		]);
		$this->listAccess[$key] ??= $this->resolveListAccess($options);

		return $this->listAccess[$key];
	}

	private function resolveListAccess(array $options): bool
	{
		$user = $GLOBALS['USER'] ?? null;
		if (!($user instanceof \CUser) || !$user->isAuthorized())
		{
			return false;
		}

		$iblockId = (int)$options['iblockId'];
		if ($iblockId <= 0 || !Loader::includeModule('iblock'))
		{
			return false;
		}

		return $this->canReadElements($user, $iblockId, $options);
	}

	private function getCurrentUserId(): int
	{
		$user = $GLOBALS['USER'] ?? null;

		return ($user instanceof \CUser && $user->isAuthorized()) ? (int)$user->getId() : 0;
	}

	private function resolveLinkIblockId(array $options): int
	{
		if (
			!preg_match(self::FIELD_ID_PATTERN, (string)$options['fieldId'], $matches)
			|| !$this->canReadList($options)
		)
		{
			return 0;
		}

		$iblockId = (int)$options['iblockId'];

		$property = PropertyTable::getRow([
			'select' => ['ID', 'IBLOCK_ID', 'PROPERTY_TYPE', 'USER_TYPE', 'LINK_IBLOCK_ID'],
			'filter' => ['=ID' => (int)$matches[1]],
		]);
		if (
			!$property
			|| (int)$property['IBLOCK_ID'] !== $iblockId
			|| $property['PROPERTY_TYPE'] !== PropertyTable::TYPE_ELEMENT
			|| $property['USER_TYPE'] !== PropertyTable::USER_TYPE_ELEMENT_LIST
		)
		{
			return 0;
		}

		$linkIblockId = (int)$property['LINK_IBLOCK_ID'];
		if ($linkIblockId <= 0 || !is_array(\CIBlock::GetArrayByID($linkIblockId)))
		{
			return 0;
		}

		return $linkIblockId;
	}

	/**
	 * Existing lists linked by the "E:EList" fields of the list.
	 *
	 * @return int[]
	 */
	private function getListLinkIblockIds(int $iblockId): array
	{
		if ($iblockId <= 0)
		{
			return [];
		}

		if (!isset($this->listLinkIblockIds[$iblockId]))
		{
			$linkIblockIds = [];
			$iterator = PropertyTable::getList([
				'select' => ['LINK_IBLOCK_ID'],
				'filter' => [
					'=IBLOCK_ID' => $iblockId,
					'=PROPERTY_TYPE' => PropertyTable::TYPE_ELEMENT,
					'=USER_TYPE' => PropertyTable::USER_TYPE_ELEMENT_LIST,
					'>LINK_IBLOCK_ID' => 0,
				],
			]);
			while ($property = $iterator->fetch())
			{
				$linkIblockId = (int)$property['LINK_IBLOCK_ID'];
				if (is_array(\CIBlock::GetArrayByID($linkIblockId)))
				{
					$linkIblockIds[$linkIblockId] = $linkIblockId;
				}
			}
			$this->listLinkIblockIds[$iblockId] = array_values($linkIblockIds);
		}

		return $this->listLinkIblockIds[$iblockId];
	}

	private function canReadElements(\CUser $user, int $iblockId, array $options): bool
	{
		$iblock = \CIBlock::GetArrayByID($iblockId);
		if (!is_array($iblock))
		{
			return false;
		}

		$rightParam = new RightParam(new Param([
			'IBLOCK_TYPE_ID' => (string)$iblock['IBLOCK_TYPE_ID'],
			'IBLOCK_ID' => $iblockId,
			'SOCNET_GROUP_ID' => (int)$options['socnetGroupId'],
		]));
		$rightParam->setUser($user);
		$rightParam->setSectionId($this->getSectionIdOfList($iblockId, (int)$options['sectionId']));

		$right = new Right($rightParam, new IblockRight($rightParam));

		return $right->checkPermission(IblockRight::READ_ELEMENTS);
	}

	private function getSectionIdOfList(int $iblockId, int $sectionId): int
	{
		if ($sectionId <= 0)
		{
			return 0;
		}

		$section = SectionTable::getRow([
			'select' => ['ID'],
			'filter' => [
				'=ID' => $sectionId,
				'=IBLOCK_ID' => $iblockId,
			],
		]);

		return $section ? $sectionId : 0;
	}

	/**
	 * @return int[]
	 */
	private function normalizeIds(array $ids): array
	{
		$result = [];
		foreach ($ids as $id)
		{
			if (is_int($id) || (is_string($id) && preg_match('/^\d+$/', $id)))
			{
				$id = (int)$id;
				if ($id > 0)
				{
					$result[$id] = $id;
				}
			}
		}

		return array_values($result);
	}

	private function loadPreselectedItems(Dialog $dialog, int $linkIblockId): void
	{
		$ids = [];
		foreach ($dialog->getPreselectedCollection()->getEntityItems(self::ENTITY_ID) as $preselectedItem)
		{
			if (!$preselectedItem->isLoaded())
			{
				$ids[] = $preselectedItem->getId();
			}
		}

		$ids = $this->normalizeIds($ids);
		if (empty($ids))
		{
			return;
		}

		foreach ($this->getElements($linkIblockId, ['=ID' => $ids], count($ids)) as $element)
		{
			$dialog->addItem($this->makeItem($element));
		}
	}

	/**
	 * @param int|int[] $linkIblockIds checked ids of linked lists
	 */
	private function getElements(int|array $linkIblockIds, array $filter, int $limit): array
	{
		$linkIblockIds = array_filter((array)$linkIblockIds, static fn(int $id): bool => $id > 0);
		if (empty($linkIblockIds) || $limit <= 0)
		{
			return [];
		}

		$filter['IBLOCK_ID'] = count($linkIblockIds) === 1 ? reset($linkIblockIds) : array_values($linkIblockIds);
		$filter['CHECK_PERMISSIONS'] = 'N';

		$elements = [];
		$iterator = \CIBlockElement::GetList(
			[
				'SORT' => 'ASC',
				'ID' => 'ASC',
			],
			$filter,
			false,
			['nTopCount' => $limit],
			['ID', 'NAME'],
		);
		while ($element = $iterator->Fetch())
		{
			$elements[] = $element;
		}

		return $elements;
	}

	private function makeItem(array $element): Item
	{
		$id = (int)$element['ID'];

		return new Item([
			'id' => $id,
			'entityId' => self::ENTITY_ID,
			'title' => (string)$element['NAME'],
			'subtitle' => 'ID ' . $id,
			'tabs' => self::ENTITY_ID,
		]);
	}
}

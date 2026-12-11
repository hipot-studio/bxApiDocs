<?php

namespace Bitrix\Crm\Integrity;

use Bitrix\Crm\CommunicationType;
use Bitrix\Crm\Multifield\OwnerEntityIdConverter;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Internal\Service\SystemField\DuplicateSearchConcealment;
use Bitrix\Crm\V2\Internal\Service\SystemField\LegacyHistoryGuard;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Context;
use CCrmOwnerType;

/**
 * The search of duplicates the card of a smart process runs while it is being filled, for the one who fills it. The
 * settings of the system fields reach it as they reach the cards of a contact, a company and a lead
 * ({@see DuplicateSearchConcealment}): a record found by a value closed to the user leaves the answer, and what the
 * answer tells of a record - its phones and e-mails, its post, its picture - carries nothing closed to him.
 */
final class DynamicDuplicateSearch
{
	private const COMMUNICATION_TYPES = [CommunicationType::PHONE_NAME, CommunicationType::EMAIL_NAME];
	private const ENTITIES_PER_TYPE_LIMIT = 50;
	private const MULTIFIELD_VALUES_LIMIT = 10;

	public function __construct(
		private readonly int $entityTypeId,
		private readonly int $userId,
	)
	{
	}

	public function find(array $groups, array $ignoredItems): array
	{
		$error = $this->checkAvailability();
		if ($error !== null)
		{
			return ['ERROR' => $error];
		}

		$ignoredKeys = $this->prepareIgnoredKeys($ignoredItems);
		// a user nothing may be hidden from costs no read of the settings
		$concealment = $this->userId > 0 && (new LegacyHistoryGuard())->mayCloseAnythingTo($this->userId)
			? new DuplicateSearchConcealment()
			: null
		;

		$groupResults = [];
		foreach ($groups as $group)
		{
			if (is_array($group))
			{
				$groupResults[] = $this->findGroup($group, $ignoredKeys, $concealment);
			}
		}

		// the legacy duplicate control reads only strings as identifiers, as CUtil::PhpToJSObject gives them
		return ['GROUP_RESULTS' => $this->stringifyScalars($groupResults)];
	}

	private function checkAvailability(): ?string
	{
		if (!CCrmOwnerType::isPossibleDynamicTypeId($this->entityTypeId))
		{
			return 'The entity type is not supported in current context.';
		}

		$factory = Container::getInstance()->getFactory($this->entityTypeId);
		if (
			!$factory
			|| !$factory->isMultiFieldsEnabled()
			|| !DuplicateControl::isControlEnabledFor($this->entityTypeId)
		)
		{
			return 'Duplicate control is disabled.';
		}

		$entityTypePermissions = Container::getInstance()->getUserPermissions($this->userId)->entityType();
		if (
			!$entityTypePermissions->canAddItems($this->entityTypeId)
			&& !$entityTypePermissions->canUpdateItems($this->entityTypeId)
		)
		{
			return 'Access denied.';
		}

		return null;
	}

	private function prepareIgnoredKeys(array $ignoredItems): array
	{
		$keys = [];
		foreach ($ignoredItems as $ignoredItem)
		{
			if (is_array($ignoredItem))
			{
				$key = $this->makeKey(
					(int)($ignoredItem['ENTITY_TYPE_ID'] ?? 0),
					(int)($ignoredItem['ENTITY_ID'] ?? 0),
				);
				$keys[$key] = true;
			}
		}

		return $keys;
	}

	private function findGroup(array $group, array $ignoredKeys, ?DuplicateSearchConcealment $concealment): array
	{
		$found = [];
		foreach ($this->prepareCriteria($group) as $criterion)
		{
			$duplicate = $criterion->find();
			if ($duplicate)
			{
				$found[] = [$criterion, $duplicate];
			}
		}
		$closedTypeIds = $concealment?->conceal(array_column($found, 1), $this->userId) ?? [];

		$duplicates = [];
		$entityInfoByType = [];
		foreach ($found as [$criterion, $duplicate])
		{
			$entities = [];
			foreach ($duplicate->getEntities() as $entity)
			{
				$entityTypeId = $entity->getEntityTypeID();
				$entityId = $entity->getEntityID();
				if (isset($ignoredKeys[$this->makeKey($entityTypeId, $entityId)]))
				{
					continue;
				}

				if (
					!isset($entityInfoByType[$entityTypeId][$entityId])
					&& count($entityInfoByType[$entityTypeId] ?? []) >= self::ENTITIES_PER_TYPE_LIMIT
				)
				{
					continue;
				}

				$entityInfoByType[$entityTypeId][$entityId] = [];
				$entities[] = $entity;
			}

			if (!empty($entities))
			{
				$duplicates[] = [$criterion, $entities];
			}
		}

		$totalEntities = 0;
		$multifields = [];
		$itemPermissions = Container::getInstance()->getUserPermissions($this->userId)->item();
		foreach ($entityInfoByType as $entityTypeId => &$entityInfos)
		{
			$totalEntities += count($entityInfos);
			$itemPermissions->preloadPermissionAttributes($entityTypeId, array_keys($entityInfos));
			CCrmOwnerType::PrepareEntityInfoBatch(
				$entityTypeId,
				$entityInfos,
				false,
				[
					'ENABLE_RESPONSIBLE' => true,
					'PHOTO_SIZE' => ['WIDTH' => 20, 'HEIGHT' => 20],
				],
			);
			$concealment?->concealEntityInfos($entityTypeId, $entityInfos, $this->userId);
			$multifields[$entityTypeId] = $this->loadMultifields(
				$entityTypeId,
				array_keys($entityInfos),
				$closedTypeIds[$entityTypeId] ?? [],
			);
		}
		unset($entityInfos);

		$duplicateInfos = [];
		foreach ($duplicates as [$criterion, $entities])
		{
			$matches = $criterion->getMatches();
			$duplicateInfo = [
				'ENTITIES' => [],
				'CRITERION' => [
					'TYPE_NAME' => $criterion->getTypeName(),
					'MATCHES' => $matches,
				],
			];
			$matchCode = DuplicateCommunicationCriterion::prepareCode($matches['TYPE'], $matches['VALUE']);
			foreach ($entities as $entity)
			{
				$entityTypeId = $entity->getEntityTypeID();
				$entityId = $entity->getEntityID();
				$duplicateInfo['ENTITIES'][] = $this->prepareEntityInfo(
					$entityTypeId,
					$entityId,
					$entityInfoByType[$entityTypeId][$entityId],
					$multifields[$entityTypeId][$entityId] ?? [],
					$matches['TYPE'],
					$matchCode,
				);
			}

			$duplicateInfos[] = $duplicateInfo;
		}

		return [
			'DUPLICATES' => $duplicateInfos,
			'GROUP_ID' => $group['GROUP_ID'] ?? '',
			'FIELD_ID' => $group['FIELD_ID'] ?? '',
			'HASH_CODE' => (int)($group['HASH_CODE'] ?? 0),
			'TOTAL_DUPLICATES' => $totalEntities,
			'ENTITY_TOTAL_TEXT' => Duplicate::entityCountToText($totalEntities),
		];
	}

	private function prepareCriteria(array $group): array
	{
		$criteria = [];
		foreach (self::COMMUNICATION_TYPES as $communicationType)
		{
			$values = $group[$communicationType] ?? ($group[$communicationType . 'S'] ?? null);
			if (!is_array($values))
			{
				continue;
			}

			foreach ($values as $value)
			{
				if (!is_string($value) || $value === '')
				{
					continue;
				}

				$code = DuplicateCommunicationCriterion::prepareCode($communicationType, $value);
				if ($code !== '' && !isset($criteria[$communicationType . '|' . $code]))
				{
					$criteria[$communicationType . '|' . $code] = new DuplicateCommunicationCriterion(
						$communicationType,
						$value,
					);
				}
			}
		}

		return array_values($criteria);
	}

	/**
	 * @param array<int, list<string>> $closedTypeIds record => the types of a multifield closed to the user in it
	 */
	private function loadMultifields(int $entityTypeId, array $entityIds, array $closedTypeIds = []): array
	{
		$result = [];
		$multifieldResult = \CCrmFieldMulti::GetListEx(
			[],
			[
				'=ENTITY_ID' => OwnerEntityIdConverter::toEntityId($entityTypeId),
				'@ELEMENT_ID' => $entityIds,
				'@TYPE_ID' => self::COMMUNICATION_TYPES,
			],
			false,
			false,
			['ELEMENT_ID', 'TYPE_ID', 'VALUE'],
		);
		while ($multifield = $multifieldResult->Fetch())
		{
			$entityId = (int)($multifield['ELEMENT_ID'] ?? 0);
			$typeId = (string)($multifield['TYPE_ID'] ?? '');
			$value = (string)($multifield['VALUE'] ?? '');
			if (
				$entityId <= 0
				|| $typeId === ''
				|| $value === ''
				|| in_array($typeId, $closedTypeIds[$entityId] ?? [], true)
			)
			{
				continue;
			}

			if (count($result[$entityId][$typeId] ?? []) < self::MULTIFIELD_VALUES_LIMIT)
			{
				$result[$entityId][$typeId][] = $value;
			}
		}

		return $result;
	}

	private function prepareEntityInfo(
		int $entityTypeId,
		int $entityId,
		array $entityInfo,
		array $multifields,
		string $matchType,
		string $matchCode,
	): array
	{
		$info = [
			'ENTITY_TYPE_ID' => $entityTypeId,
			'ENTITY_ID' => $entityId,
		];

		if (!$this->canRead($entityTypeId, $entityId))
		{
			$info['TITLE'] = \CCrmViewHelper::GetHiddenEntityCaption($entityTypeId);
			$info['IS_HIDDEN'] = 'Y';

			return $info;
		}

		if (isset($entityInfo['TITLE']))
		{
			$info['TITLE'] = $entityInfo['TITLE'];
		}
		$info['CATEGORY_NAME'] = $entityInfo['CATEGORY_NAME'] ?? CCrmOwnerType::GetDescription($entityTypeId);
		if (isset($entityInfo['POST']))
		{
			$info['POST'] = $entityInfo['POST'];
		}
		if (isset($entityInfo['RESPONSIBLE_ID']))
		{
			$responsibleId = $entityInfo['RESPONSIBLE_ID'];
			$info['RESPONSIBLE_ID'] = $responsibleId;
			if (isset($entityInfo['RESPONSIBLE_FULL_NAME']))
			{
				$info['RESPONSIBLE_FULL_NAME'] = $entityInfo['RESPONSIBLE_FULL_NAME'];
			}
			if (isset($entityInfo['RESPONSIBLE_PHOTO_URL']))
			{
				$info['RESPONSIBLE_PHOTO_URL'] = $entityInfo['RESPONSIBLE_PHOTO_URL'];
			}
			$info['RESPONSIBLE_URL'] = \CComponentEngine::MakePathFromTemplate(
				$this->getUserProfileUrlTemplate(),
				['user_id' => $responsibleId, 'USER_ID' => $responsibleId],
			);
		}
		if (isset($entityInfo['IMAGE_FILE_ID']))
		{
			$imageId = (int)$entityInfo['IMAGE_FILE_ID'];
			$image = $imageId > 0
				? \CFile::ResizeImageGet($imageId, ['width' => 50, 'height' => 50], BX_RESIZE_IMAGE_EXACT)
				: false
			;
			$info['IMAGE_URL'] = is_array($image) ? $image['src'] : '';
		}
		$info['URL'] = $entityInfo['SHOW_URL'] ?? '';

		foreach (self::COMMUNICATION_TYPES as $communicationType)
		{
			if (!isset($multifields[$communicationType]))
			{
				continue;
			}

			$info[$communicationType] = $multifields[$communicationType];
			if ($communicationType !== $matchType)
			{
				continue;
			}

			foreach ($multifields[$communicationType] as $index => $value)
			{
				if (DuplicateCommunicationCriterion::prepareCode($communicationType, $value) === $matchCode)
				{
					$info['MATCH_INDEX'][$communicationType][] = $index;
				}
			}
		}

		return $info;
	}

	private function canRead(int $entityTypeId, int $entityId): bool
	{
		$userPermissions = Container::getInstance()->getUserPermissions($this->userId);
		if (!$userPermissions->item()->canRead($entityTypeId, $entityId))
		{
			return false;
		}

		if ($entityTypeId === CCrmOwnerType::Company && \CCrmCompany::isMyCompany($entityId))
		{
			return $userPermissions->myCompany()->canRead();
		}

		return true;
	}

	private function getUserProfileUrlTemplate(): string
	{
		return (string)Option::get('main', 'TOOLTIP_PATH_TO_USER', '', Context::getCurrent()?->getSite() ?? false);
	}

	private function makeKey(int $entityTypeId, int $entityId): string
	{
		return $entityTypeId . ':' . $entityId;
	}

	private function stringifyScalars(array $data): array
	{
		foreach ($data as $key => $value)
		{
			if (is_array($value))
			{
				$data[$key] = $this->stringifyScalars($value);
			}
			elseif (is_int($value) || is_float($value) || $value === null)
			{
				$data[$key] = (string)$value;
			}
		}

		return $data;
	}
}

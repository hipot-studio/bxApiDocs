<?php

declare(strict_types=1);

namespace Bitrix\Crm\Integration\UI\RichTextFile\Disk;

use Bitrix\Crm\Service\Container;
use Bitrix\Crm\UserField\Visibility\VisibilityManager;
use Bitrix\Disk\File;
use Bitrix\Disk\Uf\StubConnector;
use Bitrix\Main\Loader;
use Bitrix\Recyclebin\Internals\Models\RecyclebinTable;
use Bitrix\Recyclebin\Internals\Models\RecyclebinUfTable;
use Bitrix\Recyclebin\Internals\User;
use Throwable;

final class SnapshotConnector extends StubConnector
{
	public function canRead($userId): bool
	{
		if (is_string($userId) && preg_match('/^[1-9][0-9]*$/D', $userId) === 1)
		{
			$userId = filter_var($userId, FILTER_VALIDATE_INT);
		}
		if (
			!is_int($userId)
			|| $userId < 1
			|| !$this->isSetAttachedObject()
			|| !Loader::includeModule('recyclebin')
		)
		{
			return false;
		}

		$attached = $this->getAttachedObject();
		if (
			$attached->getModuleId() !== 'crm'
			|| $attached->getEntityType() !== self::class
			|| preg_match('/^[1-9][0-9]*$/D', (string)$this->entityId) !== 1
			|| (string)$attached->getEntityId() !== (string)$this->entityId
			|| $attached->getVersionId()
		)
		{
			return false;
		}

		try
		{
			$context = AttachmentContext::fromOwnerParameters($attached->getOwnerParameters());
			if ($context === null || !$attached->getObject() instanceof File || $attached->getObject()->isDeleted())
			{
				return false;
			}
			$factory = Container::getInstance()->getFactory($context->entityTypeId);
			$visibleFields = $factory === null
				? []
				: VisibilityManager::getVisibleUserFields($factory->getUserFields(), $userId);
			$fieldExists = false;
			foreach ($visibleFields as $field)
			{
				if ((int)($field['ID'] ?? 0) === $context->ufId
					&& ($field['USER_TYPE_ID'] ?? null) === 'rich_text')
				{
					$fieldExists = true;
					break;
				}
			}
			if (!$fieldExists)
			{
				return false;
			}
			$row = RecyclebinTable::getRow([
				'filter' => ['=ID' => (int)$this->entityId, '=MODULE_ID' => 'crm'],
				'select' => ['ID', 'ENTITY_ID', 'USER_ID'],
			]);
			if ($row === null || ((int)$row['USER_ID'] !== $userId && !User::isSuper($userId)))
			{
				return false;
			}
			$ufRow = RecyclebinUfTable::getRow([
				'filter' => ['=RECYCLEBIN_ID' => (int)$this->entityId],
				'select' => ['DATA', 'UF_ENTITY_ID'],
			]);
			if ($ufRow === null || (int)\CCrmOwnerType::ResolveIDByUFEntityID($ufRow['UF_ENTITY_ID']) !== $context->entityTypeId)
			{
				return false;
			}
			foreach ($ufRow['DATA'] as $field)
			{
				$snapshot = $field['RECYCLEBIN_RICH_TEXT'] ?? null;
				if (
				!(new DiskSnapshotService())->isValidSnapshot($snapshot)
					|| $snapshot['field']['id'] !== $context->ufId
					|| (string)$snapshot['field']['sourceItemId'] !== (string)$row['ENTITY_ID']
				)
				{
					continue;
				}
				return ($snapshot['copies'][(string)$attached->getId()] ?? null) === (int)$attached->getObjectId();
			}
		}
		catch (Throwable)
		{
			return false;
		}

		return false;
	}

	public function canUpdate($userId): bool
	{
		return false;
	}

	public function canConfidenceReadInOperableEntity(): bool
	{
		return false;
	}

	public function canConfidenceUpdateInOperableEntity(): bool
	{
		return false;
	}
}

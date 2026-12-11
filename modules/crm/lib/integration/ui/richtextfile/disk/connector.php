<?php

declare(strict_types=1);

namespace Bitrix\Crm\Integration\UI\RichTextFile\Disk;

use Bitrix\Crm\Service\Container;
use Bitrix\Crm\UserField\Visibility\VisibilityManager;
use Bitrix\Disk\Uf\StubConnector;
use Bitrix\Main\Application;
use Closure;
use Throwable;

final class Connector extends StubConnector
{
	private static array $readBatchCaches = [];
	private readonly bool $usesDefaultReadDependencies;
	private readonly Closure $loadFields;
	private readonly Closure $canReadItem;
	private readonly Closure $itemExists;
	private readonly Closure $resolveFactory;
	private readonly Closure $visibleFields;

	public function __construct(
		$entityId,
		?Closure $loadFields = null,
		?Closure $canReadItem = null,
		?Closure $itemExists = null,
		?Closure $resolveFactory = null,
		?Closure $visibleFields = null,
	)
	{
		parent::__construct($entityId);
		$this->usesDefaultReadDependencies = $loadFields === null
			&& $canReadItem === null
			&& $itemExists === null
			&& $resolveFactory === null
			&& $visibleFields === null;
		$this->loadFields = $loadFields ?? static function (string $ufEntityId, int $itemId): array {
			return Application::getUserTypeManager()->getUserFields($ufEntityId, $itemId);
		};
		$this->canReadItem = $canReadItem ?? static function (int $userId, int $typeId, int $itemId): bool {
			return Container::getInstance()->getUserPermissions($userId)->item()->canRead($typeId, $itemId);
		};
		$this->itemExists = $itemExists ?? static function (object $factory, int $itemId): bool {
			return $factory->getItem($itemId, ['ID']) !== null;
		};
		$this->resolveFactory = $resolveFactory
			?? static fn(int $typeId): ?object => Container::getInstance()->getFactory($typeId);
		$this->visibleFields = $visibleFields
			?? static fn(array $fields, int $userId): array => VisibilityManager::getVisibleUserFields($fields, $userId);
	}

	public static function withReadBatch(callable $read, array $preloaded = []): mixed
	{
		self::$readBatchCaches[] = $preloaded;
		try
		{
			return $read();
		}
		finally
		{
			array_pop(self::$readBatchCaches);
		}
	}

	public function canRead($userId): bool
	{
		if (is_string($userId) && preg_match('/^[1-9][0-9]*$/D', $userId) === 1)
		{
			$userId = filter_var($userId, FILTER_VALIDATE_INT);
		}
		if (!is_int($userId) || $userId < 1 || !$this->isSetAttachedObject())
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
			if ($context === null)
			{
				return false;
			}

			$object = $attached->getObject();
			if ($object === null || ($object->isDeleted() && $context->origin !== 'selected'))
			{
				return false;
			}
			$cacheIndex = $this->usesDefaultReadDependencies ? array_key_last(self::$readBatchCaches) : null;
			$key = $userId . ':' . $context->entityTypeId . ':' . $this->entityId . ':' . $context->ufId;
			if ($cacheIndex !== null)
			{
				if (!array_key_exists($key, self::$readBatchCaches[$cacheIndex]))
				{
					self::$readBatchCaches[$cacheIndex][$key] = $this->readableAttachmentIds($userId, $context);
				}
				$readableIds = self::$readBatchCaches[$cacheIndex][$key];
			}
			else
			{
				$readableIds = $this->readableAttachmentIds($userId, $context);
			}

			return isset($readableIds[(string)$attached->getId()]);
		}
		catch (Throwable)
		{
			return false;
		}

		return false;
	}

	private function readableAttachmentIds(int $userId, AttachmentContext $context): array
	{
		$factory = ($this->resolveFactory)($context->entityTypeId);
		if ($factory === null || !($this->itemExists)($factory, (int)$this->entityId)
			|| !($this->canReadItem)($userId, $context->entityTypeId, (int)$this->entityId))
		{
			return [];
		}

		$fields = ($this->loadFields)($factory->getUserFieldEntityId(), (int)$this->entityId);
		$visibleFields = ($this->visibleFields)($fields, $userId);
		foreach ($visibleFields as $field)
		{
			if ((int)($field['ID'] ?? 0) !== $context->ufId || ($field['USER_TYPE_ID'] ?? null) !== 'rich_text')
			{
				continue;
			}

			$ids = [];
			$values = is_array($field['VALUE'] ?? null) ? $field['VALUE'] : [$field['VALUE'] ?? null];
			foreach ($values as $value)
			{
				if (is_string($value))
				{
					foreach (DiskValueParser::parseCached($value)->uniqueFileIds as $id)
					{
						$ids[$id] = true;
					}
				}
			}

			return $ids;
		}

		return [];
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

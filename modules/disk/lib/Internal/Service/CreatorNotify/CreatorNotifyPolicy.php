<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\CreatorNotify;

use Bitrix\Disk\BaseObject;
use Bitrix\Disk\Config\Feature\CreatorNotificationsFlag;
use Bitrix\Disk\Driver;
use Bitrix\Disk\Internal\Service\Logger\LoggerFactory;
use Bitrix\Disk\Internals\ObjectPathTable;
use Bitrix\Disk\Internals\ObjectTable;
use Bitrix\Disk\ProxyType;
use Bitrix\Disk\SpecificFolder;
use Bitrix\Disk\Storage;
use Bitrix\Disk\SystemUser;
use Bitrix\Disk\User;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\Config\Feature\Context;
use Bitrix\Main\Loader;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;
use Throwable;

class CreatorNotifyPolicy
{
	public const EVENT_FILES = 'files';
	public const EVENT_DELETION = 'deletion';

	public function isEligibleActor(int $actorId, int $creatorId): bool
	{
		return $actorId > 0
			&& !SystemUser::isSystemUserId($actorId)
			&& $actorId !== $creatorId
			&& User::loadById($actorId) instanceof User;
	}

	public function isStorageInScope(?Storage $storage): bool
	{
		$proxyType = $storage?->getProxyType();

		return $proxyType instanceof ProxyType\User
			|| $proxyType instanceof ProxyType\Common
			|| $proxyType instanceof ProxyType\Group;
	}

	/**
	 * @param int[] $objectIds
	 * @return int[]
	 */
	public function filterOutsideAttachmentFolders(array $objectIds): array
	{
		if ($objectIds === [])
		{
			return [];
		}

		$ancestor = new Reference(
			'ANCESTOR',
			ObjectTable::class,
			Join::on('this.PARENT_ID', 'ref.ID'),
		);
		$ancestor->configureJoinType(Join::TYPE_INNER);
		$paths = ObjectPathTable::query()
			->registerRuntimeField($ancestor)
			->setSelect(['OBJECT_ID'])
			->whereIn('OBJECT_ID', $objectIds)
			->whereIn('ANCESTOR.CODE', [
				SpecificFolder::CODE_FOR_UPLOADED_FILES,
				SpecificFolder::CODE_FOR_CREATED_FILES,
			])
			->exec()
		;
		$excludedIds = [];
		while ($path = $paths->fetch())
		{
			$excludedIds[(int)$path['OBJECT_ID']] = true;
		}

		return array_values(array_filter(
			$objectIds,
			static fn(int $id): bool => !isset($excludedIds[$id]),
		));
	}

	public function canRead(BaseObject $object, int $userId): bool
	{
		$storage = $object->getStorage();

		return $storage !== null && $object->canRead($storage->getSecurityContext($userId));
	}

	public function canReadId(Storage $storage, int $objectId, int $userId): bool
	{
		return (bool)$storage->getSecurityContext($userId)->canRead($objectId);
	}

	public function isEnabledFor(int $userId): bool
	{
		return Feature::isEnabled(CreatorNotificationsFlag::class, new Context($userId));
	}

	public function isSiteAllowed(int $recipientId, string $event): bool
	{
		return Loader::includeModule('im')
			&& \CIMSettings::GetNotifyAccess($recipientId, 'disk', $event, \CIMSettings::CLIENT_SITE);
	}

	public function send(int $recipientId, array $fields): void
	{
		try
		{
			Driver::getInstance()->sendNotify($recipientId, $fields);
		}
		catch (Throwable $exception)
		{
			try
			{
				LoggerFactory::create('creator_notify')->error(
					'Creator notification delivery failed: {message}',
					['message' => $exception->getMessage()],
				);
			}
			catch (Throwable)
			{
				// Logging must not change the file operation's outcome.
			}
		}
	}
}

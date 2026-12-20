<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\CreatorNotify;

use Bitrix\Disk\BaseObject;
use Bitrix\Disk\Config\Feature\CreatorNotificationsFlag;
use Bitrix\Disk\Driver;
use Bitrix\Disk\Internal\Service\Logger\LoggerFactory;
use Bitrix\Disk\Internal\Service\Rights\BatchRightsEventPolicy;
use Bitrix\Disk\Internals\ObjectPathTable;
use Bitrix\Disk\Internals\ObjectTable;
use Bitrix\Disk\ProxyType;
use Bitrix\Disk\Security\DiskSecurityContext;
use Bitrix\Disk\Security\SecurityContext;
use Bitrix\Disk\SpecificFolder;
use Bitrix\Disk\Storage;
use Bitrix\Disk\SystemUser;
use Bitrix\Disk\User;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\Config\Feature\Context;
use Bitrix\Main\Config\Feature\FeatureFlagRuleTable;
use Bitrix\Main\Config\Feature\FeatureFlagTable;
use Bitrix\Main\Config\Feature\RulePolicy;
use Bitrix\Main\Loader;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;
use Throwable;

class CreatorNotifyPolicy
{
	public const EVENT_FILES = 'files';
	public const EVENT_DELETION = 'deletion';
	private const FLAG_CACHE_TTL = 86400;

	/** @var array<int, SecurityContext> the type of the context of a user is resolved once */
	private array $contextPrototypes = [];
	private ?bool $batchRights = null;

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

	/**
	 * False only when the flag is off for every user: no allow rule, no portal-wide value and no default.
	 * Any allow rule counts, since a rule is not necessarily a list of users. Main has no public method for it,
	 * so the storage of the feature manager is read the same way, with the same ORM cache.
	 */
	public function mayBeEnabledForAnyone(): bool
	{
		if ((new CreatorNotificationsFlag())->enabledByDefault())
		{
			return true;
		}

		$rule = FeatureFlagRuleTable::query()
			->setSelect(['ID'])
			->where('FEATURE_CODE', CreatorNotificationsFlag::class)
			->where('POLICY', RulePolicy::ALLOW->value)
			->setLimit(1)
			->setCacheTtl(self::FLAG_CACHE_TTL)
			->fetch()
		;
		if ($rule)
		{
			return true;
		}

		$flag = FeatureFlagTable::query()
			->setSelect(['ENABLED'])
			->where('CODE', CreatorNotificationsFlag::class)
			->setCacheTtl(self::FLAG_CACHE_TTL)
			->fetch()
		;

		return is_array($flag) && in_array($flag['ENABLED'], [true, 'Y'], true);
	}

	/**
	 * A context of its own for one batch of objects: the cached context of the storage would keep the rights
	 * of the whole tree until the end of the hit.
	 */
	public function createSecurityContext(Storage $storage, int $userId): SecurityContext
	{
		$prototype = $this->contextPrototypes[$userId] ??= $storage->getProxyType()->getSecurityContextByUser($userId);
		if ($prototype instanceof DiskSecurityContext && $prototype::class === DiskSecurityContext::class)
		{
			return new DiskSecurityContext($userId);
		}

		//an administrator context grants everything and caches nothing per object, so it is reused
		return $prototype;
	}

	/**
	 * Only ACL operations are needed to check reading; the download access would fill the shared cache
	 * of the service locator with every object of the tree.
	 *
	 * @param int[] $objectIds
	 */
	public function preloadReadRights(SecurityContext $context, array $objectIds): void
	{
		$this->batchRights ??= BatchRightsEventPolicy::supportsBatch();
		if ($this->batchRights)
		{
			$context->preloadMissingOperationsForObjectIds($objectIds);

			return;
		}

		$context->preloadOperationsForObjectIds($objectIds);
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

<?php

namespace Bitrix\HumanResources\Compatibility\Event;

use Bitrix\HumanResources\Builder\Structure\Filter\Column\EntityIdFilter;
use Bitrix\HumanResources\Builder\Structure\Filter\Column\Node\NodeTypeFilter;
use Bitrix\HumanResources\Builder\Structure\Filter\Column\RoleFilter;
use Bitrix\HumanResources\Builder\Structure\Filter\NodeFilter;
use Bitrix\HumanResources\Builder\Structure\Filter\NodeMemberFilter;
use Bitrix\HumanResources\Builder\Structure\NodeMemberDataBuilder;
use Bitrix\HumanResources\Compatibility\Adapter\StructureBackwardAdapter;
use Bitrix\HumanResources\Compatibility\Utils\DepartmentBackwardAccessCode;
use Bitrix\HumanResources\Compatibility\Utils\OldStructureUtils;
use Bitrix\HumanResources\Enum\EventName;
use Bitrix\HumanResources\Item\Node;
use Bitrix\HumanResources\Item\NodeMember;
use Bitrix\HumanResources\Model\NodeTable;
use Bitrix\HumanResources\Repository\NodeMemberRepository;
use Bitrix\HumanResources\Service\Container;
use Bitrix\HumanResources\Service\UserService;
use Bitrix\HumanResources\Type\MemberEntityType;
use Bitrix\HumanResources\Enum\LoggerEntityType;
use Bitrix\HumanResources\Type\NodeEntityType;
use Bitrix\HumanResources\Type\NodeMemberRole;
use Bitrix\Main\Application;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Event;
use Bitrix\Main\Loader;
use Bitrix\Main\ObjectPropertyException;
use Bitrix\Main\SystemException;

class NewToOldEventHandler
{
	private const MODULE_NAME_PREFIX = 'humanresources-';
	public const CACHE_CLEARING_LOCK_ID = 'humanresources-cache-clearing';

	/**
	 * Nodes whose shared caches the current batch clears once after all its members, keyed by node id
	 * (0 - no node); null while no batch defers the shared clearing.
	 *
	 * @var array<int, Node|null>|null
	 */
	private static ?array $batchSharedCacheNodes = null;

	/**
	 * @param Event $event
	 *
	 * @return void
	 */
	public static function onNodeAdded(Event $event): void
	{
		if (Container::getSemaphoreService()->isLocked(self::MODULE_NAME_PREFIX . EventName::OnNodeAdded->name))
		{
			return;
		}

		/** @var \Bitrix\HumanResources\Item\Node $node */
		$node = $event->getParameter('node');
		if (!isset($node) || $node->type !== NodeEntityType::DEPARTMENT)
		{
			return;
		}

		$companyStructureConverter = Container::getStructureBackwardConverter();

		Container::getEventSenderService()->removeEventHandlers('iblock', 'OnBeforeIBlockSectionDelete');
		Container::getEventSenderService()->removeEventHandlers('iblock', 'OnAfterIBlockSectionAdd');
		try
		{
			if ($companyStructureConverter->getCompanyStructureId() !== $node->structureId)
			{
				return;
			}

			$nodeRepository = Container::getNodeRepository();
			$parent =
				$node->parentId
				? $nodeRepository
				->getById($node->parentId) : null
			;

			$parentId = DepartmentBackwardAccessCode::extractIdFromCode($parent?->accessCode);

			$newDepartmentId = OldStructureUtils::addDepartment([
				'NAME' => $node->name,
				'PARENT' => $parentId,
				'SORT' => $node->sort,
				'ACTIVE' => $node->active,
			]);

			$companyStructureConverter->createBackwardAccessCode($node, $newDepartmentId);

			$nodeRepository->update($node);
		}
		catch (\Exception $e)
		{
			Container::getStructureLogger()->write([
				'entityType' => LoggerEntityType::NODE->name,
				'entityId' => $node->id,
				'message' => 'onNodeAdded: Failed to update Node. Exception is ' . $e->getMessage(),
				'userId' => CurrentUser::get()->getId(),
			]);
		}

		self::clearCacheInBackground($node);
	}

	/**
	 * @param Event $event
	 *
	 * @return void
	 */
	public static function onNodeDeleted(Event $event): void
	{
		if (Container::getSemaphoreService()->isLocked(self::MODULE_NAME_PREFIX . EventName::OnNodeDeleted->name))
		{
			return;
		}

		/** @var \Bitrix\HumanResources\Item\Node $node */
		$node = $event->getParameter('node');
		if (!isset($node) || $node->type !== NodeEntityType::DEPARTMENT)
		{
			return;
		}

		try
		{
			$companyStructureConverter = Container::getStructureBackwardConverter();

			if ($companyStructureConverter->getCompanyStructureId() !== $node->structureId)
			{
				return;
			}

			Container::getEventSenderService()
				->removeEventHandlers('iblock', 'OnBeforeIBlockSectionDelete')
			;

			$id = DepartmentBackwardAccessCode::extractIdFromCode($node->accessCode);
			if (!$id)
			{
				return;
			}

			OldStructureUtils::deleteDepartment([
				'ID' => $id,
			]);
		}
		catch (\Exception)
		{
			Container::getStructureLogger()->write([
				'entityType' => LoggerEntityType::NODE->name,
				'entityId' => $node->id,
				'message' => 'onNodeDeleted: Failed to delete Node',
				'userId' => CurrentUser::get()->getId(),
			]);
		}

		self::clearCacheInBackground($node);
	}

	/**
	 * @param Event $event
	 *
	 * @return void
	 * @throws \Bitrix\HumanResources\Exception\ElementNotFoundException
	 * @throws ArgumentException
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 */
	public static function onNodeUpdated(Event $event): void
	{
		if (Container::getSemaphoreService()->isLocked(self::MODULE_NAME_PREFIX . EventName::OnNodeUpdated->name))
		{
			return;
		}

		/** @var \Bitrix\HumanResources\Item\Node $node */
		$node = $event->getParameter('node');
		$fields = $event->getParameter('fields');
		if (!isset($node) || !isset($fields) || $node->type !== NodeEntityType::DEPARTMENT)
		{
			return;
		}

		if (!array_intersect(['name', 'parentId', 'active', 'sort'], array_keys($fields)))
		{
			return;
		}

		$companyStructureConverter = Container::getStructureBackwardConverter();

		if ($companyStructureConverter->getCompanyStructureId() !== $node->structureId)
		{
			return;
		}

		StructureBackwardAdapter::clearCache();

		$parent = $node->parentId ? Container::getNodeRepository()
			->getById($node->parentId) : null;

		$nodeId = DepartmentBackwardAccessCode::extractIdFromCode($node->accessCode);
		$parentId = DepartmentBackwardAccessCode::extractIdFromCode($parent?->accessCode);

		if (!$nodeId)
		{
			return;
		}

		Container::getEventSenderService()
			->removeEventHandlers('iblock', 'OnBeforeIBlockSectionUpdate')
		;

		try
		{
			OldStructureUtils::updateDepartment([
				'ID' => $nodeId,
				'NAME' => $node->name,
				'PARENT' => $parentId,
				'ACTIVE' => $node->active === true ? 'Y' : 'N',
				'SORT' => $node->sort,
			]);
		}
		catch (\Exception)
		{
		}

		self::clearCacheInBackground($node);
	}

	/**
	 *
	 * @param Event $event
	 *
	 * @throws ArgumentException
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 */
	public static function onMemberAdded(Event $event): void
	{
		if (Container::getSemaphoreService()->isLocked(self::MODULE_NAME_PREFIX . EventName::OnMemberAdded->name))
		{
			return;
		}

		/** @var NodeMember $member */
		$member = $event->getParameter('member');

		if (!isset($member))
		{
			return;
		}

		if ($member->entityType !== MemberEntityType::USER)
		{
			return;
		}

		// The semaphore, not removal of the handler: a removed handler stays removed for the rest of the request,
		// and later user updates (e.g. restoring the next fired user) would never reach the structure.
		$onAfterUserUpdateEvent = 'main-OnAfterUserUpdate';
		$isLocked = Container::getSemaphoreService()->lock($onAfterUserUpdateEvent);

		try
		{
			self::mirrorAddedMember($member);
		}
		finally
		{
			// Release only an own lock: an outer holder, e.g. the background job, still relies on it.
			if ($isLocked)
			{
				Container::getSemaphoreService()->unlock($onAfterUserUpdateEvent);
			}
		}
	}

	/**
	 * @throws ArgumentException
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 */
	private static function mirrorAddedMember(NodeMember $member): void
	{
		// possible synchronization problem between old and new structure
		static $jobSentForUser = [];

		$nodeType = $member->node?->type;
		if (
			($nodeType === null || $nodeType === NodeEntityType::DEPARTMENT)
			&& !isset($jobSentForUser[$member->entityId])
		)
		{
			\Bitrix\Main\Application::getInstance()->addBackgroundJob(function (NodeMember $member) {
				NodeTable::cleanCache();

				$nodeType = $member->node?->type;
				if ($nodeType && $nodeType !== NodeEntityType::DEPARTMENT)
				{
					return;
				}

				$nodeDataBuilder = new NodeMemberDataBuilder();
				$nodeFilter = new NodeFilter(
					entityTypeFilter: NodeTypeFilter::createForDepartment(),
				);

				$filter =
					new NodeMemberFilter(
						entityIdFilter: EntityIdFilter::fromEntityId($member->entityId),
						nodeFilter: $nodeFilter,
						findRelatedMembers: false,
						active: null,
						withVirtualUsers: true,
					)
				;

				$userDepartmentMembers = $nodeDataBuilder
					->setFilter($filter)
					->getAll()
				;

				$departments = [];
				foreach ($userDepartmentMembers as $nodeMember)
				{
					$node = $nodeMember->node;
					if ($node?->type !== NodeEntityType::DEPARTMENT)
					{
						continue;
					}

					$iblockId = DepartmentBackwardAccessCode::extractIdFromCode($node->accessCode);
					if ($iblockId !== null)
					{
						$departments[] = $iblockId;
					}
				}

				// The job runs after the request has released the semaphore, so it takes it again for its own update.
				$onAfterUserUpdateEvent = 'main-OnAfterUserUpdate';
				$isLocked = Container::getSemaphoreService()->lock($onAfterUserUpdateEvent);

				try
				{
					$user = new \CUser();
					$user->Update(
						$member->entityId,
						[
							'UF_DEPARTMENT' => $departments,
						],
					);
				}
				finally
				{
					if ($isLocked)
					{
						Container::getSemaphoreService()->unlock($onAfterUserUpdateEvent);
					}
				}
			}, [$member]);

			$jobSentForUser[$member->entityId] = true;
		}

		$node = null;
		if ($member->role === Container::getRoleHelperService()->getHeadRoleId()
			&& $member->node->type === NodeEntityType::DEPARTMENT)
		{
			$node = Container::getNodeRepository()->getById($member->nodeId);
			$onBeforeSectionUpdateEvent = 'iblock-OnBeforeIBlockSectionUpdate';
			$isLocked = Container::getSemaphoreService()->lock($onBeforeSectionUpdateEvent);

			try
			{
				OldStructureUtils::updateDepartment([
					'ID' => DepartmentBackwardAccessCode::extractIdFromCode($node->accessCode),
					'UF_HEAD' => $member->entityId,
				]);
			}
			catch (\Exception)
			{
			}
			finally
			{
				if ($isLocked)
				{
					Container::getSemaphoreService()->unlock($onBeforeSectionUpdateEvent);
				}
			}
		}
		self::clearCacheInBackground(
			node: $node,
			member: $member,
			shouldClearHRCacheImmediately: true
		);
	}

	public static function onMemberDeleted(Event $event): void
	{
		if (
			Container::getSemaphoreService()
				->isLocked(self::MODULE_NAME_PREFIX . EventName::OnMemberDeleted->name)
		)
		{
			return;
		}

		/** @var NodeMember $member */
		$member = $event->getParameter('member');

		if (!isset($member))
		{
			return;
		}

		if ($member->entityType !== MemberEntityType::USER)
		{
			return;
		}

		StructureBackwardAdapter::clearCache();

		$onAfterUserDeleteEvent = 'main-OnAfterUserDelete';
		Container::getSemaphoreService()->lock($onAfterUserDeleteEvent);

		try
		{
			self::onMemberAdded($event);

			$node = Container::getNodeRepository()->getById($member->nodeId);

		}
		catch (ObjectPropertyException|ArgumentException|SystemException)
		{
			Container::getSemaphoreService()->unlock($onAfterUserDeleteEvent);

			return;
		}

		if (!str_starts_with($node->accessCode, 'D'))
		{
			Container::getSemaphoreService()->unlock($onAfterUserDeleteEvent);

			return;
		}

		$departmentId = DepartmentBackwardAccessCode::extractIdFromCode($node->accessCode);
		$memberDepartment = OldStructureUtils::getOldDepartmentById($departmentId ?? 0) ?? null;

		if (!$memberDepartment || (int)$memberDepartment['UF_HEAD'] !== $member->entityId)
		{
			Container::getSemaphoreService()->unlock($onAfterUserDeleteEvent);

			return;
		}

		$onBeforeSectionUpdateEvent = 'iblock-OnBeforeIBlockSectionUpdate';
		$isLocked = Container::getSemaphoreService()->lock($onBeforeSectionUpdateEvent);

		try
		{
			OldStructureUtils::updateDepartment([
				'ID' => $departmentId,
				'UF_HEAD' => null,
			]);
		}
		catch (\Exception)
		{
		}
		finally
		{
			if ($isLocked)
			{
				Container::getSemaphoreService()->unlock($onBeforeSectionUpdateEvent);
			}
		}

		self::clearCacheInBackground($node, $member);

		Container::getSemaphoreService()->unlock($onAfterUserDeleteEvent);
	}

	public static function onMemberUpdated(Event $event): void
	{
		if (Container::getSemaphoreService()->isLocked(self::MODULE_NAME_PREFIX . EventName::OnMemberUpdated->name))
		{
			return;
		}

		$changedFields = $event->getParameter('fields');

		if (array_intersect($changedFields, ['role']))
		{
			$member = $event->getParameter('member');
			$node = Container::getNodeRepository()->getById($member->nodeId);

			if ($node->type === NodeEntityType::DEPARTMENT)
			{
				$departmentId = DepartmentBackwardAccessCode::extractIdFromCode($node->accessCode);
				$memberDepartment = OldStructureUtils::getOldDepartmentById($departmentId ?? 0) ?? null;
				$isHead = $member->role === Container::getRoleHelperService()->getHeadRoleId();

				if (!$isHead && $memberDepartment && (int)$memberDepartment['UF_HEAD'] === $member->entityId)
				{
					$onBeforeSectionUpdateEvent = 'iblock-OnBeforeIBlockSectionUpdate';
					$isLocked = Container::getSemaphoreService()->lock($onBeforeSectionUpdateEvent);

					try
					{
						OldStructureUtils::updateDepartment(
							[
								'ID' => $departmentId,
								'UF_HEAD' => null,
							],
						);
					}
					catch (\Exception)
					{
					}
					finally
					{
						if ($isLocked)
						{
							Container::getSemaphoreService()->unlock($onBeforeSectionUpdateEvent);
						}
					}
				}
			}
		}

		$member = $event->getParameter('member');
		$previousMember = $event->getParameter('previousMember');
		if (
			isset($member, $previousMember)
			&& $member->entityType === MemberEntityType::USER
			&& in_array('nodeId', $changedFields, true)
			&& $previousMember->nodeId !== $member->nodeId
		)
		{
			self::clearSourceDepartmentHead($member, $previousMember);
		}

		self::onMemberAdded($event);
	}

	/**
	 * Clears the legacy head flag (UF_HEAD) of the source department a member has left,
	 * mirroring the semantics of onMemberDeleted for the cross-node move case.
	 */
	private static function clearSourceDepartmentHead(NodeMember $member, NodeMember $previousMember): void
	{
		$sourceNode = Container::getNodeRepository()->getById($previousMember->nodeId);
		if (!$sourceNode || $sourceNode->type !== NodeEntityType::DEPARTMENT)
		{
			return;
		}

		$sourceDepartmentId = DepartmentBackwardAccessCode::extractIdFromCode($sourceNode->accessCode);
		$sourceDepartment = OldStructureUtils::getOldDepartmentById($sourceDepartmentId ?? 0);

		if (!$sourceDepartment || (int)$sourceDepartment['UF_HEAD'] !== $member->entityId)
		{
			return;
		}

		if (self::isStillHeadOfNode($member->entityId, $previousMember->nodeId))
		{
			return;
		}

		$onAfterUserUpdateEvent = 'main-OnAfterUserUpdate';
		$isLocked = Container::getSemaphoreService()->lock($onAfterUserUpdateEvent);
		$onBeforeSectionUpdateEvent = 'iblock-OnBeforeIBlockSectionUpdate';
		$isSectionUpdateLocked = Container::getSemaphoreService()->lock($onBeforeSectionUpdateEvent);

		try
		{
			OldStructureUtils::updateDepartment([
				'ID' => $sourceDepartmentId,
				'UF_HEAD' => null,
			]);
		}
		catch (\Exception)
		{
		}
		finally
		{
			if ($isSectionUpdateLocked)
			{
				Container::getSemaphoreService()->unlock($onBeforeSectionUpdateEvent);
			}
			if ($isLocked)
			{
				Container::getSemaphoreService()->unlock($onAfterUserUpdateEvent);
			}
		}

		self::clearCacheInBackground($sourceNode, $member);
	}

	/**
	 * Authoritative check against the new model: is the user still a head of the given node
	 * through another membership record (guard against multiple heads / races).
	 */
	private static function isStillHeadOfNode(int $entityId, int $nodeId): bool
	{
		$headMembers = (new NodeMemberDataBuilder())
			->setFilter(new NodeMemberFilter(
				entityIdFilter: EntityIdFilter::fromEntityId($entityId),
				nodeFilter: NodeFilter::createWithNodeId($nodeId),
				active: null,
				roleFilter: RoleFilter::fromRole(NodeMemberRole::Head),
			))
			->setLimit(1)
			->getAll()
		;

		return !$headMembers->empty();
	}

	/**
	 * @param mixed $node
	 * @param NodeMember|null $member
	 *
	 * @return void
	 */
	public static function clearCache(?Node $node = null, ?NodeMember $member = null): void
	{
		self::clearHRNodeMemberCache($member);
		self::clearGlobalCache($node, $member);
	}

	public static function clearHRNodeMemberCache(?NodeMember $member = null): void
	{
		if ($member)
		{
			Container::getCacheManager()->clean(sprintf(UserService::USER_DEPARTMENT_EXISTS_KEY, $member->entityId));
		}

		if (Container::getSemaphoreService()->isLocked(self::CACHE_CLEARING_LOCK_ID))
		{
			return;
		}

		Container::getCacheManager()->cleanDir(NodeMemberRepository::NODE_MEMBER_CACHE_DIR);
		NodeTable::cleanCache();
	}

	private static function clearGlobalCache(?Node $node = null, ?NodeMember $member = null): void
	{
		StructureBackwardAdapter::clearCache();

		$taggedCacheManager = Application::getInstance()->getTaggedCache();

		if ($node && $node->type === NodeEntityType::DEPARTMENT)
		{
			if (Loader::includeModule('iblock'))
			{
				$iblockId = \COption::getOptionInt('intranet', 'iblock_structure');
				\CIBlockSection::ReSort($iblockId);
			}

			$taggedCacheManager->clearByTag(
				'iblock_id_' . DepartmentBackwardAccessCode::extractIdFromCode($node->accessCode)
			);
		}

		$taggedCacheManager->clearByTag('intranet_users');
		$taggedCacheManager->clearByTag('intranet_department_structure');

		if ($member)
		{
			self::clearMemberCache($member);
		}
	}

	private static function clearMemberCache(NodeMember $member): void
	{
		Container::getCacheManager()->clean(sprintf(UserService::USER_DEPARTMENT_EXISTS_KEY, $member->entityId));
		Container::getCacheManager()->clean(
			$member->entityId,
			"/user_card_" . (int)($member->entityId / TAGGED_user_card_size)
		);

		if (Loader::includeModule('intranet'))
		{
			\Bitrix\Intranet\Composite\CacheProvider::deleteUserCache($member->entityId);
		}
	}

	/**
	 * Makes clearCacheInBackground() queue only the member caches until finishBatchCacheClearing().
	 *
	 * @return bool false when an outer batch already defers the shared clearing and finishes it itself
	 */
	public static function startBatchCacheClearing(): bool
	{
		if (self::$batchSharedCacheNodes !== null)
		{
			return false;
		}

		self::$batchSharedCacheNodes = [];

		return true;
	}

	/**
	 * Queues the shared clearing deferred by the batch as one background job.
	 * The priority just below normal runs it after the jobs queued for the members of the batch
	 * and before the agents queued with the low priority, which may read the caches.
	 */
	public static function finishBatchCacheClearing(): void
	{
		$nodes = self::$batchSharedCacheNodes;
		self::$batchSharedCacheNodes = null;
		if (empty($nodes))
		{
			return;
		}

		$nodes = array_filter($nodes) ?: [null];
		\Bitrix\Main\Application::getInstance()->addBackgroundJob(
			function (array $nodes) {
				self::clearHRNodeMemberCache();
				foreach ($nodes as $node)
				{
					self::clearGlobalCache($node);
				}
			},
			[$nodes],
			Application::JOB_PRIORITY_NORMAL - 1,
		);
	}

	public static function clearCacheInBackground(
		?Node $node = null,
		?NodeMember $member = null,
		bool $shouldClearHRCacheImmediately = false,
	): void
	{
		if ($shouldClearHRCacheImmediately)
		{
			self::clearHRNodeMemberCache($member);
		}

		static $jobPrepared = [];

		if (isset($jobPrepared[(int)$node?->id][(int)$member?->id]))
		{
			return;
		}

		$jobPrepared[(int)$node?->id][(int)$member?->id] = true;

		if (self::$batchSharedCacheNodes !== null)
		{
			self::$batchSharedCacheNodes[(int)$node?->id] = $node;
			if ($member)
			{
				\Bitrix\Main\Application::getInstance()->addBackgroundJob(function (NodeMember $member) {
					self::clearMemberCache($member);
				}, [$member]);
			}
		}
		else
		{
			\Bitrix\Main\Application::getInstance()->addBackgroundJob(function ($node, $member) {
				self::clearHRNodeMemberCache($member);
				self::clearGlobalCache($node, $member);
			}, [$node, $member, $shouldClearHRCacheImmediately]);
		}

		static $tagGroupCache = [];
		$groupCacheKey = (int)($member?->entityId / TAGGED_user_card_size);

		if (isset($tagGroupCache[$groupCacheKey]))
		{
			return;
		}

		$tagGroupCache[$groupCacheKey] = true;

		\Bitrix\Main\Application::getInstance()->addBackgroundJob(
			function($groupCacheKey) {
				if (defined('BX_COMP_MANAGED_CACHE'))
				{
					$taggedCacheManager = Application::getInstance()->getTaggedCache();

					$taggedCacheManager->clearByTag("USER_CARD_" . $groupCacheKey);
				}
			},
			[$groupCacheKey],
		);
	}
}

<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Service;

use Bitrix\AiAssistant\RemoteMcp\Dto\McpServerDto;
use Bitrix\AiAssistant\RemoteMcp\Dto\McpUserAuthDto;
use Bitrix\AiAssistant\RemoteMcp\Enum\McpSourceType;
use Bitrix\AiAssistant\RemoteMcp\RemoteMcpFeature;
use Bitrix\Main\Engine\CurrentUser;

/**
 * Service for centralized permission checking in MCP system
 * Handles all access control logic for connections and servers
 */
class PermissionService
{
	/**
	 * Check if user can deactivate connection
	 *
	 * Regular users can only deactivate their own connections
	 * Administrators can deactivate any connections
	 *
	 * @param McpUserAuthDto $auth Authorization to check
	 * @param int $currentUserId Current user ID
	 * @param bool $isAdmin Whether current user is administrator
	 * @return bool
	 */
	public function canDeactivateConnection(
		?McpUserAuthDto $auth,
		int $currentUserId,
		bool $isAdmin,
	): bool
	{
		if (!$auth)
		{
			return false;
		}

		if (!$isAdmin)
		{
			return $auth->userId === $currentUserId;
		}

		return true;
	}

	/**
	 * Check if user can delete server
	 *
	 * System servers (sourceType = common) cannot be deleted by anyone
	 * Regular users can only delete their own servers
	 * Administrators can delete any servers except system servers
	 *
	 * @param McpServerDto $server Server to check
	 * @param int $currentUserId Current user ID
	 * @param bool $isAdmin Whether current user is administrator
	 * @return bool
	 */
	public function canDeleteServer(
		McpServerDto $server,
		int $currentUserId,
		bool $isAdmin,
	): bool
	{
		if ($server->sourceType === McpSourceType::Common)
		{
			return false;
		}

		if (!$isAdmin)
		{
			return $server->createdBy === $currentUserId;
		}

		return true;
	}

	/**
	 * Check if user can update server
	 *
	 * Only the owner or administrator can update a server
	 *
	 * @param McpServerDto $server Server to check
	 * @param int $currentUserId Current user ID
	 * @param bool $isAdmin Whether current user is administrator
	 * @return bool
	 */
	public function canUpdateServer(
		McpServerDto $server,
		int $currentUserId,
		bool $isAdmin,
	): bool
	{
		return $isAdmin || $server->createdBy === $currentUserId;
	}

	/**
	 * Available actions of a connection, lock included, in one call. Kept as the declared entry of
	 * the domain for a caller that has no lock of its own; the grid resolves the lock once per page
	 * and goes through the two methods below instead.
	 *
	 * The lock fields describe the way out of the lock as well: the client opens the slider by the
	 * code or by the feature promoter id, whichever came, and works out neither of them itself.
	 *
	 * @param McpUserAuthDto|null $auth Authorization to check
	 * @param int $currentUserId Current user ID
	 * @param bool $isAdmin Whether current user is administrator
	 * @return array{
	 *     canDeactivate: bool,
	 *     canEdit: bool,
	 *     canShare: bool,
	 *     isLocked: bool,
	 *     lockReason: string,
	 *     sliderCode: string|null,
	 *     sliderFeatureId: string|null,
	 * }
	 */
	public function getAvailableConnectionActions(
		?McpUserAuthDto $auth,
		int $currentUserId,
		bool $isAdmin,
	): array
	{
		return $this->getLockedConnectionActions()
			?? $this->getUnlockedConnectionActions($auth, $currentUserId, $isAdmin);
	}

	/**
	 * Actions of a connection on a portal where the feature is not locked. The lock is not asked
	 * here: the caller has already established that there is none, and a list that asks per row
	 * pays the whole regional verdict for every row of its page.
	 *
	 * @param McpUserAuthDto|null $auth Authorization to check
	 * @param int $currentUserId Current user ID
	 * @param bool $isAdmin Whether current user is administrator
	 * @return array{
	 *     canDeactivate: bool,
	 *     canEdit: bool,
	 *     canShare: bool,
	 *     isLocked: bool,
	 *     lockReason: string,
	 *     sliderCode: string|null,
	 *     sliderFeatureId: string|null,
	 * }
	 */
	public function getUnlockedConnectionActions(
		?McpUserAuthDto $auth,
		int $currentUserId,
		bool $isAdmin,
	): array
	{
		return [
			'canDeactivate' => $this->canDeactivateConnection($auth, $currentUserId, $isAdmin),
			'canEdit' => $this->canEditConnection($auth, $currentUserId, $isAdmin),
			'canShare' => $this->canShare($isAdmin),
			'isLocked' => false,
			'lockReason' => '',
			'sliderCode' => null,
			'sliderFeatureId' => null,
		];
	}

	/**
	 * Actions of a connection while the feature is locked, or null while it is not. The lock is a
	 * property of the portal and answers the same for every row, so a list asks once and reuses it.
	 *
	 * @return array{
	 *     canDeactivate: bool,
	 *     canEdit: bool,
	 *     canShare: bool,
	 *     isLocked: bool,
	 *     lockReason: string,
	 *     sliderCode: string|null,
	 *     sliderFeatureId: string|null,
	 * }|null
	 */
	public function getLockedConnectionActions(): ?array
	{
		$lock = RemoteMcpFeature::getInstance()->resolveLock();
		if ($lock === null)
		{
			return null;
		}

		return [
			'canDeactivate' => false,
			'canEdit' => false,
			'canShare' => false,
			'isLocked' => true,
			'lockReason' => $lock->reason->value,
			'sliderCode' => $lock->sliderCode,
			'sliderFeatureId' => $lock->sliderFeatureId,
		];
	}

	/**
	 * Administrators can edit any connection
	 * Managers can edit only their own connections
	 *
	 * @param McpUserAuthDto|null $auth Authorization to check
	 * @param int $currentUserId Current user ID
	 * @param bool $isAdmin Whether current user is administrator
	 * @return bool
	 */
	public function canEditConnection(
		?McpUserAuthDto $auth,
		int $currentUserId,
		bool $isAdmin,
	): bool
	{
		if ($isAdmin)
		{
			return true;
		}

		if (!$this->canManage($currentUserId, $isAdmin))
		{
			return false;
		}

		return $auth?->userId === $currentUserId;
	}

	public function canShare(bool $isAdmin): bool
	{
		if ($isAdmin)
		{
			return true;
		}

		$userId = (int)CurrentUser::get()->getId();

		return RemoteMcpFeature::getInstance()->isManager($userId);
	}

	public function canManage(int $userId, bool $isAdmin): bool
	{
		if ($isAdmin)
		{
			return true;
		}

		return RemoteMcpFeature::getInstance()->isManager($userId);
	}

	public function canCreateServer(int $userId, bool $isAdmin): bool
	{
		return $this->canManage($userId, $isAdmin);
	}

	public function canViewGrid(int $userId, bool $isAdmin): bool
	{
		return $this->canManage($userId, $isAdmin);
	}
}

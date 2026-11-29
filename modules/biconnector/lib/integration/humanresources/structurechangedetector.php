<?php

namespace Bitrix\BIConnector\Integration\HumanResources;

use Bitrix\HumanResources\Enum\EventName;
use Bitrix\HumanResources\Item\Node;
use Bitrix\HumanResources\Item\NodeMember;
use Bitrix\HumanResources\Service\Container;
use Bitrix\HumanResources\Type\MemberEntityType;
use Bitrix\HumanResources\Type\NodeEntityType;
use Bitrix\Main\Diag\LoggerFactory;
use Bitrix\Main\Event;
use Bitrix\Main\Loader;
use Throwable;

final class StructureChangeDetector
{
	private const DEPARTMENT_NODE_FIELDS = ['name', 'parentId'];

	private static array $isDepartmentByNodeId = [];

	public static function isStructureMemberEvent(Event $event): bool
	{
		try
		{
			if (!Loader::includeModule('humanresources'))
			{
				return false;
			}

			$member = $event->getParameter('member');
			if (!self::isUserMember($member))
			{
				return false;
			}

			if (
				self::isEventOf($event, EventName::OnMemberAdded)
				|| self::isEventOf($event, EventName::OnMemberDeleted)
			)
			{
				return self::isDepartmentNode($member->nodeId);
			}

			if (!self::isEventOf($event, EventName::OnMemberUpdated))
			{
				return false;
			}

			return self::isStructureMemberUpdate(
				$member,
				$event->getParameter('previousMember'),
				$event->getParameter('fields'),
			);
		}
		catch (Throwable $exception)
		{
			self::logFailure($exception);

			return false;
		}
	}

	public static function isStructureNodeEvent(Event $event): bool
	{
		try
		{
			if (!Loader::includeModule('humanresources'))
			{
				return false;
			}

			$node = $event->getParameter('node');
			if (
				!$node instanceof Node
				|| $node->type !== NodeEntityType::DEPARTMENT
				|| ($node->id ?? 0) <= 0
			)
			{
				return false;
			}

			if (self::isEventOf($event, EventName::OnNodeAdded) || self::isEventOf($event, EventName::OnNodeDeleted))
			{
				return true;
			}

			if (!self::isEventOf($event, EventName::OnNodeUpdated))
			{
				return false;
			}

			$fields = $event->getParameter('fields');

			return
				is_array($fields)
				&& !empty(array_intersect(self::DEPARTMENT_NODE_FIELDS, array_keys($fields)))
			;
		}
		catch (Throwable $exception)
		{
			self::logFailure($exception);

			return false;
		}
	}

	public static function isStructureUserUpdate(array $fields): bool
	{
		return array_key_exists('UF_DEPARTMENT', $fields) && !empty($fields['RESULT']);
	}

	private static function isStructureMemberUpdate(NodeMember $member, mixed $previousMember, mixed $fields): bool
	{
		$fields = is_array($fields) ? $fields : [];
		if (!$previousMember instanceof NodeMember)
		{
			return
				(in_array('nodeId', $fields, true) || in_array('role', $fields, true))
				&& self::isDepartmentNode($member->nodeId)
			;
		}

		if ($previousMember->nodeId !== $member->nodeId)
		{
			return self::isDepartmentNode($member->nodeId) || self::isDepartmentNode($previousMember->nodeId);
		}

		return
			in_array('role', $fields, true)
			&& self::isHeadChanged($previousMember, $member)
			&& self::isDepartmentNode($member->nodeId)
		;
	}

	private static function isEventOf(Event $event, EventName $eventName): bool
	{
		return strcasecmp((string)$event->getEventType(), $eventName->name) === 0;
	}

	private static function isUserMember(mixed $member): bool
	{
		return $member instanceof NodeMember && $member->entityType === MemberEntityType::USER;
	}

	private static function isHeadChanged(NodeMember $previousMember, NodeMember $member): bool
	{
		$previousRoleIds = self::roleIdsOf($previousMember);
		$roleIds = self::roleIdsOf($member);
		if ($previousRoleIds === [] || $roleIds === [])
		{
			return true;
		}

		$headRoleId = Container::getRoleHelperService()->getHeadRoleId();

		return in_array($headRoleId, $previousRoleIds, true) !== in_array($headRoleId, $roleIds, true);
	}

	private static function roleIdsOf(NodeMember $member): array
	{
		if ($member->role !== null)
		{
			return [$member->role];
		}

		$roleIds = [];
		foreach ($member->roles ?? [] as $roleId)
		{
			if ($roleId !== null && (int)$roleId !== 0)
			{
				$roleIds[] = (int)$roleId;
			}
		}

		return $roleIds;
	}

	private static function isDepartmentNode(?int $nodeId): bool
	{
		if ($nodeId === null || $nodeId <= 0)
		{
			return false;
		}

		if (!array_key_exists($nodeId, self::$isDepartmentByNodeId))
		{
			$node = Container::getNodeRepository()->getById($nodeId);
			self::$isDepartmentByNodeId[$nodeId] = $node?->type === NodeEntityType::DEPARTMENT;
		}

		return self::$isDepartmentByNodeId[$nodeId];
	}

	private static function logFailure(Throwable $exception): void
	{
		try
		{
			(new LoggerFactory())
				->createDefault()
				?->error('Structure change detection failed', [
					'error' => $exception->getMessage(),
				])
			;
		}
		catch (Throwable)
		{
		}
	}
}

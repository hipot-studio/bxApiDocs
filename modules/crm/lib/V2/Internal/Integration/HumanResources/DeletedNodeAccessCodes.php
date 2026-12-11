<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Integration\HumanResources;

use Bitrix\Crm\V2\Internal\Entity\SystemField\AccessCodePrefix;
use Bitrix\HumanResources\Item\Node;
use Bitrix\Main\Event;
use Bitrix\Main\Loader;

/**
 * The access codes a deleted node of the company structure used to be addressed by - everything a
 * setting of a system field could be holding about it.
 *
 * Nothing of the module leaves this class: a published event of it goes in, strings come out, so the
 * rest of CRM keeps knowing only the codes the platform stores.
 *
 * A node answers with more than one code, and every one of them has to go. The employees of a node
 * carry the recursive code of it along with the plain one, and which of the two a setting holds is a
 * choice made in the selector of addressees; a purge taking one of them would leave the field hidden
 * from everyone through the other.
 *
 * @internal
 */
final class DeletedNodeAccessCodes
{
	/**
	 * @return string[] the codes to purge, empty when the event carries no node of the module
	 */
	public function fromEvent(Event $event): array
	{
		if (!Loader::includeModule('humanresources'))
		{
			return [];
		}

		$node = $event->getParameter('node');
		if (!$node instanceof Node)
		{
			return [];
		}

		// The root of the structure is not addressed as a node: its recursive code is what the platform
		// means by "every employee", and purging it would narrow a field opened to the whole company down
		// to the addressees next to it. A node without a parent is the root, the same check the module
		// deletes a node by.
		if (!$node->parentId)
		{
			return [];
		}

		return array_merge($this->codesOfTheNode($node), $this->codesOfTheIntranetDepartment($node));
	}

	/**
	 * The pair of codes of the node itself. A department and a team are addressed by prefixes of their
	 * own, and a node of neither kind is addressed by no code a setting may hold.
	 *
	 * @return string[]
	 */
	private function codesOfTheNode(Node $node): array
	{
		$nodeId = (int)($node->id ?? 0);
		if ($nodeId <= 0)
		{
			return [];
		}

		if ($node->isDepartment())
		{
			return [
				AccessCodePrefix::STRUCTURE_DEPARTMENT->value . $nodeId,
				AccessCodePrefix::STRUCTURE_DEPARTMENT_RECURSIVE->value . $nodeId,
			];
		}

		if ($node->isTeam())
		{
			return [
				AccessCodePrefix::STRUCTURE_TEAM->value . $nodeId,
				AccessCodePrefix::STRUCTURE_TEAM_RECURSIVE->value . $nodeId,
			];
		}

		return [];
	}

	/**
	 * The code of the intranet department the node stands for, for a portal that has not moved to the
	 * new company structure: there a setting holds `DR<id>` of a department of the intranet, while the
	 * node mirroring it is what actually gets deleted, and it carries that department in its own code
	 * as `D<id>`.
	 *
	 * @return string[]
	 */
	private function codesOfTheIntranetDepartment(Node $node): array
	{
		$accessCode = (string)($node->accessCode ?? '');
		$departmentId = preg_match('/^D([0-9]+)$/D', $accessCode, $matches) === 1 ? (int)$matches[1] : 0;

		return $departmentId > 0
			? [AccessCodePrefix::INTRANET_DEPARTMENT_RECURSIVE->value . $departmentId]
			: []
		;
	}
}

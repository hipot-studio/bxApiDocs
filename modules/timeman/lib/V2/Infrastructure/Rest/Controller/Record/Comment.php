<?php

declare(strict_types=1);

namespace Bitrix\Timeman\V2\Infrastructure\Rest\Controller\Record;

use Bitrix\Rest\V3\Attribute\DtoType;
use Bitrix\Rest\V3\Controller\RestController;
use Bitrix\Rest\V3\Exception\AccessDeniedException;
use Bitrix\Rest\V3\Interaction\Response\ListResponse;
use Bitrix\Timeman\Security\UserPermissionsManager;
use Bitrix\Timeman\Service\DependencyManager;
use Bitrix\Timeman\V2\Infrastructure\Controller\ActionFilter\IntranetUserFilter;
use Bitrix\Timeman\V2\Infrastructure\Controller\ActionFilter\ToolEnabledFilter;
use Bitrix\Timeman\V2\Infrastructure\Rest\Dto\Mapping\CommentMapper;
use Bitrix\Timeman\V2\Infrastructure\Rest\Dto\RecordCommentDto;
use Bitrix\Timeman\V2\Infrastructure\Rest\Request\Record\CommentListRequest;
use Bitrix\Timeman\V2\Public\Provider\RecordCommentProvider;

#[DtoType(RecordCommentDto::class)]
final class Comment extends RestController
{
	private const PARENT_FIELD = 'recordId';

	protected function getDefaultPreFilters()
	{
		return [
			new ToolEnabledFilter(),
			...parent::getDefaultPreFilters(),
			new IntranetUserFilter(),
		];
	}

	public function listAction(
		CommentListRequest $request,
		RecordCommentProvider $provider,
		CommentMapper $mapper,
	): ListResponse
	{
		$query = $mapper->mapQuery($request, self::PARENT_FIELD);
		$this->checkReadAccess($query['ids'], $provider);

		$comments = $provider->getComments($query['ids'], $query['order'], $query['pager'], $query['fields']);

		return new ListResponse(
			$mapper->mapCollection($comments, RecordCommentDto::class, self::PARENT_FIELD, $request),
		);
	}

	protected function getAccessManager(): UserPermissionsManager
	{
		global $USER;

		if (!$USER instanceof \CUser)
		{
			throw new AccessDeniedException();
		}

		return DependencyManager::getInstance()->getUserPermissionsManager($USER);
	}

	/**
	 * Every record exists and its worktime is readable, the right the daily report page checks, or the whole request
	 * is refused: the answer does not tell a record that does not exist from a record of somebody else.
	 *
	 * @param list<int> $recordIds
	 */
	private function checkReadAccess(array $recordIds, RecordCommentProvider $provider): void
	{
		$ownerIds = $provider->getOwnerIds($recordIds);
		$accessManager = $this->getAccessManager();

		$readableOwnerIds = [];
		foreach ($recordIds as $recordId)
		{
			$ownerId = $ownerIds[$recordId] ?? null;
			if ($ownerId === null)
			{
				throw new AccessDeniedException();
			}

			if (isset($readableOwnerIds[$ownerId]))
			{
				continue;
			}

			if (!$accessManager->canReadWorktime($ownerId))
			{
				throw new AccessDeniedException();
			}

			$readableOwnerIds[$ownerId] = true;
		}
	}
}

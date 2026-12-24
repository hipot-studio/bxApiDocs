<?php

declare(strict_types=1);

namespace Bitrix\Timeman\V2\Infrastructure\Rest\Controller;

use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Rest\V3\Attribute\DtoType;
use Bitrix\Rest\V3\Controller\RestController;
use Bitrix\Rest\V3\Exception\AccessDeniedException;
use Bitrix\Rest\V3\Interaction\Response\ListResponse;
use Bitrix\Timeman\Security\UserPermissionsManager;
use Bitrix\Timeman\Service\DependencyManager;
use Bitrix\Timeman\V2\Infrastructure\Controller\ActionFilter\IntranetUserFilter;
use Bitrix\Timeman\V2\Infrastructure\Controller\ActionFilter\ToolEnabledFilter;
use Bitrix\Timeman\V2\Infrastructure\Rest\Dto\Mapping\RecordDtoMapper;
use Bitrix\Timeman\V2\Infrastructure\Rest\Dto\Mapping\RecordListRequestMapper;
use Bitrix\Timeman\V2\Infrastructure\Rest\Dto\RecordDto;
use Bitrix\Timeman\V2\Infrastructure\Rest\Request\Record\ListRequest;
use Bitrix\Timeman\V2\Internal\DI\Container;
use Bitrix\Timeman\V2\Internal\Integration\Intranet\UserChecker;
use Bitrix\Timeman\V2\Public\Dto\Record\RecordCollection;
use Bitrix\Timeman\V2\Public\Provider\Params\ListParams;
use Bitrix\Timeman\V2\Public\Provider\Params\Record\Filter;
use Bitrix\Timeman\V2\Public\Provider\RecordProvider;

#[DtoType(RecordDto::class)]
final class Record extends RestController
{
	protected int $userId = 0;

	protected function init(): void
	{
		$this->userId = (int)CurrentUser::get()->getId();

		parent::init();
	}

	protected function getDefaultPreFilters()
	{
		return [
			new ToolEnabledFilter(),
			...parent::getDefaultPreFilters(),
			new IntranetUserFilter(allowExtranet: true),
		];
	}

	public function listAction(
		ListRequest $request,
		RecordProvider $provider,
		RecordDtoMapper $mapper,
	): ListResponse
	{
		$listParams = RecordListRequestMapper::mapToListParams($request);
		$filter = $listParams->filter;
		if (!$filter instanceof Filter)
		{
			throw new AccessDeniedException();
		}

		$recordOwnerUserId = $filter->getUserId();
		if ($recordOwnerUserId === null)
		{
			throw new AccessDeniedException();
		}

		/** @var UserChecker $userChecker */
		$userChecker = Container::getInstance()->get(UserChecker::class);
		$isIntranet = $userChecker->isIntranet($this->userId);
		$isOwnRecord = $recordOwnerUserId === $this->userId;
		$canRead = $isIntranet
			? ($isOwnRecord || $this->getAccessManager()->canReadWorktime($recordOwnerUserId))
			: ($isOwnRecord && $userChecker->isExtranetGroupMember($this->userId));
		if (!$canRead)
		{
			throw new AccessDeniedException();
		}

		$records = $isIntranet
			? $provider->getRecords($listParams)
			: $this->getCurrentRecordForList($provider, $listParams, $filter);

		return new ListResponse($mapper->mapCollection($records, $request));
	}

	protected function getAccessManager(): UserPermissionsManager
	{
		return DependencyManager::getInstance()->getUserPermissionsManager($this->getUser());
	}

	private function getUser(): ?\CUser
	{
		global $USER;

		if ($USER instanceof \CUser)
		{
			return $USER;
		}

		return null;
	}

	private function getCurrentRecordForList(
		RecordProvider $provider,
		ListParams $listParams,
		Filter $filter,
	): RecordCollection
	{
		if ($listParams->getOffset() > 0)
		{
			return new RecordCollection();
		}

		$record = $provider->getCurrentRecord($this->userId, includeShift: false, includeSchedule: false);
		if ($record === null)
		{
			return new RecordCollection();
		}

		$filterGroup = $filter->getFilterGroup();
		if ($filterGroup !== null && !$filterGroup->matches($record->userId, $record->startTime))
		{
			return new RecordCollection();
		}

		return new RecordCollection($record);
	}
}

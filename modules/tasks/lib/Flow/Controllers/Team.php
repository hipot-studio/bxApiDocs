<?php

namespace Bitrix\Tasks\Flow\Controllers;

use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Engine\Response\Converter;
use Bitrix\Main\UI\PageNavigation;
use Bitrix\Tasks\Flow\Access\FlowAccessController;
use Bitrix\Tasks\Flow\Access\FlowAction;
use Bitrix\Tasks\Flow\Controllers\Dto\FlowDto;
use Bitrix\Tasks\Flow\Controllers\Trait\ControllerTrait;
use Bitrix\Tasks\Flow\Controllers\Trait\MessageTrait;
use Bitrix\Tasks\Flow\Controllers\Trait\UserTrait;
use Bitrix\Tasks\Flow\Integration\HumanResources\AccessCodeConverter;
use Bitrix\Tasks\Flow\Provider\FlowProvider;
use Bitrix\Tasks\Flow\Provider\FlowMemberFacade;
use Throwable;

class Team extends Controller
{
	use MessageTrait;
	use UserTrait;
	use ControllerTrait;

	private const MAX_PAGE_SIZE = 100;

	protected FlowProvider $provider;
	protected Converter $converter;
	protected FlowMemberFacade $memberFacade;
	protected int $userId;

	protected function init(): void
	{
		parent::init();

		$this->provider = new FlowProvider();
		$this->converter = new Converter(Converter::OUTPUT_JSON_FORMAT);
		$this->userId = (int)CurrentUser::get()->getId();
		$this->memberFacade = ServiceLocator::getInstance()->get('tasks.flow.member.facade');
	}

	/**
	 * @restMethod tasks.flow.team.list
	 *
	 * @param bool|int|string|null $withNavigation Untyped on purpose: the engine binder would cast 'false' to true.
	 */
	public function listAction(FlowDto $flowData, PageNavigation $pageNavigation, $withNavigation = false): ?array
	{
		$withNavigation = $this->isFlagEnabled($withNavigation);
		if (!FlowAccessController::can($this->userId, FlowAction::READ, $flowData->id))
		{
			return $this->buildErrorResponse($this->getAccessDeniedError());
		}

		try
		{
			if ($withNavigation)
			{
				$page = $pageNavigation->getCurrentPage();
				$pageSize = $pageNavigation->getLimit();
				$offset = $pageNavigation->getOffset();
				if (
					!is_int($page)
					|| $page < 1
					|| !is_int($pageSize)
					|| $pageSize < 1
					|| $pageSize > self::MAX_PAGE_SIZE
					|| !is_int($offset)
					|| $offset < 0
				)
				{
					return $this->buildErrorResponse($this->getUnknownError(__LINE__));
				}

				$teamPage = $this->memberFacade->getTeamAccessCodesPage($flowData->id, $offset, $pageSize);
				$teamAccessCodes = $teamPage['accessCodes'];
			}
			else
			{
				$teamAccessCodes = $this->memberFacade->getTeamAccessCodes(
					$flowData->id,
					$pageNavigation->getOffset(),
					$pageNavigation->getLimit(),
				);
			}

			$teamIds = (new AccessCodeConverter(...$teamAccessCodes))
				->getUserIds()
			;
		}
		catch (Throwable $e)
		{
			$this->log($e);

			return $this->buildErrorResponse($this->getUnknownError(__LINE__));
		}

		$team = empty($teamIds) ? [] : $this->getUsers(...$teamIds);
		$members = array_values($this->converter->process($team));
		if (!$withNavigation)
		{
			return $members;
		}

		return [
			'members' => $members,
			'navigation' => [
				'page' => $page,
				'pageSize' => $pageSize,
				'hasMore' => $teamPage['hasMore'],
				'nextPage' => $teamPage['hasMore'] ? $page + 1 : null,
			],
		];
	}

	private function isFlagEnabled(mixed $value): bool
	{
		return in_array($value, [true, 1, '1', 'true', 'Y'], true);
	}
}

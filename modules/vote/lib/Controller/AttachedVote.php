<?php

namespace Bitrix\Vote\Controller;

use Bitrix\Main\AccessDeniedException;
use Bitrix\Main\Engine\ActionFilter\CloseSession;
use Bitrix\Main\Engine\ActionFilter\Csrf;
use Bitrix\Main\Engine\AutoWire\ExactParameter;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Engine\Response\DataType\Page;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Request;
use Bitrix\Main\UI\PageNavigation;
use Bitrix\Vote\Attach;
use Bitrix\Vote\Attachment\ImMessageConnector;
use Bitrix\Vote\Integration\Im\PollStateService;
use Bitrix\Main\Result;
use Bitrix\Vote\Attachment\Manager;
use Bitrix\Vote\Controller\Filter\CheckAttachReadAccess;
use Bitrix\Vote\Controller\Filter\CheckAttachReadAccessWithSign;
use Bitrix\Vote\Model\Dto\AttachedVotePayload;
use Bitrix\Vote\Service\AttachedVoteBallotService;
use Bitrix\Vote\Service\AttachedVoteFrontendFormatService;
use Bitrix\Vote\Service\AuthorResultViewService;
use Bitrix\Vote\Integration\Pull\VoteChangesSender;
use Bitrix\Vote\Service\VotedCollectorService;
use Bitrix\Vote\Vote;

class AttachedVote extends Controller
{
	private const ENTITY_IDS_LIMIT = 50;
	private AttachedVoteFrontendFormatService $formatService;
	private VoteChangesSender $changesSender;

	public function __construct(Request $request = null)
	{
		$this->formatService = new AttachedVoteFrontendFormatService();
		$this->changesSender = new VoteChangesSender();
		parent::__construct($request);
	}

	public function configureActions(): array
	{
		return [
			'download' => [
				'-prefilters' => [
					Csrf::class,
					CheckAttachReadAccess::class,
				],
				'+prefilters' => [new CheckAttachReadAccessWithSign()],
			],
			'get' => [
				'-prefilters' => [CheckAttachReadAccess::class],
				'+prefilters' => [new CheckAttachReadAccessWithSign()],
			],
			'getAnswerVoted' => [
				'-prefilters' => [CheckAttachReadAccess::class],
				'+prefilters' => [new CheckAttachReadAccessWithSign()],
			],
			'getWithVoted' => [
				'-prefilters' => [CheckAttachReadAccess::class],
				'+prefilters' => [new CheckAttachReadAccessWithSign()],
			],
			'getOwnAnswers' => [
				'-prefilters' => [CheckAttachReadAccess::class],
				'+prefilters' => [new CheckAttachReadAccessWithSign()],
			],
		];
	}

	protected function getDefaultPreFilters(): array
	{
		return array_merge(
			parent::getDefaultPreFilters(),
			[
				new CloseSession(true),
				new CheckAttachReadAccess(),
			]
		);
	}

	public function getAutoWiredParameters(): array
	{
		return [
			new ExactParameter(
				AttachedVotePayload::class,
				'attachPayload',
				function(string $className, int $attachId): AttachedVotePayload
				{
					return AttachedVotePayload::makeByAttachId($attachId);
				},
			),
			new ExactParameter(
				AttachedVotePayload::class,
				'attachPayload',
				function(string $className, string $moduleId, string $entityType, int $entityId): AttachedVotePayload
				{
					return AttachedVotePayload::makeByEntityId($moduleId, $entityType, $entityId);
				}
			),
			new ExactParameter(
				AttachedVotePayload::class,
				'attachPayload',
				function(string $className, string $signedAttachId): AttachedVotePayload
				{
					return AttachedVotePayload::makeBySignedAttachId($signedAttachId);
				}
			)
		];
	}

	public function recordAuthorResultViewAction(AttachedVotePayload $attachPayload): array
	{
		(new AuthorResultViewService())->record($attachPayload->attach, $this->getUserId());

		return [];
	}

	public function getAction(AttachedVotePayload $attachPayload): array
	{
		$attach = $attachPayload->attach;
		$this->changesSender->addUserWatch($this->getUserId(), $attach->getVoteId());

		return [
			'attach' => $this->formatService->format($attach, $this->getUserId()),
		];
	}

	public function voteAction(
		AttachedVotePayload $attachPayload,
		array $ballot,
		string $actionUuid = '',
		array $message = [],
		?int $expectedCycleVersion = null,
	): array
	{
		if (!$this->isOwnAnswerMessageValid($message))
		{
			$this->addError(
				new Error(Loc::getMessage('VOTE_CONTROLLER_ATTACH_VOTE_DEFAULT_ERROR'), 'OWN_ANSWER_INVALID')
			);

			return [];
		}

		$attach = $attachPayload->attach;
		if (!$this->validateCycleVersion($attach, $expectedCycleVersion))
		{
			return [];
		}

		$result = (new AttachedVoteBallotService())->vote($attach, $ballot, $message, $actionUuid, $expectedCycleVersion);
		if ($result->isSuccess())
		{
			return [
				'attach' => $result->getData()['snapshot'] ?? $this->formatService->format($attach, $this->getUserId()),
			];
		}

		$errors = $result->getErrors()
			? $result->getErrors()
			: [new Error('VOTE_CONTROLLER_ATTACH_VOTE_DEFAULT_ERROR')]
		;
		$this->addErrors($errors);

		return [];
	}

	public function stopAction(
		AttachedVotePayload $attachPayload,
		string $actionUuid = '',
		?string $operationId = null,
		?int $expectedCycleVersion = null,
	): array
	{
		$attach = $attachPayload->attach;
		if (!$this->validateCycleVersion($attach, $expectedCycleVersion))
		{
			return [];
		}

		if ($this->isLifecycleTransition($attach, $operationId, $expectedCycleVersion)
			&& !$attach->canEdit($this->getUserId()))
		{
			$this->addErrors(PollStateService::error('ACCESS_DENIED')->getErrors());

			return [];
		}
		$this->throwAccessDeniedIfNotAbleToEdit($attach);
		$result = $attach->stopWithLifecycle($actionUuid, $operationId, $expectedCycleVersion);
		if ($result instanceof Result)
		{
			if (!$result->isSuccess())
			{
				$this->addErrors($result->getErrors());

				return [];
			}

			return $result->getData();
		}
		if (!$attach->getConnector() instanceof ImMessageConnector)
		{
			return [];
		}

		return [
			'isStoppedByDeadline' => Vote::isStoppedByDeadlineById($attach->getVoteId()),
			'attach' => $this->formatService->format($attach, $this->getUserId()),
		];
	}

	public function resumeAction(
		AttachedVotePayload $attachPayload,
		string $actionUuid = '',
		?string $deadline = null,
		?string $operationId = null,
		?int $expectedCycleVersion = null,
	): array
	{
		$attach = $attachPayload->attach;
		if (!$this->validateCycleVersion($attach, $expectedCycleVersion))
		{
			return [];
		}

		if ($this->isLifecycleTransition($attach, $operationId, $expectedCycleVersion, $deadline)
			&& !$attach->canEdit($this->getUserId()))
		{
			$this->addErrors(PollStateService::error('ACCESS_DENIED')->getErrors());

			return [];
		}
		$this->throwAccessDeniedIfNotAbleToEdit($attach);
		$result = $attach->resumeWithLifecycle($actionUuid, $deadline, $operationId, $expectedCycleVersion);
		if ($result instanceof Result)
		{
			if (!$result->isSuccess())
			{
				$this->addErrors($result->getErrors());

				return [];
			}

			return $result->getData();
		}

		return $attach->getConnector() instanceof ImMessageConnector
			? ['attach' => $this->formatService->format($attach, $this->getUserId())]
			: [];
	}

	public function getAnswerVotedAction(
		AttachedVotePayload $attachPayload,
		int $answerId,
		PageNavigation $pageNavigation,
		bool $userForMobileFormat = false,
	): Page
	{
		$attach = $attachPayload->attach;
		$this->throwAccessDeniedIfAnswerNotBelongsAttachedVote($attach, $answerId);

		$votedService = new VotedCollectorService($userForMobileFormat);
		$votedUserPage = $votedService->getByAnswerId(
			$attach,
			$answerId,
			$pageNavigation->getPageSize(),
			$pageNavigation->getCurrentPage(),
		);

		return new Page('items', $votedUserPage->items, $votedUserPage->totalCount);
	}

	public function getOwnAnswersAction(AttachedVotePayload $attachPayload, int $afterId = 0): array
	{
		$attach = $attachPayload->attach;
		$ownAnswerId = (int)$attach->getOwnAnswerId();
		if ($ownAnswerId <= 0)
		{
			$this->addError(
				new Error(Loc::getMessage('VOTE_CONTROLLER_OWN_ANSWERS_NOT_AVAILABLE'), 'OWN_ANSWERS_NOT_AVAILABLE')
			);

			return [];
		}

		if (!$attach->canReadResult($this->getUserId())->isSuccess())
		{
			$this->addError(
				new Error(Loc::getMessage('VOTE_CONTROLLER_OWN_ANSWERS_ACCESS_DENIED'), 'OWN_ANSWERS_ACCESS_DENIED')
			);

			return [];
		}

		return (new VotedCollectorService())->getOwnAnswerPage($attach, $ownAnswerId, max($afterId, 0));
	}

	public function recallAction(
		AttachedVotePayload $attachPayload,
		string $actionUuid = '',
		?int $expectedCycleVersion = null,
	): array
	{
		$attach = $attachPayload->attach;
		if (!$this->validateCycleVersion($attach, $expectedCycleVersion))
		{
			return [];
		}

		if (!$attach->canRead($this->getUserId()))
		{
			$this->addError(new Error('Attach read access denied', 'ATTACH_READ_ACCESS_DENIED'));

			return [];
		}

		$result = $attach->recallWithCycle($this->getUserId(), $actionUuid, $expectedCycleVersion);
		if ($result->isSuccess())
		{
			return [
				'attach' => $result->getData()['snapshot'] ?? $this->formatService->format($attach, $this->getUserId()),
			];
		}

		$this->addErrors($result->getErrors());

		return [];
	}

	public function downloadAction(AttachedVotePayload $attachPayload): void
	{
		$attach = $attachPayload->attach;
		$ownAnswerId = (int)$attach->getOwnAnswerId();
		$attach->exportExcel(
			$ownAnswerId,
			$ownAnswerId > 0 && $attach->canReadResult($this->getUserId())->isSuccess(),
		);
	}

	public function getWithVotedAction(
		AttachedVotePayload $attachPayload,
		int $pageSize = 10,
		bool $userForMobileFormat = false,
	): array
	{
		$attach = $attachPayload->attach;
		$votedService = new VotedCollectorService($userForMobileFormat);
		$this->changesSender->addUserWatch($this->getUserId(), $attach->getVoteId());

		return [
			'attach' => $this->formatService->format($attach, $this->getUserId()),
			'voted' => $votedService->getByAttach($attach, $pageSize),
		];
	}

	public function getManyAction(string $moduleId, string $entityType, array $entityIds): array
	{
		$entityIds = array_filter(array_map(fn($value) => (int)$value, $entityIds));
		if (count($entityIds) > self::ENTITY_IDS_LIMIT)
		{
			$this->addError(new Error('Too many entity ids'));

			return [];
		}

		$userId = $this->getUserId();
		$attaches = [];
		foreach ($entityIds as $entityId)
		{
			$attach = Manager::loadFirstFromEntity($moduleId, $entityType, $entityId);
			if (!$attach)
			{
				$this->addError(new Error("Attach with entityId $entityId not found "));

				return [];
			}

			if (!$attach->canRead($userId))
			{
				$this->addError(new Error("Attach with entityId $entityId read access denied"));

				return [];
			}

			$attaches[] = $attach;
			$this->changesSender->addUserWatch($this->getUserId(), $attach->getVoteId());
		}

		return [
			'items' => $this->formatService->formatMany($attaches, $userId),
		];
	}

	/**
	 * The texts come as {questionId: {answerId: string}}.
	 */
	private function isOwnAnswerMessageValid(array $message): bool
	{
		foreach ($message as $texts)
		{
			if (!is_array($texts))
			{
				return false;
			}

			foreach ($texts as $text)
			{
				if (!is_string($text))
				{
					return false;
				}
			}
		}

		return true;
	}

	private function validateCycleVersion(Attach $attach, ?int $cycleVersion): bool
	{
		if (!$attach->getConnector() instanceof ImMessageConnector)
		{
			return true;
		}
		$raw = $this->getRequest()->get('expectedCycleVersion');
		if (($cycleVersion !== null && $cycleVersion < 0)
			|| ($raw !== null && (!is_int($raw) && !is_string($raw)
				|| preg_match('/^[0-9]+$/D', (string)$raw) !== 1)))
		{
			$this->addErrors(PollStateService::error('POLL_OPERATION_INVALID')->getErrors());

			return false;
		}

		return true;
	}

	/**
	 * A chat poll answers a refused transition with the lifecycle error while the flag is on or the request carries
	 * a token of its protocol; otherwise the legacy access exception is thrown, as before.
	 */
	private function isLifecycleTransition(
		Attach $attach,
		?string $operationId,
		?int $expectedCycleVersion,
		?string $deadline = null,
	): bool
	{
		return $attach->getConnector() instanceof ImMessageConnector
			&& (
				PollStateService::isEnabled()
				|| $operationId !== null
				|| $expectedCycleVersion !== null
				|| $deadline !== null
			)
		;
	}

	private function throwAccessDeniedIfNotAbleToEdit(Attach $attach): void
	{
		if (!$attach->canEdit($this->getUserId()))
		{
			throw new AccessDeniedException();
		}
	}

	private function getUserId(): int
	{
		return (int)$this->getCurrentUser()?->getId();
	}

	private function throwAccessDeniedIfAnswerNotBelongsAttachedVote(Attach $attach, int $answerId): void
	{
		if (!$this->isAnswerBelongsToAttachedVote($attach, $answerId))
		{
			throw new AccessDeniedException();
		}
	}

	private function isAnswerBelongsToAttachedVote(Attach $attach, int $answerId): bool
	{
		foreach ($attach["QUESTIONS"] ?? [] as $question)
		{
			if (array_key_exists($answerId, $question["ANSWERS"]))
			{
				return true;
			}
		}

		return false;
	}

	protected function writeToLogException(\Throwable $e): void
	{
		if ($e instanceof AccessDeniedException)
		{
			return; // do not write to error log access denied errors
		}

		parent::writeToLogException($e);
	}
}

<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Infrastructure\Controller\Integration\AiAgent;

use Bitrix\Bizproc\Api\Enum\ErrorMessage;
use Bitrix\Bizproc\Infrastructure\Controller\Integration\AiAgent\Request\AgentMemberRequest;
use Bitrix\Bizproc\Infrastructure\Controller\Integration\AiAgent\Request\AgentMembersRequest;
use Bitrix\Bizproc\Infrastructure\Controller\Integration\AiAgent\Request\AgentTemplateRequest;
use Bitrix\Bizproc\Integration\Im\AgentAccessRequestNotification;
use Bitrix\Bizproc\Internal\AiAgent\Access\Dto\AccessState;
use Bitrix\Bizproc\Internal\AiAgent\Access\Dto\MemberDto;
use Bitrix\Bizproc\Internal\AiAgent\Access\Service\AgentAudienceService;
use Bitrix\Bizproc\Internal\AiAgent\Access\Service\MembershipMutationLock;
use Bitrix\Bizproc\Internal\AiAgent\Access\Service\MembershipService;
use Bitrix\Bizproc\Internal\Repository\AiAgent\AgentMembershipRepository;
use Bitrix\Bizproc\Internal\Repository\AiAgent\AgentMembershipRepositoryInterface;
use Bitrix\Bizproc\Internal\Container;
use Bitrix\Bizproc\Internal\Service\Feature\AiAgentsFeature;
use Bitrix\Bizproc\Internal\Service\Feature\BaseFeature;
use Bitrix\Bizproc\Public\Provider\WorkflowTemplate\AiAgentMembershipProvider;
use Bitrix\Bizproc\Public\Provider\WorkflowTemplate\AiAgentProvider;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\ActionFilter\HttpMethod;
use Bitrix\Main\Engine\AutoWire\ExactParameter;
use Bitrix\Main\FileTable;
use Bitrix\Main\Request;
use Bitrix\Main\Result;
use Bitrix\Main\UserTable;
use Bitrix\Main\Validation\ValidationService;
use Bitrix\Main\Web\Uri;
use CBPWorkflowTemplateUser;

/**
 * The composition of a launched AI agent copy: who takes part in it, whom the owner lists and who leaves.
 *
 * The two halves of the controller stand on two different predicates on purpose. Reading and writing the
 * composition belong to whoever disposes of the copy - the owner and an administrator - and that is the very
 * predicate the wizard of settings stands on, which is where the composition is shown. The leave asks one
 * thing instead: whether the caller takes part in this very agent. The predicate of disposal deliberately
 * does not stand on that path - a member would never pass his own leave through it, and the row of the list
 * is the only surface a member has.
 *
 * A member reads the composition narrowed down to himself and the owner: he has to see whom to ask and whom
 * he joined, and the rest of the people of a foreign agent are none of his business.
 */
class Membership extends BaseController
{
	private readonly MembershipService $membershipService;
	private readonly AiAgentMembershipProvider $membershipProvider;
	private readonly AgentMembershipRepositoryInterface $members;
	private readonly AgentAudienceService $agentAudienceService;
	private readonly AiAgentProvider $aiAgentProvider;
	private readonly AgentAccessRequestNotification $notification;
	private readonly BaseFeature $aiAgentsFeature;
	private readonly ValidationService $validationService;

	public function __construct(
		?Request $request = null,
		?BaseFeature $aiAgentsFeature = null,
		?MembershipService $membershipService = null,
		?AiAgentMembershipProvider $membershipProvider = null,
		?AgentAudienceService $agentAudienceService = null,
		?AgentMembershipRepositoryInterface $members = null,
		?AiAgentProvider $aiAgentProvider = null,
		?AgentAccessRequestNotification $notification = null,
	)
	{
		parent::__construct($request);

		$this->members = $members ?? Container::getAgentMembershipRepository() ?? new AgentMembershipRepository();
		$this->membershipService = $membershipService ?? new MembershipService($this->members);
		$this->membershipProvider = $membershipProvider ?? new AiAgentMembershipProvider($this->members);
		$this->agentAudienceService = $agentAudienceService ?? new AgentAudienceService();
		$this->aiAgentProvider = $aiAgentProvider ?? ServiceLocator::getInstance()->get(AiAgentProvider::class);
		$this->notification = $notification ?? new AgentAccessRequestNotification();
		$this->aiAgentsFeature = $aiAgentsFeature ?? ServiceLocator::getInstance()->get(AiAgentsFeature::class);
		$this->validationService = ServiceLocator::getInstance()->get('main.validation.service');
	}

	/**
	 * Every action that changes the composition is restricted to POST, so GET is rejected; the framework
	 * defaults for authentication and CSRF stay. Reading the composition changes nothing and keeps the
	 * defaults untouched.
	 */
	public function configureActions()
	{
		return [
			'leave' => [
				'+prefilters' => [
					new HttpMethod([HttpMethod::METHOD_POST]),
				],
			],
			'add' => [
				'+prefilters' => [
					new HttpMethod([HttpMethod::METHOD_POST]),
				],
			],
			'remove' => [
				'+prefilters' => [
					new HttpMethod([HttpMethod::METHOD_POST]),
				],
			],
		];
	}

	public function getAutoWiredParameters(): array
	{
		return [
			new ExactParameter(
				AgentTemplateRequest::class,
				'agentRequest',
				// The binder maps the parameter of the closure to the one of the request by its name, so the
				// id arrives the standard way instead of being read out of the request by hand.
				fn($className, ?int $templateId = null) => AgentTemplateRequest::fromRequest($templateId),
			),
			new ExactParameter(
				AgentMembersRequest::class,
				'membersRequest',
				fn($className, ?int $templateId = null, ?array $userIds = null)
					=> AgentMembersRequest::fromRequest($templateId, $userIds),
			),
			new ExactParameter(
				AgentMemberRequest::class,
				'memberRequest',
				fn($className, ?int $templateId = null, ?int $userId = null)
					=> AgentMemberRequest::fromRequest($templateId, $userId),
			),
		];
	}

	/**
	 * The composition of the copy, as the reader is allowed to see it (API C3).
	 *
	 * `canManage` is the answer for the whole list and not for a person of it: the wizard draws the add and
	 * the exclusion by it. A member reads the list narrowed down to himself and the owner and gets
	 * `canManage: false`; a stranger gets a refusal, and the refusal reveals neither the composition nor
	 * its size.
	 *
	 * The right is asked before the copy is read, so an id that names no launched copy and a copy of
	 * somebody else answer the same refusal: asking about an arbitrary id must not tell whether a launched
	 * agent stands behind it.
	 *
	 * @return array{members?: list<array>, canManage?: bool}
	 */
	public function listAction(AgentTemplateRequest $agentRequest): array
	{
		if (!$this->isRequestValid($agentRequest) || !$this->isFeatureAvailable())
		{
			return [];
		}

		$currentUserId = $this->getCurrentUserId();
		$canManage = $this->canManageComposition($agentRequest->templateId);

		if (!$canManage && !$this->membershipProvider->isAgentMember($agentRequest->templateId, $currentUserId))
		{
			$this->addError(ErrorMessage::ACCESS_DENIED->getCodedError());

			return [];
		}

		// The reader passed, so the copy is his or he takes part in it; a copy with no owner left is one
		// that stopped being a launched one in the meantime.
		$ownerId = $this->aiAgentProvider->getLaunchedCopyOwner($agentRequest->templateId);
		if ($ownerId === null)
		{
			$this->addError(ErrorMessage::AI_AGENT_ACCESS_TEMPLATE_STALE->getCodedError());

			return [];
		}

		$memberIds = $canManage
			? $this->members->getMemberIds($agentRequest->templateId)
			: [$currentUserId]
		;

		return [
			'members' => $this->buildComposition($ownerId, $memberIds),
			'canManage' => $canManage,
		];
	}

	/**
	 * Lists the people the owner chose in the composition of the copy (API C3).
	 *
	 * An agent with nothing to address takes no members: the value of a new member would have nowhere to go,
	 * so the add is refused by its own code instead of reporting a success that changes nothing. Everybody
	 * who ends up listed learns it from a notification - nobody is signed up for a foreign agent silently.
	 *
	 * The right of disposal is asked twice on purpose. The first answer spares a stranger the lock of the
	 * composition; the one that decides is taken under that lock, because the copy changes hands under it as
	 * well, and a transfer that went through while the caller waited leaves him disposing of nothing.
	 *
	 * @return array{members?: list<array>, canManage?: bool} the composition the copy ends up with
	 */
	public function addAction(AgentMembersRequest $membersRequest): array
	{
		if (!$this->isRequestValid($membersRequest) || !$this->isFeatureAvailable())
		{
			return [];
		}

		if (!$this->canManageComposition($membersRequest->templateId))
		{
			$this->addError(ErrorMessage::ACCESS_DENIED->getCodedError());

			return [];
		}

		// A zero reaches the action as the mark of a parameter that was no id at all; such a selection is
		// refused whole, because a silently shortened one is not the selection the person made.
		foreach ($membersRequest->userIds as $userId)
		{
			if ($userId <= 0)
			{
				$this->addError(ErrorMessage::AI_AGENT_ACCESS_USER_UNAVAILABLE->getCodedError());

				return [];
			}
		}

		if (!$this->agentAudienceService->acceptsMembers($membersRequest->templateId))
		{
			$this->addError(ErrorMessage::AI_AGENT_ACCESS_NO_AUDIENCE->getCodedError());

			return [];
		}

		$currentUserId = $this->getCurrentUserId();

		$result = MembershipMutationLock::run(
			$membersRequest->templateId,
			fn (): Result => $this->addUnderLock(
				$membersRequest->templateId,
				$membersRequest->userIds,
				$currentUserId,
			),
		);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return [];
		}

		// Outside the lock: a notification is nothing the composition waits for, and the messenger is slow.
		$this->notifyAddedMembers(
			$membersRequest->templateId,
			(array)($result->getData()['userIds'] ?? []),
			$currentUserId,
		);

		return $this->describeComposition($membersRequest->templateId);
	}

	/**
	 * @param list<int> $userIds
	 */
	private function addUnderLock(int $templateId, array $userIds, int $actorId): Result
	{
		if (!$this->canManageComposition($templateId))
		{
			return (new Result())->addError(ErrorMessage::ACCESS_DENIED->getCodedError());
		}

		return $this->membershipService->add($templateId, $userIds, $actorId);
	}

	/**
	 * Takes the member out of the composition at the request of the owner (API C3).
	 *
	 * The owner himself is no member - no row of the composition stands behind him - so an attempt to
	 * exclude him is refused the same way an attempt to exclude a stranger is.
	 *
	 * The right of disposal is asked again under the lock of the composition, for the reason the add names.
	 *
	 * @return array{members?: list<array>, canManage?: bool} the composition the copy ends up with
	 */
	public function removeAction(AgentMemberRequest $memberRequest): array
	{
		if (!$this->isRequestValid($memberRequest) || !$this->isFeatureAvailable())
		{
			return [];
		}

		if (!$this->canManageComposition($memberRequest->templateId))
		{
			$this->addError(ErrorMessage::ACCESS_DENIED->getCodedError());

			return [];
		}

		$currentUserId = $this->getCurrentUserId();

		$result = MembershipMutationLock::run(
			$memberRequest->templateId,
			fn (): Result => $this->removeUnderLock(
				$memberRequest->templateId,
				$memberRequest->userId,
				$currentUserId,
			),
		);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return [];
		}

		return $this->describeComposition($memberRequest->templateId);
	}

	private function removeUnderLock(int $templateId, int $userId, int $actorId): Result
	{
		if (!$this->canManageComposition($templateId))
		{
			return (new Result())->addError(ErrorMessage::ACCESS_DENIED->getCodedError());
		}

		return $this->membershipService->remove($templateId, $userId, $actorId);
	}

	/**
	 * The member leaves the composition of the agent.
	 *
	 * The answer is the state the row goes to, counted by the same resolver the pass of the list uses: an
	 * agent with nothing to address takes no new request, so the row shows no button instead of offering
	 * one that would be refused.
	 *
	 * @return array{accessState?: string} the state the row goes to; empty on any refusal
	 */
	public function leaveAction(AgentTemplateRequest $agentRequest): array
	{
		if (!$this->isRequestValid($agentRequest) || !$this->isFeatureAvailable())
		{
			return [];
		}

		$currentUserId = $this->getCurrentUserId();

		// The only question of this path: does the caller take part in this agent.
		if (!$this->membershipProvider->isAgentMember($agentRequest->templateId, $currentUserId))
		{
			$this->addError(ErrorMessage::AI_AGENT_ACCESS_USER_UNAVAILABLE->getCodedError());

			return [];
		}

		$result = $this->membershipService->leave($agentRequest->templateId, $currentUserId);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return [];
		}

		// The membership is over and the pair is free, so what is left to ask about is the audience.
		$state = AccessState::resolve(
			isForeignLaunchedCopy: true,
			hasAudience: $this->agentAudienceService->acceptsMembers($agentRequest->templateId),
			isMember: false,
			requestStatus: null,
		);

		return ['accessState' => $state->value];
	}

	/**
	 * The composition after a write of the owner. The right is not asked a second time: the write has just
	 * passed it, and only a holder of it reaches this point.
	 *
	 * @return array{members: list<array>, canManage: bool}
	 */
	private function describeComposition(int $templateId): array
	{
		return [
			'members' => $this->buildComposition(
				$this->aiAgentProvider->getLaunchedCopyOwner($templateId) ?? 0,
				$this->members->getMemberIds($templateId),
			),
			'canManage' => true,
		];
	}

	/**
	 * The owner first and the members after him, each of them once: an owner listed in the composition by an
	 * earlier transfer must not travel twice.
	 *
	 * @param list<int> $memberIds
	 * @return list<array>
	 */
	private function buildComposition(int $ownerId, array $memberIds): array
	{
		$ids = [];
		foreach (array_merge([$ownerId], $memberIds) as $userId)
		{
			$userId = (int)$userId;
			if ($userId > 0)
			{
				$ids[$userId] = $userId;
			}
		}

		$people = $this->loadPeople(array_values($ids));
		$photos = $this->loadPhotoFiles($people);

		$composition = [];
		foreach ($ids as $userId)
		{
			$person = $people[$userId] ?? null;
			if ($person === null)
			{
				continue;
			}

			$composition[] = (new MemberDto(
				id: $userId,
				fullName: (string)\CUser::FormatName(\CSite::GetNameFormat(), $person, true, false),
				photoUrl: $this->resolvePhotoUrl($person, $photos),
				isOwner: $userId === $ownerId,
			))->toArray();
		}

		return $composition;
	}

	/**
	 * The files of the avatars of the whole composition in one query, beside the people themselves: the
	 * wizard used to ask the registry of files once per member with a photo, and the opening of a wizard
	 * must not cost queries by the size of the composition.
	 *
	 * An avatar is an ordinary file of the portal, so the row of b_file is the whole answer and the address
	 * is computed from it the way the kernel computes it. Versions of a file are not asked for: a user
	 * photo is never one.
	 *
	 * @param array<int, array> $people
	 * @return array<int, array> file id => file, the address included
	 */
	private function loadPhotoFiles(array $people): array
	{
		$photoIds = [];
		foreach ($people as $person)
		{
			$photoId = (int)($person['PERSONAL_PHOTO'] ?? 0);
			if ($photoId > 0)
			{
				$photoIds[$photoId] = $photoId;
			}
		}

		if ($photoIds === [])
		{
			return [];
		}

		$files = [];
		$rows = FileTable::query()
			->setSelect(['*'])
			->whereIn('ID', array_values($photoIds))
			->fetchAll()
		;
		foreach ($rows as $row)
		{
			$row['SRC'] = \CFile::GetFileSRC($row);
			$files[(int)$row['ID']] = $row;
		}

		return $files;
	}

	/**
	 * @param list<int> $userIds
	 * @return array<int, array>
	 */
	private function loadPeople(array $userIds): array
	{
		if ($userIds === [])
		{
			return [];
		}

		$people = [];
		$rows = UserTable::getList([
			'select' => ['ID', 'LOGIN', 'NAME', 'LAST_NAME', 'SECOND_NAME', 'TITLE', 'PERSONAL_PHOTO'],
			'filter' => ['@ID' => $userIds],
		]);

		while ($row = $rows->fetch())
		{
			$people[(int)$row['ID']] = $row;
		}

		return $people;
	}

	/**
	 * The avatar of the person at the size the composition is drawn at. An empty answer is a person without a
	 * photo, and the wizard puts its own placeholder in its place.
	 *
	 * @param array<int, array> $photos the files of the whole composition, read in one pass
	 */
	private function resolvePhotoUrl(array $person, array $photos): string
	{
		$photoId = (int)($person['PERSONAL_PHOTO'] ?? 0);
		$file = $photos[$photoId] ?? null;
		if (!is_array($file) || $file === [])
		{
			return '';
		}

		$resized = \CFile::resizeImageGet(
			$file,
			['width' => 100, 'height' => 100],
			BX_RESIZE_IMAGE_PROPORTIONAL,
			false,
		);

		return isset($resized['src']) ? Uri::urnEncode((string)$resized['src']) : '';
	}

	/**
	 * @param array<int, int|string> $userIds
	 */
	private function notifyAddedMembers(int $templateId, array $userIds, int $actorId): void
	{
		// The messenger is asked once per operation and not once per recipient.
		if ($userIds === [] || !$this->notification->isAvailable())
		{
			return;
		}

		$this->notification->notifyAddedMembers($templateId, $userIds, $actorId);
	}

	/**
	 * The right to dispose of the copy, the very one the wizard of settings stands on. The composition lives
	 * in that wizard, so it is read and written by exactly those who may open it.
	 */
	private function canManageComposition(int $templateId): bool
	{
		$currentUser = new CBPWorkflowTemplateUser(CBPWorkflowTemplateUser::CurrentUser);

		return $this->aiAgentProvider->canManageLaunchedTemplate(
			$templateId,
			(int)$currentUser->getId(),
			$currentUser->isAdmin(),
		);
	}

	private function getCurrentUserId(): int
	{
		return (int)(new CBPWorkflowTemplateUser(CBPWorkflowTemplateUser::CurrentUser))->getId();
	}

	private function isRequestValid(object $request): bool
	{
		$validation = $this->validationService->validate($request);
		if ($validation->isSuccess())
		{
			return true;
		}

		$this->addErrors($validation->getErrors());

		return false;
	}

	private function isFeatureAvailable(): bool
	{
		if ($this->aiAgentsFeature->isAvailable())
		{
			return true;
		}

		$this->addError($this->aiAgentsFeature->makeUnavailableByTariffError());

		return false;
	}
}

<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\AiAgent\Access\EventHandler;

use Bitrix\Bizproc\Api\Enum\ErrorMessage;
use Bitrix\Bizproc\Integration\Im\AgentAccessRequestNotification;
use Bitrix\Bizproc\Internal\AiAgent\Access\Service\AccessRequestService;
use Bitrix\Bizproc\Internal\Repository\WorkflowTemplate\AiAgentRepository;
use Bitrix\Bizproc\Public\Provider\WorkflowTemplate\AiAgentProvider;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Localization\Loc;


/**
 * The decision of the owner taken by the buttons of the notification.
 *
 * The messenger calls the handlers of a confirmation with four arguments and only while the notification
 * carries a tag, so the tag is the whole of what the decision arrives with: the id of the request is read
 * back out of it and everything else - the agent, the requester, the state of the request - comes from the
 * stored request.
 *
 * What leaves the handler is the text of the outcome for the feed. An empty string means the notification
 * is not ours: the messenger then falls back to its own "you have chosen" line, which is exactly right for
 * a notification of another module.
 *
 * The press itself removes the notification ({@see \CIMNotify::Confirm}), so nothing is revoked here. A
 * decision taken anywhere else revokes it through {@see AgentAccessRequestNotification::revoke()}.
 */
class AccessRequestConfirmHandler
{
	private readonly AccessRequestService $requests;

	public function __construct(?AccessRequestService $requests = null)
	{
		$this->requests = $requests ?? new AccessRequestService();
	}

	/**
	 * @param array $fields fields of the notification; RELATION_USER_ID is the person who pressed
	 * @return string|array the text of the outcome, empty when the notification belongs to somebody else
	 */
	public static function onBeforeConfirmNotify(
		string $module,
		string $tag,
		string $value,
		array $fields,
	): string|array
	{
		return (new self())->decide($module, $tag, $value, $fields);
	}

	public static function onAfterConfirmNotify(
		string $module,
		string $tag,
		string $value,
		array $fields,
		array $messages,
	): void
	{
		(new self())->restore($module, $tag);
	}

	public function restore(string $module, string $tag): void
	{
		if ($module !== AgentAccessRequestNotification::NOTIFY_MODULE)
		{
			return;
		}

		$requestId = AgentAccessRequestNotification::requestIdFromTag($tag);
		if ($requestId !== null)
		{
			$this->requests->restorePendingNotification($requestId);
		}
	}

	public function decide(string $module, string $tag, string $value, array $fields): string|array
	{
		if ($module !== AgentAccessRequestNotification::NOTIFY_MODULE)
		{
			return '';
		}

		$requestId = AgentAccessRequestNotification::requestIdFromTag($tag);
		if ($requestId === null)
		{
			return '';
		}

		Loc::loadMessages(__FILE__);

		$request = $this->requests->findById($requestId);
		if ($request === null)
		{
			return '';
		}

		$deciderId = (int)($fields['RELATION_USER_ID'] ?? 0);
		if ($deciderId <= 0)
		{
			return '';
		}

		$ownerId = self::agentProvider()->getLaunchedCopyOwner($request['TEMPLATE_ID']);
		if ($ownerId === null)
		{
			// the copy is gone, and with it the right of anybody to decide on a request to it
			return ErrorMessage::AI_AGENT_ACCESS_TEMPLATE_STALE->get();
		}

		if ($ownerId !== $deciderId)
		{
			return (string)Loc::getMessage('BIZPROC_AI_AGENT_ACCESS_CONFIRM_NOT_OWNER');
		}

		$result = match ($value) {
			AgentAccessRequestNotification::DECISION_ACCEPT => $this->requests->accept(
				$requestId,
				$deciderId,
				revokeOwnerNotification: false,
			),
			AgentAccessRequestNotification::DECISION_DECLINE => $this->requests->decline(
				$requestId,
				$deciderId,
				revokeOwnerNotification: false,
			),
			default => null,
		};

		if ($result === null)
		{
			return '';
		}

		if (!$result->isSuccess())
		{
			return (string)($result->getErrors()[0]?->getMessage() ?? '');
		}

		// a request that was no longer undecided reports the outcome instead of an error: the button of a
		// notification left open in a second feed must not read as a failure
		if (($result->getData()['applied'] ?? false) !== true)
		{
			return (string)Loc::getMessage('BIZPROC_AI_AGENT_ACCESS_CONFIRM_DECIDED');
		}

		return (string)Loc::getMessage(
			$value === AgentAccessRequestNotification::DECISION_ACCEPT
				? 'BIZPROC_AI_AGENT_ACCESS_CONFIRM_ACCEPTED'
				: 'BIZPROC_AI_AGENT_ACCESS_CONFIRM_DECLINED',
		);
	}

	private static function agentProvider(): AiAgentProvider
	{
		$locator = ServiceLocator::getInstance();

		return $locator->has(AiAgentProvider::class)
			? $locator->get(AiAgentProvider::class)
			: new AiAgentProvider(new AiAgentRepository())
		;
	}
}

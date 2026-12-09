<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Integration\Im;

use Bitrix\Bizproc\Internal\Container;
use Bitrix\Bizproc\Internal\Repository\AiAgent\AgentAccessRequestRepository;
use Bitrix\Bizproc\Internal\Repository\AiAgent\AgentAccessRequestRepositoryInterface;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\UserTable;

/**
 * The notifications of a request for access to a launched AI agent copy: the request itself, its outcome
 * and the inclusion into the composition by the owner.
 *
 * The request carries the two buttons of the decision, and the decision reaches the handler by the tag
 * alone - the notification keeps no state of its own. The sub-tag repeats the tag instead of naming the
 * recipient: a revoke looks the notification up by it and must find the one that went to the owner of the
 * moment, whoever owns the copy now.
 *
 * Every text is a closure, so the messenger resolves the phrase in the language of the recipient and not
 * in the language of whoever started the operation.
 *
 * The messenger is an optional module. Every method below expects {@see self::isAvailable()} to have
 * answered true - the caller asks once per operation instead of once per recipient.
 */
class AgentAccessRequestNotification
{
	/**
	 * The type of the notification in the settings of a person ({@see \Bitrix\Bizproc\Integration\NotifySchema}).
	 */
	public const NOTIFY_EVENT = 'ai_agent_access_request';

	/** The values of the buttons, as the decision arrives from the messenger. */
	public const DECISION_ACCEPT = 'accept';

	public const DECISION_DECLINE = 'decline';

	public const NOTIFY_MODULE = 'bizproc';

	public const TAG_PREFIX = 'BIZPROC|AI_AGENT_ACCESS|';

	/**
	 * Where the decision of the owner is made in full: the list of agents, which opens the wizard of
	 * settings of the agent the address names (API C4). The parameter is read by the component of the list
	 * and answered by `Integration.AiAgent.Template.fetchSetupData`.
	 */
	public const SETUP_LINK_PATH = '/bizproc/ai/agents/';

	public const SETUP_LINK_PARAMETER = 'agentSetupId';

	private readonly AgentAccessRequestRepositoryInterface $requests;
	private array $addedMemberAgents = [];

	public function __construct(?AgentAccessRequestRepositoryInterface $requests = null)
	{
		$this->requests =
			$requests
			?? Container::getAgentAccessRequestRepository()
			?? new AgentAccessRequestRepository()
		;
	}

	public function isAvailable(): bool
	{
		return Loader::includeModule('im');
	}

	/**
	 * Asks the owner of the copy for the decision. The request is named by the requester and by the agent:
	 * both are what the owner decides by, and nothing else of the request reaches the feed.
	 *
	 * The name of the agent is a link to its settings, so the owner reaches the composition of that very
	 * agent from the notification. The link goes into the substitution and not into the phrase: the text
	 * stays the one every language already carries. Only this notification links to the wizard - the wizard
	 * is closed to the requester and to a member, and a link they cannot follow is worse than none.
	 *
	 * @return bool whether the notification has been created
	 */
	public function notifyOwner(int $requestId): bool
	{
		$request = $this->requests->findById($requestId);
		if ($request === null)
		{
			return false;
		}

		$agent = self::findAgent($request['TEMPLATE_ID']);
		if ($agent === null || $agent['ownerId'] <= 0)
		{
			return false;
		}

		$agentName = self::setupLink((int)$request['TEMPLATE_ID'], $agent['name']);
		$requester = self::userMention($request['USER_ID']);

		return $this->send([
			'MESSAGE_TYPE' => IM_MESSAGE_SYSTEM,
			'NOTIFY_TYPE' => IM_NOTIFY_CONFIRM,
			'FROM_USER_ID' => $request['USER_ID'],
			'TO_USER_ID' => $agent['ownerId'],
			'NOTIFY_MODULE' => self::NOTIFY_MODULE,
			'NOTIFY_EVENT' => self::NOTIFY_EVENT,
			'NOTIFY_TAG' => self::tag($requestId),
			'NOTIFY_SUB_TAG' => self::subTag($requestId),
			'NOTIFY_BUTTONS' => [
				[
					'TITLE' => static fn(?string $languageId = null): string => (string)Loc::getMessage(
						'BIZPROC_AI_AGENT_ACCESS_NOTIFY_REQUEST_ACCEPT',
						null,
						$languageId,
					),
					'VALUE' => self::DECISION_ACCEPT,
					'TYPE' => 'accept',
				],
				[
					'TITLE' => static fn(?string $languageId = null): string => (string)Loc::getMessage(
						'BIZPROC_AI_AGENT_ACCESS_NOTIFY_REQUEST_DECLINE',
						null,
						$languageId,
					),
					'VALUE' => self::DECISION_DECLINE,
					'TYPE' => 'cancel',
				],
			],
			// the messenger resolves the closure in the language of the recipient
			'MESSAGE' => static fn(?string $languageId = null): string => (string)Loc::getMessage(
				'BIZPROC_AI_AGENT_ACCESS_NOTIFY_REQUEST',
				[
					'#USER#' => $requester,
					'#AGENT#' => $agentName,
				],
				$languageId,
			),
		]);
	}

	/**
	 * Tells the requester the outcome: the row of the list is not reloaded by itself, so the notification
	 * is the only way he learns it.
	 */
	public function notifyRequester(int $requestId, bool $isAccepted): bool
	{
		$request = $this->requests->findById($requestId);
		if ($request === null)
		{
			return false;
		}

		$agent = self::findAgent($request['TEMPLATE_ID']);
		if ($agent === null)
		{
			return false;
		}

		$agentName = $agent['name'];
		$phraseCode = $isAccepted
			? 'BIZPROC_AI_AGENT_ACCESS_NOTIFY_ACCEPTED'
			: 'BIZPROC_AI_AGENT_ACCESS_NOTIFY_DECLINED'
		;

		return $this->send([
			'MESSAGE_TYPE' => IM_MESSAGE_SYSTEM,
			'NOTIFY_TYPE' => IM_NOTIFY_FROM,
			'FROM_USER_ID' => $agent['ownerId'],
			'TO_USER_ID' => $request['USER_ID'],
			'NOTIFY_MODULE' => self::NOTIFY_MODULE,
			'NOTIFY_EVENT' => self::NOTIFY_EVENT,
			'MESSAGE' => static fn(?string $languageId = null): string => (string)Loc::getMessage(
				$phraseCode,
				['#AGENT#' => $agentName],
				$languageId,
			),
		]);
	}

	/**
	 * Tells the person that the owner has listed him in the composition himself. Nobody is signed up for a
	 * foreign agent silently: the notification is what makes the membership visible, and the leave lives in
	 * the row of the list.
	 */
	public function notifyAddedMembers(int $templateId, array $userIds, int $actorId): void
	{
		if ($userIds === [])
		{
			return;
		}

		$this->addedMemberAgents[$templateId] = self::findAgent($templateId);
		try
		{
			foreach ($userIds as $userId)
			{
				$this->notifyAddedMember($templateId, (int)$userId, $actorId);
			}
		}
		finally
		{
			unset($this->addedMemberAgents[$templateId]);
		}
	}

	public function notifyAddedMember(int $templateId, int $userId, int $actorId): bool
	{
		$agent = array_key_exists($templateId, $this->addedMemberAgents)
			? $this->addedMemberAgents[$templateId]
			: self::findAgent($templateId)
		;
		if ($agent === null)
		{
			return false;
		}

		$agentName = $agent['name'];

		return $this->send([
			'MESSAGE_TYPE' => IM_MESSAGE_SYSTEM,
			'NOTIFY_TYPE' => IM_NOTIFY_FROM,
			'FROM_USER_ID' => $actorId,
			'TO_USER_ID' => $userId,
			'NOTIFY_MODULE' => self::NOTIFY_MODULE,
			'NOTIFY_EVENT' => self::NOTIFY_EVENT,
			'MESSAGE' => static fn(?string $languageId = null): string => (string)Loc::getMessage(
				'BIZPROC_AI_AGENT_ACCESS_NOTIFY_ADDED',
				['#AGENT#' => $agentName],
				$languageId,
			),
		]);
	}

	/**
	 * Takes the buttons of a request that is no longer to be decided away. The lookup goes by the sub-tag
	 * and not by the recipient, so the notification is found in the feed of the previous owner as well.
	 */
	public function revoke(int $requestId): void
	{
		$this->deleteBySubTag(self::subTag($requestId));
	}

	/**
	 * The id of the request the decision belongs to, or null when the tag is not ours. The decision arrives
	 * with the tag and with nothing else, so the format of the tag is read back here, where it is written.
	 */
	public static function requestIdFromTag(string $tag): ?int
	{
		if (!str_starts_with($tag, self::TAG_PREFIX))
		{
			return null;
		}

		$requestId = (int)substr($tag, strlen(self::TAG_PREFIX));

		return $requestId > 0 ? $requestId : null;
	}

	public static function tag(int $requestId): string
	{
		return self::TAG_PREFIX . $requestId;
	}

	/**
	 * The name of the agent as a link to the wizard of its settings.
	 *
	 * The name is already free of the brackets of the bb-code {@see self::plainText()}, so the only markup
	 * of the result is the tag written here: a template named by a person cannot break the link it travels in.
	 *
	 * @param string $plainAgentName name of the agent with the brackets of the bb-code already taken out
	 */
	public static function setupLink(int $templateId, string $plainAgentName): string
	{
		$address = self::SETUP_LINK_PATH . '?' . self::SETUP_LINK_PARAMETER . '=' . $templateId;

		return '[URL=' . $address . ']' . $plainAgentName . '[/URL]';
	}

	/**
	 * The notification and its revoke have to produce the same string, or the revoke finds nothing. The
	 * recipient takes no part in it: the owner of the copy may change while the request waits.
	 */
	public static function subTag(int $requestId): string
	{
		return self::tag($requestId);
	}

	protected function send(array $fields): bool
	{
		return \CIMNotify::Add($fields) !== false;
	}

	protected function deleteBySubTag(string $subTag): void
	{
		\CIMNotify::DeleteBySubTag($subTag);
	}

	/**
	 * The name of the agent and its owner in one query. The name goes into a text of the messenger, so the
	 * brackets of the bb-code are taken out of it: a template named by a person must not carry markup of
	 * its own into a notification.
	 *
	 * @return array{name: string, ownerId: int}|null
	 */
	private static function findAgent(int $templateId): ?array
	{
		if ($templateId <= 0)
		{
			return null;
		}

		$row = WorkflowTemplateTable::query()
			->setSelect(['NAME', 'ACTIVATED_BY'])
			->where('ID', $templateId)
			->setLimit(1)
			->fetch()
		;

		if (!is_array($row))
		{
			return null;
		}

		return [
			'name' => self::plainText((string)($row['NAME'] ?? '')),
			'ownerId' => (int)($row['ACTIVATED_BY'] ?? 0),
		];
	}

	private static function userMention(int $userId): string
	{
		$user = UserTable::getRow([
			'select' => ['ID', 'LOGIN', 'NAME', 'LAST_NAME', 'SECOND_NAME', 'TITLE'],
			'filter' => ['=ID' => $userId],
		]);

		$name = (string)\CUser::FormatName(
			\CSite::GetNameFormat(),
			$user ?? ['ID' => $userId],
			true,
			false,
		);

		return '[USER=' . $userId . ']' . self::plainText($name) . '[/USER]';
	}

	private static function plainText(string $text): string
	{
		return str_replace(['[', ']'], ['&#91;', '&#93;'], $text);
	}
}

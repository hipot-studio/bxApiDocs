<?php

namespace Bitrix\Im\V2\Chat;

use Bitrix\Im;
use Bitrix\Im\V2\Analytics\ChatAnalytics;
use Bitrix\Im\V2\Analytics\CopilotAnalytics;
use Bitrix\Im\V2\Analytics\VoiceWidgetLabels;
use Bitrix\Im\V2\Application\Features;
use Bitrix\Im\V2\Chat;
use Bitrix\Im\V2\Chat\Copilot\FileUploadPolicy;
use Bitrix\Im\V2\Chat\Copilot\CopilotTitle;
use Bitrix\Im\Model\ChatParamTable;
use Bitrix\Im\Model\ChatTable;
use Bitrix\Im\V2\Chat\Copilot\Title\PreliminaryTitleResolver;
use Bitrix\Im\V2\Chat\Copilot\Title\PreliminaryTitleResultRegistry;
use Bitrix\Im\V2\Chat\Param\Param;
use Bitrix\Main\Application;
use Bitrix\Im\V2\Chat\Copilot\Title\DefaultTitleWriter;
use Bitrix\Im\V2\Chat\Copilot\Title\TitleWriteMode;
use Bitrix\Im\V2\Chat\Param\Params as ChatParams;
use Bitrix\Im\V2\Error;
use Bitrix\Im\V2\Integration\AI\EngineManager;
use Bitrix\Im\V2\Integration\AI\AIHelper;
use Bitrix\Im\V2\Integration\AI\CopilotError;
use Bitrix\Im\V2\Integration\AI\Restriction;
use Bitrix\Im\V2\Relation\AddUsersConfig;
use Bitrix\Im\V2\Relation\DeleteUserConfig;
use Bitrix\Im\V2\Result;
use Bitrix\Im\V2\Service\Context;
use Bitrix\Im\V2\Message\Params;
use Bitrix\Im\V2\Message\Send\SendingConfig;
use Bitrix\Im\V2\Message\Send\SendResult;
use Bitrix\ImBot\Bot;
use Bitrix\Imbot\Bot\CopilotChatBot;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Im\V2\Chat\Add\AddResult;

class CopilotChat extends GroupChat
{
	private const COUNTER_CHAT_CODE = 'copilot_chat_counter';
	private const COPILOT_ROLE_UPDATED = 'COPILOT_ROLE_UPDATED';
	private bool $hasGeneratedTitle = false;
	private bool $generatedTitlePending = false;

	public function __construct($source = null, ?Context $context = null)
	{
		Loader::includeModule('imbot');

		parent::__construct($source, $context);
	}

	protected function getDefaultType(): string
	{
		return self::IM_TYPE_COPILOT;
	}

	public function getDefaultManageUsersAdd(): string
	{
		return self::MANAGE_RIGHTS_MEMBER;
	}

	public function getDefaultManageUsersDelete(): string
	{
		return self::MANAGE_RIGHTS_MEMBER;
	}

	public function getDefaultManageSettings(): string
	{
		return self::MANAGE_RIGHTS_NONE;
	}

	public function getManageUsersAdd(): ?string
	{
		return $this::MANAGE_RIGHTS_MEMBER;
	}

	public function getManageUsersDelete(): ?string
	{
		return $this::MANAGE_RIGHTS_MEMBER;
	}

	public function setManageMessages(string $manageMessages): Chat
	{
		return $this;
	}

	public function setManageSettings(string $manageSettings): Chat
	{
		return $this;
	}

	public function setManageUI(string $manageUI): Chat
	{
		return $this;
	}

	public function setManageUsersAdd(string $manageUsersAdd): Chat
	{
		return $this;
	}

	public function setManageUsersDelete(string $manageUsersDelete): Chat
	{
		return $this;
	}

	public function save(): Result
	{
		$isManualTitle = !$this->hasGeneratedTitle && $this->getChatId() !== null
			&& (bool)$this->getTitle()
			&& ($this->getTitle() !== $this->getDataEntity()->get('TITLE')
				|| $this->getDataEntity()->isChanged('TITLE'));
		if (!$isManualTitle)
		{
			return parent::save();
		}

		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$title = new CopilotTitle($this->getChatId());
			$custom = new Param();
			$custom->setType(Param::TYPE_BOOL);
			$row = ChatParamTable::query()->setSelect(['*'])
				->where('CHAT_ID', $this->getChatId())
				->where('PARAM_NAME', ChatParams::COPILOT_TITLE_IS_CUSTOM)->fetch()
			;
			if ($row)
			{
				$custom->load($row);
			}
			$custom->setChatId($this->getChatId())->setName(ChatParams::COPILOT_TITLE_IS_CUSTOM)->setValue(true);
			$result = $custom->save();
			if (!$result->isSuccess())
			{
				return $result;
			}

			$title->dropDefault();
			$params = $this->getChatParams();
			unset($params[ChatParams::COPILOT_TITLE_IS_DEFAULT]);
			$params[ChatParams::COPILOT_TITLE_IS_CUSTOM] = $custom;
			try
			{
				return parent::save();
			}
			finally
			{
				$title->dropDefault();
			}
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	public function add(array $params, ?Context $context = null): AddResult
	{
		$result = new AddResult();

		$availability = self::checkCopilotAvailability();
		if (!$availability->isSuccess())
		{
			return $result->addErrors($availability->getErrors());
		}

		$copilotBotId = AIHelper::getCopilotBotId();

		if (isset($params['USERS']))
		{
			if (!in_array($copilotBotId, $params['USERS'], true))
			{
				$params['USERS'][] = $copilotBotId;
			}
		}
		else
		{
			$context ??= new Context();
			$params['USERS'] = [$context->getUserId(), $copilotBotId];
		}

		return parent::add($params, $context);
	}

	protected function getValidUsersToAdd(array $userIds): array
	{
		$filterUserIds = parent::getValidUsersToAdd($userIds);
		$copilotChatBotId = Loader::includeModule('imbot') ? CopilotChatBot::getBotId() : 0;

		if ($copilotChatBotId <= 0 || !in_array($copilotChatBotId, $userIds, true))
		{
			return $filterUserIds;
		}

		// Keyed by user id as everywhere in the members composition: the bot is taken out of the
		// invitation message by key.
		$filterUserIds[$copilotChatBotId] = $copilotChatBotId;

		return $filterUserIds;
	}

	public function addUsers(array $userIds, AddUsersConfig $config = new AddUsersConfig()): Chat
	{
		if (empty($userIds) || !$this->getChatId())
		{
			return $this;
		}

		$usersToAdd = $this->getUsersWithoutBots($userIds);

		return parent::addUsers($usersToAdd, $config);
	}

	protected function getUsersWithoutBots(array $userIds): array
	{
		$usersToAdd = [];

		foreach ($userIds as $userId)
		{
			$userId = (int)$userId;

			$user = Im\V2\Entity\User\User::getInstance($userId);
			if ($user->isExist() && $user->isActive() && !$user->isBot())
			{
				$usersToAdd[$userId] = $userId;
			}
		}

		return $usersToAdd;
	}

	protected function sendMessageUsersAdd(array $usersToAdd, AddUsersConfig $config): void
	{
		if (empty($usersToAdd))
		{
			return;
		}

		$oldUsers = array_diff($this->getRelations()->getUserIds(), $usersToAdd);
		if (count($oldUsers) === 2)
		{
			$this->sendAddedUsersBanner();

			return;
		}

		if (in_array(Bot\CopilotChatBot::getBotId(), $usersToAdd, true))
		{
			unset($usersToAdd[Bot\CopilotChatBot::getBotId()]);
		}

		parent::sendMessageUsersAdd($usersToAdd, $config);
	}

	protected function sendGreetingMessage(?int $authorId = null)
	{
		return;
	}

	public function sendBanner(?int $authorId = null, bool $force = false, ?string $copilotName = null, bool $isUpdate = false): void
	{
		if (!$authorId)
		{
			$authorId = $this->getAuthorId();
		}

		// The chat can be created in a system context, which names no copilot: the name comes from the author.
		$roleManager = (new Im\V2\Integration\AI\RoleManager())->setContextUser($authorId);
		$copilotCode = $roleManager->getValidRoleCode($roleManager->getMainRole($this->getChatId()));
		$defaultRoleCode = Im\V2\Integration\AI\RoleManager::getDefaultRoleCode();

		if (
			!$isUpdate
			&& !$force
			&& Features::get()->isBitrixGptV2Available
			&& Features::get()->isCopilotDraftChatAvailable
			&& $defaultRoleCode !== null
			&& $copilotCode === $defaultRoleCode
			&& !($this->hasParent() && $this->getParentChat() instanceof CollabChat)
		)
		{
			return;
		}

		if (!isset($copilotName))
		{
			$copilotName = $roleManager->getRoles([$copilotCode])[$copilotCode]['name'] ?? '';
		}

		\CIMMessage::Add([
			'MESSAGE_TYPE' => $this->getType(),
			'TO_CHAT_ID' => $this->getChatId(),
			'FROM_USER_ID' => Bot\CopilotChatBot::getBotId(),
			"SYSTEM" => 'Y',
			'MESSAGE' => $isUpdate
				? Loc::getMessage('IM_CHAT_CREATE_COPILOT_WELCOME_UPDATE', ['#COPILOT_NAME#' => $copilotName])
				: Loc::getMessage('IM_CHAT_CREATE_COPILOT_WELCOME_CREATE', ['#COPILOT_NAME#' => $copilotName])
			,
			'SKIP_USER_CHECK' => 'Y',
			'PUSH' => 'N',
			'SKIP_COUNTER_INCREMENTS' => 'Y',
			'PARAMS' => [
				Params::COMPONENT_ID => Bot\CopilotChatBot::MESSAGE_COMPONENT_START,
				Params::COMPONENT_PARAMS => [self::COPILOT_ROLE_UPDATED => $isUpdate],
				Params::NOTIFY => 'N',
				Params::COPILOT_ROLE => $copilotCode,
			]
		]);
	}

	public function sendAddedUsersBanner(): void
	{
		$author = $this->getAuthor();
		$addedUsers = $this->getRelations()->getUserIds();
		unset($addedUsers[$author->getId()], $addedUsers[Bot\CopilotChatBot::getBotId()]);

		if (empty($addedUsers))
		{
			return;
		}

		\CIMMessage::Add([
			'MESSAGE_TYPE' => $this->getType(),
			'TO_CHAT_ID' => $this->getChatId(),
			'FROM_USER_ID' => Bot\CopilotChatBot::getBotId(),
			"SYSTEM" => 'Y',
			'MESSAGE' => Loc::getMessage(
				"IM_CHAT_CREATE_COPILOT_COLLECTIVE_{$author->getGender()}_MSGVER_1",
				[
					'#USER_1_NAME#' => htmlspecialcharsback($author->getName()),
					'#USER_2_NAME#' => $this->getUsersForBanner($addedUsers)
				],
			),
			'PUSH' => 'N',
			'PARAMS' => [
				Params::COMPONENT_ID => Bot\CopilotChatBot::MESSAGE_COMPONENT_COLLECTIVE,
				Params::NOTIFY => 'N',
				Params::COMPONENT_PARAMS => [
					'AUTHOR_ID' => $author->getId(),
					'ADDED_USERS' => array_values($addedUsers),
				],
				Params::COPILOT_ROLE => (new Im\V2\Integration\AI\RoleManager())->getMainRole($this->getId()),
			],
		]);
	}

	public function containsCopilot(): bool
	{
		return true;
	}

	public static function activateDraftIfNeeded(
		Chat $chat,
		string $section = ChatAnalytics::ACTIVATE_SECTION_OTHER,
		?int $initiatorId = null,
	): void
	{
		if ($chat instanceof self)
		{
			$chat->activateDraftChat($section, $initiatorId);
		}
	}

	public function isDraftChat(): bool
	{
		return $this->getChatParams()->get(ChatParams::IS_COPILOT_DRAFT) !== null;
	}

	public function activateDraftChat(
		string $section = ChatAnalytics::ACTIVATE_SECTION_OTHER,
		?int $initiatorId = null,
		?VoiceWidgetLabels $voiceWidgetLabels = null,
	): void
	{
		if (!$this->isDraftChat())
		{
			return;
		}
		$this->rememberLegacyDraftOriginBeforeActivation();

		// Funnel-bottom analytics: concurrent requests may pass the isDraftChat() guard
		// together, so the label is bound to the conditional delete — only the request
		// that actually removed the draft row sends it, once per draft lifecycle.
		$claimedTransition = $this->getChatParams()->tryDeleteParam(ChatParams::IS_COPILOT_DRAFT);
		$this->addIndex();

		if ($claimedTransition && Features::isBitrixGptV2Available())
		{
			// The initiator id is pinned before the background job is scheduled: the global
			// context resolves the current user lazily, so for entrypoints with an explicit
			// acting user (e.g. PinService::pinChat) the job would otherwise attribute the
			// label to whoever is authorized when it runs.
			$actingUserId = $initiatorId ?? $this->getContext()->getUserId();

			(new ChatAnalytics($this))
				->withContextUser($actingUserId)
				->addActivateNewChat($section)
			;

			// The ai create_new_chat label counts real chats, so on the draft path it belongs to
			// the draft→active transition, not to draft creation: a draft is minted when the
			// copilot widget opens and may never receive a message. Chats created outside the
			// draft path keep emitting it from ChatFactory::addChat.
			// The first question of the mobile voice widget turns its draft into a chat of the widget.
			if ($voiceWidgetLabels !== null)
			{
				$this->getChatParams()->addParamByName(ChatParams::COPILOT_ORIGIN, VoiceWidgetLabels::ORIGIN);
			}

			(new CopilotAnalytics($this))
				->withContextUser($actingUserId)
				->addCreateNewChat($voiceWidgetLabels)
			;
		}
	}

	public function sendMessage(Im\V2\Message $message, ?SendingConfig $sendingConfig = null): SendResult
	{
		$result = parent::sendMessage($message, $sendingConfig);

		if ($result->isSuccess() && $result->getMessageId())
		{
			$this->applyPreliminaryTitle($result->getMessageId());

			// c_section is derived from the message itself: a real user message (incl. a suggest
			// click — byte-identical to text on the backend) → from_text_request; any system message
			// (addUsers / welcome banners sent via \CIMMessage::Add with SYSTEM=Y) → other.
			// A user message activates the draft on behalf of its author; system messages are
			// authored by the bot, so the initiator falls back to the chat context.
			$isSystemMessage = $message->isSystem();
			$this->activateDraftChat(
				$isSystemMessage
					? ChatAnalytics::ACTIVATE_SECTION_OTHER
					: ChatAnalytics::ACTIVATE_SECTION_FROM_TEXT_REQUEST,
				$isSystemMessage ? null : ($message->getAuthorId() ?: null),
				$isSystemMessage ? null : VoiceWidgetLabels::fromMessage($message),
			);
		}

		return $result;
	}

	private function rememberLegacyDraftOriginBeforeActivation(): void
	{
		try
		{
			if (!$this->isDraftChat())
			{
				return;
			}

			$title = $this->getTitle() ?? '';
			if ($title !== '')
			{
				(new DefaultTitleWriter())->rememberLegacyDraftOrigin($this, $title);
			}
		}
		catch (\Throwable)
		{
			// A title failure must not interrupt draft activation.
		}
	}

	private function applyPreliminaryTitle(int $savedMessageId): void
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$rows = ChatParamTable::query()->setSelect(['ID', 'CHAT_ID', 'PARAM_NAME', 'PARAM_VALUE', 'PARAM_JSON'])
				->where('CHAT_ID', $this->getChatId())
				->whereIn('PARAM_NAME', [
					ChatParams::COPILOT_TITLE_IS_DEFAULT,
					ChatParams::COPILOT_TITLE_IS_CUSTOM,
					ChatParams::IS_COPILOT_DRAFT,
					ChatParams::COPILOT_TITLE_LEGACY_DRAFT_ORIGIN,
				])
				->fetchAll()
			;
			$params = ChatParams::loadWithoutChat($rows);
			if (
				(bool)$params->get(ChatParams::COPILOT_TITLE_IS_CUSTOM)?->getValue()
				|| ($params->get(ChatParams::COPILOT_TITLE_IS_DEFAULT) !== null
					&& !(bool)$params->get(ChatParams::COPILOT_TITLE_IS_DEFAULT)?->getValue())
			)
			{
				return;
			}

			$row = ChatTable::query()->setSelect(['TITLE'])
				->where('ID', $this->getChatId())->where('TYPE', self::IM_TYPE_COPILOT)->fetch()
			;
			if (!$row)
			{
				return;
			}
			if ($params->get(ChatParams::COPILOT_TITLE_IS_DEFAULT) === null)
			{
				$template = self::getTitleTemplate();
				if (!(bool)$params->get(ChatParams::IS_COPILOT_DRAFT)?->getValue()
					&& !(bool)$params->get(ChatParams::COPILOT_TITLE_LEGACY_DRAFT_ORIGIN)?->getValue())
				{
					return;
				}
				if ($template === null || $template === '')
				{
					return;
				}
				$pattern = str_replace(preg_quote('#NUMBER#', '/'), '[0-9]+', preg_quote($template, '/'));
				if (preg_match('/\A' . $pattern . '\z/u', (string)$row['TITLE']) !== 1)
				{
					return;
				}
			}
			if ($savedMessageId <= 0)
			{
				return;
			}
			$message = new Im\V2\Message($savedMessageId);
			$resolver = new PreliminaryTitleResolver();
			if ($message->getChatId() !== $this->getChatId() || $resolver->resolve($message) === null)
			{
				return;
			}
			$title = $resolver->resolveFirst($this);
			if ($title !== null && (new DefaultTitleWriter())->write(
				$this, $title->title, (string)$row['TITLE'], TitleWriteMode::Preliminary,
			))
			{
				if ((new CopilotTitle($this->getChatId()))->isDefaultMarked() && $this->getTitle() === $title->title)
				{
					PreliminaryTitleResultRegistry::remember($this->getChatId(), $title->title);
					(new CopilotAnalytics($this))->addPreliminaryTitleSet($title->sourceType);
				}
			}
		}
		catch (\Throwable)
		{
			// A title failure must not undo the saved message.
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	protected function addIndex(): self
	{
		if ($this->isDraftChat())
		{
			return $this;
		}

		return parent::addIndex();
	}

	private function getUsersForBanner(array $addedUsers): string
	{
		$userCodes = [];
		foreach ($addedUsers as $userId)
		{
			$userCodes[] = "[USER={$userId}][/USER]";
		}

		return implode(', ', $userCodes);
	}

	protected function sendDescriptionMessage(?int $authorId = null): void
	{
		return;
	}

	public function getDescription(): ?string
	{
		return null;
	}

	public static function getTitleTemplate(): ?string
	{
		return Loc::getMessage('IM_CHAT_COPILOT_CHAT_TITLE');
	}

	public function setTitle(?string $title): Chat
	{
		$this->hasGeneratedTitle = $this->generatedTitlePending;
		$this->generatedTitlePending = false;

		return parent::setTitle($title);
	}

	public function checkTitle(): Result
	{
		if ($this->getChatId() === null && $this->getTitle() && !$this->hasGeneratedTitle)
		{
			$this->getChatParams()->addParamByName(ChatParams::COPILOT_TITLE_IS_DEFAULT, false, false);
		}

		return parent::checkTitle();
	}

	protected function generateTitle(): string
	{
		$this->generatedTitlePending = true;
		if ($this->getChatId() === null)
		{
			$this->getChatParams()->addParamByName(ChatParams::COPILOT_TITLE_IS_DEFAULT, true, false);
		}

		// The chat can be created in a system context, which owns no counter: the number is the author's.
		$counterOwnerId = $this->getContext()->getUserId() ?: (int)$this->getAuthorId();
		$copilotChatCounter = \CUserOptions::GetOption('im', self::COUNTER_CHAT_CODE, 1, $counterOwnerId);
		$title = Loc::getMessage('IM_CHAT_COPILOT_CHAT_TITLE', ['#NUMBER#' => $copilotChatCounter]);
		\CUserOptions::SetOption('im', self::COUNTER_CHAT_CODE, $copilotChatCounter + 1, false, $counterOwnerId);

		return $title;
	}

	protected function sendEventUsersAdd(array $usersToAdd): void
	{
		if (empty($usersToAdd))
		{
			return;
		}

		foreach ($usersToAdd as $userId)
		{
			$relation = $this->getRelations()->getByUserId($userId, $this->getId());
			if ($relation === null)
			{
				continue;
			}
			if ($relation->getUser()->isBot())
			{
				Im\Bot::onJoinChat('chat'.$this->getId(), [
					'CHAT_TYPE' => $this->getType(),
					'MESSAGE_TYPE' => $this->getType(),
					'BOT_ID' => $userId,
					'USER_ID' => $this->getContext()->getUserId(),
					'CHAT_ID' => $this->getId(),
					'CHAT_AUTHOR_ID' => $this->getAuthorId(),
					'CHAT_ENTITY_TYPE' => $this->getEntityType(),
					'CHAT_ENTITY_ID' => $this->getEntityId(),
					'ACCESS_HISTORY' => (int)$relation->getStartCounter() === 0,
					'SILENT_JOIN' => 'Y', // suppress system message
				]);
			}
		}
	}

	public static function isActive(): bool
	{
		return (new Restriction())->isCopilotActive();
	}

	public static function isAvailable(): bool
	{
		return (new Restriction())->isAvailable();
	}

	public static function checkCopilotAvailability(): Result
	{
		$result = new Result();

		if (!Loader::includeModule('imbot'))
		{
			return $result->addError(new ChatError(ChatError::IMBOT_NOT_INSTALLED));
		}

		if (!self::isAvailable())
		{
			return $result->addError(new Error(CopilotError::AI_NOT_AVAILABLE));
		}

		if (!self::isActive())
		{
			return $result->addError(new Error(CopilotError::AI_NOT_ACTIVE));
		}

		if (!AIHelper::getCopilotBotId())
		{
			return $result->addError(new Error(ChatError::COPILOT_NOT_INSTALLED));
		}

		return $result;
	}

	public static function isHistoryAvailable(): bool
	{
		return (new Restriction())->isHistoryAvailable();
	}

	public static function getFileUploadPolicyPublicData(): ?array
	{
		if (
			!Features::get()->isCopilotFileUploadAvailable
			|| !Features::get()->isBitrixGptUploadPolicyAvailable
		)
		{
			return null;
		}

		return FileUploadPolicy::toPublicData();
	}

	public function deleteUser(int $userId, DeleteUserConfig $config = new DeleteUserConfig()): Result
	{
		if (CopilotChatBot::getBotId() === $userId && $this->getContext()->getUserId() !== $userId)
		{
			return (new Result())->addError(new ChatError(ChatError::COPILOT_DELETE_ERROR));
		}

		return parent::deleteUser($userId, $config);
	}

	protected function getConfigForCascadeAddUsers(AddUsersConfig $config): AddUsersConfig
	{
		return parent::getConfigForCascadeAddUsers($config)
			->addHiddenUserIds([CopilotChatBot::getBotId()])
		;
	}

	public function toPullFormat(): array
	{
		$pull = parent::toPullFormat();
		$pull['ai_provider'] = EngineManager::getDefaultEngineName();

		return $pull;
	}

	public function toRestFormat(array $option = []): array
	{
		$rest = parent::toRestFormat($option);

		// Skipped in the short format: the live per-chat session lookup must not become
		// an N+1 in list payloads; full chat-load is the delivery point of this state.
		if (!($option['CHAT_SHORT_FORMAT'] ?? false))
		{
			$rest['copilotGenerationState'] = $this->getGenerationState();
		}

		return $rest;
	}

	/**
	 * Live derivative of the active aiassistant session; never cached with the chat,
	 * so a finished generation cannot leave a stale "generating" behind.
	 *
	 * @return array{status: string, initiatorId: int, messageId?: int}|null
	 */
	private function getGenerationState(): ?array
	{
		if (!Features::isBitrixGptStopGenerationAvailable() || !Loader::includeModule('aiassistant'))
		{
			return null;
		}

		// The lookup ships with the aiassistant module on its own schedule: until it lands,
		// report "no generation" instead of fataling when the feature flag is enabled early.
		if (!method_exists(\Bitrix\AiAssistant\Core\Service\SessionManager::class, 'findActiveByChatId'))
		{
			return null;
		}

		$session = ServiceLocator::getInstance()
			->get(\Bitrix\AiAssistant\Core\Service\SessionManager::class)
			->findActiveByChatId((int)$this->getChatId())
		;

		if ($session === null)
		{
			return null;
		}

		$state = [
			'status' => Copilot\GenerationStatus::Generating->value,
			'initiatorId' => (int)$session['userId'],
		];
		if ((int)$session['messageId'] > 0)
		{
			$state['messageId'] = (int)$session['messageId'];
		}

		return $state;
	}
}

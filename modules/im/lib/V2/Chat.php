<?php

namespace Bitrix\Im\V2;

use Bitrix\Disk\Folder;
use Bitrix\Disk\Storage;
use Bitrix\Im\Alias;
use Bitrix\Im\V2\Analytics\MessageAnalytics;
use Bitrix\Im\V2\Chat\Background\Background;
use Bitrix\Im\V2\Guest\GuestCounter;
use Bitrix\Im\V2\Chat\TextField\TextFieldEnabled;
use Bitrix\Im\V2\Entity\User\UserCollection;
use Bitrix\Im\V2\Entity\File\FileItem;
use Bitrix\Im\V2\Entity\User\UserError;
use Bitrix\Im\V2\Async\Promise\BackgroundJobPromise;
use Bitrix\Im\V2\Entity\User\UserType;
use Bitrix\Im\V2\Folder\FolderCascadeHandler;
use Bitrix\Im\V2\Integration\AI\AIHelper;
use Bitrix\Im\V2\Integration\Call\CallToken;
use Bitrix\Im\V2\Integration\Search\IndexService;
use Bitrix\Im\V2\Integration\HumanResources\Structure;
use Bitrix\Im\Recent;
use Bitrix\Im\V2\Integration\AI\Restriction;
use Bitrix\Im\V2\Integration\Socialnetwork\Group;
use Bitrix\Im\V2\Message\BlocksBuilder\Entity\BlockType;
use Bitrix\Im\V2\Message\Send\MentionService;
use Bitrix\Im\V2\Message\Send\PushService;
use Bitrix\Im\V2\Message\Send\SendingService;
use Bitrix\Im\V2\Message\Send\SendResult;
use Bitrix\Im\V2\Permission\Action;
use Bitrix\Im\V2\Reading\Counter\Infrastructure\CountersEventHandler;
use Bitrix\Im\V2\Reading\View\ViewProvider;
use Bitrix\Im\V2\Recent\Config\ChatRecentConfig;
use Bitrix\Im\V2\Recent\Config\RecentConfigManager;
use Bitrix\Im\V2\Relation\AddUsersConfig;
use Bitrix\Im\V2\Relation\DeleteUserConfig;
use Bitrix\Im\V2\Relation\Provider\RelationProvider;
use Bitrix\Im\V2\Relation\Reason;
use Bitrix\Im\V2\Relation\RelationChangeSet;
use Bitrix\Im\V2\Relation\RelationError;
use Bitrix\Im\V2\Rest\PopupData;
use Bitrix\Im\V2\Rest\PopupDataAggregatable;
use Bitrix\Im\V2\Rest\RestEntity;
use Bitrix\Im\V2\SharingLink\Entity\LinkEntityType;
use Bitrix\Main;
use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Diag\LoggerFactory;
use Bitrix\Main\Engine\Response\Converter;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\Type\DateTime;
use Bitrix\Im;
use Bitrix\Im\User;
use Bitrix\Im\Color;
use Bitrix\Im\Model\ChatTable;
use Bitrix\Im\Model\EO_Chat;
use Bitrix\Im\Model\RelationTable;
use Bitrix\Im\V2\Service\Locator;
use Bitrix\Im\V2\Service\Context;
use Bitrix\Im\V2\Chat\ChatFactory;
use Bitrix\Im\V2\Chat\ChatError;
use Bitrix\Im\V2\Chat\Event\AfterDeleteEvent;
use Bitrix\Im\V2\Chat\Event\Dto\ChatDto;
use Bitrix\Im\V2\Chat\Access\ParentChainFilterFactory;
use Bitrix\Im\V2\Chat\Tree\TreeOrigin;
use Bitrix\Im\V2\Common\ContextCustomer;
use Bitrix\Im\V2\Common\ActiveRecordImplementation;
use Bitrix\Im\V2\Common\RegistryEntryImplementation;
use Bitrix\Im\V2\Message\MessageError;
use Bitrix\Im\V2\Message\Send\SendingConfig;
use Bitrix\Im\V2\Recent\AncestorContextSender;
use Bitrix\Im\V2\Chat\Param\Params;
use Bitrix\Pull\Event;
use CGlobalCounter;
use CIMContactList;
use CIMNotify;
use CPushManager;
use Bitrix\Im\V2\Message\Delete\DeletionMode;
use Bitrix\Im\V2\Chat\Add\AddResult;
use Bitrix\Im\V2\Cache\CacheableEntity;
use Bitrix\Im\V2\SharingLink\Entity\ShareableEntity;
use Bitrix\Im\V2\Permission\ChatActionAccessCheckable;

/**
 * Chat version #2
 */
abstract class Chat implements RegistryEntry, ActiveRecord, RestEntity, PopupDataAggregatable, CacheableEntity, ShareableEntity, AccessCheckable, ChatActionAccessCheckable
{
	use ContextCustomer
	{
		setContext as private defaultSaveContext;
	}
	use RegistryEntryImplementation;
	use ActiveRecordImplementation
	{
		save as defaultSave;
	}

	public const
		IM_TYPE_PRIVATE = 'P',
		IM_TYPE_CHAT = 'C',
		IM_TYPE_COMMENT = 'T',
		IM_TYPE_OPEN_LINE = 'L',
		IM_TYPE_SYSTEM = 'S',
		IM_TYPE_CHANNEL = 'N',
		IM_TYPE_OPEN_CHANNEL = 'J',
		IM_TYPE_OPEN = 'O',
		IM_TYPE_COPILOT = 'A',
		IM_TYPE_COLLAB = 'B',
		IM_TYPE_OPEN_COLLAB = 'E',
		IM_TYPE_EXTERNAL = 'X'
	;

	public const IM_TYPES = [
		self::IM_TYPE_PRIVATE,
		self::IM_TYPE_CHAT,
		self::IM_TYPE_COMMENT,
		self::IM_TYPE_OPEN_LINE,
		self::IM_TYPE_SYSTEM,
		self::IM_TYPE_CHANNEL,
		self::IM_TYPE_OPEN_CHANNEL,
		self::IM_TYPE_OPEN,
		self::IM_TYPE_COPILOT,
		self::IM_TYPE_COLLAB,
		self::IM_TYPE_OPEN_COLLAB,
		self::IM_TYPE_EXTERNAL,
	];

	public const IM_TYPES_TRANSLATE = [
		'PRIVATE' => self::IM_TYPE_PRIVATE,
		'CHAT' => self::IM_TYPE_CHAT,
		'COMMENT' => self::IM_TYPE_COMMENT,
		'OPENLINE' => self::IM_TYPE_OPEN_LINE,
		'SYSTEM' => self::IM_TYPE_SYSTEM,
		'NOTIFY' => self::IM_TYPE_SYSTEM,
		'CHANNEL' => self::IM_TYPE_CHANNEL,
		'OPEN_CHANNEL' => self::IM_TYPE_OPEN_CHANNEL,
		'OPEN' => self::IM_TYPE_OPEN,
		'COPILOT' => self::IM_TYPE_COPILOT,
		'COLLAB' => self::IM_TYPE_COLLAB,
		'OPEN_COLLAB' => self::IM_TYPE_OPEN_COLLAB,
		'EXTERNAL' => self::IM_TYPE_EXTERNAL
	];

	// Default entity types
	public const
		ENTITY_TYPE_VIDEOCONF = 'VIDEOCONF',
		ENTITY_TYPE_GENERAL = 'GENERAL',
		ENTITY_TYPE_FAVORITE = 'FAVORITE',
		ENTITY_TYPE_GENERAL_CHANNEL = 'GENERAL_CHANNEL',
		ENTITY_TYPE_PRIVATE_AI_ASSISTANT = 'AI_ASSISTANT_PRIVATE'
	;

	//OPENLINES
	public const
		ENTITY_TYPE_LINE = 'LINES', //OPERATOR
		ENTITY_TYPE_LIVECHAT = 'LIVECHAT'; //USER

	protected const ENTITY_TYPES = [
		self::ENTITY_TYPE_LINE,
		self::ENTITY_TYPE_LIVECHAT,
		self::ENTITY_TYPE_FAVORITE,
		self::ENTITY_TYPE_VIDEOCONF,
	];

	public const NON_CACHED_FIELDS = ['MESSAGE_COUNT', 'USER_COUNT', 'LAST_MESSAGE_ID'];

	// Backed by chat params (see Chat\Param\Params), which maintains its own cache.
	// Keeping them in the Chat cache lets fill() rerun their side-effecting setters on
	// cache-load and, if the cached value is stale, wipes the param from the shared
	// Params singleton. Access is served lazily from Params.
	private const CHAT_PARAM_BACKED_FIELDS = [
		'MANAGE_MESSAGES_AUTO_DELETE',
		'MANAGE_GUEST_INVITES',
		'MANAGE_DELETE',
		'THREADS_ENABLED',
		'MANAGE_THREAD_CREATE',
		'MANAGE_THREAD_POST',
	];

	public const
		MANAGE_RIGHTS_NONE = 'NONE',
		MANAGE_RIGHTS_MEMBER = 'MEMBER',
		MANAGE_RIGHTS_OWNER = 'OWNER',
		MANAGE_RIGHTS_MANAGERS = 'MANAGER'
	;

	/**
	 * Thresholds a thread rule takes. NONE is not among them on purpose: "nobody" is said by the
	 * switch of the chat, and a rule set to NONE would not come back when threads are turned on again.
	 */
	public const THREAD_MANAGE_RIGHTS = [
		self::MANAGE_RIGHTS_MEMBER,
		self::MANAGE_RIGHTS_MANAGERS,
		self::MANAGE_RIGHTS_OWNER,
	];

	public const ROLE_OWNER = 'OWNER';
	public const ROLE_MANAGER = 'MANAGER';
	public const ROLE_MEMBER = 'MEMBER';
	public const ROLE_GUEST = 'GUEST';
	public const ROLE_NONE = 'NONE';

	private const CHUNK_SIZE = 1000;
	/** Chats one selection of the relations of a user covers ({@see self::fillSelfRelations()}). */
	private const SELF_RELATIONS_CHUNK = 300;
	protected const EXTRANET_CAN_SEE_HISTORY = true;
	protected const EXTRANET_CAN_SEE_HISTORY_ON_EXPLICIT_ADD = false;
	protected const MAX_USERS_TO_DISABLE_DELETE_MESSAGE = 50;

	protected array $accessCache = [];

	protected ?int $chatId = null;

	/**
	 * Dialog Id:
	 * 		chatNNN - chat,
	 * 		sgNNN - socnet group,
	 * 		crmNNN - crm chat,
	 * 		NNN - recipient user.
	 */
	protected ?string $dialogId = null;

	/**
	 * Message type:
	 * 	@see \IM_MESSAGE_SYSTEM = S - notification,
	 * 	@see \IM_MESSAGE_PRIVATE = P - private chat,
	 * 	@see \IM_MESSAGE_CHAT = S - group chat,
	 * 	@see \IM_MESSAGE_OPEN = O - open chat,
	 * 	@see \IM_MESSAGE_OPEN_LINE = L - open line chat.
	 */
	protected ?string $type = null;

	protected ?int $authorId = null;

	protected ?string $title = null;

	protected ?string $description = null;

	protected ?string $color = null;

	protected int $parentChatId = 0;

	protected int $parentMessageId = 0;

	protected ?bool $extranet = null;

	// Phase 0 (task 718250): superadmin project chat access
	protected ?bool $hasManageCapability = null;

	/**
	 * Request-scoped cache for the lazy {@see self::getHasManageCapability()} path, keyed by
	 * "chatId:viewerId". Collapses repeated lazy resolutions of the same chat for the same viewer
	 * (e.g. the same chat re-serialized through several instances) into a single event dispatch.
	 * @var array<string, bool>
	 */
	// Phase 0 (task 718250): superadmin project chat access
	private static array $manageCapabilityCache = [];

	protected ?int $avatarId = null;

	protected ?int $pinMessageId = null;

	protected ?int $callType = null;

	protected ?string $callNumber = null;

	protected ?string $entityType = null;

	protected ?string $entityId = null;

	protected ?string $entityData1 = null;

	protected ?string $entityData2 = null;

	/** Keeps only one flag - Silent mode flag for Open Lines (Y|N). */
	protected ?string $entityData3 = null;

	protected ?int $diskFolderId = null;

	protected ?Folder $diskFolder = null;

	protected ?int $messageCount = null;

	protected ?int $userCount = null;

	protected ?int $prevMessageId = null;

	protected ?int $lastMessageId = null;
	protected ?int $lastFileId = null;
	protected ?DateTime $dateMessage = null;

	protected ?int $markedId = null;
	protected ?string $role = null;

	protected ?string $aliasName = null;

	protected ?string $lastMessageStatus = null;

	protected ?DateTime $dateCreate = null;

	protected ?string $manageUsersAdd = null;
	protected ?string $manageUsersDelete = null;

	protected ?string $manageUI = null;

	protected ?string $manageSettings = null;

	protected ?string $manageMessages = null;

	protected ?array $usersIds = null;

	protected ?int $messagesAutoDeleteDelay = null;

	protected ?Params $chatParams = null;

	/** @var Registry<Message>  */
	protected Registry $messageRegistry;

	protected ?Im\V2\Relation\ChatRelations $chatRelations = null;

	protected Background $background;
	protected TextFieldEnabled $textFieldEnabled;

	protected RelationProvider $relationProvider;

	protected bool $isFilledNonCachedData = false;
	protected bool $isDiskFolderFilled = false;
	protected ?CallToken $callToken = null;

	/**
	 * @param int|array|EO_Chat|null $source
	 */
	public function __construct($source = null, ?Context $context = null)
	{
		$this->setContext($context);
		$this->initByDefault();

		if (!empty($source))
		{
			$this->load($source);
		}

		$this->messageRegistry = new Registry;
	}

	//region Users
	//endregion

	//region Relations
	//endregion

	/**
	 * @param int|null $chatId
	 * @return static
	 */
	public static function getInstance(?int $chatId): self
	{
		if (!isset($chatId))
		{
			return new Im\V2\Chat\NullChat();
		}

		return ChatFactory::getInstance()->getChatById($chatId);
	}

	/**
	 * The same chats {@see self::getInstance()} hands out one by one, brought into its cache in one
	 * selection. A prefetch and nothing more: every chat is still taken with getInstance().
	 *
	 * @param int[] $chatIds
	 */
	public static function fillInstances(array $chatIds): void
	{
		ChatFactory::getInstance()->fillChats($chatIds);
	}

	public static function cleanCache(int $id, bool $cleanStaticCache = true): void
	{
		$cacheLevel = $cleanStaticCache ? Im\V2\Cache\CacheLevel::All : Im\V2\Cache\CacheLevel::Persistent;

		ChatFactory::getInstance()->cleanCache($id, $cacheLevel);
		Im\V2\Chat\EntityLink::cleanCache($id);
	}

	public static function cleanAccessCache(int $chatId): void
	{
		$instance = self::getFromStaticCache($chatId);
		if (isset($instance))
		{
			$instance->accessCache = [];
		}
	}

	public function save(): Result
	{
		$id = $this->getChatId();
		$result = $this->defaultSave();

		if (!$result->isSuccess())
		{
			return $result;
		}

		if ($id === null && $this->getChatId() !== null)
		{
			// The id may have been asked for before the chat existed, and the cache keeps that absence
			self::cleanCache($this->getChatId());
		}
		elseif ($id !== null && ($result->getResult()['IS_CHANGES'] ?? true) === true)
		{
			self::cleanCache($id, false);
		}

		if ($this->getChatParams()->isCreated())
		{
			$this->getChatParams()->saveWithNewChatId($this->getChatId());
		}
		else
		{
			$this->getChatParams()->save();
		}

		return $result;
	}

	public function getStartId(?int $userId = null): int
	{
		$relationStartId = RelationCollection::getStartId(
			$userId ?? $this->getContext()->getUserId(),
			$this->getChatId()
		);

		return max($relationStartId, $this->getHistoryStartId());
	}

	/**
	 * The border left by a cleanup for everyone. It lives on the chat, not on the relations, because the
	 * content stays in the database until the scheduled cleanup takes it, and until then a reader without
	 * a relation (open chats and channels are readable without membership) would have no border at all.
	 */
	public function getHistoryStartId(): int
	{
		return (int)($this->getChatParams()->get(Params::HISTORY_START_ID)?->getValue() ?? 0);
	}

	/**
	 * The highest border a cleanup for oneself has left on the relation of any member: the point up to
	 * which a message may be hidden from somebody without being hidden from everybody. Kept on the chat
	 * so that a delivery to the readers of the chat can tell, without a read of the relations, that no
	 * one has cleared past the message it carries - the case nearly every delivery is. A member who came
	 * in after the message with the history hidden has a border of their own above it that is not part
	 * of this one: the delivery reaches them as it did before the cleanup existed.
	 */
	public function getSelfHistoryStartId(): int
	{
		return (int)($this->getChatParams()->get(Params::SELF_HISTORY_START_ID)?->getValue() ?? 0);
	}

	/**
	 * Whether a message of this chat was cleared for everyone: unreachable already, while its content
	 * waits for the scheduled cleanup.
	 */
	public function isMessageBehindHistoryBorder(int $messageId): bool
	{
		return $messageId < $this->getHistoryStartId();
	}

	/**
	 * The same question asked for one reader: besides the border a cleanup for everyone has left on the
	 * chat, a member who has cleared the history for themselves stands above their own.
	 */
	public function isMessageBehindUserHistoryBorder(int $messageId, int $userId): bool
	{
		return $this->isMessageBehindHistoryBorder($messageId) || $this->getStartId($userId) > $messageId;
	}

	public function isExist(): bool
	{
		return isset($this->chatId);
	}

	public function isCounterIncrementAllowed(): bool
	{
		return !empty($this->getRecentSections());
	}

	public function shouldAddToRecent(): bool
	{
		return !empty($this->getRecentSections());
	}

	public function needToSendTaskCreationMessage(): bool
	{
		return true;
	}

	public function needToSendCalendarCreationMessage(): bool
	{
		return true;
	}

	public function getRecentSections(): array
	{
		return ServiceLocator::getInstance()
			->get(Chat\Type\TypeRegistry::class)
			->getRecentSectionsMinusExclusions($this->getChatType(), $this->hasParent())
		;
	}

	public function getRecentSectionsForGuest(): array
	{
		return $this->getRecentSections();
	}

	public function add(array $params): AddResult
	{
		return new AddResult();
	}

	public function containsCollaber(): bool
	{
		return (bool)$this->getChatParams()->get(Params::CONTAINS_COLLABER)?->getValue();
	}

	public function containsGuest(): bool
	{
		return (bool)$this->getChatParams()->get(Params::CONTAINS_GUEST)?->getValue();
	}

	public function containsCopilot(): bool
	{
		return false;
	}

	protected function setUserIds(?array $userIds): self
	{
		$this->usersIds = $this->getValidUsersToAdd($userIds ?? []);

		return $this;
	}

	public function getUserIds(): ?array
	{
		return $this->usersIds;
	}

	public function getAllUserIdsForMention(): array
	{
		return $this->getRelations()->filterActiveMembers()->getUserIds();
	}

	public function getAliasName(): ?string
	{
		return $this->aliasName;
	}

	public function setAliasName(string $aliasName): self
	{
		$this->aliasName = $aliasName;

		return $this;
	}

	public function prepareAliasToLoad($alias): ?string
	{
		if (is_string($alias))
		{
			return $alias;
		}

		if ($alias === null)
		{
			return null;
		}

		return $alias['ALIAS'] ?? null;
	}

	public function getMarkedId(): int
	{
		if (!isset($this->markedId))
		{
			$dialogId = $this->getDialogId();
			if ($dialogId === null)
			{
				return 0;
			}

			$this->markedId = Im\Recent::getMarkedId($this->getContext()->getUserId(), $this->getType(), $dialogId);
		}

		return $this->markedId;
	}

	public function setMarkedId(?int $markedId): self
	{
		$this->markedId = $markedId;
		return $this;
	}

	public function markFilledNonCachedData(bool $isFilledNonCachedData): self
	{
		$this->isFilledNonCachedData = $isFilledNonCachedData;

		return $this;
	}



	public function getRole(): string
	{
		if (isset($this->role))
		{
			return $this->role;
		}

		$selfRelation = $this->getSelfRelation();
		$this->role = $selfRelation?->getRole() ?? self::ROLE_GUEST;

		return $this->role;
	}

	public function checkColor(): Result
	{
		if (!Color::isSafeColor($this->color))
		{
			CGlobalCounter::Increment('im_chat_color_id', CGlobalCounter::ALL_SITES, false);
			$chatColorId = CGlobalCounter::GetValue('im_chat_color_id', CGlobalCounter::ALL_SITES);
			$this->color = Color::getCodeByNumber($chatColorId);
		}

		return new Result();
	}

	public function setChatParams(array $chatParams = []): self
	{
		$this->chatParams = Chat\Param\Params::loadWithoutChat($chatParams);

		return $this;
	}

	public function getChatParams(): Params
	{
		$this->chatParams ??= $this->getId() !== null
			? Params::getInstance($this->getId())
			: Params::loadWithoutChat([])
		;

		return $this->chatParams;
	}

	//region Access & Permissions

	final public function checkAccess(?int $userId = null): Im\V2\AccessCheckResult
	{
		$userId = $this->getUserId($userId);

		if (isset($this->accessCache[$userId]))
		{
			return $this->accessCache[$userId];
		}

		if (!$userId || !$this->getChatId())
		{
			$this->accessCache[$userId] = Im\V2\AccessCheckResult::denied(new Im\V2\AccessError(ChatError::NOT_FOUND));

			return $this->accessCache[$userId];
		}

		$access = Im\V2\AccessCheckResult::fromResult($this->checkAccessInternal($userId));
		if ($this->hasParent() && $this->requiresParentMembership())
		{
			$parentAccess = $this->getParentChat()?->checkAccess($userId);
			if ($parentAccess !== null && !$parentAccess->isSuccess())
			{
				$access = $parentAccess;
			}
		}

		return $this->accessCache[$userId] = $access;
	}

	protected function checkAccessInternal(int $userId): Result
	{
		return (new Result())->addError(new ChatError(ChatError::ACCESS_DENIED));
	}

	protected function getUserId($user): int
	{
		$userId = 0;
		if ($user === null)
		{
			$userId = $this->getContext()->getUserId();
		}
		elseif (is_numeric($user))
		{
			$userId = (int)$user;
		}
		elseif ($user instanceof User)
		{
			$userId = $user->getId();
		}

		return $userId;
	}


	//endregion

	//region Message

	/**
	 * @return Registry<Message>
	 */
	public function getMessageRegistry(): Registry
	{
		return $this->messageRegistry;
	}

	/**
	 * @param int $messageId
	 * @return Message|null
	 */
	public function getMessage(int $messageId): ?Message
	{
		if (isset($this->messageRegistry[$messageId]))
		{
			return $this->messageRegistry[$messageId];
		}

		$message = new Message;
		$message->setRegistry($this->messageRegistry);

		$loadResult = $message->load($messageId);
		if ($loadResult->isSuccess())
		{
			return $message;
		}

		return null;
	}

	public function sendMessage(Message $message, ?SendingConfig $sendingConfig = null): SendResult
	{
		$result = new SendResult();

		$this->prepareMessage($message);
		$sendingConfig ??= new SendingConfig();

		$sendService = (new SendingService($sendingConfig))->setContext($message->getContext());
		$onBeforeResult = $this->onBeforeMessageSend($message, $sendingConfig);
		if (!$onBeforeResult->isSuccess())
		{
			return $result->addErrors($onBeforeResult->getErrors());
		}

		$checkUuidResult = $sendService->checkDuplicateByUuid($message);
		if (!$checkUuidResult->isSuccess())
		{
			return $result->addErrors($checkUuidResult->getErrors());
		}

		$data = $checkUuidResult->getResult();
		if (!empty($data['messageId']))
		{
			return $result->setMessageId((int)$data['messageId']);
		}

		$message->autocompleteParams($sendingConfig);

		$eventResult = $sendService->fireEventBeforeSend($this, $message);
		if (!$eventResult->isSuccess())
		{
			return $result->addErrors($eventResult->getErrors());
		}

		if ($message->getChatId() !== $this->getId()) // The target chat was changed in the event handler
		{
			return $this->processSendToOtherChat($message, $sendingConfig);
		}

		if ($message->isCompletelyEmpty())
		{
			return $result->addError(new MessageError(MessageError::EMPTY_MESSAGE));
		}

		$message->uploadFileFromText();

		$saveResult = $message->save();
		if (!$saveResult->isSuccess())
		{
			return $result->addErrors($saveResult->getErrors());
		}

		$promise = BackgroundJobPromise::deferJob(fn () => $this->onAfterMessageSend($message, $sendService));

		return $result->setMessageId($message->getId())->setPromise($promise);
	}

	public function onAfterMessageUpdate(Message $message): Result
	{
		Sync\Logger::getInstance()->add(
			new Sync\Event(Sync\Event::ADD_EVENT, Sync\Event::UPDATED_MESSAGE_ENTITY, $message->getId()),
			fn () => $this->getRelations()->getUserIds(),
			$this
		);

		return new Result();
	}

	public function onBeforeMentionsChange(Message\Send\Mention\MentionChange $mentionChange): Result
	{
		return new Result();
	}

	public function onAfterMessagesDelete(MessageCollection $messages, DeletionMode $deletionMode): Result
	{
		$this->recomputeCollabPreviewSourceAfterMessagesDelete($messages);

		return new Result();
	}

	protected function recomputeCollabPreviewSourceAfterMessagesDelete(MessageCollection $messages): void
	{
		if ($this->getCollabAncestorIdForPreviewSource() === null)
		{
			return;
		}

		$deletedMessageIds = $messages->getIds();
		if (empty($deletedMessageIds))
		{
			return;
		}

		ServiceLocator::getInstance()
			->get(Im\V2\Recent\PreviewSource\CollabPreviewSourcePointerService::class)
			->recomputeForDeletedMessages((int)$this->getChatId(), $deletedMessageIds)
		;
	}

	public function onAfterMessagesRead(MessageCollection $messages, int $readerId): Result
	{
		$this->logReadToSync($readerId);

		return new Result();
	}

	/**
	 * Writes a read sync record (Sync\Event ADD_EVENT / CHAT_ENTITY) for catch-up sync
	 * of clients — including the mobile app local DB via im.v2.Sync.list (an offline
	 * device that missed the pull restores state on the next sync session).
	 *
	 * Extracted from {@see onAfterMessagesRead} so that programmatic event-free read
	 * primitives ({@see \Bitrix\Im\V2\Reading\Reader::readExactly}) can give a durable
	 * sync signal WITHOUT publishing a typed read event (loop-safety: the typed event is
	 * sent by {@see \Bitrix\Im\V2\Chat\ExternalChat::onAfterMessagesRead}).
	 */
	public function logReadToSync(int $readerId): void
	{
		Sync\Logger::getInstance()->add(
			new Sync\Event(Sync\Event::ADD_EVENT, Sync\Event::CHAT_ENTITY, $this->getChatId()),
			$readerId,
			$this
		);
	}

	public function onAfterAllMessagesRead(int $readerId): Result
	{
		Sync\Logger::getInstance()->add(
			new Sync\Event(Sync\Event::ADD_EVENT, Sync\Event::CHAT_ENTITY, $this->getChatId()),
			$readerId,
			$this
		);

		return new Result();
	}

	/**
	 * @see \Bitrix\Im\V2\Chat\Cleanup\ChatContentCollector::cleanupChatBasics
	 */
	public function onAfterDelete(): void
	{
		(new AfterDeleteEvent(ChatDto::fromChat($this)))->send();
	}

	protected function onBeforeMessageSend(Message $message, SendingConfig $config): Result
	{
		if (
			!$message->isSystem()
			&& !$this->getContext()->getUser()->isBot()
			&& !$message->getChat()->getTextFieldEnabled()->get()
		)
		{
			return (new Result())->addError(new ChatError(ChatError::TEXT_FIELD_DISABLED));
		}

		return new Result();
	}

	public function getPullRecipients(): RelationCollection
	{
		return $this->getRelations()->filterActive();
	}

	public function getUsersToNotify(): RelationCollection
	{
		return $this->getRelations()->filterActiveMembers();
	}

	protected function onAfterMessageSend(Message $message, SendingService $sendingService): void
	{
		$authorContext = $message->getContext();
		$sendingConfig = $sendingService->getConfig();

		$sendingService->updateMessageUuid($message);
		$this->processMessageAnalyticsOnAfterSend($message, $sendingConfig->getSendMessageAnalyticsType());

		if ($sendingConfig->convertMode())
		{
			return;
		}

		$this->updateStateAfterMessageSend($message, $sendingConfig);

		$this->getMentionService($sendingConfig)->setContext($authorContext)->onMessageSend($message);
		$counters = $this->updateCountersAfterMessageSend($message, $sendingConfig);

		if ($this->hasParent())
		{
			$this->updateParentStateAfterMessageSend($message, $sendingConfig);
		}
		$this->getPushService($message, $sendingConfig)->setContext($authorContext)->sendPush($counters);
		$sendingService->fireEventAfterMessageSend($this, $message);
		(new Im\V2\Link\LinkFacade($sendingConfig))->setContext($authorContext)->saveLinksFromMessage($message);
		$this->transcribeFilesAfterMessageSend($message);
		ServiceLocator::getInstance()->get(IndexService::class)->onMessageSend($message, $this);
	}

	protected function transcribeFilesAfterMessageSend(Message $message): void
	{
		if (
			!(new Restriction())->isAutoTaskActive()
			|| $message->getParams()->isSet(Message\Params::FORWARD_ID)
		)
		{
			return;
		}

		$skippedFileIds = $this->getFileIdsToSkipTranscription($message);

		/** @var FileItem $file */
		foreach ($message->getFiles() as $file)
		{
			if (isset($skippedFileIds[$file->getId()]))
			{
				continue;
			}

			if ($file->isTranscribable())
			{
				$transcribeManager = new Im\V2\Integration\AI\Transcription\TranscribeManager(
					$file->getOriginalFileId(),
					$file->getId(),
					$message->getChatId(),
					$message->getMessageId()
				);

				$transcribeManager->setContext($message->getContext())->transcribeFile();

				return;
			}
		}
	}

	/**
	 * Neither the audio block nor the file block has a place for a transcription: they render the file
	 * themselves and carry no transcription text or button, so recognition of such a file would be paid
	 * for with nowhere to show the result. The gallery keeps its old behaviour - the block is older than
	 * these two. A file the message also carries as a plain attachment is transcribed as before: the
	 * attachment does have a place to show it.
	 *
	 * @return array<int, true>
	 */
	private function getFileIdsToSkipTranscription(Message $message): array
	{
		$builder = $message->getBlocksBuilder();
		if ($builder === null)
		{
			return [];
		}

		$blockFileIds = array_merge(
			$builder->getFilesOfType(BlockType::Audio),
			$builder->getFilesOfType(BlockType::File),
		);
		$attachmentFileIds = $message->getParams()->isSet(Message\Params::FILE_ID)
			? $message->getParams()->get(Message\Params::FILE_ID)->getValue()
			: []
		;

		return array_fill_keys(array_diff($blockFileIds, $attachmentFileIds), true);
	}

	protected function processMessageAnalyticsOnAfterSend(Message $message, string $sendMessageAnalyticsType): void
	{
		$messageAnalytics = (new MessageAnalytics($message));

		$messageAnalytics->addSendMessage($sendMessageAnalyticsType);
		if ($message->hasMentionAll())
		{
			$messageAnalytics->addMentionAll();
		}
	}

	protected function processSendToOtherChat(Message $message, SendingConfig $config): SendResult
	{
		$newConfig = clone $config;
		$newConfig->skipFireEventBeforeMessageNotifySend();

		return $message->getChat()->sendMessage($message, $config);
	}

	protected function prepareMessage(Message $message): void
	{
		$message
			->setRegistry($this->messageRegistry)
			->setContextUser($message->getAuthorId() ?: $this->getContext()->getUserId())
			->setChatId($this->getId())
			->setChat($this)
			->filterMessageText()
		;
	}

	protected function updateStateAfterMessageSend(Message $message, SendingConfig $sendingConfig): Result
	{
		$result = new Result();
		$this->updateChatAfterMessageSend($message);
		$this->logToSyncAfterMessageSend($message);
		(new Im\V2\Message\Sticker\Recent\RecentSticker())->setContext($message->getContext())->add($message);

		if (!$sendingConfig->addRecent())
		{
			return $result;
		}

		$this->updateRecentAfterMessageSend($message, $sendingConfig);
		$this->updateRelationsAfterMessageSend($message);

		return $result;
	}

	protected function updateParentStateAfterMessageSend(Message $message, SendingConfig $sendingConfig): Result
	{
		$counterRecipientRelations =
			$this
				->getUsersToNotify()
				->filterByUserIds($this->getCounterRecipients($sendingConfig))
		;
		$raiseUserIds = $counterRecipientRelations->filterNotifySubscribed()->getUserIds();
		$metaUserIds = $counterRecipientRelations->filterExcludingUserIds($raiseUserIds)->getUserIds();

		$parentChat = $this->getParentChat();
		Recent::raiseChat(
			$parentChat,
			$parentChat->getRelationsByUserIds($raiseUserIds),
			new DateTime(),
			previewSource: $this->buildCollabPreviewSourcePiggyback($message),
			addMissing: !($this instanceof Chat\CommentChat),
		);

		$this->markParentMessageAsUpdated($parentChat, $raiseUserIds);

		ServiceLocator::getInstance()->get(AncestorContextSender::class)->send($this, $metaUserIds);

		return new Result();
	}

	/**
	 * EVENT-01: a change of a discussion marks its root post as updated, so the delta page brings
	 * the fresh discussion data along with the post. The context of the record is the parent chat:
	 * with the discussion itself as context the log filter would drop the event.
	 *
	 * @param int[] $raiseUserIds
	 */
	protected function markParentMessageAsUpdated(Chat $parentChat, array $raiseUserIds): void
	{
		$parentMessageId = $this->getParentMessageId();

		if ($parentMessageId <= 0 || empty($raiseUserIds) || !$parentChat->allowsComments())
		{
			return;
		}

		Sync\Logger::getInstance()->add(
			new Sync\Event(Sync\Event::ADD_EVENT, Sync\Event::UPDATED_MESSAGE_ENTITY, $parentMessageId),
			$raiseUserIds,
			$parentChat
		);
	}

	protected function buildCollabPreviewSourcePiggyback(Message $message): ?Im\V2\Recent\PreviewSource\CollabPreviewSourcePiggyback
	{
		if (!Im\V2\Application\Features::isCollabPreviewSourceEnabled())
		{
			return null;
		}

		$newMessageId = (int)$message->getId();
		if ($newMessageId <= 0)
		{
			return null;
		}

		$parentChat = $this->getParentChat();
		if ($parentChat === null)
		{
			return null;
		}

		// Direct send into a collab direct child: this chat is the source, the new message is the winner.
		// Attach the message as an in-process hint so the realtime update builds the preview directly,
		// skipping the per-recipient pointer read and Message re-hydration.
		if ($this->isCollabType($parentChat->getType()))
		{
			return Im\V2\Recent\PreviewSource\CollabPreviewSourcePiggyback::forNewMessage(
				(int)$parentChat->getId(),
				(int)$this->getChatId(),
				$newMessageId,
				$message,
			);
		}

		// Thread send: the winner is the parent channel; displayed is the channel's own last message,
		// since thread replies do not change the channel's own messages (uniform across recipients).
		$collabChat = $parentChat->getParentChat();
		if ($collabChat !== null && $this->isCollabType($collabChat->getType()))
		{
			$channelLastOwnMessageId = (int)($parentChat->getLastMessageId() ?? 0);

			return Im\V2\Recent\PreviewSource\CollabPreviewSourcePiggyback::forChannelRollup(
				(int)$collabChat->getId(),
				(int)$parentChat->getId(),
				$channelLastOwnMessageId,
			);
		}

		return null;
	}

	protected function isCollabType(string $type): bool
	{
		return $type === self::IM_TYPE_COLLAB || $type === self::IM_TYPE_OPEN_COLLAB;
	}

	protected function updateChatAfterMessageSend(Message $message): Result
	{
		$countMessageBeforeUpdate = $this->getMessageCount();
		\Bitrix\Im\Model\ChatTable::update($this->getId(), [
			'MESSAGE_COUNT' => new \Bitrix\Main\DB\SqlExpression('?# + 1', 'MESSAGE_COUNT'),
			'LAST_MESSAGE_ID' => $message->getId(),
		]);
		$this->messageCount = $countMessageBeforeUpdate + 1;
		$this->lastMessageId = $message->getId();

		/**
		 * We need to clear the static cache due to the side effects of the withContext method due to cloning an object in it.
		 * @see ContextCustomer::withContext
		 *
		 * This is a temporary solution.
		 * TODO: Fix the issue with cloning an object in withContext method
		 */
		$this->updateStaticCacheInstance([
			'LAST_MESSAGE_ID' => $this->lastMessageId,
			'MESSAGE_COUNT' => $this->messageCount
		]);


		return new Result();
	}

	protected function updateStaticCacheInstance(array $fields): void
	{
		$id = $this->getChatId();
		if ($id)
		{
			self::getFromStaticCache($id)?->onAfterOrmUpdate($fields);
		}
	}

	protected function updateRecentAfterMessageSend(Message $message, SendingConfig $config): Result
	{
		if (!$this->shouldAddToRecent())
		{
			return new Result();
		}

		$usersToAddToRecent = $this->getUsersToAddToRecent();
		$this->updateRecentItems($message);

		if ($config->skipAuthorAddRecent())
		{
			unset($usersToAddToRecent[$message->getAuthorId()]);
		}

		$this->addToRecent($usersToAddToRecent, $message);

		return new Result();
	}

	protected function getUsersToAddToRecent(): array
	{
		return Recent::getUsersOutOfRecent($this);
	}

	protected function updateRecentItems(Message $message): void
	{
		Im\Model\RecentTable::updateByFilter(
			['=ITEM_CID' => $this->getId()],
			$this->getUpdatedFieldsForRecent($message)
		);
	}

	protected function addToRecent(array $users, Message $message): Result
	{
		if (empty($users))
		{
			return new Result();
		}

		$fields = [];

		foreach ($users as $userId)
		{
			$field = $this->getFieldsForRecent($userId, $message);
			if (!empty($field))
			{
				$fields[] = $field;
			}
		}

		$this->insertRecent($fields);

		return new Result();
	}

	protected function insertRecent(array $fields): void
	{
		Im\Model\RecentTable::multiplyInsertWithoutDuplicate(
			$fields,
			['DEADLOCK_SAFE' => true, 'UNIQUE_FIELDS' => ['USER_ID', 'ITEM_TYPE', 'ITEM_ID']]
		);
	}

	protected function getFieldsForRecent(int $userId, Message $message): array // todo: refactor
	{
		$relationId = $this->getRelations()->getByUserId($userId, $this->getId())?->getId();

		if ($relationId === null)
		{
			return [];
		}

		return [
			'USER_ID' => $userId,
			'ITEM_TYPE' => $this->getType(),
			'ITEM_ID' => $this->getId(),
			'ITEM_MID' => $message->getId(),
			'ITEM_CID' => $this->getId(),
			'ITEM_RID' => $relationId,
			'DATE_MESSAGE' => $message->getDateCreate(),
			'DATE_LAST_ACTIVITY' => $message->getDateCreate(),
			'DATE_UPDATE' => $message->getDateCreate(),
		];
	}

	protected function getUpdatedFieldsForRecent(Message $message): array
	{
		return [
			'ITEM_MID' => $message->getId(),
			'DATE_MESSAGE' => $message->getDateCreate(),
			'DATE_UPDATE' => $message->getDateCreate(),
			'DATE_LAST_ACTIVITY' => $message->getDateCreate(),
		];
	}

	protected function updateRelationsAfterMessageSend(Message $message): Result
	{
		$this->getRelations()
			->getByUserId($message->getActionContextUserId(), $this->getId())
			?->setLastId($message->getId())
			?->setLastSendMessageId($message->getId())
			?->save()
		;

		return new Result();
	}

	protected function updateCountersAfterMessageSend(Message $message, SendingConfig $sendingConfig): Im\V2\Reading\Counter\Entity\UsersCounterMap
	{
		$counterRecipients = $this->getCounterRecipients($sendingConfig);

		if ($sendingConfig->skipAuthorAddRecent())
		{
			unset($counterRecipients[$message->getAuthorId()]);
		}

		$pullRecipients = $this->getPullRecipients();
		$recipientRelations = $pullRecipients
			->filter(fn (Relation $relation) => isset($counterRecipients[$relation->getUserId()]))
		;

		return $this->getNewMessageHandler()->handleWithCounters(
			$message,
			$recipientRelations,
			$pullRecipients->getUserIds(),
		);
	}

	protected function getCounterRecipients(SendingConfig $sendingConfig): array
	{
		if (!$this->isCounterIncrementAllowed() || $sendingConfig->skipCounterIncrements() || !$sendingConfig->addRecent())
		{
			return [];
		}

		$allowedRecipients = $sendingConfig->counterRecipients();
		$counterRecipients = $this->getUsersToNotify()->getUserIds();
		if ($allowedRecipients !== null)
		{
			$counterRecipients = array_intersect_key($counterRecipients, $allowedRecipients);
		}

		return $counterRecipients;
	}

	protected function logToSyncAfterMessageSend(Message $message): Result
	{
		if (!$this->shouldAddToRecent())
		{
			return new Result();
		}

		Sync\Logger::getInstance()->add(
			new Sync\Event(Sync\Event::ADD_EVENT, Sync\Event::MESSAGE_ENTITY, $message->getId()),
			$this->getRelations()->getUserIds(),
			$this
		);
		Sync\Logger::getInstance()->add(
			new Sync\Event(Sync\Event::ADD_EVENT, Sync\Event::CHAT_ENTITY, $this->getId()),
			$this->getRelations()->getUserIds(),
			$this
		);

		return new Result();
	}

	protected function getMentionService(SendingConfig $config): MentionService
	{
		return new MentionService($config);
	}

	/**
	 * @param Message $message
	 * @return Result
	 */
	public function updateMessage(Message $message): Result
	{
		$message->setRegistry($this->messageRegistry);

		$result = new Result;

		//todo: updating process here

		return $result;
	}

	/**
	 * @param Message $message
	 * @return Result
	 */
	public function deleteMessage(Message $message): Result
	{
		//todo: drop process here
		$result = new Result;

		return $result;
	}

	/**
	 * Drawn in portions of {@see self::SELF_RELATIONS_CHUNK}: a caller such as the sync of an offline
	 * client names as many chats as its page of the journal carries, and a single IN of all of them is
	 * a statement the driver may refuse.
	 *
	 * @param static[] $chats
	 * @param int|null $userId
	 * @return void
	 */
	public static function fillSelfRelations(array $chats, ?int $userId = null): void
	{
		$userId ??= Im\V2\Entity\User\User::getCurrent()->getId();
		$chatIds = [];
		foreach ($chats as $chat)
		{
			$chatIds[] = $chat->getId();
		}

		if (empty($chatIds))
		{
			return;
		}

		$relationEntities = [];

		foreach (array_chunk($chatIds, self::SELF_RELATIONS_CHUNK) as $chunk)
		{
			$query = RelationTable::query()
				->setSelect(RelationCollection::COMMON_FIELDS)
				->where('USER_ID', $userId)
				->whereIn('CHAT_ID', $chunk)
			;

			ServiceLocator::getInstance()->get(ParentChainFilterFactory::class)
				->forUser($userId, TreeOrigin::forChat('CHAT'))
				->apply($query);

			array_push($relationEntities, ...$query->fetchAll());
		}

		$relations = new RelationCollection($relationEntities);

		foreach ($chats as $chat)
		{
			$chat->getRelationFacade()?->preloadUserRelation($userId, $relations->getByUserId($userId, $chat->getId()));
		}
	}

	// Phase 0 (task 718250): superadmin project chat access
	public function setManageCapability(bool $hasManageCapability): self
	{
		$this->hasManageCapability = $hasManageCapability;

		return $this;
	}

	// Phase 0 (task 718250): superadmin project chat access
	public function getHasManageCapability(): bool
	{
		if ($this->hasManageCapability !== null)
		{
			return $this->hasManageCapability;
		}

		if (!($this instanceof Chat\ExternalChat))
		{
			$this->hasManageCapability = false;

			return $this->hasManageCapability;
		}

		// capability = rights of the current viewer, i.e. the chat context user
		$viewerId = $this->getContext()->getUserId();
		$cacheKey = $this->getId() . ':' . $viewerId;
		if (isset(self::$manageCapabilityCache[$cacheKey]))
		{
			$this->hasManageCapability = self::$manageCapabilityCache[$cacheKey];

			return $this->hasManageCapability;
		}

		$event = new Chat\ExternalChat\Event\ResolveManageCapabilityEvent(
			$this->getEntityType() ?? '',
			$viewerId,
			[$this->getId()],
		);
		$event->send();

		$this->hasManageCapability = $event->getCapabilities()[$this->getId()] ?? false;
		self::$manageCapabilityCache[$cacheKey] = $this->hasManageCapability;

		return $this->hasManageCapability;
	}

	/**
	 * Batch-fill {@see self::getHasManageCapability()} for a list of chats: one event dispatch
	 * per entity type and viewer, so serialization of chat lists does not degrade into N+1.
	 *
	 * The viewer defaults to each chat's own context user, matching the lazy
	 * {@see self::getHasManageCapability()} path, so both resolve the capability for the
	 * same "current viewer". An explicit $userId overrides this for every chat.
	 *
	 * @param static[] $chats
	 */
	// Phase 0 (task 718250): superadmin project chat access
	public static function fillManageCapability(array $chats, ?int $userId = null): void
	{
		$chatIdsByEntityTypeAndViewer = [];
		$externalChats = [];
		foreach ($chats as $chat)
		{
			if (!($chat instanceof Chat\ExternalChat))
			{
				continue;
			}

			$entityType = $chat->getEntityType();
			if ($entityType === null || $entityType === '')
			{
				continue;
			}

			$viewerId = $userId ?? $chat->getContext()->getUserId();
			$chatIdsByEntityTypeAndViewer[$entityType][$viewerId][] = $chat->getId();
			$externalChats[$chat->getId()] = $chat;
		}

		if ($externalChats === [])
		{
			return;
		}

		$capabilities = [];
		foreach ($chatIdsByEntityTypeAndViewer as $entityType => $chatIdsByViewer)
		{
			foreach ($chatIdsByViewer as $viewerId => $chatIds)
			{
				$event = new Chat\ExternalChat\Event\ResolveManageCapabilityEvent($entityType, (int)$viewerId, $chatIds);
				$event->send();
				$capabilities += $event->getCapabilities();
			}
		}

		foreach ($externalChats as $chatId => $chat)
		{
			$chat->setManageCapability($capabilities[$chatId] ?? false);
		}
	}

	public function isReadable(int $userId): bool
	{
		return true;
	}

	/**
	 * @deprecated
	 * @use \Bitrix\Im\V2\Reading\Reader::readAllInChat
	 */
	public function readAllMessages(bool $byEvent = false): Result
	{
		return $this->getReader()->readAllInChat($this->getId(), $this->getContext()->getUserId());
	}

	/**
	 * @deprecated
	 * @use \Bitrix\Im\V2\Reading\Reader::read
	 * or
	 * @use \Bitrix\Im\V2\Reading\Reader::readAllInChat
	 */
	public function readMessages(?MessageCollection $messages, bool $byEvent = false): Result
	{
		$result =
			$messages === null
				? $this->getReader()->readAllInChat($this->getId(), $this->getContext()->getUserId())
				: $this->getReader()->read($messages, $this->getContext()->getUserId(), $byEvent)
		;

		if (!$result->isSuccess())
		{
			return $result;
		}

		return new Result();
	}

	public function sendPushUpdateMessage(Message $message, bool $compositionUpdated = false): void
	{
		return;
	}

	public function startRecordVoice(): void
	{
		if (!Main\Loader::includeModule('pull'))
		{
			return;
		}

		$push = Im\V2\Message\PushFormat::formatStartRecordVoice($this);
		if ($this->getType() === self::IM_TYPE_COMMENT)
		{
			Im\V2\Service\Locator::getPullSender()->sendToCommentSubscribers($this, $push);
		}
		else
		{
			Event::add($this->getUsersForPush(), $push);
		}
		if ($this->needToSendPublicPull())
		{
			\CPullWatch::AddToStack('IM_PUBLIC_'.$this->getId(), $push);
		}
		if ($this->getType() === self::IM_TYPE_OPEN_CHANNEL)
		{
			Im\V2\Chat\OpenChannelChat::sendSharedPull($push);
		}
	}

	abstract protected function getPushService(Message $message, SendingConfig $config): PushService;

	public function getChatMessageStatus(): string
	{
		$lastMessageId = $this->getLastMessageId();

		if ($lastMessageId === 0)
		{
			return \IM_MESSAGE_STATUS_RECEIVED;
		}

		return (new Message($lastMessageId))->isNotifyRead() ? \IM_MESSAGE_STATUS_DELIVERED : \IM_MESSAGE_STATUS_RECEIVED;
	}

	public function getLastMessageViews(): array
	{
		$lastMessageViewsByGroups = $this->getLastMessageViewsByGroups();

		if (isset($lastMessageViewsByGroups['USERS'][$this->getContext()->getUserId()]))
		{
			return $lastMessageViewsByGroups['FOR_VIEWERS'];
		}

		return $lastMessageViewsByGroups['FOR_NOT_VIEWERS'];
	}

	public function getLastMessageViewsByGroups(): array
	{
		$defaultViewInfo = [
			'MESSAGE_ID' => 0,
			'FIRST_VIEWERS' => [],
			'COUNT_OF_VIEWERS' => 0,
		];
		$defaultValue = [
			'USERS' => [],
			'FOR_VIEWERS' => $defaultViewInfo,
			'FOR_NOT_VIEWERS' => $defaultViewInfo,
		];

		$viewProvider = $this->getViewProvider();

		$lastMessageInChat = $this->getLastMessageId() ?? 0;

		if ($lastMessageInChat === 0)
		{
			return $defaultValue;
		}

		$messageViewers = $viewProvider->getViewerIds($lastMessageInChat);
		$countOfView = count($messageViewers);

		$firstViewers = [];

		foreach ($messageViewers as $messageViewer)
		{
			if (count($firstViewers) >= 2)
			{
				break;
			}

			$firstViewers[$messageViewer] = $messageViewer;
		}

		$datesOfViews = $viewProvider->getDatesViewedByMessageIdsForUsers($lastMessageInChat, $firstViewers);

		$firstViewersWithDate = [];

		foreach ($firstViewers as $viewer)
		{
			$firstViewersWithDate[] = [
				'USER_ID' => $viewer,
				'USER_NAME' => Im\V2\Entity\User\User::getInstance($viewer)->getName(),
				'DATE' => $datesOfViews[$viewer] ?? null
			];
		}

		$viewsInfoByGroups = ['USERS' => $messageViewers];
		$viewInfoForViewers = [
			'MESSAGE_ID' => $lastMessageInChat,
			'FIRST_VIEWERS' => $firstViewersWithDate,
			'COUNT_OF_VIEWERS' => $countOfView - 1,
		];
		$viewInfoForNotViewers = $viewInfoForViewers;
		++$viewInfoForNotViewers['COUNT_OF_VIEWERS'];
		$viewsInfoByGroups['FOR_VIEWERS'] = $viewInfoForViewers;
		$viewsInfoByGroups['FOR_NOT_VIEWERS'] = $viewInfoForNotViewers;

		return $viewsInfoByGroups;
	}

	protected function getUsersForPush(bool $skipBot = false, bool $skipSelf = true): array
	{
		$userId = $this->getContext()->getUserId();
		$isLineChat = $this->getEntityType() === self::ENTITY_TYPE_LINE;
		$relations = $this->getRelations();
		$userIds = [];
		foreach ($relations as $relation)
		{
			if ($skipSelf && $relation->getUserId() === $userId)
			{
				continue;
			}
			if ($skipBot && $relation->getUser()->isBot())
			{
				continue;
			}
			if ($isLineChat && $relation->getUser()->isConnector())
			{
				continue;
			}
			$userIds[] = $relation->getUserId();
		}

		return $userIds;
	}

	//endregion

	//region Data storage

	/**
	 * @return array<array>
	 */
	protected static function mirrorDataEntityFields(): array
	{
		return [
			'ID' => [
				'primary' => true,
				'field' => 'chatId', /** @see Chat::$chatId */
				'set' => 'setChatId', /** @see Chat::setChatId */
				'get' => 'getChatId', /** @see Chat::getChatId */
			],
			'CHAT_ID' => [
				'alias' => 'ID',
			],
			'TYPE' => [
				'field' => 'type', /** @see Chat::$type */
				'set' => 'setType', /** @see Chat::setType */
				'get' => 'getType', /** @see Chat::getType */
				'default' => 'getDefaultType', /** @see Chat::getDefaultType */
				'beforeSave' => 'beforeSaveType', /** @see Chat::beforeSaveType */
			],
			'AUTHOR_ID' => [
				'field' => 'authorId', /** @see Chat::$authorId */
				'set' => 'setAuthorId', /** @see Chat::setAuthorId */
				'get' => 'getAuthorId', /** @see Chat::getAuthorId */
			],
			'CHAT_AUTHOR_ID' => [
				'alias' => 'AUTHOR_ID',
			],
			'COLOR' => [
				'field' => 'color', /** @see Chat::$color */
				'get' => 'getColor', /** @see Chat::getColor */
				'set' => 'setColor', /** @see Chat::setColor */
				'beforeSave' => 'checkColor', /** @see Chat::checkColor */
				// 'beforeSave' => 'validateColor', /** @see Chat::validateColor */
				//'default' => 'getDefaultColor', /** @see Chat::getDefaultColor */
			],
			'TITLE' => [
				'field' => 'title', /** @see Chat::$title */
				'set' => 'setTitle', /** @see Chat::setTitle */
				'get' => 'getTitle',  /** @see Chat::getTitle */
				'beforeSave' => 'checkTitle', /** @see Chat::checkTitle */
				//'default' => 'getDefaultTitle', /** @see Chat::getDefaultTitle */
			],
			'DESCRIPTION' => [
				'field' => 'description', /** @see Chat::$description */
				'get' => 'getDescription',  /** @see Chat::getDescription */
				'set' => 'setDescription',  /** @see Chat::setDescription */
				'nullable' => true,
			],
			'PARENT_ID' => [
				'field' => 'parentChatId', /** @see Chat::$parentChatId */
				'get' => 'getParentId',  /** @see Chat::getParentChatId */
				'set' => 'setParentId',  /** @see Chat::setParentChatId */
			],
			'PARENT_MID' => [
				'field' => 'parentMessageId', /** @see Chat::$parentMessageId */
				'get' => 'getParentMessageId',  /** @see Chat::getParentMessageId */
				'set' => 'setParentMessageId',  /** @see Chat::setParentMessageId */
			],
			'EXTRANET' => [
				'field' => 'extranet', /** @see Chat::$extranet */
				'get' => 'getExtranet',  /** @see Chat::getExtranet */
				'set' => 'setExtranet',  /** @see Chat::setExtranet */
				'default' => 'getDefaultExtranet', /** @see Chat::getDefaultExtranet */
			],
			'AVATAR' => [
				'field' => 'avatarId', /** @see Chat::$avatarId */
				'get' => 'getAvatarId',  /** @see Chat::getAvatarId */
				'set' => 'setAvatarId',  /** @see Chat::setAvatarId */
			],
			'PIN_MESSAGE_ID' => [
				'field' => 'pinMessageId', /** @see Chat::$pinMessageId */
				'get' => 'getPinMessageId',  /** @see Chat::getPinMessageId */
				'set' => 'setPinMessageId',  /** @see Chat::setPinMessageId */
			],
			'CALL_TYPE' => [
				'field' => 'callType', /** @see Chat::$callType */
				'get' => 'getCallType',  /** @see Chat::getCallType */
				'set' => 'setCallType',  /** @see Chat::setCallType */
			],
			'CALL_NUMBER' => [
				'field' => 'callNumber', /** @see Chat::$callNumber */
				'get' => 'getCallNumber',  /** @see Chat::getCallNumber */
				'set' => 'setCallNumber',  /** @see Chat::setCallNumber */
			],
			'ENTITY_TYPE' => [
				'field' => 'entityType', /** @see Chat::$entityType */
				'get' => 'getEntityType',  /** @see Chat::getEntityType */
				'set' => 'setEntityType',  /** @see Chat::setEntityType */
				'default' => 'getDefaultEntityType', /** @see Chat::getDefaultEntityType */
			],
			'ENTITY_ID' => [
				'field' => 'entityId', /** @see Chat::$entityId */
				'get' => 'getEntityId',  /** @see Chat::getEntityId */
				'set' => 'setEntityId',  /** @see Chat::setEntityId */
			],
			'ENTITY_DATA_1' => [
				'field' => 'entityData1', /** @see Chat::$entityData1 */
				'get' => 'getEntityData1',  /** @see Chat::getEntityData1 */
				'set' => 'setEntityData1',  /** @see Chat::setEntityData1 */
			],
			'ENTITY_DATA_2' => [
				'field' => 'entityData2', /** @see Chat::$entityData2 */
				'get' => 'getEntityData2',  /** @see Chat::getEntityData2 */
				'set' => 'setEntityData2',  /** @see Chat::setEntityData2 */
			],
			'ENTITY_DATA_3' => [
				'field' => 'entityData3', /** @see Chat::$entityData3 */
				'get' => 'getEntityData3',  /** @see Chat::getEntityData3 */
				'set' => 'setEntityData3',  /** @see Chat::setEntityData3 */
			],
			'DISK_FOLDER_ID' => [
				'field' => 'diskFolderId', /** @see Chat::$diskFolderId */
				'get' => 'getDiskFolderId',  /** @see Chat::getDiskFolderId */
				'set' => 'setDiskFolderId',  /** @see Chat::setDiskFolderId */
			],
			'MESSAGE_COUNT' => [
				'field' => 'messageCount', /** @see Chat::$messageCount */
				'get' => 'getMessageCount',  /** @see Chat::getMessageCount */
				'set' => 'setMessageCount',  /** @see Chat::setMessageCount */
			],
			'USER_COUNT' => [
				'field' => 'userCount', /** @see Chat::$userCount */
				'get' => 'getUserCount',  /** @see Chat::getUserCount */
				'set' => 'setUserCount',  /** @see Chat::setUserCount */
			],
			'PREV_MESSAGE_ID' => [
				'field' => 'prevMessageId', /** @see Chat::$prevMessageId */
				'get' => 'getPrevMessageId',  /** @see Chat::getPrevMessageId */
				'set' => 'setPrevMessageId',  /** @see Chat::setPrevMessageId */
			],
			'LAST_MESSAGE_ID' => [
				'field' => 'lastMessageId', /** @see Chat::$lastMessageId */
				'get' => 'getLastMessageId',  /** @see Chat::getLastMessageId */
				'set' => 'setLastMessageId',  /** @see Chat::setLastMessageId */
			],
			'LAST_MESSAGE_STATUS' => [
				'field' => 'lastMessageStatus', /** @see Chat::$lastMessageStatus */
				'get' => 'getLastMessageStatus',  /** @see Chat::getLastMessageStatus */
				'set' => 'setLastMessageStatus',  /** @see Chat::setLastMessageStatus */
				'default' => 'getDefaultLastMessageStatus', /** @see Chat::getDefaultLastMessageStatus */
			],
			'DATE_CREATE' => [
				'field' => 'dateCreate', /** @see Chat::$dateCreate */
				'get' => 'getDateCreate',  /** @see Chat::getDateCreate */
				'set' => 'setDateCreate',  /** @see Chat::setDateCreate */
				'default' => 'getDefaultDateCreate', /** @see Chat::getDefaultDateCreate */
			],
			'MANAGE_USERS_ADD' => [
				'field' => 'manageUsersAdd', /** @see Chat::$manageUsersAdd */
				'get' => 'getManageUsersAdd',  /** @see Chat::getManageUsersAdd */
				'set' => 'setManageUsersAdd',  /** @see Chat::setManageUsersAdd */
				'default' => 'getDefaultManageUsersAdd', /** @see Chat::getDefaultManageUsersAdd */
			],
			'MANAGE_USERS_DELETE' => [
				'field' => 'manageUsersDelete', /** @see Chat::$manageUsersDelete */
				'get' => 'getManageUsersDelete',  /** @see Chat::getManageUsersDelete */
				'set' => 'setManageUsersDelete',  /** @see Chat::setManageUsersDelete */
				'default' => 'getDefaultManageUsersDelete', /** @see Chat::getDefaultManageUsersDelete */
			],
			'MANAGE_UI' => [
				'field' => 'manageUI', /** @see Chat::$manageUI */
				'get' => 'getManageUI',  /** @see Chat::getManageUI */
				'set' => 'setManageUI',  /** @see Chat::setManageUI */
				'default' => 'getDefaultManageUI', /** @see Chat::getDefaultManageUI */
			],
			'MANAGE_SETTINGS' => [
				'field' => 'manageSettings', /** @see Chat::$manageSettings */
				'get' => 'getManageSettings',  /** @see Chat::getManageSettings */
				'set' => 'setManageSettings',  /** @see Chat::setManageSettings */
				'default' => 'getDefaultManageSettings', /** @see Chat::getDefaultManageSettings */
			],
			'MANAGE_MESSAGES_AUTO_DELETE' => [
				'get' => 'getManageMessagesAutoDelete',  /** @see Chat::getManageMessagesAutoDelete */
				'set' => 'setManageMessagesAutoDelete',  /** @see Chat::setManageMessagesAutoDelete */
				'default' => 'getDefaultManageMessagesAutoDelete', /** @see Chat::getDefaultManageMessagesAutoDelete */
				'skipSave' => true,
			],
			'DISAPPEARING_TIME' => [
				'field' => 'messagesAutoDeleteDelay', /** @see Chat::$messagesAutoDeleteDelay */
				'get' => 'getMessagesAutoDeleteDelay',  /** @see Chat::getMessagesAutoDeleteDelay */
				'set' => 'setMessagesAutoDeleteDelay',  /** @see Chat::setMessagesAutoDeleteDelay */
				'default' => 'getDefaultMessagesAutoDeleteDelay', /** @see Chat::getDefaultMessagesAutoDeleteDelay() */
			],
			'MESSAGES_AUTO_DELETE_DELAY' => [
				'alias' => 'DISAPPEARING_TIME',
			],
			'CAN_POST' => [
				'field' => 'manageMessages', /** @see Chat::$manageMessages */
				'get' => 'getManageMessages',  /** @see Chat::getManageMessages */
				'set' => 'setManageMessages',  /** @see Chat::setManageMessages */
				'default' => 'getDefaultManageMessages', /** @see Chat::getDefaultManageMessages */
			],
			'MANAGE_MESSAGES' => [
				'alias' => 'CAN_POST'
			],
			'MANAGE_GUEST_INVITES' => [
				'get' => 'getManageGuestInvites',  /** @see Chat::getManageGuestInvites */
				'set' => 'setManageGuestInvites',  /** @see Chat::setManageGuestInvites */
				'default' => 'getDefaultManageGuestInvites', /** @see Chat::getDefaultManageGuestInvites */
				'skipSave' => true,
			],
			'MANAGE_DELETE' => [
				'get' => 'getManageDelete',  /** @see Chat::getManageDelete */
				'set' => 'setManageDelete',  /** @see Chat::setManageDelete */
				'default' => 'getDefaultManageDelete', /** @see Chat::getDefaultManageDelete */
				'skipSave' => true,
			],
			'THREADS_ENABLED' => [
				'get' => 'getThreadsEnabled',  /** @see Chat::getThreadsEnabled */
				'set' => 'setThreadsEnabled',  /** @see Chat::setThreadsEnabled */
				'default' => 'getDefaultThreadsEnabled', /** @see Chat::getDefaultThreadsEnabled */
				'skipSave' => true,
			],
			'MANAGE_THREAD_CREATE' => [
				'get' => 'getManageThreadCreate',  /** @see Chat::getManageThreadCreate */
				'set' => 'setManageThreadCreate',  /** @see Chat::setManageThreadCreate */
				'default' => 'getDefaultManageThreadCreate', /** @see Chat::getDefaultManageThreadCreate */
				'skipSave' => true,
			],
			'MANAGE_THREAD_POST' => [
				'get' => 'getManageThreadPost',  /** @see Chat::getManageThreadPost */
				'set' => 'setManageThreadPost',  /** @see Chat::setManageThreadPost */
				'default' => 'getDefaultManageThreadPost', /** @see Chat::getDefaultManageThreadPost */
				'skipSave' => true,
			],
			'USERS' => [
				'get' => 'getUserIds',  /** @see Chat::getUserIds */
				'set' => 'setUserIds',  /** @see Chat::setUserIds */
			],
			'ALIAS' => [
				'field' => 'aliasName',
				'get' => 'getAliasName',  /** @see Chat::getAliasName */
				'set' => 'setAliasName',  /** @see Chat::setAliasName */
				'loadFilter' => 'prepareAliasToLoad', /** @see Chat::prepareAliasToLoad */
				'skipSave' => true,
			],
			'RELATIONS' => [
				'set' => 'setRelations', /** @see Chat::setRelations */
				'skipSave' => true,
			],
			'CHAT_PARAMS' => [
				'set' => 'setChatParams', /** @see Chat::setChatParams */
				'skipSave' => true,
			],
		];
	}

	/**
	 * @return string|DataManager;
	 */
	public static function getDataClass(): string
	{
		return ChatTable::class;
	}

	/**
	 * @return int|null
	 */
	public function getPrimaryId(): ?int
	{
		return $this->getChatId();
	}

	/**
	 * @param int $primaryId
	 * @return self
	 */
	public function setPrimaryId(int $primaryId): self
	{
		return $this->setChatId($primaryId);
	}

	//endregion

	//region Search

	/**
	 * Looks for chat by its parameters.
	 *
	 * @param array $params
	 * @param Context|null $context
	 * @return Result
	 */
	public static function find(array $params, ?Context $context = null): Result
	{
		$result = new Result;

		if ($params['CHAT_ID'] <= 0)
		{
			return $result->addError(new ChatError(ChatError::WRONG_PARAMETER));
		}

		$connection = \Bitrix\Main\Application::getConnection();

		$context = $context ?? Locator::getContext();

		if ($context->getUserId() == 0)
		{
			$res = $connection->query("
				SELECT
					C.ID as CHAT_ID,
					C.PARENT_ID as CHAT_PARENT_ID,
					C.PARENT_MID as CHAT_PARENT_MID,
					C.TITLE as CHAT_TITLE,
					C.AUTHOR_ID as CHAT_AUTHOR_ID,
					C.TYPE as CHAT_TYPE,
					C.AVATAR as CHAT_AVATAR,
					C.COLOR as CHAT_COLOR,
					C.ENTITY_TYPE as CHAT_ENTITY_TYPE,
					C.ENTITY_ID as CHAT_ENTITY_ID,
					C.ENTITY_DATA_1 as CHAT_ENTITY_DATA_1,
					C.ENTITY_DATA_2 as CHAT_ENTITY_DATA_2,
					C.ENTITY_DATA_3 as CHAT_ENTITY_DATA_3,
					C.EXTRANET as CHAT_EXTRANET,
					C.PREV_MESSAGE_ID as CHAT_PREV_MESSAGE_ID,
					'1' as RID,
					'Y' as IS_MANAGER
				FROM b_im_chat C
				WHERE C.ID = ".(int)$params['CHAT_ID']."
			");
		}
		else
		{
			if (empty($params['FROM_USER_ID']))
			{
				$params['FROM_USER_ID'] = $context->getUserId();
			}

			$params['FROM_USER_ID'] = (int)$params['FROM_USER_ID'];
			if ($params['FROM_USER_ID'] <= 0)
			{
				return $result->addError(new ChatError(ChatError::WRONG_SENDER));
			}

			$res = $connection->query("
				SELECT
					C.ID as CHAT_ID,
					C.PARENT_ID as CHAT_PARENT_ID,
					C.PARENT_MID as CHAT_PARENT_MID,
					C.TITLE as CHAT_TITLE,
					C.AUTHOR_ID as CHAT_AUTHOR_ID,
					C.TYPE as CHAT_TYPE,
					C.AVATAR as CHAT_AVATAR,
					C.COLOR as CHAT_COLOR,
					C.ENTITY_TYPE as CHAT_ENTITY_TYPE,
					C.ENTITY_ID as CHAT_ENTITY_ID,
					C.ENTITY_DATA_1 as CHAT_ENTITY_DATA_1,
					C.ENTITY_DATA_2 as CHAT_ENTITY_DATA_2,
					C.ENTITY_DATA_3 as CHAT_ENTITY_DATA_3,
					C.EXTRANET as CHAT_EXTRANET,
					C.PREV_MESSAGE_ID as CHAT_PREV_MESSAGE_ID,
					R.USER_ID as RID,
					R.MANAGER as IS_MANAGER
				FROM b_im_chat C
				LEFT JOIN b_im_relation R 
					ON R.CHAT_ID = C.ID 
					AND R.USER_ID = ".$params['FROM_USER_ID']."
				WHERE C.ID = ".(int)$params['CHAT_ID']."
			");
		}

		if ($row = $res->fetch())
		{
			$result->setResult([
				'ID' => (int)$row['CHAT_ID'],
				'TYPE' => $row['CHAT_TYPE'],
				'ENTITY_TYPE' => $row['CHAT_ENTITY_TYPE'],
				'ENTITY_ID' => $row['CHAT_ENTITY_ID'],
				/*'RELATIONS' => [
					(int)$row['RID'] => [
						'CHAT_ID' => (int)$row['CHAT_ID'],
						'USER_ID' => (int)$row['RID'],
						'IS_MANAGER' => $row['IS_MANAGER'],
					]
				]*/
			]);
		}

		return $result;
	}

	/**
	 * @param int $currentUserId
	 * @param int $userId
	 * @param int $limit
	 * @param int $offset
	 * @return static[]
	 */
	public static function getSharedChatsWithUser(int $userId, int $limit = 50, int $offset = 0, ?int $currentUserId = null): array
	{
		$currentUserId ??= Im\V2\Entity\User\User::getCurrent()->getId();
		//todo: change with ChatCollection
		$chats = [];
		$types = [
			self::IM_TYPE_CHAT,
			self::IM_TYPE_OPEN,
			self::IM_TYPE_CHANNEL,
			self::IM_TYPE_OPEN_CHANNEL,
			self::IM_TYPE_COLLAB,
			self::IM_TYPE_OPEN_COLLAB,
		];

		$query = Im\Model\RecentTable::query()
			->setSelect(['ITEM_ID', 'DATE_MESSAGE'])
			->registerRuntimeField(
				new Reference(
					'RELATION',
					RelationTable::class,
					Join::on('this.ITEM_ID', 'ref.CHAT_ID')
						->where('this.USER_ID', $currentUserId)
						->where('ref.USER_ID', $userId)
						->whereIn('this.ITEM_TYPE', $types),
					['join_type' => Join::TYPE_INNER]
				)
			)
			->setOrder(['DATE_MESSAGE' => 'DESC'])
			->setLimit($limit)
			->setOffset($offset)
		;

		$origin = TreeOrigin::forChat('CHAT');
		$factory = ServiceLocator::getInstance()->get(ParentChainFilterFactory::class);
		$factory->forUser($currentUserId, $origin)->apply($query);
		$factory->forUser($userId, $origin)->apply($query);

		$recentCollection = $query->fetchCollection();

		foreach ($recentCollection as $recentItem)
		{
			$chat = self::getInstance($recentItem->getItemId());
			if ($chat instanceof Im\V2\Chat\NullChat)
			{
				continue;
			}
			$chat->dateMessage = $recentItem->getDateMessage();
			$chats[$chat->getId()] = $chat;
		}

		return $chats;
	}

	//endregion


	//region Setters & Getters

	protected function setChatId(int $chatId): self
	{
		if (!$this->chatId)
		{
			$this->chatId = $chatId;
		}
		return $this;
	}

	public function getChatId(): ?int
	{
		return $this->chatId;
	}

	public function getId(): ?int
	{
		return $this->getChatId();
	}

	/**
	 * @param string $dialogId
	 * @return self
	 */
	public function setDialogId(string $dialogId): self
	{
		$this->dialogId = $dialogId;

		if (\Bitrix\Im\Common::isChatId($dialogId))
		{
			$this->setChatId((int)\Bitrix\Im\Dialog::getChatId($dialogId));
			if (!$this->getType())
			{
				$this->setType(self::IM_TYPE_CHAT);
			}
		}
		else
		{
			if (!$this->getType())
			{
				$this->setType(self::IM_TYPE_PRIVATE);
			}
		}

		return $this;
	}

	/**
	 * Allows to send mention notification.
	 * @return bool
	 */
	abstract public function allowMention(): bool;

	public function allowMentionAllChatNotification(): bool
	{
		return true;
	}

	public function filterUsersToMention(array $userIds): array
	{
		$result = [];
		$relations = $this->getRelationsByUserIds($userIds);

		foreach ($userIds as $userId)
		{
			$relation = $relations->getByUserId($userId, $this->getChatId());
			if (
				$relation !== null
				&& $relation->getNotifyBlock()
				&& \CIMSettings::GetNotifyAccess($userId, 'im', 'mention', \CIMSettings::CLIENT_SITE)
			)
			{
				$result[$userId] = $userId;
			}
		}

		return $result;
	}

	public function getDialogId(?int $contextUserId = null): ?string
	{
		if ($this->dialogId || !$this->getChatId())
		{
			return $this->dialogId;
		}

		$this->dialogId = 'chat'. $this->getChatId();

		return $this->dialogId;
	}

	public function getDialogContextId(): ?string
	{
		return $this->getDialogId();
	}

	/**
	 * @param string $contextId
	 * @param int|null $userId
	 * @return string
	 *@see Message::getContextId
	 */
	public static function getDialogIdByContextId(string $contextId, ?int $userId = null): string
	{
		$userId ??= Locator::getContext()->getUserId();

		[$dialogContextId] = explode('/', $contextId);
		if (str_starts_with($dialogContextId, 'chat'))
		{
			return $dialogContextId;
		}

		$userIds = explode(':', $dialogContextId);

		foreach ($userIds as $contextUserId)
		{
			if ((int)$contextUserId !== $userId)
			{
				return $contextUserId;
			}
		}

		return '0';
	}

	/**
	 * @param string $type
	 * @return self
	 */
	public function setType(string $type): self
	{
		if (!in_array($type, self::IM_TYPES))
		{
			if (in_array($type, array_keys(self::IM_TYPES_TRANSLATE), true))
			{
				$type = self::IM_TYPES_TRANSLATE[$type];
			}
			else
			{
				$type = $this->getDefaultType();
			}
		}

		$this->type = $type;
		return $this;
	}

	public function getType(): string
	{
		if (!$this->type)
		{
			$this->type = $this->getDefaultType();
		}

		return $this->type;
	}

	abstract protected function getDefaultType(): string;

	public function getChatType(): Chat\Type
	{
		return ServiceLocator::getInstance()->get(Chat\Type\TypeRegistry::class)
			->getByLiteralAndEntity($this->getType(), $this->getEntityType())
		;
	}

	public function requiresParentMembership(): bool
	{
		return $this->getChatType()->requiresParentMembership;
	}

	public function getCounterType(): string
	{
		return
			Main\DI\ServiceLocator::getInstance()
				->get(RecentConfigManager::class)
				->getByExtendedType($this->getExtendedType(false))
				->getCounterType()
		;
	}

	/**
	 * The counter of the chat stands for a session waiting to be taken, not for unread messages.
	 */
	public function isNonAnsweredSession(): bool
	{
		return false;
	}

	protected function beforeSaveType(): Result
	{
		$check = new Result;

		if (!in_array($this->type, self::IM_TYPES, true))
		{
			$check->addError(new ChatError(ChatError::WRONG_TYPE,'Wrong chat type'));
		}

		return $check;
	}

	// Author
	public function setAuthorId(int $authorId): self
	{
		$this->authorId = $authorId;
		return $this;
	}

	public function getAuthorId(): ?int
	{
		return $this->authorId;
	}

	public function getAuthor(): Entity\User\User
	{
		return Im\V2\Entity\User\User::getInstance($this->getAuthorId());
	}

	// Chat title
	public function setTitle(?string $title): self
	{
		$this->title = $title ? mb_substr(trim($title), 0, 255) : null;
		return $this;
	}

	public function getTitle(): ?string
	{
		return $this->title;
	}

	public function getDisplayedTitle(): ?string
	{
		return $this->title;
	}

	// Chat description
	public function setDescription(?string $description): self
	{
		$this->description = $description ? trim($description) : null;
		return $this;
	}

	public function getDescription(): ?string
	{
		return $this->description;
	}

	// Chat color
	public function setColor(?string $color): self
	{
		$this->color = $color ? trim($color) : null;
		return $this;
	}

	public function getColor(bool $forRest = false): ?string
	{
		if ($forRest)
		{
			$color = $this->color ?? '';
			return $color !== '' ? Color::getColor($color) : Color::getColorByNumber($this->getId());
		}

		return $this->color;
	}

	public function validateColor(): Result
	{
		$check = new Result;
		if (!Color::isSafeColor($this->color))
		{
			$check->addError(new ChatError(ChatError::WRONG_COLOR,'Wrong chat color'));
		}
		return $check;
	}

	public function getDefaultColor(): string
	{
		$color = '';

		return $color;
	}

	// parent chat
	public function setParentChatId(int $parentChatId): self
	{
		$this->parentChatId = $parentChatId > 0 ? $parentChatId : 0;
		return $this;
	}

	public function getParentChatId(): ?int
	{
		return $this->parentChatId;
	}

	public function hasParent(): bool
	{
		return ($this->getParentChatId() ?? 0) > 0;
	}

	public function getParentChat(): ?Chat
	{
		if (!$this->hasParent())
		{
			return null;
		}

		return Chat::getInstance($this->getParentChatId());
	}

	/**
	 * Compact parent for pull payloads that name the parent by id alone. A handler of a thread event
	 * gets the thread itself in the chat block, so the question "does the parent admit threads" has no
	 * answer in the event and is otherwise taken from a local model the client may not have filled yet.
	 * Held to what that decision needs: canHaveThreads is the very same field the full representations
	 * carry, read off the parent, and the type tells the channel family apart.
	 *
	 * A discussion and nothing else: membership in a nested chat is no membership in its parent - the
	 * member of a task chat who is not in the project is the everyday case - and the block describes
	 * the parent. The handler that reads it is the one of a thread event, so nobody else needs it.
	 *
	 * @return array|null null for a chat that is no discussion, and for a parent that no longer exists
	 */
	public function getParentChatPullFormat(): ?array
	{
		if (!$this instanceof Chat\CommentChat)
		{
			return null;
		}

		$parentChat = $this->getParentChat();

		if ($parentChat === null || $parentChat->getId() === null)
		{
			return null;
		}

		return [
			'id' => $parentChat->getId(),
			'type' => $parentChat->getExtendedType(),
			'canHaveThreads' => $parentChat->allowsComments(),
		];
	}

	public function canHaveChild(Chat $child): bool
	{
		// a short circuit, not a rule: the service refuses such a parent on its own, but only past the resolve
		// of the child type, which this spares along with the lookup of the service itself
		if (!$this->isExist())
		{
			return false;
		}

		return ServiceLocator::getInstance()
			->get(Chat\Tree\Relation\TreeRelationService::class)
			->canHaveChild($this, $child)
		;
	}

	/**
	 * Tells whether messages of this chat can carry discussions: the same structural question as
	 * canHaveChild(), narrowed to the child kind threads are made of. Single place that decides the
	 * set of thread-capable parents, so chat types answer it by the relation registry of the tree
	 * and not by overriding it.
	 */
	public function allowsComments(): bool
	{
		// a short circuit, not a rule: the service refuses such a parent on its own, and this spares two
		// ServiceLocator lookups and the resolve of the comment type on every chat of a list payload
		if (!$this->isExist())
		{
			return false;
		}

		$commentType = ServiceLocator::getInstance()
			->get(Chat\Type\TypeRegistry::class)
			->getByLiteralAndEntity(self::IM_TYPE_COMMENT, null)
		;

		return ServiceLocator::getInstance()
			->get(Chat\Tree\Relation\TreeRelationService::class)
			->canHaveChildOfType($this, $commentType)
		;
	}

	public function onBeforeAttachChild(Chat\GroupChat $childChat, int $userId): Result
	{
		return new Result();
	}

	public function onAfterAttachChild(Chat\GroupChat $childChat, int $userId): void
	{
	}

	public function onBeforeDetachChild(Chat\GroupChat $childChat, int $userId): Result
	{
		return new Result();
	}

	public function onAfterDetachChild(Chat\GroupChat $childChat, int $userId): void
	{
	}

	// parent message
	public function setParentMessageId(int $messageId): self
	{
		$this->parentMessageId = $messageId > 0 ? $messageId : 0;
		return $this;
	}

	public function getParentMessageId(): int
	{
		return $this->parentMessageId;
	}

	// extranet
	public function setExtranet(?bool $extranet): self
	{
		$this->extranet = is_bool($extranet) ? $extranet : null;
		return $this;
	}

	public function getExtranet(): ?bool
	{
		return $this->extranet;
	}

	public function getDefaultExtranet(): bool
	{
		return false;
	}

	// avatar's file Id
	public function setAvatarId(?int $avatarId): self
	{
		$this->avatarId = is_integer($avatarId) ? $avatarId : null;
		return $this;
	}

	public function getAvatarId(): ?int
	{
		return $this->avatarId;
	}

	public function getAvatar(bool $addBlankPicture = false, bool $withDomain = false): string
	{
		return (new Im\V2\Entity\File\ChatAvatar($this))->get($addBlankPicture, $withDomain);
	}

	// pined message Id
	public function setPinMessageId(?int $pinMessageId): self
	{
		$this->pinMessageId = is_integer($pinMessageId) ? $pinMessageId : null;
		return $this;
	}

	public function getPinMessageId(): ?int
	{
		return $this->pinMessageId;
	}

	// callType
	public function setCallType(?int $callType): self
	{
		$this->callType = is_integer($callType) ? $callType : null;
		return $this;
	}

	public function getCallType(): ?int
	{
		return $this->callType;
	}

	// callNumber
	public function setCallNumber(?string $callNumber): self
	{
		$this->callNumber = $callNumber ? trim($callNumber) : null;
		return $this;
	}

	public function getCallNumber(): ?string
	{
		return $this->callNumber;
	}

	// entity Type
	public function setEntityType(?string $entityType): self
	{
		$this->entityType = $entityType ? trim($entityType) : null;
		return $this;
	}

	public function getEntityType(): ?string
	{
		if ($this->entityType)
		{
			return $this->entityType;
		}

		return $this->getDefaultEntityType();
	}

	protected function getDefaultEntityType(): ?string
	{
		return null;
	}

	// entity Id
	public function setEntityId(?string $entityId): self
	{
		$this->entityId = $entityId ? trim($entityId) : null;
		return $this;
	}

	public function getEntityId(): ?string
	{
		return $this->entityId;
	}

	// entity Data1
	public function setEntityData1(?string $entityData1): self
	{
		$this->entityData1 = $entityData1 ? trim($entityData1) : null;
		return $this;
	}

	public function getEntityData1(): ?string
	{
		return $this->entityData1;
	}

	// entity Data2
	public function setEntityData2(?string $entityData2): self
	{
		$this->entityData2 = $entityData2 ? trim($entityData2) : null;
		return $this;
	}

	public function getEntityData2(): ?string
	{
		return $this->entityData2;
	}

	// entityData3
	public function setEntityData3(?string $entityData3): self
	{
		$this->entityData3 = $entityData3 ? trim($entityData3) : null;
		return $this;
	}

	public function getEntityData3(): ?string
	{
		return $this->entityData3;
	}

	// disk Folder Id
	public function setDiskFolderId(?int $diskFolderId): self
	{
		$this->diskFolderId = is_integer($diskFolderId) ? $diskFolderId : null;
		return $this;
	}

	public function getDiskFolderId(): ?int
	{
		return $this->diskFolderId;
	}

	protected function setDiskFolder(?Folder $folder): void
	{
		$this->isDiskFolderFilled = true;
		$this->diskFolder = $folder;
	}

	public function getOrCreateDiskFolder(?Storage $storage = null): ?Folder
	{
		$folder = $this->getDiskFolder();

		if ($folder === null)
		{
			$folder = $this->createDiskFolder($storage);
			$this->setDiskFolder($folder);
		}

		return $folder;
	}

	public function getStorageId(): int
	{
		return (int)Option::get('im', 'disk_storage_id', 0);
	}

	public function getDiskFolder(): ?Folder
	{
		if (!Main\Loader::includeModule('disk'))
		{
			return null;
		}

		if ($this->isDiskFolderFilled)
		{
			return $this->diskFolder;
		}

		$diskFolderId = $this->getDiskFolderId();
		$folder = null;

		if ($diskFolderId !== null && $diskFolderId !== 0)
		{
			$folder = \Bitrix\Disk\Folder::getById($diskFolderId);
			if (!($folder instanceof Folder) || (int)$folder->getStorageId() !== \CIMDisk::GetStorageId($this->chatId))
			{
				$folder = null;
			}
		}

		$this->setDiskFolder($folder);

		return $folder;
	}

	protected function createDiskFolder(?Storage $storage = null): ?Folder
	{
		$storage ??= \CIMDisk::GetStorage($this->chatId);

		if (!$storage)
		{
			return null;
		}

		$folderModel = $storage->addFolder(
			[
				'NAME' => "chat{$this->getId()}",
				'CREATED_BY' => $this->getContext()->getUserId(),
			],
			$this->getAccessCodesForDiskFolder(),
			true
		);

		if ($folderModel)
		{
			$this->setDiskFolderId($folderModel->getId())->save();
			$accessProvider = new \Bitrix\Im\Access\ChatAuthProvider;
			$accessProvider->updateChatCodesByRelations($this->getId());
		}

		return $folderModel;
	}

	protected function getAccessCodesForDiskFolder(): array
	{
		$accessProvider = new \Bitrix\Im\Access\ChatAuthProvider;
		$driver = \Bitrix\Disk\Driver::getInstance();
		$rightsManager = $driver->getRightsManager();
		$accessCodes = [];
		// allow for access code `CHATxxx`
		$accessCodes[] = [
			'ACCESS_CODE' => $accessProvider->generateAccessCode($this->getId()),
			'TASK_ID' => $rightsManager->getTaskIdByName($rightsManager::TASK_EDIT)
		];

		return $accessCodes;
	}

	// message Count
	public function setMessageCount(int $messageCount): self
	{
		$this->messageCount = $messageCount > 0 ? $messageCount : 0;
		return $this;
	}

	public function getMessageCount(): int
	{
		$this->fillNonCachedData();

		return $this->messageCount ?? 0;
	}

	// user Count
	public function setUserCount(int $userCount): self
	{
		$this->userCount = $userCount > 0 ? $userCount : 0;
		return $this;
	}

	public function getUserCount(): int
	{
		$this->fillNonCachedData();

		return $this->userCount ?? 0;
	}

	// prev Message Id
	public function setPrevMessageId(int $prevMessageId): self
	{
		$this->prevMessageId = $prevMessageId > 0 ? $prevMessageId : 0;
		return $this;
	}

	public function getPrevMessageId(): int
	{
		return $this->prevMessageId;
	}

	// last Message Id
	public function setLastMessageId(int $lastMessageId): self
	{
		$this->lastMessageId = $lastMessageId > 0 ? $lastMessageId : 0;
		return $this;
	}

	public function getLastMessageId(): ?int
	{
		$this->fillNonCachedData();

		return $this->lastMessageId;
	}

	public function getLastMessage(): ?Message
	{
		if (empty($this->getLastMessageId()))
		{
			return null;
		}

		return new Message($this->getLastMessageId());
	}

	public function getLastFileId(): int
	{
		$this->lastFileId ??= \CIMDisk::GetMaxFileId($this->getId());

		return $this->lastFileId;
	}

	// last Message Status
	public function setLastMessageStatus(?string $lastMessageStatus): self
	{
		$this->lastMessageStatus = $lastMessageStatus ? trim($lastMessageStatus) : null;
		return $this;
	}

	public function getLastMessageStatus(): ?string
	{
		return $this->lastMessageStatus;
	}

	public function getDefaultLastMessageStatus(): string
	{
		return \IM_MESSAGE_STATUS_RECEIVED;
	}

	// Create date
	public function setDateCreate(?DateTime $dateCreate): self
	{
		$this->dateCreate = $dateCreate ? $dateCreate : null;
		return $this;
	}

	public function getDateCreate(): ?DateTime
	{
		return $this->dateCreate;
	}

	public function getDefaultDateCreate(): DateTime
	{
		return new DateTime;
	}

	protected function getReader(): Im\V2\Reading\Reader
	{
		return ServiceLocator::getInstance()->get(Im\V2\Reading\Reader::class);
	}

	protected function getViewProvider(): ViewProvider
	{
		return ServiceLocator::getInstance()->get(ViewProvider::class);
	}

	protected function getCountersProvider(): Im\V2\Reading\Counter\CountersProvider
	{
		return ServiceLocator::getInstance()->get(Im\V2\Reading\Counter\CountersProvider::class);
	}

	protected function getNewMessageHandler(): Im\V2\Reading\Infrastructure\NewMessageHandler
	{
		return ServiceLocator::getInstance()->get(Im\V2\Reading\Infrastructure\NewMessageHandler::class);
	}

	/**
	 * @param array $options
	 * @return RelationCollection
	 */
	public function getRelations(): RelationCollection
	{
		return $this->getRelationFacade()?->get() ?? new RelationCollection();
	}

	public function getRawRelations(): RelationCollection
	{
		return $this->getRelationFacade()?->getRawFullRelations() ?? new RelationCollection();
	}

	/**
	 * The set is raw on purpose: the write path asks whether a row exists, and a relation hidden by the
	 * access filter would look absent, so a second relation of the same user would be created on top of it.
	 *
	 * @param int[] $userIds
	 * @return RelationCollection
	 */
	protected function getRawRelationsByUserIds(array $userIds): RelationCollection
	{
		return $this->getRelationFacade()?->getRawByUserIds($userIds) ?? new RelationCollection();
	}

	public function getRelationFacade(): ?Im\V2\Relation\ChatRelations
	{
		if ($this->getId())
		{
			$this->chatRelations ??= Im\V2\Relation\ChatRelations::getInstance($this->getId());
		}

		return $this->chatRelations;
	}

	public function getRelationsByUserIds(array $userIds): RelationCollection
	{
		return $this->getRelationFacade()?->getByUserIds($userIds) ?? new RelationCollection();
	}

	public function getRelationByReason(Reason $reason): RelationCollection
	{
		return $this->getRelationFacade()?->getByReason($reason) ?? new RelationCollection();
	}

	public function setRelations(RelationCollection $relations): self
	{
		$this->getRelationFacade()?->forceRelations($relations);

		return $this;
	}

	public function getSelfRelation(): ?Relation
	{
		return $this->getRelationFacade()?->getByUserId($this->getContext()->getUserId());
	}

	public function getRelationByUserId(int $userId): ?Relation
	{
		return $this->getRelationFacade()?->getByUserId($userId);
	}

	public function getRelationProvider(): RelationProvider
	{
		$this->relationProvider ??= new RelationProvider($this->getId() ?? 0);

		return $this->relationProvider;
	}

	public function getBackground(): Background
	{
		$this->background ??= new Background((int)$this->getId());

		return $this->background;
	}

	public function getTextFieldEnabled(): TextFieldEnabled
	{
		$this->textFieldEnabled ??= new TextFieldEnabled((int)$this->getId());

		return $this->textFieldEnabled;
	}

	public function getBotInChat(): array
	{
		$botInChat = [];
		$relations = $this->getRelations()->filterActiveMembers();
		foreach ($relations as $relation)
		{
			if ($relation->getUser()->getExternalAuthId() === Im\Bot::EXTERNAL_AUTH_ID)
			{
				$botInChat[$relation->getUserId()] = $relation->getUserId();
			}
		}

		return $botInChat;
	}

	public function isNew(): bool
	{
		return false;
	}

	public function checkTitle(): Result
	{
		return new Result;
	}

	/**
	 * @param string $manageUsersAdd MEMBER|OWNER|MANAGERS
	 * @return self
	 */
	public function setManageUsersAdd(string $manageUsersAdd): self
	{
		$manageUsersAdd = mb_strtoupper($manageUsersAdd);
		if (!in_array(
			$manageUsersAdd,
			[self::MANAGE_RIGHTS_MEMBER, self::MANAGE_RIGHTS_OWNER, self::MANAGE_RIGHTS_MANAGERS],
			true
		))
		{
			$manageUsersAdd = $this->getDefaultManageUsersAdd();
		}
		$this->manageUsersAdd = $manageUsersAdd ;

		return $this;
	}

	public function getManageUsersAdd(): ?string
	{
		return $this->manageUsersAdd;
	}


	public function getDefaultManageUsersAdd(): string
	{
		return self::MANAGE_RIGHTS_MEMBER;
	}

	/**
	 * @param string $manageUsersDelete MEMBER|OWNER|MANAGERS
	 * @return self
	 */
	public function setManageUsersDelete(string $manageUsersDelete): self
	{
		$manageUsersDelete = mb_strtoupper($manageUsersDelete);
		if (!in_array(
			$manageUsersDelete,
			[self::MANAGE_RIGHTS_MEMBER, self::MANAGE_RIGHTS_OWNER, self::MANAGE_RIGHTS_MANAGERS],
			true
		))
		{
			$manageUsersDelete = $this->getDefaultManageUsersDelete();
		}
		$this->manageUsersDelete = $manageUsersDelete ;

		return $this;
	}

	public function getManageUsersDelete(): ?string
	{
		return $this->manageUsersDelete;
	}


	public function getDefaultManageUsersDelete(): string
	{
		return self::MANAGE_RIGHTS_MANAGERS;
	}

	/**
	 * @param string $manageUI ALL|OWNER|MANAGERS
	 * @return self
	 */
	public function setManageUI(string $manageUI): self
	{
		$manageUI = mb_strtoupper($manageUI);
		if (!in_array(
			$manageUI,
			[self::MANAGE_RIGHTS_MEMBER, self::MANAGE_RIGHTS_OWNER, self::MANAGE_RIGHTS_MANAGERS],
			true
		))
		{
			$manageUI = $this->getDefaultManageUI();
		}
		$this->manageUI = $manageUI;

		return $this;
	}

	public function getManageUI(): ?string
	{
		return $this->manageUI;
	}

	public function getDefaultManageUI(): string
	{
		return self::MANAGE_RIGHTS_MEMBER;
	}

	/**
	 * @param string $manageSettings OWNER|MANAGERS
	 * @return self
	 */
	public function setManageSettings(string $manageSettings): self
	{
		$manageSettings = mb_strtoupper($manageSettings);
		if (!in_array($manageSettings, [self::MANAGE_RIGHTS_OWNER, self::MANAGE_RIGHTS_MANAGERS], true))
		{
			$manageSettings = $this->getDefaultManageSettings();
		}
		$this->manageSettings = $manageSettings ;

		return $this;
	}

	public function getManageSettings(): ?string
	{
		return $this->manageSettings;
	}

	public function getDefaultManageSettings(): string
	{
		return self::MANAGE_RIGHTS_OWNER;
	}

	public function setMessagesAutoDeleteDelay(int $messagesAutoDeleteDelay): self
	{
		if (!in_array($messagesAutoDeleteDelay, Im\V2\Message\Delete\DisappearService::TIME_WHITELIST))
		{
			$messagesAutoDeleteDelay = $this->getDefaultMessagesAutoDeleteDelay();
		}
		$this->messagesAutoDeleteDelay = $messagesAutoDeleteDelay;

		return $this;
	}

	public function getMessagesAutoDeleteDelay(): int
	{
		return $this->messagesAutoDeleteDelay ?? $this->getDefaultMessagesAutoDeleteDelay();
	}

	public function getDefaultMessagesAutoDeleteDelay(): int
	{
		return 0;
	}

	/**
	 * @deprecated
	 * @see self::setManageMessages()
	 * @param string $canPost
	 * @return $this
	 */
	public function setCanPost(string $canPost): self
	{
		return $this->setManageMessages($canPost);
	}

	/**
	 * @param string $manageMessages ALL|OWNER|MANAGER
	 * @return self
	 */
	public function setManageMessages(string $manageMessages): self
	{
		$manageMessages = mb_strtoupper($manageMessages);
		if (!in_array(
			$manageMessages,
			[
				self::MANAGE_RIGHTS_NONE,
				self::MANAGE_RIGHTS_MEMBER,
				self::MANAGE_RIGHTS_OWNER,
				self::MANAGE_RIGHTS_MANAGERS
			],
			true
		))
		{
			$manageMessages = $this->getDefaultManageMessages();
		}
		$this->manageMessages = $manageMessages;

		return $this;
	}

	public function getManageMessages(): ?string
	{
		return $this->manageMessages;
	}

	public function getDefaultManageMessages(): string
	{
		return self::MANAGE_RIGHTS_MEMBER;
	}

	/**
	 * @param string $manageGuestInvites NONE|MEMBER|OWNER|MANAGER
	 * @return self
	 */
	public function setManageGuestInvites(string $manageGuestInvites): self
	{
		$manageGuestInvites = mb_strtoupper($manageGuestInvites);

		if (!in_array(
			$manageGuestInvites,
			[
				self::MANAGE_RIGHTS_NONE,
				self::MANAGE_RIGHTS_MEMBER,
				self::MANAGE_RIGHTS_OWNER,
				self::MANAGE_RIGHTS_MANAGERS,
			],
			true
		))
		{
			return $this;
		}

		$manageGuestInvites === $this->getDefaultManageGuestInvites()
			? $this->getChatParams()?->deleteParam(Params::MANAGE_GUEST_INVITES, false)
			: $this->getChatParams()?->addParamByName(Params::MANAGE_GUEST_INVITES, $manageGuestInvites, false)
		;

		return $this;
	}

	public function getManageGuestInvites(): ?string
	{
		$manageGuestInvites = $this->getChatParams()?->get(Params::MANAGE_GUEST_INVITES);

		return
			isset($manageGuestInvites)
			? (string)$manageGuestInvites->getValue()
			: $this->getDefaultManageGuestInvites()
		;
	}

	public function getDefaultManageGuestInvites(): string
	{
		return self::MANAGE_RIGHTS_MANAGERS;
	}

	/**
	 * @param string $manageDelete NONE|MEMBER|OWNER|MANAGER
	 * @return self
	 */
	public function setManageDelete(string $manageDelete): self
	{
		$manageDelete = mb_strtoupper($manageDelete);

		if (!in_array(
			$manageDelete,
			[
				self::MANAGE_RIGHTS_NONE,
				self::MANAGE_RIGHTS_MEMBER,
				self::MANAGE_RIGHTS_OWNER,
				self::MANAGE_RIGHTS_MANAGERS,
			],
			true
		))
		{
			return $this;
		}

		$manageDelete === $this->getDefaultManageDelete()
			? $this->getChatParams()?->deleteParam(Params::MANAGE_DELETE, false)
			: $this->getChatParams()?->addParamByName(Params::MANAGE_DELETE, $manageDelete, false)
		;

		return $this;
	}

	public function getManageDelete(): ?string
	{
		$manageDelete = $this->getChatParams()?->get(Params::MANAGE_DELETE);

		return
			isset($manageDelete)
			? (string)$manageDelete->getValue()
			: $this->getDefaultManageDelete()
		;
	}

	public function getDefaultManageDelete(): string
	{
		return self::MANAGE_RIGHTS_MEMBER;
	}

	public function setThreadsEnabled(bool $threadsEnabled): self
	{
		if (!$this->storesThreadSettings())
		{
			return $this;
		}

		$threadsEnabled === $this->getDefaultThreadsEnabled()
			? $this->getChatParams()->deleteParam(Params::THREADS_ENABLED, false)
			: $this->getChatParams()->addParamByName(Params::THREADS_ENABLED, $threadsEnabled, false)
		;

		return $this;
	}

	public function getThreadsEnabled(): bool
	{
		$threadsEnabled = $this->getChatParams()->get(Params::THREADS_ENABLED);

		return isset($threadsEnabled) ? (bool)$threadsEnabled->getValue() : $this->getDefaultThreadsEnabled();
	}

	public function getDefaultThreadsEnabled(): bool
	{
		return true;
	}

	/**
	 * @param string $manageThreadCreate MEMBER|MANAGER|OWNER
	 */
	public function setManageThreadCreate(string $manageThreadCreate): self
	{
		return $this->setThreadManageRights(
			Params::MANAGE_THREAD_CREATE,
			$manageThreadCreate,
			$this->getDefaultManageThreadCreate(),
		);
	}

	public function getManageThreadCreate(): string
	{
		return $this->getThreadManageRights(Params::MANAGE_THREAD_CREATE, $this->getDefaultManageThreadCreate());
	}

	public function getDefaultManageThreadCreate(): string
	{
		return self::MANAGE_RIGHTS_MEMBER;
	}

	/**
	 * @param string $manageThreadPost MEMBER|MANAGER|OWNER
	 */
	public function setManageThreadPost(string $manageThreadPost): self
	{
		return $this->setThreadManageRights(
			Params::MANAGE_THREAD_POST,
			$manageThreadPost,
			$this->getDefaultManageThreadPost(),
		);
	}

	public function getManageThreadPost(): string
	{
		return $this->getThreadManageRights(Params::MANAGE_THREAD_POST, $this->getDefaultManageThreadPost());
	}

	public function getDefaultManageThreadPost(): string
	{
		return self::MANAGE_RIGHTS_MEMBER;
	}

	/**
	 * Whether the value is a threshold a thread rule takes. Lives next to the list itself so every
	 * write path validates the input against the same answer; the case is free, because clients read
	 * the rules back from getPermissions() in lower case and send them back as they got them.
	 */
	public static function isThreadManageRightsValid(string $rights): bool
	{
		return in_array(mb_strtoupper($rights), self::THREAD_MANAGE_RIGHTS, true);
	}

	/**
	 * The chat whose thread settings rule here, or null where threads have no settings to read.
	 * A thread keeps none of its own: a discussion lives by the rules of the chat it belongs to, so a
	 * rule changed later reaches the discussions opened before it.
	 */
	public function getThreadSettingsChat(): ?Chat
	{
		return $this->ownsThreadSettings() ? $this : null;
	}

	/**
	 * Whether the settings are the chat's own to keep: it admits threads at all and takes them.
	 */
	private function ownsThreadSettings(): bool
	{
		return $this->acceptsThreadSettings() && $this->allowsComments();
	}

	/**
	 * The channel family takes no thread settings: its comments keep the rules they had, whatever a
	 * setting would say, so a stored value would be a dead row and a lie in the interface.
	 */
	private function acceptsThreadSettings(): bool
	{
		return !($this instanceof Chat\ChannelChat);
	}

	/**
	 * Whether a setting written now is one that will ever be read back. The reading side asks
	 * ownsThreadSettings(), so the write asks the same: a chat the tree admits no discussion under would
	 * otherwise keep a dead row and report a switch of a mechanic it does not have.
	 *
	 * Creation is the one case the two questions differ on. allowsComments() refuses a chat that does not
	 * exist yet, so before the first save only the type barrier can be asked - and the values arriving
	 * with the fields of im.v2.Chat.add keep reaching the params they are saved with.
	 */
	private function storesThreadSettings(): bool
	{
		return $this->isExist() ? $this->ownsThreadSettings() : $this->acceptsThreadSettings();
	}

	/**
	 * Whether a thread can be opened on a message of this chat, and why not when it cannot.
	 *
	 * The access to the parent message is not part of it: the caller checks it first, so a refusal
	 * here never tells the type of a chat the user cannot see.
	 */
	public function checkThreadCreateAccess(): Result
	{
		return $this->checkThreadActionAccess(Action::CreateThread, ChatError::CREATE_THREAD_ACCESS_DENIED);
	}

	/**
	 * Whether the user can write into a discussion of this chat, and why not when they cannot. Asked
	 * of the chat the discussion belongs to, the one whose rules and thresholds it lives by.
	 */
	public function checkThreadPostAccess(): Result
	{
		return $this->checkThreadActionAccess(Action::PostInThread, ChatError::POST_IN_THREAD_ACCESS_DENIED);
	}

	/**
	 * The same answer canDo() gives, told apart by reason: the clients show a different text for a
	 * portal without threads, a type that admits none, a chat with them turned off and a role too low.
	 * canDo() weighs the very same conditions and stays the authority - it is asked last, and the
	 * steps before it only name the one that refused.
	 */
	private function checkThreadActionAccess(Action $action, string $accessDeniedCode): Result
	{
		$result = new Result();

		// the channel family keeps the rules its comments have always had, at any value of the flag
		if (!$this->acceptsThreadSettings())
		{
			return $result;
		}

		if (!Im\V2\Application\Features::isChatThreadsAvailable())
		{
			return $result->addError(new ChatError(ChatError::THREADS_NOT_AVAILABLE));
		}

		if (!$this->allowsComments())
		{
			return $result->addError(new ChatError(ChatError::WRONG_PARENT_CHAT));
		}

		$settingsChat = $this->getThreadSettingsChat();

		if ($settingsChat === null || !$settingsChat->getThreadsEnabled())
		{
			return $result->addError(new ChatError(ChatError::THREADS_DISABLED));
		}

		if (!$this->canDo($action))
		{
			return $result->addError(new ChatError($accessDeniedCode));
		}

		return $result;
	}

	/**
	 * Both thread rules are stored alike, and the default is stored as the absence of the parameter:
	 * a chat left at its defaults keeps no rows of its own.
	 *
	 * The value outside the list is dropped instead of raising: this is the last barrier, and the
	 * error belongs to the validation of the input, which has somewhere to return it.
	 */
	private function setThreadManageRights(string $paramName, string $rights, string $default): self
	{
		if (!self::isThreadManageRightsValid($rights) || !$this->storesThreadSettings())
		{
			return $this;
		}

		$rights = mb_strtoupper($rights);

		$rights === $default
			? $this->getChatParams()->deleteParam($paramName, false)
			: $this->getChatParams()->addParamByName($paramName, $rights, false)
		;

		return $this;
	}

	private function getThreadManageRights(string $paramName, string $default): string
	{
		$rights = $this->getChatParams()->get($paramName);

		return isset($rights) ? (string)$rights->getValue() : $default;
	}

	/**
	 * Whether the new chat manage-rights value is stricter than the old one.
	 * Lattice (low → high strictness): MEMBER < MANAGER < OWNER < NONE.
	 */
	public static function isManageRightsTightened(string $oldRights, string $newRights): bool
	{
		static $order = [
			self::MANAGE_RIGHTS_MEMBER => 1,
			self::MANAGE_RIGHTS_MANAGERS => 2,
			self::MANAGE_RIGHTS_OWNER => 3,
			self::MANAGE_RIGHTS_NONE => 4,
		];

		return ($order[$newRights] ?? 0) > ($order[$oldRights] ?? 0);
	}

	public function setManageMessagesAutoDelete(string $manageMessagesAutoDelete): self
	{
		$manageMessagesAutoDelete = mb_strtoupper($manageMessagesAutoDelete);

		if (!in_array(
			$manageMessagesAutoDelete,
			[
				self::MANAGE_RIGHTS_NONE,
				self::MANAGE_RIGHTS_MEMBER,
				self::MANAGE_RIGHTS_OWNER,
				self::MANAGE_RIGHTS_MANAGERS,
			],
			true
		))
		{
			return $this;
		}

		if ($manageMessagesAutoDelete === $this->getDefaultManageMessagesAutoDelete())
		{
			$this
				->getChatParams()
				?->deleteParam(
					Params::MANAGE_MESSAGES_AUTO_DELETE,
					false
				)
			;
		}
		else
		{
			$this
				->getChatParams()
				?->addParamByName(
					Params::MANAGE_MESSAGES_AUTO_DELETE,
					$manageMessagesAutoDelete,
					false
				)
			;
		}

		return $this;
	}

	public function getManageMessagesAutoDelete(): ?string
	{
		$manageMessagesAutoDelete = $this->getChatParams()?->get(Params::MANAGE_MESSAGES_AUTO_DELETE);

		return
			isset($manageMessagesAutoDelete)
			? (string)$manageMessagesAutoDelete->getValue()
			: $this->getDefaultManageMessagesAutoDelete()
		;
	}

	public function getDefaultManageMessagesAutoDelete(): string
	{
		return self::MANAGE_RIGHTS_MANAGERS;
	}

	public static function getCanPostList(): array
	{
		return [
			self::MANAGE_RIGHTS_NONE => Loc::getMessage('IM_CHAT_CAN_POST_NONE'),
			self::MANAGE_RIGHTS_MEMBER => Loc::getMessage('IM_CHAT_CAN_POST_ALL_MSGVER_1'),
			self::MANAGE_RIGHTS_OWNER => Loc::getMessage('IM_CHAT_CAN_POST_OWNER_MSGVER_1'),
			self::MANAGE_RIGHTS_MANAGERS => Loc::getMessage('IM_CHAT_CAN_POST_MANAGERS_MSGVER_2')
		];
	}

	public function getCallToken(): CallToken
	{
		if (!isset($this->callToken))
		{
			$this->callToken = new CallToken($this->getId());
		}

		return $this->callToken;
	}
	//endregion

	public function isAutoJoinEnabled(): bool
	{
		return false;
	}

	public function canUserAutoJoin(?int $userId = null): bool
	{
		$userId ??= $this->getContext()->getUserId();

		return $this->isAutoJoinEnabled() && $this->checkAccess($userId)->isSuccess();
	}

	public function join(bool $withMessage = true, bool $byAutoJoin = false): self
	{
		$config = new AddUsersConfig(hideHistory: false, withMessage: $withMessage, byAutoJoin: $byAutoJoin);

		return $this->addUsers([$this->getContext()->getUserId()], $config);
	}

	public function joinBySharingLink(Im\V2\SharingLink\ChatLink $sharingLink, int $userId): self
	{
		$config = (new AddUsersConfig(hideHistory: false, withMessage: true, sharingLink: $sharingLink));

		return $this->addUsers([$userId], $config);
	}

	/**
	 * @param array $userIds
	 * @return self
	 */
	public function addUsers(array $userIds, AddUsersConfig $config = new AddUsersConfig()): self
	{
		if (empty($userIds) || !$this->getChatId())
		{
			return $this;
		}

		$this->addUsersToParentCascade($userIds, $config);

		// The HR structure sync is the authoritative source of a chat's department membership, so it is not
		// subject to the parent-membership gate: every ancestor receives the same department (tree invariant,
		// see ChatTreeDepartmentSynchronizer) and adds those members through its own structure sync, so the
		// "child members ⊆ parent members" requirement holds without an add-time ordering dependency.
		// Display still respects it via the query-time ParentChainFor*Filter.
		if ($this->hasParent() && $this->requiresParentMembership() && $config->reason !== Reason::STRUCTURE)
		{
			$userIds = $this->getParentChat()->getRelationsByUserIds($userIds)->getUserIds();
			if (empty($userIds))
			{
				return $this;
			}
		}

		$validUsers = $this->getValidUsersToAdd($userIds);
		$changes = $this->resolveRelationConflicts($validUsers, $config);

		if ($changes->isEmpty())
		{
			return $this;
		}

		$relations = $this->getRelations();
		if (!$config->isFakeAdd)
		{
			$this->addUsersToRelation($changes->getNewRelations(), $config);
			$this->processUpdateStateOnRelationsChanged($changes, $config);
		}

		$this->sendPushUsersAdd($changes->getAll(), $relations);
		if ($config->withMessage)
		{
			$this->sendMessageUsersAdd($changes->getNewMembers(), $config);
		}
		$this->addNewMembersToRecent($changes, $config);
		$this->disableUserDeleteMessage($config->skipRecent);
		$this->sendEventUsersAdd($changes->getNewRelations());
		ServiceLocator::getInstance()->get(IndexService::class)->onUsersAdded($this, $changes->getNewRelations());

		$this->onAfterUsersAdd($changes);

		return $this;
	}

	protected function addUsersToParentCascade(array $userIds, AddUsersConfig $config): void
	{
		if (!$this->shouldAddUsersToParentCascade($config))
		{
			return;
		}

		$userIds = array_map('intval', $userIds);
		$cascadeUserIds = array_filter($userIds, static fn(int $id) => $id > 0 && !$config->isHidden($id));
		if (empty($cascadeUserIds))
		{
			return;
		}

		$parentConfig = $this->getConfigForCascadeAddUsers($config);
		$this->getParentChat()->withContext($this->getContext())->addUsers($cascadeUserIds, $parentConfig);
	}

	protected function getConfigForCascadeAddUsers(AddUsersConfig $config): AddUsersConfig
	{
		return $config
			->addVisitedChatId($this->getChatId() ?? 0)
			->withOriginChat($this)
			->setManagerIds([])
			->withoutInitialMemberState()
		;
	}

	private function shouldAddUsersToParentCascade(AddUsersConfig $config): bool
	{
		// Structure (department/team) members are not pushed up the tree: each ancestor chat receives them
		// through its own mirrored department link + HR sync, which also removes them on department leave.
		// Pushing them up here would double-add with a conflicting reason and leave them stuck on ancestors.
		return $config->cascadeToParent
			&& $config->reason !== Reason::STRUCTURE
			&& $this->hasParent()
			&& $this->requiresParentMembership()
			&& !$config->isFakeAdd
			&& !$config->hasVisited($this->getParentChatId())
		;
	}

	protected function processUpdateStateOnRelationsChanged(RelationChangeSet $changes, ?AddUsersConfig $config = null): Result
	{
		$this->updateStateAfterRelationsAdd($changes->getNewRelations());
		$this->updateStateAfterMembersAdd($changes->getNewMembers());

		return $this->save();
	}

	protected function onAfterUsersAdd(RelationChangeSet $changes): Result
	{
		$cleaner = Im\V2\Relation\LazyCleaner::getInstance();
		foreach ($changes->getNewMembers() as $userId)
		{
			$cleaner->unmarkForDeletion($this->getChatId() ?? 0, $userId);
		}

		return new Result();
	}

	protected function addNewMembersToRecent(RelationChangeSet $changes, AddUsersConfig $config): void
	{
		if (!$config->addToRecent || $config->isFakeAdd)
		{
			return;
		}

		$userIds = $changes->getNewMembers();
		if (empty($userIds))
		{
			return;
		}

		ServiceLocator::getInstance()->get(Im\V2\Recent\NewMembersRecentWriter::class)->write(
			$this,
			$this->getRawRelationsByUserIds($userIds),
			$config->unreadMarkedMessageId,
		);
	}

	protected function resolveRelationConflicts(array $userIds, AddUsersConfig $config): RelationChangeSet
	{
		$changes = new RelationChangeSet();
		if (empty($userIds))
		{
			return $changes;
		}

		$usersAlreadyInChat = $this->getRawRelationsByUserIds($userIds);

		foreach ($userIds as $userId)
		{
			$relation = $usersAlreadyInChat->getByUserId($userId, $this->getId() ?? 0);
			if (!$relation)
			{
				$changes->addNewRelation($userId, $config->isHidden($userId));

				continue;
			}

			if ($relation->isHidden() && !$config->isHidden($userId))
			{
				$changes->addNewMembers($userId);
				$relation->markAsHidden(false);
				if ($config->isMuted($userId))
				{
					$relation->setNotifyBlock(true);
				}
			}
			if ($config->reason !== Reason::DEFAULT)
			{
				$relation->setReason($config->reason);
			}
		}

		$usersAlreadyInChat->save(true);
		$this->getRelationFacade()?->onAfterMembersChange();

		return $changes;
	}

	protected function sendMessageUsersAdd(array $usersToAdd, AddUsersConfig $config): void
	{
		if (empty($usersToAdd))
		{
			return;
		}

		$currentUserId = $this->getContext()->getUserId();
		$userCodes = [];
		foreach ($usersToAdd as $userId)
		{
			$userCodes[] = "[USER={$userId}][/USER]";
		}
		$userCodesString = implode(', ', $userCodes);

		$addsOnlyHimself = count($usersToAdd) === 1 && (isset($usersToAdd[$currentUserId]) || $currentUserId === 0);
		if ($addsOnlyHimself)
		{
			$userIdToAdd = current($usersToAdd);
			$userToAdd = Im\V2\Entity\User\User::getInstance($userIdToAdd);

			if ($config->bySharingLink())
			{
				$linkAuthorBbCode = Message\Text\BbCode\User::build($config->sharingLink->getAuthorId())->compile();
				$userToAddBbCode = Message\Text\BbCode\User::build($userIdToAdd)->compile();

				$messageText = Loc::getMessage(
					"IM_CHAT_SELF_JOIN_VIA_SHARING_LINK_{$userToAdd->getGender()}",
					['#LINK_AUTHOR_NAME#' => $linkAuthorBbCode, '#INVITED_USER_NAME#' => $userToAddBbCode],
				);
			}
			else
			{
				$messageText = Loc::getMessage("IM_CHAT_SELF_JOIN_{$userToAdd->getGender()}", ['#USER_NAME#' => $userCodesString]);
			}
		}
		elseif ($currentUserId === 0 && count($usersToAdd) > 1)
		{
			$messageText = Loc::getMessage('IM_CHAT_SELF_JOIN', ['#USERS_NAME#' => $userCodesString]);
		}
		else
		{
			$currentUser = Im\V2\Entity\User\User::getInstance($currentUserId);
			$type = $this instanceof Im\V2\Chat\ChannelChat ? 'CHANNEL' : 'CHAT';
			$code = "IM_{$type}_JOIN_{$currentUser->getGender()}";
			$messageText = Loc::getMessage(
				$code,
				[
					'#USER_1_NAME#' => "[USER={$currentUserId}][/USER]",
					'#USER_2_NAME#' => $userCodesString
				]
			);
		}

		$params = [
			"CODE" => 'CHAT_JOIN',
			"NOTIFY" => $this->getEntityType() === self::ENTITY_TYPE_LINE? 'Y': 'N',
		];

		if ($config->isFakeAdd)
		{
			$params['FAKE_RELATION'] = (int)array_shift($usersToAdd);
		}

		\CIMChat::AddMessage([
			'TO_CHAT_ID' => $this->getId(),
			'MESSAGE' => $messageText,
			'FROM_USER_ID' => $currentUserId,
			'SYSTEM' => 'Y',
			'RECENT_ADD' => $config->skipRecent ? 'N' : 'Y',
			'PARAMS' => $params,
			'PUSH' => 'N',
			'SKIP_USER_CHECK' => 'Y',
			'SKIP_COUNTER_INCREMENTS' => $this->getEntityType() === self::ENTITY_TYPE_LINE ? 'N' : 'Y',
		]);
	}

	protected function sendPushUsersAdd(array $usersToAdd, RelationCollection $oldRelations): void
	{
		if (empty($usersToAdd) || !\Bitrix\Main\Loader::includeModule('pull'))
		{
			return;
		}

		(new Im\V2\Pull\Event\ChatUserAdd($this, $usersToAdd))->send();
	}

	protected function updateStateAfterRelationsAdd(array $usersToAdd): self
	{
		if (empty($usersToAdd))
		{
			return $this;
		}

		foreach ($usersToAdd as $userId)
		{
			$this->clearLegacyCache((int)$userId);
		}

		\CIMDisk::ChangeFolderMembers($this->getId(), $usersToAdd);
		self::cleanAccessCache($this->getId());

		return $this;
	}

	protected function updateStateAfterMembersAdd(array $newMembers): static
	{
		if (empty($newMembers))
		{
			return $this;
		}

		if (!$this->getExtranet() && UserCollection::hasUserByType($newMembers, UserType::EXTRANET))
		{
			$this->setExtranet(true);
		}
		if (!$this->containsCollaber() && UserCollection::hasUserByType($newMembers, UserType::COLLABER))
		{
			$this->getChatParams()->addParamByName(Params::CONTAINS_COLLABER, true);
		}
		if (!$this->containsCopilot() && AIHelper::containsCopilotBot($newMembers))
		{
			$this->getChatParams()->addParamByName(Chat\Param\Params::IS_COPILOT, true);
		}
		if (UserCollection::hasUserByType($newMembers, UserType::GUEST))
		{
			if (!$this->containsGuest())
			{
				$this->getChatParams()->addParamByName(Params::CONTAINS_GUEST, true);
			}
			GuestCounter::cleanCache($this->chatId);
		}

		$userCount = $this->getRelationFacade()?->getUserCount();
		$this->setUserCount($userCount);
		$this->updateIndex();

		return $this;
	}

	protected function addUsersToRelation(array $usersToAdd, AddUsersConfig $config): void
	{
		$usersToAdd = array_filter($usersToAdd);

		if (empty($usersToAdd))
		{
			return;
		}

		$relations = $this->getRelations();
		foreach ($usersToAdd as $userId)
		{
			$relation = $this->createRelation($userId, $config);
			$relations->add($relation);
		}
		$relations->saveWithNewRelations();
		$this->getRelationFacade()?->onAfterRelationAdd($usersToAdd);

		$chatAnalytics = new Im\V2\Analytics\ChatAnalytics($this);

		foreach ($usersToAdd as $userId)
		{
			$chatAnalytics->addAddUser($config);
		}
	}

	protected function createRelation(int $userId, AddUsersConfig $config): Relation
	{
		$user = Im\V2\Entity\User\User::getInstance($userId);
		$hideHistory = $config->hideHistory ?? false;
		$hideHistory = (!static::EXTRANET_CAN_SEE_HISTORY && $user->isExtranet()) ? true : $hideHistory;
		$hideHistory = $this->mustHideHistoryOnExplicitAdd($user, $config) ? true : $hideHistory;

		$relation = new Relation();
		$relation
			->setChatId($this->getId())
			->setMessageType($this->getType())
			->setUserId($userId)
			->setLastId($this->getLastMessageId())
			->setStatus(\IM_STATUS_READ)
			->setReason($config->reason)
			->markAsHidden($config->isHidden($userId))
			->fillRestriction($hideHistory, $this)
		;
		if ($config->isManager($userId))
		{
			$relation->setManager(true);
		}
		if ($config->isMuted($userId))
		{
			$relation->setNotifyBlock(true);
		}

		return $relation;
	}

	/**
	 * Members brought in by the org structure sync always see the history: hiding it there would make
	 * linking a node change what its people can read.
	 */
	protected function mustHideHistoryOnExplicitAdd(Im\V2\Entity\User\User $user, AddUsersConfig $config): bool
	{
		if (static::EXTRANET_CAN_SEE_HISTORY_ON_EXPLICIT_ADD || $config->reason === Reason::STRUCTURE)
		{
			return false;
		}

		return $user->isExtranet() || $user->isCollaber();
	}

	protected function getValidUsersToAdd(array $userIds): array
	{
		$userIds = Group::filterAddedUsersToChatBySonetRestriction($userIds, $this->getContext()->getUserId());
		if ($this->getContext()->getUserId() !== 0)
		{
			$userIds = Im\Integration\Socialnetwork\Extranet::filterUserList($userIds, $this->getContext()->getUserId()) ?: [];
		}

		$usersToAdd = [];

		foreach ($userIds as $userId)
		{
			$userId = (int)$userId;
			if ($this->isValidToAdd($userId))
			{
				$usersToAdd[$userId] = $userId;
			}
		}

		return $usersToAdd;
	}

	protected function isValidToAdd(int $userId): bool
	{
		if ($userId <= 0)
		{
			return false;
		}

		$user = Im\V2\Entity\User\User::getInstance($userId);

		return $user->isExist() && $user->isActive();
	}

	protected function sendEventUsersAdd(array $usersToAdd): void
	{
		if (empty($usersToAdd))
		{
			return;
		}

		$dialogId = 'chat' . $this->getId();
		$chatId = $this->getId();
		$eventPayload = new \Bitrix\Im\V2\Event\EventPayload();
		$logger = new EventLog\EventLogger();
		$allUserIds = $this->getRelations()->getUserIds();

		$eventPayloads = [];
		$botSetChanged = false;

		foreach ($usersToAdd as $userId)
		{
			$relation = $this->getRelations()->getByUserId($userId, $chatId);
			if ($relation === null)
			{
				continue;
			}

			$eventPayloads[] = fn() => $eventPayload->welcomeMessage($dialogId, [
				'CHAT_ID' => $chatId,
				'USER_ID' => $userId,
			]);

			if ($relation->getUser()->isBot())
			{
				IM\Bot::onJoinChat($dialogId, [
					'CHAT_TYPE' => $this->getType(),
					'MESSAGE_TYPE' => $this->getType(),
					'BOT_ID' => $userId,
					'USER_ID' => $this->getContext()->getUserId(),
					'CHAT_ID' => $this->getId(),
					"CHAT_AUTHOR_ID" => $this->getAuthorId(),
					"CHAT_ENTITY_TYPE" => $this->getEntityType(),
					"CHAT_ENTITY_ID" => $this->getEntityId(),
					"ACCESS_HISTORY" => (int)$relation->getStartCounter() === 0,
				]);

				$botSetChanged = true;
			}
		}

		if ($botSetChanged)
		{
			// bot set changed: per-chat command list cache is stale
			Im\V2\Entity\Command\ChatCommandList::cleanCache((int)$chatId);
		}

		try
		{
			$logger->logUserChatEvent('ONIMV2JOINCHAT', $eventPayloads, $chatId, $allUserIds);
		}
		catch (\Throwable)
		{
			// Event logging should not break chat operations.
		}

		if (!empty($this->getEntityType()))
		{
			$converter = new Converter(Converter::TO_CAMEL | Converter::UC_FIRST);
			$eventCode = $converter->process($this->getEntityType());
			//$eventCode = str_replace('_', '', ucfirst(ucwords(mb_strtolower($chatEntityType), '_')));
			foreach(GetModuleEvents("im", "OnChatUserAddEntityType".$eventCode, true) as $arEvent)
			{
				ExecuteModuleEventEx($arEvent, array([
					'CHAT_ID' => $this->getId(),
					'NEW_USERS' => $usersToAdd,
				]));
			}
		}

		// Send universal event for all chat types
		if (!empty($usersToAdd))
		{
			$event = new \Bitrix\Main\Event('im', 'OnChatUserAdd', [
				'CHAT_ID' => $this->getId(),
				'NEW_USERS' => $usersToAdd,
				'CHAT' => $this,
				'ENTITY_TYPE' => $this->getEntityType(),
				'ENTITY_ID' => $this->getEntityId(),
			]);
			$event->send();
		}
	}

	public function deleteUser(int $userId, DeleteUserConfig $config = new DeleteUserConfig()): Result
	{
		$relations = clone $this->getRelations();
		$userRelation = $this->getRawRelations()->getByUserId($userId, $this->getId());
		if ($userRelation && !$relations->hasUser($userId, $this->getId()))
		{
			$relations[] = $userRelation;
		}

		if ($userRelation === null)
		{
			return (new Result())->addError(new UserError(UserError::NOT_FOUND));
		}

		// Whoever asked the structure verifies the answer afterwards, so a caller that asked in batch is
		// not made to pay for a question per member - see restoreMembersHeldByStructure().
		$verifyStructureAfterDelete = false;

		if (!$config->skipCheckReason && $userRelation->getReason() !== Reason::DEFAULT)
		{
			// The mark outlives the membership that created it, so it cannot be the whole answer: keep the
			// restriction unless the structure states the user is no longer held.
			$holdsUser = $config->structureHoldsUser ?? (new Structure($this))->holdsUser($userId);

			if ($holdsUser !== false)
			{
				return (new Result())->addError(new UserError(UserError::DELETE_FROM_STRUCTURE_SYNC));
			}

			$verifyStructureAfterDelete = $config->structureHoldsUser === null;
		}

		$deletedAuthorId = $this->getAuthorId() === $userId ? $userId : null;

		if ($deletedAuthorId !== null)
		{
			$this->changeAuthor();
		}

		$userRelation->delete();
		$this->getRelationFacade()?->onAfterRelationDelete($userId);

		try
		{
			// The relation is already gone, and every step below may throw: the search index would then
			// keep the code of a member the chat no longer holds, with nothing left to report the removal.
			ServiceLocator::getInstance()->get(IndexService::class)->onUserDeleted($this, $userId);
			$this->processUpdateStateAfterUserDelete($userId, $config)->save();
			$this->sendPushUserDelete($userId, $relations);
			$this->sendEventUserDelete($userId);
			$this->disableUserDeleteMessage($config->skipRecent);
			$this->sendMessageUserDelete($userId, $config);
			$this->sendNotificationUserDelete($userId, $config);

			(new Im\V2\Analytics\ChatAnalytics($this))->addDeleteUser();

			$this->cleanupGuestAfterUserDelete($userId, $config);
			$this->onUserDeleteCompleted($userId, $config);
		}
		catch (\Throwable $deletionError)
		{
			// The relation is gone and the steps above are the ones that tell anyone about it, so the
			// verification is owed to the deletion that happened, not to the call that reached its end.
			if ($verifyStructureAfterDelete)
			{
				$this->restoreMembersHeldByStructureQuietly([$userId], $deletedAuthorId);
			}

			throw $deletionError;
		}

		if ($verifyStructureAfterDelete)
		{
			$this->restoreMembersHeldByStructure([$userId], $deletedAuthorId);
		}

		return new Result();
	}

	/**
	 * The last step of a completed deletion, and the place for whatever a chat type does once a member
	 * has left. It runs before the verification below on purpose: the verification can put the member
	 * back, and a collab would otherwise take them out of its project while the chat holds them again.
	 */
	protected function onUserDeleteCompleted(int $userId, DeleteUserConfig $config): void
	{
	}

	/**
	 * The answer that allowed a deletion was true of the moment it was read, and a change that holds the
	 * user again right after it starts an addition sync that adds nobody - the user is still in the chat
	 * at that point. Asking once more after the deletion closes the window from both sides: an earlier
	 * change is answered here, a later one meets a chat the user has left. An unanswered question
	 * restores nobody.
	 *
	 * The restoration is a write on an answer of a moment too, so verifyRestoredMembers() checks it the
	 * same way. Both writes belong to the sync, so both are made as the system: in a collab the right to
	 * exclude a member is not the right to invite them back.
	 *
	 * @param list<int> $userIds members deleted on an answer of "not held"
	 * @param int|null $deletedAuthorId the author among them, if the deletion took the author out
	 */
	public function restoreMembersHeldByStructure(array $userIds, ?int $deletedAuthorId = null): void
	{
		if (empty($userIds))
		{
			return;
		}

		if ($this->getContext()->getUserId() !== 0)
		{
			// On this instance and not on a copy: the verification goes on working with the chat after
			// both writes, and a copy would answer from a state those writes left behind here.
			$callerContext = $this->context;
			$this->setContext((new Context())->setUserId(0));

			try
			{
				$this->restoreMembersHeldByStructure($userIds, $deletedAuthorId);
			}
			finally
			{
				$this->setContext($callerContext);
			}

			return;
		}

		$heldAgain = $this->filterHeldByStructure($userIds, true);

		if (empty($heldAgain))
		{
			return;
		}

		try
		{
			$restored = $this->addMembersHeldByStructure($heldAgain);
		}
		catch (\Throwable $restorationError)
		{
			// Relations are saved before everything the addition does about them, so a failure among
			// those steps leaves members back in the chat with a mark the structure may no longer
			// justify. What did come back is read from the relations and gets the check it is owed.
			$this->verifyRestoredMembersQuietly($this->membersOfTheChat($heldAgain), $deletedAuthorId);

			throw $restorationError;
		}

		$this->verifyRestoredMembers($restored, $deletedAuthorId);
	}

	/**
	 * The other half of the verification: what came back is asked about once more, and whoever the
	 * structure has released since is taken out again - with the author put back first, because the
	 * deletion handed the chat to a stand-in before any of this.
	 *
	 * @param list<int> $restored members the chat did take back
	 */
	private function verifyRestoredMembers(array $restored, ?int $deletedAuthorId): void
	{
		if (empty($restored))
		{
			return;
		}

		if ($deletedAuthorId !== null)
		{
			$this->restoreAuthor($deletedAuthorId);
		}

		$removedAgain = [];
		$keptByTheChat = [];

		foreach ($this->filterHeldByStructure($restored, false) as $userId)
		{
			// The answer was asked for here, so the removal carries it instead of asking per member.
			// What verifies it is the question below, asked once for the whole set.
			$this->deleteUser(
				$userId,
				new DeleteUserConfig(withMessage: false, withNotification: false, structureHoldsUser: false),
			);

			// A removal is a request too: a chat type that cancels it, or narrows it down to other
			// members, answers with an empty success. Taken for a removal, that would end the recursion
			// on a member who is still in the chat.
			if ($this->getRelations()->hasUser($userId, $this->getId()))
			{
				$keptByTheChat[] = $userId;
			}
			else
			{
				$removedAgain[] = $userId;
			}
		}

		if (!empty($keptByTheChat))
		{
			$this->reportRefusedRemoval($keptByTheChat);
		}

		$this->restoreMembersHeldByStructure($removedAgain, $deletedAuthorId);
	}

	/**
	 * The same check while the restoration that called for it is already failing: its own failure is a
	 * trace and not an exception, or the caller would hear about the compensation instead of the cause.
	 */
	private function verifyRestoredMembersQuietly(array $restored, ?int $deletedAuthorId): void
	{
		try
		{
			$this->verifyRestoredMembers($restored, $deletedAuthorId);
		}
		catch (\Throwable $verificationError)
		{
			$this->reportFailedVerification($restored, $verificationError);
		}
	}

	/**
	 * @param list<int> $userIds
	 * @return list<int> those of them the chat holds a relation for
	 */
	private function membersOfTheChat(array $userIds): array
	{
		$relations = $this->getRelations();

		return array_values(array_filter(
			$userIds,
			fn (int $userId): bool => $relations->hasUser($userId, $this->getId()),
		));
	}

	/**
	 * Adding is a request, not a fact: a chat type can refuse it or narrow it down. Counting a member it
	 * turned away as restored would be worse than losing them - the check that follows would take out of
	 * the chat a member who is not in it, and report it as a restoration.
	 *
	 * @param list<int> $userIds
	 * @return list<int> the members the chat did take back
	 */
	private function addMembersHeldByStructure(array $userIds): array
	{
		$this->addUsers(
			$userIds,
			new AddUsersConfig(hideHistory: false, withMessage: false, reason: Reason::STRUCTURE),
		);

		$restored = $this->membersOfTheChat($userIds);
		$refused = array_values(array_diff($userIds, $restored));

		if (!empty($refused))
		{
			$this->reportRefusedRestoration($refused);
		}

		return $restored;
	}

	/**
	 * The verification of a membership change that already landed, run while the call that made it is
	 * failing: its own failure is reported and not thrown, or the caller would hear about it instead of
	 * the cause. Public because the owner of the verification is whoever asked the structure, which on
	 * the batch path is the caller.
	 */
	public function restoreMembersHeldByStructureQuietly(array $userIds, ?int $deletedAuthorId): void
	{
		try
		{
			$this->restoreMembersHeldByStructure($userIds, $deletedAuthorId);
		}
		catch (\Throwable $verificationError)
		{
			$this->reportFailedVerification($userIds, $verificationError);
		}
	}

	private function reportFailedVerification(array $userIds, \Throwable $error): void
	{
		try
		{
			$this->writeFailedVerificationWarning($userIds, $error);
		}
		catch (\Throwable)
		{
			// There is nowhere left to report a broken logger to.
		}
	}

	protected function writeFailedVerificationWarning(array $userIds, \Throwable $error): void
	{
		(new LoggerFactory())->createById('im.HumanResources.RestoreMembers')?->warning(
			'The membership the company structure owns was left unverified after a failed change',
			[
				'chatId' => (int)$this->getId(),
				'userIds' => $userIds,
				'error' => $error->getMessage(),
			],
		);
	}

	/**
	 * A refusal is the end of the road for such a member: both syncs of the change have run and no event
	 * is left to notice the gap. The chat cannot overrule the refusal, so it leaves a trace - and the
	 * trace is diagnostics, so a broken logger must not undo a restoration that did succeed.
	 *
	 * @param list<int> $userIds
	 */
	private function reportRefusedRestoration(array $userIds): void
	{
		try
		{
			$this->writeRefusedRestorationWarning($userIds);
		}
		catch (\Throwable)
		{
			// There is nowhere left to report a broken logger to.
		}
	}

	/**
	 * @param list<int> $userIds
	 */
	protected function writeRefusedRestorationWarning(array $userIds): void
	{
		(new LoggerFactory())->createById('im.HumanResources.RestoreMembers')?->warning(
			'The chat refused to take back members the company structure holds',
			[
				'chatId' => (int)$this->getId(),
				'userIds' => $userIds,
			],
		);
	}

	/**
	 * The mirror of the refusal above: the structure released the member, the chat will not let them go,
	 * and the sync of that release has run. The mark left behind is harmless now that the deletion
	 * decides by the structure - and clearing it would put the member out of the structure's reach.
	 *
	 * @param list<int> $userIds
	 */
	private function reportRefusedRemoval(array $userIds): void
	{
		try
		{
			$this->writeRefusedRemovalWarning($userIds);
		}
		catch (\Throwable)
		{
			// There is nowhere left to report a broken logger to.
		}
	}

	/**
	 * @param list<int> $userIds
	 */
	protected function writeRefusedRemovalWarning(array $userIds): void
	{
		(new LoggerFactory())->createById('im.HumanResources.RestoreMembers')?->warning(
			'The chat refused to take out members the company structure has released',
			[
				'chatId' => (int)$this->getId(),
				'userIds' => $userIds,
			],
		);
	}

	/**
	 * A deletion that takes the author out hands the chat to a stand-in, and the restoration returns an
	 * ordinary member, so a chat whose owner the structure still holds would keep an owner nobody chose.
	 *
	 * Only the hand-over is undone, and only while the chat is still where it left it: an owner chosen
	 * meanwhile - by an owner change, or by the agent that reassigns the chats of a fired employee - is
	 * a decision of its own. The condition travels with the write because none of those paths locks.
	 *
	 * The stand-in keeps the manager flag: nothing here can tell a granted flag from a borrowed one.
	 */
	private function restoreAuthor(int $authorId): void
	{
		$standInAuthorId = $this->getAuthorId();

		if ($standInAuthorId === $authorId)
		{
			return;
		}

		$relation = $this->getRelations()->getByUserId($authorId, $this->getId());

		if ($relation === null)
		{
			return;
		}

		if (!ChatTable::updateAuthorIdIfUnchanged((int)$this->getId(), (int)$standInAuthorId, $authorId))
		{
			return;
		}

		// The write went by filter, so the update event did not refresh this instance: left looking
		// unsaved, the field would be written again, and unconditionally, by the next save.
		$this->onAfterOrmUpdate(['AUTHOR_ID' => $authorId]);
		$relation->setManager(true);
		$this->getRelations()->save(true);
		$this->announceRestoredAuthor($authorId);
	}

	/**
	 * The chat has an owner again and nothing has said so yet: both pushes are formed before this point
	 * - the addition even names the stand-in as the owner - and neither save announces a field. So the
	 * field goes out as a field, and the role event the way the owner change of the module sends it.
	 */
	private function announceRestoredAuthor(int $authorId): void
	{
		(new Im\V2\Pull\Event\ChatFieldsUpdate($this, ['ownerId' => $authorId]))->send();

		(new Main\Event('im', 'OnChangeUserRoles', [
			'chatId' => $this->getChatId(),
			'userIds' => [$authorId],
			'role' => self::ROLE_OWNER,
		]))->send();
	}

	/**
	 * The users the structure answered $expected about. Only an explicit answer counts on either side:
	 * unknown neither restores anybody nor takes anybody back out.
	 *
	 * @param list<int> $userIds
	 * @return list<int>
	 */
	private function filterHeldByStructure(array $userIds, bool $expected): array
	{
		$matched = [];

		foreach ((new Structure($this))->holdsUsers($userIds) as $userId => $holdsUser)
		{
			if ($holdsUser === $expected)
			{
				$matched[] = $userId;
			}
		}

		return $matched;
	}

	/**
	 * Guest-link side effects of a member removal: drop the user's bindings, optionally block
	 * re-entry via the kicker's links, revoke the leaver's authored links, tear the guest
	 * session down when no valid access remains. Harmless for plain members.
	 */
	protected function cleanupGuestAfterUserDelete(int $userId, DeleteUserConfig $config): void
	{
		$memberService = Im\V2\SharingLink\SharingLinkMemberService::getInstance();

		if ($config->blockGuestRejoin)
		{
			$actorId = $this->getContext()->getUserId();
			if ($actorId > 0 && $actorId !== $userId && Entity\User\User::getInstance($userId)->isGuest())
			{
				$memberService->blockGuestForChatLinksOfAuthor($userId, $this->getId() ?? 0, $actorId);
			}
		}

		$memberService->deleteByChatAndUser($this->getId() ?? 0, $userId);
		Im\V2\Guest\Auth\AuthorizationService::getInstance()->invalidateGuestUser($userId);
		Im\V2\Guest\GuestLinkService::getInstance()->onChatMemberDeleted($this, $userId);
	}

	public function hideUser(int $userId): Result
	{
		$relations = $this->getRelations();
		$relation = $relations->getByUserId($userId, $this->getId());
		if ($relation === null)
		{
			return (new Result())->addError(new UserError(UserError::NOT_FOUND));
		}

		$relation->markAsHidden(true)->save();
		$this->getRelationFacade()?->onAfterMembersChange();
		$this->processUpdateStateAfterMemberDelete($userId, new DeleteUserConfig())->save();
		$this->sendPushUserDelete($userId, $relations);

		return new Result();
	}

	protected function needToSendMessageUserDelete(): bool
	{
		return false;
	}

	protected function sendMessageUserDelete(int $userId, DeleteUserConfig $config): void
	{
		if (
			!$config->withMessage
			|| !$this->needToSendMessageUserDelete()
			|| $this->getChatParams()->get(Params::USER_DELETE_MESSAGE_DISABLED)?->getValue() ?? false
			|| $this->getEntityType() === 'ANNOUNCEMENT'
		)
		{
			return;
		}

		$message = $this->getUserDeleteMessageText($userId);
		if ($message === '')
		{
			return;
		}

		\CIMChat::AddMessage($this->prepareMessageParamsFromUserDelete($message, $config->skipRecent));
	}

	protected function prepareMessageParamsFromUserDelete(string $message, bool $skipRecent): array
	{
		return [
			'TO_CHAT_ID' => $this->getId(),
			'MESSAGE' => $message,
			'FROM_USER_ID' => $this->getContext()->getUserId(),
			'SYSTEM' => 'Y',
			'RECENT_ADD' => $skipRecent ? 'N' : 'Y',
			'PARAMS' => ['CODE' => 'CHAT_LEAVE', 'NOTIFY' => 'N'],
			'PUSH' => 'N',
			'SKIP_USER_CHECK' => 'Y',
			'SKIP_COUNTER_INCREMENTS' => 'Y',
		];
	}

	protected function sendNotificationUserDelete(int $userId, DeleteUserConfig $config): void
	{
		if (!$config->withNotification)
		{
			return;
		}

		if ($userId === $this->getContext()->getUserId() || $this->getContext()->getUserId() === 0)
		{
			return;
		}

		$gender = $this->getContext()->getUser()->getGender();
		$userName = $this->getContext()->getUser()->getName();
		$userName = "[USER={$this->getContext()->getUserId()}]{$userName}[/USER]";

		$notificationCallback = fn (?string $languageId = null) => Loc::getMessage(
			'IM_CHAT_KICK_NOTIFICATION_'. $gender,
			["#USER_NAME#" => $userName],
			$languageId
		);

		$notificationFields = [
			'TO_USER_ID' => $userId,
			'FROM_USER_ID' => 0,
			'NOTIFY_TYPE' => IM_NOTIFY_SYSTEM,
			'NOTIFY_MODULE' => 'im',
			'NOTIFY_TITLE' => htmlspecialcharsback(\Bitrix\Main\Text\Emoji::decode($this->getTitle())),
			'NOTIFY_MESSAGE' => $notificationCallback,
		];
		CIMNotify::Add($notificationFields);
	}

	public function getUserDeleteMessageText(int $deletedUserId): string
	{
		$currentUser = $this->getContext()->getUser();
		$currentUserId = $this->getContext()->getUserId();

		if (!$currentUser->isExist())
		{
			return '';
		}

		if ($currentUserId === $deletedUserId)
		{
			return Loc::getMessage(
				"IM_CHAT_LEAVE_{$currentUser->getGender()}_MSGVER_1",
				['#USER_ID#' => $currentUserId]
			);
		}

		return Loc::getMessage(
			"IM_CHAT_KICK_{$currentUser->getGender()}_MSGVER_1",
			['#CURRENT_USER_ID#' => $currentUserId, '#DELETED_USER_ID#' => $deletedUserId]
		);
	}

	protected function processUpdateStateAfterMemberDelete(int $deletedUserId, DeleteUserConfig $config): self
	{
		\CIMContactList::DeleteRecent($this->getId(), true, $deletedUserId, $config->withoutRead);
		\Bitrix\Im\LastSearch::delete($this->getDialogId(), $deletedUserId);
		$deletedUser = Im\V2\Entity\User\User::getInstance($deletedUserId);
		$userIds = $this->getRelations()->getUserIds();

		if (
			$deletedUser->getType() === UserType::EXTRANET
			&& $this->getExtranet()
			&& !UserCollection::hasUserByType($userIds, UserType::EXTRANET)
		)
		{
			$this->setExtranet(false);
		}

		if (
			$deletedUser->getType() === UserType::COLLABER
			&& $this->containsCollaber()
			&& !UserCollection::hasUserByType($userIds, UserType::COLLABER)
		)
		{
			$this->getChatParams()->deleteParam(Params::CONTAINS_COLLABER);
		}

		if (
			$deletedUser->getType() === UserType::GUEST
			&& $this->containsGuest()
			&& !UserCollection::hasUserByType($userIds, UserType::GUEST)
		)
		{
			$this->getChatParams()->deleteParam(Params::CONTAINS_GUEST);
		}

		if (AIHelper::containsCopilotBot([$deletedUserId]) && $this->containsCopilot())
		{
			$this->getChatParams()->deleteParam(Chat\Param\Params::IS_COPILOT);
		}

		$userCount = $this->getRelationFacade()?->getUserCount();
		$this->setUserCount($userCount);

		self::cleanAccessCache($this->getId());
		$this->updateIndex();

		$this->clearLegacyCache($deletedUserId);

		return $this;
	}

	protected function processUpdateStateAfterUserDelete(int $deletedUserId, DeleteUserConfig $config): self
	{
		$this->processUpdateStateAfterMemberDelete($deletedUserId, $config);
		\CIMDisk::ChangeFolderMembers($this->getId(), $deletedUserId, false);

		ServiceLocator::getInstance()->get(FolderCascadeHandler::class)
			->onUserLeave($this->getChatId(), $deletedUserId);

		if (Im\V2\Entity\User\User::getInstance($deletedUserId)->getType() === UserType::GUEST)
		{
			GuestCounter::cleanCache($this->chatId);
		}

		return $this;
	}

	protected function clearLegacyCache(int $userId): void
	{
		CIMContactList::CleanChatCache($userId);
	}

	protected function sendEventUserDelete(int $userId): void
	{
		$user = Im\V2\Entity\User\User::getInstance($userId);
		if ($user->isBot())
		{
			IM\Bot::onLeaveChat('chat'.$this->getId(), [
				'CHAT_TYPE' => $this->getType(),
				'MESSAGE_TYPE' => $this->getType(),
				'BOT_ID' => $userId,
				'USER_ID' => $this->getContext()->getUserId(),
				"CHAT_AUTHOR_ID" => $this->getAuthorId(),
				"CHAT_ENTITY_TYPE" => $this->getEntityType(),
				"CHAT_ENTITY_ID" => $this->getEntityId(),
			]);

			// bot set changed: per-chat command list cache is stale
			Im\V2\Entity\Command\ChatCommandList::cleanCache((int)$this->getId());
		}

		if (!empty($this->getEntityType()))
		{
			$converter = new Converter(Converter::TO_CAMEL | Converter::UC_FIRST);
			$eventCode = $converter->process($this->getEntityType());
			foreach(GetModuleEvents("im", "OnChatUserDeleteEntityType".$eventCode, true) as $arEvent)
			{
				ExecuteModuleEventEx($arEvent, array([
					'CHAT_ID' => $this->getId(),
					'USER_ID' => $userId,
				]));
			}
		}

		$eventParams = ['chatId' => $this->getId(), 'userIds' => [$userId]];
		$event = new Main\Event('im', 'OnChatUserDelete', $eventParams);
		$event->send();
	}

	protected function sendPushUserDelete(int $userId, RelationCollection $oldRelations): void
	{
		if (!\Bitrix\Main\Loader::includeModule('pull'))
		{
			return;
		}

		(new Im\V2\Pull\Event\ChatUserLeave($this, $userId, $oldRelations))->send();
	}

	public function changeAuthor(): void
	{
		$currentAuthorId = $this->getAuthorId();
		$relations = $this->getRelations();
		$authorRelation = $relations->getByUserId($currentAuthorId, $this->getId());
		if ($authorRelation !== null)
		{
			$authorRelation->setManager(false);
		}
		$otherRealUserRelation = $relations->filter(static function (Relation $relation) use ($currentAuthorId) {
			$user = $relation->getUser();

			return $user->getId() !== $currentAuthorId
				&& $user->isActive()
				&& !$user->isBot()
				&& !$user->isExtranet()
				&& !$user->isConnector()
			;
		})->getAny();

		if (!$otherRealUserRelation instanceof Relation)
		{
			return;
		}

		$this->setAuthorId($otherRealUserRelation->getUserId());
		$otherRealUserRelation->setManager(true);
		$relations->save(true);
	}

	public function setManagers(array $managerIds): self
	{
		if (!$this->getChatId() || empty($managerIds) || !count($managerIds))
		{
			return $this;
		}

		$managerIds = filter_var(
			$managerIds,
			FILTER_VALIDATE_INT,
			[
				'flags' => FILTER_REQUIRE_ARRAY,
				'options' => ['min_range' => 1],
			]
		);

		foreach ($managerIds as $key => $managerId)
		{
			if (!is_int($managerId))
			{
				unset($managerIds[$key]);
			}
		}

		$relations = $this->getRelations();

		$relationIds = [];
		$unsetManagerIds = [];
		/** @var Relation $relation */
		foreach ($relations as $relation)
		{
			if (in_array($relation->getUserId(), $managerIds, true))
			{
				$relationIds[] = $relation->getPrimaryId();
			}
			elseif ($relation->getManager())
			{
				$unsetManagerIds[] = $relation->getPrimaryId();
			}

		}

		if ($unsetManagerIds)
		{
			RelationTable::updateMulti(
				$unsetManagerIds,
				[
					'MANAGER' => 'N',
				]
			);
		}

		RelationTable::updateMulti(
			$relationIds,
			[
				'MANAGER' => 'Y',
			]
		);

		return $this;
	}

	/**
	 * Lazy load message's context phrases.
	 * @return void
	 */
	public static function loadPhrases(): void
	{
		Loc::loadMessages(__FILE__);
	}

	public function setContext(?Context $context): self
	{
		$this->defaultSaveContext($context);
		$this->role = null;

		return $this;
	}

	public function getLoadContextMessage(bool $ignoreMark = false): Message
	{
		if (!$ignoreMark)
		{
			$startMessageId = $this->getMarkedId() ?: $this->getLastId();
		}
		else
		{
			$startMessageId = $this->getLastId();
		}

		$message = (new Message($startMessageId))->setChatId($this->getId());

		if ($message->getId() === null)
		{
			return $message->setDateCreate(null);
		}

		return $message->setMessageId($startMessageId);
	}

	public function fillNonCachedData(): self
	{
		if ($this->isFilledNonCachedData)
		{
			return $this;
		}

		$this->fillActual(self::NON_CACHED_FIELDS);
		$this->isFilledNonCachedData = true;

		return $this;
	}

	public static function getRestEntityName(): string
	{
		return 'chat';
	}

	public function getEntityLink(): Im\V2\Chat\EntityLink
	{
		return Im\V2\Chat\EntityLink::getInstance($this);
	}

	public function getMessageAutoDeleteConfigs(): Im\V2\Chat\MessagesAutoDelete\MessagesAutoDeleteConfigs
	{
		return new Im\V2\Chat\MessagesAutoDelete\MessagesAutoDeleteConfigs([$this->getChatId()]);
	}

	public function getRecentConfig(): ChatRecentConfig
	{
		return new ChatRecentConfig($this);
	}

	public function getPermissions(): array
	{
		$permissions = [
			'manageUsersAdd' => mb_strtolower($this->getManageUsersAdd()),
			'manageUsersDelete' => mb_strtolower($this->getManageUsersDelete()),
			'manageUi' => mb_strtolower($this->getManageUI()),
			'manageSettings' => mb_strtolower($this->getManageSettings()),
			'manageMessages' => mb_strtolower($this->getManageMessages()),
			'manageMessagesAutoDelete' => mb_strtolower($this->getManageMessagesAutoDelete()),
			'manageGuestInvites' => mb_strtolower($this->getManageGuestInvites()),
			'manageDelete' => mb_strtolower($this->getManageDelete()),
			'canPost' => mb_strtolower($this->getManageMessages()),
		];

		// the thread rules of a chat without thread settings are not defaults but nothing at all, and a
		// thread gets the rules of its parent: the client would otherwise offer the input where the
		// server refuses it
		$threadSettingsChat = $this->getThreadSettingsChat();
		if ($threadSettingsChat !== null)
		{
			$permissions['manageThreadCreate'] = mb_strtolower($threadSettingsChat->getManageThreadCreate());
			$permissions['manageThreadPost'] = mb_strtolower($threadSettingsChat->getManageThreadPost());
		}

		return $permissions;
	}

	public function getPopupData(array $excludedList = []): PopupData
	{
		return new PopupData([
			$this->getRecentConfig(),
			(new Im\V2\Chat\Tree\ParentChatPopupItem($this))->setContext($this->getContext()),
		], $excludedList);
	}

	public function toRestFormat(array $option = []): array
	{
		$isGuest = $this->getContext()->getUser()->isGuest();
		$avatarOriginalUrl = (new Entity\File\ChatAvatar($this))->getOriginalFile()['SRC'] ?? '';

		$commonFields = [
			'avatar' => $this->getAvatar(),
			// The 'avatar' above is the 200x200 resize_cache copy, which is all a message list needs
			// and nothing a caller needs to work with the very image the user set: a chat avatar is a
			// plain b_file, so the original is made addressable next to the crop.
			'avatarId' => $this->getAvatarId() ?? 0,
			'avatarOriginalUrl' => $avatarOriginalUrl,
			'color' => $this->getColor(true),
			'description' => $this->getDescription() ?? '',
			'dialogId' => $this->getDialogId(),
			'diskFolderId' => $this->getDiskFolderId(),
			'entityData1' => $isGuest ? '' : ($this->getEntityData1() ?? ''),
			'entityData2' => $isGuest ? '' : ($this->getEntityData2() ?? ''),
			'entityData3' => $isGuest ? '' : ($this->getEntityData3() ?? ''),
			'entityId' => $isGuest ? '' : ($this->getEntityId() ?? ''),
			'entityType' => $this->getEntityType() ?? '',
			'extranet' => $this->getExtranet() ?? false,
			'containsCollaber' => (bool)$this->getChatParams()->get(Params::CONTAINS_COLLABER)?->getValue(),
			'id' => $this->getId(),
			'parentChatId' => $this->getParentChatId(),
			'parentMessageId' => $this->getParentMessageId(),
			'name' => $this->getTitle(),
			'owner' => (int)$this->getAuthorId(),
			'messageType' => $this->getType(),
			'role' => mb_strtolower($this->getRole()),
			'muteList' => $this->getMuteList(),
			'type' => $this->getExtendedType(),
			'entityLink' => $this->getEntityLink()->toRestFormat($option),
			'permissions' => $this->getPermissions(),
			// Phase 0 (task 718250): superadmin project chat access
			'hasManageCapability' => $this->getHasManageCapability(),
			'isNew' => $this->isNew(),
			'textFieldEnabled' => $this->getTextFieldEnabled()->get(),
			'backgroundId' => $this->getBackground()->get(),
			'canHaveThreads' => $this->allowsComments(),
		];

		// the switch belongs to the chat that keeps it: a thread has no switch of its own, and clients
		// decide on the section of settings by canHaveThreads
		if ($this->ownsThreadSettings())
		{
			$commonFields['threadsEnabled'] = $this->getThreadsEnabled();
		}

		if ($option['CHAT_WITH_DATE_MESSAGE'] ?? false)
		{
			$commonFields['dateMessage'] = $this->dateMessage;
		}
		if ($option['CHAT_SHORT_FORMAT'] ?? false)
		{
			return $commonFields;
		}

		$additionalFields = [
			'dateCreate' => $this->getDateCreate()?->format('c'),
			'lastMessageId' => $this->getLastMessageId(),
			'lastMessageViews' => Im\Common::toJson($this->getLastMessageViews()),
			'lastId' => $this->getLastId(),
			'managerList' => $this->getManagerList(),
			'markedId' => $this->getMarkedId(),
			'messageCount' => $this->getMessageCount(),
			'public' => $this->getPublicOption() ?? '',
			'unreadId' => $this->getUnreadId(),
			'userCounter' => $this->getUserCount(),
			'guestCount' => $this->containsGuest() ? (new GuestCounter($this))->getGuestCount() : 0,
		];

		return array_merge($commonFields, $additionalFields);
	}

	public function toPullFormat(): array
	{
		$result = [
			'id' => $this->getId(),
			'dialogId' => $this->getDialogId(),
			'parent_chat_id' => $this->getParentChatId(),
			'parent_message_id' => $this->getParentMessageId(),
			'name' => \Bitrix\Im\Text::decodeEmoji($this->getTitle()),
			'owner' => $this->getAuthorId(),
			'color' => $this->getColor(true),
			'extranet' => $this->getExtranet() ?? false,
			'contains_collaber' => (bool)$this->getChatParams()->get(Params::CONTAINS_COLLABER)?->getValue(),
			'avatar' => $this->getAvatar(true),
			'message_count' => $this->getMessageCount(),
			'call' => $this->getCallType(),
			'call_number' => $this->getCallNumber(),
			'entity_type' => $this->getEntityType(),
			'entity_id' => $this->getEntityId(),
			'entity_data_1' => $this->getEntityData1(),
			'entity_data_2' => $this->getEntityData2(),
			'entity_data_3' => $this->getEntityData3(),
			'public' => $this->getPublicOption() ?? '',
			'mute_list' => $this->getMuteList(true),
			'manager_list' => $this->getManagerList(),
			'date_create' => $this->getDateCreate(),
			'type' => $this->getExtendedType(),
			'entity_link' => $this->getEntityLink()->toRestFormat(),
			'permissions' => $this->getPermissions(),
			'isNew' => $this->isNew(),
			'message_type' => $this->getType(),
			'ai_provider' => null,
			'description' => \Bitrix\Im\Text::decodeEmoji($this->getDescription() ?? ''),
			'textFieldEnabled' => $this->getTextFieldEnabled()->get(),
			'backgroundId' => $this->getBackground()->get(),
			'guestCount' => $this->containsGuest() ? (new GuestCounter($this))->getGuestCount() : 0,
			'canHaveThreads' => $this->allowsComments(),
		];

		if ($this->ownsThreadSettings())
		{
			$result['threadsEnabled'] = $this->getThreadsEnabled();
		}

		// the key is absent, not null, for a chat without a parent: clients merge a pull block over the
		// chat they already hold, and a null would erase what a nested chat knows about its parent
		$parentChat = $this->getParentChatPullFormat();
		if ($parentChat !== null)
		{
			$result['parentChat'] = $parentChat;
		}

		return $result;
	}

	public function getMultidialogData(): array
	{
		return [];
	}

	public function getManagerList(bool $fullList = true): array
	{
		if ($fullList)
		{
			return array_values($this->getRelationFacade()?->getManagerOnly()->getUserIds() ?? []);
		}

		if ($this->getSelfRelation()?->getManager() ?? false)
		{
			return [$this->getContext()->getUserId()];
		}

		return [];
	}

	public function getMuteList(bool $fullList = false): array
	{
		if ($fullList)
		{
			$list = [];
			foreach ($this->getRelations() as $relation)
			{
				$list[$relation->getUserId()] = $relation->getNotifyBlock();
			}

			return $list;
		}

		$selfRelation = $this->getSelfRelation();

		if ($selfRelation === null)
		{
			return [];
		}

		if ($selfRelation->getNotifyBlock() ?? false)
		{
			return [$this->getContext()->getUserId()];
		}

		return [];
	}

	public function getPublicOption(): ?array
	{
		if ($this->getAliasName() === null)
		{
			return null;
		}

		return [
			'code' => $this->getAliasName(),
			'link' => Alias::getPublicLink($this->getEntityType(), $this->getAliasName())
		];
	}

	public function getExtendedType(bool $forRest = true): string
	{
		return Im\Chat::getType(
			['ID' => $this->getId(), 'TYPE' => $this->getType(), 'ENTITY_TYPE' => $this->getEntityType()],
			$forRest
		);
	}

	public function getUnreadId(): int
	{
		$selfRelation = $this->getSelfRelation();
		if ($selfRelation === null)
		{
			return 0;
		}

		return $selfRelation->getUnreadId() ?? 0;
	}

	public function getLastId(): int
	{
		$selfRelation = $this->getSelfRelation();
		if ($selfRelation === null)
		{
			return $this->getLastMessageId() ?? 0;
		}

		return $selfRelation->getLastId() ?? 0;
	}

	protected function addIndex(): self
	{
		if (!$this->getChatId())
		{
			return $this;
		}

		$index = \Bitrix\Im\Internals\ChatIndex::create()
			->setChatId($this->getChatId())
			->setTitle(mb_substr($this->getTitle() ?? '', 0, 255))
			->setUserList($this->getUserNamesForIndex())
		;
		\Bitrix\Im\Model\ChatTable::addIndexRecord($index);

		return $this;
	}

	protected function updateIndex(): self
	{
		if (!$this->getChatId())
		{
			return $this;
		}

		$index = \Bitrix\Im\Internals\ChatIndex::create()
			->setChatId($this->getChatId())
			->setUserList($this->getUserNamesForIndex())
		;
		\Bitrix\Im\Model\ChatTable::updateIndexRecord($index);

		return $this;
	}

	private function getUserNamesForIndex(): array
	{
		$relations = RelationCollection::find(['CHAT_ID' => $this->getId()], limit: 100);

		$users = [];
		foreach ($relations as $relation)
		{
			$users[] = $relation->getUser()->getName() ?? '';
		}

		return $users;
	}

	public function mute(bool $isMuted = true, ?int $userId = null): Result
	{
		$result = new Result();
		$userId ??= $this->getContext()->getUserId();
		$relation = $this->getRelationByUserId($userId);
		if (!$relation)
		{
			return $result->addError(new RelationError(RelationError::NOT_FOUND));
		}
		if ($relation->getNotifyBlock() === $isMuted)
		{
			return $result;
		}

		$relation->setNotifyBlock($isMuted)->save();

		$this->onAfterMute($isMuted, $userId);

		return $result;
	}

	protected function onAfterMute(bool $isMuted, int $userId): Result
	{
		ServiceLocator::getInstance()->get(CountersEventHandler::class)->onMuteChanged($this->getId(), $userId, $isMuted);
		$counter = $this->getCountersProvider()->getForUser($this->getId(), $userId);
		(new Im\V2\Pull\Event\ChatMute($this, $userId, $isMuted, $counter))->send();
		(new Im\V2\Chat\Event\Legacy\AfterChatMuteNotifyEvent($this, $userId, $isMuted))->send();

		$this->recomputeCollabPreviewSourceAfterMute($userId);

		return new Result();
	}

	protected function recomputeCollabPreviewSourceAfterMute(int $userId): void
	{
		ServiceLocator::getInstance()
			->get(Im\V2\Recent\PreviewSource\CollabPreviewSourcePointerService::class)
			->recomputeForSourceChatMute((int)$this->getChatId(), $userId)
		;
	}

	// Collab ancestor for the preview-source pointer: this chat if it is a collab, or its direct parent if
	// that is a collab (collab direct children hang directly off the collab); null otherwise.
	protected function getCollabAncestorIdForPreviewSource(): ?int
	{
		if ($this instanceof Im\V2\Chat\CollabChat)
		{
			return (int)$this->getChatId();
		}

		$parent = $this->getParentChat();
		if ($parent instanceof Im\V2\Chat\CollabChat)
		{
			return (int)$parent->getChatId();
		}

		return null;
	}

	/**
	 * @throws \Exception
	 */
	public function deleteChat(): Result
	{
		$result = new Result();

		if (!$this->chatId)
		{
			return $result->addError(new ChatError(ChatError::NOT_FOUND));
		}

		$currentUserId = Entity\User\User::getCurrent()->getId();

		ServiceLocator::getInstance()->get(IndexService::class)->onChatDeleted($this);

		Application::getInstance()->addBackgroundJob(
			fn () => (new Im\V2\Chat\Cleanup\ChatContentCollector($this->chatId))
				->deleteChat($currentUserId)
		);

		return $result;
	}

	public function sendMessageUpdateAvatar(bool $skipRecent = false): void
	{
		$currentUser = $this->getContext()->getUser();
		$type = $this instanceof Im\V2\Chat\ChannelChat ? 'CHANNEL' : 'CHAT';
		$code = "IM_{$type}_AVATAR_CHANGE_{$currentUser->getGender()}";

		$messageText = Loc::getMessage(
			$code,
			['#USER_NAME#' => htmlspecialcharsback($currentUser->getName())]
		);

		if ($messageText === '')
		{
			return;
		}

		\CIMChat::AddMessage([
			"TO_CHAT_ID" => $this->getId(),
			"MESSAGE" => $messageText,
			"FROM_USER_ID" => $this->getContext()->getUserId(),
			"SYSTEM" => 'Y',
			"RECENT_ADD" => $skipRecent ? 'N' : 'Y',
			"PARAMS" => [
				"CODE" => 'CHAT_LEAVE',
				"NOTIFY" => $this->getEntityType() === 'LINES' ? 'Y': 'N',
			],
			"PUSH" => 'N',
			"SKIP_USER_CHECK" => "Y",
		]);
	}

	protected function disableUserDeleteMessage(bool $skipRecent = false): void
	{
		if (
			$this->canDisableUserDeleteMessage()
			&& $this->needToSendMessageUserDelete()
			&& $this->getChatParams()->get(Params::USER_DELETE_MESSAGE_DISABLED)?->getValue() !== true
			&& $this->getRelationFacade()?->getUserCount() > self::MAX_USERS_TO_DISABLE_DELETE_MESSAGE
		)
		{
			$this->getChatParams()->addParamByName(Params::USER_DELETE_MESSAGE_DISABLED, true);
			$this->sendMessageOnUserDeleteMessageDisabled($skipRecent);
		}
	}

	protected function canDisableUserDeleteMessage(): bool
	{
		return Option::get('im', 'chat_user_deletion_message_disabled', 'N') === 'Y';
	}

	protected function sendMessageOnUserDeleteMessageDisabled(bool $skipRecent): void
	{
		$userCount = self::MAX_USERS_TO_DISABLE_DELETE_MESSAGE;

		\CIMChat::AddMessage([
			'TO_CHAT_ID' => $this->getId(),
			'MESSAGE' => Loc::getMessage('IM_CHAT_OVERFLOW_DELETE_MESSAGE', ['#USER_COUNT#' => $userCount]),
			'SYSTEM' => 'Y',
			'RECENT_ADD' => $skipRecent ? 'N' : 'Y',
			'PUSH' => 'N',
			'SKIP_USER_CHECK' => 'Y',
			'SKIP_COUNTER_INCREMENTS' => 'Y',
			'PARAMS' => [
				Im\V2\Message\Params::NOTIFY => 'N',
			],
		]);
	}

	public function needToSendPublicPull(): bool
	{
		return false;
	}

	/**
	 * Renews the pull subscriptions the current user keeps on an opened chat. Base branch renews the
	 * comment tag, so every thread-capable parent gets it without an override of its own; types with
	 * a messages tag of their own add it on top and call the parent.
	 * \CPullWatch::Add works as an upsert, so the first call subscribes and the rest extend the ttl.
	 */
	public function extendPullWatch(): void
	{
		if (!Main\Loader::includeModule('pull') || !$this->allowsComments())
		{
			return;
		}

		\CPullWatch::Add($this->getContext()->getUserId(), "IM_PUBLIC_COMMENT_{$this->getId()}", true);
	}

	public function canDo(Action $action, mixed $target = null): bool
	{
		$userId = $this->getContext()->getUserId();
		$action = Im\V2\Permission::specifyAction($action, $this, $target);

		return ServiceLocator::getInstance()
			->get(Im\V2\Permission\Policy\ActionAccessPolicyRegistry::class)
			->getPolicy($action)
			->check($this, $userId, $action, $target) ?? false
		;
	}

	protected static function getFromStaticCache(int $id): ?Chat
	{
		return ChatFactory::getInstance()->getChatFromCache($id, Im\V2\Cache\CacheLevel::Static);
	}

	public static function updateStateAfterOrmEvent(int $id, array $fields): void
	{
		self::getFromStaticCache($id)?->onAfterOrmUpdate($fields);
	}

	public function toCacheRepresentation(): array
	{
		$result = $this->toArray();
		foreach (self::NON_CACHED_FIELDS as $key)
		{
			unset($result[$key]);
		}
		foreach (self::CHAT_PARAM_BACKED_FIELDS as $key)
		{
			unset($result[$key]);
		}

		return $result;
	}

	public function getCacheEntityId(): ?int
	{
		return $this->getChatId();
	}

	public static function getSharingLinkEntityType(): LinkEntityType
	{
		return LinkEntityType::Chat;
	}
}

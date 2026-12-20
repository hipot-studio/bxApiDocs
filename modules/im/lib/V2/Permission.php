<?php

namespace Bitrix\Im\V2;

use Bitrix\Im\V2\Chat\ExternalChat\ExternalTypeRegistry;
use Bitrix\Im\V2\Chat\GeneralChannel;
use Bitrix\Im\V2\Chat\GeneralChat;
use Bitrix\Im\V2\Chat\ExtendedType;
use Bitrix\Im\V2\Entity\User\User;
use Bitrix\Im\V2\Entity\User\UserType;
use Bitrix\Im\V2\Permission\Action;
use Bitrix\Im\V2\Permission\ActionGroup;
use Bitrix\Im\V2\Permission\GlobalAction;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\Response\Converter;

class Permission
{
	public const TYPE_DEFAULT = 'DEFAULT';

	private static array $permissionsByChatTypes;
	private static array $permissionsByUserTypes;
	private static array $groupDefinitions;

	private bool $jsonFormat;
	private Converter $converter;

	public function __construct(bool $jsonFormat = true)
	{
		$this->jsonFormat = $jsonFormat;
		$this->converter = new Converter(Converter::KEYS | Converter::VALUES | Converter::RECURSIVE | Converter::TO_CAMEL | Converter::LC_FIRST);
	}

	public function getByChatTypes(): array
	{
		if (!isset(self::$permissionsByChatTypes))
		{
			$this->loadByChatTypes();
		}

		if ($this->jsonFormat)
		{
			return $this->converter->process(self::$permissionsByChatTypes);
		}

		return self::$permissionsByChatTypes;
	}

	private function loadByChatTypes(): void
	{
		$this->loadByChatTypesInternal();
		$this->loadByChatTypesExternal();
		$default = self::$permissionsByChatTypes[self::TYPE_DEFAULT];

		foreach (self::$permissionsByChatTypes as $code => $value)
		{
			self::$permissionsByChatTypes[$code] = array_merge($default, $value);
		}
	}

	private function loadByChatTypesInternal(): void
	{
		$generalChat = GeneralChat::get();
		$roleForPostToGeneral = Chat::ROLE_MEMBER;
		if ($generalChat !== null)
		{
			$roleForPostToGeneral = $generalChat->getManageMessages();
		}

		$generalChannel = GeneralChannel::get();
		$roleForPostToGeneralChannel = Chat::ROLE_MEMBER;
		if ($generalChannel !== null)
		{
			$roleForPostToGeneralChannel = $generalChannel->getManageMessages();
		}

		$default = $this->getDefaultByChatTypes();

		self::$permissionsByChatTypes[self::TYPE_DEFAULT] = $default;

		self::$permissionsByChatTypes[ExtendedType::Private->value] = [
			Action::ChangeAvatar->value => Chat::ROLE_NONE,
			Action::Rename->value => Chat::ROLE_NONE,
			Action::Leave->value => Chat::ROLE_NONE,
			Action::LeaveOwner->value => Chat::ROLE_NONE,
			Action::Kick->value => Chat::ROLE_NONE,
			Action::UserList->value => Chat::ROLE_NONE,
			Action::ChangeMessagesAutoDeleteDelay->value => Chat::ROLE_MEMBER,
			Action::ChangeRight->value => Chat::ROLE_NONE,
			Action::ChangeOwner->value => Chat::ROLE_NONE,
			Action::ChangeManagers->value => Chat::ROLE_NONE,
			Action::DeleteHistoryForSelf->value => Chat::ROLE_MEMBER,
			Action::DeleteHistoryForAll->value => Chat::ROLE_MEMBER,
			Action::CreateCheckIn->value => Chat::ROLE_MEMBER,
		];

		self::$permissionsByChatTypes[ExtendedType::General->value] = [
			Action::ChangeAvatar->value => Chat::ROLE_NONE,
			Action::Rename->value => Chat::ROLE_NONE,
			Action::Extend->value => Chat::ROLE_NONE,
			Action::Leave->value => Chat::ROLE_NONE,
			Action::LeaveOwner->value => Chat::ROLE_NONE,
			Action::Send->value => $roleForPostToGeneral,
			Action::DeleteOthersMessage->value => Chat::ROLE_MANAGER,
			Action::DeleteCompleteOwnMessage->value => Chat::ROLE_MANAGER,
		];

		self::$permissionsByChatTypes[ExtendedType::GeneralChannel->value] = [
			Action::ChangeAvatar->value => Chat::ROLE_NONE,
			Action::Rename->value => Chat::ROLE_NONE,
			Action::Extend->value => Chat::ROLE_NONE,
			Action::Leave->value => Chat::ROLE_NONE,
			Action::LeaveOwner->value => Chat::ROLE_NONE,
			Action::Send->value => $roleForPostToGeneralChannel,
			Action::DeleteOthersMessage->value => Chat::ROLE_MANAGER,
			Action::DeleteCompleteOwnMessage->value => Chat::ROLE_MANAGER,
			Action::Call->value => Chat::ROLE_NONE,
		];

		self::$permissionsByChatTypes[ExtendedType::Copilot->value] = [
			Action::Call->value => Chat::ROLE_NONE,
			Action::Delete->value => Chat::ROLE_OWNER,
			Action::LeaveOwner->value => Chat::ROLE_NONE,
			Action::DeleteOthersMessage->value => Chat::ROLE_NONE,
			Action::DeleteCompleteOwnMessage->value => Chat::ROLE_NONE,
			Action::DeleteOwnMessage->value => Chat::ROLE_NONE,
		];

		self::$permissionsByChatTypes[ExtendedType::Announcement->value] = [
			Action::LeaveOwner->value => Chat::ROLE_OWNER,
			Action::Send->value => Chat::ROLE_MANAGER,
		];

		self::$permissionsByChatTypes[ExtendedType::Channel->value] = [
			Action::Call->value => Chat::ROLE_NONE,
			Action::DeleteOthersMessage->value => Chat::ROLE_MANAGER,
			Action::DeleteCompleteOwnMessage->value => Chat::ROLE_MANAGER,
			Action::Update->value => Chat::ROLE_OWNER,
			Action::Delete->value => Chat::ROLE_OWNER,
			Action::DeleteHistoryForSelf->value => Chat::ROLE_MEMBER,
			Action::DeleteHistoryForAll->value => Chat::ROLE_MANAGER,
			Action::LinkStructureNode->value => Chat::ROLE_OWNER,
			Action::CreateCheckIn->value => Chat::ROLE_MEMBER,
		];

		self::$permissionsByChatTypes[ExtendedType::OpenChannel->value] = [
			Action::Call->value => Chat::ROLE_NONE,
			Action::DeleteOthersMessage->value => Chat::ROLE_MANAGER,
			Action::DeleteCompleteOwnMessage->value => Chat::ROLE_MANAGER,
			Action::Update->value => Chat::ROLE_OWNER,
			Action::Delete->value => Chat::ROLE_OWNER,
			Action::DeleteHistoryForSelf->value => Chat::ROLE_MEMBER,
			Action::DeleteHistoryForAll->value => Chat::ROLE_MANAGER,
			Action::LinkStructureNode->value => Chat::ROLE_OWNER,
			Action::CreateCheckIn->value => Chat::ROLE_MEMBER,
		];

		self::$permissionsByChatTypes[ExtendedType::Comment->value] = [
			Action::Call->value => Chat::ROLE_NONE,
			Action::Extend->value => Chat::ROLE_NONE,
			Action::DeleteOthersMessage->value => Chat::ROLE_MANAGER,
			Action::DeleteCompleteOwnMessage->value => Chat::ROLE_MANAGER,
			Action::Delete->value => Chat::ROLE_OWNER,
			Action::PinChat->value => Chat::ROLE_NONE,
			Action::HideChat->value => Chat::ROLE_NONE,
		];

		self::$permissionsByChatTypes[ExtendedType::Support24Notifier->value] = [
			Action::ChangeAvatar->value => Chat::ROLE_NONE,
			Action::Rename->value => Chat::ROLE_NONE,
			Action::LeaveOwner->value => Chat::ROLE_NONE,
		];

		self::$permissionsByChatTypes[ExtendedType::Support24Question->value] = [
			Action::ChangeAvatar->value => Chat::ROLE_NONE,
			Action::Extend->value => Chat::ROLE_NONE,
			Action::Call->value => Chat::ROLE_NONE,
			Action::Mute->value => Chat::ROLE_NONE,
			Action::Leave->value => Chat::ROLE_NONE,
			Action::LeaveOwner->value => Chat::ROLE_NONE,
			Action::UserList->value => Chat::ROLE_NONE,
		];

		self::$permissionsByChatTypes[ExtendedType::NetworkDialog->value] =
			self::$permissionsByChatTypes[ExtendedType::Support24Question->value]
		;

		self::$permissionsByChatTypes[ExtendedType::Sonet->value] = [
			Action::ChangeAvatar->value => Chat::ROLE_NONE,
			Action::Rename->value => Chat::ROLE_NONE,
			Action::Extend->value => Chat::ROLE_NONE,
			Action::Leave->value => Chat::ROLE_NONE,
			Action::LeaveOwner->value => Chat::ROLE_NONE,
			Action::ChangeMessagesAutoDeleteDelay->value => Chat::ROLE_MANAGER,
			Action::DeleteOthersMessage->value => Chat::ROLE_MANAGER,
			Action::DeleteCompleteOwnMessage->value => Chat::ROLE_MANAGER,
		];

		self::$permissionsByChatTypes[ExtendedType::Collab->value] = [
			Action::ChangeAvatar->value => Chat::ROLE_NONE,
			Action::Rename->value => Chat::ROLE_NONE,
			Action::Update->value => Chat::ROLE_OWNER,
			Action::Delete->value => Chat::ROLE_OWNER,
			Action::LeaveOwner->value => Chat::ROLE_NONE,
			Action::UpdateInviteLink->value => Chat::ROLE_OWNER,
			Action::CreateDocumentSign->value => Chat::ROLE_MEMBER,
			Action::CreateCalendarSlots->value => Chat::ROLE_MEMBER,
			Action::ChangeMessagesAutoDeleteDelay->value => Chat::ROLE_MANAGER,
			Action::DeleteOthersMessage->value => Chat::ROLE_MANAGER,
			Action::DeleteCompleteOwnMessage->value => Chat::ROLE_MANAGER,
			Action::ChangeManagers->value => Chat::ROLE_NONE,
			Action::CreateChildChat->value => Chat::ROLE_MEMBER,
			Action::AttachToParent->value => Chat::ROLE_NONE,
			Action::DetachFromParent->value => Chat::ROLE_NONE,
			Action::DeleteHistoryForSelf->value => Chat::ROLE_MEMBER,
			Action::DeleteHistoryForAll->value => Chat::ROLE_MANAGER,
		];

		self::$permissionsByChatTypes[ExtendedType::Tasks->value] = [
			Action::ChangeMessagesAutoDeleteDelay->value => Chat::ROLE_MANAGER,
			Action::DeleteOthersMessage->value => Chat::ROLE_MANAGER,
			Action::DeleteCompleteOwnMessage->value => Chat::ROLE_MANAGER,
		];

		self::$permissionsByChatTypes[ExtendedType::Calendar->value] = [
			Action::ChangeMessagesAutoDeleteDelay->value => Chat::ROLE_MANAGER,
			Action::DeleteOthersMessage->value => Chat::ROLE_MANAGER,
			Action::DeleteCompleteOwnMessage->value => Chat::ROLE_MANAGER,
			Action::ManageGuestLink->value => Chat::ROLE_MEMBER,
		];

		self::$permissionsByChatTypes[ExtendedType::Crm->value] = [
			Action::ChangeAvatar->value => Chat::ROLE_NONE,
			Action::Rename->value => Chat::ROLE_NONE,
			Action::LeaveOwner->value => Chat::ROLE_NONE,
			Action::DeleteOthersMessage->value => Chat::ROLE_MANAGER,
			Action::DeleteCompleteOwnMessage->value => Chat::ROLE_MANAGER,
		];

		self::$permissionsByChatTypes[ExtendedType::Call->value] = [
			Action::Extend->value => Chat::ROLE_NONE,
			Action::Call->value => Chat::ROLE_NONE,
			Action::Mute->value => Chat::ROLE_NONE,
			Action::Leave->value => Chat::ROLE_NONE,
			Action::LeaveOwner->value => Chat::ROLE_NONE,
			Action::DeleteOthersMessage->value => Chat::ROLE_MANAGER,
			Action::DeleteCompleteOwnMessage->value => Chat::ROLE_MANAGER,
		];

		self::$permissionsByChatTypes[ExtendedType::Chat->value] = [
			Action::Update->value => Chat::ROLE_OWNER,
			Action::Delete->value => Chat::ROLE_OWNER,
			Action::ChangeMessagesAutoDeleteDelay->value => Chat::ROLE_MANAGER,
			Action::DeleteOthersMessage->value => Chat::ROLE_MANAGER,
			Action::DeleteCompleteOwnMessage->value => Chat::ROLE_MANAGER,
			Action::ManageGuestLink->value => Chat::ROLE_MEMBER,
			Action::AttachToParent->value => Chat::ROLE_OWNER,
			Action::DetachFromParent->value => Chat::ROLE_OWNER,
			Action::DeleteHistoryForSelf->value => Chat::ROLE_MEMBER,
			Action::DeleteHistoryForAll->value => Chat::ROLE_MANAGER,
			Action::LinkStructureNode->value => Chat::ROLE_OWNER,
			Action::CreateCheckIn->value => Chat::ROLE_MEMBER,
		];

		self::$permissionsByChatTypes[ExtendedType::OpenChat->value] = [
			Action::Update->value => Chat::ROLE_OWNER,
			Action::Delete->value => Chat::ROLE_OWNER,
			Action::ChangeMessagesAutoDeleteDelay->value => Chat::ROLE_MANAGER,
			Action::DeleteOthersMessage->value => Chat::ROLE_MANAGER,
			Action::DeleteCompleteOwnMessage->value => Chat::ROLE_MANAGER,
			Action::ManageGuestLink->value => Chat::ROLE_MEMBER,
			// TODO: instead of denying the attach, convert the open chat into a closed one when it is
			//   attached to a closed project (so its membership becomes consistent with the project),
			//   then AttachToParent can be re-allowed here (mantis 250071).
			Action::AttachToParent->value => Chat::ROLE_NONE,
			Action::DetachFromParent->value => Chat::ROLE_OWNER,
			Action::DeleteHistoryForSelf->value => Chat::ROLE_MEMBER,
			Action::DeleteHistoryForAll->value => Chat::ROLE_MANAGER,
			Action::LinkStructureNode->value => Chat::ROLE_OWNER,
			Action::CreateCheckIn->value => Chat::ROLE_MEMBER,
		];

		self::$permissionsByChatTypes[ExtendedType::Videoconference->value] = [
			Action::Update->value => Chat::ROLE_OWNER,
			Action::Delete->value => Chat::ROLE_OWNER,
			Action::DeleteOthersMessage->value => Chat::ROLE_MANAGER,
			Action::DeleteCompleteOwnMessage->value => Chat::ROLE_MANAGER,
		];

		self::$permissionsByChatTypes[ExtendedType::Lines->value] = [
			Action::LeaveOwner->value => Chat::ROLE_NONE,
			Action::Call->value => Chat::ROLE_NONE,
			Action::ChangeOwner->value => Chat::ROLE_NONE,
			Action::ChangeManagers->value => Chat::ROLE_NONE,
			Action::Mute->value => Chat::ROLE_NONE,
			Action::PinChat->value => Chat::ROLE_NONE,
			Action::HideChat->value => Chat::ROLE_NONE,
			Action::UserList->value => Chat::ROLE_GUEST,
			Action::OpenSidebarMenu->value => Chat::ROLE_GUEST,
		];
	}

	/**
	 * Keys of this table are merged into every chat type, external ones owned by other modules
	 * included, so an action added here reaches them too. Absence of an action is no denial: the
	 * table answers ROLE_GUEST for it (see getRoleForActionByType()) and every role passes that
	 * threshold. A denial is said by an explicit ROLE_NONE and by nothing else.
	 *
	 * Action::CreateThread and Action::PostInThread are left out of the whole table on purpose: for
	 * threads it is no second line of defence, the check by type is always true for them, and the
	 * whole ban is held by the thread predicates alone.
	 *
	 * Action::CreateCheckIn is denied here and allowed to a member in five types only: a private
	 * conversation, a group chat, an open chat, a channel and an open channel. A mark of being on
	 * the spot ends up as a message to the people of the chat, so its threshold is the one for
	 * sending there. Both places that hold the whole company are kept out on purpose - in the
	 * general chat and the general channel the mark of one person would reach everyone. The general
	 * channel is named next to the general chat because an ordinary channel lets only its managers
	 * write, while the general one is open to every member by default
	 * (GeneralChannel::getDefaultManageMessages()). A chat with a bot carries the type of a private
	 * conversation, so this table cannot keep the mark out of it: the user behind the chat tells
	 * the two apart, and the client asks that question of its own.
	 */
	private function getDefaultByChatTypes(): array
	{
		return [
			Action::ChangeAvatar->value => Chat::ROLE_MEMBER,
			Action::Rename->value => Chat::ROLE_MEMBER,
			Action::Extend->value => Chat::ROLE_MEMBER,
			Action::Call->value => Chat::ROLE_MEMBER,
			Action::Mute->value => Chat::ROLE_MEMBER,
			Action::Leave->value => Chat::ROLE_MEMBER,
			Action::LeaveOwner->value => Chat::ROLE_MEMBER,
			Action::Kick->value => Chat::ROLE_GUEST,
			Action::Send->value => Chat::ROLE_MEMBER,
			Action::UserList->value => Chat::ROLE_MEMBER,
			Action::CreateTask->value => Chat::ROLE_MEMBER,
			Action::CreateMeeting->value => Chat::ROLE_MEMBER,
			Action::DeleteOthersMessage->value => Chat::ROLE_NONE,
			Action::DeleteCompleteOwnMessage->value => Chat::ROLE_NONE,
			Action::DeleteOwnMessage->value => Chat::ROLE_GUEST,
			Action::Update->value => Chat::ROLE_NONE,
			Action::Delete->value => Chat::ROLE_NONE,
			Action::UpdateInviteLink->value => Chat::ROLE_NONE,
			Action::CreateDocumentSign->value => Chat::ROLE_NONE,
			Action::CreateCalendarSlots->value => Chat::ROLE_NONE,
			Action::ChangeMessagesAutoDeleteDelay->value => Chat::ROLE_NONE,
			Action::PinChat->value => Chat::ROLE_MEMBER,
			Action::HideChat->value => Chat::ROLE_MEMBER,
			Action::ChangeRight->value => Chat::ROLE_GUEST,
			Action::ChangeOwner->value => Chat::ROLE_GUEST,
			Action::ChangeManagers->value => Chat::ROLE_GUEST,
			Action::ManageSharingLinks->value => Chat::ROLE_NONE,
			Action::CreateChildChat->value => Chat::ROLE_NONE,
			Action::AttachToParent->value => Chat::ROLE_NONE,
			Action::DetachFromParent->value => Chat::ROLE_NONE,
			Action::UpdateSharingLink->value => Chat::ROLE_NONE,
			Action::ManageGuestLink->value => Chat::ROLE_NONE,
			Action::OpenSidebarMenu->value => Chat::ROLE_MEMBER,
			Action::DeleteHistoryForSelf->value => Chat::ROLE_NONE,
			Action::DeleteHistoryForAll->value => Chat::ROLE_NONE,
			Action::CreateCheckIn->value => Chat::ROLE_NONE,
		];
	}

	private function loadByChatTypesExternal(): void
	{
		$externalTypes = ServiceLocator::getInstance()->get(ExternalTypeRegistry::class)->getConfigs();
		foreach ($externalTypes as $externalType => $config)
		{
			if (!empty($config->permissions))
			{
				self::$permissionsByChatTypes[$externalType] = $config->permissions;
			}
		}
	}

	public function getByUserTypes(): array
	{
		if (isset(self::$permissionsByUserTypes))
		{
			if ($this->jsonFormat)
			{
				return $this->converter->process(self::$permissionsByUserTypes);
			}

			return self::$permissionsByUserTypes;
		}

		self::$permissionsByUserTypes = [
			UserType::USER->value => [
				GlobalAction::GetChannels->value => true,
				GlobalAction::CreateChannel->value => true,
				GlobalAction::CreateConference->value => true,
				GlobalAction::CreateCopilot->value => true,
				GlobalAction::CreateChat->value => true,
				GlobalAction::GetMarket->value => true,
				GlobalAction::GetOpenlines->value => true,
				GlobalAction::CreateCollab->value => true,
				GlobalAction::LeaveCollab->value => true,
				GlobalAction::ChangeMessagesAutoDeleteDelay->value => true,
				GlobalAction::CreateStickerPack->value => true,
				GlobalAction::ChangeStickerPack->value => true,
				GlobalAction::JoinChat->value => true,
				GlobalAction::Extend->value => true,
				GlobalAction::LinkStructureNode->value => true,
			],
			UserType::EXTRANET->value => [
				GlobalAction::GetChannels->value => false,
				GlobalAction::CreateChannel->value => false,
				GlobalAction::CreateConference->value => false,
				GlobalAction::CreateCopilot->value => false,
				GlobalAction::CreateChat->value => false,
				GlobalAction::GetMarket->value => false,
				GlobalAction::GetOpenlines->value => false,
				GlobalAction::CreateCollab->value => false,
				GlobalAction::LeaveCollab->value => false,
				GlobalAction::ChangeMessagesAutoDeleteDelay->value => false,
				GlobalAction::CreateStickerPack->value => false,
				GlobalAction::ChangeStickerPack->value => false,
				GlobalAction::JoinChat->value => true,
				GlobalAction::Extend->value => true,
				GlobalAction::LinkStructureNode->value => false,
			],
			UserType::COLLABER->value => [
				GlobalAction::GetChannels->value => false,
				GlobalAction::CreateChannel->value => false,
				GlobalAction::CreateConference->value => false,
				GlobalAction::CreateCopilot->value => true,
				GlobalAction::CreateChat->value => false,
				GlobalAction::GetMarket->value => false,
				GlobalAction::GetOpenlines->value => false,
				GlobalAction::CreateCollab->value => false,
				GlobalAction::LeaveCollab->value => false,
				GlobalAction::ChangeMessagesAutoDeleteDelay->value => false,
				GlobalAction::CreateStickerPack->value => false,
				GlobalAction::ChangeStickerPack->value => false,
				GlobalAction::JoinChat->value => true,
				GlobalAction::Extend->value => true,
				GlobalAction::LinkStructureNode->value => false,
			],
			UserType::GUEST->value => [
				GlobalAction::GetChannels->value => false,
				GlobalAction::CreateChannel->value => false,
				GlobalAction::CreateConference->value => false,
				GlobalAction::CreateCopilot->value => false,
				GlobalAction::CreateChat->value => false,
				GlobalAction::GetMarket->value => false,
				GlobalAction::GetOpenlines->value => false,
				GlobalAction::CreateCollab->value => false,
				GlobalAction::LeaveCollab->value => false,
				GlobalAction::ChangeMessagesAutoDeleteDelay->value => false,
				GlobalAction::CreateStickerPack->value => false,
				GlobalAction::ChangeStickerPack->value => false,
				GlobalAction::JoinChat->value => false,
				GlobalAction::Extend->value => false,
				GlobalAction::ManageGuestLink->value => false,
				GlobalAction::CreateAnyTask->value => false,
				GlobalAction::CreateCalendarEvent->value => false,
				GlobalAction::SaveFileToDisk->value => false,
				GlobalAction::EditChat->value => false,
				GlobalAction::OpenProfile->value => false,
				GlobalAction::OpenCalendar->value => false,
				GlobalAction::BeChatManager->value => false,
				GlobalAction::LinkStructureNode->value => false,
			],
		];

		if ($this->jsonFormat)
		{
			return $this->converter->process(self::$permissionsByUserTypes);
		}

		return self::$permissionsByUserTypes;
	}

	protected static function canDoByUserType(UserType $type, GlobalAction $action): bool
	{
		$permissionService = new static(false);
		$permissions = $permissionService->getByUserTypes();

		return $permissions[$type->value][$action->value] ?? true;
	}

	public static function canDoGlobalAction(int $userId, GlobalAction $action, mixed $target): bool
	{
		$action = self::specifyGlobalAction($action, $target);
		$user = User::getInstance($userId);

		return self::canDoByUserType($user->getType(), $action);
	}

	protected static function specifyGlobalAction(GlobalAction $action, mixed $target): GlobalAction
	{
		if ($action === GlobalAction::CreateChat && is_array($target))
		{
			$type = $target['TYPE'] ?? Chat::IM_TYPE_CHAT;
			$entityType = $target['ENTITY_TYPE'] ?? null;

			if ($type === Chat::IM_TYPE_CHAT && $entityType === Chat::ENTITY_TYPE_VIDEOCONF)
			{
				return GlobalAction::CreateConference;
			}

			if ($type === Chat::IM_TYPE_CHANNEL || $type === Chat::IM_TYPE_OPEN_CHANNEL)
			{
				return GlobalAction::CreateChannel;
			}

			if ($type === Chat::IM_TYPE_COPILOT)
			{
				return GlobalAction::CreateCopilot;
			}

			return GlobalAction::CreateChat;
		}

		return $action;
	}

	public static function getRoleForActionByType(string $type, Action $action): string
	{
		$permissionService = new static(false);
		$permissions = $permissionService->getByChatTypes();
		$permissionsByType = $permissions[$type] ?? $permissions[self::TYPE_DEFAULT];

		return $permissionsByType[$action->value] ?? Chat::ROLE_GUEST;
	}

	public static function canDoActionByUserType(int $userId, Action $action, mixed $target): bool
	{
		$globalAction = $action->getRelatedGlobalAction();

		if (!isset($globalAction))
		{
			return true;
		}

		return self::canDoGlobalAction($userId, $globalAction, $target);
	}

	public function getActionGroupDefinitions(): array
	{
		if (isset(self::$groupDefinitions))
		{
			if ($this->jsonFormat)
			{
				return $this->converter->process(self::$groupDefinitions);
			}

			return self::$groupDefinitions;
		}

		self::$groupDefinitions = ActionGroup::getDefinitions();

		if ($this->jsonFormat)
		{
			return $this->converter->process(self::$groupDefinitions);
		}

		return self::$groupDefinitions;
	}

	public function getDefaultPermissionForGroupActions(): array
	{
		$channelDefaultPermissions = ActionGroup::getDefaultPermissions();
		$channelDefaultPermissions[ActionGroup::ManageMessages->value] = Chat::ROLE_MANAGER;
		$channelDefaultPermissions[ActionGroup::ManageUi->value] = Chat::ROLE_MANAGER;

		$defaultPermissionsByTypes = [
			self::TYPE_DEFAULT => ActionGroup::getDefaultPermissions(),
			ExtendedType::Channel->value => $channelDefaultPermissions,
			ExtendedType::OpenChannel->value => $channelDefaultPermissions,
		];

		if ($this->jsonFormat)
		{
			return $this->converter->process($defaultPermissionsByTypes);
		}

		return $defaultPermissionsByTypes;
	}

	public static function specifyAction(Action $action, Chat $targetChat, mixed $target): Action
	{
		if ($action !== Action::Kick)
		{
			return $action;
		}

		if (!is_int($target))
		{
			return $action;
		}

		$currentUserId = $targetChat->getContext()->getUserId();

		if ($target === $currentUserId)
		{
			if ($currentUserId === $targetChat->getAuthorId())
			{
				return Action::LeaveOwner;
			}

			return Action::Leave;
		}

		return Action::Kick;
	}

	public static function compareRole(string $userRole, string $needRole): bool
	{
		if ($needRole === Chat::ROLE_NONE)
		{
			return false;
		}

		$ascendingRoles = [Chat::ROLE_GUEST, Chat::ROLE_MEMBER, Chat::ROLE_MANAGER, Chat::ROLE_OWNER];
		$userRolePos = array_search($userRole, $ascendingRoles, true);
		$needRolePos = array_search($needRole, $ascendingRoles, true);

		if ($userRolePos === false || $needRolePos === false)
		{
			return false;
		}

		return $userRolePos >= $needRolePos;
	}
}

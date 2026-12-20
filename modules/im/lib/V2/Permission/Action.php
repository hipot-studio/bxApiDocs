<?php

namespace Bitrix\Im\V2\Permission;

enum Action: string
{
	case Call = 'CALL';
	case Mute = 'MUTE';
	case Leave = 'LEAVE';
	case LeaveOwner = 'LEAVE_OWNER';
	case Send = 'SEND';
	case UserList = 'USER_LIST';
	case ChangeAvatar = 'AVATAR';
	case Rename = 'RENAME';
	case Extend = 'EXTEND';
	case Kick = 'KICK';
	case ChangeColor = 'COLOR';
	case ChangeDescription = 'DESCRIPTION';
	case ChangeRight = 'RIGHT';
	case ChangeOwner = 'CHANGE_OWNER';
	case ChangeManagers = 'CHANGE_MANAGERS';
	case PinMessage = 'PIN_MESSAGE';
	case CreateTask = 'CREATE_TASK';
	case CreateMeeting = 'CREATE_MEETING';
	case DeleteOthersMessage = 'DELETE_OTHERS_MESSAGE';
	case DeleteCompleteOwnMessage = 'DELETE_COMPLETE_OWN_MESSAGE';
	case DeleteOwnMessage = 'DELETE_OWN_MESSAGE';
	case Update = 'UPDATE';
	case Delete = 'DELETE';
	case UpdateInviteLink = 'UPDATE_INVITE_LINK';
	case CreateDocumentSign = 'CREATE_DOCUMENT_SIGN';
	case CreateCalendarSlots = 'CREATE_CALENDAR_SLOTS';
	case ChangeMessagesAutoDeleteDelay = 'CHANGE_MESSAGES_AUTO_DELETE_DELAY';
	case PinChat = 'PIN_CHAT';
	case HideChat = 'HIDE_CHAT';
	case ManageSharingLinks = 'MANAGE_SHARING_LINKS';
	case UpdateSharingLink = 'UPDATE_SHARING_LINK';
	case CreateChildChat = 'CREATE_CHILD_CHAT';
	case AttachToParent = 'ATTACH_TO_PARENT';
	case DetachFromParent = 'DETACH_FROM_PARENT';
	case ManageGuestLink = 'MANAGE_GUEST_LINK';
	case UnpinChat = 'UNPIN_CHAT';
	case ReadChat = 'READ_CHAT';
	case OpenSidebarMenu = 'OPEN_SIDEBAR_MENU';
	case DeleteHistoryForSelf = 'DELETE_HISTORY_FOR_SELF';
	case DeleteHistoryForAll = 'DELETE_HISTORY_FOR_ALL';
	case LinkStructureNode = 'LINK_STRUCTURE_NODE';
	case CreateThread = 'CREATE_THREAD';
	case PostInThread = 'POST_IN_THREAD';
	case CreateCheckIn = 'CREATE_CHECK_IN';

	public function getRelatedGlobalAction(): ?GlobalAction
	{
		return match ($this)
		{
			self::ChangeMessagesAutoDeleteDelay => GlobalAction::ChangeMessagesAutoDeleteDelay,
			self::Extend => GlobalAction::Extend,
			self::ManageGuestLink => GlobalAction::ManageGuestLink,
			self::LinkStructureNode => GlobalAction::LinkStructureNode,
			default => null
		};
	}
}

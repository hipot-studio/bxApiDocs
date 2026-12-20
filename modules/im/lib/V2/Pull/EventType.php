<?php
declare(strict_types=1);

namespace Bitrix\Im\V2\Pull;

enum EventType: string
{
	case StartWriting = 'startWriting';
	case InputActionNotify = 'inputActionNotify';
	case MessagesAutoDeleteDelayChanged = 'messagesAutoDeleteDelayChanged';
	case ChatFieldsUpdate = 'chatFieldsUpdate';
	case UpdateFeature = 'updateFeature';
	case PromotionUpdated = 'promotionUpdated';
	case PromotionRead = 'promotionRead';
	case ChangeEngine = 'changeEngine';
	case ChatUserAdd = 'chatUserAdd';
	case ChatUserLeave = 'chatUserLeave';
	case FileTranscription = 'fileTranscription';
	case Dictation = 'dictation';
	case SharingLinkGenerate = 'sharingLinkGenerate';
	case SharingLinkUpdate = 'sharingLinkUpdate';
	case ChatHide = 'chatHide';
	case MessageSend = 'messageChat';
	case PrivateMessageSend = 'message';
	case ChatMute = 'chatMuteNotify';
	case RecentUpdate = 'recentUpdate';
	case ReadAll = 'readAllChats';
	case ReadAllByRecentSection = 'readAllChatsByRecentSection';
	case StickerPackAdd = 'stickerPackAdd';
	case StickerAdd = 'stickerAdd';
	case StickerPackDelete = 'stickerPackDelete';
	case StickerDelete = 'stickerDelete';
	case StickerPackLink = 'stickerPackLink';
	case StickerPackUnlink = 'stickerPackUnlink';
	case StickerPackRename = 'stickerPackRename';
	case StickerRecentDelete = 'stickerRecentDelete';
	case StickerRecentDeleteAll = 'stickerRecentDeleteAll';
	case AutoTaskStatus = 'autoTaskStatus';
	case ChatPin = 'chatPin';
	case SetCopilotTitle = 'setCopilotTitle';
	case ReadMessages = 'readMessageChat';
	case ReadMessagesForOpponent = 'readMessageChatOpponent';
	case UnreadChat = 'chatUnread';
	case ReadNotifications = 'notifyRead';
	case ReadAllNotifications = 'notifyReadAll';
	case UnreadNotifications = 'notifyUnread';
	case ReadChildren = 'readChildren';
	case MessageBlockElementAppend = 'messageBlockElementAppend';
	case MessageBlockElementUpdate = 'messageBlockElementUpdate';
	case MessageBlockElementDelete = 'messageBlockElementDelete';
	case FolderCreate = 'folderCreate';
	case FolderUpdate = 'folderUpdate';
	case FolderDelete = 'folderDelete';
	case FolderSort = 'folderSort';
	case FolderChatAdd = 'folderChatAdd';
	case FolderChatDelete = 'folderChatDelete';
	case UserLogout = 'userLogout';
	case SettingsUpdate = 'settingsUpdate';
	case CopilotGenerationState = 'copilotGenerationState';
	case ApplicationOpenChat = 'applicationOpenChat';
	case ScheduledMessageCreate = 'scheduledMessageCreate';
	case ScheduledMessageUpdate = 'scheduledMessageUpdate';
	case ScheduledMessagesStatusUpdate = 'scheduledMessagesStatusUpdate';
	case ScheduledMessageDelete = 'scheduledMessageDelete';
	case ChatHistoryDeletedForSelf = 'chatHistoryDeletedForSelf';
	case ChatHistoryDeletedForAll = 'chatHistoryDeletedForAll';
}

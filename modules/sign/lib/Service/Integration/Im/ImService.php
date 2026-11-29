<?php

namespace Bitrix\Sign\Service\Integration\Im;

use Bitrix\Im\V2\Chat;
use Bitrix\Im\V2\Chat\CollabChat;
use Bitrix\Main;
use Bitrix\Sign\Contract\Chat\GroupChatMessage;
use Bitrix\Sign\Contract\Chat\Message\HasAnnulledCount;
use Bitrix\Sign\Contract\Chat\Message\HasInitiator;
use Bitrix\Sign\Contract\Chat\Message\HasMemberKey;
use Bitrix\Sign\Contract\Chat\Message\HasReason;
use Bitrix\Sign\Contract\Chat\Message\HasRecipient;
use Bitrix\Sign\Contract\Chat\Message\HasUserMessage;
use Bitrix\Sign\Contract\Chat\Message;
use Bitrix\Sign\Item\Integration\Im\HandOut;
use Bitrix\Sign\Item\Member;
use Bitrix\Sign\Service\Container;
use Bitrix\Sign\Service\Sign\DocumentService;
use Bitrix\Sign\Service\Sign\MemberService;
use CIMDisk;

class ImService
{
	public const IM_COMPONENT_ID = 'SignMessage';
	private const DOC_TITLE_LENGTH_LIMIT = 50;

	private MemberService $memberService;
	private DocumentService $documentService;
	private MessageTextSanitizer $messageTextSanitizer;

	public function __construct(
		?MemberService $memberService = null,
		?DocumentService $documentService = null,
		?MessageTextSanitizer $messageTextSanitizer = null,
	)
	{
		$this->memberService = $memberService ?? Container::instance()->getMemberService();
		$this->documentService = $documentService ?? Container::instance()->getDocumentService();
		$this->messageTextSanitizer = $messageTextSanitizer ?? Container::instance()->getMessageTextSanitizer();
	}

	public function getById(int $id): ?Chat
	{
		if (!$this->isAvailable())
		{
			return null;
		}

		if ($id < 1)
		{
			return null;
		}

		return Chat::getInstance($id);
	}

	public function getCollabById(int $id): ?CollabChat
	{
		$chat = $this->getById($id);

		if (!$chat instanceof CollabChat)
		{
			return null;
		}

		return $chat;
	}

	public function isUserHaveAccessToChat(Chat $chat, int $userId): bool
	{
		if (!$this->isAvailable())
		{
			return false;
		}

		if ($userId < 1)
		{
			return false;
		}

		$checkAccessResult = $chat->checkAccess($userId);

		return $checkAccessResult->isSuccess();
	}

	public function isAvailable(): bool
	{
		return
			Main\Loader::includeModule('im')
			&& \Bitrix\Im\V2\Service\Messenger::getInstance()->checkAccessibility()
		;
	}

	public function sendBFileToGroupChat(int $fileId, int $chatId, int $senderId, string $text = ''): Main\Result
	{
		if (!$this->isAvailable())
		{
			return (new Main\Result())->addError(new Main\Error(
				'The IM module is not available.'
			));
		}

		if ($fileId < 1)
		{
			return (new Main\Result())->addError(new Main\Error('Invalid sender fileId.'));
		}

		if ($chatId < 1)
		{
			return (new Main\Result())->addError(new Main\Error('Invalid chat id.'));
		}

		if ($senderId < 1)
		{
			return (new Main\Result())->addError(new Main\Error('Invalid sender id.'));
		}

		$diskFiles = CIMDisk::UploadFileFromMain($chatId, [$fileId], $senderId);

		if (!is_array($diskFiles))
		{
			return (new Main\Result())->addError(new Main\Error('Can\'t upload file to disk.'));
		}

		if (count($diskFiles) < 1)
		{
			return (new Main\Result())->addError(new Main\Error('Files not found.'));
		}

		$diskFilesWithPrefix = array_map(static fn (int $diskFileId): string => 'upload' . $diskFileId, $diskFiles);
		$result = CIMDisk::UploadFileFromDisk(
			$chatId,
			$diskFilesWithPrefix,
			$text,
			['USER_ID' => $senderId]
		);

		if (!is_array($result))
		{
			return (new Main\Result())->addError(new Main\Error('Can\'t send file to chat.'));
		}

		return new Main\Result();
	}

	public function sendGroupChatMessage(int $chatId, int $senderId, GroupChatMessage $message): Main\Result
	{
		if (!$this->isAvailable())
		{
			return (new Main\Result())->addError(new Main\Error(
				'The IM module is not available.'
			));
		}

		if ($chatId < 1)
		{
			return (new Main\Result())->addError(new Main\Error('Invalid chat id.'));
		}

		if ($senderId < 1)
		{
			return (new Main\Result())->addError(new Main\Error('Invalid sender id.'));
		}

		$chat = $this->getById($chatId);

		if ($chat === null)
		{
			return (new Main\Result())->addError(new Main\Error('Chat not found.'));
		}

		if (!$this->isUserHaveAccessToChat($chat, $senderId))
		{
			return (new Main\Result())->addError(new Main\Error('User does not have access to chat.'));
		}

		$result = \CIMMessenger::Add([
			'DIALOG_ID' => 'chat' . $chatId,
			'FROM_USER_ID' => $senderId,
			'MESSAGE' => $message->getText(),
			'PARAMS' => $message->getParams(),
		]);

		if (!$result)
		{
			return (new Main\Result())->addError(new Main\Error(
				'Can\'t send message to group chat'
			));
		}

		return new Main\Result();
	}

	/**
	 * The hand-out branch of sending, apart from `sendMessage()` on purpose: that one hands the card to
	 * the `SignMessage` component of the `im` module, which renders it out of a map of kinds of its own
	 * and would show nothing of a hand-out. Here the whole card is written by `sign`: the text of an
	 * ordinary message and an attachment carrying the illustration - both are mechanisms of the
	 * messenger core and are drawn by the web and the mobile client alike.
	 */
	public function sendHandOutCard(HandOut\Card $card): Main\Result
	{
		$result = new Main\Result();

		if (!$this->isAvailable())
		{
			return $result->addError(new Main\Error('The IM module is not available.'));
		}

		if ($card->fromUserId < 1 || $card->toUserId < 1)
		{
			return $result->addError(new Main\Error('Hand-out card has no sender or no recipient.'));
		}

		$fields = [
			'DIALOG_ID' => $card->toUserId,
			'FROM_USER_ID' => $card->fromUserId,
			'MESSAGE' => $card->text,
		];

		$attach = \CIMMessageParamAttach::GetAttachByJson($this->buildHandOutAttach($card));
		if ($attach !== null)
		{
			$fields['ATTACH'] = $attach;
		}

		if (\CIMMessenger::Add($fields) === false)
		{
			return $result->addError(new Main\Error('Can\'t send the hand-out card to chat'));
		}

		return $result;
	}

	/**
	 * The attachment carries the illustration and nothing else: the text of the card is the text of the
	 * message, and a body repeated in a block below the picture is read twice in every client.
	 *
	 * @return array the attachment of a hand-out card in the form `CIMMessageParamAttach` reads back
	 */
	private function buildHandOutAttach(HandOut\Card $card): array
	{
		$blocks = [];

		if ($card->illustration !== null)
		{
			$blocks[] = ['IMAGE' => [[
				'LINK' => $card->illustration->url,
				// without a size of its own the picture is stretched over the whole width of the attachment
				'WIDTH' => $card->illustration->width,
				'HEIGHT' => $card->illustration->height,
			]]];
		}

		return [
			// the heading stands for the card where only one line of it is shown - a push, a preview of
			// the chat list
			'DESCRIPTION' => $card->title,
			'BLOCKS' => $blocks,
		];
	}

	public function sendMessage(Message $message): Main\Result
	{
		if (!$this->isAvailable())
		{
			return (new Main\Result())->addError(new Main\Error(
				'chat not available'
			));
		}

		// TODO fallback translated to receiver lang

		$result = \CIMMessenger::Add([
			'DIALOG_ID' => $message->getUserTo(),
			'FROM_USER_ID' => $message->getUserFrom(),
			'MESSAGE' => $message->getFallbackText(),
			'PARAMS' => $this->buildParams($message),
		]);

		if ($result === false)
		{
			return (new Main\Result())->addError(new Main\Error(
				'Can\'t add message to chat'
			));
		}

		return new Main\Result();
	}

	private function buildParams(Message $message): array
	{
		$params = [
			'COMPONENT_ID' => self::IM_COMPONENT_ID,
			'COMPONENT_PARAMS' => [
				'STAGE_ID' => $message->getStageId(),
				'DOCUMENT' => $this->buildSigningContext($message),
			],
		];

		// A top-level scalar is the only thing the chat indexes for lookup by parameter value, so the
		// key that lets the domain find this card again lives here and not inside COMPONENT_PARAMS.
		if ($message instanceof HasMemberKey && ($member = $message->getMember()) && $member->id !== null)
		{
			$params[HasMemberKey::MEMBER_KEY_PARAM] = $member->id;

			// The card is born in the state the domain is in as it leaves. An invitation callback can
			// arrive late or a second time - after this participant finished, or after the document
			// itself ended - and the sweeps that mute cards have all run by then, so a card sent
			// active would keep calling for an action nobody expects any more.
			$params['COMPONENT_PARAMS'][InviteCardService::ACTION_COMPLETED_KEY] =
				InviteCardService::isActionOver($member, $message->getDocument())
			;
		}

		// Deliberately not reached by an invitation card: it carries a member only as the lookup key
		// above, and never described its recipient in the block. Opening this branch for it would both
		// change what the card shows and read the document twice on every card sent.
		if (!($message instanceof HasMemberKey) && ($member = $message->getMember()))
		{
			$params['COMPONENT_PARAMS']['USER'] = $this->buildUserContext($member);
		}
		elseif ($message instanceof HasRecipient && $message->getRecipientUserId() > 0)
		{
			$params['COMPONENT_PARAMS']['USER'] = [
				'ID' => $message->getRecipientUserId(),
				'NAME' => $message->getRecipientName(),
			];
		}

		if ($message instanceof HasInitiator)
		{
			$params['COMPONENT_PARAMS']['INITIATOR'] = $this->buildInitiatorContext($message);
		}

		if ($message instanceof HasUserMessage)
		{
			$userMessage = $this->messageTextSanitizer->toSafeBBCode($message->getUserMessage());

			if ($userMessage !== '')
			{
				$params['COMPONENT_PARAMS']['USER_MESSAGE'] = $userMessage;
			}
		}

		if ($message instanceof HasReason)
		{
			$reason = $this->messageTextSanitizer->toSafeBBCode($message->getReason());

			if ($reason !== '')
			{
				$params['COMPONENT_PARAMS']['REASON'] = $reason;
			}
		}

		if ($message instanceof HasAnnulledCount && $message->getAnnulledCount() !== null)
		{
			$params['COMPONENT_PARAMS']['ANNULLED_COUNT'] = $message->getAnnulledCount();
		}

		if ($helpId = $message->getHelpId())
		{
			$params['COMPONENT_PARAMS']['HELP_ARTICLE'] = $helpId;
		}

		return $params;
	}

	private function buildUserContext(Member $member): array
	{
		return [
			'ID' => $this->memberService->getUserIdForMember($member),
			'NAME' => $this->memberService->getMemberRepresentedName($member),
		];
	}

	private function buildInitiatorContext(HasInitiator $message): array
	{
		return [
			'ID' => $message->getInitiatorUserId(),
			'NAME' => $message->getInitiatorName(),
		];
	}

	private function buildSigningContext(Message $message): array
	{
		$params = [];

		if ($document = $message->getDocument())
		{
			$params['ID'] = $document->id;
			$params['NAME'] = $this->documentService->getComposedTitleByDocument($document);
		}

		if ($message->getLink())
		{
			$params['LINK'] = $message->getLink();
		}

		return $params;
	}
}

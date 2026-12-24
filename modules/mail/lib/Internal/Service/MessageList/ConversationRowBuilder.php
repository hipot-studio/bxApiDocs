<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\MessageList;

use Bitrix\Mail\Public\Service\Message\Conversation\Dto\ConversationSummary;
use Bitrix\Main\Localization\Loc;

// Build group menus from allowed commands; never copy single-message handler strings.
class ConversationRowBuilder
{
	public function __construct(
		private readonly ScreenContext $context,
		private readonly string $dirMd5 = '',
		private readonly array $avatarConfigs = [],
		private readonly SenderPresenter $senderPresenter = new SenderPresenter(),
		private readonly DatePresenter $datePresenter = new DatePresenter(),
	)
	{
	}

	/**
	 * @param array $summary one element of the page of the conversations
	 * @param array $sliderOptions Result of MessageRowBuilder::buildSliderOptions(), the same record
	 *                              for every row of the page; the client fills the address into it
	 * @param array|null $representative Address fields of the letter heading the row (`MESSAGE_ID`,
	 *                                   `FIELD_FROM`, `FIELD_TO`), null while it is unreadable: the person
	 *                                   is then named by nobody rather than guessed out of the group
	 * @param bool $representativeUnseen The letter heading the row is one of its unread letters: the client
	 *                                   takes one of them off the row when the reader opens that letter
	 */
	public function build(
		array $summary,
		array $sliderOptions,
		?array $representative = null,
		bool $representativeUnseen = false,
	): array
	{
		$conversationId = (string)($summary['id'] ?? '');
		$unreadCount = (int)($summary['unreadCount'] ?? 0);

		return [
			'type' => ConversationSummary::TYPE_CONVERSATION,
			'id' => $conversationId,
			'conversationId' => $conversationId,
			'representativeMessageId' => (int)($summary['representativeMessageId'] ?? 0),
			'subject' => $this->resolveSubject($summary),
			'sender' => $this->senderPresenter->present(
				$representative ?? [],
				$this->context->mailboxEmail,
				$this->avatarConfigs,
				$this->context->findMailboxEmail((int)($representative['MAILBOX_ID'] ?? 0)),
			),
			'date' => $this->datePresenter->present($this->resolveLastActivity($summary)),
			'messageCount' => (int)($summary['messageCount'] ?? 0),
			'unreadCount' => $unreadCount,
			'representativeUnseen' => $representativeUnseen && $unreadCount > 0,
			'matchedCount' => (int)($summary['matchedCount'] ?? 0),
			'incomplete' => (bool)($summary['incomplete'] ?? false),
			'retryAvailable' => (bool)($summary['retryAvailable'] ?? false),
			'version' => (string)($summary['version'] ?? ''),
			'availableActions' => $this->resolveAvailableActions($summary),
			'href' => $sliderOptions,
			'actions' => [],
			'unseen' => $unreadCount > 0,
			'mailboxId' => $this->context->mailboxId,
			'dirMd5' => $this->dirMd5,
		];
	}

	private function resolveSubject(array $summary): string
	{
		$subject = trim((string)($summary['subject'] ?? ''));

		return $subject !== ''
			? $subject
			: (string)Loc::getMessage('MAIL_MESSAGE_EMPTY_SUBJECT_PLACEHOLDER')
		;
	}

	// Convert DATE_ATOM to user time, matching draft rows.
	private function resolveLastActivity(array $summary): int
	{
		$lastActivityAt = strtotime((string)($summary['lastActivityAt'] ?? ''));

		return $lastActivityAt === false ? 0 : $lastActivityAt + \CTimeZone::getOffset();
	}

	/**
	 * Apply message deletion permissions to group commands too.
	 *
	 * @return array<int, string>
	 */
	private function resolveAvailableActions(array $summary): array
	{
		$actions = array_map(
			static fn(mixed $action): string => (string)$action,
			(array)($summary['availableActions'] ?? []),
		);
		if (!$this->context->messageDeleteAllowed)
		{
			$actions = array_diff($actions, [ConversationSummary::ACTION_DELETE]);
		}

		return array_values($actions);
	}
}
